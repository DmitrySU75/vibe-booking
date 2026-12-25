<?php
declare(strict_types=1);

/**
 * Режимы периода в списке броней: «сегодня», «неделя», «месяц», «все».
 * Запуск: php bin/test_booking_period.php
 */

$tmp = sys_get_temp_dir() . '/booking-period-' . bin2hex(random_bytes(4));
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
require __DIR__ . '/../src/group.php';
require __DIR__ . '/../src/domain.php';

$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;
    if ($ok) {
        echo "ok   $name\n";
        return;
    }
    $fail++;
    echo "FAIL $name" . ($detail !== '' ? ' — ' . $detail : '') . "\n";
}

// 1. Границы периодов.
$range = booking_period_range('today', '2026-12-22');
check('сегодня — один день', $range === ['2026-12-22', '2026-12-22'], json_encode($range));
$range = booking_period_range('week', '2026-12-22');
check('неделя — понедельник..воскресенье', $range === ['2026-12-21', '2026-12-27'], json_encode($range));
$range = booking_period_range('week', '2026-12-27');
check('воскресенье остаётся в той же неделе', $range === ['2026-12-21', '2026-12-27'], json_encode($range));
$range = booking_period_range('month', '2026-12-22');
check('месяц — с 1-го по последний день', $range === ['2026-12-01', '2026-12-31'], json_encode($range));
$range = booking_period_range('month', '2026-02-10');
check('февраль — 28 дней', $range === ['2026-02-01', '2026-02-28'], json_encode($range));
check('все — без границ', booking_period_range('all', '2026-12-22') === null);

// 2. Фильтр списка броней.
$pdo = db();
foreach (['booking_guests', 'booking_services', 'booking_log', 'payments', 'holds', 'bookings'] as $table) {
    $pdo->exec('DELETE FROM ' . $table);
}
$pdo->exec("INSERT INTO locations (name) VALUES ('Тестовая локация')");
$locId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')->execute(['Объект', '', $locId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children,
    base_price, weekend_price) VALUES (?,?,?,?,?,?,?)')
    ->execute([$objectId, 'Стандарт', 'STD', 2, 0, 3000, 3000]);
$typeId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')->execute([$typeId, '101', 'ACTIVE']);
$roomId = (int)$pdo->lastInsertId();

$make = static function (string $in, string $out) use ($pdo, $roomId, $objectId, $typeId): void {
    $pdo->prepare('INSERT INTO bookings (code, object_id, room_id, room_type_id, date_in, date_out,
        status, source, total, created_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute(['T' . bin2hex(random_bytes(4)), $objectId, $roomId, $typeId, $in, $out,
            'CONFIRMED', 'SITE', 3000, date('Y-m-d H:i:s')]);
};

$make('2026-12-22', '2026-12-24');   // сегодня
$make('2026-12-23', '2026-12-25');   // эта неделя
$make('2026-12-10', '2026-12-12');   // этот месяц, но не неделя
$make('2025-06-01', '2025-06-03');   // прошлый год

// Точку отсчёта фиксируем: иначе фильтр «сегодня» зависит от даты запуска теста.
$count = static fn(array $f): int => count(bookings_search($f + ['today' => '2026-12-22'], 100));

check('сегодня — одна бронь', $count(['period' => 'today']) === 1, (string)$count(['period' => 'today']));
check('неделя — две брони', $count(['period' => 'week']) === 2, (string)$count(['period' => 'week']));
check('месяц — три брони', $count(['period' => 'month']) === 3, (string)$count(['period' => 'month']));
check('все — четыре брони', $count(['period' => 'all']) === 4, (string)$count(['period' => 'all']));
check('без параметра — как раньше, сегодня', $count([]) === 1, (string)$count([]));

// 3. Ручные даты важнее режима.
check('ручной период 2025 важнее режима «все»',
    $count(['period' => 'all', 'from' => '2025-01-01', 'to' => '2025-12-31']) === 1,
    (string)$count(['period' => 'all', 'from' => '2025-01-01', 'to' => '2025-12-31']));
check('event=arrival работает вместе с периодом', $count(['period' => 'all', 'event' => 'arrival']) === 4);

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
