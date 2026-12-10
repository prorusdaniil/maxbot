<?php
declare(strict_types=1);

/** Данные текущего диалога пользователя. */
final class UserContext
{
    /** @param 'choose_book'|'enter_paragraph'|'ready'|'discuss'|'feedback_feature'|'feedback_bug' $stage */
    public function __construct(
        public string $stage = 'choose_book',
        public ?int $bookId = null,
        public ?int $paragraphId = null,
        public ?Quiz $quiz = null,
        public string $discussDay = '',
        public int $discussCount = 0,
        public int $offTopicStreak = 0
    ) {
    }

    /** Новый диалог с сохранением дневной квоты обсуждений (иначе её можно сбросить через /start). */
    public static function restart(?self $previous, string $stage, ?int $bookId = null): self
    {
        $context = new self($stage, $bookId);
        if ($previous !== null) {
            $context->discussDay = $previous->discussDay;
            $context->discussCount = $previous->discussCount;
            $context->offTopicStreak = $previous->offTopicStreak;
        }
        return $context;
    }

    /** Сбрасывает счётчики, если наступил новый день. */
    public function rollDiscussDay(): void
    {
        $today = date('Y-m-d');
        if ($this->discussDay !== $today) {
            $this->discussDay = $today;
            $this->discussCount = 0;
            $this->offTopicStreak = 0;
        }
    }

    public function toArray(): array
    {
        return [
            'stage' => $this->stage,
            'book_id' => $this->bookId,
            'paragraph_id' => $this->paragraphId,
            'quiz' => $this->quiz?->toArray(),
            'discuss_day' => $this->discussDay,
            'discuss_count' => $this->discussCount,
            'off_topic_streak' => $this->offTopicStreak,
        ];
    }

    public static function fromArray(array $data): self
    {
        return new self(
            (string)($data['stage'] ?? 'choose_book'),
            isset($data['book_id']) ? (int)$data['book_id'] : null,
            isset($data['paragraph_id']) ? (int)$data['paragraph_id'] : null,
            isset($data['quiz']) && is_array($data['quiz']) ? Quiz::fromArray($data['quiz']) : null,
            (string)($data['discuss_day'] ?? ''),
            (int)($data['discuss_count'] ?? 0),
            (int)($data['off_topic_streak'] ?? 0)
        );
    }
}

/**
 * Состояние диалогов в таблице bot_sessions (PHP не хранит память между запросами).
 * Контекст загружается один раз за обновление, а flush() записывает изменения.
 */
final class Sessions
{
    /** @var array<int,?UserContext> */
    private array $loaded = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromEnv(): self
    {
        $pdo = db();
        return new self($pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    private function isMysql(): bool
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    }

    /** Не даёт двум обновлениям одного пользователя менять состояние одновременно. */
    public function lock(int $userId, int $timeoutSeconds = 60): bool
    {
        if (!$this->isMysql()) {
            return true;
        }
        $stmt = $this->pdo->prepare('SELECT GET_LOCK(?, ?)');
        $stmt->execute(["maxbot_user_$userId", $timeoutSeconds]);
        return (int)$stmt->fetchColumn() === 1;
    }

    public function unlock(int $userId): void
    {
        if ($this->isMysql()) {
            $this->pdo->prepare('SELECT RELEASE_LOCK(?)')->execute(["maxbot_user_$userId"]);
        }
    }

    public function get(int $userId): ?UserContext
    {
        if (array_key_exists($userId, $this->loaded)) {
            return $this->loaded[$userId];
        }
        $stmt = $this->pdo->prepare('SELECT data FROM bot_sessions WHERE user_id = ?');
        $stmt->execute([$userId]);
        $json = $stmt->fetchColumn();
        $data = $json === false ? null : json_decode((string)$json, true);
        return $this->loaded[$userId] = is_array($data) ? UserContext::fromArray($data) : null;
    }

    public function set(int $userId, UserContext $context): void
    {
        $this->loaded[$userId] = $context;
    }

    public function flush(): void
    {
        foreach ($this->loaded as $userId => $context) {
            if ($context === null) {
                continue;
            }
            $this->pdo->prepare('REPLACE INTO bot_sessions (user_id, data, updated_at) VALUES (?, ?, ?)')
                ->execute([$userId, json_encode($context->toArray(), JSON_UNESCAPED_UNICODE), time()]);
        }
    }
}
