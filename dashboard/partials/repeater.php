<?php
if (!defined('DASHBOARD_BOOT')) {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/ui.php';

/**
 * Редактируемый список строк: «+ добавить», «×» у каждой строки. Поведение — Dash.Repeater в assets/dash.js (data-repeater).
 * Поля: [ключ => ['input'|'textarea', placeholder]]. Ключ '' — одно скалярное поле (список строк).
 */
function renderRepeater(string $name, string $label, string $addLabel, array $fields): void
{
    ?>
    <div data-repeater="<?= h($name) ?>" class="space-y-2">
        <div class="flex items-center justify-between">
            <h3 class="text-sm font-semibold text-slate-700"><?= h($label) ?></h3>
            <button type="button" data-add class="text-sm text-indigo-600 hover:text-indigo-800"><?= h($addLabel) ?></button>
        </div>
        <div data-rows class="space-y-2"></div>
        <template>
            <div data-row class="flex gap-2 items-start">
                <div class="flex-1 space-y-2">
                    <?php foreach ($fields as $key => [$kind, $placeholder]): ?>
                        <?php if ($kind === 'textarea'): ?>
                            <textarea data-f="<?= h($key) ?>" rows="5" placeholder="<?= h($placeholder) ?>" class="<?= UI_INPUT ?>"></textarea>
                        <?php else: ?>
                            <input type="text" data-f="<?= h($key) ?>" placeholder="<?= h($placeholder) ?>" class="<?= UI_INPUT ?>">
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <button type="button" data-remove title="Удалить" class="text-slate-400 hover:text-red-600 text-xl leading-none px-2 py-1">×</button>
            </div>
        </template>
    </div>
    <?php
}
