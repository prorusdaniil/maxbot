<?php
/**
 * Необязательная замена .env, если на хостинге неудобны файлы с точкой.
 * Скопируйте в config.php и заполните. config.php по HTTP закрыт .htaccess.
 * Не коммитьте config.php.
 */
return [
    'MAX_BOT_TOKEN' => '',
    'MAX_WEBHOOK_SECRET' => '',
    'DEEPSEEK_API_KEY' => '',
    'DB_HOST' => 'localhost',
    'DB_NAME' => 'books',
    'DB_USER' => '',
    'DB_PASS' => '',
    'ADMIN_LOGIN' => '',
    'ADMIN_PASSWORD' => '',
];
