<?php
declare(strict_types=1);

/**
 * Дополнительные услуги: справочник, привязка к категориям номеров и
 * выбранные услуги в брони. Цена фиксируется в брони на дату заезда.
 */

function service_price_types(): array
{
    return [
        'ONCE'              => 'Единоразовая',
        'PER_NIGHT'         => 'В сутки',
        'PER_NIGHT_PERSON'  => 'В сутки за человека',
        'PER_PERSON'        => 'За человека',
        'DISCOUNT_PCT'      => 'Скидка, %',
        'PER_INTERVAL'      => 'За интервал (почасовые)',
        'PER_INTERVAL_PERSON' => 'За интервал за человека',
    ];
}

function service_price_hint(string $type): bool
{
    return in_array($type, ['PER_NIGHT', 'PER_NIGHT_PERSON', 'PER_INTERVAL', 'PER_INTERVAL_PERSON'], true);
}

function services_all(bool $onlyActive = false): array
{
    $sql = 'SELECT * FROM services' . ($onlyActive ? ' WHERE active = 1' : '') . ' ORDER BY sort, id';
    return db()->query($sql)->fetchAll();
}

function service_get(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM services WHERE id = ?');
    $st->execute([$id]);
    $row = $st->fetch();
    return $row ?: null;
}

function service_save(int $id, array $d): int
{
    $types = service_price_types();
    $requested = (string)($d['price_type'] ?? '');
    $priceType = isset($types[$requested]) ? $requested : 'ONCE';
    $params = [
        mb_substr((string)($d['name'] ?? ''), 0, 120),
        mb_substr((string)($d['description'] ?? ''), 0, 4000),
        max(0, (float)($d['price'] ?? 0)),
        $priceType,
        max(0, (int)($d['min_qty'] ?? 0)),
        max(1, (int)($d['max_qty'] ?? 10)),
        !empty($d['required']) ? 1 : 0,
        !empty($d['full_only']) ? 1 : 0,
        max(0, min(7, (int)($d['unavailable_weekday'] ?? 0))),
        ($d['available_from'] ?? '') !== '' ? (string)$d['available_from'] : null,
        ($d['available_to'] ?? '') !== '' ? (string)$d['available_to'] : null,
        (string)($d['excludes'] ?? ''),
        (int)($d['sort'] ?? 100),
        !empty($d['active']) ? 1 : 0,
    ];
    if ($id > 0) {
        $params[] = $id;
        db()->prepare('UPDATE services SET name=?, description=?, price=?, price_type=?, min_qty=?,
            max_qty=?, required=?, full_only=?, unavailable_weekday=?, available_from=?, available_to=?,
            excludes=?, sort=?, active=? WHERE id=?')->execute($params);
        return $id;
    }
    db()->prepare('INSERT INTO services (name, description, price, price_type, min_qty, max_qty,
        required, full_only, unavailable_weekday, available_from, available_to, excludes, sort, active)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute($params);
    return (int)db()->lastInsertId();
}

function service_delete(int $id): void
{
    // Сначала снимаем все ссылки: привязки к категориям и снимки в бронях.
    db()->prepare('DELETE FROM room_type_services WHERE service_id = ?')->execute([$id]);
    db()->prepare('UPDATE booking_services SET service_id = NULL WHERE service_id = ?')->execute([$id]);
    db()->prepare('DELETE FROM services WHERE id = ?')->execute([$id]);
}

function type_services_ids(int $typeId): array
{
    $st = db()->prepare('SELECT service_id FROM room_type_services WHERE room_type_id = ?');
    $st->execute([$typeId]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

function type_services_set(int $typeId, array $ids): void
{
    db()->prepare('DELETE FROM room_type_services WHERE room_type_id = ?')->execute([$typeId]);
    $ins = db()->prepare('INSERT INTO room_type_services (room_type_id, service_id) VALUES (?,?)');
    foreach (array_unique(array_map('intval', $ids)) as $sid) {
        if ($sid > 0) {
            $ins->execute([$typeId, $sid]);
        }
    }
}

function services_for_type(int $typeId, bool $onlyActive = true): array
{
    $st = db()->prepare('SELECT s.* FROM services s
        JOIN room_type_services rts ON rts.service_id = s.id
        WHERE rts.room_type_id = ?' . ($onlyActive ? ' AND s.active = 1' : '') . '
        ORDER BY s.sort, s.id');
    $st->execute([$typeId]);
    return $st->fetchAll();
}

function booking_services_all(int $bookingId): array
{
    $st = db()->prepare('SELECT * FROM booking_services WHERE booking_id = ? ORDER BY id');
    $st->execute([$bookingId]);
    return $st->fetchAll();
}

function booking_services_total(int $bookingId): float
{
    $st = db()->prepare('SELECT COALESCE(SUM(amount),0) FROM booking_services WHERE booking_id = ?');
    $st->execute([$bookingId]);
    return (float)$st->fetchColumn();
}

/**
 * Стоимость услуги для брони: цена фиксируется на дату заезда.
 */
function service_amount(array $s, array $b, int $qty): float
{
    $qty = max(1, $qty);
    $price = (float)$s['price'];
    $type = (string)$s['price_type'];
    $guests = max(1, (int)($b['guests'] ?? 1));
    $nights = 1;
    if (!empty($b['date_in']) && !empty($b['date_out'])) {
        $nights = max(1, (int)((strtotime((string)$b['date_out']) - strtotime((string)$b['date_in'])) / 86400));
    }
    $intervals = 1;
    if (!empty($b['time_from']) && !empty($b['time_to'])) {
        $intervals = max(1, (int)ceil((strtotime((string)$b['time_to']) - strtotime((string)$b['time_from'])) / 3600));
    }
    $amount = match ($type) {
        'PER_NIGHT'           => $price * $nights * $qty,
        'PER_NIGHT_PERSON'    => $price * $nights * $guests * $qty,
        'PER_PERSON'          => $price * $guests * $qty,
        'PER_INTERVAL'        => $price * $intervals * $qty,
        'PER_INTERVAL_PERSON' => $price * $intervals * $guests * $qty,
        'DISCOUNT_PCT'        => 0.0,
        default               => $price * $qty,
    };
    if ($type === 'DISCOUNT_PCT') {
        $st = db()->prepare('SELECT COALESCE(SUM(amount),0) FROM bookings WHERE id = ?');
        $st->execute([(int)($b['id'] ?? 0)]);
        $amount = -round((float)$st->fetchColumn() * $price / 100, 2) * $qty;
    }
    return round($amount, 2);
}

/**
 * Заменить набор услуг брони. $rows: service_id => qty.
 */
function booking_services_replace(int $bookingId, array $rows): void
{
    $st = db()->prepare('SELECT * FROM bookings WHERE id = ?');
    $st->execute([$bookingId]);
    $booking = $st->fetch();
    if (!$booking) {
        return;
    }
    db()->prepare('DELETE FROM booking_services WHERE booking_id = ?')->execute([$bookingId]);
    $ins = db()->prepare('INSERT INTO booking_services
        (booking_id, service_id, name, price_type, qty, price, amount) VALUES (?,?,?,?,?,?,?)');
    foreach ($rows as $sid => $qty) {
        $sid = (int)$sid;
        $qty = (int)$qty;
        $service = service_get($sid);
        if (!$service || $qty <= 0) {
            continue;
        }
        $amount = service_amount($service, $booking, $qty);
        $ins->execute([$bookingId, $sid, (string)$service['name'], (string)$service['price_type'],
            $qty, (float)$service['price'], $amount]);
    }

    // Итог брони = проживание + все услуги. Скидка к услугам не применяется,
    // поэтому стоимость проживания берём из lodging_total (со скидкой и доп. местом).
    $lodging = (float)($booking['lodging_total'] ?? 0);
    if ($lodging <= 0 && (float)($booking['total'] ?? 0) > 0) {
        // Старые брони без lodging_total: считаем, что в total только проживание.
        $lodging = (float)$booking['total'];
    }
    $sum = booking_services_total($bookingId);
    db()->prepare('UPDATE bookings SET lodging_total = ?, total = ?, updated_at = NOW() WHERE id = ?')
        ->execute([round($lodging, 2), round($lodging + $sum, 2), $bookingId]);
}
