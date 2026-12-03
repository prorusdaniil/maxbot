<?php
declare(strict_types=1);

define('DASHBOARD_BOOT', true);
require __DIR__ . '/bootstrap.php';

try {
    $auth = new AdminAuth(db());
    $admin = AdminSession::current($auth);
} catch (Throwable $e) {
    logException('Дашборд: ошибка БД', $e);
    http_response_code(500);
    echo 'Сервис временно недоступен.';
    exit;
}

if ($admin === null) {
    header('Location: login.php');
    exit;
}

$pages = require __DIR__ . '/pages.php';
// Страницы только для суперадмина скрываем от остальных.
$pages = array_filter($pages, static fn(array $p): bool => empty($p['superadmin']) || AdminAuth::isSuperAdmin($admin));
$slug = $_GET['page'] ?? 'stats';
if (!is_string($slug) || !isset($pages[$slug])) {
    http_response_code(404);
    $slug = null;
}
// Пока пароль временный, доступна только страница профиля.
if ($admin['must_change_password'] === 1 && $slug !== 'profile') {
    header('Location: ?page=profile');
    exit;
}

ob_start();
if ($slug === null) {
    echo '<div class="text-center text-slate-500 py-20">Страница не найдена</div>';
} else {
    require __DIR__ . '/pages/' . $pages[$slug]['file'];
}
$content = (string)ob_get_clean();
$currentSlug = $slug;

require __DIR__ . '/layout.php';
