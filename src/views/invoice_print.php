<?php
/**
 * Печатная форма счёта на оплату.
 * @var array $invoice
 * @var array|null $booking
 * @var array $org
 */
$b = $booking;
$period = '';
if ($b) {
    $period = dd((string)$b['date_in']) . (($b['kind'] ?? 'NIGHT') === 'HOUR' ? '' : ' — ' . dd((string)$b['date_out']));
}
$serviceRows = [];
if ($b) {
    $serviceRows = booking_services_all((int)$b['id']);
}
$lodging = $b ? (float)($b['lodging_total'] ?? 0) : 0.0;
if ($b && $lodging <= 0) {
    $lodging = (float)$b['total'] - (float)booking_services_total((int)$b['id']);
}
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <title>Счёт <?= e((string)$invoice['number']) ?></title>
    <style>
        body { font-family: "DejaVu Sans", Arial, sans-serif; color: #1a1a1a; margin: 28px; font-size: 14px; }
        h1 { font-size: 20px; margin: 0 0 4px; }
        .head { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; }
        .muted { color: #666; }
        .requisites { font-size: 12px; line-height: 1.5; }
        table { width: 100%; border-collapse: collapse; margin: 18px 0; }
        th, td { border: 1px solid #999; padding: 7px 9px; text-align: left; vertical-align: top; }
        th { background: #f0f0f0; font-weight: 600; }
        .num { text-align: right; white-space: nowrap; }
        .total td { font-weight: 700; }
        .sign { display: flex; justify-content: space-between; margin-top: 34px; font-size: 13px; }
        .print-bar { margin-bottom: 16px; }
        @media print { .print-bar { display: none; } body { margin: 0; } }
    </style>
</head>
<body>
<div class="print-bar">
    <button onclick="window.print()">Печать / сохранить в PDF</button>
    <a href="/booking/<?= $b ? (int)$b['id'] : 0 ?>">Вернуться к брони</a>
</div>

<div class="head">
    <div>
        <h1>Счёт на оплату № <?= e((string)$invoice['number']) ?></h1>
        <p class="muted">от <?= e($invoice['issued_at'] ? date('d.m.Y', strtotime((string)$invoice['issued_at'])) : '—') ?></p>
    </div>
    <div class="requisites">
        <?php if ((string)$org['name'] !== ''): ?>
            <b><?= e((string)$org['name']) ?></b><br>
        <?php endif; ?>
        <?php if ((string)$org['inn'] !== ''): ?>ИНН <?= e((string)$org['inn']) ?><?php endif; ?>
        <?php if ((string)$org['kpp'] !== ''): ?> · КПП <?= e((string)$org['kpp']) ?><?php endif; ?><br>
        <?php if ((string)$org['address'] !== ''): ?><?= e((string)$org['address']) ?><br><?php endif; ?>
        <?php if ((string)$org['phone'] !== ''): ?>Тел. <?= e((string)$org['phone']) ?><?php endif; ?>
        <?php if ((string)$org['email'] !== ''): ?> · <?= e((string)$org['email']) ?><?php endif; ?>
    </div>
</div>

<table>
    <tr>
        <th style="width:50%">Плательщик</th>
        <th>Банковские реквизиты исполнителя</th>
    </tr>
    <tr>
        <td>
            <b><?= e((string)$invoice['payer_name']) ?></b><br>
            <?php if ((string)$invoice['payer_inn'] !== ''): ?>ИНН <?= e((string)$invoice['payer_inn']) ?><br><?php endif; ?>
            <?php if ((string)$invoice['payer_kpp'] !== ''): ?>КПП <?= e((string)$invoice['payer_kpp']) ?><br><?php endif; ?>
            <?php if ((string)$invoice['payer_address'] !== ''): ?><?= e((string)$invoice['payer_address']) ?><?php endif; ?>
        </td>
        <td class="requisites">
            <?php if ((string)$org['bank'] !== ''): ?><?= e((string)$org['bank']) ?><br><?php endif; ?>
            <?php if ((string)$org['account'] !== ''): ?>Р/с <?= e((string)$org['account']) ?><?php endif; ?>
            <?php if ((string)$org['bank'] === '' && (string)$org['account'] === ''): ?>
                <span class="muted">Реквизиты заполняются в настройках организации.</span>
            <?php endif; ?>
        </td>
    </tr>
</table>

<table>
    <thead>
    <tr>
        <th style="width:40px">№</th>
        <th>Наименование</th>
        <th style="width:90px">Кол-во</th>
        <th style="width:120px">Цена</th>
        <th style="width:130px">Сумма</th>
    </tr>
    </thead>
    <tbody>
    <?php $n = 0; ?>
    <?php if ($b): ?>
        <?php $n++; ?>
        <tr>
            <td><?= $n ?></td>
            <td>
                Проживание: <?= e((string)$b['room_name']) ?> (<?= e((string)$b['type_name']) ?>),
                <?= e($period) ?><?= !empty($b['code']) ? ', бронь ' . e((string)$b['code']) : '' ?>
            </td>
            <td class="num"><?= max(1, nights_between((string)$b['date_in'], (string)$b['date_out'])) ?> сут.</td>
            <td class="num"><?= e(money2($lodging)) ?></td>
            <td class="num"><?= e(money2($lodging)) ?></td>
        </tr>
        <?php foreach ($serviceRows as $sv): ?>
            <?php $n++; ?>
            <tr>
                <td><?= $n ?></td>
                <td><?= e((string)$sv['name']) ?></td>
                <td class="num"><?= (int)$sv['qty'] ?></td>
                <td class="num"><?= e(money2((float)$sv['price'])) ?></td>
                <td class="num"><?= e(money2((float)$sv['amount'])) ?></td>
            </tr>
        <?php endforeach; ?>
    <?php endif; ?>
    <tr class="total">
        <td colspan="4" class="num">Итого к оплате</td>
        <td class="num"><?= e(money2((float)$invoice['amount'])) ?></td>
    </tr>
    </tbody>
</table>

<p class="muted">
    Оплатить до <?= e($invoice['due_date'] ? date('d.m.Y', strtotime((string)$invoice['due_date'])) : '—') ?>.
    <?php if ((string)$invoice['comment'] !== ''): ?>Назначение платежа: <?= e((string)$invoice['comment']) ?>.<?php endif; ?>
</p>

<div class="sign">
    <div>Руководитель ______________________</div>
    <div>Бухгалтер ______________________</div>
</div>
</body>
</html>
