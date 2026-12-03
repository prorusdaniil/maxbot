<?php
declare(strict_types=1);

/** CRUD книг и параграфов для дашборда (вопросы и части хранятся JSON-ом в paragraphs). */
final class BooksRepo
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromEnv(): self
    {
        return new self(db());
    }

    /** @return list<array{id:int,title:string,paragraphs:int}> */
    public function listBooks(): array
    {
        $rows = $this->pdo->query(
            'SELECT b.id, b.title, COUNT(p.id) AS paragraphs FROM books b
             LEFT JOIN paragraphs p ON p.book_id = b.id GROUP BY b.id, b.title ORDER BY b.id DESC'
        )->fetchAll();
        return array_map(static fn(array $r): array => [
            'id' => (int)$r['id'], 'title' => (string)$r['title'], 'paragraphs' => (int)$r['paragraphs'],
        ], $rows);
    }

    public function getBook(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT id, title FROM books WHERE id = :id');
        $st->execute([':id' => $id]);
        $row = $st->fetch();
        return $row ? ['id' => (int)$row['id'], 'title' => (string)$row['title']] : null;
    }

    public function createBook(string $title): int
    {
        $this->pdo->prepare('INSERT INTO books (title) VALUES (:t)')->execute([':t' => self::cleanTitle($title, 'Название книги')]);
        Books::clearCache();
        return (int)$this->pdo->lastInsertId();
    }

    public function renameBook(int $id, string $title): void
    {
        $this->pdo->prepare('UPDATE books SET title = :t WHERE id = :id')
            ->execute([':t' => self::cleanTitle($title, 'Название книги'), ':id' => $id]);
        Books::clearCache();
    }

    public function deleteBook(int $id): void
    {
        $this->transaction(function () use ($id): void {
            foreach (['paragraph_details', 'paragraphs'] as $table) {
                $this->pdo->prepare("DELETE FROM $table WHERE book_id = :id")->execute([':id' => $id]);
            }
            $this->pdo->prepare('DELETE FROM books WHERE id = :id')->execute([':id' => $id]);
        });
    }

    /** @return list<array{id:int,paragraph_id:int,title:string,parts:array,questions:array}> */
    public function getParagraphs(int $bookId): array
    {
        $st = $this->pdo->prepare('SELECT id, paragraph_id, title, parts, questions FROM paragraphs WHERE book_id = :b ORDER BY paragraph_id, id');
        $st->execute([':b' => $bookId]);
        return array_map(static fn(array $r): array => [
            'id' => (int)$r['id'],
            'paragraph_id' => (int)$r['paragraph_id'],
            'title' => (string)$r['title'],
            'parts' => json_decode((string)$r['parts'], true) ?: [],
            'questions' => json_decode((string)$r['questions'], true) ?: [],
        ], $st->fetchAll());
    }

    /** Создаёт (id пустой) или обновляет параграф; возвращает его id. */
    public function saveParagraph(int $bookId, array $row): int
    {
        $id = $this->transaction(fn(): int => $this->writeParagraph($bookId, $row));
        $this->recalcLast($bookId);
        Books::clearCache();
        return $id;
    }

    public function deleteParagraph(int $bookId, int $id): void
    {
        $this->transaction(function () use ($bookId, $id): void {
            $st = $this->pdo->prepare('SELECT paragraph_id FROM paragraphs WHERE id = :id AND book_id = :b');
            $st->execute([':id' => $id, ':b' => $bookId]);
            $number = $st->fetchColumn();
            if ($number === false) {
                return;
            }
            $this->pdo->prepare('DELETE FROM paragraphs WHERE id = :id AND book_id = :b')->execute([':id' => $id, ':b' => $bookId]);
            $this->pdo->prepare('DELETE FROM paragraph_details WHERE book_id = :b AND paragraph_id = :p')
                ->execute([':b' => $bookId, ':p' => (int)$number]);
        });
        $this->recalcLast($bookId);
        Books::clearCache();
    }

    /**
     * Создаёт книгу и все её параграфы одной транзакцией.
     * @param list<array> $paragraphs
     */
    public function importBook(string $title, array $paragraphs): int
    {
        if ($paragraphs === []) {
            throw new InvalidArgumentException('Нет параграфов для импорта.');
        }
        $title = self::cleanTitle($title, 'Название книги');
        $bookId = $this->transaction(function () use ($title, $paragraphs): int {
            $this->pdo->prepare('INSERT INTO books (title) VALUES (:t)')->execute([':t' => $title]);
            $bookId = (int)$this->pdo->lastInsertId();
            foreach ($paragraphs as $row) {
                $this->writeParagraph($bookId, ['id' => null] + $row);
            }
            $this->setLast($bookId);
            return $bookId;
        });
        Books::clearCache();
        return $bookId;
    }

    /** last_paragraph_id у всех параграфов книги = максимальный номер. */
    public function recalcLast(int $bookId): void
    {
        $this->setLast($bookId);
    }

    private function setLast(int $bookId): void
    {
        $st = $this->pdo->prepare('SELECT MAX(paragraph_id) FROM paragraphs WHERE book_id = :b');
        $st->execute([':b' => $bookId]);
        $this->pdo->prepare('UPDATE paragraphs SET last_paragraph_id = :l WHERE book_id = :b')
            ->execute([':l' => (int)$st->fetchColumn(), ':b' => $bookId]);
    }

    private function writeParagraph(int $bookId, array $row): int
    {
        $number = (int)($row['paragraph_id'] ?? 0);
        if ($number < 1) {
            throw new InvalidArgumentException('Номер параграфа должен быть положительным числом.');
        }
        $title = self::cleanTitle((string)($row['title'] ?? ''), 'Заголовок параграфа');
        $id = (int)($row['id'] ?? 0);

        $dup = $this->pdo->prepare('SELECT id FROM paragraphs WHERE book_id = :b AND paragraph_id = :p AND id <> :id');
        $dup->execute([':b' => $bookId, ':p' => $number, ':id' => $id]);
        if ($dup->fetchColumn() !== false) {
            throw new InvalidArgumentException("Параграф № $number уже есть в этой книге.");
        }

        $params = [
            ':b' => $bookId, ':p' => $number, ':t' => $title,
            ':parts' => json_encode(self::cleanParts($row['parts'] ?? []), JSON_UNESCAPED_UNICODE),
            ':q' => json_encode(self::cleanQuestions($row['questions'] ?? []), JSON_UNESCAPED_UNICODE),
        ];
        if ($id > 0) {
            $params[':id'] = $id;
            $st = $this->pdo->prepare('UPDATE paragraphs SET paragraph_id = :p, title = :t, parts = :parts, questions = :q WHERE id = :id AND book_id = :b');
            $st->execute($params);
            if ($st->rowCount() === 0 && !$this->exists($bookId, $id)) {
                throw new InvalidArgumentException('Параграф не найден.');
            }
            return $id;
        }
        $this->pdo->prepare('INSERT INTO paragraphs (book_id, paragraph_id, title, parts, questions) VALUES (:b, :p, :t, :parts, :q)')->execute($params);
        return (int)$this->pdo->lastInsertId();
    }

    private function exists(int $bookId, int $id): bool
    {
        $st = $this->pdo->prepare('SELECT 1 FROM paragraphs WHERE id = :id AND book_id = :b');
        $st->execute([':id' => $id, ':b' => $bookId]);
        return $st->fetchColumn() !== false;
    }

    /** @return list<array{title:string,text:string}> */
    public static function cleanParts(mixed $parts): array
    {
        if (!is_array($parts)) {
            throw new InvalidArgumentException('parts должен быть списком.');
        }
        $out = [];
        foreach ($parts as $part) {
            if (!is_array($part)) {
                throw new InvalidArgumentException('Часть параграфа должна быть объектом {title, text}.');
            }
            $title = trim((string)($part['title'] ?? ''));
            $text = trim((string)($part['text'] ?? ''));
            if ($title !== '' || $text !== '') {
                $out[] = ['title' => $title, 'text' => $text];
            }
        }
        return $out;
    }

    /** @return list<string> */
    public static function cleanQuestions(mixed $questions): array
    {
        if (!is_array($questions)) {
            throw new InvalidArgumentException('questions должен быть списком.');
        }
        $out = [];
        foreach ($questions as $q) {
            $q = trim((string)$q);
            if ($q !== '') {
                $out[] = $q;
            }
        }
        return $out;
    }

    private static function cleanTitle(string $title, string $label): string
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title) > 255) {
            throw new InvalidArgumentException("$label: от 1 до 255 символов.");
        }
        return $title;
    }

    /** Выполняет $fn в транзакции (вложенный вызов использует внешнюю). */
    private function transaction(callable $fn): mixed
    {
        if ($this->pdo->inTransaction()) {
            return $fn();
        }
        $this->pdo->beginTransaction();
        try {
            $result = $fn();
            $this->pdo->commit();
            return $result;
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }
}
