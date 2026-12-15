<?php
declare(strict_types=1);

/**
 * Перенос справочника из Lite PMS: локация, направление, категории, номера.
 *
 *   php bin/import_litepms.php                # план без записи (dry-run)
 *   php bin/import_litepms.php --apply        # записать в базу
 *   php bin/import_litepms.php --location=3   # взять готовую локацию вместо поиска
 *
 * Брони и гости этим скриптом не переносятся: сначала справочник.
 * Повторный запуск обновляет найденные записи (import_map), а не плодит дубли.
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/settings.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/litepms.php';

$apply = in_array('--apply', $argv, true);
$locationArg = 0;
foreach ($argv as $arg) {
    if (preg_match('/^--location=(\d+)$/', $arg, $m)) {
        $locationArg = (int)$m[1];
    }
}

function say(string $msg): void
{
    echo $msg . PHP_EOL;
}

/** Имя для сравнения: без лишних пробелов, регистр не важен. */
function norm_name(string $name): string
{
    return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
}

function import_map_id(string $source, string $entity, string $externalId): int
{
    $stmt = db()->prepare('SELECT local_id FROM import_map WHERE source = ? AND entity = ? AND external_id = ?');
    $stmt->execute([$source, $entity, $externalId]);
    return (int)($stmt->fetchColumn() ?: 0);
}

function import_map_save(string $source, string $entity, string $externalId, int $localId): void
{
    $pdo = db();
    $stmt = $pdo->prepare('SELECT id FROM import_map WHERE source = ? AND entity = ? AND external_id = ?');
    $stmt->execute([$source, $entity, $externalId]);
    $id = (int)($stmt->fetchColumn() ?: 0);
    if ($id > 0) {
        $pdo->prepare('UPDATE import_map SET local_id = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$localId, $id]);
        return;
    }
    $pdo->prepare('INSERT INTO import_map (source, entity, external_id, local_id, updated_at) VALUES (?,?,?,?,NOW())')
        ->execute([$source, $entity, $externalId, $localId]);
}

try {
    if (!litepms_enabled()) {
        throw new RuntimeException('Не заданы LITEPMS_LOGIN и LITEPMS_HASH.');
    }
    $hotel = litepms_call('getHotelInfo')['data'] ?? [];
    $title = trim((string)($hotel['title'] ?? 'Lite PMS'));
    $title = preg_replace('/\s+/u', ' ', $title) ?? $title;
    say('Объект: ' . $title);

    $pdo = db();
    // 1. Локация
    $locationId = 0;
    if ($locationArg > 0) {
        $stmt = $pdo->prepare('SELECT id, name FROM locations WHERE id = ?');
        $stmt->execute([$locationArg]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Локация ' . $locationArg . ' не найдена.');
        }
        $locationId = (int)$row['id'];
        say('Локация: взята существующая #' . $locationId . ' «' . $row['name'] . '»');
    } else {
        $locationId = import_map_id('litepms', 'location', 'hotel');
        if ($locationId <= 0) {
            foreach ($pdo->query('SELECT id, name FROM locations') as $row) {
                if (norm_name((string)$row['name']) === norm_name($title)) {
                    $locationId = (int)$row['id'];
                    break;
                }
            }
        }
        if ($locationId > 0) {
            say('Локация: найдена #' . $locationId);
        } else {
            say('Локация: будет создана «' . $title . '»');
            if ($apply) {
                $pdo->prepare('INSERT INTO locations (name) VALUES (?)')->execute([$title]);
                $locationId = (int)$pdo->lastInsertId();
                import_map_save('litepms', 'location', 'hotel', $locationId);
                say('  → создана #' . $locationId);
            }
        }
    }
    if ($locationId > 0 && $apply) {
        import_map_save('litepms', 'location', 'hotel', $locationId);
        $profileId = object_profile_ensure_for_location($locationId, $title, 1);
        object_profile_update($profileId, ['address' => (string)($hotel['address'] ?? '')]);
        say('  профиль объекта #' . $profileId . ', адрес: ' . ($hotel['address'] ?? '—'));
    }

    // 2. Категории и номера из Lite PMS
    $categories = litepms_call('getCategories')['data'] ?? [];
    $rooms = litepms_call('getRooms')['data'] ?? [];
    say('Категорий в Lite PMS: ' . count($categories) . ', номеров: ' . count($rooms));

    $hourlyCount = 0;
    foreach ($rooms as $r) {
        if ((string)($r['hourly'] ?? '0') === '1') {
            $hourlyCount++;
        }
    }
    say('Почасовых номеров: ' . $hourlyCount);

    if ($locationId <= 0) {
        say('Локации ещё нет — в dry-run дальше только счётчики плана.');
    }

    // Направления: суточное всегда, почасовое — если есть почасовые номера.
    $dirs = [];
    $stmt = $pdo->prepare('SELECT id, kind FROM directions WHERE location_id = ?');
    $stmt->execute([$locationId > 0 ? $locationId : 0]);
    foreach ($stmt->fetchAll() as $d) {
        $dirs[(string)$d['kind']] = (int)$d['id'];
    }
    foreach ([['DAY', 'Номерной фонд'], ['HOUR', 'Почасово']] as [$kind, $name]) {
        if ($kind === 'HOUR' && $hourlyCount === 0) {
            continue;
        }
        if (isset($dirs[$kind])) {
            say('Направление ' . $kind . ': есть #' . $dirs[$kind]);
            continue;
        }
        say('Направление ' . $kind . ': будет создано «' . $name . '»');
        if ($apply) {
            $pdo->prepare('INSERT INTO directions (location_id, name, kind) VALUES (?,?,?)')
                ->execute([$locationId, $name, $kind]);
            $dirs[$kind] = (int)$pdo->lastInsertId();
            say('  → создано #' . $dirs[$kind]);
        }
    }

    // Профиль объекта (один на локацию) — родитель для категорий.
    $profileId = 0;
    if ($locationId > 0) {
        $stmt = $pdo->prepare('SELECT id FROM objects WHERE location_id = ? ORDER BY id LIMIT 1');
        $stmt->execute([$locationId]);
        $profileId = (int)($stmt->fetchColumn() ?: 0);
    }

    // Во сколько комнат и какая вместимость — по номерам этой категории,
    // потому что в самой категории вместимости нет.
    $catStats = [];
    foreach ($rooms as $r) {
        $c = (string)($r['cat_id'] ?? '');
        if ($c === '') {
            continue;
        }
        $catStats[$c]['person'] = max($catStats[$c]['person'] ?? 0, (int)($r['person'] ?? 0));
        $catStats[$c]['children'] = max($catStats[$c]['children'] ?? 0, (int)($r['children'] ?? 0));
        $price = (float)($r['price'] ?? 0);
        if ($price > 0 && ($catStats[$c]['price'] ?? 0) === 0.0) {
            $catStats[$c]['price'] = $price;
        }
    }

    // Категории → room_types
    $catPlan = ['new' => 0, 'upd' => 0, 'skip' => 0];
    $catLocal = [];
    foreach ($categories as $cat) {
        $ext = (string)$cat['id'];
        $name = trim((string)($cat['name'] ?? ''));
        if ($name === '') {
            $catPlan['skip']++;
            say('  категория ' . $ext . ': без названия, пропуск');
            continue;
        }
        $descr = trim((string)preg_replace('/\s+/u', ' ', strip_tags(str_replace('<br', "\n<br", (string)($cat['descr'] ?? '')))) ?? '');
        $descr = mb_substr($descr, 0, 2000);
        $capAdults = max(1, (int)($catStats[$ext]['person'] ?? 2));
        $capChildren = max(0, (int)($catStats[$ext]['children'] ?? 0));
        $basePrice = (float)($catStats[$ext]['price'] ?? 0);

        $localId = import_map_id('litepms', 'category', $ext);
        if ($localId > 0) {
            $catPlan['upd']++;
            if ($apply) {
                $pdo->prepare('UPDATE room_types SET name = ?, code = ?, capacity_adults = ?, capacity_children = ?, description = ? WHERE id = ?')
                    ->execute([$name, $ext, $capAdults, $capChildren, $descr !== '' ? $descr : null, $localId]);
            }
        } else {
            $catPlan['new']++;
            if ($apply && $profileId > 0) {
                $pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children, base_price, description, active)
                    VALUES (?,?,?,?,?,?,?,1)')
                    ->execute([$profileId, $name, $ext, $capAdults, $capChildren, $basePrice, $descr !== '' ? $descr : null]);
                $localId = (int)$pdo->lastInsertId();
                import_map_save('litepms', 'category', $ext, $localId);
            }
        }
        if ($localId > 0) {
            $catLocal[$ext] = $localId;
        }
    }
    say('Категории: новых ' . $catPlan['new'] . ', обновлено ' . $catPlan['upd'] . ', пропущено ' . $catPlan['skip']);

    // Номера → rooms
    $roomPlan = ['new' => 0, 'upd' => 0, 'archive' => 0, 'no_cat' => 0, 'no_dir' => 0];
    foreach ($rooms as $r) {
        $ext = (string)($r['id'] ?? '');
        if ($ext === '') {
            continue;
        }
        $catExt = (string)($r['cat_id'] ?? '');
        $typeId = $catLocal[$catExt] ?? import_map_id('litepms', 'category', $catExt);
        $hourly = (string)($r['hourly'] ?? '0') === '1';
        $dirId = $dirs[$hourly ? 'HOUR' : 'DAY'] ?? 0;
        $name = trim((string)($r['name'] ?? ''));
        if ($name === '') {
            $name = 'Номер ' . $ext;
        }
        $status = (string)($r['active'] ?? '1') === '1' ? 'ACTIVE' : 'ARCHIVE';
        $floor = (string)($r['floor_id'] ?? '0');
        $sort = (int)($r['sort'] ?? 100);
        $hourlyPrice = (float)($r['price'] ?? 0);

        if ($typeId <= 0) {
            $roomPlan['no_cat']++;
            say('  номер ' . $ext . ' «' . $name . '»: категория ' . $catExt . ' не найдена, пропуск');
            continue;
        }
        if ($dirId <= 0) {
            $roomPlan['no_dir']++;
        }
        $localId = import_map_id('litepms', 'room', $ext);
        if ($status === 'ARCHIVE') {
            $roomPlan['archive']++;
        }
        if ($localId > 0) {
            $roomPlan['upd']++;
            if ($apply) {
                $pdo->prepare('UPDATE rooms SET room_type_id = ?, direction_id = ?, name = ?, floor = ?, status = ?, sort = ?, hourly_enabled = ?, hourly_price = ? WHERE id = ?')
                    ->execute([$typeId, $dirId > 0 ? $dirId : null, $name, $floor, $status, $sort, $hourly ? 1 : 0, $hourlyPrice, $localId]);
            }
        } else {
            $roomPlan['new']++;
            if ($apply && $dirId > 0) {
                $pdo->prepare('INSERT INTO rooms (room_type_id, direction_id, name, floor, status, sort, hourly_enabled, hourly_price)
                    VALUES (?,?,?,?,?,?,?,?)')
                    ->execute([$typeId, $dirId, $name, $floor, $status, $sort, $hourly ? 1 : 0, $hourlyPrice]);
                $localId = (int)$pdo->lastInsertId();
                import_map_save('litepms', 'room', $ext, $localId);
            }
        }
    }
    say('Номера: новых ' . $roomPlan['new'] . ', обновлено ' . $roomPlan['upd']
        . ', из них архивных ' . $roomPlan['archive']
        . ', без категории ' . $roomPlan['no_cat'] . ', без направления ' . $roomPlan['no_dir']);

    say($apply ? 'Готово (запись выполнена).' : 'Dry-run: в базу ничего не записано. Запустите с --apply.');
} catch (Throwable $e) {
    fwrite(STDERR, 'ОШИБКА: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
