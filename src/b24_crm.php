<?php
declare(strict_types=1);

/**
 * Интеграция с Битрикс24 через входящий вебхук портала (облако или коробка).
 *
 * Исходящее направление: события броней и оплат копятся в b24_outbox,
 * воркер bin/b24_flush.php (cron) по очереди создаёт или обновляет контакт
 * гостя и сделку (лид) в CRM. Входящее направление: маршрут /api/b24/event
 * принимает события CRM — смена стадии сделки меняет статус брони.
 */

function b24_crm_config(): array
{
    $raw = json_decode((string)setting_get('b24', '{}'), true);
    $cfg = is_array($raw) ? $raw : [];
    return array_merge([
        'enabled'   => false,
        'webhook'   => '',
        'mode'      => 'deal',   // deal — сделка, lead — лид
        'app_token' => '',       // секрет входящего вебхука от CRM
    ], $cfg);
}

function b24_crm_ready(): bool
{
    $cfg = b24_crm_config();
    return !empty($cfg['enabled']) && trim((string)$cfg['webhook']) !== '';
}

/** Домен портала — для ссылок на сделку и контакт. */
function b24_portal_url(): string
{
    $parts = parse_url((string)b24_crm_config()['webhook']);
    $host = is_array($parts) ? (string)($parts['host'] ?? '') : '';
    return $host !== '' ? 'https://' . $host : '';
}

function b24_entity_mode(): string
{
    return b24_crm_config()['mode'] === 'lead' ? 'lead' : 'deal';
}

/**
 * Вызов метода REST портала. Между вызовами — пауза: у облачного портала
 * лимит ~2 запроса в секунду. Возвращает ['ok','result','error','error_description'].
 */
function b24_call(string $method, array $params = [], int $timeout = 30, bool $retried = false): array
{
    static $lastCall = 0.0;

    $base = rtrim((string)b24_crm_config()['webhook'], '/');
    if ($base === '' || !is_public_https_url($base)) {
        return ['ok' => false, 'result' => null, 'error' => 'no_webhook',
            'error_description' => 'Вебхук Битрикс24 не задан или не является публичным https-адресом.'];
    }

    $wait = (int)((0.6 - (microtime(true) - $lastCall)) * 1000000);
    if ($wait > 0 && $wait <= 600000) {
        usleep($wait);
    }

    $ch = curl_init($base . '/' . $method . '.json');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($params),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);
    $lastCall = microtime(true);

    if (!is_string($raw) || $raw === '') {
        return ['ok' => false, 'result' => null, 'error' => 'network',
            'error_description' => $curlError !== '' ? $curlError : 'Портал не ответил (HTTP ' . $status . ').'];
    }
    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        return ['ok' => false, 'result' => null, 'error' => 'bad_json',
            'error_description' => 'Портал вернул неожиданный ответ (HTTP ' . $status . ').'];
    }
    $soft = (string)($payload['error'] ?? '');
    if (in_array($soft, ['QUERY_LIMIT_EXCEEDED', 'TOO_MANY_REQUESTS'], true) && !$retried) {
        sleep(3);
        return b24_call($method, $params, $timeout, true);
    }
    if ($soft !== '') {
        return ['ok' => false, 'result' => null, 'error' => $soft,
            'error_description' => (string)($payload['error_description'] ?? 'Ошибка портала: ' . $soft)];
    }
    return ['ok' => true, 'result' => $payload['result'] ?? null, 'error' => '', 'error_description' => ''];
}

/** Проверка связи: кто мы на портале и куда подключились. */
function b24_profile(): array
{
    $r = b24_call('profile');
    if (!$r['ok']) {
        return ['ok' => false, 'error' => $r['error_description']];
    }
    $p = is_array($r['result']) ? $r['result'] : [];
    return [
        'ok'     => true,
        'portal' => (string)($p['PORTAL_URI'] ?? b24_portal_url()),
        'user'   => trim((string)($p['LAST_NAME'] ?? '') . ' ' . (string)($p['NAME'] ?? '')),
        'login'  => (string)($p['LOGIN'] ?? ''),
    ];
}

/* ---------- Стадии и статусы ---------- */

/** Стадия CRM для статуса брони. */
function b24_stage_for_status(string $status, string $mode = 'deal'): string
{
    if ($mode === 'lead') {
        return match ($status) {
            'CHECKOUT'        => 'CONVERTED',
            'CANCELLED', 'NOSHOW' => 'JUNK',
            'CONFIRMED', 'CHECKIN' => 'IN_PROCESS',
            default           => 'NEW',
        };
    }
    return match ($status) {
        'CHECKOUT'            => 'WON',
        'CANCELLED', 'NOSHOW' => 'LOSE',
        'CHECKIN'             => 'FINAL_INVOICE',
        'CONFIRMED'           => 'EXECUTING',
        default               => 'NEW',
    };
}

/** Статус брони для стадии CRM: '' — такую стадию не трогаем. */
function b24_status_for_stage(string $stage, string $mode = 'deal'): string
{
    $stage = strtoupper(trim($stage));
    if ($mode === 'lead') {
        return match ($stage) {
            'CONVERTED'   => 'CHECKOUT',
            'JUNK'        => 'CANCELLED',
            'IN_PROCESS'  => 'CONFIRMED',
            'NEW'         => 'PENDING',
            default       => '',
        };
    }
    return match ($stage) {
        'WON'             => 'CHECKOUT',
        'LOSE'            => 'CANCELLED',
        'FINAL_INVOICE'   => 'CHECKIN',
        'EXECUTING'       => 'CONFIRMED',
        'NEW'             => 'PENDING',
        default           => '',
    };
}

/* ---------- Пользовательские поля ---------- */

function b24_ensure_fields(string $mode): void
{
    static $done = [];
    if (isset($done[$mode])) {
        return;
    }
    $done[$mode] = true;

    $prefix = $mode === 'lead' ? 'crm.lead' : 'crm.deal';
    $wanted = [
        'UF_CRM_BOOKING_CODE' => ['USER_TYPE_ID' => 'string', 'EDIT_FORM_LABEL' => 'Код брони', 'SORT' => 490],
        'UF_CRM_BOOKING_IN'   => ['USER_TYPE_ID' => 'date',   'EDIT_FORM_LABEL' => 'Заезд',    'SORT' => 491],
        'UF_CRM_BOOKING_OUT'  => ['USER_TYPE_ID' => 'date',   'EDIT_FORM_LABEL' => 'Выезд',    'SORT' => 492],
        'UF_CRM_BOOKING_ROOM' => ['USER_TYPE_ID' => 'string', 'EDIT_FORM_LABEL' => 'Номер',    'SORT' => 493],
    ];
    $list = b24_call($prefix . '.userfield.list');
    $existing = [];
    if ($list['ok'] && is_array($list['result'])) {
        foreach ($list['result'] as $f) {
            if (is_array($f)) {
                $existing[(string)($f['FIELD_NAME'] ?? '')] = true;
            }
        }
    }
    foreach ($wanted as $name => $def) {
        if (isset($existing[$name])) {
            continue;
        }
        b24_call($prefix . '.userfield.add', ['FIELDS' => array_merge(['FIELD_NAME' => $name], $def)]);
    }
}

/* ---------- Очередь исходящих событий ---------- */

function b24_payload(string $event, array $b, array $extra = []): string
{
    return (string)json_encode(array_merge([
        'event'           => $event,
        'id'              => (int)($b['id'] ?? 0),
        'code'            => (string)($b['code'] ?? ''),
        'status'          => (string)($b['status'] ?? ''),
        'date_in'         => (string)($b['date_in'] ?? ''),
        'date_out'        => (string)($b['date_out'] ?? ''),
        'time_from'       => (string)($b['time_from'] ?? ''),
        'time_to'         => (string)($b['time_to'] ?? ''),
        'kind'            => (string)($b['kind'] ?? 'NIGHT'),
        'room'            => (string)($b['room_name'] ?? ''),
        'room_type'       => (string)($b['type_name'] ?? ''),
        'adults'          => (int)($b['adults'] ?? 1),
        'children'        => (int)($b['children'] ?? 0),
        'total'           => (float)($b['total'] ?? 0),
        'paid'            => booking_paid((int)($b['id'] ?? 0)),
        'source'          => (string)($b['source'] ?? ''),
        'comment'         => (string)($b['comment'] ?? ''),
        'guest_id'        => (int)($b['guest_id'] ?? 0),
        'guest_name'      => trim((string)($b['last_name'] ?? '') . ' ' . (string)($b['first_name'] ?? '')),
        'guest_last'      => (string)($b['last_name'] ?? ''),
        'guest_first'     => (string)($b['first_name'] ?? ''),
        'phone'           => (string)($b['phone'] ?? ''),
        'email'           => (string)($b['email'] ?? ''),
        'b24_entity_id'   => (int)($b['b24_entity_id'] ?? 0),
        'b24_entity_type' => (string)($b['b24_entity_type'] ?? ''),
    ], $extra), JSON_UNESCAPED_UNICODE);
}

/**
 * Поставить событие брони в очередь выгрузки в CRM.
 * Хвост всех сценариев создания/изменения брони — см. domain.php.
 */
function b24_push(string $event, ?array $booking, array $extra = []): void
{
    if (!$booking || !b24_crm_ready()) {
        return;
    }
    $groupId = (int)($booking['group_id'] ?? 0);
    if ($groupId > 0) {
        // Позиции группы не создают отдельные сделки: доменный хук
        // пересчитывает шапку группы и ставит событие group_updated.
        if ($event === 'payment_received') {
            b24_push_group('group_payment', $groupId, $extra + ['paid' => group_paid($groupId)]);
        }
        return;
    }
    try {
        db()->prepare("INSERT INTO b24_outbox (booking_id, event, payload, status, created_at)
            VALUES (?,?,?,'NEW',NOW())")
            ->execute([(int)($booking['id'] ?? 0), $event, b24_payload($event, $booking, $extra)]);
    } catch (Throwable $e) {
        app_log('b24 push failed', ['event' => $event, 'error' => $e->getMessage()]);
    }
}

/* ---------- Синхронизация в CRM ---------- */

function b24_phone_digits(string $phone): string
{
    return (string)(preg_replace('/\D+/', '', $phone) ?? '');
}

/** Статус группы в терминах карты стадий CRM. */
function b24_group_stage_status(string $groupStatus): string
{
    return match ($groupStatus) {
        'CLOSED'  => 'CHECKOUT',
        'PARTIAL' => 'CONFIRMED',
        default   => $groupStatus,
    };
}

/** Сборка полезной нагрузки по группе (позиции, гость, суммы). */
function b24_group_payload(int $groupId, array $extra = []): ?array
{
    $group = group_get($groupId);
    if (!$group) {
        return null;
    }
    $guest = !empty($group['guest_id']) ? guest_get((int)$group['guest_id']) : null;
    $items = array_values(array_filter(group_items($groupId), static fn(array $i): bool => $i['status'] !== 'CANCELLED'));
    $dateIn = '';
    $dateOut = '';
    $rooms = [];
    $lines = [];
    foreach ($items as $item) {
        if ($dateIn === '' || $item['date_in'] < $dateIn) {
            $dateIn = (string)$item['date_in'];
        }
        if ($dateOut === '' || $item['date_out'] > $dateOut) {
            $dateOut = (string)$item['date_out'];
        }
        $rooms[] = (string)$item['room_name'];
        $period = $item['kind'] === 'HOUR'
            ? dd((string)$item['date_in']) . ' ' . $item['time_from'] . '–' . $item['time_to']
            : dd((string)$item['date_in']) . ' → ' . dd((string)$item['date_out']);
        $lines[] = $period . ': ' . $item['room_name'] . ' (' . $item['type_name'] . ') — ' . money((float)$item['total']);
    }
    return array_merge([
        'event'           => 'group_updated',
        'id'              => $groupId,
        'code'            => (string)$group['code'],
        'status'          => (string)$group['status'],
        'date_in'         => $dateIn,
        'date_out'        => $dateOut,
        'kind'            => (string)($group['kind'] ?? 'NIGHT'),
        'room'            => implode(', ', $rooms),
        'room_type'       => count($items) . ' поз.',
        'guest_id'        => (int)($group['guest_id'] ?? 0),
        'guest_name'      => $guest ? trim((string)$guest['last_name'] . ' ' . (string)$guest['first_name']) : '',
        'guest_last'      => (string)($guest['last_name'] ?? ''),
        'guest_first'     => (string)($guest['first_name'] ?? ''),
        'phone'           => (string)($guest['phone'] ?? ''),
        'email'           => (string)($guest['email'] ?? ''),
        'total'           => (float)$group['total'],
        'paid'            => group_paid($groupId),
        'comment'         => (string)($group['comment'] ?? ''),
        'b24_entity_id'   => (int)($group['b24_entity_id'] ?? 0),
        'b24_entity_type' => (string)($group['b24_entity_type'] ?? ''),
        'group_lines'     => $lines,
    ], $extra);
}

/** Поставить событие группы в очередь CRM. */
function b24_push_group(string $event, int $groupId, array $extra = []): void
{
    if (!b24_crm_ready() || $groupId <= 0) {
        return;
    }
    try {
        $payload = b24_group_payload($groupId, array_merge(['event' => $event], $extra));
        if ($payload === null) {
            return;
        }
        db()->prepare("INSERT INTO b24_outbox (booking_id, event, payload, status, created_at)
            VALUES (NULL,?,?,'NEW',NOW())")
            ->execute([$event, json_encode($payload, JSON_UNESCAPED_UNICODE)]);
    } catch (Throwable $e) {
        app_log('b24 group push failed', ['event' => $event, 'group_id' => $groupId, 'error' => $e->getMessage()]);
    }
}

/** Создать или обновить сделку/лид на группу целиком. */
function b24_sync_group_entity(array $p): int
{
    $mode = b24_entity_mode();
    b24_ensure_fields($mode);
    $contactId = $mode === 'deal' ? b24_sync_contact($p) : 0;
    $fields = b24_entity_fields($mode, $p, $contactId);
    $fields['TITLE'] = 'Группа ' . (string)($p['code'] ?? '')
        . ((string)($p['guest_name'] ?? '') !== '' ? ' — ' . (string)$p['guest_name'] : '');
    $prefix = $mode === 'lead' ? 'crm.lead' : 'crm.deal';

    $entityId = (int)($p['b24_entity_id'] ?? 0);
    if ($entityId <= 0) {
        $r = b24_call($prefix . '.list', [
            'FILTER' => ['UF_CRM_BOOKING_CODE' => (string)($p['code'] ?? '')],
            'SELECT' => ['ID'],
            'start'  => 0,
        ]);
        if ($r['ok'] && is_array($r['result']) && !empty($r['result'][0]['ID'])) {
            $entityId = (int)$r['result'][0]['ID'];
        }
    }
    if ($entityId > 0) {
        $r = b24_call($prefix . '.update', ['ID' => $entityId, 'FIELDS' => $fields]);
    } else {
        $r = b24_call($prefix . '.add', ['FIELDS' => $fields]);
        $entityId = $r['ok'] ? (int)$r['result'] : 0;
    }
    if (!$r['ok']) {
        throw new RuntimeException('Группа в CRM: ' . $r['error_description']);
    }
    if ($entityId > 0) {
        db()->prepare('UPDATE booking_groups SET b24_entity_id = ?, b24_entity_type = ? WHERE id = ?')
            ->execute([$entityId, $mode, (int)$p['id']]);
    }
    return $entityId;
}

/** Оплата по группе — комментарием в таймлайн групповой сделки/лида. */
function b24_sync_group_payment(array $p): void
{
    $entityId = (int)($p['b24_entity_id'] ?? 0);
    if ($entityId <= 0) {
        $stmt = db()->prepare('SELECT b24_entity_id, b24_entity_type FROM booking_groups WHERE id = ?');
        $stmt->execute([(int)$p['id']]);
        $row = $stmt->fetch();
        if ($row) {
            $entityId = (int)($row['b24_entity_id'] ?? 0);
            $p['b24_entity_type'] = (string)($row['b24_entity_type'] ?? '');
        }
    }
    if ($entityId <= 0) {
        throw new RuntimeException('Сделка группы в CRM ещё не создана.');
    }
    $methods = $GLOBALS['APP_CONFIG']['payment_methods'] ?? [];
    $methodLabel = (string)($methods[(string)($p['method'] ?? '')] ?? (string)($p['method'] ?? ''));
    $text = sprintf('Оплата по группе %s: %s (%s). Оплачено %s из %s.',
        (string)($p['code'] ?? ''),
        money((float)($p['amount'] ?? 0)),
        $methodLabel,
        money((float)($p['paid'] ?? 0)),
        money((float)($p['total'] ?? 0)));
    if ((string)($p['payment_comment'] ?? '') !== '') {
        $text .= ' ' . (string)$p['payment_comment'];
    }
    $r = b24_call('crm.timeline.comment.add', ['FIELDS' => [
        'ENTITYTYPE' => ($p['b24_entity_type'] ?? '') === 'lead' ? 'lead' : 'deal',
        'ENTITYID'   => $entityId,
        'COMMENT'    => $text,
    ]]);
    if (!$r['ok']) {
        throw new RuntimeException('Оплата группы: ' . $r['error_description']);
    }
}

/** Контакт гостя: ищем по телефону/почте, создаём при необходимости. */
function b24_sync_contact(array $p): int
{
    $guestId  = (int)($p['guest_id'] ?? 0);
    $phone    = trim((string)($p['phone'] ?? ''));
    $email    = trim((string)($p['email'] ?? ''));
    $contactId = 0;

    if ($guestId > 0) {
        $stmt = db()->prepare('SELECT b24_contact_id FROM guests WHERE id = ?');
        $stmt->execute([$guestId]);
        $stored = $stmt->fetchColumn();
        $contactId = $stored !== false && $stored !== null ? (int)$stored : 0;
    }

    $fields = [
        'NAME'      => (string)($p['guest_first'] ?? ''),
        'LAST_NAME' => (string)($p['guest_last'] ?? ''),
    ];
    if ($phone !== '') {
        $fields['PHONE'] = [['VALUE' => $phone, 'VALUE_TYPE' => 'WORK']];
    }
    if ($email !== '') {
        $fields['EMAIL'] = [['VALUE' => $email, 'VALUE_TYPE' => 'WORK']];
    }

    if ($contactId <= 0) {
        $filter = [];
        $digits = b24_phone_digits($phone);
        if ($digits !== '') {
            $filter['PHONE'] = $digits;
        } elseif ($email !== '') {
            $filter['EMAIL'] = $email;
        }
        if ($filter) {
            $r = b24_call('crm.contact.list', ['FILTER' => $filter, 'SELECT' => ['ID'], 'start' => 0]);
            if ($r['ok'] && is_array($r['result']) && !empty($r['result'][0]['ID'])) {
                $contactId = (int)$r['result'][0]['ID'];
            }
        }
    }

    if ($contactId > 0) {
        $r = b24_call('crm.contact.update', ['ID' => $contactId, 'FIELDS' => $fields]);
    } else {
        $r = b24_call('crm.contact.add', ['FIELDS' => $fields]);
        $contactId = $r['ok'] ? (int)$r['result'] : 0;
    }
    if (!$r['ok']) {
        throw new RuntimeException('Контакт: ' . $r['error_description']);
    }
    if ($contactId > 0 && $guestId > 0) {
        db()->prepare('UPDATE guests SET b24_contact_id = ? WHERE id = ?')->execute([$contactId, $guestId]);
    }
    return $contactId;
}

/** Текстовое описание брони для CRM. */
function b24_comment_text(array $p): string
{
    if (isset($p['group_lines']) && is_array($p['group_lines'])) {
        $groupLines = [
            'Групповая заявка ' . (string)($p['code'] ?? '') . ' из системы бронирования.',
            'Гость: ' . ((string)($p['guest_name'] ?? '') !== '' ? (string)$p['guest_name'] : '—')
                . ((string)($p['phone'] ?? '') !== '' ? ', ' . (string)$p['phone'] : '')
                . ((string)($p['email'] ?? '') !== '' ? ', ' . (string)$p['email'] : ''),
            'Номера: ' . (string)($p['room'] ?? ''),
            'Позиции (' . count($p['group_lines']) . '):',
        ];
        foreach ($p['group_lines'] as $line) {
            $groupLines[] = '• ' . $line;
        }
        $groupLines[] = 'Итого со скидкой: ' . money((float)($p['total'] ?? 0))
            . ', оплачено: ' . money((float)($p['paid'] ?? 0))
            . ', остаток: ' . money(max(0.0, (float)($p['total'] ?? 0) - (float)($p['paid'] ?? 0)));
        if ((string)($p['comment'] ?? '') !== '') {
            $groupLines[] = 'Комментарий: ' . (string)$p['comment'];
        }
        return implode("\n", $groupLines);
    }
    $lines = [
        'Бронь ' . (string)($p['code'] ?? '') . ' из системы бронирования.',
        'Гость: ' . ((string)($p['guest_name'] ?? '') !== '' ? (string)$p['guest_name'] : '—')
            . ((string)($p['phone'] ?? '') !== '' ? ', ' . (string)$p['phone'] : '')
            . ((string)($p['email'] ?? '') !== '' ? ', ' . (string)$p['email'] : ''),
        'Проживание: ' . (string)($p['date_in'] ?? '') . ' — ' . (string)($p['date_out'] ?? '')
            . ((string)($p['time_from'] ?? '') !== '' ? ', ' . (string)$p['time_from'] . '–' . (string)$p['time_to'] : '')
            . ' (' . ((string)($p['kind'] ?? '') === 'HOUR' ? 'почасовая' : 'суточная') . ')',
        'Номер: ' . trim((string)($p['room'] ?? '') . ((string)($p['room_type'] ?? '') !== '' ? ' · ' . (string)$p['room_type'] : ''))
            . ', гостей: ' . (int)($p['adults'] ?? 1) . '+' . (int)($p['children'] ?? 0),
        'Сумма: ' . money((float)($p['total'] ?? 0)) . ', оплачено: ' . money((float)($p['paid'] ?? 0)),
    ];
    if ((string)($p['comment'] ?? '') !== '') {
        $lines[] = 'Комментарий: ' . (string)$p['comment'];
    }
    return implode("\n", $lines);
}

/** Поля сделки или лида по событию брони. */
function b24_entity_fields(string $mode, array $p, int $contactId): array
{
    $isGroup = isset($p['group_lines']);
    $guest = (string)($p['guest_name'] ?? '');
    $title = ($isGroup ? 'Группа ' : 'Бронь ') . (string)($p['code'] ?? '') . ($guest !== '' ? ' — ' . $guest : '');
    $statusKey = $mode === 'lead' ? 'STATUS_ID' : 'STAGE_ID';
    $bookingStatus = $isGroup ? b24_group_stage_status((string)($p['status'] ?? '')) : (string)($p['status'] ?? '');

    $fields = [
        'TITLE'               => $title,
        $statusKey            => b24_stage_for_status($bookingStatus, $mode),
        'OPPORTUNITY'         => (float)($p['total'] ?? 0),
        'CURRENCY_ID'         => 'RUB',
        'SOURCE_ID'           => 'WEB',
        'SOURCE_DESCRIPTION'  => 'Система бронирования, бронь ' . (string)($p['code'] ?? ''),
        'COMMENTS'            => b24_comment_text($p),
        'UF_CRM_BOOKING_CODE' => (string)($p['code'] ?? ''),
        'UF_CRM_BOOKING_IN'   => (string)($p['date_in'] ?? ''),
        'UF_CRM_BOOKING_OUT'  => (string)($p['date_out'] ?? ''),
        'UF_CRM_BOOKING_ROOM' => trim((string)($p['room'] ?? '')
            . ((string)($p['room_type'] ?? '') !== '' ? ' · ' . (string)($p['room_type']) : '')),
    ];
    if ($mode === 'lead') {
        // У лида нет связи с контактом до конвертации — контактные данные кладём прямо в лид.
        $fields['NAME'] = (string)($p['guest_first'] ?? '');
        $fields['LAST_NAME'] = (string)($p['guest_last'] ?? '');
        if ((string)($p['phone'] ?? '') !== '') {
            $fields['PHONE'] = [['VALUE' => (string)$p['phone'], 'VALUE_TYPE' => 'WORK']];
        }
        if ((string)($p['email'] ?? '') !== '') {
            $fields['EMAIL'] = [['VALUE' => (string)$p['email'], 'VALUE_TYPE' => 'WORK']];
        }
    } elseif ($contactId > 0) {
        $fields['CONTACT_ID'] = $contactId;
    }
    return $fields;
}

/** Создать или обновить сделку/лид брони; вернуть id сущности CRM. */
function b24_sync_booking_entity(array $p): int
{
    $mode = b24_entity_mode();
    b24_ensure_fields($mode);

    $contactId = 0;
    if ($mode === 'deal') {
        $contactId = b24_sync_contact($p);
    }
    $fields = b24_entity_fields($mode, $p, $contactId);
    $prefix = $mode === 'lead' ? 'crm.lead' : 'crm.deal';

    $entityId = (int)($p['b24_entity_id'] ?? 0);
    if ($entityId <= 0) {
        $r = b24_call($prefix . '.list', [
            'FILTER' => ['UF_CRM_BOOKING_CODE' => (string)($p['code'] ?? '')],
            'SELECT' => ['ID'],
            'start'  => 0,
        ]);
        if ($r['ok'] && is_array($r['result']) && !empty($r['result'][0]['ID'])) {
            $entityId = (int)$r['result'][0]['ID'];
        }
    }

    if ($entityId > 0) {
        $r = b24_call($prefix . '.update', ['ID' => $entityId, 'FIELDS' => $fields]);
        if (!$r['ok']) {
            throw new RuntimeException(($mode === 'lead' ? 'Лид' : 'Сделка') . ': ' . $r['error_description']);
        }
    } else {
        $r = b24_call($prefix . '.add', ['FIELDS' => $fields]);
        if (!$r['ok']) {
            throw new RuntimeException(($mode === 'lead' ? 'Лид' : 'Сделка') . ': ' . $r['error_description']);
        }
        $entityId = (int)$r['result'];
    }

    $bookingId = (int)($p['id'] ?? 0);
    if ($entityId > 0 && $bookingId > 0) {
        db()->prepare('UPDATE bookings SET b24_entity_id = ?, b24_entity_type = ? WHERE id = ?')
            ->execute([$entityId, $mode, $bookingId]);
    }
    return $entityId;
}

/** Оплата — комментарием в таймлайн сделки/лида. */
function b24_sync_payment(array $p): void
{
    $entityId = (int)($p['b24_entity_id'] ?? 0);
    if ($entityId <= 0 && (int)($p['id'] ?? 0) > 0) {
        $stmt = db()->prepare('SELECT b24_entity_id, b24_entity_type FROM bookings WHERE id = ?');
        $stmt->execute([(int)$p['id']]);
        $row = $stmt->fetch();
        if ($row) {
            $entityId = (int)($row['b24_entity_id'] ?? 0);
            if ($p['b24_entity_type'] === '') {
                $p['b24_entity_type'] = (string)($row['b24_entity_type'] ?? '');
            }
        }
    }
    if ($entityId <= 0) {
        throw new RuntimeException('Сделка в CRM ещё не создана — событие пришло раньше брони.');
    }
    $mode = ($p['b24_entity_type'] ?? '') === 'lead' ? 'lead' : 'deal';
    $methods = $GLOBALS['APP_CONFIG']['payment_methods'] ?? [];
    $methodLabel = (string)($methods[(string)($p['method'] ?? '')] ?? (string)($p['method'] ?? ''));
    $text = sprintf('Оплата по брони %s: %s (%s). Оплачено %s из %s.',
        (string)($p['code'] ?? ''),
        money((float)($p['amount'] ?? 0)),
        $methodLabel,
        money((float)($p['paid'] ?? 0)),
        money((float)($p['total'] ?? 0)));
    if ((string)($p['payment_comment'] ?? '') !== '') {
        $text .= ' ' . (string)$p['payment_comment'];
    }
    $r = b24_call('crm.timeline.comment.add', ['FIELDS' => [
        'ENTITYTYPE' => $mode,
        'ENTITYID'   => $entityId,
        'COMMENT'    => $text,
    ]]);
    if (!$r['ok']) {
        throw new RuntimeException('Оплата: ' . $r['error_description']);
    }
}

/** Отправить очередь в CRM. Вызывается из cron: php bin/b24_flush.php. */
function b24_flush(int $limit = 50): array
{
    if (!b24_crm_ready()) {
        return ['sent' => 0, 'failed' => 0, 'total' => 0];
    }
    $stmt = db()->prepare("SELECT * FROM b24_outbox
        WHERE status IN ('NEW','FAILED') AND attempts < 8 ORDER BY id LIMIT " . max(1, min(200, $limit)));
    $stmt->execute();
    $rows = $stmt->fetchAll();
    $sent = 0;
    $failed = 0;

    foreach ($rows as $row) {
        $p = json_decode((string)$row['payload'], true);
        try {
            if (!is_array($p)) {
                throw new RuntimeException('Пустое событие.');
            }
            $event = (string)$row['event'];
            if ($event === 'group_updated') {
                b24_sync_group_entity($p);
            } elseif ($event === 'group_payment') {
                b24_sync_group_payment($p);
            } elseif ($event === 'payment_received') {
                b24_sync_payment($p);
            } else {
                b24_sync_booking_entity($p);
            }
            db()->prepare("UPDATE b24_outbox SET status='SENT', attempts=attempts+1, last_error='', updated_at=NOW() WHERE id=?")
                ->execute([(int)$row['id']]);
            $sent++;
        } catch (Throwable $e) {
            db()->prepare("UPDATE b24_outbox SET status='FAILED', attempts=attempts+1, last_error=?, updated_at=NOW() WHERE id=?")
                ->execute([mb_substr($e->getMessage(), 0, 480), (int)$row['id']]);
            $failed++;
        }
    }
    return ['sent' => $sent, 'failed' => $failed, 'total' => count($rows)];
}

/* ---------- Входящие события от CRM ---------- */

/**
 * Исходящий вебхук Б24: смена стадии сделки/лида → статус брони.
 * В настройках Б24 укажите адрес https://домен/api/b24/event
 * и тот же «Код приложения» (app_token), что в настройках системы.
 */
function api_b24_event(): void
{
    $cfg = b24_crm_config();
    $token = (string)$cfg['app_token'];
    if ($token === '') {
        json_out(['ok' => false, 'error' => 'incoming_disabled'], 403);
    }

    $input = [];
    if (str_contains((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        $decoded = json_decode((string)file_get_contents('php://input'), true);
        $input = is_array($decoded) ? $decoded : [];
    }
    $auth = $_POST['auth'] ?? [];
    $authToken = is_array($auth) ? (string)($auth['application_token'] ?? '') : '';
    if ($authToken === '') {
        $inAuth = $input['auth'] ?? [];
        $authToken = is_array($inAuth) ? (string)($inAuth['application_token'] ?? '') : '';
    }
    if (!hash_equals($token, $authToken)) {
        json_out(['ok' => false, 'error' => 'forbidden'], 403);
    }

    $event = strtoupper((string)($_POST['event'] ?? $input['event'] ?? ''));
    $fields = $_POST['FIELDS'] ?? (is_array($input['data']['FIELDS'] ?? null) ? $input['data']['FIELDS'] : []);
    if (!is_array($fields)) {
        $fields = [];
    }
    $entityId = (int)($fields['ID'] ?? 0);
    if ($entityId <= 0 || ($event !== 'ONCRMDEALUPDATE' && $event !== 'ONCRMLEADUPDATE')) {
        json_out(['ok' => true, 'ignored' => 'unsupported'], 200);
    }

    $mode = $event === 'ONCRMLEADUPDATE' ? 'lead' : 'deal';
    $stmt = db()->prepare('SELECT id, status FROM bookings WHERE b24_entity_id = ? AND b24_entity_type = ?');
    $stmt->execute([$entityId, $mode]);
    $booking = $stmt->fetch();
    if (!$booking) {
        // Возможно, сделка привязана к групповой заявке — меняем статус всех живых позиций.
        $gst = db()->prepare('SELECT id, status FROM booking_groups WHERE b24_entity_id = ? AND b24_entity_type = ?');
        $gst->execute([$entityId, $mode]);
        $group = $gst->fetch();
        if (!$group) {
            json_out(['ok' => true, 'ignored' => 'not_linked']);
        }
        $get = b24_call(($mode === 'lead' ? 'crm.lead.get' : 'crm.deal.get'), ['ID' => $entityId]);
        if (!$get['ok']) {
            json_out(['ok' => false, 'error' => $get['error_description']], 502);
        }
        $stage = (string)(($get['result'][$mode === 'lead' ? 'STATUS_ID' : 'STAGE_ID'] ?? ''));
        $status = b24_status_for_stage($stage, $mode);
        if ($status === '' || b24_group_stage_status((string)$group['status']) === $status) {
            json_out(['ok' => true, 'ignored' => 'same_or_unknown_stage']);
        }
        $res = group_set_status((int)$group['id'], $status, 'Битрикс24');
        if (empty($res['ok'])) {
            json_out(['ok' => false, 'error' => (string)$res['error']], 422);
        }
        json_out(['ok' => true, 'group_id' => (int)$group['id'], 'status' => $status]);
    }

    $get = b24_call(($mode === 'lead' ? 'crm.lead.get' : 'crm.deal.get'), ['ID' => $entityId]);
    if (!$get['ok']) {
        json_out(['ok' => false, 'error' => $get['error_description']], 502);
    }
    $entity = is_array($get['result']) ? $get['result'] : [];
    $stage = (string)($entity[$mode === 'lead' ? 'STATUS_ID' : 'STAGE_ID'] ?? '');
    $status = b24_status_for_stage($stage, $mode);
    if ($status === '' || $status === (string)$booking['status']) {
        json_out(['ok' => true, 'ignored' => 'same_or_unknown_stage', 'stage' => $stage]);
    }

    db()->prepare('UPDATE bookings SET status = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$status, (int)$booking['id']]);
    booking_log((int)$booking['id'], 'Битрикс24', 'status', ['status' => $status, 'stage' => $stage]);
    if (function_exists('group_recalc_for_booking')) {
        group_recalc_for_booking((int)$booking['id']);
    }
    audit_write([
        'scope'     => 'booking',
        'action'    => 'status',
        'entity_id' => (int)$booking['id'],
        'field'     => 'status',
        'old_value' => (string)$booking['status'],
        'new_value' => $status,
        'payload'   => (string)json_encode(['source' => 'b24', 'stage' => $stage], JSON_UNESCAPED_UNICODE),
    ]);
    json_out(['ok' => true, 'booking_id' => (int)$booking['id'], 'status' => $status]);
}
