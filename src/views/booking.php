<?php $active = 'bookings'; ?>
<?php $statuses = $GLOBALS['APP_CONFIG']['booking_statuses']; ?>
<header class="topbar">
    <div>
        <h1>Бронь <span class="mono"><?= e($b['code']) ?></span></h1>
        <p class="muted">
            <span class="pill st-<?= e($b['status']) ?>"><?= e($statuses[$b['status']] ?? $b['status']) ?></span>
            · создана <?= e(dd((string)$b['created_at'])) ?>
            <?php if ((int)($b['b24_entity_id'] ?? 0) > 0 && function_exists('b24_portal_url') && b24_portal_url() !== ''): ?>
                · <a href="<?= e(b24_portal_url() . '/crm/' . ((string)($b['b24_entity_type'] ?? 'deal') === 'lead' ? 'lead' : 'deal') . '/details/' . (int)$b['b24_entity_id'] . '/') ?>"
                     target="_blank" rel="noopener">открыть в Битрикс24 ↗</a>
            <?php endif; ?>
        </p>
    </div>
    <div class="topbar-actions">
        <?php if (can('booking.edit')): ?>
            <a class="btn btn-ghost" href="/booking/<?= (int)$b['id'] ?>/edit">Изменить</a>
        <?php endif; ?>
        <a class="btn btn-ghost" href="/bookings">К списку</a>
    </div>
</header>

<div class="booking-tabs">
    <input type="radio" name="booking-tab" id="btab-stay" checked>
    <input type="radio" name="booking-tab" id="btab-client">
    <input type="radio" name="booking-tab" id="btab-services">
    <input type="radio" name="booking-tab" id="btab-payments">
    <input type="radio" name="booking-tab" id="btab-invoices">
    <nav class="tabs-nav">
        <label for="btab-stay">Информация о заезде</label>
        <label for="btab-client">Информация о клиенте</label>
        <label for="btab-services">Услуги</label>
        <label for="btab-payments">Платежи</label>
        <label for="btab-invoices">Счета</label>
    </nav>

<div class="tab-panel" id="tpanel-services">
<section class="card">
    <h2>Дополнительные услуги</h2>
    <?php if (empty($servicesAvail)): ?>
        <p class="muted">Для категории этого номера услуги не назначены. Включите их в карточке категории
            («Номерной фонд» → «Изменить»).</p>
    <?php else: ?>
        <form class="stack" method="post" action="/booking/<?= (int)$b['id'] ?>/services">
            <?= csrf_field() ?>
            <?php $cur = []; foreach ($bServices as $bs) { $cur[(int)$bs['service_id']] = (int)$bs['qty']; } ?>
            <table class="tbl">
                <thead><tr><th>Услуга</th><th>Цена</th><th>Тип</th><th>Кол-во</th><th>Сумма</th></tr></thead>
                <tbody>
                <?php foreach ($servicesAvail as $s): ?>
                    <?php $sid = (int)$s['id']; $amount = 0.0;
                    if (isset($cur[$sid])) {
                        foreach ($bServices as $bs) {
                            if ((int)$bs['service_id'] === $sid) { $amount = (float)$bs['amount']; }
                        }
                    } ?>
                    <tr>
                        <td><b><?= e((string)$s['name']) ?></b><?php if (!empty($s['required'])): ?> <span class="badge">обязательная</span><?php endif; ?></td>
                        <td><?= e(money((float)$s['price'])) ?></td>
                        <td><?= e(service_price_types()[(string)$s['price_type']] ?? (string)$s['price_type']) ?></td>
                        <td><input class="mono" style="width:90px" type="number" min="<?= (int)$s['min_qty'] ?>"
                                   max="<?= (int)$s['max_qty'] ?>" name="qty[<?= $sid ?>]" value="<?= (int)($cur[$sid] ?? 0) ?>"></td>
                        <td><?= $amount != 0.0 ? e(money($amount)) : '—' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <div class="row">
                <button class="btn" type="submit">Сохранить услуги</button>
                <span class="muted">Итого по услугам: <b><?= e(money($servicesSum)) ?></b></span>
            </div>
        </form>
    <?php endif; ?>
</section>

</div>

<div class="tab-panel" id="tpanel-stay">
    <section class="card">
        <h2>Проживание</h2>
        <dl class="kv">
            <dt>Номер</dt><dd><?= e($b['room_name']) ?> · <?= e($b['type_name']) ?></dd>
            <dt>Формат</dt>
            <dd>
                <?php if (($b['kind'] ?? 'NIGHT') === 'HOUR'): ?>
                    почасово · <?= e((string)$b['time_from']) ?>–<?= e((string)$b['time_to']) ?>
                <?php else: ?>
                    сутки<?php if (($b['time_from'] ?? '') !== '' || ($b['time_to'] ?? '') !== ''): ?>
                        · заезд с <?= e((string)($b['time_from'] ?: '—')) ?>, выезд до <?= e((string)($b['time_to'] ?: '—')) ?>
                    <?php endif; ?>
                <?php endif; ?>
            </dd>
            <dt>Даты</dt><dd class="mono"><?= e(dd((string)$b['date_in'])) ?><?= ($b['kind'] ?? 'NIGHT') === 'HOUR' ? '' : ' → ' . e(dd((string)$b['date_out'])) ?></dd>
            <?php if (($b['kind'] ?? 'NIGHT') !== 'HOUR'): ?><dt>Ночей</dt><dd><?= (int)$nights ?></dd><?php endif; ?>
            <dt>Гостей</dt><dd><?= (int)$b['adults'] ?> взр.<?= (int)$b['children'] ? ' · ' . (int)$b['children'] . ' дет.' : '' ?></dd>
            <?php
            $lodgingTotal = (float)($b['lodging_total'] ?? 0);
            if ($lodgingTotal <= 0) {
                // Старые брони: в total лежало только проживание.
                $lodgingTotal = max(0.0, (float)$b['total'] - (float)($servicesSum ?? 0));
            }
            ?>
            <dt>Проживание</dt><dd><?= e(money($lodgingTotal)) ?></dd>
            <dt>Сумма</dt><dd><b><?= e(money((float)$b['total'])) ?></b>
                <?php if (!empty($profile['currency']) && (string)$profile['currency'] !== 'RUB'): ?>
                    <span class="muted">· валюта объекта: <?= e((string)$profile['currency']) ?></span>
                <?php endif; ?>
            </dd>
            <?php $extraCount = (int)($b['extra_count'] ?? 0); ?>
            <?php if ($extraCount > 0 || (float)($b['extra_amount'] ?? 0) > 0): ?>
                <dt>Доп. места</dt>
                <dd><?= $extraCount ?> мест · <?= e(money((float)($b['extra_amount'] ?? 0))) ?>
                    <span class="muted">фиксированная цена категории, без скидок</span>
                </dd>
            <?php endif; ?>
            <?php $guestNames = booking_guest_names((int)$b['id']); ?>
            <?php if ($guestNames): ?>
                <dt>Гости</dt>
                <dd><?= e(implode(', ', $guestNames)) ?></dd>
            <?php endif; ?>
            <?php
            // Ставка и сумма фиксируются в брони при создании: изменение ставки
            // в настройках локации не переписывает прошлые брони.
            $taxRate = (float)($b['tax_rate'] ?? 0);
            $taxAmount = (float)($b['tax_amount'] ?? 0);
            if ($taxRate <= 0 && !empty($profile['tax_enabled']) && (float)($profile['tax_rate'] ?? 0) > 0) {
                $taxRate = (float)$profile['tax_rate'];
                $taxAmount = tax_amount_for((float)$b['total'], $taxRate);
            }
            ?>
            <?php if ($taxAmount > 0 || $taxRate > 0): ?>
                <dt>Турналог</dt>
                <dd><?= e(money($taxAmount)) ?>
                    <span class="muted">ставка <?= e(rtrim(rtrim(number_format($taxRate, 2, '.', ''), '0'), '.')) ?>% локации, в сумму брони не включён</span>
                </dd>
            <?php endif; ?>
            <dt>Оплачено</dt><dd><?= e(money($paid)) ?> <span class="muted">остаток <?= e(money(max(0, (float)$b['total'] - $paid))) ?></span></dd>
            <?php if ((float)($b['prepay_required'] ?? 0) > 0): ?>
                <dt>Предоплата</dt>
                <dd>
                    <?= e(money((float)$b['prepay_required'])) ?>
                    <?php if (!empty($b['prepay_due_at']) && $paid < (float)$b['prepay_required']): ?>
                        <span class="muted">· оплатить до <?= e(date('d.m H:i', strtotime((string)$b['prepay_due_at']))) ?></span>
                    <?php endif; ?>
                </dd>
            <?php endif; ?>
            <dt>Источник</dt><dd><?= e($GLOBALS['APP_CONFIG']['sources'][$b['source']] ?? $b['source']) ?></dd>
            <?php if ((int)($b['group_id'] ?? 0) > 0): ?>
                <dt>Группа</dt>
                <dd>
                    <a href="/groups/<?= (int)$b['group_id'] ?>">
                        <?= e(trim((string)($b['group_name'] ?? '')) ?: (string)$b['group_code']) ?>
                    </a>
                    <span class="muted small mono"><?= e((string)$b['group_code']) ?></span>
                    <?php if (can('booking.edit')): ?>
                        <form method="post" action="/booking/<?= (int)$b['id'] ?>/detach-group"
                              class="inline-form" onsubmit="return confirm('Вывести бронь из группы?');">
                            <?= csrf_field() ?>
                            <button class="btn btn-sm btn-ghost" type="submit">Вывести из группы</button>
                        </form>
                    <?php endif; ?>
                </dd>
            <?php endif; ?>
            <?php if (!empty($b['comment'])): ?><dt>Комментарий</dt><dd><?= e($b['comment']) ?></dd><?php endif; ?>
        </dl>
    </section>

</div>

<div class="tab-panel" id="tpanel-client">
    <section class="card">
        <h2>Гость</h2>
        <?php if (!empty($b['guest_id'])): ?>
            <p class="big"><?= e(trim(($b['last_name'] ?? '') . ' ' . ($b['first_name'] ?? '') . ' ' . ($b['middle_name'] ?? '')) ?: 'Без имени') ?></p>
            <p class="mono"><?= e($b['phone'] ?? '') ?></p>
            <p class="mono"><?= e($b['email'] ?? '') ?></p>
            <a class="btn btn-ghost" href="/guest/<?= (int)$b['guest_id'] ?>">Карточка гостя</a>
        <?php else: ?>
            <p class="empty">Гость не привязан.</p>
        <?php endif; ?>

        <?php
        $guestCards = booking_guests_all((int)$b['id']);
        $hasDetails = false;
        foreach ($guestCards as $gc) {
            if (trim((string)$gc['doc_number']) !== '' || trim((string)$gc['birth_date'] ?? '') !== ''
                || trim((string)$gc['doc_issued_by']) !== '') {
                $hasDetails = true;
                break;
            }
        }
        ?>
        <?php if ($guestCards && $hasDetails): ?>
            <hr>
            <h3>Анкеты гостей</h3>
            <table class="tbl">
                <thead>
                <tr><th>Гость</th><th>Дата рождения</th><th>Телефон</th><th>Документ</th><th>Кем выдан</th></tr>
                </thead>
                <tbody>
                <?php foreach ($guestCards as $gc): ?>
                    <tr>
                        <td><b><?= e(trim((string)$gc['name'])) ?></b></td>
                        <td class="mono"><?= e(!empty($gc['birth_date']) ? dd((string)$gc['birth_date']) : '—') ?></td>
                        <td class="mono"><?= e((string)$gc['phone'] ?: '—') ?></td>
                        <td class="mono">
                            <?= e((string)$gc['doc_series']) ?> <?= e((string)$gc['doc_number']) ?>
                            <?php if (!empty($gc['doc_issue_date'])): ?>
                                <span class="muted small">от <?= e(dd((string)$gc['doc_issue_date'])) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="muted small"><?= e((string)$gc['doc_issued_by'] ?: '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>

        <?php if (can('booking.cancel') && !in_array($b['status'], ['CANCELLED', 'CHECKOUT'], true)): ?>
            <hr>
            <form method="post" action="/booking/<?= (int)$b['id'] ?>/cancel" class="stack"
                  data-confirm="Отменить бронь?">
                <?= csrf_field() ?>
                <label>Причина отмены<input name="reason" maxlength="250"></label>
                <button class="btn btn-danger" type="submit">Отменить бронь</button>
            </form>
        <?php endif; ?>
    </section>
</div>

<div class="tab-panel" id="tpanel-payments">
<?php if (can('payment.edit')): ?>
<section class="card">
    <h2>Оплаты</h2>
    <div class="cols">
        <div>
            <?php if (!$payments): ?>
                <p class="empty">Платежей ещё не было.</p>
            <?php else: ?>
                <table class="tbl">
                    <thead><tr><th>Дата</th><th>Сумма</th><th>Способ</th><th>Комментарий</th><th>Кто</th></tr></thead>
                    <tbody>
                    <?php foreach ($payments as $p): ?>
                        <tr>
                            <td class="mono"><?= e(date('d.m.Y H:i', strtotime((string)$p['paid_at']))) ?></td>
                            <td><b><?= e(money((float)$p['amount'])) ?></b></td>
                            <td><?= e($GLOBALS['APP_CONFIG']['payment_methods'][$p['method']] ?? $p['method']) ?></td>
                            <td><?= e($p['comment']) ?></td>
                            <td class="muted"><?= e($p['created_by']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <div class="stack">
            <form method="post" action="/booking/<?= (int)$b['id'] ?>/payment" class="stack box">
                <?= csrf_field() ?>
                <b>Зафиксировать оплату</b>
                <label>Сумма, ₽<input name="amount" value="<?= e(number_format(max(0, (float)$b['total'] - $paid), 0, '.', '')) ?>"></label>
                <label>Способ
                    <select name="method">
                        <?php foreach ($GLOBALS['APP_CONFIG']['payment_methods'] as $code => $label): ?>
                            <?php if ($code === 'ONLINE') continue; ?>
                            <option value="<?= e($code) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Комментарий<input name="comment" maxlength="250"></label>
                <button class="btn" type="submit">Добавить платёж</button>
            </form>

            <?php if ($paid > 0.009): ?>
            <form method="post" action="/booking/<?= (int)$b['id'] ?>/refund" class="stack box">
                <?= csrf_field() ?>
                <b>Вернуть оплату</b>
                <label>Сумма, ₽<input name="amount" value="<?= e(number_format($paid, 2, '.', '')) ?>"></label>
                <label>Способ
                    <select name="method">
                        <?php foreach ($GLOBALS['APP_CONFIG']['payment_methods'] as $code => $label): ?>
                            <?php if ($code === 'ONLINE') continue; ?>
                            <option value="<?= e($code) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Комментарий<input name="comment" maxlength="250" placeholder="Причина возврата"></label>
                <p class="muted small">Оплачено сейчас: <?= e(money($paid)) ?>. Возврат уменьшает оплаченную сумму и поступления в отчётах.</p>
                <button class="btn btn-danger" type="submit" data-confirm="Вернуть деньги по брони?">Оформить возврат</button>
            </form>
            <?php endif; ?>

            <form method="post" action="/booking/<?= (int)$b['id'] ?>/pay-link" class="stack box">
                <?= csrf_field() ?>
                <b>Ссылка на онлайн-оплату</b>
                <label>Сумма, ₽<input name="amount" value="<?= e(number_format(max(0, (float)$b['total'] - $paid), 0, '.', '')) ?>"></label>
                <label>Способ
                    <select name="provider">
                        <?php foreach ($providers as $code => $p): ?>
                            <?php if ($code === 'manual') continue; ?>
                            <option value="<?= e($code) ?>" <?= !$p['enabled'] ? 'disabled' : '' ?>>
                                <?= e($p['name']) ?><?= !$p['configured'] ? ' (не настроен)' : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <button class="btn btn-ghost" type="submit">Создать ссылку</button>
                <span class="muted">Настройки ЮKassa и СБП — в разделе «Настройки».</span>
            </form>
        </div>
    </div>
</section>
<?php endif; ?>
</div>

<div class="tab-panel" id="tpanel-invoices">
    <section class="card">
        <h2>Счета на оплату</h2>
        <?= view_partial_invoices($b, $invoices ?? [], $companies ?? []) ?>
    </section>
</div>
</div>

<section class="card">
    <h2>История</h2>
    <table class="tbl">
        <thead><tr><th>Когда</th><th>Кто</th><th>Действие</th><th>Данные</th></tr></thead>
        <tbody>
        <?php foreach ($log as $row): ?>
            <tr>
                <td class="mono"><?= e(date('d.m.Y H:i', strtotime((string)$row['created_at']))) ?></td>
                <td><?= e($row['user_label']) ?></td>
                <td><?= e($row['action']) ?></td>
                <td class="muted small"><?= e(mb_substr((string)$row['payload'], 0, 160)) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>
