<?php
declare(strict_types=1);

/**
 * Журнал изменений: справочник, настройки, брони, сотрудники, вход.
 * Событие пишется из обработчика действия, а не из модели данных,
 * чтобы в записи всегда был автор.
 */

function audit_scopes(): array
{
    return [
        'auth'             => 'Вход',
        'company'          => 'Юрлица',
        'bank_account'     => 'Счета',
        'payment_method'   => 'Способы оплаты',
        'location'         => 'Локации',
        'direction'        => 'Направления',
        'season'           => 'Сезоны',
        'setting'          => 'Настройки',
        'role_permissions' => 'Права ролей',
        'staff'            => 'Сотрудники',
        'booking'          => 'Брони',
        'integration'      => 'Интеграции',
    ];
}

function audit_actions(): array
{
    return [
        'login'      => 'Вход',
        'create'     => 'Создание',
        'update'     => 'Изменение',
        'delete'     => 'Удаление',
        'deactivate' => 'Отключение',
        'purge'      => 'Очистка',
    ];
}

function audit_scope_label(string $scope): string
{
    return audit_scopes()[$scope] ?? $scope;
}

/** Кто видит журнал: владелец и разработчик. Управляющий — позже, по своему юрлицу. */
function audit_can_view(): bool
{
    return is_owner() || user_role() === 'DEV';
}

function audit_action_label(string $action): string
{
    return audit_actions()[$action] ?? $action;
}

/** Значение для журнала: обрезаем до 2000 символов, массивы — в JSON. */
function audit_value($value): ?string
{
    if ($value === null) {
        return null;
    }
    if (is_bool($value)) {
        return $value ? 'да' : 'нет';
    }
    if (is_array($value) || is_object($value)) {
        $text = json_encode($value, JSON_UNESCAPED_UNICODE);
        $value = $text === false ? '' : $text;
    }
    $text = (string)$value;
    if (mb_strlen($text) > 2000) {
        $text = mb_substr($text, 0, 1997) . '...';
    }
    return $text;
}

/**
 * Запись события. Никогда не роняет запрос: сбой журнала только логируется.
 *
 * Обязательные поля: scope, action. Остальное — по смыслу события.
 */
function audit_write(array $event): void
{
    try {
        $user = current_user() ?? [];
        $actorId = $event['actor_id'] ?? ($user['id'] ?? 0);
        $stmt = db()->prepare(
            'INSERT INTO audit_log
                (created_at, actor_id, actor_name, actor_role, scope, entity_id, action, field, old_value, new_value, payload, ip)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $stmt->execute([
            now(),
            (int)$actorId > 0 ? (int)$actorId : null,
            audit_value($event['actor_name'] ?? ($user['name'] ?? '')) ?? '',
            audit_value($event['actor_role'] ?? ($user['role'] ?? '')) ?? '',
            (string)($event['scope'] ?? ''),
            isset($event['entity_id']) && $event['entity_id'] !== null ? (int)$event['entity_id'] : null,
            (string)($event['action'] ?? ''),
            isset($event['field']) ? (string)$event['field'] : null,
            audit_value($event['old_value'] ?? null),
            audit_value($event['new_value'] ?? null),
            isset($event['payload']) ? audit_value($event['payload']) : null,
            audit_value($event['ip'] ?? client_ip()) ?? '',
        ]);
    } catch (Throwable $e) {
        app_log('audit write failed', ['error' => $e->getMessage(), 'scope' => $event['scope'] ?? '']);
    }
}

/**
 * Вход фиксируем всегда — включая владельца: это единственное событие,
 * которое пишется и для него.
 */
function audit_login_once(array $user, string $via): void
{
    if (!empty($user['anonymous']) || (int)($user['id'] ?? 0) <= 0) {
        return;
    }
    $uid = (int)$user['id'];
    if ((int)($_SESSION['audit_login_uid'] ?? 0) === $uid) {
        return;
    }
    audit_write([
        'scope'     => 'auth',
        'action'    => 'login',
        'entity_id' => $uid,
        'payload'   => ['via' => $via],
    ]);
    $_SESSION['audit_login_uid'] = $uid;
}

/**
 * Выборка журнала. Границы периода: from — начало дня, to — день после
 * последнего (исключающая граница), чтобы последний день не терялся.
 */
function audit_query(array $filters): array
{
    $from = valid_date($filters['from'] ?? null) ?? date('Y-m-d', strtotime('-6 days'));
    $to   = valid_date($filters['to'] ?? null) ?? date('Y-m-d');
    if ($to < $from) {
        [$from, $to] = [$to, $from];
    }
    $fromAt = $from . ' 00:00:00';
    $toAt   = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';

    $where = ['created_at >= ?', 'created_at < ?'];
    $args = [$fromAt, $toAt];

    $scope = (string)($filters['scope'] ?? '');
    if ($scope !== '' && isset(audit_scopes()[$scope])) {
        $where[] = 'scope = ?';
        $args[] = $scope;
    }
    $action = (string)($filters['action'] ?? '');
    if ($action !== '' && isset(audit_actions()[$action])) {
        $where[] = 'action = ?';
        $args[] = $action;
    }
    $actor = (int)($filters['actor_id'] ?? 0);
    if ($actor > 0) {
        $where[] = 'actor_id = ?';
        $args[] = $actor;
    }

    $sql = 'FROM audit_log WHERE ' . implode(' AND ', $where);
    $stmt = db()->prepare('SELECT COUNT(*) ' . $sql);
    $stmt->execute($args);
    $total = (int)$stmt->fetchColumn();

    $limit = max(1, min(200, (int)($filters['limit'] ?? 100)));
    $offset = max(0, (int)($filters['offset'] ?? 0));

    $stmt = db()->prepare(
        'SELECT * ' . $sql . ' ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . $offset
    );
    $stmt->execute($args);

    return [
        'rows'   => $stmt->fetchAll(PDO::FETCH_ASSOC),
        'total'  => $total,
        'from'   => $from,
        'to'     => $to,
        'limit'  => $limit,
        'offset' => $offset,
    ];
}

/** Сколько записей попадёт под очистку периода — показываем до подтверждения. */
function audit_count_range(string $from, string $to): int
{
    $fromAt = $from . ' 00:00:00';
    $toAt   = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
    $stmt = db()->prepare('SELECT COUNT(*) FROM audit_log WHERE created_at >= ? AND created_at < ?');
    $stmt->execute([$fromAt, $toAt]);
    return (int)$stmt->fetchColumn();
}

/** Очистка периода. Вызывается только после проверки прав владельца. */
function audit_purge_range(string $from, string $to): int
{
    $fromAt = $from . ' 00:00:00';
    $toAt   = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
    $stmt = db()->prepare('DELETE FROM audit_log WHERE created_at >= ? AND created_at < ?');
    $stmt->execute([$fromAt, $toAt]);
    return $stmt->rowCount();
}
