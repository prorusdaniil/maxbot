<?php
// Отключаем вывод предупреждений для чистой работы (можно включить при отладке)
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);

require __DIR__ . '/src/bootstrap.php';

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$period = $_GET['period'] ?? 'all';
$statusFilter = $_GET['status'] ?? 'all';
if (!in_array($statusFilter, ['all', 'open', 'resolved'], true)) {
    $statusFilter = 'all';
}

$since = null;
$periodLabel = 'За всё время';
switch ($period) {
    case '1':
        $since = date('Y-m-d H:i:s', strtotime('-1 day'));
        $periodLabel = 'За 24 часа';
        break;
    case '7':
        $since = date('Y-m-d H:i:s', strtotime('-7 days'));
        $periodLabel = 'За 7 дней';
        break;
    case '30':
        $since = date('Y-m-d H:i:s', strtotime('-30 days'));
        $periodLabel = 'За 30 дней';
        break;
    case 'month':
        $since = date('Y-m-d H:i:s', strtotime('first day of this month 00:00:00'));
        $periodLabel = 'С 1 числа месяца';
        break;
    case 'all':
    default:
        $period = 'all';
        break;
}

// ---------------------------------------------------------
// ОБРАБОТКА ПЕРЕКЛЮЧЕНИЯ СТАТУСА RESOLVED
// ---------------------------------------------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $isAjax = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest'
        || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    $id = isset($_POST['id']) && ctype_digit((string)$_POST['id']) ? (int)$_POST['id'] : 0;
    $resolved = ($_POST['resolved'] ?? '0') === '1';

    try {
        $repo = Feedback::fromEnv();
        $updated = $repo->setResolved($id, $resolved);
        if (!$updated) {
            throw new RuntimeException("Отзыв #$id не найден");
        }
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'id' => $id, 'resolved' => $resolved, 'counts' => $repo->counts($since)]);
            exit;
        }
    } catch (Throwable $e) {
        logException('Не удалось обновить статус отзыва', $e);
        if ($isAjax) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Не удалось обновить статус отзыва']);
            exit;
        }
    }

    $redirectQuery = http_build_query(['period' => $period, 'status' => $statusFilter]);
    header('Location: feedback.php?' . $redirectQuery, true, 303);
    exit;
}

// ---------------------------------------------------------
// ЧТЕНИЕ ОТЗЫВОВ И СЧЁТЧИКОВ
// ---------------------------------------------------------
$counts = ['total' => 0, 'open' => 0, 'resolved' => 0];
$reviews = [];
$dbError = null;

try {
    $repo = Feedback::fromEnv();
    $counts = $repo->counts($since);
    $reviews = $repo->list($since, $statusFilter, 200);
} catch (Throwable $e) {
    logException('Не удалось прочитать отзывы', $e);
    $dbError = 'Не удалось загрузить отзывы из базы данных. Проверьте, что таблица feedback создана.';
}

function buildFilterUrl(string $period, string $status): string
{
    return '?' . http_build_query(['period' => $period, 'status' => $status]);
}
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Дашборд Отзывов</title>
    <link rel="icon" href="data:,">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
    </style>
</head>
<body class="bg-slate-50 text-slate-800 antialiased">
    <div class="min-h-screen flex flex-col">
        <!-- Шапка и Навигация -->
        <header class="bg-indigo-700 shadow-md">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-4 flex flex-col lg:flex-row justify-between items-center gap-4">
                <div class="flex items-center gap-4">
                    <h1 class="text-2xl font-bold text-white flex items-center gap-2">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z"></path>
                        </svg>
                        Дашборд Отзывов
                    </h1>
                    <a href="stats.php" class="text-xs font-medium text-indigo-100 hover:text-white bg-indigo-800/70 hover:bg-indigo-800 px-3 py-1.5 rounded-md transition-colors">
                        Статистика API →
                    </a>
                </div>
                <div class="flex flex-wrap items-center justify-center gap-3">
                    <nav class="flex flex-wrap gap-1 bg-indigo-800 p-1 rounded-lg">
                        <?php foreach (['all' => 'Всё время', '1' => '1 день', '7' => '7 дней', '30' => '30 дней', 'month' => 'С 1-го числа'] as $key => $label): ?>
                            <a href="<?= h(buildFilterUrl($key, $statusFilter)) ?>"
                               class="<?= $period === $key ? 'bg-indigo-600 text-white shadow' : 'text-indigo-100 hover:text-white hover:bg-indigo-700' ?> px-3 py-1.5 rounded-md text-sm font-medium transition-all">
                                <?= h($label) ?>
                            </a>
                        <?php endforeach; ?>
                    </nav>
                    <nav class="flex flex-wrap gap-1 bg-indigo-800 p-1 rounded-lg">
                        <?php foreach (['all' => 'Все', 'open' => 'Открытые', 'resolved' => 'Решённые'] as $key => $label): ?>
                            <a href="<?= h(buildFilterUrl($period, $key)) ?>"
                               class="<?= $statusFilter === $key ? 'bg-indigo-600 text-white shadow' : 'text-indigo-100 hover:text-white hover:bg-indigo-700' ?> px-3 py-1.5 rounded-md text-sm font-medium transition-all">
                                <?= h($label) ?>
                            </a>
                        <?php endforeach; ?>
                    </nav>
                </div>
            </div>
        </header>

        <!-- Основной Контент -->
        <main class="flex-grow max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8 w-full">
            <?php if ($dbError !== null): ?>
                <div class="bg-amber-50 border border-amber-200 text-amber-800 rounded-xl p-4 mb-6 text-sm">
                    <?= h($dbError) ?>
                </div>
            <?php endif; ?>

            <!-- Карточки Основных Показателей -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-6 mb-8">
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-6 flex flex-col justify-between">
                    <span class="text-slate-500 text-xs font-bold uppercase tracking-wider mb-2">Всего отзывов</span>
                    <span id="count-total" class="text-3xl font-extrabold text-slate-800"><?= number_format($counts['total'], 0, '.', ' ') ?></span>
                </div>
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-6 flex flex-col justify-between">
                    <span class="text-slate-500 text-xs font-bold uppercase tracking-wider mb-2">Не решённые</span>
                    <span id="count-open" class="text-3xl font-extrabold text-amber-600"><?= number_format($counts['open'], 0, '.', ' ') ?></span>
                </div>
                <div class="bg-white rounded-xl shadow-sm border border-slate-200 p-6 flex flex-col justify-between">
                    <span class="text-slate-500 text-xs font-bold uppercase tracking-wider mb-2">Решённые (resolved)</span>
                    <span id="count-resolved" class="text-3xl font-extrabold text-emerald-600"><?= number_format($counts['resolved'], 0, '.', ' ') ?></span>
                </div>
            </div>

            <!-- Таблица Отзывов -->
            <div class="bg-white rounded-xl shadow-sm border border-slate-200 overflow-hidden">
                <div class="px-6 py-4 border-b border-slate-200 flex items-center justify-between">
                    <h2 class="text-lg font-semibold text-slate-800">Отзывы пользователей</h2>
                    <span class="text-xs text-slate-400">Показано: <?= count($reviews) ?></span>
                </div>
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-slate-200">
                        <thead class="bg-slate-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Дата</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Пользователь</th>
                                <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase tracking-wider">Отзыв</th>
                                <th class="px-6 py-3 text-right text-xs font-semibold text-slate-500 uppercase tracking-wider">Resolved</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-slate-200">
                            <?php if (empty($reviews)): ?>
                                <tr>
                                    <td colspan="4" class="px-6 py-10 text-center text-slate-400">Отзывов за выбранный период пока нет</td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($reviews as $review): ?>
                                    <tr data-review-row="<?= $review['id'] ?>" class="hover:bg-slate-50 transition-colors <?= $review['resolved'] ? 'bg-slate-50/70' : '' ?>">
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-500 align-top">
                                            <div class="font-medium text-slate-700"><?= h($review['created_at']) ?></div>
                                            <div class="text-xs text-slate-400">#<?= $review['id'] ?></div>
                                        </td>
                                        <td class="px-6 py-4 whitespace-nowrap text-sm text-slate-700 align-top">
                                            <div class="font-medium text-slate-900">
                                                <?= $review['user_name'] !== null && $review['user_name'] !== '' ? h($review['user_name']) : 'Без имени' ?>
                                            </div>
                                            <div class="text-xs text-slate-400">user_id: <?= $review['user_id'] ?></div>
                                        </td>
                                        <td class="px-6 py-4 text-sm text-slate-800 align-top max-w-xl whitespace-pre-wrap break-words"><?= h($review['text']) ?></td>
                                        <td class="px-6 py-4 whitespace-nowrap text-right text-sm align-top">
                                            <form method="POST" action="<?= h(buildFilterUrl($period, $statusFilter)) ?>" class="inline-flex items-center justify-end gap-2.5">
                                                <input type="hidden" name="id" value="<?= $review['id'] ?>">
                                                <input type="hidden" name="resolved" value="<?= $review['resolved'] ? '0' : '1' ?>">
                                                <span data-badge="<?= $review['id'] ?>" class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium <?= $review['resolved'] ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' ?>">
                                                    <?= $review['resolved'] ? 'Решено' : 'Открыт' ?>
                                                </span>
                                                <label class="inline-flex items-center cursor-pointer" title="Отметить как resolved">
                                                    <input type="checkbox"
                                                           class="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 cursor-pointer"
                                                           data-toggle-resolved="<?= $review['id'] ?>"
                                                           <?= $review['resolved'] ? 'checked' : '' ?>>
                                                </label>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </main>

        <footer class="bg-white border-t border-slate-200 py-6 mt-auto">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 text-center text-sm text-slate-500">
                Отзывы пользователей бота · <?= h($periodLabel) ?>
            </div>
        </footer>
    </div>

    <script>
        document.querySelectorAll('[data-toggle-resolved]').forEach(function (checkbox) {
            checkbox.addEventListener('change', async function () {
                const id = checkbox.getAttribute('data-toggle-resolved');
                const nextResolved = checkbox.checked;
                const form = checkbox.closest('form');
                const row = document.querySelector('[data-review-row="' + id + '"]');
                const badge = document.querySelector('[data-badge="' + id + '"]');
                checkbox.disabled = true;

                try {
                    const body = new URLSearchParams({ id: id, resolved: nextResolved ? '1' : '0' });
                    const resp = await fetch(form.getAttribute('action'), {
                        method: 'POST',
                        headers: {
                            'X-Requested-With': 'XMLHttpRequest',
                            'Accept': 'application/json',
                            'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
                        },
                        body: body.toString()
                    });
                    const data = await resp.json();
                    if (!resp.ok || !data.ok) {
                        throw new Error(data.error || 'Ошибка обновления');
                    }

                    if (badge) {
                        badge.textContent = data.resolved ? 'Решено' : 'Открыт';
                        badge.className = 'inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium '
                            + (data.resolved ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800');
                    }
                    if (row) {
                        row.classList.toggle('bg-slate-50/70', !!data.resolved);
                    }
                    const hiddenResolved = form.querySelector('input[name="resolved"]');
                    if (hiddenResolved) {
                        hiddenResolved.value = data.resolved ? '0' : '1';
                    }
                    if (data.counts) {
                        const fmt = new Intl.NumberFormat('ru-RU');
                        document.getElementById('count-total').textContent = fmt.format(data.counts.total).replace(/\u00a0/g, ' ');
                        document.getElementById('count-open').textContent = fmt.format(data.counts.open).replace(/\u00a0/g, ' ');
                        document.getElementById('count-resolved').textContent = fmt.format(data.counts.resolved).replace(/\u00a0/g, ' ');
                    }
                } catch (err) {
                    checkbox.checked = !nextResolved;
                    alert('Не удалось сохранить изменение статуса. Попробуйте обновить страницу.');
                } finally {
                    checkbox.disabled = false;
                }
            });
        });
    </script>
</body>
</html>
