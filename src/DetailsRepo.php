<?php
declare(strict_types=1);

/**
 * Правка LLM-данных параграфа (paragraph_details): пересказ, тезисы, ответы на вопросы.
 * Формат тот же, что пишет generate_details.php: summary — текст, main_points и answers — JSON-массивы строк.
 * Запись связана с параграфом парой (book_id, номер параграфа в книге).
 */
final class DetailsRepo
{
    use Transactional;

    private const MAX_SUMMARY_BYTES = 60000; // колонка TEXT — 65535 байт

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromEnv(): self
    {
        return new self(db());
    }

    /** Параграфы книги с вопросами и признаком «LLM-данные заполнены». @return list<array> */
    public function listParagraphs(int $bookId): array
    {
        $st = $this->pdo->prepare('SELECT paragraph_id, title, questions FROM paragraphs WHERE book_id = :b ORDER BY paragraph_id, id');
        $st->execute([':b' => $bookId]);
        $filled = $this->pdo->prepare('SELECT paragraph_id FROM paragraph_details WHERE book_id = :b');
        $filled->execute([':b' => $bookId]);
        $filled = array_flip(array_map('intval', $filled->fetchAll(PDO::FETCH_COLUMN)));
        return array_map(static fn(array $r): array => [
            'paragraph_id' => (int)$r['paragraph_id'],
            'title' => (string)$r['title'],
            'questions' => json_decode((string)$r['questions'], true) ?: [],
            'has_details' => isset($filled[(int)$r['paragraph_id']]),
        ], $st->fetchAll());
    }

    /** @return array{summary:string,main_points:list<string>,answers:list<string>}|null null — записи нет */
    public function get(int $bookId, int $paragraphId): ?array
    {
        $st = $this->pdo->prepare('SELECT summary, main_points, answers FROM paragraph_details WHERE book_id = :b AND paragraph_id = :p');
        $st->execute([':b' => $bookId, ':p' => $paragraphId]);
        $row = $st->fetch();
        if (!$row) {
            return null;
        }
        return [
            'summary' => (string)$row['summary'],
            'main_points' => self::decodeList($row['main_points']),
            'answers' => self::decodeList($row['answers']),
        ];
    }

    /** Создаёт или обновляет запись. Если всё пусто — запись удаляется. Возвращает true, если запись осталась. */
    public function save(int $bookId, int $paragraphId, string $summary, mixed $mainPoints, mixed $answers): bool
    {
        $exists = $this->pdo->prepare('SELECT 1 FROM paragraphs WHERE book_id = :b AND paragraph_id = :p');
        $exists->execute([':b' => $bookId, ':p' => $paragraphId]);
        if ($exists->fetchColumn() === false) {
            throw new InvalidArgumentException('Параграф не найден.');
        }
        $summary = trim($summary);
        if (strlen($summary) > self::MAX_SUMMARY_BYTES) {
            throw new InvalidArgumentException('Пересказ слишком длинный.');
        }
        $mainPoints = BooksRepo::cleanQuestions($mainPoints);
        $answers = BooksRepo::cleanQuestions($answers);

        if ($summary === '' && !$mainPoints && !$answers) {
            $this->delete($bookId, $paragraphId);
            return false;
        }
        $params = [
            ':s' => $summary === '' ? null : $summary,
            ':m' => json_encode($mainPoints, JSON_UNESCAPED_UNICODE),
            ':a' => json_encode($answers, JSON_UNESCAPED_UNICODE),
            ':b' => $bookId, ':p' => $paragraphId,
        ];
        $this->transaction(function () use ($params, $bookId, $paragraphId): void {
            $update = $this->pdo->prepare('UPDATE paragraph_details SET summary = :s, main_points = :m, answers = :a WHERE book_id = :b AND paragraph_id = :p');
            $update->execute($params);
            if ($update->rowCount() === 0 && $this->get($bookId, $paragraphId) === null) {
                $this->pdo->prepare('INSERT INTO paragraph_details (book_id, paragraph_id, summary, main_points, answers) VALUES (:b, :p, :s, :m, :a)')->execute($params);
            }
        });
        return true;
    }

    public function delete(int $bookId, int $paragraphId): void
    {
        $this->pdo->prepare('DELETE FROM paragraph_details WHERE book_id = :b AND paragraph_id = :p')
            ->execute([':b' => $bookId, ':p' => $paragraphId]);
    }

    /** @return list<string> */
    private static function decodeList(mixed $json): array
    {
        $list = is_string($json) ? json_decode($json, true) : null;
        return is_array($list) ? array_values(array_map('strval', $list)) : [];
    }
}
