<?php
/**
 * Печатная форма счёта на оплату (стандартная форма для юрлиц).
 * @var array $invoice
 * @var array|null $booking
 * @var array $org
 */
$b = $booking;
$period = '';
if ($b) {
    $period = dd((string)$b['date_in'])
        . (($b['kind'] ?? 'NIGHT') === 'HOUR' ? '' : ' — ' . dd((string)$b['date_out']));
}
$serviceRows = $b ? booking_services_all((int)$b['id']) : [];
$lodging = $b ? (float)($b['lodging_total'] ?? 0) : 0.0;
if ($b && $lodging <= 0) {
    $lodging = (float)$b['total'] - (float)booking_services_total((int)$b['id']);
}
$nights = $b ? max(1, nights_between((string)$b['date_in'], (string)$b['date_out'])) : 0;
$taxAmount = $b ? (float)($b['tax_amount'] ?? 0) : 0.0;
$rows = [];
if ($b) {
    $rows[] = [
        'title' => 'Проживание: ' . (string)$b['room_name'] . ' (' . (string)$b['type_name'] . '), ' . $period
            . (!empty($b['code']) ? ', бронь ' . (string)$b['code'] : ''),
        'qty' => $nights,
        'unit' => 'сут.',
        'price' => $nights > 0 ? round($lodging / $nights, 2) : $lodging,
        'amount' => $lodging,
    ];
    foreach ($serviceRows as $sv) {
        $rows[] = [
            'title' => (string)$sv['name'],
            'qty' => (int)$sv['qty'],
            'unit' => 'шт.',
            'price' => (float)$sv['price'],
            'amount' => (float)$sv['amount'],
        ];
    }
}
$total = (float)$invoice['amount'];
?>
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <title>Счёт № <?= e((string)$invoice['number']) ?></title>
    <style>
        @page { size: A4; margin: 14mm 12mm; }
        body {
            font-family: "Times New Roman", "DejaVu Serif", serif;
            color: #000;
            margin: 24px;
            font-size: 12pt;
            line-height: 1.35;
        }
        .print-bar { margin-bottom: 18px; font-family: Arial, sans-serif; font-size: 11pt; }
        .print-bar button {
            padding: 7px 16px;
            border: 1px solid #2a6df4;
            border-radius: 7px;
            background: #2a6df4;
            color: #fff;
            cursor: pointer;
            font-size: 11pt;
        }
        .print-bar a { margin-left: 14px; color: #2a6df4; }
        .bank {
            border-bottom: 2px solid #000;
            padding-bottom: 6px;
            margin-bottom: 4px;
            font-size: 10.5pt;
        }
        .bank .line { display: flex; gap: 10px; }
        .bank .line b { min-width: 62px; }
        .bank .name { font-weight: 700; margin-top: 4px; }
        .bank-warn {
            border: 1px solid #c00;
            background: #fff3f3;
            color: #a00;
            padding: 6px 10px;
            margin-bottom: 6px;
            font-size: 10.5pt;
            font-family: Arial, sans-serif;
        }
        .title { display: flex; justify-content: space-between; align-items: baseline; margin: 14px 0 2px; }
        .title h1 { font-size: 17pt; margin: 0; }
        .title .date { font-size: 12pt; }
        .parties { font-size: 11pt; margin: 10px 0; }
        .parties p { margin: 2px 0; }
        table.items { width: 100%; border-collapse: collapse; margin-top: 10px; }
        table.items th, table.items td {
            border: 1px solid #000;
            padding: 5px 6px;
            vertical-align: top;
        }
        table.items th { font-weight: 400; text-align: center; font-size: 10.5pt; }
        table.items td.num { text-align: right; white-space: nowrap; }
        table.items td.center { text-align: center; }
        table.totals { width: 100%; margin-top: 6px; font-size: 11pt; }
        table.totals td { padding: 2px 6px; }
        table.totals td.label { text-align: right; }
        table.totals td.value { text-align: right; width: 130px; white-space: nowrap; }
        .words { margin-top: 10px; font-size: 11pt; }
        .sign { display: flex; justify-content: space-between; gap: 40px; margin-top: 40px; font-size: 11pt; }
        .sign div { flex: 1; }
        .sign .line { display: inline-block; border-bottom: 1px solid #000; min-width: 150px; }
        .muted { color: #555; }
        @media print {
            .print-bar { display: none; }
            body { margin: 0; }
        }
    </style>
</head>
<body>
<div class="print-bar">
    <button type="button" id="btn-print" data-print>Печать / сохранить в PDF</button>
    <a href="/booking/<?= $b ? (int)$b['id'] : 0 ?>#invoices">Вернуться к брони</a>
</div>

<div class="bank">
    <?php if ((string)$org['name'] === '' || (string)$org['account'] === '' || (string)$org['bik'] === ''): ?>
        <div class="bank-warn">
            Реквизиты получателя не заполнены. Счёт нельзя оплатить по банку.
            Заполните: Настройки → «Реквизиты организации».
        </div>
    <?php endif; ?>
    <?php if ((string)$org['bank'] !== ''): ?>
        <div class="line"><b>Банк</b><span><?= e((string)$org['bank']) ?></span></div>
    <?php endif; ?>
    <div class="line">
        <?php if ((string)$org['bik'] !== ''): ?><b>БИК</b><span><?= e((string)$org['bik']) ?></span><?php endif; ?>
        <?php if ((string)$org['corr'] !== ''): ?><b>К/с</b><span><?= e((string)$org['corr']) ?></span><?php endif; ?>
    </div>
    <?php if ((string)$org['account'] !== ''): ?>
        <div class="line"><b>Р/с</b><span><?= e((string)$org['account']) ?></span></div>
    <?php endif; ?>
    <div class="line">
        <?php if ((string)$org['inn'] !== ''): ?><b>ИНН</b><span><?= e((string)$org['inn']) ?></span><?php endif; ?>
        <?php if ((string)$org['kpp'] !== ''): ?><b>КПП</b><span><?= e((string)$org['kpp']) ?></span><?php endif; ?>
    </div>
    <?php if ((string)$org['name'] !== ''): ?>
        <div class="name">Получатель: <?= e((string)$org['name']) ?></div>
    <?php endif; ?>
</div>

<div class="title">
    <h1>Счёт на оплату № <?= e((string)$invoice['number']) ?></h1>
    <span class="date">от <?= e($invoice['issued_at'] ? date('d.m.Y', strtotime((string)$invoice['issued_at'])) : '—') ?> г.</span>
</div>

<div class="parties">
    <p>
        <b>Поставщик (Исполнитель):</b>
        <?= e((string)$org['name'] ?: '—') ?>,
        <?= e((string)$org['address']) ?>
        <?php if ((string)$org['inn'] !== ''): ?>, ИНН <?= e((string)$org['inn']) ?><?php endif; ?>
        <?php if ((string)$org['kpp'] !== ''): ?>, КПП <?= e((string)$org['kpp']) ?><?php endif; ?>
        <?php if ((string)$org['phone'] !== ''): ?>, тел. <?= e((string)$org['phone']) ?><?php endif; ?>
    </p>
    <p>
        <b>Покупатель (Заказчик):</b>
        <?= e((string)$invoice['payer_name']) ?>
        <?php if ((string)$invoice['payer_inn'] !== ''): ?>, ИНН <?= e((string)$invoice['payer_inn']) ?><?php endif; ?>
        <?php if ((string)$invoice['payer_kpp'] !== ''): ?>, КПП <?= e((string)$invoice['payer_kpp']) ?><?php endif; ?>
        <?php if ((string)$invoice['payer_address'] !== ''): ?>, <?= e((string)$invoice['payer_address']) ?><?php endif; ?>
    </p>
    <?php if ($b): ?>
        <p>
            <b>Основание:</b>
            бронь <?= e((string)$b['code']) ?> от <?= e(dd((string)$b['created_at'])) ?>
            <?= $period !== '' ? ', заезд ' . e($period) : '' ?>
            <?= !empty($b['room_name']) ? ', ' . e((string)$b['room_name']) : '' ?>
        </p>
    <?php endif; ?>
</div>

<table class="items">
    <thead>
    <tr>
        <th style="width:34px">№</th>
        <th>Наименование работ, услуг</th>
        <th style="width:60px">Кол-во</th>
        <th style="width:52px">Ед.</th>
        <th style="width:96px">Цена</th>
        <th style="width:104px">Сумма</th>
    </tr>
    </thead>
    <tbody>
    <?php if (!$rows): ?>
        <tr><td colspan="6" class="center">Услуги по счёту</td></tr>
    <?php endif; ?>
    <?php foreach ($rows as $i => $row): ?>
        <tr>
            <td class="center"><?= $i + 1 ?></td>
            <td><?= e((string)$row['title']) ?></td>
            <td class="center"><?= (int)$row['qty'] ?></td>
            <td class="center"><?= e((string)$row['unit']) ?></td>
            <td class="num"><?= e(money2((float)$row['price'])) ?></td>
            <td class="num"><?= e(money2((float)$row['amount'])) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<table class="totals">
    <tr>
        <td class="label">Итого:</td>
        <td class="value"><?= e(money2($total)) ?></td>
    </tr>
    <tr>
        <td class="label"><?= $taxAmount > 0 ? 'В том числе НДС:' : 'Без НДС:' ?></td>
        <td class="value"><?= $taxAmount > 0 ? e(money2($taxAmount)) : 'без налога' ?></td>
    </tr>
    <tr>
        <td class="label"><b>Всего к оплате:</b></td>
        <td class="value"><b><?= e(money2($total)) ?></b></td>
    </tr>
</table>

<p class="words">
    Всего наименований <?= max(1, count($rows)) ?>, на сумму <?= e(money2($total)) ?> руб.<br>
    <b><?= e(money_in_words($total)) ?></b>
</p>

<p class="muted" style="font-size:10.5pt;margin-top:10px">
    Оплатить до <?= e($invoice['due_date'] ? date('d.m.Y', strtotime((string)$invoice['due_date'])) : '—') ?> г.
    <?php if ((string)$invoice['comment'] !== ''): ?>
        Назначение платежа: <?= e((string)$invoice['comment']) ?>.
    <?php endif; ?>
</p>

<div class="sign">
    <div>Руководитель <span class="line"></span></div>
    <div>Бухгалтер <span class="line"></span></div>
</div>
<script src="/assets/print.js" defer></script>
</body>
</html>
