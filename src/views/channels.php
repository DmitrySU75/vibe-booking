<?php $active = 'channels'; ?>
<header class="topbar">
    <div>
        <h1>Каналы продаж</h1>
        <p class="muted">Загрузка броней из каналов и выгрузка доступности — по API</p>
    </div>
    <form method="get" action="/channels" class="inline">
        <label>Локация
            <select name="location" data-autosubmit>
                <option value="0">Все доступные</option>
                <?php foreach ($locations as $loc): ?>
                    <option value="<?= (int)$loc['id'] ?>" <?= (int)($locationSel ?? 0) === (int)$loc['id'] ? 'selected' : '' ?>><?= e((string)$loc['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <noscript><button class="btn btn-sm" type="submit">Показать</button></noscript>
    </form>
</header>

<section class="card">
    <h2>Подключения</h2>
    <table class="tbl">
        <thead><tr><th>Канал</th><th>Локация</th><th>Юрлицо</th><th>Код</th><th>Тип</th><th>Обмен</th><th>Последняя синхронизация</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($channels as $c): ?>
            <tr>
                <td>
                    <b><?= e($c['name']) ?></b>
                    <span class="muted"><?= e($c['notes']) ?></span>
                </td>
                <td><?= e((string)($c['location_name'] ?? '—')) ?></td>
                <td class="muted"><?= e((string)($c['company_name'] ?? '—')) ?></td>
                <td class="mono"><?= e($c['code']) ?></td>
                <td><?= e(['OTA' => 'ОТА', 'SITE' => 'Сайт', 'MANUAL' => 'Ручной'][$c['kind']] ?? $c['kind']) ?></td>
                <td>
                    <?php if ((int)$c['enabled'] === 1): ?><span class="pill st-CONFIRMED">активен</span>
                    <?php else: ?><span class="pill st-CANCELLED">выключен</span><?php endif; ?>
                    <?php if ($c['api_key_hash'] !== ''): ?><span class="pill st-CHECKIN">ключ задан</span><?php endif; ?>
                </td>
                <td class="mono"><?= e($c['last_sync_at'] ? date('d.m.Y H:i', strtotime((string)$c['last_sync_at'])) : '—') ?></td>
                <td>
                    <?php if (can('channels.manage')): ?>
                    <details>
                        <summary class="link">Настроить</summary>
                        <form class="stack box" method="post" action="/channels/save">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                            <label>Код<input name="code" value="<?= e($c['code']) ?>" required maxlength="32"></label>
                            <label>Название<input name="name" value="<?= e($c['name']) ?>" required maxlength="120"></label>
                            <label>Локация
                                <select name="location_id">
                                    <option value="0">— не указана —</option>
                                    <?php foreach ($locations as $loc): ?>
                                        <option value="<?= (int)$loc['id'] ?>" <?= (int)($c['location_id'] ?? 0) === (int)$loc['id'] ? 'selected' : '' ?>><?= e((string)$loc['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>Тип
                                <select name="kind">
                                    <?php foreach (['OTA' => 'ОТА', 'SITE' => 'Сайт', 'MANUAL' => 'Ручной'] as $k => $l): ?>
                                        <option value="<?= $k ?>" <?= $c['kind'] === $k ? 'selected' : '' ?>><?= $l ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>Включён
                                <select name="enabled">
                                    <option value="1" <?= (int)$c['enabled'] === 1 ? 'selected' : '' ?>>Да</option>
                                    <option value="0" <?= (int)$c['enabled'] !== 1 ? 'selected' : '' ?>>Нет</option>
                                </select>
                            </label>
                            <label>Ключ канала (новый)<input name="api_key" maxlength="120" placeholder="оставьте пустым, чтобы не менять"></label>
                            <label>Адрес выгрузки (https)<input name="push_url" value="<?= e($c['push_url']) ?>" maxlength="255"></label>
                            <label>Заметка<input name="notes" value="<?= e($c['notes']) ?>" maxlength="255"></label>
                            <button class="btn btn-sm" type="submit">Сохранить</button>
                        </form>
                        <form method="post" action="/channels/key" class="inline" style="margin-top:8px"
                              data-confirm="Выпустить новый ключ? Старый перестанет работать.">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                            <button class="link" type="submit">Выпустить новый ключ</button>
                        </form>
                    </details>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>

<section class="card">
    <h2>Как работает обмен</h2>
    <div class="api-doc">
        <p>Канал забирает доступность и передаёт брони. Авторизация — заголовок
            <code>X-Channel-Key</code> с ключом канала.</p>
        <pre>GET  /api/channel/{code}/availability?from=2026-12-01&amp;to=2026-12-10&amp;guests=2
POST /api/channel/{code}/reservations
     {"external_id":"OTA-123","room_type_code":"STD","date_in":"2026-12-01",
      "date_out":"2026-12-03","adults":2,"guest":{"last_name":"Иванов","phone":"+7916..."}}
POST /api/channel/{code}/reservations/{external_id}/cancel</pre>
        <p>Исходящие события (создание, изменение, отмена брони) копятся в очереди и
            отправляются на адрес выгрузки канала.</p>
    </div>
</section>

<div class="cols">
    <section class="card">
        <h2>Очередь выгрузки</h2>
        <dl class="kv">
            <?php foreach (['NEW' => 'Ожидают', 'SENT' => 'Отправлены', 'FAILED' => 'С ошибкой'] as $k => $label): ?>
                <dt><?= e($label) ?></dt><dd><?= (int)($queue[$k] ?? 0) ?></dd>
            <?php endforeach; ?>
        </dl>
        <?php if (can('channels.manage')): ?>
        <form method="post" action="/api/outbox/flush">
            <?= csrf_field() ?>
            <button class="btn" type="submit">Отправить очередь</button>
        </form>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Журнал обмена</h2>
        <?php if (!$log): ?>
            <p class="empty">Событий ещё не было.</p>
        <?php else: ?>
            <table class="tbl tight">
                <thead><tr><th>Когда</th><th>Канал</th><th>Событие</th><th>Статус</th></tr></thead>
                <tbody>
                <?php foreach ($log as $row): ?>
                    <tr>
                        <td class="mono"><?= e(date('d.m H:i', strtotime((string)$row['created_at']))) ?></td>
                        <td><?= e((string)$row['channel_name']) ?></td>
                        <td><?= e($row['event']) ?></td>
                        <td><span class="pill st-<?= $row['status'] === 'SENT' ? 'CONFIRMED' : ($row['status'] === 'FAILED' ? 'CANCELLED' : 'PENDING') ?>"><?= e($row['status']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</div>
