<?php
declare(strict_types=1);

/** CRUD случайных фактов (таблица local_celebrities) и импорт из CSV одной транзакцией. */
final class FactsRepo
{
    use Transactional;

    /** Колонка => [обязательна, максимальная длина или null]. Порядок — порядок колонок в CSV-шаблоне. */
    public const COLUMNS = [
        'category' => [true, 100],
        'subcategory' => [true, 150],
        'name' => [true, 150],
        'years' => [false, 30],
        'known_for' => [false, null],
        'fact' => [false, null],
        'tags' => [false, 255],
    ];
    private const MAX_TEXT_BYTES = 60000;
    public const MAX_ROWS = 20000;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromEnv(): self
    {
        return new self(db());
    }

    /**
     * @return array{rows:list<array>,total:int,categories:list<string>}
     */
    public function list(string $search = '', string $category = '', int $limit = 50, int $offset = 0): array
    {
        $where = [];
        $params = [];
        if ($category !== '') {
            $where[] = 'category = :c';
            $params[':c'] = $category;
        }
        $search = trim($search);
        if ($search !== '') {
            $like = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $parts = [];
            foreach (['name', 'subcategory', 'known_for', 'fact', 'tags'] as $i => $col) {
                $parts[] = "$col LIKE :s$i ESCAPE '!'";
                $params[":s$i"] = $like;
            }
            $where[] = '(' . implode(' OR ', $parts) . ')';
        }
        $cond = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $count = $this->pdo->prepare("SELECT COUNT(*) FROM local_celebrities$cond");
        $count->execute($params);
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $st = $this->pdo->prepare('SELECT id, ' . implode(', ', array_keys(self::COLUMNS)) . " FROM local_celebrities$cond ORDER BY id DESC LIMIT $limit OFFSET $offset");
        $st->execute($params);
        return [
            'rows' => array_map(static fn(array $r): array => ['id' => (int)$r['id']] + array_map(static fn($v): string => (string)$v, array_diff_key($r, ['id' => 1])), $st->fetchAll()),
            'total' => (int)$count->fetchColumn(),
            'categories' => $this->pdo->query('SELECT DISTINCT category FROM local_celebrities ORDER BY category')->fetchAll(PDO::FETCH_COLUMN),
        ];
    }

    /** Создаёт (id пуст) или обновляет запись; возвращает id. */
    public function save(array $row): int
    {
        $id = (int)($row['id'] ?? 0);
        $clean = self::clean($row);
        if ($id > 0) {
            $set = implode(', ', array_map(static fn(string $c): string => "$c = :$c", array_keys(self::COLUMNS)));
            $st = $this->pdo->prepare("UPDATE local_celebrities SET $set WHERE id = :id");
            $st->execute(self::bind($clean) + [':id' => $id]);
            if ($st->rowCount() === 0) {
                $exists = $this->pdo->prepare('SELECT 1 FROM local_celebrities WHERE id = :id');
                $exists->execute([':id' => $id]);
                if ($exists->fetchColumn() === false) {
                    throw new InvalidArgumentException('Запись не найдена.');
                }
            }
            return $id;
        }
        $this->insert($clean);
        return (int)$this->pdo->lastInsertId();
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM local_celebrities WHERE id = :id')->execute([':id' => $id]);
    }

    /**
     * Заливает строки одной транзакцией: любая ошибка откатывает всё.
     * @param list<array> $rows строки-массивы колонок; ключ '_line' — номер строки в файле (для сообщений)
     * @param bool $replace true — сначала очистить таблицу
     */
    public function importRows(array $rows, bool $replace = false): int
    {
        if ($rows === []) {
            throw new InvalidArgumentException('В файле нет данных.');
        }
        if (count($rows) > self::MAX_ROWS) {
            throw new InvalidArgumentException('Слишком много строк: максимум ' . self::MAX_ROWS . '.');
        }
        return $this->transaction(function () use ($rows, $replace): int {
            if ($replace) {
                $this->pdo->exec('DELETE FROM local_celebrities');
            }
            foreach ($rows as $i => $row) {
                try {
                    $this->insert(self::clean($row));
                } catch (InvalidArgumentException $e) {
                    throw new InvalidArgumentException('Строка ' . ($row['_line'] ?? $i + 2) . ': ' . $e->getMessage());
                }
            }
            return count($rows);
        });
    }

    /**
     * Разбирает CSV (UTF-8, разделитель «,» или «;», первая строка — заголовок с названиями колонок).
     * Лишние колонки игнорируются, полностью пустые строки пропускаются.
     * @return list<array>
     */
    public static function parseCsv(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;
        if (!mb_check_encoding($content, 'UTF-8')) {
            throw new InvalidArgumentException('Файл должен быть в кодировке UTF-8.');
        }
        $firstLine = strtok($content, "\r\n") ?: '';
        $delimiter = substr_count($firstLine, ';') > substr_count($firstLine, ',') ? ';' : ',';

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);
        $header = fgetcsv($stream, 0, $delimiter, '"', '');
        if (!$header) {
            throw new InvalidArgumentException('Файл пуст.');
        }
        $index = [];
        foreach ($header as $pos => $name) {
            $index[strtolower(trim((string)$name))] ??= $pos;
        }
        $missing = array_filter(array_keys(array_filter(self::COLUMNS, static fn(array $c): bool => $c[0])), static fn(string $c): bool => !isset($index[$c]));
        if ($missing) {
            throw new InvalidArgumentException('В заголовке CSV нет колонок: ' . implode(', ', $missing) . '. Ожидается: ' . implode(',', array_keys(self::COLUMNS)) . '.');
        }

        $rows = [];
        $line = 1;
        while (($cells = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            $line++;
            if ($cells === [null] || trim(implode('', array_map('strval', $cells))) === '') {
                continue;
            }
            while (count($cells) > count($header) && end($cells) === '') {
                array_pop($cells);
            }
            if (count($cells) > count($header)) {
                throw new InvalidArgumentException('Строка ' . $line . ': ' . count($cells) . ' значений вместо ' . count($header)
                    . '. Вероятно, в тексте есть запятая без кавычек — значения с запятыми нужно заключать в двойные кавычки (или использовать разделитель «;»).');
            }
            $row = ['_line' => $line];
            foreach (array_keys(self::COLUMNS) as $col) {
                $row[$col] = isset($index[$col]) ? (string)($cells[$index[$col]] ?? '') : '';
            }
            $rows[] = $row;
        }
        fclose($stream);
        return $rows;
    }

    /** @return array<string,?string> */
    private static function clean(array $row): array
    {
        $out = [];
        foreach (self::COLUMNS as $col => [$required, $max]) {
            $value = trim((string)($row[$col] ?? ''));
            if ($required && $value === '') {
                throw new InvalidArgumentException("поле «{$col}» обязательно.");
            }
            if (($max !== null && mb_strlen($value) > $max) || strlen($value) > self::MAX_TEXT_BYTES) {
                throw new InvalidArgumentException("поле «{$col}» слишком длинное" . ($max !== null ? " (до $max символов)." : '.'));
            }
            $out[$col] = $value === '' ? null : $value;
        }
        return $out;
    }

    /** @param array<string,?string> $clean */
    private static function bind(array $clean): array
    {
        $params = [];
        foreach ($clean as $col => $value) {
            $params[":$col"] = $value;
        }
        return $params;
    }

    /** @param array<string,?string> $clean */
    private function insert(array $clean): void
    {
        $cols = array_keys(self::COLUMNS);
        $this->pdo->prepare('INSERT INTO local_celebrities (' . implode(', ', $cols) . ') VALUES (:' . implode(', :', $cols) . ')')
            ->execute(self::bind($clean));
    }
}
