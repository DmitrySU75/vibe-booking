<?php
declare(strict_types=1);

function action_login(): void
{
    if (!local_login_allowed()) {
        http_response_code(404);
        view('notfound', [], 'plain');
        return;
    }
    $login = mb_substr(post('login'), 0, 64);
    $password = (string)($_POST['password'] ?? '');

    if ($login === '' || $password === '' || !attempt_local_login($login, $password)) {
        usleep(400000);
        http_response_code(422);
        view('login', ['error' => 'Неверный логин или пароль.'], 'plain');
        return;
    }
    redirect('/');
}

function action_logout(): void
{
    $_SESSION = [];
    session_destroy();
    redirect('/login');
}

function action_booking_create(): void
{
    $guestId = post_int('guest_id');
    if ($guestId <= 0) {
        $guestId = guest_save(null, [
            'last_name' => post('last_name'),
            'first_name' => post('first_name'),
            'phone' => post('phone'),
            'email' => post('email'),
        ]);
    }

    $roomId = post_int('room_id');
    if (!room_in_scope($roomId)) {
        flash('error', 'Номер из другой локации — бронь не создана.');
        redirect('/booking/new');
    }
    $kind = post('kind') === 'HOUR' ? 'HOUR' : 'NIGHT';
    // Анкеты гостей (Энергетик): заполненные строки уходят в бронь.
    $guestForms = [];
    foreach ((array)($_POST['guests'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $filled = trim((string)($row['last_name'] ?? ''))
            + trim((string)($row['first_name'] ?? ''))
            + trim((string)($row['phone'] ?? ''))
            + trim((string)($row['doc_number'] ?? ''));
        if ($filled === '') {
            continue;
        }
        $guestForms[] = $row;
    }
    $timeFrom = trim((string)post('time_from'));
    $timeTo = trim((string)post('time_to'));
    if ($kind === 'NIGHT') {
        // Время заезда и выезда по умолчанию — из настроек объекта.
        $profile = object_profile_for_room($roomId);
        if ($timeFrom === '') {
            $timeFrom = (string)($profile['checkin_time'] ?? '');
        }
        if ($timeTo === '') {
            $timeTo = (string)($profile['checkout_time'] ?? '');
        }
    }

    $result = booking_create([
        'room_id' => $roomId,
        'date_in' => post('date_in'),
        'date_out' => post('date_out'),
        'kind' => $kind,
        'time_from' => $timeFrom,
        'time_to' => $timeTo,
        'adults' => post_int('adults', 1),
        'children' => post_int('children', 0),
        'tariff_id' => post_int('tariff_id'),
        'promo_code' => post('promo_code'),
        'guest_id' => $guestId,
        'status' => post('status', 'CONFIRMED'),
        'comment' => post('comment'),
        'source' => 'MANUAL',
        'created_by' => user_label(),
        'guest_names' => $guestForms,
    ]);

    if (!$result['ok']) {
        flash('error', $result['error']);
        redirect('/booking/new?in=' . urlencode(post('date_in')) . '&out=' . urlencode(post('date_out')));
    }

    $newBooking = booking_get((int)$result['id']);
    // Дополнительные услуги, выбранные при создании брони.
    $typeRow = db()->prepare('SELECT room_type_id FROM rooms WHERE id = ?');
    $typeRow->execute([post_int('room_id')]);
    $tid = (int)$typeRow->fetchColumn();
    $availableServices = [];
    foreach (services_for_type($tid) as $s) {
        $availableServices[(int)$s['id']] = $s;
    }
    $serviceRows = [];
    foreach ((array)($_POST['qty'] ?? []) as $sid => $qty) {
        $sid = (int)$sid;
        $qty = max(0, (int)$qty);
        if (!isset($availableServices[$sid]) || $qty <= 0) {
            continue;
        }
        $max = max(1, (int)$availableServices[$sid]['max_qty']);
        $serviceRows[$sid] = min($qty, $max);
    }
    foreach ($availableServices as $sid => $s) {
        if (!empty($s['required']) && !isset($serviceRows[$sid])) {
            $serviceRows[$sid] = max(1, (int)$s['min_qty']);
        }
    }
    if ($serviceRows) {
        booking_services_replace((int)$result['id'], $serviceRows);
    }
    notify_event(($newBooking['status'] ?? '') === 'CONFIRMED' ? 'booking_confirmed' : 'booking_created', (int)$result['id']);
    one_c_push('booking_created', $newBooking);

    flash('success', 'Бронь ' . $result['code'] . ' создана.');
    redirect('/booking/' . $result['id']);
}

/**
 * Сохранить дополнительные услуги брони: qty[service_id] => количество.
 */
function action_booking_services(int $id): void
{
    $booking = booking_guard_action($id);
    $typeRow = db()->prepare('SELECT room_type_id FROM rooms WHERE id = ?');
    $typeRow->execute([(int)$booking['room_id']]);
    $typeId = (int)$typeRow->fetchColumn();

    $available = [];
    foreach (services_for_type($typeId) as $s) {
        $available[(int)$s['id']] = $s;
    }
    $posted = (array)($_POST['qty'] ?? []);
    $rows = [];
    foreach ($posted as $sid => $qty) {
        $sid = (int)$sid;
        if (!isset($available[$sid])) {
            continue;
        }
        $s = $available[$sid];
        $qty = max(0, (int)$qty);
        $max = max(1, (int)$s['max_qty']);
        $min = max(0, (int)$s['min_qty']);
        if ($qty > 0 && $qty < $min) {
            $qty = $min;
        }
        if ($qty > $max) {
            $qty = $max;
        }
        if ($qty <= 0 && !empty($s['required'])) {
            $qty = max(1, $min);
        }
        if ($qty > 0) {
            $rows[$sid] = $qty;
        }
    }
    // Обязательные услуги добавляются всегда.
    foreach ($available as $sid => $s) {
        if (!empty($s['required']) && !isset($rows[$sid])) {
            $rows[$sid] = max(1, (int)$s['min_qty']);
        }
    }

    booking_services_replace($id, $rows);
    audit_write([
        'scope' => 'booking',
        'action' => 'services',
        'entity_id' => $id,
        'new_value' => (string)array_sum($rows),
    ]);
    flash('success', 'Услуги брони обновлены.');
    redirect('/booking/' . $id);
}

function action_booking_update(int $id): void
{
    $before = booking_guard_action($id);
    $newRoomId = post_int('room_id');
    if ($newRoomId > 0 && !room_in_scope($newRoomId)) {
        flash('error', 'Номер из другой локации — бронь не изменена.');
        redirect('/booking/' . $id);
    }
    $result = booking_update($id, [
        'room_id' => post_int('room_id'),
        'date_in' => post('date_in'),
        'date_out' => post('date_out'),
        'adults' => post_int('adults', 1),
        'children' => post_int('children', 0),
        'status' => post('status'),
        'total' => post('total'),
        'comment' => post('comment'),
        'guest_id' => post_int('guest_id') ?: null,
    ], user_label());

    if ($result['ok']) {
        $after = booking_get($id);
        $prev = (string)($before['status'] ?? '');
        $now = (string)($after['status'] ?? '');
        if ($now !== $prev) {
            if ($now === 'CONFIRMED') {
                notify_event('booking_confirmed', $id);
            } elseif ($now === 'CANCELLED') {
                notify_event('booking_cancelled', $id);
            }
        }
        one_c_push('booking_updated', $after);
    }

    flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Бронь сохранена.' : $result['error']);
    redirect('/booking/' . $id);
}

function action_booking_cancel(int $id): void
{
    booking_guard_action($id);
    $result = booking_cancel($id, post('reason'), user_label());

    if ($result['ok']) {
        notify_event('booking_cancelled', $id);
        one_c_push('booking_cancelled', booking_get($id));
    }

    flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Бронь отменена.' : $result['error']);
    redirect('/booking/' . $id);
}

/**
 * Быстрая смена статуса из шахматки и списка броней.
 * Возвращает на страницу, с которой пришёл запрос (поле back).
 */
function action_booking_status(int $id): void
{
    $booking = booking_guard_action($id);

    $status = (string)post('status');
    $allowed = array_keys($GLOBALS['APP_CONFIG']['booking_statuses']);
    if (!in_array($status, $allowed, true)) {
        flash('error', 'Неизвестный статус брони.');
        redirect('/booking/' . $id);
    }

    $old = (string)$booking['status'];
    if ($old !== $status) {
        if ($status === 'CANCELLED') {
            $result = booking_cancel($id, 'Смена статуса в шахматке', user_label());
            if (!$result['ok']) {
                flash('error', $result['error']);
                redirect('/booking/' . $id);
            }
            notify_event('booking_cancelled', $id);
            one_c_push('booking_cancelled', booking_get($id));
        } else {
            db()->prepare('UPDATE bookings SET status = ?, updated_at = NOW() WHERE id = ?')
                ->execute([$status, $id]);
            audit_write([
                'scope' => 'booking',
                'action' => 'status',
                'entity_id' => $id,
                'field' => 'status',
                'old_value' => $old,
                'new_value' => $status,
            ]);
            one_c_push('booking_updated', booking_get($id));
            if (function_exists('b24_push')) {
                b24_push('booking_updated', booking_get($id));
            }
            if (function_exists('group_recalc_for_booking')) {
                group_recalc_for_booking($id);
            }
            if ($status === 'CHECKOUT') {
                room_mark_dirty((int)($booking['room_id'] ?? 0));
            }
        }
        flash('success', 'Статус брони обновлён.');
    }

    $back = (string)post('back');
    if ($back === '' || !str_starts_with($back, '/')) {
        $back = '/booking/' . $id;
    }
    redirect($back);
}

function action_booking_payment(int $id): void
{
    $amount = post_float('amount');
    $method = post('method', 'CASH');
    $methods = $GLOBALS['APP_CONFIG']['payment_methods'];
    if (!isset($methods[$method])) {
        $method = 'CASH';
    }

    $booking = booking_guard_action($id);
    if ($amount <= 0) {
        flash('error', 'Сумма должна быть больше нуля.');
        redirect('/booking/' . $id);
    }
    $remaining = max(0.0, (float)$booking['total'] - booking_paid($id));
    if ((int)($booking['group_id'] ?? 0) > 0 && function_exists('group_get')) {
        $grp = group_get((int)$booking['group_id']);
        if ($grp) {
            $remaining = max(0.0, round(group_position_share($booking, (float)$grp['discount_pct']) - booking_paid($id), 2));
        }
    }
    if ($amount > $remaining + 0.01) {
        flash('error', 'Сумма больше остатка к оплате (' . money($remaining) . '). Проверьте ввод.');
        redirect('/booking/' . $id);
    }

    payment_add($id, $amount, $method, post('comment'), user_label());
    notify_event('payment_received', $id);
    one_c_push('payment_received', booking_get($id));
    flash('success', 'Оплата зафиксирована.');
    redirect('/booking/' . $id);
}

function action_booking_refund(int $id): void
{
    booking_guard_action($id);
    $amount = post_float('amount');
    $method = post('method', 'CASH');
    if (!isset($GLOBALS['APP_CONFIG']['payment_methods'][$method]) || $method === 'ONLINE') {
        $method = 'CASH';
    }
    $result = payment_refund($id, $amount, $method, post('comment'), user_label());
    if (!$result['ok']) {
        flash('error', (string)$result['error']);
        redirect('/booking/' . $id);
    }
    flash('success', 'Возврат оформлен.');
    redirect('/booking/' . $id);
}

function action_booking_pay_link(int $id): void
{
    booking_guard_action($id);
    $provider = post('provider');
    $amount = post_float('amount');
    $result = payment_create_intent($id, $provider, $amount);
    if ($result['ok']) {
        flash('success', 'Платёжная ссылка создана: ' . $result['pay_url']);
    } else {
        flash('error', $result['error']);
    }
    redirect('/booking/' . $id);
}

/** Сохранить вариант оплаты (справочник платёжного модуля). */
function action_payment_option_save(): void
{
    $id = post_int('id');
    try {
        $savedId = payment_option_save($id, [
            'name'         => post('name'),
            'description'  => post('description'),
            'instruction'  => post('instruction'),
            'pay_mode'     => post('pay_mode'),
            'fixed_amount' => post_float('fixed_amount'),
            'percent'      => post_float('percent'),
            'active'       => post('active') === '1',
            'sort'         => post_int('sort', 100),
        ]);
        audit_write([
            'scope'     => 'payment_option',
            'action'    => $id > 0 ? 'update' : 'create',
            'entity_id' => $savedId,
            'new_value' => post('name'),
        ]);
        flash('success', $id > 0 ? 'Вариант оплаты обновлён.' : 'Вариант оплаты добавлен.');
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect('/settings#payments');
}

function action_payment_option_delete(): void
{
    $id = post_int('id');
    if ($id > 0) {
        payment_option_delete($id);
        audit_write(['scope' => 'payment_option', 'action' => 'delete', 'entity_id' => $id, 'new_value' => '']);
        flash('success', 'Вариант оплаты удалён.');
    }
    redirect('/settings#payments');
}

function action_guest_save(): void
{
    $id = post_int('id');
    // Поле «Страна» убрано из карточки гостя: не затираем ранее сохранённое значение.
    $country = array_key_exists('country', $_POST)
        ? (string)post('country')
        : (string)(($id > 0 ? guest_get($id) : null)['country'] ?? '');
    $guestId = guest_save($id > 0 ? $id : null, [
        'last_name' => post('last_name'),
        'first_name' => post('first_name'),
        'middle_name' => post('middle_name'),
        'phone' => post('phone'),
        'email' => post('email'),
        'country' => $country,
        'note' => post('note'),
    ]);
    flash('success', 'Данные гостя сохранены.');
    redirect('/guest/' . $guestId);
}

/**
 * Свойства объекта размещения: вместимость, доп. место, площадь.
 */
function action_object_save(): void
{
    $id = post_int('id');
    $name = mb_substr(post('name'), 0, 120);
    if ($name === '') {
        flash('error', 'Укажите название объекта.');
        redirect('/rooms');
    }
    if ($id > 0) {
        $object = object_get($id);
        if ($object === null) {
            flash('error', 'Объект не найден.');
            redirect('/rooms');
        }
        $oldLocation = (int)($object['location_id'] ?? 0);
        if ($oldLocation > 0 && !can_touch_location($oldLocation)) {
            flash('error', 'Нет доступа к этому объекту.');
            redirect('/rooms');
        }
    }
    $newLocation = post_int('location_id');
    if ($newLocation > 0 && !can_touch_location($newLocation)) {
        flash('error', 'Нет доступа к выбранной локации.');
        redirect('/rooms');
    }
    $saved = object_save($id, [
        'name' => $name,
        'address' => post('address'),
        'capacity_places' => post_int('capacity_places', 2),
        'extra_place' => post('extra_place') === '1',
        'area_m2' => post_float('area_m2'),
        'location_id' => post_int('location_id'),
        'active' => post('active') === '1',
    ]);
    audit_write([
        'scope' => 'object',
        'action' => $id > 0 ? 'update' : 'create',
        'entity_id' => $saved,
        'new_value' => $name,
    ]);
    flash('success', 'Объект сохранён.');
    redirect('/rooms');
}

function action_room_type_save(): void
{
    $id = post_int('id');
    $name = mb_substr(post('name'), 0, 120);
    if ($name === '') {
        flash('error', 'Укажите название категории.');
        redirect('/rooms');
    }

    $objectId = post_int('object_id', 1);
    $guardObject = object_get($objectId);
    if ($guardObject === null) {
        flash('error', 'Объект не найден.');
        redirect('/rooms');
    }
    if ((int)($guardObject['location_id'] ?? 0) > 0 && !can_touch_location((int)$guardObject['location_id'])) {
        flash('error', 'Нет доступа к категориям этой локации.');
        redirect('/rooms');
    }
    if ($id > 0) {
        $old = db()->prepare('SELECT t.object_id, o.location_id FROM room_types t
            LEFT JOIN objects o ON o.id = t.object_id WHERE t.id = ?');
        $old->execute([$id]);
        $oldRow = $old->fetch();
        if ($oldRow && (int)($oldRow['location_id'] ?? 0) > 0 && !can_touch_location((int)$oldRow['location_id'])) {
            flash('error', 'Нет доступа к этой категории.');
            redirect('/rooms');
        }
    }

    $params = [
        $objectId,
        $name,
        mb_substr(post('code'), 0, 32),
        max(1, min(20, post_int('capacity_adults', 2))),
        max(0, min(10, post_int('capacity_children', 0))),
        max(0, min(10, post_int('capacity_extra', 0))),
        max(0, post_float('base_price')),
        max(0, post_float('weekend_price')),
        max(0, post_float('extra_price')),
        max(1, min(30, post_int('min_stay', 1))),
        post('prepay_required') === '1' ? 1 : 0,
        in_array(post('prepay_type'), ['PERCENT', 'FIXED'], true) ? post('prepay_type') : 'PERCENT',
        max(0, post_float('prepay_value')),
        '', // текстовая строка удобств синхронизируется из справочника ниже
        mb_substr(post('description'), 0, 2000),
        post_int('sort', 100),
        post('active') === '1' ? 1 : 0,
    ];

    if ($id > 0) {
        $params[] = $id;
        db()->prepare('UPDATE room_types SET object_id=?, name=?, code=?, capacity_adults=?, capacity_children=?, capacity_extra=?,
            base_price=?, weekend_price=?, extra_price=?, min_stay=?, prepay_required=?, prepay_type=?, prepay_value=?,
            amenities=?, description=?, sort=?, active=? WHERE id=?')
            ->execute($params);
    } else {
        db()->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children, capacity_extra,
            base_price, weekend_price, extra_price, min_stay, prepay_required, prepay_type, prepay_value,
            amenities, description, sort, active)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute($params);
        $id = (int)db()->lastInsertId();
    }
    // Набор доступных услуг и удобств категории.
    type_services_set($id, array_map('intval', (array)($_POST['services'] ?? [])));
    type_amenities_set($id, array_map('intval', (array)($_POST['amenities'] ?? [])));
    flash('success', 'Категория сохранена.');
    redirect('/rooms');
}

/** Создание или правка записи справочника удобств. */
function action_amenity_save(): void
{
    $id = post_int('id');
    try {
        $savedId = amenity_save($id, [
            'location_id' => post_int('location_id') ?: null,
            'name'        => post('name'),
            'icon'        => post('icon', 'star'),
            'description' => post('description'),
            'sort'        => post_int('sort', 100),
            'active'      => post('active') === '1',
        ]);
        if (can('settings.manage') && !empty($_FILES['icon_file']['name'])) {
            $file = amenity_store_icon_file($_FILES['icon_file'], $savedId);
            amenity_default_icon_set($savedId, $file);
        }
        audit_write([
            'scope'     => 'amenity',
            'action'    => $id > 0 ? 'update' : 'create',
            'entity_id' => $savedId,
            'new_value' => post('name'),
        ]);
        flash('success', $id > 0 ? 'Удобство обновлено.' : 'Удобство добавлено в справочник.');
    } catch (Throwable $e) {
        flash('error', $e instanceof InvalidArgumentException ? $e->getMessage() : 'Не удалось сохранить удобство.');
    }
    redirect('/rooms');
}

/**
 * Загрузка или сброс иконки удобства: общей (location_id=0) или для локации.
 * Доступно только разработчику (право settings.manage).
 */
function action_amenity_icon(): void
{
    $amenityId = post_int('amenity_id');
    $locationId = post_int('location_id');
    if (amenity_get($amenityId) === null) {
        flash('error', 'Удобство не найдено.');
        redirect('/rooms');
    }
    try {
        if (post('reset') === '1') {
            if ($locationId > 0) {
                amenity_location_icon_set($amenityId, $locationId, '');
            } else {
                amenity_default_icon_set($amenityId, '');
            }
            flash('success', 'Иконка сброшена на встроенную.');
        } else {
            $file = amenity_store_icon_file($_FILES['icon_file'] ?? [], $amenityId, $locationId ?: null);
            if ($locationId > 0) {
                amenity_location_icon_set($amenityId, $locationId, $file);
            } else {
                amenity_default_icon_set($amenityId, $file);
            }
            flash('success', 'Иконка загружена.');
        }
    } catch (Throwable $e) {
        flash('error', $e instanceof InvalidArgumentException ? $e->getMessage() : 'Не удалось сохранить иконку.');
    }
    redirect('/rooms');
}

/** Включить/выключить удобство в справочнике. */
function action_amenity_toggle(): void
{
    $id = post_int('id');
    db()->prepare('UPDATE amenities SET active = 1 - active WHERE id = ?')->execute([$id]);
    flash('success', 'Удобство ' . ($id > 0 ? 'обновлено' : 'не найдено') . '.');
    redirect('/rooms');
}

function action_room_save(): void
{
    $id = post_int('id');
    $typeId = post_int('room_type_id');
    $name = mb_substr(post('name'), 0, 60);
    if ($typeId <= 0 || $name === '') {
        flash('error', 'Выберите категорию и укажите название номера.');
        redirect('/rooms');
    }
    $status = in_array(post('status'), ['ACTIVE', 'MAINTENANCE', 'OUT'], true) ? post('status') : 'ACTIVE';
    $floor = mb_substr(post('floor'), 0, 20);
    $building = mb_substr(post('building'), 0, 40);
    $hourlyEnabled = post('hourly_enabled') === '1' ? 1 : 0;
    $hourlyFrom = valid_time(post('hourly_from')) ?? '08:00';
    $hourlyTo = valid_time(post('hourly_to')) ?? '22:00';
    if (time_to_min($hourlyTo) <= time_to_min($hourlyFrom)) {
        $hourlyTo = min_to_time(min(23 * 60 + 59, time_to_min($hourlyFrom) + 60));
    }
    $hourlyBlock = max(1, min(12, post_int('hourly_block_hours', 2)));
    $hourlyStep = max(15, min(120, post_int('hourly_step_min', 30)));
    $hourlyPrice = max(0, post_float('hourly_price'));
    $hourlyNext = max(0, post_float('hourly_price_next'));
    $directionId = post_int('direction_id', 0) > 0 ? post_int('direction_id') : null;
    $fullDayOnly = post('full_day_only') === '1' ? 1 : 0;
    $bufferMin = post('buffer_min') !== '' ? max(0, min(600, post_int('buffer_min'))) : null;
    $minStayMin = post('min_stay_min') !== '' ? max(0, min(1440, post_int('min_stay_min'))) : null;
    $prepayType = in_array(post('prepay_type'), ['PERCENT', 'FIXED'], true) ? post('prepay_type') : null;
    $prepayValue = post('prepay_value') !== '' ? max(0, post_float('prepay_value')) : null;

    if ($id > 0) {
        $cur = db()->prepare('SELECT direction_id FROM rooms WHERE id = ?');
        $cur->execute([$id]);
        $curDir = (int)$cur->fetchColumn();
        if (!can_touch_room_direction($curDir) || !can_touch_room_direction((int)$directionId)) {
            flash('error', 'Нет доступа к номерному фонду этого направления.');
            redirect('/rooms');
        }
    } elseif ($directionId === null || !can_touch_room_direction($directionId)) {
        flash('error', 'Номер можно создать только в направлении своего юрлица.');
        redirect('/rooms');
    }

    if ($id > 0) {
        db()->prepare('UPDATE rooms SET room_type_id=?, name=?, floor=?, building=?, sort=?, status=?,
            hourly_enabled=?, hourly_from=?, hourly_to=?, hourly_block_hours=?, hourly_step_min=?,
            hourly_price=?, hourly_price_next=?, direction_id=?, full_day_only=?,
            buffer_min=?, min_stay_min=?, prepay_type=?, prepay_value=? WHERE id=?')
            ->execute([$typeId, $name, $floor, $building, post_int('sort', 100), $status, $hourlyEnabled, $hourlyFrom, $hourlyTo,
                $hourlyBlock, $hourlyStep, $hourlyPrice, $hourlyNext, $directionId, $fullDayOnly,
                $bufferMin, $minStayMin, $prepayType, $prepayValue, $id]);
    } else {
        db()->prepare('INSERT INTO rooms (room_type_id, name, floor, building, status, sort,
            hourly_enabled, hourly_from, hourly_to, hourly_block_hours, hourly_step_min,
            hourly_price, hourly_price_next, direction_id, full_day_only, buffer_min,
            min_stay_min, prepay_type, prepay_value) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$typeId, $name, $floor, $building, $status, post_int('sort', 100),
                $hourlyEnabled, $hourlyFrom, $hourlyTo, $hourlyBlock, $hourlyStep, $hourlyPrice, $hourlyNext,
                $directionId, $fullDayOnly, $bufferMin, $minStayMin, $prepayType, $prepayValue]);
    }
    flash('success', 'Номер сохранён.');
    redirect('/rooms');
}

/** Переместить категорию выше или ниже в списке своего объекта. */
function action_room_type_move(): void
{
    if (!can('rooms.edit')) {
        flash('error', 'Нет прав на изменение номерного фонда.');
        redirect('/rooms');
    }
    if (!sort_move_row('room_types', post_int('id'), (string)post('dir'))) {
        flash('error', 'Категория уже на краю списка.');
    }
    redirect('/rooms');
}

/** Переместить номер выше или ниже в списке своей категории. */
function action_room_move(): void
{
    if (!can('rooms.edit')) {
        flash('error', 'Нет прав на изменение номерного фонда.');
        redirect('/rooms');
    }
    if (!sort_move_row('rooms', post_int('id'), (string)post('dir'))) {
        flash('error', 'Номер уже на краю списка.');
    }
    redirect('/rooms');
}

function action_room_housekeeping(): void
{
    $roomId = post_int('room_id');
    $status = strtoupper(post('status'));
    if ($roomId <= 0 || !array_key_exists($status, housekeeping_labels())) {
        flash('error', 'Неизвестное состояние уборки.');
        redirect('/grid');
    }
    if (!room_set_housekeeping($roomId, $status, user_label())) {
        flash('error', 'Номер не найден.');
        redirect('/grid');
    }
    $back = (string)post('back');
    if ($back === '' || !str_starts_with($back, '/')) {
        $back = '/grid';
    }
    redirect($back);
}

function action_room_delete(): void
{
    $id = post_int('id');
    $dirStmt = db()->prepare('SELECT direction_id FROM rooms WHERE id = ?');
    $dirStmt->execute([$id]);
    if (!can_touch_room_direction((int)$dirStmt->fetchColumn())) {
        flash('error', 'Нет доступа к номерному фонду этого направления.');
        redirect('/rooms');
    }
    $used = (int)db()->query('SELECT COUNT(*) FROM bookings WHERE room_id = ' . $id)->fetchColumn();
    if ($used > 0) {
        flash('error', 'Номер нельзя удалить: по нему есть брони. Переведите его в статус «В ремонте».');
        redirect('/rooms');
    }
    db()->prepare('DELETE FROM rooms WHERE id = ?')->execute([$id]);
    flash('success', 'Номер удалён.');
    redirect('/rooms');
}

/**
 * Правило почасовой доступности: дни недели, «только эти даты», «кроме этих дат».
 */
function action_hourly_rule_save(): void
{
    $roomId = post_int('room_id') ?: null;
    $typeId = post_int('room_type_id') ?: null;
    if ($roomId !== null) {
        $d = db()->prepare('SELECT direction_id FROM rooms WHERE id = ?');
        $d->execute([$roomId]);
        if (!can_touch_room_direction((int)$d->fetchColumn())) {
            flash('error', 'Нет доступа к номерному фонду этого направления.');
            redirect('/rooms');
        }
    }
    $mode = post('mode');
    if (!in_array($mode, ['WEEKDAYS', 'DATES_ONLY', 'DATES_EXCEPT'], true)) {
        flash('error', 'Некорректный тип правила.');
        redirect('/rooms');
    }
    if (!$roomId && !$typeId) {
        flash('error', 'Выберите номер или категорию для правила.');
        redirect('/rooms');
    }

    $weekdays = [];
    foreach ((array)($_POST['weekdays'] ?? []) as $day) {
        $d = (int)$day;
        if ($d >= 1 && $d <= 7) {
            $weekdays[] = $d;
        }
    }
    $dateFrom = valid_date(post('date_from'));
    $dateTo = valid_date(post('date_to'));

    if ($mode === 'WEEKDAYS' && !$weekdays) {
        flash('error', 'Отметьте хотя бы один день недели.');
        redirect('/rooms');
    }
    if ($mode !== 'WEEKDAYS' && (!$dateFrom || !$dateTo || $dateTo < $dateFrom)) {
        flash('error', 'Для правила по датам укажите корректный период.');
        redirect('/rooms');
    }

    db()->prepare('INSERT INTO hourly_rules (room_id, room_type_id, mode, weekdays, date_from, date_to, active, created_at)
        VALUES (?,?,?,?,?,?,1,CURRENT_TIMESTAMP)')
        ->execute([$roomId, $typeId, $mode, implode(',', $weekdays),
            $mode === 'WEEKDAYS' ? null : $dateFrom,
            $mode === 'WEEKDAYS' ? null : $dateTo]);

    flash('success', 'Правило почасовки добавлено.');
    redirect('/rooms');
}

function action_hourly_rule_delete(): void
{
    $id = post_int('id');
    $d = db()->prepare('SELECT r.direction_id FROM hourly_rules hr
        LEFT JOIN rooms r ON r.id = hr.room_id WHERE hr.id = ?');
    $d->execute([$id]);
    $dirId = $d->fetchColumn();
    if ($dirId !== false && $dirId !== null && !can_touch_room_direction((int)$dirId)) {
        flash('error', 'Нет доступа к номерному фонду этого направления.');
        redirect('/rooms');
    }
    db()->prepare('DELETE FROM hourly_rules WHERE id = ?')->execute([$id]);
    flash('success', 'Правило удалено.');
    redirect('/rooms');
}

function action_rate_save(): void
{
    $id = post_int('id');
    $dateFrom = valid_date(post('date_from'));
    $dateTo = valid_date(post('date_to'));
    if (!$dateFrom || !$dateTo || $dateTo < $dateFrom) {
        flash('error', 'Проверьте период тарифа.');
        redirect('/rates');
    }
    $typeId = post_int('room_type_id') ?: null;
    $locId = post_int('location_id') ?: null;
    if ($typeId !== null) {
        $type = room_type_get($typeId);
        $obj = $type !== null ? object_get((int)$type['object_id']) : null;
        if ($obj !== null) {
            $locId = (int)($obj['location_id'] ?? 0) ?: null;
        }
    } elseif ($locId === null && $id === 0) {
        flash('error', 'Выберите локацию или конкретную категорию тарифа.');
        redirect('/rates');
    }
    $price = max(0, post_float('price'));
    $minStay = max(1, min(30, post_int('min_stay', 1)));
    $priority = max(0, min(100, post_int('priority', 10)));
    $name = mb_substr(post('name'), 0, 120);

    if ($id > 0) {
        db()->prepare('UPDATE rate_periods SET room_type_id=?, location_id=?, name=?, date_from=?, date_to=?, price=?, min_stay=?, priority=? WHERE id=?')
            ->execute([$typeId, $locId, $name, $dateFrom, $dateTo, $price, $minStay, $priority, $id]);
    } else {
        db()->prepare('INSERT INTO rate_periods (room_type_id, location_id, name, date_from, date_to, price, min_stay, priority) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$typeId, $locId, $name, $dateFrom, $dateTo, $price, $minStay, $priority]);
    }
    flash('success', 'Тариф сохранён.');
    redirect('/rates');
}

/**
 * Массовая цена на дни: «Цена дня» с высоким приоритетом перекрывает сезонные правила.
 * Область — выбранные дни месяца или все выходные месяца.
 */
function action_rate_day_price(): void
{
    $typeId = post_int('room_type_id');
    $price = post_float('price');
    $minStay = max(1, min(30, post_int('min_stay', 1)));
    // Старые формы присылали month вместо date — поддерживаем оба варианта.
    $anchor = post('date');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $anchor) && preg_match('/^\d{4}-\d{2}$/', post('month'))) {
        $anchor = post('month') . '-01';
    }
    $window = rates_calendar_window(post('view'), $anchor);
    $back = '/rates/calendar?type=' . $typeId . '&view=' . $window['view'] . '&date=' . $window['from'];
    $scope = post('scope') === 'weekends' ? 'weekends' : 'selected';
    if ($typeId <= 0 || $price <= 0) {
        flash('error', 'Категория и цена обязательны.');
        redirect($back);
    }
    $afterLast = (new DateTimeImmutable($window['to']))->modify('+1 day')->format('Y-m-d');

    $dates = [];
    if ($scope === 'weekends') {
        // Выходные ночи — пятница и суббота, как в расчёте цены.
        foreach (date_range($window['from'], $afterLast) as $day) {
            $dow = (int)(new DateTimeImmutable($day))->format('N');
            if ($dow === 5 || $dow === 6) {
                $dates[] = $day;
            }
        }
    } else {
        foreach ((array)($_POST['days'] ?? []) as $day) {
            if (!is_string($day) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                continue;
            }
            if ($day < $window['from'] || $day > $window['to']) {
                continue;
            }
            $dates[] = $day;
        }
    }
    $dates = array_values(array_unique($dates));
    if (!$dates) {
        flash('error', 'Не выбрано ни одного дня.');
        redirect($back);
    }

    $del = db()->prepare("DELETE FROM rate_periods WHERE room_type_id = ? AND date_from = ? AND date_to = ? AND name = 'Цена дня'");
    $ins = db()->prepare('INSERT INTO rate_periods (room_type_id, location_id, name, date_from, date_to, price, min_stay, priority)
        VALUES (?, NULL, ?, ?, ?, ?, ?, 40)');
    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach ($dates as $day) {
            $del->execute([$typeId, $day, $day]);
            $ins->execute([$typeId, 'Цена дня', $day, $day, $price, $minStay]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        app_log('rate day price failed', ['type' => $typeId, 'error' => $e->getMessage()]);
        flash('error', 'Не удалось сохранить цены. Попробуйте ещё раз.');
        redirect($back);
    }

    flash('success', 'Цена обновлена для ' . count($dates) . ' дн.');
    redirect($back);
}

function action_rate_delete(): void
{
    db()->prepare('DELETE FROM rate_periods WHERE id = ?')->execute([post_int('id')]);
    flash('success', 'Тариф удалён.');
    redirect('/rates');
}

/* ---------- Тарифы и тарифные условия ---------- */

function action_tariff_save(): void
{
    $id = post_int('id');
    $name = trim(post('name'));
    $locationId = post_int('location_id');
    if ($name === '' || $locationId <= 0) {
        flash('error', 'Название и локация тарифа обязательны.');
        redirect('/tariffs');
    }
    $isDefault = post('is_default') !== '' && post('is_default') !== '0' ? 1 : 0;
    $fields = [
        'location_id' => $locationId,
        'name' => mb_substr($name, 0, 120),
        'description' => mb_substr(trim(post('description')), 0, 255),
        'active' => post('active') !== '' && post('active') !== '0' ? 1 : 0,
        'is_default' => $isDefault,
        'sort' => max(0, post_int('sort', 10)),
        'min_stay' => max(1, min(30, post_int('min_stay', 1))),
        'max_stay' => max(0, min(30, post_int('max_stay', 0))),
        'arrive_days' => tariff_days_string((array)($_POST['arrive_days'] ?? [])),
        'depart_days' => tariff_days_string((array)($_POST['depart_days'] ?? [])),
        'days_before_arrival' => max(0, min(365, post_int('days_before_arrival', 0))),
        'prepay_pct' => max(0, min(100, post_float('prepay_pct'))),
    ];
    if ($isDefault === 1) {
        db()->prepare('UPDATE tariffs SET is_default = 0 WHERE location_id = ?')->execute([$locationId]);
    }
    if ($id > 0) {
        db()->prepare('UPDATE tariffs SET location_id = ?, name = ?, description = ?, active = ?, is_default = ?,
            sort = ?, min_stay = ?, max_stay = ?, arrive_days = ?, depart_days = ?, days_before_arrival = ?,
            prepay_pct = ? WHERE id = ?')
            ->execute([
                $fields['location_id'], $fields['name'], $fields['description'], $fields['active'],
                $fields['is_default'], $fields['sort'], $fields['min_stay'], $fields['max_stay'],
                $fields['arrive_days'], $fields['depart_days'], $fields['days_before_arrival'],
                $fields['prepay_pct'], $id,
            ]);
        $tariffId = $id;
    } else {
        db()->prepare('INSERT INTO tariffs (location_id, name, description, active, is_default, sort, min_stay,
            max_stay, arrive_days, depart_days, days_before_arrival, prepay_pct)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([
                $fields['location_id'], $fields['name'], $fields['description'], $fields['active'],
                $fields['is_default'], $fields['sort'], $fields['min_stay'], $fields['max_stay'],
                $fields['arrive_days'], $fields['depart_days'], $fields['days_before_arrival'],
                $fields['prepay_pct'],
            ]);
        $tariffId = (int)db()->lastInsertId();
    }

    db()->prepare('DELETE FROM tariff_room_types WHERE tariff_id = ?')->execute([$tariffId]);
    $ins = db()->prepare('INSERT INTO tariff_room_types (tariff_id, room_type_id) VALUES (?,?)');
    foreach ((array)($_POST['room_types'] ?? []) as $typeId) {
        $typeId = (int)$typeId;
        if ($typeId > 0) {
            $ins->execute([$tariffId, $typeId]);
        }
    }

    flash('success', 'Тариф «' . $fields['name'] . '» сохранён.');
    redirect('/tariffs?location=' . $locationId . '#tariff-' . $tariffId);
}

function action_tariff_delete(): void
{
    $id = post_int('id');
    foreach (['tariff_conditions', 'tariff_periods', 'tariff_closures', 'tariff_room_types'] as $table) {
        db()->prepare("DELETE FROM $table WHERE tariff_id = ?")->execute([$id]);
    }
    db()->prepare('DELETE FROM tariffs WHERE id = ?')->execute([$id]);
    flash('success', 'Тариф удалён.');
    redirect('/tariffs');
}

function action_tariff_condition_save(): void
{
    $tariffId = post_int('tariff_id');
    $tariff = tariff_get($tariffId);
    if (!$tariff) {
        flash('error', 'Тариф не найден.');
        redirect('/tariffs');
    }
    $types = array_keys(tariff_price_types());
    $priceType = post('price_type');
    if (!in_array($priceType, $types, true)) {
        $priceType = 'PERCENT_BASE';
    }
    $dateFrom = valid_date(post('date_from'));
    $dateTo = valid_date(post('date_to'));
    if ($dateFrom !== null && $dateTo !== null && $dateTo < $dateFrom) {
        [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
    }
    $minNights = post_int('min_nights', 0);
    $maxNights = post_int('max_nights', 0);
    $adults = post_int('adults', 0);
    $typeId = post_int('room_type_id');
    $row = [
        'tariff_id' => $tariffId,
        'name' => mb_substr(trim(post('name')) ?: 'Условие', 0, 120),
        'price_type' => $priceType,
        'value' => round(post_float('value'), 2),
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
        'min_nights' => $minNights > 0 ? min(30, $minNights) : null,
        'max_nights' => $maxNights > 0 ? min(30, $maxNights) : null,
        'arrive_days' => tariff_days_string((array)($_POST['arrive_days'] ?? [])),
        'adults' => $adults > 0 ? min(12, $adults) : null,
        'room_type_id' => $typeId > 0 ? $typeId : null,
        'active' => post('active') !== '' && post('active') !== '0' ? 1 : 0,
        'priority' => max(0, min(999, post_int('priority', 10))),
    ];
    $id = post_int('id');
    if ($id > 0) {
        db()->prepare('UPDATE tariff_conditions SET name = ?, price_type = ?, value = ?, date_from = ?, date_to = ?,
            min_nights = ?, max_nights = ?, arrive_days = ?, adults = ?, room_type_id = ?, active = ?, priority = ?
            WHERE id = ? AND tariff_id = ?')
            ->execute([
                $row['name'], $row['price_type'], $row['value'], $row['date_from'], $row['date_to'],
                $row['min_nights'], $row['max_nights'], $row['arrive_days'], $row['adults'],
                $row['room_type_id'], $row['active'], $row['priority'], $id, $tariffId,
            ]);
    } else {
        db()->prepare('INSERT INTO tariff_conditions (tariff_id, name, price_type, value, date_from, date_to,
            min_nights, max_nights, arrive_days, adults, room_type_id, active, priority)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([
                $row['tariff_id'], $row['name'], $row['price_type'], $row['value'], $row['date_from'],
                $row['date_to'], $row['min_nights'], $row['max_nights'], $row['arrive_days'],
                $row['adults'], $row['room_type_id'], $row['active'], $row['priority'],
            ]);
    }
    flash('success', 'Условие сохранено.');
    redirect('/tariffs?location=' . (int)$tariff['location_id'] . '#tariff-' . $tariffId);
}

function action_tariff_condition_delete(): void
{
    db()->prepare('DELETE FROM tariff_conditions WHERE id = ?')->execute([post_int('id')]);
    flash('success', 'Условие удалено.');
    redirect('/tariffs');
}

function action_tariff_period_save(): void
{
    $tariffId = post_int('tariff_id');
    $tariff = tariff_get($tariffId);
    $dateFrom = valid_date(post('date_from'));
    $dateTo = valid_date(post('date_to'));
    $price = post_float('price');
    if (!$tariff || $dateFrom === null || $dateTo === null || $dateTo < $dateFrom || $price <= 0) {
        flash('error', 'Для периода нужны даты и цена.');
        redirect('/tariffs');
    }
    db()->prepare('INSERT INTO tariff_periods (tariff_id, room_type_id, name, date_from, date_to, price, priority)
        VALUES (?,?,?,?,?,?,?)')
        ->execute([
            $tariffId,
            post_int('room_type_id') > 0 ? post_int('room_type_id') : null,
            mb_substr(trim(post('name')) ?: 'Период', 0, 120),
            $dateFrom, $dateTo, round($price, 2), max(0, min(999, post_int('priority', 10))),
        ]);
    flash('success', 'Период тарифа сохранён.');
    redirect('/tariffs?location=' . (int)$tariff['location_id'] . '#tariff-' . $tariffId);
}

function action_tariff_period_delete(): void
{
    db()->prepare('DELETE FROM tariff_periods WHERE id = ?')->execute([post_int('id')]);
    flash('success', 'Период удалён.');
    redirect('/tariffs');
}

function action_tariff_closure_save(): void
{
    $tariffId = post_int('tariff_id');
    $tariff = tariff_get($tariffId);
    $date = valid_date(post('close_date'));
    if (!$tariff || $date === null) {
        flash('error', 'Укажите дату закрытия.');
        redirect('/tariffs');
    }
    db()->prepare('DELETE FROM tariff_closures WHERE tariff_id = ? AND close_date = ?')->execute([$tariffId, $date]);
    db()->prepare('INSERT INTO tariff_closures (tariff_id, close_date, no_checkin, no_checkout) VALUES (?,?,?,?)')
        ->execute([
            $tariffId,
            $date,
            post('no_checkin') !== '' && post('no_checkin') !== '0' ? 1 : 0,
            post('no_checkout') !== '' && post('no_checkout') !== '0' ? 1 : 0,
        ]);
    flash('success', 'Дата закрыта для тарифа.');
    redirect('/tariffs?location=' . (int)$tariff['location_id'] . '#tariff-' . $tariffId);
}

function action_tariff_closure_delete(): void
{
    db()->prepare('DELETE FROM tariff_closures WHERE id = ?')->execute([post_int('id')]);
    flash('success', 'Закрытие снято.');
    redirect('/tariffs');
}

/* ---------- Промокоды ---------- */

function action_promo_save(): void
{
    $code = strtoupper(mb_substr(trim(post('code')), 0, 40));
    if ($code === '' || preg_match('/^[A-Z0-9_-]+$/', $code) !== 1) {
        flash('error', 'Код может содержать только латинские буквы, цифры, дефис и подчёркивание.');
        redirect('/promos');
    }
    if (promo_by_code($code)) {
        flash('error', 'Промокод с таким кодом уже есть.');
        redirect('/promos');
    }
    $type = post('discount_type') === 'AMOUNT' ? 'AMOUNT' : 'PERCENT';
    $value = round(post_float('value'), 2);
    if ($value <= 0) {
        flash('error', 'Укажите размер скидки.');
        redirect('/promos');
    }
    if ($type === 'PERCENT' && $value > 100) {
        $value = 100.0;
    }
    db()->prepare('INSERT INTO promo_codes (code, name, discount_type, value, active, limit_total, used,
        valid_from, valid_to, stay_from, stay_to, min_nights, max_nights, days_before_arrival)
        VALUES (?,?,?,?,?,?,0,?,?,?,?,?,?,?)')
        ->execute([
            $code,
            mb_substr(trim(post('name')), 0, 120),
            $type,
            $value,
            post('active') !== '' && post('active') !== '0' ? 1 : 0,
            max(0, post_int('limit_total', 0)),
            valid_date(post('valid_from')),
            valid_date(post('valid_to')),
            valid_date(post('stay_from')),
            valid_date(post('stay_to')),
            max(0, min(30, post_int('min_nights', 0))),
            max(0, min(30, post_int('max_nights', 0))),
            max(0, min(365, post_int('days_before_arrival', 0))),
        ]);
    flash('success', 'Промокод ' . $code . ' создан.');
    redirect('/promos');
}

function action_promo_toggle(): void
{
    db()->prepare('UPDATE promo_codes SET active = 1 - active WHERE id = ?')->execute([post_int('id')]);
    flash('success', 'Промокод обновлён.');
    redirect('/promos');
}

function action_promo_delete(): void
{
    db()->prepare('DELETE FROM promo_codes WHERE id = ?')->execute([post_int('id')]);
    flash('success', 'Промокод удалён.');
    redirect('/promos');
}

function action_staff_save(): void
{
    $id = post_int('id');
    $roles = $GLOBALS['APP_CONFIG']['roles'];
    $role = post('role');
    if (!isset($roles[$role])) {
        flash('error', 'Некорректная роль.');
        redirect('/staff');
    }
    $name = mb_substr(post('name'), 0, 120);
    $email = mb_substr(post('email'), 0, 120);
    $vibeId = post_int('vibe_user_id');
    $login = mb_substr(post('login'), 0, 64);
    $password = (string)($_POST['password'] ?? '');
    $active = post('active') === '1' ? 1 : 0;

    if ($login !== '' && !preg_match('/^[A-Za-z0-9_\.\-]{3,64}$/', $login)) {
        flash('error', 'Логин: латиница, цифры, точка, дефис, от 3 символов.');
        redirect('/staff');
    }

    try {
        if ($id > 0) {
            db()->prepare('UPDATE staff SET name=?, email=?, role=?, active=?, vibe_user_id=?, login=? WHERE id=?')
                ->execute([$name, $email, $role, $active, $vibeId ?: null, $login !== '' ? $login : null, $id]);
            if ($password !== '') {
                db()->prepare('UPDATE staff SET pass_hash=? WHERE id=?')
                    ->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
            }
        } else {
            db()->prepare('INSERT INTO staff (vibe_user_id, login, pass_hash, name, email, role, active) VALUES (?,?,?,?,?,?,?)')
                ->execute([$vibeId ?: null, $login !== '' ? $login : null,
                    $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : '',
                    $name, $email, $role, $active]);
        }
        flash('success', 'Сотрудник сохранён.');
    } catch (PDOException $e) {
        app_log('staff save failed', ['error' => $e->getMessage()]);
        flash('error', 'Не удалось сохранить: логин или ID пользователя уже заняты.');
    }
    redirect('/staff');
}

function action_channel_save(): void
{
    $id = post_int('id');
    $code = strtoupper(mb_substr(post('code'), 0, 32));
    $name = mb_substr(post('name'), 0, 120);
    $kind = in_array(post('kind'), ['OTA', 'SITE', 'MANUAL'], true) ? post('kind') : 'OTA';
    $enabled = post('enabled') === '1' ? 1 : 0;
    $pushUrl = mb_substr(post('push_url'), 0, 255);
    $notes = mb_substr(post('notes'), 0, 255);
    $apiKey = post('api_key');
    $locationId = post_int('location_id') > 0 ? post_int('location_id') : null;

    if ($pushUrl !== '' && !is_public_https_url($pushUrl)) {
        flash('error', 'Адрес выгрузки должен быть публичным https-адресом.');
        redirect('/channels');
    }
    if ($code === '' || $name === '') {
        flash('error', 'Укажите код и название канала.');
        redirect('/channels');
    }

    try {
        if ($id > 0) {
            db()->prepare('UPDATE channels SET code=?, name=?, kind=?, enabled=?, push_url=?, notes=?, location_id=? WHERE id=?')
                ->execute([$code, $name, $kind, $enabled, $pushUrl, $notes, $locationId, $id]);
            if ($apiKey !== '') {
                db()->prepare('UPDATE channels SET api_key_hash=? WHERE id=?')
                    ->execute([password_hash($apiKey, PASSWORD_DEFAULT), $id]);
            }
        } else {
            db()->prepare('INSERT INTO channels (code, name, kind, enabled, api_key_hash, push_url, notes, location_id) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$code, $name, $kind, $enabled,
                    $apiKey !== '' ? password_hash($apiKey, PASSWORD_DEFAULT) : '', $pushUrl, $notes, $locationId]);
        }
        flash('success', 'Канал сохранён.');
    } catch (PDOException $e) {
        flash('error', 'Код канала уже используется.');
    }
    redirect('/channels');
}

/**
 * Выпуск нового ключа канала. Ключ показывается один раз, в базе хранится хеш.
 */
function action_channel_key(): void
{
    $id = post_int('id');
    if ($id <= 0) {
        flash('error', 'Канал не найден.');
        redirect('/channels');
    }
    $key = 'ch_' . bin2hex(random_bytes(16));
    db()->prepare('UPDATE channels SET api_key_hash = ? WHERE id = ?')
        ->execute([password_hash($key, PASSWORD_DEFAULT), $id]);
    flash('success', 'Новый ключ канала (сохраните его, больше не покажем): ' . $key);
    redirect('/channels');
}

/** Добавить в список каналы из справочника (Суточно, Островок, Kurortix, Яндекс, Bronevik, Ozon, M-Bron). */
function action_channel_seed(): void
{
    $locationId = post_int('location_id') > 0 ? post_int('location_id') : null;
    $added = channel_seed_catalog($locationId);
    flash($added > 0 ? 'success' : 'info',
        $added > 0 ? 'Добавлено каналов: ' . $added . '.' : 'Все каналы справочника уже есть в списке.');
    redirect('/channels');
}

/** Настройки канала продаж: ID объекта, статус брони, метка источника, тип цены, наценка. */
function action_channel_settings(): void
{
    $id = post_int('id');
    if ($id <= 0) {
        flash('error', 'Канал не найден.');
        redirect('/channels');
    }
    channel_settings_save($id, [
        'external_hotel_id' => post('external_hotel_id'),
        'sync_status' => post('sync_status'),
        'booking_label' => post('booking_label'),
        'price_type' => post('price_type'),
        'markup_percent' => post_float('markup_percent'),
        'notes' => post('notes'),
    ]);
    channel_log_add($id, 'settings', 'OK', 'Сохранены настройки канала');
    audit_write(['scope' => 'channel', 'action' => 'settings', 'entity_id' => $id, 'new_value' => post('external_hotel_id')]);
    flash('success', 'Настройки канала сохранены.');
    redirect('/channels#ch' . $id);
}

function action_channel_room_save(): void
{
    $channelId = post_int('channel_id');
    $id = post_int('id');
    try {
        channel_room_save($id, $channelId, [
            'external_id' => post('external_id'),
            'external_name' => post('external_name'),
            'room_type_id' => post_int('room_type_id'),
            'markup_percent' => post_float('markup_percent'),
            'active' => post('active') === '1',
        ]);
        channel_log_add($channelId, 'room_map', 'OK', $id > 0 ? 'Сопоставление номера изменено' : 'Добавлено сопоставление номера');
        flash('success', 'Номер канала сохранён.');
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect('/channels#ch' . $channelId);
}

function action_channel_room_delete(): void
{
    $id = post_int('id');
    $channelId = post_int('channel_id');
    if ($id > 0) {
        channel_room_delete($id);
        channel_log_add($channelId, 'room_map', 'OK', 'Сопоставление номера удалено');
        flash('success', 'Сопоставление номера удалено.');
    }
    redirect('/channels#ch' . $channelId);
}

function action_channel_rate_save(): void
{
    $channelId = post_int('channel_id');
    $id = post_int('id');
    try {
        channel_rate_save($id, $channelId, [
            'external_id' => post('external_id'),
            'external_name' => post('external_name'),
            'room_type_id' => post_int('room_type_id'),
            'price_type' => post('price_type'),
            'markup_percent' => post_float('markup_percent'),
            'active' => post('active') === '1',
        ]);
        channel_log_add($channelId, 'rate_map', 'OK', $id > 0 ? 'Сопоставление тарифа изменено' : 'Добавлено сопоставление тарифа');
        flash('success', 'Тариф канала сохранён.');
    } catch (Throwable $e) {
        flash('error', $e->getMessage());
    }
    redirect('/channels#ch' . $channelId);
}

function action_channel_rate_delete(): void
{
    $id = post_int('id');
    $channelId = post_int('channel_id');
    if ($id > 0) {
        channel_rate_delete($id);
        channel_log_add($channelId, 'rate_map', 'OK', 'Сопоставление тарифа удалено');
        flash('success', 'Сопоставление тарифа удалено.');
    }
    redirect('/channels#ch' . $channelId);
}

/** Кнопки «Обновить номера», «Обновить тарифы», «Обновить доступность и цены». */
function action_channel_refresh(): void
{
    $id = post_int('id');
    $action = in_array(post('action'), ['rooms', 'rates', 'availability'], true) ? post('action') : 'availability';
    $res = channel_refresh($id, $action);
    flash($res['ok'] ? 'success' : 'error', $res['message']);
    redirect('/channels#ch' . $id);
}

/** Удаление неиспользуемого канала продаж. */
function action_channel_delete(): void
{
    $id = post_int('id');
    $res = channel_delete($id);
    flash($res['ok'] ? 'success' : 'error', $res['message']);
    redirect('/channels');
}

function action_settings_save(): void
{
    if (post('section') === 'payment_module') {
        payment_module_save([
            'enabled'       => post('pm_enabled') === '1',
            'methods'       => (array)($_POST['pm_methods'] ?? []),
            'onsite_days'   => post_int('pm_onsite_days'),
            'prepay_mode'   => post('pm_prepay_mode'),
            'prepay_value'  => post_float('pm_prepay_value'),
            'status_after'  => post('pm_status_after'),
            'unpaid_days'   => post_int('pm_unpaid_days'),
            'unpaid_status' => post('pm_unpaid_status'),
            'remind'        => post('pm_remind') === '1',
            'message'       => post('pm_message'),
        ]);
        flash('success', 'Настройки платёжного модуля сохранены.');
        redirect('/settings#payments');
    }

    if (post('section') === 'payments') {
        foreach (['yookassa', 'sbp'] as $code) {
            payment_provider_save($code, [
                'enabled' => post('enabled_' . $code) === '1',
                'shop_id' => post('shop_id_' . $code),
                'secret' => post('secret_' . $code),
            ]);
        }
        flash('success', 'Настройки платежей сохранены.');
        redirect('/settings');
    }

    if (post('section') === 'hotel') {
        setting_set('hotel_titles', (string)json_encode([
            'name' => mb_substr(post('hotel_name'), 0, 120),
            'tagline' => mb_substr(post('hotel_tagline'), 0, 160),
            'phone' => mb_substr(post('hotel_phone'), 0, 40),
            'email' => mb_substr(post('hotel_email'), 0, 120),
        ], JSON_UNESCAPED_UNICODE));
        flash('success', 'Данные объекта сохранены.');
        redirect('/settings');
    }

    if (post('section') === 'org') {
        $digits = static function (string $value): string {
            return (string)preg_replace('/\D+/', '', $value);
        };
        $org = [
            'org_name'         => mb_substr(trim((string)post('org_name')), 0, 255),
            'org_inn'          => $digits((string)post('org_inn')),
            'org_kpp'          => $digits((string)post('org_kpp')),
            'org_ogrn'         => $digits((string)post('org_ogrn')),
            'org_address'      => mb_substr(trim((string)post('org_address')), 0, 255),
            'org_bank'         => mb_substr(trim((string)post('org_bank')), 0, 255),
            'org_bik'          => $digits((string)post('org_bik')),
            'org_corr_account' => $digits((string)post('org_corr_account')),
            'org_account'      => $digits((string)post('org_account')),
            'org_phone'        => mb_substr(trim((string)post('org_phone')), 0, 40),
            'org_email'        => mb_substr(trim((string)post('org_email')), 0, 120),
        ];
        $errors = [];
        if ($org['org_inn'] !== '' && !in_array(mb_strlen($org['org_inn']), [10, 12], true)) {
            $errors[] = 'ИНН должен содержать 10 или 12 цифр.';
        }
        if ($org['org_kpp'] !== '' && mb_strlen($org['org_kpp']) !== 9) {
            $errors[] = 'КПП должен содержать 9 цифр.';
        }
        if ($org['org_bik'] !== '' && mb_strlen($org['org_bik']) !== 9) {
            $errors[] = 'БИК должен содержать 9 цифр.';
        }
        if ($org['org_corr_account'] !== '' && mb_strlen($org['org_corr_account']) !== 20) {
            $errors[] = 'Корр. счёт должен содержать 20 цифр.';
        }
        if ($org['org_account'] !== '' && mb_strlen($org['org_account']) !== 20) {
            $errors[] = 'Расчётный счёт должен содержать 20 цифр.';
        }
        if ($errors) {
            flash('error', implode(' ', $errors));
            redirect('/settings#org');
        }
        foreach ($org as $key => $value) {
            setting_set($key, $value);
        }
        flash('success', 'Реквизиты организации сохранены.');
        redirect('/settings#org');
    }

    if (post('section') === 'b24') {
        $webhook = mb_substr(trim((string)post('b24_webhook')), 0, 255);
        if ($webhook !== '' && !is_public_https_url($webhook)) {
            flash('error', 'Вебхук Битрикс24 должен быть публичным https-адресом вида https://портал.bitrix24.ru/rest/1/ключ.');
            redirect('/settings');
        }
        $mode = post('b24_mode') === 'lead' ? 'lead' : 'deal';
        $prev = json_decode((string)setting_get('b24', '{}'), true);
        $appToken = mb_substr(trim((string)post('b24_app_token')), 0, 64);
        if ($appToken === '' && is_array($prev)) {
            $appToken = (string)($prev['app_token'] ?? '');
        }
        setting_set('b24', (string)json_encode([
            'enabled'   => post('b24_enabled') === '1',
            'webhook'   => $webhook,
            'mode'      => $mode,
            'app_token' => $appToken,
        ], JSON_UNESCAPED_UNICODE));
        flash('success', 'Настройки интеграции с Битрикс24 сохранены.');
        redirect('/settings');
    }

    if (post('section') === 'roistat') {
        $webhook = mb_substr(post('roistat_webhook'), 0, 255);
        if ($webhook !== '' && !is_public_https_url($webhook)) {
            flash('error', 'Адрес вебхука Roistat должен быть публичным https-адресом.');
            redirect('/settings');
        }
        setting_set('roistat', (string)json_encode([
            'enabled' => post('roistat_enabled') === '1',
            'webhook' => $webhook,
            'project' => mb_substr(post('roistat_project'), 0, 32),
        ], JSON_UNESCAPED_UNICODE));
        flash('success', 'Настройки Roistat сохранены.');
        redirect('/settings');
    }

    if (post('section') === 'embed') {
        $domains = mb_substr(post('embed_domains'), 0, 2000);
        setting_set('embed', (string)json_encode([
            'enabled' => post('embed_enabled') === '1',
            'domains' => $domains,
        ], JSON_UNESCAPED_UNICODE));
        if (setting_get('embed_secret', '') === '') {
            embed_secret();
        }
        flash('success', 'Настройки встраивания сохранены.');
        redirect('/settings');
    }

    if (post('section') === 'mail') {
        $prev = mail_config();
        $password = (string)post('mail_password');
        if ($password === '') {
            $password = (string)($prev['password'] ?? '');
        }
        $events = [];
        $templates = [];
        foreach (array_keys(notify_event_list()) as $ev) {
            $events[$ev] = [
                'guest' => post('ev_' . $ev . '_guest') === '1',
                'admin' => post('ev_' . $ev . '_admin') === '1',
            ];
            foreach (['guest', 'admin'] as $aud) {
                $subject = trim((string)post('tpl_' . $ev . '_' . $aud . '_subject'));
                $body = trim((string)post('tpl_' . $ev . '_' . $aud . '_body'));
                if ($subject !== '' || $body !== '') {
                    $templates[$ev][$aud] = ['subject' => $subject, 'body' => $body];
                }
            }
        }
        setting_set('mail', (string)json_encode([
            'enabled'     => post('mail_enabled') === '1',
            'host'        => mb_substr(trim((string)post('mail_host')), 0, 190),
            'port'        => max(1, min(65535, post_int('mail_port', 465))),
            'secure'      => in_array(post('mail_secure'), ['ssl', 'tls', 'none'], true) ? post('mail_secure') : 'ssl',
            'username'    => mb_substr(trim((string)post('mail_username')), 0, 190),
            'password'    => $password,
            'from_email'  => mb_substr(trim((string)post('mail_from_email')), 0, 190),
            'from_name'   => mb_substr(trim((string)post('mail_from_name')), 0, 120),
            'admin_email' => mb_substr(trim((string)post('mail_admin_email')), 0, 190),
            'events'      => $events,
            'templates'   => $templates,
        ], JSON_UNESCAPED_UNICODE));
        flash('success', 'Настройки почты сохранены.');
        redirect('/settings');
    }

    if (post('section') === 'one_c') {
        $url = trim((string)post('one_c_url'));
        if ($url !== '' && !is_public_https_url($url)) {
            flash('error', 'Адрес 1С должен быть публичным https-адресом.');
            redirect('/settings');
        }
        setting_set('one_c', (string)json_encode([
            'enabled' => post('one_c_enabled') === '1',
            'url'     => $url,
            'token'   => mb_substr(trim((string)post('one_c_token')), 0, 255),
            'timeout' => max(3, min(60, post_int('one_c_timeout', 15))),
        ], JSON_UNESCAPED_UNICODE));
        flash('success', 'Настройки обмена с 1С сохранены.');
        redirect('/settings');
    }

    redirect('/settings');
}

/**
 * Проверка связи с порталом Битрикс24 из настроек.
 */
function action_settings_b24_test(): void
{
    if (!b24_crm_ready()) {
        flash('error', 'Включите интеграцию и укажите входящий вебхук — затем повторите проверку.');
        redirect('/settings');
    }
    $p = b24_profile();
    if ($p['ok']) {
        flash('success', 'Связь с порталом есть: ' . ($p['portal'] !== '' ? $p['portal'] : 'домен не определён')
            . ($p['user'] !== '' ? ', пользователь ключа: ' . $p['user'] : '') . '.');
    } else {
        flash('error', 'Портал не ответил: ' . $p['error']);
    }
    redirect('/settings');
}

function action_mail_test(): void
{
    $locId = post_int('loc') ?: mail_first_configured_location();
    $cfg = mail_config($locId > 0 ? $locId : null);
    $to = trim((string)post('to'));
    if ($to === '') {
        $to = (string)($cfg['admin_email'] ?? '');
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        flash('error', 'Укажите корректный адрес для проверки.');
        redirect('/settings');
    }
    if (empty($cfg['enabled'])) {
        flash('error', 'Почта этой локации выключена: отметьте «отправка писем включена» в настройках локации.');
        redirect('/settings');
    }
    $hotel = (string)($GLOBALS['APP_CONFIG']['info']['hotel_name'] ?? 'Отель');
    if ($locId > 0) {
        $titles = json_decode((string)(setting_eff('hotel_titles', $locId)['value'] ?? '{}'), true);
        if (!empty($titles['name'])) {
            $hotel = (string)$titles['name'];
        }
    }
    $res = mail_send($cfg, $to, 'Проверка почты — ' . $hotel,
        "Это тестовое письмо из системы бронирования.\n\nЕсли вы его получили — SMTP настроен верно.\n\n" . date('d.m.Y H:i'));
    if ($res['ok']) {
        flash('success', 'Тестовое письмо отправлено на ' . $to . ' через ' . (string)$cfg['host'] . '. Проверьте ящик и папку «Спам».');
    } else {
        flash('error', 'Письмо не ушло: ' . $res['error']);
    }
    redirect('/settings');
}

function action_one_c_test(): void
{
    $cfg = one_c_config();
    if (empty($cfg['enabled']) || (string)$cfg['url'] === '') {
        flash('error', 'Сначала включите обмен и укажите адрес 1С.');
        redirect('/settings');
    }
    $payload = (string)json_encode([
        'event'   => 'test',
        'message' => 'Проверка связи из системы бронирования',
        'sent_at' => date('c'),
    ], JSON_UNESCAPED_UNICODE);
    $headers = ['Content-Type: application/json'];
    if ((string)$cfg['token'] !== '') {
        $headers[] = 'X-Api-Key: ' . $cfg['token'];
        $headers[] = 'Authorization: Bearer ' . $cfg['token'];
    }
    $res = http_request('POST', (string)$cfg['url'], $headers, $payload, (int)$cfg['timeout']);
    if ($res['status'] >= 200 && $res['status'] < 300) {
        flash('success', '1С ответила кодом ' . $res['status'] . ' — связь есть.');
    } else {
        flash('error', '1С не ответила: ' . ($res['error'] !== '' ? $res['error'] : 'HTTP ' . $res['status']));
    }
    redirect('/settings');
}

/**
 * Выпуск ключей API бронирования. Ключи показываются один раз, в базе — хеши.
 */
function action_api_keys(): void
{
    $key = bin2hex(random_bytes(16));
    $secret = bin2hex(random_bytes(12));
    setting_set('api_key_hash', password_hash($key, PASSWORD_DEFAULT));
    setting_set('api_secret_hash', password_hash($secret, PASSWORD_DEFAULT));
    setting_set('api_key_issued_at', date('c'));
    flash('success', 'Ключ API: ' . $key . ' · секретный ключ: ' . $secret
        . ' — сохраните, повторно они не показываются.');
    redirect('/settings');
}
