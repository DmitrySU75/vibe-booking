<?php $active = 'guests'; ?>
<header class="topbar">
    <div>
        <h1>Гости</h1>
        <p class="muted"><?= count($list) ?> записей в базе</p>
    </div>
</header>

<form class="card filters" method="get" action="/guests">
    <label>Локация
        <select name="location" data-autosubmit>
            <option value="0">Все</option>
            <?php foreach (($locations ?? []) as $loc): ?>
                <option value="<?= (int)$loc['id'] ?>" <?= (int)($locationSel ?? 0) === (int)$loc['id'] ? 'selected' : '' ?>><?= e((string)$loc['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label class="grow">Поиск <input name="q" value="<?= e($search) ?>" placeholder="фамилия, телефон, e-mail"></label>
    <button class="btn" type="submit">Найти</button>
</form>

<div class="card">
<?php if (!$list): ?>
    <p class="empty">Гостей не найдено.</p>
<?php else: ?>
    <table class="tbl">
        <thead><tr><th>Гость</th><th>Телефон</th><th>E-mail</th><th>Страна</th><th class="num">Бронирований</th><th class="num">Оплачено</th><th>Добавлен</th></tr></thead>
        <tbody>
        <?php foreach ($list as $g): ?>
            <?php $st = ($stats ?? [])[(int)$g['id']] ?? ['stays' => 0, 'paid' => 0.0]; ?>
            <tr class="rowlink" data-href="/guest/<?= (int)$g['id'] ?>">
                <td><b><?= e(trim($g['last_name'] . ' ' . $g['first_name'] . ' ' . $g['middle_name'])) ?: 'Без имени' ?></b></td>
                <td class="mono"><?= e($g['phone']) ?></td>
                <td><?= e($g['email']) ?></td>
                <td><?= e($g['country']) ?></td>
                <td class="num"><b><?= (int)$st['stays'] ?></b></td>
                <td class="num"><?= $st['paid'] > 0 ? e(money((float)$st['paid'])) : '<span class="muted">—</span>' ?></td>
                <td class="muted"><?= e(dd((string)$g['created_at'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
</div>
