<?php
declare(strict_types=1);

/**
 * Шахматка: разметка карточки брони, групп категорий и статистики.
 * Запуск: php bin/test_grid_view.php
 */

$tmp = sys_get_temp_dir() . '/booking-grid-' . bin2hex(random_bytes(4));
mkdir($tmp, 0770, true);

$config = require __DIR__ . '/../src/config.php';
$config['storage_dir'] = $tmp;
$config['db'] = ['driver' => 'sqlite'];
$GLOBALS['APP_CONFIG'] = $config;

date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');
$_SESSION = [];

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/audit.php';
require __DIR__ . '/../src/companies.php';
require __DIR__ . '/../src/settings.php';
require __DIR__ . '/../src/scope.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/routes/public.php';
require __DIR__ . '/../src/routes/pages.php';

$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;
    if ($ok) {
        echo "ok   $name\n";
        return;
    }
    $fail++;
    echo "FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n";
}

$pdo = db();
$pdo->exec("INSERT INTO locations (name) VALUES ('Тестовая локация')");
$locationId = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO directions (location_id, name) VALUES ($locationId, 'Номерной фонд')");
$directionId = (int)$pdo->lastInsertId();

$today = date('Y-m-d');
$tomorrow = date('Y-m-d', strtotime('+1 day'));

$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')
    ->execute(['Тестовый объект', '', $locationId]);
$objectId = (int)$pdo->lastInsertId();

$pdo->prepare('INSERT INTO room_types (object_id, name, code, base_price) VALUES (?,?,?,?)')
    ->execute([$objectId, 'Стандарт', 'STD', 3000]);
$typeId = (int)$pdo->lastInsertId();

$pdo->prepare('INSERT INTO rooms (room_type_id, direction_id, name, floor) VALUES (?,?,?,?)')
    ->execute([$typeId, $directionId, '101', '1']);
$roomId = (int)$pdo->lastInsertId();

$pdo->prepare('INSERT INTO guests (last_name, first_name, phone) VALUES (?,?,?)')
    ->execute(['Иванов', 'Пётр', '+79000000000']);
$guestId = (int)$pdo->lastInsertId();

$pdo->prepare('INSERT INTO bookings (code, object_id, room_id, room_type_id, guest_id, date_in, date_out, status, total, prepaid)
    VALUES (?,?,?,?,?,?,?,?,?,?)')
    ->execute(['T1', $objectId, $roomId, $typeId, $guestId, $today, $tomorrow, 'CONFIRMED', 3000, 1000]);
$bookingId = (int)$pdo->lastInsertId();

$_SERVER['HTTP_X_VIBE_USER_ID'] = '1183';
$_SERVER['HTTP_X_VIBE_USER_ROLE'] = 'ADMIN';
$_SERVER['REQUEST_URI'] = '/grid';
$_GET = ['from' => $today, 'days' => '14'];

// Разработчик видит все направления, поэтому в тесте сотрудник с ролью DEV.
$upd = $pdo->prepare('UPDATE staff SET role = ?, active = 1 WHERE vibe_user_id = ?');
$upd->execute(['DEV', 1183]);
if ($upd->rowCount() === 0) {
    $pdo->prepare('INSERT INTO staff (vibe_user_id, name, role, active) VALUES (?,?,?,1)')
        ->execute([1183, 'Владелец', 'DEV']);
}

ob_start();
page_grid();
$html = (string)ob_get_clean();

check('панель статистики', str_contains($html, 'grid-stats'));
check('кнопки навигации', str_contains($html, 'grid-nav'));
check('кнопка сворачивания категории', str_contains($html, 'grid-group-toggle'));
check('карточка брони в ячейке', str_contains($html, 'cell-tip'));
check('гость в карточке', str_contains($html, 'Иванов'));
check('форма быстрой смены статуса', str_contains($html, '/booking/' . $bookingId . '/status'));
check('ссылка на бронь', str_contains($html, 'href="/booking/' . $bookingId . '"'));
check('нет встроенных обработчиков', !preg_match('/on(change|click|submit)=/', $html));

echo $fail === 0 ? "все проверки пройдены\n" : "провалено: $fail\n";
exit($fail === 0 ? 0 : 1);
