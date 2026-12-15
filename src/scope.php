<?php
declare(strict_types=1);

/**
 * Ограничение данных направлениями сотрудника.
 *
 * Направления назначаются вручную в карточке сотрудника. Сотрудник видит
 * только свои направления: бизнесы изолированы друг от друга. Полный обзор —
 * только у роли «Разработчик».
 */

/**
 * Полный обзор без ограничений: разработчик и владелец приложения.
 * Остальные роли (включая управляющего) видят только назначенные направления.
 */
function scope_bypass(): bool
{
    return user_role() === 'DEV' || is_owner();
}

/**
 * $refresh сбрасывает кэш: нужно тестам и сценариям, где назначения меняются
 * в пределах одного запроса.
 */
function user_direction_ids(bool $refresh = false): ?array
{
    static $cache = [];
    if ($refresh) {
        $cache = [];
    }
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
    // Разработчик и владелец видят все направления, остальные — только назначенные.
    if (scope_bypass()) {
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

/**
 * Направление номера: по нему определяется локация брони.
 */
function room_direction_id(int $roomId): int
{
    static $cache = [];
    if ($roomId <= 0) {
        return 0;
    }
    if (!array_key_exists($roomId, $cache)) {
        $stmt = db()->prepare('SELECT direction_id FROM rooms WHERE id = ?');
        $stmt->execute([$roomId]);
        $cache[$roomId] = (int)($stmt->fetchColumn() ?: 0);
    }
    return $cache[$roomId];
}

/**
 * Номер принадлежит доступной сотруднику локации.
 */
function room_in_scope(int $roomId): bool
{
    $scope = user_direction_ids();
    if ($scope === null) {
        return true;
    }
    $dir = room_direction_id($roomId);
    return $dir > 0 && in_array($dir, $scope, true);
}

/**
 * Бронь относится к локации, доступной сотруднику.
 * Пустой scope означает «ничего не назначено» — тогда не видно ни одной брони.
 */
function booking_in_scope(array $booking): bool
{
    $scope = user_direction_ids();
    if ($scope === null) {
        return true;
    }
    $dir = (int)($booking['direction_id'] ?? 0);
    if ($dir <= 0) {
        $dir = room_direction_id((int)($booking['room_id'] ?? 0));
    }
    return $dir > 0 && in_array($dir, $scope, true);
}

/**
 * Оставить только видимые сотруднику номера.
 */
function rooms_in_scope(array $rooms): array
{
    $scope = user_direction_ids();
    if ($scope === null) {
        return $rooms;
    }
    return array_values(array_filter(
        $rooms,
        static fn(array $r): bool => in_array((int)($r['direction_id'] ?? 0), $scope, true)
    ));
}

/**
 * Брони гостя, которые сотруднику разрешено видеть.
 */
function guest_bookings_in_scope(int $guestId): array
{
    $rows = guest_bookings($guestId);
    $scope = user_direction_ids();
    if ($scope === null) {
        return $rows;
    }
    return array_values(array_filter(
        $rows,
        static fn(array $b): bool => in_array((int)($b['direction_id'] ?? 0), $scope, true)
            || booking_in_scope($b)
    ));
}

/**
 * Группа видна, только если все её брони — из доступных локаций.
 * Пустая группа локации не имеет и ничьих данных не раскрывает.
 */
function group_in_scope(int $groupId): bool
{
    if (user_direction_ids() === null) {
        return true;
    }
    foreach (group_items($groupId) as $item) {
        if (!room_in_scope((int)($item['room_id'] ?? 0))) {
            return false;
        }
    }
    return true;
}

/**
 * Отказ в доступе: 403 и понятная страница вместо 404.
 */
function deny_scope(string $message = 'Данные относятся к другой локации — они недоступны вашему профилю.'): never
{
    http_response_code(403);
    view('denied', ['message' => $message], 'plain');
    exit;
}

/**
 * Бронь для страницы: 404, если её нет, и 403, если она из чужой локации.
 */
function booking_guard(int $id): array
{
    $booking = booking_get($id);
    if (!$booking) {
        http_response_code(404);
        view('notfound', [], 'plain');
        exit;
    }
    if (!booking_in_scope($booking)) {
        deny_scope();
    }
    return $booking;
}

/**
 * Бронь для действия: при отказе — сообщение и возврат, без выполнения операции.
 */
function booking_guard_action(int $id): ?array
{
    $booking = booking_get($id);
    if (!$booking) {
        flash('error', 'Бронь не найдена.');
        redirect('/bookings');
    }
    if (!booking_in_scope($booking)) {
        flash('error', 'Бронь относится к другой локации — действие отклонено.');
        redirect('/bookings');
    }
    return $booking;
}

/**
 * Группа для действия: при отказе — сообщение и возврат к списку групп.
 */
function group_guard_action(int $groupId): void
{
    if (!group_get($groupId)) {
        flash('error', 'Группа не найдена.');
        redirect('/groups');
    }
    if (!group_in_scope($groupId)) {
        flash('error', 'Группа относится к другой локации — действие отклонено.');
        redirect('/groups');
    }
}
