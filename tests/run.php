<?php
declare(strict_types=1);

/**
 * Проверка логики бота без сети и MySQL: php tests/run.php
 * MAX API, API книг и LLM подменены, состояние хранится в SQLite в памяти.
 */

require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/AdminAuth.php';
require __DIR__ . '/../src/Migrator.php';
require __DIR__ . '/schema.php';
require __DIR__ . '/pdf_fixture.php';
require __DIR__ . '/../src/Pdf/PdfBookParser.php';
require __DIR__ . '/../src/Pdf/PurePhpSource.php';
require __DIR__ . '/../src/Pdf/ExternalToolSource.php';

putenv('BOT_LOG_FILE=' . sys_get_temp_dir() . '/maxbot_test.log');

$failures = 0;
function check(string $name, bool $condition, string $details = ''): void
{
    global $failures;
    echo ($condition ? '  ok   ' : '  FAIL ') . $name . ($condition || $details === '' ? '' : " — $details") . "\n";
    if (!$condition) {
        $failures++;
    }
}

class FakeApi extends MaxApi
{
    /** @var list<array{string,string,array,?array}> */
    public array $calls = [];

    public function __construct()
    {
        parent::__construct('test-token');
    }

    public function request(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $this->calls[] = [$method, $path, $query, $body];
        return [];
    }

    public function reset(): void
    {
        $this->calls = [];
    }

    /** @return list<array> тела отправленных сообщений */
    public function sent(): array
    {
        return array_values(array_map(fn($c) => $c[3], array_filter($this->calls, fn($c) => $c[1] === '/messages')));
    }

    public function lastText(): string
    {
        $sent = $this->sent();
        return $sent ? end($sent)['text'] : '';
    }
}

class FakeBooks extends Books
{
    public bool $fail = false;
    public bool $failTitles = false;
    public string $featureText = '';
    /** @var array<int,string>|null подмена списка параграфов книги */
    public ?array $titles = null;

    public function __construct()
    {
        parent::__construct('', '', '');
    }

    public function fetchBooks(): array
    {
        if ($this->fail) {
            throw new HttpException('HTTP 500', 500);
        }
        return [3 => 'История', 5 => 'Биология'];
    }

    /** @return array<int,string> */
    private function paragraphTitles(): array
    {
        return $this->titles ?? [
            1 => 'Древний Рим',
            7 => 'Параграф 7',
            11 => '§ 11-12. Внешняя политика Ивана Грозного',
            15 => 'Трёхпольная система земледелия',
        ];
    }

    public function fetchParagraphTitles(int $bookId): array
    {
        if ($this->failTitles) {
            throw new HttpException('HTTP 500', 500);
        }
        return $this->paragraphTitles();
    }

    public function fetchParagraph(int $bookId, int $paragraphId): array
    {
        if (!isset($this->paragraphTitles()[$paragraphId])) {
            throw new HttpException('HTTP 404', 404);
        }
        return ["Параграф $paragraphId", 'Текст параграфа.'];
    }

    public function fetchFeatureText(int $bookId, int $paragraphId, string $feature): string
    {
        return $this->featureText !== '' ? $this->featureText : "feature $feature $bookId/$paragraphId";
    }

    public function fetchRandomFact(): string
    {
        return 'Случайный факт о Ком-то:\nфакт';
    }
}

class FakeLlm implements LlmClient
{
    public string $reply = '';
    public array $requests = [];

    public function usage(): array
    {
        return ['input' => 0, 'cached' => 0, 'output' => 0];
    }

    public function complete(string $systemPrompt, string $userContent, ?int $maxTokens = null): string
    {
        $this->requests[] = [$systemPrompt, $userContent];
        return $this->reply;
    }
}

function message(int $user, string $text): array
{
    return [
        'update_type' => 'message_created',
        'message' => [
            'sender' => ['user_id' => $user, 'is_bot' => false],
            'recipient' => ['chat_id' => $user + 1000, 'chat_type' => 'dialog'],
            'body' => ['text' => $text],
        ],
    ];
}

function callback(int $user, string $payload): array
{
    return [
        'update_type' => 'message_callback',
        'callback' => ['callback_id' => "cb-$payload", 'payload' => $payload, 'user' => ['user_id' => $user]],
        'message' => ['recipient' => ['chat_id' => $user + 1000, 'chat_type' => 'dialog']],
    ];
}

function buttons(array $sentMessage): array
{
    $payloads = [];
    foreach ($sentMessage['attachments'][0]['payload']['buttons'] ?? [] as $row) {
        foreach ($row as $button) {
            $payloads[] = $button['payload'];
        }
    }
    return $payloads;
}

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$sessions = new Sessions($pdo);
createTestSchema($pdo);
$api = new FakeApi();
$books = new FakeBooks();
$llm = new FakeLlm();

// Каждое обновление обрабатывается новым объектом Bot и Sessions: состояние обязано жить в БД.
function run(array $update): void
{
    global $pdo, $api, $books, $llm;
    $bot = new Bot($api, $books, new Sessions($pdo), fn() => $llm);
    $bot->handleUpdate($update);
}

echo "Диалог\n";
$u = 42;
run(message($u, 'что-то'));
check('без /start просит выбрать книгу', str_contains($api->lastText(), '/start'));

$api->reset();
run(message($u, '/start@my_bot'));
$sent = $api->sent()[0];
check('/start@bot показывает книги', $sent['text'] === 'Привет! Выбери книгу:' && buttons($sent) === ['random_fact', 'feedback', 'book:3', 'book:5'], json_encode($sent));
check('сообщение уходит в нужный чат', $api->calls[0][2] === ['chat_id' => 1042]);

$api->reset();
run(['update_type' => 'bot_started', 'chat_id' => 1042, 'user' => ['user_id' => $u]]);
check('bot_started показывает книги', $api->lastText() === 'Привет! Выбери книгу:');

$api->reset();
run(callback($u, 'random_fact'));
check('random_fact: ack + факт', $api->calls[0][1] === '/answers' && str_starts_with($api->lastText(), 'Случайный факт'));

$api->reset();
run(callback($u, 'menu'));
check('меню без параграфа', str_contains($api->lastText(), 'Сначала загрузи параграф'));

$api->reset();
run(callback($u, 'book:999'));
check('неизвестная книга', str_contains($api->lastText(), 'недоступна'));
run(callback($u, 'book:abc'));
check('неверный id книги', str_contains($api->lastText(), 'Не удалось определить книгу'));

$api->reset();
run(callback($u, 'book:3'));
check('выбор книги', $api->lastText() === 'Выбрана книга «История». Введи параграф или тему:');

foreach (['0', '-5', '12345678901234', '11-0'] as $bad) {
    $api->reset();
    run(message($u, $bad));
    check("некорректный номер '$bad'", str_contains($api->lastText(), 'положительный номер'));
}

foreach (['а', '?!'] as $short) {
    $api->reset();
    run(message($u, $short));
    check("слишком короткая тема '$short'", str_contains($api->lastText(), 'не короче 2 символов'));
}

$api->reset();
run(message($u, 'abc'));
check('тема не найдена', str_contains($api->lastText(), 'не найден') && $llm->requests === []);

$books->failTitles = true;
$api->reset();
run(message($u, 'Древний Рим'));
check('ошибка загрузки тем', str_contains($api->lastText(), 'Не удалось выполнить поиск по теме'));
$books->failTitles = false;

foreach ([12 => 11, 13 => 11, 14 => 11] as $missing => $expected) {
    $api->reset();
    run(message($u, (string)$missing));
    $sent = $api->sent();
    check(
        "нет параграфа $missing: сообщение и предыдущий $expected",
        ($sent[0]['text'] ?? '') === "Параграф $missing в базе отсутствует, взят предыдущий существующий"
            && str_contains($sent[1]['text'] ?? '', "Параграф $expected")
            && buttons($sent[1] ?? []) === ['feature:summary', 'feature:answers', 'feature:theses', 'quiz', 'discuss', 'choose_book'],
        json_encode($sent, JSON_UNESCAPED_UNICODE)
    );
}

$books->titles = [11 => '§ 11-12. Внешняя политика Ивана Грозного', 15 => 'Трёхпольная система земледелия'];
$api->reset();
run(message($u, '4'));
check('нет более раннего параграфа — прежняя ошибка', str_contains($api->lastText(), 'Не удалось загрузить параграф') && count($api->sent()) === 1, $api->lastText());
$books->titles = null;

foreach (['11-12', '11 - 12', '11–12', '§ 11-12'] as $range) {
    $api->reset();
    run(message($u, $range));
    $sent = $api->sent()[0];
    check("диапазон '$range' открывает параграф 11", str_contains($sent['text'], 'Параграф 11') && buttons($sent) === ['feature:summary', 'feature:answers', 'feature:theses', 'quiz', 'discuss', 'choose_book'] && $llm->requests === [], json_encode($sent));
}

$api->reset();
run(message($u, 'трехпольная система'));
check('поиск по теме (ё/е, без токенов)', str_contains($api->lastText(), 'Параграф 15') && $llm->requests === [], $api->lastText());

$api->reset();
run(message($u, 'внешня полтика ивана грозног'));
check('поиск по теме с опечатками (Левенштейн, без токенов)', str_contains($api->lastText(), 'Параграф 11') && $llm->requests === [], $api->lastText());

$api->reset();
run(message($u, '7'));
$sent = $api->sent()[0];
check('параграф загружен, меню', str_contains($sent['text'], 'Параграф 7') && buttons($sent) === ['feature:summary', 'feature:answers', 'feature:theses', 'quiz', 'discuss', 'choose_book'], json_encode($sent));

$api->reset();
run(callback($u, 'feature:theses'));
$texts = array_column($api->sent(), 'text');
check('функция: текст и меню', $texts === ['feature theses 3/7', 'Выбери действие или введи другой параграф или тему'], json_encode($texts));

echo "Обсуждение\n";
$llm->reply = 'Ответ учителя';
$api->reset();
run(callback($u, 'discuss'));
check('режим обсуждения', str_contains($api->lastText(), 'Напиши свой вопрос'));
$api->reset();
run(message($u, 'Почему это происходит именно так?'));
$texts = array_column($api->sent(), 'text');
check('ответ ИИ', $texts === ['Думаю…', 'Ответ учителя', 'Задай ещё вопрос или вернись в меню.'], json_encode($texts));
check('в ИИ ушёл текст и вопрос', str_contains($llm->requests[0][1], 'Текст параграфа.') && str_contains($llm->requests[0][1], 'Вопрос ученика: Почему это происходит именно так?'));

$api->reset();
run(message($u, 'Почему?'));
$texts = array_column($api->sent(), 'text');
check('короткий вопрос не уходит в ИИ', count($llm->requests) === 1 && str_starts_with($texts[0], 'Вопрос не по теме'), json_encode($texts));

run(message($u, 'Почему?'));
run(message($u, 'Почему?'));
$api->reset();
run(message($u, 'Почему?'));
run(message($u, 'Почему это происходит именно так?'));
$texts = array_column($api->sent(), 'text');
check('после 4 коротких подряд лимит обнуляется', count($llm->requests) === 1 && str_starts_with($texts[1], 'Лимит вопросов'), json_encode($texts));

$api->reset();
run(callback($u, 'menu'));
check('возврат в меню', count($api->sent()) === 1);

$u2 = 43;
foreach ([message($u2, '/start'), callback($u2, 'book:3'), message($u2, '7'), callback($u2, 'discuss')] as $step) {
    run($step);
}
$llm->reply = 'Вопрос не касается темы параграфа.';
$before = count($llm->requests);
for ($i = 0; $i < 4; $i++) {
    run(message($u2, 'Расскажи про погоду в Африке?'));
}
$api->reset();
run(message($u2, 'Расскажи про погоду в Африке?'));
check('4 ответа «не по теме» обнуляют лимит', count($llm->requests) === $before + 4 && str_starts_with($api->sent()[0]['text'], 'Лимит вопросов'), json_encode($api->sent()));

echo "Тест\n";
$llm->reply = "Вот тест:\n```json\n" . json_encode([
    'question' => 'Что верно?',
    'options' => ['A', 'B', 'C', 'D'],
    'correct' => [1, 3],
], JSON_UNESCAPED_UNICODE) . "\n```";
$api->reset();
run(callback($u, 'quiz'));
$sent = $api->sent();
check('тест отправлен', $sent[0]['text'] === 'Составляю тест…' && str_contains($sent[1]['text'], 'Правильных вариантов: 2'), json_encode($sent));
check('кнопки теста', buttons($sent[1]) === ['quiz:toggle:0', 'quiz:toggle:1', 'quiz:toggle:2', 'quiz:toggle:3', 'quiz:check']);

$api->reset();
run(callback($u, 'quiz:check'));
check('проверка без выбора', $api->calls[0][3] === ['notification' => 'Сначала выбери хотя бы один вариант.']);

$api->reset();
run(callback($u, 'quiz:toggle:1'));
$edit = $api->calls[0][3]['message'] ?? null;
check('отметка варианта правит сообщение', $edit !== null && $api->calls[0][2] === ['callback_id' => 'cb-quiz:toggle:1']
    && $edit['attachments'][0]['payload']['buttons'][0][1]['text'] === '☑ 2', json_encode($api->calls[0][3]));

run(callback($u, 'quiz:toggle:0'));
run(callback($u, 'quiz:toggle:0'));
$api->reset();
run(callback($u, 'quiz:toggle:9'));
check('неверный индекс игнорируется', $api->calls[0][3] === ['notification' => 'Секунду…']);

$api->reset();
run(callback($u, 'quiz:check'));
$edit = $api->calls[0][3]['message'];
check('результат: ошибки', str_contains($edit['text'], '✅ 2. B') && str_contains($edit['text'], 'Есть ошибки. Правильные ответы: 2, 4.') && $edit['attachments'] === [], $edit['text']);
check('после проверки меню', $api->lastText() === 'Выбери действие или введи другой параграф или тему');

$api->reset();
run(callback($u, 'quiz:toggle:2'));
check('завершённый тест', $api->calls[0][3] === ['notification' => 'Этот тест уже завершён.']);

$llm->reply = 'не json';
$api->reset();
run(callback($u, 'quiz'));
check('невалидный тест', str_contains($api->lastText(), 'Не удалось составить тест'));

echo "Прочее\n";
$books->featureText = str_repeat('я', 3900 * 2 + 5);
$api->reset();
run(callback($u, 'feature:summary'));
$lengths = array_map(fn($m) => mb_strlen($m['text']), $api->sent());
check('длинный текст режется по 3900 символов', $lengths === [3900, 3900, 5, mb_strlen('Выбери действие или введи другой параграф или тему')], json_encode($lengths));
$books->featureText = '';

$api->reset();
run(callback($u, 'choose_book'));
$sent = $api->sent()[0];
check('кнопка «Другая книга» возвращает к выбору книг', $sent['text'] === 'Привет! Выбери книгу:' && buttons($sent) === ['random_fact', 'feedback', 'book:3', 'book:5'], json_encode($sent));
$api->reset();
run(callback($u, 'menu'));
check('после «Другая книга» старый параграф сброшен', str_contains($api->lastText(), 'Сначала загрузи параграф'));

echo "Обратная связь\n";
$llmCallsBefore = count($llm->requests);
$uFb = 77;
$api->reset();
run(callback($uFb, 'feedback'));
check('кнопка обратной связи показывает три варианта', buttons($api->sent()[0]) === ['fb:feature', 'fb:bug', 'fb:rate', 'choose_book'], json_encode($api->sent()[0]));

$api->reset();
run(callback($uFb, 'fb:feature'));
$sent = $api->sent()[0];
check('пустой список запросов предлагает написать первым', str_contains($sent['text'], 'Пока никто') && buttons($sent) === ['fb:new:feature', 'choose_book']);

$api->reset();
run(callback($uFb, 'fb:new:feature'));
$sent = $api->sent()[0];
check('«Другое» переводит в ввод текста с отменой', str_contains($sent['text'], 'чего не хватает') && buttons($sent) === ['choose_book']);

$api->reset();
run(callback($uFb, 'choose_book'));
check('отмена возвращает к списку книг', $api->lastText() === 'Привет! Выбери книгу:');

run(callback($uFb, 'fb:new:feature'));
$api->reset();
run(message($uFb, 'ок'));
check('короткий текст отклонён', str_contains($api->lastText(), 'слишком короткое'));
$api->reset();
run(message($uFb, '12345678'));
check('текст без букв отклонён', str_contains($api->lastText(), 'осмысленный текст'));
$api->reset();
run(message($uFb, 'аааааааааааа'));
check('повторяющиеся символы отклонены', str_contains($api->lastText(), 'повторяющиеся символы'));

$api->reset();
$fbMsg = message($uFb, 'Сделайте кнопку поиска по параграфам');
$fbMsg['message']['sender']['username'] = 'ivan_student';
run($fbMsg);
$sent = $api->sent()[0];
check('валидный текст сохранён', str_contains($sent['text'], 'Спасибо!') && buttons($sent) === ['choose_book']);
$row = $pdo->query('SELECT user_id, user_name, kind, text, processed FROM feedback_inbox WHERE user_id = 77')->fetch();
check('текст в inbox: тип feature, processed=0, без вызова LLM', $row && $row['kind'] === 'feature' && $row['user_name'] === 'ivan_student' && (int)$row['processed'] === 0 && count($llm->requests) === $llmCallsBefore, json_encode($row));

$api->reset();
run(callback($uFb, 'fb:new:bug'));
check('кулдаун блокирует следующее обращение', str_contains($api->lastText(), 'Слишком часто'));

// Голосование
$fb = new FeedbackItems($pdo, 3, 30);
$itemA = $fb->createItem('feature', 'Кнопка поиска', 'Поиск по параграфам');
$itemB = $fb->createItem('feature', 'Тёмная тема', 'Тёмное оформление');
$bugA = $fb->createItem('bug', 'Тест не открывается', 'Тест зависает');
$api->reset();
run(callback(91, 'fb:feature'));
$sent = $api->sent()[0];
check('список голосования: записи нужного типа + «Другое»', buttons($sent) === ['fb:vote:' . $itemA, 'fb:vote:' . $itemB, 'fb:new:feature', 'choose_book'], json_encode(buttons($sent)));
$api->reset();
run(callback(91, 'fb:vote:' . $itemA));
check('голос принят', str_contains($api->lastText(), 'голос учтён'));
check('вес = число голосов', (int)$pdo->query("SELECT weight FROM feedback_items WHERE id = $itemA")->fetchColumn() === 1);
$api->reset();
run(callback(91, 'fb:vote:' . $itemA));
check('повторный голос отклонён', str_contains($api->lastText(), 'уже голосовал'));
check('вес не вырос от повторного голоса', (int)$pdo->query("SELECT weight FROM feedback_items WHERE id = $itemA")->fetchColumn() === 1);
$api->reset();
run(callback(91, 'fb:feature'));
check('проголосованная запись исчезает из списка', !in_array('fb:vote:' . $itemA, buttons($api->sent()[0]), true));

// Мнения
$api->reset();
run(callback(92, 'fb:rate'));
check('оценка: кнопки 👍/👎', buttons($api->sent()[0]) === ['fb:rate:up', 'fb:rate:down', 'choose_book']);
$api->reset();
run(callback(92, 'fb:rate:up'));
check('мнение сохранено без LLM', (int)$pdo->query('SELECT SUM(rating) FROM feedback_opinions WHERE user_id = 92')->fetchColumn() === 1 && count($llm->requests) === $llmCallsBefore);

// Антиспам напрямую
$t0 = strtotime('2026-12-01 12:00:00');
check('текст: слишком длинный отклонён', !$fb->submitText(300, 'u', 'bug', str_repeat('а', 2001), $t0)['ok']);
check('текст: неверный тип отклонён', !$fb->submitText(300, 'u', 'opinion', 'Хороший бот, спасибо', $t0)['ok']);
check('текст: первый принят', $fb->submitText(300, 'u', 'bug', 'Кнопка меню не работает', $t0)['ok']);
check('кулдаун 30 с блокирует', !$fb->submitText(300, 'u', 'bug', 'Ещё одна проблема с тестом', $t0 + 10)['ok']);
check('дубликат текста отклонён', !$fb->submitText(300, 'u', 'bug', '  кнопка   МЕНЮ не работает ', $t0 + 40)['ok']);
check('второй принят после кулдауна', $fb->submitText(300, 'u', 'bug', 'Ещё одна проблема с тестом', $t0 + 40)['ok']);
check('голос тоже входит в общий лимит', $fb->vote($bugA, 300, $t0 + 80)['ok']);
check('дневной лимит (3 действия) блокирует', !$fb->addOpinion(300, 1, $t0 + 120)['ok']);
check('через сутки лимит сбрасывается', $fb->addOpinion(300, 1, $t0 + 86401 + 40)['ok']);
check('оценка вне ±1 отклонена', !$fb->addOpinion(301, 5, $t0)['ok']);

// Пакетный классификатор
$pdo->exec('DELETE FROM feedback_inbox');
$pdo->exec('DELETE FROM feedback_votes');
$pdo->exec('DELETE FROM feedback_opinions');
$pdo->exec('DELETE FROM feedback_items');
$fbc = new FeedbackItems($pdo, 100, 0);
$existing = $fbc->createItem('feature', 'Тёмная тема', 'Тёмное оформление');
$fbc->submitText(401, 'a', 'feature', 'сделайте кнопку поиска', $t0);
$fbc->submitText(402, 'b', 'feature', 'поиск хочу', $t0 + 1);
$fbc->submitText(403, 'c', 'feature', 'добавьте ночной режим', $t0 + 2);
$fbc->submitText(404, 'd', 'feature', 'asdf qwer zxcv spam', $t0 + 3);
$fbc->submitText(405, 'e', 'bug', 'тест не открывается', $t0 + 4);
// Старый отзыв из миграции: kind = unknown
$pdo->prepare("INSERT INTO feedback_inbox (user_id, user_name, kind, text, processed, attempts, created_at) VALUES (406, 'f', 'unknown', 'Отличный бот', 0, 0, ?)")->execute([date('Y-m-d H:i:s', $t0 - 86400 * 30)]);

$ids = $pdo->query('SELECT id, user_id FROM feedback_inbox ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
$byUser = array_flip($ids);
$llm2 = new class implements LlmClient {
    public array $requests = [];
    public array $replies = [];
    public function usage(): array { return ['input' => 0, 'cached' => 0, 'output' => 0]; }
    public function complete(string $systemPrompt, string $userContent, ?int $maxTokens = null): string
    {
        $this->requests[] = $userContent;
        return array_shift($this->replies) ?? '{}';
    }
};
// Порядок групп — по первому появлению: feature, bug, unknown
$llm2->replies[] = json_encode([
    (string)$byUser[401] => ['new' => 'search', 'title' => 'Кнопка поиска', 'description' => 'Поиск'],
    (string)$byUser[402] => ['new' => 'search', 'title' => 'Кнопка поиска', 'description' => 'Поиск'],
    (string)$byUser[403] => ['item' => $existing],
    (string)$byUser[404] => ['spam' => true],
]);
$llm2->replies[] = '```json' . "\n" . json_encode([(string)$byUser[405] => ['new' => 'quiz', 'title' => 'Тест не открывается', 'description' => 'Тест зависает']]) . "\n```";
$llm2->replies[] = json_encode([(string)$byUser[406] => ['opinion' => 1]]);

$dry = (new FeedbackClassifier($fbc, $llm2))->run(100, true);
check('dry-run ничего не пишет', (int)$pdo->query('SELECT COUNT(*) FROM feedback_inbox WHERE processed = 1')->fetchColumn() === 0 && (int)$pdo->query('SELECT COUNT(*) FROM feedback_items')->fetchColumn() === 1 && $dry['created'] === 2);

$llm2->replies = array_slice([
    json_encode([
        (string)$byUser[401] => ['new' => 'search', 'title' => 'Кнопка поиска', 'description' => 'Поиск'],
        (string)$byUser[402] => ['new' => 'search', 'title' => 'Кнопка поиска', 'description' => 'Поиск'],
        (string)$byUser[403] => ['item' => $existing],
        (string)$byUser[404] => ['spam' => true],
    ]),
    '```json' . "\n" . json_encode([(string)$byUser[405] => ['new' => 'quiz', 'title' => 'Тест не открывается', 'description' => 'Тест зависает']]) . "\n```",
    json_encode([(string)$byUser[406] => ['opinion' => 1]]),
], 0);
$llm2->requests = [];
$stats = (new FeedbackClassifier($fbc, $llm2))->run(100);
check('классификатор: один вызов LLM на группу', $stats['calls'] === 3 && count($llm2->requests) === 3, json_encode($stats));
check('классификатор: дубли слиты в одну запись с весом 2', (int)$pdo->query("SELECT weight FROM feedback_items WHERE title = 'Кнопка поиска'")->fetchColumn() === 2);
check('классификатор: дубль существующей записи добавил голос', (int)$pdo->query("SELECT weight FROM feedback_items WHERE id = $existing")->fetchColumn() === 1);
check('классификатор: спам и мнение закрыты без записей', $stats['spam'] === 1 && $stats['opinions'] === 1 && (int)$pdo->query('SELECT SUM(rating) FROM feedback_opinions')->fetchColumn() === 1);
check('классификатор: все строки processed', (int)$pdo->query('SELECT COUNT(*) FROM feedback_inbox WHERE processed = 0')->fetchColumn() === 0 && $stats['failed'] === 0, json_encode($stats));
check('классификатор: голоса классификатора не едят суточный лимит', (new FeedbackItems($pdo, 1, 0))->checkRateLimit(401, $t0 + 5) !== null && (new FeedbackItems($pdo, 2, 0))->checkRateLimit(403, $t0 + 5) === null);

// Невалидный ответ LLM: остаётся в очереди, после 3 попыток закрывается
$fbc->submitText(410, 'g', 'bug', 'что-то сломалось тут', $t0 + 10);
$llm3 = new FakeLlm();
$llm3->reply = 'не JSON';
$cls = new FeedbackClassifier($fbc, $llm3);
$cls->run(100);
check('невалидный JSON: строка остаётся pending', (int)$pdo->query('SELECT COUNT(*) FROM feedback_inbox WHERE processed = 0')->fetchColumn() === 1);
$cls->run(100);
$cls->run(100);
check('после 3 попыток строка закрывается без записи', (int)$pdo->query('SELECT COUNT(*) FROM feedback_inbox WHERE processed = 0')->fetchColumn() === 0);

// API агента: top / close
$topSearch = $fbc->top('feature');
check('top: самая популярная открытая запись', $topSearch !== null && $topSearch['title'] === 'Кнопка поиска' && $topSearch['weight'] === 2, json_encode($topSearch));
check('top без claim не меняет статус', $fbc->top('feature')['id'] === $topSearch['id']);
$claimed = $fbc->top('feature', true);
check('top?claim=1 берёт запись в работу', $claimed['id'] === $topSearch['id'] && $fbc->top('feature')['title'] === 'Тёмная тема');
check('close закрывает запись, повтор безопасен', $fbc->close($topSearch['id'], 'https://github.com/x/y/pull/1') && $fbc->close($topSearch['id']) && !$fbc->close(999999));
check('закрытая запись не попадает в top и сохраняет PR', $fbc->top('bug')['title'] === 'Тест не открывается'
    && $pdo->query("SELECT pr_url FROM feedback_items WHERE id = {$topSearch['id']}")->fetchColumn() === 'https://github.com/x/y/pull/1');

$books->fail = true;
$api->reset();
run(message($u, '/start'));
check('сбой каталога', str_contains($api->lastText(), 'Не удалось загрузить список книг'));

$api->reset();
run(['update_type' => 'message_created', 'message' => ['sender' => ['user_id' => 1, 'is_bot' => true], 'recipient' => ['chat_id' => 2], 'body' => ['text' => 'x']]]);
run(['update_type' => 'user_added', 'chat_id' => 1]);
check('ботов и чужие обновления игнорируем', $api->calls === []);

echo "Разбор данных\n";
check('parseBooks', Books::parseBooks([['bookId' => 3, 'title' => ' A '], ['bookId' => '4', 'title' => 'x']]) === [3 => 'A']);
check(
    'parseParagraphTitles',
    Books::parseParagraphTitles([
        ['bookId' => 3, 'paragraphId' => '11', 'title' => ' § 11-12. Тема '],
        ['bookId' => '3', 'paragraphId' => 12, 'title' => 'Другая'],
        ['bookId' => 0, 'paragraphId' => 1, 'title' => 'Плохая книга'],
        ['bookId' => 5, 'paragraphId' => 1, 'title' => ''],
    ]) === [3 => [11 => '§ 11-12. Тема', 12 => 'Другая']]
);
$threwTitles = false;
try {
    Books::parseParagraphTitles(['error' => 'bad']);
} catch (BookApiError) {
    $threwTitles = true;
}
check('parseParagraphTitles не список — ошибка', $threwTitles);

check('mbLevenshtein: кириллица', Books::mbLevenshtein('а', 'я') === 1 && Books::mbLevenshtein('история', 'истрия') === 1 && Books::mbLevenshtein('', 'мир') === 3);
check('normalizeTopic: убирает номер параграфа, сохраняет год', Books::normalizeTopic('§ 11-12. Внешняя политика ёжика') === 'внешняя политика ежика' && Books::normalizeTopic('1917 год в России') === '1917 год в россии');

$sampleTitles = [
    1 => 'Строение клетки',
    2 => 'Строение растительной клетки',
    3 => '§ 11-12. Внешняя политика Ивана Грозного',
    4 => 'Реформы Петра I',
];
check('findParagraphByTopic: точное совпадение выше частичного', Books::findParagraphByTopic($sampleTitles, 'строение клетки') === 1);
check('findParagraphByTopic: часть заголовка', Books::findParagraphByTopic($sampleTitles, 'ивана грозного') === 3);
check('findParagraphByTopic: опечатки и окончания', Books::findParagraphByTopic($sampleTitles, 'иван грозный') === 3 && Books::findParagraphByTopic($sampleTitles, 'рефрмы петра') === 4);
check('findParagraphByTopic: слитные слова', Books::findParagraphByTopic($sampleTitles, 'строениеклетки') === 1);
check('findParagraphByTopic: порог отсечения', Books::findParagraphByTopic($sampleTitles, 'квантовая механика') === null);
check('parseFeatureText список', Books::parseFeatureText(['answers' => ['a', ' ', 'b']], 'answers', true) === "1. a\n\n2. b");
check('parseFeatureText пусто', Books::parseFeatureText(['summary' => '  '], 'summary', false) === null);
check('parseParagraph', Books::parseParagraph(['title' => 'T', 'parts' => [['text' => 'a'], ['text' => ' '], ['text' => 'b']]]) === ['T', "a\n\nb"]);
$threw = false;
try {
    Quiz::parse('{"question":"q","options":["a","b"],"correct":[0,1]}');
} catch (QuizGenerationError) {
    $threw = true;
}
check('тест: все варианты верные — ошибка', $threw);

$partA = str_repeat('А', 200);
$partB = str_repeat('Б', 200);
$picked = [];
for ($i = 0; $i < 50; $i++) {
    $picked[Quiz::randomPart("$partA\n\nкороткий\n\n$partB")] = true;
}
check('randomPart: берёт один длинный подпункт', !isset($picked['короткий']) && !isset($picked["$partA\n\n$partB"]) && $picked !== [], json_encode(array_keys($picked)));
check('randomPart: без длинных подпунктов — весь текст', Quiz::randomPart("a\n\nb") === "a\n\nb");

// LLM-клиент
// Лог: время, уровень, id пользователя, сообщение; по умолчанию только ERROR
$testLog = sys_get_temp_dir() . '/maxbot_format_test.log';
@unlink($testLog);
putenv("BOT_LOG_FILE=$testLog");
putenv('LOG_LEVEL');
botLog('info', 'не пишется', 42);
botLog('error', 'сбой', 42);
$logLine = (string)@file_get_contents($testLog);
check('лог: формат и уровень по умолчанию', !str_contains($logLine, 'не пишется')
    && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d ERROR user=42 username=- сбой$/', trim($logLine)) === 1, $logLine);
putenv('LOG_LEVEL=info');
botLog('info', 'пишется', 7);
check('лог: LOG_LEVEL=info', str_contains((string)file_get_contents($testLog), 'INFO user=7 username=- пишется'));
putenv('LOG_LEVEL');
putenv('BOT_LOG_FILE=' . sys_get_temp_dir() . '/maxbot_test.log');
@unlink($testLog);
check('промпты из файлов', Prompts::get('summary') !== '' && Prompts::get('quiz') !== '' && Prompts::get('discuss') !== '');

putenv('DEEPSEEK_API_KEY');
$threw = false;
try {
    createLlmClient();
} catch (LlmConfigurationError) {
    $threw = true;
}
check('нет ключей — LlmConfigurationError', $threw);
putenv('DEEPSEEK_API_KEY=k');
check('DeepSeek по ключу', createLlmClient() instanceof DeepSeekClient);
$statsDb = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
createTestSchema($statsDb);
$GLOBALS['__db'] = $statsDb;
setLogUser(9, 'ivan');
statsLog('quiz', 3, 12, ['input' => 5, 'cached' => 2, 'output' => 1]);
$row = $statsDb->query('SELECT user_id, user_name, book_id, paragraph_id, feature, input_tokens, cached_tokens, output_tokens FROM stats')->fetch(PDO::FETCH_NUM);
check('статистика пишется в БД', $row === ['9', 'ivan', '3', '12', 'quiz', '5', '2', '1'] || $row === [9, 'ivan', 3, 12, 'quiz', 5, 2, 1], json_encode($row));
putenv('STATS_ENABLED=false');
statsLog('quiz');
check('статистику можно отключить', (int)$statsDb->query('SELECT COUNT(*) FROM stats')->fetchColumn() === 1);
putenv('STATS_ENABLED');
setLogUser(null);
unset($GLOBALS['__db']);
putenv('DEEPSEEK_API_KEY');

// --- AdminAuth: вход, блокировка, правила пароля ---
$adminDb = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
createTestSchema($adminDb);
$adminDb->prepare('INSERT INTO admins (login, password_hash, must_change_password, created_at) VALUES (?, ?, 1, ?)')
    ->execute(['admin', password_hash('Temp-Pass-1!', PASSWORD_BCRYPT, ['cost' => 4]), '2026-01-01 00:00:00']);
$auth = new AdminAuth($adminDb);
$ok = $auth->attempt('admin', 'Temp-Pass-1!', '1.1.1.1');
check('вход с верным паролем', $ok !== null && $ok['must_change_password'] === 1);
check('неверный пароль отклоняется', $auth->attempt('admin', 'wrong', '1.1.1.1') === null);
check('несуществующий логин отклоняется', $auth->attempt('nobody', 'x', '1.1.1.1') === null);
for ($i = 0; $i < 4; $i++) {
    $auth->attempt('admin', 'wrong', '2.2.2.' . $i);
}
$locked = false;
try {
    $auth->attempt('admin', 'Temp-Pass-1!', '9.9.9.9');
} catch (RuntimeException $e) {
    $locked = $e->getMessage() === 'locked';
}
check('блокировка по логину после серии неудач (даже с другого IP)', $locked);
check('верный вход сбрасывает счётчик', (function () use ($adminDb): bool {
    $adminDb->exec('DELETE FROM admin_login_attempts');
    $a = new AdminAuth($adminDb);
    $a->attempt('admin', 'bad', '3.3.3.3');
    $a->attempt('admin', 'Temp-Pass-1!', '3.3.3.3');
    return (int)$adminDb->query('SELECT COUNT(*) FROM admin_login_attempts')->fetchColumn() === 0;
})());
$ipLocked = false;
$adminDb->exec('DELETE FROM admin_login_attempts');
for ($i = 0; $i < AdminAuth::MAX_FAILS_PER_IP; $i++) {
    $auth->attempt('user' . $i, 'x', '4.4.4.4');
}
try {
    $auth->attempt('another', 'x', '4.4.4.4');
} catch (RuntimeException) {
    $ipLocked = true;
}
check('блокировка по IP', $ipLocked);
$adminDb->exec('DELETE FROM admin_login_attempts');

$rules = [
    'короткий' => ['Ab1!xyz', false],
    'слишком длинный (>72 байт)' => [str_repeat('aB3!', 19), false],
    'два класса символов, короткий' => ['abcdefghijkl', false],
    'содержит логин' => ['Admin-Zebra-77-!', false],
    'частый пароль' => ['Password1234', false],
    'последовательность' => ['1234567890123456', false],
    'однообразный' => ['aaaaaaaaaaaaaaaa', false],
    'хороший (3 класса)' => ['Zebra-Lamp-47x', true],
    'парольная фраза 16+' => ['correct horse battery', true],
];
foreach ($rules as $name => [$password, $expected]) {
    check("правило пароля: $name", (AdminAuth::validateNewPassword($password, 'admin') === null) === $expected, (string)AdminAuth::validateNewPassword($password, 'admin'));
}
check('смена пароля: неверный текущий', $auth->changePassword(1, 'nope', 'Zebra-Lamp-47x', 'Zebra-Lamp-47x') !== null);
check('смена пароля: повтор не совпадает', $auth->changePassword(1, 'Temp-Pass-1!', 'Zebra-Lamp-47x', 'Zebra-Lamp-47y') !== null);
check('смена пароля: тот же пароль', $auth->changePassword(1, 'Temp-Pass-1!', 'Temp-Pass-1!', 'Temp-Pass-1!') !== null);
check('смена пароля: успех', $auth->changePassword(1, 'Temp-Pass-1!', 'Zebra-Lamp-47x', 'Zebra-Lamp-47x') === null);
$after = $auth->attempt('admin', 'Zebra-Lamp-47x', '5.5.5.5');
check('новый пароль работает и флаг смены сброшен', $after !== null && $after['must_change_password'] === 0);

// --- Миграции: разбор SQL и применение ---
$stmts = Migrator::splitStatements("-- комментарий; с точкой\nCREATE TABLE a (x TEXT DEFAULT 'a;b');\n/* c; */ INSERT INTO a VALUES ('it''s;ok');\n");
check('сплиттер SQL учитывает кавычки и комментарии', count($stmts) === 2 && str_contains($stmts[0], "'a;b'") && str_contains($stmts[1], "'it''s;ok'"), json_encode($stmts));
$seed = Migrator::splitStatements((string)file_get_contents(__DIR__ . '/../migrations/0003_admins.sql'));
check('миграция admins разбирается на 4 выражения', count($seed) === 4, (string)count($seed));
$files = (new Migrator($adminDb, __DIR__ . '/../migrations'))->files();
check('миграции пронумерованы по порядку', array_keys($files) === ['0001_baseline', '0002_stats_token_columns', '0003_admins', '0004_local_celebrities_auto_increment', '0005_feedback_items'], json_encode(array_keys($files)));
check('раннер миграций разрешён в CLI', migrationsRunAllowed() === true);

// --- BooksRepo: CRUD книг и параграфов ---
$booksDb = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
createTestSchema($booksDb);
$repo = new BooksRepo($booksDb);
$bookId = $repo->createBook('  Книга  ');
check('книга создаётся с обрезанным названием', $repo->getBook($bookId)['title'] === 'Книга');
$p1 = $repo->saveParagraph($bookId, ['paragraph_id' => 1, 'title' => 'П1', 'parts' => [['title' => '', 'text' => 'т'], ['title' => '', 'text' => ' ']], 'questions' => ['в1', ' ']]);
$p2 = $repo->saveParagraph($bookId, ['paragraph_id' => 3, 'title' => 'П3', 'parts' => [], 'questions' => []]);
$list = $repo->getParagraphs($bookId);
check('пустые части и вопросы отбрасываются', count($list[0]['parts']) === 1 && $list[0]['questions'] === ['в1']);
check('last_paragraph_id = максимальный номер', (int)$booksDb->query('SELECT MIN(last_paragraph_id) FROM paragraphs')->fetchColumn() === 3);
$repo->saveParagraph($bookId, ['id' => $p1, 'paragraph_id' => 2, 'title' => 'П2', 'parts' => [], 'questions' => ['новый']]);
check('обновление по id', $repo->getParagraphs($bookId)[0]['title'] === 'П2' && $repo->getParagraphs($bookId)[0]['questions'] === ['новый']);
try {
    $repo->saveParagraph($bookId, ['paragraph_id' => 3, 'title' => 'дубль', 'parts' => [], 'questions' => []]);
    check('дубль номера параграфа отклоняется', false);
} catch (InvalidArgumentException) {
    check('дубль номера параграфа отклоняется', count($repo->getParagraphs($bookId)) === 2);
}
$other = $repo->createBook('Другая');
$repo->saveParagraph($other, ['paragraph_id' => 2, 'title' => 'чужой', 'parts' => [], 'questions' => []]);
$booksDb->exec("INSERT INTO paragraph_details (book_id, paragraph_id) VALUES ($bookId, 3)");
$repo->deleteParagraph($bookId, $p2);
check('удаление параграфа не трогает другие книги и чистит details', count($repo->getParagraphs($bookId)) === 1 && count($repo->getParagraphs($other)) === 1
    && (int)$booksDb->query('SELECT COUNT(*) FROM paragraph_details')->fetchColumn() === 0);
check('last_paragraph_id пересчитан после удаления', (int)$booksDb->query("SELECT last_paragraph_id FROM paragraphs WHERE book_id = $bookId")->fetchColumn() === 2);
try {
    $repo->importBook('Импорт', [
        ['paragraph_id' => 1, 'title' => 'A', 'parts' => [], 'questions' => []],
        ['paragraph_id' => 1, 'title' => 'B', 'parts' => [], 'questions' => []],
    ]);
    check('импорт с дублем падает', false);
} catch (InvalidArgumentException) {
    check('импорт с ошибкой откатывается целиком', (int)$booksDb->query("SELECT COUNT(*) FROM books WHERE title = 'Импорт'")->fetchColumn() === 0
        && !$booksDb->inTransaction());
}
$imported = $repo->importBook('Импорт', [
    ['paragraph_id' => 1, 'title' => 'A', 'parts' => [['title' => 'x', 'text' => 'y']], 'questions' => ['q']],
    ['paragraph_id' => 2, 'title' => 'B', 'parts' => [], 'questions' => []],
]);
check('импорт создаёт книгу и параграфы', count($repo->getParagraphs($imported)) === 2
    && (int)$booksDb->query("SELECT MIN(last_paragraph_id) FROM paragraphs WHERE book_id = $imported")->fetchColumn() === 2);
$repo->deleteBook($imported);
check('удаление книги убирает параграфы', $repo->getBook($imported) === null && $repo->getParagraphs($imported) === []);
check('список книг со счётчиком параграфов', array_column($repo->listBooks(), 'paragraphs', 'id')[$bookId] === 1);

// --- DetailsRepo: LLM-данные параграфа ---
$details = new DetailsRepo($booksDb);
$db1 = $repo->createBook('Для details');
$repo->saveParagraph($db1, ['paragraph_id' => 1, 'title' => 'П1', 'parts' => [], 'questions' => ['в1', 'в2']]);
$repo->saveParagraph($db1, ['paragraph_id' => 2, 'title' => 'П2', 'parts' => [], 'questions' => []]);
check('details: записи нет — null', $details->get($db1, 1) === null);
check('details: параграфы с признаком заполненности', array_column($details->listParagraphs($db1), 'has_details', 'paragraph_id') === [1 => false, 2 => false]
    && $details->listParagraphs($db1)[0]['questions'] === ['в1', 'в2']);
$details->save($db1, 1, '  Пересказ ', ['т1', ' ', 'т2'], ['о1', 'о2']);
check('details: создание с очисткой пустых', $details->get($db1, 1) === ['summary' => 'Пересказ', 'main_points' => ['т1', 'т2'], 'answers' => ['о1', 'о2']]);
$details->save($db1, 1, 'Новый', ['т'], []);
check('details: обновление без дубля строки', $details->get($db1, 1) === ['summary' => 'Новый', 'main_points' => ['т'], 'answers' => []]
    && (int)$booksDb->query("SELECT COUNT(*) FROM paragraph_details WHERE book_id = $db1")->fetchColumn() === 1);
$raw = $booksDb->query("SELECT main_points FROM paragraph_details WHERE book_id = $db1")->fetchColumn();
check('details: формат совместим с ботом', Books::parseFeatureText(['main_points' => json_decode($raw, true)], 'main_points', true) === '1. т');
check('details: заполненность в списке', array_column($details->listParagraphs($db1), 'has_details', 'paragraph_id') === [1 => true, 2 => false]);
check('details: пустое сохранение удаляет запись', $details->save($db1, 1, ' ', [' '], []) === false && $details->get($db1, 1) === null);
try {
    $details->save($db1, 99, 'x', [], []);
    check('details: несуществующий параграф отклоняется', false);
} catch (InvalidArgumentException) {
    check('details: несуществующий параграф отклоняется', true);
}

// --- FactsRepo: случайные факты и CSV-импорт ---
$factsDb = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
createTestSchema($factsDb);
$facts = new FactsRepo($factsDb);
$fid = $facts->save(['category' => ' Наука ', 'subcategory' => 'Физика', 'name' => 'Ньютон', 'years' => '1643-1727', 'fact' => 'Яблоко']);
$facts->save(['id' => $fid, 'category' => 'Наука', 'subcategory' => 'Физика', 'name' => 'Исаак Ньютон', 'fact' => 'Яблоко']);
$one = $facts->list();
check('факты: создание и обновление', $one['total'] === 1 && $one['rows'][0]['name'] === 'Исаак Ньютон' && $one['rows'][0]['category'] === 'Наука' && $one['rows'][0]['tags'] === '');
try {
    $facts->save(['category' => 'А', 'subcategory' => '', 'name' => 'Б']);
    check('факты: обязательные поля', false);
} catch (InvalidArgumentException) {
    check('факты: обязательные поля', $facts->list()['total'] === 1);
}
check('факты: поиск по подстроке, % и _ не шаблоны', $facts->list('Исаак')['total'] === 1 && $facts->list('%')['total'] === 0 && $facts->list('_')['total'] === 0);
check('факты: фильтр по категории', $facts->list('', 'Наука')['total'] === 1 && $facts->list('', 'Другая')['total'] === 0 && $facts->list()['categories'] === ['Наука']);
$csv = "\xEF\xBB\xBFcategory;subcategory;name;years;known_for;fact;tags;extra\r\n\"Спорт\";\"Футбол\";\"Пеле; Эдсон\";1940;;\"Факт, с запятой\";т;x\r\n\r\nИскусство;Музыка;Моцарт;;;;;\r\n";
$parsed = FactsRepo::parseCsv($csv);
check('csv: BOM, «;», кавычки, пустые строки, лишние колонки', count($parsed) === 2 && $parsed[0]['name'] === 'Пеле; Эдсон' && $parsed[0]['fact'] === 'Факт, с запятой' && $parsed[1]['_line'] === 4);
check('csv: разделитель «,»', FactsRepo::parseCsv("category,subcategory,name\nА,Б,В\n")[0]['name'] === 'В');
try {
    FactsRepo::parseCsv("category,name\nА,Б\n");
    check('csv: нет обязательной колонки', false);
} catch (InvalidArgumentException $e) {
    check('csv: нет обязательной колонки', str_contains($e->getMessage(), 'subcategory'));
}
try {
    FactsRepo::parseCsv("category,subcategory,name,years,known_for,fact,tags\nПисатели,Классики, связанные с краем,Окуджава,1924,\"Поэт\",\"Факт\",\"т\"\n");
    check('csv: запятая без кавычек даёт понятную ошибку', false);
} catch (InvalidArgumentException $e) {
    check('csv: запятая без кавычек даёт понятную ошибку', str_contains($e->getMessage(), 'Строка 2') && str_contains($e->getMessage(), 'кавычки'), $e->getMessage());
}
check('csv-импорт добавляет строки', $facts->importRows($parsed) === 2 && $facts->list()['total'] === 3);
try {
    $facts->importRows(FactsRepo::parseCsv("category,subcategory,name\nА,Б,В\nА,,Г\n"), true);
    check('csv-импорт с плохой строкой падает', false);
} catch (InvalidArgumentException $e) {
    check('csv-импорт откатывается целиком (в т.ч. очистка при replace)', str_contains($e->getMessage(), 'Строка 3') && $facts->list()['total'] === 3 && !$factsDb->inTransaction(), $e->getMessage());
}
$facts->importRows(FactsRepo::parseCsv("category,subcategory,name\nА,Б,В\n"), true);
check('csv-импорт в режиме замены', $facts->list()['total'] === 1 && $facts->list()['rows'][0]['name'] === 'В');
$facts->delete($facts->list()['rows'][0]['id']);
check('факты: удаление', $facts->list()['total'] === 0);

// --- Разбор PDF: страницы, склейка, источник стилей и парсер по образцам ---
check('диапазон страниц 1,3,5-6', PdfPages::select('1,3,5-6', 10) === [0, 2, 4, 5]);
try {
    PdfPages::select('9-12', 10);
    check('диапазон вне PDF отклоняется', false);
} catch (InvalidArgumentException) {
    check('диапазон вне PDF отклоняется', true);
}
check('перенос слова склеивается, абзац сохраняется', PdfBookParser::joinFragments([['пере-', false], ['нос слова', false], ['новый', true]]) === "перенос слова\n\nновый");

$pdfFile = sys_get_temp_dir() . '/maxbot_test_book.pdf';
file_put_contents($pdfFile, buildTestPdf([
    ['Paragraph One', 72, 760, 'F2', 18],
    ['Bold Lead', 72, 740, 'F2', 11], [' plain text continues here.', 130, 740, 'F1', 11],
    ['more body text line two', 72, 726, 'F1', 11],
    ['indented new paragraph text', 90, 712, 'F1', 11],
    ['Think about it', 72, 680, 'F2', 14],
    ['1. What is first?', 72, 660, 'F3', 11],
    ['2. What is second?', 72, 646, 'F3', 11],
    ['Paragraph Two', 72, 600, 'F2', 18],
    ['Body of two.', 72, 570, 'F1', 11],
]));
$pdfLines = (new PurePhpSource())->lines($pdfFile, null);
check('источник читает строки со стилями', count($pdfLines) === 9 && $pdfLines[0]->style()->bold && $pdfLines[0]->size() === 18.0, (string)count($pdfLines));
$parsed = (new PdfBookParser($pdfLines))->convert('Paragraph One', 'What is first?', 'more body text line two');
$ps = $parsed['paragraphs'];
check('парсер находит два параграфа', count($ps) === 2 && $ps[0]['title'] === 'Paragraph One' && $ps[1]['title'] === 'Paragraph Two', json_encode($ps, JSON_UNESCAPED_UNICODE));
check('жирный подзаголовок отделяется от текста части', ($ps[0]['parts'][0]['title'] ?? '') === 'Bold Lead' && str_starts_with($ps[0]['parts'][0]['text'] ?? '', 'plain text continues here.'), json_encode($ps[0]['parts'], JSON_UNESCAPED_UNICODE));
check('абзацный отступ даёт новый абзац', str_contains($ps[0]['parts'][0]['text'], "\n\nindented new paragraph text"));
check('вопросы нумерованы и очищены', $ps[0]['questions'] === ['What is first?', 'What is second?'], json_encode($ps[0]['questions']));
check('второй параграф без вопросов попадает в отчёт', $ps[1]['questions'] === [] && $parsed['report']['paragraphs_without_questions'] === [2]);
try {
    (new PdfBookParser($pdfLines))->convert('Paragraph One', 'no such sample text', 'more body text line two');
    check('отсутствующий образец сообщает ошибку', false);
} catch (InvalidArgumentException $e) {
    check('отсутствующий образец сообщает ошибку', str_contains($e->getMessage(), 'Не удалось найти образец'));
}
@unlink($pdfFile);

echo $failures === 0 ? "\nВсе проверки пройдены\n" : "\nПровалено: $failures\n";
exit($failures === 0 ? 0 : 1);
