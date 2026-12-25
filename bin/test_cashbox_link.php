<?php
declare(strict_types=1);

/**
 * Связь операций кассы LitePMS с бронями и пересчёт оплаченной суммы брони.
 * Запуск: php bin/test_cashbox_link.php
 */

$tmp = sys_get_temp_dir() . '/cashbox-link-' . bin2hex(random_bytes(4));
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
require __DIR__ . '/../src/routes/cashbox.php';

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

/* ---------- Название операции ---------- */

check('пустая статья → «Оплата»', cashbox_operation_label('') === 'Оплата');
check('«Оплата проживания» без приставки', cashbox_operation_label('Оплата проживания') === 'Оплата проживания');
check('«Проживание» → «Оплата за проживание»', cashbox_operation_label('Проживание') === 'Оплата за проживание');
check('«Доп. услуги» → «Оплата за доп. услуги»', cashbox_operation_label('Доп. услуги') === 'Оплата за доп. услуги');
check('пробелы обрезаются', cashbox_operation_label('  Оплата услуг  ') === 'Оплата услуг');

/* ---------- Пересчёт оплаченной суммы ---------- */

$pdo = db();
$pdo->prepare('INSERT INTO locations (name, code) VALUES (?,?)')->execute(['Энергетик', 'ENERGETIK']);
$locId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')->execute(['Объект', '', $locId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children,
    base_price, weekend_price) VALUES (?,?,?,?,?,?,?)')
    ->execute([$objectId, 'Стандарт', 'STD', 2, 0, 3000, 3000]);
$typeId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')->execute([$typeId, '101', 'ACTIVE']);
$roomId = (int)$pdo->lastInsertId();

$makeBooking = static function (string $code, float $prepaid) use ($pdo, $objectId, $roomId, $typeId): int {
    $pdo->prepare('INSERT INTO bookings (code, group_code, object_id, room_id, room_type_id,
        date_in, date_out, adults, children, status, total, prepaid, source)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$code, $code, $objectId, $roomId, $typeId, '2026-12-01', '2026-12-03', 2, 0,
            'CONFIRMED', 10000, $prepaid, 'MANUAL']);
    return (int)$pdo->lastInsertId();
};
$addPayment = static function (int $bookingId, float $amount, string $status = 'PAID') use ($pdo): void {
    $pdo->prepare('INSERT INTO payments (booking_id, amount, method, provider, status, external_id, paid_at, comment, created_by)
        VALUES (?,?,?,?,?,?,?,?,?)')
        ->execute([$bookingId, $amount, 'CASH', 'LITEPMS', $status,
            'LITEPMS-CASH-' . random_int(1000000, 9999999), '2026-12-01 12:24', 'Оплата проживания', 'litepms-cashbox']);
};

$b1 = $makeBooking('B000001', 0);
$addPayment($b1, 5000);
$addPayment($b1, 1500);
check('prepaid=0 до пересчёта', (float)$pdo->query("SELECT prepaid FROM bookings WHERE id = $b1")->fetchColumn() == 0.0);
payment_recalc_prepaid($b1);
$prepaid1 = (float)$pdo->query("SELECT prepaid FROM bookings WHERE id = $b1")->fetchColumn();
check('после пересчёта prepaid = 6500', abs($prepaid1 - 6500.0) < 0.01, (string)$prepaid1);

$b2 = $makeBooking('B000002', 3000);
$addPayment($b2, 2000);
$addPayment($b2, 999, 'CANCELLED');
payment_recalc_prepaid($b2);
$prepaid2 = (float)$pdo->query("SELECT prepaid FROM bookings WHERE id = $b2")->fetchColumn();
check('отменённый платёж не считается: 2000', abs($prepaid2 - 2000.0) < 0.01, (string)$prepaid2);

$b3 = $makeBooking('B000003', 700);
$addPayment($b3, 700);
$count = payment_recalc_prepaid_many([$b1, $b1, 0, -5, $b3]);
check('пересчёт набора: обработано 2 брони', $count === 2, (string)$count);
check('повтор брони не сбил сумму', abs((float)$pdo->query("SELECT prepaid FROM bookings WHERE id = $b1")->fetchColumn() - 6500.0) < 0.01);
check('третья бронь пересчитана', abs((float)$pdo->query("SELECT prepaid FROM bookings WHERE id = $b3")->fetchColumn() - 700.0) < 0.01);

/* ---------- Связь операции с бронью по external_id платежа ---------- */

$pdo->prepare('INSERT INTO payments (booking_id, amount, method, provider, status, external_id, paid_at, comment, created_by)
    VALUES (?,?,?,?,?,?,?,?,?)')
    ->execute([$b1, 5000, 'CASH', 'LITEPMS', 'PAID', 'LITEPMS-CASH-5030156', '2026-12-01 12:24', 'Оплата проживания', 'litepms-cashbox']);
$found = $pdo->prepare("SELECT booking_id FROM payments WHERE provider = 'LITEPMS' AND external_id = ? LIMIT 1");
$found->execute(['LITEPMS-CASH-5030156']);
check('операция 5030156 находит бронь по платежу', (int)$found->fetchColumn() === $b1);
$found->execute(['LITEPMS-CASH-9999999']);
check('незагруженная операция не находит бронь', (int)($found->fetchColumn() ?: 0) === 0);

/* ---------- Итог ---------- */

echo $fail === 0 ? "все проверки пройдены\n" : "провалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
