<?php
declare(strict_types=1);

function api_grid(): void
{
    $from = valid_date(q('from')) ?? date('Y-m-d');
    $days = max(3, min(45, q_int('days', 14)));
    $to = date('Y-m-d', strtotime($from . ' +' . $days . ' days'));
    $busy = busy_map($from, $to);

    $out = [];
    foreach ($busy as $roomId => $items) {
        $out[$roomId] = array_map(static fn(array $b): array => [
            'id' => (int)$b['id'],
            'in' => (string)$b['date_in'],
            'out' => (string)$b['date_out'],
            'status' => (string)$b['status'],
        ], $items);
    }
    json_out(['ok' => true, 'from' => $from, 'to' => $to, 'busy' => $out]);
}

/**
 * API канала: авторизация по ключу канала, без сессии сотрудника.
 */
function api_channel(string $code, string $sub, string $method): void
{
    header('X-Content-Type-Options: nosniff');
    $channel = channel_by_code($code);
    if (!$channel) {
        json_out(['ok' => false, 'error' => 'unknown_channel'], 404);
    }

    $key = (string)($_SERVER['HTTP_X_CHANNEL_KEY'] ?? '');
    if (!is_string($channel['api_key_hash']) || $channel['api_key_hash'] === '') {
        json_out(['ok' => false, 'error' => 'channel_key_not_configured'], 403);
    }
    if ($key === '' || !password_verify($key, (string)$channel['api_key_hash'])) {
        usleep(300000);
        json_out(['ok' => false, 'error' => 'unauthorized'], 401);
    }
    if ((int)$channel['enabled'] !== 1) {
        json_out(['ok' => false, 'error' => 'channel_disabled'], 403);
    }

    $sub = rtrim($sub, '/');

    if ($sub === '/availability' && $method === 'GET') {
        $from = valid_date(q('from'));
        $to = valid_date(q('to'));
        $guests = max(1, q_int('guests', 1));
        if (!$from || !$to || $to <= $from) {
            json_out(['ok' => false, 'error' => 'bad_dates'], 422);
        }
        if (nights_between($from, $to) > 400) {
            json_out(['ok' => false, 'error' => 'range_too_large'], 422);
        }
        json_out([
            'ok' => true,
            'channel' => $code,
            'from' => $from,
            'to' => $to,
            'room_types' => channel_available_room_types($from, $to, $guests),
        ]);
    }

    if ($sub === '/reservations' && $method === 'POST') {
        $raw = file_get_contents('php://input') ?: '';
        if (strlen($raw) > 200000) {
            json_out(['ok' => false, 'error' => 'payload_too_large'], 413);
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            json_out(['ok' => false, 'error' => 'bad_json'], 422);
        }

        $externalId = mb_substr(trim((string)($payload['external_id'] ?? '')), 0, 120);
        if ($externalId === '') {
            json_out(['ok' => false, 'error' => 'external_id_required'], 422);
        }

        $exists = db()->prepare('SELECT id, code FROM bookings WHERE channel_id = ? AND external_id = ?');
        $exists->execute([(int)$channel['id'], $externalId]);
        $found = $exists->fetch();
        if ($found) {
            json_out(['ok' => true, 'duplicate' => true, 'id' => (int)$found['id'], 'code' => $found['code']]);
        }

        $dateIn = valid_date((string)($payload['date_in'] ?? ''));
        $dateOut = valid_date((string)($payload['date_out'] ?? ''));
        if (!$dateIn || !$dateOut || $dateOut <= $dateIn) {
            json_out(['ok' => false, 'error' => 'bad_dates'], 422);
        }

        $typeId = (int)($payload['room_type_id'] ?? 0);
        if ($typeId <= 0 && !empty($payload['room_type_code'])) {
            $stmt = db()->prepare('SELECT id FROM room_types WHERE code = ? LIMIT 1');
            $stmt->execute([mb_substr((string)$payload['room_type_code'], 0, 32)]);
            $typeId = (int)$stmt->fetchColumn();
        }
        if ($typeId <= 0) {
            json_out(['ok' => false, 'error' => 'room_type_required'], 422);
        }

        $free = free_rooms_for_type($typeId, $dateIn, $dateOut);
        if (!$free) {
            json_out(['ok' => false, 'error' => 'sold_out'], 409);
        }

        $guestData = is_array($payload['guest'] ?? null) ? $payload['guest'] : [];
        $guestId = guest_save(null, [
            'last_name' => (string)($guestData['last_name'] ?? ''),
            'first_name' => (string)($guestData['first_name'] ?? ''),
            'phone' => (string)($guestData['phone'] ?? ''),
            'email' => (string)($guestData['email'] ?? ''),
            'note' => 'Канал ' . $channel['name'],
        ]);

        $result = booking_create([
            'room_id' => (int)$free[0]['id'],
            'date_in' => $dateIn,
            'date_out' => $dateOut,
            'adults' => max(1, (int)($payload['adults'] ?? 1)),
            'children' => max(0, (int)($payload['children'] ?? 0)),
            'guest_id' => $guestId,
            'status' => 'CONFIRMED',
            'source' => 'CHANNEL',
            'channel_id' => (int)$channel['id'],
            'external_id' => $externalId,
            'comment' => 'Загружено из канала ' . $channel['name'],
            'created_by' => 'Канал ' . $channel['name'],
        ]);

        if (!$result['ok']) {
            json_out(['ok' => false, 'error' => 'not_created'], 409);
        }
        json_out(['ok' => true, 'id' => $result['id'], 'code' => $result['code']], 201);
    }

    if (preg_match('#^/reservations/([A-Za-z0-9_\-]{2,40})/cancel$#', $sub, $m) && $method === 'POST') {
        $stmt = db()->prepare('SELECT id FROM bookings WHERE channel_id = ? AND (external_id = ? OR code = ?)');
        $stmt->execute([(int)$channel['id'], $m[1], $m[1]]);
        $id = (int)$stmt->fetchColumn();
        if ($id <= 0) {
            json_out(['ok' => false, 'error' => 'not_found'], 404);
        }
        booking_cancel($id, 'Отмена из канала ' . $channel['name'], 'Канал ' . $channel['name']);
        json_out(['ok' => true]);
    }

    json_out(['ok' => false, 'error' => 'unknown_route'], 404);
}

/**
 * Вебхук ЮKassa. Телу не доверяем: всегда перепроверяем платёж в API.
 */
function api_yookassa_webhook(): void
{
    $raw = file_get_contents('php://input') ?: '';
    if (strlen($raw) > 65536) {
        json_out(['ok' => false], 413);
    }
    $payload = json_decode($raw, true);
    $paymentId = is_array($payload) ? (string)($payload['object']['id'] ?? '') : '';
    if ($paymentId === '' || !preg_match('/^[A-Za-z0-9_\-]{4,64}$/', $paymentId)) {
        json_out(['ok' => false], 400);
    }

    $stmt = db()->prepare('SELECT id FROM payment_intents WHERE external_id = ? LIMIT 1');
    $stmt->execute([$paymentId]);
    $intentId = (int)$stmt->fetchColumn();
    if ($intentId <= 0) {
        json_out(['ok' => false, 'error' => 'unknown_payment'], 404);
    }

    payment_sync_intent($intentId);
    json_out(['ok' => true]);
}
