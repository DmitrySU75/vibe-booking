<?php
/**
 * Панель «Счета» в карточке брони.
 * @var array $booking
 * @var array $invoices
 * @var array $companies
 */
$statuses = invoice_statuses();
$paidByBooking = function_exists('booking_paid') ? (float)booking_paid((int)$booking['id']) : 0.0;
$remaining = max(0.0, (float)$booking['total'] - $paidByBooking);
?>
<?php if (!$invoices): ?>
    <p class="empty">Счетов по этой брони ещё нет.</p>
<?php else: ?>
    <table class="tbl">
        <thead>
        <tr>
            <th>Номер</th><th>Дата</th><th>Плательщик</th><th>Сумма</th><th>Статус</th><th></th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($invoices as $inv): ?>
            <tr>
                <td class="mono"><a href="/invoice/<?= (int)$inv['id'] ?>"><?= e((string)$inv['number']) ?></a></td>
                <td class="mono"><?= e($inv['issued_at'] ? date('d.m.Y', strtotime((string)$inv['issued_at'])) : '—') ?></td>
                <td>
                    <?= e((string)$inv['payer_name']) ?>
                    <?php if ((string)$inv['payer_inn'] !== ''): ?>
                        <span class="muted small">ИНН <?= e((string)$inv['payer_inn']) ?></span>
                    <?php endif; ?>
                </td>
                <td><b><?= e(money((float)$inv['amount'])) ?></b></td>
                <td><span class="pill"><?= e($statuses[(string)$inv['status']] ?? (string)$inv['status']) ?></span></td>
                <td class="row">
                    <a class="btn btn-sm btn-ghost" href="/invoice/<?= (int)$inv['id'] ?>" target="_blank" rel="noopener">Печать</a>
                    <?php if (can('payment.edit') && in_array((string)$inv['status'], ['ISSUED', 'DRAFT'], true)): ?>
                        <form method="post" action="/invoice/<?= (int)$inv['id'] ?>/pay" class="inline-form"
                              data-confirm="Провести оплату по счёту?">
                            <?= csrf_field() ?>
                            <button class="btn btn-sm" type="submit">Оплатить</button>
                        </form>
                    <?php endif; ?>
                    <?php if (can('booking.edit') && (string)$inv['status'] !== 'PAID' && (string)$inv['status'] !== 'CANCELED'): ?>
                        <form method="post" action="/invoice/<?= (int)$inv['id'] ?>/cancel" class="inline-form"
                              data-confirm="Аннулировать счёт?">
                            <?= csrf_field() ?>
                            <button class="btn btn-sm btn-ghost" type="submit">Аннулировать</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>

<?php if (can('booking.edit') && (string)$booking['status'] !== 'CANCELLED'): ?>
    <details class="accordion-item" style="margin-top:14px">
        <summary class="accordion-head">Выставить счёт</summary>
        <div class="accordion-body">
            <form method="post" action="/booking/<?= (int)$booking['id'] ?>/invoice" class="stack">
                <?= csrf_field() ?>
                <div class="form-grid">
                    <label>Сумма, ₽
                        <input name="amount" value="<?= e(number_format($remaining, 2, '.', '')) ?>">
                    </label>
                    <label>Организация
                        <select name="company_id">
                            <option value="0">Физлицо</option>
                            <?php foreach ($companies as $c): ?>
                                <option value="<?= (int)$c['id'] ?>" <?= (int)($booking['company_id'] ?? 0) === (int)$c['id'] ? 'selected' : '' ?>>
                                    <?= e((string)$c['name']) ?><?= (string)$c['inn'] !== '' ? ' · ИНН ' . e((string)$c['inn']) : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Оплатить до
                        <input type="date" name="due_date" value="<?= e(date('Y-m-d', strtotime('+3 days'))) ?>">
                    </label>
                    <label class="grow">Комментарий
                        <input name="comment" maxlength="250" placeholder="Назначение платежа">
                    </label>
                </div>
                <div class="actions">
                    <button class="btn" type="submit">Выставить счёт</button>
                    <span class="muted">Номер присваивается автоматически: СЧ-<?= e(date('Y')) ?>-0001. Остаток к оплате — <?= e(money($remaining)) ?>.</span>
                </div>
            </form>
        </div>
    </details>
<?php endif; ?>
