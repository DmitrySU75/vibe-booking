<?php
declare(strict_types=1);

/**
 * Сотрудники: загрузка из Битрикс24 и назначение направлений.
 * Портал только читается — сотрудникам ничего не отправляется.
 */

function action_staff_import(): void
{
    $role = post('default_role');
    $res = b24_sync_staff($role !== '' ? $role : 'FRONTDESK');
    if (!$res['ok']) {
        flash('error', (string)$res['error']);
    } else {
        flash('success', sprintf(
            'Загружено из Битрикс24: %d, обновлено: %d, всего в портале: %d.',
            $res['created'],
            $res['updated'],
            $res['total']
        ));
    }
    redirect('/staff');
}

function action_staff_directions(): void
{
    $staffId = post_int('staff_id');
    if ($staffId <= 0) {
        flash('error', 'Сотрудник не найден.');
        redirect('/staff');
    }

    $valid = array_map(static fn(array $d): int => (int)$d['id'], directions_all());
    $selected = [];
    foreach ((array)($_POST['direction_ids'] ?? []) as $raw) {
        $id = (int)$raw;
        if ($id > 0 && in_array($id, $valid, true)) {
            $selected[] = $id;
        }
    }
    // «Весь отель»: локация разворачивается в набор своих направлений.
    $validLocations = array_map(static fn(array $l): int => (int)$l['id'], locations_all());
    foreach ((array)($_POST['location_ids'] ?? []) as $raw) {
        $locationId = (int)$raw;
        if ($locationId <= 0 || !in_array($locationId, $validLocations, true)) {
            continue;
        }
        foreach (directions_all($locationId) as $direction) {
            $selected[] = (int)$direction['id'];
        }
    }
    $selected = array_values(array_unique($selected));

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->prepare('DELETE FROM staff_directions WHERE staff_id = ?')->execute([$staffId]);
        $ins = $pdo->prepare('INSERT INTO staff_directions (staff_id, direction_id) VALUES (?,?)');
        foreach ($selected as $directionId) {
            $ins->execute([$staffId, $directionId]);
        }
        $pdo->commit();
        flash('success', $selected
            ? 'Направления сохранены: ' . count($selected) . '.'
            : 'Направления не назначены — сотрудник не видит ни одной локации.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log('staff directions save failed', ['error' => $e->getMessage()]);
        flash('error', 'Не удалось сохранить направления.');
    }
    redirect('/staff');
}

/**
 * Сохранение матрицы прав ролей. Права действуют сразу, без деплоя.
 * У роли «Разработчик» служебные права вернуть нельзя (см. permission_locked).
 */
function action_permissions_save(): void
{
    if (post('reset') === '1') {
        setting_set('role_permissions', '');
        app_log('permissions reset to config', ['by' => (int)(current_user()['id'] ?? 0)]);
        flash('success', 'Права возвращены к значениям из конфига.');
        redirect('/staff');
    }

    $roles = array_keys($GLOBALS['APP_CONFIG']['roles'] ?? []);
    $catalog = array_keys($GLOBALS['APP_CONFIG']['permission_catalog'] ?? []);
    $posted = $_POST['perm'] ?? [];
    $posted = is_array($posted) ? $posted : [];

    $saved = [];
    foreach ($roles as $role) {
        $chosen = [];
        foreach ((array)($posted[$role] ?? []) as $perm) {
            if (is_string($perm) && in_array($perm, $catalog, true)) {
                $chosen[] = $perm;
            }
        }
        foreach (($GLOBALS['APP_CONFIG']['permission_locked'][$role] ?? []) as $locked) {
            if (!in_array($locked, $chosen, true)) {
                $chosen[] = $locked;
            }
        }
        $saved[$role] = array_values(array_unique($chosen));
    }

    setting_set('role_permissions', (string)json_encode($saved, JSON_UNESCAPED_UNICODE));
    app_log('permissions changed', [
        'by'    => (int)(current_user()['id'] ?? 0),
        'roles' => $saved,
    ]);
    flash('success', 'Права ролей сохранены. Изменения действуют сразу.');
    redirect('/staff');
}

/**
 * Самовосстановление роли Разработчик — только для учётной записи владельца.
 */
function action_recover_dev(): void
{
    if (!is_owner()) {
        http_response_code(403);
        flash('error', 'Восстановление роли доступно только владельцу приложения.');
        redirect('/');
    }

    $gw = gateway_user();
    $vibeId = (int)($gw['vibe_id'] ?? 0);
    $pdo = db();
    $stmt = $pdo->prepare('SELECT id FROM staff WHERE vibe_user_id = ?');
    $stmt->execute([$vibeId]);
    $staffId = $stmt->fetchColumn();

    if ($staffId === false) {
        $pdo->prepare('INSERT INTO staff (vibe_user_id, name, role, active) VALUES (?,?,?,1)')
            ->execute([$vibeId, (string)($gw['name'] ?? ('Сотрудник #' . $vibeId)), 'DEV']);
    } else {
        $pdo->prepare("UPDATE staff SET role = 'DEV', active = 1 WHERE id = ?")->execute([(int)$staffId]);
    }

    app_log('dev role recovered', ['vibe_user_id' => $vibeId]);
    flash('success', 'Роль «Разработчик» возвращена вашей учётной записи.');
    redirect('/staff');
}
