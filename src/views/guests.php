<?php $active = 'guests'; ?>
<header class="topbar">
    <div>
        <h1>Гости</h1>
        <p class="muted">
            <?php if (!empty($pager)): ?>
                Показано <?= (int)$pager['from'] ?>–<?= (int)$pager['to'] ?> из <?= (int)$pager['total'] ?>
            <?php else: ?>
                <?= count($list) ?> записей в базе
            <?php endif; ?>
        </p>
    </div>
    <div class="topbar-actions">
        <?php $exportQuery = http_build_query(array_filter([
            'q' => (string)($search ?? ''),
            'location' => (int)($locationSel ?? 0) ?: '',
        ], static fn($v): bool => $v !== '' && $v !== null)); ?>
        <a class="btn btn-ghost" href="/export/guests.xlsx<?= $exportQuery !== '' ? '?' . e($exportQuery) : '' ?>">Выгрузить в Excel</a>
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
    <input type="hidden" name="per" value="<?= (int)($pager['per'] ?? 50) ?>">
</form>

<div class="card">
<?php if (!$list): ?>
    <p class="empty">Гостей не найдено.</p>
<?php else: ?>
    <form method="get" action="/guests/merge" id="guests-merge">
    <table class="tbl">
        <thead><tr><th class="pick"><input type="checkbox" data-guest-check-all title="Отметить всех на странице"></th><th>Гость</th><th>Телефон</th><th>E-mail</th><th class="num">Бронирований</th><th class="num">Оплачено</th><th>Добавлен</th></tr></thead>
        <tbody>
        <?php foreach ($list as $g): ?>
            <?php $st = ($stats ?? [])[(int)$g['id']] ?? ['stays' => 0, 'paid' => 0.0]; ?>
            <tr class="rowlink" data-href="/guest/<?= (int)$g['id'] ?>">
                <td class="center"><input type="checkbox" name="ids[]" value="<?= (int)$g['id'] ?>"></td>
                <td>
                    <a class="link" href="/guest/<?= (int)$g['id'] ?>"><b><?= e(trim($g['last_name'] . ' ' . $g['first_name'] . ' ' . $g['middle_name'])) ?: 'Без имени' ?></b></a>
                </td>
                <td class="mono"><?= e($g['phone']) ?></td>
                <td><?= e($g['email']) ?></td>
                <td class="num"><b><?= (int)$st['stays'] ?></b></td>
                <td class="num"><?= $st['paid'] > 0 ? e(money((float)$st['paid'])) : '<span class="muted">—</span>' ?></td>
                <td class="muted"><?= e(dd((string)$g['created_at'])) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <div class="row" style="margin-top:10px">
        <button class="btn" type="submit">Объединить выбранных</button>
        <span class="muted small">Отметьте две и более карточки: на следующем экране выберете основную.</span>
    </div>
    </form>
    <?= pagination_html($pager ?? pagination_state(0, 1, 50), ['q' => $search ?? '', 'location' => $locationSel ?? '']) ?>
<?php endif; ?>
</div>
