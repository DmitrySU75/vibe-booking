<?php $active = 'staff'; ?>
<header class="topbar">
    <div>
        <h1>Сотрудники и доступы</h1>
        <p class="muted"><?= count($list) ?> учётных записей · 5 уровней доступа</p>
    </div>
</header>

<form class="inline" method="get" action="/staff">
    <label>Локация
        <select name="location" data-autosubmit>
            <option value="0">Все</option>
            <?php foreach (($locations ?? []) as $loc): ?>
                <option value="<?= (int)$loc['id'] ?>" <?= (int)($locationSel ?? 0) === (int)$loc['id'] ? 'selected' : '' ?>><?= e((string)$loc['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </label>
</form>

<section class="card">
    <h2>Сотрудники из Битрикс24</h2>
    <form class="filters" method="post" action="/staff/import">
        <?= csrf_field() ?>
        <label>Роль для новых записей
            <select name="default_role">
                <?php foreach ($roles as $code => $label): ?>
                    <option value="<?= e($code) ?>" <?= $code === 'FRONTDESK' ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="btn" type="submit">Загрузить из Битрикс24</button>
        <span class="muted small">
            <?= $syncedAt ? 'Последняя загрузка: ' . e(dd(substr((string)$syncedAt, 0, 10))) : 'Ещё не загружали' ?>.
            Читаются только активные сотрудники. Уведомления никому не отправляются.
        </span>
    </form>
</section>

<section class="card">
    <h2>Права ролей
        <?php if (!empty($hasOverrides)): ?>
            <form class="inline" method="post" action="/staff/permissions">
                <?= csrf_field() ?>
                <input type="hidden" name="reset" value="1">
                <button class="link small" type="submit">Вернуть как в конфиге</button>
            </form>
        <?php endif; ?>
    </h2>
    <form method="post" action="/staff/permissions">
        <?= csrf_field() ?>
        <div class="table-wrap">
        <table class="tbl">
            <thead>
            <tr>
                <th>Раздел</th>
                <?php foreach ($roles as $code => $label): ?>
                    <th class="center"><?= e($label) ?></th>
                <?php endforeach; ?>
            </tr>
            </thead>
            <tbody>
            <?php foreach ($catalog as $perm => $title): ?>
                <tr>
                    <td><?= e($title) ?></td>
                    <?php foreach ($roles as $code => $label): ?>
                        <?php
                        $isChecked = in_array($perm, $rolePerms[$code] ?? [], true);
                        $isLocked = in_array($perm, $locked[$code] ?? [], true);
                        ?>
                        <td class="center">
                            <input type="checkbox"
                                   name="perm[<?= e($code) ?>][]"
                                   value="<?= e($perm) ?>"
                                   aria-label="Право <?= e($perm) ?> для роли <?= e($code) ?>"
                                   title="<?= e($perm) ?>"
                                   <?= $isChecked ? 'checked' : '' ?>
                                   <?= $isLocked ? 'disabled title="Нельзя снять у роли «Разработчик»"' : '' ?>>
                            <?php if ($isLocked && !$isChecked): ?>
                                <input type="hidden" name="perm[<?= e($code) ?>][]" value="<?= e($perm) ?>">
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <div class="actions">
            <button class="btn" type="submit">Сохранить права</button>
            <span class="muted small">Изменения действуют сразу после сохранения, деплой не нужен. У роли «Разработчик» нельзя снять «Настройки системы» и «Сотрудники и доступы».</span>
        </div>
    </form>
</section>

<section class="card">
    <h2>Учётные записи
        <?php if ($canSeeInactive): ?>
            <a class="link small" href="/staff<?= $showInactive ? '' : '?show=inactive' ?>">
                <?= $showInactive ? 'Показывать только активных' : 'Показывать отключённых (' . (int)$inactiveCount . ')' ?>
            </a>
        <?php endif; ?>
    </h2>
    <table class="tbl">
        <thead><tr><th>Сотрудник</th><th>Роль</th><th>ID в Битрикс24</th><th>Логин</th><th>Активен</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($list as $s): ?>
            <tr>
                <td>
                    <b><?= e($s['name'] ?: 'Без имени') ?></b>
                    <span class="muted"><?= e($s['email']) ?></span>
                </td>
                <td><?= e($roles[$s['role']] ?? $s['role']) ?></td>
                <td class="mono"><?= e((string)($s['vibe_user_id'] ?? '')) ?: '—' ?></td>
                <td class="mono"><?= e((string)($s['login'] ?? '')) ?: '—' ?></td>
                <td><?= (int)$s['active'] === 1 ? 'да' : 'нет' ?></td>
                <td>
                    <details>
                        <summary class="link">Изменить</summary>
                        <form class="stack box" method="post" action="/staff/save">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                            <label>Имя<input name="name" value="<?= e($s['name']) ?>" maxlength="120"></label>
                            <label>E-mail<input name="email" value="<?= e($s['email']) ?>" maxlength="120"></label>
                            <label>Роль
                                <select name="role">
                                    <?php foreach ($roles as $code => $label): ?>
                                        <option value="<?= e($code) ?>" <?= $s['role'] === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>ID пользователя Битрикс24<input name="vibe_user_id" value="<?= e((string)($s['vibe_user_id'] ?? '')) ?>"></label>
                            <label>Логин<input name="login" value="<?= e((string)($s['login'] ?? '')) ?>" maxlength="64"></label>
                            <label>Новый пароль<input type="password" name="password" maxlength="120" placeholder="оставьте пустым, чтобы не менять"></label>
                            <label>Активен
                                <select name="active">
                                    <option value="1" <?= (int)$s['active'] === 1 ? 'selected' : '' ?>>Да</option>
                                    <option value="0" <?= (int)$s['active'] !== 1 ? 'selected' : '' ?>>Нет</option>
                                </select>
                            </label>
                            <button class="btn btn-sm" type="submit">Сохранить</button>
                        </form>
                        <form class="stack box" method="post" action="/staff/directions">
                            <?= csrf_field() ?>
                            <input type="hidden" name="staff_id" value="<?= (int)$s['id'] ?>">
                            <b>Направления</b>
                            <?php $mine = $assigned[(int)$s['id']] ?? []; ?>
                            <?php foreach ($dirsByLoc as $locationName => $dirs): ?>
                                <?php $locId = (int)($dirs[0]['location_id'] ?? 0); ?>
                                <?php $allMine = $dirs !== [] && count(array_filter($dirs, static fn(array $d): bool => in_array((int)$d['id'], $mine, true))) === count($dirs); ?>
                                <div class="muted small"><?= e((string)$locationName) ?></div>
                                <?php if ($locId > 0): ?>
                                    <label class="check">
                                        <input type="checkbox" name="location_ids[]" value="<?= $locId ?>" <?= $allMine ? 'checked' : '' ?>>
                                        Весь отель (все направления локации)
                                    </label>
                                <?php endif; ?>
                                <?php foreach ($dirs as $d): ?>
                                    <label class="check">
                                        <input type="checkbox" name="direction_ids[]" value="<?= (int)$d['id'] ?>"
                                            <?= in_array((int)$d['id'], $mine, true) ? 'checked' : '' ?>>
                                        <?= e($d['name']) ?>
                                    </label>
                                <?php endforeach; ?>
                            <?php endforeach; ?>
                            <p class="muted small">Ничего не отмечено — сотрудник не видит ни одной локации и ни одной брони.</p>
                            <button class="btn btn-sm" type="submit">Сохранить направления</button>
                        </form>
                    </details>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>

<section class="card">
    <h2>Добавить сотрудника</h2>
    <form class="stack" method="post" action="/staff/save">
        <?= csrf_field() ?>
        <div class="form-grid">
            <label>Имя<input name="name" required maxlength="120"></label>
            <label>E-mail<input name="email" maxlength="120"></label>
            <label>Роль
                <select name="role">
                    <?php foreach ($roles as $code => $label): ?>
                        <option value="<?= e($code) ?>"><?= e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>ID пользователя Битрикс24<input name="vibe_user_id" placeholder="например 1183"></label>
            <label>Логин<input name="login" maxlength="64"></label>
            <label>Пароль<input type="password" name="password" maxlength="120"></label>
        </div>
        <input type="hidden" name="active" value="1">
        <button class="btn" type="submit">Добавить</button>
        <p class="muted small">На своём сервере сотрудник входит по логину и паролю. ID пользователя Битрикс24
            необязателен — он связывает учётную запись с сотрудником портала.</p>
    </form>
</section>
