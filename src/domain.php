<?php
declare(strict_types=1);

/* ---------- Справочники ---------- */

function objects_all(bool $onlyActive = false): array
{
    $sql = 'SELECT o.*, l.name AS location_name, c.name AS company_name
        FROM objects o
        LEFT JOIN locations l ON l.id = o.location_id
        LEFT JOIN companies c ON c.id = l.company_id'
        . ($onlyActive ? ' WHERE o.active = 1' : '') . ' ORDER BY o.id';
    return db()->query($sql)->fetchAll();
}

/**
 * Настройки объекта размещения для номера: время заезда/выезда по умолчанию,
 * валюта, режим оплаты, турналог. Источник — effective-настройка object_profile.
 */
function object_profile_for_room(int $roomId): array
{
    $stmt = db()->prepare('SELECT t.object_id, o.location_id, r.direction_id,
            d.kind AS direction_kind, d.checkin_time AS dir_checkin, d.checkout_time AS dir_checkout
        FROM rooms r
        JOIN room_types t ON t.id = r.room_type_id
        LEFT JOIN objects o ON o.id = t.object_id
        LEFT JOIN directions d ON d.id = r.direction_id
        WHERE r.id = ?');
    $stmt->execute([$roomId]);
    $row = $stmt->fetch();
    if (!$row) {
        return [];
    }

    $locationId = (int)($row['location_id'] ?? 0) ?: null;
    $directionId = (int)($row['direction_id'] ?? 0) ?: null;
    $eff = setting_eff('object_profile', $locationId, $directionId);
    $data = json_decode((string)($eff['value'] ?? '{}'), true);
    $data = is_array($data) ? $data : [];
    // Время заезда/выезда суточного направления важнее умолчаний локации.
    if (($row['direction_kind'] ?? '') === 'DAY') {
        if ((string)($row['dir_checkin'] ?? '') !== '') {
            $data['checkin_time'] = (string)$row['dir_checkin'];
        }
        if ((string)($row['dir_checkout'] ?? '') !== '') {
            $data['checkout_time'] = (string)$row['dir_checkout'];
        }
    }
    if (empty($data['checkin_time'])) {
        $data['checkin_time'] = '14:00';
    }
    if (empty($data['checkout_time'])) {
        $data['checkout_time'] = '12:00';
    }
    return $data;
}

/**
 * Туристический налог берётся только из настроек конкретной локации:
 * глобальные и направленченские значения не наследуются, чтобы налог
 * не включался там, где его не задавали.
 */
function tax_config_for_room(int $roomId): array
{
    $off = ['enabled' => false, 'rate' => 0.0];
    if ($roomId <= 0) {
        return $off;
    }
    $stmt = db()->prepare('SELECT o.location_id
        FROM rooms r
        JOIN room_types t ON t.id = r.room_type_id
        LEFT JOIN objects o ON o.id = t.object_id
        WHERE r.id = ?');
    $stmt->execute([$roomId]);
    $locationId = (int)($stmt->fetchColumn() ?: 0);
    return tax_config_for_location($locationId);
}

function tax_config_for_location(int $locationId): array
{
    $off = ['enabled' => false, 'rate' => 0.0];
    if ($locationId <= 0 || !function_exists('setting_value_at')) {
        return $off;
    }
    $raw = setting_value_at('location', $locationId, 'object_profile');
    $data = json_decode((string)($raw ?? '{}'), true);
    $data = is_array($data) ? $data : [];
    $rate = max(0.0, min(100.0, (float)($data['tax_rate'] ?? 0)));
    if (empty($data['tax_enabled']) || $rate <= 0) {
        return $off;
    }
    return ['enabled' => true, 'rate' => $rate];
}

/** Сумма турналога по стоимости проживания; округление до копеек. */
function tax_amount_for(float $total, float $rate): float
{
    if ($total <= 0 || $rate <= 0) {
        return 0.0;
    }
    return round($total * $rate / 100, 2);
}

function object_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM objects WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Сохранение объекта: название, адрес, вместимость, доп. место, площадь.
 */
function object_save(int $id, array $d): int
{
    $params = [
        mb_substr((string)($d['name'] ?? ''), 0, 120),
        mb_substr((string)($d['address'] ?? ''), 0, 255),
        max(0, min(100, (int)($d['capacity_places'] ?? 0))),
        !empty($d['extra_place']) ? 1 : 0,
        max(0, (float)($d['area_m2'] ?? 0)),
        (int)($d['location_id'] ?? 0) > 0 ? (int)$d['location_id'] : null,
        !empty($d['active']) ? 1 : 0,
    ];
    if ($id > 0) {
        $params[] = $id;
        db()->prepare('UPDATE objects SET name=?, address=?, capacity_places=?, extra_place=?, area_m2=?, location_id=?, active=? WHERE id=?')
            ->execute($params);
        return $id;
    }
    db()->prepare('INSERT INTO objects (name, address, capacity_places, extra_place, area_m2, location_id, active)
        VALUES (?,?,?,?,?,?,?)')->execute($params);
    return (int)db()->lastInsertId();
}

/**
 * Профиль объекта размещения локации: строго один на локацию.
 * Создаёт недостающий и подтягивает имя/активность к локации (она — мастер).
 * Возвращает id профиля.
 */
function object_profile_ensure_for_location(int $locationId, string $name, int $active): int
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT id FROM objects WHERE location_id = ? ORDER BY id LIMIT 1');
    $stmt->execute([$locationId]);
    $id = $stmt->fetchColumn();
    if ($id !== false) {
        $pdo->prepare('UPDATE objects SET name = ?, active = ? WHERE id = ?')
            ->execute([$name, $active, (int)$id]);
        return (int)$id;
    }
    $pdo->prepare('INSERT INTO objects (name, address, capacity_places, extra_place, area_m2, location_id, active)
        VALUES (?,?,2,0,0,?,?)')->execute([$name, '', $locationId, $active]);
    return (int)$pdo->lastInsertId();
}

/** Физические поля профиля: адрес, вместимость, доп. место, площадь. */
function object_profile_update(int $id, array $d): void
{
    db()->prepare('UPDATE objects SET address = ?, capacity_places = ?, extra_place = ?, area_m2 = ? WHERE id = ?')
        ->execute([
            mb_substr((string)($d['address'] ?? ''), 0, 255),
            max(0, min(100, (int)($d['capacity_places'] ?? 0))),
            !empty($d['extra_place']) ? 1 : 0,
            max(0, (float)($d['area_m2'] ?? 0)),
            $id,
        ]);
}

/**
 * Бронь, у которой дата выезда уже прошла, не может оставаться «Заселен»
 * или «Подтверждён» — закрываем её выездом.
 */
function booking_autoclose(): int
{
    $today = date('Y-m-d');
    $roomStmt = db()->prepare("SELECT DISTINCT room_id FROM bookings
        WHERE status IN ('CHECKIN', 'CONFIRMED') AND date_out < ? AND room_id > 0");
    $roomStmt->execute([$today]);
    $roomIds = array_map('intval', $roomStmt->fetchAll(PDO::FETCH_COLUMN));

    $stmt = db()->prepare("UPDATE bookings SET status = 'CHECKOUT'
        WHERE status IN ('CHECKIN', 'CONFIRMED') AND date_out < ?");
    $stmt->execute([$today]);
    $closed = $stmt->rowCount();
    foreach ($roomIds as $rid) {
        room_mark_dirty($rid);
    }
    return $closed;
}

function room_types_all(bool $onlyActive = false): array
{
    $sql = 'SELECT t.*, o.name AS object_name FROM room_types t JOIN objects o ON o.id = t.object_id'
        . ($onlyActive ? ' WHERE t.active = 1' : '') . ' ORDER BY t.sort, t.id';
    return db()->query($sql)->fetchAll();
}

/**
 * Подпись расположения номера: «этаж 3 · корпус А».
 * Раньше этаж и корпус были одним полем, поэтому пустые части опускаем.
 */
function room_place_label(array $room): string
{
    $floor = trim((string)($room['floor'] ?? ''));
    $building = trim((string)($room['building'] ?? ''));
    $parts = [];
    if ($floor !== '') {
        $parts[] = 'этаж ' . $floor;
    }
    if ($building !== '') {
        $parts[] = 'корпус ' . $building;
    }
    return implode(' · ', $parts);
}

/**
 * Переместить строку списка выше или ниже соседа, перенумеровав порядок.
 * Таблица и колонка группы — только из белого списка, чтобы имя таблицы
 * не могло попасть в SQL из запроса.
 */
function sort_move_row(string $entity, int $id, string $dir): bool
{
    $map = [
        'room_types' => ['table' => 'room_types', 'group' => 'object_id'],
        'rooms'      => ['table' => 'rooms', 'group' => 'room_type_id'],
    ];
    if (!isset($map[$entity]) || $id <= 0 || !in_array($dir, ['up', 'down'], true)) {
        return false;
    }
    $table = $map[$entity]['table'];
    $group = $map[$entity]['group'];

    $row = db()->prepare("SELECT id, $group AS grp FROM $table WHERE id = ?");
    $row->execute([$id]);
    $item = $row->fetch();
    if (!$item) {
        return false;
    }

    $stmt = db()->prepare("SELECT id FROM $table WHERE $group = ? ORDER BY sort, id");
    $stmt->execute([(int)$item['grp']]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $index = array_search($id, $ids, true);
    if ($index === false) {
        return false;
    }
    $target = $dir === 'up' ? $index - 1 : $index + 1;
    if ($target < 0 || $target >= count($ids)) {
        return false;
    }

    [$ids[$index], $ids[$target]] = [$ids[$target], $ids[$index]];
    $upd = db()->prepare("UPDATE $table SET sort = ? WHERE id = ?");
    foreach ($ids as $position => $rowId) {
        $upd->execute([($position + 1) * 10, $rowId]);
    }
    return true;
}

/**
 * Сортировка строк списка по выбранному столбцу: заголовки таблиц кликабельны.
 * Без параметра сохраняется ручной порядок (поле sort), заданный стрелками/номером.
 *
 * @param array<string, callable|string> $map ключ столбца => поле строки или функция значения
 */
function sort_rows_by(array $rows, ?string $key, string $dir, array $map): array
{
    if ($key === null || $key === '' || !isset($map[$key])) {
        return $rows;
    }
    $desc = $dir === 'desc';
    $getter = $map[$key];
    // Важно: is_callable('sort') истинно из-за встроенной функции sort(), поэтому
    // вычисляемое значение определяем только по замыканию.
    usort($rows, static function (array $a, array $b) use ($getter, $desc): int {
        $va = $getter instanceof Closure ? $getter($a) : ($a[$getter] ?? '');
        $vb = $getter instanceof Closure ? $getter($b) : ($b[$getter] ?? '');
        if (is_numeric($va) && is_numeric($vb)) {
            $cmp = (float)$va <=> (float)$vb;
        } else {
            $cmp = strnatcasecmp((string)$va, (string)$vb);
        }
        return $desc ? -$cmp : $cmp;
    });
    return $rows;
}

function room_type_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM room_types WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Локация номера определяется через объект категории: у номеров
 * направление может быть не задано, а объект есть всегда.
 */
function room_location_map(): array
{
    $rows = db()->query('SELECT r.id, o.location_id
        FROM rooms r
        JOIN room_types t ON t.id = r.room_type_id
        JOIN objects o ON o.id = t.object_id')->fetchAll();
    $map = [];
    foreach ($rows as $row) {
        $map[(int)$row['id']] = (int)($row['location_id'] ?? 0);
    }
    return $map;
}

/**
 * Локации, где требуется анкета каждого гостя (паспортные данные).
 * Энергетик принимает группы и длинные заезды, остальным хватает бронирующего.
 */
function place_requires_guest_details(int $locationId): bool
{
    if ($locationId <= 0) {
        return false;
    }
    $stmt = db()->prepare('SELECT code, name FROM locations WHERE id = ?');
    $stmt->execute([$locationId]);
    $row = $stmt->fetch();
    if (!$row) {
        return false;
    }
    if (strtoupper(trim((string)$row['code'])) === 'ENERGETIK') {
        return true;
    }
    return mb_stripos((string)$row['name'], 'энергетик') !== false;
}

function rooms_all(bool $onlyActive = false, ?int $locationId = null, ?int $directionId = null): array
{
    $where = [];
    $args = [];
    if ($onlyActive) {
        $where[] = "r.status = 'ACTIVE' AND t.active = 1";
    }
    if ($directionId !== null) {
        $where[] = 'r.direction_id = ?';
        $args[] = $directionId;
    }
    if ($locationId !== null) {
        $where[] = 'd.location_id = ?';
        $args[] = $locationId;
    }
    $sql = 'SELECT r.*, t.name AS type_name, t.capacity_adults, t.capacity_extra, t.capacity_children, t.base_price,
                   d.name AS direction_name, d.kind AS direction_kind, l.id AS location_id, l.name AS location_name
            FROM rooms r
            JOIN room_types t ON t.id = r.room_type_id
            LEFT JOIN directions d ON d.id = r.direction_id
            LEFT JOIN locations l ON l.id = d.location_id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY t.sort, r.sort, r.id';
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll();
}

function locations_all(bool $onlyActive = true): array
{
    $sql = 'SELECT * FROM locations' . ($onlyActive ? ' WHERE active = 1' : '') . ' ORDER BY sort, id';
    return db()->query($sql)->fetchAll();
}

/**
 * Список доменов локации — как его храним: через запятую, без схемы, пути и www.
 * «https://www.Energy-Base.ru/book/» → «energy-base.ru».
 */
function location_domains_normalize(string $raw): string
{
    $out = [];
    foreach (preg_split('/[\s,;]+/u', $raw) ?: [] as $part) {
        $host = strtolower(trim($part));
        $host = preg_replace('#^[a-z]+://#', '', $host) ?? $host;
        $host = explode('/', $host)[0];
        $host = explode(':', $host)[0];
        $host = preg_replace('/^www\./', '', $host) ?? $host;
        $host = trim($host, '.');
        if ($host !== '' && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/', $host)) {
            $out[$host] = true;
        }
    }
    return implode(', ', array_keys($out));
}

/** Локация сайта по домену запроса. */
function location_by_host(string $host): ?array
{
    $host = strtolower(trim(explode(':', $host)[0]));
    $host = preg_replace('/^www\./', '', $host) ?? $host;
    if ($host === '') {
        return null;
    }
    foreach (locations_all() as $loc) {
        foreach (explode(',', (string)($loc['domains'] ?? '')) as $domain) {
            if (trim($domain) !== '' && trim($domain) === $host) {
                return $loc;
            }
        }
    }
    return null;
}

/**
 * Локация публичной страницы: домен сайта, затем параметр ?loc=<код или id>.
 * null — ограничения нет (локальная разработка, служебные адреса).
 */
function public_location(): ?array
{
    static $resolved = false;
    static $location = null;
    if ($resolved) {
        return $location;
    }
    $resolved = true;
    $location = location_by_host((string)($_SERVER['HTTP_HOST'] ?? ''));
    if ($location === null) {
        $code = trim((string)q('loc'));
        if ($code !== '') {
            foreach (locations_all() as $row) {
                if ((string)$row['code'] === $code || (string)$row['id'] === $code) {
                    $location = $row;
                    break;
                }
            }
        }
    }
    return $location;
}

function public_location_id(): int
{
    $location = public_location();
    return $location !== null ? (int)$location['id'] : 0;
}

/** Принадлежит ли категория локации (по объекту размещения). */
function type_in_location(int $roomTypeId, int $locationId): bool
{
    if ($locationId <= 0) {
        return true;
    }
    $stmt = db()->prepare('SELECT o.location_id FROM room_types t
        JOIN objects o ON o.id = t.object_id WHERE t.id = ?');
    $stmt->execute([$roomTypeId]);
    return (int)($stmt->fetchColumn() ?: 0) === $locationId;
}

function directions_all(?int $locationId = null, bool $onlyActive = true): array
{
    $where = [];
    $args = [];
    if ($onlyActive) {
        $where[] = 'd.active = 1';
    }
    if ($locationId !== null) {
        $where[] = 'd.location_id = ?';
        $args[] = $locationId;
    }
    $sql = 'SELECT d.*, l.name AS location_name
            FROM directions d JOIN locations l ON l.id = d.location_id'
        . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
        . ' ORDER BY l.sort, d.sort, d.id';
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll();
}

function direction_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT d.*, l.name AS location_name
        FROM directions d JOIN locations l ON l.id = d.location_id WHERE d.id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function direction_seasons(int $directionId): array
{
    $stmt = db()->prepare('SELECT * FROM direction_seasons WHERE direction_id = ? ORDER BY priority, date_from');
    $stmt->execute([$directionId]);
    return $stmt->fetchAll();
}

function attributes_all(): array
{
    return db()->query('SELECT * FROM attributes ORDER BY sort, id')->fetchAll();
}

function room_attributes(int $roomId): array
{
    $stmt = db()->prepare('SELECT a.id, a.name, a.code, a.value_type, a.options, av.value
        FROM attributes a
        LEFT JOIN attribute_values av ON av.attribute_id = a.id AND av.entity = ? AND av.entity_id = ?
        ORDER BY a.sort, a.id');
    $stmt->execute(['room', $roomId]);
    return $stmt->fetchAll();
}

function channels_all(?int $locationId = null): array
{
    $sql = 'SELECT c.*, l.name AS location_name, co.name AS company_name
        FROM channels c
        LEFT JOIN locations l ON l.id = c.location_id
        LEFT JOIN companies co ON co.id = l.company_id';
    if ($locationId !== null) {
        $sql .= ' WHERE c.location_id = ' . (int)$locationId;
    }
    return db()->query($sql . ' ORDER BY c.kind, c.name')->fetchAll();
}

function channel_by_code(string $code): ?array
{
    $stmt = db()->prepare('SELECT * FROM channels WHERE code = ?');
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/* ---------- Цены ---------- */

function date_range(string $from, string $to): array
{
    $out = [];
    $cur = new DateTimeImmutable($from);
    $end = new DateTimeImmutable($to);
    while ($cur < $end) {
        $out[] = $cur->format('Y-m-d');
        $cur = $cur->modify('+1 day');
    }
    return $out;
}

/** Название месяца по-русски: «Декабрь 2026». */
function rates_month_label(DateTimeImmutable $date): string
{
    static $names = [
        1 => 'Январь', 2 => 'Февраль', 3 => 'Март', 4 => 'Апрель',
        5 => 'Май', 6 => 'Июнь', 7 => 'Июль', 8 => 'Август',
        9 => 'Сентябрь', 10 => 'Октябрь', 11 => 'Ноябрь', 12 => 'Декабрь',
    ];
    return $names[(int)$date->format('n')] . ' ' . $date->format('Y');
}

/**
 * Окно календаря цен: какой период показывать и куда ведут стрелки.
 * Форматы: week — понедельник–воскресенье недели якоря, month — месяц якоря,
 * quarter — месяц якоря и два следующих. Неизвестный формат — month,
 * некорректный якорь — сегодняшний день.
 */
function rates_calendar_window(string $view, string $anchor): array
{
    $view = in_array($view, ['week', 'month', 'quarter'], true) ? $view : 'month';

    $anchorDate = null;
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $anchor) === 1) {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $anchor);
        // createFromFormat прощает «2026-02-30» — сверяем обратно написанное.
        if ($parsed instanceof DateTimeImmutable && $parsed->format('Y-m-d') === $anchor) {
            $anchorDate = $parsed;
        }
    }
    if (!$anchorDate) {
        $anchorDate = new DateTimeImmutable('today');
    }

    if ($view === 'week') {
        $from = $anchorDate->modify('monday this week');
        $to = $from->modify('+6 days');
        $prev = $from->modify('-7 days');
        $next = $from->modify('+7 days');
        $label = $from->format('d.m') . ' – ' . $to->format('d.m.Y');
    } elseif ($view === 'month') {
        $from = $anchorDate->modify('first day of this month');
        $to = $from->modify('last day of this month');
        $prev = $from->modify('-1 month');
        $next = $from->modify('+1 month');
        $label = rates_month_label($from);
    } else {
        $from = $anchorDate->modify('first day of this month');
        $to = $from->modify('+2 months')->modify('last day of this month');
        $prev = $from->modify('-3 months');
        $next = $from->modify('+3 months');
        $label = rates_month_label($from) . ' – ' . rates_month_label($to);
    }

    $months = [];
    $cursor = $from->modify('first day of this month');
    while ($cursor <= $to) {
        $months[] = ['key' => $cursor->format('Y-m'), 'label' => rates_month_label($cursor)];
        $cursor = $cursor->modify('+1 month');
    }

    return [
        'view' => $view,
        'from' => $from->format('Y-m-d'),
        'to' => $to->format('Y-m-d'),
        'prev' => $prev->format('Y-m-d'),
        'next' => $next->format('Y-m-d'),
        'label' => $label,
        'months' => $months,
    ];
}

/**
 * Цены на ночи проживания. Приоритет: сезонный тариф категории → общий сезонный
 * тариф → базовая цена (+ наценка выходного дня на пятницу/субботу).
 */
function rates_for_stay(int $roomTypeId, string $dateIn, string $dateOut): array
{
    $type = room_type_get($roomTypeId);
    if (!$type) {
        return [];
    }

    // Локация категории: сезонный период «на все категории» действует только
    // внутри своей локации. Глобальные (без локации) — на все размещения.
    $locStmt = db()->prepare('SELECT o.location_id FROM room_types t
        LEFT JOIN objects o ON o.id = t.object_id WHERE t.id = ?');
    $locStmt->execute([$roomTypeId]);
    $locId = (int)($locStmt->fetchColumn() ?: 0);

    $stmt = db()->prepare('SELECT * FROM rate_periods
        WHERE date_from <= ? AND date_to >= ?
          AND (room_type_id = ?
               OR (room_type_id IS NULL AND (location_id = ? OR location_id IS NULL)))
        ORDER BY priority DESC, (room_type_id IS NULL) ASC, (location_id IS NULL) ASC, id DESC');
    $stmt->execute([$dateOut, $dateIn, $roomTypeId, $locId]);
    $periods = $stmt->fetchAll();

    $base = (float)$type['base_price'];
    // Цена выходных — абсолютная. Так она совпадает с тарифом до копейки и не
    // зависит от округления процентов.
    $weekendPrice = (float)($type['weekend_price'] ?? 0);
    $result = [];

    foreach (date_range($dateIn, $dateOut) as $day) {
        $price = null;
        foreach ($periods as $p) {
            if ($day >= $p['date_from'] && $day <= $p['date_to']) {
                $price = (float)$p['price'];
                break;
            }
        }
        if ($price === null) {
            $price = $base;
            // Выходные — ночи пятницы и субботы. Воскресная ночь считается
            // буднями: как в Lite PMS, где цена задана по каждому дню недели.
            $dow = (int)(new DateTimeImmutable($day))->format('N');
            if (($dow === 5 || $dow === 6) && $weekendPrice > 0) {
                $price = $weekendPrice;
            }
        }
        $result[$day] = $price;
    }

    return $result;
}

function stay_total(int $roomTypeId, string $dateIn, string $dateOut): float
{
    return array_sum(rates_for_stay($roomTypeId, $dateIn, $dateOut));
}

/* ---------- Тарифы и тарифные условия ---------- */

function tariffs_all(?int $locationId = null, bool $onlyActive = false): array
{
    $sql = 'SELECT t.*, l.name AS location_name FROM tariffs t
        LEFT JOIN locations l ON l.id = t.location_id';
    $where = [];
    $args = [];
    if ($locationId !== null) {
        $where[] = 't.location_id = ?';
        $args[] = $locationId;
    }
    if ($onlyActive) {
        $where[] = 't.active = 1';
    }
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY t.is_default DESC, t.sort ASC, t.name ASC';
    $stmt = db()->prepare($sql);
    $stmt->execute($args);
    return $stmt->fetchAll();
}

function tariff_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM tariffs WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Категории тарифа. Пустой список — тариф действует на все категории локации. */
function tariff_type_ids(int $tariffId): array
{
    $stmt = db()->prepare('SELECT room_type_id FROM tariff_room_types WHERE tariff_id = ?');
    $stmt->execute([$tariffId]);
    return array_map('intval', array_column($stmt->fetchAll(), 'room_type_id'));
}

function tariff_conditions_all(int $tariffId, bool $onlyActive = true): array
{
    $stmt = db()->prepare('SELECT * FROM tariff_conditions WHERE tariff_id = ?'
        . ($onlyActive ? ' AND active = 1' : '')
        . ' ORDER BY priority ASC, id ASC');
    $stmt->execute([$tariffId]);
    return $stmt->fetchAll();
}

/** Тариф по умолчанию для категории: свой у категории, иначе тариф локации. */
function tariff_default_for_type(int $roomTypeId): ?array
{
    $stmt = db()->prepare('SELECT o.location_id FROM room_types t
        LEFT JOIN objects o ON o.id = t.object_id WHERE t.id = ?');
    $stmt->execute([$roomTypeId]);
    $locId = (int)($stmt->fetchColumn() ?: 0);

    $candidates = [];
    if ($locId > 0) {
        foreach (tariffs_all($locId, true) as $t) {
            $candidates[] = $t;
        }
    }
    foreach ($candidates as $t) {
        if (!(int)$t['is_default']) {
            continue;
        }
        $types = tariff_type_ids((int)$t['id']);
        if (!$types || in_array($roomTypeId, $types, true)) {
            return $t;
        }
    }
    return null;
}

/** Дни недели из строки «1,2,3» — ISO-номера. */
function tariff_days_set(string $value): array
{
    $out = [];
    foreach (explode(',', $value) as $part) {
        $n = (int)trim($part);
        if ($n >= 1 && $n <= 7) {
            $out[] = $n;
        }
    }
    return $out;
}

/** Дни недели из чекбоксов формы → строка «1,3,5». */
function tariff_days_string(array $values): string
{
    $days = [];
    foreach ($values as $v) {
        $n = (int)$v;
        if ($n >= 1 && $n <= 7) {
            $days[$n] = $n;
        }
    }
    ksort($days);
    return implode(',', $days);
}

/** Названия дней недели для подсказок в интерфейсе. */
function tariff_days_labels(): array
{
    return [1 => 'пн', 2 => 'вт', 3 => 'ср', 4 => 'чт', 5 => 'пт', 6 => 'сб', 7 => 'вс'];
}

/** Типы цены тарифного условия. */
function tariff_price_types(): array
{
    return [
        'PERCENT_BASE' => '% от базовой цены',
        'OFFSET_BASE' => 'Разница с базовой, ₽',
        'PERCENT_PREV' => '% от цены после предыдущего условия',
        'OFFSET_PREV' => 'Разница с предыдущим условием, ₽',
    ];
}

/* ---------- Промокоды ---------- */

function promo_all(bool $onlyActive = false): array
{
    $sql = 'SELECT * FROM promo_codes' . ($onlyActive ? ' WHERE active = 1' : '')
        . ' ORDER BY active DESC, id DESC';
    return db()->query($sql)->fetchAll();
}

function promo_by_code(string $code): ?array
{
    $code = strtoupper(trim($code));
    if ($code === '') {
        return null;
    }
    $stmt = db()->prepare('SELECT * FROM promo_codes WHERE code = ?');
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Проверка промокода и скидка на проживание.
 * Скидка считается только от суммы проживания — услуги и налог не уменьшаются.
 */
function promo_check(string $code, float $stayTotal, string $dateIn, string $dateOut, ?string $bookedOn = null): array
{
    $result = ['ok' => false, 'message' => '', 'promo' => null, 'discount' => 0.0];
    $promo = promo_by_code($code);
    if (!$promo) {
        $result['message'] = 'Промокод не найден.';
        return $result;
    }
    $result['promo'] = $promo;
    if (!(int)$promo['active']) {
        $result['message'] = 'Промокод отключён.';
        return $result;
    }
    $today = $bookedOn ?? date('Y-m-d');
    if ($promo['valid_from'] !== null && $today < $promo['valid_from']) {
        $result['message'] = 'Промокод ещё не действует.';
        return $result;
    }
    if ($promo['valid_to'] !== null && $today > $promo['valid_to']) {
        $result['message'] = 'Срок действия промокода истёк.';
        return $result;
    }
    $limit = (int)$promo['limit_total'];
    if ($limit > 0 && (int)$promo['used'] >= $limit) {
        $result['message'] = 'Лимит использований промокода исчерпан.';
        return $result;
    }
    if ($promo['stay_from'] !== null && $dateOut <= $promo['stay_from']) {
        $result['message'] = 'Промокод не действует на эти даты проживания.';
        return $result;
    }
    if ($promo['stay_to'] !== null && $dateIn > $promo['stay_to']) {
        $result['message'] = 'Промокод не действует на эти даты проживания.';
        return $result;
    }
    $nights = count(date_range($dateIn, $dateOut));
    $minN = (int)$promo['min_nights'];
    if ($minN > 0 && $nights < $minN) {
        $result['message'] = 'Промокод действует от ' . $minN . ' ноч.';
        return $result;
    }
    $maxN = (int)$promo['max_nights'];
    if ($maxN > 0 && $nights > $maxN) {
        $result['message'] = 'Промокод действует до ' . $maxN . ' ноч.';
        return $result;
    }
    $lead = (int)$promo['days_before_arrival'];
    if ($lead > 0) {
        $diff = (int)(new DateTimeImmutable($today))->setTime(0, 0)
            ->diff((new DateTimeImmutable($dateIn))->setTime(0, 0))->format('%r%a');
        if ($diff < $lead) {
            $result['message'] = 'Промокод действует при бронировании не позднее чем за ' . $lead . ' дн.';
            return $result;
        }
    }

    $value = (float)$promo['value'];
    $discount = $promo['discount_type'] === 'AMOUNT'
        ? $value
        : round($stayTotal * $value / 100, 2);
    $discount = round(min($stayTotal, max(0.0, $discount)), 2);
    if ($discount <= 0) {
        $result['message'] = 'Промокод не даёт скидки на эту бронь.';
        return $result;
    }

    $result['ok'] = true;
    $result['discount'] = $discount;
    $result['message'] = 'Скидка ' . money($discount);
    return $result;
}

/** Отметка использования промокода: не больше лимита даже при гонке. */
function promo_consume(int $promoId): bool
{
    $stmt = db()->prepare('UPDATE promo_codes SET used = used + 1
        WHERE id = ? AND (limit_total = 0 OR used < limit_total)');
    $stmt->execute([$promoId]);
    return $stmt->rowCount() > 0;
}

/** Ночные цены тарифа: база категории или сезонные цены тарифа. */
function tariff_night_prices(int $tariffId, int $roomTypeId, string $dateIn, string $dateOut): array
{
    $type = room_type_get($roomTypeId);
    $base = (float)($type['base_price'] ?? 0);
    $weekend = (float)($type['weekend_price'] ?? 0);

    $stmt = db()->prepare('SELECT * FROM tariff_periods
        WHERE tariff_id = ? AND date_from <= ? AND date_to >= ?
          AND (room_type_id = ? OR room_type_id IS NULL)
        ORDER BY priority DESC, (room_type_id IS NULL) ASC, id DESC');
    $stmt->execute([$tariffId, $dateOut, $dateIn, $roomTypeId]);
    $periods = $stmt->fetchAll();

    $prices = [];
    foreach (date_range($dateIn, $dateOut) as $day) {
        $price = null;
        foreach ($periods as $p) {
            if ($day >= $p['date_from'] && $day <= $p['date_to']) {
                $price = (float)$p['price'];
                break;
            }
        }
        if ($price === null) {
            $price = $base;
            $dow = (int)(new DateTimeImmutable($day))->format('N');
            if (($dow === 5 || $dow === 6) && $weekend > 0) {
                $price = $weekend;
            }
        }
        $prices[$day] = $price;
    }
    return $prices;
}

/**
 * Расчёт проживания по тарифу: база ночи, затем подходящие условия по порядку.
 * Возвращает available=false с причиной, если тариф не действует для дат.
 */
function tariff_quote(
    int $tariffId,
    int $roomTypeId,
    string $dateIn,
    string $dateOut,
    int $adults = 2,
    ?string $bookedOn = null
): array {
    $result = ['available' => false, 'reason' => '', 'tariff' => null, 'nights' => [], 'total' => 0.0, 'applied' => []];
    $tariff = tariff_get($tariffId);
    if (!$tariff || !(int)$tariff['active']) {
        $result['reason'] = 'Тариф не найден или отключён.';
        return $result;
    }
    $result['tariff'] = $tariff;
    $types = tariff_type_ids($tariffId);
    if ($types && !in_array($roomTypeId, $types, true)) {
        $result['reason'] = 'Тариф не действует для этой категории.';
        return $result;
    }

    $nightsCount = count(date_range($dateIn, $dateOut));
    if ($nightsCount <= 0) {
        $result['reason'] = 'Даты выезда должны быть позже заезда.';
        return $result;
    }
    $minStay = (int)$tariff['min_stay'];
    if ($minStay > 1 && $nightsCount < $minStay) {
        $result['reason'] = 'Минимум ' . $minStay . ' ноч. по тарифу.';
        return $result;
    }
    $maxStay = (int)$tariff['max_stay'];
    if ($maxStay > 0 && $nightsCount > $maxStay) {
        $result['reason'] = 'Максимум ' . $maxStay . ' ноч. по тарифу.';
        return $result;
    }

    $arriveDays = tariff_days_set((string)$tariff['arrive_days']);
    if ($arriveDays && !in_array((int)(new DateTimeImmutable($dateIn))->format('N'), $arriveDays, true)) {
        $result['reason'] = 'Заезд по тарифу разрешён только в выбранные дни недели.';
        return $result;
    }
    $departDays = tariff_days_set((string)$tariff['depart_days']);
    if ($departDays && !in_array((int)(new DateTimeImmutable($dateOut))->format('N'), $departDays, true)) {
        $result['reason'] = 'Выезд по тарифу разрешён только в выбранные дни недели.';
        return $result;
    }

    $leadDays = (int)$tariff['days_before_arrival'];
    if ($leadDays > 0) {
        $made = new DateTimeImmutable($bookedOn ?? 'today');
        $arrival = new DateTimeImmutable($dateIn);
        $diff = (int)$made->setTime(0, 0)->diff($arrival->setTime(0, 0))->format('%r%a');
        if ($diff < $leadDays) {
            $result['reason'] = 'Тариф действует при бронировании не позднее чем за ' . $leadDays . ' дн. до заезда.';
            return $result;
        }
    }

    $closeStmt = db()->prepare('SELECT * FROM tariff_closures
        WHERE tariff_id = ? AND close_date IN (?, ?)');
    $closeStmt->execute([$tariffId, $dateIn, $dateOut]);
    foreach ($closeStmt->fetchAll() as $c) {
        if ((string)$c['close_date'] === $dateIn && (int)$c['no_checkin']) {
            $result['reason'] = 'На дату заезда тариф закрыт.';
            return $result;
        }
        if ((string)$c['close_date'] === $dateOut && (int)$c['no_checkout']) {
            $result['reason'] = 'На дату выезда тариф закрыт.';
            return $result;
        }
    }

    $basePrices = tariff_night_prices($tariffId, $roomTypeId, $dateIn, $dateOut);
    $prices = $basePrices;
    $arriveDow = (int)(new DateTimeImmutable($dateIn))->format('N');

    foreach (tariff_conditions_all($tariffId) as $cond) {
        if ($cond['room_type_id'] !== null && (int)$cond['room_type_id'] !== $roomTypeId) {
            continue;
        }
        if ($cond['adults'] !== null && (int)$cond['adults'] !== $adults) {
            continue;
        }
        $minN = $cond['min_nights'] !== null ? (int)$cond['min_nights'] : 0;
        if ($minN > 0 && $nightsCount < $minN) {
            continue;
        }
        $maxN = $cond['max_nights'] !== null ? (int)$cond['max_nights'] : 0;
        if ($maxN > 0 && $nightsCount > $maxN) {
            continue;
        }
        $condDays = tariff_days_set((string)$cond['arrive_days']);
        if ($condDays && !in_array($arriveDow, $condDays, true)) {
            continue;
        }
        if ($cond['date_from'] !== null && $cond['date_to'] !== null) {
            // Условие действует, когда проживание пересекается с его периодом.
            if ($dateOut <= $cond['date_from'] || $dateIn > $cond['date_to']) {
                continue;
            }
        }

        $type = (string)$cond['price_type'];
        $value = (float)$cond['value'];
        foreach ($prices as $day => $price) {
            $from = $type === 'PERCENT_BASE' || $type === 'OFFSET_BASE' ? $basePrices[$day] : $price;
            if ($type === 'PERCENT_BASE' || $type === 'PERCENT_PREV') {
                $price = $from * $value / 100;
            } else {
                $price = $from + $value;
            }
            $prices[$day] = round(max(0.0, $price), 2);
        }
        $result['applied'][] = (string)$cond['name'];
    }

    $result['available'] = true;
    $result['nights'] = $prices;
    $result['total'] = round(array_sum($prices), 2);
    return $result;
}

/* ---------- Почасовое бронирование ---------- */

function valid_time(?string $value): ?string
{
    if (!is_string($value) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) {
        return null;
    }
    return $value;
}

function time_to_min(string $value): int
{
    $parts = explode(':', $value);
    return ((int)($parts[0] ?? 0)) * 60 + ((int)($parts[1] ?? 0));
}

function min_to_time(int $minutes): string
{
    $minutes = max(0, min(24 * 60 - 1, $minutes));
    return sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
}

function room_get(int $roomId): ?array
{
    $stmt = db()->prepare('SELECT r.*, t.name AS type_name, t.capacity_adults,
            t.capacity_extra, t.capacity_children, t.base_price, t.active AS type_active
        FROM rooms r JOIN room_types t ON t.id = r.room_type_id WHERE r.id = ?');
    $stmt->execute([$roomId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Состояние уборки номера: CLEAN (готов), DIRTY (грязный после выезда),
 * CLEANING (в уборке), INSPECT (на проверке). Неизвестное значение — CLEAN.
 */
function housekeeping_labels(): array
{
    return [
        'CLEAN'    => 'Готов',
        'DIRTY'    => 'Грязный',
        'CLEANING' => 'В уборке',
        'INSPECT'  => 'На проверке',
    ];
}

function room_set_housekeeping(int $roomId, string $status, ?string $user = null): bool
{
    if (!array_key_exists($status, housekeeping_labels())) {
        return false;
    }
    $stmt = db()->prepare('UPDATE rooms SET housekeeping_status = ?, housekeeping_at = NOW() WHERE id = ?');
    $stmt->execute([$status, $roomId]);
    if ($stmt->rowCount() === 0) {
        return false;
    }
    if (function_exists('audit_write')) {
        audit_write([
            'scope'     => 'room',
            'action'    => 'housekeeping',
            'entity_id' => $roomId,
            'field'     => 'housekeeping_status',
            'new_value' => $status,
        ]);
    }
    if ($user !== null && function_exists('app_log')) {
        app_log('housekeeping set', ['room' => $roomId, 'status' => $status, 'user' => $user]);
    }
    return true;
}

/** Помечает номер грязным, когда гость выехал (CHECKOUT). */
function room_mark_dirty(int $roomId): void
{
    if ($roomId <= 0) {
        return;
    }
    db()->prepare("UPDATE rooms SET housekeeping_status = 'DIRTY', housekeeping_at = NOW()
        WHERE id = ? AND housekeeping_status <> 'DIRTY'")->execute([$roomId]);
}

/**
 * Правила почасовой доступности: дни недели, «только эти даты», «кроме этих дат».
 * Правила уровня номера и уровня категории складываются (должны выполняться все).
 */
function hourly_rules_for(int $roomId, int $roomTypeId): array
{
    $stmt = db()->prepare('SELECT * FROM hourly_rules
        WHERE active = 1 AND (room_id = ? OR (room_id IS NULL AND room_type_id = ?))
        ORDER BY id');
    $stmt->execute([$roomId, $roomTypeId]);
    return $stmt->fetchAll();
}

function hourly_allowed_on(array $room, string $date): bool
{
    $dow = (int)(new DateTimeImmutable($date))->format('N');
    $rules = hourly_rules_for((int)$room['id'], (int)$room['room_type_id']);
    if (!$rules) {
        return true;
    }

    $weekdayRules = [];
    $onlyRules = [];
    foreach ($rules as $rule) {
        $mode = (string)$rule['mode'];
        if ($mode === 'WEEKDAYS') {
            $weekdayRules[] = array_map('intval', array_filter(explode(',', (string)$rule['weekdays'])));
        } elseif ($mode === 'DATES_ONLY') {
            $onlyRules[] = $rule;
        } elseif ($mode === 'DATES_EXCEPT') {
            if (!empty($rule['date_from']) && !empty($rule['date_to'])
                && $date >= $rule['date_from'] && $date <= $rule['date_to']) {
                return false;
            }
        }
    }

    if ($weekdayRules) {
        $match = false;
        foreach ($weekdayRules as $days) {
            if (in_array($dow, $days, true)) {
                $match = true;
                break;
            }
        }
        if (!$match) {
            return false;
        }
    }

    if ($onlyRules) {
        $inside = false;
        foreach ($onlyRules as $rule) {
            if (!empty($rule['date_from']) && !empty($rule['date_to'])
                && $date >= $rule['date_from'] && $date <= $rule['date_to']) {
                $inside = true;
                break;
            }
        }
        if (!$inside) {
            return false;
        }
    }

    return true;
}

/**
 * Цена почасовой брони: блок часов по фиксированной цене, далее — за каждый
 * следующий час; если цена за час не задана, блок масштабируется пропорционально.
 */
function hourly_price(array $room, string $from, string $to): float
{
    $fromMin = time_to_min($from);
    $toMin = time_to_min($to);
    if ($toMin <= $fromMin) {
        return 0.0;
    }
    $blockMin = max(30, ((int)($room['hourly_block_hours'] ?? 2)) * 60);
    $price = (float)($room['hourly_price'] ?? 0);
    if ($price <= 0) {
        $price = round(((float)$room['base_price']) / 2, 2);
    }
    $duration = $toMin - $fromMin;
    if ($duration <= $blockMin) {
        return round($price, 2);
    }
    $nextHour = (float)($room['hourly_price_next'] ?? 0);
    if ($nextHour <= 0) {
        return round($price * ($duration / $blockMin), 2);
    }
    $extraHours = (int)ceil(($duration - $blockMin) / 60);
    return round($price + $extraHours * $nextHour, 2);
}

/**
 * Пересечения для почасовой брони: суточная бронь закрывает весь день,
 * почасовая — только свои часы.
 */
function hourly_conflicts(int $roomId, string $date, string $from, string $to, ?int $excludeId = null, ?string $ignoreHoldCode = null): bool
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM blocks WHERE room_id = ? AND date_from <= ? AND date_to > ?');
    $stmt->execute([$roomId, $date, $date]);
    if ((int)$stmt->fetchColumn() > 0) {
        return true;
    }

    if (holds_conflict_room($roomId, $date, $date, 'HOUR', $from, $to, $ignoreHoldCode)) {
        return true;
    }

    $sql = "SELECT id, kind, time_from, time_to FROM bookings
            WHERE room_id = ? AND status IN ('PENDING','AWAITING','CONFIRMED','CHECKIN')
            AND date_in <= ? AND date_out > ?";
    $params = [$roomId, $date, $date];
    if ($excludeId) {
        $sql .= ' AND id <> ?';
        $params[] = $excludeId;
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);

    $fromMin = time_to_min($from);
    $toMin = time_to_min($to);
    foreach ($stmt->fetchAll() as $row) {
        if (($row['kind'] ?? 'NIGHT') !== 'HOUR') {
            return true;
        }
        $busyFrom = time_to_min((string)$row['time_from']);
        $busyTo = time_to_min((string)$row['time_to']);
        if ($fromMin < $busyTo && $toMin > $busyFrom) {
            return true;
        }
    }
    return false;
}

/**
 * Свободные стартовые слоты почасовой брони на дату.
 */
function hourly_slots(array $room, string $date): array
{
    if ((int)($room['hourly_enabled'] ?? 0) !== 1 || !hourly_allowed_on($room, $date)) {
        return [];
    }
    $fromMin = time_to_min((string)$room['hourly_from']);
    $toMin = time_to_min((string)$room['hourly_to']);
    $step = max(15, (int)($room['hourly_step_min'] ?? 30));
    $blockMin = max(30, ((int)($room['hourly_block_hours'] ?? 2)) * 60);

    $slots = [];
    for ($start = $fromMin; $start + $blockMin <= $toMin; $start += $step) {
        $end = $start + $blockMin;
        if (!hourly_conflicts((int)$room['id'], $date, min_to_time($start), min_to_time($end))) {
            $slots[] = ['from' => min_to_time($start), 'to' => min_to_time($end), 'price' => hourly_price($room, min_to_time($start), min_to_time($end))];
        }
    }
    return $slots;
}

/**
 * Занятые интервалы по номерам на дату — для совместимого API (timegrid.brl).
 */
function timegrid_for(string $date): array
{
    $grid = [];
    foreach (hour_busy_for($date) as $roomId => $items) {
        foreach ($items as $item) {
            $grid[(int)$roomId][] = ['s' => $item['s'], 'e' => $item['e']];
        }
    }
    return $grid;
}

/**
 * Занятость номеров на дату с деталями: время, статус, id брони.
 * Возвращает [room_id => [ ['s','e','status','id'], ... ]].
 */
function hour_busy_for(string $date): array
{
    $stmt = db()->prepare("SELECT id, room_id, kind, status, time_from, time_to FROM bookings
        WHERE status IN ('PENDING','AWAITING','CONFIRMED','CHECKIN') AND date_in <= ? AND date_out > ?");
    $stmt->execute([$date, $date]);
    $grid = [];
    foreach ($stmt->fetchAll() as $row) {
        $roomId = (int)$row['room_id'];
        if (($row['kind'] ?? 'NIGHT') === 'HOUR') {
            $grid[$roomId][] = [
                's' => (string)$row['time_from'],
                'e' => (string)$row['time_to'],
                'status' => (string)$row['status'],
                'id' => (int)$row['id'],
            ];
        } else {
            $grid[$roomId][] = ['s' => '00:00', 'e' => '24:00', 'status' => (string)$row['status'], 'id' => (int)$row['id']];
        }
    }

    $stmt = db()->prepare('SELECT room_id, id FROM blocks WHERE date_from <= ? AND date_to > ?');
    $stmt->execute([$date, $date]);
    foreach ($stmt->fetchAll() as $row) {
        $grid[(int)$row['room_id']][] = ['s' => '00:00', 'e' => '24:00', 'status' => 'BLOCK', 'id' => 0];
    }
    return $grid;
}

/* ---------- Предоплата ---------- */

/**
 * Обязательная предоплата по категории: процент от суммы или фиксированная сумма.
 */
function prepay_for_type(?array $type, float $total): float
{
    if (!$type || (int)($type['prepay_required'] ?? 0) !== 1) {
        return 0.0;
    }
    $value = (float)($type['prepay_value'] ?? 0);
    if ($value <= 0) {
        return 0.0;
    }
    $amount = ((string)($type['prepay_type'] ?? 'PERCENT')) === 'FIXED'
        ? $value
        : round($total * $value / 100, 2);
    return max(0.0, min($amount, $total));
}

/* ---------- Доступность ---------- */

/**
 * Занятые интервалы по номерам за период. Возвращает [room_id => [ [in,out,status,booking_id], ... ]].
 */
function busy_map(string $from, string $to): array
{
    $stmt = db()->prepare("SELECT b.id, b.room_id, b.date_in, b.date_out, b.status, b.total, b.prepaid,
            b.adults, b.children, b.source, g.last_name, g.first_name, g.phone
        FROM bookings b LEFT JOIN guests g ON g.id = b.guest_id
        WHERE b.status IN ('PENDING','AWAITING','CONFIRMED','CHECKIN')
        AND b.date_in < ? AND b.date_out > ?");
    $stmt->execute([$to, $from]);
    $map = [];
    foreach ($stmt->fetchAll() as $row) {
        $map[(int)$row['room_id']][] = $row;
    }

    $stmt = db()->prepare('SELECT room_id, date_from, date_to, reason FROM blocks WHERE date_from < ? AND date_to > ?');
    $stmt->execute([$to, $from]);
    foreach ($stmt->fetchAll() as $row) {
        $map[(int)$row['room_id']][] = [
            'id' => 0,
            'room_id' => $row['room_id'],
            'date_in' => $row['date_from'],
            'date_out' => $row['date_to'],
            'status' => 'BLOCK',
        ];
    }
    return $map;
}

function room_is_free(int $roomId, string $dateIn, string $dateOut, ?int $excludeBookingId = null, ?string $ignoreHoldCode = null): bool
{
    $sql = "SELECT COUNT(*) FROM bookings
        WHERE room_id = ? AND status IN ('PENDING','AWAITING','CONFIRMED','CHECKIN')
        AND date_in < ? AND date_out > ?";
    $params = [$roomId, $dateOut, $dateIn];
    if ($excludeBookingId) {
        $sql .= ' AND id <> ?';
        $params[] = $excludeBookingId;
    }
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    if ((int)$stmt->fetchColumn() > 0) {
        return false;
    }

    $stmt = db()->prepare('SELECT COUNT(*) FROM blocks WHERE room_id = ? AND date_from < ? AND date_to > ?');
    $stmt->execute([$roomId, $dateOut, $dateIn]);
    if ((int)$stmt->fetchColumn() > 0) {
        return false;
    }

    return !holds_conflict_room($roomId, $dateIn, $dateOut, 'NIGHT', '', '', $ignoreHoldCode);
}

/**
 * Свободные номера категории на даты.
 */
function free_rooms_for_type(int $roomTypeId, string $dateIn, string $dateOut): array
{
    $stmt = db()->prepare("SELECT id, name FROM rooms WHERE room_type_id = ? AND status = 'ACTIVE' ORDER BY sort, id");
    $stmt->execute([$roomTypeId]);
    $free = [];
    foreach ($stmt->fetchAll() as $room) {
        if (room_is_free((int)$room['id'], $dateIn, $dateOut)) {
            $free[] = $room;
        }
    }
    return $free;
}

/* ---------- Брони ---------- */

function booking_code(): string
{
    return 'B' . strtoupper(bin2hex(random_bytes(3)));
}

/**
 * Создание брони. Транзакция блокирует строку номера, поэтому двойная
 * продажа одного номера на одни даты невозможна даже при параллельных запросах.
 */
function booking_create(array $data, bool $managed = false): array
{
    $pdo = db();
    $roomId = (int)($data['room_id'] ?? 0);
    $dateIn = valid_date($data['date_in'] ?? null);
    $dateOut = valid_date($data['date_out'] ?? null);

    $kind = ($data['kind'] ?? 'NIGHT') === 'HOUR' ? 'HOUR' : 'NIGHT';
    // Для суточной брони время — пожелание гостя (заезд с / выезд до), на занятость не влияет.
    $timeFrom = valid_time($data['time_from'] ?? null) ?? '';
    $timeTo = valid_time($data['time_to'] ?? null) ?? '';

    if ($kind === 'HOUR') {
        if (!$dateIn || $timeFrom === '' || $timeTo === '' || time_to_min($timeTo) <= time_to_min($timeFrom)) {
            return ['ok' => false, 'error' => 'Укажите дату и корректное время почасовой брони.'];
        }
        // Почасовой слот живёт внутри одного дня, диапазон нужен только для запросов.
        $dateOut = date('Y-m-d', strtotime($dateIn . ' +1 day'));
    }

    if ($roomId <= 0 || !$dateIn || !$dateOut || $dateOut <= $dateIn) {
        return ['ok' => false, 'error' => 'Проверьте номер и даты: выезд должен быть позже заезда.'];
    }

    if (!$managed) {
        $pdo->beginTransaction();
    }
    try {
        $lock = db_is_mysql() ? ' FOR UPDATE' : '';
        $stmt = $pdo->prepare('SELECT r.id, r.room_type_id, t.object_id, t.capacity_adults, t.capacity_extra, t.capacity_children
            FROM rooms r JOIN room_types t ON t.id = r.room_type_id
            WHERE r.id = ? AND r.status = ' . "'ACTIVE'" . $lock);
        $stmt->execute([$roomId]);
        $room = $stmt->fetch();
        if (!$room) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Номер не найден или выведен из эксплуатации.'];
        }
        $roomTypeId = (int)$room['room_type_id'];
        $typeRow = room_type_get($roomTypeId);
        // Почасовая бронь идёт без тарифа; для суточной заполняется ниже.
        $tariffId = null;

        if ($kind === 'HOUR') {
            $roomRow = room_get($roomId) ?? [];
            if ((int)($roomRow['hourly_enabled'] ?? 0) !== 1) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Номер не доступен для почасового бронирования.'];
            }
            if (!hourly_allowed_on($roomRow, $dateIn)) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'На эту дату почасовое бронирование не разрешено.'];
            }
            $openFrom = time_to_min((string)$roomRow['hourly_from']);
            $openTo = time_to_min((string)$roomRow['hourly_to']);
            $needMin = max(30, ((int)$roomRow['hourly_block_hours']) * 60);
            if (time_to_min($timeFrom) < $openFrom || time_to_min($timeTo) > $openTo
                || (time_to_min($timeTo) - time_to_min($timeFrom)) < $needMin) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Время вне окна почасовки или короче минимального блока.'];
            }
            if (hourly_conflicts($roomId, $dateIn, $timeFrom, $timeTo)) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Это время уже занято.'];
            }
            $total = isset($data['total']) && (float)$data['total'] > 0
                ? (float)$data['total']
                : hourly_price($roomRow, $timeFrom, $timeTo);
        } else {
            // allow_overlap — только для исторического импорта: в старой системе
            // на один номер бывают пересекающиеся брони, и терять их нельзя.
            if (!room_is_free($roomId, $dateIn, $dateOut) && empty($data['allow_overlap'])) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Номер занят на выбранные даты.'];
            }
            $requestedTariff = (int)($data['tariff_id'] ?? 0);
            if ($requestedTariff > 0) {
                // Тариф проверяет свои ограничения: дни заезда/выезда, срок, закрытие дат.
                $quote = tariff_quote(
                    $requestedTariff,
                    $roomTypeId,
                    $dateIn,
                    $dateOut,
                    max(1, (int)($data['adults'] ?? 1)),
                    date('Y-m-d')
                );
                if (!$quote['available']) {
                    $pdo->rollBack();
                    return ['ok' => false, 'error' => $quote['reason']];
                }
                $tariffId = $requestedTariff;
                $total = isset($data['total']) && (float)$data['total'] > 0
                    ? (float)$data['total']
                    : $quote['total'];
            } else {
                $total = isset($data['total']) && (float)$data['total'] > 0
                    ? (float)$data['total']
                    : stay_total($roomTypeId, $dateIn, $dateOut);
            }
        }

        // Промокод: скидка только на проживание, услуги и налог не уменьшаются.
        $promoCode = '';
        $discount = 0.0;
        if ($kind === 'NIGHT' && trim((string)($data['promo_code'] ?? '')) !== '') {
            $promo = promo_check(
                (string)$data['promo_code'],
                (float)$total,
                $dateIn,
                $dateOut,
                date('Y-m-d')
            );
            if (!$promo['ok']) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => $promo['message']];
            }
            if (!promo_consume((int)$promo['promo']['id'])) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Лимит использований промокода исчерпан.'];
            }
            $promoCode = (string)$promo['promo']['code'];
            $discount = (float)$promo['discount'];
            $total = round(max(0.0, (float)$total - $discount), 2);
        }
        // Дополнительные места: цена фиксированная, из карточки категории.
        // Скидки, тарифы и сезоны её не касаются — доплата идёт сверх проживания.
        $guestsTotal = max(1, (int)($data['adults'] ?? 1)) + max(0, (int)($data['children'] ?? 0));
        $nightsCount = $kind === 'NIGHT' ? count(date_range($dateIn, $dateOut)) : 0;
        $extraQuote = $nightsCount > 0
            ? stay_extra($typeRow ?: [], $guestsTotal, $nightsCount)
            : ['count' => 0, 'amount' => 0.0];
        $total = round((float)$total + (float)$extraQuote['amount'], 2);
        // Предоплата считается от суммы уже со скидкой.
        $prepay = prepay_for_type($typeRow, (float)$total);
        $status = (string)($data['status'] ?? 'CONFIRMED');
        if ($prepay > 0 && ($data['source'] ?? 'MANUAL') === 'SITE' && $status === 'PENDING') {
            $status = 'AWAITING';
        }
        $prepayDueAt = null;
        if ($prepay > 0 && ($data['source'] ?? 'MANUAL') === 'SITE') {
            $ttl = max(5, (int)setting_get('prepay_ttl_minutes', '60'));
            $prepayDueAt = date('Y-m-d H:i:s', time() + $ttl * 60);
        }

        $code = booking_code();
        $companyRow = company_for_room($roomId);
        $companyId = $companyRow !== null ? (int)$companyRow['id'] : null;
        $methodId = (int)($data['payment_method_id'] ?? 0);
        $bankId = null;
        if ($methodId > 0 && $companyId !== null) {
            $mstmt = $pdo->prepare('SELECT bank_account_id FROM payment_methods WHERE id = ? AND company_id = ?');
            $mstmt->execute([$methodId, $companyId]);
            $bankId = $mstmt->fetchColumn();
            $bankId = $bankId !== false && $bankId !== null ? (int)$bankId : null;
            if ($mstmt->rowCount() === 0) {
                $methodId = 0;
            }
        }
        // Турналог фиксируем в брони: ставка локации может измениться,
        // а сумма за проживание остаётся той, что была при заезде.
        $taxCfg = tax_config_for_room($roomId);
        $taxRate = $taxCfg['enabled'] ? (float)$taxCfg['rate'] : 0.0;
        $taxAmount = tax_amount_for((float)$total, $taxRate);

        $columns = [
            'code', 'group_code', 'group_id', 'object_id', 'room_id', 'room_type_id', 'guest_id',
            'date_in', 'date_out', 'kind', 'time_from', 'time_to', 'adults', 'children',
            'status', 'lodging_total', 'total', 'prepaid', 'prepay_required', 'prepay_due_at',
            'source', 'channel_id', 'external_id', 'roistat_visit', 'comment', 'created_by',
            'company_id', 'payment_method_id', 'bank_account_id',
            'tax_rate', 'tax_amount', 'tariff_id',
            'promo_code', 'discount',
            'extra_count', 'extra_amount',
        ];
        $values = [
            $code,
            (string)($data['group_code'] ?? $code),
            isset($data['group_id']) ? (int)$data['group_id'] : null,
            (int)$room['object_id'],
            $roomId,
            $roomTypeId,
            !empty($data['guest_id']) ? (int)$data['guest_id'] : null,
            $dateIn,
            $dateOut,
            $kind,
            $timeFrom,
            $timeTo,
            max(1, (int)($data['adults'] ?? 1)),
            max(0, (int)($data['children'] ?? 0)),
            $status,
            $total,
            $total,
            0,
            $prepay,
            $prepayDueAt,
            $data['source'] ?? 'MANUAL',
            $data['channel_id'] ?? null,
            $data['external_id'] ?? null,
            mb_substr((string)($data['roistat_visit'] ?? ''), 0, 64),
            $data['comment'] ?? null,
            $data['created_by'] ?? 'Система',
            $companyId,
            $methodId > 0 ? $methodId : null,
            $bankId,
            $taxRate,
            $taxAmount,
            $tariffId,
            $promoCode,
            $discount,
            (int)$extraQuote['count'],
            (float)$extraQuote['amount'],
        ];
        $placeholders = implode(',', array_fill(0, count($values), '?'));
        $stmt = $pdo->prepare('INSERT INTO bookings (' . implode(',', $columns) . ", created_at)
            VALUES ({$placeholders},NOW())");
        $stmt->execute($values);
        $bookingId = (int)$pdo->lastInsertId();
        booking_guests_set($bookingId, array_slice((array)($data['guest_names'] ?? []), 0, 20));
        booking_log($bookingId, (string)($data['created_by'] ?? 'Система'), 'create', [
            'in' => $dateIn, 'out' => $dateOut, 'kind' => $kind,
            'time' => $timeFrom . '-' . $timeTo, 'room' => $roomId, 'total' => $total, 'prepay' => $prepay,
        ]);
        if (!$managed) {
            $pdo->commit();
            outbox_push('booking.created', booking_get($bookingId));
            roistat_push('booking.created', booking_get($bookingId));
        }
        if (function_exists('b24_push')) {
            b24_push('booking_created', booking_get($bookingId));
        }

        return ['ok' => true, 'id' => $bookingId, 'code' => $code];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log('booking_create failed', ['error' => $e->getMessage()]);
        return ['ok' => false, 'error' => 'Не удалось создать бронь. Повторите попытку.'];
    }
}

/** ФИО гостей, введённые при бронировании (публичная форма). */
function booking_guest_names(int $bookingId): array
{
    $stmt = db()->prepare("SELECT name FROM booking_guests
        WHERE booking_id = ? AND name <> '' ORDER BY sort, id");
    $stmt->execute([$bookingId]);
    return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
}

/**
 * Перезаписать список гостей брони.
 * Принимает и строки (только ФИО), и массивы с полями анкеты.
 */
function booking_guests_set(int $bookingId, array $guests): void
{
    $pdo = db();
    $pdo->prepare('DELETE FROM booking_guests WHERE booking_id = ?')->execute([$bookingId]);
    $ins = $pdo->prepare('INSERT INTO booking_guests
        (booking_id, name, last_name, first_name, middle_name, birth_date, phone,
         doc_type, doc_series, doc_number, doc_issued_by, doc_issue_date, country, sort)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $sort = 10;
    foreach ($guests as $guest) {
        if (is_string($guest)) {
            $row = ['name' => $guest];
        } elseif (is_array($guest)) {
            $row = $guest;
        } else {
            continue;
        }
        // ФИО не обрезаем: в поля пишут по нескольку слов.
        $last = mb_substr(trim((string)($row['last_name'] ?? '')), 0, 255);
        $first = mb_substr(trim((string)($row['first_name'] ?? '')), 0, 255);
        $middle = mb_substr(trim((string)($row['middle_name'] ?? '')), 0, 255);
        $name = trim((string)($row['name'] ?? ''));
        if ($name === '') {
            $name = trim($last . ' ' . $first . ' ' . $middle);
        }
        if ($name === '') {
            continue;
        }
        $birth = valid_date($row['birth_date'] ?? null);
        $issue = valid_date($row['doc_issue_date'] ?? null);
        $ins->execute([
            $bookingId,
            mb_substr($name, 0, 255),
            $last,
            $first,
            $middle,
            $birth,
            mb_substr(trim((string)($row['phone'] ?? '')), 0, 32),
            mb_substr(trim((string)($row['doc_type'] ?? '')), 0, 32),
            mb_substr(trim((string)($row['doc_series'] ?? '')), 0, 16),
            mb_substr(trim((string)($row['doc_number'] ?? '')), 0, 32),
            mb_substr(trim((string)($row['doc_issued_by'] ?? '')), 0, 255),
            $issue,
            mb_substr(trim((string)($row['country'] ?? '')), 0, 80),
            $sort,
        ]);
        $sort += 10;
    }
}

/** Полные анкеты гостей брони: паспортные данные для карточки и печати. */
function booking_guests_all(int $bookingId): array
{
    $stmt = db()->prepare('SELECT * FROM booking_guests WHERE booking_id = ? ORDER BY sort, id');
    $stmt->execute([$bookingId]);
    return $stmt->fetchAll();
}

function booking_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT b.*, r.name AS room_name, t.name AS type_name,
            g.last_name, g.first_name, g.middle_name, g.phone, g.email,
            bg.name AS group_name
        FROM bookings b
        JOIN rooms r ON r.id = b.room_id
        JOIN room_types t ON t.id = b.room_type_id
        LEFT JOIN guests g ON g.id = b.guest_id
        LEFT JOIN booking_groups bg ON bg.id = b.group_id
        WHERE b.id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function booking_log(int $bookingId, string $user, string $action, array $payload = []): void
{
    $stmt = db()->prepare('INSERT INTO booking_log (booking_id, user_label, action, payload) VALUES (?,?,?,?)');
    $stmt->execute([$bookingId, $user, $action, json_encode($payload, JSON_UNESCAPED_UNICODE)]);
}

function booking_update(int $id, array $data, string $user): array
{
    $current = booking_get($id);
    if (!$current) {
        return ['ok' => false, 'error' => 'Бронь не найдена.'];
    }

    $roomId = (int)($data['room_id'] ?? $current['room_id']);
    $kind = (string)($current['kind'] ?? 'NIGHT') === 'HOUR' ? 'HOUR' : 'NIGHT';
    $timeFrom = valid_time($data['time_from'] ?? ($current['time_from'] ?? '')) ?? '';
    $timeTo = valid_time($data['time_to'] ?? ($current['time_to'] ?? '')) ?? '';

    $dateIn = valid_date($data['date_in'] ?? $current['date_in']) ?? $current['date_in'];
    $dateOut = valid_date($data['date_out'] ?? $current['date_out']) ?? $current['date_out'];

    if ($kind === 'HOUR') {
        // Почасовая бронь всегда живёт в пределах одного дня.
        $dateOut = date('Y-m-d', strtotime($dateIn . ' +1 day'));
        if ($timeFrom === '' || $timeTo === '' || time_to_min($timeTo) <= time_to_min($timeFrom)) {
            return ['ok' => false, 'error' => 'Укажите корректное время почасовой брони.'];
        }
    } elseif ($dateOut <= $dateIn) {
        return ['ok' => false, 'error' => 'Дата выезда должна быть позже даты заезда.'];
    }

    $pdo = db();
    $pdo->beginTransaction();
    try {
        $lock = db_is_mysql() ? ' FOR UPDATE' : '';
        $pdo->prepare('SELECT id FROM rooms WHERE id = ?' . $lock)->execute([$roomId]);

        if ($kind === 'HOUR') {
            $roomRow = room_get($roomId);
            if (!$roomRow || (int)$roomRow['hourly_enabled'] !== 1) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Номер не доступен для почасового бронирования.'];
            }
            if (hourly_conflicts($roomId, $dateIn, $timeFrom, $timeTo, $id)) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Это время уже занято.'];
            }
        } elseif (!room_is_free($roomId, $dateIn, $dateOut, $id)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Этот номер занят на выбранные даты.'];
        }

        $typeId = (int)$current['room_type_id'];
        if ($roomId !== (int)$current['room_id']) {
            $stmt = $pdo->prepare('SELECT room_type_id FROM rooms WHERE id = ?');
            $stmt->execute([$roomId]);
            $typeId = (int)$stmt->fetchColumn();
        }

        $total = isset($data['total']) && $data['total'] !== ''
            ? (float)$data['total']
            : ($kind === 'HOUR'
                ? hourly_price($roomRow ?? [], $timeFrom, $timeTo)
                : stay_total($typeId, $dateIn, $dateOut));

        // Предоплата пересчитывается вместе с суммой и датами, иначе бронь живёт по старым правилам.
        $type = room_type_get($typeId);
        // $total здесь — стоимость проживания; услуги добавляются к итогу отдельно.
        $lodgingTotal = $total;
        $servicesSum = function_exists('booking_services_total') ? booking_services_total($id) : 0.0;
        $total = round($lodgingTotal + $servicesSum, 2);
        $prepay = prepay_for_type($type, $total);
        $paid = booking_paid($id);
        $status = (string)($data['status'] ?? $current['status']);
        $prepayDueAt = null;
        if ($status === 'AWAITING') {
            if ($prepay > 0 && $paid < $prepay) {
                $ttl = max(5, (int)setting_get('prepay_ttl_minutes', '60'));
                $prepayDueAt = $current['prepay_due_at'] ?: date('Y-m-d H:i:s', time() + $ttl * 60);
            } else {
                $status = 'CONFIRMED';
            }
        }

        $stmt = $pdo->prepare('UPDATE bookings SET room_id = ?, room_type_id = ?, date_in = ?, date_out = ?,
            kind = ?, time_from = ?, time_to = ?, adults = ?, children = ?, lodging_total = ?, total = ?,
            prepay_required = ?, prepay_due_at = ?, comment = ?, status = ?, guest_id = ?, updated_at = NOW()
            WHERE id = ?');
        $stmt->execute([
            $roomId,
            $typeId,
            $dateIn,
            $dateOut,
            $kind,
            $timeFrom,
            $timeTo,
            max(1, (int)($data['adults'] ?? $current['adults'])),
            max(0, (int)($data['children'] ?? $current['children'])),
            $lodgingTotal,
            $total,
            $prepay,
            $prepayDueAt,
            $data['comment'] ?? $current['comment'],
            $status,
            $data['guest_id'] ?? $current['guest_id'],
            $id,
        ]);
        booking_log($id, $user, 'update', $data);
        $pdo->commit();
        outbox_push('booking.updated', booking_get($id));
        if (function_exists('b24_push')) {
            b24_push('booking_updated', booking_get($id));
        }
        if (function_exists('group_recalc_for_booking')) {
            group_recalc_for_booking($id);
        }
        return ['ok' => true];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        app_log('booking_update failed', ['error' => $e->getMessage()]);
        return ['ok' => false, 'error' => 'Не удалось сохранить бронь.'];
    }
}

function booking_cancel(int $id, string $reason, string $user): array
{
    $booking = booking_get($id);
    if (!$booking) {
        return ['ok' => false, 'error' => 'Бронь не найдена.'];
    }
    $stmt = db()->prepare("UPDATE bookings SET status = 'CANCELLED', cancelled_at = NOW(), cancel_reason = ?, updated_at = NOW() WHERE id = ?");
    $stmt->execute([mb_substr($reason, 0, 250), $id]);
    booking_log($id, $user, 'cancel', ['reason' => $reason]);
    outbox_push('booking.cancelled', ['id' => $id, 'code' => $booking['code']]);
    if (function_exists('b24_push')) {
        b24_push('booking_cancelled', booking_get($id));
    }
    if (function_exists('group_recalc_for_booking')) {
        group_recalc_for_booking($id);
    }
    return ['ok' => true];
}

/**
 * Границы периода для режимов списка броней:
 * today — сегодня, week — текущая неделя (понедельник–воскресенье),
 * month — текущий календарный месяц, all — без ограничения (null).
 *
 * @return array{0: string, 1: string}|null
 */
function booking_period_range(string $period, ?string $today = null): ?array
{
    $today = $today !== null && valid_date($today) ? $today : date('Y-m-d');
    $base = new DateTimeImmutable($today);
    switch ($period) {
        case 'today':
            return [$today, $today];
        case 'week':
            $monday = $base->modify('monday this week');
            return [$monday->format('Y-m-d'), $monday->modify('+6 days')->format('Y-m-d')];
        case 'month':
            return [$base->format('Y-m-01'), $base->format('Y-m-t')];
        default:
            return null;
    }
}

function bookings_search(array $filters, int $limit = 200, int $offset = 0): array
{
    [$where, $params] = bookings_where($filters);
    $sql = 'SELECT b.*, r.name AS room_name, t.name AS type_name, g.last_name, g.first_name, g.phone,
            bg.name AS group_name
        FROM bookings b
        JOIN rooms r ON r.id = b.room_id
        JOIN room_types t ON t.id = b.room_type_id
        LEFT JOIN guests g ON g.id = b.guest_id
        LEFT JOIN booking_groups bg ON bg.id = b.group_id
        WHERE 1 = 1' . $where;

    $sortMap = [
        'code'     => 'b.code',
        'guest'    => 'g.last_name',
        'room'     => 'r.name',
        'date_in'  => 'b.date_in',
        'date_out' => 'b.date_out',
        'total'    => 'b.total',
        'status'   => 'b.status',
        'created'  => 'b.created_at',
    ];
    $sortKey = (string)($filters['sort'] ?? '');
    $sort = $sortMap[$sortKey] ?? 'b.date_in';
    $dir = ((string)($filters['dir'] ?? '')) === 'asc' ? 'ASC' : 'DESC';
    $sql .= ' ORDER BY ' . $sort . ' ' . $dir . ', b.id DESC LIMIT '
        . max(1, min(1000, $limit)) . ' OFFSET ' . max(0, $offset);
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Сколько броней попадает под тот же фильтр.
 */
function bookings_count(array $filters): int
{
    [$where, $params] = bookings_where($filters);
    $sql = 'SELECT COUNT(*) FROM bookings b
        JOIN rooms r ON r.id = b.room_id
        JOIN room_types t ON t.id = b.room_type_id
        LEFT JOIN guests g ON g.id = b.guest_id
        WHERE 1 = 1' . $where;
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

/**
 * Сумма по всем броням фильтра (без отменённых) — не только по странице.
 */
function bookings_sum(array $filters): float
{
    [$where, $params] = bookings_where($filters);
    $sql = "SELECT COALESCE(SUM(b.total), 0) FROM bookings b
        JOIN rooms r ON r.id = b.room_id
        JOIN room_types t ON t.id = b.room_type_id
        LEFT JOIN guests g ON g.id = b.guest_id
        WHERE b.status <> 'CANCELLED'" . $where;
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return (float)$stmt->fetchColumn();
}

/**
 * Условие фильтра броней: даты, статус, поиск, направление, локация, права.
 * @return array{0:string, 1:array<int,mixed>}
 */
function bookings_where(array $filters): array
{
    $sql = '';
    $params = [];

    // Тип события: заезд, выезд или проживание в периоде.
    // Без периода фильтр раньше ничего не отсекал и выглядел неработающим.
    // Теперь период по умолчанию — сегодня: заезды и выезды за сегодня,
    // проживание — кто живёт сегодня.
    $event = (string)($filters['event'] ?? '');
    // Точку отсчёта можно передать явно — так фильтр периода детерминирован
    // и не зависит от календаря на машине разработчика.
    $today = (string)($filters['today'] ?? '');
    if ($today === '') {
        $today = date('Y-m-d');
    }
    $from = (string)($filters['from'] ?? '');
    $to = (string)($filters['to'] ?? '');
    $period = (string)($filters['period'] ?? '');
    // Ручные даты важнее режима периода: если они заданы, режим не применяем.
    if ($from !== '' || $to !== '') {
        $period = '';
    }
    $allTime = $period === 'all';
    if (!$allTime && $period !== '') {
        $range = booking_period_range($period, $today);
        if ($range !== null) {
            [$from, $to] = $range;
        }
    }

    if ($allTime) {
        // Режим «Все брони»: по датам не ограничиваем.
    } elseif ($event === 'arrival' || $event === 'departure') {
        if ($from === '') {
            $from = $today;
        }
        if ($to === '') {
            $to = $from;
        }
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $column = $event === 'arrival' ? 'b.date_in' : 'b.date_out';
        $sql .= " AND $column >= ? AND $column <= ?";
        $params[] = $from;
        $params[] = $to;
    } else {
        $from = $from !== '' ? $from : $today;
        $to = $to !== '' ? $to : $from;
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        $sql .= ' AND b.date_out > ? AND b.date_in <= ?';
        $params[] = $from;
        $params[] = $to;
    }
    if (!empty($filters['status'])) {
        $sql .= ' AND b.status = ?';
        $params[] = $filters['status'];
    }
    if (!empty($filters['q'])) {
        $sql .= ' AND (b.code LIKE ? OR g.last_name LIKE ? OR g.phone LIKE ? OR r.name LIKE ?)';
        $like = '%' . $filters['q'] . '%';
        array_push($params, $like, $like, $like, $like);
    }
    if (!empty($filters['direction'])) {
        $sql .= ' AND r.direction_id = ?';
        $params[] = (int)$filters['direction'];
    }
    if (!empty($filters['location'])) {
        $sql .= ' AND r.direction_id IN (SELECT id FROM directions WHERE location_id = ?)';
        $params[] = (int)$filters['location'];
    }
    if (!empty($filters['scope']) && is_array($filters['scope'])) {
        $scopeIds = $filters['scope'] ?: [0];
        $in = implode(',', array_fill(0, count($scopeIds), '?'));
        $sql .= ' AND r.direction_id IN (' . $in . ')';
        foreach ($scopeIds as $dirId) {
            $params[] = (int)$dirId;
        }
    }

    return [$sql, $params];
}

/* ---------- Гости ---------- */

function guests_search(string $q = '', int $limit = 100, ?int $locationId = null, int $offset = 0): array
{
    [$scope, $params] = guests_scope($q, $locationId);
    $limit = max(1, min(1000, $limit));
    $offset = max(0, $offset);
    $sql = 'SELECT * FROM guests g WHERE 1=1' . $scope . ' ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . $offset;
    $stmt = db()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/**
 * Сколько гостей попадает под поиск и фильтр локации.
 */
function guests_count(string $q = '', ?int $locationId = null): int
{
    [$scope, $params] = guests_scope($q, $locationId);
    $stmt = db()->prepare('SELECT COUNT(*) FROM guests g WHERE 1=1' . $scope);
    $stmt->execute($params);
    return (int)$stmt->fetchColumn();
}

/**
 * Ручное объединение клиентов: брони и группы переносятся на основную
 * карточку, пустые поля основной дополняются, остальные удаляются.
 * Перед изменением данных обязательно делается полный бэкап.
 */
function guest_merge(int $keepId, array $ids, string $user): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
    if (count($ids) < 2) {
        return ['ok' => false, 'error' => 'Для объединения нужно выбрать хотя бы две карточки.'];
    }
    if (!in_array($keepId, $ids, true)) {
        return ['ok' => false, 'error' => 'Основная карточка должна входить в выбранные.'];
    }

    $guests = [];
    foreach ($ids as $id) {
        $guest = guest_get($id);
        if (!$guest) {
            return ['ok' => false, 'error' => 'Карточка #' . $id . ' не найдена.'];
        }
        $guests[$id] = $guest;
    }
    $others = array_values(array_diff($ids, [$keepId]));

    // Бэкап до любых изменений: без него слияние не начинаем.
    if (!function_exists('backup_create')) {
        return ['ok' => false, 'error' => 'Модуль резервного копирования не подключён — объединение отменено.'];
    }
    $backup = backup_create();
    if (empty($backup['ok'])) {
        return [
            'ok' => false,
            'error' => 'Не удалось создать резервную копию, объединение отменено: '
                . (string)($backup['error'] ?? 'неизвестная ошибка'),
        ];
    }

    // Пустые поля основной карточки заполняем из остальных.
    $fields = ['last_name', 'first_name', 'middle_name', 'phone', 'email', 'country', 'note'];
    $fill = [];
    foreach ($fields as $field) {
        if (trim((string)($guests[$keepId][$field] ?? '')) !== '') {
            continue;
        }
        foreach ($others as $id) {
            $value = trim((string)($guests[$id][$field] ?? ''));
            if ($value !== '') {
                $fill[$field] = $value;
                break;
            }
        }
    }

    $in = implode(',', array_map('intval', $others));
    $movedBookings = (int)db()->exec("UPDATE bookings SET guest_id = $keepId, updated_at = NOW() WHERE guest_id IN ($in)");
    $movedGroups = (int)db()->exec("UPDATE booking_groups SET guest_id = $keepId, updated_at = NOW() WHERE guest_id IN ($in)");

    if ($fill) {
        $set = [];
        $params = [];
        foreach ($fill as $field => $value) {
            $set[] = $field . ' = ?';
            $params[] = $value;
        }
        $params[] = $keepId;
        db()->prepare('UPDATE guests SET ' . implode(', ', $set) . ', updated_at = NOW() WHERE id = ?')
            ->execute($params);
    }

    $removed = (int)db()->exec("DELETE FROM guests WHERE id IN ($in)");

    if (function_exists('audit_log')) {
        audit_log('guest.merge', 'guest', $keepId, [
            'kept' => $keepId,
            'merged' => $others,
            'moved_bookings' => $movedBookings,
            'moved_groups' => $movedGroups,
            'filled' => array_keys($fill),
            'backup' => (string)($backup['name'] ?? ''),
        ], $user);
    }

    return [
        'ok' => true,
        'kept' => $keepId,
        'removed' => $removed,
        'moved_bookings' => $movedBookings,
        'moved_groups' => $movedGroups,
        'filled' => array_keys($fill),
        'backup' => (string)($backup['name'] ?? ''),
        'backup_size' => (int)($backup['size'] ?? 0),
    ];
}

/**
 * Условие видимости гостей: поиск, локация, права сотрудника.
 * @return array{0:string, 1:array<int,string>}
 */
function guests_scope(string $q, ?int $locationId): array
{
    $scope = '';
    $params = [];
    if ($locationId !== null) {
        $scope = ' AND EXISTS (SELECT 1 FROM bookings b JOIN rooms r ON r.id = b.room_id
            JOIN directions d ON d.id = r.direction_id WHERE b.guest_id = g.id AND d.location_id = ' . (int)$locationId . ')';
    }
    if (function_exists('user_direction_ids')) {
        $allowed = user_direction_ids();
        if ($allowed !== null) {
            $ids = implode(',', array_map('intval', $allowed ?: [0]));
            $scope .= ' AND EXISTS (SELECT 1 FROM bookings b2 JOIN rooms r2 ON r2.id = b2.room_id
                WHERE b2.guest_id = g.id AND r2.direction_id IN (' . $ids . '))';
        }
    }
    if ($q !== '') {
        $like = '%' . $q . '%';
        $scope .= ' AND (g.last_name LIKE ? OR g.first_name LIKE ? OR g.phone LIKE ? OR g.email LIKE ?)';
        $params = [$like, $like, $like, $like];
    }
    return [$scope, $params];
}

/**
 * Успешные брони гостей: сколько раз бронировал и сколько оплачено.
 *
 * Успешная — любая бронь, кроме отменённой и неявки. Оплата — платежи со статусом PAID.
 *
 * @param int[] $guestIds
 * @return array<int, array{stays: int, paid: float}>
 */
/**
 * Места категории: основные и дополнительные — это разные вещи.
 * capacity_adults — основные места, capacity_extra — дополнительные, capacity_children — детские.
 *
 * @return array{main:int, extra:int, children:int, guests:int}
 */
function room_type_places(array $type): array
{
    $main = max(1, (int)($type['capacity_adults'] ?? 1));
    $extra = max(0, (int)($type['capacity_extra'] ?? 0));
    $children = max(0, (int)($type['capacity_children'] ?? 0));
    return [
        'main'     => $main,
        'extra'    => $extra,
        'children' => $children,
        'guests'   => $main + $extra,
    ];
}

/** Подпись вместимости: «6+1» — шесть основных и одно дополнительное. */
function capacity_label(array $type): string
{
    $p = room_type_places($type);
    return (string)$p['main'] . ($p['extra'] > 0 ? '+' . $p['extra'] : '');
}

/**
 * Основные места из названия категории: «6-и местный глэмп дом» → 6,
 * «4-местный номер» → 4. Нет числа в названии — 0.
 */
function capacity_main_from_name(string $name): int
{
    if (preg_match('/(\d+)\s*[-–]?\s*(?:[их]\s+)?местн/u', $name, $m)) {
        return max(1, (int)$m[1]);
    }
    return 0;
}

/**
 * План разделения слипшихся мест: основные из названия, остаток — дополнительные.
 * null — делить нечего (числа в названии нет или мест уже поровну).
 *
 * @return array{main:int, extra:int}|null
 */
function capacity_split_plan(string $name, int $adults, int $extra): ?array
{
    $main = capacity_main_from_name($name);
    if ($main < 1 || $adults <= $main) {
        return null;
    }
    return ['main' => $main, 'extra' => max(0, $extra) + ($adults - $main)];
}

/**
 * Дополнительные места в брони: каждое место занимает один гость сверх основных.
 * Цена берётся из карточки категории и не зависит от тарифов и сезонов.
 *
 * @return array{count:int, price:float, nights:int, amount:float}
 */
function stay_extra(array $type, int $guests, int $nights): array
{
    $places = room_type_places($type);
    $price = max(0.0, (float)($type['extra_price'] ?? 0));
    $nights = max(0, $nights);
    $count = min($places['extra'], max(0, $guests - $places['main']));
    $amount = round($count * $price * $nights, 2);
    return ['count' => $count, 'price' => $price, 'nights' => $nights, 'amount' => $amount];
}

function guest_booking_stats(array $guestIds): array
{
    $ids = [];
    foreach ($guestIds as $id) {
        $id = (int)$id;
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    if ($ids === []) {
        return [];
    }
    $in = implode(',', array_values($ids));
    $sql = "SELECT b.guest_id,
                   COUNT(*) AS stays,
                   COALESCE(SUM(COALESCE((SELECT SUM(p.amount) FROM payments p
                        WHERE p.booking_id = b.id AND p.status = 'PAID'), 0)), 0) AS paid
            FROM bookings b
            WHERE b.guest_id IN ($in)
              AND b.status NOT IN ('CANCELLED', 'NOSHOW')
            GROUP BY b.guest_id";
    $out = [];
    foreach (db()->query($sql)->fetchAll() as $row) {
        $out[(int)$row['guest_id']] = [
            'stays' => (int)$row['stays'],
            'paid' => (float)$row['paid'],
        ];
    }
    return $out;
}

function guest_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM guests WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Телефон в 10 цифрах без кода страны: «+7 (912) 044-74-44» → 9120447444.
 * Возвращает '' если распознать номер нельзя.
 */
function phone_digits(string $raw): string
{
    // В поле иногда вписано два номера подряд — берём первый.
    if (preg_match('/(?:\+?7|8)?[\s\-\(\)]*\d{3}[\s\-\(\)]*\d{3}[\s\-\(\)]*\d{2}[\s\-\(\)]*\d{2}/', $raw, $m)) {
        $raw = $m[0];
    }
    $digits = (string)preg_replace('/\D+/', '', $raw);
    if ($digits === '') {
        return '';
    }
    if (strlen($digits) === 11 && ($digits[0] === '7' || $digits[0] === '8')) {
        return substr($digits, 1);
    }
    if (strlen($digits) === 10) {
        return $digits;
    }
    // Лишние цифры вокруг номера: мобильный всегда начинается с 9.
    if (strlen($digits) > 11) {
        $tail = substr($digits, -10);
        if ($tail[0] === '9') {
            return $tail;
        }
    }
    return '';
}

/**
 * Единый вид телефона: +7 (912) 044-74-44. Нераспознанное — как ввели.
 */
function phone_format(string $raw): string
{
    $digits = phone_digits($raw);
    if ($digits === '') {
        return trim($raw);
    }
    return '+7 (' . substr($digits, 0, 3) . ') ' . substr($digits, 3, 3)
        . '-' . substr($digits, 6, 2) . '-' . substr($digits, 8, 2);
}

/**
 * Ключ поиска гостя: ФИО в нижнем регистре + 10 цифр телефона.
 * Без телефона ключа нет — такие карточки не склеиваются автоматически.
 */
function guest_name_phone_key(string $lastName, string $firstName, string $middleName, string $phone): ?string
{
    $digits = phone_digits($phone);
    if ($digits === '') {
        return null;
    }
    $norm = static function (string $value): string {
        return mb_strtolower(preg_replace('/\s+/u', ' ', trim($value)) ?? '');
    };
    return $norm($lastName) . '|' . $norm($firstName) . '|' . $norm($middleName) . '|' . $digits;
}

/**
 * Индекс гостей по ФИО+телефону. Строится один раз за запрос.
 */
/**
 * Похоже ли имя гостя на название организации, а не на человека.
 * Нужно для склейки дублей без телефона: «Федерация Профсоюзов», ООО «Ромашка».
 */
function guest_is_organization_name(string ...$parts): bool
{
    $name = trim(implode(' ', array_filter($parts, static fn($v): bool => trim((string)$v) !== '')));
    if ($name === '') {
        return false;
    }
    $lower = mb_strtolower($name);
    $markers = [
        'индивидуальный предприниматель', 'федерац', 'профсоюз', 'компани', 'организац',
        'учрежден', 'министерств', 'департамент', 'администрац', 'ассоциац', 'союз', 'партия',
        'фонд ', 'фонд', 'гостиниц', 'отель', 'санатори', 'турфирм', 'турагент', 'предприят',
    ];
    foreach ($markers as $marker) {
        if (mb_strpos($lower, $marker) !== false) {
            return true;
        }
    }
    // Короткие аббревиатуры — только отдельными словами, иначе поймаем
    // «Ипполитов» (ИП) или «Иванович» (АНО).
    if (preg_match('/(^|\s)(ип|ао|пао|зао|оао|ооо|азо|нко|ано|фгбу|фгау|гбу|мбу|гку)(\s|$)/u', $lower)) {
        return true;
    }
    // Название в кавычках — почти всегда организация.
    if (preg_match('/[«"„]/u', $name)) {
        return true;
    }
    return false;
}

function guest_name_phone_index(?string $addKey = null, ?int $addId = null, bool $reset = false): array
{
    static $index = null;
    if ($index === null || $reset) {
        $index = [];
        foreach (db()->query('SELECT id, last_name, first_name, middle_name, phone FROM guests')->fetchAll() as $row) {
            $key = guest_name_phone_key(
                (string)$row['last_name'],
                (string)$row['first_name'],
                (string)$row['middle_name'],
                (string)$row['phone']
            );
            if ($key === null || isset($index[$key])) {
                continue;
            }
            $index[$key] = (int)$row['id'];
        }
    }
    if ($addKey !== null && $addId !== null) {
        $index[$addKey] = $addId;
    }
    return $index;
}

/**
 * Поиск существующего гостя строго по ФИО + телефону.
 */
function guest_find_by_name_phone(string $lastName, string $firstName, string $middleName, string $phone): ?int
{
    $key = guest_name_phone_key($lastName, $firstName, $middleName, $phone);
    if ($key === null) {
        return null;
    }
    $index = guest_name_phone_index();
    return $index[$key] ?? null;
}

function guest_save(?int $id, array $data): int
{
    $fields = [
            'last_name'   => mb_substr(trim((string)($data['last_name'] ?? '')), 0, 255),
            'first_name'  => mb_substr(trim((string)($data['first_name'] ?? '')), 0, 255),
            'middle_name' => mb_substr(trim((string)($data['middle_name'] ?? '')), 0, 255),
        'phone'       => mb_substr(phone_format((string)($data['phone'] ?? '')), 0, 32),
        'email'       => mb_substr(trim((string)($data['email'] ?? '')), 0, 120),
        'country'     => mb_substr(trim((string)($data['country'] ?? '')), 0, 80),
        'note'        => mb_substr(trim((string)($data['note'] ?? '')), 0, 2000),
    ];
    if ($fields['email'] !== '' && !filter_var($fields['email'], FILTER_VALIDATE_EMAIL)) {
        $fields['email'] = '';
    }

    if ($id) {
        db()->prepare('UPDATE guests SET last_name=?, first_name=?, middle_name=?, phone=?, email=?, country=?, note=?, updated_at=NOW() WHERE id=?')
            ->execute([...array_values($fields), $id]);
        return $id;
    }
    // Один и тот же человек не должен заводиться дважды: ищем по ФИО + телефону.
    $existing = guest_find_by_name_phone(
        $fields['last_name'],
        $fields['first_name'],
        $fields['middle_name'],
        $fields['phone']
    );
    if ($existing !== null) {
        return $existing;
    }
    db()->prepare('INSERT INTO guests (last_name, first_name, middle_name, phone, email, country, note, created_at) VALUES (?,?,?,?,?,?,?,NOW())')
        ->execute(array_values($fields));
    $newId = (int)db()->lastInsertId();
    $key = guest_name_phone_key($fields['last_name'], $fields['first_name'], $fields['middle_name'], $fields['phone']);
    if ($key !== null) {
        guest_name_phone_index($key, $newId);
    }
    return $newId;
}

function guest_bookings(int $guestId): array
{
    $stmt = db()->prepare('SELECT b.*, r.name AS room_name FROM bookings b JOIN rooms r ON r.id = b.room_id
        WHERE b.guest_id = ? ORDER BY b.date_in DESC');
    $stmt->execute([$guestId]);
    return $stmt->fetchAll();
}

/* ---------- Оплаты ---------- */

function payments_for_booking(int $bookingId): array
{
    $stmt = db()->prepare('SELECT * FROM payments WHERE booking_id = ? ORDER BY paid_at DESC, id DESC');
    $stmt->execute([$bookingId]);
    return $stmt->fetchAll();
}

function booking_paid(int $bookingId): float
{
    $stmt = db()->prepare("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE booking_id = ? AND status = 'PAID'");
    $stmt->execute([$bookingId]);
    return (float)$stmt->fetchColumn();
}

function payment_add(int $bookingId, float $amount, string $method, string $comment, string $user, string $provider = '', string $externalId = '', string $status = 'PAID'): void
{
    if ($amount <= 0) {
        return;
    }
    // Деньги принимает юрлицо брони: способ оплаты и счёт берём из его справочника.
    $companyId = null;
    $methodId = null;
    $bankId = null;
    $bstmt = db()->prepare('SELECT company_id, payment_method_id FROM bookings WHERE id = ?');
    $bstmt->execute([$bookingId]);
    $brow = $bstmt->fetch();
    if ($brow) {
        $companyId = (int)($brow['company_id'] ?? 0) ?: null;
        $preset = (int)($brow['payment_method_id'] ?? 0);
        if ($companyId !== null) {
            $mstmt = db()->prepare('SELECT id, bank_account_id FROM payment_methods
                WHERE company_id = ? AND code = ? AND active = 1 ORDER BY sort, id LIMIT 1');
            $mstmt->execute([$companyId, $method]);
            $mrow = $mstmt->fetch();
            if (!$mrow && $preset > 0) {
                $mstmt = db()->prepare('SELECT id, bank_account_id FROM payment_methods WHERE id = ? AND company_id = ?');
                $mstmt->execute([$preset, $companyId]);
                $mrow = $mstmt->fetch();
            }
            if ($mrow) {
                $methodId = (int)$mrow['id'];
                $bankId = (int)($mrow['bank_account_id'] ?? 0) ?: null;
            }
        }
    }
    db()->prepare('INSERT INTO payments (booking_id, amount, method, provider, status, external_id, paid_at, comment, created_by,
            company_id, payment_method_id, bank_account_id)
        VALUES (?,?,?,?,?,?,NOW(),?,?,?,?,?)')
        ->execute([$bookingId, $amount, $method, $provider, $status, $externalId, mb_substr($comment, 0, 250), $user,
            $companyId, $methodId, $bankId]);

    $paid = booking_paid($bookingId);
    db()->prepare('UPDATE bookings SET prepaid = ?, updated_at = NOW() WHERE id = ?')->execute([$paid, $bookingId]);
    booking_log($bookingId, $user, 'payment', ['amount' => $amount, 'method' => $method]);
    if (function_exists('b24_push')) {
        b24_push('payment_received', booking_get($bookingId), [
            'amount'          => $amount,
            'method'          => $method,
            'payment_comment' => $comment,
        ]);
    }

    // Оплата получена — удержание превращается в подтверждённую бронь.
    $stmt = db()->prepare("UPDATE bookings
        SET status = 'CONFIRMED', prepay_due_at = NULL, updated_at = NOW()
        WHERE id = ? AND status = 'AWAITING' AND prepay_required > 0 AND ? >= prepay_required");
    $stmt->execute([$bookingId, $paid]);
    if ($stmt->rowCount() > 0) {
        booking_log($bookingId, $user, 'status', ['status' => 'CONFIRMED', 'reason' => 'prepay_paid']);
    }
    if (function_exists('group_recalc_for_booking')) {
        group_recalc_for_booking($bookingId);
    }
}

/**
 * Пересчитать оплаченную сумму брони по фактическим платежам.
 * Нужно после импорта, когда строки payments пишутся напрямую, минуя payment_add().
 */
function payment_recalc_prepaid(int $bookingId): float
{
    if ($bookingId <= 0) {
        return 0.0;
    }
    $paid = booking_paid($bookingId);
    db()->prepare('UPDATE bookings SET prepaid = ?, updated_at = NOW() WHERE id = ?')
        ->execute([$paid, $bookingId]);
    return $paid;
}

/** Пересчитать оплаченные суммы у набора броней. Возвращает число обновлённых. */
function payment_recalc_prepaid_many(array $bookingIds): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $bookingIds), static fn(int $v): bool => $v > 0)));
    $done = 0;
    foreach ($ids as $id) {
        payment_recalc_prepaid($id);
        $done++;
    }
    return $done;
}

/**
 * Возврат оплаты: пишется отрицательной суммой, поэтому booking_paid и отчёты
 * автоматически учитывают возврат как уменьшение поступлений.
 * Возврат больше, чем реально оплачено, запрещён.
 */
function payment_refund(int $bookingId, float $amount, string $method, string $comment, string $user): array
{
    if ($amount <= 0) {
        return ['ok' => false, 'error' => 'Сумма возврата должна быть больше нуля.'];
    }
    if (!booking_get($bookingId)) {
        return ['ok' => false, 'error' => 'Бронь не найдена.'];
    }
    $paid = booking_paid($bookingId);
    if ($paid <= 0) {
        return ['ok' => false, 'error' => 'По брони нет оплат — возвращать нечего.'];
    }
    if ($amount > $paid + 0.01) {
        return ['ok' => false, 'error' => 'Сумма возврата больше оплаченной (' . money($paid) . ').'];
    }
    $amount = round($amount, 2);
    $note = 'Возврат' . ($comment !== '' ? ': ' . $comment : '');

    db()->prepare('INSERT INTO payments (booking_id, amount, method, provider, status, external_id, paid_at, comment, created_by)
        VALUES (?,?,?,?,?,?,NOW(),?,?)')
        ->execute([$bookingId, -$amount, $method, '', 'PAID', '', mb_substr($note, 0, 250), $user]);

    $newPaid = booking_paid($bookingId);
    db()->prepare('UPDATE bookings SET prepaid = ?, updated_at = NOW() WHERE id = ?')->execute([$newPaid, $bookingId]);
    booking_log($bookingId, $user, 'refund', ['amount' => $amount, 'method' => $method, 'comment' => $comment]);
    if (function_exists('audit_write')) {
        audit_write([
            'scope'     => 'booking',
            'action'    => 'refund',
            'entity_id' => $bookingId,
            'field'     => 'prepaid',
            'old_value' => (string)$paid,
            'new_value' => (string)$newPaid,
        ]);
    }
    if (function_exists('notify_event')) {
        notify_event('payment_refunded', $bookingId);
    }
    if (function_exists('one_c_push')) {
        one_c_push('booking_updated', booking_get($bookingId));
    }
    if (function_exists('group_recalc_for_booking')) {
        group_recalc_for_booking($bookingId);
    }
    return ['ok' => true, 'paid' => $newPaid];
}

/* ---------- Отчёты ---------- */

function report_stats(string $from, string $to, ?int $locationId = null, ?int $directionId = null, ?array $scopeDirections = null): array
{
    $days = max(1, nights_between($from, $to));

    $filtered = ($locationId !== null || $directionId !== null || $scopeDirections !== null);
    $ids = [];
    if ($filtered) {
        $roomsTotal = 0;
        foreach (rooms_all(false, $locationId, $directionId) as $r) {
            if ($scopeDirections !== null && !in_array((int)($r['direction_id'] ?? 0), $scopeDirections, true)) {
                continue;
            }
            $ids[] = (int)$r['id'];
            if ($r['status'] === 'ACTIVE') {
                $roomsTotal++;
            }
        }
    } else {
        $roomsTotal = (int)db()->query("SELECT COUNT(*) FROM rooms WHERE status = 'ACTIVE'")->fetchColumn();
    }
    $in = implode(',', $ids ?: [0]);
    $cond = $filtered ? " AND room_id IN ($in)" : '';
    $condB = $filtered ? " AND b.room_id IN ($in)" : '';
    $condPay = $filtered
        ? " AND EXISTS (SELECT 1 FROM bookings pb WHERE pb.id = payments.booking_id AND pb.room_id IN ($in))"
        : '';

    $stmt = db()->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(total),0) AS revenue
        FROM bookings WHERE status IN ('CONFIRMED','CHECKIN','CHECKOUT') AND date_in >= ? AND date_in < ?" . $cond);
    $stmt->execute([$from, $to]);
    $booked = $stmt->fetch();

    // Ночь-продажи: сколько ночей занято за период
    $stmt = db()->prepare("SELECT COUNT(*) FROM bookings b
        WHERE b.status IN ('CONFIRMED','CHECKIN','CHECKOUT') AND b.date_in < ? AND b.date_out > ?" . $condB);
    $stmt->execute([$to, $from]);
    $bookingsInPeriod = (int)$stmt->fetchColumn();

    $occupiedNights = 0;
    $stmt = db()->prepare("SELECT date_in, date_out FROM bookings WHERE status IN ('CONFIRMED','CHECKIN','CHECKOUT') AND date_in < ? AND date_out > ?" . $cond);
    $stmt->execute([$to, $from]);
    foreach ($stmt->fetchAll() as $row) {
        $start = max(strtotime($from), strtotime((string)$row['date_in']));
        $end = min(strtotime($to), strtotime((string)$row['date_out']));
        if ($end > $start) {
            $occupiedNights += (int)round(($end - $start) / 86400);
        }
    }

    $roomNights = max(1, $roomsTotal * $days);
    $occupancy = round($occupiedNights / $roomNights * 100, 1);

    // Сколько разных номеров было занято за период — для формулировки «занято X из Y».
    $stmt = db()->prepare("SELECT COUNT(DISTINCT room_id) FROM bookings
        WHERE status IN ('CONFIRMED','CHECKIN','CHECKOUT') AND date_in < ? AND date_out > ?" . $cond);
    $stmt->execute([$to, $from]);
    $roomsOccupied = (int)$stmt->fetchColumn();

    $stmt = db()->prepare("SELECT COALESCE(SUM(amount),0) FROM payments WHERE status = 'PAID' AND paid_at >= ? AND paid_at < ?" . $condPay);
    $stmt->execute([$from, $to . ' 23:59:59']);
    $cash = (float)$stmt->fetchColumn();

    $revenue = (float)$booked['revenue'];
    $adr = $occupiedNights > 0 ? round($revenue / $occupiedNights, 2) : 0;
    $revpar = $roomNights > 0 ? round($revenue / $roomNights, 2) : 0;

    $stmt = db()->prepare("SELECT source, COUNT(*) AS cnt, COALESCE(SUM(total),0) AS revenue
        FROM bookings WHERE status IN ('CONFIRMED','CHECKIN','CHECKOUT') AND date_in >= ? AND date_in < ?" . $cond . "
        GROUP BY source ORDER BY revenue DESC");
    $stmt->execute([$from, $to]);
    $sources = $stmt->fetchAll();

    $stmt = db()->prepare("SELECT t.name, COUNT(b.id) AS cnt, COALESCE(SUM(b.total),0) AS revenue
        FROM bookings b JOIN room_types t ON t.id = b.room_type_id
        WHERE b.status IN ('CONFIRMED','CHECKIN','CHECKOUT') AND b.date_in >= ? AND b.date_in < ?" . $condB . "
        GROUP BY t.id, t.name ORDER BY revenue DESC");
    $stmt->execute([$from, $to]);
    $byType = $stmt->fetchAll();

    // Каналы продаж: свои (SITE/MANUAL/API) и подключённые каналы по имени.
    $stmt = db()->prepare("SELECT COALESCE(NULLIF(c.name, ''), 'Прямые продажи') AS name,
            COUNT(b.id) AS cnt, COALESCE(SUM(b.total),0) AS revenue
        FROM bookings b
        LEFT JOIN channels c ON c.id = b.channel_id
        WHERE b.status IN ('CONFIRMED','CHECKIN','CHECKOUT') AND b.date_in >= ? AND b.date_in < ?" . $condB . "
        GROUP BY c.id, c.name ORDER BY revenue DESC");
    $stmt->execute([$from, $to]);
    $channels = $stmt->fetchAll();

    // Дебиторка: живые брони, где оплачено меньше суммы брони.
    $stmt = db()->prepare("SELECT b.id, b.code, b.date_in, b.date_out, b.total,
            COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.booking_id = b.id AND p.status = 'PAID'), 0) AS paid
        FROM bookings b
        WHERE b.status IN ('CONFIRMED','CHECKIN')
          AND b.date_out >= ?
          AND b.total > COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.booking_id = b.id AND p.status = 'PAID'), 0)" . $condB . "
        ORDER BY (b.total - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.booking_id = b.id AND p.status = 'PAID'), 0)) DESC
        LIMIT 100");
    $stmt->execute([date('Y-m-d')]);
    $debts = $stmt->fetchAll();
    $debtTotal = 0.0;
    foreach ($debts as $d) {
        $debtTotal += max(0.0, (float)$d['total'] - (float)$d['paid']);
    }

    return [
        'days' => $days,
        'rooms_total' => $roomsTotal,
        'rooms_occupied' => $roomsOccupied,
        'bookings' => (int)$booked['cnt'],
        'bookings_in_period' => $bookingsInPeriod,
        'occupied_nights' => $occupiedNights,
        'occupancy' => $occupancy,
        'revenue' => $revenue,
        'cash' => $cash,
        'adr' => $adr,
        'revpar' => $revpar,
        'sources' => $sources,
        'by_type' => $byType,
        'channels' => $channels,
        'debts' => $debts,
        'debt_total' => $debtTotal,
    ];
}

/* ---------- Каналы: исходящая очередь ---------- */

function outbox_push(string $event, ?array $booking): void
{
    if (!$booking) {
        return;
    }
    $channels = db()->query('SELECT id, code FROM channels WHERE enabled = 1 AND push_url <> ""')->fetchAll();
    if (!$channels) {
        return;
    }
    $payload = json_encode([
        'event' => $event,
        'booking' => [
            'code' => $booking['code'] ?? '',
            'room' => $booking['room_name'] ?? '',
            'room_type_id' => $booking['room_type_id'] ?? 0,
            'date_in' => $booking['date_in'] ?? ($booking['in'] ?? ''),
            'date_out' => $booking['date_out'] ?? ($booking['out'] ?? ''),
            'status' => $booking['status'] ?? '',
            'total' => $booking['total'] ?? 0,
        ],
    ], JSON_UNESCAPED_UNICODE);

    $stmt = db()->prepare('INSERT INTO sync_outbox (channel_id, event, payload, status, created_at) VALUES (?,?,?,?,NOW())');
    foreach ($channels as $ch) {
        $stmt->execute([(int)$ch['id'], $event, $payload, 'NEW']);
    }
}

/**
 * Передача брони в Roistat: метка визита связывает заказ с рекламным источником.
 */
function roistat_push(string $event, ?array $booking): void
{
    if (!$booking) {
        return;
    }
    $config = json_decode((string)setting_get('roistat', '{}'), true);
    if (!is_array($config) || empty($config['enabled']) || empty($config['webhook'])) {
        return;
    }
    $webhook = (string)$config['webhook'];
    if (!is_public_https_url($webhook)) {
        return;
    }

    $payload = (string)json_encode([
        'event'         => $event,
        'order_id'      => (int)($booking['id'] ?? 0),
        'order_num'     => (string)($booking['code'] ?? ''),
        'sum'           => (float)($booking['total'] ?? 0),
        'status'        => (string)($booking['status'] ?? ''),
        'date_in'       => (string)($booking['date_in'] ?? ''),
        'date_out'      => (string)($booking['date_out'] ?? ''),
        'kind'          => (string)($booking['kind'] ?? 'NIGHT'),
        'room'          => (string)($booking['room_name'] ?? ''),
        'roistat_visit' => (string)($booking['roistat_visit'] ?? ''),
        'project'       => (string)($config['project'] ?? ''),
    ], JSON_UNESCAPED_UNICODE);

    $response = http_request('POST', $webhook, [], $payload, 8);
    if ($response['status'] < 200 || $response['status'] >= 300) {
        app_log('roistat push failed', [
            'status' => $response['status'],
            'error'  => $response['error'],
            'order'  => (string)($booking['code'] ?? ''),
        ]);
    }
}

function outbox_flush(int $limit = 20): array
{
    $stmt = db()->prepare("SELECT o.*, c.push_url, c.code AS channel_code FROM sync_outbox o
        JOIN channels c ON c.id = o.channel_id
        WHERE o.status IN ('NEW','FAILED') AND c.enabled = 1 AND c.push_url <> ''
        ORDER BY o.id LIMIT " . max(1, min(100, $limit)));
    $stmt->execute();
    $rows = $stmt->fetchAll();

    $sent = 0;
    $failed = 0;
    foreach ($rows as $row) {
        $url = (string)$row['push_url'];
        if (!is_public_https_url($url)) {
            db()->prepare("UPDATE sync_outbox SET status='FAILED', attempts=attempts+1, last_error='Адрес выгрузки должен быть публичным https', updated_at=NOW() WHERE id=?")
                ->execute([(int)$row['id']]);
            $failed++;
            continue;
        }
        $res = http_request('POST', $url, ['X-Channel: ' . $row['channel_code']], (string)$row['payload']);
        if ($res['status'] >= 200 && $res['status'] < 300) {
            db()->prepare("UPDATE sync_outbox SET status='SENT', attempts=attempts+1, updated_at=NOW() WHERE id=?")
                ->execute([(int)$row['id']]);
            $sent++;
        } else {
            db()->prepare("UPDATE sync_outbox SET status='FAILED', attempts=attempts+1, last_error=?, updated_at=NOW() WHERE id=?")
                ->execute([mb_substr($res['error'] !== '' ? $res['error'] : 'HTTP ' . $res['status'], 0, 480), (int)$row['id']]);
            $failed++;
        }
    }
    db()->exec('UPDATE channels SET last_sync_at = NOW() WHERE enabled = 1');
    return ['sent' => $sent, 'failed' => $failed, 'total' => count($rows)];
}

function channel_available_room_types(string $from, string $to, int $guests = 1, int $locationId = 0): array
{
    $out = [];
    foreach (room_types_all(true) as $type) {
        if ($locationId > 0 && !type_in_location((int)$type['id'], $locationId)) {
            continue;
        }
        $places = room_type_places($type);
        if ($places['guests'] < $guests) {
            continue;
        }
        $free = free_rooms_for_type((int)$type['id'], $from, $to);
        if (!$free) {
            continue;
        }
        $out[] = [
            'room_type_id' => (int)$type['id'],
            'code'         => (string)$type['code'],
            'name'         => (string)$type['name'],
            'free_rooms'   => count($free),
            'price_total'  => stay_total((int)$type['id'], $from, $to),
            'capacity'     => $places['guests'],
            'capacity_main'    => $places['main'],
            'capacity_extra'   => $places['extra'],
            'capacity_label'   => capacity_label($type),
        ];
    }
    return $out;
}
