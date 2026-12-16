<?php $active = 'grid'; ?>
<header class="topbar">
    <div>
        <h1>Шахматка номерного фонда</h1>
        <?php if ($mode === 'hour'): ?>
            <p class="muted">Почасовка · <?= e(dd($hourDate)) ?> · <?= count($hour['rows']) ?> номеров</p>
        <?php else: ?>
            <p class="muted"><?= e(dd($from)) ?> — <?= e(dd($to)) ?> · <?= count($rooms) ?> номеров</p>
        <?php endif; ?>
    </div>
    <div class="grid-controls">
        <form class="inline" method="get" action="/grid">
            <?php if ($mode === 'hour'): ?>
                <input type="hidden" name="mode" value="hour">
                <input type="hidden" name="date" value="<?= e($hourDate) ?>">
            <?php else: ?>
                <input type="hidden" name="from" value="<?= e($from) ?>">
                <input type="hidden" name="days" value="<?= (int)$days ?>">
            <?php endif; ?>
            <label>Локация
                <select name="location" data-autosubmit data-reset-direction>
                    <option value="0">Все</option>
                    <?php foreach ($locations as $l): ?>
                        <option value="<?= (int)$l['id'] ?>" <?= (int)($locationSel ?? 0) === (int)$l['id'] ? 'selected' : '' ?>><?= e($l['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Направление
                <select name="direction" data-autosubmit>
                    <option value="0">Все</option>
                    <?php foreach ($directions as $d): ?>
                        <option value="<?= (int)$d['id'] ?>" <?= (int)($directionSel ?? 0) === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button class="btn" type="submit">Показать</button>
        </form>
        <div class="grid-mode">
            <a class="tab <?= $mode === 'day' ? 'on' : '' ?>" href="/grid?from=<?= e($from) ?>&days=<?= (int)$days ?>">Сутки</a>
            <a class="tab <?= $mode === 'hour' ? 'on' : '' ?>" href="/grid?mode=hour&date=<?= e($hourDate) ?>&from=<?= e($from) ?>&days=<?= (int)$days ?>">Часы</a>
        </div>
        <?php if ($mode === 'hour'): ?>
            <form class="inline" method="get" action="/grid">
                <input type="hidden" name="mode" value="hour">
                <label>День <input type="date" name="date" value="<?= e($hourDate) ?>" data-autosubmit></label>
                <button class="btn" type="submit">Показать</button>
            </form>
        <?php else: ?>
            <form class="inline" method="get" action="/grid">
                <label>С <input type="date" name="from" value="<?= e($from) ?>" data-autosubmit></label>
                <label>Дней
                    <select name="days" data-autosubmit>
                        <?php foreach ([7, 14, 21, 30, 45] as $d): ?>
                            <option value="<?= $d ?>" <?= $days === $d ? 'selected' : '' ?>><?= $d ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="btn" type="submit">Показать</button>
            </form>
        <?php endif; ?>
        <?php if ($mode === 'day'): ?>
            <div class="grid-nav">
                <?php
                $base = ['location' => $locationSel ?: 0, 'direction' => $directionSel ?: 0, 'days' => $days];
                $link = static fn(string $day): string => '/grid?' . http_build_query($base + ['from' => $day]);
                ?>
                <a class="btn btn-sm" href="<?= e($link(date('Y-m-d', strtotime($from . ' -30 days')))) ?>">−30</a>
                <a class="btn btn-sm" href="<?= e($link(date('Y-m-d', strtotime($from . ' -7 days')))) ?>">−7</a>
                <a class="btn btn-sm" href="<?= e($link(date('Y-m-d'))) ?>">Сегодня</a>
                <a class="btn btn-sm" href="<?= e($link(date('Y-m-d', strtotime($from . ' +7 days')))) ?>">+7</a>
                <a class="btn btn-sm" href="<?= e($link(date('Y-m-d', strtotime($from . ' +30 days')))) ?>">+30</a>
            </div>
        <?php endif; ?>
    </div>
</header>

<?php if ($mode === 'day'): ?>
    <div class="grid-stats">
        <span>Сегодня заездов: <b><?= (int)$stats['arrivals'] ?></b></span>
        <span>Выездов: <b><?= (int)$stats['departures'] ?></b></span>
        <span title="Брони в статусе «Заселён» на сегодняшнюю ночь (включая заехавших сегодня)">Проживают: <b><?= (int)$stats['inhouse'] ?></b></span>
        <span title="Свободные номера на сегодняшнюю ночь: из общего числа вычитаются все активные брони (новая, ожидает оплаты, подтверждена, заселён)">Свободно: <b><?= (int)$stats['free'] ?></b> из <?= count($rooms) ?></span>
    </div>
<?php endif; ?>

<?php if ($mode === 'hour'): ?>
    <?php if (!$hour['rows']): ?>
        <div class="empty">
            <p>Почасовая аренда сейчас выключена у всех номеров.</p>
            <p class="muted small">Как включить: «Фонд» → у нужного номера «Изменить» → блок «Почасовая аренда» → «Да» → сохранить. Затем задайте часы работы, длительность блока и цену.</p>
            <?php if (can('rooms.edit')): ?>
                <p><a class="btn" href="/rooms">Перейти к номерам</a></p>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="grid-scroll">
            <table class="grid hg-table">
                <thead>
                <tr>
                    <th class="grid-room">Номер</th>
                    <?php foreach ($hour['hours'] as $h): ?>
                        <th class="grid-day"><?= sprintf('%02d:00', $h) ?></th>
                    <?php endforeach; ?>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($hour['rows'] as $row): ?>
                    <tr>
                        <th class="grid-room">
                            <span class="room-name"><?= e($row['room']['name']) ?></span>
                            <span class="muted"><?= e(room_place_label($row['room'])) ?></span>
                            <?php $hk = (string)($row['room']['housekeeping_status'] ?? 'CLEAN'); ?>
                            <span class="hk-badge hk-<?= e(strtolower($hk)) ?>" title="Состояние уборки"><?= e(housekeeping_labels()[$hk] ?? $hk) ?></span>
                        </th>
                        <?php foreach ($row['cells'] as $i => $cell): ?>
                            <td class="grid-cell hg-cell <?= e($cell['state']) ?>"
                                <?php if ($cell['booking']): ?>data-href="/booking/<?= (int)$cell['booking'] ?>"<?php endif; ?>
                                <?php if ($cell['state'] === 'free' && can('booking.create')): ?>
                                    data-new-hour="<?= (int)$row['room']['id'] ?>"
                                    data-date="<?= e($hour['date']) ?>"
                                    data-from="<?= e($cell['from']) ?>"
                                    data-to="<?= e($cell['to']) ?>"
                                <?php endif; ?>>
                                <span><?= e($cell['label']) ?></span>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div class="grid-legend">
            <span><i class="sq free"></i> свободно</span>
            <span><i class="sq part-AWAITING"></i> частично занято</span>
            <span><i class="sq st-CONFIRMED"></i> занято</span>
            <span><i class="sq st-BLOCK"></i> закрыто</span>
        </div>
    <?php endif; ?>
<?php else: ?>
<div class="grid-scroll">
<table class="grid">
    <thead>
    <tr>
        <th class="grid-room">Номер</th>
        <?php foreach ($dates as $date): ?>
            <?php $isToday = $date === $today; $dow = (int)(new DateTimeImmutable($date))->format('N'); ?>
            <th class="grid-day <?= $isToday ? 'is-today' : '' ?> <?= $dow >= 6 ? 'is-weekend' : '' ?>">
                <span><?= e((new DateTimeImmutable($date))->format('d')) ?></span>
                <em><?= e(['', 'пн','вт','ср','чт','пт','сб','вс'][$dow]) ?></em>
            </th>
        <?php endforeach; ?>
    </tr>
    </thead>
    <?php
    $groups = [];
    foreach ($rooms as $room) {
        $groups[(string)$room['type_name']][] = $room;
    }
    ?>
    <?php foreach ($groups as $typeName => $groupRooms): ?>
        <tbody class="grid-group-body" data-group="<?= e(mb_substr($typeName, 0, 60)) ?>">
        <tr class="grid-group">
            <td colspan="<?= count($dates) + 1 ?>">
                <button type="button" class="grid-group-toggle" aria-expanded="true">▾</button>
                <?= e($typeName) ?>
                <span class="muted">· от <?= e(money((float)($rates[(int)$groupRooms[0]['room_type_id']][$dates[0]] ?? $groupRooms[0]['base_price']))) ?> / ночь</span>
            </td>
        </tr>
        <?php foreach ($groupRooms as $room): ?>
            <tr>
                <th class="grid-room">
                    <span class="room-name"><?= e($room['name']) ?></span>
                    <span class="muted"><?= e(room_place_label($room)) ?></span>
                    <?php $hk = (string)($room['housekeeping_status'] ?? 'CLEAN'); ?>
                    <?php if (can('rooms.edit')): ?>
                        <form method="post" action="/rooms/housekeeping" class="hk-form">
                            <?= csrf_field() ?>
                            <input type="hidden" name="room_id" value="<?= (int)$room['id'] ?>">
                            <input type="hidden" name="back" value="<?= e((string)($_SERVER['REQUEST_URI'] ?? '/grid')) ?>">
                            <select name="status" data-autosubmit class="hk-select hk-<?= e(strtolower($hk)) ?>" title="Состояние уборки">
                                <?php foreach (housekeeping_labels() as $code => $label): ?>
                                    <option value="<?= e($code) ?>" <?= $hk === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </form>
                    <?php else: ?>
                        <span class="hk-badge hk-<?= e(strtolower($hk)) ?>"><?= e(housekeeping_labels()[$hk] ?? $hk) ?></span>
                    <?php endif; ?>
                </th>
                <?php
                $items = $busy[(int)$room['id']] ?? [];
                foreach ($dates as $date):
                    $found = null;
                    foreach ($items as $item) {
                        if ($date >= $item['date_in'] && $date < $item['date_out']) {
                            $found = $item;
                            break;
                        }
                    }
                    $cls = 'free';
                    $label = '';
                    if ($found) {
                        $cls = 'st-' . $found['status'];
                        $start = $found['date_in'] === $date;
                        $label = $start ? (($found['status'] === 'BLOCK' ? 'закрыто' : '#' . $found['id'])) : '';
                        if (($found['status'] ?? '') === 'BLOCK') {
                            $label = $start ? 'закрыто' : '';
                        }
                    }
                    $guest = $found ? trim((string)($found['last_name'] ?? '') . ' ' . (string)($found['first_name'] ?? '')) : '';
                    ?>
                    <td class="grid-cell <?= e($cls) ?> <?= $date === $today ? 'is-today' : '' ?>"
                        <?php if ($found && $found['id']): ?>data-href="/booking/<?= (int)$found['id'] ?>"<?php endif; ?>
                        <?php if (!$found && can('booking.create')): ?>data-new="<?= (int)$room['id'] ?>" data-date="<?= e($date) ?>"<?php endif; ?>>
                        <span><?= e($label) ?></span>
                        <?php if ($found && (int)($found['id'] ?? 0) > 0): ?>
                            <div class="cell-tip">
                                <b><?= e($guest !== '' ? $guest : 'Бронь #' . (int)$found['id']) ?></b>
                                <span><?= e(dd((string)$found['date_in'])) ?> → <?= e(dd((string)$found['date_out'])) ?></span>
                                <span><?= e($GLOBALS['APP_CONFIG']['booking_statuses'][$found['status']] ?? (string)$found['status']) ?>
                                    · <?= e(money((float)($found['total'] ?? 0))) ?></span>
                                <?php if (!empty($found['phone'])): ?><span class="muted"><?= e((string)$found['phone']) ?></span><?php endif; ?>
                                <?php if (can('booking.edit')): ?>
                                    <form method="post" action="/booking/<?= (int)$found['id'] ?>/status" class="tip-form">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="back" value="<?= e((string)($_SERVER['REQUEST_URI'] ?? '/grid')) ?>">
                                        <select name="status">
                                            <?php foreach ($GLOBALS['APP_CONFIG']['booking_statuses'] as $code => $label2): ?>
                                                <option value="<?= e($code) ?>" <?= $found['status'] === $code ? 'selected' : '' ?>><?= e($label2) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button class="btn btn-sm" type="submit">Сменить</button>
                                    </form>
                                <?php endif; ?>
                                <a class="link" href="/booking/<?= (int)$found['id'] ?>">Открыть бронь</a>
                            </div>
                        <?php endif; ?>
                    </td>
                <?php endforeach; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    <?php endforeach; ?>
</table>
</div>

<div class="grid-legend">
    <span><i class="sq free"></i> свободно</span>
    <span><i class="sq st-PENDING"></i> новая</span>
    <span><i class="sq st-CONFIRMED"></i> подтверждена</span>
    <span><i class="sq st-CHECKIN"></i> проживание</span>
    <span><i class="sq st-BLOCK"></i> закрыто</span>
</div>
<?php endif; ?>
