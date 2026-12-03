<?php
if (!defined('DASHBOARD_BOOT')) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../partials/repeater.php';
require_once __DIR__ . '/../partials/selectors.php';
/** @var array $admin */
?>
<div id="details-app" data-api="details_api.php" data-csrf="<?= h(AdminSession::csrfToken()) ?>"
     data-book="<?= (int)($_GET['book'] ?? 0) ?>" data-paragraph="<?= (int)($_GET['paragraph'] ?? 0) ?>">
    <div id="flash" class="hidden rounded-xl p-4 mb-6 text-sm border"></div>

    <h1 class="text-2xl font-bold text-slate-800 mb-1">Пересказы и ответы</h1>
    <p class="text-sm text-slate-500 mb-6">Данные, которые LLM заполняет скриптом generate_details.php и которые бот показывает пользователям. Здесь их можно поправить вручную.</p>

    <div class="space-y-6">
        <?php renderBookParagraphSelect(); ?>

        <section data-view="editor" class="hidden <?= UI_CARD ?> p-6 space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 data-paragraph-title class="text-lg font-semibold text-slate-800"></h2>
                    <p data-status class="text-xs text-slate-500"></p>
                </div>
                <div class="flex gap-2">
                    <button type="button" data-act="delete" class="<?= UI_BTN_DANGER ?>">Удалить</button>
                    <button type="button" data-act="save" class="<?= UI_BTN ?>">Сохранить</button>
                </div>
            </div>

            <label class="block text-sm font-semibold text-slate-700">Пересказ (markdown)
                <textarea data-field="summary" rows="8" class="mt-1 font-normal <?= UI_INPUT ?>"></textarea>
            </label>
            <label class="block text-sm font-semibold text-slate-700">Тезисы (markdown)
                <span class="block text-xs font-normal text-slate-500">Каждый тезис отделяйте пустой строкой — бот нумерует их автоматически.</span>
                <textarea data-field="main_points" rows="8" class="mt-1 font-normal <?= UI_INPUT ?>"></textarea>
            </label>

            <div data-questions-box class="hidden bg-slate-50 border border-slate-200 rounded-lg p-3">
                <h3 class="text-sm font-semibold text-slate-700 mb-1">Вопросы параграфа</h3>
                <ol data-questions class="list-decimal pl-5 text-sm text-slate-600 space-y-1"></ol>
            </div>
            <?php renderRepeater('answers', 'Ответы на вопросы', '+ Ответ', ['' => ['textarea', 'Ответ (по одному на вопрос, в порядке вопросов)']]); ?>
        </section>
    </div>
</div>
<script src="assets/dash.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/dash.js') ?>"></script>
<script src="assets/details-editor.js?v=<?= (int)@filemtime(__DIR__ . '/../assets/details-editor.js') ?>"></script>
