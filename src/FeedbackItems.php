<?php
declare(strict_types=1);

/**
 * Обратная связь: запросы фич и баги (feedback_items) с весом = числу уникальных голосов,
 * сырые тексты пользователей (feedback_inbox, их потом пакетно разбирает LLM), мнения ±1 и антиспам.
 */
final class FeedbackItems
{
    public const MIN_LENGTH = 5;
    public const MAX_LENGTH = 2000;
    public const MIN_LETTERS = 3;
    /** Сколько необработанных текстов одного пользователя может ждать классификации. */
    public const MAX_PENDING = 5;
    public const TOP_COUNT = 5;
    public const RANDOM_COUNT = 2;
    public const KINDS = ['feature', 'bug'];

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $dailyLimit = 5,
        private readonly int $cooldownSeconds = 30
    ) {
    }

    public static function fromEnv(): self
    {
        return new self(
            db(),
            max(1, (int)env('FEEDBACK_DAILY_LIMIT', '5')),
            max(0, (int)env('FEEDBACK_COOLDOWN', '30'))
        );
    }

    /** Проверяет текст; возвращает текст ошибки или null, если всё корректно. */
    public static function validateText(string $text): ?string
    {
        $trimmed = trim($text);
        $length = mb_strlen($trimmed, 'UTF-8');
        if ($length < self::MIN_LENGTH) {
            return 'Сообщение слишком короткое. Напиши хотя бы 5 символов.';
        }
        if ($length > self::MAX_LENGTH) {
            return 'Сообщение слишком длинное (максимум 2000 символов). Сократи текст и отправь снова.';
        }
        if (preg_match_all('/\p{L}/u', $trimmed) < self::MIN_LETTERS) {
            return 'Пожалуйста, напиши осмысленный текст.';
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

    // --- Антиспам ---

    /**
     * Общий лимит действий пользователя (голос, новый текст, мнение): кулдаун и N в сутки.
     * Голоса, проставленные классификатором (inbox_id не NULL), в лимит не входят.
     */
    public function checkRateLimit(int $userId, ?int $now = null): ?string
    {
        $now ??= time();
        $since = date('Y-m-d H:i:s', $now - 86400);
        $times = [];
        foreach ([
            'SELECT created_at FROM feedback_votes WHERE user_id = ? AND inbox_id IS NULL AND created_at >= ?',
            'SELECT created_at FROM feedback_inbox WHERE user_id = ? AND created_at >= ?',
            'SELECT created_at FROM feedback_opinions WHERE user_id = ? AND created_at >= ?',
        ] as $sql) {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$userId, $since]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $createdAt) {
                $ts = strtotime((string)$createdAt);
                if ($ts !== false) {
                    $times[] = $ts;
                }
            }
        }

        if (count($times) >= $this->dailyLimit) {
            return 'Достигнут дневной лимит обращений (максимум ' . $this->dailyLimit . ' в сутки). Попробуй завтра.';
        }
        if ($times !== [] && ($now - max($times)) < $this->cooldownSeconds) {
            $wait = max(1, $this->cooldownSeconds - ($now - max($times)));
            return "Слишком часто. Подожди {$wait} сек. и попробуй снова.";
        }
        return null;
    }

    // --- Приём от пользователей ---

    /**
     * Список для голосования: топ открытых по весу (кроме тех, за которые пользователь уже голосовал)
     * плюс несколько случайных менее популярных, чтобы свежие запросы тоже получали голоса.
     *
     * @return list<array{id:int,title:string,weight:int}>
     */
    public function listForVoting(string $kind, int $userId): array
    {
        if (!in_array($kind, self::KINDS, true)) {
            return [];
        }
        $base = 'SELECT id, title, weight FROM feedback_items
                 WHERE kind = ? AND status = \'open\'
                   AND id NOT IN (SELECT item_id FROM feedback_votes WHERE user_id = ?)';
        $top = $this->pdo->prepare($base . ' ORDER BY weight DESC, id ASC LIMIT ' . self::TOP_COUNT);
        $top->execute([$kind, $userId]);
        $result = $top->fetchAll(PDO::FETCH_ASSOC);

        $topIds = array_map(fn($r) => (int)$r['id'], $result);
        $rest = $this->pdo->prepare($base . ' ORDER BY id DESC LIMIT 30');
        $rest->execute([$kind, $userId]);
        $pool = array_values(array_filter(
            $rest->fetchAll(PDO::FETCH_ASSOC),
            fn($r) => !in_array((int)$r['id'], $topIds, true)
        ));
        shuffle($pool);
        foreach (array_slice($pool, 0, self::RANDOM_COUNT) as $row) {
            $result[] = $row;
        }

        return array_map(fn($r) => [
            'id' => (int)$r['id'],
            'title' => (string)$r['title'],
            'weight' => (int)$r['weight'],
        ], $result);
    }

    /**
     * Голос за существующую запись.
     *
     * @return array{ok:bool,error:?string,title:?string}
     */
    public function vote(int $itemId, int $userId, ?int $now = null): array
    {
        $now ??= time();
        $stmt = $this->pdo->prepare('SELECT title, status FROM feedback_items WHERE id = ?');
        $stmt->execute([$itemId]);
        $item = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$item || $item['status'] !== 'open') {
            return ['ok' => false, 'error' => 'Эта запись уже закрыта или не найдена.', 'title' => null];
        }
        $title = (string)$item['title'];

        $exists = $this->pdo->prepare('SELECT 1 FROM feedback_votes WHERE item_id = ? AND user_id = ?');
        $exists->execute([$itemId, $userId]);
        if ($exists->fetchColumn() !== false) {
            return ['ok' => false, 'error' => 'Ты уже голосовал за это.', 'title' => $title];
        }

        $rateError = $this->checkRateLimit($userId, $now);
        if ($rateError !== null) {
            return ['ok' => false, 'error' => $rateError, 'title' => $title];
        }

        try {
            $this->pdo->prepare('INSERT INTO feedback_votes (item_id, user_id, inbox_id, created_at) VALUES (?, ?, NULL, ?)')
                ->execute([$itemId, $userId, date('Y-m-d H:i:s', $now)]);
        } catch (PDOException) {
            // Гонка двух одинаковых голосов: PRIMARY KEY (item_id, user_id) уже занят.
            return ['ok' => false, 'error' => 'Ты уже голосовал за это.', 'title' => $title];
        }
        $this->recountWeight($itemId, $now);
        return ['ok' => true, 'error' => null, 'title' => $title];
    }

    /**
     * Новый текст в очередь на классификацию (без вызова LLM).
     *
     * @return array{ok:bool,error:?string,retryable:bool}
     */
    public function submitText(int $userId, ?string $userName, string $kind, string $text, ?int $now = null): array
    {
        $now ??= time();
        if (!in_array($kind, self::KINDS, true)) {
            return ['ok' => false, 'error' => 'Неизвестный тип обращения.', 'retryable' => false];
        }
        $textError = self::validateText($text);
        if ($textError !== null) {
            return ['ok' => false, 'error' => $textError, 'retryable' => true];
        }
        $rateError = $this->checkRateLimit($userId, $now);
        if ($rateError !== null) {
            return ['ok' => false, 'error' => $rateError, 'retryable' => false];
        }

        $pending = $this->pdo->prepare('SELECT text FROM feedback_inbox WHERE user_id = ? AND processed = 0');
        $pending->execute([$userId]);
        $pendingTexts = $pending->fetchAll(PDO::FETCH_COLUMN);
        if (count($pendingTexts) >= self::MAX_PENDING) {
            return ['ok' => false, 'error' => 'У тебя уже много необработанных сообщений. Подожди, пока их разберут.', 'retryable' => false];
        }

        $normalized = self::normalizeText($text);
        $recent = $this->pdo->prepare('SELECT text FROM feedback_inbox WHERE user_id = ? AND created_at >= ?');
        $recent->execute([$userId, date('Y-m-d H:i:s', $now - 86400)]);
        foreach ($recent->fetchAll(PDO::FETCH_COLUMN) as $old) {
            if (self::normalizeText((string)$old) === $normalized) {
                return ['ok' => false, 'error' => 'Такое сообщение ты уже отправлял. Напиши другое или нажми «Отмена».', 'retryable' => true];
            }
        }

        $cleanName = $userName !== null && trim($userName) !== ''
            ? mb_substr(trim($userName), 0, 255, 'UTF-8')
            : null;
        $this->pdo->prepare(
            'INSERT INTO feedback_inbox (user_id, user_name, kind, text, processed, attempts, created_at) VALUES (?, ?, ?, ?, 0, 0, ?)'
        )->execute([$userId, $cleanName, $kind, trim($text), date('Y-m-d H:i:s', $now)]);

        return ['ok' => true, 'error' => null, 'retryable' => false];
    }

    /** @return array{ok:bool,error:?string} */
    public function addOpinion(int $userId, int $rating, ?int $now = null): array
    {
        $now ??= time();
        if ($rating !== 1 && $rating !== -1) {
            return ['ok' => false, 'error' => 'Неверная оценка.'];
        }
        $rateError = $this->checkRateLimit($userId, $now);
        if ($rateError !== null) {
            return ['ok' => false, 'error' => $rateError];
        }
        $this->pdo->prepare('INSERT INTO feedback_opinions (user_id, rating, created_at) VALUES (?, ?, ?)')
            ->execute([$userId, $rating, date('Y-m-d H:i:s', $now)]);
        return ['ok' => true, 'error' => null];
    }

    // --- Классификатор: разбор очереди ---

    /**
     * Необработанные тексты, не более $limit, самые старые первыми.
     *
     * @return list<array{id:int,user_id:int,kind:string,text:string,attempts:int}>
     */
    public function pendingInbox(int $limit): array
    {
        $stmt = $this->pdo->query(
            'SELECT id, user_id, kind, text, attempts FROM feedback_inbox WHERE processed = 0 ORDER BY id ASC LIMIT ' . max(1, $limit)
        );
        return array_map(fn($r) => [
            'id' => (int)$r['id'],
            'user_id' => (int)$r['user_id'],
            'kind' => (string)$r['kind'],
            'text' => (string)$r['text'],
            'attempts' => (int)$r['attempts'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Открытые записи — кандидаты для слияния дубликатов.
     *
     * @return list<array{id:int,kind:string,title:string}>
     */
    public function openItems(?string $kind, int $limit = 100): array
    {
        $sql = 'SELECT id, kind, title FROM feedback_items WHERE status IN (\'open\', \'in_progress\')';
        $params = [];
        if ($kind !== null) {
            $sql .= ' AND kind = ?';
            $params[] = $kind;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY weight DESC, id ASC LIMIT ' . max(1, $limit));
        $stmt->execute($params);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'kind' => (string)$r['kind'], 'title' => (string)$r['title']],
            $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    public function createItem(string $kind, string $title, string $description, ?int $now = null): int
    {
        $at = date('Y-m-d H:i:s', $now ?? time());
        $this->pdo->prepare(
            'INSERT INTO feedback_items (kind, title, description, weight, status, created_at, updated_at) VALUES (?, ?, ?, 0, \'open\', ?, ?)'
        )->execute([$kind, mb_substr($title, 0, 255, 'UTF-8'), $description, $at, $at]);
        return (int)$this->pdo->lastInsertId();
    }

    public function itemExists(int $itemId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM feedback_items WHERE id = ?');
        $stmt->execute([$itemId]);
        return $stmt->fetchColumn() !== false;
    }

    /** Привязывает текст к записи: голос автора (если не голосовал) и пометка processed. */
    public function attachInbox(int $inboxId, int $itemId, ?int $now = null): void
    {
        $now ??= time();
        $at = date('Y-m-d H:i:s', $now);
        $this->pdo->beginTransaction();
        try {
            $row = $this->pdo->prepare('SELECT user_id FROM feedback_inbox WHERE id = ?');
            $row->execute([$inboxId]);
            $userId = $row->fetchColumn();
            if ($userId !== false) {
                $has = $this->pdo->prepare('SELECT 1 FROM feedback_votes WHERE item_id = ? AND user_id = ?');
                $has->execute([$itemId, (int)$userId]);
                if ($has->fetchColumn() === false) {
                    $this->pdo->prepare('INSERT INTO feedback_votes (item_id, user_id, inbox_id, created_at) VALUES (?, ?, ?, ?)')
                        ->execute([$itemId, (int)$userId, $inboxId, $at]);
                }
            }
            $this->pdo->prepare('UPDATE feedback_inbox SET processed = 1, item_id = ?, processed_at = ? WHERE id = ?')
                ->execute([$itemId, $at, $inboxId]);
            $this->recountWeight($itemId, $now);
            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Помечает текст обработанным без записи (спам, мнение, исчерпаны попытки). */
    public function markInboxProcessed(int $inboxId, ?int $now = null): void
    {
        $this->pdo->prepare('UPDATE feedback_inbox SET processed = 1, processed_at = ? WHERE id = ?')
            ->execute([date('Y-m-d H:i:s', $now ?? time()), $inboxId]);
    }

    /** Мнение из конвертированного старого отзыва: сохраняется с датой отзыва, лимитов не касается. */
    public function addOpinionFromInbox(int $inboxId, int $rating, ?int $now = null): void
    {
        $row = $this->pdo->prepare('SELECT user_id, created_at FROM feedback_inbox WHERE id = ?');
        $row->execute([$inboxId]);
        $data = $row->fetch(PDO::FETCH_ASSOC);
        if ($data) {
            // Дата в прошлом: мнение не должно съедать суточный лимит пользователя.
            $this->pdo->prepare('INSERT INTO feedback_opinions (user_id, rating, created_at) VALUES (?, ?, ?)')
                ->execute([(int)$data['user_id'], $rating, (string)$data['created_at']]);
        }
        $this->markInboxProcessed($inboxId, $now);
    }

    public function setInboxKind(int $inboxId, string $kind): void
    {
        $this->pdo->prepare('UPDATE feedback_inbox SET kind = ? WHERE id = ?')->execute([$kind, $inboxId]);
    }

    public function bumpAttempts(int $inboxId): int
    {
        $this->pdo->prepare('UPDATE feedback_inbox SET attempts = attempts + 1 WHERE id = ?')->execute([$inboxId]);
        $stmt = $this->pdo->prepare('SELECT attempts FROM feedback_inbox WHERE id = ?');
        $stmt->execute([$inboxId]);
        return (int)$stmt->fetchColumn();
    }

    // --- API для агента ---

    /**
     * Самая популярная открытая запись; с $claim переводится в in_progress.
     *
     * @return array{id:int,kind:string,title:string,description:string,weight:int,created_at:string}|null
     */
    public function top(?string $kind = null, bool $claim = false, ?int $now = null): ?array
    {
        $sql = 'SELECT id, kind, title, description, weight, created_at FROM feedback_items WHERE status = \'open\'';
        $params = [];
        if ($kind !== null) {
            $sql .= ' AND kind = ?';
            $params[] = $kind;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY weight DESC, id ASC LIMIT 1');
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        if ($claim) {
            $this->pdo->prepare('UPDATE feedback_items SET status = \'in_progress\', updated_at = ? WHERE id = ? AND status = \'open\'')
                ->execute([date('Y-m-d H:i:s', $now ?? time()), (int)$row['id']]);
        }
        return [
            'id' => (int)$row['id'],
            'kind' => (string)$row['kind'],
            'title' => (string)$row['title'],
            'description' => (string)$row['description'],
            'weight' => (int)$row['weight'],
            'created_at' => (string)$row['created_at'],
        ];
    }

    /** Закрывает запись после merge PR; повторный вызов безопасен. Возвращает false, если записи нет. */
    public function close(int $itemId, ?string $prUrl = null, ?int $now = null): bool
    {
        if (!$this->itemExists($itemId)) {
            return false;
        }
        $at = date('Y-m-d H:i:s', $now ?? time());
        $this->pdo->prepare(
            'UPDATE feedback_items SET status = \'closed\', pr_url = COALESCE(?, pr_url), updated_at = ?, closed_at = COALESCE(closed_at, ?) WHERE id = ?'
        )->execute([$prUrl !== null ? mb_substr($prUrl, 0, 500, 'UTF-8') : null, $at, $at, $itemId]);
        return true;
    }

    // --- Дашборд ---

    /** @return list<array<string,mixed>> */
    public function listItems(string $status = 'all', int $limit = 200): array
    {
        $sql = 'SELECT id, kind, title, description, weight, status, pr_url, created_at, closed_at FROM feedback_items';
        $params = [];
        if (in_array($status, ['open', 'in_progress', 'closed', 'rejected'], true)) {
            $sql .= ' WHERE status = ?';
            $params[] = $status;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY weight DESC, id DESC LIMIT ' . max(1, $limit));
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    public function listInbox(bool $onlyPending, int $limit = 100): array
    {
        $sql = 'SELECT id, user_id, user_name, kind, text, processed, item_id, attempts, created_at FROM feedback_inbox'
            . ($onlyPending ? ' WHERE processed = 0' : '') . ' ORDER BY id DESC LIMIT ' . max(1, $limit);
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{positive:int,negative:int,total:int,pending:int} */
    public function summary(): array
    {
        $op = $this->pdo->query(
            'SELECT COALESCE(SUM(CASE WHEN rating > 0 THEN 1 ELSE 0 END), 0) AS pos,
                    COALESCE(SUM(CASE WHEN rating < 0 THEN 1 ELSE 0 END), 0) AS neg
             FROM feedback_opinions'
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        $pending = (int)$this->pdo->query('SELECT COUNT(*) FROM feedback_inbox WHERE processed = 0')->fetchColumn();
        $pos = (int)($op['pos'] ?? 0);
        $neg = (int)($op['neg'] ?? 0);
        return ['positive' => $pos, 'negative' => $neg, 'total' => $pos - $neg, 'pending' => $pending];
    }

    private function recountWeight(int $itemId, int $now): void
    {
        $this->pdo->prepare(
            'UPDATE feedback_items SET weight = (SELECT COUNT(*) FROM feedback_votes WHERE item_id = ?), updated_at = ? WHERE id = ?'
        )->execute([$itemId, date('Y-m-d H:i:s', $now), $itemId]);
    }
}
