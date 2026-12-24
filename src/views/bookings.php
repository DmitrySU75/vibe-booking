<?php $active = 'bookings'; ?>
<header class="topbar">
    <div>
        <h1>Брони</h1>
        <p class="muted">
            <?php if (!empty($pager)): ?>
                Показано <?= (int)$pager['from'] ?>–<?= (int)$pager['to'] ?> из <?= (int)$pager['total'] ?>
            <?php else: ?>
                <?= count($list) ?> записей
            <?php endif; ?>
            · сумма <?= e(money($sum)) ?>
        </p>
    </div>
    <div class="row">
        <button class="btn btn-sm" type="button" data-print>Печать</button>
        <?php
        $exportQuery = $_GET;
        unset($exportQuery['page'], $exportQuery['per'], $exportQuery['_token']);
        $exportQuery = http_build_query(array_filter($exportQuery, static fn($v): bool => $v !== '' && $v !== null));
        ?>
        <a class="btn btn-sm" href="/export/bookings.xlsx<?= $exportQuery !== '' ? '?' . e($exportQuery) : '' ?>">Выгрузить в Excel</a>
        <?php if (can('booking.create')): ?>
            <a class="btn" href="/booking/new">Новая бронь</a>
        <?php endif; ?>
    </div>
</header>

<?php
$periodTabs = [
    'today' => 'Брони сегодня',
    'week'  => 'Брони на неделе',
    'month' => 'Брони на месяц',
    'all'   => 'Все брони',
];
$manualDates = ($filters['from'] ?? '') !== '' || ($filters['to'] ?? '') !== '';
$currentPeriod = ($filters['period'] ?? '') !== '' ? $filters['period'] : ($manualDates ? 'custom' : 'today');
$tabQuery = [];
foreach (['location', 'direction', 'event', 'status', 'q'] as $key) {
    if (!empty($filters[$key])) {
        $tabQuery[$key] = $filters[$key];
    }
}
?>
<nav class="period-tabs card">
    <?php foreach ($periodTabs as $code => $label): ?>
        <a class="period-tab <?= $currentPeriod === $code ? 'on' : '' ?>"
           href="/bookings?<?= e(http_build_query($tabQuery + ['period' => $code])) ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
    <?php if ($currentPeriod === 'custom'): ?>
        <span class="period-tab on muted">Свой период</span>
    <?php endif; ?>
</nav>

<form class="filters card" method="get" action="/bookings">
    <label>Локация
        <select name="location" data-autosubmit data-reset-direction>
            <option value="0">Все</option>
            <?php foreach ($locations as $loc): ?>
                <option value="<?= (int)$loc['id'] ?>" <?= (int)($filters['location'] ?? 0) === (int)$loc['id'] ? 'selected' : '' ?>><?= e($loc['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Направление
        <select name="direction" data-autosubmit>
            <option value="0">Все</option>
            <?php foreach ($directions as $d): ?>
                <option value="<?= (int)$d['id'] ?>" <?= (int)($filters['direction'] ?? 0) === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>С <input type="date" name="from" value="<?= e($filters['from']) ?>"></label>
    <label>По <input type="date" name="to" value="<?= e($filters['to']) ?>"></label>
    <label>Событие
        <select name="event" data-autosubmit>
            <option value="">Проживание в периоде</option>
            <option value="arrival" <?= ($filters['event'] ?? '') === 'arrival' ? 'selected' : '' ?>>Заезды</option>
            <option value="departure" <?= ($filters['event'] ?? '') === 'departure' ? 'selected' : '' ?>>Выезды</option>
            <option value="stay" <?= ($filters['event'] ?? '') === 'stay' ? 'selected' : '' ?>>Проживание</option>
        </select>
    </label>
    <p class="muted small">Без периода «Заезды» и «Выезды» считаются за сегодня.</p>
    <label>Статус
        <select name="status">
            <option value="">Все</option>
            <?php foreach ($GLOBALS['APP_CONFIG']['booking_statuses'] as $code => $label): ?>
                <option value="<?= e($code) ?>" <?= $filters['status'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="grow">Поиск <input name="q" value="<?= e($filters['q']) ?>" placeholder="код, гость, телефон, номер"></label>
    <button class="btn" type="submit">Фильтр</button>
</form>

<div class="card">
<?php if (!$list): ?>
    <p class="empty">Броней не найдено.</p>
<?php else: ?>
    <?php
    $sortLink = static function (string $key): string {
        $params = $_GET;
        $params['sort'] = $key;
        $params['dir'] = (($_GET['sort'] ?? '') === $key && ($_GET['dir'] ?? 'desc') === 'asc') ? 'desc' : 'asc';
        return '/bookings?' . http_build_query($params);
    };
    $sortArrow = static function (string $key): string {
        if (($_GET['sort'] ?? '') !== $key) {
            return '';
        }
        return (($_GET['dir'] ?? 'desc') === 'asc') ? ' ↑' : ' ↓';
    };
    ?>
    <?php if (can('booking.edit')): ?>
        <form id="bulk-group" class="bulk-bar is-hidden" method="post" action="/bookings/group">
            <?= csrf_field() ?>
            <input type="hidden" name="back" value="<?= e((string)($_SERVER['REQUEST_URI'] ?? '/bookings')) ?>">
            <span class="bulk-count">Выбрано: <b data-bulk-count>0</b></span>
            <input class="grow" name="comment" placeholder="Комментарий к группе (необязательно)">
            <button class="btn btn-sm" type="submit">Объединить в группу</button>
        </form>
    <?php endif; ?>
    <table class="tbl">
        <thead>
        <tr>
            <th class="pick"><input type="checkbox" data-check-all title="Отметить все брони на странице"></th>
            <th><a class="th-sort" href="<?= e($sortLink('code')) ?>">Код<?= $sortArrow('code') ?></a></th>
            <th><a class="th-sort" href="<?= e($sortLink('guest')) ?>">Гость<?= $sortArrow('guest') ?></a></th>
            <th><a class="th-sort" href="<?= e($sortLink('room')) ?>">Номер<?= $sortArrow('room') ?></a></th>
            <th><a class="th-sort" href="<?= e($sortLink('date_in')) ?>">Даты<?= $sortArrow('date_in') ?></a></th>
            <th>Ночей</th>
            <th><a class="th-sort" href="<?= e($sortLink('total')) ?>">Сумма<?= $sortArrow('total') ?></a></th>
            <th>Оплачено</th>
            <th>Источник</th>
            <th><a class="th-sort" href="<?= e($sortLink('status')) ?>">Статус<?= $sortArrow('status') ?></a></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($list as $b): ?>
            <tr class="rowlink" data-href="/booking/<?= (int)$b['id'] ?>">
                <td class="mono">
                    <?php if (can('booking.edit')): ?>
                        <label class="check pick-label">
                            <input type="checkbox" class="bulk-pick" form="bulk-group" name="ids[]" value="<?= (int)$b['id'] ?>">
                            <span><?= e($b['code']) ?></span>
                        </label>
                    <?php else: ?>
                        <?= e($b['code']) ?>
                    <?php endif; ?>
                    <?php if ((int)($b['group_id'] ?? 0) > 0): ?>
                        <a class="group-chip" href="/groups/<?= (int)$b['group_id'] ?>"
                           title="Групповая заявка <?= e((string)$b['group_code']) ?>">‹ › <?= e(trim((string)($b['group_name'] ?? '')) ?: (string)$b['group_code']) ?></a>
                    <?php endif; ?>
                </td>
                <td>
                    <b><?= e(trim(($b['last_name'] ?? '') . ' ' . ($b['first_name'] ?? '')) ?: '—') ?></b>
                    <span class="muted"><?= e($b['phone'] ?? '') ?></span>
                </td>
                <td><?= e($b['room_name']) ?><span class="muted"><?= e($b['type_name']) ?></span></td>
                <td class="mono"><?= e(dd((string)$b['date_in'])) ?> → <?= e(dd((string)$b['date_out'])) ?></td>
                <td><?= nights_between((string)$b['date_in'], (string)$b['date_out']) ?></td>
                <td><?= e(money((float)$b['total'])) ?></td>
                <td>
                    <?= e(money((float)$b['prepaid'])) ?>
                    <?php if ((float)$b['prepaid'] > (float)$b['total'] + 0.005): ?>
                        <span class="muted small" title="Оплата включает дополнительные услуги">
                            +<?= e(money((float)$b['prepaid'] - (float)$b['total'])) ?> услуги
                        </span>
                    <?php endif; ?>
                </td>
                <td><?= e($GLOBALS['APP_CONFIG']['sources'][$b['source']] ?? $b['source']) ?></td>
                <td>
                    <?php if (can('booking.edit')): ?>
                        <form method="post" action="/booking/<?= (int)$b['id'] ?>/status" class="status-inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="back" value="<?= e((string)($_SERVER['REQUEST_URI'] ?? '/bookings')) ?>">
                            <select name="status" class="pill st-<?= e($b['status']) ?>" data-autosubmit>
                                <?php foreach ($GLOBALS['APP_CONFIG']['booking_statuses'] as $code => $label): ?>
                                    <option value="<?= e($code) ?>" <?= $b['status'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    <?php else: ?>
                        <span class="pill st-<?= e($b['status']) ?>"><?= e($GLOBALS['APP_CONFIG']['booking_statuses'][$b['status']] ?? $b['status']) ?></span>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?= pagination_html($pager ?? pagination_state(0, 1, 50), array_intersect_key(
        array_filter($_GET, static fn($v): bool => $v !== '' && $v !== null),
        array_flip(['location', 'direction', 'event', 'status', 'q', 'from', 'to', 'period'])
    )) ?>
<?php endif; ?>
</div>
