<?php
declare(strict_types=1);

/**
 * Справочник удобств размещения с иконками и описаниями.
 *
 * Иконки — встроенные SVG (без внешних шрифтов и CDN). Таблица room_types.amenities
 * сохраняет текстовую строку для обратной совместимости с API и старыми шаблонами,
 * а связь категории со справочником хранится в room_type_amenities.
 */

/** Каталог доступных иконок: код => содержимое SVG (stroke-рисунок 24×24). */
function amenity_icons(): array
{
    return [
        'wifi'      => '<path d="M4 10a12 12 0 0 1 16 0M7.5 13.5a7 7 0 0 1 9 0M11 17a1.4 1.4 0 1 0 2 0"/>',
        'tv'        => '<rect x="3" y="5" width="18" height="12" rx="2"/><path d="M8 21h8M12 17v4"/>',
        'ac'        => '<rect x="3" y="4" width="18" height="7" rx="2"/><path d="M7 15v3M12 15v4M17 15v3M3 8h18"/>',
        'shower'    => '<path d="M4 21V7a4 4 0 0 1 8 0M8 7h8M9 12v.5M12 12v.5M15 12v.5M9 16v.5M12 16v.5M15 16v.5"/>',
        'kitchen'   => '<path d="M5 3v8M8 3v8M6.5 3v18M6.5 11h2M17 3c-2 3-3 6-3 9h3v9"/>',
        'balcony'   => '<path d="M4 21h16M5 21V9h14v12M9 9V5a3 3 0 0 1 6 0v4M8 13v4M12 13v4M16 13v4"/>',
        'bath'      => '<path d="M3 12h18v2a6 6 0 0 1-6 6H9a6 6 0 0 1-6-6v-2zM6 12V6a2 2 0 0 1 4 0M7 20v1M17 20v1"/>',
        'grill'     => '<path d="M4 4h16c0 5-3.5 8-8 8s-8-3-8-8zM9 21l3-9 3 9M6 12h12"/>',
        'terrace'   => '<path d="M3 21h18M5 21v-8h14v8M12 3L4 13h16L12 3z"/>',
        'washer'    => '<rect x="4" y="3" width="16" height="18" rx="2"/><circle cx="12" cy="13" r="4"/><path d="M7 6.5h.5M11 6.5h6"/>',
        'fridge'    => '<rect x="6" y="2" width="12" height="20" rx="2"/><path d="M6 10h12M9 6v2M9 13v3"/>',
        'parking'   => '<rect x="3" y="3" width="18" height="18" rx="3"/><path d="M9 17V7h4a3 3 0 0 1 0 6H9"/>',
        'pool'      => '<path d="M3 8c3 0 3 2 6 2s3-2 6-2 3 2 6 2M3 16c3 0 3 2 6 2s3-2 6-2 3 2 6 2M8 16V6a2 2 0 0 1 4 0M14 16V6a2 2 0 0 1 4 0"/>',
        'desk'      => '<path d="M3 8h18M5 8v12M19 8v12M8 12h8v5H8z"/>',
        'kettle'    => '<path d="M6 8h10l-1 12H7L6 8zM16 10h2a3 3 0 0 1 0 6h-2M9 8V5a3 3 0 0 1 4 0"/>',
        'safe'      => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="11" cy="12" r="3.5"/><path d="M17 9v6"/>',
        'heating'   => '<rect x="4" y="5" width="16" height="13" rx="2"/><path d="M8 5v13M12 5v13M16 5v13M7 18v2M17 18v2"/>',
        'crib'      => '<path d="M4 4v16M20 4v16M4 11h16M4 16h16M8 11v5M12 11v5M16 11v5"/>',
        'breakfast' => '<path d="M4 10h13v6a4 4 0 0 1-4 4H8a4 4 0 0 1-4-4v-6zM17 11h1a3 3 0 0 1 0 6h-1M7 6c0-1 1-1 1-2M11 6c0-1 1-1 1-2"/>',
        'iron'      => '<path d="M3 18h18l-3-7H8l-5 7zM8 11V7a3 3 0 0 1 3-3h5M13 14h.5"/>',
        'star'      => '<path d="M12 3l2.7 5.6 6.3.9-4.5 4.4 1 6.1-5.5-3-5.5 3 1-6.1L2.5 9.5l6.3-.9L12 3z"/>',
    ];
}

/** SVG-значок удобства. */
function amenity_icon(string $code): string
{
    $icons = amenity_icons();
    $body = $icons[$code] ?? $icons['star'];
    return '<svg class="amenity-ico" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7"'
        . ' stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $body . '</svg>';
}

function amenities_all(bool $onlyActive = false): array
{
    $sql = 'SELECT * FROM amenities' . ($onlyActive ? ' WHERE active = 1' : '') . ' ORDER BY sort, id';
    return db()->query($sql)->fetchAll();
}

function amenity_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM amenities WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function amenity_save(int $id, array $d): int
{
    $icons = amenity_icons();
    $name = mb_substr(trim((string)($d['name'] ?? '')), 0, 80);
    if ($name === '') {
        throw new InvalidArgumentException('Укажите название удобства.');
    }
    $icon = isset($icons[$d['icon'] ?? '']) ? (string)$d['icon'] : 'star';
    $description = mb_substr(trim((string)($d['description'] ?? '')), 0, 255);
    $sort = max(0, min(9999, (int)($d['sort'] ?? 100)));
    $active = !empty($d['active']) ? 1 : 0;

    if ($id > 0) {
        db()->prepare('UPDATE amenities SET name=?, icon=?, description=?, sort=?, active=? WHERE id=?')
            ->execute([$name, $icon, $description, $sort, $active, $id]);
        amenities_resync_type_text($id);
        return $id;
    }
    $code = 'custom_' . substr(bin2hex(random_bytes(4)), 0, 8);
    db()->prepare('INSERT INTO amenities (code, name, icon, description, sort, active) VALUES (?,?,?,?,?,?)')
        ->execute([$code, $name, $icon, $description, $sort, $active]);
    return (int)db()->lastInsertId();
}

/** Идентификаторы удобств категории. */
function type_amenity_ids(int $roomTypeId): array
{
    $stmt = db()->prepare('SELECT amenity_id FROM room_type_amenities WHERE room_type_id = ?');
    $stmt->execute([$roomTypeId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
}

/** Удобства категории с иконками и описаниями. */
function amenities_for_type(int $roomTypeId): array
{
    $stmt = db()->prepare('SELECT a.* FROM amenities a
        JOIN room_type_amenities ra ON ra.amenity_id = a.id
        WHERE ra.room_type_id = ? AND a.active = 1 ORDER BY a.sort, a.id');
    $stmt->execute([$roomTypeId]);
    return $stmt->fetchAll();
}

/** Заменить набор удобств категории и обновить совместимую текстовую строку. */
function type_amenities_set(int $roomTypeId, array $amenityIds): void
{
    $valid = array_map('intval', array_column(amenities_all(true), 'id'));
    $chosen = array_values(array_unique(array_filter(array_map('intval', $amenityIds), static fn(int $id): bool => in_array($id, $valid, true))));
    db()->prepare('DELETE FROM room_type_amenities WHERE room_type_id = ?')->execute([$roomTypeId]);
    $ins = db()->prepare('INSERT INTO room_type_amenities (room_type_id, amenity_id) VALUES (?,?)');
    foreach ($chosen as $id) {
        $ins->execute([$roomTypeId, $id]);
    }
    amenities_sync_type_text($roomTypeId);
}

/** Перенести названия выбранных удобств в room_types.amenities (строка через запятую). */
function amenities_sync_type_text(int $roomTypeId): void
{
    $stmt = db()->prepare('SELECT a.name FROM amenities a
        JOIN room_type_amenities ra ON ra.amenity_id = a.id
        WHERE ra.room_type_id = ? ORDER BY a.sort, a.id');
    $stmt->execute([$roomTypeId]);
    $names = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
    db()->prepare('UPDATE room_types SET amenities = ? WHERE id = ?')
        ->execute([mb_substr(implode(', ', $names), 0, 255), $roomTypeId]);
}

/** После переименования удобства обновить текстовую строку всех затронутых категорий. */
function amenities_resync_type_text(int $amenityId): void
{
    $stmt = db()->prepare('SELECT room_type_id FROM room_type_amenities WHERE amenity_id = ?');
    $stmt->execute([$amenityId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: [] as $typeId) {
        amenities_sync_type_text((int)$typeId);
    }
}

/** Значки удобств для карточек номеров (HTML). */
function amenities_badges_html(array $amenities): string
{
    if (!$amenities) {
        return '';
    }
    $out = '<div class="amenity-badges">';
    foreach ($amenities as $a) {
        $desc = (string)($a['description'] ?? '');
        $title = (string)$a['name'] . ($desc !== '' ? ' — ' . $desc : '');
        $out .= '<span class="amenity-badge" title="' . e($title) . '">'
            . amenity_icon((string)$a['icon']) . '<span>' . e((string)$a['name']) . '</span></span>';
    }
    return $out . '</div>';
}

/**
 * Первичное наполнение справочника и импорт удобств из текста категорий.
 * Вызывается из db_migrate после посева демо-данных.
 */
function amenities_seed(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $defaults = [
        ['wifi',      'Wi-Fi',             'Беспроводной интернет в номере',       10],
        ['tv',        'ТВ',                'Телевизор в номере',                   20],
        ['ac',        'Кондиционер',       'Сплит-система или центральный кондиционер', 30],
        ['shower',    'Душ',               'Санузел с душевой кабиной',            40],
        ['bath',      'Ванна',             'Санузел с ванной',                     50],
        ['kitchen',   'Кухня',             'Кухонная зона с посудой и техникой',   60],
        ['fridge',    'Холодильник',       'Холодильник в номере',                 70],
        ['kettle',    'Чайник',            'Электрический чайник, чай и кофе',     80],
        ['balcony',   'Балкон',            'Собственный балкон или лоджия',        90],
        ['terrace',   'Терраса',           'Открытая терраса у номера',            100],
        ['desk',      'Рабочий стол',      'Стол и стул для работы',               110],
        ['washer',    'Стиральная машина', 'Стиральная машина в номере',           120],
        ['iron',      'Утюг',              'Утюг и гладильная доска',              130],
        ['safe',      'Сейф',              'Сейф для ценностей',                   140],
        ['heating',   'Отопление',         'Индивидуальное или центральное отопление', 150],
        ['crib',      'Детская кроватка',  'Кроватка для ребёнка по запросу',       160],
        ['bath',      'Баня',              'Баня или сауна на территории',         170],
        ['grill',     'Мангал',            'Мангал или барбекю-зона',              180],
        ['parking',   'Парковка',          'Бесплатная парковка на территории',    190],
        ['pool',      'Бассейн',           'Открытый или крытый бассейн',          200],
        ['breakfast', 'Завтрак',           'Завтрак включён или доступен по заказу', 210],
    ];

    $count = (int)$pdo->query('SELECT COUNT(*) FROM amenities')->fetchColumn();
    if ($count === 0) {
        $ins = $pdo->prepare('INSERT INTO amenities (code, name, icon, description, sort, active) VALUES (?,?,?,?,?,1)');
        foreach ($defaults as [$icon, $name, $desc, $sort]) {
            $ins->execute(['std_' . $icon . '_' . $sort, $name, $icon, $desc, $sort]);
        }
    }

    // Импорт старой текстовой строки категорий (однократно на категорию).
    $types = $pdo->query("SELECT id, amenities FROM room_types WHERE amenities <> ''")->fetchAll();
    $byName = [];
    foreach (amenities_all() as $a) {
        $byName[mb_strtolower((string)$a['name'])] = (int)$a['id'];
    }
    $findLink = $pdo->prepare('SELECT COUNT(*) FROM room_type_amenities WHERE room_type_id = ?');
    $linkSql = db_is_mysql()
        ? 'INSERT IGNORE INTO room_type_amenities (room_type_id, amenity_id) VALUES (?,?)'
        : 'INSERT OR IGNORE INTO room_type_amenities (room_type_id, amenity_id) VALUES (?,?)';
    $link = $pdo->prepare($linkSql);
    $mkCustom = $pdo->prepare("INSERT INTO amenities (code, name, icon, description, sort, active) VALUES (?,?,'star','',100,1)");

    foreach ($types as $t) {
        $typeId = (int)$t['id'];
        $findLink->execute([$typeId]);
        if ((int)$findLink->fetchColumn() > 0) {
            continue;
        }
        $parts = preg_split('/[,;]+/u', (string)$t['amenities']) ?: [];
        foreach ($parts as $part) {
            $name = trim($part);
            if ($name === '') {
                continue;
            }
            $key = mb_strtolower($name);
            if (!isset($byName[$key])) {
                $mkCustom->execute(['imported_' . substr(md5($key), 0, 8), mb_substr($name, 0, 80)]);
                $byName[$key] = (int)$pdo->lastInsertId();
            }
            $link->execute([$typeId, $byName[$key]]);
        }
    }
}
