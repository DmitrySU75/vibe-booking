<?php
declare(strict_types=1);

/**
 * Групповое бронирование: одна заявка на несколько активов.
 *
 * Три части:
 *  1. удержания (hold) — короткая блокировка активов, пока гость платит;
 *  2. проверка пачки активов одной операцией;
 *  3. группа: заявка, позиции, агрегация статусов, отмена части.
 *
 * Инварианты: частичного захвата не бывает; повтор события не создаёт вторую
 * группу (номер группы — идемпотентный ключ); статус группы — производное
 * от статусов позиций.
 */

final class GroupError extends RuntimeException
{
}

function group_code(): string
{
    return 'G' . strtoupper(bin2hex(random_bytes(3)));
}

function hold_ttl_minutes(): int
{
    return max(5, min(240, (int)setting_get('hold_ttl_minutes', '20')));
}

function holds_purge(): void
{
    try {
        $stmt = db()->prepare('DELETE FROM holds WHERE expires_at <= ?');
        $stmt->execute([now()]);
    } catch (Throwable $e) {
        app_log('holds purge failed', ['error' => $e->getMessage()]);
    }
}

/**
 * Занят ли актив чужим удержанием. Удержание группы-владельца можно исключить.
 */
function holds_conflict_room(
    int $roomId,
    string $dateIn,
    string $dateOut,
    string $kind = 'NIGHT',
    string $timeFrom = '',
    string $timeTo = '',
    ?string $ignoreHoldCode = null
): bool {
    holds_purge();
    $sql = 'SELECT kind, time_from, time_to FROM holds
        WHERE room_id = ? AND expires_at > ? AND date_from < ? AND date_to > ?';
    $params = [$roomId, now(), $dateOut, $dateIn];
    if ($ignoreHoldCode !== null && $ignoreHoldCode !== '') {
        $sql .= ' AND hold_code <> ?';
        $params[] = $ignoreHoldCode;
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    if (!$rows) {
        return false;
    }
    if ($kind !== 'HOUR') {
        return true;
    }
    $from = time_to_min($timeFrom);
    $to = time_to_min($timeTo);
    foreach ($rows as $row) {
        if (($row['kind'] ?? 'NIGHT') !== 'HOUR') {
            return true;
        }
        if ($from < time_to_min((string)$row['time_to']) && $to > time_to_min((string)$row['time_from'])) {
            return true;
        }
    }
    return false;
}

/**
 * Нормализация позиции заявки: приводит типы и даты к одному виду.
 * Возвращает null, если позиция некорректна.
 */
function group_item_normalize(array $item): ?array
{
    $roomId = (int)($item['room_id'] ?? 0);
    if ($roomId <= 0) {
        return null;
    }
    $kind = ($item['kind'] ?? 'NIGHT') === 'HOUR' ? 'HOUR' : 'NIGHT';
    $dateIn = valid_date($item['date_in'] ?? null);
    if (!$dateIn) {
        return null;
    }
    $timeFrom = valid_time($item['time_from'] ?? null) ?? '';
    $timeTo = valid_time($item['time_to'] ?? null) ?? '';

    if ($kind === 'HOUR') {
        if ($timeFrom === '' || $timeTo === '' || time_to_min($timeTo) <= time_to_min($timeFrom)) {
            return null;
        }
        $dateOut = date('Y-m-d', strtotime($dateIn . ' +1 day'));
    } else {
        $dateOut = valid_date($item['date_out'] ?? null);
        if (!$dateOut || $dateOut <= $dateIn) {
            return null;
        }
        $timeFrom = '';
        $timeTo = '';
    }

    return [
        'room_id'   => $roomId,
        'kind'      => $kind,
        'date_in'   => $dateIn,
        'date_out'  => $dateOut,
        'time_from' => $timeFrom,
        'time_to'   => $timeTo,
        'total'     => isset($item['total']) && (float)$item['total'] > 0 ? (float)$item['total'] : null,
    ];
}

/**
 * Проверка одной позиции: свободна ли, попадает ли в правила, сколько стоит.
 */
function group_item_check(array $item, ?string $ignoreHoldCode = null): array
{
    $room = room_get((int)$item['room_id']);
    if (!$room || ($room['status'] ?? 'ACTIVE') !== 'ACTIVE') {
        return ['ok' => false, 'reason' => 'Актив не найден или выведен из эксплуатации.'];
    }

    if ($item['kind'] === 'HOUR') {
        if ((int)($room['hourly_enabled'] ?? 0) !== 1) {
            return ['ok' => false, 'reason' => 'Актив не сдаётся почасово.'];
        }
        if (!hourly_allowed_on($room, (string)$item['date_in'])) {
            return ['ok' => false, 'reason' => 'На эту дату почасовая аренда не разрешена.'];
        }
        $openFrom = time_to_min((string)$room['hourly_from']);
        $openTo = time_to_min((string)$room['hourly_to']);
        $need = max(30, ((int)$room['hourly_block_hours']) * 60);
        if (time_to_min((string)$item['time_from']) < $openFrom
            || time_to_min((string)$item['time_to']) > $openTo
            || (time_to_min((string)$item['time_to']) - time_to_min((string)$item['time_from'])) < $need) {
            return ['ok' => false, 'reason' => 'Время вне окна работы или короче минимального блока.'];
        }
        if (hourly_conflicts((int)$item['room_id'], (string)$item['date_in'], (string)$item['time_from'], (string)$item['time_to'], null, $ignoreHoldCode)) {
            return ['ok' => false, 'reason' => 'Это время уже занято.'];
        }
        $price = $item['total'] ?? hourly_price($room, (string)$item['time_from'], (string)$item['time_to']);
    } else {
        if ((int)($room['full_day_only'] ?? 0) === 1 && nights_between((string)$item['date_in'], (string)$item['date_out']) < 1) {
            return ['ok' => false, 'reason' => 'Актив сдаётся только на полный день.'];
        }
        if (!room_is_free((int)$item['room_id'], (string)$item['date_in'], (string)$item['date_out'], null, $ignoreHoldCode)) {
            return ['ok' => false, 'reason' => 'Актив занят на выбранные даты.'];
        }
        $price = $item['total'] ?? stay_total((int)$room['room_type_id'], (string)$item['date_in'], (string)$item['date_out']);
    }

    return ['ok' => true, 'price' => round((float)$price, 2), 'room' => $room];
}

/**
 * Проверка всей пачки. Ничего не пишет в базу.
 */
function group_check_items(array $items, ?string $ignoreHoldCode = null): array
{
    $result = ['ok' => true, 'items' => [], 'total' => 0.0, 'errors' => []];
    $seen = [];
    foreach ($items as $raw) {
        $item = group_item_normalize((array)$raw);
        if ($item === null) {
            $result['ok'] = false;
            $result['errors'][] = 'Некорректная позиция заявки.';
            continue;
        }
        $key = $item['room_id'] . '|' . $item['date_in'] . '|' . $item['time_from'] . '|' . $item['time_to'];
        if (isset($seen[$key])) {
            $result['ok'] = false;
            $result['errors'][] = 'Актив выбран дважды.';
            continue;
        }
        $seen[$key] = true;

        $check = group_item_check($item, $ignoreHoldCode);
        $item['price'] = $check['ok'] ? (float)$check['price'] : 0.0;
        $item['available'] = (bool)$check['ok'];
        $item['reason'] = (string)($check['reason'] ?? '');
        if (!$check['ok']) {
            $result['ok'] = false;
            $result['errors'][] = $check['reason'];
        }
        $result['total'] += $item['price'];
        unset($item['room']);
        $result['items'][] = $item;
    }
    $result['total'] = round($result['total'], 2);
    return $result;
}

/**
 * Удержание пачки на короткое время. Занятые позиции не захватываются.
 */
function hold_create(array $items, string $groupCode, string $user = ''): array
{
    $check = group_check_items($items);
    if (!$check['ok']) {
        return ['ok' => false, 'error' => implode(' ', array_unique($check['errors'])), 'items' => $check['items']];
    }

    $holdCode = 'H' . strtoupper(bin2hex(random_bytes(5)));
    $expires = date('Y-m-d H:i:s', time() + hold_ttl_minutes() * 60);
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('INSERT INTO holds (hold_code, group_code, room_id, date_from, date_to, kind, time_from, time_to, expires_at, created_by)
            VALUES (?,?,?,?,?,?,?,?,?,?)');
        foreach ($check['items'] as $item) {
            $stmt->execute([
                $holdCode, $groupCode, (int)$item['room_id'], $item['date_in'], $item['date_out'],
                $item['kind'], $item['time_from'], $item['time_to'], $expires, mb_substr($user, 0, 120),
            ]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log('hold_create failed', ['error' => $e->getMessage()]);
        return ['ok' => false, 'error' => 'Не удалось закрепить активы. Повторите попытку.'];
    }
    return ['ok' => true, 'hold_code' => $holdCode, 'expires_at' => $expires, 'total' => $check['total']];
}

function hold_release(string $holdCode): void
{
    $stmt = db()->prepare('DELETE FROM holds WHERE hold_code = ?');
    $stmt->execute([$holdCode]);
}

function holds_for_group(string $groupCode): array
{
    $stmt = db()->prepare('SELECT * FROM holds WHERE group_code = ? AND expires_at > ? ORDER BY id');
    $stmt->execute([$groupCode, now()]);
    return $stmt->fetchAll();
}

/**
 * Статус группы — производное от статусов позиций.
 */
function group_status_aggregate(array $statuses): string
{
    if (!$statuses) {
        return 'DRAFT';
    }
    $statuses = array_values(array_map('strval', $statuses));
    $active = array_values(array_filter($statuses, static fn(string $s): bool => $s !== 'CANCELLED'));
    if (!$active) {
        return 'CANCELLED';
    }
    // Все живые позиции выехали — заявка закрыта, даже если часть позиций отменялась.
    if (array_values(array_unique($active)) === ['CHECKOUT']) {
        return 'CLOSED';
    }
    if (count($active) !== count($statuses)) {
        return 'PARTIAL';
    }
    if (in_array('CHECKIN', $active, true)) {
        return 'CHECKIN';
    }
    if (in_array('AWAITING', $active, true)) {
        return 'AWAITING';
    }
    if (in_array('PENDING', $active, true)) {
        return 'PENDING';
    }
    return 'CONFIRMED';
}

/* ---------- Группы ---------- */

function group_get(int $groupId): ?array
{
    $stmt = db()->prepare('SELECT * FROM booking_groups WHERE id = ?');
    $stmt->execute([$groupId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function group_by_code(string $code): ?array
{
    $stmt = db()->prepare('SELECT * FROM booking_groups WHERE code = ?');
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function group_items(int $groupId): array
{
    $stmt = db()->prepare("SELECT b.*, r.name AS room_name, t.name AS type_name, r.direction_id
        FROM bookings b
        JOIN rooms r ON r.id = b.room_id
        JOIN room_types t ON t.id = b.room_type_id
        WHERE b.group_id = ?
        ORDER BY b.id");
    $stmt->execute([$groupId]);
    return $stmt->fetchAll();
}

/** Подписи статусов группы для интерфейса. */
function group_statuses(): array
{
    return array_merge($GLOBALS['APP_CONFIG']['booking_statuses'] ?? [], [
        'DRAFT'   => 'Черновик',
        'PARTIAL' => 'Часть снята',
        'CLOSED'  => 'Закрыта',
    ]);
}

/** Сумма оплат по живым позициям группы. */
function group_paid(int $groupId): float
{
    $stmt = db()->prepare("SELECT COALESCE(SUM(p.amount), 0) FROM payments p
        JOIN bookings b ON b.id = p.booking_id
        WHERE b.group_id = ? AND b.status <> 'CANCELLED' AND p.status = 'PAID'");
    $stmt->execute([$groupId]);
    return (float)$stmt->fetchColumn();
}

/** Приостановка промежуточных пересчётов (пакетная оплата группы). */
function group_recalc_suspend(bool $on): void
{
    $GLOBALS['GROUP_RECALC_SUSPEND'] = $on;
}

/**
 * Пересчёт группы по позиции: вызывается из доменных операций брони,
 * чтобы шапка группы не устаревала при правках из шахматки или карточки брони.
 */
function group_recalc_for_booking(int $bookingId): void
{
    if (!empty($GLOBALS['GROUP_RECALC_SUSPEND'])) {
        return;
    }
    $stmt = db()->prepare('SELECT group_id FROM bookings WHERE id = ?');
    $stmt->execute([$bookingId]);
    $groupId = (int)($stmt->fetchColumn() ?: 0);
    if ($groupId > 0) {
        group_recalc($groupId);
    }
}

/** Доля позиции в итоге группы с учётом скидки. */
function group_position_share(array $item, float $discountPct): float
{
    return round((float)$item['total'] * (1 - max(0.0, $discountPct) / 100), 2);
}

/**
 * Пересчёт группы: суммы, требуемая предоплата и статус-агрегат.
 * Всегда вызывается после изменения состава или статуса позиции.
 */
function group_recalc(int $groupId): void
{
    $group = group_get($groupId);
    if (!$group) {
        return;
    }
    $items = group_items($groupId);
    $total = 0.0;
    $prepay = 0.0;
    $statuses = [];
    foreach ($items as $item) {
        if ((string)$item['status'] === 'CANCELLED') {
            $statuses[] = 'CANCELLED';
            continue;
        }
        $total += (float)$item['total'];
        $prepay += (float)$item['prepay_required'];
        $statuses[] = (string)$item['status'];
    }
    $discount = (float)($group['discount_pct'] ?? 0);
    if ($discount > 0) {
        $total = round($total * (1 - $discount / 100), 2);
    }

    $status = group_status_aggregate($statuses);
    $stmt = db()->prepare('UPDATE booking_groups SET total = ?, prepay_required = ?, status = ?, updated_at = NOW() WHERE id = ?');
    $stmt->execute([$total, min($prepay, $total), $status, $groupId]);

    // Название группы берём по клиенту: код G… остаётся техническим идентификатором.
    group_apply_name($groupId);

    // В CRM уходит одна сделка на всю группу — обновляем её любым событием.
    if (function_exists('b24_crm_ready') && b24_crm_ready()) {
        b24_push_group('group_updated', $groupId);
    }
}

/**
 * Редактирование шапки группы: скидка, комментарий, гость.
 * Смена гостя переносится и на живые позиции.
 */
function group_update(int $groupId, array $data, string $user): array
{
    $group = group_get($groupId);
    if (!$group) {
        return ['ok' => false, 'error' => 'Заявка не найдена.'];
    }
    if (in_array((string)$group['status'], ['CANCELLED', 'CLOSED'], true)) {
        return ['ok' => false, 'error' => 'Отменённую или закрытую заявку нельзя редактировать.'];
    }
    $discount = max(0.0, min(90.0, (float)($data['discount_pct'] ?? $group['discount_pct'])));
    $comment = mb_substr((string)($data['comment'] ?? ''), 0, 300);
    $guestId = !empty($data['guest_id']) ? (int)$data['guest_id'] : null;

    db()->prepare('UPDATE booking_groups SET guest_id = ?, discount_pct = ?, comment = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$guestId, $discount, $comment, $groupId]);
    if ((int)($group['guest_id'] ?? 0) !== (int)$guestId) {
        db()->prepare("UPDATE bookings SET guest_id = ?, updated_at = NOW()
            WHERE group_id = ? AND status <> 'CANCELLED'")->execute([$guestId, $groupId]);
    }
    audit_write([
        'scope'     => 'booking_group',
        'action'    => 'update',
        'entity_id' => $groupId,
        'new_value' => (string)json_encode(['discount_pct' => $discount, 'guest_id' => $guestId, 'comment' => $comment], JSON_UNESCAPED_UNICODE),
    ]);
    group_recalc($groupId);
    return ['ok' => true];
}

/**
 * Массовая смена статуса живых позиций группы.
 */
function group_set_status(int $groupId, string $status, string $user): array
{
    $group = group_get($groupId);
    if (!$group) {
        return ['ok' => false, 'error' => 'Заявка не найдена.'];
    }
    if (!isset($GLOBALS['APP_CONFIG']['booking_statuses'][$status])) {
        return ['ok' => false, 'error' => 'Неизвестный статус.'];
    }
    if ($status === 'CANCELLED') {
        return group_cancel($groupId, 'Массовая смена статуса', $user);
    }
    if (in_array((string)$group['status'], ['CANCELLED', 'CLOSED'], true)) {
        return ['ok' => false, 'error' => 'Заявка отменена или закрыта.'];
    }
    $items = group_items($groupId);
    foreach ($items as $item) {
        $old = (string)$item['status'];
        if ($old === 'CANCELLED' || $old === $status) {
            continue;
        }
        db()->prepare('UPDATE bookings SET status = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$status, (int)$item['id']]);
        booking_log((int)$item['id'], $user, 'status', ['status' => $status, 'via' => 'group']);
        audit_write([
            'scope'     => 'booking',
            'action'    => 'status',
            'entity_id' => (int)$item['id'],
            'field'     => 'status',
            'old_value' => $old,
            'new_value' => $status,
        ]);
        one_c_push('booking_updated', booking_get((int)$item['id']));
    }
    group_recalc($groupId);
    return ['ok' => true];
}

/**
 * Общая оплата группы: распределяется по живым позициям пропорционально
 * остатку каждой позиции (с учётом скидки группы), копейки округления —
 * на последнюю позицию. Ни одна позиция не получает больше её доли.
 */
function group_pay(int $groupId, float $amount, string $method, string $comment, string $user): array
{
    $group = group_get($groupId);
    if (!$group) {
        return ['ok' => false, 'error' => 'Заявка не найдена.'];
    }
    if ((string)$group['status'] === 'CANCELLED') {
        return ['ok' => false, 'error' => 'Отменённая заявка не принимает оплату.'];
    }
    if (!isset($GLOBALS['APP_CONFIG']['payment_methods'][$method])) {
        $method = 'CASH';
    }
    if ($amount <= 0) {
        return ['ok' => false, 'error' => 'Сумма должна быть больше нуля.'];
    }

    $discount = (float)($group['discount_pct'] ?? 0);
    $items = array_values(array_filter(group_items($groupId), static fn(array $i): bool => $i['status'] !== 'CANCELLED'));
    $remainingById = [];
    $remainingTotal = 0.0;
    foreach ($items as $item) {
        $due = group_position_share($item, $discount);
        $rem = max(0.0, round($due - booking_paid((int)$item['id']), 2));
        $remainingById[(int)$item['id']] = $rem;
        $remainingTotal = round($remainingTotal + $rem, 2);
    }
    if ($remainingTotal <= 0) {
        return ['ok' => false, 'error' => 'Заявка уже оплачена полностью.'];
    }
    if ($amount > $remainingTotal + 0.01) {
        return ['ok' => false, 'error' => 'Сумма больше остатка по группе (' . money($remainingTotal) . ').'];
    }
    $amount = min($amount, $remainingTotal);

    $pdo = db();
    $pdo->beginTransaction();
    group_recalc_suspend(true);
    try {
        $left = $amount;
        $lastId = 0;
        foreach ($items as $item) {
            if ($remainingById[(int)$item['id']] > 0) {
                $lastId = (int)$item['id'];
            }
        }
        foreach ($items as $item) {
            $id = (int)$item['id'];
            $rem = $remainingById[$id];
            if ($rem <= 0) {
                continue;
            }
            if ($id === $lastId) {
                $pay = min($rem, $left);
            } else {
                $pay = min($rem, round($amount * $rem / $remainingTotal, 2));
            }
            if ($pay <= 0) {
                continue;
            }
            $left = round($left - $pay, 2);
            payment_add($id, $pay, $method, 'Группа ' . $group['code'] . ($comment !== '' ? ': ' . $comment : ''), $user);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        group_recalc_suspend(false);
        app_log('group_pay failed', ['group_id' => $groupId, 'error' => $e->getMessage()]);
        return ['ok' => false, 'error' => 'Не удалось провести оплату. Повторите попытку.'];
    }
    group_recalc_suspend(false);
    group_recalc($groupId);
    if (function_exists('b24_crm_ready') && b24_crm_ready()) {
        b24_push_group('group_payment', $groupId, [
            'amount'          => $amount,
            'method'          => $method,
            'payment_comment' => $comment,
            'paid'            => group_paid($groupId),
        ]);
    }
    return ['ok' => true];
}

/**
 * Создание группы. Одна транзакция на всю заявку: частичного захвата нет.
 *
 * $data: guest_id, date_in, date_out, kind, time_from, time_to, adults, children,
 *        items[], discount_pct, source, comment, created_by, hold_code
 */
function group_create(array $data): array
{
    $items = [];
    foreach ((array)($data['items'] ?? []) as $raw) {
        $item = group_item_normalize((array)$raw);
        if ($item === null) {
            return ['ok' => false, 'error' => 'Проверьте даты и время позиций заявки.'];
        }
        $items[] = $item;
    }
    if (!$items) {
        return ['ok' => false, 'error' => 'Выберите хотя бы один актив.'];
    }

    $check = group_check_items($items, (string)($data['hold_code'] ?? '') ?: null);
    if (!$check['ok']) {
        return ['ok' => false, 'error' => implode(' ', array_unique($check['errors'])), 'items' => $check['items']];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        // Блокируем активы в одном порядке — так параллельные заявки не встают в дедлок.
        $roomIds = array_values(array_unique(array_map(static fn(array $i): int => (int)$i['room_id'], $items)));
        sort($roomIds);
        $lock = db_is_mysql() ? ' FOR UPDATE' : '';
        $in = implode(',', array_fill(0, count($roomIds), '?'));
        $pdo->prepare('SELECT id FROM rooms WHERE id IN (' . $in . ') ORDER BY id' . $lock)->execute($roomIds);

        $code = group_code();
        $first = $items[0];
        $status = (string)($data['status'] ?? 'CONFIRMED');
        $stmt = $pdo->prepare('INSERT INTO booking_groups
            (code, guest_id, date_in, date_out, kind, time_from, time_to, adults, children, status, total,
             discount_pct, source, comment, created_by, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,0,?,?,?,?,NOW())');
        $stmt->execute([
            $code,
            !empty($data['guest_id']) ? (int)$data['guest_id'] : null,
            (string)$first['date_in'],
            (string)($first['kind'] === 'HOUR' ? $first['date_in'] : $first['date_out']),
            (string)$first['kind'],
            (string)$first['time_from'],
            (string)$first['time_to'],
            max(1, (int)($data['adults'] ?? 1)),
            max(0, (int)($data['children'] ?? 0)),
            'DRAFT',
            max(0, min(90, (float)($data['discount_pct'] ?? 0))),
            (string)($data['source'] ?? 'MANUAL'),
            $data['comment'] ?? null,
            mb_substr((string)($data['created_by'] ?? 'Система'), 0, 120),
        ]);
        $groupId = (int)$pdo->lastInsertId();

        foreach ($items as $item) {
            $res = booking_create([
                'room_id'     => $item['room_id'],
                'date_in'     => $item['date_in'],
                'date_out'    => $item['date_out'],
                'kind'        => $item['kind'],
                'time_from'   => $item['time_from'],
                'time_to'     => $item['time_to'],
                'guest_id'    => $data['guest_id'] ?? null,
                'adults'      => $data['adults'] ?? 1,
                'children'    => $data['children'] ?? 0,
                'status'      => $status,
                'total'       => $item['total'],
                'source'      => $data['source'] ?? 'MANUAL',
                'comment'     => $data['comment'] ?? null,
                'created_by'  => $data['created_by'] ?? 'Система',
                'group_code'  => $code,
                'group_id'    => $groupId,
            ], true);
            if (!$res['ok']) {
                throw new GroupError((string)($res['error'] ?? 'Не удалось занять актив.'));
            }
        }

        group_recalc($groupId);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log('group_create failed', ['error' => $e->getMessage()]);
        return ['ok' => false, 'error' => $e instanceof GroupError
            ? $e->getMessage()
            : 'Не удалось создать заявку. Повторите попытку.'];
    }

    if (!empty($data['hold_code'])) {
        hold_release((string)$data['hold_code']);
    }
    $group = group_by_code($code);
    if ($group) {
        foreach (group_items((int)$group['id']) as $item) {
            outbox_push('booking.created', $item);
        }
    }
    return ['ok' => true, 'id' => $groupId, 'code' => $code, 'total' => (float)($group['total'] ?? 0)];
}

/**
 * Отмена всей группы — отменяются все живые позиции.
 */
function group_cancel(int $groupId, string $reason, string $user): array
{
    $group = group_get($groupId);
    if (!$group) {
        return ['ok' => false, 'error' => 'Заявка не найдена.'];
    }
    foreach (group_items($groupId) as $item) {
        if ((string)$item['status'] === 'CANCELLED') {
            continue;
        }
        $res = booking_cancel((int)$item['id'], $reason, $user);
        if (!$res['ok']) {
            return $res;
        }
    }
    $stmt = db()->prepare("UPDATE booking_groups
        SET status = 'CANCELLED', cancelled_at = NOW(), cancel_reason = ?, updated_at = NOW()
        WHERE id = ?");
    $stmt->execute([mb_substr($reason, 0, 255), $groupId]);
    group_recalc($groupId);
    return ['ok' => true];
}

/**
 * Главный контакт группы — самый частый непустой гость среди позиций.
 * При равенстве побеждает тот, кто встретился раньше.
 */
function group_guest_candidate(array $rows): ?int
{
    $counts = [];
    $order = [];
    foreach ($rows as $row) {
        $guestId = (int)($row['guest_id'] ?? 0);
        if ($guestId <= 0) {
            continue;
        }
        if (!isset($counts[$guestId])) {
            $counts[$guestId] = 0;
            $order[] = $guestId;
        }
        $counts[$guestId]++;
    }
    if (!$counts) {
        return null;
    }
    $best = null;
    $bestCount = 0;
    foreach ($order as $guestId) {
        if ($counts[$guestId] > $bestCount) {
            $best = $guestId;
            $bestCount = $counts[$guestId];
        }
    }
    return $best;
}

/**
 * Проставляет группе главного гостя и наследует его позициям без гостя.
 * $apply = false — только посчитать изменения.
 */
function group_fill_guest(int $groupId, bool $apply = true): array
{
    $group = group_get($groupId);
    if (!$group) {
        return ['guest_id' => null, 'changed' => 0, 'error' => 'Заявка не найдена.'];
    }
    $stmt = db()->prepare("SELECT id, guest_id FROM bookings WHERE group_id = ? AND status <> 'CANCELLED'");
    $stmt->execute([$groupId]);
    $rows = $stmt->fetchAll();

    $guestId = (int)($group['guest_id'] ?? 0);
    if ($guestId <= 0) {
        $guestId = (int)(group_guest_candidate($rows) ?? 0);
    }
    $changed = 0;
    if ($guestId > 0) {
        if ((int)($group['guest_id'] ?? 0) !== $guestId) {
            if ($apply) {
                db()->prepare('UPDATE booking_groups SET guest_id = ?, updated_at = NOW() WHERE id = ?')
                    ->execute([$guestId, $groupId]);
            }
            $changed++;
        }
        foreach ($rows as $row) {
            if ((int)$row['guest_id'] <= 0) {
                if ($apply) {
                    db()->prepare('UPDATE bookings SET guest_id = ?, updated_at = NOW() WHERE id = ?')
                        ->execute([$guestId, (int)$row['id']]);
                }
                $changed++;
            }
        }
    }
    return [
        'guest_id' => $guestId > 0 ? $guestId : null,
        'changed'  => $changed,
    ];
}

/**
 * Добавление позиции в существующую группу: проверка + создание одной брони.
 */
function group_add_item(int $groupId, array $rawItem, string $user): array
{
    $group = group_get($groupId);
    if (!$group) {
        return ['ok' => false, 'error' => 'Заявка не найдена.'];
    }
    if (in_array((string)$group['status'], ['CANCELLED', 'CLOSED'], true)) {
        return ['ok' => false, 'error' => 'Заявка закрыта — позиции не добавляются.'];
    }
    // Позиция наследует главного гостя группы; если у группы его нет —
    // берём контакт, с которым бронируют, и записываем его главным.
    $itemGuestId = !empty($rawItem['guest_id'])
        ? (int)$rawItem['guest_id']
        : (int)($group['guest_id'] ?? 0);
    if ($itemGuestId > 0 && (int)($group['guest_id'] ?? 0) <= 0) {
        db()->prepare('UPDATE booking_groups SET guest_id = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$itemGuestId, $groupId]);
        $group['guest_id'] = $itemGuestId;
    }
    $rawItem['guest_id'] = $itemGuestId > 0 ? $itemGuestId : null;
    $item = group_item_normalize($rawItem);
    if ($item === null) {
        return ['ok' => false, 'error' => 'Проверьте даты и время позиции.'];
    }
    $check = group_item_check($item);
    if (!$check['ok']) {
        return ['ok' => false, 'error' => (string)$check['reason']];
    }

    $res = booking_create([
        'room_id'    => $item['room_id'],
        'date_in'    => $item['date_in'],
        'date_out'   => $item['date_out'],
        'kind'       => $item['kind'],
        'time_from'  => $item['time_from'],
        'time_to'    => $item['time_to'],
        'guest_id'   => $itemGuestId > 0 ? $itemGuestId : null,
        'adults'     => $group['adults'],
        'children'   => $group['children'],
        'status'     => 'CONFIRMED',
        'total'      => $item['total'],
        'source'     => $group['source'],
        'created_by' => $user,
        'group_code' => (string)$group['code'],
        'group_id'   => $groupId,
    ]);
    if (!$res['ok']) {
        return $res;
    }
    group_recalc($groupId);
    return $res;
}

/**
 * Снятие позиции из группы: бронь отменяется, группа пересчитывается.
 */
function group_remove_item(int $groupId, int $bookingId, string $user): array
{
    $items = group_items($groupId);
    $found = null;
    foreach ($items as $item) {
        if ((int)$item['id'] === $bookingId) {
            $found = $item;
            break;
        }
    }
    if (!$found) {
        return ['ok' => false, 'error' => 'Позиция не найдена в этой заявке.'];
    }
    $aliveCount = count(array_filter($items, static fn(array $i): bool => $i['status'] !== 'CANCELLED'));
    if ($aliveCount <= 1) {
        return ['ok' => false, 'error' => 'Последнюю позицию снимать нельзя — отмените заявку целиком.'];
    }
    $res = booking_cancel($bookingId, 'Снята позиция из групповой заявки', $user);
    if (!$res['ok']) {
        return $res;
    }
    group_recalc($groupId);
    return ['ok' => true];
}

/**
 * Ручная группировка: собирает группу из уже существующих броней.
 * Автоматическое правило (один объект, одинаковые даты) здесь не требуется —
 * менеджер сам решает, что считать групповым заездом.
 */
/**
 * Название группы — «Фамилия Имя» из полей целиком.
 * Менеджеры пишут в поля по несколько слов, поэтому содержимое не обрезаем:
 * сохраняем всё, что введено, убирая только полный повтор одного поля в другом.
 */
function group_person_name(string $lastName, string $firstName): string
{
    $last = trim(preg_replace('/\s+/u', ' ', $lastName) ?? '');
    $first = trim(preg_replace('/\s+/u', ' ', $firstName) ?? '');

    if ($last === '') {
        return $first;
    }
    if ($first === '') {
        return $last;
    }
    if (mb_strtolower($last) === mb_strtolower($first)) {
        return $last;
    }
    return $last . ' ' . $first;
}

/** Название группы для интерфейса: клиент, а код G… остаётся идентификатором. */
function group_display_name(array $group): string
{
    $name = trim((string)($group['name'] ?? ''));
    return $name !== '' ? $name : (string)($group['code'] ?? '');
}

/** Имя клиента по группе: фамилия и имя бронирующего, иначе анкета гостя. */
function group_name_from_bookings(int $groupId): string
{
    $stmt = db()->prepare('SELECT g.last_name, g.first_name, g.middle_name
        FROM bookings b
        JOIN guests g ON g.id = b.guest_id
        WHERE b.group_id = ? AND b.guest_id IS NOT NULL
        ORDER BY b.date_in, b.id
        LIMIT 1');
    $stmt->execute([$groupId]);
    $row = $stmt->fetch();
    if ($row) {
        // Название группы — только фамилия и имя, отчество не выводим.
        $name = group_person_name((string)($row['last_name'] ?? ''), (string)($row['first_name'] ?? ''));
        if ($name !== '') {
            return $name;
        }
    }
    $stmt = db()->prepare('SELECT name FROM booking_guests WHERE booking_id IN
        (SELECT id FROM bookings WHERE group_id = ?) AND name <> "" ORDER BY sort, id LIMIT 1');
    $stmt->execute([$groupId]);
    return trim((string)($stmt->fetchColumn() ?: ''));
}

/** Пересчитать название группы по её броням (пустое имя не затирает прежнее). */
function group_apply_name(int $groupId): void
{
    $name = group_name_from_bookings($groupId);
    if ($name === '') {
        return;
    }
    db()->prepare('UPDATE booking_groups SET name = ? WHERE id = ?')
        ->execute([mb_substr($name, 0, 255), $groupId]);
}

function group_create_from_bookings(array $bookingIds, string $user, string $comment = ''): array
{
    $ids = array_values(array_unique(array_filter(
        array_map('intval', $bookingIds),
        static fn (int $id): bool => $id > 0
    )));
    if (count($ids) < 2) {
        return ['ok' => false, 'error' => 'Выберите не меньше двух броней.'];
    }

    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = db()->prepare('SELECT * FROM bookings WHERE id IN (' . $in . ') ORDER BY date_in, id');
    $stmt->execute($ids);
    $items = $stmt->fetchAll();
    if (count($items) !== count($ids)) {
        return ['ok' => false, 'error' => 'Часть выбранных броней не найдена.'];
    }

    $dateIn = null;
    $dateOut = null;
    $adults = 0;
    $children = 0;
    $kind = 'NIGHT';
    $locationIds = [];
    foreach ($items as $item) {
        if ((int)($item['group_id'] ?? 0) > 0) {
            return ['ok' => false, 'error' => 'Бронь ' . $item['code'] . ' уже в группе.'];
        }
        if ((string)$item['status'] === 'CANCELLED') {
            return ['ok' => false, 'error' => 'Бронь ' . $item['code'] . ' отменена.'];
        }
        $dateIn = $dateIn === null || (string)$item['date_in'] < $dateIn ? (string)$item['date_in'] : $dateIn;
        $dateOut = $dateOut === null || (string)$item['date_out'] > $dateOut ? (string)$item['date_out'] : $dateOut;
        $adults += (int)$item['adults'];
        $children += (int)$item['children'];
        if ((string)$item['kind'] !== 'NIGHT') {
            $kind = (string)$item['kind'];
        }
    }

    $pdo = db();
    $objectIds = array_values(array_unique(array_map(static fn (array $i): int => (int)$i['object_id'], $items)));
    if (count($objectIds) === 1) {
        $loc = $pdo->prepare('SELECT location_id FROM objects WHERE id = ?');
        $loc->execute([$objectIds[0]]);
        $found = $loc->fetchColumn();
        if ($found !== false && $found !== null) {
            $locationIds[] = (int)$found;
        }
    }

    $code = group_code();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO booking_groups
            (code, location_id, date_in, date_out, kind, adults, children, status, total,
             discount_pct, source, comment, created_by, created_at)
            VALUES (?,?,?,?,?,?,?,?,0,0,?,?,?,NOW())')
            ->execute([
                $code,
                $locationIds[0] ?? null,
                $dateIn,
                $dateOut,
                $kind,
                max(1, $adults),
                $children,
                'CONFIRMED',
                'MANUAL',
                trim('Ручная группировка. ' . $comment),
                $user,
            ]);
        $groupId = (int)$pdo->lastInsertId();
        $bind = $pdo->prepare('UPDATE bookings SET group_id = ?, group_code = ? WHERE id = ?');
        foreach ($items as $item) {
            $bind->execute([$groupId, $code, (int)$item['id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        return ['ok' => false, 'error' => 'Не удалось создать группу: ' . $e->getMessage()];
    }

    group_recalc($groupId);
    return ['ok' => true, 'group_id' => $groupId, 'code' => $code];
}

/**
 * Добавляет существующую бронь в группу: по числовому ID или по коду.
 */
function group_attach_booking(int $groupId, string $bookingRef, string $user): array
{
    $group = group_get($groupId);
    if (!$group) {
        return ['ok' => false, 'error' => 'Группа не найдена.'];
    }
    if (in_array((string)$group['status'], ['CANCELLED', 'CLOSED'], true)) {
        return ['ok' => false, 'error' => 'Группа закрыта — изменения запрещены.'];
    }

    $ref = trim($bookingRef);
    if ($ref === '') {
        return ['ok' => false, 'error' => 'Укажите код брони.'];
    }
    $stmt = db()->prepare('SELECT id, code, group_id, status FROM bookings WHERE code = ? OR id = ? LIMIT 1');
    $stmt->execute([$ref, (int)$ref]);
    $booking = $stmt->fetch();
    if (!$booking) {
        return ['ok' => false, 'error' => 'Бронь с кодом ' . $ref . ' не найдена.'];
    }
    if ((int)($booking['group_id'] ?? 0) > 0) {
        return ['ok' => false, 'error' => 'Бронь ' . $booking['code'] . ' уже состоит в группе.'];
    }
    if ((string)$booking['status'] === 'CANCELLED') {
        return ['ok' => false, 'error' => 'Бронь ' . $booking['code'] . ' отменена.'];
    }

    db()->prepare('UPDATE bookings SET group_id = ?, group_code = ? WHERE id = ?')
        ->execute([$groupId, (string)$group['code'], (int)$booking['id']]);
    group_recalc($groupId);
    return ['ok' => true, 'code' => (string)$booking['code']];
}

/**
 * Убирает бронь из группы. Бронь и её оплаты не меняются.
 */
function group_detach_booking(int $bookingId, string $user): array
{
    $stmt = db()->prepare('SELECT id, code, group_id FROM bookings WHERE id = ?');
    $stmt->execute([$bookingId]);
    $booking = $stmt->fetch();
    if (!$booking) {
        return ['ok' => false, 'error' => 'Бронь не найдена.'];
    }
    $groupId = (int)($booking['group_id'] ?? 0);
    if ($groupId <= 0) {
        return ['ok' => false, 'error' => 'Бронь не состоит в группе.'];
    }
    db()->prepare("UPDATE bookings SET group_id = NULL, group_code = '' WHERE id = ?")->execute([$bookingId]);
    group_recalc($groupId);
    return ['ok' => true, 'code' => (string)$booking['code']];
}

function groups_search(array $filters = [], int $limit = 100): array
{
    $sql = 'SELECT g.*, (SELECT COUNT(*) FROM bookings b WHERE b.group_id = g.id) AS items_count
        FROM booking_groups g WHERE 1=1';
    $params = [];
    if (!empty($filters['status'])) {
        $sql .= ' AND g.status = ?';
        $params[] = (string)$filters['status'];
    }
    if (!empty($filters['from'])) {
        $sql .= ' AND g.date_out > ?';
        $params[] = (string)$filters['from'];
    }
    if (!empty($filters['to'])) {
        $sql .= ' AND g.date_in < ?';
        $params[] = (string)$filters['to'];
    }
    $sql .= ' ORDER BY g.id DESC LIMIT ' . max(1, min(500, $limit));
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}
