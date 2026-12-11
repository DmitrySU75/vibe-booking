<?php $active = 'dash'; ?>
<header class="topbar">
    <div>
        <h1>Обзор дня</h1>
        <p class="muted"><?= e((new DateTimeImmutable($today))->format('d.m.Y')) ?> · <?= e(hotel_info()['name']) ?></p>
    </div>
    <?php if (can('booking.create')): ?>
        <a class="btn" href="/booking/new">Новая бронь</a>
    <?php endif; ?>
</header>

<form class="inline" method="get" action="/">
    <label>Локация
        <select name="location" data-autosubmit>
            <option value="0">Все</option>
            <?php foreach (($locations ?? []) as $loc): ?>
                <option value="<?= (int)$loc['id'] ?>" <?= (int)($locationSel ?? 0) === (int)$loc['id'] ? 'selected' : '' ?>><?= e((string)$loc['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Последних броней
        <select name="recent" data-autosubmit>
            <?php foreach ([10, 25, 50, 100] as $n): ?>
                <option value="<?= $n ?>" <?= (int)($recentLimit ?? 10) === $n ? 'selected' : '' ?>><?= $n ?></option>
            <?php endforeach; ?>
        </select>
    </label>
</form>

<section class="kpis">
    <div class="kpi">
        <span>Загрузка сегодня</span>
        <b><?= (int)$occupancy ?>%</b>
        <em><?= (int)$occupiedToday ?> из <?= (int)$roomsTotal ?> номеров</em>
    </div>
    <div class="kpi">
        <span>Заезды</span>
        <b><?= count($arrivals) ?></b>
        <em>ожидаются сегодня</em>
    </div>
    <div class="kpi">
        <span>Выезды</span>
        <b><?= count($departures) ?></b>
        <em>до 12:00</em>
    </div>
    <div class="kpi">
        <span>Выручка за месяц</span>
        <b><?= e(money($monthStats['revenue'])) ?></b>
        <em>ADR <?= e(money($monthStats['adr'])) ?> · RevPAR <?= e(money($monthStats['revpar'])) ?></em>
    </div>
</section>

<div class="cols">
    <section class="card">
        <h2>Заезды сегодня</h2>
        <?php if (!$arrivals): ?>
            <p class="empty">Заездов нет.</p>
        <?php else: ?>
            <table class="tbl">
                <thead><tr><th>Гость</th><th>Номер</th><th>Ночей</th><th>К оплате</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($arrivals as $b): ?>
                    <tr>
                        <td>
                            <b><?= e(trim(($b['last_name'] ?? '') . ' ' . ($b['first_name'] ?? '')) ?: 'Без имени') ?></b>
                            <span class="muted"><?= e($b['phone'] ?? '') ?></span>
                        </td>
                        <td><?= e($b['room_name']) ?><span class="muted"><?= e($b['type_name']) ?></span></td>
                        <td><?= nights_between((string)$b['date_in'], (string)$b['date_out']) ?></td>
                        <td><?= e(money((float)$b['total'])) ?></td>
                        <td><a class="btn btn-sm" href="/booking/<?= (int)$b['id'] ?>">Открыть</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Выезды сегодня</h2>
        <?php if (!$departures): ?>
            <p class="empty">Выездов нет.</p>
        <?php else: ?>
            <table class="tbl">
                <thead><tr><th>Гость</th><th>Номер</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($departures as $b): ?>
                    <tr>
                        <td><?= e(trim(($b['last_name'] ?? '') . ' ' . ($b['first_name'] ?? '')) ?: 'Без имени') ?></td>
                        <td><?= e($b['room_name']) ?></td>
                        <td><a class="btn btn-sm" href="/booking/<?= (int)$b['id'] ?>">Открыть</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</div>

<section class="card">
    <h2>Сейчас в отеле <span class="muted"><?= count($inHouse) ?></span></h2>
    <?php if (!$inHouse): ?>
        <p class="empty">Гостей нет.</p>
    <?php else: ?>
        <table class="tbl">
            <thead><tr><th>Гость</th><th>Телефон</th><th>Номер</th><th>Проживание</th><th>Статус</th></tr></thead>
            <tbody>
            <?php foreach ($inHouse as $b): ?>
                <tr>
                    <td><?= e(trim(($b['last_name'] ?? '') . ' ' . ($b['first_name'] ?? '')) ?: 'Без имени') ?></td>
                    <td class="mono"><?= e($b['phone'] ?? '') ?></td>
                    <td><?= e($b['room_name']) ?></td>
                    <td class="mono"><?= e(dd((string)$b['date_in'])) ?> → <?= e(dd((string)$b['date_out'])) ?></td>
                    <td><span class="pill st-<?= e($b['status']) ?>"><?= e($GLOBALS['APP_CONFIG']['booking_statuses'][$b['status']] ?? $b['status']) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Последние брони</h2>
    <table class="tbl">
        <thead><tr><th>Код</th><th>Гость</th><th>Номер</th><th>Даты</th><th>Сумма</th><th>Статус</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $b): ?>
            <tr class="rowlink" data-href="/booking/<?= (int)$b['id'] ?>">
                <td class="mono"><?= e($b['code']) ?></td>
                <td><?= e(trim(($b['last_name'] ?? '') . ' ' . ($b['first_name'] ?? '')) ?: '—') ?></td>
                <td><?= e($b['room_name']) ?></td>
                <td class="mono"><?= e(dd((string)$b['date_in'])) ?> → <?= e(dd((string)$b['date_out'])) ?></td>
                <td><?= e(money((float)$b['total'])) ?></td>
                <td><span class="pill st-<?= e($b['status']) ?>"><?= e($GLOBALS['APP_CONFIG']['booking_statuses'][$b['status']] ?? $b['status']) ?></span></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>
