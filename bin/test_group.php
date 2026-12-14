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
require __DIR__ . '/../src/audit.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/payments.php';
require __DIR__ . '/../src/mailer.php';
require __DIR__ . '/../src/notify.php';
require __DIR__ . '/../src/one_c.php';
require __DIR__ . '/../src/group.php';
require __DIR__ . '/../src/b24_crm.php';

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
// Включаем Б24 до первого обращения к настройкам: проверяем очередь на всех группах.
setting_set('b24', (string)json_encode(['enabled' => true, 'webhook' => 'https://portal.bitrix24.ru/rest/1/testkey/', 'mode' => 'deal']));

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

echo "Автопересчёт по позициям, шапка, массовый статус и общая оплата\n";
$in2 = date('Y-m-d', strtotime('+70 days'));
$out2 = date('Y-m-d', strtotime('+72 days'));
$g2 = group_create([
    'date_in'    => $in2,
    'date_out'   => $out2,
    'items'      => [
        ['room_id' => $roomIds['T-1'], 'date_in' => $in2, 'date_out' => $out2],
        ['room_id' => $roomIds['T-2'], 'date_in' => $in2, 'date_out' => $out2],
        ['room_id' => $roomIds['T-3'], 'date_in' => $in2, 'date_out' => $out2],
    ],
    'status'     => 'CONFIRMED',
    'created_by' => 'Тест',
]);
check('вторая группа создана', ($g2['ok'] ?? false) === true, (string)($g2['error'] ?? ''));
$g2Id = (int)$g2['id'];
$g2Items = group_items($g2Id);

$upd = booking_update((int)$g2Items[0]['id'], ['status' => 'CHECKIN'], 'Тест');
check('позиция обновлена', ($upd['ok'] ?? false) === true);
check('шапка группы сама стала «Заезд»', (string)group_get($g2Id)['status'] === 'CHECKIN', (string)group_get($g2Id)['status']);

$cancelledPos = booking_cancel((int)$g2Items[2]['id'], 'Отказ по одному номеру', 'Тест');
check('позиция отменена напрямую', ($cancelledPos['ok'] ?? false) === true);
check('шапка группы сама стала «Часть снята»', (string)group_get($g2Id)['status'] === 'PARTIAL');

$guestId = guest_save(null, ['last_name' => 'Групповой', 'first_name' => 'Гость', 'phone' => '+79000000000']);
$hdr = group_update($g2Id, ['guest_id' => $guestId, 'discount_pct' => 10, 'comment' => 'Корпоратив'], 'Тест');
check('шапка сохранена', ($hdr['ok'] ?? false) === true, (string)($hdr['error'] ?? ''));
check('итог со скидкой 10%', abs((float)group_get($g2Id)['total'] - 3600.0) < 0.01, (string)group_get($g2Id)['total']);
check('гость перенесён на позиции', (int)booking_get((int)$g2Items[0]['id'])['guest_id'] === $guestId);

$overpay = group_pay($g2Id, 9999, 'CASH', '', 'Тест');
check('переплата отклонена', ($overpay['ok'] ?? true) === false);
$pay1 = group_pay($g2Id, 1800, 'CARD', 'предоплата', 'Тест');
check('первая оплата распределена', ($pay1['ok'] ?? false) === true, (string)($pay1['error'] ?? ''));
check('оплачено по группе 1800', abs(group_paid($g2Id) - 1800.0) < 0.01, (string)group_paid($g2Id));
check('по 900 на каждую живую позицию',
    abs(booking_paid((int)$g2Items[0]['id']) - 900.0) < 0.01 && abs(booking_paid((int)$g2Items[1]['id']) - 900.0) < 0.01);
$pay2 = group_pay($g2Id, 1800, 'CASH', '', 'Тест');
check('доплата закрывает остаток', ($pay2['ok'] ?? false) === true);
check('группа оплачена полностью', abs(group_paid($g2Id) - (float)group_get($g2Id)['total']) < 0.01);
$pay3 = group_pay($g2Id, 1, 'CASH', '', 'Тест');
check('повторная оплата сверх итога отклонена', ($pay3['ok'] ?? true) === false);

$bulk = group_set_status($g2Id, 'CHECKOUT', 'Тест');
check('массовый выезд прошёл', ($bulk['ok'] ?? false) === true, (string)($bulk['error'] ?? ''));
check('группа закрыта', (string)group_get($g2Id)['status'] === 'CLOSED');
$closedEdit = group_update($g2Id, ['discount_pct' => 20], 'Тест');
check('закрытая шапка не редактируется', ($closedEdit['ok'] ?? true) === false);

echo "Одна сделка на группу в Б24\n";
$outboxBefore = (int)$pdo->query('SELECT COUNT(*) FROM b24_outbox')->fetchColumn();
$g3 = group_create([
    'date_in'    => $in,
    'date_out'   => $out,
    'guest_id'   => $guestId,
    'items'      => [
        ['room_id' => $roomIds['T-1'], 'date_in' => $in, 'date_out' => $out],
        ['room_id' => $roomIds['T-2'], 'date_in' => $in, 'date_out' => $out],
    ],
    'discount_pct' => 10,
    'created_by' => 'Тест',
]);
$g3Id = (int)$g3['id'];
$addedEvents = $pdo->prepare('SELECT event FROM b24_outbox WHERE id > ? ORDER BY id');
$addedEvents->execute([$outboxBefore]);
$g3Events = $addedEvents->fetchAll(PDO::FETCH_COLUMN);
check('на группу из двух номеров одно событие group_updated', $g3Events === ['group_updated'], implode(',', $g3Events));
$createdEvents = (int)$pdo->query("SELECT COUNT(*) FROM b24_outbox WHERE event = 'booking_created'")->fetchColumn();
check('позиции группы не плодят отдельные сделки', $createdEvents === 0, (string)$createdEvents);
$pl = b24_group_payload($g3Id);
check('payload группы содержит позиции и скидку', $pl !== null && count($pl['group_lines']) === 2 && abs($pl['total'] - 3600.0) < 0.01);
check('статус CRM для CLOSED → CHECKOUT', b24_group_stage_status('CLOSED') === 'CHECKOUT');

echo "\nПроверок: {$checks}, ошибок: {$failures}\n";
exit($failures === 0 ? 0 : 1);
