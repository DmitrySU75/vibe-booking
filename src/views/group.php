<?php $active = 'groups'; ?>
<?php
$gLabels = group_statuses();
$bLabels = $GLOBALS['APP_CONFIG']['booking_statuses'];
$paid = group_paid((int)$group['id']);
$total = (float)$group['total'];
$remaining = max(0.0, round($total - $paid, 2));
$discount = (float)($group['discount_pct'] ?? 0);
$isActive = !in_array((string)$group['status'], ['CANCELLED', 'CLOSED'], true);
$aliveItems = array_values(array_filter($items, static fn(array $i): bool => $i['status'] !== 'CANCELLED'));
$stageStatus = function_exists('b24_group_stage_status')
    ? b24_group_stage_status((string)$group['status'])
    : ((string)$group['status'] === 'CLOSED' ? 'CHECKOUT' : (string)$group['status']);
?>
<header class="topbar">
    <div>
        <h1>
            <?= e(group_display_name($group)) ?>
            <span class="muted mono small"><?= e($group['code']) ?></span>
        </h1>
        <p class="muted">
            <span class="pill st-<?= e($stageStatus) ?>"><?= e($gLabels[$group['status']] ?? $group['status']) ?></span>
            · <?= e(dd((string)$group['date_in'])) ?><?= ($group['kind'] ?? 'NIGHT') === 'HOUR'
                ? ' ' . e((string)$group['time_from']) . '–' . e((string)$group['time_to'])
                : ' → ' . e(dd((string)$group['date_out'])) ?>
            · <?= count($aliveItems) ?> из <?= count($items) ?> поз.
            <?php if ((int)($group['b24_entity_id'] ?? 0) > 0 && function_exists('b24_portal_url') && b24_portal_url() !== ''): ?>
                · <a href="<?= e(b24_portal_url() . '/crm/' . ((string)($group['b24_entity_type'] ?? 'deal') === 'lead' ? 'lead' : 'deal') . '/details/' . (int)$group['b24_entity_id'] . '/') ?>"
                     target="_blank" rel="noopener">открыть в Битрикс24 ↗</a>
            <?php endif; ?>
        </p>
    </div>
    <a class="btn btn-ghost" href="/groups">К списку</a>
</header>

<div class="cards">
    <section class="card">
        <h2>Итог</h2>
        <p class="big"><?= e(money($total)) ?></p>
        <p class="muted">
            <?php if ($discount > 0): ?>с учётом скидки <?= e((string)$discount) ?>% · <?php endif; ?>
            Предоплата: <?= e(money((float)$group['prepay_required'])) ?>
        </p>
        <p>Оплачено: <b><?= e(money($paid)) ?></b> · Остаток: <b><?= e(money($remaining)) ?></b></p>
        <?php if (can('payment.edit') && (string)$group['status'] !== 'CANCELLED' && $remaining > 0): ?>
            <form class="stack box" method="post" action="/groups/<?= (int)$group['id'] ?>/pay">
                <?= csrf_field() ?>
                <div class="row">
                    <label>Сумма<input name="amount" value="<?= e((string)$remaining) ?>" required></label>
                    <label>Способ
                        <select name="method">
                            <?php foreach ($GLOBALS['APP_CONFIG']['payment_methods'] as $code => $label): ?>
                                <option value="<?= e($code) ?>"><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
                <label>Комментарий<input name="comment" maxlength="250" placeholder="предоплата, доплата…"></label>
                <button class="btn" type="submit">Принять оплату по группе</button>
                <span class="muted small">Распределится по позициям пропорционально остатку каждой.</span>
            </form>
        <?php endif; ?>
    </section>
    <section class="card">
        <h2>Гость</h2>
        <?php if ($guest): ?>
            <p><b><?= e(trim(($guest['last_name'] ?? '') . ' ' . ($guest['first_name'] ?? ''))) ?></b></p>
            <p class="muted"><?= e((string)($guest['phone'] ?? '')) ?><br><?= e((string)($guest['email'] ?? '')) ?></p>
            <a class="link" href="/guest/<?= (int)$guest['id'] ?>">Карточка гостя</a>
        <?php else: ?>
            <p class="muted">Гость не указан.</p>
        <?php endif; ?>
        <?php if ((string)($group['comment'] ?? '') !== ''): ?>
            <p><b>Комментарий:</b> <?= e((string)$group['comment']) ?></p>
        <?php endif; ?>
    </section>
</div>

<section class="card">
    <h2>Позиции</h2>
    <table class="tbl">
        <thead><tr><th>Актив</th><th>Период</th><th>Статус</th><th>Сумма</th><th>К оплате</th><th>Оплачено</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($items as $item): ?>
            <tr>
                <td><b><?= e($item['room_name']) ?></b> <span class="muted"><?= e($item['type_name']) ?></span></td>
                <td class="mono">
                    <?= e(dd((string)$item['date_in'])) ?>
                    <?= ($item['kind'] ?? 'NIGHT') === 'HOUR'
                        ? ' ' . e((string)$item['time_from']) . '–' . e((string)$item['time_to'])
                        : ' → ' . e(dd((string)$item['date_out'])) ?>
                </td>
                <td><span class="pill st-<?= e($item['status']) ?>"><?= e($bLabels[$item['status']] ?? $item['status']) ?></span></td>
                <td><?= e(money((float)$item['total'])) ?></td>
                <td><?= $item['status'] === 'CANCELLED' ? '—' : e(money(group_position_share($item, $discount))) ?></td>
                <td><?= e(money(booking_paid((int)$item['id']))) ?></td>
                <td>
                    <a class="link" href="/booking/<?= (int)$item['id'] ?>">Открыть</a>
                    <?php if (can('booking.edit') && $isActive && $item['status'] !== 'CANCELLED' && count($aliveItems) > 1): ?>
                        <form method="post" action="/groups/<?= (int)$group['id'] ?>/item-remove" class="inline"
                              data-confirm="Снять позицию из заявки?">
                            <?= csrf_field() ?>
                            <input type="hidden" name="booking_id" value="<?= (int)$item['id'] ?>">
                            <button class="link danger" type="submit">Снять</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>

<div class="accordion">
<?php if (can('booking.edit') && $isActive): ?>
<details class="accordion-item">
    <summary class="accordion-head">Редактировать заявку и статусы</summary>
    <div class="accordion-body">
    <form class="stack" method="post" action="/groups/<?= (int)$group['id'] ?>/update">
        <?= csrf_field() ?>
        <div class="form-grid">
            <label>Фамилия<input name="last_name" maxlength="80" value="<?= e((string)($guest['last_name'] ?? '')) ?>"></label>
            <label>Имя<input name="first_name" maxlength="80" value="<?= e((string)($guest['first_name'] ?? '')) ?>"></label>
            <label>Телефон<input name="phone" maxlength="32" value="<?= e((string)($guest['phone'] ?? '')) ?>" placeholder="+7 ..."></label>
            <label>E-mail<input type="email" name="email" maxlength="120" value="<?= e((string)($guest['email'] ?? '')) ?>"></label>
            <label>Скидка на группу, %<input type="number" name="discount_pct" value="<?= (float)$discount ?>" min="0" max="90" step="0.5"></label>
        </div>
        <label>Комментарий<input name="comment" maxlength="300" value="<?= e((string)($group['comment'] ?? '')) ?>"></label>
        <p class="muted small">Смена гостя и скидки применяется ко всем живым позициям; сумма и сделка в CRM пересчитываются.</p>
        <div class="actions"><button class="btn" type="submit">Сохранить шапку</button></div>
    </form>

    <hr>
    <form class="row" method="post" action="/groups/<?= (int)$group['id'] ?>/status">
        <?= csrf_field() ?>
        <label>Статус всех живых позиций
            <select name="status">
                <?php foreach ($bLabels as $code => $label): ?>
                    <option value="<?= e($code) ?>" <?= $group['status'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="btn btn-ghost" type="submit">Применить ко всем позициям</button>
    </form>
    </div>
</details>
<?php endif; ?>

<?php if (can('booking.edit') && $isActive): ?>
<details class="accordion-item">
    <summary class="accordion-head">Добавить позицию</summary>
    <div class="accordion-body">
    <form method="post" action="/groups/<?= (int)$group['id'] ?>/item-add">
        <?= csrf_field() ?>
        <div class="form-grid">
            <label>Актив
                <select name="room_id" required>
                    <?php foreach ($rooms as $room): ?>
                        <option value="<?= (int)$room['id'] ?>"><?= e($room['name']) ?> · <?= e($room['type_name'] ?? '') ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>Режим
                <select name="kind">
                    <option value="NIGHT">Сутки</option>
                    <option value="HOUR">Часы</option>
                </select>
            </label>
            <label>С <input type="date" name="date_in" value="<?= e((string)$group['date_in']) ?>" required></label>
            <label>По <input type="date" name="date_out" value="<?= e((string)$group['date_out']) ?>"></label>
            <label>Время с <input type="time" name="time_from"></label>
            <label>Время до <input type="time" name="time_to"></label>
        </div>
        <div class="actions">
            <button class="btn" type="submit">Добавить</button>
            <span class="muted">Позиция проверяется на занятость заново.</span>
        </div>
    </form>
    </div>
</details>
<?php endif; ?>

<?php if (can('booking.edit') && $isActive): ?>
<details class="accordion-item">
    <summary class="accordion-head">Добавить существующую бронь</summary>
    <div class="accordion-body">
        <form method="post" action="/groups/<?= (int)$group['id'] ?>/attach">
            <?= csrf_field() ?>
            <div class="form-grid">
                <label>Код брони
                    <input name="booking_ref" required placeholder="B07A7C7">
                </label>
            </div>
            <div class="actions">
                <button class="btn" type="submit">Добавить в группу</button>
                <span class="muted">Бронь должна быть ещё не в группе; даты и актив не меняются.</span>
            </div>
        </form>
    </div>
</details>
<?php endif; ?>

<?php if (can('booking.cancel') && $isActive): ?>
<details class="accordion-item">
    <summary class="accordion-head">Отмена заявки</summary>
    <div class="accordion-body">
        <form method="post" action="/groups/<?= (int)$group['id'] ?>/cancel"
              data-confirm="Отменить все позиции заявки?">
            <?= csrf_field() ?>
            <label>Причина<input name="reason" maxlength="255" placeholder="Отказ гостя"></label>
            <div class="actions">
                <button class="btn btn-danger" type="submit">Отменить заявку</button>
                <span class="muted">Отменяются все живые позиции.</span>
            </div>
        </form>
    </div>
</details>
<?php endif; ?>
</div>
