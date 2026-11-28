<?php
declare(strict_types=1);

/** Книгу с таким номером нельзя записать без явной замены, либо запись не удалась. */
class BookImportException extends RuntimeException
{
}

/**
 * Запись разобранной книги в books и paragraphs одной транзакцией.
 * Номер книги — books.id, тот же bookId, по которому бот запрашивает параграф.
 * Если номер уже есть, запись отменяется, пока учитель явно не подтвердит замену.
 * Замена удаляет параграфы и сгенерированные материалы этой книги (paragraph_details).
 */
final class BookImporter
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function exists(int $bookId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM books WHERE id = ?');
        $stmt->execute([$bookId]);
        return (bool)$stmt->fetchColumn();
    }

    public function title(int $bookId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT title FROM books WHERE id = ?');
        $stmt->execute([$bookId]);
        $title = $stmt->fetchColumn();
        return is_string($title) ? $title : null;
    }

    /**
     * @param list<array{paragraph_id:int,title:string,parts:list<array{title:string,text:string}>,questions:list<string>}> $paragraphs
     */
    public function import(int $bookId, string $bookTitle, array $paragraphs, bool $replace): void
    {
        $bookTitle = trim($bookTitle);
        if ($bookId < 1) {
            throw new BookImportException('Номер книги должен быть положительным целым числом.');
        }
        if ($bookTitle === '' || mb_strlen($bookTitle) > 255) {
            throw new BookImportException('Укажите название учебника не длиннее 255 символов.');
        }
        if (!$paragraphs) {
            throw new BookImportException('В разборе нет параграфов, записывать нечего.');
        }
        foreach ($paragraphs as $paragraph) {
            $title = (string)($paragraph['title'] ?? '');
            if ($title === '' || mb_strlen($title) > 255) {
                throw new BookImportException('Заголовок параграфа ' . (int)($paragraph['paragraph_id'] ?? 0) . ' пустой или длиннее 255 символов.');
            }
        }

        $this->pdo->beginTransaction();
        try {
            $exists = $this->exists($bookId);
            if ($exists && !$replace) {
                throw new BookImportException('Книга с номером ' . $bookId . ' уже есть. Отметьте замену, чтобы записать её заново.');
            }
            if ($exists) {
                $this->pdo->prepare('DELETE FROM paragraph_details WHERE book_id = ?')->execute([$bookId]);
                $this->pdo->prepare('DELETE FROM paragraphs WHERE book_id = ?')->execute([$bookId]);
                $this->pdo->prepare('UPDATE books SET title = ? WHERE id = ?')->execute([$bookTitle, $bookId]);
            } else {
                $this->pdo->prepare('INSERT INTO books (id, title) VALUES (?, ?)')->execute([$bookId, $bookTitle]);
            }

            $insert = $this->pdo->prepare(
                'INSERT INTO paragraphs (book_id, paragraph_id, last_paragraph_id, title, parts, questions, has_video)
                 VALUES (?, ?, ?, ?, ?, ?, 0)'
            );
            $lastId = 0;
            foreach ($paragraphs as $paragraph) {
                $paragraphId = (int)$paragraph['paragraph_id'];
                $lastId = max($lastId, $paragraphId);
                $insert->execute([
                    $bookId,
                    $paragraphId,
                    $lastId,
                    (string)$paragraph['title'],
                    json_encode($paragraph['parts'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    json_encode($paragraph['questions'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ]);
            }
            $this->pdo->prepare('UPDATE paragraphs SET last_paragraph_id = ? WHERE book_id = ?')->execute([$lastId, $bookId]);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ($error instanceof BookImportException) {
                throw $error;
            }
            throw new BookImportException('Не удалось записать книгу. Изменения отменены.', 0, $error);
        }
    }
}
