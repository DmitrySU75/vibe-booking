<?php
declare(strict_types=1);

/**
 * Внешний API бронирования для партнёрских систем и сайтов:
 *   POST /booking/order                    — создание заказа
 *   POST /booking/action/changeOrderStatus — смена статуса
 *   GET|POST /booking/get_free_tables      — свободные номера и занятые интервалы
 *
 * Авторизация — параметр api_key (хеш в настройках), secret_key — доверенная сумма.
 */

function booking_api_key_ok(string $given, string $settingKey): bool
{
    $hash = (string)setting_get($settingKey, '');
    if ($hash === '' || $given === '') {
        return false;
    }
    return password_verify($given, $hash);
}

function booking_api_key_from(array $input): string
{
    foreach (['api_key', '_api_key', 'key'] as $name) {
        if (is_string($input[$name] ?? null) && $input[$name] !== '') {
            return (string)$input[$name];
        }
    }
    return '';
}

function booking_api_date(?string $value): ?string
{
    $value = trim((string)$value);
    if ($value === '') {
        return null;
    }
    if (preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $value)) {
        $d = DateTimeImmutable::createFromFormat('!d.m.Y', $value);
        return $d ? $d->format('Y-m-d') : null;
    }
    return valid_date(substr($value, 0, 10));
}

function booking_api_datetime(?string $value): array
{
    $value = trim((string)$value);
    $date = null;
    $time = null;
    if (preg_match('/^(\d{2}\.\d{2}\.\d{4})\s+(\d{2}:\d{2})/', $value, $m)) {
        $date = booking_api_date($m[1]);
        $time = valid_time($m[2]);
    } elseif (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/', $value, $m)) {
        $date = valid_date($m[1]);
        $time = valid_time($m[2]);
    } else {
        $date = booking_api_date($value);
    }
    return [$date, $time];
}

function api_booking(string $action, string $method): void
{
    header('X-Content-Type-Options: nosniff');
    $input = $method === 'POST' ? $_POST : $_GET;

    if (!booking_api_key_ok(booking_api_key_from($input), 'api_key_hash')) {
        usleep(300000);
        json_out(['status' => 'error', 'error' => 'unauthorized'], 401);
    }

    if ($action === 'get_free_tables') {
        [$from, ] = booking_api_datetime($input['time_from'] ?? null);
        [$to, ] = booking_api_datetime($input['time_to'] ?? null);
        if (!$from) {
            $from = date('Y-m-d');
        }
        if (!$to || $to <= $from) {
            $to = date('Y-m-d', strtotime($from . ' +1 day'));
        }

        $grid = timegrid_for($from);
        $result = [];
        foreach (rooms_all(true) as $room) {
            $roomId = (int)$room['id'];
            $free = room_is_free($roomId, $from, $to) ? 1 : 0;
            $item = ['count' => (string)$free];
            if ((int)$room['hourly_enabled'] === 1 || !empty($grid[$roomId])) {
                $item['timegrid'] = ['brl' => $grid[$roomId] ?? []];
            }
            $result[(string)$roomId] = $item;
        }
        json_out($result);
    }

    if ($action === 'order' && $method === 'POST') {
        $tables = $input['parent_tables_count'] ?? [];
        $roomId = 0;
        if (is_array($tables)) {
            foreach ($tables as $key => $count) {
                $roomId = (int)$key;
                if ($roomId > 0) {
                    break;
                }
            }
        }
        if ($roomId <= 0) {
            json_out(['status' => 'error', 'error' => 'room_required'], 422);
        }

        [$dateFrom, $timeFrom] = booking_api_datetime($input['time_from'] ?? null);
        [$dateTo, $timeTo] = booking_api_datetime($input['time_to'] ?? null);
        if (!$dateFrom || !$dateTo) {
            json_out(['status' => 'error', 'error' => 'bad_dates'], 422);
        }
        $isHourly = $timeFrom !== null && $timeTo !== null;

        $name = mb_substr(trim((string)($input['cl_name'] ?? '')), 0, 160);
        $phone = mb_substr(trim((string)($input['phone'] ?? '')), 0, 32);
        $comment = mb_substr(trim((string)($input['comment'] ?? '')), 0, 500);
        if ($name === '') {
            json_out(['status' => 'error', 'error' => 'cl_name_required'], 422);
        }

        $parts = preg_split('/\s+/u', $name) ?: [];
        $guestId = guest_save(null, [
            'last_name'  => $parts[0] ?? $name,
            'first_name' => $parts[1] ?? '',
            'phone'      => $phone,
            'note'       => 'Внешний API',
        ]);

        $total = null;
        if (isset($input['sum']) && (float)$input['sum'] > 0) {
            $secret = (string)($input['secret_key'] ?? '');
            if (booking_api_key_ok($secret, 'api_secret_hash')) {
                $total = (float)$input['sum'];
            }
        }

        $channelId = null;
        $stmt = db()->prepare("SELECT id FROM channels WHERE code = 'API' LIMIT 1");
        $stmt->execute();
        $channelId = (int)$stmt->fetchColumn() ?: null;

        $result = booking_create([
            'room_id'   => $roomId,
            'date_in'   => $dateFrom,
            'date_out'  => $dateTo,
            'kind'      => $isHourly ? 'HOUR' : 'NIGHT',
            'time_from' => $timeFrom ?? '',
            'time_to'   => $timeTo ?? '',
            'adults'    => max(1, (int)($input['adults'] ?? 1)),
            'guest_id'  => $guestId,
            'status'    => 'CONFIRMED',
            'total'     => $total ?? 0,
            'source'    => 'CHANNEL',
            'channel_id' => $channelId,
            'comment'   => $comment !== '' ? $comment : 'Заказ через API',
            'created_by' => 'API',
        ]);

        if (!$result['ok']) {
            json_out(['status' => 'error', 'error' => $result['error']], 409);
        }

        $booking = booking_get((int)$result['id']);
        $response = ['status' => 'ok', 'order_num' => (int)$result['id'], 'code' => $result['code']];

        $prepay = (float)($booking['prepay_required'] ?? 0);
        if ($prepay > 0) {
            $response['pay_conf'] = [
                'sum' => $prepay,
                'label' => (string)$booking['code'],
                'targets' => 'Оплата брони ' . $booking['code'],
            ];
        }
        json_out($response);
    }

    if ($action === 'action/changeOrderStatus' && $method === 'POST') {
        $id = (int)($input['num'] ?? $input['order_num'] ?? 0);
        $status = strtolower(trim((string)($input['status'] ?? '')));
        $map = ['b' => 'CONFIRMED', 'r' => 'PENDING', 'c' => 'CANCELLED', 'p' => 'CONFIRMED', 'released' => 'CHECKOUT'];
        if ($id <= 0 || !isset($map[$status])) {
            json_out(['status' => 'error', 'error' => 'bad_request'], 422);
        }
        $booking = booking_get($id);
        if (!$booking) {
            json_out(['status' => 'error', 'error' => 'not_found'], 404);
        }

        if ($status === 'c') {
            booking_cancel($id, 'Отмена через API', 'API');
        } else {
            db()->prepare('UPDATE bookings SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                ->execute([$map[$status], $id]);
            booking_log($id, 'API', 'status', ['status' => $map[$status]]);
            if ($status === 'p') {
                $due = (float)($booking['prepay_required'] ?? 0);
                $paid = booking_paid($id);
                if ($due > $paid) {
                    payment_add($id, $due - $paid, 'ONLINE', 'Оплата через API', 'API', 'api', '', 'PAID');
                }
            }
        }
        json_out(['status' => 'ok']);
    }

    json_out(['status' => 'error', 'error' => 'unknown_action'], 404);
}
