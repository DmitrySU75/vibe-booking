<?php
declare(strict_types=1);

/**
 * Многоуровневые настройки: общие → локация → направление.
 *
 * Интеграции (почта, 1С, платежи, Roistat, API, встройка, уведомления)
 * живут ТОЛЬКО на локации и не наследуются: пусто — функция выключена.
 * Правила наследуются: направление → локация → общие → значение по умолчанию.
 */

function setting_scopes(): array
{
    return ['global' => 'Общие', 'location' => 'Локация', 'direction' => 'Направление'];
}

/** Ключи, которые не наследуются и существуют только в локации. */
function setting_integration_keys(): array
{
    return ['mail', 'one_c', 'payment_providers', 'roistat', 'embed', 'api_keys', 'notify'];
}

function setting_is_integration(string $key): bool
{
    return in_array($key, setting_integration_keys(), true);
}

function setting_value_at(string $scopeType, int $scopeId, string $key): ?string
{
    $stmt = db()->prepare('SELECT value FROM setting_values WHERE scope_type = ? AND scope_id = ? AND `key` = ?');
    $stmt->execute([$scopeType, $scopeId, $key]);
    $value = $stmt->fetchColumn();
    return $value === false ? null : (string)$value;
}

function setting_set_at(string $scopeType, int $scopeId, string $key, string $value): void
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT id, value FROM setting_values WHERE scope_type = ? AND scope_id = ? AND `key` = ?');
    $stmt->execute([$scopeType, $scopeId, $key]);
    $row = $stmt->fetch();
    if ($row) {
        if ((string)$row['value'] === $value) {
            return;
        }
        $pdo->prepare('UPDATE setting_values SET value = ?, updated_at = NOW(), updated_by = ? WHERE id = ?')
            ->execute([$value, (int)(current_user()['id'] ?? 0) ?: null, (int)$row['id']]);
        $action = 'update';
    } else {
        $pdo->prepare('INSERT INTO setting_values (scope_type, scope_id, `key`, value, updated_at, updated_by)
            VALUES (?,?,?,?,NOW(),?)')
            ->execute([$scopeType, $scopeId, $key, $value, (int)(current_user()['id'] ?? 0) ?: null]);
        $action = 'create';
    }
    audit_write([
        'scope' => 'setting', 'action' => $action, 'entity_id' => $scopeId > 0 ? $scopeId : null,
        'field' => $key, 'payload' => ['level' => $scopeType],
    ]);
}

function setting_unset_at(string $scopeType, int $scopeId, string $key): void
{
    db()->prepare('DELETE FROM setting_values WHERE scope_type = ? AND scope_id = ? AND `key` = ?')
        ->execute([$scopeType, $scopeId, $key]);
    audit_write([
        'scope' => 'setting', 'action' => 'delete', 'entity_id' => $scopeId > 0 ? $scopeId : null,
        'field' => $key, 'payload' => ['level' => $scopeType],
    ]);
}

/**
 * Действующее значение: настройки направления, затем локации, затем общие,
 * затем значение по умолчанию. Для интеграций промежуточных уровней нет.
 */
function setting_eff(string $key, ?int $locationId = null, ?int $directionId = null, ?string $default = null): array
{
    if (setting_is_integration($key)) {
        if ($locationId === null) {
            return ['value' => null, 'source' => 'none'];
        }
        $value = setting_value_at('location', $locationId, $key);
        return $value === null ? ['value' => null, 'source' => 'none'] : ['value' => $value, 'source' => 'location'];
    }

    if ($directionId !== null) {
        $value = setting_value_at('direction', $directionId, $key);
        if ($value !== null) {
            return ['value' => $value, 'source' => 'direction'];
        }
    }
    if ($locationId !== null) {
        $value = setting_value_at('location', $locationId, $key);
        if ($value !== null) {
            return ['value' => $value, 'source' => 'location'];
        }
    }
    $value = setting_value_at('global', 0, $key);
    if ($value !== null) {
        return ['value' => $value, 'source' => 'global'];
    }
    $legacy = setting_get($key, '');
    if ($legacy !== '') {
        return ['value' => $legacy, 'source' => 'global'];
    }
    return ['value' => $default, 'source' => 'default'];
}

/** Значение интеграции для локации (без наследования). */
function setting_integration(string $key, ?int $locationId): ?string
{
    if ($locationId === null) {
        return null;
    }
    return setting_value_at('location', $locationId, $key);
}

/* ---------- Права ---------- */

function setting_locations_managed(): array
{
    if (user_role() === 'DEV' || is_owner()) {
        return array_map('intval', array_column(db()->query('SELECT id FROM locations ORDER BY sort, id')->fetchAll(), 'id'));
    }
    $uid = (int)(current_user()['id'] ?? 0);
    if ($uid <= 0) {
        return [];
    }
    $stmt = db()->prepare('SELECT DISTINCT d.location_id FROM staff_directions sd
        JOIN directions d ON d.id = sd.direction_id WHERE sd.staff_id = ?');
    $stmt->execute([$uid]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function setting_directions_managed(): array
{
    if (user_role() === 'DEV' || is_owner()) {
        return array_map('intval', array_column(db()->query('SELECT id FROM directions')->fetchAll(), 'id'));
    }
    return user_direction_ids() ?? [];
}

function setting_can_manage(string $scopeType, int $locationId, int $directionId): bool
{
    if (user_role() === 'DEV' || is_owner()) {
        return true;
    }
    if ($scopeType === 'global') {
        return false;
    }
    if ($scopeType === 'location') {
        return in_array($locationId, setting_locations_managed(), true);
    }
    $managed = setting_directions_managed();
    if (in_array($directionId, $managed, true)) {
        return true;
    }
    $stmt = db()->prepare('SELECT location_id FROM directions WHERE id = ?');
    $stmt->execute([$directionId]);
    $loc = (int)$stmt->fetchColumn();
    return $loc > 0 && in_array($loc, setting_locations_managed(), true);
}

/**
 * Перенос текущих глобальных интеграций в каждую локацию.
 * Копируем один раз, дальше локации живут независимо.
 */
function settings_migrate(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $exists = (int)$pdo->query("SELECT COUNT(*) FROM setting_values WHERE scope_type = 'location'")->fetchColumn();
    if ($exists > 0) {
        return;
    }
    $locations = $pdo->query('SELECT id FROM locations')->fetchAll(PDO::FETCH_COLUMN);
    if (!$locations) {
        return;
    }
    $keys = setting_integration_keys();
    $insert = $pdo->prepare('INSERT INTO setting_values (scope_type, scope_id, `key`, value, updated_at)
        VALUES (?,?,?,?,NOW())');
    foreach ($locations as $locationId) {
        foreach ($keys as $key) {
            $legacy = setting_get($key, '');
            if ($legacy === '') {
                continue;
            }
            $insert->execute(['location', (int)$locationId, $key, $legacy]);
        }
    }
    app_log('settings copied to locations', ['locations' => count($locations)]);
}
