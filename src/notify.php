<?php
declare(strict_types=1);

/**
 * Уведомления: очередь писем, шаблоны, события, напоминания.
 * Сама отправка — в mailer.php, воркер — bin/notify.php.
 */

function notify_event_list(): array
{
    return [
        'booking_created'   => 'Новая заявка',
        'booking_confirmed' => 'Бронь подтверждена',
        'payment_received'  => 'Получена оплата',
        'booking_cancelled' => 'Бронь отменена',
        'booking_reminder'  => 'Напоминание о заезде',
    ];
}

function notify_default_templates(): array
{
    return [
        'booking_created' => [
            'guest' => ['subject' => 'Заявка {code} принята — {hotel}',
                'body' => "Здравствуйте, {guest}!\n\nВаша заявка {code} принята.\nНомер: {room} ({type})\nЗаезд: {dates}\nСумма: {sum}\nСтатус: {status}\n\nМы свяжемся с вами для подтверждения.\n\n{hotel}\n{phone_hotel}"],
            'admin' => ['subject' => 'Новая заявка {code} — {guest}',
                'body' => "Новая заявка {code}\nГость: {guest}, {guest_phone}, {guest_email}\nНомер: {room} ({type})\nДаты: {dates}\nСумма: {sum}\nИсточник: {source}\n{comment}"],
        ],
        'booking_confirmed' => [
            'guest' => ['subject' => 'Бронь {code} подтверждена — {hotel}',
                'body' => "Здравствуйте, {guest}!\n\nБронь {code} подтверждена.\nНомер: {room} ({type})\nЗаезд: {dates}\nСумма: {sum}\n\nЖдём вас!\n\n{hotel}\n{phone_hotel}"],
            'admin' => ['subject' => 'Бронь {code} подтверждена',
                'body' => "Бронь {code} подтверждена.\nГость: {guest}\nДаты: {dates}\nСумма: {sum}"],
        ],
        'payment_received' => [
            'guest' => ['subject' => 'Оплата получена — бронь {code}',
                'body' => "Здравствуйте, {guest}!\n\nМы получили оплату по брони {code}.\nСумма брони: {sum}\nОплачено: {paid}\n\nСпасибо!\n\n{hotel}"],
            'admin' => ['subject' => 'Оплата по брони {code}',
                'body' => "По брони {code} поступила оплата.\nГость: {guest}\nСумма брони: {sum}\nОплачено: {paid}"],
        ],
        'booking_cancelled' => [
            'guest' => ['subject' => 'Бронь {code} отменена',
                'body' => "Здравствуйте, {guest}!\n\nБронь {code} отменена.\nДаты: {dates}\n\nЕсли это ошибка — свяжитесь с нами: {phone_hotel}\n\n{hotel}"],
            'admin' => ['subject' => 'Отмена брони {code}',
                'body' => "Бронь {code} отменена.\nГость: {guest}, {guest_phone}\nДаты: {dates}\nСумма: {sum}"],
        ],
        'booking_reminder' => [
            'guest' => ['subject' => 'Скоро заезд — бронь {code}',
                'body' => "Здравствуйте, {guest}!\n\nНапоминаем: заезд {date_in}.\nНомер: {room} ({type})\nВыезд: {date_out}\n\n{hotel}\n{phone_hotel}"],
            'admin' => ['subject' => 'Напоминание отправлено: {code}', 'body' => 'Гостю {guest} отправлено напоминание о заезде {date_in}.'],
        ],
    ];
}

function notify_templates(?int $locationId = null): array
{
    $cfg = mail_config($locationId);
    $custom = is_array($cfg['templates'] ?? null) ? $cfg['templates'] : [];
    $out = notify_default_templates();
    foreach ($custom as $event => $byAudience) {
        if (!isset($out[$event]) || !is_array($byAudience)) {
            continue;
        }
        foreach (['guest', 'admin'] as $aud) {
            if (!empty($byAudience[$aud]['subject'])) {
                $out[$event][$aud]['subject'] = (string)$byAudience[$aud]['subject'];
            }
            if (!empty($byAudience[$aud]['body'])) {
                $out[$event][$aud]['body'] = (string)$byAudience[$aud]['body'];
            }
        }
    }
    return $out;
}

function notify_enabled(string $event, string $audience, ?int $locationId = null): bool
{
    $cfg = mail_config($locationId);
    if (empty($cfg['enabled'])) {
        return false;
    }
    $events = is_array($cfg['events'] ?? null) ? $cfg['events'] : [];
    if (!isset($events[$event])) {
        // по умолчанию: гостю — все события, администратору — заявки и отмены
        return $audience === 'guest'
            || in_array($event, ['booking_created', 'booking_cancelled'], true);
    }
    return !empty($events[$event][$audience]);
}

/** Локация брони: по направлению номера, иначе по профилю объекта. */
function booking_location_id(int $bookingId): int
{
    if ($bookingId <= 0) {
        return 0;
    }
    $stmt = db()->prepare('SELECT d.location_id, o.location_id AS object_location_id
        FROM bookings b
        LEFT JOIN rooms r ON r.id = b.room_id
        LEFT JOIN directions d ON d.id = r.direction_id
        LEFT JOIN room_types t ON t.id = b.room_type_id
        LEFT JOIN objects o ON o.id = t.object_id
        WHERE b.id = ?');
    $stmt->execute([$bookingId]);
    $row = $stmt->fetch();
    if (!$row) {
        return 0;
    }
    return (int)($row['location_id'] ?? 0) ?: (int)($row['object_location_id'] ?? 0);
}

function booking_notify_vars(array $b): array
{
    $statuses = [
        'PENDING'   => 'Заявка',
        'AWAITING'  => 'Ожидает оплаты',
        'CONFIRMED' => 'Подтверждена',
        'CHECKIN'   => 'Проживание',
        'CHECKOUT'  => 'Выехал',
        'CANCELLED' => 'Отменена',
        'NOSHOW'    => 'Неявка',
    ];
    $guestName = trim(($b['last_name'] ?? '') . ' ' . ($b['first_name'] ?? ''));
    $dates = (string)($b['date_in'] ?? '');
    if (!empty($b['date_out']) && ($b['date_out'] ?? '') !== ($b['date_in'] ?? '')) {
        $dates .= ' — ' . $b['date_out'];
    }
    if (!empty($b['time_from'])) {
        $dates .= ', ' . $b['time_from'] . '–' . ($b['time_to'] ?? '');
    }
    $info = $GLOBALS['APP_CONFIG']['info'] ?? [];
    $hotel = (string)($info['hotel_name'] ?? ($GLOBALS['APP_CONFIG']['hotel_name'] ?? 'Отель'));
    $phoneHotel = (string)($info['phone'] ?? '');
    $locId = (int)($b['location_id'] ?? 0) ?: booking_location_id((int)($b['id'] ?? 0));
    if ($locId > 0 && function_exists('setting_eff')) {
        $titles = json_decode((string)(setting_eff('hotel_titles', $locId)['value'] ?? '{}'), true);
        if (is_array($titles)) {
            if (!empty($titles['name'])) {
                $hotel = (string)$titles['name'];
            }
            if (!empty($titles['phone'])) {
                $phoneHotel = (string)$titles['phone'];
            }
        }
    }
    return [
        'code'        => (string)($b['code'] ?? ''),
        'guest'       => $guestName !== '' ? $guestName : 'гость',
        'guest_phone' => (string)($b['phone'] ?? ''),
        'guest_email' => (string)($b['email'] ?? ''),
        'room'        => (string)($b['room_name'] ?? ''),
        'type'        => (string)($b['type_name'] ?? ''),
        'date_in'     => (string)($b['date_in'] ?? ''),
        'date_out'    => (string)($b['date_out'] ?? ''),
        'time_from'   => (string)($b['time_from'] ?? ''),
        'time_to'     => (string)($b['time_to'] ?? ''),
        'dates'       => $dates,
        'nights'      => (string)(($b['kind'] ?? 'NIGHT') === 'NIGHT' ? nights_between((string)$b['date_in'], (string)$b['date_out']) : 1),
        'sum'         => money((float)($b['total'] ?? 0)),
        'paid'        => money(booking_paid((int)($b['id'] ?? 0))),
        'prepay'      => money((float)($b['prepay_required'] ?? 0)),
        'status'      => $statuses[(string)($b['status'] ?? '')] ?? (string)($b['status'] ?? ''),
        'source'      => (string)($b['source'] ?? ''),
        'comment'     => trim((string)($b['comment'] ?? '')) !== '' ? 'Комментарий: ' . $b['comment'] : '',
        'hotel'       => $hotel,
        'phone_hotel' => $phoneHotel,
    ];
}

/**
 * Поставить письма в очередь по событию брони.
 */
function notify_event(string $event, int $bookingId): void
{
    if (!isset(notify_event_list()[$event])) {
        return;
    }
    $b = booking_get($bookingId);
    if (!$b) {
        return;
    }
    $locationId = booking_location_id($bookingId) ?: null;
    $cfg = mail_config($locationId);
    $templates = notify_templates($locationId);
    $vars = booking_notify_vars($b);
    $recipients = [
        'guest' => (string)($b['email'] ?? ''),
        'admin' => (string)($cfg['admin_email'] ?? ''),
    ];

    $stmt = db()->prepare('SELECT COUNT(*) FROM notifications WHERE booking_id = ? AND event = ? AND recipient = ?');
    $ins = db()->prepare('INSERT INTO notifications (booking_id, event, recipient, subject, body, status, created_at) VALUES (?,?,?,?,?,?,NOW())');

    foreach ($recipients as $audience => $to) {
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            continue;
        }
        if (!notify_enabled($event, $audience, $locationId)) {
            continue;
        }
        // повторная оплата допустима, остальные уведомления — один раз
        if ($event !== 'payment_received') {
            $stmt->execute([$bookingId, $event, $to]);
            if ((int)$stmt->fetchColumn() > 0) {
                continue;
            }
        }
        $tpl = $templates[$event][$audience] ?? null;
        if (!$tpl) {
            continue;
        }
        $ins->execute([
            $bookingId,
            $event,
            $to,
            mb_substr(mail_render((string)$tpl['subject'], $vars), 0, 250),
            mail_render((string)$tpl['body'], $vars),
            'NEW',
        ]);
    }
}

/**
 * Отправить очередь писем. Возвращает ['sent'=>, 'failed'=>, 'total'=>].
 */
function notify_dispatch(int $limit = 50): array
{
    $cfg = mail_config();
    $stmt = db()->prepare("SELECT * FROM notifications
        WHERE status IN ('NEW','FAILED') AND attempts < 5
        ORDER BY id LIMIT " . max(1, min(200, $limit)));
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $sent = 0;
    $failed = 0;
    foreach ($rows as $row) {
        // Письмо уходит через ящик локации, к которой относится бронь.
        $cfgRow = $cfg;
        if ((int)($row['booking_id'] ?? 0) > 0) {
            $locId = booking_location_id((int)$row['booking_id']);
            if ($locId > 0) {
                $cfgRow = mail_config($locId);
            }
        }
        $res = mail_send($cfgRow, (string)$row['recipient'], (string)$row['subject'], (string)$row['body']);
        if ($res['ok']) {
            db()->prepare("UPDATE notifications SET status='SENT', attempts=attempts+1, sent_at=NOW(), last_error='' WHERE id=?")
                ->execute([(int)$row['id']]);
            $sent++;
        } else {
            db()->prepare("UPDATE notifications SET status='FAILED', attempts=attempts+1, last_error=? WHERE id=?")
                ->execute([mb_substr((string)$res['error'], 0, 480), (int)$row['id']]);
            $failed++;
        }
    }
    return ['sent' => $sent, 'failed' => $failed, 'total' => count($rows)];
}

/**
 * Напоминания о заезде: завтрашние подтверждённые брони с e-mail гостя.
 */
function notify_due_reminders(): int
{
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $stmt = db()->prepare("SELECT b.id FROM bookings b
        JOIN guests g ON g.id = b.guest_id
        WHERE b.status IN ('CONFIRMED','CHECKIN') AND b.date_in = ? AND g.email <> ''
          AND NOT EXISTS (SELECT 1 FROM notifications n WHERE n.booking_id = b.id AND n.event = 'booking_reminder')");
    $stmt->execute([$tomorrow]);
    $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        notify_event('booking_reminder', (int)$id);
    }
    return count($ids);
}
