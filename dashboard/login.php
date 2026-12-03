<?php
declare(strict_types=1);

define('DASHBOARD_BOOT', true);
require __DIR__ . '/bootstrap.php';

$error = null;
try {
    $auth = new AdminAuth(db());
    if (AdminSession::current($auth) !== null) {
        header('Location: index.php');
        exit;
    }

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $login = (string)($_POST['login'] ?? '');
        $password = (string)($_POST['password'] ?? '');
        if (!AdminSession::csrfValid($_POST['csrf'] ?? null)) {
            $error = 'Сессия устарела, попробуйте ещё раз.';
        } else {
            try {
                $admin = $auth->attempt($login, $password, clientIp());
                if ($admin !== null) {
                    AdminSession::login($admin);
                    header('Location: index.php');
                    exit;
                }
                usleep(random_int(200000, 500000));
                $error = 'Неверный логин или пароль.';
            } catch (RuntimeException $e) {
                if ($e->getMessage() !== 'locked') {
                    throw $e;
                }
                $error = 'Слишком много неудачных попыток. Попробуйте позже.';
            }
        }
    }
} catch (Throwable $e) {
    logException('Дашборд: ошибка входа', $e);
    http_response_code(500);
    $error = 'Сервис временно недоступен.';
}
$csrf = AdminSession::csrfToken();
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Вход · Дашборд</title>
    <link rel="icon" href="data:,">
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-slate-50 text-slate-800 antialiased">
<div class="min-h-screen flex items-center justify-center px-4">
    <form method="post" action="login.php" class="w-full max-w-sm bg-white rounded-xl shadow-sm border border-slate-200 p-8 space-y-5">
        <h1 class="text-2xl font-bold text-slate-800">Вход в дашборд</h1>
        <?php if ($error !== null): ?>
            <div class="bg-red-50 border border-red-200 text-red-700 rounded-lg p-3 text-sm"><?= h($error) ?></div>
        <?php endif; ?>
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
        <label class="block text-sm font-medium text-slate-700">Логин
            <input type="text" name="login" autocomplete="username" required maxlength="64" autofocus
                   class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </label>
        <label class="block text-sm font-medium text-slate-700">Пароль
            <input type="password" name="password" autocomplete="current-password" required maxlength="200"
                   class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </label>
        <button type="submit" class="w-full bg-indigo-600 hover:bg-indigo-700 text-white font-medium rounded-lg py-2.5 transition-colors">Войти</button>
    </form>
</div>
</body>
</html>
