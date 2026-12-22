<?php
declare(strict_types=1);

/**
 * Разовая миграция итогов броней: итог = проживание + услуги.
 *
 *   php bin/fix_booking_totals.php           # проверка, ничего не меняет
 *   php bin/fix_booking_totals.php --apply   # запись
 *
 * У броней, созданных до появления lodging_total, в total лежала только
 * стоимость проживания, а услуги шли отдельно. Скрипт фиксирует
 * lodging_total = total и пересчитывает total = lodging_total + услуги.
 * Повторный запуск безопасен: у броней с уже заполненным lodging_total
 * меняется только total.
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

$apply = in_array('--apply', $argv ?? [], true);

$pdo = db();
$rows = $pdo->query('SELECT b.id, b.code, b.total, b.lodging_total,
        COALESCE((SELECT SUM(amount) FROM booking_services WHERE booking_id = b.id), 0) AS services
    FROM bookings b ORDER BY b.id')->fetchAll();

$fix = [];
$alreadyOk = 0;
foreach ($rows as $row) {
    $lodging = (float)$row['lodging_total'];
    $total = (float)$row['total'];
    $services = (float)$row['services'];
    if ($lodging <= 0) {
        // Старые брони: total — это проживание.
        $lodging = $total;
    }
    $target = round($lodging + $services, 2);
    if (abs($total - $target) < 0.005 && abs((float)$row['lodging_total'] - $lodging) < 0.005) {
        $alreadyOk++;
        continue;
    }
    $fix[] = [
        'id' => (int)$row['id'],
        'code' => (string)$row['code'],
        'lodging' => round($lodging, 2),
        'services' => round($services, 2),
        'old' => round($total, 2),
        'new' => $target,
    ];
}

printf("Всего броней: %d; без изменений: %d; требуют пересчёта: %d\n",
    count($rows), $alreadyOk, count($fix));

$delta = 0.0;
foreach ($fix as $row) {
    $delta += $row['new'] - $row['old'];
}
printf("Изменение итоговой суммы: %s ₽\n", number_format($delta, 2, '.', ' '));

foreach (array_slice($fix, 0, 10) as $row) {
    printf("  %s: %s + услуги %s = %s (было %s)\n",
        $row['code'], number_format($row['lodging'], 2, '.', ' '),
        number_format($row['services'], 2, '.', ' '),
        number_format($row['new'], 2, '.', ' '), number_format($row['old'], 2, '.', ' '));
}
if (count($fix) > 10) {
    echo '  … ещё ' . (count($fix) - 10) . "\n";
}

if (!$apply) {
    echo "\nПроверочный прогон завершён: база не изменена (для записи добавьте --apply).\n";
    exit(0);
}

$upd = $pdo->prepare('UPDATE bookings SET lodging_total = ?, total = ?, updated_at = NOW() WHERE id = ?');
foreach ($fix as $row) {
    $upd->execute([$row['lodging'], $row['new'], $row['id']]);
}
echo "\nОбновлено броней: " . count($fix) . "\n";
