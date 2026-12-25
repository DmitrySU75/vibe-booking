<?php
declare(strict_types=1);

/**
 * Список броней: фильтр по событию, сортировка, смена статуса в строке.
 * Запуск: php bin/test_bookings_list.php
 */

$tmp = sys_get_temp_dir() . '/booking-list-' . bin2hex(random_bytes(4));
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
require __DIR__ . '/../src/payments.php';
require __DIR__ . '/../src/pagination.php';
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

$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')
    ->execute(['Тестовый объект', '', $locationId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, base_price) VALUES (?,?,?,?)')
    ->execute([$objectId, 'Стандарт', 'STD', 3000]);
$typeId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO rooms (room_type_id, direction_id, name, floor) VALUES (?,?,?,?)')
    ->execute([$typeId, $directionId, '101', '1']);
$roomId = (int)$pdo->lastInsertId();

$guestId = 0;
// Имена уникальны для теста: в базе есть демо-данные, поиск идёт по «Тестов».
foreach ([['Ааа Тестов', '01'], ['Яяя Тестов', '02']] as [$last, $suffix]) {
    $pdo->prepare('INSERT INTO guests (last_name, first_name, phone) VALUES (?,?,?)')
        ->execute([$last, 'Имя', '+790000000' . $suffix]);
    $guestId = (int)$pdo->lastInsertId();
    $in = date('Y-m-d', strtotime('+' . (int)$suffix . ' day'));
    $out = date('Y-m-d', strtotime($in . ' +2 days'));
    $pdo->prepare('INSERT INTO bookings (code, object_id, room_id, room_type_id, guest_id, date_in, date_out, status, total, prepaid)
        VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute(['B' . $suffix, $objectId, $roomId, $typeId, $guestId, $in, $out, 'CONFIRMED', 3000, 0]);
}
$secondBookingId = (int)$pdo->lastInsertId();

$mineOrder = static function (array $rows): array {
    $names = [];
    foreach ($rows as $row) {
        $name = (string)($row['last_name'] ?? '');
        if (str_contains($name, 'Тестов')) {
            $names[] = $name;
        }
    }
    return $names;
};

// Сортировка по гостю по возрастанию: Иванов должен быть первым.
// Тест проверяет сортировку, а не период по умолчанию («сегодня»): период выключен.
$asc = $mineOrder(bookings_search(['sort' => 'guest', 'dir' => 'asc', 'period' => 'all', 'q' => 'Тестов'], 100));
check('сортировка по гостю', ($asc[0] ?? '') === 'Ааа Тестов', (string)($asc[0] ?? ''));

$desc = $mineOrder(bookings_search(['sort' => 'guest', 'dir' => 'desc', 'period' => 'all', 'q' => 'Тестов'], 100));
check('обратная сортировка', ($desc[0] ?? '') === 'Яяя Тестов', (string)($desc[0] ?? ''));

// Фильтр «заезды»: только брони с date_in внутри периода.
$today = date('Y-m-d');
$future = date('Y-m-d', strtotime('+60 days'));
$arrivals = $mineOrder(bookings_search(['event' => 'arrival', 'from' => $today, 'to' => $future, 'q' => 'Тестов'], 100));
$departures = $mineOrder(bookings_search(['event' => 'departure', 'from' => $today, 'to' => $future, 'q' => 'Тестов'], 100));
check('фильтр заездов находит брони', count($arrivals) === 2, 'найдено ' . count($arrivals));
check('фильтр выездов не пуст', count($departures) === 2, 'найдено ' . count($departures));

// Неизвестный sort не ломает запрос.
$safe = $mineOrder(bookings_search(['sort' => 'drop table bookings', 'dir' => 'asc', 'period' => 'all', 'q' => 'Тестов'], 100));
check('неизвестная сортировка игнорируется', count($safe) === 2);

// Рендер страницы: сортируемые заголовки и смена статуса в строке.
$_SERVER['HTTP_X_VIBE_USER_ID'] = '1183';
$_SERVER['HTTP_X_VIBE_USER_ROLE'] = 'ADMIN';
$_SERVER['REQUEST_URI'] = '/bookings';
$_GET = ['from' => $today, 'to' => $future];

$upd = $pdo->prepare('UPDATE staff SET role = ?, active = 1 WHERE vibe_user_id = ?');
$upd->execute(['DEV', 1183]);
if ($upd->rowCount() === 0) {
    $pdo->prepare('INSERT INTO staff (vibe_user_id, name, role, active) VALUES (?,?,?,1)')
        ->execute([1183, 'Владелец', 'DEV']);
}

ob_start();
page_bookings();
$html = (string)ob_get_clean();

check('сортируемые заголовки', str_contains($html, 'th-sort'));
check('фильтр по событию', str_contains($html, 'name="event"'));
check('смена статуса в строке', str_contains($html, '/booking/' . $secondBookingId . '/status'));
check('кнопка печати', str_contains($html, 'data-print'));
check('нет встроенных обработчиков', !preg_match('/on(change|click|submit)=/', $html));

// Колонки шапки и строки должны совпадать по количеству: иначе таблица «едет»
// и чекбокс оказывается в столбце с кодом брони.
$thead = (string)(preg_match('~<thead>.*?</thead>~s', $html, $mTh) ? $mTh[0] : '');
$body = (string)(preg_match('~<tbody>.*?</tr>~s', $html, $mTd) ? $mTd[0] : '');
$thCount = preg_match_all('~<th[ >]~', $thead);
$tdCount = preg_match_all('~<td[ >]~', $body);
check('колонки шапки совпадают со столбцами строки', $thCount > 0 && $thCount === $tdCount,
    "th={$thCount} td={$tdCount}");

echo $fail === 0 ? "все проверки пройдены\n" : "провалено: $fail\n";
exit($fail === 0 ? 0 : 1);
