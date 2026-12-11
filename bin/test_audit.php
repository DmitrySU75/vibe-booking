<?php
declare(strict_types=1);

/**
 * Журнал изменений: запись события, вход владельца, границы периода, очистка.
 * Запуск: php bin/test_audit.php
 */

$tmp = sys_get_temp_dir() . '/booking-audit-' . bin2hex(random_bytes(4));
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

$_SERVER['HTTP_X_VIBE_USER_ID'] = '1183';
$_SERVER['HTTP_X_VIBE_USER_NAME'] = 'Владелец';
$_SERVER['HTTP_X_VIBE_USER_ROLE'] = 'ADMIN';

// Запись владельца создаём заранее, чтобы вход сразу писался с итоговой ролью.
$pdo->exec("INSERT INTO staff (vibe_user_id, name, role, active) VALUES (1183, 'Владелец', 'DEV', 1)");

$user = current_user();
check('владелец определён', is_array($user) && (int)$user['id'] > 0, var_export($user, true));
$GLOBALS['APP_CONFIG']['owner_vibe_ids'] = [1183];

check('владелец распознан', is_owner());
check('журнал доступен владельцу', audit_can_view());

$rows = $pdo->query("SELECT * FROM audit_log WHERE scope = 'auth' AND action = 'login'")->fetchAll();
check('вход владельца записан', count($rows) === 1, 'записей: ' . count($rows));
if ($rows) {
    check('роль в записи входа', (string)$rows[0]['actor_role'] === 'DEV', (string)$rows[0]['actor_role']);
    check('автор в записи входа', (int)$rows[0]['actor_id'] === (int)$user['id']);
}

audit_login_once($user, 'gateway');
$count = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE scope = 'auth'")->fetchColumn();
check('повторный вход не дублируется', $count === 1, 'записей: ' . $count);

audit_write([
    'scope' => 'direction',
    'action' => 'update',
    'entity_id' => 7,
    'field' => 'min_stay_min',
    'old_value' => '120',
    'new_value' => '180',
]);
$row = $pdo->query("SELECT * FROM audit_log WHERE scope = 'direction'")->fetch();
check('событие справочника записано', (bool)$row);
if ($row) {
    check('старое значение', (string)$row['old_value'] === '120', (string)$row['old_value']);
    check('новое значение', (string)$row['new_value'] === '180', (string)$row['new_value']);
    check('автор события', (int)$row['actor_id'] === (int)$user['id']);
}

$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));
$pdo->exec("INSERT INTO audit_log (created_at, actor_name, scope, action, field, new_value)
    VALUES ('" . $yesterday . " 23:30:00', 'Тест', 'setting', 'update', 'prepay', '30')");

$q = audit_query(['from' => $yesterday, 'to' => $yesterday, 'scope' => 'setting']);
check('последний день периода не теряется', $q['total'] === 1, 'найдено: ' . $q['total']);

$q = audit_query(['from' => $today, 'to' => $today, 'scope' => 'setting']);
check('сегодняшняя выборка без вчерашней записи', $q['total'] === 0, 'найдено: ' . $q['total']);

$before = audit_count_range($yesterday, $yesterday);
check('подсчёт перед очисткой', $before === 1, 'насчитано: ' . $before);
$deleted = audit_purge_range($yesterday, $yesterday);
check('очистка удалила запись', $deleted === 1, 'удалено: ' . $deleted);
$left = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE scope = 'setting'")->fetchColumn();
check('очистка не тронула остальное', $left === 0, 'осталось: ' . $left);

$all = (int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
check('журнал сохранил прочие события', $all >= 2, 'всего: ' . $all);

echo $fail === 0 ? "\nвсе проверки пройдены\n" : "\nпровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
