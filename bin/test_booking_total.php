<?php
declare(strict_types=1);

/**
 * Итог брони = проживание + услуги; скидка уменьшает только проживание.
 * Запуск: php bin/test_booking_total.php
 */

$tmp = sys_get_temp_dir() . '/booking-total-' . bin2hex(random_bytes(4));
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
require __DIR__ . '/../src/services.php';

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
$pdo->exec("INSERT INTO locations (name) VALUES ('Тестовая локация')");
$locId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')->execute(['Объект', '', $locId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children,
    base_price, weekend_price) VALUES (?,?,?,?,?,?,?)')
    ->execute([$objectId, 'Стандарт', 'STD', 2, 0, 3000, 3000]);
$typeId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')->execute([$typeId, '101', 'ACTIVE']);
$roomId = (int)$pdo->lastInsertId();

// Услуга: 500 ₽ за раз.
$pdo->prepare('INSERT INTO services (name, price, price_type, active, max_qty, min_qty)
    VALUES (?,?,?,?,?,?)')->execute(['Сауна', 500, 'ONCE', 1, 5, 0]);
$serviceId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_type_services (room_type_id, service_id) VALUES (?,?)')->execute([$typeId, $serviceId]);

// 1. Бронь на 2 ночи: проживание 6000.
$result = booking_create([
    'room_id' => $roomId,
    'date_in' => '2027-03-01',
    'date_out' => '2027-03-03',
    'adults' => 2,
    'children' => 0,
    'status' => 'PENDING',
    'source' => 'SITE',
]);
check('бронь создана', $result['ok'] === true, (string)($result['error'] ?? ''));
$bookingId = (int)($result['id'] ?? 0);

$booking = booking_get($bookingId);
check('проживание 6000', abs((float)$booking['lodging_total'] - 6000) < 0.01, (string)$booking['lodging_total']);
check('итог без услуг 6000', abs((float)$booking['total'] - 6000) < 0.01, (string)$booking['total']);

// 2. Добавили услугу 2 шт: итог = 6000 + 1000.
booking_services_replace($bookingId, [$serviceId => 2]);
$booking = booking_get($bookingId);
check('услуги в брони', count(booking_services_all($bookingId)) === 1);
check('сумма услуг 1000', abs(booking_services_total($bookingId) - 1000) < 0.01);
check('итог 7000', abs((float)$booking['total'] - 7000) < 0.01, (string)$booking['total']);
check('проживание не изменилось', abs((float)$booking['lodging_total'] - 6000) < 0.01, (string)$booking['lodging_total']);

// 3. Убрали услугу: итог снова 6000.
booking_services_replace($bookingId, []);
$booking = booking_get($bookingId);
check('итог без услуг снова 6000', abs((float)$booking['total'] - 6000) < 0.01, (string)$booking['total']);

// 4. Изменение дат не теряет услуги.
booking_services_replace($bookingId, [$serviceId => 1]);
$res = booking_update($bookingId, [
    'room_id' => $roomId,
    'date_in' => '2027-03-01',
    'date_out' => '2027-03-04',
    'adults' => 2,
    'children' => 0,
], 'Тест');
check('бронь обновлена', ($res['ok'] ?? false) === true, (string)($res['error'] ?? ''));
$booking = booking_get($bookingId);
check('проживание за 3 ночи 9000', abs((float)$booking['lodging_total'] - 9000) < 0.01, (string)$booking['lodging_total']);
check('итог 9500 с услугой', abs((float)$booking['total'] - 9500) < 0.01, (string)$booking['total']);

// 5. Старая бронь: lodging_total = 0, в total только проживание.
$pdo->prepare('INSERT INTO bookings (code, object_id, room_id, room_type_id, date_in, date_out,
    adults, children, status, total, lodging_total, source, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute(['OLD' . bin2hex(random_bytes(2)), $objectId, $roomId, $typeId, '2027-04-01', '2027-04-02',
        2, 0, 'CONFIRMED', 3000, 0, 'SITE', date('Y-m-d H:i:s')]);
$oldId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO booking_services (booking_id, service_id, name, price_type, qty, price, amount)
    VALUES (?,?,?,?,?,?,?)')->execute([$oldId, $serviceId, 'Сауна', 'ONCE', 1, 300, 300]);

$rowsBefore = db()->query('SELECT total FROM bookings WHERE id = ' . $oldId)->fetchColumn();
check('старая бронь: total = проживание', abs((float)$rowsBefore - 3000) < 0.01, (string)$rowsBefore);

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
