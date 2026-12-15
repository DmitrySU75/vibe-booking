<?php
declare(strict_types=1);

function hotel_info(): array
{
    $info = json_decode((string)setting_get('hotel_titles', '{}'), true);
    if (!is_array($info)) {
        $info = [];
    }
    $config = $GLOBALS['APP_CONFIG'];
    return [
        'name'    => (string)($info['name'] ?? $config['hotel_name']),
        'tagline' => (string)($info['tagline'] ?? 'Прямое бронирование без комиссии'),
        'phone'   => (string)($info['phone'] ?? ''),
        'email'   => (string)($info['email'] ?? ''),
    ];
}

function public_booking_page(): void
{
    $dateIn = valid_date(q('in'));
    $dateOut = valid_date(q('out'));
    $guests = max(1, min(12, q_int('guests', 2)));
    $searched = $dateIn !== null && $dateOut !== null && $dateOut > $dateIn;

    $types = [];
    if ($searched) {
        $types = channel_available_room_types($dateIn, $dateOut, $guests);
        foreach ($types as &$type) {
            $row = room_type_get((int)$type['room_type_id']);
            $type['description'] = (string)($row['description'] ?? '');
            $type['amenities'] = (string)($row['amenities'] ?? '');
            $type['amenity_list'] = amenities_for_type((int)$type['room_type_id']);
            $type['photo'] = '/assets/room-' . ((int)$type['room_type_id'] % 6) . '.jpg';
        }
        unset($type);
    }

    view('public_book', [
        'hotel' => hotel_info(),
        'dateIn' => $dateIn ?? date('Y-m-d'),
        'dateOut' => $dateOut ?? date('Y-m-d', strtotime('+2 days')),
        'guests' => $guests,
        'searched' => $searched,
        'types' => $types,
        'flash' => take_flashes(),
    ], 'public');
}

function public_booking_submit(): void
{
    if (throttle_hit('site-booking', 8, 900)) {
        flash('error', 'Слишком много заявок с этого адреса. Позвоните нам — примем бронь по телефону.');
        redirect('/book');
    }

    // Простейший антиспам: не больше трёх заявок за 10 минут с одной сессии.
    $now = time();
    $recent = $_SESSION['public_book_ts'] ?? [];
    $recent = array_values(array_filter(is_array($recent) ? $recent : [],
        static fn($ts): bool => is_int($ts) && $ts > $now - 600));
    if (count($recent) >= 3) {
        flash('error', 'Слишком много заявок подряд. Позвоните нам — примем бронь по телефону.');
        redirect('/book');
    }

    $dateIn = valid_date(post('date_in'));
    $dateOut = valid_date(post('date_out'));
    $typeId = post_int('room_type_id');
    $adults = max(1, min(12, post_int('adults', 1)));
    $children = max(0, min(8, post_int('children', 0)));
    $name = mb_substr(post('name'), 0, 160);
    $phone = mb_substr(post('phone'), 0, 32);
    $email = mb_substr(post('email'), 0, 120);

    if (!$dateIn || !$dateOut || $dateOut <= $dateIn || $typeId <= 0 || $name === '' || $phone === ''
        || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash('error', 'Заполните даты, категорию, имя, телефон и корректный e-mail — на него придёт подтверждение.');
        redirect('/book?in=' . urlencode((string)$dateIn) . '&out=' . urlencode((string)$dateOut));
    }
    if (nights_between($dateIn, $dateOut) > 60) {
        flash('error', 'Слишком длинный период — свяжитесь с нами напрямую.');
        redirect('/book');
    }

    $free = free_rooms_for_type($typeId, $dateIn, $dateOut);
    if (!$free) {
        flash('error', 'К сожалению, эта категория уже занята на выбранные даты.');
        redirect('/book?in=' . urlencode($dateIn) . '&out=' . urlencode($dateOut));
    }

    $parts = preg_split('/\s+/u', trim($name)) ?: [];
    $guestId = guest_save(null, [
        'last_name'  => $parts[0] ?? $name,
        'first_name' => $parts[1] ?? '',
        'phone'      => $phone,
        'email'      => $email,
        'note'       => 'Прямая бронь с сайта',
    ]);

    $channelId = null;
    $stmt = db()->prepare("SELECT id FROM channels WHERE code = 'SITE' LIMIT 1");
    $stmt->execute();
    $channelId = (int)$stmt->fetchColumn() ?: null;

    $result = booking_create([
        'room_id' => (int)$free[0]['id'],
        'date_in' => $dateIn,
        'date_out' => $dateOut,
        'adults' => $adults,
        'children' => $children,
        'promo_code' => post('promo_code'),
        'guest_id' => $guestId,
        'status' => 'PENDING',
        'source' => 'SITE',
        'channel_id' => $channelId,
        'roistat_visit' => mb_substr(post('roistat_visit'), 0, 64),
        'comment' => 'Заявка с сайта. ' . mb_substr(post('comment'), 0, 300),
        'created_by' => 'Сайт',
    ]);

    if (!$result['ok']) {
        flash('error', $result['error']);
        redirect('/book');
    }

    notify_event('booking_created', (int)$result['id']);
    one_c_push('booking_created', booking_get((int)$result['id']));

    $_SESSION['last_public_booking'] = $result['id'];
    $recent[] = $now;
    $_SESSION['public_book_ts'] = $recent;
    redirect('/book/done');
}

function public_booking_done(): void
{
    $id = (int)($_SESSION['last_public_booking'] ?? 0);
    $booking = $id > 0 ? booking_get($id) : null;
    if (!$booking) {
        redirect('/book');
    }

    $providers = array_filter(payment_providers(), static fn(array $p): bool =>
        $p['enabled'] && $p['configured'] && $p['code'] !== 'manual');

    view('public_done', [
        'hotel' => hotel_info(),
        'b' => $booking,
        'nights' => nights_between((string)$booking['date_in'], (string)$booking['date_out']),
        'providers' => $providers,
        'flash' => take_flashes(),
    ], 'public');
}

function public_pay_return(): void
{
    $intentId = q_int('intent');
    $status = 'WAITING';
    if ($intentId > 0) {
        $res = payment_sync_intent($intentId);
        $status = (string)($res['status'] ?? 'WAITING');
    }

    $booking = null;
    if ($intentId > 0) {
        $stmt = db()->prepare('SELECT booking_id FROM payment_intents WHERE id = ?');
        $stmt->execute([$intentId]);
        $bookingId = (int)$stmt->fetchColumn();
        $booking = $bookingId > 0 ? booking_get($bookingId) : null;
    }

    view('public_pay_return', [
        'hotel' => hotel_info(),
        'status' => $status,
        'b' => $booking,
    ], 'public');
}
