<?php
$active = 'bookings';
// Контекст выбора: номер и даты должны переживать переключение режима брони.
$ctx = ['in' => $dateIn, 'out' => $dateOut, 'guests' => (int)$guests];
if (!empty($preselectedRoom)) {
    $ctx['room'] = (int)$preselectedRoom;
}
if (!empty($locationId)) {
    $ctx['location'] = (int)$locationId;
}
$isMultiPlace = count($locations ?? []) > 1;
?>
<header class="topbar">
    <div>
        <h1>Новая бронь</h1>
        <p class="muted">
            Свободные номера на <?= e(dd($dateIn)) ?> → <?= e(dd($dateOut)) ?>
            <?php if (!empty($placeName)): ?>
                · <?= e($placeName) ?>
                <?php if ($isMultiPlace): ?>
                    · <a href="/booking/new?<?= e(http_build_query(['in' => $dateIn, 'out' => $dateOut, 'guests' => (int)$guests])) ?>">изменить место</a>
                <?php endif; ?>
            <?php endif; ?>
        </p>
    </div>
    <a class="btn btn-ghost" href="/grid">К шахматке</a>
</header>

<form class="card filters" method="get" action="/booking/new">
    <input type="hidden" name="kind" value="<?= e($kind) ?>">
    <?php if (!empty($locationId)): ?>
        <input type="hidden" name="location" value="<?= (int)$locationId ?>">
    <?php endif; ?>
    <?php if (!empty($preselectedRoom)): ?>
        <input type="hidden" name="room" value="<?= (int)$preselectedRoom ?>">
    <?php endif; ?>
    <label>Заезд <input type="date" name="in" value="<?= e($dateIn) ?>"></label>
    <label>Выезд <input type="date" name="out" value="<?= e($dateOut) ?>"></label>
        <label>Гостей
        <select name="guests">
            <?php for ($i = 1; $i <= 8; $i++): ?>
                <option value="<?= $i ?>" <?= $guests === $i ? 'selected' : '' ?>><?= $i ?></option>
            <?php endfor; ?>
        </select>
    </label>
    <button class="btn btn-ghost" type="submit">Проверить фонд</button>
</form>

<div class="tabs">
    <a class="tab <?= $kind === 'NIGHT' ? 'on' : '' ?>"
       href="/booking/new?<?= e(http_build_query($ctx)) ?>">Сутки</a>
    <a class="tab <?= $kind === 'HOUR' ? 'on' : '' ?>"
       href="/booking/new?<?= e(http_build_query($ctx + ['kind' => 'hour'])) ?>">Почасово</a>
</div>

<?php if ($kind === 'HOUR'): ?>
    <?php if (!$hourlyRooms): ?>
        <div class="card"><p class="empty">Ни один номер не отмечен как доступный для почасовой аренды. Включите это в разделе «Номерной фонд».</p></div>
    <?php else: ?>
        <div class="card">
            <h2>Свободные часы на <?= e(dd($dateIn)) ?></h2>
            <table class="tbl">
                <thead><tr><th>Номер</th><th>Окно</th><th>Свободные блоки</th></tr></thead>
                <tbody>
                <?php foreach ($hourlyRooms as $room): ?>
                    <?php $slots = hourly_slots($room, $dateIn); ?>
                    <tr>
                        <td><b><?= e($room['name']) ?></b><span class="muted"><?= e($room['type_name']) ?></span></td>
                        <td class="mono"><?= e($room['hourly_from']) ?>–<?= e($room['hourly_to']) ?></td>
                        <td>
                            <?php if (!$slots): ?>
                                <span class="muted">нет свободных блоков</span>
                            <?php else: ?>
                                <?php foreach ($slots as $slot): ?>
                                    <a class="slot" href="/booking/new?kind=hour&in=<?= e($dateIn) ?>&room=<?= (int)$room['id'] ?>&from=<?= e($slot['from']) ?>">
                                        <?= e($slot['from']) ?>–<?= e($slot['to']) ?> · <?= e(money((float)$slot['price'])) ?>
                                    </a>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <form class="card stack" method="post" action="/bookings/create">
            <?= csrf_field() ?>
            <input type="hidden" name="kind" value="HOUR">
            <input type="hidden" name="date_in" value="<?= e($dateIn) ?>">
            <h2>Оформить почасовую бронь</h2>
            <div class="form-grid">
                <label>Номер
                    <select name="room_id" required>
                        <?php foreach ($hourlyRooms as $room): ?>
                            <option value="<?= (int)$room['id'] ?>" <?= $preselectedRoom === (int)$room['id'] ? 'selected' : '' ?>>
                                <?= e($room['name']) ?> · <?= e($room['type_name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>С <input type="time" name="time_from" value="<?= e(q('from') ?: '12:00') ?>" required></label>
                <label>До <input type="time" name="time_to" value="<?= e(q('to') ?: '14:00') ?>" required></label>
                <label>Взрослых <input type="number" name="adults" value="<?= (int)$guests ?>" min="1" max="12"></label>
                <label>Фамилия<input name="last_name" required maxlength="80"></label>
                <label>Телефон<input name="phone" required maxlength="32"></label>
                <label class="span2">Комментарий<input name="comment" maxlength="300"></label>
            </div>
            <div class="actions">
                <button class="btn" type="submit">Создать почасовую бронь</button>
                <span class="muted">Цена блока и минимальная длительность заданы в карточке номера.</span>
            </div>
        </form>
    <?php endif; ?>
<?php else: ?>

<?php if (!$available): ?>
    <div class="card"><p class="empty">На эти даты нет свободных номеров. Измените даты или количество гостей.</p></div>
<?php else: ?>
<form class="card stack" method="post" action="/bookings/create">
    <?= csrf_field() ?>
    <?php
    $svcByType = [];
    $typeOrder = [];
    foreach ($available as $room) {
        $tid = (int)$room['room_type_id'];
        $typeOrder[] = $tid;
        if (!isset($svcByType[$tid])) {
            $svcByType[$tid] = services_for_type($tid);
        }
    }
    ?>
    <div class="booking-tabs">
        <input type="radio" name="form-tab" id="ntab-stay" checked>
        <input type="radio" name="form-tab" id="ntab-client">
        <input type="radio" name="form-tab" id="ntab-services">
        <nav class="tabs-nav">
            <label for="ntab-stay">Информация о заезде</label>
            <label for="ntab-client">Информация о клиенте</label>
            <label for="ntab-services">Услуги</label>
        </nav>

    <div class="tab-panel" id="tpanel-services">
    <?php if (array_filter($svcByType)): ?>
    <div class="box" id="svc-block" data-types='<?= e(json_encode($typeOrder)) ?>'>
        <b>Дополнительные услуги</b>
        <p class="muted">Показываются услуги категории выбранного номера. Пустое количество — услуга не добавляется.</p>
        <?php foreach ($svcByType as $tid => $list): ?>
            <?php if (!$list) { continue; } ?>
            <div class="svc-row" data-type="<?= (int)$tid ?>">
                <?php foreach ($list as $s): ?>
                    <label class="check">
                        <input type="number" min="<?= (int)$s['min_qty'] ?>" max="<?= (int)$s['max_qty'] ?>"
                               value="0" name="qty[<?= (int)$s['id'] ?>]" style="width:80px">
                        <?= e((string)$s['name']) ?> — <?= e(money((float)$s['price'])) ?>
                        (<?= e(service_price_types()[(string)$s['price_type']] ?? (string)$s['price_type']) ?>)
                    </label>
                <?php endforeach; ?>
            </div>
        <?php endforeach; ?>
    </div>
    <script>
    document.addEventListener('DOMContentLoaded', function () {
        var sel = document.querySelector('select[name="room_id"]');
        var block = document.getElementById('svc-block');
        if (!sel || !block) { return; }
        var types = JSON.parse(block.getAttribute('data-types') || '[]');
        function sync() {
            var tid = types[sel.selectedIndex];
            block.querySelectorAll('.svc-row').forEach(function (row) {
                var on = String(row.getAttribute('data-type')) === String(tid);
                row.style.display = on ? '' : 'none';
                if (!on) {
                    row.querySelectorAll('input[type="number"]').forEach(function (i) { i.value = '0'; });
                }
            });
        }
        sel.addEventListener('change', sync);
        sync();
    });
    </script>
    <?php endif; ?>
    </div>

    <input type="hidden" name="date_in" value="<?= e($dateIn) ?>">
    <input type="hidden" name="date_out" value="<?= e($dateOut) ?>">

    <div class="tab-panel" id="tpanel-stay">
    <div class="form-grid">
        <label class="span2">Номер
            <select name="room_id" required>
                <?php foreach ($available as $room): ?>
                    <?php $typeId = (int)$room['room_type_id']; ?>
                    <option value="<?= (int)$room['id'] ?>" <?= $preselectedRoom === (int)$room['id'] ? 'selected' : '' ?>>
                        <?= e($room['name']) ?> — <?= e($room['type_name']) ?> · <?= e(money($totals[$typeId] ?? 0)) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Взрослых <input type="number" name="adults" value="<?= (int)$guests ?>" min="1" max="12"></label>
        <label>Детей <input type="number" name="children" value="0" min="0" max="8"></label>
        <label class="span2">Тариф
            <select name="tariff_id">
                <option value="0">По умолчанию — базовые цены категории</option>
                <?php foreach ($tariffs as $tar): ?>
                    <option value="<?= (int)$tar['id'] ?>"><?= e((string)$tar['name']) ?><?= $tar['location_name'] ? ' · ' . e((string)$tar['location_name']) : '' ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="span2">Промокод (скидка на проживание)
            <input name="promo_code" maxlength="40" placeholder="Оставьте пустым, если промокода нет" style="text-transform:uppercase">
        </label>
        <label>Статус
            <select name="status">
                <option value="CONFIRMED">Подтверждена</option>
                <option value="PENDING">Новая</option>
            </select>
        </label>
    </div>
    </div>

    <div class="tab-panel" id="tpanel-client">
    <div class="form-grid">
        <label>Фамилия<input name="last_name" required maxlength="80"></label>
        <label>Имя<input name="first_name" maxlength="80"></label>
        <label>Телефон<input name="phone" required maxlength="32" placeholder="+7 ..."></label>
        <label>E-mail<input type="email" name="email" maxlength="120"></label>
        <label class="span2">Организация (для счёта)
            <select name="company_id">
                <option value="0">Физлицо</option>
                <?php foreach (($companies ?? []) as $c): ?>
                    <option value="<?= (int)$c['id'] ?>">
                        <?= e((string)$c['name']) ?><?= (string)$c['inn'] !== '' ? ' · ИНН ' . e((string)$c['inn']) : '' ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php if (!empty($guestsEnabled)): ?>
            <div class="span2 guest-wrap" id="guest-blocks" data-max="8">
                <b>Анкеты гостей</b>
                <p class="muted small">Энергетик принимает группы и длинные заезды — заполните данные каждого гостя.</p>
                <?php for ($gi = 1; $gi <= 8; $gi++): ?>
                    <fieldset class="guest-card" data-guest="<?= $gi ?>">
                        <legend>Гость <?= $gi ?></legend>
                        <div class="form-grid">
                            <label>Фамилия<input name="guests[<?= $gi ?>][last_name]" maxlength="80"></label>
                            <label>Имя<input name="guests[<?= $gi ?>][first_name]" maxlength="80"></label>
                            <label>Отчество<input name="guests[<?= $gi ?>][middle_name]" maxlength="80"></label>
                            <label>Дата рождения<input type="date" name="guests[<?= $gi ?>][birth_date]"></label>
                            <label>Телефон<input name="guests[<?= $gi ?>][phone]" maxlength="32" placeholder="+7 ..."></label>
                            <label>Страна<input name="guests[<?= $gi ?>][country]" maxlength="80"></label>
                            <label>Документ
                                <select name="guests[<?= $gi ?>][doc_type]">
                                    <option value="">не указан</option>
                                    <option value="PASSPORT_RF">Паспорт РФ</option>
                                    <option value="PASSPORT_FOREIGN">Паспорт иностранного гражданина</option>
                                    <option value="BIRTH_CERT">Свидетельство о рождении</option>
                                </select>
                            </label>
                            <label>Серия<input name="guests[<?= $gi ?>][doc_series]" maxlength="16"></label>
                            <label>Номер<input name="guests[<?= $gi ?>][doc_number]" maxlength="32"></label>
                            <label>Дата выдачи<input type="date" name="guests[<?= $gi ?>][doc_issue_date]"></label>
                            <label class="span2">Кем выдан<input name="guests[<?= $gi ?>][doc_issued_by]" maxlength="255"></label>
                        </div>
                    </fieldset>
                <?php endfor; ?>
            </div>
            <script>
            (function () {
                var wrap = document.getElementById('guest-blocks');
                if (!wrap) { return; }
                var adults = document.querySelector('input[name="adults"]');
                var children = document.querySelector('input[name="children"]');
                var cards = Array.prototype.slice.call(wrap.querySelectorAll('[data-guest]'));
                function sync() {
                    var n = (parseInt(adults && adults.value, 10) || 0) + (parseInt(children && children.value, 10) || 0);
                    n = Math.max(1, Math.min(cards.length, n));
                    cards.forEach(function (card, i) {
                        card.style.display = i < n ? '' : 'none';
                    });
                }
                if (adults) { adults.addEventListener('input', sync); adults.addEventListener('change', sync); }
                if (children) { children.addEventListener('input', sync); children.addEventListener('change', sync); }
                sync();
            })();
            </script>
        <?php endif; ?>
        <label class="span2">Комментарий<input name="comment" maxlength="300" placeholder="Пожелания гостя, источник"></label>
    </div>
    </div>
    </div>

    <div class="actions">
        <button class="btn" type="submit">Создать бронь</button>
        <span class="muted">Сумма считается автоматически по тарифам на даты заезда.</span>
    </div>
</form>
<?php endif; ?>
<?php endif; ?>
