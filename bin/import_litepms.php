<?php
declare(strict_types=1);

/**
 * Перенос справочника «База отдыха Энергетик» из Lite PMS.
 *
 *   php bin/import_litepms.php                       # план без записи
 *   php bin/import_litepms.php --apply               # записать
 *   php bin/import_litepms.php --apply --location=5  # взять готовую локацию
 *   php bin/import_litepms.php --apply --all         # вместе с почасовыми услугами
 *
 * Категории делятся на два направления: «Номерной фонд» и «Глэмпинг».
 * Категории вне списка (сауна, залы, беседки, сертификаты, аренда) по умолчанию
 * не переносятся: это услуги, а не номера. Повторный запуск обновляет
 * найденные записи по import_map, а не создаёт дубли.
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/settings.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/litepms.php';

/** Категории Lite PMS → направление в нашей системе. */
const LITEPMS_GROUPS = [
    'Номерной фонд' => ['11400', '11387', '11399', '11390', '11388', '11389'],
    'Глэмпинг'      => ['12966', '12552', '11386', '12551', '11385'],
];

$apply = in_array('--apply', $argv, true);
$allCategories = in_array('--all', $argv, true);
$locationArg = 0;
$locationName = '';
foreach ($argv as $arg) {
    if (preg_match('/^--location=(\d+)$/', $arg, $m)) {
        $locationArg = (int)$m[1];
    } elseif (str_starts_with($arg, '--location-name=')) {
        $locationName = trim(mb_substr($arg, 16));
    }
}

function say(string $msg): void
{
    echo $msg . PHP_EOL;
}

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
        $pdo->prepare('UPDATE import_map SET local_id = ?, updated_at = NOW() WHERE id = ?')->execute([$localId, $id]);
        return;
    }
    $pdo->prepare('INSERT INTO import_map (source, entity, external_id, local_id, updated_at) VALUES (?,?,?,?,NOW())')
        ->execute([$source, $entity, $externalId, $localId]);
}

/** Категория → название группы; null, если категория не переносится. */
function group_for_category(string $catId, bool $all): ?string
{
    foreach (LITEPMS_GROUPS as $group => $ids) {
        if (in_array($catId, $ids, true)) {
            return $group;
        }
    }
    return $all ? 'Прочее' : null;
}

/** Самое частое значение в списке (при равенстве — меньшее). */
function most_common(array $values): int
{
    if (!$values) {
        return 0;
    }
    $counts = array_count_values(array_map('intval', $values));
    arsort($counts);
    $best = array_key_first($counts);
    foreach ($counts as $value => $count) {
        if ($count === $counts[$best] && $value < $best) {
            $best = $value;
        }
    }
    return (int)$best;
}

try {
    if (!litepms_enabled()) {
        throw new RuntimeException('Не заданы LITEPMS_LOGIN и LITEPMS_HASH.');
    }
    $hotel = litepms_call('getHotelInfo')['data'] ?? [];
    $title = trim((string)($hotel['title'] ?? 'Lite PMS'));
    $title = preg_replace('/\s+/u', ' ', $title) ?? $title;
    say('Объект в Lite PMS: ' . $title);

    $pdo = db();
    $locationId = 0;
    if ($locationArg > 0) {
        $stmt = $pdo->prepare('SELECT id, name FROM locations WHERE id = ?');
        $stmt->execute([$locationArg]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Локация ' . $locationArg . ' не найдена.');
        }
        $locationId = (int)$row['id'];
        say('Локация: #' . $locationId . ' «' . $row['name'] . '» (задана вручную)');
    } else {
        $locationId = import_map_id('litepms', 'location', 'hotel');
        $wanted = $locationName !== '' ? [$locationName, $title] : [$title];
        if ($locationId <= 0) {
            foreach ($pdo->query('SELECT id, name FROM locations') as $row) {
                foreach ($wanted as $candidate) {
                    if (norm_name((string)$row['name']) === norm_name($candidate)) {
                        $locationId = (int)$row['id'];
                        break 2;
                    }
                }
            }
        }
        if ($locationId > 0) {
            say('Локация: найдена #' . $locationId);
        } else {
            say('Локация: будет создана «' . ($locationName !== '' ? $locationName : $title) . '»');
            if ($apply) {
                $pdo->prepare('INSERT INTO locations (name) VALUES (?)')
                    ->execute([$locationName !== '' ? $locationName : $title]);
                $locationId = (int)$pdo->lastInsertId();
                import_map_save('litepms', 'location', 'hotel', $locationId);
                say('  → создана #' . $locationId);
            }
        }
    }

    $profileId = 0;
    if ($locationId > 0 && $apply) {
        import_map_save('litepms', 'location', 'hotel', $locationId);
        $profileId = object_profile_ensure_for_location($locationId, $title, 1);
        object_profile_update($profileId, ['address' => (string)($hotel['address'] ?? '')]);
        say('  профиль объекта #' . $profileId . ', адрес: ' . ($hotel['address'] ?? '—'));
    } elseif ($locationId > 0) {
        $stmt = $pdo->prepare('SELECT id FROM objects WHERE location_id = ? ORDER BY id LIMIT 1');
        $stmt->execute([$locationId]);
        $profileId = (int)($stmt->fetchColumn() ?: 0);
    }

    $categories = litepms_call('getCategories')['data'] ?? [];
    $rooms = litepms_call('getRooms')['data'] ?? [];

    // Категории, которые реально переносим, и их группа.
    $catGroup = [];
    $catNames = [];
    foreach ($categories as $cat) {
        $id = (string)$cat['id'];
        $group = group_for_category($id, $allCategories);
        if ($group === null) {
            continue;
        }
        $catGroup[$id] = $group;
        $catNames[$id] = trim((string)($cat['name'] ?? ''));
    }
    say('Категорий к переносу: ' . count($catGroup) . ' из ' . count($categories));

    // Направления (по одному на группу).
    $dirIds = [];
    $stmt = $pdo->prepare('SELECT id, name FROM directions WHERE location_id = ?');
    $stmt->execute([$locationId > 0 ? $locationId : 0]);
    $existingDirs = [];
    foreach ($stmt->fetchAll() as $d) {
        $existingDirs[norm_name((string)$d['name'])] = (int)$d['id'];
    }
    foreach (array_unique(array_values($catGroup)) as $group) {
        if (isset($existingDirs[norm_name($group)])) {
            $dirIds[$group] = $existingDirs[norm_name($group)];
            say('Направление «' . $group . '»: есть #' . $dirIds[$group]);
            continue;
        }
        say('Направление «' . $group . '»: будет создано');
        if ($apply && $locationId > 0) {
            $pdo->prepare('INSERT INTO directions (location_id, name, kind) VALUES (?,?,' . "'DAY'" . ')')
                ->execute([$locationId, $group]);
            $dirIds[$group] = (int)$pdo->lastInsertId();
            say('  → создано #' . $dirIds[$group]);
        }
    }

    // Вместимость и цена категории — по её номерам.
    $catStats = [];
    $roomsByCat = [];
    foreach ($rooms as $r) {
        $c = (string)($r['cat_id'] ?? '');
        if ($c === '' || !isset($catGroup[$c])) {
            continue;
        }
        $roomsByCat[$c][] = $r;
        $catStats[$c]['persons'][] = (int)($r['person'] ?? 0);
        $catStats[$c]['children'][] = (int)($r['children'] ?? 0);
        $price = (float)($r['price'] ?? 0);
        if ($price > 0 && ($catStats[$c]['price'] ?? 0) === 0.0) {
            $catStats[$c]['price'] = $price;
        }
    }

    // Категории → room_types
    $catPlan = ['new' => 0, 'upd' => 0, 'skip' => 0];
    $catLocal = [];
    foreach ($catGroup as $ext => $group) {
        $ext = (string)$ext;
        $name = $catNames[$ext] ?? '';
        if ($name === '') {
            $catPlan['skip']++;
            say('  категория ' . $ext . ': без названия, пропуск');
            continue;
        }
        $descr = '';
        foreach ($categories as $cat) {
            if ((string)$cat['id'] === $ext) {
                $descr = trim((string)preg_replace('/\s+/u', ' ', strip_tags((string)($cat['descr'] ?? ''))) ?? '');
                break;
            }
        }
        $descr = mb_substr($descr, 0, 2000);
        // Вместимость берём из названия категории («4-местный номер»), оно точнее
        // поля person: там встречаются доп. места. Иначе — по большинству номеров.
        $capAdults = preg_match('/(\d+)-местн/u', $name, $m)
            ? max(1, (int)$m[1])
            : max(1, most_common($catStats[$ext]['persons'] ?? []));
        $capChildren = max(0, most_common($catStats[$ext]['children'] ?? []));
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
    $roomPlan = ['new' => 0, 'upd' => 0, 'archive' => 0, 'skip' => 0];
    $perDir = [];
    foreach ($roomsByCat as $ext => $list) {
        $ext = (string)$ext;
        $group = $catGroup[$ext] ?? '';
        $dirId = $dirIds[$group] ?? 0;
        $typeId = $catLocal[$ext] ?? import_map_id('litepms', 'category', $ext);
        foreach ($list as $r) {
            $rid = (string)($r['id'] ?? '');
            if ($rid === '') {
                continue;
            }
            if ($typeId <= 0 || $dirId <= 0) {
                $roomPlan['skip']++;
                continue;
            }
            $name = trim((string)($r['name'] ?? ''));
            if ($name === '') {
                $name = 'Номер ' . $rid;
            }
            $status = (string)($r['active'] ?? '1') === '1' ? 'ACTIVE' : 'ARCHIVE';
            $floor = (string)($r['floor_id'] ?? '0');
            $sort = (int)($r['sort'] ?? 100);
            $hourly = (string)($r['hourly'] ?? '0') === '1';
            $hourlyPrice = (float)($r['price'] ?? 0);
            if ($status === 'ARCHIVE') {
                $roomPlan['archive']++;
            }
            $perDir[$group] = ($perDir[$group] ?? 0) + 1;

            $localId = import_map_id('litepms', 'room', $rid);
            if ($localId > 0) {
                $roomPlan['upd']++;
                if ($apply) {
                    $pdo->prepare('UPDATE rooms SET room_type_id = ?, direction_id = ?, name = ?, floor = ?, status = ?, sort = ?, hourly_enabled = ?, hourly_price = ? WHERE id = ?')
                        ->execute([$typeId, $dirId, $name, $floor, $status, $sort, $hourly ? 1 : 0, $hourlyPrice, $localId]);
                }
            } else {
                $roomPlan['new']++;
                if ($apply) {
                    $pdo->prepare('INSERT INTO rooms (room_type_id, direction_id, name, floor, status, sort, hourly_enabled, hourly_price)
                        VALUES (?,?,?,?,?,?,?,?)')
                        ->execute([$typeId, $dirId, $name, $floor, $status, $sort, $hourly ? 1 : 0, $hourlyPrice]);
                    $localId = (int)$pdo->lastInsertId();
                    import_map_save('litepms', 'room', $rid, $localId);
                }
            }
        }
    }
    say('Номера: новых ' . $roomPlan['new'] . ', обновлено ' . $roomPlan['upd']
        . ', архивных ' . $roomPlan['archive'] . ', пропущено ' . $roomPlan['skip']);
    foreach ($perDir as $group => $count) {
        say('  ' . $group . ': ' . $count . ' номеров');
    }

    say($apply ? 'Готово (запись выполнена).' : 'Dry-run: в базу ничего не записано. Запустите с --apply.');
} catch (Throwable $e) {
    fwrite(STDERR, 'ОШИБКА: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
