<?php
declare(strict_types=1);

/**
 * Применяет SQL-миграции из migrations/ : php bin/migrate.php [--status] [--dry-run]
 * Запускается только из командной строки (деплой-хук, SSH); из веба недоступен.
 */

$logFile = __DIR__ . '/../logs/migrate.log';

/** Пишет строку в logs/migrate.log (и не падает, если файл недоступен). */
$log = static function (string $line) use ($logFile): void {
    @file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . '] ' . $line . "\n", FILE_APPEND | LOCK_EX);
};

$log('Старт: php ' . PHP_VERSION . ', sapi=' . PHP_SAPI . ', cwd=' . getcwd() . ', args=' . implode(' ', array_slice($argv ?? [], 1)));

// Ловим всё: предупреждения, исключения до try, фатальные ошибки.
set_error_handler(static function (int $no, string $msg, string $file, int $line) use ($log): bool {
    $log("PHP error [$no] $msg in $file:$line");
    return false;
});
set_exception_handler(static function (Throwable $e) use ($log): void {
    $log('Необработанное исключение: ' . $e);
    fwrite(STDERR, 'Миграции не выполнены: ' . $e->getMessage() . "\n");
    exit(1);
});
register_shutdown_function(static function () use ($log): void {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        $log("FATAL [{$err['type']}] {$err['message']} in {$err['file']}:{$err['line']}");
    }
});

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
    $code = $migrator->run($status, $dryRun, static function (string $line) use ($log): void {
        fwrite(STDOUT, $line . "\n");
        $log($line);
    });
    $log('Завершено, код выхода: ' . $code);
    exit($code);
} catch (Throwable $e) {
    $log('Миграции не выполнены: ' . $e);
    fwrite(STDERR, 'Миграции не выполнены: ' . $e->getMessage() . "\n");
    exit(1);
}
