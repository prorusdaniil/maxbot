<?php
declare(strict_types=1);

class MaxApiException extends RuntimeException
{
}

/** Тонкий клиент MAX Bot API (https://platform-api2.max.ru). */
class MaxApi
{
    public function __construct(
        private readonly string $token,
        private readonly string $baseUrl = 'https://platform-api2.max.ru',
        private readonly ?string $caBundle = null
    ) {
    }

    public static function fromEnv(): self
    {
        $token = env('MAX_BOT_TOKEN');
        if ($token === null) {
            throw new RuntimeException('Не задан MAX_BOT_TOKEN');
        }
        return new self($token, rtrim(env('MAX_API_URL', 'https://platform-api2.max.ru'), '/'), russianCaBundle());
    }

    public function request(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $url = $this->baseUrl . $path . ($query ? '?' . http_build_query($query) : '');
        $headers = ['Authorization: ' . $this->token, 'Content-Type: application/json'];
        $json = $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        try {
            [$status, $response] = httpRequest($method, $url, $headers, $json, 20.0, $this->caBundle);
        } catch (HttpException $e) {
            throw new MaxApiException("MAX API $method $path: " . $e->getMessage(), 0, $e);
        }
        if ($status < 200 || $status >= 300) {
            throw new MaxApiException("MAX API $method $path вернул HTTP $status: " . mb_substr($response, 0, 300));
        }
        $data = json_decode($response, true);
        return is_array($data) ? $data : [];
    }

    public function sendMessage(int $chatId, string $text, ?array $keyboard = null): void
    {
        $body = ['text' => $text];
        if ($keyboard !== null) {
            $body['attachments'] = [$keyboard];
        }
        $this->request('POST', '/messages', ['chat_id' => $chatId], $body);
    }

    /** Подтверждает нажатие кнопки всплывающим уведомлением. */
    public function answerCallback(string $callbackId, string $notification): void
    {
        $this->request('POST', '/answers', ['callback_id' => $callbackId], ['notification' => $notification]);
    }

    /** Меняет сообщение с кнопкой и заодно подтверждает callback; пустой $attachments убирает клавиатуру. */
    public function editCallbackMessage(string $callbackId, string $text, array $attachments): void
    {
        $this->request('POST', '/answers', ['callback_id' => $callbackId], [
            'message' => ['text' => $text, 'attachments' => $attachments],
        ]);
    }
}

/** Inline-клавиатуры бота. */
final class Keyboards
{
    /** Меню бота из config/menu.php. */
    public static function config(): array
    {
        static $config = null;
        return $config ??= require BOT_ROOT . '/config/menu.php';
    }

    private static function button(string $text, string $payload): array
    {
        return ['type' => 'callback', 'text' => $text, 'payload' => $payload];
    }

    /** @param list<list<array>> $rows */
    private static function keyboard(array $rows): array
    {
        return ['type' => 'inline_keyboard', 'payload' => ['buttons' => $rows]];
    }

    /** @param array<int,string> $books */
    public static function books(array $books): array
    {
        $rows = [];
        foreach (self::config()['start']['buttons'] as [$text, $payload]) {
            $rows[] = [self::button($text, $payload)];
        }
        foreach ($books as $bookId => $title) {
            $rows[] = [self::button($title, "book:$bookId")];
        }
        return self::keyboard($rows);
    }

    /** Кнопки экрана выбранной книги (поиск по теме). Пустой список — без клавиатуры. */
    public static function book(): ?array
    {
        $rows = [];
        foreach (self::config()['book']['buttons'] ?? [] as [$text, $payload]) {
            $rows[] = [self::button($text, $payload)];
        }
        return $rows === [] ? null : self::keyboard($rows);
    }

    public static function searchBack(): array
    {
        return self::keyboard([[self::button(...self::config()['search_back'])]]);
    }

    /** @param list<array{id:int,title:string}> $matches */
    public static function searchResults(array $matches): array
    {
        $rows = [];
        foreach ($matches as $match) {
            $rows[] = [self::button(self::paragraphLabel((int)$match['id'], (string)$match['title']), 'paragraph:' . $match['id'])];
        }
        $rows[] = [self::button(...self::config()['search_back'])];
        return self::keyboard($rows);
    }

    private static function paragraphLabel(int $id, string $title): string
    {
        $label = preg_replace('/\s+/u', ' ', $id . '. ' . $title) ?? ($id . '. ' . $title);
        if (mb_strlen($label) > 64) {
            $label = rtrim(mb_substr($label, 0, 63)) . '…';
        }
        return $label;
    }

    public static function menu(): array
    {
        $rows = [];
        foreach (self::config()['paragraph']['buttons'] as [$text, $payload]) {
            $rows[] = [self::button($text, $payload)];
        }
        return self::keyboard($rows);
    }

    public static function backToMenu(): array
    {
        return self::keyboard([[self::button(...self::config()['back'])]]);
    }

    public static function quiz(Quiz $quiz): array
    {
        $row = [];
        foreach (array_keys($quiz->options) as $index) {
            $mark = in_array($index, $quiz->selected, true) ? '☑' : '☐';
            $row[] = self::button($mark . ' ' . ($index + 1), "quiz:toggle:$index");
        }
        return self::keyboard([$row, [self::button(...self::config()['quiz_check'])]]);
    }
}
