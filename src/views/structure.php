<?php $active = 'structure'; ?>
<header class="topbar">
    <div>
        <h1>Структура бизнеса</h1>
        <p class="muted">Локации, направления и сезонные окна. Раздел доступен только разработчику.</p>
    </div>
</header>

<section class="card">
    <h2>Новая локация</h2>
    <form class="filters" method="post" action="/structure/location">
        <?= csrf_field() ?>
        <label>Название<input name="name" required maxlength="120" placeholder="Например, База отдыха «Энергетик»"></label>
        <label>Код<input name="code" maxlength="32" placeholder="energy"></label>
        <label>Порядок<input name="sort" type="number" value="100" min="0" max="9999"></label>
        <label>Юрлицо
            <select name="company_id">
                <option value="0">— не выбрано —</option>
                <?php foreach ($companies as $c): ?>
                    <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="btn" type="submit">Добавить локацию</button>
    </form>
</section>

<?php foreach ($locations as $loc): ?>
    <section class="card">
        <h2><?= e($loc['name']) ?>
            <?php if (!(int)$loc['active']): ?><span class="pill st-CANCELLED">отключена</span><?php endif; ?>
        </h2>

        <details class="box">
            <summary class="link">Изменить локацию</summary>
            <form class="filters" method="post" action="/structure/location">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int)$loc['id'] ?>">
                <label>Название<input name="name" value="<?= e($loc['name']) ?>" required maxlength="120"></label>
                <label>Код<input name="code" value="<?= e($loc['code']) ?>" maxlength="32"></label>
                <label>Домены сайта
                    <input name="domains" value="<?= e((string)($loc['domains'] ?? '')) ?>" maxlength="255"
                           placeholder="energy-base.ru, energy-glamp.ru">
                    <span class="muted small">Через запятую, без http:// и www. По этим доменам приложение показывает только объекты этой локации.</span>
                </label>
                <label>Порядок<input name="sort" type="number" value="<?= (int)$loc['sort'] ?>" min="0" max="9999"></label>
                <label>Юрлицо
                    <select name="company_id">
                        <option value="0">— не выбрано —</option>
                        <?php foreach ($companies as $c): ?>
                            <option value="<?= (int)$c['id'] ?>" <?= (int)($loc['company_id'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Активна
                    <select name="active">
                        <option value="1" <?= (int)$loc['active'] === 1 ? 'selected' : '' ?>>Да</option>
                        <option value="0" <?= (int)$loc['active'] !== 1 ? 'selected' : '' ?>>Нет</option>
                    </select>
                </label>
                <?php $prof = $profiles[(int)$loc['id']] ?? []; ?>
                <fieldset class="box" style="width:100%">
                    <legend>Профиль объекта размещения</legend>
                    <label>Адрес<input name="obj_address" value="<?= e((string)($prof['address'] ?? '')) ?>" maxlength="255"></label>
                    <div class="row">
                        <label>Мест<input name="obj_capacity_places" value="<?= (int)($prof['capacity_places'] ?? 2) ?>"></label>
                        <label>Площадь, м²<input name="obj_area_m2" value="<?= e((string)(float)($prof['area_m2'] ?? 0)) ?>"></label>
                    </div>
                    <label class="check"><input type="checkbox" name="obj_extra_place" value="1" <?= !empty($prof['extra_place']) ? 'checked' : '' ?>> Есть одно дополнительное место</label>
                </fieldset>
                <button class="btn btn-sm" type="submit">Сохранить</button>
            </form>
            <form method="post" action="/structure/location/delete" data-confirm="Удалить локацию?">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int)$loc['id'] ?>">
                <button class="link small" type="submit">Удалить локацию</button>
            </form>
        </details>

        <table class="tbl">
            <thead><tr><th>Направление</th><th>Тип</th><th>Срок / заезд</th><th>Шаг / выезд</th><th>Буфер</th><th>Предоплата</th><th>Объектов</th><th>Статус</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($dirsByLoc[(int)$loc['id']] ?? [] as $d): ?>
                <tr>
                    <td><b><?= e($d['name']) ?></b></td>
                    <td><?= e($kinds[$d['kind']] ?? $d['kind']) ?></td>
                    <td><?= $d['kind'] === 'DAY'
                        ? 'с ' . e((string)($d['checkin_time'] ?? '') !== '' ? (string)$d['checkin_time'] : '14:00')
                        : (int)$d['min_stay_min'] . ' мин' ?></td>
                    <td><?= $d['kind'] === 'DAY'
                        ? 'до ' . e((string)($d['checkout_time'] ?? '') !== '' ? (string)$d['checkout_time'] : '12:00')
                        : (int)$d['step_min'] . ' мин' ?></td>
                    <td><?= (int)$d['buffer_min'] ?> мин</td>
                    <td>
                        <?php if ((int)$d['prepay_required']): ?>
                            <?= $d['prepay_type'] === 'FIXED' ? e(number_format((float)$d['prepay_value'], 0, '.', ' ')) . ' ₽' : (int)$d['prepay_value'] . '%' ?>
                        <?php else: ?>не нужна<?php endif; ?>
                    </td>
                    <td><?= (int)($roomsCount[(int)$d['id']] ?? 0) ?></td>
                    <td><?= (int)$d['active'] ? 'работает' : 'отключено' ?></td>
                    <td>
                        <details>
                            <summary class="link">Правка</summary>
                            <form class="stack box" method="post" action="/structure/direction">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                <input type="hidden" name="location_id" value="<?= (int)$loc['id'] ?>">
                                <label>Название<input name="name" value="<?= e($d['name']) ?>" required maxlength="120"></label>
                                <label>Тип аренды
                                    <select name="kind" data-kind-toggle>
                                        <?php foreach ($kinds as $code => $label): ?>
                                            <option value="<?= e($code) ?>" <?= $d['kind'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label data-hour-only>Мин. срок, мин<input name="min_stay_min" type="number" min="0" max="10080" value="<?= (int)$d['min_stay_min'] ?>"></label>
                                <label data-hour-only>Шаг сетки, мин<input name="step_min" type="number" min="15" max="1440" value="<?= (int)$d['step_min'] ?>"></label>
                                <label data-day-only>Время заезда<input type="time" name="checkin_time" value="<?= e((string)($d['checkin_time'] ?? '') !== '' ? (string)$d['checkin_time'] : '14:00') ?>"></label>
                                <label data-day-only>Время выезда<input type="time" name="checkout_time" value="<?= e((string)($d['checkout_time'] ?? '') !== '' ? (string)$d['checkout_time'] : '12:00') ?>"></label>
                                <label>Буфер, мин<input name="buffer_min" type="number" min="0" max="1440" value="<?= (int)$d['buffer_min'] ?>"></label>
                                <label>Предоплата нужна
                                    <select name="prepay_required">
                                        <option value="0" <?= (int)$d['prepay_required'] === 0 ? 'selected' : '' ?>>Нет</option>
                                        <option value="1" <?= (int)$d['prepay_required'] === 1 ? 'selected' : '' ?>>Да</option>
                                    </select>
                                </label>
                                <label>Тип предоплаты
                                    <select name="prepay_type">
                                        <option value="PERCENT" <?= $d['prepay_type'] === 'PERCENT' ? 'selected' : '' ?>>Процент</option>
                                        <option value="FIXED" <?= $d['prepay_type'] === 'FIXED' ? 'selected' : '' ?>>Сумма, ₽</option>
                                    </select>
                                </label>
                                <label>Размер<input name="prepay_value" value="<?= e((string)(float)$d['prepay_value']) ?>"></label>
                                <label>Порядок<input name="sort" type="number" value="<?= (int)$d['sort'] ?>" min="0" max="9999"></label>
                                <label>Активно
                                    <select name="active">
                                        <option value="1" <?= (int)$d['active'] === 1 ? 'selected' : '' ?>>Да</option>
                                        <option value="0" <?= (int)$d['active'] !== 1 ? 'selected' : '' ?>>Нет</option>
                                    </select>
                                </label>
                                <button class="btn btn-sm" type="submit">Сохранить направление</button>
                            </form>
                            <form method="post" action="/structure/direction/delete" data-confirm="Удалить направление?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                                <button class="link small" type="submit">Удалить направление</button>
                            </form>

                            <b class="small">Сезонные окна</b>
                            <?php foreach ($seasonsByDir[(int)$d['id']] ?? [] as $s): ?>
                                <div class="row small">
                                    <span><?= e($s['name'] !== '' ? $s['name'] : 'окно') ?>:</span>
                                    <span><?= e((string)($s['date_from'] ?? '—')) ?> — <?= e((string)($s['date_to'] ?? '—')) ?></span>
                                    <span><?= e($s['open_time']) ?>–<?= e($s['close_time']) ?></span>
                                    <form method="post" action="/structure/season/delete">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                                        <button class="link small" type="submit">удалить</button>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                            <form class="stack" method="post" action="/structure/season">
                                <?= csrf_field() ?>
                                <input type="hidden" name="direction_id" value="<?= (int)$d['id'] ?>">
                                <label>Название окна<input name="name" maxlength="60" placeholder="Высокий сезон"></label>
                                <label>С даты<input type="date" name="date_from"></label>
                                <label>По дату<input type="date" name="date_to"></label>
                                <label>Открытие<input type="time" name="open_time" value="10:00"></label>
                                <label>Закрытие<input type="time" name="close_time" value="22:00"></label>
                                <button class="btn btn-sm" type="submit">Добавить окно</button>
                            </form>
                        </details>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <details class="box">
            <summary class="link">Добавить направление</summary>
            <form class="filters" method="post" action="/structure/direction">
                <?= csrf_field() ?>
                <input type="hidden" name="location_id" value="<?= (int)$loc['id'] ?>">
                <label>Название<input name="name" required maxlength="120"></label>
                <label>Тип аренды
                    <select name="kind" data-kind-toggle>
                        <?php foreach ($kinds as $code => $label): ?>
                            <option value="<?= e($code) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label data-hour-only>Мин. срок, мин<input name="min_stay_min" type="number" value="120" min="0" max="10080"></label>
                <label data-hour-only>Шаг, мин<input name="step_min" type="number" value="60" min="15" max="1440"></label>
                <label data-day-only>Время заезда<input type="time" name="checkin_time" value="14:00"></label>
                <label data-day-only>Время выезда<input type="time" name="checkout_time" value="12:00"></label>
                <label>Буфер, мин<input name="buffer_min" type="number" value="60" min="0" max="1440"></label>
                <button class="btn btn-sm" type="submit">Добавить</button>
            </form>
        </details>
    </section>
<?php endforeach; ?>
