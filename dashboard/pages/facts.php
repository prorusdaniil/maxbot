<?php
if (!defined('DASHBOARD_BOOT')) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../partials/ui.php';
/** @var array $admin */
$fields = [
    'category' => ['Категория', true], 'subcategory' => ['Подкатегория', true], 'name' => ['Имя', true],
    'years' => ['Годы жизни', false], 'known_for' => ['Чем известен(а)', false], 'fact' => ['Факт (его показывает бот)', false], 'tags' => ['Теги', false],
];
?>
<div id="facts-app" data-api="facts_api.php" data-csrf="<?= h(AdminSession::csrfToken()) ?>">
    <div id="flash" class="hidden rounded-xl p-4 mb-6 text-sm border"></div>

    <section data-view="list">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
            <h1 class="text-2xl font-bold text-slate-800">Случайные факты</h1>
            <div class="flex gap-2">
                <button type="button" data-act="open-import" class="<?= UI_BTN_SECONDARY ?>">Импорт из CSV</button>
                <button type="button" data-act="new" class="<?= UI_BTN ?>">Добавить</button>
            </div>
        </div>
        <div class="flex flex-wrap gap-3 mb-4">
            <input type="search" data-filter="search" placeholder="Поиск по имени, факту, тегам…" class="max-w-sm <?= UI_INPUT ?>">
            <select data-filter="category" class="max-w-xs <?= UI_INPUT ?>"></select>
        </div>
        <div class="<?= UI_CARD ?> overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Категория</th>
                        <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Имя</th>
                        <th class="px-4 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Факт</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody data-rows class="divide-y divide-slate-200"></tbody>
            </table>
        </div>
        <div class="flex items-center justify-between mt-3 text-sm text-slate-500">
            <span data-total></span>
            <div class="flex gap-2">
                <button type="button" data-act="prev" class="<?= UI_BTN_SECONDARY ?>">←</button>
                <button type="button" data-act="next" class="<?= UI_BTN_SECONDARY ?>">→</button>
            </div>
        </div>
    </section>

    <section data-view="form" class="hidden max-w-3xl">
        <h1 data-form-title class="text-2xl font-bold text-slate-800 mb-6"></h1>
        <form data-form class="<?= UI_CARD ?> p-6 space-y-4">
            <?php foreach ($fields as $key => [$label, $required]): ?>
                <label class="block text-sm font-medium text-slate-700"><?= h($label) ?>
                    <?php if (in_array($key, ['known_for', 'fact'], true)): ?>
                        <textarea name="<?= $key ?>" rows="3" class="mt-1 <?= UI_INPUT ?>"></textarea>
                    <?php else: ?>
                        <input type="text" name="<?= $key ?>" <?= $required ? 'required' : '' ?> class="mt-1 <?= UI_INPUT ?>">
                    <?php endif; ?>
                </label>
            <?php endforeach; ?>
            <div class="flex gap-2">
                <button type="submit" class="<?= UI_BTN ?>">Сохранить</button>
                <button type="button" data-act="to-list" class="<?= UI_BTN_SECONDARY ?>">Отмена</button>
            </div>
        </form>
    </section>

    <section data-view="import" class="hidden max-w-3xl">
        <h1 class="text-2xl font-bold text-slate-800 mb-2">Импорт фактов из CSV</h1>
        <p class="text-sm text-slate-500 mb-6">Файл в UTF-8, первая строка — заголовок: <code>category,subcategory,name,years,known_for,fact,tags</code> (разделитель «,» или «;»; обязательны category, subcategory, name). Все строки заливаются одной транзакцией: при ошибке в любой строке в базу не попадёт ничего.</p>
        <form data-import class="<?= UI_CARD ?> p-6 space-y-4">
            <input type="file" name="csv" accept=".csv,text/csv,text/plain" required class="block w-full text-sm">
            <fieldset class="space-y-1 text-sm text-slate-700">
                <label class="flex items-center gap-2"><input type="radio" name="mode" value="append" checked> Добавить к существующим</label>
                <label class="flex items-center gap-2"><input type="radio" name="mode" value="replace"> Заменить все существующие факты</label>
            </fieldset>
            <div class="flex gap-2">
                <button type="submit" class="<?= UI_BTN ?>">Загрузить</button>
                <button type="button" data-act="to-list" class="<?= UI_BTN_SECONDARY ?>">Отмена</button>
            </div>
        </form>
    </section>
</div>
<script src="assets/dash.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/dash.js') ?>"></script>
<script src="assets/facts.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/facts.js') ?>"></script>
