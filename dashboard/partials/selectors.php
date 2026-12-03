<?php
if (!defined('DASHBOARD_BOOT')) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/ui.php';

/**
 * Выбор книги, затем параграфа. Списки наполняет JS страницы (data-select="book" / "paragraph").
 */
function renderBookParagraphSelect(): void
{
    ?>
    <div class="<?= UI_CARD ?> p-4 grid gap-3 sm:grid-cols-2">
        <label class="text-sm font-medium text-slate-700">Книга
            <select data-select="book" class="mt-1 <?= UI_INPUT ?>"></select>
        </label>
        <label class="text-sm font-medium text-slate-700">Параграф
            <select data-select="paragraph" class="mt-1 <?= UI_INPUT ?>" disabled></select>
        </label>
    </div>
    <?php
}
