<?php
declare(strict_types=1);

/**
 * Юрлица: миграция, определение по направлению, права управляющего,
 * фиксация юрлица в брони.
 * Запуск: php bin/test_companies.php unassigned|assigned
 */

$mode = $argv[1] ?? 'assigned';

$tmp = sys_get_temp_dir() . '/booking-companies-' . bin2hex(random_bytes(4));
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
$companies = companies_all();
check('миграция создала юрлица', count($companies) >= 3, 'найдено: ' . count($companies));

$pdo->exec("INSERT INTO locations (name, code, sort, active) VALUES ('Тестовая база «Энергетик»', 't-energy', 900, 1)");
$locId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO directions (location_id, name, kind, sort, active) VALUES ($locId, 'Тест-направление', 'DAY', 900, 1)");
$dirId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO room_types (object_id, name, base_price) VALUES (1, 'Тест-категория', 1000)");
$typeId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO rooms (room_type_id, name, direction_id, status) VALUES ($typeId, 'Домик', $dirId, 'ACTIVE')");
$roomId = (int)$pdo->lastInsertId();

companies_backfill($pdo);
$loc = $pdo->query("SELECT company_id FROM locations WHERE id = $locId")->fetch();
check('локация получила юрлицо', (int)($loc['company_id'] ?? 0) > 0, 'company_id: ' . (int)($loc['company_id'] ?? 0));

$company = company_for_direction($dirId);
check('юрлицо находится по направлению', $company !== null && (int)$company['id'] > 0);
$byRoom = company_for_room($roomId);
check('юрлицо находится по объекту', $byRoom !== null && (int)$byRoom['id'] === (int)$company['id']);

// Управляющий: доступ только к своему юрлицу.
$_SERVER['HTTP_X_VIBE_USER_ID'] = '77001';
$_SERVER['HTTP_X_VIBE_USER_NAME'] = 'Управляющий';
$_SERVER['HTTP_X_VIBE_USER_ROLE'] = 'MEMBER';
$pdo->exec("INSERT INTO staff (vibe_user_id, name, role, active) VALUES (77001, 'Управляющий', 'DIRECTOR', 1)");
$user = current_user();
$staffId = (int)($user['id'] ?? 0);

if ($mode === 'assigned') {
    $pdo->exec("INSERT INTO staff_directions (staff_id, direction_id) VALUES ($staffId, $dirId)");
}

$ids = user_company_ids();
if ($mode === 'assigned') {
    check('управляющий видит своё юрлицо', in_array((int)$company['id'], $ids, true), 'ids: ' . implode(',', $ids));
    check('управляющий правит своё юрлицо', can_manage_company((int)$company['id']));
    $other = 0;
    foreach (companies_all() as $c) {
        if ((int)$c['id'] !== (int)$company['id']) {
            $other = (int)$c['id'];
            break;
        }
    }
    check('чужое юрлицо недоступно', $other > 0 && !can_manage_company($other));
} else {
    check('без направлений юрлиц нет', $ids === [], 'ids: ' . implode(',', $ids));
    check('без направлений прав нет', !can_manage_company((int)$company['id']));
}

echo $fail === 0 ? "\nвсе проверки пройдены\n" : "\nпровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
