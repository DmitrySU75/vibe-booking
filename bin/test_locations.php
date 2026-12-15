<?php
declare(strict_types=1);

/**
 * Локации-сайты: домены, ?loc=, фильтр публичной части по локации.
 * Сайт глэмпов не должен показывать беседки «Места встречи».
 * Запуск: php bin/test_locations.php
 */

$tmp = sys_get_temp_dir() . '/booking-locations-' . bin2hex(random_bytes(4));
mkdir($tmp, 0770, true);

$config = require __DIR__ . '/../src/config.php';
$config['storage_dir'] = $tmp;
$config['db'] = ['driver' => 'sqlite'];
$GLOBALS['APP_CONFIG'] = $config;

date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');
$_SESSION = [];
$_GET = [];

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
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

// 1. Формат доменов: без схемы, пути, порта и www.
check('домен очищается от схемы, пути и www',
    location_domains_normalize('https://www.Energy-Base.ru/book/') === 'energy-base.ru',
    location_domains_normalize('https://www.Energy-Base.ru/book/'));
check('несколько доменов через запятую и точку с запятой',
    location_domains_normalize('energy-base.ru, ENERGY-GLAMP.ru; http://avshotel.ru:8080/') === 'energy-base.ru, energy-glamp.ru, avshotel.ru',
    location_domains_normalize('energy-base.ru, ENERGY-GLAMP.ru; http://avshotel.ru:8080/'));
check('мусор не попадает в список', location_domains_normalize('не домен, localhost, .') === '', location_domains_normalize('не домен, localhost, .'));

// 2. Локации трёх юрлиц и объекты в них.
$pdo = db();
$pdo->exec("DELETE FROM locations");
$insLoc = $pdo->prepare('INSERT INTO locations (name, code, domains, sort, active) VALUES (?,?,?,?,1)');
$insLoc->execute(['Энергетик', 'energy', 'energy-base.ru, energy-glamp.ru', 10]);
$energyId = (int)$pdo->lastInsertId();
$insLoc->execute(['Отель', 'hotel', 'avshotel.ru', 20]);
$hotelId = (int)$pdo->lastInsertId();
$insLoc->execute(['Место встречи', 'park', 'park66.ru', 30]);
$parkId = (int)$pdo->lastInsertId();

$insObj = $pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)');
$insObj->execute(['Глэмп-дома', '', $energyId]);
$glampObj = (int)$pdo->lastInsertId();
$insObj->execute(['Беседки', '', $parkId]);
$parkObj = (int)$pdo->lastInsertId();

$insType = $pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, extra_price, base_price)
    VALUES (?,?,?,?,?,?)');
$insType->execute([$glampObj, '6-местный глэмп-дом', 'GL6', 6, 1500, 5000]);
$glampType = (int)$pdo->lastInsertId();
$insType->execute([$parkObj, 'Беседка на 10 человек', 'GAZ', 10, 0, 3000]);
$parkType = (int)$pdo->lastInsertId();

foreach ([$glampType, $parkType] as $i => $typeId) {
    $pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')
        ->execute([$typeId, 'Номер ' . ($i + 1), 'ACTIVE']);
}

// 3. Домен определяет локацию.
check('energy-glamp.ru → Энергетик', (int)(location_by_host('energy-glamp.ru')['id'] ?? 0) === $energyId);
check('energy-base.ru → Энергетик', (int)(location_by_host('energy-base.ru')['id'] ?? 0) === $energyId);
check('www и порт не мешают', (int)(location_by_host('WWW.AVSHOTEL.RU:443')['id'] ?? 0) === $hotelId);
check('park66.ru → Место встречи', (int)(location_by_host('park66.ru')['id'] ?? 0) === $parkId);
check('неизвестный домен — без локации', location_by_host('example.com') === null);

// 4. Фильтр категорий по локации: на сайте глэмпов нет беседок.
$from = '2027-02-01';
$to = '2027-02-03';
$energyTypes = channel_available_room_types($from, $to, 2, $energyId);
$energyIds = array_map(static fn(array $t): int => (int)$t['room_type_id'], $energyTypes);
check('на сайте Энергетика только глэмпы', $energyIds === [$glampType], json_encode($energyIds));

$parkTypes = channel_available_room_types($from, $to, 2, $parkId);
$parkIds = array_map(static fn(array $t): int => (int)$t['room_type_id'], $parkTypes);
check('на сайте Места встречи только беседки', $parkIds === [$parkType], json_encode($parkIds));

$allIds = array_map(static fn(array $t): int => (int)$t['room_type_id'], channel_available_room_types($from, $to, 2, 0));
check('без локации категории обеих локаций видны (локальная разработка)',
    count(array_intersect($allIds, [$glampType, $parkType])) === 2, json_encode($allIds));

check('type_in_location отличает чужую категорию',
    type_in_location($glampType, $energyId) && !type_in_location($parkType, $energyId));

// 5. Параметр ?loc= для локальной разработки.
$_GET['loc'] = 'park';
check('?loc=park выбирает Место встречи', public_location_id() === $parkId, (string)public_location_id());

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
