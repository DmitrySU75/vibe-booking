<?php
declare(strict_types=1);

/**
 * Обмен с 1С: исходящие события броней через HTTP (очередь + журнал).
 * Входящее направление — публичный API /booking/* (см. docs/API.md).
 */

function one_c_config(?int $locationId = null): array
{
    $stored = null;
    if (function_exists('setting_eff')) {
        $stored = setting_eff('one_c', $locationId)['value'];
    }
    if (($stored === null || $stored === '') && $locationId === null) {
        $stored = setting_get('one_c', '');
    }
    $raw = json_decode((string)($stored ?? '{}'), true);
    $cfg = is_array($raw) ? $raw : [];
    return array_merge([
        'enabled' => false,
        'url'     => '',
        'token'   => '',
        'timeout' => 15,
    ], $cfg);
}

function one_c_payload(string $event, array $b): string
{
    $name = trim(($b['last_name'] ?? '') . ' ' . ($b['first_name'] ?? ''));
    return (string)json_encode([
        'event'      => $event,
        'code'       => (string)($b['code'] ?? ''),
        'room'       => (string)($b['room_name'] ?? ''),
        'room_type'  => (string)($b['type_name'] ?? ''),
        'kind'       => (string)($b['kind'] ?? 'NIGHT'),
        'date_in'    => (string)($b['date_in'] ?? ''),
        'date_out'   => (string)($b['date_out'] ?? ''),
        'time_from'  => (string)($b['time_from'] ?? ''),
        'time_to'    => (string)($b['time_to'] ?? ''),
        'status'     => (string)($b['status'] ?? ''),
        'total'      => (float)($b['total'] ?? 0),
        'paid'       => booking_paid((int)($b['id'] ?? 0)),
        'source'     => (string)($b['source'] ?? ''),
        'guest'      => [
            'name'  => $name,
            'phone' => (string)($b['phone'] ?? ''),
            'email' => (string)($b['email'] ?? ''),
        ],
        'comment'    => (string)($b['comment'] ?? ''),
    ], JSON_UNESCAPED_UNICODE);
}

function one_c_push(string $event, ?array $booking): void
{
    if (!$booking) {
        return;
    }
    $cfg = one_c_config();
    if (empty($cfg['enabled']) || (string)$cfg['url'] === '') {
        return;
    }
    db()->prepare("INSERT INTO one_c_outbox (event, payload, status, created_at) VALUES (?,?,'NEW',NOW())")
        ->execute([$event, one_c_payload($event, $booking)]);
}

function one_c_flush(int $limit = 50): array
{
    $cfg = one_c_config();
    $sent = 0;
    $failed = 0;
    $total = 0;
    if (empty($cfg['enabled']) || (string)$cfg['url'] === '') {
        return ['sent' => 0, 'failed' => 0, 'total' => 0];
    }
    $stmt = db()->prepare("SELECT * FROM one_c_outbox
        WHERE status IN ('NEW','FAILED') AND attempts < 8 ORDER BY id LIMIT " . max(1, min(200, $limit)));
    $stmt->execute();
    $rows = $stmt->fetchAll();
    $total = count($rows);

    $headers = ['Content-Type: application/json'];
    if ((string)$cfg['token'] !== '') {
        $headers[] = 'X-Api-Key: ' . $cfg['token'];
        $headers[] = 'Authorization: Bearer ' . $cfg['token'];
    }

    foreach ($rows as $row) {
        $res = http_request('POST', (string)$cfg['url'], $headers, (string)$row['payload'], (int)$cfg['timeout']);
        if ($res['status'] >= 200 && $res['status'] < 300) {
            db()->prepare("UPDATE one_c_outbox SET status='SENT', attempts=attempts+1, last_error='', updated_at=NOW() WHERE id=?")
                ->execute([(int)$row['id']]);
            $sent++;
        } else {
            db()->prepare("UPDATE one_c_outbox SET status='FAILED', attempts=attempts+1, last_error=?, updated_at=NOW() WHERE id=?")
                ->execute([mb_substr($res['error'] !== '' ? $res['error'] : 'HTTP ' . $res['status'], 0, 480), (int)$row['id']]);
            $failed++;
        }
    }
    return ['sent' => $sent, 'failed' => $failed, 'total' => $total];
}
