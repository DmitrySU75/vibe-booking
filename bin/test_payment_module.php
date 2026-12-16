<?php
declare(strict_types=1);

/**
 * Платёжный модуль: настройки, варианты оплаты, размер предоплаты,
 * статус после оплаты и отмена неоплаченных броней.
 * Запуск: php bin/test_payment_module.php
 */

$tmp = sys_get_temp_dir() . '/payment-module-' . bin2hex(random_bytes(4));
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
require __DIR__ . '/../src/payments.php';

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
foreach (['booking_guests', 'booking_services', 'booking_log', 'payments', 'holds', 'bookings',
    'payment_options', 'payment_intents'] as $table) {
    $pdo->exec('DELETE FROM ' . $table);
}

// 1. Значения по умолчанию.
$cfg = payment_module_config();
check('модуль по умолчанию выключен', $cfg['enabled'] === false);
check('4 способа оплаты по умолчанию', count($cfg['methods']) === 4, json_encode($cfg['methods']));
check('статус после оплаты — подтверждено', $cfg['status_after'] === 'CONFIRMED');
check('неоплаченные не отменяются по умолчанию', $cfg['unpaid_days'] === 0);

// 2. Сохранение настроек.
payment_module_save([
    'enabled' => true,
    'methods' => ['onsite', 'card', 'bogus'],
    'onsite_days' => 3,
    'prepay_mode' => 'PERCENT',
    'prepay_value' => 30,
    'status_after' => 'CHECKIN',
    'unpaid_days' => 2,
    'unpaid_status' => 'NOSHOW',
    'remind' => true,
    'message' => 'Спасибо за оплату!',
]);
$cfg = payment_module_config();
check('модуль включён', $cfg['enabled'] === true);
check('неизвестный способ оплаты отброшен', $cfg['methods'] === ['onsite', 'card'], json_encode($cfg['methods']));
check('режим предоплаты сохранён', $cfg['prepay_mode'] === 'PERCENT');
check('значение предоплаты сохранено', abs($cfg['prepay_value'] - 30.0) < 0.001);
check('статус после оплаты сохранён', $cfg['status_after'] === 'CHECKIN');
check('срок отмены сохранён', $cfg['unpaid_days'] === 2);
check('статус неоплаченной сохранён', $cfg['unpaid_status'] === 'NOSHOW');
check('напоминание сохранено', $cfg['remind'] === true);
check('сообщение сохранено', $cfg['message'] === 'Спасибо за оплату!');

// Некорректные значения не ломают настройки.
payment_module_save(['prepay_mode' => 'НЕТ', 'status_after' => 'XX', 'unpaid_days' => -5]);
$cfg = payment_module_config();
check('неизвестный режим предоплаты — вся сумма', $cfg['prepay_mode'] === 'FULL');
check('неизвестный статус — подтверждено', $cfg['status_after'] === 'CONFIRMED');
check('отрицательный срок отмены — 0', $cfg['unpaid_days'] === 0);

// 3. Варианты оплаты.
$fullId = payment_option_save(0, ['name' => 'Вся сумма', 'pay_mode' => 'FULL', 'active' => true, 'sort' => 10]);
$nightId = payment_option_save(0, ['name' => 'Первые сутки', 'pay_mode' => 'FIRST_NIGHT', 'active' => true, 'sort' => 20]);
$fixId = payment_option_save(0, ['name' => 'Аванс', 'pay_mode' => 'FIXED', 'fixed_amount' => 1500, 'active' => true, 'sort' => 30]);
$offId = payment_option_save(0, ['name' => 'Скрытый', 'pay_mode' => 'PERCENT', 'percent' => 50, 'active' => false, 'sort' => 40]);

check('всего 4 варианта', count(payment_options_all()) === 4, (string)count(payment_options_all()));
check('активных 3', count(payment_options_all(true)) === 3, (string)count(payment_options_all(true)));
check('вариант читается по id', (payment_option_get($nightId)['name'] ?? '') === 'Первые сутки');

// 4. Размер предоплаты.
check('FULL — вся сумма', abs(payment_option_amount(payment_option_get($fullId), 10000, 2500) - 10000) < 0.01);
check('FIRST_NIGHT — стоимость суток', abs(payment_option_amount(payment_option_get($nightId), 10000, 2500) - 2500) < 0.01);
check('FIXED — фиксированная сумма', abs(payment_option_amount(payment_option_get($fixId), 10000, 2500) - 1500) < 0.01);
check('FIXED не больше суммы брони', abs(payment_option_amount(payment_option_get($fixId), 1000, 100) - 1000) < 0.01);
check('PERCENT — 50% от суммы', abs(payment_option_amount(payment_option_get($offId), 10000, 2500) - 5000) < 0.01);

// 5. Предоплата из настроек модуля.
payment_module_save(['prepay_mode' => 'PERCENT', 'prepay_value' => 30]);
check('модуль: 30% от 10000', abs(payment_module_amount(10000, 2500) - 3000) < 0.01);
payment_module_save(['prepay_mode' => 'FIRST_NIGHT', 'prepay_value' => 0]);
check('модуль: первые сутки', abs(payment_module_amount(10000, 2500) - 2500) < 0.01);

// 6. Статус после оплаты.
payment_module_save(['status_after' => 'CONFIRMED']);
check('статус после оплаты из настроек', payment_status_after_pay() === 'CONFIRMED');

// 7. Отмена неоплаченных броней.
payment_module_save(['unpaid_days' => 2, 'unpaid_status' => 'CANCELLED']);

$pdo->exec("INSERT INTO locations (name) VALUES ('Тестовая локация')");
$locId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')->execute(['Объект', '', $locId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children,
    base_price, weekend_price) VALUES (?,?,?,?,?,?,?)')
    ->execute([$objectId, 'Стандарт', 'STD', 2, 0, 3000, 3000]);
$typeId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')->execute([$typeId, '101', 'ACTIVE']);
$roomId = (int)$pdo->lastInsertId();

$makeBooking = static function (string $createdAt) use ($pdo, $roomId, $objectId, $typeId): int {
    $pdo->prepare("INSERT INTO bookings (room_id, date_in, date_out, adults, children, status, source,
        total, prepaid, created_at, updated_at, code, object_id, room_type_id)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
        ->execute([$roomId, '2027-01-10', '2027-01-12', 2, 0, 'PENDING', 'SITE', 6000, 0, $createdAt, $createdAt,
            'T' . bin2hex(random_bytes(4)), $objectId, $typeId]);
    return (int)$pdo->lastInsertId();
};

$oldId = $makeBooking(date('Y-m-d H:i:s', strtotime('-5 days')));
$freshId = $makeBooking(date('Y-m-d H:i:s'));
$paidId = $makeBooking(date('Y-m-d H:i:s', strtotime('-5 days')));
$pdo->prepare('UPDATE bookings SET prepaid = 3000 WHERE id = ?')->execute([$paidId]);

$cancelled = payment_expire_unpaid();
$status = static fn(int $id): string => (string)$pdo->query('SELECT status FROM bookings WHERE id = ' . $id)->fetchColumn();

check('отменена одна старая бронь', $cancelled === 1, (string)$cancelled);
check('старая неоплаченная отменена', $status($oldId) === 'CANCELLED', $status($oldId));
check('свежая неоплаченная осталась', $status($freshId) === 'PENDING', $status($freshId));
check('частично оплаченная осталась', $status($paidId) === 'PENDING', $status($paidId));
check('повторный вызов ничего не меняет', payment_expire_unpaid() === 0);

payment_module_save(['unpaid_days' => 0]);
$another = $makeBooking(date('Y-m-d H:i:s', strtotime('-30 days')));
check('при 0 дней отмены нет', payment_expire_unpaid() === 0);
check('старая бронь при 0 дней не тронута', $status($another) === 'PENDING');

// 8. Удаление варианта.
payment_option_delete($offId);
check('вариант удалён', payment_option_get($offId) === null);

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
