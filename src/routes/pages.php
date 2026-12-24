<?php
declare(strict_types=1);

function page_login(): void
{
    if (!local_login_allowed()) {
        http_response_code(404);
        view('notfound', [], 'plain');
        return;
    }
    if (current_user() && !(current_user()['anonymous'] ?? false)) {
        redirect('/');
    }
    view('login', ['error' => null], 'plain');
}

function page_home(): void
{
    $role = user_role();
    if (in_array($role, ['FRONTDESK', 'MANAGER'], true)) {
        redirect('/grid');
    }
    if ($role === 'ACCOUNTING') {
        redirect('/reports');
    }
    page_dashboard();
}

function page_dashboard(): void
{
    $pdo = db();
    $today = date('Y-m-d');

    // Ограничение направлениями сотрудника: список доступных номеров.
    $scope = user_direction_ids();
    $roomScope = '';
    if ($scope !== null) {
        $ids = [];
        foreach (rooms_all(false) as $r) {
            if (in_array((int)($r['direction_id'] ?? 0), $scope, true)) {
                $ids[] = (int)$r['id'];
            }
        }
        $roomScope = ' AND b.room_id IN (' . implode(',', $ids ?: [0]) . ')';
    }

    $locationSel = q_int('location', 0) > 0 ? q_int('location') : null;
    if ($locationSel !== null) {
        $locDirs = array_map('intval', array_column(
            db()->query('SELECT id FROM directions WHERE location_id = ' . (int)$locationSel)->fetchAll(),
            'id'
        ));
        $locRooms = [];
        foreach (rooms_all(false) as $r) {
            if (in_array((int)($r['direction_id'] ?? 0), $locDirs, true)) {
                $locRooms[] = (int)$r['id'];
            }
        }
        $roomScope .= ' AND b.room_id IN (' . implode(',', $locRooms ?: [0]) . ')';
    }

    booking_autoclose();

    $arrivals = $pdo->prepare("SELECT b.*, r.name AS room_name, t.name AS type_name, g.last_name, g.first_name, g.phone
        FROM bookings b JOIN rooms r ON r.id = b.room_id JOIN room_types t ON t.id = b.room_type_id
        LEFT JOIN guests g ON g.id = b.guest_id
        WHERE b.date_in = ? AND b.status IN ('PENDING','CONFIRMED')" . $roomScope . " ORDER BY r.sort");
    $arrivals->execute([$today]);

    $departures = $pdo->prepare("SELECT b.*, r.name AS room_name, g.last_name, g.first_name
        FROM bookings b JOIN rooms r ON r.id = b.room_id LEFT JOIN guests g ON g.id = b.guest_id
        WHERE b.date_out = ? AND b.status IN ('CHECKIN','CONFIRMED')" . $roomScope . " ORDER BY r.sort");
    $departures->execute([$today]);

    $inHouse = $pdo->prepare("SELECT b.*, r.name AS room_name, g.last_name, g.first_name, g.phone
        FROM bookings b JOIN rooms r ON r.id = b.room_id LEFT JOIN guests g ON g.id = b.guest_id
        WHERE b.date_in <= ? AND b.date_out > ? AND b.status IN ('CHECKIN', 'CONFIRMED')" . $roomScope . "
        ORDER BY r.sort");
    $inHouse->execute([$today, $today]);

    if ($scope === null) {
        $roomsTotal = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status = 'ACTIVE'")->fetchColumn();
    } else {
        $roomsTotal = 0;
        foreach (rooms_all(true) as $r) {
            if (in_array((int)($r['direction_id'] ?? 0), $scope, true)) {
                $roomsTotal++;
            }
        }
    }
    $occupiedToday = (int)$pdo->query("SELECT COUNT(*) FROM bookings b WHERE b.status IN ('CONFIRMED','CHECKIN')
        AND b.date_in <= CURDATE() AND b.date_out > CURDATE()" . $roomScope)->fetchColumn();
    $occupancy = $roomsTotal > 0 ? round($occupiedToday / $roomsTotal * 100) : 0;

    $monthFrom = date('Y-m-01');
    $monthTo = date('Y-m-01', strtotime('+1 month'));
    $monthStats = report_stats($monthFrom, $monthTo, null, null, $scope);

    $recentLimit = max(5, min(100, q_int('recent', 10)));
    $recent = $pdo->query("SELECT b.*, r.name AS room_name, g.last_name, g.first_name
        FROM bookings b JOIN rooms r ON r.id = b.room_id LEFT JOIN guests g ON g.id = b.guest_id
        WHERE 1 = 1" . $roomScope . " ORDER BY b.id DESC LIMIT " . $recentLimit)->fetchAll();

    view('dashboard', [
        'arrivals' => $arrivals->fetchAll(),
        'departures' => $departures->fetchAll(),
        'inHouse' => $inHouse->fetchAll(),
        'roomsTotal' => $roomsTotal,
        'occupiedToday' => $occupiedToday,
        'occupancy' => $occupancy,
        'monthStats' => $monthStats,
        'recent' => $recent,
        'recentLimit' => $recentLimit,
        'today' => $today,
        'locations' => locations_available(),
        'locationSel' => $locationSel,
    ]);
}

/**
 * Данные часовой сетки: строки — номера с почасовкой, столбцы — часы дня.
 */
function grid_hour_data(array $rooms, string $date): array
{
    $hourlyRooms = array_values(array_filter($rooms, static fn(array $r): bool => (int)($r['hourly_enabled'] ?? 0) === 1));
    $busy = hour_busy_for($date);

    $minFrom = null;
    $maxTo = null;
    foreach ($hourlyRooms as $r) {
        if (!hourly_allowed_on($r, $date)) {
            continue;
        }
        $a = time_to_min((string)$r['hourly_from']);
        $b = time_to_min((string)$r['hourly_to']);
        $minFrom = $minFrom === null ? $a : min($minFrom, $a);
        $maxTo = $maxTo === null ? $b : max($maxTo, $b);
    }
    $minFrom = $minFrom ?? 480;
    $maxTo = $maxTo ?? 1320;

    $startH = (int)floor($minFrom / 60);
    $endH = (int)ceil($maxTo / 60);
    $hours = [];
    for ($h = $startH; $h < $endH; $h++) {
        $hours[] = $h;
    }

    $rows = [];
    foreach ($hourlyRooms as $r) {
        $rid = (int)$r['id'];
        $allowed = hourly_allowed_on($r, $date);
        $a = time_to_min((string)$r['hourly_from']);
        $b = time_to_min((string)$r['hourly_to']);
        $block = max(60, ((int)($r['hourly_block_hours'] ?? 2)) * 60);

        $intervals = [];
        foreach (($busy[$rid] ?? []) as $iv) {
            $e = (string)$iv['e'] === '24:00' ? 1440 : time_to_min((string)$iv['e']);
            $intervals[] = [
                's'      => time_to_min((string)$iv['s']),
                'e'      => $e,
                'status' => (string)$iv['status'],
                'id'     => (int)$iv['id'],
                'from'   => (string)$iv['s'],
                'to'     => (string)$iv['e'],
            ];
        }

        $cells = [];
        foreach ($hours as $h) {
            $s = $h * 60;
            $e = $s + 60;
            $cell = ['state' => 'off', 'label' => '', 'booking' => 0, 'from' => '', 'to' => ''];
            if ($allowed && $e > $a && $s < $b) {
                $overlap = 0;
                $hit = null;
                foreach ($intervals as $iv) {
                    $ov = max(0, min($e, $iv['e']) - max($s, $iv['s']));
                    if ($ov > $overlap) {
                        $overlap = $ov;
                        $hit = $iv;
                    }
                }
                if ($hit !== null && $overlap > 0) {
                    $cell['state'] = ($overlap >= 60 ? 'st-' : 'part-') . $hit['status'];
                    $cell['booking'] = $hit['id'];
                    $cell['label'] = $hit['from'] . '–' . $hit['to'];
                } else {
                    $cell['state'] = 'free';
                    $cell['from'] = sprintf('%02d:00', $h);
                    $cell['to'] = min_to_time(min($s + $block, $b));
                }
            }
            $cells[] = $cell;
        }
        $rows[] = ['room' => $r, 'cells' => $cells, 'allowed' => $allowed];
    }

    return ['rows' => $rows, 'hours' => $hours, 'date' => $date];
}

function page_grid(): void
{
    $from = valid_date(q('from')) ?? date('Y-m-d');
    $days = max(3, min(45, q_int('days', 14)));
    $to = date('Y-m-d', strtotime($from . ' +' . $days . ' days'));

    $mode = q('mode') === 'hour' ? 'hour' : 'day';
    $hourDate = valid_date(q('date')) ?? $from;

    $locationSel = q_int('location', 0) > 0 ? q_int('location') : null;
    $directionSel = q_int('direction', 0) > 0 ? q_int('direction') : null;
    $scope = scope_directions($directionSel);
    $rooms = array_values(array_filter(
        rooms_all(true, $locationSel, $directionSel),
        static fn(array $r): bool => $scope === null || in_array((int)($r['direction_id'] ?? 0), $scope, true)
    ));
    $busy = busy_map($from, $to);

    $types = [];
    foreach ($rooms as $room) {
        $types[(int)$room['room_type_id']] = $room['type_name'];
    }
    $rates = [];
    foreach (array_keys($types) as $typeId) {
        $rates[$typeId] = rates_for_stay($typeId, $from, $to);
    }

    $dates = date_range($from, $to);

    $today = date('Y-m-d');
    $roomIds = array_map(static fn(array $r): int => (int)$r['id'], $rooms);
    $stats = ['arrivals' => 0, 'departures' => 0, 'inhouse' => 0, 'occupied' => 0, 'free' => 0];
    if ($roomIds !== []) {
        $in = implode(',', $roomIds);
        $one = static fn(string $sql): int => (int)db()->query($sql)->fetchColumn();
        $stats['arrivals'] = $one("SELECT COUNT(*) FROM bookings WHERE date_in = '$today' AND room_id IN ($in) AND status NOT IN ('CANCELLED','NOSHOW')");
        $stats['departures'] = $one("SELECT COUNT(*) FROM bookings WHERE date_out = '$today' AND room_id IN ($in) AND status NOT IN ('CANCELLED','NOSHOW')");
        $stats['inhouse'] = $one("SELECT COUNT(*) FROM bookings WHERE date_in <= '$today' AND date_out > '$today' AND room_id IN ($in) AND status = 'CHECKIN'");
        $stats['occupied'] = $one("SELECT COUNT(DISTINCT room_id) FROM bookings WHERE date_in <= '$today' AND date_out > '$today' AND room_id IN ($in) AND status IN ('PENDING','AWAITING','CONFIRMED','CHECKIN')");
        $stats['free'] = max(0, count($roomIds) - $stats['occupied']);
    }

    view('grid', [
        'from' => $from,
        'to' => $to,
        'days' => $days,
        'dates' => $dates,
        'rooms' => $rooms,
        'busy' => $busy,
        'types' => $types,
        'rates' => $rates,
        'today' => date('Y-m-d'),
        'locations' => locations_available(),
        'directions' => directions_available($locationSel),
        'locationSel' => $locationSel,
        'directionSel' => $directionSel,
        'mode' => $mode,
        'hourDate' => $hourDate,
        'hour' => $mode === 'hour' ? grid_hour_data($rooms, $hourDate) : null,
        'stats' => $stats,
    ]);
}

function page_bookings(): void
{
    // Неоплаченные брони отменяются по сроку из настроек платёжного модуля.
    payment_expire_unpaid();
    // Режим периода: ручные даты важнее, иначе «сегодня/неделя/месяц/все».
    $hasManualDates = valid_date(q('from')) !== null || valid_date(q('to')) !== null;
    $period = $hasManualDates
        ? ''
        : (in_array(q('period'), ['all', 'today', 'week', 'month'], true) ? q('period') : 'today');
    $filters = [
        'from' => valid_date(q('from')) ?? '',
        'to' => valid_date(q('to')) ?? '',
        'period' => $period,
        'status' => q('status'),
        'q' => q('q'),
        'location' => q_int('location', 0) > 0 ? q_int('location') : null,
        'direction' => q_int('direction', 0) > 0 ? q_int('direction') : null,
        'event' => in_array(q('event'), ['arrival', 'departure', 'stay'], true) ? q('event') : '',
        'sort' => q('sort'),
        'dir' => q('dir') === 'asc' ? 'asc' : 'desc',
        'scope' => scope_directions(q_int('direction', 0) > 0 ? q_int('direction') : null),
    ];
    $params = pagination_params();
    $total = bookings_count($filters);
    $pager = pagination_state($total, $params['page'], $params['per']);
    $list = bookings_search($filters, $pager['per'], $pager['offset']);
    $sum = bookings_sum($filters);
    view('bookings', [
        'list' => $list,
        'filters' => $filters,
        'sum' => $sum,
        'pager' => $pager,
        'locations' => locations_available(),
        'directions' => directions_available($filters['location']),
    ]);
}

function page_booking_new(): void
{
    $dateIn = valid_date(q('in')) ?? date('Y-m-d');
    $dateOut = valid_date(q('out')) ?? date('Y-m-d', strtotime($dateIn . ' +2 days'));
    $guests = max(1, q_int('guests', 2));
    $kind = q('kind') === 'hour' ? 'HOUR' : 'NIGHT';
    $preselectedRoom = q_int('room');

    $locations = locations_available();
    $roomLocations = room_location_map();

    // Место бронирования: из адреса, из выбранного номера или единственное доступное.
    $locationId = q_int('location');
    if ($locationId <= 0 && $preselectedRoom > 0) {
        $locationId = (int)($roomLocations[$preselectedRoom] ?? 0);
    }
    if ($locationId <= 0 && count($locations) === 1) {
        $locationId = (int)$locations[0]['id'];
    }
    $allowedLocations = array_map(static fn(array $l): int => (int)$l['id'], $locations);
    if ($locationId > 0 && !in_array($locationId, $allowedLocations, true)) {
        $locationId = 0;
    }

    // Бронь в конкретном номере однозначно задаёт место — экран выбора не нужен.
    if ($preselectedRoom > 0) {
        $roomLocation = (int)($roomLocations[$preselectedRoom] ?? 0);
        if ($roomLocation > 0) {
            $locationId = $roomLocation;
        }
    }

    // Несколько объектов и место не выбрано — сначала спрашиваем, где бронируем.
    if ($locationId <= 0 && $preselectedRoom <= 0 && count($locations) > 1) {
        $places = [];
        foreach ($locations as $loc) {
            $locId = (int)$loc['id'];
            $locRooms = array_filter(rooms_in_scope(rooms_all(true)), static function (array $room) use ($roomLocations, $locId): bool {
                return (int)($roomLocations[(int)$room['id']] ?? 0) === $locId;
            });
            $free = 0;
            foreach ($locRooms as $room) {
                if ((int)$room['capacity_adults'] >= $guests
                    && room_is_free((int)$room['id'], $dateIn, $dateOut)) {
                    $free++;
                }
            }
            $places[] = [
                'id' => $locId,
                'name' => (string)$loc['name'],
                'code' => (string)($loc['code'] ?? ''),
                'rooms' => count($locRooms),
                'free' => $free,
            ];
        }
        view('booking_place', [
            'title' => 'Где бронируем',
            'dateIn' => $dateIn,
            'dateOut' => $dateOut,
            'guests' => $guests,
            'kind' => $kind,
            'places' => $places,
        ]);
        return;
    }

    $rooms = rooms_in_scope(rooms_all(true));
    if ($locationId > 0) {
        $rooms = array_values(array_filter($rooms, static function (array $room) use ($roomLocations, $locationId): bool {
            return (int)($roomLocations[(int)$room['id']] ?? 0) === $locationId;
        }));
    }
    $placeName = '';
    foreach ($locations as $loc) {
        if ((int)$loc['id'] === $locationId) {
            $placeName = (string)$loc['name'];
        }
    }
    $available = [];
    foreach ($rooms as $room) {
        if ((int)$room['capacity_adults'] < $guests) {
            continue;
        }
        if (room_is_free((int)$room['id'], $dateIn, $dateOut)) {
            $available[] = $room;
        }
    }

    $totals = [];
    foreach ($rooms as $room) {
        $typeId = (int)$room['room_type_id'];
        if (!isset($totals[$typeId])) {
            $totals[$typeId] = stay_total($typeId, $dateIn, $dateOut);
        }
    }

    $hourlyRooms = [];
    foreach ($rooms as $room) {
        if ((int)$room['hourly_enabled'] === 1) {
            $hourlyRooms[] = $room;
        }
    }

    view('booking_new', [
        'dateIn' => $dateIn,
        'dateOut' => $dateOut,
        'guests' => $guests,
        'available' => $available,
        'totals' => $totals,
        'tariffs' => tariffs_all(null, true),
        'hourlyRooms' => $hourlyRooms,
        'kind' => $kind,
        'preselectedRoom' => $preselectedRoom,
        'companies' => companies_all(),
        'locations' => $locations,
        'locationId' => $locationId,
        'placeName' => $placeName,
        'guestsEnabled' => $locationId > 0 && place_requires_guest_details($locationId),
    ]);
}

function page_booking(int $id): void
{
    $booking = booking_guard($id);
    $payments = payments_for_booking($id);
    $stmt = db()->prepare('SELECT * FROM booking_log WHERE booking_id = ? ORDER BY id DESC LIMIT 60');
    $stmt->execute([$id]);
    $log = $stmt->fetchAll();
    $intents = db()->prepare('SELECT * FROM payment_intents WHERE booking_id = ? ORDER BY id DESC');
    $intents->execute([$id]);

    view('booking', [
        'b' => $booking,
        'payments' => $payments,
        'log' => $log,
        'intents' => $intents->fetchAll(),
        'paid' => booking_paid($id),
        'servicesAvail' => services_for_type((int)(db()->query('SELECT room_type_id FROM rooms WHERE id = ' . (int)$booking['room_id'])->fetchColumn() ?: 0)),
        'bServices' => booking_services_all($id),
        'servicesSum' => booking_services_total($id),
        'providers' => payment_providers(),
        'nights' => nights_between((string)$booking['date_in'], (string)$booking['date_out']),
        'profile' => object_profile_for_room((int)$booking['room_id']),
        'companies' => companies_all(),
    ]);
}

function page_booking_edit(int $id): void
{
    $booking = booking_guard($id);
    view('booking_edit', [
        'b' => $booking,
        'rooms' => rooms_in_scope(rooms_all(true)),
        'guests' => guests_search('', 200),
    ]);
}

function page_guests(): void
{
    $search = q('q');
    $locationSel = q_int('location', 0) > 0 ? q_int('location') : null;
    $params = pagination_params();
    $total = guests_count($search, $locationSel);
    $pager = pagination_state($total, $params['page'], $params['per']);
    $list = guests_search($search, $pager['per'], $locationSel, $pager['offset']);
    view('guests', [
        'list' => $list,
        'stats' => guest_booking_stats(array_column($list, 'id')),
        'search' => $search,
        'locations' => locations_available(),
        'locationSel' => $locationSel,
        'pager' => $pager,
    ]);
}

function page_guest(int $id): void
{
    $guest = guest_get($id);
    if (!$guest) {
        http_response_code(404);
        view('notfound', [], 'plain');
        return;
    }
    view('guest', [
        'g' => $guest,
        'bookings' => guest_bookings_in_scope($id),
    ]);
}

/**
 * Экран подтверждения ручного объединения клиентов.
 */
function page_guests_merge(): void
{
    require_perm('booking.edit');
    $ids = [];
    $rawIds = $_GET['ids'] ?? '';
    $list = is_array($rawIds) ? $rawIds : explode(',', (string)$rawIds);
    foreach ($list as $part) {
        $id = (int)trim((string)$part);
        if ($id > 0) {
            $ids[$id] = true;
        }
    }
    $ids = array_keys($ids);
    if (count($ids) < 2) {
        flash('error', 'Для объединения отметьте минимум две карточки.');
        redirect('/guests');
    }
    $guests = [];
    foreach ($ids as $id) {
        $guest = guest_get($id);
        if ($guest) {
            $guests[$id] = $guest;
        }
    }
    if (count($guests) < 2) {
        flash('error', 'Не удалось найти выбранные карточки.');
        redirect('/guests');
    }
    $stats = [];
    foreach (array_keys($guests) as $id) {
        $stats[$id] = [
            'bookings' => (int)db()->query('SELECT COUNT(*) FROM bookings WHERE guest_id = ' . (int)$id)->fetchColumn(),
            'groups'   => (int)db()->query('SELECT COUNT(*) FROM booking_groups WHERE guest_id = ' . (int)$id)->fetchColumn(),
            'paid'     => (float)db()->query("SELECT COALESCE(SUM(p.amount), 0) FROM payments p
                JOIN bookings b ON b.id = p.booking_id WHERE b.guest_id = " . (int)$id . " AND p.status = 'PAID'")
                ->fetchColumn(),
        ];
    }
    // По умолчанию основной становится карточка с наибольшим числом броней,
    // при равенстве — самая ранняя.
    $keep = (int)array_key_first($guests);
    foreach ($stats as $id => $stat) {
        $current = $stats[$keep];
        if ($stat['bookings'] > $current['bookings']
            || ($stat['bookings'] === $current['bookings'] && (int)$id < $keep)) {
            $keep = (int)$id;
        }
    }
    $requested = q_int('keep', 0);
    if ($requested > 0 && isset($guests[$requested])) {
        $keep = $requested;
    }
    view('guests_merge', [
        'guests' => $guests,
        'stats'  => $stats,
        'keep'   => $keep,
        'ids'    => array_keys($guests),
    ]);
}

function page_rooms(): void
{
    $allowed = rooms_scope_direction_ids();
    $locationSel = q_int('location', 0) > 0 ? q_int('location') : null;
    if (can('rooms.edit') && function_exists('object_profile_ensure_for_location')) {
        // Гарантируем профиль для каждой локации: список в форме категории
        // не должен терять размещения, даже если стартовая синхронизация
        // ещё не отработала на существующей базе.
        foreach (locations_all() as $loc) {
            object_profile_ensure_for_location((int)$loc['id'], (string)$loc['name'], (int)$loc['active']);
        }
    }
    $objects = objects_all();
    if ($locationSel !== null) {
        $objects = array_values(array_filter($objects, static fn(array $o): bool =>
            (int)($o['location_id'] ?? 0) === $locationSel));
    }
    $objectIds = array_map(static fn(array $o): int => (int)$o['id'], $objects);

    $rooms = rooms_all(false, $locationSel);
    if ($allowed !== null) {
        $rooms = array_values(array_filter($rooms, static fn(array $r): bool =>
            in_array((int)($r['direction_id'] ?? 0), $allowed, true)));
    }
    $visibleTypeIds = array_values(array_unique(array_map(static fn(array $r): int => (int)$r['room_type_id'], $rooms)));
    $types = array_values(array_filter(room_types_all(), static function (array $t) use ($allowed, $visibleTypeIds, $objectIds): bool {
        if (!in_array((int)$t['object_id'], $objectIds, true)) {
            return false;
        }
        if ($allowed === null) {
            return true;
        }
        if (in_array((int)$t['id'], $visibleTypeIds, true)) {
            return true;
        }
        return isset($t['direction_id']) && in_array((int)$t['direction_id'], $allowed, true);
    }));
    $counts = [];
    foreach ($rooms as $r) {
        $counts[(int)$r['room_type_id']] = ($counts[(int)$r['room_type_id']] ?? 0) + 1;
    }

    // Сортировка списков кликом по заголовку столбца; без параметра — ручной порядок.
    $typeSort = q('csort') !== '' ? q('csort') : null;
    $typeDir = q('cdir') === 'desc' ? 'desc' : 'asc';
    $types = sort_rows_by($types, $typeSort, $typeDir, [
        'num'       => 'sort',
        'name'      => 'name',
        'code'      => 'code',
        'capacity'  => 'capacity_adults',
        'base'      => 'base_price',
        'weekend'   => 'weekend_price',
        'extra'     => 'extra_price',
        'rooms'     => static fn(array $t): int => (int)($counts[(int)$t['id']] ?? 0),
    ]);
    $roomSort = q('rsort') !== '' ? q('rsort') : null;
    $roomDir = q('rdir') === 'desc' ? 'desc' : 'asc';
    $rooms = sort_rows_by($rooms, $roomSort, $roomDir, [
        'num'    => 'sort',
        'name'   => 'name',
        'type'   => 'type_name',
        'floor'  => 'floor',
        'status' => 'status',
    ]);
    // Постраничный вывод: счётчики категорий считаются по всем номерам,
    // сама таблица показывает выбранный размер страницы.
    $roomsParams = pagination_params();
    $roomsPager = pagination_state(count($rooms), $roomsParams['page'], $roomsParams['per']);
    $rooms = array_slice($rooms, $roomsPager['offset'], $roomsPager['per']);

    $rules = db()->query('SELECT hr.*, r.name AS room_name, t.name AS type_name
        FROM hourly_rules hr
        LEFT JOIN rooms r ON r.id = hr.room_id
        LEFT JOIN room_types t ON t.id = hr.room_type_id
        ORDER BY hr.id DESC')->fetchAll();
    if ($allowed !== null) {
        $visibleRoomIds = array_map(static fn(array $r): int => (int)$r['id'], $rooms);
        $rules = array_values(array_filter($rules, static function (array $hr) use ($allowed, $visibleRoomIds, $visibleTypeIds): bool {
            if ((int)($hr['room_id'] ?? 0) > 0) {
                return in_array((int)$hr['room_id'], $visibleRoomIds, true);
            }
            return in_array((int)($hr['room_type_id'] ?? 0), $visibleTypeIds, true);
        }));
    }

    view('rooms', [
        'objects' => $objects,
        'locationSel' => $locationSel,
        'types' => $types,
        'rooms' => $rooms,
        'pager' => $roomsPager,
        'counts' => $counts,
        'rules' => $rules,
        'services' => services_all(true),
        'typeServices' => array_reduce(array_map(static fn(array $t): array => [(int)$t['id'], type_services_ids((int)$t['id'])], $types),
            static function (array $acc, array $pair): array { $acc[$pair[0]] = $pair[1]; return $acc; }, []),
        'amenities' => amenities_all(),
        'typeAmenities' => array_reduce(array_map(static fn(array $t): array => [(int)$t['id'], type_amenity_ids((int)$t['id'])], $types),
            static function (array $acc, array $pair): array { $acc[$pair[0]] = $pair[1]; return $acc; }, []),
        'amenityBadges' => array_reduce(array_map(static fn(array $t): array => [(int)$t['id'], amenities_for_type((int)$t['id'])], $types),
            static function (array $acc, array $pair): array { $acc[$pair[0]] = $pair[1]; return $acc; }, []),
        'amenityIcons' => amenity_icons(),
        'amenityLocationIcons' => array_reduce(
            db()->query('SELECT amenity_id, location_id, icon_file FROM amenity_location_icons')->fetchAll(),
            static function (array $acc, array $row): array {
                $acc[(int)$row['amenity_id']][(int)$row['location_id']] = (string)$row['icon_file'];
                return $acc;
            }, []),
        'locations' => locations_all(),
        'directions' => directions_all(),
        'typeSort' => $typeSort,
        'typeDir' => $typeDir,
        'roomSort' => $roomSort,
        'roomDir' => $roomDir,
    ]);
}

function page_rates(): void
{
    $locationSel = q_int('location', 0) > 0 ? q_int('location') : null;
    $objectLocation = [];
    foreach (objects_all() as $o) {
        $objectLocation[(int)$o['id']] = (int)($o['location_id'] ?? 0);
    }
    $typeLocations = [];
    foreach (room_types_all() as $t) {
        $typeLocations[(int)$t['id']] = (int)($objectLocation[(int)$t['object_id']] ?? 0);
    }
    $types = room_types_all(true);
    $stmt = db()->query('SELECT rp.*, t.name AS type_name, t.object_id AS type_object_id
        FROM rate_periods rp
        LEFT JOIN room_types t ON t.id = rp.room_type_id
        ORDER BY rp.date_from DESC, rp.priority DESC, rp.id DESC');
    $periods = $stmt->fetchAll();
    foreach ($periods as &$p) {
        // Период относится к локации категории, к своей location_id или глобален.
        $p['loc'] = (int)($p['room_type_id'] ?? 0) > 0
            ? ($objectLocation[(int)$p['type_object_id']] ?? 0)
            : (int)($p['location_id'] ?? 0);
    }
    unset($p);

    $locations = locations_available();
    if ($locationSel !== null) {
        $types = array_values(array_filter($types, static fn(array $t): bool =>
            ($objectLocation[(int)$t['object_id']] ?? 0) === $locationSel));
        // Периоды выбранной локации + глобальные (они влияют и на её цены).
        $periods = array_values(array_filter($periods, static fn(array $p): bool =>
            (int)$p['loc'] === $locationSel || ((int)($p['room_type_id'] ?? 0) === 0 && (int)$p['loc'] === 0)));
    }

    $groups = [];
    foreach ($locations as $loc) {
        $locId = (int)$loc['id'];
        if ($locationSel !== null && $locId !== $locationSel) {
            continue;
        }
        $locTypes = array_values(array_filter($types, static fn(array $t): bool =>
            ($objectLocation[(int)$t['object_id']] ?? 0) === $locId));
        $locPeriods = array_values(array_filter($periods, static fn(array $p): bool =>
            (int)$p['loc'] === $locId));
        $groups[] = ['id' => $locId, 'name' => (string)$loc['name'], 'types' => $locTypes, 'periods' => $locPeriods];
    }
    $globalPeriods = array_values(array_filter($periods, static fn(array $p): bool =>
        (int)($p['room_type_id'] ?? 0) === 0 && (int)$p['loc'] === 0));

    view('rates', [
        'periods' => $periods,
        'groups' => $groups,
        'globalPeriods' => $globalPeriods,
        'types' => $types,
        'typeLocations' => $typeLocations,
        'locations' => $locations,
        'locationSel' => $locationSel,
    ]);
}

/**
 * Занятость по дням за период. Один запрос на весь диапазон вместо COUNT(*) на каждый день.
 * $roomCond — готовое SQL-условие вида " AND room_id IN (1,2,3)" или пустая строка.
 */
function report_daily_occupancy(string $from, string $to, string $roomCond = ''): array
{
    $end = new DateTimeImmutable(date('Y-m-d', strtotime($to . ' +1 day')));
    $days = [];
    $cursor = new DateTimeImmutable($from);
    while ($cursor < $end) {
        $days[$cursor->format('Y-m-d')] = 0;
        $cursor = $cursor->modify('+1 day');
    }

    $stmt = db()->prepare("SELECT date_in, date_out FROM bookings
        WHERE status IN ('CONFIRMED','CHECKIN','CHECKOUT')
          AND date_in < ? AND date_out > ?" . $roomCond);
    $stmt->execute([$end->format('Y-m-d'), $from]);
    $periodEndTs = $end->getTimestamp();
    foreach ($stmt->fetchAll() as $row) {
        $start = max(strtotime($from), strtotime((string)$row['date_in']));
        $stop = min($periodEndTs, strtotime((string)$row['date_out']));
        for ($ts = $start; $ts < $stop; $ts += 86400) {
            $key = date('Y-m-d', $ts);
            if (isset($days[$key])) {
                $days[$key]++;
            }
        }
    }

    $out = [];
    foreach ($days as $date => $occupied) {
        $out[] = ['date' => $date, 'occupied' => $occupied];
    }
    return $out;
}

/**
 * Календарь цен категории: цена каждого дня месяца и массовая правка на выбранные дни.
 */
function page_rates_calendar(): void
{
    $types = room_types_all(true);
    $typeId = q_int('type', 0);
    if ($typeId <= 0 && $types) {
        $typeId = (int)$types[0]['id'];
    }
    // Старые ссылки вида ?month=YYYY-MM продолжают открывать тот же месяц.
    $anchor = q('date');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $anchor) && preg_match('/^\d{4}-\d{2}$/', q('month'))) {
        $anchor = q('month') . '-01';
    }
    $window = rates_calendar_window(q('view'), $anchor);
    $first = new DateTimeImmutable($window['from']);
    $last = new DateTimeImmutable($window['to']);
    // Окно включает последний день: rates_for_stay считает ночи до границы не включая её.
    $afterLast = $last->modify('+1 day')->format('Y-m-d');
    $days = [];
    $prices = [];
    $dayRates = [];
    if ($typeId > 0) {
        $prices = rates_for_stay($typeId, $window['from'], $afterLast);
        $stmt = db()->prepare('SELECT * FROM rate_periods
            WHERE room_type_id = ? AND date_from = date_to
              AND date_from >= ? AND date_from <= ?');
        $stmt->execute([$typeId, $window['from'], $window['to']]);
        foreach ($stmt->fetchAll() as $p) {
            $dayRates[(string)$p['date_from']] = $p;
        }
    }
    foreach (date_range($window['from'], $afterLast) as $d) {
        $days[] = [
            'date'  => $d,
            'dow'   => (int)(new DateTimeImmutable($d))->format('N'),
            'price' => (float)($prices[$d] ?? 0),
            'rate'  => $dayRates[$d] ?? null,
        ];
    }
    $type = null;
    foreach ($types as $t) {
        if ((int)$t['id'] === $typeId) {
            $type = $t;
            break;
        }
    }

    view('rates_calendar', [
        'types'   => $types,
        'typeId'  => $typeId,
        'type'    => $type,
        'window'  => $window,
        'days'    => $days,
    ]);
}

/**
 * Тарифы локации: список тарифов с условиями, сезонными ценами и закрытыми датами.
 */
function page_tariffs(): void
{
    $locationSel = q_int('location', 0) > 0 ? q_int('location') : null;
    $tariffs = tariffs_all($locationSel);

    $periodStmt = db()->prepare('SELECT * FROM tariff_periods WHERE tariff_id = ?
        ORDER BY date_from DESC, priority DESC, id DESC LIMIT 40');
    $closeStmt = db()->prepare('SELECT * FROM tariff_closures WHERE tariff_id = ?
        ORDER BY close_date ASC LIMIT 40');
    foreach ($tariffs as &$t) {
        $id = (int)$t['id'];
        $t['type_ids'] = tariff_type_ids($id);
        $t['conditions'] = tariff_conditions_all($id, false);
        $periodStmt->execute([$id]);
        $t['periods'] = $periodStmt->fetchAll();
        $closeStmt->execute([$id]);
        $t['closures'] = $closeStmt->fetchAll();
    }
    unset($t);

    $typeNames = [];
    foreach (room_types_all() as $rt) {
        $typeNames[(int)$rt['id']] = (string)$rt['name'];
    }
    view('tariffs', [
        'tariffs' => $tariffs,
        'types' => room_types_all(true),
        'typeNames' => $typeNames,
        'locations' => locations_available(),
        'locationSel' => $locationSel,
    ]);
}

/** Промокоды: скидка на проживание, лимит на код целиком. */
function page_promos(): void
{
    view('promos', [
        'promos' => promo_all(),
    ]);
}

/** CSV-выгрузка отчёта за период: сводка, категории, каналы, источники и занятость по дням. */
function page_reports_export(): void
{
    $from = valid_date(q('from')) ?? date('Y-m-01');
    $to = valid_date(q('to')) ?? date('Y-m-t');
    if ($to <= $from) {
        $to = date('Y-m-d', strtotime($from . ' +1 day'));
    }
    $locationSel = q_int('location', 0) > 0 ? q_int('location') : null;
    $directionSel = q_int('direction', 0) > 0 ? q_int('direction') : null;
    $scope = scope_directions($directionSel);
    $stats = report_stats($from, $to, $locationSel, $directionSel, $scope);

    $roomIds = [];
    if ($locationSel !== null || $directionSel !== null || $scope !== null) {
        foreach (rooms_all(false, $locationSel, $directionSel) as $rr) {
            if ($scope !== null && !in_array((int)($rr['direction_id'] ?? 0), $scope, true)) {
                continue;
            }
            $roomIds[] = (int)$rr['id'];
        }
    }
    $roomCond = ($locationSel !== null || $directionSel !== null || $scope !== null)
        ? ' AND room_id IN (' . implode(',', $roomIds ?: [0]) . ')'
        : '';
    $days = report_daily_occupancy($from, $to, $roomCond);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="report-' . $from . '-' . $to . '.csv"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'w');
    if ($out === false) {
        exit;
    }
    // BOM, чтобы Excel открыл кириллицу без «кракозябр»; разделитель — точка с запятой.
    fwrite($out, "\xEF\xBB\xBF");
    $line = static function (array $cells) use ($out): void {
        fputcsv($out, $cells, ';');
    };

    $line(['Отчёт', $from, $to]);
    $line(['Загрузка, %', $stats['occupancy']]);
    $line(['Продано ночей', $stats['occupied_nights']]);
    $line(['Выручка броней', $stats['revenue']]);
    $line(['Поступления', $stats['cash']]);
    $line(['ADR', $stats['adr']]);
    $line(['RevPAR', $stats['revpar']]);
    $line(['Дебиторка', $stats['debt_total']]);
    $line([]);

    $line(['Категории', 'Броней', 'Выручка']);
    foreach ($stats['by_type'] as $t) {
        $line([(string)$t['name'], (int)$t['cnt'], (float)$t['revenue']]);
    }
    $line([]);

    $line(['Каналы', 'Броней', 'Выручка']);
    foreach ($stats['channels'] as $c) {
        $line([(string)$c['name'], (int)$c['cnt'], (float)$c['revenue']]);
    }
    $line([]);

    $line(['Источники', 'Броней', 'Выручка']);
    foreach ($stats['sources'] as $s) {
        $line([(string)($GLOBALS['APP_CONFIG']['sources'][$s['source']] ?? $s['source']), (int)$s['cnt'], (float)$s['revenue']]);
    }
    $line([]);

    $line(['Дата', 'Занято номеров']);
    foreach ($days as $d) {
        $line([$d['date'], (int)$d['occupied']]);
    }

    fclose($out);
    exit;
}

function page_reports(): void
{
    $from = valid_date(q('from')) ?? date('Y-m-01');
    $to = valid_date(q('to')) ?? date('Y-m-t');
    if ($to <= $from) {
        $to = date('Y-m-d', strtotime($from . ' +1 day'));
    }
    $locationSel = q_int('location', 0) > 0 ? q_int('location') : null;
    $directionSel = q_int('direction', 0) > 0 ? q_int('direction') : null;
    $scope = scope_directions($directionSel);
    $stats = report_stats($from, $to, $locationSel, $directionSel, $scope);

    $roomIds = [];
    $hasFilter = ($locationSel !== null || $directionSel !== null || $scope !== null);
    if ($hasFilter) {
        foreach (rooms_all(false, $locationSel, $directionSel) as $rr) {
            if ($scope !== null && !in_array((int)($rr['direction_id'] ?? 0), $scope, true)) {
                continue;
            }
            $roomIds[] = (int)$rr['id'];
        }
    }
    $roomCond = $hasFilter ? ' AND room_id IN (' . implode(',', $roomIds ?: [0]) . ')' : '';

    // Разбивка по дням
    $days = report_daily_occupancy($from, $to, $roomCond);

    view('reports', [
        'from' => $from,
        'to' => $to,
        'stats' => $stats,
        'days' => $days,
        'locations' => locations_available(),
        'directions' => directions_available($locationSel),
        'locationSel' => $locationSel,
        'directionSel' => $directionSel,
    ]);
}

function page_staff(): void
{
    $isDev = user_role() === 'DEV';
    $showInactive = $isDev && q('show') === 'inactive';
    $sql = $showInactive
        ? 'SELECT * FROM staff ORDER BY active DESC, role, name'
        : "SELECT * FROM staff WHERE active = 1 ORDER BY role, name";
    $list = db()->query($sql)->fetchAll();
    $locationSel = q_int('location', 0) > 0 ? q_int('location') : null;
    $dirs = db()->query('SELECT d.id, d.name, d.location_id, l.name AS location_name
        FROM directions d JOIN locations l ON l.id = d.location_id
        ' . ($locationSel !== null ? 'WHERE d.location_id = ' . (int)$locationSel : '') . '
        ORDER BY l.sort, d.sort, d.id')->fetchAll();
    $byLocation = [];
    foreach ($dirs as $d) {
        $byLocation[(string)$d['location_name']][] = $d;
    }
    $assigned = [];
    foreach (db()->query('SELECT staff_id, direction_id FROM staff_directions')->fetchAll() as $row) {
        $assigned[(int)$row['staff_id']][] = (int)$row['direction_id'];
    }
    view('staff', [
        'list'        => $list,
        'roles'       => $GLOBALS['APP_CONFIG']['roles'],
        'dirsByLoc'   => $byLocation,
        'assigned'    => $assigned,
        'syncedAt'    => setting_get('b24_staff_synced_at'),
        'canSeeInactive' => $isDev,
        'showInactive'   => $showInactive,
        'inactiveCount'  => $isDev
            ? (int)db()->query('SELECT COUNT(*) FROM staff WHERE active = 0')->fetchColumn()
            : 0,
        'catalog'     => $GLOBALS['APP_CONFIG']['permission_catalog'] ?? [],
        'locked'      => $GLOBALS['APP_CONFIG']['permission_locked'] ?? [],
        'rolePerms'   => (function (): array {
            $catalog = array_keys($GLOBALS['APP_CONFIG']['permission_catalog'] ?? []);
            $map = [];
            foreach (array_keys($GLOBALS['APP_CONFIG']['roles'] ?? []) as $role) {
                $perms = effective_permissions($role);
                // «*» показываем в редакторе как все галочки каталога.
                $map[$role] = in_array('*', $perms, true) ? $catalog : $perms;
            }
            return $map;
        })(),
        'hasOverrides' => permission_overrides() !== [],
        'isOwner'      => is_owner(),
        'myRole'       => user_role(),
        'locations'    => locations_available(),
        'locationSel'  => $locationSel,
    ]);
}

function page_channels(): void
{
    $locationSel = q_int('location', 0) > 0 ? q_int('location') : null;
    $channels = channels_all($locationSel);
    $stmt = db()->query("SELECT status, COUNT(*) AS cnt FROM sync_outbox GROUP BY status");
    $queue = [];
    foreach ($stmt->fetchAll() as $row) {
        $queue[$row['status']] = (int)$row['cnt'];
    }
    $log = db()->query('SELECT o.*, c.name AS channel_name FROM sync_outbox o
        LEFT JOIN channels c ON c.id = o.channel_id ORDER BY o.id DESC LIMIT 25')->fetchAll();

    // Channel Manager: сопоставления и журнал по каждому каналу.
    $roomsByChannel = [];
    $ratesByChannel = [];
    foreach ($channels as $c) {
        $roomsByChannel[(int)$c['id']] = channel_rooms_all((int)$c['id']);
        $ratesByChannel[(int)$c['id']] = channel_rates_all((int)$c['id']);
    }

    view('channels', [
        'channels' => $channels,
        'queue' => $queue,
        'log' => $log,
        'locations' => locations_available(),
        'locationSel' => $locationSel,
        'catalog' => channel_catalog(),
        'roomsByChannel' => $roomsByChannel,
        'ratesByChannel' => $ratesByChannel,
        'syncLog' => channel_log_recent(null, 40),
        'roomTypes' => room_types_all(),
    ]);
}

function page_settings(): void
{
    view('settings', [
        'providers' => payment_providers(),
        'paymentModule' => payment_module_config(),
        'paymentOptions' => payment_options_all(),
        'config' => [
            'yookassa' => payment_provider_config('yookassa'),
            'sbp' => payment_provider_config('sbp'),
        ],
        'b24' => json_decode((string)setting_get('b24', '{}'), true) ?: [],
        'roistat' => json_decode((string)setting_get('roistat', '{}'), true) ?: [],
        'embed' => json_decode((string)setting_get('embed', '{}'), true) ?: [],
        'embedDomains' => embed_domains(),
        'hotel' => json_decode((string)setting_get('hotel_titles', '{}'), true) ?: [],
        'mail' => mail_config(),
        'notifyEvents' => notify_event_list(),
        'notifyTemplates' => notify_templates(),
        'oneC' => one_c_config(),
        'oneCLog' => db()->query('SELECT * FROM one_c_outbox ORDER BY id DESC LIMIT 20')->fetchAll(),
        'dev' => user_role() === 'DEV' ? settings_dev_state() : null,
    ]);
}

function page_audit(): void
{
    $filters = [
        'from'     => q('from', date('Y-m-d', strtotime('-6 days'))),
        'to'       => q('to', date('Y-m-d')),
        'scope'    => q('scope'),
        'action'   => q('action'),
        'actor_id' => q_int('actor_id'),
        'limit'    => 100,
        'offset'   => q_int('offset'),
    ];
    $result = audit_query($filters);
    view('audit', [
        'rows'    => $result['rows'],
        'total'   => $result['total'],
        'from'    => $result['from'],
        'to'      => $result['to'],
        'limit'   => $result['limit'],
        'offset'  => $result['offset'],
        'scope'   => $filters['scope'],
        'action'  => $filters['action'],
        'actorId' => $filters['actor_id'],
        'staff'   => db()->query('SELECT id, name FROM staff ORDER BY name')->fetchAll(),
        'active'  => 'audit',
    ]);
}

