<?php $active = 'bookings'; ?>
<header class="topbar">
    <div>
        <h1>Изменить бронь <span class="mono"><?= e($b['code']) ?></span></h1>
        <p class="muted"><?= e($b['room_name']) ?> · <?= e(dd((string)$b['date_in'])) ?> → <?= e(dd((string)$b['date_out'])) ?></p>
    </div>
    <a class="btn btn-ghost" href="/booking/<?= (int)$b['id'] ?>">Отмена</a>
</header>

<form class="card stack" method="post" action="/booking/<?= (int)$b['id'] ?>/update">
    <?= csrf_field() ?>
    <div class="form-grid">
        <label>Номер
            <select name="room_id">
                <?php foreach ($rooms as $room): ?>
                    <option value="<?= (int)$room['id'] ?>" <?= (int)$room['id'] === (int)$b['room_id'] ? 'selected' : '' ?>>
                        <?= e($room['name']) ?> — <?= e($room['type_name']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Заезд <input type="date" name="date_in" value="<?= e((string)$b['date_in']) ?>"></label>
        <label>Выезд <input type="date" name="date_out" value="<?= e((string)$b['date_out']) ?>"></label>
        <label>Взрослых <input type="number" name="adults" min="1" max="12" value="<?= (int)$b['adults'] ?>"></label>
        <label>Детей <input type="number" name="children" min="0" max="8" value="<?= (int)$b['children'] ?>"></label>
        <label>Статус
            <select name="status">
                <?php foreach ($GLOBALS['APP_CONFIG']['booking_statuses'] as $code => $label): ?>
                    <option value="<?= e($code) ?>" <?= $b['status'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Сумма, ₽ <input name="total" value="<?= e(number_format((float)$b['total'], 2, '.', '')) ?>"></label>
        <label>Гость
            <select name="guest_id">
                <option value="">— без изменений —</option>
                <?php foreach ($guests as $g): ?>
                    <option value="<?= (int)$g['id'] ?>" <?= (int)$g['id'] === (int)$b['guest_id'] ? 'selected' : '' ?>>
                        <?= e(trim($g['last_name'] . ' ' . $g['first_name'])) ?> · <?= e($g['phone']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="span2">Комментарий<input name="comment" maxlength="300" value="<?= e((string)$b['comment']) ?>"></label>
    </div>
    <div class="actions">
        <button class="btn" type="submit">Сохранить</button>
        <span class="muted">При смене номера или дат проверяется пересечение с другими бронями.</span>
    </div>
</form>
