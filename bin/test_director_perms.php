<?php
declare(strict_types=1);

/**
 * Управляющий (DIRECTOR) теряет системные права, но сохраняет управленческие.
 * Запуск: php bin/test_director_perms.php
 */

$role = ($argv[1] ?? '') === 'DEV' ? 'DEV' : 'DIRECTOR';

$tmp = sys_get_temp_dir() . '/booking-perms-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0770, true);

$config = require __DIR__ . '/../src/config.php';
$config['storage_dir'] = $tmp;
$config['db'] = ['driver' => 'sqlite'];
$GLOBALS['APP_CONFIG'] = $config;

date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';

$_SERVER['HTTP_X_VIBE_USER_ID'] = '900001';
$_SERVER['HTTP_X_VIBE_USER_NAME'] = 'Тест';

db()->exec("INSERT INTO staff (vibe_user_id, name, role, active) VALUES (900001, 'Тест', '" . $role . "', 1)");

$fail = 0;
function check(string $title, bool $ok): void
{
    global $fail;
    echo ($ok ? '  ok   ' : '  FAIL '), $title, PHP_EOL;
    if (!$ok) {
        $fail++;
    }
}

$system = ['settings.manage', 'staff.manage', 'channels.manage'];
$manage = ['grid.view', 'booking.view', 'booking.create', 'booking.edit', 'booking.cancel',
    'guest.view', 'guest.edit', 'payment.view', 'payment.edit',
    'rooms.view', 'rooms.edit', 'rates.view', 'rates.edit',
    'reports.view', 'channels.view'];

if ($role === 'DEV') {
    foreach (array_merge($system, $manage) as $perm) {
        check('DEV имеет ' . $perm, can($perm));
    }
} else {
    foreach ($system as $perm) {
        check('DIRECTOR без ' . $perm, !can($perm));
    }
    foreach ($manage as $perm) {
        check('DIRECTOR имеет ' . $perm, can($perm));
    }
}

echo PHP_EOL, 'Роль: ', $role, ', ошибок: ', $fail, PHP_EOL;
exit($fail > 0 ? 1 : 0);
