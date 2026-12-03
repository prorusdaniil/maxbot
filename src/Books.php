<?php
declare(strict_types=1);

/** Ответ API книг не содержит ожидаемых данных. */
class BookApiError extends RuntimeException
{
}

/** Клиент API книг: список книг, параграф, пересказ/ответы/тезисы, случайный факт. */
class Books
{
    /** Каждая функция обслуживается отдельным эндпоинтом; ответ: {"<endpoint>": текст | [строки]}. */
    public const FEATURES = [
        'summary' => [
            'endpoint' => 'summary',
            'list' => false,
            'missing' => 'Для этого параграфа пока нет пересказа.',
        ],
        'answers' => [
            'endpoint' => 'answers',
            'list' => true,
            'missing' => 'Для этого параграфа пока нет ответов на вопросы.',
        ],
        'theses' => [
            'endpoint' => 'main_points',
            'list' => true,
            'missing' => 'Для этого параграфа пока нет тезисов.',
        ],
    ];

    private const BOOKS_CACHE_TTL = 3600;
    private const TOPIC_MAX_DISTANCE_RATIO = 0.4;

    public function __construct(
        private readonly string $bookApiUrl,
        private readonly string $booksApiUrl,
        private readonly string $randomFactApiUrl
    ) {
    }

    /**
     * Базовый URL собственного сайта: APP_URL из .env, иначе по текущему HTTP-запросу
     * (вебхук уже проверен секретом). Вне HTTP и без APP_URL возвращает null.
     */
    public static function appBaseUrl(): ?string
    {
        $configured = env('APP_URL');
        if ($configured !== null && $configured !== '') {
            return rtrim($configured, '/');
        }
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '' || !preg_match('/^[A-Za-z0-9.-]+(:\d{1,5})?$/', $host)) {
            return null;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
        return ($https ? 'https' : 'http') . '://' . $host . $dir;
    }

    public static function fromEnv(): self
    {
        $base = self::appBaseUrl();
        if ($base !== null) {
            $defaults = [$base . '/api.php', $base . '/api.php/books', $base . '/api.php/random-fact'];
        } else {
            $defaults = [
                'https://counters.goweb.kz/book-parser/api.php',
                'https://counters.goweb.kz/book-parser/api/books',
                'https://counters.goweb.kz/book-parser/api/random-fact',
            ];
        }
        return new self(
            rtrim(env('BOOK_API_URL', $defaults[0]), '/'),
            env('BOOKS_API_URL', $defaults[1]),
            env('RANDOM_FACT_API_URL', $defaults[2])
        );
    }

    /**
     * Список книг [bookId => название]; кэшируется в файле, при сбое отдаётся устаревший кэш.
     *
     * @return array<int,string>
     * @throws HttpException|BookApiError
     */
    public function fetchBooks(): array
    {
        $data = $this->cached(
            'maxbot_books_v2_' . md5($this->booksApiUrl),
            fn() => self::parseBooks(httpGetJson($this->booksApiUrl))
        );
        return self::intKeys($data);
    }

    /**
     * Список параграфов книги [paragraphId => название]; кэшируется в файле.
     *
     * @return array<int,string>
     * @throws HttpException|BookApiError
     */
    public function fetchParagraphTitles(int $bookId): array
    {
        $byBook = $this->cached(
            'maxbot_titles_' . md5($this->bookApiUrl),
            fn() => self::parseParagraphTitles(httpGetJson($this->bookApiUrl))
        );
        return isset($byBook[$bookId]) && is_array($byBook[$bookId]) ? self::intKeys($byBook[$bookId]) : [];
    }

    /**
     * Читает данные из файлового кэша, при истечении TTL обновляет через $loader;
     * при ошибке API возвращает устаревший кэш, если он есть.
     *
     * @param callable():array $loader
     */
    /** Сбрасывает файловый кэш списков книг/параграфов (после правок из дашборда). */
    public static function clearCache(): void
    {
        foreach (['maxbot_books_v2_*.json', 'maxbot_titles_*.json'] as $mask) {
            foreach (glob(sys_get_temp_dir() . '/' . $mask) ?: [] as $file) {
                @unlink($file);
            }
        }
    }

    private function cached(string $cacheKey, callable $loader): array
    {
        $cacheFile = sys_get_temp_dir() . '/' . $cacheKey . '.json';
        $cached = null;
        if (is_readable($cacheFile)) {
            $decoded = json_decode((string)file_get_contents($cacheFile), true);
            if (is_array($decoded) && isset($decoded['time'], $decoded['data']) && is_array($decoded['data'])) {
                $cached = $decoded;
            }
        }
        if ($cached !== null && time() - (int)$cached['time'] < self::BOOKS_CACHE_TTL) {
            return $cached['data'];
        }

        try {
            $data = $loader();
        } catch (HttpException | BookApiError $e) {
            if ($cached === null) {
                throw $e;
            }
            logException("Не удалось обновить кэш ($cacheKey), используется устаревший кэш", $e);
            return $cached['data'];
        }

        if ($data !== []) {
            @file_put_contents($cacheFile, json_encode(['time' => time(), 'data' => $data], JSON_UNESCAPED_UNICODE), LOCK_EX);
        }
        return $data;
    }

    /**
     * Название и объединённый текст всех частей параграфа.
     *
     * @return array{0:string,1:string}
     * @throws HttpException|BookApiError
     */
    public function fetchParagraph(int $bookId, int $paragraphId): array
    {
        $data = httpGetJson($this->bookApiUrl, ['bookId' => $bookId, 'paragraphId' => $paragraphId]);
        return self::parseParagraph($data);
    }

    /**
     * Пересказ, ответы или тезисы; если данных нет — пояснение.
     *
     * @throws HttpException|BookApiError
     */
    public function fetchFeatureText(int $bookId, int $paragraphId, string $feature): string
    {
        $spec = self::FEATURES[$feature];
        try {
            $data = httpGetJson(
                $this->bookApiUrl . '/' . $spec['endpoint'],
                ['bookId' => $bookId, 'paragraphId' => $paragraphId]
            );
        } catch (HttpException $e) {
            if ($e->status === 404) {
                return $spec['missing'];
            }
            throw $e;
        }
        return self::parseFeatureText($data, $spec['endpoint'], $spec['list']) ?? $spec['missing'];
    }

    /** @throws HttpException|BookApiError */
    public function fetchRandomFact(): string
    {
        [$name, $fact] = self::parseRandomFact(httpGetJson($this->randomFactApiUrl));
        return "Случайный факт о $name:\n$fact";
    }

    /** @return array<int,string> */
    private static function intKeys(array $books): array
    {
        $result = [];
        foreach ($books as $id => $title) {
            $result[(int)$id] = (string)$title;
        }
        return $result;
    }

    /** @return array{0:string,1:string} */
    public static function parseParagraph(mixed $data): array
    {
        if (!is_array($data)) {
            throw new BookApiError('API вернуло ответ не в формате JSON-объекта');
        }
        $title = $data['title'] ?? null;
        $parts = $data['parts'] ?? null;
        if (!is_string($title) || trim($title) === '') {
            throw new BookApiError('В ответе API отсутствует название параграфа');
        }
        if (!is_array($parts)) {
            throw new BookApiError('В ответе API отсутствует список частей параграфа');
        }

        $texts = [];
        foreach ($parts as $part) {
            if (!is_array($part) || !isset($part['text']) || !is_string($part['text'])) {
                throw new BookApiError('Одна из частей параграфа имеет неверный формат');
            }
            if (trim($part['text']) !== '') {
                $texts[] = trim($part['text']);
            }
        }
        $paragraphText = implode("\n\n", $texts);
        if ($paragraphText === '') {
            throw new BookApiError('В ответе API нет текста параграфа');
        }
        return [trim($title), $paragraphText];
    }

    /**
     * Разбирает список книг API: [{"bookId": 3, "title": "..."}].
     *
     * @return array<int,string>
     */
    public static function parseBooks(mixed $data): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            throw new BookApiError('Каталог API вернул не список');
        }
        $books = [];
        foreach ($data as $item) {
            if (
                is_array($item)
                && isset($item['bookId'], $item['title'])
                && is_int($item['bookId'])
                && is_string($item['title'])
                && trim($item['title']) !== ''
            ) {
                $books[$item['bookId']] = trim($item['title']);
            }
        }
        if (!$books) {
            throw new BookApiError('В каталоге API нет книг');
        }
        return $books;
    }

    /** Достаёт текст (summary) или нумерованный список (main_points, answers); пусто -> null. */
    public static function parseFeatureText(mixed $data, string $field, bool $isList): ?string
    {
        if (!is_array($data)) {
            throw new BookApiError('API вернуло ответ не в формате JSON-объекта');
        }
        $value = $data[$field] ?? null;
        if ($value === null) {
            return null;
        }

        if (!$isList) {
            if (!is_string($value)) {
                throw new BookApiError("Поле $field должно быть строкой");
            }
            return trim($value) === '' ? null : trim($value);
        }

        if (!is_array($value) || !array_is_list($value) || array_filter($value, fn($item) => !is_string($item))) {
            throw new BookApiError("Поле $field должно быть массивом строк");
        }
        $items = array_values(array_filter(array_map('trim', $value), fn($item) => $item !== ''));
        if (!$items) {
            return null;
        }
        $lines = [];
        foreach ($items as $index => $item) {
            $lines[] = ($index + 1) . ". $item";
        }
        return implode("\n\n", $lines);
    }

    /** @return array{0:string,1:string} */
    public static function parseRandomFact(mixed $data): array
    {
        if (!is_array($data)) {
            throw new BookApiError('API вернуло ответ не в формате JSON-объекта');
        }
        $name = $data['name'] ?? null;
        $fact = $data['fact'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            throw new BookApiError('В ответе API отсутствует имя');
        }
        if (!is_string($fact) || trim($fact) === '') {
            throw new BookApiError('В ответе API отсутствует факт');
        }
        return [trim($name), trim($fact)];
    }

    /**
     * Разбирает список параграфов API: [{"bookId": 3, "paragraphId": 1, "title": "..."}].
     *
     * @return array<int,array<int,string>>
     */
    public static function parseParagraphTitles(mixed $data): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            throw new BookApiError('API вернуло не список параграфов');
        }
        $byBook = [];
        foreach ($data as $item) {
            if (!is_array($item) || !isset($item['bookId'], $item['paragraphId'], $item['title'])) {
                continue;
            }
            $bookId = self::parsePositiveInt($item['bookId']);
            $paragraphId = self::parsePositiveInt($item['paragraphId']);
            if ($bookId === null || $paragraphId === null || !is_string($item['title'])) {
                continue;
            }
            $title = trim($item['title']);
            if ($title !== '') {
                $byBook[$bookId][$paragraphId] = $title;
            }
        }
        return $byBook;
    }

    private static function parsePositiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (is_string($value) && ctype_digit($value)) {
            $int = (int)$value;
            return $int > 0 ? $int : null;
        }
        return null;
    }

    /** Ищет наиболее подходящий параграф по теме алгоритмом Левенштейна (без LLM). @param array<int,string> $titles */
    public static function findParagraphByTopic(array $titles, string $query): ?int
    {
        $q = self::normalizeTopic($query);
        if ($q === '' || mb_strlen($q, 'UTF-8') < 2) {
            return null;
        }
        $qWords = explode(' ', $q);

        $bestId = null;
        $bestScore = INF;
        $bestFullDist = PHP_INT_MAX;

        foreach ($titles as $paragraphId => $rawTitle) {
            $t = self::normalizeTopic((string)$rawTitle);
            if ($t === '') {
                continue;
            }
            $fullDist = self::mbLevenshtein($q, $t);
            $fullMax = max(mb_strlen($q, 'UTF-8'), mb_strlen($t, 'UTF-8'));
            $fullRatio = $fullDist / $fullMax;

            $tWords = explode(' ', $t);
            $wordDistSum = 0;
            $wordMaxSum = 0;
            foreach ($qWords as $qw) {
                $minDist = PHP_INT_MAX;
                $minMax = 1;
                foreach ($tWords as $tw) {
                    $d = self::mbLevenshtein($qw, $tw);
                    $m = max(mb_strlen($qw, 'UTF-8'), mb_strlen($tw, 'UTF-8'));
                    if ($d < $minDist || ($d === $minDist && $m < $minMax)) {
                        $minDist = $d;
                        $minMax = $m;
                    }
                }
                $wordDistSum += $minDist;
                $wordMaxSum += $minMax;
            }
            $score = min($fullRatio, $wordDistSum / $wordMaxSum);

            if ($score > self::TOPIC_MAX_DISTANCE_RATIO) {
                continue;
            }
            $id = (int)$paragraphId;
            if (
                $bestId === null
                || $score < $bestScore - 1e-9
                || (abs($score - $bestScore) <= 1e-9 && ($fullDist < $bestFullDist || ($fullDist === $bestFullDist && $id < $bestId)))
            ) {
                $bestId = $id;
                $bestScore = $score;
                $bestFullDist = $fullDist;
            }
        }

        return $bestId;
    }

    /** Приводит тему или заголовок параграфа к нормализованному виду для сравнения. */
    public static function normalizeTopic(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');
        $text = str_replace('ё', 'е', $text);
        // Убираем префикс номера параграфа вроде «§ 11-12. », чтобы он не мешал поиску по теме.
        $text = preg_replace('/^\s*(?:§\s*\d+(?:\s*[-–—]\s*\d+)?[.)\s]*|\d+(?:\s*[-–—]\s*\d+)?[.)]\s*)/u', '', $text) ?? $text;
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text) ?? $text;
        return trim($text);
    }

    /** Расстояние Левенштейна по символам UTF-8 (встроенный levenshtein() в PHP считает байты). */
    public static function mbLevenshtein(string $a, string $b): int
    {
        if ($a === $b) {
            return 0;
        }
        $charsA = mb_str_split($a, 1, 'UTF-8');
        $charsB = mb_str_split($b, 1, 'UTF-8');
        $lenA = count($charsA);
        $lenB = count($charsB);
        if ($lenA === 0) {
            return $lenB;
        }
        if ($lenB === 0) {
            return $lenA;
        }
        if ($lenA < $lenB) {
            [$charsA, $charsB, $lenA, $lenB] = [$charsB, $charsA, $lenB, $lenA];
        }

        $prev = range(0, $lenB);
        for ($i = 1; $i <= $lenA; $i++) {
            $curr = [$i];
            $chA = $charsA[$i - 1];
            for ($j = 1; $j <= $lenB; $j++) {
                $cost = $chA === $charsB[$j - 1] ? 0 : 1;
                $curr[$j] = min(
                    $prev[$j] + 1,
                    $curr[$j - 1] + 1,
                    $prev[$j - 1] + $cost
                );
            }
            $prev = $curr;
        }
        return $prev[$lenB];
    }
}
