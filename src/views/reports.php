<?php $active = 'reports'; ?>
<header class="topbar">
    <div>
        <h1>Отчёты</h1>
        <p class="muted"><?= e(dd($from)) ?> — <?= e(dd($to)) ?> · <?= (int)$stats['days'] ?> дней</p>
    </div>
</header>

<form class="card filters" method="get" action="/reports">
    <label>Локация
        <select name="location" data-autosubmit data-reset-direction>
            <option value="0">Все</option>
            <?php foreach ($locations as $l): ?>
                <option value="<?= (int)$l['id'] ?>" <?= (int)($locationSel ?? 0) === (int)$l['id'] ? 'selected' : '' ?>><?= e($l['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>С <input type="date" name="from" value="<?= e($from) ?>"></label>
    <label>По <input type="date" name="to" value="<?= e($to) ?>"></label>
    <label>Направление
        <select name="direction">
            <option value="0">Все</option>
            <?php foreach ($directions as $d): ?>
                <option value="<?= (int)$d['id'] ?>" <?= (int)($directionSel ?? 0) === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button class="btn" type="submit">Пересчитать</button>
</form>

<section class="kpis">
    <div class="kpi"><span>Загрузка</span><b><?= (float)$stats['occupancy'] ?>%</b><em><?= (int)$stats['occupied_nights'] ?> ночей продано из <?= (int)($stats['rooms_total'] * $stats['days']) ?></em></div>
    <div class="kpi"><span>Выручка броней</span><b><?= e(money($stats['revenue'])) ?></b><em>поступления <?= e(money($stats['cash'])) ?></em></div>
    <div class="kpi"><span>ADR</span><b><?= e(money($stats['adr'])) ?></b><em>средний чек за ночь</em></div>
    <div class="kpi"><span>RevPAR</span><b><?= e(money($stats['revpar'])) ?></b><em>доход на номер</em></div>
    <div class="kpi"><span>Дебиторка</span><b><?= e(money((float)$stats['debt_total'])) ?></b><em>не оплачено по живым броням</em></div>
</section>

<p><a class="btn btn-sm" href="/reports/export.csv?<?= e(http_build_query(['from' => $from, 'to' => $to, 'location' => $locationSel ?: 0, 'direction' => $directionSel ?: 0])) ?>">Выгрузить CSV</a></p>

<div class="cols">
    <section class="card">
        <h2>Источники броней</h2>
        <?php if (!$stats['sources']): ?>
            <p class="empty">За период броней нет.</p>
        <?php else: ?>
            <table class="tbl">
                <thead><tr><th>Источник</th><th>Броней</th><th>Выручка</th><th>Доля</th></tr></thead>
                <tbody>
                <?php foreach ($stats['sources'] as $s):
                    $share = $stats['revenue'] > 0 ? round((float)$s['revenue'] / $stats['revenue'] * 100) : 0; ?>
                    <tr>
                        <td><?= e($GLOBALS['APP_CONFIG']['sources'][$s['source']] ?? $s['source']) ?></td>
                        <td><?= (int)$s['cnt'] ?></td>
                        <td><?= e(money((float)$s['revenue'])) ?></td>
                        <td>
                            <div class="bar"><i style="width:<?= (int)$share ?>%"></i></div>
                            <span class="muted"><?= (int)$share ?>%</span>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Категории</h2>
        <?php if (!$stats['by_type']): ?>
            <p class="empty">За период броней нет.</p>
        <?php else: ?>
            <table class="tbl">
                <thead><tr><th>Категория</th><th>Броней</th><th>Выручка</th></tr></thead>
                <tbody>
                <?php foreach ($stats['by_type'] as $t): ?>
                    <tr>
                        <td><?= e($t['name']) ?></td>
                        <td><?= (int)$t['cnt'] ?></td>
                        <td><?= e(money((float)$t['revenue'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Каналы продаж</h2>
        <?php if (!$stats['channels']): ?>
            <p class="empty">За период броней нет.</p>
        <?php else: ?>
            <table class="tbl">
                <thead><tr><th>Канал</th><th>Броней</th><th>Выручка</th></tr></thead>
                <tbody>
                <?php foreach ($stats['channels'] as $c): ?>
                    <tr>
                        <td><?= e((string)$c['name']) ?></td>
                        <td><?= (int)$c['cnt'] ?></td>
                        <td><?= e(money((float)$c['revenue'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</div>

<section class="card">
    <h2>Дебиторка по живым броням</h2>
    <?php if (!$stats['debts']): ?>
        <p class="empty">Долгов нет — все живые брони оплачены.</p>
    <?php else: ?>
        <table class="tbl">
            <thead><tr><th>Бронь</th><th>Заезд</th><th>Сумма</th><th>Оплачено</th><th>Долг</th></tr></thead>
            <tbody>
            <?php foreach ($stats['debts'] as $d): ?>
                <tr>
                    <td><a class="link" href="/booking/<?= (int)$d['id'] ?>">#<?= (int)$d['id'] ?> <?= e((string)$d['code']) ?></a></td>
                    <td><?= e(dd((string)$d['date_in'])) ?> — <?= e(dd((string)$d['date_out'])) ?></td>
                    <td><?= e(money((float)$d['total'])) ?></td>
                    <td><?= e(money((float)$d['paid'])) ?></td>
                    <td><b><?= e(money(max(0.0, (float)$d['total'] - (float)$d['paid']))) ?></b></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Занятость по дням</h2>
    <div class="chart">
        <?php
        $max = 1;
        foreach ($days as $d) {
            $max = max($max, (int)$d['occupied']);
        }
        ?>
        <?php foreach ($days as $d): ?>
            <?php $h = (int)round((int)$d['occupied'] / $max * 100); ?>
            <div class="chart-col" title="<?= e(dd($d['date'])) ?>: <?= (int)$d['occupied'] ?>">
                <i style="height:<?= $h ?>%"></i>
                <span><?= e((new DateTimeImmutable($d['date']))->format('d')) ?></span>
            </div>
        <?php endforeach; ?>
    </div>
</section>
