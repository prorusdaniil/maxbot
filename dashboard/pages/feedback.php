<?php
if (!defined('DASHBOARD_BOOT')) {
    http_response_code(404);
    exit;
}

$statusFilter = $_GET['status'] ?? 'open';
if (!in_array($statusFilter, ['all', 'open', 'in_progress', 'closed', 'rejected'], true)) {
    $statusFilter = 'open';
}

// Только просмотр: записи создаёт и сливает bin/classify_feedback.php, закрывает API (POST /api.php/feedback/close).
$items = [];
$inbox = [];
$summary = ['positive' => 0, 'negative' => 0, 'total' => 0, 'pending' => 0];
$dbError = null;
try {
    $repo = FeedbackItems::fromEnv();
    $items = $repo->listItems($statusFilter, 200);
    $inbox = $repo->listInbox(true, 100);
    $summary = $repo->summary();
} catch (Throwable $e) {
    logException('Не удалось прочитать обратную связь', $e);
    $dbError = 'Не удалось загрузить данные из базы. Проверьте, что применена миграция 0005 (php bin/migrate.php).';
}

$statusLabels = ['open' => 'Открыта', 'in_progress' => 'В работе', 'closed' => 'Закрыта', 'rejected' => 'Отклонена'];
$kindLabels = ['feature' => 'Фича', 'bug' => 'Баг', 'unknown' => 'Не определено'];
?>
<div class="flex flex-col lg:flex-row justify-between items-start lg:items-center gap-4 mb-8">
    <h1 class="text-2xl font-bold text-slate-800">Обратная связь</h1>
    <nav class="flex flex-wrap gap-1 bg-indigo-800 p-1 rounded-lg">
        <?php foreach (['all' => 'Все', 'open' => 'Открытые', 'in_progress' => 'В работе', 'closed' => 'Закрытые', 'rejected' => 'Отклонённые'] as $key => $label): ?>
            <a href="<?= h('?' . http_build_query(['page' => 'feedback', 'status' => $key])) ?>"
               class="<?= $statusFilter === $key ? 'bg-indigo-600 text-white shadow' : 'text-indigo-100 hover:text-white hover:bg-indigo-700' ?> px-3 py-1.5 rounded-md text-sm font-medium transition-all">
                <?= h($label) ?>
            </a>
        <?php endforeach; ?>
    </nav>
</div>
<div>
    <?php if ($dbError !== null): ?>
        <div class="bg-amber-50 border border-amber-200 text-amber-800 rounded-xl p-4 mb-6 text-sm"><?= h($dbError) ?></div>
    <?php endif; ?>

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-6 mb-8">
        <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-6 flex flex-col justify-between">
            <span class="text-slate-500 text-xs font-bold uppercase tracking-wider mb-2">Ждут классификации</span>
            <span class="text-3xl font-extrabold text-amber-600"><?= (int)$summary['pending'] ?></span>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-6 flex flex-col justify-between">
            <span class="text-slate-500 text-xs font-bold uppercase tracking-wider mb-2">Оценки 👍 / 👎</span>
            <span class="text-3xl font-extrabold text-slate-800"><?= (int)$summary['positive'] ?> / <?= (int)$summary['negative'] ?></span>
        </div>
        <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-6 flex flex-col justify-between">
            <span class="text-slate-500 text-xs font-bold uppercase tracking-wider mb-2">Баланс оценок</span>
            <span class="text-3xl font-extrabold <?= $summary['total'] >= 0 ? 'text-emerald-600' : 'text-red-600' ?>"><?= $summary['total'] > 0 ? '+' : '' ?><?= (int)$summary['total'] ?></span>
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden mb-8">
        <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
            <h2 class="text-lg font-semibold text-slate-800">Запросы и баги</h2>
            <span class="text-xs text-slate-400">Показано: <?= count($items) ?></span>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">#</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Тип</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Запись</th>
                        <th class="px-6 py-3 text-right text-xs font-semibold text-slate-500 uppercase tracking-wider">Вес</th>
                        <th class="px-6 py-3 text-right text-xs font-semibold text-slate-500 uppercase tracking-wider">Статус</th>
                    </tr>
                </thead>
                <tbody class="bg-white divide-y divide-slate-200">
                    <?php if (!$items): ?>
                        <tr><td colspan="5" class="px-6 py-10 text-center text-slate-400">Записей пока нет</td></tr>
                    <?php endif; ?>
                    <?php foreach ($items as $item): ?>
                        <tr class="hover:bg-slate-50">
                            <td class="px-6 py-4 text-sm text-slate-500 align-top">#<?= (int)$item['id'] ?><div class="text-xs text-slate-400"><?= h($item['created_at']) ?></div></td>
                            <td class="px-6 py-4 text-sm align-top"><?= h($kindLabels[$item['kind']] ?? $item['kind']) ?></td>
                            <td class="px-6 py-4 text-sm text-slate-800 align-top max-w-xl break-words">
                                <div class="font-medium"><?= h($item['title']) ?></div>
                                <div class="text-slate-500 whitespace-pre-wrap"><?= h($item['description']) ?></div>
                                <?php if (!empty($item['pr_url'])): ?><div class="text-xs mt-1"><a class="text-indigo-600 hover:underline" href="<?= h($item['pr_url']) ?>" target="_blank" rel="noopener noreferrer">PR</a></div><?php endif; ?>
                            </td>
                            <td class="px-6 py-4 text-right text-sm font-bold text-slate-800 align-top"><?= (int)$item['weight'] ?></td>
                            <td class="px-6 py-4 text-right text-sm align-top"><?= h($statusLabels[$item['status']] ?? $item['status']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
            <h2 class="text-lg font-semibold text-slate-800">Очередь на классификацию</h2>
            <span class="text-xs text-slate-400">php bin/classify_feedback.php · показано: <?= count($inbox) ?></span>
        </div>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200">
                <tbody class="bg-white divide-y divide-slate-200">
                    <?php if (!$inbox): ?>
                        <tr><td class="px-6 py-10 text-center text-slate-400">Очередь пуста</td></tr>
                    <?php endif; ?>
                    <?php foreach ($inbox as $row): ?>
                        <tr class="hover:bg-slate-50">
                            <td class="px-6 py-4 text-sm text-slate-500 align-top whitespace-nowrap"><?= h($row['created_at']) ?><div class="text-xs text-slate-400"><?= h($row['user_name'] ?? 'Без имени') ?> · user_id: <?= (int)$row['user_id'] ?></div></td>
                            <td class="px-6 py-4 text-sm align-top"><?= h($kindLabels[$row['kind']] ?? $row['kind']) ?><?= (int)$row['attempts'] > 0 ? ' · попыток: ' . (int)$row['attempts'] : '' ?></td>
                            <td class="px-6 py-4 text-sm text-slate-800 align-top max-w-xl whitespace-pre-wrap break-words"><?= h($row['text']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
