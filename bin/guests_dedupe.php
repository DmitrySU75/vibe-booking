<?php
declare(strict_types=1);

/**
 * Чистка дублей гостей: слияние строго по ФИО + телефону.
 *
 * Оставляем самую раннюю карточку, на неё переводим брони и группы,
 * остальные карточки удаляем. Гости без телефона не склеиваются.
 *
 *   php bin/guests_dedupe.php           # только показать
 *   php bin/guests_dedupe.php --apply   # нормализовать телефоны и слить дубли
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
require __DIR__ . '/../src/domain.php';

$apply = in_array('--apply', ($argv ?? []), true);
echo $apply ? "Режим: запись\n" : "Режим: только чтение (для записи добавьте --apply)\n";

$pdo = db();
$total = (int)$pdo->query('SELECT COUNT(*) FROM guests')->fetchColumn();
echo 'гостей всего: ', $total, "\n";

$rows = $pdo->query('SELECT id, last_name, first_name, middle_name, phone FROM guests ORDER BY id')->fetchAll();

// Нормализация телефонов: одинаковые номера должны выглядеть одинаково.
$phoneUpdates = [];
foreach ($rows as $row) {
    $formatted = phone_format((string)$row['phone']);
    if ($formatted !== (string)$row['phone']) {
        $phoneUpdates[(int)$row['id']] = $formatted;
    }
}
echo 'телефонов к приведению к +7 (___) ___-__-__: ', count($phoneUpdates), "\n";

$groups = [];
foreach ($rows as $row) {
    $key = guest_name_phone_key(
        (string)$row['last_name'],
        (string)$row['first_name'],
        (string)$row['middle_name'],
        (string)$row['phone']
    );
    if ($key === null) {
        continue;
    }
    $groups[$key][] = (int)$row['id'];
}

$mergeGroups = array_filter($groups, static fn(array $ids): bool => count($ids) > 1);
$extra = 0;
foreach ($mergeGroups as $ids) {
    $extra += count($ids) - 1;
}
echo 'групп дублей: ', count($mergeGroups), ', лишних карточек: ', $extra, "\n";

// Организации без телефона: «Федерация Профсоюзов», ООО «Ромашка» и подобные
// не склеиваются по телефону, потому что ключа нет. Склеиваем по названию.
$orgOnly = in_array('--organizations-only', ($argv ?? []), true);
$orgGroups = [];
if ($orgOnly) {
    $normName = static function (string $value): string {
        $value = mb_strtolower(preg_replace('/\s+/u', ' ', trim($value)) ?? '');
        return str_replace(['«', '»', '"', '„', '“', '”', '.', ','], '', $value);
    };
    foreach ($rows as $row) {
        if (phone_digits((string)$row['phone']) !== '') {
            continue;
        }
        if (!guest_is_organization_name(
            (string)$row['last_name'],
            (string)$row['first_name'],
            (string)$row['middle_name']
        )) {
            continue;
        }
        $key = $normName(implode(' ', array_filter([
            (string)$row['last_name'],
            (string)$row['first_name'],
            (string)$row['middle_name'],
        ], static fn(string $part): bool => trim($part) !== '')));
        $orgGroups[$key][] = (int)$row['id'];
    }
    $orgGroups = array_filter($orgGroups, static fn(array $ids): bool => count($ids) > 1);
    $orgExtra = 0;
    foreach ($orgGroups as $ids) {
        $orgExtra += count($ids) - 1;
    }
    echo 'организаций без телефона с повторами: ', count($orgGroups), ', лишних карточек: ', $orgExtra, "\n";
    foreach ($orgGroups as $key => $ids) {
        echo '  ', $key, ' → оставить ', min($ids), ', удалить ', count($ids) - 1, "\n";
    }
}

$shown = 0;
foreach ($mergeGroups + $orgGroups as $key => $ids) {
    if ($shown >= 5) {
        break;
    }
    $keep = (int)min($ids);
    $drop = array_values(array_diff($ids, [$keep]));
    echo '  ', $key, ' → оставить ', $keep, ', удалить ', implode(',', $drop), "\n";
    $shown++;
}

// Карточки без имени и без телефона — мусор от импорта. Удаляем только те,
// на которые не ссылается ни одна бронь и ни одна группа.
$emptyStmt = $pdo->query("SELECT g.id FROM guests g
    WHERE TRIM(g.last_name) = '' AND TRIM(g.first_name) = ''
      AND TRIM(g.phone) = '' AND TRIM(g.email) = ''
      AND NOT EXISTS (SELECT 1 FROM bookings b WHERE b.guest_id = g.id)
      AND NOT EXISTS (SELECT 1 FROM booking_groups bg WHERE bg.guest_id = g.id)");
$emptyIds = array_map('intval', $emptyStmt->fetchAll(PDO::FETCH_COLUMN, 0));
echo 'пустых карточек без броней: ', count($emptyIds), "\n";

if (!$apply) {
    echo "\nДля записи запустите: php bin/guests_dedupe.php --apply\n";
    exit(0);
}

foreach ($phoneUpdates as $guestId => $phone) {
    $pdo->prepare('UPDATE guests SET phone = ?, updated_at = NOW() WHERE id = ?')->execute([$phone, $guestId]);
}
echo 'телефоны приведены: ', count($phoneUpdates), "\n";

$movedBookings = 0;
$movedGroups = 0;
$deleted = 0;
foreach ($mergeGroups + $orgGroups as $ids) {
    $keep = (int)min($ids);
    $drop = array_values(array_diff($ids, [$keep]));
    if (!$drop) {
        continue;
    }
    $in = implode(',', array_map('intval', $drop));
    $upd = $pdo->exec("UPDATE bookings SET guest_id = $keep, updated_at = NOW() WHERE guest_id IN ($in)");
    $movedBookings += (int)$upd;
    $upd = $pdo->exec("UPDATE booking_groups SET guest_id = $keep, updated_at = NOW() WHERE guest_id IN ($in)");
    $movedGroups += (int)$upd;
    $deleted += (int)$pdo->exec("DELETE FROM guests WHERE id IN ($in)");
}

echo 'перенесено броней: ', $movedBookings, "\n";
echo 'перенесено групп: ', $movedGroups, "\n";
echo 'удалено карточек гостей: ', $deleted, "\n";

if ($emptyIds) {
    $in = implode(',', $emptyIds);
    $removedEmpty = (int)$pdo->exec("DELETE FROM guests WHERE id IN ($in)");
    echo 'удалено пустых карточек: ', $removedEmpty, "\n";
}

$after = (int)$pdo->query('SELECT COUNT(*) FROM guests')->fetchColumn();
echo 'гостей осталось: ', $after, "\n";
$nulls = (int)$pdo->query('SELECT COUNT(*) FROM bookings WHERE guest_id IS NOT NULL AND guest_id > 0
    AND guest_id NOT IN (SELECT id FROM guests)')->fetchColumn();
echo 'броней со ссылкой на удалённого гостя: ', $nulls, "\n";
