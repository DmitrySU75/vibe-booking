<?php $active = 'bookings'; ?>
<header class="topbar">
    <div>
        <h1>Где бронируем?</h1>
        <p class="muted">
            Заезд <?= e(dd($dateIn)) ?> → <?= e(dd($dateOut)) ?>,
            гостей <?= (int)$guests ?>
        </p>
    </div>
    <a class="btn btn-ghost" href="/grid">К шахматке</a>
</header>

<div class="place-grid">
    <?php foreach ($places as $place): ?>
        <a class="place-card card" href="/booking/new?<?= e(http_build_query([
            'location' => (int)$place['id'],
            'in' => $dateIn,
            'out' => $dateOut,
            'guests' => (int)$guests,
            'kind' => $kind === 'HOUR' ? 'hour' : 'night',
        ])) ?>">
            <span class="place-name"><?= e($place['name']) ?></span>
            <span class="place-meta">
                <?php if ($place['rooms'] === 0): ?>
                    номеров пока нет
                <?php else: ?>
                    свободно <?= (int)$place['free'] ?> из <?= (int)$place['rooms'] ?>
                <?php endif; ?>
            </span>
            <span class="place-go">Выбрать →</span>
        </a>
    <?php endforeach; ?>
</div>
