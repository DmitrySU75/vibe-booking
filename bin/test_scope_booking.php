<?php
declare(strict_types=1);

/**
 * Доступ по локациям: сотрудник одной локации не видит брони другой.
 * Запуск: php bin/test_scope_booking.php [scoped|dev]
 */

$mode = $argv[1] ?? 'scoped';

$tmp = sys_get_temp_dir() . '/booking-scope-booking-' . bin2hex(random_bytes(4));
mkdir($tmp, 0770, true);

$config = require __DIR__ . '/../src/config.php';
$config['storage_dir'] = $tmp;
$config['db'] = ['driver' => 'sqlite'];
$GLOBALS['APP_CONFIG'] = $config;

date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');
$_SESSION = [];

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/audit.php';
require __DIR__ . '/../src/companies.php';
require __DIR__ . '/../src/settings.php';
require __DIR__ . '/../src/scope.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/group.php';

$_SERVER['HTTP_X_VIBE_USER_ID'] = '900777';
$_SERVER['HTTP_X_VIBE_USER_NAME'] = 'Сотрудник';

$role = $mode === 'dev' ? 'DEV' : 'FRONTDESK';

$pdo = db();
$pdo->exec("INSERT INTO staff (vibe_user_id, name, role, active) VALUES (900777, 'Сотрудник', '" . $role . "', 1)");
$staffId = (int)$pdo->lastInsertId();

/** Локация с направлением, объектом, типом и одним номером. */
$makePlace = static function (string $name) use ($pdo): array {
    $pdo->prepare('INSERT INTO locations (name) VALUES (?)')->execute([$name]);
    $locationId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO directions (location_id, name) VALUES (?,?)')
        ->execute([$locationId, 'Номерной фонд']);
    $directionId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')
        ->execute([$name . ' объект', '', $locationId]);
    $objectId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO room_types (object_id, name, code, base_price) VALUES (?,?,?,?)')
        ->execute([$objectId, 'Стандарт', 'STD' . $locationId, 3000]);
    $typeId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO rooms (room_type_id, direction_id, name, floor) VALUES (?,?,?,?)')
        ->execute([$typeId, $directionId, '101-' . $locationId, '1']);
    $roomId = (int)$pdo->lastInsertId();
    return [
        'location' => $locationId,
        'direction' => $directionId,
        'object' => $objectId,
        'type' => $typeId,
        'room' => $roomId,
    ];
};

$hotel = $makePlace('Отель');
$energy = $makePlace('Энергетик');

/** Гость и его бронь в указанном месте. */
$makeBooking = static function (array $place, string $lastName, string $code, int $groupId = 0) use ($pdo): array {
    $pdo->prepare('INSERT INTO guests (last_name, first_name, phone) VALUES (?,?,?)')
        ->execute([$lastName, 'Гость', '+' . random_int(1000000, 9999999)]);
    $guestId = (int)$pdo->lastInsertId();
    $in = date('Y-m-d', strtotime('+1 day'));
    $out = date('Y-m-d', strtotime($in . ' +2 days'));
    $pdo->prepare('INSERT INTO bookings (code, object_id, room_id, room_type_id, guest_id, group_id, date_in, date_out, status, total, prepaid)
        VALUES (?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$code, $place['object'], $place['room'], $place['type'], $guestId, $groupId ?: null, $in, $out, 'CONFIRMED', 3000, 0]);
    return ['id' => (int)$pdo->lastInsertId(), 'guest' => $guestId];
};

$hotelBooking = $makeBooking($hotel, 'Отель Тестов', 'SH1');
$energyBooking = $makeBooking($energy, 'Энерго Тестов', 'SE1');

// Сотруднику отеля назначено только направление отеля.
$pdo->prepare('INSERT INTO staff_directions (staff_id, direction_id) VALUES (?,?)')
    ->execute([$staffId, $hotel['direction']]);

$fail = 0;
function check(string $title, bool $ok, string $detail = ''): void
{
    global $fail;
    if ($ok) {
        echo "  ok   $title\n";
        return;
    }
    $fail++;
    echo "  FAIL $title" . ($detail !== '' ? " — $detail" : '') . "\n";
}

$hotelRow = booking_get($hotelBooking['id']);
$energyRow = booking_get($energyBooking['id']);

if ($mode === 'dev') {
    check('разработчик видит бронь отеля', booking_in_scope($hotelRow));
    check('разработчик видит бронь Энергетика', booking_in_scope($energyRow));
    $devRoomIds = array_map('intval', array_column(rooms_in_scope(rooms_all(true)), 'id'));
    check('разработчик видит оба номера', in_array($hotel['room'], $devRoomIds, true) && in_array($energy['room'], $devRoomIds, true));
    echo PHP_EOL, 'Режим: dev, ошибок: ', $fail, PHP_EOL;
    exit($fail > 0 ? 1 : 0);
}

check('бронь своей локации видна', booking_in_scope($hotelRow));
check('бронь Энергетика не видна', !booking_in_scope($energyRow));
check('номер Энергетика недоступен', !room_in_scope($energy['room']));
check('номер своего отеля доступен', room_in_scope($hotel['room']));
check('rooms_in_scope оставляет только свои', array_map(
    'intval',
    array_column(rooms_in_scope(rooms_all(true)), 'id')
) === [$hotel['room']]);

// Список броней с фильтром доступа не содержит Энергетик.
// Проверяем фильтр доступа, а не период по умолчанию: период выключен.
$listed = array_map('intval', array_column(bookings_search(['scope' => [$hotel['direction']], 'period' => 'all'], 100), 'id'));
check('список броней не содержит чужую', !in_array($energyBooking['id'], $listed, true));
check('список броней содержит свою', in_array($hotelBooking['id'], $listed, true));

// Гость Энергетика не появляется в поиске гостей и в карточке гостя.
$visibleGuestIds = array_map('intval', array_column(guests_search('Тестов', 200), 'id'));
check('гость чужой локации скрыт', !in_array($energyBooking['guest'], $visibleGuestIds, true));
check('гость своей локации виден', in_array($hotelBooking['guest'], $visibleGuestIds, true));
check('брони гостя отфильтрованы', guest_bookings_in_scope($energyBooking['guest']) === []);

// Групповая заявка считается чужой, если хотя бы одна позиция из другой локации.
$pdo->prepare('INSERT INTO booking_groups (code, date_in, date_out, status) VALUES (?,?,?,?)')
    ->execute(['G1', date('Y-m-d'), date('Y-m-d', strtotime('+2 days')), 'CONFIRMED']);
$groupId = (int)$pdo->lastInsertId();
$foreignGroupBooking = $makeBooking($energy, 'Групповой Тестов', 'SG1', $groupId);
check('группа с чужой позицией закрыта', !group_in_scope($groupId));
$pdo->prepare('UPDATE bookings SET group_id = NULL WHERE id = ?')->execute([$foreignGroupBooking['id']]);
$pdo->prepare('UPDATE bookings SET group_id = ? WHERE id = ?')->execute([$groupId, $hotelBooking['id']]);
check('группа только из своих позиций открыта', group_in_scope($groupId));

// Управляющий без назначений тоже ничего не видит — изоляция не зависит от роли.
$pdo->exec('DELETE FROM staff_directions WHERE staff_id = ' . $staffId);
user_direction_ids(true);
check('без назначений бронь недоступна', !booking_in_scope($hotelRow));
check('без назначений номеров нет', rooms_in_scope(rooms_all(true)) === []);

echo PHP_EOL, 'Режим: scoped, ошибок: ', $fail, PHP_EOL;
exit($fail > 0 ? 1 : 0);
