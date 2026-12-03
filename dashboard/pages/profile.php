<?php
if (!defined('DASHBOARD_BOOT')) {
    http_response_code(404);
    exit;
}
/** @var AdminAuth $auth @var array $admin */

$error = null;
$success = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!AdminSession::csrfValid($_POST['csrf'] ?? null)) {
        $error = 'Сессия устарела, обновите страницу.';
    } else {
        $error = $auth->changePassword(
            (int)$admin['id'],
            (string)($_POST['current'] ?? ''),
            (string)($_POST['new'] ?? ''),
            (string)($_POST['repeat'] ?? '')
        );
        if ($error === null) {
            AdminSession::login(['id' => (int)$admin['id'], 'login' => $admin['login'], 'must_change_password' => 0]);
            $admin['must_change_password'] = 0;
            $success = true;
        }
    }
}
?>
<div class="max-w-lg">
    <h1 class="text-2xl font-bold text-slate-800 mb-2">Профиль</h1>
    <p class="text-slate-500 mb-6">Администратор: <span class="font-medium text-slate-700"><?= h($admin['login']) ?></span></p>

    <?php if ($admin['must_change_password'] === 1): ?>
        <div class="bg-amber-50 border border-amber-200 text-amber-800 rounded-xl p-4 mb-6 text-sm">Пароль временный. Задайте новый, чтобы продолжить работу.</div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-xl p-4 mb-6 text-sm">Пароль изменён.</div>
    <?php endif; ?>
    <?php if ($error !== null): ?>
        <div class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-4 mb-6 text-sm"><?= h($error) ?></div>
    <?php endif; ?>

    <form method="post" action="?page=profile" class="bg-white rounded-xl shadow-sm border border-slate-200 p-6 space-y-5">
        <h2 class="text-lg font-semibold text-slate-800">Смена пароля</h2>
        <input type="hidden" name="csrf" value="<?= h(AdminSession::csrfToken()) ?>">
        <label class="block text-sm font-medium text-slate-700">Текущий пароль
            <input type="password" name="current" autocomplete="current-password" required maxlength="200"
                   class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </label>
        <label class="block text-sm font-medium text-slate-700">Новый пароль
            <input type="password" name="new" autocomplete="new-password" required maxlength="200"
                   class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </label>
        <label class="block text-sm font-medium text-slate-700">Повторите новый пароль
            <input type="password" name="repeat" autocomplete="new-password" required maxlength="200"
                   class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 focus:outline-none focus:ring-2 focus:ring-indigo-500">
        </label>
        <p class="text-xs text-slate-500">От 12 до 72 байт; не менее трёх видов символов (строчные, заглавные, цифры, знаки) либо от 16 символов; без логина и распространённых паролей.</p>
        <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white font-medium rounded-lg px-5 py-2.5 transition-colors">Сменить пароль</button>
    </form>
</div>
