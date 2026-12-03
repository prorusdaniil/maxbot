<?php
declare(strict_types=1);

/**
 * Применяет SQL-миграции из migrations/ : php bin/migrate.php [--status] [--dry-run]
 * Запускается только из командной строки (деплой-хук, SSH); из веба недоступен.
 */

require_once __DIR__ . '/../src/Migrator.php';

if (!migrationsRunAllowed()) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../src/bootstrap.php';

$status = in_array('--status', $argv ?? [], true);
$dryRun = in_array('--dry-run', $argv ?? [], true);

try {
    $migrator = new Migrator(db(), BOT_ROOT . '/migrations');
    exit($migrator->run($status, $dryRun, static function (string $line): void {
        fwrite(STDOUT, $line . "\n");
    }));
} catch (Throwable $e) {
    fwrite(STDERR, 'Миграции не выполнены: ' . $e->getMessage() . "\n");
    exit(1);
}
