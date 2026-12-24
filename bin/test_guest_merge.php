<?php
declare(strict_types=1);

/**
 * Ручное объединение клиентов: бэкап, перенос броней и групп, дополнение полей.
 * Запуск: php bin/test_guest_merge.php
 */

$tmp = sys_get_temp_dir() . '/guest-merge-' . bin2hex(random_bytes(4));
mkdir($tmp, 0770, true);

$config = require __DIR__ . '/../src/config.php';
$config['storage_dir'] = $tmp;
$config['db'] = ['driver' => 'sqlite'];
$config['backup_dir'] = $tmp . '/backups';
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
require __DIR__ . '/../src/group.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/services.php';
require __DIR__ . '/../src/dump.php';
require __DIR__ . '/../src/zip.php';
require __DIR__ . '/../src/backup.php';

$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;
    if ($ok) {
        echo "ok   $name\n";
        return;
    }
    $fail++;
    echo "FAIL $name" . ($detail !== '' ? ' — ' . $detail : '') . "\n";
}

$pdo = db();
$pdo->prepare('INSERT INTO locations (name, code) VALUES (?,?)')->execute(['Энергетик', 'ENERGETIK']);
$locId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')->execute(['Объект', '', $locId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children,
    base_price, weekend_price) VALUES (?,?,?,?,?,?,?)')
    ->execute([$objectId, 'Стандарт', 'STD', 2, 0, 3000, 3000]);
$typeId = (int)$pdo->lastInsertId();
$roomIds = [];
foreach (['101', '102'] as $name) {
    $pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')->execute([$typeId, $name, 'ACTIVE']);
    $roomIds[] = (int)$pdo->lastInsertId();
}

// Основная карточка без телефона, вторая — с телефоном и почтой.
$main = guest_save(null, ['last_name' => 'Петров', 'first_name' => 'Иван', 'phone' => '']);
$dup = guest_save(null, ['last_name' => 'Петров', 'first_name' => 'Иван', 'phone' => '8-912-044-74-44', 'email' => 'petrov@example.com']);
check('карточки созданы', $main > 0 && $dup > 0 && $main !== $dup);

$make = static function (int $roomId, string $in, string $out, int $guest): int {
    $res = booking_create([
        'room_id' => $roomId, 'date_in' => $in, 'date_out' => $out, 'kind' => 'NIGHT',
        'adults' => 1, 'status' => 'CONFIRMED', 'source' => 'MANUAL', 'guest_id' => $guest,
    ]);
    if (!$res['ok']) {
        throw new RuntimeException((string)$res['error']);
    }
    return (int)$res['id'];
};
$b1 = $make($roomIds[0], '2026-08-01', '2026-08-03', $main);
$b2 = $make($roomIds[1], '2026-09-01', '2026-09-03', $dup);

$pdo->prepare("INSERT INTO booking_groups (code, guest_id, location_id, date_in, date_out, kind, adults, children, status, total, discount_pct, source, created_by, created_at)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())")
    ->execute(['G-MERGE-1', $dup, $locId, '2026-09-01', '2026-09-03', 'NIGHT', 1, 0, 'CONFIRMED', 0, 0, 'MANUAL', 'tester']);
$groupId = (int)$pdo->lastInsertId();

// Меньше двух карточек — отказ
$single = guest_merge($main, [$main], 'tester');
check('одна карточка не объединяется', empty($single['ok']), (string)($single['error'] ?? ''));

$before = (int)$pdo->query('SELECT COUNT(*) FROM guests')->fetchColumn();
$res = guest_merge($main, [$main, $dup], 'tester');
check('объединение прошло', !empty($res['ok']), (string)($res['error'] ?? ''));
check('создан бэкап', (string)($res['backup'] ?? '') !== '', (string)($res['backup'] ?? ''));
$backupPath = ($config['backup_dir']) . '/' . (string)($res['backup'] ?? '');
check('файл бэкапа на диске', $res['backup'] !== '' && is_file($backupPath) && filesize($backupPath) > 0, $backupPath);
check('перенесена одна бронь', (int)$res['moved_bookings'] === 1, (string)$res['moved_bookings']);
check('перенесена группа', (int)$res['moved_groups'] === 1, (string)$res['moved_groups']);
check('удалена одна карточка', (int)$res['removed'] === 1, (string)$res['removed']);
check('гостей стало меньше на одну', (int)$pdo->query('SELECT COUNT(*) FROM guests')->fetchColumn() === $before - 1);

$left = guest_get($main);
check('телефон перенесён в основную', (string)$left['phone'] === '+7 (912) 044-74-44', (string)$left['phone']);
check('почта перенесена в основную', (string)$left['email'] === 'petrov@example.com', (string)$left['email']);
check('на основной две брони', (int)$pdo->query('SELECT COUNT(*) FROM bookings WHERE guest_id = ' . $main)->fetchColumn() === 2);
check('группа перешла на основную', (int)$pdo->query('SELECT COUNT(*) FROM booking_groups WHERE guest_id = ' . $main)->fetchColumn() === 1);
check('дубля больше нет', guest_get($dup) === null);
check('битых ссылок нет', (int)$pdo->query('SELECT COUNT(*) FROM bookings WHERE guest_id > 0 AND guest_id NOT IN (SELECT id FROM guests)')->fetchColumn() === 0);
check('заполненные поля перечислены', in_array('phone', (array)$res['filled'], true) && in_array('email', (array)$res['filled'], true),
    implode(',', (array)$res['filled']));

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено: $fail\n";
exit($fail === 0 ? 0 : 1);
