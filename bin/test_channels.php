<?php
declare(strict_types=1);

/**
 * Channel Manager: справочник каналов, настройки подключения, наценка,
 * сопоставление номеров и тарифов, журнал обновлений и запрос обмена.
 * Запуск: php bin/test_channels.php
 */

$tmp = sys_get_temp_dir() . '/channels-' . bin2hex(random_bytes(4));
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
require __DIR__ . '/../src/channels.php';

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
foreach (['channel_rooms', 'channel_rates', 'channel_sync_log', 'sync_outbox',
    'booking_guests', 'booking_services', 'booking_log', 'payments', 'holds', 'bookings',
    'rooms', 'room_types', 'objects', 'channels', 'locations'] as $table) {
    $pdo->exec('DELETE FROM ' . $table);
}

// 1. Справочник каналов.
$catalog = channel_catalog();
check('в справочнике 6 каналов', count($catalog) === 6, (string)count($catalog));
foreach (['SUTOCHNO', 'OSTROVOK', 'KURORTIX', 'YANDEX', 'BRONEVIK', 'OZON'] as $code) {
    check('есть канал ' . $code, isset($catalog[$code]));
}

// 2. Добавление справочника.
$pdo->exec("INSERT INTO locations (name) VALUES ('Парк-отель')");
$locId = (int)$pdo->lastInsertId();
check('добавлено 6 каналов', channel_seed_catalog($locId) === 6);
check('повторный запуск ничего не добавляет', channel_seed_catalog($locId) === 0);
$channels = channels_all();
check('каналов в базе 6', count($channels) === 6, (string)count($channels));
check('канал привязан к локации', (int)($channels[0]['location_id'] ?? 0) === $locId);
$channel = channel_by_code('OSTROVOK');
check('канал читается по коду', is_array($channel) && $channel['name'] === 'Островок');
$chId = (int)$channel['id'];

// 3. Настройки канала.
channel_settings_save($chId, [
    'external_hotel_id' => ' 123456 ',
    'sync_status' => 'AWAITING',
    'booking_label' => 'Островок',
    'price_type' => 'BASE',
    'markup_percent' => 12.5,
    'notes' => 'ключ у менеджера',
]);
$channel = channel_by_code('OSTROVOK');
check('ID объекта сохранён без пробелов', $channel['external_hotel_id'] === '123456', (string)$channel['external_hotel_id']);
check('статус брони сохранён', $channel['sync_status'] === 'AWAITING');
check('метка источника сохранена', $channel['booking_label'] === 'Островок');
check('наценка сохранена', abs((float)$channel['markup_percent'] - 12.5) < 0.01);

channel_settings_save($chId, [
    'external_hotel_id' => '123456',
    'sync_status' => 'СТРАННЫЙ',
    'price_type' => '???',
    'markup_percent' => 5000,
]);
$channel = channel_by_code('OSTROVOK');
check('неизвестный статус — подтверждено', $channel['sync_status'] === 'CONFIRMED', (string)$channel['sync_status']);
check('неизвестный тип цены — базовая', $channel['price_type'] === 'BASE', (string)$channel['price_type']);
check('наценка ограничена 1000%', abs((float)$channel['markup_percent'] - 1000) < 0.01, (string)$channel['markup_percent']);

// 4. Наценка.
check('наценка 10% к 5000', abs(channel_markup_price(5000, 10) - 5500) < 0.01);
check('нулевая наценка не меняет цену', abs(channel_markup_price(3180, 0) - 3180) < 0.01);
check('отрицательная наценка снижает цену', abs(channel_markup_price(1000, -15) - 850) < 0.01);

// 5. Номера канала.
$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')->execute(['Корпус', '', $locId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children,
    base_price, weekend_price) VALUES (?,?,?,?,?,?,?)')
    ->execute([$objectId, 'Стандарт', 'STD', 2, 0, 4000, 4000]);
$typeId = (int)$pdo->lastInsertId();

$roomId = channel_room_save(0, $chId, [
    'external_id' => 'R-101',
    'external_name' => 'Стандарт с балконом',
    'room_type_id' => $typeId,
    'markup_percent' => 5,
    'active' => true,
]);
$rooms = channel_rooms_all($chId);
check('номер канала сохранён', count($rooms) === 1);
check('номер сопоставлен с категорией', (int)$rooms[0]['room_type_id'] === $typeId);
check('категория подтянута в списке', $rooms[0]['room_type_name'] === 'Стандарт');
check('наценка номера сохранена', abs((float)$rooms[0]['markup_percent'] - 5) < 0.01);

$dup = false;
try {
    channel_room_save(0, $chId, ['external_id' => 'R-101', 'room_type_id' => $typeId]);
} catch (Throwable $e) {
    $dup = true;
}
check('повторный ID номера отклонён', $dup);

$emptyRejected = false;
try {
    channel_room_save(0, $chId, ['external_id' => '  ']);
} catch (Throwable $e) {
    $emptyRejected = true;
}
check('пустой ID номера отклонён', $emptyRejected);

channel_room_save($roomId, $chId, ['external_id' => 'R-101', 'room_type_id' => 0, 'active' => false]);
$rooms = channel_rooms_all($chId);
check('сопоставление можно снять', $rooms[0]['room_type_id'] === null);
check('номер можно выключить', (int)$rooms[0]['active'] === 0);

// 6. Тарифы канала.
$rateId = channel_rate_save(0, $chId, [
    'external_id' => 'NR',
    'external_name' => 'Невозвратный',
    'room_type_id' => $typeId,
    'price_type' => 'INCLUDED',
    'markup_percent' => 8,
    'active' => true,
]);
$rates = channel_rates_all($chId);
check('тариф сохранён', count($rates) === 1);
check('тип цены тарифа сохранён', $rates[0]['price_type'] === 'INCLUDED');
check('категория тарифа подтянута', $rates[0]['room_type_name'] === 'Стандарт');

// 7. Журнал и запрос обмена без ключа.
$res = channel_refresh($chId, 'rooms');
check('обмен без ключа не запускается', $res['ok'] === false);
$log = channel_log_recent($chId, 10);
check('отказ записан в журнал', ($log[0]['status'] ?? '') === 'SKIPPED', (string)($log[0]['status'] ?? ''));
check('в журнале нет события успеха', !in_array('OK', array_column($log, 'status'), true));

// 8. Обмен после подключения ключа.
$pdo->prepare('UPDATE channels SET api_key_hash = ? WHERE id = ?')
    ->execute([password_hash('ch_test', PASSWORD_DEFAULT), $chId]);
$res = channel_refresh($chId, 'availability');
check('запрос обмена принят', $res['ok'] === true, $res['message']);
$log = channel_log_recent($chId, 10);
check('успешный запрос в журнале', ($log[0]['status'] ?? '') === 'OK', (string)($log[0]['status'] ?? ''));
$queued = (int)$pdo->query("SELECT COUNT(*) FROM sync_outbox WHERE event = 'channel.availability'")->fetchColumn();
check('событие обмена в очереди', $queued === 1, (string)$queued);

// 9. Удаление.
channel_room_delete($roomId);
channel_rate_delete($rateId);
check('сопоставление номера удалено', channel_rooms_all($chId) === []);
check('сопоставление тарифа удалено', channel_rates_all($chId) === []);

// 10. Удаление каналов.
$pdo->prepare("INSERT INTO channels (code, name, kind, enabled) VALUES ('SITE', 'Собственный сайт', 'SITE', 1)")
    ->execute();
$site = channel_by_code('SITE');
check('системный канал «Собственный сайт» есть в базе', is_array($site));
$res = channel_delete((int)$site['id']);
check('системный канал удалить нельзя', $res['ok'] === false, $res['message']);

$pdo->prepare('INSERT INTO bookings (code, object_id, room_id, room_type_id, date_in, date_out,
    status, source, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute(['T' . bin2hex(random_bytes(3)), $objectId, 1, $typeId, '2027-02-01', '2027-02-03',
        'CONFIRMED', 'OSTROVOK', date('Y-m-d H:i:s')]);
$pdo->prepare('UPDATE bookings SET channel_id = ? WHERE code LIKE ?')
    ->execute([$chId, 'T%']);
$res = channel_delete($chId);
check('канал с бронями удалить нельзя', $res['ok'] === false, $res['message']);

$pdo->prepare('DELETE FROM bookings WHERE channel_id = ?')->execute([$chId]);
$res = channel_delete($chId);
check('неиспользуемый канал удаляется', $res['ok'] === true, $res['message']);
check('канала больше нет', channel_by_code('OSTROVOK') === null);

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
