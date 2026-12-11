<?php
declare(strict_types=1);

/**
 * Изоляция бизнесов: сотрудник видит только свои направления, разработчик — все.
 * Запуск: php bin/test_scope_isolation.php <unassigned|assigned|dev>
 */

$mode = $argv[1] ?? 'unassigned';
$role = $mode === 'dev' ? 'DEV' : 'DIRECTOR';

$tmp = sys_get_temp_dir() . '/booking-scope-' . bin2hex(random_bytes(4));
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

$pdo = db();
$staffId = (int)$pdo->query("SELECT id FROM staff WHERE vibe_user_id = 900001")->fetchColumn();
if ($staffId <= 0) {
    $pdo->exec("INSERT INTO staff (vibe_user_id, name, role, active) VALUES (900001, 'Тест', '" . $role . "', 1)");
    $staffId = (int)$pdo->lastInsertId();
} else {
    $pdo->exec("UPDATE staff SET role = '" . $role . "' WHERE id = " . $staffId);
}

require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/scope.php';

$dirIds = array_map('intval', $pdo->query('SELECT id FROM directions ORDER BY id LIMIT 2')->fetchAll(PDO::FETCH_COLUMN));
if ($dirIds === []) {
    echo "нет направлений в базе\n";
    exit(1);
}

if ($mode === 'assigned') {
    $pdo->exec('INSERT INTO staff_directions (staff_id, direction_id) VALUES (' . $staffId . ',' . $dirIds[0] . ')');
}

$fail = 0;
function check(string $title, bool $ok): void
{
    global $fail;
    echo ($ok ? '  ok   ' : '  FAIL '), $title, PHP_EOL;
    if (!$ok) {
        $fail++;
    }
}

$scope = scope_directions();
if ($mode === 'dev') {
    check('разработчик видит все направления', $scope === null);
    check('разработчик может трогать любое направление', can_touch_direction($dirIds[0]));
} elseif ($mode === 'assigned') {
    check('сотрудник видит только своё направление', $scope === [$dirIds[0]]);
    check('чужое направление недоступно', !can_touch_direction((int)($dirIds[1] ?? 0) ?: 999999));
    check('селект содержит только свои', count(directions_available()) === 1);
} else {
    check('без назначений ничего не видно', $scope === []);
    check('селект направлений пуст', directions_available() === []);
    check('селект локаций пуст', locations_available() === []);
    check('работа с направлением запрещена', !can_touch_direction($dirIds[0]));
}

echo PHP_EOL, 'Режим: ', $mode, ', ошибок: ', $fail, PHP_EOL;
exit($fail > 0 ? 1 : 0);
