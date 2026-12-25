<?php
declare(strict_types=1);

/**
 * Операции кассы LitePMS: что уже привязано к броням, а что нет.
 * Только чтение: данные берутся из LitePMS и сопоставляются с import_map.
 */

/**
 * Название операции для колонки «Операция»: «Оплата проживания», «Оплата за услуги».
 */
function cashbox_operation_label(string $incomeTitle): string
{
    $title = trim($incomeTitle);
    if ($title === '') {
        return 'Оплата';
    }
    if (mb_stripos($title, 'оплат') === 0) {
        return $title;
    }
    return 'Оплата за ' . mb_strtolower($title);
}

/**
 * Список операций за период с признаком привязки к брони.
 * @return array{items:array<int,array<string,mixed>>, linked:float, unlinked:float,
 *               linked_count:int, unlinked_count:int}
 */
function cashbox_ops(string $from, string $to): array
{
    $ops = litepms_cashbox($from, $to);

    $find = db()->prepare("SELECT local_id FROM import_map
        WHERE source = 'litepms' AND entity = 'booking' AND external_id = ?");
    // Операция кассы уже загружена как платёж — это самый точный признак связи с бронью.
    $findPay = db()->prepare("SELECT id, booking_id, paid_at, amount FROM payments
        WHERE provider = 'LITEPMS' AND external_id = ? LIMIT 1");

    $items = [];
    $linked = 0.0;
    $unlinked = 0.0;
    $linkedCount = 0;
    $unlinkedCount = 0;

    foreach ($ops as $op) {
        $amount = round((float)($op['price'] ?? 0), 2);
        if ((int)($op['expense']['id'] ?? 0) > 0 || $amount <= 0) {
            continue;
        }
        $externalBooking = (string)($op['booking_id'] ?? '');
        $localId = 0;
        if ($externalBooking !== '' && $externalBooking !== '0') {
            $find->execute([$externalBooking]);
            $localId = (int)$find->fetchColumn();
        }
        $findPay->execute(['LITEPMS-CASH-' . (string)($op['id'] ?? '')]);
        $payment = $findPay->fetch() ?: null;
        if ($payment && (int)($payment['booking_id'] ?? 0) > 0) {
            $localId = (int)$payment['booking_id'];
        }
        $incomeTitle = trim((string)($op['income']['title'] ?? ''));
        $operation = cashbox_operation_label($incomeTitle);
        $isLinked = $localId > 0;
        if ($isLinked) {
            $linked += $amount;
            $linkedCount++;
        } else {
            $unlinked += $amount;
            $unlinkedCount++;
        }
        $items[] = [
            'id'          => (string)($op['id'] ?? ''),
            'date'        => (string)($op['date'] ?? ''),
            'amount'      => $amount,
            'pay_type'    => (string)($op['pay_type']['title'] ?? ''),
            'income'      => $incomeTitle,
            'operation'   => $operation,
            'comment'     => (string)($op['comment'] ?? ''),
            'room'        => (string)($op['room_name'] ?? ''),
            'client'      => (string)($op['client']['name'] ?? ''),
            'external'    => $externalBooking,
            'booking_id'  => $localId,
            'booking_code' => '',
            'loaded'       => $payment !== null,
            'payment_at'   => (string)($payment['paid_at'] ?? ''),
            'payment_id'   => (int)($payment['id'] ?? 0),
        ];
    }

    // Коды локальных броней одним запросом
    $ids = array_values(array_unique(array_filter(array_column($items, 'booking_id'))));
    $codes = [];
    if ($ids) {
        $in = implode(',', array_map('intval', $ids));
        foreach (db()->query("SELECT id, code FROM bookings WHERE id IN ($in)")->fetchAll() as $row) {
            $codes[(int)$row['id']] = (string)$row['code'];
        }
    }
    foreach ($items as &$item) {
        $item['booking_code'] = $codes[$item['booking_id']] ?? '';
    }
    unset($item);

    usort($items, static fn(array $a, array $b): int => strcmp($b['date'], $a['date']));

    return [
        'items'          => $items,
        'linked'         => $linked,
        'unlinked'       => $unlinked,
        'linked_count'   => $linkedCount,
        'unlinked_count' => $unlinkedCount,
    ];
}

/**
 * Период из адреса: по умолчанию последние 30 дней.
 * @return array{0:string, 1:string}
 */
function cashbox_period(): array
{
    $from = valid_date(q('from')) ?? date('Y-m-d', strtotime('-30 days'));
    $to = valid_date(q('to')) ?? date('Y-m-d');
    if ($to < $from) {
        [$from, $to] = [$to, $from];
    }
    return [$from, $to];
}

function page_cashbox(): void
{
    require_perm('payment.view');
    [$from, $to] = cashbox_period();
    $onlyUnlinked = q('unlinked') === '1';
    $search = trim((string)q('q'));

    $data = cashbox_ops($from, $to);
    $items = $data['items'];
    if ($onlyUnlinked) {
        $items = array_values(array_filter($items, static fn(array $item): bool => $item['booking_id'] <= 0));
    }
    if ($search !== '') {
        $needle = mb_strtolower($search);
        $items = array_values(array_filter($items, static function (array $item) use ($needle): bool {
            $hay = mb_strtolower($item['comment'] . ' ' . $item['client'] . ' ' . $item['room']
                . ' ' . $item['income'] . ' ' . $item['external'] . ' ' . $item['booking_code']);
            return mb_strpos($hay, $needle) !== false;
        }));
    }

    $params = pagination_params();
    $pager = pagination_state(count($items), $params['page'], $params['per']);
    $pageItems = array_slice($items, $pager['offset'], $pager['per']);

    view('cashbox', [
        'items'         => $pageItems,
        'pager'         => $pager,
        'from'          => $from,
        'to'            => $to,
        'onlyUnlinked'  => $onlyUnlinked,
        'search'        => $search,
        'linked'        => $data['linked'],
        'unlinked'      => $data['unlinked'],
        'linkedCount'   => $data['linked_count'],
        'unlinkedCount' => $data['unlinked_count'],
    ]);
}

function export_cashbox(): void
{
    require_perm('payment.view');
    [$from, $to] = cashbox_period();
    $onlyUnlinked = q('unlinked') === '1';
    $data = cashbox_ops($from, $to);

    $rows = [];
    foreach ($data['items'] as $item) {
        if ($onlyUnlinked && $item['booking_id'] <= 0) {
            // оставляем только непривязанные
        } elseif ($onlyUnlinked) {
            continue;
        }
        $rows[] = [
            $item['date'],
            $item['operation'],
            $item['amount'],
            $item['pay_type'],
            $item['booking_code'] !== '' ? $item['booking_code'] : 'не привязано',
            !empty($item['loaded']) ? 'в базе' : 'не загружено',
            $item['external'],
            $item['room'],
            $item['client'],
            $item['comment'],
        ];
    }
    xlsx_download(
        'Касса-LitePMS-' . $from . '-' . $to . '.xlsx',
        ['Дата', 'Операция', 'Сумма', 'Способ оплаты', 'Бронь', 'Загружено', 'Бронь LitePMS', 'Номер', 'Гость', 'Комментарий'],
        $rows,
        'Касса'
    );
}
