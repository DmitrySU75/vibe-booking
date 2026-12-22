<?php
declare(strict_types=1);

/**
 * Синхронизация справочника услуг из LitePMS (GET /getServices).
 *
 *   php bin/sync_litepms_services.php                 # проверка
 *   php bin/sync_litepms_services.php --apply         # создать/обновить услуги
 *   php bin/sync_litepms_services.php --apply --link  # + привязать к категориям
 *
 * Сопоставление LitePMS → наши услуги хранится в import_map
 * (source = litepms, entity = service, external_id = ID услуги).
 * Существующие услуги обновляются по названию, цене и активности;
 * привязка к категориям (--link) делает услуги доступными при бронировании.
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/audit.php';
require __DIR__ . '/../src/companies.php';
require __DIR__ . '/../src/settings.php';
require __DIR__ . '/../src/scope.php';
require __DIR__ . '/../src/group.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/services.php';
require __DIR__ . '/../src/litepms.php';

$args = $argv ?? [];
$apply = in_array('--apply', $args, true);
$link = in_array('--link', $args, true);

if (!litepms_enabled()) {
    fwrite(STDERR, "Не заданы LITEPMS_LOGIN и LITEPMS_HASH.\n");
    exit(3);
}

/**
 * Тип цены LitePMS → наш тип.
 * 0 — фиксированная за раз; 3 и 5 в справочнике встречаются у питания
 * и парковки, то есть считаются на человека.
 */
$priceType = static function (string $liteType): string {
    return match ($liteType) {
        '3', '5' => 'PER_PERSON',
        default  => 'ONCE',
    };
};

try {
    $response = litepms_call('getServices', []);
} catch (Throwable $e) {
    fwrite(STDERR, 'Ошибка запроса: ' . $e->getMessage() . "\n");
    exit(4);
}

$rows = $response['data'] ?? [];
if (!is_array($rows) || $rows === []) {
    echo "LitePMS не вернул услуг.\n";
    exit(0);
}

echo "Услуг в LitePMS: " . count($rows) . "\n";
echo $apply ? "Режим: запись в базу\n" : "Режим: только чтение (для записи добавьте --apply)\n";

$pdo = db();
$findMap = $pdo->prepare("SELECT local_id FROM import_map
    WHERE source = 'litepms' AND entity = 'service' AND external_id = ?");
$findByName = $pdo->prepare('SELECT id FROM services WHERE name = ? LIMIT 1');
$insert = $pdo->prepare('INSERT INTO services (name, description, price, price_type, min_qty, max_qty,
    required, sort, active) VALUES (?,?,?,?,?,?,?,?,?)');
$update = $pdo->prepare('UPDATE services SET name = ?, description = ?, price = ?, price_type = ?,
    min_qty = ?, max_qty = ?, required = ?, sort = ?, active = ? WHERE id = ?');
$mapInsert = $pdo->prepare('INSERT INTO import_map (source, entity, external_id, local_id, updated_at)
    VALUES (?,?,?,?,NOW())');

$created = 0;
$updated = 0;
$unchanged = 0;
$localIds = [];
$preview = [];

foreach ($rows as $row) {
    $externalId = (string)($row['id'] ?? '');
    $name = trim((string)($row['title'] ?? ''));
    if ($externalId === '' || $name === '') {
        continue;
    }
    $data = [
        'name' => mb_substr($name, 0, 120),
        'description' => mb_substr((string)($row['descr'] ?? ''), 0, 2000),
        'price' => round((float)($row['price'] ?? 0), 2),
        'price_type' => $priceType((string)($row['price_type'] ?? '0')),
        'min_qty' => max(0, (int)($row['min_value'] ?? 0)),
        'max_qty' => max(1, (int)($row['max_value'] ?? 10) ?: 10),
        'required' => (int)($row['necessarily'] ?? 0) === 1 ? 1 : 0,
        'sort' => (int)($row['sort'] ?? 100),
        'active' => (int)($row['active'] ?? 1) === 1 ? 1 : 0,
    ];

    $findMap->execute([$externalId]);
    $localId = (int)$findMap->fetchColumn();
    if ($localId <= 0) {
        $findByName->execute([$data['name']]);
        $localId = (int)$findByName->fetchColumn();
    }

    if ($localId > 0) {
        $cur = $pdo->prepare('SELECT * FROM services WHERE id = ?');
        $cur->execute([$localId]);
        $existing = $cur->fetch();
        $same = $existing
            && (string)$existing['name'] === $data['name']
            && abs((float)$existing['price'] - $data['price']) < 0.005
            && (string)$existing['price_type'] === $data['price_type']
            && (int)$existing['active'] === $data['active'];
        if ($same) {
            $unchanged++;
        } else {
            $updated++;
            if ($apply) {
                $update->execute([...array_values($data), $localId]);
            }
        }
    } else {
        $created++;
        if ($apply) {
            $insert->execute(array_values($data));
            $localId = (int)$pdo->lastInsertId();
        }
    }

    if ($apply && $localId > 0 && $externalId !== '') {
        $mapInsert->execute(['litepms', 'service', $externalId, $localId]);
        $localIds[] = $localId;
    }
    if (count($preview) < 12) {
        $preview[] = [$data['name'], $data['price'], $data['price_type'], $data['active']];
    }
}

printf("Новых: %d, обновлено: %d, без изменений: %d\n", $created, $updated, $unchanged);
foreach ($preview as [$name, $price, $type, $active]) {
    printf("  %-45s %10.2f  %-12s %s\n", $name, $price, $type, $active ? 'активна' : 'скрыта');
}

if ($link && $apply) {
    $typeIds = array_map('intval', $pdo->query('SELECT id FROM room_types WHERE active = 1')
        ->fetchAll(PDO::FETCH_COLUMN));
    $allIds = array_map('intval', $pdo->query('SELECT id FROM services WHERE active = 1')
        ->fetchAll(PDO::FETCH_COLUMN));
    $ins = $pdo->prepare('INSERT INTO room_type_services (room_type_id, service_id) VALUES (?,?)');
    $added = 0;
    foreach ($typeIds as $typeId) {
        foreach ($allIds as $serviceId) {
            $chk = $pdo->prepare('SELECT COUNT(*) FROM room_type_services WHERE room_type_id = ? AND service_id = ?');
            $chk->execute([$typeId, $serviceId]);
            if ((int)$chk->fetchColumn() > 0) {
                continue;
            }
            $ins->execute([$typeId, $serviceId]);
            $added++;
        }
    }
    printf("Привязано услуг к категориям: %d (категорий %d, услуг %d)\n", $added, count($typeIds), count($allIds));
}

if (!$apply) {
    echo "\nПроверочный прогон завершён: база не изменена.\n";
    exit(0);
}

echo "\nГотово. Услуг в базе: " . (int)$pdo->query('SELECT COUNT(*) FROM services')->fetchColumn() . "\n";
