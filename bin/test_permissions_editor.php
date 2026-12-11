<?php
declare(strict_types=1);

/**
 * Матрица прав: сохранённые изменения, неснимаемые права Разработчика, владелец.
 * Запуск: php bin/test_permissions_editor.php <каталог-данных> [overrides|owner-no]
 */

$dir = $argv[1] ?? (sys_get_temp_dir() . '/booking-perms-' . bin2hex(random_bytes(4)));
if (!is_dir($dir)) {
    mkdir($dir, 0770, true);
}
$mode = $argv[2] ?? '';

$config = require __DIR__ . '/../src/config.php';
$config['storage_dir'] = $dir;
$config['db'] = ['driver' => 'sqlite'];
$GLOBALS['APP_CONFIG'] = $config;

date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';

$_SERVER['HTTP_X_VIBE_USER_ID'] = $mode === 'owner-no' ? '999999' : '1183';
$_SERVER['HTTP_X_VIBE_USER_NAME'] = 'Тест';

db()->exec("INSERT OR IGNORE INTO staff (vibe_user_id, name, role, active) VALUES (1183, 'Владелец', 'DEV', 1)");

$fail = 0;
function check(string $title, bool $ok): void
{
    global $fail;
    echo ($ok ? '  ok   ' : '  FAIL '), $title, PHP_EOL;
    if (!$ok) {
        $fail++;
    }
}

if ($mode === 'overrides') {
    // Изменения записаны предыдущим прогоном.
    $manager = effective_permissions('MANAGER');
    check('MANAGER получил reports.view из сохранённых прав', in_array('reports.view', $manager, true));
    check('MANAGER потерял rates.edit по сохранённым правам', !in_array('rates.edit', $manager, true));

    $dev = effective_permissions('DEV');
    check('DEV сохранил settings.manage несмотря на снятие', in_array('settings.manage', $dev, true));
    check('DEV сохранил staff.manage несмотря на снятие', in_array('staff.manage', $dev, true));
    check('DEV получил право из сохранённых', in_array('booking.cancel', $dev, true));
} elseif ($mode === 'owner-no') {
    check('чужая учётка не владелец', is_owner() === false);
} else {
    check('владелец распознан', is_owner() === true);
    $manager = effective_permissions('MANAGER');
    check('MANAGER по конфигу с reports.view', in_array('reports.view', $manager, true));
    check('MANAGER по конфигу с rates.edit', in_array('rates.edit', $manager, true));
    check('DIRECTOR по конфигу без settings.manage', !in_array('settings.manage', effective_permissions('DIRECTOR'), true));
    check('DIRECTOR по конфигу с booking.cancel', in_array('booking.cancel', effective_permissions('DIRECTOR'), true));

    // Записываем изменения так, как это сделал бы редактор.
    setting_set('role_permissions', (string)json_encode([
        'MANAGER' => ['grid.view', 'booking.view', 'reports.view'],
        'DEV'     => ['booking.cancel'],
    ], JSON_UNESCAPED_UNICODE));
    check('изменения записаны', setting_get('role_permissions') !== '');
}

echo PHP_EOL, 'Режим: ', ($mode !== '' ? $mode : 'base'), ', ошибок: ', $fail, PHP_EOL;
exit($fail > 0 ? 1 : 0);
