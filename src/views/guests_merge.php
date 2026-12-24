<?php $active = 'guests'; ?>
<header class="topbar">
    <div>
        <h1>Объединение клиентов</h1>
        <p class="muted">Выбрано карточек: <?= count($guests) ?>. Останется одна — отметьте её как основную.</p>
    </div>
    <div class="topbar-actions">
        <a class="btn btn-ghost" href="/guests">Отмена</a>
    </div>
</header>

<form class="card" method="post" action="/guests/merge">
    <?= csrf_field() ?>
    <input type="hidden" name="ids" value="<?= e(implode(',', $ids)) ?>">

    <table class="tbl">
        <thead>
        <tr>
            <th style="width:44px">Основная</th>
            <th>ФИО</th>
            <th>Телефон</th>
            <th>E-mail</th>
            <th class="num">Броней</th>
            <th class="num">Групп</th>
            <th class="num">Оплачено</th>
            <th>Создана</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($guests as $id => $g): ?>
            <?php $stat = $stats[$id] ?? ['bookings' => 0, 'groups' => 0, 'paid' => 0.0]; ?>
            <tr>
                <td class="center">
                    <input type="radio" name="keep" value="<?= (int)$id ?>" <?= (int)$keep === (int)$id ? 'checked' : '' ?>>
                </td>
                <td>
                    <b><?= e(trim(($g['last_name'] ?? '') . ' ' . ($g['first_name'] ?? '') . ' ' . ($g['middle_name'] ?? ''))) ?: 'Без имени' ?></b>
                    <span class="muted">#<?= (int)$id ?></span>
                </td>
                <td class="mono"><?= e((string)($g['phone'] ?? '')) ?: '<span class="muted">—</span>' ?></td>
                <td><?= e((string)($g['email'] ?? '')) ?: '<span class="muted">—</span>' ?></td>
                <td class="num"><?= (int)$stat['bookings'] ?></td>
                <td class="num"><?= (int)$stat['groups'] ?></td>
                <td class="num"><?= $stat['paid'] > 0 ? e(money((float)$stat['paid'])) : '<span class="muted">—</span>' ?></td>
                <td class="muted"><?= e(dd((string)($g['created_at'] ?? ''))) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <div class="notice" style="margin-top:14px">
        <p><b>Что произойдёт:</b></p>
        <ul>
            <li>брони и групповые заезды выбранных карточек перейдут на основную;</li>
            <li>пустые поля основной (телефон, e-mail, отчество, страна, заметка) заполнятся из остальных;</li>
            <li>остальные карточки будут удалены;</li>
            <li><b>перед объединением автоматически создаётся полный бэкап базы</b> — если что-то пойдёт не так, его можно восстановить.</li>
        </ul>
    </div>

    <div class="row" style="margin-top:14px">
        <button class="btn" type="submit">Объединить</button>
        <a class="btn btn-ghost" href="/guests">Отмена</a>
    </div>
</form>
