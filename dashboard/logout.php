<?php
declare(strict_types=1);

define('DASHBOARD_BOOT', true);
require __DIR__ . '/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && AdminSession::csrfValid($_POST['csrf'] ?? null)) {
    AdminSession::logout();
}
header('Location: login.php');
