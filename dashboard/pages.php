<?php
declare(strict_types=1);

if (!defined('DASHBOARD_BOOT')) {
    http_response_code(404);
    exit;
}

/**
 * Реестр страниц дашборда: slug => [title, icon (svg path), file в pages/, place: main|bottom].
 * Чтобы добавить страницу, достаточно строки здесь и файла в dashboard/pages/.
 */
return [
    'stats' => [
        'title' => 'Статистика',
        'icon' => 'M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z',
        'file' => 'stats.php',
        'place' => 'main',
    ],
    'feedback' => [
        'title' => 'Отзывы',
        'icon' => 'M8 10h.01M12 10h.01M16 10h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z',
        'file' => 'feedback.php',
        'place' => 'main',
    ],
    'users' => [
        'title' => 'Пользователи',
        'icon' => 'M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z',
        'file' => 'users.php',
        'place' => 'main',
        'superadmin' => true,
    ],
    'profile' => [
        'title' => 'Профиль',
        'icon' => 'M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z',
        'file' => 'profile.php',
        'place' => 'bottom',
    ],
];
