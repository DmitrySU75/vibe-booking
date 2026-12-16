<?php
declare(strict_types=1);

/**
 * Фильтр «Событие» в списке броней: заезды, выезды и проживание
 * отбирают разные брони, в том числе когда период не задан.
 * Запуск: php bin/test_booking_event_filter.php
 */

$tmp = sys_get_temp_dir() . '/booking-event-' . bin2hex(random_bytes(4));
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
require __DIR__ . '/../src/group.php';
require __DIR__ . '/../src/domain.php';

$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;
    if ($ok) {
        echo "ok   $name\n";
        return;
    }
    $fail++;
    echo "FAIL $name" . ($detail !== '' ? ' — ' . $detail : '') . "\n";
}

$pdo = db();
// В sqlite-базе есть демонстрационные брони — для проверки фильтра они лишние.
foreach (['booking_guests', 'booking_services', 'booking_log', 'payments', 'holds', 'bookings'] as $table) {
    $pdo->exec('DELETE FROM ' . $table);
}
$pdo->exec("INSERT INTO locations (name) VALUES ('Тестовая локация')");
$locId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')
    ->execute(['Объект', '', $locId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children,
    base_price, weekend_price) VALUES (?,?,?,?,?,?,?)')
    ->execute([$objectId, 'Стандарт', 'STD', 2, 0, 3000, 3000]);
$typeId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')
    ->execute([$typeId, '101', 'ACTIVE']);
$roomId = (int)$pdo->lastInsertId();

$today = date('Y-m-d');
$plus = static fn(int $days): string => date('Y-m-d', strtotime($today . ' ' . ($days >= 0 ? '+' : '') . $days . ' days'));

/** Создать бронь и вернуть её код (или текст ошибки). */
$create = static function (string $in, string $out) use ($roomId): array {
    return booking_create([
        'room_id'  => $roomId,
        'date_in'  => $in,
        'date_out' => $out,
        'adults'   => 1,
        'children' => 0,
        'total'    => 3000,
        'status'   => 'CONFIRMED',
        'source'   => 'MANUAL',
        'guest'    => ['last_name' => 'Тестов', 'first_name' => 'Гость', 'phone' => '+7 900 000-00-00'],
    ]);
};

$codes = [];
foreach ([
    'arriveToday'  => [$today, $plus(2)],
    'leavesToday'  => [$plus(-3), $today],
    'future'       => [$plus(5), $plus(7)],
] as $key => [$in, $out]) {
    $res = $create($in, $out);
    if (empty($res['ok'])) {
        echo "FAIL не удалось создать бронь $key — " . ($res['error'] ?? '?') . "\n";
        exit(1);
    }
    $codes[$key] = (string)($res['booking']['code'] ?? $res['code'] ?? '');
}

/** Коды броней, которые вернул фильтр. */
$codesFor = static function (array $filters) use ($pdo): array {
    $rows = bookings_search($filters, 100);
    $out = [];
    foreach ($rows as $row) {
        $out[] = (string)$row['code'];
    }
    sort($out);
    return $out;
};

$only = static function (array $codes, string $code): bool {
    return $codes === [$code];
};

$arrival = $codesFor(['event' => 'arrival', 'from' => '', 'to' => '']);
check('заезды без периода — только сегодняшний заезд', $only($arrival, $codes['arriveToday']), json_encode($arrival));

$departure = $codesFor(['event' => 'departure', 'from' => '', 'to' => '']);
check('выезды без периода — только сегодняшний выезд', $only($departure, $codes['leavesToday']), json_encode($departure));

$stay = $codesFor(['event' => 'stay', 'from' => '', 'to' => '']);
check('проживание без периода — кто живёт сегодня', $only($stay, $codes['arriveToday']), json_encode($stay));

$future = $codesFor(['event' => 'arrival', 'from' => $plus(1), 'to' => $plus(9)]);
check('заезды в периоде — будущая бронь', $only($future, $codes['future']), json_encode($future));

$stayFuture = $codesFor(['event' => 'stay', 'from' => $plus(6), 'to' => $plus(6)]);
check('проживание в конкретный будущий день', $only($stayFuture, $codes['future']), json_encode($stayFuture));

$all = $codesFor(['event' => '', 'from' => $plus(-30), 'to' => $plus(30)]);
check('без события видны все три брони', count($all) === 3, json_encode($all));

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
