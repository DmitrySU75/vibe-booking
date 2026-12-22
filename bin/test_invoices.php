<?php
declare(strict_types=1);

/**
 * Счета на оплату: нумерация, сумма, оплата, аннулирование.
 * Запуск: php bin/test_invoices.php
 */

$tmp = sys_get_temp_dir() . '/invoices-' . bin2hex(random_bytes(4));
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
require __DIR__ . '/../src/invoices.php';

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
$pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')->execute([$typeId, '101', 'ACTIVE']);
$roomId = (int)$pdo->lastInsertId();

$pdo->prepare('INSERT INTO companies (name, full_name, inn, kpp, legal_address) VALUES (?,?,?,?,?)')
    ->execute(['ООО Ромашка', 'Общество с ограниченной ответственностью «Ромашка»', '7701234567', '770101001', 'Москва, ул. Ленина, 1']);
$companyId = (int)$pdo->lastInsertId();

$created = booking_create([
    'room_id'  => $roomId,
    'date_in'  => '2026-07-01',
    'date_out' => '2026-07-04',
    'kind'     => 'NIGHT',
    'adults'   => 2,
    'source'   => 'MANUAL',
    'status'   => 'CONFIRMED',
]);
check('бронь создана', $created['ok'], (string)($created['error'] ?? ''));
$booking = booking_get((int)$created['id']);
check('проживание посчитано', (float)$booking['total'] > 0, (string)$booking['total']);

$number = invoice_number_next();
check('номер по формату СЧ-ГОД-0001', (bool)preg_match('/^СЧ-\d{4}-0001$/', $number), $number);

$res = invoice_create_for_booking($booking, ['company_id' => $companyId, 'due_date' => '2026-06-20'], 'tester');
check('счёт выставлен', $res['ok'], (string)($res['error'] ?? ''));
$invoiceId = (int)($res['id'] ?? 0);
$invoice = invoice_get($invoiceId);
check('реквизиты компании подставлены', (string)$invoice['payer_inn'] === '7701234567'
    && (string)$invoice['payer_name'] === 'ООО Ромашка');
check('сумма счёта равна остатку брони', abs((float)$invoice['amount'] - (float)$booking['total']) < 0.01,
    (string)$invoice['amount'] . ' vs ' . (string)$booking['total']);
check('статус «выставлен»', (string)$invoice['status'] === 'ISSUED');
check('второй номер увеличивается', invoice_number_next() === 'СЧ-' . date('Y') . '-0002', invoice_number_next());

$paid = invoice_mark_paid($invoiceId, 'BANK', 'tester');
check('оплата по счёту проведена', $paid['ok'], (string)($paid['error'] ?? ''));
$invoice = invoice_get($invoiceId);
check('счёт оплачен', (string)$invoice['status'] === 'PAID');
check('платёж попал в бронь', abs(booking_paid((int)$booking['id']) - (float)$invoice['amount']) < 0.01,
    (string)booking_paid((int)$booking['id']));

$again = invoice_mark_paid($invoiceId, 'BANK', 'tester');
check('повторная оплата отклонена', !$again['ok']);
$cancelPaid = invoice_cancel($invoiceId, 'tester');
check('оплаченный счёт не аннулируется', !$cancelPaid['ok']);

$second = invoice_create_for_booking($booking, ['amount' => 0, 'company_id' => 0], 'tester');
check('при полной оплате счёт на остаток не выставляется', $second['ok'] || str_contains((string)($second['error'] ?? ''), 'больше нуля'));

$paidBooking = booking_get((int)$created['id']);
$pdo->prepare('INSERT INTO payments (booking_id, amount, method, status, comment, created_by) VALUES (?,?,?,?,?,?)')
    ->execute([(int)$booking['id'], 0, 'CASH', 'PAID', 'нулевой', 'tester']);
$third = invoice_create_for_booking($paidBooking, ['company_id' => 0, 'payer_name' => 'Иванов Иван'], 'tester');
check('счёт физлицу без суммы отклонён (бронь оплачена)', !$third['ok'], (string)($third['error'] ?? ''));

$cancelled = booking_create([
    'room_id'  => $roomId,
    'date_in'  => '2026-08-01',
    'date_out' => '2026-08-02',
    'kind'     => 'NIGHT',
    'adults'   => 1,
    'status'   => 'CANCELLED',
]);
$bad = invoice_create_for_booking(booking_get((int)$cancelled['id']), [], 'tester');
check('по отменённой брони счёт не выставляется', !$bad['ok']);

$paidInvoice = invoice_get($invoiceId);
check('сумма оплаты записана в счёт', abs((float)$paidInvoice['paid'] - (float)$paidInvoice['amount']) < 0.01);

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: {$fail}\n";
exit($fail === 0 ? 0 : 1);
