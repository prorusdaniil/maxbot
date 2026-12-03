<?php
if (!defined('DASHBOARD_BOOT')) {
    http_response_code(404);
    exit;
}
/** @var AdminAuth $auth @var array $admin */

$error = null;
$notice = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!AdminSession::csrfValid($_POST['csrf'] ?? null)) {
        $error = 'Сессия устарела, обновите страницу.';
    } else {
        $action = (string)($_POST['action'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        $password = (string)($_POST['password'] ?? '');
        if ($action === 'create') {
            $login = trim((string)($_POST['login'] ?? ''));
            $error = $auth->createAdmin($login, $password);
            $notice = $error === null ? "Пользователь $login создан. При первом входе он должен сменить пароль." : null;
        } elseif ($action === 'reset') {
            $error = $auth->resetPassword($id, $password);
            $notice = $error === null ? 'Пароль изменён, при следующем входе пользователь задаст новый.' : null;
        } elseif ($action === 'delete') {
            $error = $id === (int)$admin['id'] ? 'Себя удалить нельзя.' : $auth->deleteAdmin($id);
            $notice = $error === null ? 'Пользователь удалён.' : null;
        }
    }
}
$users = $auth->listAdmins();
$inputClass = 'rounded-lg border border-slate-300 px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500';
?>
<div>
    <h1 class="text-2xl font-bold text-slate-800 mb-6">Пользователи дашборда</h1>

    <?php if ($notice !== null): ?>
        <div class="bg-emerald-50 border border-emerald-200 text-emerald-800 rounded-xl p-4 mb-6 text-sm"><?= h($notice) ?></div>
    <?php endif; ?>
    <?php if ($error !== null): ?>
        <div class="bg-red-50 border border-red-200 text-red-700 rounded-xl p-4 mb-6 text-sm"><?= h($error) ?></div>
    <?php endif; ?>

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-x-auto mb-8">
        <table class="min-w-full divide-y divide-slate-200">
            <thead class="bg-slate-50">
                <tr>
                    <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Логин</th>
                    <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Создан</th>
                    <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Пароль</th>
                    <th class="px-6 py-3 text-right text-xs font-semibold text-slate-500 uppercase">Действия</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-200">
                <?php foreach ($users as $u): ?>
                    <tr>
                        <td class="px-6 py-3 text-sm font-medium text-slate-900"><?= h($u['login']) ?><?= $u['login'] === AdminAuth::SUPERADMIN ? ' <span class="text-xs text-indigo-600">суперадмин</span>' : '' ?></td>
                        <td class="px-6 py-3 text-sm text-slate-500"><?= h($u['created_at']) ?></td>
                        <td class="px-6 py-3 text-sm text-slate-500"><?= $u['must_change_password'] ? 'временный' : 'постоянный' ?></td>
                        <td class="px-6 py-3 text-sm">
                            <div class="flex flex-wrap justify-end gap-2">
                                <form method="post" action="?page=users" class="flex gap-2">
                                    <input type="hidden" name="csrf" value="<?= h(AdminSession::csrfToken()) ?>">
                                    <input type="hidden" name="action" value="reset">
                                    <input type="hidden" name="id" value="<?= $u['id'] ?>">
                                    <input type="text" name="password" required maxlength="200" autocomplete="off" placeholder="Новый пароль" class="<?= $inputClass ?>">
                                    <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg px-3 py-2">Сменить</button>
                                </form>
                                <?php if ($u['login'] !== AdminAuth::SUPERADMIN && $u['id'] !== (int)$admin['id']): ?>
                                    <form method="post" action="?page=users" onsubmit="return confirm('Удалить пользователя <?= h($u['login']) ?>?')">
                                        <input type="hidden" name="csrf" value="<?= h(AdminSession::csrfToken()) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $u['id'] ?>">
                                        <button type="submit" class="bg-red-600 hover:bg-red-700 text-white rounded-lg px-3 py-2">Удалить</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <form method="post" action="?page=users" class="bg-white rounded-xl shadow-sm border border-slate-200 p-6 max-w-lg space-y-4">
        <h2 class="text-lg font-semibold text-slate-800">Новый пользователь</h2>
        <input type="hidden" name="csrf" value="<?= h(AdminSession::csrfToken()) ?>">
        <input type="hidden" name="action" value="create">
        <input type="text" name="login" required maxlength="64" autocomplete="off" placeholder="Логин" class="w-full <?= $inputClass ?>">
        <input type="text" name="password" required maxlength="200" autocomplete="off" placeholder="Временный пароль" class="w-full <?= $inputClass ?>">
        <p class="text-xs text-slate-500">Пароль подчиняется тем же правилам стойкости; при первом входе пользователь обязан его сменить.</p>
        <button type="submit" class="bg-indigo-600 hover:bg-indigo-700 text-white font-medium rounded-lg px-5 py-2.5">Добавить</button>
    </form>
</div>
