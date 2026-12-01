<?php
/** @var string $title */
$user = Auth::user();
$active = $active ?? '';
$title = $title ?? 'BoviID';

// Small inline icons: no icon font, no extra requests, colour follows the text.
$ico = static function (string $path): string {
    return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"'
        . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $path . '</svg>';
};

$icons = [
    'dashboard' => '<rect x="3.5" y="3.5" width="7" height="7" rx="2"/><rect x="13.5" y="3.5" width="7" height="7" rx="2"/>'
        . '<rect x="3.5" y="13.5" width="7" height="7" rx="2"/><rect x="13.5" y="13.5" width="7" height="7" rx="2"/>',
    'chart' => '<path d="M5 20v-6"/><path d="M12 20V9"/><path d="M19 20v-10"/><path d="M3.5 20.5h17"/>',
    'today' => '<rect x="4" y="5.5" width="16" height="14.5" rx="2"/>'
        . '<path d="M8 3.5v4M16 3.5v4M4 10h16"/>'
        . '<path d="M8.5 14h2M13.5 14h2M8.5 17h2"/>',
    'report' => '<path d="M7 3.5h7l4 4V20a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V4.5a1 1 0 0 1 1-1z"/>'
        . '<path d="M14 3.5V8h4M9 12h6M9 15h6M9 18h4"/>',
    'search' => '<circle cx="11" cy="11" r="6.5"/><path d="M20 20l-4.3-4.3"/>',
    'qr' => '<path d="M4 9V5.5A1.5 1.5 0 0 1 5.5 4H9M15 4h3.5A1.5 1.5 0 0 1 20 5.5V9"/>'
        . '<path d="M20 15v3.5a1.5 1.5 0 0 1-1.5 1.5H15M9 20H5.5A1.5 1.5 0 0 1 4 18.5V15"/>'
        . '<rect x="8" y="8" width="8" height="8" rx="1.5"/>',
    'upload' => '<path d="M12 15.5V4"/><path d="M7.8 8.2L12 4l4.2 4.2"/>'
        . '<path d="M4 16v2.6A1.4 1.4 0 0 0 5.4 20h13.2A1.4 1.4 0 0 0 20 18.6V16"/>',
    'users' => '<circle cx="9" cy="8" r="3.2"/>'
        . '<path d="M3.5 19.5c.7-3.2 3-4.9 5.5-4.9s4.8 1.7 5.5 4.9"/>'
        . '<path d="M15.5 5.4a3.2 3.2 0 0 1 0 5.2M17.6 14.9c1.6.7 2.6 2.2 2.9 4.6"/>',
    'shield' => '<path d="M12 3l7 3v5c0 4.4-3 7.6-7 9-4-1.4-7-4.6-7-9V6l7-3z"/>'
        . '<path d="M9.5 12l1.8 1.8L15 10"/>',
    'logout' => '<path d="M14 8V6a2 2 0 0 0-2-2H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h6a2 2 0 0 0 2-2v-2"/>'
        . '<path d="M9.5 12H20"/><path d="M17 9l3 3-3 3"/>',
];

// Brand mark: an ear tag — the physical object every animal wears, which is
// exactly what this product is: its digital double. The tag is punched with
// the monogram, and its clipped corner + hole keep the silhouette readable at
// 28 px. The login page shows the same tag as a rotating 3D plate.
$tagMark = '<svg class="brand-tag" viewBox="0 0 32 38" aria-hidden="true" focusable="false">'
    . '<path fill="currentColor" fill-rule="evenodd"'
    . ' d="M8 3h10l12 12v16.5a4.5 4.5 0 0 1-4.5 4.5h-18A4.5 4.5 0 0 1 3 31.5V7.5A4.5 4.5 0 0 1 7.5 3H8Z'
    . 'M21.5 10.55a2.05 2.05 0 1 0 0 4.1 2.05 2.05 0 0 0 0-4.1Z"/>'
    . '<text x="14" y="28.4" text-anchor="middle" font-size="18" font-weight="800"'
    . ' font-family="ui-sans-serif,system-ui,-apple-system,\'Segoe UI\',Roboto,sans-serif"'
    . ' fill="var(--brand-mark-bg, #fff)">B</text>'
    . '</svg>';

$brandName = '<span class="brand-name">Bovi<span class="brand-id">ID</span></span>';

// One navigation list, rendered by both the sidebar and the bottom tab bar.
$navItems = [];
if ($user !== null) {
    // Egor's page. is_file() keeps the menu honest until that branch is merged.
    if (Auth::canView('today') && is_file(__DIR__ . '/today.php')) {
        $navItems[] = ['key' => 'today', 'label' => 'Дела на сегодня', 'short' => 'Сегодня', 'href' => url('pages/today.php'), 'icon' => 'today'];
    }
    if (Auth::canView('dashboard')) {
        $navItems[] = ['key' => 'dashboard', 'label' => 'Стадо', 'short' => 'Стадо', 'href' => url('pages/dashboard.php'), 'icon' => 'dashboard'];
    }
    if (Auth::canView('analytics')) {
        $navItems[] = ['key' => 'analytics', 'label' => 'Аналитика', 'short' => 'Аналитика', 'href' => url('pages/analytics.php'), 'icon' => 'chart'];
    }
    if (Auth::canView('report') && is_file(__DIR__ . '/report.php')) {
        $navItems[] = ['key' => 'report', 'label' => 'Отчёт за период', 'short' => 'Отчёт', 'href' => url('pages/report.php'), 'icon' => 'report'];
    }
    if (Auth::canView('animals')) {
        $navItems[] = ['key' => 'search', 'label' => 'Поиск', 'short' => 'Поиск', 'href' => url('pages/search.php'), 'icon' => 'search'];
    }
    // "Паспорт" is deliberately absent: a passport needs a selected animal and
    // is opened from search / lists, so a bare link would be meaningless.
    if (Auth::canView('qr')) {
        $navItems[] = ['key' => 'qr', 'label' => 'QR-бирки', 'short' => 'QR', 'href' => url('pages/qr.php'), 'icon' => 'qr'];
    }
    if (Auth::canView('import')) {
        $navItems[] = ['key' => 'import', 'label' => 'Импорт', 'short' => 'Импорт', 'href' => url('pages/import.php'), 'icon' => 'upload'];
    }
    if (Auth::can('users.view')) {
        $navItems[] = ['key' => 'users', 'label' => 'Пользователи', 'short' => 'Пользователи', 'href' => url('pages/users.php'), 'icon' => 'users'];
    }
    // The roles matrix is admin-only (roles.manage is never grantable to custom roles).
    if (Auth::can('roles.manage')) {
        $navItems[] = ['key' => 'roles', 'label' => 'Роли', 'short' => 'Роли', 'href' => url('pages/roles.php'), 'icon' => 'shield'];
    }
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#ffffff">
    <title><?= e($title) ?> — BoviID</title>
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
</head>
<body>
<a class="skip-link" href="#main">Перейти к содержимому</a>
<div class="shell">
    <?php if ($user !== null): ?>
        <aside class="sidenav">
            <a class="brand" href="<?= e(url(Auth::homePath())) ?>" title="BoviID">
                <span class="brand-mark"><?= $tagMark ?></span>
                <?= $brandName ?>
            </a>
            <nav class="nav" aria-label="Основная навигация">
                <?php foreach ($navItems as $item): ?>
                    <a class="nav-link<?= $active === $item['key'] ? ' active' : '' ?>"
                       href="<?= e($item['href']) ?>"
                       title="<?= e($item['label']) ?>"<?= $active === $item['key'] ? ' aria-current="page"' : '' ?>>
                        <?= $ico($icons[$item['icon']]) ?>
                        <span class="nav-label"><?= e($item['label']) ?></span>
                    </a>
                <?php endforeach; ?>
            </nav>
            <div class="sidenav-foot">
                <span class="avatar" aria-hidden="true"><?= e(mb_substr((string)$user['full_name'], 0, 1)) ?></span>
                <span class="user-name"><?= e($user['full_name']) ?></span>
                <span class="role"><?= e(role_display($user['role'])) ?></span>
                <form method="post" action="<?= e(url('pages/logout.php')) ?>" class="inline">
                    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                    <button class="link-btn" type="submit" title="Выйти из системы">
                        <?= $ico($icons['logout']) ?><span>Выйти</span>
                    </button>
                </form>
            </div>
        </aside>
    <?php endif; ?>

    <div class="shell-main">
        <header class="topbar<?= $user !== null ? ' has-sidenav' : '' ?>">
            <a class="brand" href="<?= e(url(Auth::homePath())) ?>">
                <span class="brand-mark"><?= $tagMark ?></span>
                <?= $brandName ?>
            </a>
            <?php if ($user !== null): ?>
                <div class="userbox">
                    <span class="user-name"><?= e($user['full_name']) ?></span>
                    <span class="role"><?= e(role_display($user['role'])) ?></span>
                    <form method="post" action="<?= e(url('pages/logout.php')) ?>" class="inline">
                        <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
                        <button class="link-btn" type="submit" title="Выйти из системы">
                            <?= $ico($icons['logout']) ?><span>Выйти</span>
                        </button>
                    </form>
                    <div class="push-controls" data-push-root
                         data-api-url="<?= e(url('api/push.php')) ?>"
                         data-sw-url="<?= e(url('sw.js')) ?>"
                         data-scope="<?= e(url('')) ?>"
                         data-csrf="<?= e(csrf_token()) ?>">
                        <button class="link-btn" type="button" data-push-enable>Включить уведомления</button>
                        <button class="link-btn" type="button" data-push-test hidden>Тест</button>
                        <span data-push-state class="muted">Проверка…</span>
                    </div>
                </div>
            <?php endif; ?>
        </header>
        <main class="page" id="main">
