<?php $active = 'groups'; ?>
<header class="topbar">
    <div>
        <h1>Новая групповая заявка</h1>
        <p class="muted">Отметьте активы — они займутся одной операцией.</p>
    </div>
    <div class="row">
        <div class="tabs">
            <a class="tab <?= $kind === 'NIGHT' ? 'active' : '' ?>" href="/groups/new?kind=night&in=<?= e($dateIn) ?>">Сутки</a>
            <a class="tab <?= $kind === 'HOUR' ? 'active' : '' ?>" href="/groups/new?kind=hour&in=<?= e($dateIn) ?>">Часы</a>
        </div>
        <a class="btn btn-ghost" href="/groups">К списку</a>
    </div>
</header>

<form class="card filters" method="get" action="/groups/new">
    <input type="hidden" name="kind" value="<?= $kind === 'HOUR' ? 'hour' : 'night' ?>">
    <label>Заезд <input type="date" name="in" value="<?= e($dateIn) ?>"></label>
    <?php if ($kind === 'NIGHT'): ?>
        <label>Выезд <input type="date" name="out" value="<?= e($dateOut) ?>"></label>
    <?php else: ?>
        <label>Время с <input type="time" name="time_from" value="<?= e($timeFrom ?? '12:00') ?>"></label>
        <label>Время до <input type="time" name="time_to" value="<?= e($timeTo ?? '14:00') ?>"></label>
    <?php endif; ?>
    <label>Локация
        <select name="location">
            <option value="0">Все</option>
            <?php foreach ($locations as $loc): ?>
                <option value="<?= (int)$loc['id'] ?>" <?= $locationId === (int)$loc['id'] ? 'selected' : '' ?>><?= e($loc['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <label>Направление
        <select name="direction">
            <option value="0">Все</option>
            <?php foreach ($directions as $dir): ?>
                <option value="<?= (int)$dir['id'] ?>" <?= $directionId === (int)$dir['id'] ? 'selected' : '' ?>><?= e($dir['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
    <button class="btn btn-ghost" type="submit">Показать</button>
</form>

<form class="card stack" method="post" action="/groups/create">
    <?= csrf_field() ?>
    <input type="hidden" name="kind" value="<?= e($kind) ?>">
    <input type="hidden" name="date_in" value="<?= e($dateIn) ?>">
    <input type="hidden" name="date_out" value="<?= e($dateOut) ?>">
    <?php if ($kind === 'HOUR'): ?>
        <input type="hidden" name="time_from" value="<?= e($timeFrom ?? '12:00') ?>">
        <input type="hidden" name="time_to" value="<?= e($timeTo ?? '14:00') ?>">
    <?php endif; ?>

    <?php if (!$rooms): ?>
        <p class="empty">Нет активов под выбранные условия.</p>
    <?php else: ?>
        <h2>Активы</h2>
        <table class="tbl">
            <thead><tr><th>Актив</th><th>Локация / направление</th><th>Цена</th><th>Доступность</th></tr></thead>
            <tbody>
            <?php foreach ($rooms as $room): ?>
                <tr>
                    <td>
                        <label class="check">
                            <input type="checkbox" name="room_ids[]" value="<?= (int)$room['id'] ?>" <?= $room['free'] ? '' : 'disabled' ?>>
                            <span>
                                <b><?= e($room['name']) ?></b>
                                <span class="muted"><?= e($room['type_name'] ?? '') ?></span>
                            </span>
                        </label>
                    </td>
                    <td><?= e($room['location_name'] ?? '') ?> · <?= e($room['direction_name'] ?? '—') ?></td>
                    <td><?= e(money((float)$room['price'])) ?></td>
                    <td><?= $room['free'] ? '<span class="ok">свободен</span>' : '<span class="muted">занят</span>' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <h2>Гость и условия</h2>
    <div class="form-grid">
        <label>Фамилия<input name="last_name" maxlength="80"></label>
        <label>Имя<input name="first_name" maxlength="80"></label>
        <label>Телефон<input name="phone" maxlength="32" placeholder="+7 ..."></label>
        <label>E-mail<input type="email" name="email" maxlength="120"></label>
        <label>Взрослых<input type="number" name="adults" value="1" min="1" max="50"></label>
        <label>Детей<input type="number" name="children" value="0" min="0" max="50"></label>
        <label>Скидка на группу, %<input type="number" name="discount_pct" value="0" min="0" max="90"></label>
        <label>Статус
            <select name="status">
                <option value="CONFIRMED">Подтверждена</option>
                <option value="PENDING">Новая</option>
            </select>
        </label>
        <label class="span2">Комментарий<input name="comment" maxlength="300"></label>
    </div>

    <div class="actions">
        <button class="btn" type="submit" <?= $rooms ? '' : 'disabled' ?>>Создать заявку</button>
        <span class="muted">Все отмеченные активы займутся одной транзакцией: частичного захвата не будет.</span>
    </div>
</form>
