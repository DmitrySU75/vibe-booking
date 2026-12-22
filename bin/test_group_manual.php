<?php
declare(strict_types=1);

/**
 * Ручная группировка броней: объединение выбранных, добавление по коду, вывод из группы.
 * Запуск: php bin/test_group_manual.php
 */

$tmp = sys_get_temp_dir() . '/group-manual-' . bin2hex(random_bytes(4));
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
$pdo->exec("INSERT INTO locations (name) VALUES ('Локация')");
$locId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')->execute(['Объект', '', $locId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children,
    base_price, weekend_price) VALUES (?,?,?,?,?,?,?)')
    ->execute([$objectId, 'Стандарт', 'STD', 2, 0, 3000, 3000]);
$typeId = (int)$pdo->lastInsertId();

$roomIds = [];
foreach (['101', '102', '103'] as $name) {
    $pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')
        ->execute([$typeId, $name, 'ACTIVE']);
    $roomIds[] = (int)$pdo->lastInsertId();
}

$make = static function (int $roomId, string $in, string $out, string $status = 'CONFIRMED'): int {
    $res = booking_create([
        'room_id'   => $roomId,
        'date_in'   => $in,
        'date_out'  => $out,
        'kind'      => 'NIGHT',
        'adults'    => 2,
        'children'  => 0,
        'status'    => $status,
        'source'    => 'MANUAL',
    ]);
    if (!$res['ok']) {
        throw new RuntimeException('Не удалось создать бронь: ' . (string)$res['error']);
    }
    return (int)$res['id'];
};

// Разные даты: автоматическое правило такие брони не объединяет.
$b1 = $make($roomIds[0], '2026-05-01', '2026-05-03');
$b2 = $make($roomIds[1], '2026-05-02', '2026-05-04');
$b3 = $make($roomIds[2], '2026-05-05', '2026-05-06');
$bCancelled = $make($roomIds[0], '2026-06-01', '2026-06-02', 'CANCELLED');

$one = group_create_from_bookings([$b1], 'tester');
check('одну бронь в группу не объединить', !$one['ok']);

$res = group_create_from_bookings([$b1, $b2], 'tester', 'Корпоратив');
check('группа из двух броней создана', $res['ok'], (string)($res['error'] ?? ''));
$groupId = (int)($res['group_id'] ?? 0);
check('код группы выдан', str_starts_with((string)($res['code'] ?? ''), 'G'));

$stmt = $pdo->prepare('SELECT id, group_id, group_code, total FROM bookings WHERE id IN (?,?)');
$stmt->execute([$b1, $b2]);
$bound = $stmt->fetchAll();
check('обе брони привязаны к группе', count($bound) === 2
    && (int)$bound[0]['group_id'] === $groupId
    && (int)$bound[1]['group_id'] === $groupId);

$group = group_get($groupId);
$expected = round((float)$bound[0]['total'] + (float)$bound[1]['total'], 2);
check('сумма группы равна сумме броней', abs((float)$group['total'] - $expected) < 0.01,
    'группа ' . (string)$group['total'] . ', брони ' . $expected);

$dup = group_create_from_bookings([$b1, $b3], 'tester');
check('бронь из группы нельзя объединить повторно', !$dup['ok']);

$code3 = (string)$pdo->query('SELECT code FROM bookings WHERE id = ' . $b3)->fetchColumn();
$attach = group_attach_booking($groupId, $code3, 'tester');
check('бронь добавлена в группу по коду', $attach['ok'], (string)($attach['error'] ?? ''));
check('в группе три позиции', count(group_items($groupId)) === 3);

$again = group_attach_booking($groupId, $code3, 'tester');
check('повторно ту же бронь не добавить', !$again['ok']);

$cancelledCode = (string)$pdo->query('SELECT code FROM bookings WHERE id = ' . $bCancelled)->fetchColumn();
$bad = group_attach_booking($groupId, $cancelledCode, 'tester');
check('отменённую бронь в группу не добавить', !$bad['ok']);

$missing = group_attach_booking($groupId, 'ZZZZZZZ', 'tester');
check('несуществующий код отклонён', !$missing['ok']);

$detach = group_detach_booking($b2, 'tester');
check('бронь выведена из группы', $detach['ok'], (string)($detach['error'] ?? ''));
$group = group_get($groupId);
$left = $pdo->prepare('SELECT COALESCE(SUM(total),0) FROM bookings WHERE group_id = ?');
$left->execute([$groupId]);
check('сумма группы пересчитана после вывода', abs((float)$group['total'] - (float)$left->fetchColumn()) < 0.01);
check('в группе осталось две позиции', count(group_items($groupId)) === 2);

$nothing = group_detach_booking($b2, 'tester');
check('повторный вывод отклонён', !$nothing['ok']);

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: {$fail}\n";
exit($fail === 0 ? 0 : 1);
