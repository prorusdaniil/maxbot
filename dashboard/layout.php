<?php
declare(strict_types=1);

if (!defined('DASHBOARD_BOOT')) {
    http_response_code(404);
    exit;
}
/** @var array $pages @var array $admin @var string $content @var ?string $currentSlug */
$locked = $admin['must_change_password'] === 1;
$renderItem = static function (string $slug, array $page) use ($currentSlug, $locked): string {
    $active = $slug === $currentSlug;
    $disabled = $locked && $slug !== 'profile';
    $classes = $active ? 'bg-indigo-600 text-white' : ($disabled ? 'text-indigo-300 opacity-50 pointer-events-none' : 'text-indigo-100 hover:bg-indigo-800 hover:text-white');
    return '<a href="?page=' . h($slug) . '" title="' . h($page['title']) . '" class="flex items-center gap-3 px-3 py-2 rounded-md text-sm font-medium transition-colors ' . $classes . '">'
        . '<svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="' . h($page['icon']) . '"></path></svg>'
        . '<span class="sidebar-label">' . h($page['title']) . '</span></a>';
};
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>Дашборд<?= $currentSlug !== null ? ' · ' . h($pages[$currentSlug]['title']) : '' ?></title>
    <link rel="icon" href="data:,">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; }
        #sidebar { width: 16rem; transition: width .2s, transform .2s; }
        body.sidebar-collapsed #sidebar { width: 4.25rem; }
        body.sidebar-collapsed .sidebar-label { display: none; }
        @media (max-width: 767px) {
            #sidebar { position: fixed; z-index: 40; inset: 0 auto 0 0; transform: translateX(-100%); width: 16rem !important; }
            body.sidebar-open #sidebar { transform: translateX(0); }
            body.sidebar-collapsed .sidebar-label { display: inline; }
        }
    </style>
</head>
<body class="bg-slate-50 text-slate-800 antialiased">
<script>if (localStorage.getItem('sidebarCollapsed') === '1') document.body.classList.add('sidebar-collapsed');</script>
<div class="min-h-screen flex">
    <aside id="sidebar" class="bg-indigo-700 text-white flex flex-col shrink-0 min-h-screen">
        <div class="flex items-center justify-between px-3 py-4 border-b border-indigo-600">
            <span class="sidebar-label font-bold text-lg px-1">MaxBot</span>
            <button type="button" id="sidebar-toggle" class="p-2 rounded-md hover:bg-indigo-800" title="Свернуть / развернуть меню" aria-label="Свернуть или развернуть меню">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
            </button>
        </div>
        <nav class="flex-1 p-2 space-y-1">
            <?php foreach ($pages as $slug => $page): if (($page['place'] ?? 'main') === 'main') echo $renderItem($slug, $page); endforeach; ?>
        </nav>
        <div class="p-2 border-t border-indigo-600 space-y-1">
            <?php foreach ($pages as $slug => $page): if (($page['place'] ?? 'main') === 'bottom') echo $renderItem($slug, $page); endforeach; ?>
            <form method="post" action="logout.php">
                <input type="hidden" name="csrf" value="<?= h(AdminSession::csrfToken()) ?>">
                <button type="submit" title="Выйти" class="w-full flex items-center gap-3 px-3 py-2 rounded-md text-sm font-medium text-indigo-100 hover:bg-indigo-800 hover:text-white transition-colors">
                    <svg class="w-5 h-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"></path></svg>
                    <span class="sidebar-label">Выйти (<?= h($admin['login']) ?>)</span>
                </button>
            </form>
        </div>
    </aside>
    <div id="backdrop" class="fixed inset-0 bg-black/40 z-30 hidden md:hidden"></div>
    <div class="flex-1 min-w-0 flex flex-col">
        <div class="md:hidden bg-indigo-700 text-white px-4 py-3 flex items-center gap-3">
            <button type="button" id="mobile-open" aria-label="Открыть меню" class="p-1 rounded-md hover:bg-indigo-800">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path></svg>
            </button>
            <span class="font-semibold">MaxBot</span>
        </div>
        <main class="flex-grow max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-8">
            <?= $content ?>
        </main>
    </div>
</div>
<script>
    (function () {
        var body = document.body, backdrop = document.getElementById('backdrop');
        function mobile() { return window.matchMedia('(max-width: 767px)').matches; }
        function closeMobile() { body.classList.remove('sidebar-open'); backdrop.classList.add('hidden'); }
        document.getElementById('sidebar-toggle').addEventListener('click', function () {
            if (mobile()) { closeMobile(); return; }
            var collapsed = body.classList.toggle('sidebar-collapsed');
            localStorage.setItem('sidebarCollapsed', collapsed ? '1' : '0');
        });
        document.getElementById('mobile-open').addEventListener('click', function () {
            body.classList.add('sidebar-open'); backdrop.classList.remove('hidden');
        });
        backdrop.addEventListener('click', closeMobile);
    })();
</script>
</body>
</html>
