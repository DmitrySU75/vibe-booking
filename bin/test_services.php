<?php
declare(strict_types=1);

/**
 * Дополнительные услуги: справочник, привязка к категории, расчёт суммы.
 * Запуск: php bin/test_services.php
 */

$tmp = sys_get_temp_dir() . '/booking-services-' . bin2hex(random_bytes(4));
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
    echo "FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n";
}

$pdo = db();
$pdo->exec("INSERT INTO objects (name, address) VALUES ('Тестовый объект', '')");
$objectId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO room_types (object_id, name, code) VALUES ($objectId, 'Стандарт', 'STD')");
$typeId = (int)$pdo->lastInsertId();

$id = service_save(0, [
    'name' => 'Завтрак',
    'price' => 500,
    'price_type' => 'PER_NIGHT',
    'max_qty' => 3,
    'active' => true,
]);
check('услуга создана', $id > 0);
$service = service_get($id);
check('тип расчёта сохранён', (string)$service['price_type'] === 'PER_NIGHT');
check('услуга в справочнике', count(services_all(true)) === 1);

type_services_set($typeId, [$id]);
check('услуга привязана к категории', type_services_ids($typeId) === [$id]);
check('услуги категории читаются', count(services_for_type($typeId)) === 1);

$booking = ['id' => 1, 'date_in' => '2026-12-01', 'date_out' => '2026-12-04', 'guests' => 2,
    'time_from' => '', 'time_to' => ''];
check('в сутки: 500 × 3 ночи', service_amount($service, $booking, 1) === 1500.0);
check('в сутки × 2 количества', service_amount($service, $booking, 2) === 3000.0);

$perPerson = array_merge($service, ['price_type' => 'PER_PERSON']);
check('за человека: 500 × 2 гостя', service_amount($perPerson, $booking, 1) === 1000.0);

$interval = array_merge($service, ['price_type' => 'PER_INTERVAL']);
$hourly = array_merge($booking, ['time_from' => '10:00', 'time_to' => '13:00']);
check('за интервал: 500 × 3 часа', service_amount($interval, $hourly, 1) === 1500.0);

$unused = service_save(0, ['name' => 'Полотенца', 'price' => 100, 'price_type' => 'ONCE', 'active' => true]);
service_delete($unused);
check('услуга удалена', service_get($unused) === null);

echo $fail === 0 ? "\nвсе проверки пройдены\n" : "\nпровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
