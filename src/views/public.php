<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($hotel['name'] ?? $GLOBALS['APP_CONFIG']['app_name']) ?></title>
<link rel="icon" href="/_gw/icon">
<link rel="stylesheet" href="/assets/app.css?v=<?= is_file(dirname(__DIR__, 2) . '/public/assets/app.css') ? (string)filemtime(dirname(__DIR__, 2) . '/public/assets/app.css') : '1' ?>">
</head>
<body class="site">
<header class="site-head">
    <a class="site-brand" href="/book">
        <svg viewBox="0 0 40 40" width="26" height="26" aria-hidden="true">
            <rect x="4" y="11" width="32" height="22" rx="3" fill="none" stroke="currentColor" stroke-width="2"/>
            <path d="M4 19h32" stroke="currentColor" stroke-width="2"/>
            <circle cx="12" cy="26" r="2" fill="currentColor"/>
        </svg>
        <span><?= e($hotel['name'] ?? '') ?></span>
    </a>
    <div class="site-contacts">
        <?php if (!empty($hotel['phone'])): ?><a href="tel:<?= e(preg_replace('/[^\d\+]/', '', $hotel['phone']) ?? '') ?>"><?= e($hotel['phone']) ?></a><?php endif; ?>
        <?php if (!empty($hotel['email'])): ?><a href="mailto:<?= e($hotel['email']) ?>"><?= e($hotel['email']) ?></a><?php endif; ?>
        <a href="/" class="muted">Кабинет</a>
    </div>
</header>
<main class="site-main">
    <?php foreach (($flash ?? take_flashes()) as $f): ?>
        <div class="flash flash-<?= e($f['type']) ?>"><?= e($f['message']) ?></div>
    <?php endforeach; ?>
    <?= $content ?>
</main>
<footer class="site-foot">
    <span><?= e($hotel['name'] ?? '') ?></span>
    <span>Прямое бронирование · без комиссии посредников</span>
</footer>
<script src="/assets/app.js" defer></script>
</body>
</html>
