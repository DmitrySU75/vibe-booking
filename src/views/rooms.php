<?php $active = 'rooms'; ?>
<?php
$typeLoc = [];
foreach ($objects as $o) {
    $typeLoc[(int)$o['id']] = (int)($o['location_id'] ?? 0);
}
$amenityPicker = static function (array $chosen = [], ?int $locationId = null): void {
    $items = amenities_for_picker($locationId, $chosen);
    ?>
    <fieldset class="box">
        <legend>Удобства</legend>
        <?php if (!$items): ?>
            <p class="muted small">Справочник пуст — добавьте удобства в блоке «Справочник удобств» ниже.</p>
        <?php else: ?>
            <div class="amenity-picker">
                <?php foreach ($items as $a): ?>
                    <label class="amenity-option" title="<?= e((string)($a['description'] ?? '')) ?>">
                        <input type="checkbox" name="amenities[]" value="<?= (int)$a['id'] ?>" <?= in_array((int)$a['id'], $chosen, true) ? 'checked' : '' ?>>
                        <?= amenity_icon_html($a) ?>
                        <span><?= e((string)$a['name']) ?></span>
                        <?php if (!empty($a['location_name'])): ?><span class="muted small">· <?= e($a['location_name']) ?></span><?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </fieldset>
    <?php
};

// Заголовок столбца с сортировкой: клик сортирует по этому столбцу, повторный — в обратном порядке.
$locQuery = (int)($locationSel ?? 0) > 0 ? '&location=' . (int)$locationSel : '';
$sortTh = static function (string $label, string $key, string $prefix, string $current, string $dir, string $locQuery): void {
    $isCurrent = $current === $key;
    $nextDir = $isCurrent && $dir === 'asc' ? 'desc' : 'asc';
    $arrow = $isCurrent ? ($dir === 'asc' ? '↑' : '↓') : '↕';
    $href = '/rooms?' . $prefix . 'sort=' . urlencode($key) . '&' . $prefix . 'dir=' . $nextDir . $locQuery;
    echo '<th class="sort-th"><a href="' . e($href) . '" title="Сортировать по столбцу">'
        . e($label) . ' <span class="sort-mark">' . $arrow . '</span></a></th>';
};
?>
<header class="topbar">
    <div>
        <h1>Номерной фонд</h1>
        <p class="muted"><?= count($types) ?> категорий · <?= count($rooms) ?> номеров</p>
    </div>
    <form method="get" action="/rooms" class="row">
        <label>Локация
            <select name="location" data-autosubmit>
                <option value="0">Все доступные</option>
                <?php foreach ($locations as $loc): ?>
                    <option value="<?= (int)$loc['id'] ?>" <?= (int)($locationSel ?? 0) === (int)$loc['id'] ? 'selected' : '' ?>><?= e((string)$loc['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <noscript><button class="btn btn-sm" type="submit">Показать</button></noscript>
    </form>
</header>

<section class="card">
    <h2>Категории и цены</h2>
    <table class="tbl">
        <thead><tr>
            <?php $sortTh('№', 'num', 'c', $typeSort ?? '', $typeDir ?? 'asc', $locQuery); ?>
            <?php $sortTh('Категория', 'name', 'c', $typeSort ?? '', $typeDir ?? 'asc', $locQuery); ?>
            <?php $sortTh('Код', 'code', 'c', $typeSort ?? '', $typeDir ?? 'asc', $locQuery); ?>
            <?php $sortTh('Места (осн.+доп.)', 'capacity', 'c', $typeSort ?? '', $typeDir ?? 'asc', $locQuery); ?>
            <th>Детских</th>
            <?php $sortTh('База, ₽/ночь', 'base', 'c', $typeSort ?? '', $typeDir ?? 'asc', $locQuery); ?>
            <?php $sortTh('Выходные', 'weekend', 'c', $typeSort ?? '', $typeDir ?? 'asc', $locQuery); ?>
            <?php $sortTh('Доп. место, ₽/сутки', 'extra', 'c', $typeSort ?? '', $typeDir ?? 'asc', $locQuery); ?>
            <?php $sortTh('Номеров', 'rooms', 'c', $typeSort ?? '', $typeDir ?? 'asc', $locQuery); ?>
            <th></th>
        </tr></thead>
        <tbody>
        <?php foreach ($types as $pos => $t): ?>
            <tr>
                <td class="mono nowrap"><?= (int)$t['sort'] ?></td>
                <td>
                    <b><?= e($t['name']) ?></b>
                    <?= amenities_badges_html($amenityBadges[(int)$t['id']] ?? []) ?>
                </td>
                <td class="mono"><?= e($t['code']) ?></td>
                <td><b><?= e(capacity_label($t)) ?></b></td>
                <td><?= (int)$t['capacity_children'] ?></td>
                <td><?= e(money((float)$t['base_price'])) ?></td>
                <td><?= e(money((float)($t['weekend_price'] ?? 0))) ?></td>
                <td><?= (float)($t['extra_price'] ?? 0) > 0 ? e(money((float)$t['extra_price'])) : '<span class="muted">—</span>' ?></td>
                <td><?= (int)($counts[(int)$t['id']] ?? 0) ?></td>
                <td>
                    <?php if (can('rooms.edit')): ?>
                    <details>
                        <summary class="link">Изменить</summary>
                        <form class="stack box" method="post" action="/rooms/type-save">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                            <input type="hidden" name="object_id" value="<?= (int)$t['object_id'] ?>">
                            <?php if (!empty($services)): ?>
                            <fieldset class="box checkbox-grid">
                                <legend>Доступные услуги</legend>
                                <?php $chosen = (array)($typeServices[(int)$t['id']] ?? []); ?>
                                <?php foreach ($services as $s): ?>
                                    <label class="check">
                                        <input type="checkbox" name="services[]" value="<?= (int)$s['id'] ?>" <?= in_array((int)$s['id'], $chosen, true) ? 'checked' : '' ?>>
                                        <?= e((string)$s['name']) ?> — <?= e(money((float)$s['price'])) ?>
                                    </label>
                                <?php endforeach; ?>
                            </fieldset>
                            <?php endif; ?>
                            <input type="hidden" name="code" value="<?= e($t['code']) ?>">
                            <label>Название<input name="name" value="<?= e($t['name']) ?>" required maxlength="120"></label>
                            <label>База, ₽<input name="base_price" value="<?= e((string)(float)$t['base_price']) ?>"></label>
                            <label>Выходные, ₽<input name="weekend_price" value="<?= e((string)(float)($t['weekend_price'] ?? 0)) ?>"></label>
                            <label>Доп. место, ₽/сутки<input name="extra_price" value="<?= e((string)(float)($t['extra_price'] ?? 0)) ?>"></label>
                            <label>Мин. ночей<input name="min_stay" value="<?= (int)$t['min_stay'] ?>"></label>
                            <label>Обязательна предоплата
                                <select name="prepay_required">
                                    <option value="0" <?= (int)$t['prepay_required'] === 0 ? 'selected' : '' ?>>Нет</option>
                                    <option value="1" <?= (int)$t['prepay_required'] === 1 ? 'selected' : '' ?>>Да</option>
                                </select>
                            </label>
                            <label>Тип предоплаты
                                <select name="prepay_type">
                                    <option value="PERCENT" <?= $t['prepay_type'] === 'PERCENT' ? 'selected' : '' ?>>Процент от суммы</option>
                                    <option value="FIXED" <?= $t['prepay_type'] === 'FIXED' ? 'selected' : '' ?>>Фиксированная сумма</option>
                                </select>
                            </label>
                            <label>Размер предоплаты<input name="prepay_value" value="<?= e((string)(float)$t['prepay_value']) ?>"></label>
                            <label>Основных мест<input name="capacity_adults" value="<?= (int)$t['capacity_adults'] ?>"></label>
                            <label>Дополнительных мест<input name="capacity_extra" value="<?= (int)($t['capacity_extra'] ?? 0) ?>"></label>
                            <label>Детских мест<input name="capacity_children" value="<?= (int)$t['capacity_children'] ?>"></label>
                            <?php $amenityPicker((array)($typeAmenities[(int)$t['id']] ?? []), (int)($typeLoc[(int)$t['object_id']] ?? 0)); ?>
                            <label>Описание<textarea name="description" rows="2"><?= e((string)$t['description']) ?></textarea></label>
                            <label>№ по порядку<input name="sort" value="<?= (int)$t['sort'] ?>"></label>
                            <input type="hidden" name="active" value="<?= (int)$t['active'] ?>">
                            <button class="btn btn-sm" type="submit">Сохранить</button>
                        </form>
                    </details>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>

<?php if (can('rooms.edit')): ?>
<div class="accordion">
    <details class="accordion-item">
        <summary class="accordion-head">Новая категория</summary>
        <div class="accordion-body">
            <form class="stack" method="post" action="/rooms/type-save">
                <?= csrf_field() ?>
                <input type="hidden" name="objects" value="1">
                <div class="form-grid">
                    <label>Название<input name="name" required maxlength="120" placeholder="Стандарт с балконом"></label>
                    <label>Код<input name="code" maxlength="32" placeholder="STD+"></label>
                    <label>Локация
                        <select name="object_id">
                            <?php foreach ($objects as $object): ?>
                                <option value="<?= (int)$object['id'] ?>"><?= e((string)($object['location_name'] ?? '') !== '' ? $object['location_name'] : $object['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>База, ₽/ночь<input name="base_price" value="0"></label>
                    <label>Выходные, ₽<input name="weekend_price" value="0"></label>
                    <label>Доп. место, ₽/сутки<input name="extra_price" value="0"></label>
                    <label>Мин. ночей<input name="min_stay" value="1"></label>
                    <label>Основных мест<input name="capacity_adults" value="2"></label>
                    <label>Дополнительных мест<input name="capacity_extra" value="0"></label>
                    <label>Детских мест<input name="capacity_children" value="0"></label>
                    <label>Порядок<input name="sort" value="100"></label>
                    <label>Обязательна предоплата
                        <select name="prepay_required">
                            <option value="0">Нет</option>
                            <option value="1">Да</option>
                        </select>
                    </label>
                    <label>Тип предоплаты
                        <select name="prepay_type">
                            <option value="PERCENT">Процент от суммы</option>
                            <option value="FIXED">Фиксированная сумма</option>
                        </select>
                    </label>
                    <label>Размер предоплаты<input name="prepay_value" value="30"></label>
                </div>
                <?php $amenityPicker([], $locationSel ?? null); ?>
                <label>Описание<textarea name="description" rows="2"></textarea></label>
                <input type="hidden" name="active" value="1">
                <div class="actions">
                    <button class="btn" type="submit">Добавить категорию</button>
                    <span class="muted small">Категория сразу появится в шахматке и на форме бронирования.
                        Список размещений ведётся в разделе «Структура».</span>
                </div>
            </form>
        </div>
    </details>
</div>
<?php endif; ?>

<div class="stack">
    <section class="card">
        <div class="list-actions" style="justify-content:space-between">
            <h2 style="margin:0">Номера</h2>
            <?php $roomsExportQuery = http_build_query(array_filter([
                'location' => (int)($locationSel ?? 0) ?: '',
            ], static fn($v): bool => $v !== '' && $v !== null)); ?>
            <a class="btn btn-sm" href="/export/rooms.xlsx<?= $roomsExportQuery !== '' ? '?' . e($roomsExportQuery) : '' ?>">Выгрузить в Excel</a>
        </div>
        <table class="tbl">
            <thead><tr>
                <?php $sortTh('№', 'num', 'r', $roomSort ?? '', $roomDir ?? 'asc', $locQuery); ?>
                <?php $sortTh('Номер', 'name', 'r', $roomSort ?? '', $roomDir ?? 'asc', $locQuery); ?>
                <?php $sortTh('Категория', 'type', 'r', $roomSort ?? '', $roomDir ?? 'asc', $locQuery); ?>
                <th>Локация</th>
                <th>Направление</th>
                <?php $sortTh('Этаж', 'floor', 'r', $roomSort ?? '', $roomDir ?? 'asc', $locQuery); ?>
                <th>Корпус</th>
                <?php $sortTh('Статус', 'status', 'r', $roomSort ?? '', $roomDir ?? 'asc', $locQuery); ?>
                <th></th>
            </tr></thead>
            <tbody>
            <?php foreach ($rooms as $r): ?>
                <tr>
                    <td class="mono nowrap"><?= (int)$r['sort'] ?></td>
                    <td><b><?= e($r['name']) ?></b></td>
                    <td><?= e($r['type_name']) ?></td>
                    <td><?= e($r['location_name'] ?? '—') ?></td>
                    <td><?= e($r['direction_name'] ?? '—') ?></td>
                    <td><?= e($r['floor']) ?></td>
                    <td><?= e((string)($r['building'] ?? '')) !== '' ? e((string)$r['building']) : '<span class="muted">—</span>' ?></td>
                    <td>
                        <?php if ($r['status'] === 'ACTIVE'): ?><span class="pill st-CONFIRMED">в работе</span>
                        <?php elseif ($r['status'] === 'MAINTENANCE'): ?><span class="pill st-NOSHOW">ремонт</span>
                        <?php else: ?><span class="pill st-CANCELLED">выведен</span><?php endif; ?>
                    </td>
                    <td>
                        <?php if (can('rooms.edit')): ?>
                        <details>
                            <summary class="link">Почасовка</summary>
                            <form class="stack box" method="post" action="/rooms/save">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                                <input type="hidden" name="room_type_id" value="<?= (int)$r['room_type_id'] ?>">
                                <input type="hidden" name="name" value="<?= e($r['name']) ?>">
                                <input type="hidden" name="sort" value="<?= (int)$r['sort'] ?>">
                                <input type="hidden" name="status" value="<?= e($r['status']) ?>">
                                <label>Этаж<input name="floor" value="<?= e((string)($r['floor'] ?? '')) ?>" maxlength="20"></label>
                                <label>Корпус<input name="building" value="<?= e((string)($r['building'] ?? '')) ?>" maxlength="40"></label>
                                <label>Локация
                                    <select data-scope="location" data-target="dir-<?= (int)$r['id'] ?>">
                                        <option value="">Все локации</option>
                                        <?php foreach ($locations as $loc): ?>
                                            <option value="<?= (int)$loc['id'] ?>" <?= (int)($r['location_id'] ?? 0) === (int)$loc['id'] ? 'selected' : '' ?>><?= e($loc['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label>Направление
                                    <select name="direction_id" id="dir-<?= (int)$r['id'] ?>">
                                        <option value="0">— не задано —</option>
                                        <?php foreach ($directions as $d): ?>
                                            <option value="<?= (int)$d['id'] ?>" data-location="<?= (int)$d['location_id'] ?>"
                                                <?= (int)($r['direction_id'] ?? 0) === (int)$d['id'] ? 'selected' : '' ?>><?= e($d['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <h4>Почасовая аренда</h4>
                                <label>Доступен для почасового бронирования
                                    <select name="hourly_enabled">
                                        <option value="0" <?= (int)$r['hourly_enabled'] === 0 ? 'selected' : '' ?>>Нет</option>
                                        <option value="1" <?= (int)$r['hourly_enabled'] === 1 ? 'selected' : '' ?>>Да</option>
                                    </select>
                                </label>
                                <label>Начало окна<input type="time" name="hourly_from" value="<?= e($r['hourly_from']) ?>"></label>
                                <label>Конец окна<input type="time" name="hourly_to" value="<?= e($r['hourly_to']) ?>"></label>
                                <label>Минимальный блок, ч<input name="hourly_block_hours" value="<?= (int)$r['hourly_block_hours'] ?>"></label>
                                <label>Шаг сетки, мин<input name="hourly_step_min" value="<?= (int)$r['hourly_step_min'] ?>"></label>
                                <label>Цена блока, ₽<input name="hourly_price" value="<?= e((string)(float)$r['hourly_price']) ?>"></label>
                                <label>Цена следующего часа, ₽<input name="hourly_price_next" value="<?= e((string)(float)$r['hourly_price_next']) ?>"></label>
                                <h4>Правила аренды</h4>
                                <label>Только на весь рабочий день
                                    <select name="full_day_only">
                                        <option value="0" <?= (int)($r['full_day_only'] ?? 0) === 0 ? 'selected' : '' ?>>Нет</option>
                                        <option value="1" <?= (int)($r['full_day_only'] ?? 0) === 1 ? 'selected' : '' ?>>Да</option>
                                    </select>
                                </label>
                                <label>Буфер между сеансами, мин (пусто — как у направления)
                                    <input name="buffer_min" value="<?= $r['buffer_min'] !== null ? (int)$r['buffer_min'] : '' ?>"></label>
                                <label>Мин. срок аренды, мин (пусто — как у направления)
                                    <input name="min_stay_min" value="<?= $r['min_stay_min'] !== null ? (int)$r['min_stay_min'] : '' ?>"></label>
                                <label>Предоплата (пусто — как у направления)
                                    <select name="prepay_type">
                                        <option value="">— как у направления —</option>
                                        <option value="PERCENT" <?= ($r['prepay_type'] ?? '') === 'PERCENT' ? 'selected' : '' ?>>Процент</option>
                                        <option value="FIXED" <?= ($r['prepay_type'] ?? '') === 'FIXED' ? 'selected' : '' ?>>Фиксированная сумма</option>
                                    </select>
                                </label>
                                <label>Размер предоплаты, ₽ или %
                                    <input name="prepay_value" value="<?= $r['prepay_value'] !== null ? e((string)(float)$r['prepay_value']) : '' ?>"></label>
                                <button class="btn btn-sm" type="submit">Сохранить</button>
                            </form>
                        </details>
                        <form method="post" action="/rooms/delete" data-confirm="Удалить номер?" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <button class="link danger" type="submit">Удалить</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?= pagination_html($pager ?? pagination_state(0, 1, 50), [
            'location' => $locationSel ?? '',
            'rsort' => q('rsort'),
            'rdir' => q('rdir'),
        ]) ?>
    </section>

    <?php if (can('rooms.edit')): ?>
    <div class="accordion">
        <details class="accordion-item">
            <summary class="accordion-head">Добавить номер</summary>
            <div class="accordion-body">
                <form class="stack" method="post" action="/rooms/save">
                    <?= csrf_field() ?>
                    <label>Локация
                        <select data-scope="location" data-target="add-room-type">
                            <option value="0">Все локации</option>
                            <?php foreach ($locations as $loc): ?>
                                <option value="<?= (int)$loc['id'] ?>"><?= e($loc['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Категория
                        <select name="room_type_id" id="add-room-type">
                            <?php foreach ($types as $t): ?>
                                <option value="<?= (int)$t['id'] ?>" data-location="<?= (int)($typeLoc[(int)$t['object_id']] ?? 0) ?>"><?= e($t['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Название<input name="name" required maxlength="60" placeholder="305"></label>
                    <label>Этаж<input name="floor" maxlength="20" placeholder="3"></label>
                    <label>Корпус<input name="building" maxlength="40" placeholder="А"></label>
                    <label>№ по порядку<input name="sort" value="100"></label>
                    <label>Статус
                        <select name="status">
                            <option value="ACTIVE">В работе</option>
                            <option value="MAINTENANCE">Ремонт</option>
                            <option value="OUT">Выведен</option>
                        </select>
                    </label>
                    <button class="btn" type="submit">Добавить</button>
                </form>
            </div>
        </details>
    </div>
    <?php endif; ?>
</div>

<section class="card">
    <h2>Правила почасовой доступности</h2>
    <p class="muted small">Правила складываются: не выполняется хотя бы одно — почасовка на дату закрыта.
        Правило номера действует на номер, правило категории — на все её номера.</p>
    <?php if (!$rules): ?>
        <p class="empty">Правил нет — почасовка работает в окне номера на любую дату.</p>
    <?php else: ?>
        <table class="tbl">
            <thead><tr><th>Где</th><th>Тип</th><th>Условие</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rules as $rule): ?>
                <tr>
                    <td><?= e($rule['room_name'] ? 'Номер ' . $rule['room_name'] : ($rule['type_name'] ? 'Категория «' . $rule['type_name'] . '»' : '—')) ?></td>
                    <td>
                        <?= e(['WEEKDAYS' => 'Дни недели', 'DATES_ONLY' => 'Только в даты', 'DATES_EXCEPT' => 'Кроме дат'][$rule['mode']] ?? $rule['mode']) ?>
                    </td>
                    <td>
                        <?php if ($rule['mode'] === 'WEEKDAYS'): ?>
                            <?php
                            $names = [1 => 'пн', 2 => 'вт', 3 => 'ср', 4 => 'чт', 5 => 'пт', 6 => 'сб', 7 => 'вс'];
                            $days = array_filter(array_map('intval', explode(',', (string)$rule['weekdays'])));
                            echo e(implode(', ', array_map(static fn(int $d): string => $names[$d] ?? (string)$d, $days)));
                            ?>
                        <?php else: ?>
                            <span class="mono"><?= e(dd((string)$rule['date_from'])) ?> → <?= e(dd((string)$rule['date_to'])) ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (can('rooms.edit')): ?>
                        <form method="post" action="/rooms/hourly-rule-delete" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$rule['id'] ?>">
                            <button class="link danger" type="submit">Удалить</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <?php if (can('rooms.edit')): ?>
    <div class="accordion" style="margin-top:12px;margin-bottom:0">
        <details class="accordion-item">
            <summary class="accordion-head">Добавить правило почасовой доступности</summary>
            <div class="accordion-body">
                <form class="stack" method="post" action="/rooms/hourly-rule">
                    <?= csrf_field() ?>
                    <div class="form-grid">
                        <label>Локация
                            <select data-scope="location" data-target="rule-room,rule-type">
                                <option value="0">Все локации</option>
                                <?php foreach ($locations as $loc): ?>
                                    <option value="<?= (int)$loc['id'] ?>"><?= e($loc['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Номер
                            <select name="room_id" id="rule-room">
                                <option value="">— вся категория —</option>
                                <?php foreach ($rooms as $room): ?>
                                    <option value="<?= (int)$room['id'] ?>" data-location="<?= (int)($room['location_id'] ?? 0) ?>"><?= e($room['name']) ?> · <?= e($room['type_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Категория (если правило на все номера)
                            <select name="room_type_id" id="rule-type">
                                <option value="">— не выбрана —</option>
                                <?php foreach ($types as $t): ?>
                                    <option value="<?= (int)$t['id'] ?>" data-location="<?= (int)($typeLoc[(int)$t['object_id']] ?? 0) ?>"><?= e($t['name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Тип правила
                            <select name="mode">
                                <option value="WEEKDAYS">Только в эти дни недели</option>
                                <option value="DATES_ONLY">Только в эти даты</option>
                                <option value="DATES_EXCEPT">Кроме этих дат</option>
                            </select>
                        </label>
                    </div>
                    <div class="checks">
                        <?php foreach ([1 => 'пн', 2 => 'вт', 3 => 'ср', 4 => 'чт', 5 => 'пт', 6 => 'сб', 7 => 'вс'] as $d => $label): ?>
                            <label class="checkline"><input type="checkbox" name="weekdays[]" value="<?= $d ?>"> <?= $label ?></label>
                        <?php endforeach; ?>
                    </div>
                    <div class="form-grid">
                        <label>С <input type="date" name="date_from"></label>
                        <label>По <input type="date" name="date_to"></label>
                    </div>
                    <div class="actions">
                        <button class="btn" type="submit">Добавить правило</button>
                        <span class="muted small">Дни недели — для первого типа, даты — для двух остальных.</span>
                    </div>
                </form>
            </div>
        </details>
    </div>
    <?php endif; ?>
</section>

<?php if (can('rooms.edit')): ?>
<?php $canUploadIcons = can('settings.manage'); ?>
<div class="accordion">
    <details class="accordion-item">
        <summary class="accordion-head">Справочник удобств (<?= count($amenities) ?>)</summary>
        <div class="accordion-body">
            <p class="muted small">Общие удобства доступны всем размещениям; локальные — только выбранной локации.
                Иконки выводятся в фонде, на странице /book и в модуле бронирования на сайте.
                <?php if (!$canUploadIcons): ?>Загрузка своих файлов иконок доступна разработчику.<?php endif; ?></p>
            <table class="tbl">
                <thead><tr><th>Значок</th><th>Название</th><th>Область</th><th>Описание</th><th>Порядок</th><th>Статус</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($amenities as $a): ?>
                    <?php $aid = (int)$a['id']; $locOverrides = (array)($amenityLocationIcons[$aid] ?? []); ?>
                    <tr>
                        <td><?= amenity_icon_html($a, 20) ?></td>
                        <td><b><?= e((string)$a['name']) ?></b></td>
                        <td><?= !empty($a['location_name']) ? e($a['location_name']) : '<span class="muted">Общие</span>' ?></td>
                        <td class="muted"><?= e((string)$a['description']) ?></td>
                        <td><?= (int)$a['sort'] ?></td>
                        <td><?= (int)$a['active'] ? 'да' : 'выключено' ?></td>
                        <td>
                            <details>
                                <summary class="link">Изменить</summary>
                                <form class="stack box" method="post" action="/amenities/save" enctype="multipart/form-data" style="min-width:320px">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= $aid ?>">
                                    <label>Название<input name="name" value="<?= e((string)$a['name']) ?>" required maxlength="80"></label>
                                    <label>Локация
                                        <select name="location_id">
                                            <option value="0">Общие (все размещения)</option>
                                            <?php foreach ($locations as $loc): ?>
                                                <option value="<?= (int)$loc['id'] ?>" <?= (int)($a['location_id'] ?? 0) === (int)$loc['id'] ? 'selected' : '' ?>><?= e($loc['name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </label>
                                    <label>Описание<input name="description" value="<?= e((string)$a['description']) ?>" maxlength="255"></label>
                                    <label>Порядок<input name="sort" type="number" value="<?= (int)$a['sort'] ?>"></label>
                                    <label class="check"><input type="checkbox" name="active" value="1" <?= (int)$a['active'] ? 'checked' : '' ?>> Активно</label>
                                    <fieldset class="box">
                                        <legend>Запасная встроенная иконка</legend>
                                        <div class="icon-picker">
                                            <?php foreach (array_keys($amenityIcons) as $iconCode): ?>
                                                <label class="icon-option" title="<?= e($iconCode) ?>">
                                                    <input type="radio" name="icon" value="<?= e($iconCode) ?>" <?= (string)$a['icon'] === $iconCode ? 'checked' : '' ?>>
                                                    <?= amenity_icon($iconCode) ?>
                                                </label>
                                            <?php endforeach; ?>
                                        </div>
                                    </fieldset>
                                    <?php if ($canUploadIcons): ?>
                                        <label>Загруженная иконка по умолчанию (SVG, PNG, WebP, JPG до 512 КБ)
                                            <input type="file" name="icon_file" accept=".svg,.png,.webp,.jpg,image/svg+xml,image/png,image/webp,image/jpeg">
                                        </label>
                                    <?php endif; ?>
                                    <button class="btn btn-sm" type="submit">Сохранить</button>
                                </form>
                                <?php if ($canUploadIcons): ?>
                                    <div class="box" style="margin-top:8px;min-width:320px">
                                        <b class="small">Иконки по локациям</b>
                                        <p class="muted small">Если для локации не загружена своя — используется иконка по умолчанию.</p>
                                        <?php foreach ($locations as $loc): ?>
                                            <?php $lid = (int)$loc['id']; $ovr = (string)($locOverrides[$lid] ?? ''); ?>
                                            <div class="row" style="align-items:center;margin-bottom:6px">
                                                <?= amenity_icon_html(['icon_file' => $ovr !== '' ? $ovr : (string)$a['icon_file'], 'icon' => (string)$a['icon']], 18) ?>
                                                <span class="small" style="min-width:90px"><?= e($loc['name']) ?></span>
                                                <form class="row" method="post" action="/amenities/icon" enctype="multipart/form-data">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="amenity_id" value="<?= $aid ?>">
                                                    <input type="hidden" name="location_id" value="<?= $lid ?>">
                                                    <input type="file" name="icon_file" accept=".svg,.png,.webp,.jpg" required style="max-width:180px">
                                                    <button class="btn btn-sm btn-ghost" type="submit">Загрузить</button>
                                                </form>
                                                <?php if ($ovr !== ''): ?>
                                                    <form method="post" action="/amenities/icon" class="inline">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="amenity_id" value="<?= $aid ?>">
                                                        <input type="hidden" name="location_id" value="<?= $lid ?>">
                                                        <input type="hidden" name="reset" value="1">
                                                        <button class="link small" type="submit">Сбросить</button>
                                                    </form>
                                                <?php endif; ?>
                                            </div>
                                        <?php endforeach; ?>
                                        <?php if (!empty($a['icon_file'])): ?>
                                            <form method="post" action="/amenities/icon" class="inline">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="amenity_id" value="<?= $aid ?>">
                                                <input type="hidden" name="location_id" value="0">
                                                <input type="hidden" name="reset" value="1">
                                                <button class="link small" type="submit">Убрать загруженную иконку по умолчанию</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </details>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <h3>Новое удобство</h3>
            <form class="stack" method="post" action="/amenities/save" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <div class="form-grid">
                    <label>Название<input name="name" required maxlength="80" placeholder="Например, Сауна"></label>
                    <label>Локация
                        <select name="location_id">
                            <option value="0">Общие (все размещения)</option>
                            <?php foreach ($locations as $loc): ?>
                                <option value="<?= (int)$loc['id'] ?>"><?= e($loc['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Описание<input name="description" maxlength="255" placeholder="Что получает гость"></label>
                    <label>Порядок<input name="sort" type="number" value="100"></label>
                </div>
                <input type="hidden" name="active" value="1">
                <fieldset class="box">
                    <legend>Запасная встроенная иконка</legend>
                    <div class="icon-picker">
                        <?php foreach (array_keys($amenityIcons) as $iconCode): ?>
                            <label class="icon-option" title="<?= e($iconCode) ?>">
                                <input type="radio" name="icon" value="<?= e($iconCode) ?>" <?= $iconCode === 'star' ? 'checked' : '' ?>>
                                <?= amenity_icon($iconCode) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
                <?php if ($canUploadIcons): ?>
                    <label>Файл иконки (необязательно — SVG, PNG, WebP, JPG до 512 КБ)
                        <input type="file" name="icon_file" accept=".svg,.png,.webp,.jpg,image/svg+xml,image/png,image/webp,image/jpeg">
                    </label>
                <?php endif; ?>
                <div class="actions"><button class="btn" type="submit">Добавить удобство</button></div>
            </form>
        </div>
    </details>
</div>
<?php endif; ?>
