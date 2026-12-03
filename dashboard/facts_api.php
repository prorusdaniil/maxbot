<?php
declare(strict_types=1);

/**
 * JSON-эндпоинт случайных фактов для дашборда: список, правка, удаление, импорт из CSV.
 * Сессия, CSRF и обработка ошибок — в api_boot.php, логика — в FactsRepo.
 */
require __DIR__ . '/api_boot.php';

const FACTS_MAX_CSV_BYTES = 5 * 1024 * 1024;

apiRun('Дашборд: ошибка управления фактами', function (array $in, string $action): never {
    $facts = FactsRepo::fromEnv();

    switch ($action) {
        case 'list':
            reply($facts->list((string)($in['search'] ?? ''), (string)($in['category'] ?? ''), (int)($in['limit'] ?? 50), (int)($in['offset'] ?? 0)));

        case 'save':
            $row = $in['fact'] ?? null;
            is_array($row) || fail('Нет данных факта.', 400);
            reply(['id' => $facts->save($row)]);

        case 'delete':
            $facts->delete((int)($in['id'] ?? 0));
            reply(['ok' => true]);

        case 'import_csv':
            $file = $_FILES['csv'] ?? null;
            if (!is_array($file) || $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
                fail('Файл не загружен (проверьте размер: до ' . ini_get('upload_max_filesize') . ').');
            }
            $file['size'] <= FACTS_MAX_CSV_BYTES || fail('Файл больше 5 МБ.');
            $content = (string)file_get_contents($file['tmp_name']);
            @unlink($file['tmp_name']);
            $count = $facts->importRows(FactsRepo::parseCsv($content), ($in['mode'] ?? '') === 'replace');
            reply(['imported' => $count]);

        default:
            fail('Неизвестное действие.', 400);
    }
});
