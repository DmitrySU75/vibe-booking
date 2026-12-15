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
    $serviceNames = [];
    try {
        foreach (litepms_call('getServices')['data'] ?? [] as $service) {
            $serviceNames[(string)$service['id']] = trim((string)($service['title'] ?? ''));
        }
    } catch (Throwable $e) {
        say('  доп. услуги недоступны: ' . $e->getMessage());
    }
    foreach ($rooms as $r) {
        $c = (string)($r['cat_id'] ?? '');
        if ($c === '' || !isset($catGroup[$c])) {
            continue;
        }
        $roomsByCat[$c][] = $r;
        // Основные + дополнительные места = сколько гостей реально можно поселить.
        $catStats[$c]['guests'][] = (int)($r['person'] ?? 0) + (int)($r['person_add'] ?? 0);
        $catStats[$c]['children'][] = (int)($r['children'] ?? 0);
        $addPrice = (float)($r['person_add_price'] ?? 0);
        if ($addPrice > 0) {
            $catStats[$c]['add_price'][] = $addPrice;
        }
        $area = (float)($r['area'] ?? 0);
        if ($area > 0) {
            $catStats[$c]['area'][] = $area;
        }
        if ((int)($r['price_per_person'] ?? 0) === 1) {
            $catStats[$c]['per_person'] = true;
        }
        $price = (float)($r['price'] ?? 0);
        if ($price > 0) {
            $catStats[$c]['prices'][] = $price;
        }
        // Удобства и услуги номера приходят сериализованным списком id.
        foreach (['services', 'comfort'] as $field) {
            $raw = (string)($r[$field] ?? '');
            if ($raw !== '' && preg_match_all('/s:\d+:"(\d+)"/', $raw, $m)) {
                foreach ($m[1] as $serviceId) {
                    $title = $serviceNames[$serviceId] ?? '';
                    if ($title !== '') {
                        $catStats[$c]['services'][$title] = true;
                    }
                }
            }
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
        // Основные места — из названия («6-и местный глэмп дом»), дополнительные —
        // остаток гостей из карточек номеров. Складывать их нельзя: «6+1» — это
        // шесть основных мест и одно дополнительное.
        $maxGuests = $catStats[$ext]['guests'] ? max($catStats[$ext]['guests']) : 0;
        $capAdults = capacity_main_from_name($name);
        if ($capAdults < 1) {
            $capAdults = max(1, $maxGuests);
        }
        $capExtra = max(0, $maxGuests - $capAdults);
        $capChildren = max(0, most_common($catStats[$ext]['children'] ?? []));
        // Цена доп. места — отдельное свойство LitePMS, у нас фиксированная цена категории.
        $extraPrice = max(0, most_common($catStats[$ext]['add_price'] ?? []));

        $priceList = $catStats[$ext]['prices'] ?? [];
        $basePrice = $priceList ? most_common($priceList) : 0;

        // Что в Lite PMS задано отдельными свойствами, у нас живёт в описании:
        // площадь, цена доп. места, доп. услуги номера.
        $notes = [];
        if (!empty($catStats[$ext]['area'])) {
            $notes[] = 'Площадь: ' . rtrim(rtrim(number_format(max($catStats[$ext]['area']), 1, '.', ''), '0'), '.') . ' м²';
        }
        if (!empty($catStats[$ext]['add_price'])) {
            $notes[] = 'Доп. место: ' . number_format(most_common($catStats[$ext]['add_price']), 0, '.', ' ') . ' ₽/сутки';
        }
        if (!empty($catStats[$ext]['per_person'])) {
            $notes[] = 'Цена указана за человека';
        }
        if (!empty($catStats[$ext]['services'])) {
            $notes[] = 'Услуги номера: ' . implode(', ', array_keys($catStats[$ext]['services']));
        }
        $descr = trim($descr . ($notes ? "\n" . implode('. ', $notes) . '.' : ''));
        $localId = import_map_id('litepms', 'category', $ext);
        if ($localId <= 0 && $profileId > 0) {
            // Совпадение по названию внутри объекта: не плодим дубль, если такая
            // категория уже заведена руками.
            $find = $pdo->prepare('SELECT id FROM room_types WHERE object_id = ? AND name = ? ORDER BY id LIMIT 1');
            $find->execute([$profileId, $name]);
            $found = (int)($find->fetchColumn() ?: 0);
            if ($found > 0) {
                $localId = $found;
                if ($apply) {
                    import_map_save('litepms', 'category', $ext, $localId);
                }
                say('  категория «' . $name . '» уже есть в объекте — привязана #' . $localId);
            }
        }
        if ($localId > 0) {
            $catPlan['upd']++;
            if ($apply) {
                $pdo->prepare('UPDATE room_types SET name = ?, code = ?, capacity_adults = ?, capacity_children = ?, capacity_extra = ?, base_price = ?, extra_price = ?, description = ? WHERE id = ?')
                    ->execute([$name, $ext, $capAdults, $capChildren, $capExtra, $basePrice, $extraPrice, $descr !== '' ? $descr : null, $localId]);
            }
        } else {
            $catPlan['new']++;
            if ($apply && $profileId > 0) {
                $pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children, capacity_extra, base_price, extra_price, description, active)
                    VALUES (?,?,?,?,?,?,?,?,?,1)')
                    ->execute([$profileId, $name, $ext, $capAdults, $capChildren, $capExtra, $basePrice, $extraPrice, $descr !== '' ? $descr : null]);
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
        // В плане категории ещё не созданы: номер всё равно попадёт в справочник,
        // поэтому показываем его как новый, а не «пропущенный».
        $typeWillExist = $typeId > 0 || (!$apply && ($catNames[$ext] ?? '') !== '');
        foreach ($list as $r) {
            $rid = (string)($r['id'] ?? '');
            if ($rid === '') {
                continue;
            }
            if (!$typeWillExist || $dirId <= 0) {
                $roomPlan['skip']++;
                continue;
            }
            $name = trim((string)($r['name'] ?? ''));
            if ($name === '') {
                $name = 'Номер ' . $rid;
            }
            $status = (string)($r['active'] ?? '1') === '1' ? 'ACTIVE' : 'ARCHIVE';
            // В Lite PMS этаж — ссылка на справочник, его названия API не отдаёт.
            // Этаж берём из имени номера, если он там указан: «315 (1 этаж)».
            $floor = '';
            if (preg_match('/\((\d+)\s*этаж/u', $name, $fm)) {
                $floor = $fm[1];
            }
            $sort = (int)($r['sort'] ?? 100);
            $hourly = (string)($r['hourly'] ?? '0') === '1';
            $hourlyPrice = (float)($r['price'] ?? 0);
            if ($status === 'ARCHIVE') {
                $roomPlan['archive']++;
            }
            $perDir[$group] = ($perDir[$group] ?? 0) + 1;

            $localId = import_map_id('litepms', 'room', $rid);
            if ($localId <= 0) {
                $findRoom = $pdo->prepare('SELECT id FROM rooms WHERE room_type_id = ? AND name = ? ORDER BY id LIMIT 1');
                $findRoom->execute([$typeId, $name]);
                $foundRoom = (int)($findRoom->fetchColumn() ?: 0);
                if ($foundRoom > 0) {
                    $localId = $foundRoom;
                    if ($apply) {
                        import_map_save('litepms', 'room', $rid, $localId);
                    }
                }
            }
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

    /** Тарифы: базовая цена будней и наценка выходных. */
    $rates = litepms_call('getRates')['data'] ?? [];
    $tariffs = [];
    foreach ($rates as $rate) {
        $title = trim((string)($rate['title'] ?? ''));
        $base = trim(preg_replace('/\s*\(.*$/u', '', $title) ?? $title);
        if ($base === '') {
            continue;
        }
        $tariffs[] = [
            'id'      => (string)$rate['id'],
            'title'   => $title,
            'base'    => $base,
            'active'  => (int)($rate['active'] ?? 0) === 1,
            'mon'     => (float)($rate['mon'] ?? 0),
            'thu'     => (float)($rate['thu'] ?? 0),
            'fri'     => (float)($rate['fri'] ?? 0),
            'sat'     => (float)($rate['sat'] ?? 0),
            'sun'     => (float)($rate['sun'] ?? 0),
            'min_stay' => (int)($rate['min_days'] ?? 0),
        ];
    }

    // Сопоставление тарифов категориям: сначала точное совпадение названия,
    // затем по словам. Тариф сопоставляется только одной категории.
    $tokensOf = function (string $text): array {
        $text = mb_strtolower($text);
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $text) ?: [];
        return array_values(array_filter($parts, fn($w) => $w !== ''));
    };
    $usedTariffs = [];
    $ratePlan = [];
    $pending = array_unique(array_values($catNames));
    foreach ($catNames as $extId => $catName) {
        foreach ($tariffs as $idx => $tariff) {
            if (isset($usedTariffs[$idx])) {
                continue;
            }
            if (norm_name($tariff['base']) === norm_name($catName)) {
                $ratePlan[(string)$extId] = $idx;
                $usedTariffs[$idx] = true;
                break;
            }
        }
    }
    foreach ($catNames as $extId => $catName) {
        if (isset($ratePlan[(string)$extId])) {
            continue;
        }
        $catTokens = $tokensOf($catName);
        $best = -1;
        $bestScore = PHP_INT_MIN;
        foreach ($tariffs as $idx => $tariff) {
            if (isset($usedTariffs[$idx])) {
                continue;
            }
            $tariffTokens = $tokensOf($tariff['base']);
            $common = count(array_intersect($catTokens, $tariffTokens));
            if ($common < 2) {
                continue;
            }
            // Чем полнее название тарифа покрыто названием категории, тем лучше;
            // скидочные тарифы — в последнюю очередь.
            $score = (int)round($common / max(1, count($tariffTokens)) * 100)
                + ($tariff['active'] ? 5 : 0)
                - (preg_match('/скидк|дисконт/ui', $tariff['title']) ? 50 : 0);
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $idx;
            }
        }
        if ($best >= 0) {
            $ratePlan[(string)$extId] = $best;
            $usedTariffs[$best] = true;
        }
    }

    $rateStats = ['set' => 0, 'missing' => 0];
    $missingNames = [];
    foreach ($catNames as $extId => $catName) {
        $extId = (string)$extId;
        $idx = $ratePlan[$extId] ?? null;
        $typeId = $catLocal[$extId] ?? import_map_id('litepms', 'category', $extId);
        if ($idx === null || ($typeId <= 0 && $apply)) {
            $rateStats['missing']++;
            $missingNames[] = $catName;
            continue;
        }
        $tariff = $tariffs[$idx];
        $base = $tariff['mon'] > 0 ? $tariff['mon'] : max($tariff['thu'], $tariff['sun']);
        if ($base <= 0) {
            $rateStats['missing']++;
            $missingNames[] = $catName;
            continue;
        }
        // Цена выходных — абсолютная, прямо из тарифа: проценты давали копейки.
        $weekendPrice = 0.0;
        if ($tariff['fri'] > 0 && $tariff['sat'] > 0 && abs($tariff['fri'] - $tariff['sat']) < 0.01) {
            $weekendPrice = $tariff['fri'];
        }
        if ($weekendPrice <= $base) {
            $weekendPrice = 0.0; // совпадает с буднями — отдельной цены нет
        }
        $rateStats['set']++;
        say(sprintf('  %-42s будни %s ₽, выходные %s, тариф «%s»%s',
            mb_substr($catName, 0, 42), number_format($base, 0, '.', ' '),
            $weekendPrice > 0 ? number_format($weekendPrice, 0, '.', ' ') . ' ₽' : 'как будни',
            $tariff['title'],
            $tariff['active'] ? '' : ' (неактивен)'));
        if ($apply && $typeId > 0) {
            $pdo->prepare('UPDATE room_types SET base_price = ?, weekend_price = ?, min_stay = ? WHERE id = ?')
                ->execute([$base, $weekendPrice, max(1, $tariff['min_stay']), $typeId]);
        }
    }
    say('Тарифы: цена проставлена ' . $rateStats['set'] . ', без тарифа ' . $rateStats['missing']
        . ($missingNames ? ' (' . implode(', ', array_slice($missingNames, 0, 5)) . ')' : ''));
    say('Сезонные цены (тарифные условия) API Lite PMS не отдаёт — действует базовая цена тарифа,'
        . ' как и в самом Lite PMS при несовпадении условий.');

    say($apply ? 'Готово (запись выполнена).' : 'Dry-run: в базу ничего не записано. Запустите с --apply.');
} catch (Throwable $e) {
    fwrite(STDERR, 'ОШИБКА: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
