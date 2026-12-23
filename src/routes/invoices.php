<?php
declare(strict_types=1);

/**
 * Счета на оплату: выставление по брони, печатная форма, оплата, аннулирование.
 */

function action_booking_invoice(int $bookingId): void
{
    $booking = booking_guard_action($bookingId);
    if ($booking === null) {
        return;
    }
    $res = invoice_create_for_booking($booking, [
        'amount'      => post_float('amount'),
        'company_id'  => post_int('company_id'),
        'due_date'    => post('due_date'),
        'comment'     => post('comment'),
    ], user_label());
    if (!$res['ok']) {
        flash('error', (string)$res['error']);
        redirect('/booking/' . $bookingId . '#invoices');
    }
    flash('ok', 'Счёт ' . $res['number'] . ' выставлен на ' . money((float)$res['amount']) . '.');
    redirect('/invoice/' . (int)$res['id']);
}

function page_invoice(int $invoiceId): void
{
    require_perm('booking.view');
    $invoice = invoice_get($invoiceId);
    if (!$invoice) {
        http_response_code(404);
        view('notfound', [], 'plain');
        return;
    }
    $booking = null;
    if ((int)($invoice['booking_id'] ?? 0) > 0) {
        $stmt = db()->prepare('SELECT b.*, r.name AS room_name, t.name AS type_name
            FROM bookings b
            JOIN rooms r ON r.id = b.room_id
            JOIN room_types t ON t.id = b.room_type_id
            WHERE b.id = ?');
        $stmt->execute([(int)$invoice['booking_id']]);
        $row = $stmt->fetch();
        $booking = $row ?: null;
    }
    view('invoice_print', [
        'title'   => 'Счёт ' . $invoice['number'],
        'invoice' => $invoice,
        'booking' => $booking,
        'org'     => invoice_org_requisites(),
    ], 'plain');
}

function action_invoice_pay(int $invoiceId): void
{
    require_perm('payment.edit');
    csrf_check();
    $res = invoice_mark_paid($invoiceId, post('method', 'BANK'), user_label());
    flash($res['ok'] ? 'ok' : 'error', $res['ok']
        ? 'Оплата по счёту проведена: ' . money((float)$res['amount']) . '.'
        : (string)$res['error']);
    redirect('/invoice/' . $invoiceId);
}

function action_invoice_cancel(int $invoiceId): void
{
    require_perm('booking.edit');
    csrf_check();
    $res = invoice_cancel($invoiceId, user_label());
    flash($res['ok'] ? 'ok' : 'error', $res['ok'] ? 'Счёт аннулирован.' : (string)$res['error']);
    redirect('/invoice/' . $invoiceId);
}

/**
 * Реквизиты исполнителя для печатной формы счёта.
 * Берутся из настроек портала, отсутствие не ломает счёт.
 */
function invoice_org_requisites(): array
{
    return [
        'name'    => (string)setting_get('org_name', setting_get('site_name', '')),
        'inn'     => (string)setting_get('org_inn', ''),
        'kpp'     => (string)setting_get('org_kpp', ''),
        'ogrn'    => (string)setting_get('org_ogrn', ''),
        'address' => (string)setting_get('org_address', ''),
        'bank'    => (string)setting_get('org_bank', ''),
        'bik'     => (string)setting_get('org_bik', ''),
        'corr'    => (string)setting_get('org_corr_account', ''),
        'account' => (string)setting_get('org_account', ''),
        'phone'   => (string)setting_get('org_phone', ''),
        'email'   => (string)setting_get('org_email', ''),
    ];
}
