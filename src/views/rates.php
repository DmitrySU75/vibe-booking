<?php $active = 'rates'; ?>
<?php $typeLoc = $typeLocations ?? []; ?>
<header class="topbar">
    <div>
        <h1>Тарифы и сезоны</h1>
        <p class="muted">Базовая цена — по категории. Период действует на выбранную категорию или на всю локацию.
            Приоритет — выше число, важнее правило.</p>
    </div>
    <form method="get" action="/rates" class="inline">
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
    <a class="btn btn-sm" href="/rates/calendar">Календарь цен</a>
</header>

<div class="cols">
    <div class="stack">
        <?php if (!$groups && !$globalPeriods): ?>
            <section class="card"><p class="empty">Доступных размещений нет.</p></section>
        <?php endif; ?>
        <?php foreach ($groups as $g): ?>
            <section class="card">
                <h2><?= e($g['name']) ?></h2>
                <h3>Базовые цены</h3>
                <?php if (!$g['types']): ?>
                    <p class="muted small">В этой локации пока нет категорий — добавьте их в «Номерной фонд».</p>
                <?php else: ?>
                    <table class="tbl">
                        <thead><tr><th>Категория</th><th>Код</th><th>База, ₽/ночь</th><th>Выходные</th><th>Мин. ночей</th></tr></thead>
                        <tbody>
                        <?php foreach ($g['types'] as $t): ?>
                            <tr>
                                <td><b><?= e($t['name']) ?></b></td>
                                <td class="mono"><?= e($t['code']) ?></td>
                                <td><?= e(money((float)$t['base_price'])) ?></td>
                                <td><?= e(money((float)($t['weekend_price'] ?? 0))) ?></td>
                                <td><?= (int)$t['min_stay'] ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="muted small">Базовые цены редактируются в «Номерной фонд» → «Категории и цены».</p>
                <?php endif; ?>

                <h3>Сезонные периоды</h3>
                <?php if (!$g['periods']): ?>
                    <p class="muted small">Особых периодов нет — действует базовая цена категорий.</p>
                <?php else: ?>
                    <table class="tbl">
                        <thead><tr><th>Название</th><th>Категория</th><th>Период</th><th>Цена</th><th>Мин. ночей</th><th>Приоритет</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($g['periods'] as $p): ?>
                            <tr>
                                <td><b><?= e($p['name'] ?: 'Без названия') ?></b></td>
                                <td><?= e($p['type_name'] ?? 'Все категории локации') ?></td>
                                <td class="mono"><?= e(dd((string)$p['date_from'])) ?> → <?= e(dd((string)$p['date_to'])) ?></td>
                                <td><?= e(money((float)$p['price'])) ?></td>
                                <td><?= (int)$p['min_stay'] ?></td>
                                <td><?= (int)$p['priority'] ?></td>
                                <td>
                                    <?php if (can('rates.edit')): ?>
                                    <form method="post" action="/rates/delete" data-confirm="Удалить тариф?" class="inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                        <button class="link danger" type="submit">Удалить</button>
                                    </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>

        <?php if ($globalPeriods): ?>
            <section class="card">
                <h2>Общие периоды — действуют на все размещения</h2>
                <table class="tbl">
                    <thead><tr><th>Название</th><th>Категория</th><th>Период</th><th>Цена</th><th>Мин. ночей</th><th>Приоритет</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($globalPeriods as $p): ?>
                        <tr>
                            <td><b><?= e($p['name'] ?: 'Без названия') ?></b></td>
                            <td><?= e($p['type_name'] ?? 'Все категории') ?></td>
                            <td class="mono"><?= e(dd((string)$p['date_from'])) ?> → <?= e(dd((string)$p['date_to'])) ?></td>
                            <td><?= e(money((float)$p['price'])) ?></td>
                            <td><?= (int)$p['min_stay'] ?></td>
                            <td><?= (int)$p['priority'] ?></td>
                            <td>
                                <?php if (can('rates.edit')): ?>
                                <form method="post" action="/rates/delete" data-confirm="Удалить тариф?" class="inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                                    <button class="link danger" type="submit">Удалить</button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php endif; ?>
    </div>

    <?php if (can('rates.edit')): ?>
    <div class="accordion">
        <details class="accordion-item" open>
            <summary class="accordion-head">Новый период</summary>
            <div class="accordion-body">
                <form class="stack" method="post" action="/rates/save">
                    <?= csrf_field() ?>
                    <label>Название<input name="name" maxlength="120" placeholder="Высокий сезон"></label>
                    <label>Локация
                        <select name="location_id" data-scope="location" data-target="rate-room-type">
                            <?php foreach ($locations as $loc): ?>
                                <option value="<?= (int)$loc['id'] ?>" <?= (int)($locationSel ?? 0) === (int)$loc['id'] ? 'selected' : '' ?>><?= e($loc['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Категория
                        <select name="room_type_id" id="rate-room-type">
                            <option value="">Все категории выбранной локации</option>
                            <?php foreach ($locations as $loc): ?>
                                <?php
                                $locTypes = array_filter($types, static fn(array $t): bool =>
                                    (int)($typeLoc[(int)$t['object_id']] ?? 0) === (int)$loc['id']);
                                if (!$locTypes) continue;
                                ?>
                                <optgroup label="<?= e($loc['name']) ?>" data-location="<?= (int)$loc['id'] ?>">
                                    <?php foreach ($locTypes as $t): ?>
                                        <option value="<?= (int)$t['id'] ?>" data-location="<?= (int)$loc['id'] ?>"><?= e($t['name']) ?> · <?= e(money((float)$t['base_price'])) ?></option>
                                    <?php endforeach; ?>
                                </optgroup>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <p class="muted small">Период на категорию переопределяет период локации с тем же приоритетом.</p>
                    <div class="form-grid">
                        <label>С <input type="date" name="date_from" required></label>
                        <label>По <input type="date" name="date_to" required></label>
                    </div>
                    <label>Цена за ночь, ₽<input name="price" required></label>
                    <label>Мин. ночей<input name="min_stay" value="1" min="1" max="30"></label>
                    <label>Приоритет<input name="priority" value="20" min="0" max="100"></label>
                    <button class="btn" type="submit">Сохранить тариф</button>
                </form>
            </div>
        </details>
    </div>
    <?php endif; ?>
</div>
