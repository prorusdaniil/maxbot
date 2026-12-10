<?php
declare(strict_types=1);

/**
 * Пакетная классификация отзывов пользователей (запускать по cron, например раз в сутки).
 *
 *   php bin/classify_feedback.php               # разобрать до 100 необработанных сообщений
 *   php bin/classify_feedback.php --limit=200   # другой размер порции
 *   php bin/classify_feedback.php --dry-run     # показать решения, ничего не записывая в БД
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../src/bootstrap.php';

$dryRun = in_array('--dry-run', $argv ?? [], true);
$limit = 100;
foreach ($argv ?? [] as $arg) {
    if (preg_match('/^--limit=(\d+)$/', $arg, $m)) {
        $limit = max(1, (int)$m[1]);
    }
}

$pdo = db();
$lock = $pdo->query("SELECT GET_LOCK('maxbot_feedback_classify', 0)")->fetchColumn();
if ((int)$lock !== 1) {
    fwrite(STDERR, "Классификатор уже запущен\n");
    exit(1);
}

try {
    $classifier = new FeedbackClassifier(FeedbackItems::fromEnv(), createLlmClient());
    $stats = $classifier->run($limit, $dryRun, static function (string $line): void {
        fwrite(STDOUT, $line . "\n");
    });
    fwrite(STDOUT, ($dryRun ? '[dry-run] ' : '') . json_encode($stats, JSON_UNESCAPED_UNICODE) . "\n");
    exit($stats['failed'] > 0 ? 2 : 0);
} catch (Throwable $e) {
    logException('classify_feedback.php', $e);
    fwrite(STDERR, 'Ошибка: ' . $e->getMessage() . "\n");
    exit(1);
} finally {
    $pdo->query("SELECT RELEASE_LOCK('maxbot_feedback_classify')");
}
