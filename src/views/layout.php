<?php $assetVer = static function (string $file): string {
    $full = dirname(__DIR__, 2) . '/public/assets/' . $file;
    return is_file($full) ? (string)filemtime($full) : '1';
}; ?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title ?? 'Панель') ?> — <?= e($GLOBALS['APP_CONFIG']['app_name']) ?></title>
<link rel="icon" href="/_gw/icon">
<link rel="stylesheet" href="/assets/app.css?v=<?= $assetVer('app.css') ?>">
<link rel="stylesheet" href="/assets/grid.css?v=<?= $assetVer('grid.css') ?>">
</head>
<body class="app">
<aside class="side">
    <div class="brand">
        <svg viewBox="0 0 40 40" width="30" height="30" aria-hidden="true">
            <rect x="4" y="11" width="32" height="22" rx="3" fill="none" stroke="currentColor" stroke-width="2"/>
            <path d="M4 19h32" stroke="currentColor" stroke-width="2"/>
            <circle cx="12" cy="26" r="2" fill="currentColor"/>
            <circle cx="20" cy="26" r="2" fill="currentColor"/>
        </svg>
        <div>
            <b><?= e($GLOBALS['APP_CONFIG']['app_name']) ?></b>
            <span><?= e(hotel_info()['name']) ?></span>
        </div>
    </div>

    <nav class="nav">
        <a href="/" class="<?= ($active ?? '') === 'dash' ? 'on' : '' ?>">Обзор дня</a>
        <?php if (can('grid.view')): ?>
            <a href="/grid" class="<?= ($active ?? '') === 'grid' ? 'on' : '' ?>">Шахматка</a>
        <?php endif; ?>
        <?php if (can('booking.view')): ?>
            <a href="/bookings" class="<?= ($active ?? '') === 'bookings' ? 'on' : '' ?>">Брони</a>
            <a href="/groups" class="<?= ($active ?? '') === 'groups' ? 'on' : '' ?>">Групповые заявки</a>
        <?php endif; ?>
        <?php if (can('guest.view')): ?>
            <a href="/guests" class="<?= ($active ?? '') === 'guests' ? 'on' : '' ?>">Гости</a>
        <?php endif; ?>
        <?php if (can('rooms.view')): ?>
<a href="/rooms" class="<?= ($active ?? '') === 'rooms' ? 'on' : '' ?>">Номерной фонд</a>
<a href="/services" class="<?= ($active ?? '') === 'services' ? 'on' : '' ?>">Услуги</a>
        <?php endif; ?>
        <?php if (can('rates.view')): ?>
            <a href="/rates" class="<?= ($active ?? '') === 'rates' ? 'on' : '' ?>">Тарифы</a>
            <a href="/tariffs" class="<?= ($active ?? '') === 'tariffs' ? 'on' : '' ?>">Условия</a>
            <a href="/promos" class="<?= ($active ?? '') === 'promos' ? 'on' : '' ?>">Промокоды</a>
        <?php endif; ?>
        <?php if (can('reports.view')): ?>
            <a href="/reports" class="<?= ($active ?? '') === 'reports' ? 'on' : '' ?>">Отчёты</a>
        <?php endif; ?>
        <?php if (can('payment.view')): ?>
            <a href="/cashbox" class="<?= ($active ?? '') === 'cashbox' ? 'on' : '' ?>">Касса LitePMS</a>
        <?php endif; ?>
        <?php if (can('channels.view')): ?>
            <a href="/channels" class="<?= ($active ?? '') === 'channels' ? 'on' : '' ?>">Каналы</a>
        <?php endif; ?>
        <?php if (can('staff.manage')): ?>
            <a href="/staff" class="<?= ($active ?? '') === 'staff' ? 'on' : '' ?>">Сотрудники</a>
        <?php endif; ?>
<?php if (can('structure.manage')): ?>
<a href="/structure" class="<?= ($active ?? '') === 'structure' ? 'on' : '' ?>">Структура</a>
<?php endif; ?>
<?php if (user_company_ids() !== []): ?>
<a href="/companies" class="<?= ($active ?? '') === 'companies' ? 'on' : '' ?>">Юрлица</a>
<?php endif; ?>
<?php if (can('settings.manage')): ?>
<a href="/settings" class="<?= ($active ?? '') === 'settings' ? 'on' : '' ?>">Настройки</a>
<?php endif; ?>
<?php if (audit_can_view()): ?>
<a href="/audit" class="<?= ($active ?? '') === 'audit' ? 'on' : '' ?>">Журнал</a>
<?php endif; ?>
    </nav>

    <div class="side-foot">
        <div class="who">
            <b><?= e(user_label()) ?></b>
            <span><?= e($GLOBALS['APP_CONFIG']['roles'][user_role()] ?? user_role()) ?></span>
        </div>
        <?php if ((current_user()['via'] ?? '') === 'local'): ?>
            <form method="post" action="/logout">
                <?= csrf_field() ?>
                <button class="link" type="submit">Выйти</button>
            </form>
        <?php endif; ?>
    </div>
</aside>

<main class="main">
    <?php foreach (take_flashes() as $f): ?>
        <div class="flash flash-<?= e($f['type']) ?>"><?= e($f['message']) ?></div>
    <?php endforeach; ?>
    <?= $content ?>
</main>
<script src="/assets/app.js?v=<?= $assetVer('app.js') ?>" defer></script>
</body>
</html>
