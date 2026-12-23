<?php
declare(strict_types=1);

/**
 * Разделяет фамилию и имя гостей, импортированных из LitePMS.
 * Раньше имя клиента писалось в одно поле, из-за чего названия групп
 * получались из одного слова.
 *
 *   php bin/fix_litepms_guests.php                          # проверка
 *   php bin/fix_litepms_guests.php --apply                  # записать
 *   php bin/fix_litepms_guests.php --from=2025-01-01 --to=2026-12-31 --apply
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
$from = '2025-01-01';
$to = '2026-12-31';
foreach ($args as $arg) {
    if (preg_match('/^--from=(\d{4}-\d{2}-\d{2})$/', (string)$arg, $m)) {
        $from = $m[1];
    }
    if (preg_match('/^--to=(\d{4}-\d{2}-\d{2})$/', (string)$arg, $m)) {
        $to = $m[1];
    }
}

if (!litepms_enabled()) {
    fwrite(STDERR, "Не заданы LITEPMS_LOGIN и LITEPMS_HASH.\n");
    exit(3);
}

echo 'Период: ' . $from . ' — ' . $to . "\n";
echo $apply ? "Режим: запись\n" : "Режим: только чтение (для записи добавьте --apply)\n";

$rows = litepms_bookings($from, $to);
echo 'Записей из LitePMS: ' . count($rows) . "\n";

$mapStmt = db()->prepare("SELECT local_id FROM import_map
    WHERE source = 'litepms' AND entity = 'booking' AND external_id = ?");
$guestStmt = db()->prepare('SELECT b.guest_id, g.last_name, g.first_name
    FROM bookings b LEFT JOIN guests g ON g.id = b.guest_id WHERE b.id = ?');
$update = db()->prepare('UPDATE guests SET last_name = ?, first_name = ?, updated_at = NOW() WHERE id = ?');

$fixed = 0;
$same = 0;
$noGuest = 0;
$notMapped = 0;

foreach ($rows as $row) {
    $externalId = (string)($row['id'] ?? '');
    $surname = trim((string)($row['client_surname'] ?? ''));
    $name = trim((string)($row['client_name'] ?? ''));
    if ($externalId === '' || ($surname === '' && $name === '')) {
        continue;
    }

    $mapStmt->execute([$externalId]);
    $bookingId = (int)$mapStmt->fetchColumn();
    if ($bookingId <= 0) {
        $notMapped++;
        continue;
    }

    $guestStmt->execute([$bookingId]);
    $guest = $guestStmt->fetch();
    $guestId = (int)($guest['guest_id'] ?? 0);
    if ($guestId <= 0) {
        $noGuest++;
        continue;
    }

    $currentLast = trim((string)($guest['last_name'] ?? ''));
    $currentFirst = trim((string)($guest['first_name'] ?? ''));
    if ($currentLast === $surname && $currentFirst === $name) {
        $same++;
        continue;
    }

    $fixed++;
    if ($apply) {
        $update->execute([mb_substr($surname, 0, 80), mb_substr($name, 0, 80), $guestId]);
    }
}

printf("к обновлению: %d, уже верно: %d, без гостя: %d, без сопоставления: %d\n",
    $fixed, $same, $noGuest, $notMapped);

if ($apply && $fixed > 0) {
    $groups = db()->query('SELECT id FROM booking_groups')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($groups as $groupId) {
        group_apply_name((int)$groupId);
    }
    echo 'Названия групп пересчитаны: ' . count($groups) . "\n";
    echo "Записано.\n";
} elseif (!$apply) {
    echo "Проверочный прогон: база не изменена.\n";
} else {
    echo "Изменений нет.\n";
}
