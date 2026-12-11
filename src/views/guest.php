<?php $active = 'guests'; ?>
<header class="topbar">
    <div>
        <h1><?= e(trim($g['last_name'] . ' ' . $g['first_name'] . ' ' . $g['middle_name'])) ?: 'Без имени' ?></h1>
        <p class="muted">Карточка гостя · <?= count($bookings) ?> проживаний</p>
    </div>
    <a class="btn btn-ghost" href="/guests">К списку</a>
</header>

<div class="cols">
    <section class="card">
        <h2>Контакты</h2>
        <?php if (can('guest.edit')): ?>
        <form class="stack" method="post" action="/guest/save">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int)$g['id'] ?>">
            <div class="form-grid">
                <label>Фамилия<input name="last_name" value="<?= e($g['last_name']) ?>" maxlength="80"></label>
                <label>Имя<input name="first_name" value="<?= e($g['first_name']) ?>" maxlength="80"></label>
                <label>Отчество<input name="middle_name" value="<?= e($g['middle_name']) ?>" maxlength="80"></label>
                <label>Телефон<input name="phone" value="<?= e($g['phone']) ?>" maxlength="32"></label>
                <label>E-mail<input name="email" value="<?= e($g['email']) ?>" maxlength="120"></label>
                <label>Страна<input name="country" value="<?= e($g['country']) ?>" maxlength="80"></label>
                <label class="span2">Заметка<textarea name="note" rows="3"><?= e((string)$g['note']) ?></textarea></label>
            </div>
            <button class="btn" type="submit">Сохранить</button>
        </form>
        <?php else: ?>
            <dl class="kv">
                <dt>Телефон</dt><dd class="mono"><?= e($g['phone']) ?></dd>
                <dt>E-mail</dt><dd><?= e($g['email']) ?></dd>
                <dt>Страна</dt><dd><?= e($g['country']) ?></dd>
                <dt>Заметка</dt><dd><?= e((string)$g['note']) ?></dd>
            </dl>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>История проживаний</h2>
        <?php if (!$bookings): ?>
            <p class="empty">Проживаний пока не было.</p>
        <?php else: ?>
            <table class="tbl">
                <thead><tr><th>Код</th><th>Номер</th><th>Даты</th><th>Сумма</th><th>Статус</th></tr></thead>
                <tbody>
                <?php foreach ($bookings as $b): ?>
                    <tr class="rowlink" data-href="/booking/<?= (int)$b['id'] ?>">
                        <td class="mono"><?= e($b['code']) ?></td>
                        <td><?= e($b['room_name']) ?></td>
                        <td class="mono"><?= e(dd((string)$b['date_in'])) ?> → <?= e(dd((string)$b['date_out'])) ?></td>
                        <td><?= e(money((float)$b['total'])) ?></td>
                        <td><span class="pill st-<?= e($b['status']) ?>"><?= e($GLOBALS['APP_CONFIG']['booking_statuses'][$b['status']] ?? $b['status']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</div>
