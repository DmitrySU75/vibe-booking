<?php $active = 'rates'; ?>
<header class="topbar">
    <div>
        <h1>Тарифы и сезоны</h1>
        <p class="muted">Периоды переопределяют базовую цену категории. Приоритет — выше число, важнее правило.</p>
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
</header>

<div class="cols">
    <section class="card">
        <h2>Периоды</h2>
        <?php if (!$periods): ?>
            <p class="empty">Особых периодов нет — действует базовая цена категорий.</p>
        <?php else: ?>
            <table class="tbl">
                <thead><tr><th>Название</th><th>Категория</th><th>Период</th><th>Цена</th><th>Мин. ночей</th><th>Приоритет</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($periods as $p): ?>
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
        <?php endif; ?>
    </section>

    <?php if (can('rates.edit')): ?>
    <section class="card">
        <h2>Новый период</h2>
        <form class="stack" method="post" action="/rates/save">
            <?= csrf_field() ?>
            <label>Название<input name="name" maxlength="120" placeholder="Высокий сезон"></label>
            <label>Категория
                <select name="room_type_id">
                    <option value="">Все категории</option>
                    <?php foreach ($types as $t): ?>
                        <option value="<?= (int)$t['id'] ?>"><?= e($t['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <div class="form-grid">
                <label>С <input type="date" name="date_from" required></label>
                <label>По <input type="date" name="date_to" required></label>
            </div>
            <label>Цена за ночь, ₽<input name="price" required></label>
            <label>Мин. ночей<input name="min_stay" value="1" min="1" max="30"></label>
            <label>Приоритет<input name="priority" value="20" min="0" max="100"></label>
            <button class="btn" type="submit">Сохранить тариф</button>
        </form>
    </section>
    <?php endif; ?>
</div>
