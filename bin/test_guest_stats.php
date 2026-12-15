<?php
declare(strict_types=1);

/**
 * Статистика гостя в списке: число успешных броней и оплаченная сумма.
 * Успешная — любая бронь, кроме отменённой и неявки. Оплата — платежи со статусом PAID.
 * Запуск: php bin/test_guest_stats.php
 */

$tmp = sys_get_temp_dir() . '/booking-gueststats-' . bin2hex(random_bytes(4));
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
    echo "FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n";
}

$pdo = db();
// Демо-данные схемы не должны попадать в проверку.
$pdo->exec('DELETE FROM payments');
$pdo->exec('DELETE FROM bookings');
$pdo->exec('DELETE FROM guests');
$pdo->exec("INSERT INTO guests (id, last_name, first_name) VALUES (901, 'Иванов', 'Пётр')");
$pdo->exec("INSERT INTO guests (id, last_name, first_name) VALUES (902, 'Петрова', 'Анна')");
$pdo->exec("INSERT INTO guests (id, last_name, first_name) VALUES (903, 'Сидоров', 'Лев')");

$booking = static function (int $guestId, string $code, string $status) use ($pdo): int {
    $stmt = $pdo->prepare('INSERT INTO bookings (code, object_id, room_id, room_type_id, guest_id,
        date_in, date_out, status, total) VALUES (?, 1, 1, 1, ?, ?, ?, ?, 10000)');
    $stmt->execute([$code, $guestId, '2026-12-20', '2026-12-22', $status]);
    return (int)$pdo->lastInsertId();
};
$pay = static function (int $bookingId, float $amount, string $status = 'PAID') use ($pdo): void {
    $stmt = $pdo->prepare("INSERT INTO payments (booking_id, amount, status, paid_at) VALUES (?, ?, ?, '2026-12-01 10:00:00')");
    $stmt->execute([$bookingId, $amount, $status]);
};

// Гость 1: две успешные брони (CONFIRMED и CHECKED_OUT) + отменённая и неявка, которые не считаются.
$b1 = $booking(901, 'G1-1', 'CONFIRMED');
$b2 = $booking(901, 'G1-2', 'CHECKED_OUT');
$b3 = $booking(901, 'G1-3', 'CANCELLED');
$booking(901, 'G1-4', 'NOSHOW');
$pay($b1, 3000);
$pay($b2, 4500);
$pay($b3, 1000);                 // отменённая — в сумму не входит
$pay($b2, 500, 'PENDING');       // неоплаченный платёж — не входит

// Гость 2: одна успешная бронь без оплаты.
$booking(902, 'G2-1', 'PENDING');

// Гость 3: только отменённая.
$booking(903, 'G3-1', 'CANCELLED');

$stats = guest_booking_stats([901, 902, 903]);

check('гость 1: две успешные брони', ($stats[901]['stays'] ?? null) === 2, (string)($stats[901]['stays'] ?? 'нет'));
check('гость 1: оплачено только PAID по успешным', abs(($stats[901]['paid'] ?? 0) - 7500.0) < 0.01, (string)($stats[901]['paid'] ?? 'нет'));
check('гость 2: одна успешная, оплат нет', ($stats[902]['stays'] ?? null) === 1 && abs(($stats[902]['paid'] ?? -1)) < 0.01,
    json_encode($stats[902] ?? []));
check('гость 3: только отмена — в статистике отсутствует', !isset($stats[903]), json_encode($stats));
check('пустой список — пустая статистика', guest_booking_stats([]) === []);
check('несуществующий гость не появляется', !isset($stats[99]));

if ($fail > 0) {
    echo "\nПровалено: $fail\n";
    exit(1);
}
echo "\nВсе проверки пройдены.\n";
