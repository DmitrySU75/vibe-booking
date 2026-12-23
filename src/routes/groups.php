<?php
declare(strict_types=1);

/**
 * Групповые заявки: список, создание, карточка, изменение состава, отмена.
 */

function page_groups(): void
{
    $status = q('status');
    $groups = groups_search(['status' => $status], 100);
    view('groups', [
        'title'  => 'Групповые заявки',
        'active' => 'bookings',
        'groups' => $groups,
        'status' => $status,
    ]);
}

function page_group_new(): void
{
    $kind = q('kind') === 'hour' ? 'HOUR' : 'NIGHT';
    $dateIn = valid_date(q('in')) ?? date('Y-m-d');
    $dateOut = valid_date(q('out')) ?? date('Y-m-d', strtotime($dateIn . ' +2 days'));
    if ($dateOut <= $dateIn) {
        $dateOut = date('Y-m-d', strtotime($dateIn . ' +1 day'));
    }
    $locationId = q_int('location');
    $directionId = q_int('direction');
    $timeFrom = valid_time(q('time_from')) ?? '12:00';
    $timeTo = valid_time(q('time_to')) ?? '14:00';

    $rooms = rooms_all(true, $locationId ?: null, $directionId ?: null);
    foreach ($rooms as &$room) {
        $room['price'] = $kind === 'HOUR'
            ? hourly_price($room, $timeFrom, $timeTo)
            : stay_total((int)$room['room_type_id'], $dateIn, $dateOut);
        $room['free'] = $kind === 'HOUR'
            ? !hourly_conflicts((int)$room['id'], $dateIn, $timeFrom, $timeTo)
            : room_is_free((int)$room['id'], $dateIn, $dateOut);
    }
    unset($room);

    view('group_new', [
        'title'       => 'Новая групповая заявка',
        'active'      => 'bookings',
        'kind'        => $kind,
        'timeFrom'    => $timeFrom,
        'timeTo'      => $timeTo,
        'dateIn'      => $dateIn,
        'dateOut'     => $dateOut,
        'rooms'       => $rooms,
        'locations'   => locations_all(),
        'directions'  => directions_all($locationId ?: null),
        'locationId'  => $locationId,
        'directionId' => $directionId,
    ]);
}

function action_group_create(): void
{
    $kind = post('kind') === 'HOUR' ? 'HOUR' : 'NIGHT';
    $dateIn = valid_date(post('date_in'));
    $dateOut = valid_date(post('date_out'));
    $timeFrom = valid_time(post('time_from')) ?? '';
    $timeTo = valid_time(post('time_to')) ?? '';
    $roomIds = array_values(array_filter(array_map('intval', (array)($_POST['room_ids'] ?? []))));

    if (!$dateIn || !$roomIds) {
        flash('error', 'Выберите даты и хотя бы один актив.');
        redirect('/groups/new');
    }
    foreach ($roomIds as $roomId) {
        if (!room_in_scope($roomId)) {
            flash('error', 'Актив из другой локации — заявка отклонена.');
            redirect('/groups/new');
        }
    }
    if ($kind === 'NIGHT' && (!$dateOut || $dateOut <= $dateIn)) {
        flash('error', 'Дата выезда должна быть позже заезда.');
        redirect('/groups/new?in=' . urlencode($dateIn));
    }

    $guestId = null;
    $lastName = trim(post('last_name'));
    $phone = trim(post('phone'));
    if ($lastName !== '' || $phone !== '') {
        $guestId = group_find_or_create_guest([
            'last_name'  => $lastName !== '' ? $lastName : 'Гость',
            'first_name' => trim(post('first_name')),
            'phone'      => $phone,
            'email'      => trim(post('email')),
        ]);
    }

    $items = [];
    foreach ($roomIds as $roomId) {
        $items[] = [
            'room_id'   => $roomId,
            'kind'      => $kind,
            'date_in'   => $dateIn,
            'date_out'  => $dateOut,
            'time_from' => $timeFrom,
            'time_to'   => $timeTo,
        ];
    }

    $res = group_create([
        'items'        => $items,
        'guest_id'     => $guestId,
        'adults'       => max(1, post_int('adults', 1)),
        'children'     => max(0, post_int('children')),
        'discount_pct' => max(0, min(90, post_float('discount_pct'))),
        'status'       => post('status') === 'PENDING' ? 'PENDING' : 'CONFIRMED',
        'source'       => 'MANUAL',
        'comment'      => post('comment'),
        'created_by'   => user_label(),
    ]);
    if (!$res['ok']) {
        flash('error', (string)$res['error']);
        redirect('/groups/new?in=' . urlencode($dateIn) . '&out=' . urlencode((string)$dateOut));
    }
    flash('ok', 'Групповая заявка ' . $res['code'] . ' создана на ' . count($roomIds) . ' поз.');
    redirect('/groups/' . (int)$res['id']);
}

function group_find_or_create_guest(array $data): int
{
    $phone = trim((string)($data['phone'] ?? ''));
    if ($phone !== '') {
        // Точное совпадение по телефону: поиск идёт параметром, без склейки SQL.
        $stmt = db()->prepare("SELECT id FROM guests WHERE phone <> '' AND phone = ? LIMIT 1");
        $stmt->execute([$phone]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int)$id;
        }
    }
    return guest_save(null, $data);
}

function page_group(int $groupId): void
{
    $group = group_get($groupId);
    if (!$group) {
        http_response_code(404);
        view('notfound', [], 'plain');
        return;
    }
    if (!group_in_scope($groupId)) {
        deny_scope('Заявка относится к другой локации.');
    }
    // Гость группы мог не сохраниться (старые заявки, импорт): показываем
    // контакт из позиций, чтобы главный клиент не терялся в карточке.
    $guest = !empty($group['guest_id']) ? guest_get((int)$group['guest_id']) : null;
    if (!$guest) {
        $stmt = db()->prepare('SELECT guest_id FROM bookings
            WHERE group_id = ? AND guest_id IS NOT NULL AND guest_id > 0 ORDER BY id LIMIT 1');
        $stmt->execute([$groupId]);
        $fallbackGuestId = (int)$stmt->fetchColumn();
        if ($fallbackGuestId > 0) {
            $guest = guest_get($fallbackGuestId);
        }
    }
    view('group', [
        'title'  => 'Заявка ' . $group['code'],
        'active' => 'bookings',
        'group'  => $group,
        'items'  => group_items($groupId),
        'rooms'  => rooms_in_scope(rooms_all(true)),
        'guest'  => $guest,
    ]);
}

function action_group_update(int $groupId): void
{
    group_guard_action($groupId);
    $guestId = null;
    $lastName = trim(post('last_name'));
    $phone = trim(post('phone'));
    if ($lastName !== '' || $phone !== '') {
        $guestId = group_find_or_create_guest([
            'last_name'  => $lastName !== '' ? $lastName : 'Гость',
            'first_name' => trim(post('first_name')),
            'phone'      => $phone,
            'email'      => trim(post('email')),
        ]);
    }
    $res = group_update($groupId, [
        'guest_id'     => $guestId,
        'discount_pct' => post_float('discount_pct'),
        'comment'      => post('comment'),
    ], user_label());
    flash($res['ok'] ? 'ok' : 'error', $res['ok'] ? 'Заявка сохранена.' : (string)$res['error']);
    redirect('/groups/' . $groupId);
}

function action_group_status(int $groupId): void
{
    group_guard_action($groupId);
    $res = group_set_status($groupId, post('status'), user_label());
    flash($res['ok'] ? 'ok' : 'error', $res['ok'] ? 'Статус позиций обновлён.' : (string)$res['error']);
    redirect('/groups/' . $groupId);
}

function action_group_payment(int $groupId): void
{
    group_guard_action($groupId);
    $res = group_pay(
        $groupId,
        post_float('amount'),
        post('method', 'CASH'),
        post('comment'),
        user_label()
    );
    flash($res['ok'] ? 'ok' : 'error', $res['ok'] ? 'Оплата распределена по позициям.' : (string)$res['error']);
    redirect('/groups/' . $groupId);
}

function action_group_cancel(int $groupId): void
{
    group_guard_action($groupId);
    $res = group_cancel($groupId, post('reason') !== '' ? post('reason') : 'Отменена оператором', user_label());
    flash($res['ok'] ? 'ok' : 'error', $res['ok'] ? 'Заявка отменена.' : (string)$res['error']);
    redirect('/groups/' . $groupId);
}

function action_group_item_add(int $groupId): void
{
    group_guard_action($groupId);
    if (!room_in_scope(post_int('room_id'))) {
        flash('error', 'Актив из другой локации — позиция не добавлена.');
        redirect('/groups/' . $groupId);
    }
    $res = group_add_item($groupId, [
        'room_id'   => post_int('room_id'),
        'kind'      => post('kind') === 'HOUR' ? 'HOUR' : 'NIGHT',
        'date_in'   => post('date_in'),
        'date_out'  => post('date_out'),
        'time_from' => post('time_from'),
        'time_to'   => post('time_to'),
    ], user_label());
    flash($res['ok'] ? 'ok' : 'error', $res['ok'] ? 'Позиция добавлена.' : (string)$res['error']);
    redirect('/groups/' . $groupId);
}

function action_group_item_remove(int $groupId): void
{
    group_guard_action($groupId);
    $res = group_remove_item($groupId, post_int('booking_id'), user_label());
    flash($res['ok'] ? 'ok' : 'error', $res['ok'] ? 'Позиция снята.' : (string)$res['error']);
    redirect('/groups/' . $groupId);
}

/**
 * Пакетная проверка доступности для корзины: какие активы свободны на период.
 */
function action_bookings_group(): void
{
    $ids = array_values(array_filter(
        array_map('intval', (array)($_POST['ids'] ?? [])),
        static fn (int $id): bool => $id > 0
    ));
    $back = (string)($_POST['back'] ?? '/bookings');
    if ($back === '' || $back[0] !== '/') {
        $back = '/bookings';
    }
    if (count($ids) < 2) {
        flash('error', 'Отметьте не меньше двух броней, чтобы объединить их в группу.');
        redirect($back);
    }

    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare('SELECT * FROM bookings WHERE id IN (' . $in . ')');
    $stmt->execute($ids);
    foreach ($stmt->fetchAll() as $booking) {
        if (!booking_in_scope($booking)) {
            flash('error', 'Среди выбранных есть бронь из другой локации — объединение отменено.');
            redirect($back);
        }
    }

    $res = group_create_from_bookings($ids, user_label(), trim(post('comment')));
    if (!$res['ok']) {
        flash('error', (string)$res['error']);
        redirect($back);
    }
    flash('ok', 'Группа ' . $res['code'] . ' создана из ' . count($ids) . ' броней.');
    redirect('/groups/' . (int)$res['group_id']);
}

function action_booking_detach_group(int $bookingId): void
{
    booking_guard_action($bookingId);
    $res = group_detach_booking($bookingId, user_label());
    flash($res['ok'] ? 'ok' : 'error', $res['ok'] ? 'Бронь выведена из группы.' : (string)$res['error']);
    redirect('/booking/' . $bookingId);
}

function action_group_attach(int $groupId): void
{
    group_guard_action($groupId);
    $res = group_attach_booking($groupId, (string)post('booking_ref'), user_label());
    flash($res['ok'] ? 'ok' : 'error', $res['ok']
        ? 'Бронь ' . $res['code'] . ' добавлена в группу.'
        : (string)$res['error']);
    redirect('/groups/' . $groupId);
}

function api_group_availability(): void
{
    $kind = q('kind') === 'hour' ? 'HOUR' : 'NIGHT';
    $dateIn = valid_date(q('from'));
    $dateOut = valid_date(q('to'));
    $timeFrom = valid_time(q('time_from')) ?? '12:00';
    $timeTo = valid_time(q('time_to')) ?? '14:00';

    if (!$dateIn || ($kind === 'NIGHT' && (!$dateOut || $dateOut <= $dateIn))) {
        json_out(['ok' => false, 'error' => 'bad_dates'], 422);
    }
    $roomIds = array_values(array_filter(array_map('intval', explode(',', q('rooms')))));
    if (!$roomIds) {
        $roomIds = array_map(static fn(array $r): int => (int)$r['id'], rooms_in_scope(rooms_all(true)));
    } else {
        // Чужие активы не проверяем: иначе по ответу видно их занятость и цену.
        $roomIds = array_values(array_filter($roomIds, 'room_in_scope'));
    }

    $items = [];
    foreach ($roomIds as $roomId) {
        $items[] = [
            'room_id'   => $roomId,
            'kind'      => $kind,
            'date_in'   => $dateIn,
            'date_out'  => $dateOut,
            'time_from' => $timeFrom,
            'time_to'   => $timeTo,
        ];
    }
    $check = group_check_items($items);

    $out = [];
    foreach ($check['items'] as $item) {
        $out[] = [
            'room_id'   => (int)$item['room_id'],
            'available' => (bool)$item['available'],
            'price'     => (float)$item['price'],
            'reason'    => (string)$item['reason'],
        ];
    }
    json_out([
        'ok'     => $check['ok'],
        'items'  => $out,
        'total'  => (float)$check['total'],
        'errors' => array_values(array_unique($check['errors'])),
    ]);
}
