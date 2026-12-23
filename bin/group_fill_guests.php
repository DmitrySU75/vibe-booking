<?php
declare(strict_types=1);

/**
 * Проставляет главного гостя группам, собранным без контакта,
 * и наследует его позициям без гостя.
 *
 *   php bin/group_fill_guests.php           # только показать
 *   php bin/group_fill_guests.php --apply   # записать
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

$apply = in_array('--apply', ($argv ?? []), true);
echo $apply ? "Режим: запись\n" : "Режим: только чтение (для записи добавьте --apply)\n";

$pdo = db();
$rows = $pdo->query("SELECT id, code FROM booking_groups WHERE status <> 'CANCELLED' ORDER BY id")->fetchAll();
echo 'групп: ', count($rows), "\n";

$withGuest = 0;
$filled = 0;
$empty = 0;
$items = 0;

foreach ($rows as $row) {
    $res = group_fill_guest((int)$row['id'], $apply);
    if ($res['guest_id'] === null) {
        $empty++;
        continue;
    }
    $withGuest++;
    if ((int)$res['changed'] > 0) {
        $filled++;
        $items += (int)$res['changed'];
        if (!$apply) {
            echo '  ', $row['code'], ': гость ', (int)$res['guest_id'], ', изменений ', (int)$res['changed'], "\n";
        }
    }
}

echo 'с главным гостем: ', $withGuest, "\n";
echo 'без гостя вовсе: ', $empty, "\n";
echo $apply ? 'обновлено групп: ' : 'будет обновлено групп: ', $filled, ', правок: ', $items, "\n";
