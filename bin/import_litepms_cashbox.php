<?php
declare(strict_types=1);

/**
 * Импорт истории оплат из кассы LitePMS в таблицу payments.
 *
 *   php bin/import_litepms_cashbox.php                        # только показать
 *   php bin/import_litepms_cashbox.php --from=2025-01-01 --apply
 *
 * Метод LitePMS getCashboxTransaction принимает параметры только в query —
 * обёртка litepms_cashbox() это учитывает.
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/audit.php';
require __DIR__ . '/../src/companies.php';
require __DIR__ . '/../src/settings.php';
require __DIR__ . '/../src/scope.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/services.php';
require __DIR__ . '/../src/payments.php';
require __DIR__ . '/../src/litepms.php';

$args = $argv ?? [];
$apply = in_array('--apply', $args, true);
$from = '2025-01-01';
$to = date('Y-m-d');
foreach ($args as $arg) {
    if (preg_match('/^--from=(\d{4}-\d{2}-\d{2})$/', (string)$arg, $m)) {
        $from = $m[1];
    }
    if (preg_match('/^--to=(\d{4}-\d{2}-\d{2})$/', (string)$arg, $m)) {
        $to = $m[1];
    }
}

echo $apply ? "Режим: запись\n" : "Режим: только чтение (для записи добавьте --apply)\n";
echo 'Период: ', $from, ' — ', $to, "\n";

// Название способа оплаты LitePMS → внутренний код метода.
$methodMap = [
    'наличный'   => 'CASH',
    'наличные'   => 'CASH',
    'безналичный' => 'BANK',
    'онлайн'     => 'ONLINE',
    'qr'         => 'QR',
    'счет'       => 'INVOICE',
    'счёт'       => 'INVOICE',
    'сертификат' => 'CERT',
];
$methodFor = static function (string $title) use ($methodMap): string {
    $lower = mb_strtolower($title);
    foreach ($methodMap as $needle => $code) {
        if (mb_strpos($lower, $needle) !== false) {
            return $code;
        }
    }
    return 'OTHER';
};

$ops = litepms_cashbox($from, $to);
echo 'операций в кассе: ', count($ops), "\n";

$pdo = db();
$findBooking = $pdo->prepare("SELECT local_id FROM import_map
    WHERE source = 'litepms' AND entity = 'booking' AND external_id = ?");
$hasPayment = $pdo->prepare('SELECT id FROM payments WHERE external_id = ? LIMIT 1');
$insert = $pdo->prepare('INSERT INTO payments
    (booking_id, amount, method, provider, status, external_id, paid_at, comment, created_by)
    VALUES (?,?,?,?,?,?,?,?,?)');

$stats = [
    'income' => 0, 'expense' => 0, 'zero' => 0, 'no_booking' => 0,
    'exists' => 0, 'added' => 0, 'amount' => 0.0, 'added_amount' => 0.0,
];
$missing = [];
$touched = [];

foreach ($ops as $op) {
    $amount = round((float)($op['price'] ?? 0), 2);
    $expenseId = (int)($op['expense']['id'] ?? 0);
    if ($expenseId > 0) {
        $stats['expense']++;
        continue;
    }
    if ($amount <= 0) {
        $stats['zero']++;
        continue;
    }
    $stats['income']++;
    $stats['amount'] += $amount;

    $externalBooking = (string)($op['booking_id'] ?? '');
    $localId = 0;
    if ($externalBooking !== '' && $externalBooking !== '0') {
        $findBooking->execute([$externalBooking]);
        $localId = (int)$findBooking->fetchColumn();
    }
    if ($localId <= 0) {
        $stats['no_booking']++;
        if (count($missing) < 5) {
            $missing[] = $externalBooking . ' (' . mb_substr((string)($op['comment'] ?? ''), 0, 40) . ')';
        }
        continue;
    }

    $extId = 'LITEPMS-CASH-' . (string)($op['id'] ?? '');
    $hasPayment->execute([$extId]);
    if ($hasPayment->fetchColumn()) {
        $stats['exists']++;
        continue;
    }

    $payTitle = (string)($op['pay_type']['title'] ?? '');
    $comment = trim((string)($op['income']['title'] ?? '') . ' ' . (string)($op['comment'] ?? ''));
    $paidAt = (string)($op['date'] ?? date('Y-m-d H:i'));

    if ($apply) {
        $insert->execute([
            $localId,
            $amount,
            $methodFor($payTitle),
            'LITEPMS',
            'PAID',
            $extId,
            $paidAt,
            mb_substr($comment, 0, 255),
            'litepms-cashbox',
        ]);
        $touched[$localId] = true;
    }
    $stats['added']++;
    $stats['added_amount'] += $amount;
}

// Импорт пишет строки payments напрямую, поэтому оплаченную сумму брони пересчитываем явно.
if ($apply && $touched) {
    $recalc = payment_recalc_prepaid_many(array_keys($touched));
    echo 'пересчитано броней (prepaid): ', $recalc, "\n";
}

echo 'доходных операций: ', $stats['income'], ' на сумму ', number_format($stats['amount'], 2, '.', ' '), "\n";
echo 'расходных (пропущено): ', $stats['expense'], "\n";
echo 'с нулевой суммой: ', $stats['zero'], "\n";
echo 'не найдена бронь: ', $stats['no_booking'], "\n";
if ($missing) {
    echo '  примеры: ', implode('; ', $missing), "\n";
}
echo 'уже были в базе: ', $stats['exists'], "\n";
echo $apply ? 'добавлено платежей: ' : 'будет добавлено платежей: ', $stats['added'],
    ' на сумму ', number_format($stats['added_amount'], 2, '.', ' '), "\n";

if ($apply) {
    $total = (int)$pdo->query("SELECT COUNT(*) FROM payments WHERE provider = 'LITEPMS'")->fetchColumn();
    $sum = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM payments WHERE provider = 'LITEPMS'")->fetchColumn();
    echo 'в базе платежей LitePMS: ', $total, ' на сумму ', number_format($sum, 2, '.', ' '), "\n";
}
