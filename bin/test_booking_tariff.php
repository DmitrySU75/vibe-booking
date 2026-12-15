<?php
declare(strict_types=1);

/**
 * Бронь по тарифу: сумма берётся из условий тарифа, ограничения отклоняют бронь,
 * выбранный тариф сохраняется в брони.
 * Запуск: php bin/test_booking_tariff.php
 */

$tmp = sys_get_temp_dir() . '/booking-tariff-booking-' . bin2hex(random_bytes(4));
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
    echo "FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n";
}

$pdo = db();
$pdo->exec("INSERT INTO locations (name) VALUES ('Тест-локация')");
$locId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')->execute(['Корпус', '', $locId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, base_price, weekend_price) VALUES (?,?,?,?,?)')
    ->execute([$objectId, 'Двухместный', 'STD', 5000, 6000]);
$typeId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')->execute([$typeId, '101', 'ACTIVE']);
$roomId = (int)$pdo->lastInsertId();

$pdo->prepare('INSERT INTO tariffs (location_id, name, active, is_default, min_stay, max_stay, arrive_days,
    depart_days, days_before_arrival) VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute([$locId, 'Основной', 1, 1, 1, 0, '', '', 0]);
$tariffId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO tariff_conditions (tariff_id, name, price_type, value, active, priority)
    VALUES (?,?,?,?,?,?)')
    ->execute([$tariffId, 'от 2 ночей −10 %', 'PERCENT_BASE', 90, 1, 10]);

// Пятница и суббота: 6000 + 6000 = 12 000, −10 % = 10 800.
$result = booking_create([
    'room_id' => $roomId,
    'date_in' => '2026-12-18',
    'date_out' => '2026-12-20',
    'adults' => 2,
    'tariff_id' => $tariffId,
    'source' => 'MANUAL',
]);
check('бронь по тарифу создана', $result['ok'], $result['error'] ?? '');
$booking = $result['ok'] ? booking_get((int)$result['id']) : null;
check('сумма по условию тарифа', $booking !== null && (float)$booking['total'] === 10800.0, (string)($booking['total'] ?? ''));
check('тариф записан в бронь', $booking !== null && (int)($booking['tariff_id'] ?? 0) === $tariffId, (string)($booking['tariff_id'] ?? ''));

// Без тарифа — базовая цена.
$result = booking_create([
    'room_id' => $roomId,
    'date_in' => '2026-12-21',
    'date_out' => '2026-12-23',
    'adults' => 2,
    'source' => 'MANUAL',
]);
$plain = $result['ok'] ? booking_get((int)$result['id']) : null;
check('без тарифа: базовая цена 10 000', $plain !== null && (float)$plain['total'] === 10000.0, (string)($plain['total'] ?? ''));
check('без тарифа: tariff_id пуст', $plain !== null && empty($plain['tariff_id']), (string)($plain['tariff_id'] ?? ''));

// Тариф с заездом только в пятницу отклоняет бронь на четверг.
$pdo->prepare('INSERT INTO tariffs (location_id, name, active, is_default, min_stay, max_stay, arrive_days,
    depart_days, days_before_arrival) VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute([$locId, 'Только пятница', 1, 0, 1, 0, '5', '', 0]);
$fridayOnly = (int)$pdo->lastInsertId();
$result = booking_create([
    'room_id' => $roomId,
    'date_in' => '2026-12-24',
    'date_out' => '2026-12-26',
    'adults' => 2,
    'tariff_id' => $fridayOnly,
    'source' => 'MANUAL',
]);
check('ограничение тарифа отклоняет бронь', !$result['ok'] && str_contains((string)$result['error'], 'Заезд'), (string)($result['error'] ?? ''));

if ($fail > 0) {
    echo "\nПровалено: $fail\n";
    exit(1);
}
echo "\nВсе проверки пройдены.\n";
