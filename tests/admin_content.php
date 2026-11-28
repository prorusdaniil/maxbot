<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/AdminAuth.php';
require_once dirname(__DIR__) . '/src/ContentRepository.php';

function runAdminContentTests(): void
{
    $hash = password_hash('secret', PASSWORD_DEFAULT);
    $auth = new AdminAuth('teacher', $hash, 'other-plain');
    check('хеш пароля подходит', $auth->verify('teacher', 'secret'));
    check('открытый пароль не используется, если задан хеш', !$auth->verify('teacher', 'other-plain'));
    check('чужой логин', !$auth->verify('other', 'secret'));
    check('слишком длинный пароль отвергается', !$auth->verify('teacher', str_repeat('a', 201)));

    $b64 = new AdminAuth('teacher', 'base64:' . base64_encode($hash), null);
    check('хеш с префиксом base64:', $b64->isConfigured() && $b64->verify('teacher', 'secret'));
    check('битый хеш отключает вход и не падает на открытый пароль', !(new AdminAuth('teacher', 'not-a-hash', 'secret'))->isConfigured());
    check('без логина вход не настроен', !(new AdminAuth('', null, 'secret'))->isConfigured());

    $plain = new AdminAuth('teacher', null, 'secret');
    check('пароль из окружения сравнивается напрямую', $plain->verify('teacher', 'secret') && !$plain->verify('teacher', 'secret2'));

    $session = [];
    $now = 1_700_000_000;
    for ($i = 0; $i < 7; $i++) {
        check('неудача ' . ($i + 1), $plain->attempt($session, 'teacher', 'bad', $now) === false && !$plain->isLocked($session, $now));
    }
    check('восьмая ошибка блокирует вход', $plain->attempt($session, 'teacher', 'bad', $now) === false && $plain->isLocked($session, $now));
    check('верный пароль во время блокировки не входит', $plain->attempt($session, 'teacher', 'secret', $now + 10) === false);
    check('после паузы вход снова работает', $plain->attempt($session, 'teacher', 'secret', $now + 301) === true && !$plain->isLocked($session, $now + 301));

    $csrf = [];
    $token = AdminAuth::csrfToken($csrf);
    check('токен CSRF стабилен', $token !== '' && AdminAuth::csrfToken($csrf) === $token && AdminAuth::csrfCheck($csrf, $token));
    check('чужой токен CSRF', !AdminAuth::csrfCheck($csrf, $token . 'x') && !AdminAuth::csrfCheck([], $token));
    AdminAuth::rotateCsrf($csrf);
    check('после входа старый токен не действует', !AdminAuth::csrfCheck($csrf, $token));
    check('экранирование', adminEscape("<a href='x'>&") === "&lt;a href=&#039;x&#039;&gt;&amp;");

    $saved = [];
    foreach (['ADMIN_LOGIN', 'ADMIN_PASSWORD_HASH', 'ADMIN_PASSWORD'] as $name) {
        $value = getenv($name);
        $saved[$name] = $value === false ? null : $value;
    }
    putenv('ADMIN_LOGIN=teacher');
    putenv('ADMIN_PASSWORD');
    putenv('ADMIN_PASSWORD_HASH=base64:' . base64_encode($hash));
    $fromEnv = AdminAuth::fromEnv();
    check('настройки читаются из окружения', $fromEnv->verify('teacher', 'secret'));
    foreach ($saved as $name => $value) {
        putenv($value === null ? $name : "$name=$value");
    }

    check('текст из испорченного JSON', ContentRepository::jsonTexts('не json') === ['не json']);
    check('список и пустые строки', ContentRepository::jsonTexts('["а", " ", "б"]') === ['а', 'б']);
    check('части параграфа с полем text', ContentRepository::jsonTexts('[{"text":"раз"},{"text":" "},{"text":"два"}]') === ['раз', 'два']);

    $pdo = adminTestPdo();
    $pdo->exec("INSERT INTO books (id, title) VALUES (1, 'История России'), (2, 'История мира')");
    $insertParagraph = $pdo->prepare(
        'INSERT INTO paragraphs (book_id, paragraph_id, title, parts, questions) VALUES (?, ?, ?, ?, ?)'
    );
    $insertParagraph->execute([
        1, 3, 'Древняя Русь',
        '[{"text":"Первая часть"},{"text":" "},{"text":"Вторая"}]',
        '["Когда?","Где?"]',
    ]);
    $insertParagraph->execute([1, 3, 'Другое название', '[]', '[]']);
    $insertParagraph->execute([1, 4, 'Крещение', '["Короткий текст"]', '[]']);
    $repo = new ContentRepository($pdo);

    check('учебники по id', $repo->books() === [
        ['id' => 1, 'title' => 'История России'],
        ['id' => 2, 'title' => 'История мира'],
    ]);
    check('параграфы без повторов', $repo->paragraphs(1) === [
        ['paragraph_id' => 3, 'title' => 'Древняя Русь'],
        ['paragraph_id' => 4, 'title' => 'Крещение'],
    ]);
    $source = $repo->paragraph(1, 3);
    check('текст и вопросы параграфа', $source !== null
        && $source['parts'] === ['Первая часть', 'Вторая']
        && $source['questions'] === ['Когда?', 'Где?']);
    check('чужой параграф', $repo->paragraph(1, 9) === null && $repo->details(1, 9) === null);

    $missing = false;
    try {
        $repo->saveSummary(1, 9, 'текст');
    } catch (ContentValidationError) {
        $missing = true;
    }
    check('нельзя сохранить материал без параграфа', $missing && !$repo->hasDetails(1, 9));

    $repo->saveSummary(1, 3, "  Краткий пересказ  ");
    check('пересказ сохраняется', ($repo->details(1, 3)['summary'] ?? null) === 'Краткий пересказ');
    $repo->saveSummary(1, 3, 'Исправленный пересказ');
    check('пересказ обновляется', $repo->details(1, 3)['summary'] === 'Исправленный пересказ');

    $repo->addListItem(1, 3, 'answers', 'Князь Олег');
    $repo->addListItem(1, 3, 'answers', 'Второй ответ');
    $rawAnswers = $pdo->query('SELECT answers FROM paragraph_details WHERE book_id = 1 AND paragraph_id = 3')->fetchColumn();
    check('ответы пишутся JSON-списком', $rawAnswers === '["Князь Олег","Второй ответ"]', (string)$rawAnswers);
    $repo->updateListItem(1, 3, 'answers', 0, 'Князь Олег, 882 год');
    $repo->deleteListItem(1, 3, 'answers', 1);
    check('правка и удаление ответа', $repo->details(1, 3)['answers'] === ['Князь Олег, 882 год']);

    $pdo->prepare('UPDATE paragraph_details SET main_points = ? WHERE book_id = 1 AND paragraph_id = 3')->execute(['это не json']);
    check('испорченные тезисы видны как один пункт', $repo->details(1, 3)['main_points'] === ['это не json']);
    $repo->updateListItem(1, 3, 'main_points', 0, 'Русь сложилась на пути из варяг в греки');
    $repo->addListItem(1, 3, 'main_points', 'Киев стал центром');
    $repo->deleteListItem(1, 3, 'main_points', 0);
    check('тезисы после правки', $repo->details(1, 3)['main_points'] === ['Киев стал центром']);

    $emptyRejected = false;
    try {
        $repo->addListItem(1, 3, 'answers', '   ');
    } catch (ContentValidationError) {
        $emptyRejected = true;
    }
    check('пустой ответ не сохраняется', $emptyRejected && $repo->details(1, 3)['answers'] === ['Князь Олег, 882 год']);

    $badField = false;
    try {
        $repo->addListItem(1, 3, 'summary; DROP TABLE paragraph_details', 'x');
    } catch (InvalidArgumentException) {
        $badField = true;
    }
    check('имя поля только из списка', $badField && $repo->hasDetails(1, 3));

    $repo->clearSummary(1, 3);
    check('удаление пересказа оставляет строку', $repo->details(1, 3)['summary'] === null && $repo->hasDetails(1, 3));
    $repo->clearDetails(1, 3);
    $cleared = $repo->details(1, 3);
    check('очистка не удаляет строку', $repo->hasDetails(1, 3)
        && $cleared['summary'] === null
        && $cleared['answers'] === []
        && $cleared['main_points'] === []);

    $first = $repo->saveFact([
        'name' => 'Олег',
        'fact' => 'По преданию, принял смерть от коня.',
        'category' => 'Князья',
        'subcategory' => 'Русь',
        'years' => 'ум. 912',
        'known_for' => 'Киев',
        'tags' => 'князь',
    ]);
    $second = $repo->saveFact(['name' => 'Ольга', 'fact' => 'Правила после Игоря.']);
    $third = $repo->saveFact(['name' => '<script>', 'fact' => 'Факт & проверка']);
    $loaded = $repo->fact($first);
    check('факт сохраняется', $loaded !== null && $loaded['name'] === 'Олег' && $loaded['years'] === 'ум. 912' && $loaded['category'] === 'Князья');
    check('пустая категория получает значение по умолчанию', $repo->fact($second)['category'] === 'Общее' && $repo->fact($second)['subcategory'] === '—');
    $repo->saveFact(['id' => $first, 'name' => 'Вещий Олег', 'fact' => 'Исправленный факт.']);
    check('факт обновляется', $repo->fact($first)['name'] === 'Вещий Олег' && $repo->fact($first)['fact'] === 'Исправленный факт.');

    $page = $repo->searchFacts('', 1, 2);
    check('список фактов постранично, новые сверху', $page['total'] === 3 && $page['pages'] === 2
        && array_column($page['items'], 'id') === [$third, $second]);
    $found = $repo->searchFacts('Вещий', 1);
    check('поиск факта', $found['total'] === 1 && $found['items'][0]['id'] === $first);
    check('поиск не раскрывает шаблон %', $repo->searchFacts('%', 1)['total'] === 3);

    $repo->deleteFact($third);
    $gone = false;
    try {
        $repo->deleteFact($third);
    } catch (ContentValidationError) {
        $gone = true;
    }
    check('удаление факта', $repo->fact($third) === null && $gone && $repo->searchFacts('', 1)['total'] === 2);

    $invalid = false;
    try {
        $repo->saveFact(['name' => '', 'fact' => 'текст']);
    } catch (ContentValidationError) {
        $invalid = true;
    }
    check('факт без имени не создаётся', $invalid);
    $tooLong = false;
    try {
        $repo->saveFact(['name' => 'Имя', 'fact' => 'текст', 'years' => str_repeat('г', 31)]);
    } catch (ContentValidationError) {
        $tooLong = true;
    }
    check('слишком длинные годы отклоняются', $tooLong);
}

function adminTestPdo(): PDO
{
    $pdo = new PDO('sqlite::memory:', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('CREATE TABLE books (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE paragraphs (
        id INTEGER PRIMARY KEY,
        book_id INTEGER NOT NULL,
        paragraph_id INTEGER NOT NULL,
        title TEXT NOT NULL,
        parts TEXT,
        questions TEXT
    )');
    $pdo->exec('CREATE TABLE paragraph_details (
        id INTEGER PRIMARY KEY,
        book_id INTEGER NOT NULL,
        paragraph_id INTEGER NOT NULL,
        summary TEXT,
        answers TEXT,
        main_points TEXT,
        UNIQUE (book_id, paragraph_id)
    )');
    $pdo->exec('CREATE TABLE local_celebrities (
        id INTEGER PRIMARY KEY,
        category TEXT NOT NULL,
        subcategory TEXT NOT NULL,
        name TEXT NOT NULL,
        years TEXT,
        known_for TEXT,
        fact TEXT,
        tags TEXT
    )');
    return $pdo;
}
