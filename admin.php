<?php
declare(strict_types=1);

/**
 * Админка учителя: пересказы, ответы, тезисы и случайные факты.
 * Отдельная страница, не участвует в вебхуке бота.
 *
 * Вход: ADMIN_LOGIN и ADMIN_PASSWORD_HASH (или ADMIN_PASSWORD) в .env.
 */

require __DIR__ . '/src/bootstrap.php';
require_once __DIR__ . '/src/AdminAuth.php';
require_once __DIR__ . '/src/ContentRepository.php';
require_once __DIR__ . '/src/BookImporter.php';
require_once __DIR__ . '/src/ImportDraft.php';
require_once __DIR__ . '/src/PdfExtractor.php';
require_once __DIR__ . '/import_page.php';

adminSendHeaders();
adminStartSession();

$auth = AdminAuth::fromEnv();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    adminHandlePost($auth);
}

if (empty($_SESSION['admin_ok'])) {
    adminRenderLogin($auth);
    exit;
}

try {
    $repo = new ContentRepository(db());
} catch (Throwable $error) {
    logException('Админка: нет соединения с базой', $error);
    adminRenderShell('Админка материалов', '<div class="card"><p>Не удалось подключиться к базе данных. Проверьте DB_HOST, DB_NAME, DB_USER и DB_PASS.</p></div>', true);
    exit;
}

$section = (string)($_GET['section'] ?? 'paragraphs');
if (($_GET['cancel'] ?? '') === '1') {
    unset($_SESSION['pending']);
}
if (!in_array($section, ['paragraphs', 'facts', 'fact', 'confirm', 'import'], true)) {
    $section = 'paragraphs';
}
$old = $_SESSION['old'] ?? null;
unset($_SESSION['old']);
if (!is_array($old)) {
    $old = null;
}

try {
    if ($section === 'facts') {
        adminRenderFacts($repo, $old);
    } elseif ($section === 'fact') {
        adminRenderFactForm($repo, $old);
    } elseif ($section === 'confirm') {
        adminRenderConfirm($repo);
    } elseif ($section === 'import') {
        adminRenderImport();
    } else {
        adminRenderParagraphs($repo, $old);
    }
} catch (Throwable $error) {
    logException('Админка: не удалось открыть страницу', $error);
    adminRenderShell('Админка материалов', '<div class="card"><p>Не удалось прочитать данные. Попробуйте обновить страницу.</p></div>', true);
}

function adminHandlePost(AdminAuth $auth): never
{
    if (!AdminAuth::csrfCheck($_SESSION, $_POST['csrf'] ?? null)) {
        http_response_code(403);
        adminRenderShell(
            'Сессия устарела',
            '<div class="card"><p>Сессия устарела. Обновите страницу и отправьте форму ещё раз.</p><p><a class="btn ghost" href="admin.php">Ко входу</a></p></div>',
            !empty($_SESSION['admin_ok'])
        );
        exit;
    }

    if (adminRequestTooLarge()) {
        if (!empty($_SESSION['admin_ok'])) {
            adminFlash('err', 'Файл больше лимита сервера. Уменьшите PDF или увеличьте upload_max_filesize и post_max_size.');
            adminRedirect('section=import');
        }
    }

    $action = (string)($_POST['action'] ?? '');
    if ($action === 'logout') {
        adminLogout();
    }
    if ($action === 'login') {
        adminLogin($auth);
    }
    if (empty($_SESSION['admin_ok'])) {
        http_response_code(403);
        adminRenderShell('Нужен вход', '<div class="card"><p>Сначала войдите.</p><p><a class="btn ghost" href="admin.php">Ко входу</a></p></div>', false);
        exit;
    }
    if ($action === 'parse_pdf' || $action === 'import_book') {
        adminHandleImport($action);
    }

    try {
        $repo = new ContentRepository(db());
    } catch (Throwable $error) {
        logException('Админка: нет соединения с базой', $error);
        adminFlash('err', 'Нет соединения с базой данных.');
        adminRedirect('section=paragraphs');
    }

    if (in_array($action, ['clear_summary', 'delete_item', 'delete_fact'], true) && ($_POST['confirm'] ?? '') !== '1') {
        $_SESSION['pending'] = [
            'action' => $action,
            'book' => adminInt($_POST['book'] ?? null),
            'paragraph' => adminInt($_POST['paragraph'] ?? null),
            'field' => (string)($_POST['field'] ?? ''),
            'index' => adminInt($_POST['index'] ?? null),
            'id' => adminInt($_POST['id'] ?? null),
            'q' => trim((string)($_POST['q'] ?? '')),
            'page' => adminInt($_POST['page'] ?? null),
        ];
        adminRedirect('section=confirm');
    }

    $bookId = adminInt($_POST['book'] ?? null);
    $paragraphId = adminInt($_POST['paragraph'] ?? null);
    $paragraphBack = adminParagraphQuery($bookId, $paragraphId);
    $factsBack = adminFactsQuery(trim((string)($_POST['q'] ?? '')), adminInt($_POST['page'] ?? null));

    try {
        switch ($action) {
            case 'save_summary':
                $text = (string)($_POST['text'] ?? '');
                $repo->saveSummary($bookId, $paragraphId, $text);
                adminFlash('ok', 'Пересказ сохранён.');
                break;
            case 'clear_summary':
                $repo->clearSummary($bookId, $paragraphId);
                unset($_SESSION['pending']);
                adminFlash('ok', 'Пересказ удалён.');
                break;
            case 'add_item':
                $field = (string)($_POST['field'] ?? '');
                $text = (string)($_POST['text'] ?? '');
                $repo->addListItem($bookId, $paragraphId, $field, $text);
                adminFlash('ok', $field === 'main_points' ? 'Тезис добавлен.' : 'Ответ добавлен.');
                break;
            case 'update_item':
                $field = (string)($_POST['field'] ?? '');
                $text = (string)($_POST['text'] ?? '');
                $repo->updateListItem($bookId, $paragraphId, $field, adminInt($_POST['index'] ?? null), $text);
                adminFlash('ok', $field === 'main_points' ? 'Тезис сохранён.' : 'Ответ сохранён.');
                break;
            case 'delete_item':
                $field = (string)($_POST['field'] ?? '');
                $repo->deleteListItem($bookId, $paragraphId, $field, adminInt($_POST['index'] ?? null));
                unset($_SESSION['pending']);
                adminFlash('ok', $field === 'main_points' ? 'Тезис удалён.' : 'Ответ удалён.');
                break;
            case 'clear_details':
                if (($_POST['confirm'] ?? '') !== '1') {
                    throw new ContentValidationError('Отметьте подтверждение, чтобы очистить материалы параграфа.');
                }
                $repo->clearDetails($bookId, $paragraphId);
                adminFlash('ok', 'Материалы параграфа очищены. Строка в базе сохранена, генерация её не заполнит заново.');
                break;
            case 'save_fact':
                $input = [
                    'id' => adminInt($_POST['id'] ?? null),
                    'name' => (string)($_POST['name'] ?? ''),
                    'fact' => (string)($_POST['fact'] ?? ''),
                    'category' => (string)($_POST['category'] ?? ''),
                    'subcategory' => (string)($_POST['subcategory'] ?? ''),
                    'years' => (string)($_POST['years'] ?? ''),
                    'known_for' => (string)($_POST['known_for'] ?? ''),
                    'tags' => (string)($_POST['tags'] ?? ''),
                ];
                $id = $repo->saveFact($input);
                adminFlash('ok', 'Факт сохранён.');
                adminRedirect('section=fact&id=' . $id);
            case 'delete_fact':
                $repo->deleteFact(adminInt($_POST['id'] ?? null));
                unset($_SESSION['pending']);
                adminFlash('ok', 'Факт удалён.');
                adminRedirect($factsBack);
            default:
                adminFlash('err', 'Неизвестное действие.');
        }
        adminRedirect($paragraphBack);
    } catch (ContentValidationError $error) {
        adminRememberInput($action, $bookId, $paragraphId);
        adminFlash('err', $error->getMessage());
        adminRedirect(adminFailureRedirect($action, $paragraphBack, $factsBack));
    } catch (Throwable $error) {
        logException('Админка: не удалось сохранить', $error);
        adminRememberInput($action, $bookId, $paragraphId);
        adminFlash('err', 'Не удалось сохранить изменения.');
        adminRedirect(adminFailureRedirect($action, $paragraphBack, $factsBack));
    }
}

function adminLogin(AdminAuth $auth): never
{
    if (!$auth->isConfigured()) {
        adminFlash('err', 'Вход не настроен. Задайте ADMIN_LOGIN и пароль в окружении сервера.');
        adminRedirect('');
    }
    $login = trim((string)($_POST['login'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    if (!$auth->attempt($_SESSION, $login, $password, time())) {
        $_SESSION['old_login'] = mb_substr($login, 0, 100);
        adminFlash('err', $auth->isLocked($_SESSION, time())
            ? 'Слишком много попыток. Подождите 5 минут.'
            : 'Неверный логин или пароль.');
        adminRedirect('');
    }
    unset($_SESSION['old_login']);
    session_regenerate_id(true);
    $_SESSION['admin_ok'] = true;
    $_SESSION['admin_failures'] = 0;
    unset($_SESSION['admin_locked_until']);
    AdminAuth::rotateCsrf($_SESSION);
    adminFlash('ok', 'Вы вошли.');
    adminRedirect('section=paragraphs');
}

function adminLogout(): never
{
    $_SESSION = [];
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 42000,
        'path' => $params['path'] ?? '/',
        'domain' => $params['domain'] ?? '',
        'secure' => (bool)($params['secure'] ?? false),
        'httponly' => (bool)($params['httponly'] ?? true),
        'samesite' => $params['samesite'] ?? 'Lax',
    ]);
    session_destroy();
    header('Location: admin.php', true, 303);
    exit;
}

function adminFailureRedirect(string $action, string $paragraphBack, string $factsBack): string
{
    if ($action === 'save_fact') {
        $id = adminInt($_POST['id'] ?? null);
        return 'section=fact&id=' . $id;
    }
    if ($action === 'delete_fact') {
        return $factsBack;
    }
    return $paragraphBack;
}

function adminRememberInput(string $action, int $bookId, int $paragraphId): void
{
    if ($action === 'save_fact') {
        $_SESSION['old'] = [
            'key' => 'fact:' . adminInt($_POST['id'] ?? null),
            'data' => [
                'name' => (string)($_POST['name'] ?? ''),
                'fact' => (string)($_POST['fact'] ?? ''),
                'category' => (string)($_POST['category'] ?? ''),
                'subcategory' => (string)($_POST['subcategory'] ?? ''),
                'years' => (string)($_POST['years'] ?? ''),
                'known_for' => (string)($_POST['known_for'] ?? ''),
                'tags' => (string)($_POST['tags'] ?? ''),
            ],
        ];
        return;
    }
    if (in_array($action, ['save_summary', 'add_item', 'update_item'], true)) {
        $field = (string)($_POST['field'] ?? '');
        $index = adminInt($_POST['index'] ?? null);
        $key = match ($action) {
            'save_summary' => "summary:$bookId:$paragraphId",
            'add_item' => "add:$field:$bookId:$paragraphId",
            default => "item:$field:$bookId:$paragraphId:$index",
        };
        $_SESSION['old'] = ['key' => $key, 'data' => ['text' => (string)($_POST['text'] ?? '')]];
    }
}

function adminRenderLogin(AdminAuth $auth): void
{
    if (!$auth->isConfigured()) {
        adminRenderShell(
            'Вход',
            '<div class="card login"><h1>Админка не настроена</h1><p>Попросите администратора сервера задать логин и пароль в настройках окружения. Сами пароли в эту страницу не вшиты.</p></div>',
            false
        );
        return;
    }
    $locked = $auth->isLocked($_SESSION, time());
    $loginValue = (string)($_SESSION['old_login'] ?? '');
    unset($_SESSION['old_login']);
    $html = '<div class="card login"><h1>Вход для учителя</h1>'
        . '<p class="muted">Правка пересказов, ответов, тезисов и случайных фактов.</p>'
        . adminFlashHtml()
        . '<form method="post" action="admin.php" autocomplete="on">'
        . adminCsrfField()
        . '<input type="hidden" name="action" value="login">'
        . '<label for="login">Логин</label>'
        . '<input id="login" name="login" type="text" autocomplete="username" required maxlength="100" value="'
        . adminEscape($loginValue) . '"' . ($locked ? ' disabled' : '') . '>'
        . '<label for="password">Пароль</label>'
        . '<input id="password" name="password" type="password" autocomplete="current-password" required maxlength="200"' . ($locked ? ' disabled' : '') . '>'
        . '<div class="row"><button class="primary" type="submit"' . ($locked ? ' disabled' : '') . '>Войти</button></div>'
        . '</form></div>';
    adminRenderShell('Вход', $html, false);
}

/** @param array<string,mixed>|null $old */
function adminRenderParagraphs(ContentRepository $repo, ?array $old): void
{
    $books = $repo->books();
    $bookId = adminInt($_GET['book'] ?? null);
    $paragraphId = adminInt($_GET['paragraph'] ?? null);
    $bookIds = array_column($books, 'id');
    if (!in_array($bookId, $bookIds, true)) {
        $bookId = 0;
        $paragraphId = 0;
    }
    $paragraphs = $bookId > 0 ? $repo->paragraphs($bookId) : [];
    $paragraphIds = array_column($paragraphs, 'paragraph_id');
    if (!in_array($paragraphId, $paragraphIds, true)) {
        $paragraphId = 0;
    }

    $html = adminFlashHtml();
    $html .= '<div class="card"><h1>Параграфы</h1>'
        . '<p class="muted">Выберите учебник и параграф. Пересказ, ответы и тезисы бот запрашивает заново при каждой кнопке и не кэширует. Строка в базе не удаляется: следующая генерация её не перезапишет.</p>';
    if (!$books) {
        $html .= '<p>В базе пока нет учебников.</p></div>';
        adminRenderShell('Параграфы', $html, true);
        return;
    }

    $html .= '<form method="get" action="admin.php" class="picker">'
        . '<input type="hidden" name="section" value="paragraphs">'
        . '<label for="book">Учебник</label>'
        . '<select id="book" name="book">'
        . '<option value="">Выберите учебник</option>';
    foreach ($books as $book) {
        $html .= '<option value="' . $book['id'] . '"' . ($book['id'] === $bookId ? ' selected' : '') . '>'
            . adminEscape($book['title']) . '</option>';
    }
    $html .= '</select>';
    if ($bookId > 0) {
        $html .= '<label for="paragraph">Параграф</label><select id="paragraph" name="paragraph">'
            . '<option value="">Выберите параграф</option>';
        foreach ($paragraphs as $paragraph) {
            $label = '§ ' . $paragraph['paragraph_id'] . '. ' . $paragraph['title'];
            $html .= '<option value="' . $paragraph['paragraph_id'] . '"'
                . ($paragraph['paragraph_id'] === $paragraphId ? ' selected' : '') . '>'
                . adminEscape($label) . '</option>';
        }
        $html .= '</select>';
    }
    $html .= '<div class="row"><button class="primary" type="submit">Показать</button></div></form></div>';

    if ($bookId > 0 && $paragraphId > 0) {
        $paragraph = $repo->paragraph($bookId, $paragraphId);
        $details = $repo->details($bookId, $paragraphId);
        $html .= adminParagraphEditor($bookId, $paragraphId, $paragraph, $details, $repo->hasDetails($bookId, $paragraphId), $old);
    }

    adminRenderShell('Параграфы', $html, true);
}

/**
 * @param array{paragraph_id:int,title:string,parts:list<string>,questions:list<string>}|null $paragraph
 * @param array{summary:?string,answers:list<string>,main_points:list<string>}|null $details
 * @param array<string,mixed>|null $old
 */
function adminParagraphEditor(int $bookId, int $paragraphId, ?array $paragraph, ?array $details, bool $hasDetails, ?array $old): string
{
    $summary = $details['summary'] ?? null;
    $answers = $details['answers'] ?? [];
    $points = $details['main_points'] ?? [];
    $title = $paragraph['title'] ?? ('Параграф ' . $paragraphId);
    $html = '<div class="card"><h2>' . adminEscape('§ ' . $paragraphId . '. ' . $title) . '</h2>';
    if (!$hasDetails) {
        $html .= '<p class="muted">Для этого параграфа материалы ещё не генерировались. Первое сохранение создаст запись.</p>';
    }
    $questions = $paragraph['questions'] ?? [];
    if ($questions) {
        $html .= '<h3>Вопросы учебника</h3><ol class="plain">';
        foreach ($questions as $question) {
            $html .= '<li>' . adminEscape($question) . '</li>';
        }
        $html .= '</ol>';
    }
    $parts = $paragraph['parts'] ?? [];
    if ($parts) {
        $length = 0;
        foreach ($parts as $part) {
            $length += mb_strlen($part);
        }
        $html .= '<details' . ($length <= 1200 ? ' open' : '') . '><summary>Текст параграфа</summary>';
        foreach ($parts as $part) {
            $html .= '<p>' . nl2br(adminEscape($part)) . '</p>';
        }
        $html .= '</details>';
    }
    $html .= '</div>';

    $summaryOld = adminOldText($old, "summary:$bookId:$paragraphId");
    $html .= '<div class="card"><h2>Пересказ простыми словами</h2>'
        . '<form method="post" action="admin.php">'
        . adminHiddenContext($bookId, $paragraphId)
        . '<input type="hidden" name="action" value="save_summary">'
        . '<label for="summary">Текст пересказа</label>'
        . '<textarea id="summary" name="text" maxlength="' . ContentRepository::SUMMARY_MAX . '">'
        . adminEscape($summaryOld ?? (string)$summary) . '</textarea>'
        . '<div class="row"><button class="primary" type="submit">Сохранить пересказ</button></div></form>';
    if ($summary !== null) {
        $html .= '<form method="post" action="admin.php" class="inline-form">'
            . adminHiddenContext($bookId, $paragraphId)
            . '<input type="hidden" name="action" value="clear_summary">'
            . '<button class="danger" type="submit">Удалить пересказ</button></form>';
    }
    $html .= '</div>';

    $html .= adminListEditor(
        'Ответы на вопросы учебника',
        'answers',
        $answers,
        'Новый ответ',
        'Добавить ответ',
        $bookId,
        $paragraphId,
        $old
    );
    $html .= adminListEditor(
        'Основные тезисы',
        'main_points',
        $points,
        'Новый тезис',
        'Добавить тезис',
        $bookId,
        $paragraphId,
        $old
    );

    if ($hasDetails) {
        $html .= '<div class="card"><h2>Очистить материалы параграфа</h2>'
            . '<p class="muted">Пересказ, ответы и тезисы будут стёрты. Запись параграфа останется, чтобы автоматическая генерация не вернула старые ошибки.</p>'
            . '<form method="post" action="admin.php">'
            . adminHiddenContext($bookId, $paragraphId)
            . '<input type="hidden" name="action" value="clear_details">'
            . '<label class="check"><input type="checkbox" name="confirm" value="1"> Подтверждаю очистку</label>'
            . '<div class="row"><button class="danger" type="submit">Очистить всё</button></div></form></div>';
    }
    return $html;
}

/**
 * @param list<string> $items
 * @param array<string,mixed>|null $old
 */
function adminListEditor(
    string $title,
    string $field,
    array $items,
    string $addLabel,
    string $addButton,
    int $bookId,
    int $paragraphId,
    ?array $old
): string {
    $html = '<div class="card"><h2>' . adminEscape($title) . '</h2>';
    if (!$items) {
        $html .= '<p class="muted">Пока пусто.</p>';
    }
    foreach ($items as $index => $item) {
        $number = $index + 1;
        $value = adminOldText($old, "item:$field:$bookId:$paragraphId:" . (int)$index) ?? $item;
        $html .= '<form method="post" action="admin.php" class="item">'
            . adminHiddenContext($bookId, $paragraphId)
            . '<input type="hidden" name="action" value="update_item">'
            . '<input type="hidden" name="field" value="' . adminEscape($field) . '">'
            . '<input type="hidden" name="index" value="' . (int)$index . '">'
            . '<div class="item-head"><label for="' . adminEscape($field . '-' . $index) . '">Пункт ' . $number . '</label></div>'
            . '<textarea id="' . adminEscape($field . '-' . $index) . '" name="text" maxlength="' . ContentRepository::ITEM_MAX . '">'
            . adminEscape($value) . '</textarea>'
            . '<div class="row"><button class="primary" type="submit">Сохранить</button></div></form>'
            . '<form method="post" action="admin.php" class="inline-form">'
            . adminHiddenContext($bookId, $paragraphId)
            . '<input type="hidden" name="action" value="delete_item">'
            . '<input type="hidden" name="field" value="' . adminEscape($field) . '">'
            . '<input type="hidden" name="index" value="' . (int)$index . '">'
            . '<button class="danger" type="submit">Удалить пункт ' . $number . '</button></form>';
    }
    $addValue = adminOldText($old, "add:$field:$bookId:$paragraphId") ?? '';
    $html .= '<form method="post" action="admin.php" class="item add">'
        . adminHiddenContext($bookId, $paragraphId)
        . '<input type="hidden" name="action" value="add_item">'
        . '<input type="hidden" name="field" value="' . adminEscape($field) . '">'
        . '<label for="add-' . adminEscape($field) . '">' . adminEscape($addLabel) . '</label>'
        . '<textarea id="add-' . adminEscape($field) . '" name="text" maxlength="' . ContentRepository::ITEM_MAX . '">'
        . adminEscape($addValue) . '</textarea>'
        . '<div class="row"><button class="primary" type="submit">' . adminEscape($addButton) . '</button></div></form></div>';
    return $html;
}

/** @param array<string,mixed>|null $old */
function adminRenderFacts(ContentRepository $repo, ?array $old): void
{
    $query = trim((string)($_GET['q'] ?? ''));
    $page = adminInt($_GET['page'] ?? null);
    $result = $repo->searchFacts($query, $page);
    $html = adminFlashHtml();
    $html .= '<div class="card"><h1>Случайные факты</h1>'
        . '<p class="muted">Бот отправляет один из этих фактов по кнопке «Случайный факт». Факт не привязан к параграфу. Пустой или удалённый факт больше не выпадает.</p>'
        . '<form method="get" action="admin.php">'
        . '<input type="hidden" name="section" value="facts">'
        . '<label for="q">Поиск</label>'
        . '<input id="q" name="q" type="search" value="' . adminEscape($query) . '" maxlength="100" placeholder="Имя, факт, категория">'
        . '<div class="row"><button class="primary" type="submit">Найти</button>'
        . '<a class="btn primary" href="admin.php?section=fact&amp;id=0">Добавить факт</a></div></form></div>';

    $html .= '<p class="muted count">Найдено: ' . (int)$result['total'] . '</p>';
    if (!$result['items']) {
        $html .= '<div class="card"><p>Ничего не найдено.</p></div>';
    }
    foreach ($result['items'] as $fact) {
        $preview = $fact['fact'];
        if (mb_strlen($preview) > 180) {
            $preview = mb_substr($preview, 0, 180) . '…';
        }
        $meta = array_filter([
            $fact['category'] !== 'Общее' ? $fact['category'] : '',
            $fact['subcategory'] !== '—' ? $fact['subcategory'] : '',
        ], fn($part) => $part !== '');
        $html .= '<article class="card fact"><h2>' . adminEscape($fact['name']) . '</h2>'
            . ($meta === [] ? '' : '<p class="muted">' . adminEscape(implode(' · ', $meta)) . '</p>')
            . '<p>' . nl2br(adminEscape($preview)) . '</p>'
            . '<div class="row"><a class="btn ghost" href="admin.php?section=fact&amp;id=' . (int)$fact['id'] . '">Изменить</a>'
            . '<form method="post" action="admin.php">'
            . adminCsrfField()
            . '<input type="hidden" name="action" value="delete_fact">'
            . '<input type="hidden" name="id" value="' . (int)$fact['id'] . '">'
            . '<input type="hidden" name="q" value="' . adminEscape($query) . '">'
            . '<input type="hidden" name="page" value="' . (int)$result['page'] . '">'
            . '<button class="danger" type="submit">Удалить</button></form></div></article>';
    }
    if ($result['pages'] > 1) {
        $html .= '<nav class="pager">';
        if ($result['page'] > 1) {
            $html .= '<a class="btn ghost" href="admin.php?' . adminEscape(adminFactsQuery($query, $result['page'] - 1)) . '">Назад</a>';
        }
        $html .= '<span>Страница ' . (int)$result['page'] . ' из ' . (int)$result['pages'] . '</span>';
        if ($result['page'] < $result['pages']) {
            $html .= '<a class="btn ghost" href="admin.php?' . adminEscape(adminFactsQuery($query, $result['page'] + 1)) . '">Дальше</a>';
        }
        $html .= '</nav>';
    }
    adminRenderShell('Случайные факты', $html, true);
}

/** @param array<string,mixed>|null $old */
function adminRenderFactForm(ContentRepository $repo, ?array $old): void
{
    $id = adminInt($_GET['id'] ?? null);
    $fact = $id > 0 ? $repo->fact($id) : null;
    if ($id > 0 && $fact === null) {
        adminRenderShell('Факт', adminFlashHtml() . '<div class="card"><p>Факт не найден.</p><p><a class="btn ghost" href="admin.php?section=facts">К списку</a></p></div>', true);
        return;
    }
    $values = $fact ?? [
        'id' => 0,
        'name' => '',
        'fact' => '',
        'category' => '',
        'subcategory' => '',
        'years' => '',
        'known_for' => '',
        'tags' => '',
    ];
    if (($values['subcategory'] ?? '') === '—') {
        $values['subcategory'] = '';
    }
    if (is_array($old) && ($old['key'] ?? '') === 'fact:' . $id && is_array($old['data'] ?? null)) {
        $values = array_merge($values, $old['data']);
    }
    $html = adminFlashHtml();
    $html .= '<div class="card"><h1>' . ($id > 0 ? 'Изменить факт' : 'Новый факт') . '</h1>'
        . '<form method="post" action="admin.php">'
        . adminCsrfField()
        . '<input type="hidden" name="action" value="save_fact">'
        . '<input type="hidden" name="id" value="' . (int)($values['id'] ?? $id) . '">'
        . adminField('name', 'Имя', (string)$values['name'], 150, true)
        . adminFieldArea('fact', 'Факт', (string)$values['fact'], 10000)
        . adminField('category', 'Категория', (string)$values['category'], 100, false)
        . adminField('subcategory', 'Подкатегория', (string)$values['subcategory'], 150, false)
        . adminField('years', 'Годы жизни', (string)$values['years'], 30, false)
        . adminFieldArea('known_for', 'Чем известен', (string)$values['known_for'], 10000)
        . adminField('tags', 'Теги', (string)$values['tags'], 255, false)
        . '<div class="row"><button class="primary" type="submit">Сохранить</button>'
        . '<a class="btn ghost" href="admin.php?section=facts">К списку</a></div></form>';
    if ($id > 0) {
        $html .= '<form method="post" action="admin.php" class="inline-form">'
            . adminCsrfField()
            . '<input type="hidden" name="action" value="delete_fact">'
            . '<input type="hidden" name="id" value="' . $id . '">'
            . '<button class="danger" type="submit">Удалить факт</button></form>';
    }
    $html .= '</div>';
    adminRenderShell($id > 0 ? 'Изменить факт' : 'Новый факт', $html, true);
}

function adminField(string $name, string $label, string $value, int $max, bool $required): string
{
    return '<label for="' . adminEscape($name) . '">' . adminEscape($label) . '</label>'
        . '<input id="' . adminEscape($name) . '" name="' . adminEscape($name) . '" type="text" maxlength="' . $max . '" value="'
        . adminEscape($value) . '"' . ($required ? ' required' : '') . '>';
}

function adminFieldArea(string $name, string $label, string $value, int $max): string
{
    return '<label for="' . adminEscape($name) . '">' . adminEscape($label) . '</label>'
        . '<textarea id="' . adminEscape($name) . '" name="' . adminEscape($name) . '" maxlength="' . $max . '">'
        . adminEscape($value) . '</textarea>';
}

function adminHiddenContext(int $bookId, int $paragraphId): string
{
    return adminCsrfField()
        . '<input type="hidden" name="book" value="' . $bookId . '">'
        . '<input type="hidden" name="paragraph" value="' . $paragraphId . '">';
}

function adminCsrfField(): string
{
    return '<input type="hidden" name="csrf" value="' . adminEscape(AdminAuth::csrfToken($_SESSION)) . '">';
}

function adminRenderConfirm(ContentRepository $repo): void
{
    $pending = $_SESSION['pending'] ?? null;
    if (!is_array($pending) || !is_string($pending['action'] ?? null)) {
        adminRedirect('section=paragraphs');
    }
    $action = $pending['action'];
    $bookId = (int)($pending['book'] ?? 0);
    $paragraphId = (int)($pending['paragraph'] ?? 0);
    $field = (string)($pending['field'] ?? '');
    $index = (int)($pending['index'] ?? 0);
    $id = (int)($pending['id'] ?? 0);
    $back = adminParagraphQuery($bookId, $paragraphId);
    $title = 'Подтвердите удаление';
    $preview = '';
    if ($action === 'delete_fact') {
        $fact = $repo->fact($id);
        $title = 'Удалить факт?';
        $preview = $fact === null ? 'Факт уже удалён.' : $fact['name'] . "\n" . $fact['fact'];
        $back = adminFactsQuery((string)($pending['q'] ?? ''), (int)($pending['page'] ?? 1));
    } elseif ($action === 'clear_summary') {
        $details = $repo->details($bookId, $paragraphId);
        $title = 'Удалить пересказ?';
        $preview = is_array($details) && is_string($details['summary'] ?? null)
            ? $details['summary']
            : 'Пересказ уже удалён.';
    } elseif ($action === 'delete_item') {
        $details = $repo->details($bookId, $paragraphId);
        $items = [];
        if (is_array($details)) {
            $items = $field === 'main_points' ? $details['main_points'] : $details['answers'];
        }
        $title = ($field === 'main_points' ? 'Удалить тезис ' : 'Удалить ответ ') . ($index + 1) . '?';
        $preview = $items[$index] ?? 'Пункт уже удалён.';
    } else {
        unset($_SESSION['pending']);
        adminRedirect('section=paragraphs');
    }
    $html = adminFlashHtml()
        . '<div class="card"><h1>' . adminEscape($title) . '</h1>'
        . '<p>' . nl2br(adminEscape($preview)) . '</p>'
        . '<form method="post" action="admin.php">'
        . adminCsrfField()
        . '<input type="hidden" name="action" value="' . adminEscape($action) . '">'
        . '<input type="hidden" name="confirm" value="1">'
        . '<input type="hidden" name="book" value="' . $bookId . '">'
        . '<input type="hidden" name="paragraph" value="' . $paragraphId . '">'
        . '<input type="hidden" name="field" value="' . adminEscape($field) . '">'
        . '<input type="hidden" name="index" value="' . $index . '">'
        . '<input type="hidden" name="id" value="' . $id . '">'
        . '<input type="hidden" name="q" value="' . adminEscape((string)($pending['q'] ?? '')) . '">'
        . '<input type="hidden" name="page" value="' . (int)($pending['page'] ?? 0) . '">'
        . '<div class="row"><button class="danger" type="submit">Удалить</button>'
        . '<a class="btn ghost" href="admin.php?' . adminEscape($back . '&cancel=1') . '">Отмена</a></div>'
        . '</form></div>';
    adminRenderShell($title, $html, true);
}

function adminRenderShell(string $title, string $body, bool $loggedIn): void
{
    $nav = '';
    if ($loggedIn) {
        $section = (string)($_GET['section'] ?? 'paragraphs');
        $paragraphsClass = $section === 'paragraphs' || $section === '' ? ' class="active"' : '';
        $factsClass = $section === 'facts' || $section === 'fact' ? ' class="active"' : '';
        $importClass = $section === 'import' ? ' class="active"' : '';
        $nav = '<nav class="nav"><a' . $paragraphsClass . ' href="admin.php?section=paragraphs">Параграфы</a>'
            . '<a' . $factsClass . ' href="admin.php?section=facts">Случайные факты</a>'
            . '<a' . $importClass . ' href="admin.php?section=import">Загрузка</a>'
            . '<form method="post" action="admin.php">' . adminCsrfField()
            . '<input type="hidden" name="action" value="logout"><button type="submit">Выйти</button></form></nav>';
    }
    echo '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex, nofollow">'
        . '<link rel="icon" href="data:,">'
        . '<title>' . adminEscape($title) . '</title><style>' . adminCss() . '</style></head><body>'
        . '<header><div class="wrap top"><div><p class="brand">MAX-бот</p><p class="brand-sub">Материалы параграфов</p></div>'
        . $nav . '</div></header><main class="wrap">' . $body . '</main></body></html>';
}

function adminFlashHtml(): string
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    if (!is_array($flash) || !isset($flash['message']) || !is_string($flash['message'])) {
        return '';
    }
    $type = ($flash['type'] ?? '') === 'ok' ? 'ok' : 'err';
    return '<div class="flash ' . $type . '" role="status">' . adminEscape($flash['message']) . '</div>';
}

function adminFlash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type === 'ok' ? 'ok' : 'err', 'message' => $message];
}

/** @param array<string,mixed>|null $old */
function adminOldText(?array $old, string $key): ?string
{
    if ($old === null || ($old['key'] ?? '') !== $key || !is_array($old['data'] ?? null)) {
        return null;
    }
    $text = $old['data']['text'] ?? null;
    return is_string($text) ? $text : null;
}

function adminRedirect(string $query): never
{
    header('Location: admin.php' . ($query !== '' ? '?' . $query : ''), true, 303);
    exit;
}

function adminParagraphQuery(int $bookId, int $paragraphId): string
{
    $params = ['section' => 'paragraphs'];
    if ($bookId > 0) {
        $params['book'] = (string)$bookId;
    }
    if ($paragraphId > 0) {
        $params['paragraph'] = (string)$paragraphId;
    }
    return http_build_query($params);
}

function adminFactsQuery(string $query, int $page): string
{
    $params = ['section' => 'facts'];
    if ($query !== '') {
        $params['q'] = $query;
    }
    if ($page > 1) {
        $params['page'] = (string)$page;
    }
    return http_build_query($params);
}

function adminRequestTooLarge(): bool
{
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length < 1024) {
        return false;
    }
    if ($_POST === [] && $_FILES === []) {
        return true;
    }
    $error = $_FILES['pdf']['error'] ?? null;
    return $error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE;
}

function adminInt(mixed $value): int
{
    if (is_int($value)) {
        return max(0, $value);
    }
    if (!is_string($value) || $value === '' || !ctype_digit($value)) {
        return 0;
    }
    return (int)$value;
}

function adminSendHeaders(): void
{
    header('Content-Type: text/html; charset=UTF-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
}

function adminStartSession(): void
{
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    $directory = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/admin.php'));
    $path = rtrim($directory, '/');
    $path = ($path === '' ? '' : $path) . '/';
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('maxbot_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $path,
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function adminCss(): string
{
    return <<<'CSS'
:root { color-scheme: light; --bg: #f3f0e8; --ink: #1c2430; --muted: #5e6a75; --card: #fffdf8; --line: #e3dccb; --accent: #1d6b4f; --accent-dark: #14543d; --danger: #8d2f2f; }
* { box-sizing: border-box; }
body { margin: 0; font: 16px/1.45 "Segoe UI", system-ui, sans-serif; background: var(--bg); color: var(--ink); }
.wrap { width: min(880px, calc(100% - 24px)); margin: 0 auto; }
header { background: var(--accent); color: #fff; }
.top { display: flex; flex-wrap: wrap; gap: 12px 20px; align-items: center; justify-content: space-between; padding: 14px 0; }
.brand { margin: 0; font-size: 1.15rem; font-weight: 700; }
.brand-sub { margin: 0; opacity: .85; font-size: .9rem; }
.nav { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.nav form { margin: 0; }
.nav a, .nav button { color: #fff; background: rgba(255,255,255,.16); text-decoration: none; font-weight: 600; padding: 8px 12px; border-radius: 10px; }
.nav a.active { background: #fff; color: #0f3d2e; }
main { padding: 18px 0 48px; }
.card { background: var(--card); border: 1px solid var(--line); border-radius: 14px; padding: 16px; margin: 0 0 14px; }
h1, h2, h3 { line-height: 1.25; margin: 0 0 10px; }
h1 { font-size: 1.45rem; } h2 { font-size: 1.2rem; } h3 { font-size: 1rem; margin-top: 14px; }
p { margin: 0 0 10px; }
label { display: block; font-weight: 600; margin: 12px 0 6px; }
label.check { font-weight: 500; display: flex; gap: 8px; align-items: flex-start; }
input[type="text"], input[type="password"], input[type="search"], input[type="number"], input[type="file"], select, textarea { width: 100%; font: inherit; color: inherit; background: #fff; border: 1px solid #cfc6b4; border-radius: 10px; padding: 10px 12px; min-height: 44px; }
.stats { display: flex; flex-wrap: wrap; gap: 8px; margin: 0 0 12px; }
.stat { background: #fff; border: 1px solid var(--line); border-radius: 10px; padding: 8px 12px; }
.preview-text { white-space: pre-wrap; }
.flag { color: var(--danger); }
label.check input { width: 1.15rem; height: 1.15rem; min-height: 0; margin-top: 0.2rem; flex: 0 0 auto; }
textarea { min-height: 130px; resize: vertical; }
button, .btn { display: inline-flex; align-items: center; justify-content: center; min-height: 44px; padding: 8px 14px; border-radius: 10px; border: 1px solid transparent; font: inherit; text-decoration: none; cursor: pointer; background: #fff; color: var(--ink); }
.primary { background: var(--accent); color: #fff; }
.danger { background: #fff; color: var(--danger); border-color: #e3b4b4; }
.ghost { border-color: var(--line); }
.row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 12px; }
.inline-form { margin-top: 8px; }
.item { margin-top: 14px; padding-top: 8px; border-top: 1px solid var(--line); }
.item.add { margin-top: 18px; }
.muted { color: var(--muted); }
.count { margin: 0 0 10px; }
.flash { padding: 12px 14px; border-radius: 12px; margin: 0 0 14px; }
.flash.ok { background: #e7f6ee; color: var(--accent-dark); }
.flash.err { background: #fdecec; color: var(--danger); }
ol.plain { margin: 0; padding-left: 1.2em; }
details summary { cursor: pointer; font-weight: 600; min-height: 44px; display: flex; align-items: center; }
.pager { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-top: 8px; }
.login { max-width: 440px; margin: 6vh auto; }
@media (max-width: 640px) {
  .row button, .row .btn, .inline-form button { width: 100%; }
  .nav { width: 100%; }
  .nav a, .nav button, .nav form { flex: 1 1 auto; }
  .nav form button { width: 100%; }
}
CSS;
}
