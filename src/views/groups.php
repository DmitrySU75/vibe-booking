<?php $active = 'groups'; ?>
<header class="topbar">
    <div>
        <h1>Групповые заявки</h1>
        <p class="muted">Несколько активов в одной заявке: один гость, одни даты, одна оплата.</p>
    </div>
    <?php if (can('booking.create')): ?>
        <a class="btn" href="/groups/new">Новая заявка</a>
    <?php endif; ?>
</header>

<?php if (!$groups): ?>
    <div class="card"><p class="empty">Групповых заявок пока нет.</p></div>
<?php else: ?>
<div class="card">
    <table class="tbl">
        <thead>
        <tr><th>Заявка</th><th>Даты</th><th>Позиций</th><th>Сумма</th><th>Статус</th><th></th></tr>
        </thead>
        <tbody>
        <?php foreach ($groups as $g): ?>
            <tr>
            <td>
                <b><?= e(group_display_name($g)) ?></b>
                <span class="muted small mono"><?= e($g['code']) ?></span>
            </td>
                <td class="mono"><?= e(dd((string)$g['date_in'])) ?> → <?= e(dd((string)$g['date_out'])) ?></td>
                <td><?= (int)$g['items_count'] ?></td>
                <td><?= e(money((float)$g['total'])) ?></td>
                <td><span class="pill st-<?= e($g['status']) ?>"><?= e(group_statuses()[$g['status']] ?? $g['status']) ?></span></td>
                <td><a class="link" href="/groups/<?= (int)$g['id'] ?>">Открыть</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
