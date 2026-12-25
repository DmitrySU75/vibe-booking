<?php
declare(strict_types=1);

/**
 * Переключатель «Показывать отключённых» виден только разработчику.
 * Запуск: php bin/test_staff_toggle.php
 */

$tmp = sys_get_temp_dir() . '/booking-staff-test-' . bin2hex(random_bytes(4));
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

$role = ($argv[1] ?? '') === 'DEV' ? 'DEV' : 'DIRECTOR';

$pdo = db();
$pdo->exec("INSERT INTO staff (vibe_user_id, name, role, active) VALUES (900001, 'Разработчик Тест', '" . $role . "', 1)");
$pdo->exec("INSERT INTO staff (vibe_user_id, name, role, active) VALUES (900002, 'Отключённый Сотрудник', 'FRONTDESK', 0)");

require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/scope.php';
require __DIR__ . '/../src/audit.php';
require __DIR__ . '/../src/routes/public.php';
require __DIR__ . '/../src/routes/pages.php';

$fail = 0;
function check(string $title, bool $ok): void
{
    global $fail;
    echo ($ok ? '  ok   ' : '  FAIL '), $title, PHP_EOL;
    if (!$ok) {
        $fail++;
    }
}

function render_staff(): string
{
    ob_start();
    page_staff();
    return (string)ob_get_clean();
}

if ($role === 'DEV') {
    $_GET = [];
    $html = render_staff();
    check('DEV: переключатель есть', str_contains($html, 'Показывать отключённых (1)'));
    check('DEV: по умолчанию отключённый скрыт', !str_contains($html, 'Отключённый Сотрудник'));
    check('DEV: активный виден', str_contains($html, 'Разработчик Тест'));

    $_GET = ['show' => 'inactive'];
    $html = render_staff();
    check('DEV + show: отключённый виден', str_contains($html, 'Отключённый Сотрудник'));
    check('DEV + show: обратная ссылка', str_contains($html, 'Показывать только активных'));
} else {
    $_GET = [];
    $html = render_staff();
    check('DIRECTOR: переключателя нет', !str_contains($html, 'Показывать отключённых'));
    check('DIRECTOR: отключённый скрыт', !str_contains($html, 'Отключённый Сотрудник'));
    check('DIRECTOR: активный виден', str_contains($html, 'Разработчик Тест'));
    check('DIRECTOR: даже с параметром show переключателя нет', !str_contains(render_staff(), 'Показывать отключённых'));
}

echo PHP_EOL, 'Роль: ', $role, ', ошибок: ', $fail, PHP_EOL;
exit($fail > 0 ? 1 : 0);
