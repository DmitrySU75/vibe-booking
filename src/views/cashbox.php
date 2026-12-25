<?php $active = 'cashbox'; ?>
<header class="topbar">
    <div>
        <h1>Касса LitePMS</h1>
        <p class="muted">
            <?= e(dd($from)) ?> — <?= e(dd($to)) ?> ·
            привязано <?= (int)$linkedCount ?> на <?= e(money($linked)) ?> ·
            <b>не привязано <?= (int)$unlinkedCount ?> на <?= e(money($unlinked)) ?></b>
        </p>
    </div>
    <div class="topbar-actions">
        <?php $exportQuery = http_build_query(array_filter([
            'from' => $from, 'to' => $to,
            'unlinked' => $onlyUnlinked ? '1' : '',
        ], static fn($v): bool => $v !== '' && $v !== null)); ?>
        <a class="btn btn-ghost" href="/export/cashbox.xlsx<?= $exportQuery !== '' ? '?' . e($exportQuery) : '' ?>">Выгрузить в Excel</a>
    </div>
</header>

<form class="card filters" method="get" action="/cashbox">
    <label>С <input type="date" name="from" value="<?= e($from) ?>"></label>
    <label>По <input type="date" name="to" value="<?= e($to) ?>"></label>
    <label class="grow">Поиск <input name="q" value="<?= e($search) ?>" placeholder="гость, номер, комментарий, бронь"></label>
    <label class="pick-label">
        <input type="checkbox" name="unlinked" value="1" <?= $onlyUnlinked ? 'checked' : '' ?>>
        <span>только непривязанные</span>
    </label>
    <input type="hidden" name="per" value="<?= (int)($pager['per'] ?? 50) ?>">
    <button class="btn" type="submit">Показать</button>
</form>

<div class="card">
    <?php if (!$items): ?>
        <p class="empty">За выбранный период операций нет.</p>
    <?php else: ?>
        <table class="tbl">
            <thead>
            <tr>
                <th>Дата</th>
                <th>Операция</th>
                <th class="num">Сумма</th>
                <th>Способ</th>
                <th>Бронь</th>
                <th>Номер</th>
                <th>Гость</th>
                <th>Комментарий</th>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($items as $op): ?>
                <tr>
                    <td class="mono"><?= e(date('d-m-Y H:i', strtotime($op['date']))) ?></td>
                    <td><?= e($op['operation']) ?></td>
                    <td class="num"><b><?= e(money((float)$op['amount'])) ?></b></td>
                    <td><?= e($op['pay_type']) ?></td>
                    <td>
                        <?php if ($op['booking_id'] > 0): ?>
                            <a class="link" href="/booking/<?= (int)$op['booking_id'] ?>"><?= e($op['booking_code']) ?></a>
                        <?php else: ?>
                            <span class="pill" style="background:#fff3f3;color:#a00">не привязано</span>
                            <span class="muted small">LitePMS #<?= e($op['external'] ?: '—') ?></span>
                        <?php endif; ?>
                        <?php if (!empty($op['loaded'])): ?>
                            <br><span class="muted small">в базе<?= $op['payment_at'] !== '' ? ' с ' . e(date('d-m-Y H:i', strtotime((string)$op['payment_at']))) : '' ?></span>
                        <?php elseif ($op['booking_id'] > 0): ?>
                            <br><span class="muted small" style="color:#a60">не загружено в базу</span>
                        <?php endif; ?>
                    </td>
                    <td><?= e($op['room']) ?></td>
                    <td><?= e($op['client']) ?></td>
                    <td class="muted"><?= e($op['comment']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?= pagination_html($pager, ['from' => $from, 'to' => $to, 'q' => $search, 'unlinked' => $onlyUnlinked ? '1' : '']) ?>
    <?php endif; ?>
</div>
