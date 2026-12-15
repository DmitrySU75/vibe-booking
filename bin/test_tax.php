<?php
declare(strict_types=1);

/**
 * Туристический налог: включается только на уровне локации, сумма
 * фиксируется в брони и не меняется задним числом.
 * Запуск: php bin/test_tax.php
 */

$tmp = sys_get_temp_dir() . '/booking-tax-' . bin2hex(random_bytes(4));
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
$pdo->prepare('INSERT INTO staff (vibe_user_id, name, role, active) VALUES (?,?,?,1)')
    ->execute([7101, 'Администратор', 'ADMIN']);
$staffId = (int)$pdo->lastInsertId();
$_SERVER['HTTP_X_VIBE_USER_ID'] = '7101';

$pdo->exec("INSERT INTO locations (name) VALUES ('Отель с налогом')");
$locTax = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO locations (name) VALUES ('Отель без налога')");
$locFree = (int)$pdo->lastInsertId();

$pdo->exec("INSERT INTO directions (location_id, name) VALUES ($locTax, 'Номерной фонд')");
$dirTax = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO directions (location_id, name) VALUES ($locFree, 'Номерной фонд')");
$dirFree = (int)$pdo->lastInsertId();

function make_room(PDO $pdo, int $locationId, int $directionId, string $name): int
{
    $pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')
        ->execute(['Объект ' . $name, '', $locationId]);
    $objectId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO room_types (object_id, name, code) VALUES (?,?,?)')
        ->execute([$objectId, 'Стандарт ' . $name, 'STD']);
    $typeId = (int)$pdo->lastInsertId();
    $pdo->prepare('INSERT INTO rooms (room_type_id, direction_id, name, floor) VALUES (?,?,?,?)')
        ->execute([$typeId, $directionId, $name, '1']);
    return (int)$pdo->lastInsertId();
}

$roomTax = make_room($pdo, $locTax, $dirTax, '101');
$roomFree = make_room($pdo, $locFree, $dirFree, '201');

// 1. Без настройки налога нет.
$off = tax_config_for_location($locTax);
check('без настройки налога нет', $off['enabled'] === false && $off['rate'] === 0.0);

// 2. Настройка на глобальном уровне не распространяется на локации.
setting_set_at('global', 0, 'object_profile', json_encode([
    'tax_enabled' => true,
    'tax_rate' => 3,
], JSON_UNESCAPED_UNICODE));
$globalOnly = tax_config_for_location($locTax);
check('глобальная ставка на локацию не наследуется', $globalOnly['enabled'] === false,
    'rate=' . $globalOnly['rate']);

// 3. Ставка включается на уровне конкретной локации.
setting_set_at('location', $locTax, 'object_profile', json_encode([
    'tax_enabled' => true,
    'tax_rate' => 2,
], JSON_UNESCAPED_UNICODE));
$on = tax_config_for_location($locTax);
check('налог включён на локации', $on['enabled'] === true && $on['rate'] === 2.0,
    'rate=' . $on['rate']);
check('соседняя локация осталась без налога', tax_config_for_location($locFree)['enabled'] === false);

// 4. Номер находит ставку своей локации.
$roomCfg = tax_config_for_room($roomTax);
check('номер берёт ставку своей локации', $roomCfg['enabled'] === true && $roomCfg['rate'] === 2.0,
    'rate=' . $roomCfg['rate']);
check('номер без налога', tax_config_for_room($roomFree)['enabled'] === false);

// 5. Арифметика.
check('2% от 10 000 — 200', tax_amount_for(10000.0, 2.0) === 200.0, (string)tax_amount_for(10000.0, 2.0));
check('округление до копеек', tax_amount_for(3333.33, 1.5) === 50.0, (string)tax_amount_for(3333.33, 1.5));
check('без ставки — ноль', tax_amount_for(10000.0, 0.0) === 0.0);

// 6. Бронь сохраняет ставку и сумму налога.
$created = booking_create([
    'room_id' => $roomTax,
    'date_in' => date('Y-m-d', strtotime('+10 days')),
    'date_out' => date('Y-m-d', strtotime('+13 days')),
    'total' => 12000,
    'adults' => 2,
    'source' => 'MANUAL',
    'created_by' => 'Тест',
]);
check('бронь создана', !empty($created['ok']), (string)($created['error'] ?? ''));
$bookingId = (int)($created['id'] ?? 0);
$row = $bookingId > 0 ? booking_get($bookingId) : null;
check('ставка записана в бронь', $row !== null && (float)$row['tax_rate'] === 2.0,
    'rate=' . (float)($row['tax_rate'] ?? -1));
check('сумма налога записана в бронь', $row !== null && (float)$row['tax_amount'] === 240.0,
    'amount=' . (float)($row['tax_amount'] ?? -1));

// 7. Смена ставки не переписывает прошлые брони.
setting_set_at('location', $locTax, 'object_profile', json_encode([
    'tax_enabled' => true,
    'tax_rate' => 5,
], JSON_UNESCAPED_UNICODE));
$after = booking_get($bookingId);
check('прошлая бронь не пересчиталась', (float)$after['tax_rate'] === 2.0 && (float)$after['tax_amount'] === 240.0,
    'rate=' . (float)$after['tax_rate'] . ' amount=' . (float)$after['tax_amount']);

// 8. Бронь в локации без налога остаётся без налога.
$freeBooking = booking_create([
    'room_id' => $roomFree,
    'date_in' => date('Y-m-d', strtotime('+10 days')),
    'date_out' => date('Y-m-d', strtotime('+12 days')),
    'total' => 8000,
    'adults' => 1,
    'source' => 'MANUAL',
    'created_by' => 'Тест',
]);
$freeRow = !empty($freeBooking['ok']) ? booking_get((int)$freeBooking['id']) : null;
check('бронь без налога — нули', $freeRow !== null
    && (float)$freeRow['tax_rate'] === 0.0 && (float)$freeRow['tax_amount'] === 0.0,
    'rate=' . (float)($freeRow['tax_rate'] ?? -1));

echo $fail === 0 ? "все проверки пройдены\n" : "провалено: $fail\n";
exit($fail === 0 ? 0 : 1);
