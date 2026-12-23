<?php
declare(strict_types=1);

/**
 * Главный контакт группы: выбор по позициям, наследование в брони.
 * Запуск: php bin/test_group_guest.php
 */

$tmp = sys_get_temp_dir() . '/group-guest-' . bin2hex(random_bytes(4));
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
require __DIR__ . '/../src/group.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/services.php';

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
foreach (['101', '102', '103', '104'] as $roomName) {
    $pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')
        ->execute([$typeId, $roomName, 'ACTIVE']);
    $roomIds[] = (int)$pdo->lastInsertId();
}

$alex = guest_save(null, ['last_name' => 'Котов', 'first_name' => 'Владимир', 'phone' => '+79001112233']);
$other = guest_save(null, ['last_name' => 'Иванова', 'first_name' => 'Ольга', 'phone' => '+79004445566']);
check('гости созданы', $alex > 0 && $other > 0);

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

$b1 = $make($roomIds[0], '2026-06-01', '2026-06-02', $alex);
$b2 = $make($roomIds[1], '2026-06-01', '2026-06-02', $alex);
$b3 = $make($roomIds[2], '2026-06-01', '2026-06-02', $other);
$b4 = $make($roomIds[3], '2026-06-01', '2026-06-02', 0);

$pdo->prepare("INSERT INTO booking_groups (code, location_id, date_in, date_out, kind, adults, children, status, total, discount_pct, source, created_by, created_at)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW())")
    ->execute(['G-TEST-1', $locId, '2026-06-01', '2026-06-02', 'NIGHT', 4, 0, 'CONFIRMED', 0, 0, 'MANUAL', 'tester']);
$groupId = (int)$pdo->lastInsertId();
$pdo->prepare('UPDATE bookings SET group_id = ? WHERE id IN (?,?,?,?)')
    ->execute([$groupId, $b1, $b2, $b3, $b4]);

$rows = $pdo->prepare('SELECT guest_id FROM bookings WHERE group_id = ?');
$rows->execute([$groupId]);
$candidate = group_guest_candidate($rows->fetchAll());
check('главный гость — самый частый контакт', $candidate === $alex, (string)$candidate);
check('у группы гость ещё пуст', (int)(group_get($groupId)['guest_id'] ?? 0) === 0);

$filled = group_fill_guest($groupId, true);
check('fill вернул гостя', (int)($filled['guest_id'] ?? 0) === $alex, (string)($filled['guest_id'] ?? ''));
check('гость записан в группу', (int)(group_get($groupId)['guest_id'] ?? 0) === $alex);

$guests = [];
foreach ($pdo->query("SELECT id, guest_id FROM bookings WHERE group_id = " . $groupId)->fetchAll() as $row) {
    $guests[(int)$row['id']] = (int)$row['guest_id'];
}
check('позиция без гостя получила главного', $guests[$b4] === $alex, (string)$guests[$b4]);
check('позиция со своим гостем не тронута', $guests[$b3] === $other, (string)$guests[$b3]);

$again = group_fill_guest($groupId, true);
check('повторный запуск ничего не меняет', (int)$again['changed'] === 0, (string)$again['changed']);

$pdo->prepare("INSERT INTO booking_groups (code, location_id, date_in, date_out, kind, adults, children, status, total, discount_pct, source, created_by, created_at)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW())")
    ->execute(['G-TEST-2', $locId, '2026-07-01', '2026-07-02', 'NIGHT', 1, 0, 'CONFIRMED', 0, 0, 'MANUAL', 'tester']);
$emptyGroupId = (int)$pdo->lastInsertId();
$empty = group_fill_guest($emptyGroupId, false);
check('группа без позиций — гостя нет', $empty['guest_id'] === null, (string)($empty['guest_id'] ?? 'null'));

check('кандидат при пустом списке — null', group_guest_candidate([]) === null);

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено: $fail\n";
exit($fail === 0 ? 0 : 1);
