<?php
declare(strict_types=1);

/**
 * Дополнительные места в брони: цена фиксированная из категории, считается за ночи,
 * не зависит от тарифов и сезонов, скидка уменьшает только проживание.
 * Запуск: php bin/test_extra_booking.php
 */

$tmp = sys_get_temp_dir() . '/booking-extra-' . bin2hex(random_bytes(4));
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

// Категория 6+1 с фиксированной ценой доп. места.
$pdo->exec("INSERT INTO locations (name) VALUES ('Тестовая локация')");
$locId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')->execute(['Глэмпы', '', $locId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_extra, capacity_children,
    base_price, weekend_price, extra_price) VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute([$objectId, '6-местный глэмп-дом', 'GL6', 6, 1, 0, 5000, 5000, 1500]);
$typeId = (int)$pdo->lastInsertId();
$rooms = [];
for ($i = 1; $i <= 5; $i++) {
    $pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')
        ->execute([$typeId, 'Дом ' . $i, 'ACTIVE']);
    $rooms[] = (int)$pdo->lastInsertId();
}

// 1. Сам расчёт доп. мест и суммы.
$type = room_type_get($typeId);
$extra = stay_extra($type ?: [], 7, 3);
check('7 гостей в 6+1 — одно доп. место', $extra['count'] === 1, json_encode($extra));
check('доп. место 1500 ₽ × 3 суток = 4500 ₽', abs($extra['amount'] - 4500.0) < 0.01, json_encode($extra));

$extra = stay_extra($type ?: [], 6, 3);
check('6 гостей в 6+1 — доплат нет', $extra['count'] === 0 && abs($extra['amount']) < 0.01, json_encode($extra));

// 2. Бронь на 7 гостей: проживание 3000 + доп. место 4500.
$result = booking_create([
    'room_id'     => $rooms[0],
    'date_in'     => '2026-12-20',
    'date_out'    => '2026-12-23',
    'adults'      => 7,
    'children'    => 0,
    'total'       => 3000,
    'status'      => 'CONFIRMED',
    'source'      => 'MANUAL',
    'guest_names' => ['Иванов Иван Иванович', 'Петров Пётр Петрович', 'Сидоров Сидор Сидорович',
                      'Смирнов Алексей Игоревич', 'Кузнецов Олег Викторович', 'Васильев Дмитрий Андреевич',
                      'Морозова Анна Сергеевна'],
    'created_by'  => 'Тест',
]);
check('бронь создана', $result['ok'] === true, json_encode($result));

$booking = booking_get((int)$result['id']) ?? [];
check('в брони одно доп. место', (int)($booking['extra_count'] ?? 0) === 1, json_encode($booking['extra_count'] ?? null));
check('начислено 4500 ₽ за доп. место', abs((float)($booking['extra_amount'] ?? 0) - 4500.0) < 0.01, (string)($booking['extra_amount'] ?? ''));
check('итог брони 7500 ₽', abs((float)($booking['total'] ?? 0) - 7500.0) < 0.01, (string)($booking['total'] ?? ''));

$names = booking_guest_names((int)$result['id']);
check('сохранены ФИО всех 7 гостей', count($names) === 7, json_encode($names));
check('первое ФИО на месте', ($names[0] ?? '') === 'Иванов Иван Иванович', (string)($names[0] ?? ''));

// 3. Промокод уменьшает только проживание, доплата за место не скидывается.
$pdo->prepare('INSERT INTO promo_codes (code, name, discount_type, value, active) VALUES (?,?,?,?,1)')
    ->execute(['EXTRA10', 'Скидка 10%', 'PERCENT', 10]);
$result = booking_create([
    'room_id'    => $rooms[1],
    'date_in'    => '2027-01-10',
    'date_out'   => '2027-01-13',
    'adults'     => 7,
    'total'      => 3000,
    'promo_code' => 'EXTRA10',
    'status'     => 'CONFIRMED',
    'source'     => 'MANUAL',
    'guest_names' => ['Гость Один', 'Гость Два', 'Гость Три', 'Гость Четыре',
                      'Гость Пять', 'Гость Шесть', 'Гость Семь'],
    'created_by' => 'Тест',
]);
check('бронь с промокодом создана', $result['ok'] === true, json_encode($result));
$booking = booking_get((int)$result['id']) ?? [];
check('скидка 300 ₽ только от проживания', abs((float)($booking['discount'] ?? 0) - 300.0) < 0.01, (string)($booking['discount'] ?? ''));
check('итог со скидкой и доплатой 7200 ₽', abs((float)($booking['total'] ?? 0) - 7200.0) < 0.01, (string)($booking['total'] ?? ''));

// 4. Перезапись ФИО.
booking_guests_set((int)$result['id'], ['Новый Гость']);
$names = booking_guest_names((int)$result['id']);
check('ФИО гостей перезаписываются', $names === ['Новый Гость'], json_encode($names));

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
