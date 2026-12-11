<?php $active = 'audit'; ?>
<header class="topbar">
    <div>
        <h1>Журнал изменений</h1>
        <p class="muted">Справочник, настройки, брони, сотрудники и входы. Записи старше периода можно очистить.</p>
    </div>
</header>

<section class="card">
    <form class="filters" method="get" action="/audit">
        <label>С даты<input type="date" name="from" value="<?= e($from) ?>"></label>
        <label>По дату<input type="date" name="to" value="<?= e($to) ?>"></label>
        <label>Область
            <select name="scope">
                <option value="">Все</option>
                <?php foreach (audit_scopes() as $code => $label): ?>
                    <option value="<?= e($code) ?>" <?= $scope === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Действие
            <select name="action">
                <option value="">Все</option>
                <?php foreach (audit_actions() as $code => $label): ?>
                    <option value="<?= e($code) ?>" <?= $action === $code ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Сотрудник
            <select name="actor_id">
                <option value="0">Все</option>
                <?php foreach ($staff as $s): ?>
                    <option value="<?= (int)$s['id'] ?>" <?= $actorId === (int)$s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="btn btn-sm" type="submit">Показать</button>
    </form>
    <p class="muted">Найдено записей: <b><?= (int)$total ?></b><?= $total > $limit ? ', показаны последние ' . (int)$limit : '' ?>.</p>
</section>

<section class="card">
    <?php if (!$rows): ?>
        <p class="muted">За выбранный период записей нет.</p>
    <?php else: ?>
        <table class="tbl">
            <thead>
                <tr><th>Когда</th><th>Кто</th><th>Область</th><th>Действие</th><th>Что</th><th>Было → стало</th><th>IP</th></tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><?= e(dd((string)$r['created_at'])) ?></td>
                    <td>
                        <?= e((string)$r['actor_name']) ?>
                        <span class="muted small"><?= e((string)$r['actor_role']) ?></span>
                    </td>
                    <td><?= e(audit_scope_label((string)$r['scope'])) ?></td>
                    <td><?= e(audit_action_label((string)$r['action'])) ?></td>
                    <td>
                        <?php if ((string)$r['field'] !== ''): ?>
                            <?= e((string)$r['field']) ?>
                        <?php elseif ((string)$r['payload'] !== ''): ?>
                            <span class="muted small"><?= e((string)$r['payload']) ?></span>
                        <?php endif; ?>
                        <?php if ($r['entity_id'] !== null): ?>
                            <span class="muted small">#<?= (int)$r['entity_id'] ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($r['old_value'] !== null || $r['new_value'] !== null): ?>
                            <span class="muted"><?= e((string)$r['old_value']) ?></span>
                            →
                            <b><?= e((string)$r['new_value']) ?></b>
                        <?php endif; ?>
                    </td>
                    <td class="muted small"><?= e((string)$r['ip']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <?php if ($total > $limit): ?>
            <div class="filters">
                <?php $prev = max(0, $offset - $limit); $next = $offset + $limit; ?>
                <?php if ($offset > 0): ?>
                    <a class="btn btn-sm" href="/audit?from=<?= e($from) ?>&to=<?= e($to) ?>&scope=<?= e($scope) ?>&action=<?= e($action) ?>&actor_id=<?= (int)$actorId ?>&offset=<?= $prev ?>">Назад</a>
                <?php endif; ?>
                <?php if ($total > $next): ?>
                    <a class="btn btn-sm" href="/audit?from=<?= e($from) ?>&to=<?= e($to) ?>&scope=<?= e($scope) ?>&action=<?= e($action) ?>&actor_id=<?= (int)$actorId ?>&offset=<?= $next ?>">Вперёд</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>
