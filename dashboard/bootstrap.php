<?php
declare(strict_types=1);

if (!defined('DASHBOARD_BOOT')) {
    http_response_code(404);
    exit;
}

error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
ini_set('display_errors', '0');

require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/AdminAuth.php';

/** Экранирование для вывода в HTML. */
function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** IP клиента для ограничения попыток входа. */
function clientIp(): string
{
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

AdminSession::sendHeaders();
AdminSession::start();
