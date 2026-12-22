<?php
declare(strict_types=1);

/**
 * Анкеты гостей (Энергетик): паспортные данные, сохранение и чтение.
 * Запуск: php bin/test_booking_guests.php
 */

$tmp = sys_get_temp_dir() . '/booking-guests-' . bin2hex(random_bytes(4));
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
$pdo->prepare('INSERT INTO locations (name, code) VALUES (?,?)')->execute(['Энергетик', 'ENERGETIK']);
$energyId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO locations (name, code) VALUES (?,?)')->execute(['AVS Отель', 'AVS']);
$hotelId = (int)$pdo->lastInsertId();

check('Энергетик требует анкеты', place_requires_guest_details($energyId));
check('Отель не требует анкет', !place_requires_guest_details($hotelId));
check('пустая локация не требует', !place_requires_guest_details(0));

$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')->execute(['Объект', '', $energyId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children,
    base_price, weekend_price) VALUES (?,?,?,?,?,?,?)')
    ->execute([$objectId, 'Стандарт', 'STD', 4, 2, 3000, 3000]);
$typeId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')->execute([$typeId, '101', 'ACTIVE']);
$roomId = (int)$pdo->lastInsertId();

$map = room_location_map();
check('локация номера определяется через объект', (int)($map[$roomId] ?? 0) === $energyId);

$guests = [
    [
        'last_name' => 'Иванов',
        'first_name' => 'Пётр',
        'middle_name' => 'Сергеевич',
        'birth_date' => '1985-04-12',
        'phone' => '+79001112233',
        'doc_type' => 'PASSPORT_RF',
        'doc_series' => '4509',
        'doc_number' => '123456',
        'doc_issued_by' => 'ОВД Хамовники',
        'doc_issue_date' => '2005-06-01',
        'country' => 'Россия',
    ],
    [
        'last_name' => 'Иванова',
        'first_name' => 'Анна',
        'birth_date' => '1990-09-30',
        'doc_number' => '654321',
    ],
];

$created = booking_create([
    'room_id'  => $roomId,
    'date_in'  => '2026-09-01',
    'date_out' => '2026-09-05',
    'kind'     => 'NIGHT',
    'adults'   => 2,
    'children' => 0,
    'status'   => 'CONFIRMED',
    'source'   => 'MANUAL',
    'guest_names' => $guests,
]);
check('бронь с анкетами создана', $created['ok'], (string)($created['error'] ?? ''));

$saved = booking_guests_all((int)$created['id']);
check('сохранены обе анкеты', count($saved) === 2, 'получено ' . count($saved));
check('ФИО собрано из частей', (string)$saved[0]['name'] === 'Иванов Пётр Сергеевич', (string)$saved[0]['name']);
check('паспорт сохранён', (string)$saved[0]['doc_series'] === '4509' && (string)$saved[0]['doc_number'] === '123456');
check('дата рождения сохранена', (string)$saved[0]['birth_date'] === '1985-04-12', (string)$saved[0]['birth_date']);
check('кем выдан сохранён', (string)$saved[0]['doc_issued_by'] === 'ОВД Хамовники');
check('второй гость без отчества', (string)$saved[1]['name'] === 'Иванова Анна');

$names = booking_guest_names((int)$created['id']);
check('список ФИО для карточки', count($names) === 2 && $names[0] === 'Иванов Пётр Сергеевич');

$simple = booking_create([
    'room_id'  => $roomId,
    'date_in'  => '2026-10-01',
    'date_out' => '2026-10-02',
    'kind'     => 'NIGHT',
    'adults'   => 1,
    'status'   => 'CONFIRMED',
    'source'   => 'MANUAL',
    'guest_names' => ['Сидоров Сидор'],
]);
$savedSimple = booking_guests_all((int)$simple['id']);
check('простая строка ФИО тоже сохраняется', count($savedSimple) === 1
    && (string)$savedSimple[0]['name'] === 'Сидоров Сидор');

$empty = booking_create([
    'room_id'  => $roomId,
    'date_in'  => '2026-11-01',
    'date_out' => '2026-11-02',
    'kind'     => 'NIGHT',
    'adults'   => 1,
    'status'   => 'CONFIRMED',
    'source'   => 'MANUAL',
    'guest_names' => [['last_name' => '', 'first_name' => '', 'phone' => '']],
]);
check('пустая анкета не создаёт гостя', count(booking_guests_all((int)$empty['id'])) === 0);

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: {$fail}\n";
exit($fail === 0 ? 0 : 1);
