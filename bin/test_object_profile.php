<?php
declare(strict_types=1);

/**
 * Настройки объекта: профиль применяется к номеру, доступ по локации закрыт.
 * Запуск: php bin/test_object_profile.php
 */

$tmp = sys_get_temp_dir() . '/booking-profile-' . bin2hex(random_bytes(4));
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
// Сотрудник задаётся до первого обращения к current_user(): он кешируется.
$pdo->prepare('INSERT INTO staff (vibe_user_id, name, role, active) VALUES (?,?,?,1)')
    ->execute([5001, 'Портье', 'FRONTDESK']);
$staffId = (int)$pdo->lastInsertId();
$_SERVER['HTTP_X_VIBE_USER_ID'] = '5001';
$_SERVER['HTTP_X_VIBE_USER_ROLE'] = 'MEMBER';

$pdo->exec("INSERT INTO locations (name) VALUES ('Локация А')");
$locA = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO locations (name) VALUES ('Локация Б')");
$locB = (int)$pdo->lastInsertId();

$pdo->exec("INSERT INTO directions (location_id, name) VALUES ($locA, 'Номерной фонд')");
$dirA = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO staff_directions (staff_id, direction_id) VALUES (?,?)')
    ->execute([$staffId, $dirA]);

$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')
    ->execute(['Объект А', '', $locA]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code) VALUES (?,?,?)')
    ->execute([$objectId, 'Стандарт', 'STD']);
$typeId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO rooms (room_type_id, direction_id, name, floor) VALUES (?,?,?,?)')
    ->execute([$typeId, $dirA, '101', '1']);
$roomId = (int)$pdo->lastInsertId();

// Настройки объекта на уровне локации.
setting_set_at('location', $locA, 'object_profile', json_encode([
    'checkin_time' => '15:00',
    'checkout_time' => '11:00',
    'currency' => 'RUB',
    'payment_mode' => 'FULL',
    'tax_enabled' => true,
    'tax_rate' => 2,
]));

$profile = object_profile_for_room($roomId);
check('время заезда из настроек объекта', ($profile['checkin_time'] ?? '') === '15:00', (string)($profile['checkin_time'] ?? ''));
check('время выезда из настроек объекта', ($profile['checkout_time'] ?? '') === '11:00');
check('турналог из настроек объекта', !empty($profile['tax_enabled']) && (float)($profile['tax_rate'] ?? 0) === 2.0);

// Номер без настроек возвращает пустой профиль, а не падает.
$pdo->prepare('INSERT INTO room_types (object_id, name, code) VALUES (?,?,?)')
    ->execute([$objectId, 'Пустая', 'EMP']);
$emptyType = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO rooms (room_type_id, direction_id, name, floor) VALUES (?,?,?,?)')
    ->execute([$emptyType, $dirA, '102', '1']);
$emptyRoom = (int)$pdo->lastInsertId();
check('номер без профиля не ломается', is_array(object_profile_for_room($emptyRoom)));

check('своя локация доступна', can_touch_location($locA));
check('чужая локация закрыта', !can_touch_location($locB));

echo $fail === 0 ? "все проверки пройдены\n" : "провалено: $fail\n";
exit($fail === 0 ? 0 : 1);
