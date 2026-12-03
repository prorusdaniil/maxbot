<?php
declare(strict_types=1);

/** Работа с отзывами пользователей (таблица feedback) и защита от спама. */
final class Feedback
{
    public const MIN_LENGTH = 5;
    public const MAX_LENGTH = 2000;
    public const MIN_LETTERS = 3;
    public const COOLDOWN_SECONDS = 300;
    public const DAILY_LIMIT = 3;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromEnv(): self
    {
        return new self(db());
    }

    /** Проверяет текст отзыва; возвращает текст ошибки или null, если всё корректно. */
    public static function validateText(string $text): ?string
    {
        $trimmed = trim($text);
        $length = mb_strlen($trimmed, 'UTF-8');
        if ($length < self::MIN_LENGTH) {
            return 'Отзыв слишком короткий. Напиши хотя бы 5 символов.';
        }
        if ($length > self::MAX_LENGTH) {
            return 'Отзыв слишком длинный (максимум 2000 символов). Сократи текст и отправь снова.';
        }
        if (preg_match_all('/\p{L}/u', $trimmed) < self::MIN_LETTERS) {
            return 'Пожалуйста, напиши осмысленный текстовый отзыв.';
        }
        if (preg_match('/(.)\1{9,}/u', $trimmed) === 1) {
            return 'Пожалуйста, не отправляй повторяющиеся символы.';
        }
        return null;
    }

    public static function normalizeText(string $text): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);
        return mb_strtolower($collapsed, 'UTF-8');
    }

    /** Проверяет ограничения по частоте отправки отзывов пользователем. */
    public function checkRateLimit(int $userId, ?int $now = null): ?string
    {
        $now ??= time();
        $recent = $this->recentByUser($userId, $now);

        if (count($recent) >= self::DAILY_LIMIT) {
            return 'Достигнут дневной лимит отзывов (максимум ' . self::DAILY_LIMIT . ' в сутки). Попробуй завтра.';
        }

        if ($recent !== []) {
            $lastTs = strtotime((string)$recent[0]['created_at']);
            if ($lastTs !== false && ($now - $lastTs) < self::COOLDOWN_SECONDS) {
                $waitMinutes = max(1, (int)ceil((self::COOLDOWN_SECONDS - ($now - $lastTs)) / 60));
                return "Ты недавно уже отправлял отзыв. Следующий можно оставить через {$waitMinutes} мин.";
            }
        }

        return null;
    }

    /**
     * Валидирует отзыв, проверяет антиспам и сохраняет в БД.
     *
     * @return array{ok:bool,error:?string,retryable:bool}
     */
    public function submit(int $userId, ?string $userName, string $text, ?int $now = null): array
    {
        $now ??= time();
        $textError = self::validateText($text);
        if ($textError !== null) {
            return ['ok' => false, 'error' => $textError, 'retryable' => true];
        }

        $rateError = $this->checkRateLimit($userId, $now);
        if ($rateError !== null) {
            return ['ok' => false, 'error' => $rateError, 'retryable' => false];
        }

        $normalized = self::normalizeText($text);
        foreach ($this->recentByUser($userId, $now) as $row) {
            if (self::normalizeText((string)$row['text']) === $normalized) {
                return ['ok' => false, 'error' => 'Такой отзыв ты уже отправлял. Напиши другой или нажми «Отмена».', 'retryable' => true];
            }
        }

        $cleanName = $userName !== null && trim($userName) !== ''
            ? mb_substr(trim($userName), 0, 255, 'UTF-8')
            : null;

        $stmt = $this->pdo->prepare(
            'INSERT INTO feedback (user_id, user_name, text, resolved, created_at) VALUES (?, ?, ?, 0, ?)'
        );
        $stmt->execute([$userId, $cleanName, trim($text), date('Y-m-d H:i:s', $now)]);

        return ['ok' => true, 'error' => null, 'retryable' => false];
    }

    /** @return list<array{id:int,user_id:int,user_name:?string,text:string,resolved:bool,created_at:string}> */
    public function list(?string $since = null, string $status = 'all', int $limit = 200): array
    {
        $where = [];
        $params = [];
        if ($since !== null) {
            $where[] = 'created_at >= ?';
            $params[] = $since;
        }
        if ($status === 'open') {
            $where[] = 'resolved = 0';
        } elseif ($status === 'resolved') {
            $where[] = 'resolved = 1';
        }

        $sql = 'SELECT id, user_id, user_name, text, resolved, created_at FROM feedback';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY created_at DESC, id DESC LIMIT ' . max(1, $limit);

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $rows[] = [
                'id' => (int)$row['id'],
                'user_id' => (int)$row['user_id'],
                'user_name' => $row['user_name'] !== null ? (string)$row['user_name'] : null,
                'text' => (string)$row['text'],
                'resolved' => (int)$row['resolved'] === 1,
                'created_at' => (string)$row['created_at'],
            ];
        }
        return $rows;
    }

    /** @return array{total:int,open:int,resolved:int} */
    public function counts(?string $since = null): array
    {
        $sql = 'SELECT COUNT(*) AS total,
                       COALESCE(SUM(CASE WHEN resolved = 0 THEN 1 ELSE 0 END), 0) AS open_count,
                       COALESCE(SUM(CASE WHEN resolved = 1 THEN 1 ELSE 0 END), 0) AS resolved_count
                FROM feedback';
        $params = [];
        if ($since !== null) {
            $sql .= ' WHERE created_at >= ?';
            $params[] = $since;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'total' => (int)($row['total'] ?? 0),
            'open' => (int)($row['open_count'] ?? 0),
            'resolved' => (int)($row['resolved_count'] ?? 0),
        ];
    }

    public function setResolved(int $id, bool $resolved): bool
    {
        if ($id <= 0) {
            return false;
        }
        $check = $this->pdo->prepare('SELECT 1 FROM feedback WHERE id = ?');
        $check->execute([$id]);
        if ($check->fetchColumn() === false) {
            return false;
        }
        $stmt = $this->pdo->prepare('UPDATE feedback SET resolved = ? WHERE id = ?');
        $stmt->execute([$resolved ? 1 : 0, $id]);
        return true;
    }

    /** @return list<array{text:string,created_at:string}> */
    private function recentByUser(int $userId, int $now): array
    {
        $since = date('Y-m-d H:i:s', $now - 86400);
        $stmt = $this->pdo->prepare(
            'SELECT text, created_at FROM feedback WHERE user_id = ? AND created_at >= ? ORDER BY created_at DESC, id DESC'
        );
        $stmt->execute([$userId, $since]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
