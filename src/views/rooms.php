<?php $active = 'rooms'; ?>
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
    <h2>Объекты размещения</h2>
    <table class="tbl">
        <thead><tr><th>Объект</th><th>Локация</th><th>Адрес</th><th>Юрлицо</th><th>Мест</th><th>Доп. место</th><th>Площадь, м²</th><th>Действует</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($objects as $o): ?>
            <tr>
                <td><b><?= e((string)$o['name']) ?></b></td>
                <td><?= e((string)($o['location_name'] ?? '—')) ?></td>
                <td class="muted"><?= e((string)($o['address'] ?? '')) ?></td>
                <td class="muted"><?= e((string)($o['company_name'] ?? '—')) ?></td>
                <td><?= (int)($o['capacity_places'] ?? 0) ?></td>
                <td><?= !empty($o['extra_place']) ? 'есть' : '—' ?></td>
                <td><?= e((string)(float)($o['area_m2'] ?? 0)) ?></td>
                <td><?= !empty($o['active']) ? 'да' : 'нет' ?></td>
                <td>
                    <?php if (can('rooms.edit')): ?>
                    <details>
                        <summary class="link">Изменить</summary>
                        <form class="stack box" method="post" action="/objects/save">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
                            <label>Название<input name="name" value="<?= e((string)$o['name']) ?>" required maxlength="120"></label>
                            <label>Локация
                                <select name="location_id">
                                    <option value="0">— не указана —</option>
                                    <?php foreach ($locations as $loc): ?>
                                        <option value="<?= (int)$loc['id'] ?>" <?= (int)($o['location_id'] ?? 0) === (int)$loc['id'] ? 'selected' : '' ?>><?= e((string)$loc['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>Адрес<input name="address" value="<?= e((string)$o['address']) ?>" maxlength="255"></label>
                            <div class="row">
                                <label>Мест<input name="capacity_places" value="<?= (int)($o['capacity_places'] ?? 2) ?>"></label>
                                <label>Площадь, м²<input name="area_m2" value="<?= e((string)(float)($o['area_m2'] ?? 0)) ?>"></label>
                            </div>
                            <label class="check"><input type="checkbox" name="extra_place" value="1" <?= !empty($o['extra_place']) ? 'checked' : '' ?>> Есть одно дополнительное место</label>
                            <label class="check"><input type="checkbox" name="active" value="1" <?= !empty($o['active']) ? 'checked' : '' ?>> Действует</label>
                            <button class="btn btn-sm" type="submit">Сохранить</button>
                        </form>
                    </details>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (can('rooms.edit')): ?>
    <hr>
    <details>
        <summary class="link">Добавить объект</summary>
        <form class="stack box" method="post" action="/objects/save">
            <?= csrf_field() ?>
            <label>Название<input name="name" required maxlength="120" placeholder="Корпус №2"></label>
            <label>Локация
                <select name="location_id">
                    <option value="0">— не указана —</option>
                    <?php foreach ($locations as $loc): ?>
                        <option value="<?= (int)$loc['id'] ?>"><?= e((string)$loc['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Адрес<input name="address" maxlength="255"></label>
            <div class="row">
                <label>Мест<input name="capacity_places" value="2"></label>
                <label>Площадь, м²<input name="area_m2" value="0"></label>
            </div>
            <label class="check"><input type="checkbox" name="extra_place" value="1"> Есть одно дополнительное место</label>
            <label class="check"><input type="checkbox" name="active" value="1" checked> Действует</label>
            <button class="btn btn-sm" type="submit">Добавить объект</button>
        </form>
    </details>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Категории и цены</h2>
    <table class="tbl">
        <thead><tr><th>Категория</th><th>Код</th><th>Вместимость</th><th>База, ₽/ночь</th><th>Выходные</th><th>Номеров</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($types as $t): ?>
            <tr>
                <td>
                    <b><?= e($t['name']) ?></b>
                    <span class="muted"><?= e($t['amenities']) ?></span>
                </td>
                <td class="mono"><?= e($t['code']) ?></td>
                <td><?= (int)$t['capacity_adults'] ?>+<?= (int)$t['capacity_children'] ?></td>
                <td><?= e(money((float)$t['base_price'])) ?></td>
                <td><?= (float)$t['weekend_pct'] ?>%</td>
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
                            <label>Выходные, %<input name="weekend_pct" value="<?= e((string)(float)$t['weekend_pct']) ?>"></label>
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
                            <label>Взрослых<input name="capacity_adults" value="<?= (int)$t['capacity_adults'] ?>"></label>
                            <label>Детей<input name="capacity_children" value="<?= (int)$t['capacity_children'] ?>"></label>
                            <label>Удобства<input name="amenities" value="<?= e($t['amenities']) ?>"></label>
                            <label>Описание<textarea name="description" rows="2"><?= e((string)$t['description']) ?></textarea></label>
                            <input type="hidden" name="sort" value="<?= (int)$t['sort'] ?>">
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
<section class="card">
    <h2>Новая категория</h2>
    <form class="stack" method="post" action="/rooms/type-save">
        <?= csrf_field() ?>
        <input type="hidden" name="objects" value="1">
        <div class="form-grid">
            <label>Название<input name="name" required maxlength="120" placeholder="Стандарт с балконом"></label>
            <label>Код<input name="code" maxlength="32" placeholder="STD+"></label>
            <label>Объект
                <select name="object_id">
                    <?php foreach ($objects as $object): ?>
                        <option value="<?= (int)$object['id'] ?>"><?= e($object['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>База, ₽/ночь<input name="base_price" value="0"></label>
            <label>Выходные, %<input name="weekend_pct" value="0"></label>
            <label>Мин. ночей<input name="min_stay" value="1"></label>
            <label>Взрослых<input name="capacity_adults" value="2"></label>
            <label>Детей<input name="capacity_children" value="0"></label>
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
        <label>Удобства<input name="amenities" maxlength="255" placeholder="Wi-Fi, ТВ, кондиционер"></label>
        <label>Описание<textarea name="description" rows="2"></textarea></label>
        <input type="hidden" name="active" value="1">
        <div class="actions">
            <button class="btn" type="submit">Добавить категорию</button>
            <span class="muted small">Категория сразу появится в шахматке и на форме бронирования.</span>
        </div>
    </form>
</section>
<?php endif; ?>

<div class="cols">
    <section class="card">
        <h2>Номера</h2>
        <table class="tbl">
            <thead><tr><th>Номер</th><th>Категория</th><th>Локация</th><th>Направление</th><th>Этаж</th><th>Статус</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rooms as $r): ?>
                <tr>
                    <td><b><?= e($r['name']) ?></b></td>
                    <td><?= e($r['type_name']) ?></td>
                    <td><?= e($r['location_name'] ?? '—') ?></td>
                    <td><?= e($r['direction_name'] ?? '—') ?></td>
                    <td><?= e($r['floor']) ?></td>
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
                                <input type="hidden" name="floor" value="<?= e($r['floor']) ?>">
                                <input type="hidden" name="status" value="<?= e($r['status']) ?>">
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
    </section>

    <?php if (can('rooms.edit')): ?>
    <section class="card">
        <h2>Добавить номер</h2>
        <form class="stack" method="post" action="/rooms/save">
            <?= csrf_field() ?>
            <label>Категория
                <select name="room_type_id">
                    <?php foreach ($types as $t): ?>
                        <option value="<?= (int)$t['id'] ?>"><?= e($t['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Название<input name="name" required maxlength="60" placeholder="305"></label>
            <label>Этаж / корпус<input name="floor" maxlength="20"></label>
            <label>Статус
                <select name="status">
                    <option value="ACTIVE">В работе</option>
                    <option value="MAINTENANCE">Ремонт</option>
                    <option value="OUT">Выведен</option>
                </select>
            </label>
            <button class="btn" type="submit">Добавить</button>
        </form>
    </section>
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
    <hr>
    <form class="stack" method="post" action="/rooms/hourly-rule">
        <?= csrf_field() ?>
        <div class="form-grid">
            <label>Номер
                <select name="room_id">
                    <option value="">— вся категория —</option>
                    <?php foreach ($rooms as $room): ?>
                        <option value="<?= (int)$room['id'] ?>"><?= e($room['name']) ?> · <?= e($room['type_name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Категория (если правило на все номера)
                <select name="room_type_id">
                    <option value="">— не выбрана —</option>
                    <?php foreach ($types as $t): ?>
                        <option value="<?= (int)$t['id'] ?>"><?= e($t['name']) ?></option>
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
    <?php endif; ?>
</section>
