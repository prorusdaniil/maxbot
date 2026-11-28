<?php
declare(strict_types=1);

/** Ошибка данных, которую можно показать учителю. */
class ContentValidationError extends RuntimeException
{
}

/**
 * Пересказ, ответы, тезисы (paragraph_details) и случайные факты (local_celebrities).
 * Строка paragraph_details не удаляется: generate_details.php заполняет только параграфы без строки,
 * поэтому правка или очистка не будет затёрта следующей генерацией.
 * Бот читает эти таблицы через API при каждом запросе и не кэширует текст.
 */
final class ContentRepository
{
    public const SUMMARY_MAX = 20000;
    public const ITEM_MAX = 4000;
    public const LIST_MAX = 50;
    public const FACT_PAGE_SIZE = 20;

    /** @var array<string,string> */
    private const LIST_FIELDS = [
        'answers' => 'answers',
        'main_points' => 'main_points',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return list<array{id:int,title:string}> */
    public function books(): array
    {
        $rows = $this->pdo->query('SELECT id, title FROM books ORDER BY id')->fetchAll();
        $books = [];
        foreach ($rows as $row) {
            $books[] = ['id' => (int)$row['id'], 'title' => (string)$row['title']];
        }
        return $books;
    }

    /** @return list<array{paragraph_id:int,title:string}> */
    public function paragraphs(int $bookId): array
    {
        if ($bookId <= 0) {
            return [];
        }
        $stmt = $this->pdo->prepare(
            'SELECT paragraph_id, title FROM paragraphs WHERE book_id = ? ORDER BY paragraph_id, id'
        );
        $stmt->execute([$bookId]);
        $paragraphs = [];
        foreach ($stmt->fetchAll() as $row) {
            $paragraphId = (int)$row['paragraph_id'];
            if (isset($paragraphs[$paragraphId])) {
                continue;
            }
            $paragraphs[$paragraphId] = [
                'paragraph_id' => $paragraphId,
                'title' => (string)$row['title'],
            ];
        }
        return array_values($paragraphs);
    }

    /**
     * Текст и вопросы параграфа — только для сверки, админка их не меняет.
     *
     * @return array{paragraph_id:int,title:string,parts:list<string>,questions:list<string>}|null
     */
    public function paragraph(int $bookId, int $paragraphId): ?array
    {
        if ($bookId <= 0 || $paragraphId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT paragraph_id, title, parts, questions FROM paragraphs
             WHERE book_id = ? AND paragraph_id = ? ORDER BY id LIMIT 1'
        );
        $stmt->execute([$bookId, $paragraphId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        return [
            'paragraph_id' => (int)$row['paragraph_id'],
            'title' => (string)$row['title'],
            'parts' => self::jsonTexts($row['parts'] ?? null),
            'questions' => self::jsonTexts($row['questions'] ?? null),
        ];
    }

    /**
     * @return array{summary:?string,answers:list<string>,main_points:list<string>}|null
     */
    public function details(int $bookId, int $paragraphId): ?array
    {
        if ($bookId <= 0 || $paragraphId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT summary, answers, main_points FROM paragraph_details WHERE book_id = ? AND paragraph_id = ?'
        );
        $stmt->execute([$bookId, $paragraphId]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $summary = $row['summary'];
        return [
            'summary' => is_string($summary) && trim($summary) !== '' ? $summary : null,
            'answers' => self::jsonTexts($row['answers'] ?? null),
            'main_points' => self::jsonTexts($row['main_points'] ?? null),
        ];
    }

    public function saveSummary(int $bookId, int $paragraphId, string $summary): void
    {
        $summary = $this->cleanText($summary, self::SUMMARY_MAX, 'Пересказ');
        if ($summary === '') {
            throw new ContentValidationError('Пересказ не может быть пустым.');
        }
        $this->ensureDetails($bookId, $paragraphId);
        $stmt = $this->pdo->prepare(
            'UPDATE paragraph_details SET summary = ? WHERE book_id = ? AND paragraph_id = ?'
        );
        $stmt->execute([$summary, $bookId, $paragraphId]);
    }

    public function clearSummary(int $bookId, int $paragraphId): void
    {
        $this->assertParagraph($bookId, $paragraphId);
        $stmt = $this->pdo->prepare(
            'UPDATE paragraph_details SET summary = NULL WHERE book_id = ? AND paragraph_id = ?'
        );
        $stmt->execute([$bookId, $paragraphId]);
    }

    public function addListItem(int $bookId, int $paragraphId, string $field, string $text): void
    {
        $column = $this->listColumn($field);
        $text = $this->cleanText($text, self::ITEM_MAX, 'Текст');
        if ($text === '') {
            throw new ContentValidationError('Текст не может быть пустым.');
        }
        $this->transaction(function () use ($bookId, $paragraphId, $column, $text): void {
            $this->ensureDetails($bookId, $paragraphId);
            $items = $this->readList($bookId, $paragraphId, $column);
            if (count($items) >= self::LIST_MAX) {
                throw new ContentValidationError('Слишком много пунктов (максимум ' . self::LIST_MAX . ').');
            }
            $items[] = $text;
            $this->writeList($bookId, $paragraphId, $column, $items);
        });
    }

    public function updateListItem(int $bookId, int $paragraphId, string $field, int $index, string $text): void
    {
        $column = $this->listColumn($field);
        $text = $this->cleanText($text, self::ITEM_MAX, 'Текст');
        if ($text === '') {
            throw new ContentValidationError('Текст не может быть пустым.');
        }
        $this->transaction(function () use ($bookId, $paragraphId, $column, $index, $text): void {
            $this->assertParagraph($bookId, $paragraphId);
            $items = $this->readList($bookId, $paragraphId, $column);
            if (!isset($items[$index])) {
                throw new ContentValidationError('Пункт не найден.');
            }
            $items[$index] = $text;
            $this->writeList($bookId, $paragraphId, $column, $items);
        });
    }

    public function deleteListItem(int $bookId, int $paragraphId, string $field, int $index): void
    {
        $column = $this->listColumn($field);
        $this->transaction(function () use ($bookId, $paragraphId, $column, $index): void {
            $this->assertParagraph($bookId, $paragraphId);
            $items = $this->readList($bookId, $paragraphId, $column);
            if (!isset($items[$index])) {
                throw new ContentValidationError('Пункт не найден.');
            }
            array_splice($items, $index, 1);
            $this->writeList($bookId, $paragraphId, $column, $items);
        });
    }

    /** Очищает пересказ, ответы и тезисы, но оставляет строку, чтобы генерация её не заполнила заново. */
    public function clearDetails(int $bookId, int $paragraphId): void
    {
        $this->assertParagraph($bookId, $paragraphId);
        $stmt = $this->pdo->prepare(
            'UPDATE paragraph_details SET summary = NULL, answers = ?, main_points = ?
             WHERE book_id = ? AND paragraph_id = ?'
        );
        $empty = json_encode([], JSON_UNESCAPED_UNICODE);
        $stmt->execute([$empty, $empty, $bookId, $paragraphId]);
    }

    /**
     * @return array{items:list<array<string,mixed>>,total:int,page:int,pages:int}
     */
    public function searchFacts(string $query, int $page, int $perPage = self::FACT_PAGE_SIZE): array
    {
        $perPage = max(1, min(100, $perPage));
        $query = trim(str_replace(['%', '_', '\\'], '', $query));
        if (mb_strlen($query) > 100) {
            $query = mb_substr($query, 0, 100);
        }
        $where = '';
        $params = [];
        if ($query !== '') {
            $like = '%' . $query . '%';
            $where = 'WHERE name LIKE ? OR fact LIKE ? OR category LIKE ? OR subcategory LIKE ? OR known_for LIKE ?';
            $params = [$like, $like, $like, $like, $like];
        }
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM local_celebrities $where");
        $count->execute($params);
        $total = (int)$count->fetchColumn();
        $pages = max(1, (int)ceil($total / $perPage));
        $page = max(1, min($page <= 0 ? 1 : $page, $pages));
        $stmt = $this->pdo->prepare(
            "SELECT id, category, subcategory, name, years, known_for, fact, tags
             FROM local_celebrities $where ORDER BY id DESC LIMIT ? OFFSET ?"
        );
        $index = 1;
        foreach ($params as $param) {
            $stmt->bindValue($index++, $param, PDO::PARAM_STR);
        }
        $stmt->bindValue($index++, $perPage, PDO::PARAM_INT);
        $stmt->bindValue($index, ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();
        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $items[] = $this->factRow($row);
        }
        return ['items' => $items, 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @return array<string,mixed>|null */
    public function fact(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT id, category, subcategory, name, years, known_for, fact, tags FROM local_celebrities WHERE id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? $this->factRow($row) : null;
    }

    /**
     * @param array<string,mixed> $input
     */
    public function saveFact(array $input): int
    {
        $name = $this->limit($input['name'] ?? '', 150, 'Имя');
        if ($name === '') {
            throw new ContentValidationError('Укажите имя.');
        }
        $fact = $this->cleanText((string)($input['fact'] ?? ''), 10000, 'Факт');
        if ($fact === '') {
            throw new ContentValidationError('Факт не может быть пустым.');
        }
        $category = $this->limit($input['category'] ?? '', 100, 'Категория');
        if ($category === '') {
            $category = 'Общее';
        }
        $subcategory = $this->limit($input['subcategory'] ?? '', 150, 'Подкатегория');
        if ($subcategory === '') {
            $subcategory = '—';
        }
        $years = $this->nullable($input['years'] ?? '', 30, 'Годы');
        $knownFor = $this->nullable($input['known_for'] ?? '', 10000, 'Поле «чем известен»');
        $tags = $this->nullable($input['tags'] ?? '', 255, 'Теги');
        $id = (int)($input['id'] ?? 0);

        if ($id > 0) {
            if ($this->fact($id) === null) {
                throw new ContentValidationError('Факт не найден.');
            }
            $stmt = $this->pdo->prepare(
                'UPDATE local_celebrities
                 SET category = ?, subcategory = ?, name = ?, years = ?, known_for = ?, fact = ?, tags = ?
                 WHERE id = ?'
            );
            $stmt->execute([$category, $subcategory, $name, $years, $knownFor, $fact, $tags, $id]);
            return $id;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO local_celebrities (category, subcategory, name, years, known_for, fact, tags)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$category, $subcategory, $name, $years, $knownFor, $fact, $tags]);
        return (int)$this->pdo->lastInsertId();
    }

    public function deleteFact(int $id): void
    {
        if ($this->fact($id) === null) {
            throw new ContentValidationError('Факт не найден.');
        }
        $stmt = $this->pdo->prepare('DELETE FROM local_celebrities WHERE id = ?');
        $stmt->execute([$id]);
    }

    /** Строка деталей есть (её нельзя удалять, иначе generate_details.php создаст её заново). */
    public function hasDetails(int $bookId, int $paragraphId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM paragraph_details WHERE book_id = ? AND paragraph_id = ?'
        );
        $stmt->execute([$bookId, $paragraphId]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Разбирает JSON из БД: список строк, список {text} или испорченный текст одним пунктом,
     * чтобы учитель мог его исправить.
     *
     * @return list<string>
     */
    public static function jsonTexts(mixed $json): array
    {
        if ($json === null) {
            return [];
        }
        if (!is_string($json)) {
            $json = (string)$json;
        }
        if (trim($json) === '') {
            return [];
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return [trim($json)];
        }
        $texts = [];
        foreach (array_is_list($data) ? $data : [$data] as $item) {
            if (is_string($item)) {
                $text = trim($item);
            } elseif (is_array($item) && isset($item['text']) && is_string($item['text'])) {
                $text = trim($item['text']);
            } elseif (is_scalar($item)) {
                $text = trim((string)$item);
            } else {
                $encoded = json_encode($item, JSON_UNESCAPED_UNICODE);
                $text = is_string($encoded) ? trim($encoded) : '';
            }
            if ($text !== '') {
                $texts[] = $text;
            }
        }
        return $texts;
    }

    private function ensureDetails(int $bookId, int $paragraphId): void
    {
        $this->assertParagraph($bookId, $paragraphId);
        if ($this->hasDetails($bookId, $paragraphId)) {
            return;
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO paragraph_details (book_id, paragraph_id, summary, answers, main_points)
             VALUES (?, ?, NULL, NULL, NULL)'
        );
        try {
            $stmt->execute([$bookId, $paragraphId]);
        } catch (PDOException $error) {
            if (!$this->hasDetails($bookId, $paragraphId)) {
                throw $error;
            }
        }
    }

    private function assertParagraph(int $bookId, int $paragraphId): void
    {
        if ($this->paragraph($bookId, $paragraphId) === null) {
            throw new ContentValidationError('Учебник или параграф не найден.');
        }
    }

    private function listColumn(string $field): string
    {
        if (!isset(self::LIST_FIELDS[$field])) {
            throw new InvalidArgumentException('Неизвестное поле списка');
        }
        return self::LIST_FIELDS[$field];
    }

    /** @return list<string> */
    private function readList(int $bookId, int $paragraphId, string $column): array
    {
        $column = $this->listColumn($column);
        $stmt = $this->pdo->prepare(
            "SELECT $column FROM paragraph_details WHERE book_id = ? AND paragraph_id = ?"
        );
        $stmt->execute([$bookId, $paragraphId]);
        $value = $stmt->fetchColumn();
        if ($value === false) {
            return [];
        }
        return self::jsonTexts($value);
    }

    /** @param list<string> $items */
    private function writeList(int $bookId, int $paragraphId, string $column, array $items): void
    {
        $column = $this->listColumn($column);
        $json = json_encode(array_values($items), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $stmt = $this->pdo->prepare(
            "UPDATE paragraph_details SET $column = ? WHERE book_id = ? AND paragraph_id = ?"
        );
        $stmt->execute([$json, $bookId, $paragraphId]);
    }

    private function transaction(callable $action): void
    {
        $this->pdo->beginTransaction();
        try {
            $action();
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $error;
        }
    }

    private function cleanText(string $text, int $max, string $label): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        if (mb_strlen($text) > $max) {
            throw new ContentValidationError("$label слишком длинный (максимум $max символов).");
        }
        return $text;
    }

    private function limit(mixed $value, int $max, string $label): string
    {
        return $this->cleanText(is_string($value) ? $value : '', $max, $label);
    }

    private function nullable(mixed $value, int $max, string $label): ?string
    {
        $text = $this->limit($value, $max, $label);
        return $text === '' ? null : $text;
    }

    /** @param array<string,mixed> $row */
    private function factRow(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'category' => (string)$row['category'],
            'subcategory' => (string)$row['subcategory'],
            'name' => (string)$row['name'],
            'years' => $row['years'] !== null ? (string)$row['years'] : '',
            'known_for' => $row['known_for'] !== null ? (string)$row['known_for'] : '',
            'fact' => $row['fact'] !== null ? (string)$row['fact'] : '',
            'tags' => $row['tags'] !== null ? (string)$row['tags'] : '',
        ];
    }
}
