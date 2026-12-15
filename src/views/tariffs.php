<?php $active = 'rates'; $activeTab = 'conditions'; ?>
<header class="topbar">
    <div>
        <h1>Тарифы</h1>
        <p class="muted">Тариф — набор цен и условий для локации. Условия применяются по порядку: каждое к цене предыдущего.</p>
    </div>
    <form method="get" action="/tariffs" class="inline">
        <label>Локация
            <select name="location" data-autosubmit>
                <option value="0">Все</option>
                <?php foreach ($locations as $loc): ?>
                    <option value="<?= (int)$loc['id'] ?>" <?= (int)$loc['id'] === (int)$locationSel ? 'selected' : '' ?>><?= e((string)$loc['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <noscript><button class="btn btn-sm" type="submit">Показать</button></noscript>
    </form>
</header>

<?php include __DIR__ . '/_rates_tabs.php'; ?>

<section class="card">
    <details>
        <summary><b>Новый тариф</b></summary>
        <form method="post" action="/tariffs/save" class="stack" style="margin-top:12px">
            <?= csrf_field() ?>
            <div class="form-grid">
                <label>Название<input name="name" required maxlength="120" placeholder="Основной"></label>
                <label>Локация
                    <select name="location_id" required>
                        <?php foreach ($locations as $loc): ?>
                            <option value="<?= (int)$loc['id'] ?>" <?= (int)$loc['id'] === (int)$locationSel ? 'selected' : '' ?>><?= e((string)$loc['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Описание<input name="description" maxlength="255"></label>
                <label>Порядок<input name="sort" value="10" inputmode="numeric"></label>
                <label>Мин. срок, ночей<input name="min_stay" value="1" inputmode="numeric"></label>
                <label>Макс. срок, ночей (0 — без предела)<input name="max_stay" value="0" inputmode="numeric"></label>
                <label>Дней до заезда (0 — без ограничения)<input name="days_before_arrival" value="0" inputmode="numeric"></label>
                <label>Предоплата, %<input name="prepay_pct" value="0" inputmode="decimal"></label>
            </div>
            <div class="inline">
                <label class="inline"><input type="checkbox" name="active" value="1" checked> Действует</label>
                <label class="inline"><input type="checkbox" name="is_default" value="1"> Тариф по умолчанию</label>
            </div>
            <button class="btn" type="submit">Создать тариф</button>
        </form>
    </details>
</section>

<?php if (!$tariffs): ?>
    <section class="card"><p class="empty">Тарифов пока нет. Создайте первый — он заменит базовые цены категорий.</p></section>
<?php endif; ?>

<?php foreach ($tariffs as $t): ?>
<?php $tid = (int)$t['id']; ?>
<section class="card" id="tariff-<?= $tid ?>">
    <header class="inline" style="justify-content:space-between;align-items:flex-start">
        <div>
            <h2 style="margin:0"><?= e((string)$t['name']) ?></h2>
            <p class="muted small">
                <?= e((string)($t['location_name'] ?? '')) ?>
                <?php if ((int)$t['is_default']): ?> · <b>по умолчанию</b><?php endif; ?>
                <?php if (!(int)$t['active']): ?> · <span class="danger">выключен</span><?php endif; ?>
                <?php if ($t['description'] !== ''): ?> · <?= e((string)$t['description']) ?><?php endif; ?>
            </p>
            <p class="muted small">
                Мин. срок: <?= (int)$t['min_stay'] ?> ·
                Макс.: <?= (int)$t['max_stay'] > 0 ? (int)$t['max_stay'] : '—' ?> ·
                Дней до заезда: <?= (int)$t['days_before_arrival'] ?> ·
                Предоплата: <?= e(number_format((float)$t['prepay_pct'], 0, '.', '')) ?> %
                <?php if ((string)$t['arrive_days'] !== ''): ?>
                    · заезд: <?php foreach (tariff_days_set((string)$t['arrive_days']) as $d): ?><?= e(tariff_days_labels()[$d]) ?> <?php endforeach; ?>
                <?php endif; ?>
                <?php if ((string)$t['depart_days'] !== ''): ?>
                    · выезд: <?php foreach (tariff_days_set((string)$t['depart_days']) as $d): ?><?= e(tariff_days_labels()[$d]) ?> <?php endforeach; ?>
                <?php endif; ?>
            </p>
        </div>
        <div class="inline">
            <a class="btn btn-sm" href="/rates/calendar">Календарь цен</a>
            <?php if (can('rates.edit')): ?>
                <form method="post" action="/tariffs/delete" class="inline" data-confirm="Удалить тариф со всеми условиями?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $tid ?>">
                    <button class="link danger" type="submit">Удалить</button>
                </form>
            <?php endif; ?>
        </div>
    </header>

    <details style="margin-top:10px">
        <summary>Настройки тарифа</summary>
        <form method="post" action="/tariffs/save" class="stack" style="margin-top:10px">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= $tid ?>">
            <div class="form-grid">
                <label>Название<input name="name" value="<?= e((string)$t['name']) ?>" required maxlength="120"></label>
                <label>Локация
                    <select name="location_id" required>
                        <?php foreach ($locations as $loc): ?>
                            <option value="<?= (int)$loc['id'] ?>" <?= (int)$loc['id'] === (int)$t['location_id'] ? 'selected' : '' ?>><?= e((string)$loc['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Описание<input name="description" value="<?= e((string)$t['description']) ?>" maxlength="255"></label>
                <label>Порядок<input name="sort" value="<?= (int)$t['sort'] ?>" inputmode="numeric"></label>
                <label>Мин. срок, ночей<input name="min_stay" value="<?= (int)$t['min_stay'] ?>" inputmode="numeric"></label>
                <label>Макс. срок, ночей<input name="max_stay" value="<?= (int)$t['max_stay'] ?>" inputmode="numeric"></label>
                <label>Дней до заезда<input name="days_before_arrival" value="<?= (int)$t['days_before_arrival'] ?>" inputmode="numeric"></label>
                <label>Предоплата, %<input name="prepay_pct" value="<?= e(number_format((float)$t['prepay_pct'], 2, '.', '')) ?>" inputmode="decimal"></label>
            </div>
            <label>Категории (пусто — все категории локации)
                <select name="room_types[]" multiple size="4">
                    <?php foreach ($types as $rt): ?>
                        <option value="<?= (int)$rt['id'] ?>" <?= in_array((int)$rt['id'], $t['type_ids'], true) ? 'selected' : '' ?>><?= e((string)$rt['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div>
                <span class="muted small">Заезд только в дни:</span>
                <?php foreach (tariff_days_labels() as $num => $label): ?>
                    <label class="inline"><input type="checkbox" name="arrive_days[]" value="<?= $num ?>" <?= in_array($num, tariff_days_set((string)$t['arrive_days']), true) ? 'checked' : '' ?>> <?= e($label) ?></label>
                <?php endforeach; ?>
            </div>
            <div>
                <span class="muted small">Выезд только в дни:</span>
                <?php foreach (tariff_days_labels() as $num => $label): ?>
                    <label class="inline"><input type="checkbox" name="depart_days[]" value="<?= $num ?>" <?= in_array($num, tariff_days_set((string)$t['depart_days']), true) ? 'checked' : '' ?>> <?= e($label) ?></label>
                <?php endforeach; ?>
            </div>
            <div class="inline">
                <label class="inline"><input type="checkbox" name="active" value="1" <?= (int)$t['active'] ? 'checked' : '' ?>> Действует</label>
                <label class="inline"><input type="checkbox" name="is_default" value="1" <?= (int)$t['is_default'] ? 'checked' : '' ?>> По умолчанию</label>
            </div>
            <button class="btn" type="submit">Сохранить тариф</button>
        </form>
    </details>

    <h3>Условия</h3>
    <?php if (!$t['conditions']): ?>
        <p class="empty">Условий нет — действует базовая цена категории.</p>
    <?php else: ?>
        <table class="tbl">
            <thead><tr><th>Порядок</th><th>Условие</th><th>Тип</th><th>Значение</th><th>Ограничения</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($t['conditions'] as $c): ?>
                <tr>
                    <td><?= (int)$c['priority'] ?></td>
                    <td><?= e((string)$c['name']) ?><?= (int)$c['active'] ? '' : ' <span class="muted small">(выкл.)</span>' ?></td>
                    <td><?= e(tariff_price_types()[(string)$c['price_type']] ?? (string)$c['price_type']) ?></td>
                    <td><b><?= e(number_format((float)$c['value'], 2, '.', '')) ?></b></td>
                    <td class="small">
                        <?php $limits = []; ?>
                        <?php if ($c['min_nights'] !== null): $limits[] = 'от ' . (int)$c['min_nights'] . ' ноч.'; endif; ?>
                        <?php if ($c['max_nights'] !== null): $limits[] = 'до ' . (int)$c['max_nights'] . ' ноч.'; endif; ?>
                        <?php if ($c['adults'] !== null): $limits[] = 'гостей: ' . (int)$c['adults']; endif; ?>
                        <?php if ((string)$c['arrive_days'] !== ''): $limits[] = 'заезд: ' . (string)$c['arrive_days']; endif; ?>
                        <?php if ($c['date_from'] !== null): $limits[] = dd((string)$c['date_from']) . '–' . dd((string)$c['date_to']); endif; ?>
                        <?= e($limits ? implode(', ', $limits) : '—') ?>
                    </td>
                    <td>
                        <?php if (can('rates.edit')): ?>
                            <form method="post" action="/tariffs/condition/delete" class="inline" data-confirm="Удалить условие?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                <button class="link danger" type="submit">Убрать</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <?php if (can('rates.edit')): ?>
    <details>
        <summary>Добавить условие</summary>
        <form method="post" action="/tariffs/condition/save" class="stack" style="margin-top:10px">
            <?= csrf_field() ?>
            <input type="hidden" name="tariff_id" value="<?= $tid ?>">
            <div class="form-grid">
                <label>Название<input name="name" maxlength="120" placeholder="от 5 ночей −10 %"></label>
                <label>Тип
                    <select name="price_type">
                        <?php foreach (tariff_price_types() as $key => $label): ?>
                            <option value="<?= e($key) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Значение<input name="value" required inputmode="decimal" value="100"></label>
                <label>Порядок<input name="priority" value="10" inputmode="numeric"></label>
                <label>От ночей<input name="min_nights" inputmode="numeric" placeholder="5"></label>
                <label>До ночей<input name="max_nights" inputmode="numeric"></label>
                <label>Гостей<input name="adults" inputmode="numeric" placeholder="1"></label>
                <label>Категория
                    <select name="room_type_id">
                        <option value="0">Все</option>
                        <?php foreach ($types as $rt): ?>
                            <option value="<?= (int)$rt['id'] ?>"><?= e((string)$rt['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Действует с<input type="date" name="date_from"></label>
                <label>Действует по<input type="date" name="date_to"></label>
            </div>
            <div>
                <span class="muted small">Только при заезде в дни:</span>
                <?php foreach (tariff_days_labels() as $num => $label): ?>
                    <label class="inline"><input type="checkbox" name="arrive_days[]" value="<?= $num ?>" <?= $num === 7 ? 'checked' : '' ?>> <?= e($label) ?></label>
                <?php endforeach; ?>
            </div>
            <label class="inline"><input type="checkbox" name="active" value="1" checked> Действует</label>
            <button class="btn" type="submit">Добавить условие</button>
        </form>
    </details>
    <?php endif; ?>

    <h3>Сезонные цены тарифа</h3>
    <p class="muted small">Цена за ночь для указанной категории на эти даты. Перекрывает базовую цену категории,
        но уступает цене отдельного дня из «Календаря цен».</p>
    <?php if (!$t['periods']): ?>
        <p class="empty">Сезонных цен нет — стоимость берётся из базовой цены категории.</p>
    <?php else: ?>
        <table class="tbl">
            <thead><tr><th>Название</th><th>Категория</th><th>Даты</th><th>Цена за ночь</th><th>Мин. ночей</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($t['periods'] as $p): ?>
                <tr>
                    <td><?= e((string)$p['name']) ?></td>
                    <td><?= (int)($p['room_type_id'] ?? 0) > 0
                        ? e((string)(($typeNames ?? [])[(int)$p['room_type_id']] ?? 'категория ' . (int)$p['room_type_id']))
                        : 'Все категории' ?></td>
                    <td><?= e(dd((string)$p['date_from'])) ?> — <?= e(dd((string)$p['date_to'])) ?></td>
                    <td><b><?= e(money((float)$p['price'])) ?></b></td>
                    <td><?= (int)($p['min_stay'] ?? 1) ?></td>
                    <td>
                        <?php if (can('rates.edit')): ?>
                            <form method="post" action="/tariffs/period/delete" class="inline" data-confirm="Удалить период?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                <button class="link danger" type="submit">Убрать</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <?php if (can('rates.edit')): ?>
    <details>
        <summary>Добавить сезонную цену</summary>
        <form method="post" action="/tariffs/period/save" class="stack" style="margin-top:10px">
            <?= csrf_field() ?>
            <input type="hidden" name="tariff_id" value="<?= $tid ?>">
            <div class="form-grid">
                <label>Название<input name="name" maxlength="120" placeholder="Высокий сезон"></label>
                <label>Цена за ночь, ₽<input name="price" required inputmode="decimal"></label>
                <label>С<input type="date" name="date_from" required></label>
                <label>По<input type="date" name="date_to" required></label>
                <label>Порядок<input name="priority" value="10" inputmode="numeric"></label>
                <label>Категория
                    <select name="room_type_id">
                        <option value="0">Все</option>
                        <?php foreach ($types as $rt): ?>
                            <option value="<?= (int)$rt['id'] ?>"><?= e((string)$rt['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <button class="btn" type="submit">Добавить цену</button>
        </form>
    </details>
    <?php endif; ?>

    <h3>Закрытие дат</h3>
    <?php if (!$t['closures']): ?>
        <p class="empty">Закрытых дат нет.</p>
    <?php else: ?>
        <table class="tbl">
            <thead><tr><th>Дата</th><th>Заезд</th><th>Выезд</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($t['closures'] as $c): ?>
                <tr>
                    <td><?= e(dd((string)$c['close_date'])) ?></td>
                    <td><?= (int)$c['no_checkin'] ? 'закрыт' : '—' ?></td>
                    <td><?= (int)$c['no_checkout'] ? 'закрыт' : '—' ?></td>
                    <td>
                        <?php if (can('rates.edit')): ?>
                            <form method="post" action="/tariffs/closure/delete" class="inline" data-confirm="Снять закрытие?">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                                <button class="link danger" type="submit">Снять</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <?php if (can('rates.edit')): ?>
    <details>
        <summary>Закрыть дату</summary>
        <form method="post" action="/tariffs/closure/save" class="inline" style="margin-top:10px">
            <?= csrf_field() ?>
            <input type="hidden" name="tariff_id" value="<?= $tid ?>">
            <label>Дата<input type="date" name="close_date" required></label>
            <label class="inline"><input type="checkbox" name="no_checkin" value="1" checked> Запрет заезда</label>
            <label class="inline"><input type="checkbox" name="no_checkout" value="1"> Запрет выезда</label>
            <button class="btn btn-sm" type="submit">Закрыть</button>
        </form>
    </details>
    <?php endif; ?>
</section>
<?php endforeach; ?>
