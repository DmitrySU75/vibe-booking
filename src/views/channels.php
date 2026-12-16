<?php $active = 'channels'; ?>
<header class="topbar">
    <div>
        <h1>Каналы продаж</h1>
        <p class="muted">Channel Manager: подключение каналов, настройки, сопоставление номеров и тарифов, журнал обновлений</p>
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

<?php if (can('channels.manage')): ?>
<section class="card">
    <h2>Подключить каналы</h2>
    <p class="muted small">Добавляет в список каналы, с которыми работает система бронирования:
        Суточно.ру, Островок, Kurortix / МирТурбаз, Яндекс Путешествия, Bronevik, Ozon Travel.
        Уже добавленные каналы и их настройки не меняются.</p>
    <form method="post" action="/channels/seed" class="inline">
        <?= csrf_field() ?>
        <label>Локация
            <select name="location_id">
                <option value="0">— не указана —</option>
                <?php foreach ($locations as $loc): ?>
                    <option value="<?= (int)$loc['id'] ?>"><?= e((string)$loc['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <button class="btn btn-sm" type="submit">Добавить каналы справочника</button>
    </form>
</section>
<?php endif; ?>

<?php foreach ($channels as $c): ?>
<?php $chId = (int)$c['id']; ?>
<section class="card" id="ch<?= $chId ?>">
    <div class="row-between">
        <div>
            <h2><?= e((string)$c['name']) ?> <span class="muted mono"><?= e((string)$c['code']) ?></span></h2>
            <p class="muted small">
                <?= e((string)($c['location_name'] ?? '—')) ?>
                · <?= e(['OTA' => 'ОТА', 'SITE' => 'Сайт', 'MANUAL' => 'Ручной'][$c['kind']] ?? (string)$c['kind']) ?>
                <?php if ((int)$c['enabled'] === 1): ?><span class="pill st-CONFIRMED">активен</span>
                <?php else: ?><span class="pill st-CANCELLED">выключен</span><?php endif; ?>
                <?php if ((string)$c['api_key_hash'] !== ''): ?><span class="pill st-CHECKIN">ключ задан</span>
                <?php else: ?><span class="pill st-PENDING">ключа нет</span><?php endif; ?>
                <br>Последняя синхронизация:
                <?= e($c['last_sync_at'] ? date('d.m.Y H:i', strtotime((string)$c['last_sync_at'])) : '—') ?>
                · Номера загружены:
                <?= e(!empty($c['rooms_synced_at']) ? date('d.m.Y H:i', strtotime((string)$c['rooms_synced_at'])) : '—') ?>
            </p>
        </div>
        <?php if (can('channels.manage') && $c['kind'] === 'OTA'): ?>
        <div class="inline">
            <?php foreach (['rooms' => 'Обновить номера', 'rates' => 'Обновить тарифы', 'availability' => 'Обновить цены и доступность'] as $act => $label): ?>
                <form method="post" action="/channels/refresh" class="inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= $chId ?>">
                    <input type="hidden" name="action" value="<?= $act ?>">
                    <button class="btn btn-sm btn-ghost" type="submit"><?= e($label) ?></button>
                </form>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <?php if (can('channels.manage')): ?>
    <details>
        <summary class="link">Подключение и настройки</summary>
        <div class="cols">
            <form class="stack box" method="post" action="/channels/save">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= $chId ?>">
                <b>Подключение</b>
                <label>Код<input name="code" value="<?= e((string)$c['code']) ?>" required maxlength="32"></label>
                <label>Название<input name="name" value="<?= e((string)$c['name']) ?>" required maxlength="120"></label>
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
                <label>Адрес выгрузки (https)<input name="push_url" value="<?= e((string)$c['push_url']) ?>" maxlength="255"></label>
                <label>Заметка<input name="notes" value="<?= e((string)$c['notes']) ?>" maxlength="255"></label>
                <button class="btn btn-sm" type="submit">Сохранить подключение</button>
            </form>

            <?php if ($c['kind'] === 'OTA'): ?>
            <form class="stack box" method="post" action="/channels/settings">
                <?= csrf_field() ?>
                <input type="hidden" name="id" value="<?= $chId ?>">
                <b>Обмен с каналом</b>
                <label>ID объекта на канале
                    <input name="external_hotel_id" value="<?= e((string)($c['external_hotel_id'] ?? '')) ?>" maxlength="64" placeholder="например, 123456"></label>
                <label>Статус брони из канала
                    <select name="sync_status">
                        <?php foreach (['CONFIRMED' => 'Подтверждено', 'PENDING' => 'Не подтверждено', 'AWAITING' => 'Ожидает оплаты', 'CHECKIN' => 'Заезд'] as $k => $l): ?>
                            <option value="<?= $k ?>" <?= (string)($c['sync_status'] ?? '') === $k ? 'selected' : '' ?>><?= $l ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Метка источника брони
                    <input name="booking_label" value="<?= e((string)($c['booking_label'] ?? '')) ?>" maxlength="64" placeholder="например, Суточно"></label>
                <label>Тип цены
                    <select name="price_type">
                        <?php foreach (['BASE' => 'Наша базовая цена', 'INCLUDED' => 'Цена как на канале', 'ON_REQUEST' => 'По запросу'] as $k => $l): ?>
                            <option value="<?= $k ?>" <?= (string)($c['price_type'] ?? '') === $k ? 'selected' : '' ?>><?= $l ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Наценка к нашей цене, %
                    <input name="markup_percent" value="<?= e((string)(float)($c['markup_percent'] ?? 0)) ?>" maxlength="8"></label>
                <button class="btn btn-sm" type="submit">Сохранить настройки</button>
            </form>
            <?php else: ?>
            <div class="box">
                <b>Системный канал</b>
                <p class="muted small">«<?= e((string)$c['name']) ?>» — внутренний источник броней.
                    Обмен по API, ID объекта и ключ ему не нужны: брони этого канала создаются
                    в самой системе (сайт или ручной ввод).</p>
            </div>
            <?php endif; ?>
        </div>
    </details>
    <?php endif; ?>

    <?php $rooms = $roomsByChannel[$chId] ?? []; $rates = $ratesByChannel[$chId] ?? []; ?>
    <details>
        <summary class="link">Номера канала (<?= count($rooms) ?>)</summary>
        <?php if ($rooms): ?>
        <table class="tbl tight">
            <thead><tr><th>ID на канале</th><th>Название на канале</th><th>Наша категория</th><th>Наценка, %</th><th>Активен</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rooms as $r): ?>
                <tr>
                    <td class="mono"><?= e((string)$r['external_id']) ?></td>
                    <td><?= e((string)$r['external_name']) ?></td>
                    <td><?= e((string)($r['room_type_name'] ?? '— не сопоставлен —')) ?></td>
                    <td><?= e((string)(float)$r['markup_percent']) ?></td>
                    <td><?= (int)$r['active'] === 1 ? 'да' : 'нет' ?></td>
                    <td>
                        <?php if (can('channels.manage')): ?>
                        <form method="post" action="/channels/room/delete" class="inline" data-confirm="Удалить сопоставление номера?">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <input type="hidden" name="channel_id" value="<?= $chId ?>">
                            <button class="link danger" type="submit">Удалить</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
            <p class="empty">Номера ещё не загружены. Нажмите «Обновить номера» или добавьте сопоставление вручную.</p>
        <?php endif; ?>
        <?php if (can('channels.manage')): ?>
        <form class="stack box" method="post" action="/channels/room">
            <?= csrf_field() ?>
            <input type="hidden" name="channel_id" value="<?= $chId ?>">
            <div class="form-grid">
                <label>ID номера на канале<input name="external_id" required maxlength="64"></label>
                <label>Название на канале<input name="external_name" maxlength="190"></label>
                <label>Наша категория
                    <select name="room_type_id">
                        <option value="0">— не сопоставлен —</option>
                        <?php foreach ($roomTypes as $t): ?>
                            <option value="<?= (int)$t['id'] ?>"><?= e((string)$t['object_name']) ?> · <?= e((string)$t['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Наценка, %<input name="markup_percent" value="0" maxlength="8"></label>
                <label>Активен<select name="active"><option value="1">Да</option><option value="0">Нет</option></select></label>
            </div>
            <button class="btn btn-sm" type="submit">Добавить номер</button>
        </form>
        <?php endif; ?>
    </details>

    <details>
        <summary class="link">Тарифы канала (<?= count($rates) ?>)</summary>
        <?php if ($rates): ?>
        <table class="tbl tight">
            <thead><tr><th>ID тарифа</th><th>Название</th><th>Наша категория</th><th>Тип цены</th><th>Наценка, %</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rates as $r): ?>
                <tr>
                    <td class="mono"><?= e((string)$r['external_id']) ?></td>
                    <td><?= e((string)$r['external_name']) ?></td>
                    <td><?= e((string)($r['room_type_name'] ?? '— не сопоставлен —')) ?></td>
                    <td><?= e(['BASE' => 'Наша цена', 'INCLUDED' => 'Цена канала', 'ON_REQUEST' => 'По запросу'][$r['price_type']] ?? (string)$r['price_type']) ?></td>
                    <td><?= e((string)(float)$r['markup_percent']) ?></td>
                    <td>
                        <?php if (can('channels.manage')): ?>
                        <form method="post" action="/channels/rate/delete" class="inline" data-confirm="Удалить сопоставление тарифа?">
                            <?= csrf_field() ?>
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <input type="hidden" name="channel_id" value="<?= $chId ?>">
                            <button class="link danger" type="submit">Удалить</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
            <p class="empty">Тарифы не сопоставлены.</p>
        <?php endif; ?>
        <?php if (can('channels.manage')): ?>
        <form class="stack box" method="post" action="/channels/rate">
            <?= csrf_field() ?>
            <input type="hidden" name="channel_id" value="<?= $chId ?>">
            <div class="form-grid">
                <label>ID тарифа на канале<input name="external_id" required maxlength="64"></label>
                <label>Название тарифа<input name="external_name" maxlength="190"></label>
                <label>Наша категория
                    <select name="room_type_id">
                        <option value="0">— не сопоставлен —</option>
                        <?php foreach ($roomTypes as $t): ?>
                            <option value="<?= (int)$t['id'] ?>"><?= e((string)$t['object_name']) ?> · <?= e((string)$t['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>Тип цены
                    <select name="price_type">
                        <option value="BASE">Наша базовая цена</option>
                        <option value="INCLUDED">Цена как на канале</option>
                        <option value="ON_REQUEST">По запросу</option>
                    </select>
                </label>
                <label>Наценка, %<input name="markup_percent" value="0" maxlength="8"></label>
                <label>Активен<select name="active"><option value="1">Да</option><option value="0">Нет</option></select></label>
            </div>
            <button class="btn btn-sm" type="submit">Добавить тариф</button>
        </form>
        <?php endif; ?>
    </details>

    <?php if (can('channels.manage')): ?>
    <?php if ($c['kind'] === 'OTA'): ?>
    <form method="post" action="/channels/key" class="inline" style="margin-top:8px"
          data-confirm="Выпустить новый ключ? Старый перестанет работать.">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $chId ?>">
        <button class="link" type="submit">Выпустить новый ключ канала</button>
    </form>
    <form method="post" action="/channels/delete" class="inline" style="margin-top:8px;margin-left:16px"
          data-confirm="Удалить канал? Сопоставления номеров и тарифов тоже удалятся.">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $chId ?>">
        <button class="link danger" type="submit">Удалить канал</button>
    </form>
    <?php endif; ?>
    <?php endif; ?>
</section>
<?php endforeach; ?>

<?php if (!$channels): ?>
<section class="card"><p class="empty">Каналы ещё не подключены — добавьте их из справочника выше.</p></section>
<?php endif; ?>

<section class="card">
    <h2>Справочник каналов</h2>
    <p class="muted small">Готовые подсказки по подключению. ID объекта и ключ выдаёт менеджер канала
        после заключения договора — без них обмен не включается.</p>
    <table class="tbl tight">
        <thead><tr><th>Канал</th><th>Что нужно для подключения</th></tr></thead>
        <tbody>
        <?php foreach ($catalog as $code => $row): ?>
            <tr>
                <td><b><?= e($row['name']) ?></b> <span class="muted mono"><?= e($code) ?></span></td>
                <td class="muted"><?= e($row['notes']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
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
        <?php if ($log): ?>
        <details style="margin-top:10px">
            <summary class="link">Последние события очереди</summary>
            <table class="tbl tight">
                <thead><tr><th>Когда</th><th>Канал</th><th>Событие</th><th>Статус</th></tr></thead>
                <tbody>
                <?php foreach ($log as $row): ?>
                    <tr>
                        <td class="mono"><?= e(date('d.m H:i', strtotime((string)$row['created_at']))) ?></td>
                        <td><?= e((string)$row['channel_name']) ?></td>
                        <td><?= e((string)$row['event']) ?></td>
                        <td><span class="pill st-<?= $row['status'] === 'SENT' ? 'CONFIRMED' : ($row['status'] === 'FAILED' ? 'CANCELLED' : 'PENDING') ?>"><?= e((string)$row['status']) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </details>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Журнал обновлений</h2>
        <?php if (!$syncLog): ?>
            <p class="empty">Событий ещё не было.</p>
        <?php else: ?>
            <table class="tbl tight">
                <thead><tr><th>Когда</th><th>Канал</th><th>Действие</th><th>Итог</th></tr></thead>
                <tbody>
                <?php foreach ($syncLog as $row): ?>
                    <tr>
                        <td class="mono"><?= e(date('d.m H:i', strtotime((string)$row['created_at']))) ?></td>
                        <td><?= e((string)($row['channel_name'] ?? '—')) ?></td>
                        <td><?= e(['rooms' => 'номера', 'rates' => 'тарифы', 'availability' => 'цены и доступность',
                            'settings' => 'настройки', 'room_map' => 'сопоставление номера',
                            'rate_map' => 'сопоставление тарифа'][$row['action']] ?? (string)$row['action']) ?></td>
                        <td><span class="pill st-<?= $row['status'] === 'OK' ? 'CONFIRMED' : ($row['status'] === 'SKIPPED' ? 'PENDING' : 'CANCELLED') ?>"><?= e((string)$row['status']) ?></span>
                            <?php if ((string)$row['message'] !== ''): ?><span class="muted small"><?= e((string)$row['message']) ?></span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
</div>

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
