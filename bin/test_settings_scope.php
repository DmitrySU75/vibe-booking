<?php
declare(strict_types=1);

/**
 * Многоуровневые настройки: наследование правил, отсутствие наследования
 * интеграций, права управляющего. Запуск: php bin/test_settings_scope.php
 */

$tmp = sys_get_temp_dir() . '/booking-settings-' . bin2hex(random_bytes(4));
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

// Сотрудник и заголовки нужны до первой записи в журнал: current_user()
// кешируется в рамках процесса.
$pdo->exec("INSERT INTO staff (vibe_user_id, name, role, active) VALUES (88001, 'Управляющий', 'DIRECTOR', 1)");
$staffId = (int)$pdo->lastInsertId();
$_SERVER['HTTP_X_VIBE_USER_ID'] = '88001';
$_SERVER['HTTP_X_VIBE_USER_NAME'] = 'Управляющий';
$_SERVER['HTTP_X_VIBE_USER_ROLE'] = 'MEMBER';

$pdo->exec("INSERT INTO locations (name, code, sort, active) VALUES ('Локация А', 'a', 901, 1)");
$locA = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO locations (name, code, sort, active) VALUES ('Локация Б', 'b', 902, 1)");
$locB = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO directions (location_id, name, kind, sort, active) VALUES ($locA, 'Направление А1', 'DAY', 901, 1)");
$dirA = (int)$pdo->lastInsertId();

// Наследование правил: направление → локация → общие.
setting_set_at('global', 0, 'prepay_ttl_minutes', '60');
check('правило берётся из общих', setting_eff('prepay_ttl_minutes', $locA, $dirA)['value'] === '60');
setting_set_at('location', $locA, 'prepay_ttl_minutes', '30');
check('локация переопределяет общие', setting_eff('prepay_ttl_minutes', $locA, $dirA)['value'] === '30');
check('другая локация не затронута', setting_eff('prepay_ttl_minutes', $locB, null)['value'] === '60');
setting_set_at('direction', $dirA, 'prepay_ttl_minutes', '15');
check('направление переопределяет локацию', setting_eff('prepay_ttl_minutes', $locA, $dirA)['value'] === '15');
setting_unset_at('direction', $dirA, 'prepay_ttl_minutes');
check('сброс возвращает значение локации', setting_eff('prepay_ttl_minutes', $locA, $dirA)['value'] === '30');
check('источник значения — локация', setting_eff('prepay_ttl_minutes', $locA, $dirA)['source'] === 'location');

// Интеграции не наследуются.
check('интеграция без локации не читается', setting_eff('mail', null, null)['value'] === null);
setting_set_at('location', $locA, 'mail', '{"host":"a"}');
check('интеграция читается у своей локации', setting_eff('mail', $locA)['value'] === '{"host":"a"}');
check('у другой локации интеграции нет', setting_eff('mail', $locB)['value'] === null);
check('интеграция не берёт значение общих', setting_set_at('global', 0, 'one_c', '{"url":"x"}') === null
    && setting_eff('one_c', $locB)['value'] === null);

// Права управляющего: только своя локация и её направления.
$pdo->exec("INSERT INTO staff_directions (staff_id, direction_id) VALUES ($staffId, $dirA)");

check('своя локация доступна', setting_can_manage('location', $locA, 0));
check('своё направление доступно', setting_can_manage('direction', $locA, $dirA));
check('чужая локация закрыта', !setting_can_manage('location', $locB, 0));
check('общие закрыты управляющему', !setting_can_manage('global', 0, 0));

echo $fail === 0 ? "\nвсе проверки пройдены\n" : "\nпровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
