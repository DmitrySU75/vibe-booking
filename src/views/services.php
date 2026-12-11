<?php $active = 'services'; ?>
<header class="topbar">
    <div>
        <h1>Дополнительные услуги</h1>
        <p class="muted">Выбираются в брони; в категории номера задаётся, какие услуги ей доступны.</p>
    </div>
</header>

<section class="card">
    <h2>Справочник</h2>
    <table class="tbl">
        <thead><tr><th>Название</th><th>Цена</th><th>Тип</th><th>Мин/макс</th><th>Сортировка</th><th>Действует</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($services as $s): ?>
            <tr>
                <td><b><?= e((string)$s['name']) ?></b><?php if (!empty($s['required'])): ?> <span class="badge">обязательная</span><?php endif; ?></td>
                <td><?= e(money((float)$s['price'])) ?></td>
                <td><?= e($types[(string)$s['price_type']] ?? (string)$s['price_type']) ?></td>
                <td><?= (int)$s['min_qty'] ?> / <?= (int)$s['max_qty'] ?></td>
                <td><?= (int)$s['sort'] ?></td>
                <td><?= !empty($s['active']) ? 'да' : 'нет' ?></td>
                <td>
                    <a class="link" href="/services?id=<?= (int)$s['id'] ?>">Изменить</a>
                    <form method="post" action="/services/delete" style="display:inline" data-confirm="Удалить услугу?">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                        <button class="link danger" type="submit">Удалить</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$services): ?>
            <tr><td colspan="7" class="muted">Пока нет ни одной услуги — добавьте первую ниже.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</section>

<?php $e = $edit ?? null; ?>
<section class="card">
    <h2><?= $e ? 'Изменить услугу' : 'Новая услуга' ?></h2>
    <form class="stack box" method="post" action="/services/save">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= (int)($e['id'] ?? 0) ?>">
        <label>Название<input name="name" value="<?= e((string)($e['name'] ?? '')) ?>" required maxlength="120"></label>
        <label>Описание<textarea name="description" rows="2" maxlength="4000"><?= e((string)($e['description'] ?? '')) ?></textarea></label>
        <div class="form-grid">
            <label>Цена, ₽<input name="price" value="<?= e((string)(float)($e['price'] ?? 0)) ?>"></label>
            <label>Тип расчёта
                <select name="price_type">
                    <?php foreach ($types as $code => $label): ?>
                        <option value="<?= e($code) ?>" <?= (string)($e['price_type'] ?? 'ONCE') === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Мин. кол-во<input name="min_qty" value="<?= (int)($e['min_qty'] ?? 0) ?>"></label>
            <label>Макс. кол-во<input name="max_qty" value="<?= (int)($e['max_qty'] ?? 10) ?>"></label>
            <label>Доступна с<input type="date" name="available_from" value="<?= e((string)($e['available_from'] ?? '')) ?>"></label>
            <label>До<input type="date" name="available_to" value="<?= e((string)($e['available_to'] ?? '')) ?>"></label>
            <label>Недоступна в день заезда
                <select name="unavailable_weekday">
                    <?php $wd = ['Любой', 'Понедельник', 'Вторник', 'Среда', 'Четверг', 'Пятница', 'Суббота', 'Воскресенье']; ?>
                    <?php foreach ($wd as $i => $label): ?>
                        <option value="<?= $i ?>" <?= (int)($e['unavailable_weekday'] ?? 0) === $i ? 'selected' : '' ?>><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Сортировка<input name="sort" value="<?= (int)($e['sort'] ?? 100) ?>"></label>
        </div>
        <div style="display:flex;flex-wrap:wrap;gap:10px 22px">
            <label class="check"><input type="checkbox" name="required" value="1" <?= !empty($e['required']) ? 'checked' : '' ?>> Обязательная</label>
            <label class="check"><input type="checkbox" name="full_only" value="1" <?= !empty($e['full_only']) ? 'checked' : '' ?>> Только при полной занятости</label>
            <label class="check"><input type="checkbox" name="active" value="1" <?= !$e || !empty($e['active']) ? 'checked' : '' ?>> Действует</label>
        </div>
        <div class="row">
            <button class="btn" type="submit">Сохранить</button>
            <?php if ($e): ?><a class="link" href="/services">Отменить</a><?php endif; ?>
        </div>
    </form>
</section>
