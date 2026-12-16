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
    // Сайт = локация: домен определяет, чьи объекты показываем (?loc= — для разработки).
    $locationId = public_location_id();
    $typeId = q_int('type');
    if ($typeId > 0 && $locationId > 0 && !type_in_location($typeId, $locationId)) {
        $typeId = 0;
    }

    $types = [];
    if ($searched) {
        $types = channel_available_room_types($dateIn, $dateOut, $guests, $locationId);
        if ($typeId > 0) {
            $types = array_values(array_filter($types, static fn(array $t): bool => (int)$t['room_type_id'] === $typeId));
        }
        foreach ($types as &$type) {
            $row = room_type_get((int)$type['room_type_id']);
            $type['description'] = (string)($row['description'] ?? '');
            $type['amenities'] = (string)($row['amenities'] ?? '');
            $type['amenity_list'] = amenities_for_type((int)$type['room_type_id']);
            $type['photo'] = '/assets/room-' . ((int)$type['room_type_id'] % 6) . '.jpg';
            $nights = nights_between($dateIn, $dateOut);
            $type['extra_price'] = (float)($row['extra_price'] ?? 0);
            $type['extra_quote'] = stay_extra($row ?: [], $guests, $nights);
            $type['price_quote'] = [
                'accommodation' => (float)$type['price_total'],
                'total'         => round((float)$type['price_total'] + (float)$type['extra_quote']['amount'], 2),
            ];
        }
        unset($type);
    }

    view('public_book', [
        'hotel' => hotel_info(),
        'dateIn' => $dateIn ?? date('Y-m-d'),
        'dateOut' => $dateOut ?? date('Y-m-d', strtotime('+2 days')),
        'guests' => $guests,
        'locationId' => $locationId,
        'typeId' => $typeId,
        'searched' => $searched,
        'types' => $types,
        'paymentOptions' => payment_module_config()['enabled'] ? payment_options_all(true) : [],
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
    // ФИО каждого гостя: ребёнок — такое же полноценное место, отдельной категории нет.
    $guestNames = array_values(array_filter(array_map(
        static fn($v): string => mb_substr(trim((string)$v), 0, 160),
        (array)($_POST['guest_name'] ?? [])
    ), static fn(string $v): bool => $v !== ''));

    if (!$dateIn || !$dateOut || $dateOut <= $dateIn || $typeId <= 0 || $name === '' || $phone === ''
        || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        flash('error', 'Заполните даты, категорию, имя, телефон и корректный e-mail — на него придёт подтверждение.');
        redirect('/book?in=' . urlencode((string)$dateIn) . '&out=' . urlencode((string)$dateOut));
    }
    if (nights_between($dateIn, $dateOut) > 60) {
        flash('error', 'Слишком длинный период — свяжитесь с нами напрямую.');
        redirect('/book');
    }
    if (count($guestNames) < $adults) {
        flash('error', 'Укажите ФИО каждого гостя — для ' . $adults . ' гостей нужно ' . $adults . ' имён.');
        redirect('/book?in=' . urlencode((string)$dateIn) . '&out=' . urlencode((string)$dateOut) . '&guests=' . $adults);
    }

    $typeRow = room_type_get($typeId);
    $places = room_type_places($typeRow ?? []);
    if ($adults + $children > $places['guests']) {
        flash('error', 'В этой категории максимум ' . $places['guests'] . ' гостей (основных ' . $places['main'] . ', дополнительных ' . $places['extra'] . ').');
        redirect('/book?in=' . urlencode((string)$dateIn) . '&out=' . urlencode((string)$dateOut));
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
        'guest_names' => array_slice($guestNames, 0, max(1, $adults)),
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

    // Платёжный модуль: вариант оплаты, выбранный гостем, и сумма к оплате сразу.
    $pm = payment_module_config();
    $optionId = post_int('payment_option_id');
    $option = $optionId > 0 ? payment_option_get($optionId) : null;
    if ($option !== null && (int)$option['active'] !== 1) {
        $option = null;
    }
    if ($pm['enabled']) {
        $bookingTotal = (float)($result['booking']['total'] ?? 0);
        $stayNights = max(1, nights_between((string)$dateIn, (string)$dateOut));
        $nightPrice = round($bookingTotal / $stayNights, 2);
        $dueAmount = $option !== null
            ? payment_option_amount($option, $bookingTotal, $nightPrice)
            : payment_module_amount($bookingTotal, $nightPrice);
        db()->prepare('UPDATE bookings SET payment_option_id = ?, prepay_required = ? WHERE id = ?')
            ->execute([$option['id'] ?? null, round($dueAmount, 2), (int)$result['id']]);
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

    $paymentModule = payment_module_config();
    $paymentOption = !empty($booking['payment_option_id'])
        ? payment_option_get((int)$booking['payment_option_id'])
        : null;

    view('public_done', [
        'hotel' => hotel_info(),
        'b' => $booking,
        'nights' => nights_between((string)$booking['date_in'], (string)$booking['date_out']),
        'providers' => $providers,
        'paymentModule' => $paymentModule,
        'paymentOption' => $paymentOption,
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
