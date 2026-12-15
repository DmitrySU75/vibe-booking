<?php
declare(strict_types=1);

/**
 * Заполнение тарифов из действующих цен.
 *
 * Для каждой локации с категориями создаётся тариф по умолчанию «Основной»,
 * в него переносятся сезонные периоды (rate_periods): общие, по локации и по категории.
 * Затем цены сверяются: расчёт по тарифу должен совпадать с действующим расчётом.
 *
 * Запуск: php bin/fill_tariffs.php            — план без записи (dry-run)
 *         php bin/fill_tariffs.php --apply    — записать и проверить
 */

$apply = in_array('--apply', $argv, true);

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;
require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/domain.php';

$pdo = db();
echo 'База: ' . db_driver() . ($apply ? ' · режим записи' : ' · только план (--apply для записи)') . PHP_EOL;

/** Локация категории. */
function fill_type_location(int $typeId): int
{
    $stmt = db()->prepare('SELECT o.location_id FROM room_types t
        LEFT JOIN objects o ON o.id = t.object_id WHERE t.id = ?');
    $stmt->execute([$typeId]);
    return (int)($stmt->fetchColumn() ?: 0);
}

// 1. Локации, где есть категории.
$locations = [];
foreach (db()->query('SELECT t.id, t.name FROM room_types t
        JOIN objects o ON o.id = t.object_id
        WHERE o.location_id IS NOT NULL ORDER BY t.id') as $row) {
    $locations[fill_type_location((int)$row['id'])] = true;
}
$locations = array_keys($locations);
sort($locations);
if (!$locations) {
    echo 'Нет категорий с локациями — заполнять нечего.' . PHP_EOL;
    exit(1);
}

// 2. Тариф по умолчанию для каждой локации.
$tariffByLocation = [];
foreach ($locations as $locId) {
    $found = null;
    foreach (tariffs_all($locId, false) as $t) {
        if ((int)$t['is_default']) {
            $found = $t;
            break;
        }
    }
    if ($found) {
        $tariffByLocation[$locId] = (int)$found['id'];
        echo "Локация $locId: тариф по умолчанию уже есть (id {$found['id']}, «{$found['name']}»)" . PHP_EOL;
        continue;
    }
    if (!$apply) {
        echo "Локация $locId: будет создан тариф «Основной»" . PHP_EOL;
        // Отрицательный id — только для плана, без записи в базу.
        $tariffByLocation[$locId] = -$locId;
        continue;
    }
    db()->prepare('INSERT INTO tariffs (location_id, name, description, active, is_default, sort, min_stay,
        max_stay, arrive_days, depart_days, days_before_arrival, prepay_pct)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$locId, 'Основной', 'Заполнен из действующих цен', 1, 1, 10, 1, 0, '', '', 0, 0]);
    $tariffByLocation[$locId] = (int)db()->lastInsertId();
    echo "Локация $locId: создан тариф «Основной» (id {$tariffByLocation[$locId]})" . PHP_EOL;
}

// 3. Перенос сезонных периодов в тарифы.
$periods = db()->query('SELECT * FROM rate_periods ORDER BY priority ASC, id ASC')->fetchAll();
$exists = db()->prepare('SELECT COUNT(*) FROM tariff_periods WHERE tariff_id = ? AND
    COALESCE(room_type_id, 0) = ? AND date_from = ? AND date_to = ? AND price = ?');
$insert = db()->prepare('INSERT INTO tariff_periods (tariff_id, room_type_id, name, date_from, date_to, price, priority)
    VALUES (?,?,?,?,?,?,?)');

$planned = 0;
$written = 0;
foreach ($periods as $p) {
    $targets = [];
    if ((int)($p['room_type_id'] ?? 0) > 0) {
        $loc = fill_type_location((int)$p['room_type_id']);
        if (isset($tariffByLocation[$loc])) {
            $targets[] = [$tariffByLocation[$loc], (int)$p['room_type_id']];
        }
    } elseif ((int)($p['location_id'] ?? 0) > 0) {
        $loc = (int)$p['location_id'];
        if (isset($tariffByLocation[$loc])) {
            $targets[] = [$tariffByLocation[$loc], null];
        }
    } else {
        foreach ($tariffByLocation as $tariffId) {
            $targets[] = [$tariffId, null];
        }
    }
    foreach ($targets as [$tariffId, $typeId]) {
        if ($tariffId > 0) {
            $exists->execute([$tariffId, (int)$typeId, $p['date_from'], $p['date_to'], $p['price']]);
        }
        if ($tariffId > 0 && (int)$exists->fetchColumn() > 0) {
            continue;
        }
        $planned++;
        echo sprintf('  + %s %s–%s · %s ₽%s%s',
            $typeId ? "категория $typeId" : 'все категории',
            $p['date_from'], $p['date_to'], $p['price'],
            $p['name'] !== '' ? ' · ' . $p['name'] : '',
            PHP_EOL);
        if ($apply) {
            $insert->execute([$tariffId, $typeId, (string)$p['name'], $p['date_from'], $p['date_to'],
                $p['price'], (int)$p['priority']]);
            $written++;
        }
    }
}
echo 'Периодов к переносу: ' . $planned . ($apply ? ", записано: $written" : '') . PHP_EOL;

// 4. Сверка: расчёт по тарифу должен совпадать с действующим расчётом цены.
if (!$apply) {
    echo 'Сверка выполняется после записи (--apply).' . PHP_EOL;
    exit(0);
}
$types = db()->query('SELECT id, name FROM room_types ORDER BY id')->fetchAll();
$checked = 0;
$mismatches = 0;
foreach ($types as $t) {
    $typeId = (int)$t['id'];
    $loc = fill_type_location($typeId);
    if (!isset($tariffByLocation[$loc])) {
        continue;
    }
    $tariffId = $tariffByLocation[$loc];
    $stmt = db()->prepare('SELECT date_from, date_to FROM rate_periods
        WHERE room_type_id = ? OR (room_type_id IS NULL AND (location_id = ? OR location_id IS NULL))
        ORDER BY date_from LIMIT 6');
    $stmt->execute([$typeId, $loc]);
    $ranges = $stmt->fetchAll() ?: [];
    $ranges[] = ['date_from' => date('Y-m-d'), 'date_to' => date('Y-m-d', strtotime('+3 days'))];
    foreach ($ranges as $r) {
        $in = (string)$r['date_from'];
        $out = date('Y-m-d', strtotime((string)$r['date_to'] . ' +1 day'));
        $base = rates_for_stay($typeId, $in, $out);
        $quote = tariff_quote($tariffId, $typeId, $in, $out, 2);
        $checked++;
        if (!$quote['available']) {
            $mismatches++;
            echo "  ! категория $typeId ($in–$out): тариф недоступен — {$quote['reason']}" . PHP_EOL;
            continue;
        }
        foreach ($base as $day => $price) {
            $byTariff = (float)($quote['nights'][$day] ?? 0);
            if (abs($byTariff - (float)$price) > 0.01) {
                $mismatches++;
                echo "  ! категория $typeId, $day: цена $price, по тарифу $byTariff" . PHP_EOL;
            }
        }
    }
}
echo 'Сверка: диапазонов ' . $checked . ', расхождений ' . $mismatches . PHP_EOL;
exit($mismatches === 0 ? 0 : 2);
