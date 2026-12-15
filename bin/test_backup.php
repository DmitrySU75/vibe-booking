<?php
declare(strict_types=1);

/**
 * Бэкап: архив содержит базу, storage и манифест; гейт обновления требует
 * свежий архив; старые архивы удаляются по сроку хранения.
 * Запуск: php bin/test_backup.php
 */

$tmp = sys_get_temp_dir() . '/booking-backup-' . bin2hex(random_bytes(4));
mkdir($tmp, 0770, true);

$config = require __DIR__ . '/../src/config.php';
$config['storage_dir'] = $tmp;
$config['db'] = ['driver' => 'sqlite'];
$config['backup_dir'] = $tmp . '/backups';
$config['backup_keep_days'] = 14;
$config['backup_max_age_hours'] = 30;
$GLOBALS['APP_CONFIG'] = $config;

date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');
$_SESSION = [];

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/dump.php';
require __DIR__ . '/../src/zip.php';
require __DIR__ . '/../src/git.php';
require __DIR__ . '/../src/backup.php';

$fail = 0;
function check(string $title, bool $ok, string $detail = ''): void
{
    global $fail;
    if ($ok) {
        echo "  ok   $title\n";
        return;
    }
    $fail++;
    echo "  FAIL $title" . ($detail !== '' ? " — $detail" : '') . "\n";
}

$pdo = db();
$pdo->prepare('INSERT INTO guests (last_name, first_name, phone) VALUES (?,?,?)')
    ->execute(['Бэкапов', 'Тест', '+79001112233']);
file_put_contents($tmp . '/app.log', "тестовая строка лога\n");
file_put_contents($tmp . '/amenities-test.txt', str_repeat('a', 1000));

$result = backup_create();
check('бэкап создан', !empty($result['ok']), (string)($result['error'] ?? ''));
$archive = (string)($result['path'] ?? '');
check('файл архива существует', $archive !== '' && is_file($archive));
check('расширение zip', str_ends_with($archive, '.zip'));

$entries = zip_entries($archive);
check('в архиве есть дамп базы', isset($entries['db/dump.sql']));
check('в архиве есть манифест', isset($entries['manifest.json']));
check('в архиве есть файл SQLite', isset($entries['db/booking.sqlite']));
check('в архиве есть storage', isset($entries['storage/app.log']));
check('архив не включает сам себя', !isset($entries['storage/backups/' . basename($archive)]));

$work = $tmp . '/unzip';
$written = zip_extract($archive, $work);
check('архив распаковывается', $written !== []);
$manifest = json_decode((string)@file_get_contents($work . '/manifest.json'), true);
check('манифест читается', is_array($manifest) && ($manifest['driver'] ?? '') === 'sqlite');
check('в дампе есть данные', str_contains((string)@file_get_contents($work . '/db/dump.sql'), 'Бэкапов'));

check('свежий бэкап проходит гейт', backup_is_fresh());
check('архив виден в списке', (backup_latest()['name'] ?? '') === basename($archive));

$config['backup_dir'] = $tmp . '/empty-backups';
$GLOBALS['APP_CONFIG'] = $config;
mkdir($tmp . '/empty-backups', 0770, true);
check('без архива гейт закрыт', !backup_is_fresh());

$config['backup_dir'] = $tmp . '/backups';
$GLOBALS['APP_CONFIG'] = $config;
$old = $tmp . '/backups/booking-old.zip';
copy($archive, $old);
touch($old, time() - 20 * 86400);
$removed = backup_prune();
check('старый архив удалён', $removed === 1 && !is_file($old));
check('свежий архив остался', is_file($archive));

// Разбор дампа: точка с запятой внутри значения не делит запрос.
$statements = sql_split("INSERT INTO t (a) VALUES ('x;y');\nINSERT INTO t (a) VALUES ('z');");
check('split сохраняет строку с точкой с запятой', count($statements) === 2, 'получено ' . count($statements));
check('split не режет значение', str_contains($statements[0] ?? '', "'x;y'"));

echo PHP_EOL, 'Ошибок: ', $fail, PHP_EOL;
exit($fail > 0 ? 1 : 0);
