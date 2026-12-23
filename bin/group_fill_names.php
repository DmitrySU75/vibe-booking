<?php
declare(strict_types=1);

/**
 * Заполняет названия групп по клиенту (код G… остаётся идентификатором).
 *   php bin/group_fill_names.php            # только показать
 *   php bin/group_fill_names.php --apply    # записать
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
$rows = db()->query('SELECT id, code, name FROM booking_groups ORDER BY id')->fetchAll();

$filled = 0;
$empty = 0;
$skipped = 0;

foreach ($rows as $row) {
    $groupId = (int)$row['id'];
    $name = group_name_from_bookings($groupId);
    if ($name === '') {
        $empty++;
        continue;
    }
    if (trim((string)$row['name']) === $name) {
        $skipped++;
        continue;
    }
    $filled++;
    if ($apply) {
        db()->prepare('UPDATE booking_groups SET name = ? WHERE id = ?')
            ->execute([mb_substr($name, 0, 255), $groupId]);
    }
    if ($filled <= 10) {
        echo '  ' . $row['code'] . ' → ' . $name . "\n";
    }
}

printf("всего групп: %d, заполнено: %d, без клиента: %d, без изменений: %d\n",
    count($rows), $filled, $empty, $skipped);
echo $apply ? "Записано.\n" : "Проверочный прогон: база не изменена (добавьте --apply).\n";
