<?php
declare(strict_types=1);

/**
 * Сотрудники из Битрикс24.
 *
 * Только чтение портала: список активных пользователей загружается и
 * сохраняется локально, чтобы распределить людей по направлениям.
 * Никаких уведомлений сотрудникам приложение не отправляет.
 */

function b24_env(): array
{
    return [
        'base' => rtrim((string)(getenv('BITRIX_API_BASE_URL') ?: ''), '/'),
        'key'  => trim((string)(getenv('BITRIX_API_KEY') ?: '')),
        'domain' => trim((string)(getenv('BITRIX_PORTAL_DOMAIN') ?: '')),
    ];
}

function b24_error_code(array $payload): string
{
    return (string)(
        (is_array($payload['error'] ?? null) ? ($payload['error']['code'] ?? '') : '')
        ?: ($payload['code'] ?? '')
    );
}

function b24_error_text(array $payload): string
{
    $error = $payload['error'] ?? null;
    if (is_array($error)) {
        return trim((string)($error['message'] ?? ''));
    }
    return is_string($error) ? trim($error) : '';
}

function b24_failure_kind(int $status, array $payload): string
{
    $code = b24_error_code($payload);
    return match (true) {
        $code === 'SCOPE_DENIED' => 'scope_denied',
        $code === 'MISSING_API_KEY' => 'no_key',
        $code === 'TOKEN_MISSING' => 'no_portal_access',
        $code === 'WRITE_BLOCKED_READONLY_KEY' => 'read_only_key',
        in_array($code, ['INVALID_API_KEY', 'KEY_EXPIRED', 'KEY_INACTIVE'], true) => 'denied',
        $code === 'BITRIX_ACCESS_DENIED' => 'no_portal_rights',
        $code === 'B24_TARIFF_RESTRICTION' => 'tariff',
        $status === 401 => 'denied',
        $status === 403 => 'forbidden',
        $status === 404 => 'bad_route',
        $status === 429 => 'rate_limited',
        $status >= 500 => 'portal_error',
        default => 'failed',
    };
}

function b24_failure_message(string $kind, int $status = 0, string $code = ''): string
{
    $text = match ($kind) {
        'no_key' => 'Ключ приложения не привязан — список сотрудников портала недоступен.',
        'scope_denied' => 'Ключу приложения не хватает права «user» для чтения сотрудников.',
        'no_portal_access' => 'У ключа приложения нет рабочего подключения к Битрикс24.',
        'no_portal_rights' => 'У сотрудника, от имени которого работает ключ, нет прав на просмотр списка сотрудников портала.',
        'tariff' => 'Тариф портала не включает чтение списка сотрудников.',
        'denied' => 'Ключ приложения больше не действует.',
        'forbidden' => 'Портал не разрешил чтение списка сотрудников.',
        'bad_route' => 'Маршрут списка сотрудников не найден. Сообщите разработчику: нужен /users/search.',
        'rate_limited' => 'Портал перегружен запросами. Повторите загрузку через минуту.',
        'portal_error' => 'Портал временно недоступен. Повторите загрузку позже.',
        default => 'Портал не ответил на запрос списка сотрудников.',
    };
    if ($status > 0 && $kind === 'failed') {
        $text .= ' Ответ портала: HTTP ' . $status;
        if ($code !== '') {
            $text .= ', код ' . $code;
        }
        $text .= ' (подробности — в журнале приложения).';
    }
    return $text;
}

/**
 * Разбор ответа прокси: {success:true, data:[...]} либо ошибка.
 * Возвращает ['ok','users','kind','error','received'].
 */
function b24_users_parse(array $payload, int $status): array
{
    $failed = $status >= 400
        || (array_key_exists('success', $payload) && $payload['success'] === false)
        || (array_key_exists('ok', $payload) && $payload['ok'] === false);

    if ($failed) {
        $kind = b24_failure_kind($status, $payload);
        $human = (string)(is_array($payload['error'] ?? null) ? ($payload['error']['userMessage'] ?? '') : '');
        return [
            'ok' => false,
            'users' => [],
            'kind' => $kind,
            'error' => $human !== '' ? $human : b24_failure_message($kind, $status, b24_error_code($payload)),
            'received' => 0,
        ];
    }

    $rows = [];
    foreach ([
        $payload['data'] ?? null,
        $payload['data']['items'] ?? null,
        $payload['result'] ?? null,
    ] as $candidate) {
        if (is_array($candidate)) {
            $rows = array_values(array_filter($candidate, 'is_array'));
            if ($rows) {
                break;
            }
        }
    }

    $users = [];
    foreach ($rows as $row) {
        $id = (int)($row['id'] ?? $row['ID'] ?? 0);
        if ($id <= 0) {
            continue;
        }
        $last = trim((string)($row['lastName'] ?? $row['LAST_NAME'] ?? ''));
        $first = trim((string)($row['name'] ?? $row['NAME'] ?? ''));
        $users[] = [
            'id'       => $id,
            'name'     => trim($last . ' ' . $first),
            'email'    => trim((string)($row['EMAIL'] ?? $row['email'] ?? '')),
            'position' => trim((string)($row['workPosition'] ?? $row['WORK_POSITION'] ?? $row['position'] ?? '')),
            'active'   => (bool)($row['active'] ?? $row['ACTIVE'] ?? true),
        ];
    }

    return ['ok' => true, 'users' => $users, 'kind' => '', 'error' => '', 'received' => count($rows)];
}

/**
 * Активные сотрудники портала.
 *
 * На собственном хостинге список читается напрямую через входящий вебхук
 * портала (user.get). На платформе VibeCode — через её прокси /users/search.
 * Возвращает ['ok' => bool, 'users' => [...], 'error' => string, 'kind' => string].
 */
function b24_users_fetch(): array
{
    if (function_exists('b24_crm_config')) {
        $cfg = b24_crm_config();
        if (trim((string)($cfg['webhook'] ?? '')) !== '') {
            return b24_users_fetch_rest();
        }
    }
    return b24_users_fetch_proxy();
}

/**
 * Список сотрудников через входящий вебхук портала: POST user.get
 * с постраничностью start. Строки приводим к форме прокси и разбираем
 * общим парсером.
 */
function b24_users_fetch_rest(): array
{
    $users = [];
    $seen = [];
    $start = 0;
    $page = 50;
    $guard = 40;

    while ($guard-- > 0) {
        $r = b24_call('user.get', [
            'FILTER' => ['ACTIVE' => 'Y'],
            'SELECT' => ['ID', 'NAME', 'LAST_NAME', 'EMAIL', 'WORK_POSITION', 'ACTIVE'],
            'start'  => $start,
        ], 60);
        if (!$r['ok']) {
            $kind = match ($r['error']) {
                'INVALID_TOKEN', 'EXPIRED'             => 'denied',
                'INSUFFICIENT_SCOPE'                   => 'scope_denied',
                'QUERY_LIMIT_EXCEEDED'                 => 'rate_limited',
                'network', 'bad_json'                  => 'portal_error',
                default                                => 'failed',
            };
            return ['ok' => false, 'users' => [], 'kind' => $kind,
                'error' => b24_failure_message($kind) . ' ' . $r['error_description']];
        }
        $rows = is_array($r['result']) ? $r['result'] : [];
        $mapped = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $active = $row['ACTIVE'] ?? 'Y';
            $mapped[] = [
                'id'           => (int)($row['ID'] ?? 0),
                'name'         => (string)($row['NAME'] ?? ''),
                'lastName'     => (string)($row['LAST_NAME'] ?? ''),
                'email'        => (string)($row['EMAIL'] ?? ''),
                'workPosition' => (string)($row['WORK_POSITION'] ?? ''),
                'active'       => $active === true || $active === 'Y' || $active === '1' || $active === 1,
            ];
        }
        $parsed = b24_users_parse(['success' => true, 'result' => $mapped], 200);
        foreach ($parsed['users'] as $user) {
            if (isset($seen[$user['id']])) {
                continue;
            }
            $seen[$user['id']] = true;
            $users[] = $user;
        }
        if (count($rows) < $page) {
            break;
        }
        $start += $page;
    }

    if (!$users) {
        return ['ok' => false, 'users' => [], 'kind' => 'empty', 'error' => 'Портал не вернул ни одного активного сотрудника.'];
    }
    return ['ok' => true, 'users' => $users, 'kind' => '', 'error' => ''];
}

/**
 * Сотрудники через прокси платформы (только внутри VibeCode).
 */
function b24_users_fetch_proxy(): array
{
    $cfg = b24_env();
    if ($cfg['key'] === '' || $cfg['base'] === '') {
        return ['ok' => false, 'users' => [], 'kind' => 'no_key', 'error' => b24_failure_message('no_key')];
    }

    $users = [];
    $seen = [];
    $start = 0;
    $page = 50;
    $guard = 40; // не больше 2000 сотрудников за одну загрузку
    $retried = false;

    while ($guard-- > 0) {
        $body = json_encode([
            'filter' => ['active' => true],
            'select' => ['id', 'name', 'lastName', 'email'],
            'offset' => $start,
            'limit'  => $page,
        ], JSON_UNESCAPED_UNICODE);

        $resp = http_request('POST', $cfg['base'] . '/users/search', [
            'X-Api-Key: ' . $cfg['key'],
            'Accept: application/json',
        ], $body, 180);

        if (!empty($resp['error'])) {
            app_log('b24 users request failed', ['error' => $resp['error']]);
            error_log('[b24-users] network error: ' . (string)$resp['error']);
            return ['ok' => false, 'users' => [], 'kind' => 'network', 'error' => 'Портал не ответил. Повторите загрузку позже.'];
        }

        $status = (int)$resp['status'];
        if (in_array($status, [429, 502, 503, 504], true) && !$retried) {
            $retried = true;
            sleep(2);
            continue;
        }

        $payload = json_decode((string)$resp['body'], true);
        if (!is_array($payload)) {
            app_log('b24 users bad json', ['status' => $resp['status'], 'body' => substr((string)$resp['body'], 0, 300)]);
            error_log('[b24-users] bad json status=' . $status . ' body=' . substr((string)$resp['body'], 0, 200));
            return ['ok' => false, 'users' => [], 'kind' => 'failed', 'error' => 'Портал вернул неожиданный ответ.'];
        }

        $parsed = b24_users_parse($payload, $status);
        if (!$parsed['ok']) {
            app_log('b24 users refused', [
                'status' => $status,
                'kind'   => $parsed['kind'],
                'code'   => b24_error_code($payload),
                'message' => b24_error_text($payload),
                'body'   => substr((string)$resp['body'], 0, 300),
            ]);
            error_log('[b24-users] refused status=' . $status
                . ' code=' . b24_error_code($payload)
                . ' kind=' . $parsed['kind']
                . ' body=' . substr((string)$resp['body'], 0, 200));
            return ['ok' => false, 'users' => [], 'kind' => $parsed['kind'], 'error' => $parsed['error']];
        }

        foreach ($parsed['users'] as $user) {
            if (isset($seen[$user['id']])) {
                continue;
            }
            $seen[$user['id']] = true;
            $users[] = $user;
        }

        if ($parsed['received'] < $page) {
            break;
        }
        $start += $page;
    }

    if (!$users) {
        return ['ok' => false, 'users' => [], 'kind' => 'empty', 'error' => 'Портал не вернул ни одного активного сотрудника.'];
    }
    return ['ok' => true, 'users' => $users, 'kind' => '', 'error' => ''];
}

/**
 * Перенос сотрудников в локальную таблицу staff.
 * Существующие записи не меняют роль и не теряют локальный вход.
 *
 * Возвращает ['ok','created','updated','total','error'].
 */
function b24_sync_staff(string $defaultRole = 'FRONTDESK'): array
{
    $roles = $GLOBALS['APP_CONFIG']['roles'] ?? [];
    if (!isset($roles[$defaultRole])) {
        $defaultRole = 'FRONTDESK';
    }
    $res = b24_users_fetch();
    if (!$res['ok']) {
        return ['ok' => false, 'created' => 0, 'updated' => 0, 'total' => 0, 'error' => $res['error'], 'kind' => $res['kind']];
    }

    $pdo = db();
    $created = 0;
    $updated = 0;
    $now = date('Y-m-d H:i:s');
    foreach ($res['users'] as $user) {
        $stmt = $pdo->prepare('SELECT id FROM staff WHERE vibe_user_id = ?');
        $stmt->execute([$user['id']]);
        $existing = $stmt->fetchColumn();
        if ($existing !== false) {
            $pdo->prepare('UPDATE staff SET name = ?, email = ?, position = ?, b24_imported_at = ? WHERE id = ?')
                ->execute([
                    mb_substr($user['name'] !== '' ? $user['name'] : 'Сотрудник #' . $user['id'], 0, 120),
                    mb_substr($user['email'], 0, 120),
                    mb_substr($user['position'], 0, 160),
                    $now,
                    (int)$existing,
                ]);
            $updated++;
            continue;
        }
        $pdo->prepare('INSERT INTO staff (vibe_user_id, name, email, position, role, active, b24_imported_at)
            VALUES (?,?,?,?,?,1,?)')
            ->execute([
                $user['id'],
                mb_substr($user['name'] !== '' ? $user['name'] : 'Сотрудник #' . $user['id'], 0, 120),
                mb_substr($user['email'], 0, 120),
                mb_substr($user['position'], 0, 160),
                $defaultRole,
                $now,
            ]);
        $created++;
    }

    setting_set('b24_staff_synced_at', $now);
    return ['ok' => true, 'created' => $created, 'updated' => $updated, 'total' => count($res['users']), 'error' => '', 'kind' => ''];
}
