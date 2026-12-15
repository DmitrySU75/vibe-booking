<?php $active = 'rates'; ?>
<header class="topbar">
    <div>
        <h1>Промокоды</h1>
        <p class="muted">Скидка по промокоду уменьшает только стоимость проживания. Лимит действует на код целиком.</p>
    </div>
</header>

<section class="card">
    <details>
        <summary><b>Новый промокод</b></summary>
        <form method="post" action="/promos/save" class="stack" style="margin-top:12px">
            <?= csrf_field() ?>
            <div class="form-grid">
                <label>Название<input name="name" maxlength="120" placeholder="Осенняя акция"></label>
                <label>Код<input name="code" required maxlength="40" placeholder="AUTUMN10" style="text-transform:uppercase"></label>
                <label>Тип скидки
                    <select name="discount_type">
                        <option value="PERCENT">Процент от проживания</option>
                        <option value="AMOUNT">Фиксированная сумма, ₽</option>
                    </select>
                </label>
                <label>Скидка<input name="value" required inputmode="decimal" placeholder="10"></label>
                <label>Лимит использований (0 — без лимита)<input name="limit_total" value="0" inputmode="numeric"></label>
                <label>Действует с<input type="date" name="valid_from"></label>
                <label>Действует по<input type="date" name="valid_to"></label>
                <label>Проживание с<input type="date" name="stay_from"></label>
                <label>Проживание по<input type="date" name="stay_to"></label>
                <label>От ночей<input name="min_nights" value="0" inputmode="numeric"></label>
                <label>До ночей (0 — без предела)<input name="max_nights" value="0" inputmode="numeric"></label>
                <label>Дней до заезда (0 — без ограничения)<input name="days_before_arrival" value="0" inputmode="numeric"></label>
            </div>
            <label class="inline"><input type="checkbox" name="active" value="1" checked> Действует</label>
            <button class="btn" type="submit">Создать промокод</button>
        </form>
    </details>
</section>

<?php if (!$promos): ?>
    <section class="card"><p class="empty">Промокодов пока нет.</p></section>
<?php else: ?>
<section class="card">
    <table class="tbl">
        <thead><tr><th>Название</th><th>Код</th><th>Скидка</th><th>Лимит / использовано</th><th>Действует</th><th>Проживание</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($promos as $p): ?>
            <tr>
                <td><?= e((string)$p['name']) ?><?= (int)$p['active'] ? '' : ' <span class="muted small">(выкл.)</span>' ?></td>
                <td><code><?= e((string)$p['code']) ?></code></td>
                <td>
                    <b><?= (string)$p['discount_type'] === 'AMOUNT'
                        ? e(money((float)$p['value']))
                        : e(number_format((float)$p['value'], 0, '.', '') . ' %') ?></b>
                </td>
                <td><?= (int)$p['limit_total'] > 0 ? (int)$p['limit_total'] . ' / ' . (int)$p['used'] : 'без лимита / ' . (int)$p['used'] ?></td>
                <td class="small">
                    <?= $p['valid_from'] !== null ? e(dd((string)$p['valid_from'])) : '—' ?>
                    – <?= $p['valid_to'] !== null ? e(dd((string)$p['valid_to'])) : '—' ?>
                </td>
                <td class="small">
                    <?= $p['stay_from'] !== null ? e(dd((string)$p['stay_from'])) : '—' ?>
                    – <?= $p['stay_to'] !== null ? e(dd((string)$p['stay_to'])) : '—' ?>
                    <?php $rules = []; ?>
                    <?php if ((int)$p['min_nights'] > 0): $rules[] = 'от ' . (int)$p['min_nights'] . ' ноч.'; endif; ?>
                    <?php if ((int)$p['max_nights'] > 0): $rules[] = 'до ' . (int)$p['max_nights'] . ' ноч.'; endif; ?>
                    <?php if ((int)$p['days_before_arrival'] > 0): $rules[] = 'за ' . (int)$p['days_before_arrival'] . ' дн.'; endif; ?>
                    <?= $rules ? '<br>' . e(implode(', ', $rules)) : '' ?>
                </td>
                <td>
                    <?php if (can('rates.edit')): ?>
                        <form method="post" action="/promos/toggle" class="inline">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                            <button class="link" type="submit"><?= (int)$p['active'] ? 'Выключить' : 'Включить' ?></button>
                        </form>
                        <form method="post" action="/promos/delete" class="inline" data-confirm="Удалить промокод?">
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
