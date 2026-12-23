<?php
declare(strict_types=1);

/**
 * Счета на оплату: выставление по брони (для юрлиц и физлиц), оплата, аннулирование.
 * Номер сквозной по году: СЧ-2026-0001.
 */

function invoice_statuses(): array
{
    return [
        'DRAFT'    => 'Черновик',
        'ISSUED'   => 'Выставлен',
        'PAID'     => 'Оплачен',
        'CANCELED' => 'Аннулирован',
    ];
}

function invoice_number_next(): string
{
    $prefix = 'СЧ-' . date('Y') . '-';
    $stmt = db()->prepare('SELECT number FROM invoices WHERE number LIKE ? ORDER BY number DESC LIMIT 1');
    $stmt->execute([$prefix . '%']);
    $last = (string)($stmt->fetchColumn() ?: '');
    $seq = 1;
    if ($last !== '' && preg_match('/(\d+)$/', $last, $m)) {
        $seq = (int)$m[1] + 1;
    }
    return $prefix . str_pad((string)$seq, 4, '0', STR_PAD_LEFT);
}

function invoices_for_booking(int $bookingId): array
{
    $stmt = db()->prepare('SELECT * FROM invoices WHERE booking_id = ? ORDER BY id DESC');
    $stmt->execute([$bookingId]);
    return $stmt->fetchAll();
}

function invoice_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM invoices WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Выставляет счёт по брони. Сумма — остаток к оплате, если не задана вручную.
 * Реквизиты берутся из компании брони; для физлица — из ФИО гостя.
 */
function invoice_create_for_booking(array $booking, array $data, string $user): array
{
    $bookingId = (int)$booking['id'];
    if ($bookingId <= 0) {
        return ['ok' => false, 'error' => 'Бронь не найдена.'];
    }
    if (in_array((string)$booking['status'], ['CANCELLED'], true)) {
        return ['ok' => false, 'error' => 'По отменённой брони счёт не выставляется.'];
    }

    $paidStmt = db()->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE booking_id = ? AND status = 'PAID'");
    $paidStmt->execute([$bookingId]);
    $alreadyPaid = (float)$paidStmt->fetchColumn();
    $remaining = max(0.0, round((float)$booking['total'] - $alreadyPaid, 2));

    $amount = isset($data['amount']) && (float)$data['amount'] > 0
        ? round((float)$data['amount'], 2)
        : $remaining;
    if ($amount <= 0) {
        return ['ok' => false, 'error' => 'Сумма счёта должна быть больше нуля — бронь уже оплачена.'];
    }

    $companyId = (int)($data['company_id'] ?? ($booking['company_id'] ?? 0));
    $payerName = trim((string)($data['payer_name'] ?? ''));
    $inn = '';
    $kpp = '';
    $address = '';

    if ($companyId > 0 && function_exists('company_get')) {
        $company = company_get($companyId);
        if ($company) {
            $payerName = $payerName !== '' ? $payerName : (string)$company['name'];
            $inn = (string)($company['inn'] ?? '');
            $kpp = (string)($company['kpp'] ?? '');
            $address = (string)($company['legal_address'] ?? '');
        }
    }
    if ($payerName === '') {
        $payerName = trim(($booking['last_name'] ?? '') . ' ' . ($booking['first_name'] ?? ''));
    }
    if ($payerName === '') {
        $payerName = 'Гость';
    }

    $due = (string)($data['due_date'] ?? '');
    if ($due === '' || strtotime($due) === false) {
        $due = date('Y-m-d', strtotime('+3 days'));
    }

    $number = invoice_number_next();
    $stmt = db()->prepare('INSERT INTO invoices
        (number, booking_id, company_id, payer_name, payer_inn, payer_kpp, payer_address,
         amount, paid, status, issued_at, due_date, comment, created_by, created_at)
        VALUES (?,?,?,?,?,?,?,?,0,?,?,?,?,?,NOW())');
    $stmt->execute([
        $number,
        $bookingId,
        $companyId > 0 ? $companyId : null,
        mb_substr($payerName, 0, 255),
        mb_substr($inn, 0, 12),
        mb_substr($kpp, 0, 9),
        mb_substr($address, 0, 255),
        $amount,
        'ISSUED',
        date('Y-m-d'),
        $due,
        mb_substr(trim((string)($data['comment'] ?? '')), 0, 255),
        $user,
    ]);

    return ['ok' => true, 'id' => (int)db()->lastInsertId(), 'number' => $number, 'amount' => $amount];
}

/**
 * Отмечает счёт оплаченным и проводит платёж по брони.
 */
function invoice_mark_paid(int $invoiceId, string $method, string $user): array
{
    $invoice = invoice_get($invoiceId);
    if (!$invoice) {
        return ['ok' => false, 'error' => 'Счёт не найден.'];
    }
    if ((string)$invoice['status'] === 'PAID') {
        return ['ok' => false, 'error' => 'Счёт уже оплачен.'];
    }
    if ((string)$invoice['status'] === 'CANCELED') {
        return ['ok' => false, 'error' => 'Счёт аннулирован.'];
    }
    $amount = round((float)$invoice['amount'] - (float)$invoice['paid'], 2);
    if ($amount <= 0) {
        return ['ok' => false, 'error' => 'Оплачивать нечего.'];
    }

    $bookingId = (int)($invoice['booking_id'] ?? 0);
    if ($bookingId > 0 && function_exists('payment_add')) {
        $res = payment_add($bookingId, $amount, $method !== '' ? $method : 'BANK', 'Оплата по счёту ' . $invoice['number'], $user);
        if (is_array($res) && isset($res['ok']) && !$res['ok']) {
            return ['ok' => false, 'error' => (string)($res['error'] ?? 'Не удалось провести платёж.')];
        }
    }

    db()->prepare("UPDATE invoices SET paid = paid + ?, status = 'PAID' WHERE id = ?")
        ->execute([$amount, $invoiceId]);
    return ['ok' => true, 'amount' => $amount];
}

function invoice_cancel(int $invoiceId, string $user): array
{
    $invoice = invoice_get($invoiceId);
    if (!$invoice) {
        return ['ok' => false, 'error' => 'Счёт не найден.'];
    }
    if ((string)$invoice['status'] === 'PAID') {
        return ['ok' => false, 'error' => 'Оплаченный счёт не аннулируется — оформите возврат.'];
    }
    db()->prepare("UPDATE invoices SET status = 'CANCELED' WHERE id = ?")->execute([$invoiceId]);
    return ['ok' => true];
}

/**
 * Рендер панели «Счета» для карточки брони.
 */
function view_partial_invoices(array $booking, array $invoices, array $companies): string
{
    ob_start();
    include __DIR__ . '/views/invoice_panel.php';
    return (string)ob_get_clean();
}

/**
 * Сумма прописью для печатной формы счёта: «Двадцать пять тысяч рублей 00 копеек».
 */
function money_in_words(float $amount): string
{
    $rubles = (int)floor(round($amount, 2));
    $kopecks = (int)round((round($amount, 2) - $rubles) * 100);

    $units = [
        '', 'один', 'два', 'три', 'четыре', 'пять', 'шесть', 'семь', 'восемь', 'девять',
        'десять', 'одиннадцать', 'двенадцать', 'тринадцать', 'четырнадцать',
        'пятнадцать', 'шестнадцать', 'семнадцать', 'восемнадцать', 'девятнадцать',
    ];
    $unitsFemale = $units;
    $unitsFemale[1] = 'одна';
    $unitsFemale[2] = 'две';
    $tens = [
        '', '', 'двадцать', 'тридцать', 'сорок', 'пятьдесят',
        'шестьдесят', 'семьдесят', 'восемьдесят', 'девяносто',
    ];
    $hundreds = [
        '', 'сто', 'двести', 'триста', 'четыреста', 'пятьсот',
        'шестьсот', 'семьсот', 'восемьсот', 'девятьсот',
    ];

    $plural = static function (int $n, array $forms): string {
        $mod100 = $n % 100;
        $mod10 = $n % 10;
        if ($mod100 >= 11 && $mod100 <= 19) {
            return $forms[2];
        }
        if ($mod10 === 1) {
            return $forms[0];
        }
        if ($mod10 >= 2 && $mod10 <= 4) {
            return $forms[1];
        }
        return $forms[2];
    };

    $triple = static function (int $n, bool $female) use ($units, $unitsFemale, $tens, $hundreds): string {
        $words = [];
        $h = intdiv($n, 100);
        if ($h > 0) {
            $words[] = $hundreds[$h];
        }
        $rest = $n % 100;
        if ($rest >= 20) {
            $words[] = $tens[intdiv($rest, 10)];
            $rest %= 10;
        }
        if ($rest > 0) {
            $words[] = $female ? $unitsFemale[$rest] : $units[$rest];
        }
        return trim(implode(' ', $words));
    };

    $parts = [];
    $millions = intdiv($rubles, 1000000);
    $thousands = intdiv($rubles % 1000000, 1000);
    $small = $rubles % 1000;

    if ($millions > 0) {
        $parts[] = $triple($millions, false) . ' ' . $plural($millions, ['миллион', 'миллиона', 'миллионов']);
    }
    if ($thousands > 0) {
        $parts[] = $triple($thousands, true) . ' ' . $plural($thousands, ['тысяча', 'тысячи', 'тысяч']);
    }
    if ($small > 0 || $rubles === 0) {
        $parts[] = $triple($small, false);
    }
    $words = trim(implode(' ', $parts));
    $words = $words === '' ? 'ноль' : $words;

    $kop = str_pad((string)$kopecks, 2, '0', STR_PAD_LEFT);
    return mb_strtoupper(mb_substr($words, 0, 1)) . mb_substr($words, 1)
        . ' ' . $plural($rubles, ['рубль', 'рубля', 'рублей'])
        . ' ' . $kop . ' ' . $plural($kopecks, ['копейка', 'копейки', 'копеек']);
}
