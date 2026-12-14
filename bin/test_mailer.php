<?php
declare(strict_types=1);

/**
 * Проверки почтовой конфигурации и постановки уведомлений в очередь.
 * Запуск: php bin/test_mailer.php
 */

$tmp = sys_get_temp_dir() . '/booking-mailer-' . bin2hex(random_bytes(4));
mkdir($tmp, 0770, true);
touch($tmp . '/booking.sqlite');

$config = require __DIR__ . '/../src/config.php';
$config['storage_dir'] = $tmp;
$config['db'] = ['driver' => 'sqlite'];
$GLOBALS['APP_CONFIG'] = $config;

date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/audit.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/group.php';
require __DIR__ . '/../src/mailer.php';
require __DIR__ . '/../src/notify.php';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL '), $name, PHP_EOL;
    if (!$ok) {
        $failures++;
    }
}

$pdo = db();
$pdo->exec("INSERT INTO locations (name, code, sort, active) VALUES ('Почтовая база','pm',10,1)");
$locId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO objects (name, address, location_id, active) VALUES ('Объект','',$locId,1)");
$objId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO directions (location_id, name, kind) VALUES ($locId,'Номера','DAY')");
$dirId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO room_types (object_id, name, base_price, min_stay) VALUES ($objId,'Стандарт',2000,1)");
$typeId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO rooms (room_type_id, name, direction_id) VALUES ($typeId,'101',$dirId)");
$roomId = (int)$pdo->lastInsertId();

// Старый формат ключей формы без флажка enabled.
$legacyMail = ['host' => 'smtp.yandex.ru', 'port' => 465, 'secure' => 'ssl',
    'user' => 'booking@example.ru', 'pass' => 'secret', 'from' => 'booking@example.ru'];
$pdo->prepare("INSERT INTO setting_values (scope_type, scope_id, `key`, value) VALUES ('location', ?, 'mail', ?)")
    ->execute([$locId, json_encode($legacyMail)]);

$cfg = mail_config($locId);
check('старые ключи user/from нормализованы', $cfg['username'] === 'booking@example.ru' && $cfg['from_email'] === 'booking@example.ru');
check('заполненный ящик считается включённым', $cfg['enabled'] === true);
check('глобальный конфиг не подмешивает локацию', mail_config()['host'] === '');

$booking = booking_create([
    'room_id' => $roomId, 'date_in' => date('Y-m-d', strtotime('+5 days')),
    'date_out' => date('Y-m-d', strtotime('+7 days')), 'status' => 'CONFIRMED',
    'total' => 4000, 'created_by' => 'Тест', 'guest_id' => null,
]);
check('бронь создана', ($booking['ok'] ?? false) === true, (string)($booking['error'] ?? ''));
$bid = (int)$booking['id'];
check('локация брони определена', booking_location_id($bid) === $locId);

// Добавим e-mail гостю и администратору локации.
$guestId = guest_save(null, ['last_name' => 'Тестов', 'first_name' => 'Гость', 'email' => 'guest@example.ru']);
$pdo->prepare("UPDATE bookings SET guest_id = ? WHERE id = ?")->execute([$guestId, $bid]);
$legacyMail['admin_email'] = 'admin@example.ru';
$pdo->prepare("UPDATE setting_values SET value = ? WHERE scope_type = 'location' AND scope_id = ? AND `key` = 'mail'")
    ->execute([json_encode($legacyMail), $locId]);

notify_event('booking_created', $bid);
$recipients = $pdo->query("SELECT recipient FROM notifications WHERE booking_id = $bid ORDER BY recipient")->fetchAll(PDO::FETCH_COLUMN);
check('в очередь встали письма гостю и администратору', $recipients === ['admin@example.ru', 'guest@example.ru'], implode(',', $recipients));

$explicitOff = $legacyMail;
$explicitOff['enabled'] = false;
$pdo->prepare("UPDATE setting_values SET value = ? WHERE scope_type = 'location' AND scope_id = ? AND `key` = 'mail'")
    ->execute([json_encode($explicitOff), $locId]);
check('явное выключение уважается', notify_enabled('booking_created', 'guest', $locId) === false);

echo PHP_EOL, 'Проверок: 8, ошибок: ', $failures, PHP_EOL;
exit($failures > 0 ? 1 : 0);
