<?php
declare(strict_types=1);

/**
 * Структура бизнеса: локации, направления, сезонные окна.
 * Раздел доступен только роли «Разработчик» (право structure.manage).
 */

function structure_kinds(): array
{
    return ['HOUR' => 'Почасовая аренда', 'DAY' => 'Сутки'];
}

function action_location_save(): void
{
    $id = post_int('id');
    $name = trim(post('name'));
    if ($name === '') {
        flash('error', 'Название локации обязательно.');
        redirect('/structure');
    }
    $data = [
        mb_substr($name, 0, 120),
        mb_substr(trim(post('code')), 0, 32),
        mb_substr(location_domains_normalize(post('domains')), 0, 255),
        post_int('sort') ?: 100,
        post('active') === '0' ? 0 : 1,
    ];
    $companyId = post_int('company_id');
    $companyId = $companyId > 0 ? $companyId : null;
    $pdo = db();
    $dup = $pdo->prepare('SELECT id FROM locations WHERE name = ? AND id <> ?');
    $dup->execute([$data[0], $id]);
    if ($dup->fetchColumn() !== false) {
        flash('error', 'Локация с таким названием уже есть.');
        redirect('/structure');
    }
    if ($id > 0) {
        $before = $pdo->prepare('SELECT * FROM locations WHERE id = ?');
        $before->execute([$id]);
        $old = $before->fetch() ?: null;
        $pdo->prepare('UPDATE locations SET name = ?, code = ?, domains = ?, sort = ?, active = ?, company_id = ? WHERE id = ?')
            ->execute([...$data, $companyId, $id]);
        if ($old !== null) {
            foreach (['name' => $data[0], 'code' => $data[1], 'domains' => $data[2], 'sort' => $data[3], 'active' => $data[4], 'company_id' => $companyId] as $field => $value) {
                if ((string)($old[$field] ?? '') !== (string)($value ?? '')) {
                    audit_write([
                        'scope' => 'location', 'action' => 'update', 'entity_id' => $id,
                        'field' => $field, 'old_value' => (string)($old[$field] ?? ''), 'new_value' => (string)($value ?? ''),
                    ]);
                }
            }
        }
        app_log('location updated', ['id' => $id, 'name' => $data[0]]);
        flash('success', 'Локация сохранена.');
    } else {
        $pdo->prepare('INSERT INTO locations (name, code, domains, sort, active, company_id) VALUES (?,?,?,?,?,?)')
            ->execute([...$data, $companyId]);
        $id = (int)$pdo->lastInsertId();
        audit_write([
            'scope' => 'location', 'action' => 'create', 'entity_id' => $id,
            'new_value' => $data[0],
        ]);
        app_log('location created', ['name' => $data[0]]);
        flash('success', 'Локация добавлена.');
    }

    // Локация = объект размещения: профиль (адрес, вместимость) поддерживаем
    // в соответствии автоматически. Физические поля присылает форма структуры.
    $profileId = object_profile_ensure_for_location($id, $data[0], $data[4]);
    if (array_key_exists('obj_address', $_POST)) {
        object_profile_update($profileId, [
            'address'         => post('obj_address'),
            'capacity_places' => post_int('obj_capacity_places', 2),
            'extra_place'     => post('obj_extra_place') === '1',
            'area_m2'         => post_float('obj_area_m2'),
        ]);
    }
    redirect('/structure');
}

function action_location_delete(): void
{
    $id = post_int('id');
    $pdo = db();
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM directions WHERE location_id = ?');
    $stmt->execute([$id]);
    if ((int)$stmt->fetchColumn() > 0) {
        flash('error', 'В локации есть направления — удалить нельзя. Отключите её вместо удаления.');
        redirect('/structure');
    }
    $pdo->prepare('DELETE FROM locations WHERE id = ?')->execute([$id]);
    app_log('location deleted', ['id' => $id]);
    flash('success', 'Локация удалена.');
    redirect('/structure');
}

function action_direction_save(): void
{
    $id = post_int('id');
    $locationId = post_int('location_id');
    $name = trim(post('name'));
    $kind = post('kind') === 'DAY' ? 'DAY' : 'HOUR';
    $prepayType = post('prepay_type') === 'FIXED' ? 'FIXED' : 'PERCENT';

    if ($name === '' || $locationId <= 0) {
        flash('error', 'Укажите локацию и название направления.');
        redirect('/structure');
    }
    $pdo = db();
    $loc = $pdo->prepare('SELECT id FROM locations WHERE id = ?');
    $loc->execute([$locationId]);
    if ($loc->fetchColumn() === false) {
        flash('error', 'Локация не найдена.');
        redirect('/structure');
    }
    $dup = $pdo->prepare('SELECT id FROM directions WHERE location_id = ? AND name = ? AND id <> ?');
    $dup->execute([$locationId, $name, $id]);
    if ($dup->fetchColumn() !== false) {
        flash('error', 'В этой локации уже есть направление с таким названием.');
        redirect('/structure');
    }

    // Для суток минимальный срок и шаг в минутах не нужны — задаются время заезда и выезда.
    $isDay = $kind === 'DAY';
    $checkin = $isDay ? (valid_time(post('checkin_time')) ?? '14:00') : '';
    $checkout = $isDay ? (valid_time(post('checkout_time')) ?? '12:00') : '';
    $data = [
        $locationId,
        mb_substr($name, 0, 120),
        mb_substr(trim(post('code')), 0, 32),
        $kind,
        $isDay ? 0 : max(0, min(10080, post_int('min_stay_min'))),
        $isDay ? 0 : max(15, min(1440, post_int('step_min') ?: 60)),
        max(0, min(1440, post_int('buffer_min'))),
        post('prepay_required') === '1' ? 1 : 0,
        $prepayType,
        max(0, min(1000000, (float)post('prepay_value'))),
        post_int('sort') ?: 100,
        post('active') === '0' ? 0 : 1,
        $checkin,
        $checkout,
    ];

    if ($id > 0) {
        $pdo->prepare('UPDATE directions SET location_id = ?, name = ?, code = ?, kind = ?, min_stay_min = ?,
            step_min = ?, buffer_min = ?, prepay_required = ?, prepay_type = ?, prepay_value = ?, sort = ?, active = ?,
            checkin_time = ?, checkout_time = ? WHERE id = ?')->execute([...$data, $id]);
        app_log('direction updated', ['id' => $id, 'name' => $data[1]]);
        flash('success', 'Направление сохранено.');
    } else {
        $pdo->prepare('INSERT INTO directions (location_id, name, code, kind, min_stay_min, step_min, buffer_min,
            prepay_required, prepay_type, prepay_value, sort, active, checkin_time, checkout_time)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute($data);
        app_log('direction created', ['name' => $data[1]]);
        flash('success', 'Направление добавлено.');
    }
    redirect('/structure');
}

function action_direction_delete(): void
{
    $id = post_int('id');
    $pdo = db();
    $rooms = $pdo->prepare('SELECT COUNT(*) FROM rooms WHERE direction_id = ?');
    $rooms->execute([$id]);
    $hasRooms = (int)$rooms->fetchColumn() > 0;
    $bookings = $pdo->prepare('SELECT COUNT(*) FROM bookings b JOIN rooms r ON r.id = b.room_id WHERE r.direction_id = ?');
    $bookings->execute([$id]);
    $hasBookings = (int)$bookings->fetchColumn() > 0;

    if ($hasRooms || $hasBookings) {
        flash('error', 'К направлению привязаны объекты или брони — удалить нельзя. Отключите его вместо удаления.');
        redirect('/structure');
    }
    $pdo->prepare('DELETE FROM direction_seasons WHERE direction_id = ?')->execute([$id]);
    $pdo->prepare('DELETE FROM staff_directions WHERE direction_id = ?')->execute([$id]);
    $pdo->prepare('DELETE FROM directions WHERE id = ?')->execute([$id]);
    app_log('direction deleted', ['id' => $id]);
    flash('success', 'Направление удалено.');
    redirect('/structure');
}

function action_season_save(): void
{
    $directionId = post_int('direction_id');
    $from = valid_date(post('date_from'));
    $to = valid_date(post('date_to'));
    $open = preg_match('/^\d{2}:\d{2}$/', post('open_time')) ? post('open_time') : '10:00';
    $close = preg_match('/^\d{2}:\d{2}$/', post('close_time')) ? post('close_time') : '22:00';

    if ($directionId <= 0) {
        flash('error', 'Направление не найдено.');
        redirect('/structure');
    }
    if ($from !== null && $to !== null && $to < $from) {
        flash('error', 'Дата окончания окна раньше даты начала.');
        redirect('/structure');
    }
    db()->prepare('INSERT INTO direction_seasons (direction_id, name, date_from, date_to, open_time, close_time, priority)
        VALUES (?,?,?,?,?,?,?)')->execute([
        $directionId,
        mb_substr(trim(post('name')), 0, 60),
        $from,
        $to,
        $open,
        $close,
        post_int('priority') ?: 10,
    ]);
    app_log('season added', ['direction_id' => $directionId, 'from' => $from, 'to' => $to]);
    flash('success', 'Сезонное окно добавлено.');
    redirect('/structure');
}

function action_season_delete(): void
{
    $id = post_int('id');
    db()->prepare('DELETE FROM direction_seasons WHERE id = ?')->execute([$id]);
    app_log('season deleted', ['id' => $id]);
    flash('success', 'Сезонное окно удалено.');
    redirect('/structure');
}

function page_structure(): void
{
    $pdo = db();
    $locations = $pdo->query('SELECT * FROM locations ORDER BY sort, id')->fetchAll();
    $directions = $pdo->query('SELECT d.*, l.name AS location_name FROM directions d
        JOIN locations l ON l.id = d.location_id ORDER BY l.sort, d.sort, d.id')->fetchAll();
    $seasons = $pdo->query('SELECT * FROM direction_seasons ORDER BY direction_id, priority, id')->fetchAll();
    $roomsCount = [];
    foreach ($pdo->query('SELECT direction_id, COUNT(*) AS cnt FROM rooms GROUP BY direction_id')->fetchAll() as $row) {
        $roomsCount[(int)$row['direction_id']] = (int)$row['cnt'];
    }
    $byLoc = [];
    foreach ($directions as $d) {
        $byLoc[(int)$d['location_id']][] = $d;
    }
    $seasonsByDir = [];
    foreach ($seasons as $s) {
        $seasonsByDir[(int)$s['direction_id']][] = $s;
    }
    // Профили объектов размещения (1:1 к локациям) — поля адреса и вместимости.
    $profiles = [];
    foreach ($pdo->query('SELECT * FROM objects WHERE location_id IS NOT NULL ORDER BY id')->fetchAll() as $row) {
        $profiles[(int)$row['location_id']] ??= $row;
    }

    view('structure', [
        'locations'    => $locations,
        'dirsByLoc'    => $byLoc,
        'seasonsByDir' => $seasonsByDir,
        'roomsCount'   => $roomsCount,
        'kinds'        => structure_kinds(),
        'companies'    => companies_all(true),
        'profiles'     => $profiles,
    ]);
}
