<?php
declare(strict_types=1);

/**
 * Ограничение данных направлениями сотрудника.
 *
 * Направления назначаются вручную в карточке сотрудника. Сотрудник видит
 * только свои направления: бизнесы изолированы друг от друга. Полный обзор —
 * только у роли «Разработчик».
 */

function user_direction_ids(): ?array
{
    static $cache = [];
    $user = current_user();
    $staffId = (int)($user['id'] ?? 0);
    if ($staffId <= 0) {
        return null;
    }
    if (array_key_exists($staffId, $cache)) {
        return $cache[$staffId];
    }
    $stmt = db()->prepare('SELECT direction_id FROM staff_directions WHERE staff_id = ? ORDER BY direction_id');
    $stmt->execute([$staffId]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    // Разработчик видит все направления, остальные — только назначенные.
    if (user_role() === 'DEV') {
        return $cache[$staffId] = null;
    }
    return $cache[$staffId] = array_values(array_unique($ids));
}

function user_location_ids(): ?array
{
    $dirs = user_direction_ids();
    if ($dirs === null) {
        return null;
    }
    if ($dirs === []) {
        return [];
    }
    $in = implode(',', array_fill(0, count($dirs), '?'));
    $stmt = db()->prepare('SELECT DISTINCT location_id FROM directions WHERE id IN (' . $in . ')');
    $stmt->execute($dirs);
    return array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
}

/**
 * Направления, доступные сотруднику, с учётом выбранного фильтра.
 * Возвращает null, когда ограничения нет.
 */
function scope_directions(?int $requested = null): ?array
{
    $allowed = user_direction_ids();
    if ($allowed === null) {
        return $requested !== null ? [$requested] : null;
    }
    if ($allowed === []) {
        return [];
    }
    if ($requested !== null && in_array($requested, $allowed, true)) {
        return [$requested];
    }
    return $allowed;
}

/**
 * Список направлений для селектов: только доступные сотруднику.
 */
function directions_available(?int $locationId = null): array
{
    $list = directions_all($locationId);
    $allowed = user_direction_ids();
    if ($allowed === null) {
        return $list;
    }
    return array_values(array_filter($list, static fn(array $d): bool => in_array((int)$d['id'], $allowed, true)));
}

function locations_available(): array
{
    $list = locations_all();
    $allowed = user_location_ids();
    if ($allowed === null) {
        return $list;
    }
    return array_values(array_filter($list, static fn(array $l): bool => in_array((int)$l['id'], $allowed, true)));
}

/**
 * Проверка: можно ли сотруднику работать с этим направлением.
 */
function can_touch_direction(int $directionId): bool
{
    $allowed = user_direction_ids();
    return $allowed === null || in_array($directionId, $allowed, true);
}

/**
 * Можно ли сотруднику менять данные этой локации.
 * null от user_location_ids() — ограничений нет (Разработчик, владелец).
 */
function can_touch_location(int $locationId): bool
{
    if (user_role() === 'DEV' || is_owner()) {
        return true;
    }
    $allowed = user_location_ids();
    if ($allowed === null) {
        return true;
    }
    return in_array($locationId, $allowed, true);
}

/**
 * Направления, чей номерной фонд доступен сотруднику: пересечение
 * назначенных направлений и направлений его юрлиц. null — ограничений нет
 * (Разработчик и владелец).
 */
function rooms_scope_direction_ids(): ?array
{
    if (user_role() === 'DEV' || is_owner()) {
        return null;
    }
    $dirs = user_direction_ids() ?? [];
    $companies = user_company_ids();
    if ($companies === []) {
        return [];
    }
    $in = implode(',', array_map('intval', $companies));
    $stmt = db()->query('SELECT d.id FROM directions d
        JOIN locations l ON l.id = d.location_id
        WHERE l.company_id IN (' . $in . ')');
    $byCompany = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    return array_values(array_intersect($dirs, $byCompany));
}

/**
 * Можно ли сотруднику менять номер/тип: только в направлениях своего юрлица.
 */
function can_touch_room_direction(int $directionId): bool
{
    $allowed = rooms_scope_direction_ids();
    return $allowed === null || in_array($directionId, $allowed, true);
}
