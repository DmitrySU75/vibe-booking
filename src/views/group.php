<?php $active = 'bookings'; ?>
<header class="topbar">
    <div>
        <h1>Заявка <?= e($group['code']) ?></h1>
        <p class="muted">
            <?= e($group['status']) ?> ·
            <?= e(dd((string)$group['date_in'])) ?><?= ($group['kind'] ?? 'NIGHT') === 'HOUR'
                ? ' ' . e((string)$group['time_from']) . '–' . e((string)$group['time_to'])
                : ' → ' . e(dd((string)$group['date_out'])) ?>
            · <?= count($items) ?> поз.
        </p>
    </div>
    <a class="btn btn-ghost" href="/groups">К списку</a>
</header>

<div class="cards">
    <section class="card">
        <h2>Итог</h2>
        <p class="big"><?= e(money((float)$group['total'])) ?></p>
        <p class="muted">
            Предоплата: <?= e(money((float)$group['prepay_required'])) ?>
            <?php if ((float)$group['discount_pct'] > 0): ?>
                · скидка <?= e((string)(float)$group['discount_pct']) ?>%
            <?php endif; ?>
        </p>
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
    </section>
</div>

<section class="card">
    <h2>Позиции</h2>
    <table class="tbl">
        <thead><tr><th>Актив</th><th>Период</th><th>Статус</th><th>Сумма</th><th>Предоплата</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($items as $item): ?>
            <tr>
                <td><b><?= e($item['room_name']) ?></b><span class="muted"><?= e($item['type_name']) ?></span></td>
                <td class="mono">
                    <?= e(dd((string)$item['date_in'])) ?>
                    <?= ($item['kind'] ?? 'NIGHT') === 'HOUR'
                        ? ' ' . e((string)$item['time_from']) . '–' . e((string)$item['time_to'])
                        : ' → ' . e(dd((string)$item['date_out'])) ?>
                </td>
                <td><span class="badge"><?= e((string)$item['status']) ?></span></td>
                <td><?= e(money((float)$item['total'])) ?></td>
                <td><?= e(money((float)$item['prepay_required'])) ?></td>
                <td>
                    <a class="link" href="/booking/<?= (int)$item['id'] ?>">Открыть</a>
                    <?php if (can('booking.edit') && $group['status'] !== 'CANCELLED' && count($items) > 1): ?>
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

<?php if (can('booking.edit') && !in_array((string)$group['status'], ['CANCELLED', 'CLOSED'], true)): ?>
<section class="card stack">
    <h2>Добавить позицию</h2>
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
</section>
<?php endif; ?>

<?php if (can('booking.cancel') && !in_array((string)$group['status'], ['CANCELLED', 'CLOSED'], true)): ?>
<section class="card stack">
    <h2>Отмена заявки</h2>
    <form method="post" action="/groups/<?= (int)$group['id'] ?>/cancel"
          data-confirm="Отменить все позиции заявки?">
        <?= csrf_field() ?>
        <label>Причина<input name="reason" maxlength="255" placeholder="Отказ гостя"></label>
        <div class="actions">
            <button class="btn btn-danger" type="submit">Отменить заявку</button>
            <span class="muted">Отменяются все живые позиции.</span>
        </div>
    </form>
</section>
<?php endif; ?>
