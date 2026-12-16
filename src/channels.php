<?php
declare(strict_types=1);

/**
 * Channel Manager: справочник каналов продаж, настройки подключения,
 * сопоставление номеров и тарифов, журнал обновлений.
 */

/** Известные каналы: код, название, тип, подсказка по подключению. */
function channel_catalog(): array
{
    return [
        'SUTOCHNO' => [
            'name' => 'Суточно.ру',
            'kind' => 'OTA',
            'notes' => 'ID объекта и ключ синхронизации выдаёт менеджер Суточно.ру. Только RUB.',
        ],
        'OSTROVOK' => [
            'name' => 'Островок',
            'kind' => 'OTA',
            'notes' => 'Номер отеля и токен из личного кабинета Островка.',
        ],
        'KURORTIX' => [
            'name' => 'Kurortix / МирТурбаз',
            'kind' => 'OTA',
            'notes' => 'Ключ доступа из кабинета Kurortix. Число мест на канале — как на нашем объекте.',
        ],
        'YANDEX' => [
            'name' => 'Яндекс Путешествия',
            'kind' => 'OTA',
            'notes' => 'ID отеля и токен партнёра. Ограничение: не более 20+8 мест на объект.',
        ],
        'BRONEVIK' => [
            'name' => 'Bronevik',
            'kind' => 'OTA',
            'notes' => 'Логин, пароль и ID объекта от Bronevik (часть MTS Travel).',
        ],
        'OZON' => [
            'name' => 'Ozon Travel',
            'kind' => 'OTA',
            'notes' => 'Обязателен режим «календарь цен (новый)». Ключ из кабинета Ozon Travel.',
        ],
    ];
}

/**
 * Добавить в список отсутствующие каналы справочника.
 * Уже существующие не трогаем: у них могут быть настройки и сопоставления.
 */
function channel_seed_catalog(?int $locationId = null): int
{
    $pdo = db();
    $existing = [];
    foreach ($pdo->query('SELECT code FROM channels')->fetchAll(PDO::FETCH_COLUMN) as $code) {
        $existing[(string)$code] = true;
    }
    $added = 0;
    $ins = $pdo->prepare('INSERT INTO channels (code, name, kind, enabled, location_id, notes, booking_label)
        VALUES (?,?,?,?,?,?,?)');
    foreach (channel_catalog() as $code => $row) {
        if (isset($existing[$code])) {
            continue;
        }
        $ins->execute([$code, $row['name'], $row['kind'], 0, $locationId, $row['notes'], $row['name']]);
        $added++;
    }
    return $added;
}

/** Настройки канала продаж: подключение, статус брони, метка, тип цены, наценка. */
function channel_settings_save(int $id, array $data): void
{
    $statuses = ['PENDING', 'CONFIRMED', 'CHECKIN', 'AWAITING'];
    $priceTypes = ['BASE', 'INCLUDED', 'ON_REQUEST'];
    $syncStatus = in_array((string)($data['sync_status'] ?? ''), $statuses, true)
        ? (string)$data['sync_status'] : 'CONFIRMED';
    $priceType = in_array((string)($data['price_type'] ?? ''), $priceTypes, true)
        ? (string)$data['price_type'] : 'BASE';
    db()->prepare('UPDATE channels SET external_hotel_id = ?, sync_status = ?, booking_label = ?,
        price_type = ?, markup_percent = ?, notes = ? WHERE id = ?')->execute([
        mb_substr(trim((string)($data['external_hotel_id'] ?? '')), 0, 64),
        $syncStatus,
        mb_substr(trim((string)($data['booking_label'] ?? '')), 0, 64),
        $priceType,
        max(-90, min(1000, (float)($data['markup_percent'] ?? 0))),
        mb_substr(trim((string)($data['notes'] ?? '')), 0, 255),
        $id,
    ]);
}

/** Строки загрузки номеров канала. */
/**
 * Удалить канал продаж.
 * Системные каналы («Собственный сайт», «Ручной ввод») не удаляются, и канал
 * с уже привязанными бронями тоже: иначе в истории пропадёт источник брони.
 */
function channel_delete(int $id): array
{
    $stmt = db()->prepare('SELECT * FROM channels WHERE id = ?');
    $stmt->execute([$id]);
    $channel = $stmt->fetch();
    if (!$channel) {
        return ['ok' => false, 'message' => 'Канал не найден.'];
    }
    if (in_array((string)$channel['kind'], ['SITE', 'MANUAL'], true)) {
        return ['ok' => false, 'message' => 'Системный канал «' . $channel['name'] . '» удалить нельзя — его можно только выключить.'];
    }
    $check = db()->prepare('SELECT COUNT(*) FROM bookings WHERE channel_id = ?');
    $check->execute([$id]);
    $bookings = (int)$check->fetchColumn();
    if ($bookings > 0) {
        return ['ok' => false, 'message' => 'У канала есть брони (' . $bookings . ') — удалить нельзя. Выключите канал.'];
    }
    db()->prepare('DELETE FROM channel_rooms WHERE channel_id = ?')->execute([$id]);
    db()->prepare('DELETE FROM channel_rates WHERE channel_id = ?')->execute([$id]);
    db()->prepare('DELETE FROM sync_outbox WHERE channel_id = ?')->execute([$id]);
    db()->prepare('DELETE FROM channels WHERE id = ?')->execute([$id]);
    channel_log_add(null, 'delete', 'OK', 'Удалён канал ' . $channel['name']);
    return ['ok' => true, 'message' => 'Канал «' . $channel['name'] . '» удалён.'];
}

function channel_rooms_all(int $channelId): array
{
    $stmt = db()->prepare('SELECT cr.*, rt.name AS room_type_name, rt.base_price
        FROM channel_rooms cr
        LEFT JOIN room_types rt ON rt.id = cr.room_type_id
        WHERE cr.channel_id = ? ORDER BY cr.external_name, cr.id');
    $stmt->execute([$channelId]);
    return $stmt->fetchAll();
}

function channel_room_save(int $id, int $channelId, array $data): int
{
    $externalId = mb_substr(trim((string)($data['external_id'] ?? '')), 0, 64);
    if ($externalId === '') {
        throw new InvalidArgumentException('Укажите ID номера на канале.');
    }
    $roomTypeId = (int)($data['room_type_id'] ?? 0);
    $params = [
        mb_substr(trim((string)($data['external_name'] ?? '')), 0, 190),
        $roomTypeId > 0 ? $roomTypeId : null,
        max(-90, min(1000, (float)($data['markup_percent'] ?? 0))),
        !empty($data['active']) ? 1 : 0,
        date('Y-m-d H:i:s'),
    ];
    if ($id > 0) {
        $params[] = $id;
        db()->prepare('UPDATE channel_rooms SET external_name = ?, room_type_id = ?, markup_percent = ?,
            active = ?, updated_at = ? WHERE id = ?')->execute($params);
        return $id;
    }
    $params = array_merge([$channelId, $externalId], $params);
    db()->prepare('INSERT INTO channel_rooms (channel_id, external_id, external_name, room_type_id,
        markup_percent, active, updated_at) VALUES (?,?,?,?,?,?,?)')->execute($params);
    return (int)db()->lastInsertId();
}

function channel_room_delete(int $id): void
{
    db()->prepare('DELETE FROM channel_rooms WHERE id = ?')->execute([$id]);
}

/** Тарифы канала. */
function channel_rates_all(int $channelId): array
{
    $stmt = db()->prepare('SELECT cr.*, rt.name AS room_type_name
        FROM channel_rates cr
        LEFT JOIN room_types rt ON rt.id = cr.room_type_id
        WHERE cr.channel_id = ? ORDER BY cr.external_name, cr.id');
    $stmt->execute([$channelId]);
    return $stmt->fetchAll();
}

function channel_rate_save(int $id, int $channelId, array $data): int
{
    $externalId = mb_substr(trim((string)($data['external_id'] ?? '')), 0, 64);
    if ($externalId === '') {
        throw new InvalidArgumentException('Укажите ID тарифа на канале.');
    }
    $roomTypeId = (int)($data['room_type_id'] ?? 0);
    $params = [
        mb_substr(trim((string)($data['external_name'] ?? '')), 0, 190),
        $roomTypeId > 0 ? $roomTypeId : null,
        in_array((string)($data['price_type'] ?? ''), ['BASE', 'INCLUDED', 'ON_REQUEST'], true)
            ? (string)$data['price_type'] : 'BASE',
        max(-90, min(1000, (float)($data['markup_percent'] ?? 0))),
        !empty($data['active']) ? 1 : 0,
        date('Y-m-d H:i:s'),
    ];
    if ($id > 0) {
        $params[] = $id;
        db()->prepare('UPDATE channel_rates SET external_name = ?, room_type_id = ?, price_type = ?,
            markup_percent = ?, active = ?, updated_at = ? WHERE id = ?')->execute($params);
        return $id;
    }
    $params = array_merge([$channelId, $externalId], $params);
    db()->prepare('INSERT INTO channel_rates (channel_id, external_id, external_name, room_type_id,
        price_type, markup_percent, active, updated_at) VALUES (?,?,?,?,?,?,?,?)')->execute($params);
    return (int)db()->lastInsertId();
}

function channel_rate_delete(int $id): void
{
    db()->prepare('DELETE FROM channel_rates WHERE id = ?')->execute([$id]);
}

/** Запись в журнал обновлений канала. */
function channel_log_add(?int $channelId, string $action, string $status, string $message): void
{
    db()->prepare('INSERT INTO channel_sync_log (channel_id, action, status, message) VALUES (?,?,?,?)')
        ->execute([$channelId, mb_substr($action, 0, 32), mb_substr($status, 0, 16), mb_substr($message, 0, 500)]);
}

function channel_log_recent(?int $channelId, int $limit = 40): array
{
    $limit = max(1, min(200, $limit));
    if ($channelId !== null) {
        $stmt = db()->prepare('SELECT cl.*, c.name AS channel_name FROM channel_sync_log cl
            LEFT JOIN channels c ON c.id = cl.channel_id WHERE cl.channel_id = ?
            ORDER BY cl.id DESC LIMIT ' . $limit);
        $stmt->execute([$channelId]);
        return $stmt->fetchAll();
    }
    return db()->query('SELECT cl.*, c.name AS channel_name FROM channel_sync_log cl
        LEFT JOIN channels c ON c.id = cl.channel_id ORDER BY cl.id DESC LIMIT ' . $limit)->fetchAll();
}

/** Цена канала: базовая цена с наценкой канала, округлённая до рубля. */
function channel_markup_price(float $basePrice, float $markupPercent): float
{
    $price = $basePrice * (1 + $markupPercent / 100);
    return round($price, 2);
}

/**
 * Запросить обновление данных канала. Реальный обмен включается, когда у канала
 * задан ID объекта и ключ: до этого операция только фиксируется в журнале,
 * чтобы менеджер видел, что подключение ещё не завершено.
 */
function channel_refresh(int $channelId, string $action): array
{
    $stmt = db()->prepare('SELECT * FROM channels WHERE id = ?');
    $stmt->execute([$channelId]);
    $channel = $stmt->fetch();
    if (!$channel) {
        return ['ok' => false, 'message' => 'Канал не найден.'];
    }
    $title = (string)$channel['name'];
    if ((string)$channel['external_hotel_id'] === '') {
        channel_log_add($channelId, $action, 'SKIPPED', 'Не указан ID объекта на канале');
        return ['ok' => false, 'message' => $title . ': сначала укажите ID объекта на канале.'];
    }
    if ((string)$channel['api_key_hash'] === '') {
        channel_log_add($channelId, $action, 'SKIPPED', 'Не задан ключ канала');
        return ['ok' => false, 'message' => $title . ': не задан ключ канала — обмен недоступен.'];
    }
    channel_log_add($channelId, $action, 'OK', 'Запрос обновления поставлен в очередь');
    db()->prepare('INSERT INTO sync_outbox (channel_id, event, payload, status) VALUES (?,?,?,?)')
        ->execute([$channelId, 'channel.' . $action, json_encode([
            'channel' => (string)$channel['code'],
            'hotel_id' => (string)$channel['external_hotel_id'],
            'requested_at' => date('c'),
        ], JSON_UNESCAPED_UNICODE), 'NEW']);
    return ['ok' => true, 'message' => $title . ': запрос обновления в очереди.'];
}
