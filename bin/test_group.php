<?php
declare(strict_types=1);

/**
 * Тесты группового бронирования на временной SQLite-базе.
 * Запуск: php bin/test_group.php
 */

$tmp = sys_get_temp_dir() . '/booking-group-test-' . bin2hex(random_bytes(4));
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
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/payments.php';
require __DIR__ . '/../src/mailer.php';
require __DIR__ . '/../src/notify.php';
require __DIR__ . '/../src/one_c.php';
require __DIR__ . '/../src/group.php';

$failures = 0;
$checks = 0;

function check(string $name, bool $cond, string $detail = ''): void
{
    global $failures, $checks;
    $checks++;
    if ($cond) {
        echo "  ok   {$name}\n";
        return;
    }
    $failures++;
    echo "  FAIL {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
}

$pdo = db();

// Своя локация/категория/активы, чтобы не зависеть от демо-данных.
$pdo->exec("INSERT INTO objects (name, address) VALUES ('Тест', '')");
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, base_price, min_stay) VALUES (?,?,?,?,?)')
    ->execute([$objectId, 'Тестовая категория', 'TST', 1000, 1]);
$typeId = (int)$pdo->lastInsertId();

$roomIds = [];
foreach (['T-1', 'T-2', 'T-3'] as $name) {
    $pdo->prepare("INSERT INTO rooms (room_type_id, name, status, sort) VALUES (?,?,'ACTIVE',100)")
        ->execute([$typeId, $name]);
    $roomIds[$name] = (int)$pdo->lastInsertId();
}

$in = date('Y-m-d', strtotime('+60 days'));
$out = date('Y-m-d', strtotime('+62 days'));

echo "Агрегация статусов\n";
check('все подтверждены', group_status_aggregate(['CONFIRMED', 'CONFIRMED']) === 'CONFIRMED');
check('все отменены', group_status_aggregate(['CANCELLED', 'CANCELLED']) === 'CANCELLED');
check('часть отменена', group_status_aggregate(['CONFIRMED', 'CANCELLED']) === 'PARTIAL');
check('ожидает оплаты', group_status_aggregate(['AWAITING', 'CONFIRMED']) === 'AWAITING');
check('заезд', group_status_aggregate(['CHECKIN', 'CONFIRMED']) === 'CHECKIN');
check('закрыта', group_status_aggregate(['CHECKOUT', 'CHECKOUT']) === 'CLOSED');
check('пусто', group_status_aggregate([]) === 'DRAFT');

echo "Проверка пачки\n";
$checkRes = group_check_items([
    ['room_id' => $roomIds['T-1'], 'date_in' => $in, 'date_out' => $out],
    ['room_id' => $roomIds['T-2'], 'date_in' => $in, 'date_out' => $out],
]);
check('обе позиции свободны', $checkRes['ok'] === true, (string)json_encode($checkRes['errors'] ?? []));
check('сумма двух позиций', $checkRes['total'] === 4000.0, (string)$checkRes['total']);

echo "Создание группы\n";
$created = group_create([
    'date_in'   => $in,
    'date_out'  => $out,
    'items'     => [
        ['room_id' => $roomIds['T-1'], 'date_in' => $in, 'date_out' => $out],
        ['room_id' => $roomIds['T-2'], 'date_in' => $in, 'date_out' => $out],
    ],
    'status'     => 'CONFIRMED',
    'created_by' => 'Тест',
]);
check('группа создана', ($created['ok'] ?? false) === true, (string)($created['error'] ?? ''));
$groupId = (int)($created['id'] ?? 0);

$group = $groupId ? group_get($groupId) : null;
$items = $groupId ? group_items($groupId) : [];
check('две позиции', count($items) === 2);
check('обе привязаны к группе', count(array_filter($items, static fn(array $i): bool => (int)$i['group_id'] === $groupId)) === 2);
check('общий код группы', count(array_filter($items, static fn(array $i): bool => (string)$i['group_code'] === (string)$group['code'])) === 2);
check('итог группы', abs((float)($group['total'] ?? 0) - 4000.0) < 0.01, (string)($group['total'] ?? '0'));

echo "Отказ целиком\n";
$before = (int)$pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn();
$rejected = group_create([
    'items' => [
        ['room_id' => $roomIds['T-3'], 'date_in' => $in, 'date_out' => $out],
        ['room_id' => $roomIds['T-1'], 'date_in' => $in, 'date_out' => $out],
    ],
]);
$after = (int)$pdo->query('SELECT COUNT(*) FROM bookings')->fetchColumn();
check('группа отклонена', ($rejected['ok'] ?? true) === false);
check('ни одной частичной брони', $before === $after, "было {$before}, стало {$after}");

echo "Удержание\n";
$hold = hold_create([['room_id' => $roomIds['T-3'], 'date_in' => $in, 'date_out' => $out]], 'GTEST');
check('удержание выдано', ($hold['ok'] ?? false) === true, (string)($hold['error'] ?? ''));
check('актив заблокирован', room_is_free($roomIds['T-3'], $in, $out) === false);
check('своё удержание можно игнорировать', room_is_free($roomIds['T-3'], $in, $out, null, (string)$hold['hold_code']) === true);
hold_release((string)$hold['hold_code']);
check('после снятия свободен', room_is_free($roomIds['T-3'], $in, $out) === true);

$pdo->prepare('INSERT INTO holds (hold_code, group_code, room_id, date_from, date_to, kind, expires_at) VALUES (?,?,?,?,?,?,?)')
    ->execute(['HEXPIRED', '', $roomIds['T-3'], $in, $out, 'NIGHT', date('Y-m-d H:i:s', time() - 60)]);
check('истёкшее удержание не блокирует', room_is_free($roomIds['T-3'], $in, $out) === true);

echo "Изменение состава\n";
$added = $groupId ? group_add_item($groupId, ['room_id' => $roomIds['T-3'], 'date_in' => $in, 'date_out' => $out], 'Тест') : ['ok' => false];
check('позиция добавлена', ($added['ok'] ?? false) === true, (string)($added['error'] ?? ''));
check('в группе три позиции', count(group_items($groupId)) === 3);
check('итог пересчитан', abs((float)group_get($groupId)['total'] - 6000.0) < 0.01);

$removed = group_remove_item($groupId, (int)$items[0]['id'], 'Тест');
check('позиция снята', ($removed['ok'] ?? false) === true, (string)($removed['error'] ?? ''));
check('статус «частично»', (string)group_get($groupId)['status'] === 'PARTIAL', (string)group_get($groupId)['status']);
check('итог после снятия', abs((float)group_get($groupId)['total'] - 4000.0) < 0.01);

echo "Отмена группы\n";
$cancelled = group_cancel($groupId, 'Тестовая отмена', 'Тест');
check('отмена прошла', ($cancelled['ok'] ?? false) === true, (string)($cancelled['error'] ?? ''));
check('группа отменена', (string)group_get($groupId)['status'] === 'CANCELLED');
$alive = array_filter(group_items($groupId), static fn(array $i): bool => (string)$i['status'] !== 'CANCELLED');
check('живых позиций нет', count($alive) === 0);

echo "\nПроверок: {$checks}, ошибок: {$failures}\n";
exit($failures === 0 ? 0 : 1);
