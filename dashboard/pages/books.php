<?php
if (!defined('DASHBOARD_BOOT')) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../partials/repeater.php';
/** @var array $admin */
$initialBook = (int)($_GET['book'] ?? 0);
?>
<div id="books-app" data-api="books_api.php" data-csrf="<?= h(AdminSession::csrfToken()) ?>" data-book="<?= $initialBook ?>">
    <div id="flash" class="hidden rounded-xl p-4 mb-6 text-sm border"></div>

    <!-- Список книг -->
    <section data-view="list">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
            <h1 class="text-2xl font-bold text-slate-800">Книги</h1>
            <div class="flex gap-2">
                <button type="button" data-act="new-book" class="<?= UI_BTN_SECONDARY ?>">Новая книга</button>
                <button type="button" data-act="open-upload" class="<?= UI_BTN ?>">Загрузить PDF</button>
            </div>
        </div>
        <div class="<?= UI_CARD ?> overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200">
                <thead class="bg-slate-50">
                    <tr>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Название</th>
                        <th class="px-6 py-3 text-left text-xs font-semibold text-slate-500 uppercase">Параграфов</th>
                        <th class="px-6 py-3"></th>
                    </tr>
                </thead>
                <tbody data-books class="divide-y divide-slate-200"></tbody>
            </table>
        </div>
    </section>

    <!-- Загрузка PDF -->
    <section data-view="upload" class="hidden">
        <h1 class="text-2xl font-bold text-slate-800 mb-2">Загрузка книги из PDF</h1>
        <p class="text-sm text-slate-500 mb-6">Скопируйте из PDF по одному короткому фрагменту каждого вида: по ним определяются стили заголовков, вопросов и основного текста. Движок разбора: <span data-engine class="font-medium"></span></p>
        <form data-upload class="<?= UI_CARD ?> p-6 space-y-4 max-w-3xl">
            <label class="block text-sm font-medium text-slate-700">PDF-файл
                <input type="file" name="pdf" accept="application/pdf,.pdf" required class="mt-1 block w-full text-sm">
            </label>
            <label class="block text-sm font-medium text-slate-700">Название книги
                <input type="text" name="title" required maxlength="255" class="mt-1 <?= UI_INPUT ?>">
            </label>
            <label class="block text-sm font-medium text-slate-700">Заголовок параграфа (образец)
                <input type="text" name="title_sample" required class="mt-1 <?= UI_INPUT ?>">
            </label>
            <label class="block text-sm font-medium text-slate-700">Вопрос из блока вопросов (образец)
                <input type="text" name="question_sample" required class="mt-1 <?= UI_INPUT ?>">
            </label>
            <label class="block text-sm font-medium text-slate-700">Фрагмент основного текста (образец)
                <input type="text" name="text_sample" required class="mt-1 <?= UI_INPUT ?>">
            </label>
            <label class="block text-sm font-medium text-slate-700">Страницы (необязательно, например 6-16 или 1,3,5-10)
                <input type="text" name="pages" class="mt-1 <?= UI_INPUT ?>">
            </label>
            <div class="flex gap-2">
                <button type="submit" class="<?= UI_BTN ?>">Разобрать</button>
                <button type="button" data-act="to-list" class="<?= UI_BTN_SECONDARY ?>">Отмена</button>
            </div>
        </form>
    </section>

    <!-- Редактор параграфа (и для книги из БД, и для черновика из PDF) -->
    <section data-view="editor" class="hidden">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-4">
            <div>
                <button type="button" data-act="to-list" class="text-sm text-indigo-600 hover:text-indigo-800">← К списку книг</button>
                <h1 data-book-title class="text-2xl font-bold text-slate-800"></h1>
            </div>
            <button type="button" data-act="apply" class="<?= UI_BTN ?> hidden">Применить всё в базу</button>
        </div>
        <div data-draft-banner class="hidden bg-amber-50 border border-amber-200 text-amber-900 rounded-xl p-4 mb-4 text-sm"></div>

        <div class="<?= UI_CARD ?> p-6 space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-2">
                    <button type="button" data-act="prev" class="<?= UI_BTN_SECONDARY ?>">←</button>
                    <span data-position class="text-sm text-slate-600 min-w-[7rem] text-center"></span>
                    <button type="button" data-act="next" class="<?= UI_BTN_SECONDARY ?>">→</button>
                </div>
                <div class="flex gap-2">
                    <button type="button" data-act="add-paragraph" class="<?= UI_BTN_SECONDARY ?>">+ Параграф</button>
                    <button type="button" data-act="delete-paragraph" class="<?= UI_BTN_DANGER ?>">Удалить</button>
                    <button type="button" data-act="save" class="<?= UI_BTN ?>">Сохранить</button>
                </div>
            </div>

            <div class="grid grid-cols-[6rem_1fr] gap-3">
                <label class="text-sm font-medium text-slate-700">№
                    <input type="number" min="1" data-field="paragraph_id" class="mt-1 <?= UI_INPUT ?>">
                </label>
                <label class="text-sm font-medium text-slate-700">Заголовок
                    <input type="text" maxlength="255" data-field="title" class="mt-1 <?= UI_INPUT ?>">
                </label>
            </div>

            <?php renderRepeater('parts', 'Части параграфа', '+ Часть', [
                'title' => ['input', 'Подзаголовок (необязательно)'],
                'text' => ['textarea', 'Текст'],
            ]); ?>
            <?php renderRepeater('questions', 'Вопросы', '+ Вопрос', ['' => ['input', 'Текст вопроса']]); ?>
        </div>
    </section>
</div>
<script src="assets/dash.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/dash.js') ?>"></script>
<script src="assets/book-editor.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/book-editor.js') ?>"></script>
