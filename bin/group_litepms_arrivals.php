<?php
declare(strict_types=1);

/**
 * Группировка уже импортированных броней в групповые заезды.
 *
 * Групповым считается заезд, где на один объект в одну и ту же дату
 * заезда и выезда приходится не меньше N активных броней (по умолчанию 3).
 *
 *   php bin/group_litepms_arrivals.php                 # только показать
 *   php bin/group_litepms_arrivals.php --apply         # создать группы
 *   php bin/group_litepms_arrivals.php --min=5 --apply # порог 5 броней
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

$args = $argv ?? [];
$apply = in_array('--apply', $args, true);
$min = 3;
foreach ($args as $arg) {
    if (preg_match('/^--min=(\d+)$/', (string)$arg, $m)) {
        $min = max(2, (int)$m[1]);
    }
}

$pdo = db();

$clusters = $pdo->prepare("SELECT object_id, date_in, date_out, COUNT(*) AS cnt
    FROM bookings
    WHERE status <> 'CANCELLED' AND (group_id IS NULL OR group_id = 0)
    GROUP BY object_id, date_in, date_out
    HAVING COUNT(*) >= ?
    ORDER BY date_in, object_id");
$clusters->execute([$min]);
$rows = $clusters->fetchAll();

printf("Порог: %d брони на один заезд. Кластеров найдено: %d\n", $min, count($rows));
echo $apply ? "Режим: запись\n" : "Режим: только чтение (для записи добавьте --apply)\n";

if (!$rows) {
    exit(0);
}

$itemsStmt = $pdo->prepare("SELECT id, code, guest_id, adults, children, total, status
    FROM bookings
    WHERE object_id = ? AND date_in = ? AND date_out = ? AND status <> 'CANCELLED'
      AND (group_id IS NULL OR group_id = 0)
    ORDER BY id");
$objectLoc = $pdo->prepare('SELECT location_id FROM objects WHERE id = ?');
$objectLocOk = true;
try {
    $objectLoc->execute([(int)$rows[0]['object_id']]);
    $objectLoc->fetchColumn();
} catch (Throwable $e) {
    $objectLocOk = false;
}

$totalItems = 0;
$totalSum = 0.0;
$createdGroups = 0;

foreach ($rows as $cluster) {
    $itemsStmt->execute([(int)$cluster['object_id'], $cluster['date_in'], $cluster['date_out']]);
    $items = $itemsStmt->fetchAll();
    $count = count($items);
    $sum = 0.0;
    $adults = 0;
    $children = 0;
    $prepaid = 0.0;
    foreach ($items as $item) {
        $sum += (float)$item['total'];
        $adults += (int)$item['adults'];
        $children += (int)$item['children'];
    }
    $totalItems += $count;
    $totalSum += $sum;

    $label = sprintf('%s → %s, объект %d: броней %d, сумма %.2f',
        $cluster['date_in'], $cluster['date_out'], (int)$cluster['object_id'], $count, $sum);

    if (!$apply) {
        echo '  ' . $label . "\n";
        continue;
    }

    $locationId = null;
    if ($objectLocOk) {
        $objectLoc->execute([(int)$cluster['object_id']]);
        $loc = $objectLoc->fetchColumn();
        $locationId = $loc !== false && $loc !== null ? (int)$loc : null;
    }

    $code = group_code();
    $guestId = group_guest_candidate($items);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO booking_groups
            (code, guest_id, location_id, date_in, date_out, kind, adults, children, status, total,
             discount_pct, source, comment, created_by, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,0,0,?,?,?,NOW())')
            ->execute([
                $code,
                $guestId,
                $locationId,
                $cluster['date_in'],
                $cluster['date_out'],
                'NIGHT',
                max(1, $adults),
                $children,
                'CONFIRMED',
                'LITEPMS',
                'Групповой заезд, собран из импорта LitePMS',
                'litepms-import',
            ]);
        $groupId = (int)$pdo->lastInsertId();
        $bind = $pdo->prepare('UPDATE bookings SET group_id = ?, group_code = ?,
            guest_id = COALESCE(guest_id, ?) WHERE id = ?');
        foreach ($items as $item) {
            $bind->execute([$groupId, $code, $guestId, (int)$item['id']]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fwrite(STDERR, 'Ошибка на кластере ' . $label . ': ' . $e->getMessage() . "\n");
        continue;
    }

    group_recalc($groupId);
    $createdGroups++;
    echo '  ' . $label . ' → группа ' . $code . "\n";
}

printf("\nБроней в группах: %d, сумма: %.2f\n", $totalItems, $totalSum);
if ($apply) {
    printf("Создано групп: %d\n", $createdGroups);
} else {
    echo "\nПроверочный прогон завершён: база не изменена.\n";
}
