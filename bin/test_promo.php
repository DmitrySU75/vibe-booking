<?php
declare(strict_types=1);

/**
 * Промокоды: процент и сумма, срок действия, лимит на код целиком,
 * ограничения проживания и применение скидки только к проживанию в брони.
 * Запуск: php bin/test_promo.php
 */

$tmp = sys_get_temp_dir() . '/booking-promo-' . bin2hex(random_bytes(4));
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
$pdo->exec("INSERT INTO locations (name) VALUES ('Тест-локация')");
$locId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')->execute(['Корпус', '', $locId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, base_price, weekend_price) VALUES (?,?,?,?,?)')
    ->execute([$objectId, 'Двухместный', 'STD', 5000, 6000]);
$typeId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')->execute([$typeId, '101', 'ACTIVE']);
$roomId = (int)$pdo->lastInsertId();

function promo_add(array $fields): int
{
    $row = array_merge([
        'code' => 'TEST10', 'name' => 'Тестовый', 'discount_type' => 'PERCENT', 'value' => 10,
        'active' => 1, 'limit_total' => 0, 'used' => 0,
        'valid_from' => null, 'valid_to' => null, 'stay_from' => null, 'stay_to' => null,
        'min_nights' => 0, 'max_nights' => 0, 'days_before_arrival' => 0,
    ], $fields);
    db()->prepare('INSERT INTO promo_codes (code, name, discount_type, value, active, limit_total, used,
        valid_from, valid_to, stay_from, stay_to, min_nights, max_nights, days_before_arrival)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([
            $row['code'], $row['name'], $row['discount_type'], $row['value'], $row['active'],
            $row['limit_total'], $row['used'], $row['valid_from'], $row['valid_to'],
            $row['stay_from'], $row['stay_to'], $row['min_nights'], $row['max_nights'],
            $row['days_before_arrival'],
        ]);
    return (int)db()->lastInsertId();
}

// 1. Процент от проживания.
promo_add(['code' => 'TEST10', 'value' => 10]);
$r = promo_check('test10', 10000, '2026-12-18', '2026-12-20');
check('процент: найдено по коду в любом регистре', $r['ok'], $r['message']);
check('процент: 10 % от 10 000', $r['discount'] === 1000.0, (string)$r['discount']);

// 2. Фиксированная сумма не больше проживания.
promo_add(['code' => 'FIX1500', 'discount_type' => 'AMOUNT', 'value' => 1500]);
$r = promo_check('FIX1500', 10000, '2026-12-18', '2026-12-20');
check('сумма: 1500', $r['ok'] && $r['discount'] === 1500.0, (string)$r['discount']);
promo_add(['code' => 'BIG', 'discount_type' => 'AMOUNT', 'value' => 50000]);
$r = promo_check('BIG', 10000, '2026-12-18', '2026-12-20');
check('сумма: не больше проживания', $r['discount'] === 10000.0, (string)$r['discount']);

// 3. Срок действия.
promo_add(['code' => 'EXPIRED', 'valid_to' => '2026-01-31']);
$r = promo_check('EXPIRED', 10000, '2026-12-18', '2026-12-20', '2026-12-01');
check('срок: истёк', !$r['ok'] && str_contains($r['message'], 'истёк'), $r['message']);
promo_add(['code' => 'FUTURE', 'valid_from' => '2027-01-01']);
$r = promo_check('FUTURE', 10000, '2026-12-18', '2026-12-20', '2026-12-01');
check('срок: ещё не действует', !$r['ok'] && str_contains($r['message'], 'не действует'), $r['message']);

// 4. Лимит и его исчерпание.
$promoId = promo_add(['code' => 'ONCE', 'limit_total' => 1]);
check('лимит: первое списание', promo_consume($promoId));
check('лимит: второе отклонено', !promo_consume($promoId));
$r = promo_check('ONCE', 10000, '2026-12-18', '2026-12-20');
check('лимит: проверка сообщает исчерпание', !$r['ok'] && str_contains($r['message'], 'Лимит'), $r['message']);

// 5. Ограничения по проживанию.
promo_add(['code' => 'LONG', 'min_nights' => 3]);
$r = promo_check('LONG', 10000, '2026-12-18', '2026-12-20');
check('проживание: 2 ночи при минимуме 3', !$r['ok'] && str_contains($r['message'], 'от 3'), $r['message']);
$r = promo_check('LONG', 15000, '2026-12-18', '2026-12-21');
check('проживание: 3 ночи приняты', $r['ok'], $r['message']);
promo_add(['code' => 'DEC', 'stay_from' => '2026-12-20', 'stay_to' => '2026-12-31']);
$r = promo_check('DEC', 10000, '2026-11-10', '2026-11-12');
check('проживание: вне периода', !$r['ok'], $r['message']);

// 6. Выключенный промокод.
promo_add(['code' => 'OFF', 'active' => 0]);
$r = promo_check('OFF', 10000, '2026-12-18', '2026-12-20');
check('выключенный отклонён', !$r['ok'], $r['message']);

// 7. Бронь со скидкой: только проживание, счётчик и сумма в брони.
promo_add(['code' => 'BOOK10', 'value' => 10, 'limit_total' => 5]);
$result = booking_create([
    'room_id' => $roomId,
    'date_in' => '2026-12-18',
    'date_out' => '2026-12-20',
    'adults' => 2,
    'promo_code' => 'BOOK10',
    'source' => 'MANUAL',
]);
check('бронь с промокодом создана', $result['ok'], $result['error'] ?? '');
$booking = $result['ok'] ? booking_get((int)$result['id']) : null;
// 6000 + 6000 = 12 000, −10 % = 10 800.
check('бронь: сумма со скидкой', $booking !== null && (float)$booking['total'] === 10800.0, (string)($booking['total'] ?? ''));
check('бронь: скидка записана', $booking !== null && (float)($booking['discount'] ?? 0) === 1200.0, (string)($booking['discount'] ?? ''));
check('бронь: код записан', $booking !== null && (string)($booking['promo_code'] ?? '') === 'BOOK10', (string)($booking['promo_code'] ?? ''));
$used = (int)db()->query("SELECT used FROM promo_codes WHERE code = 'BOOK10'")->fetchColumn();
check('бронь: счётчик использований', $used === 1, (string)$used);

// 8. Неизвестный промокод отклоняет бронь.
$result = booking_create([
    'room_id' => $roomId,
    'date_in' => '2026-12-21',
    'date_out' => '2026-12-23',
    'adults' => 1,
    'promo_code' => 'NOPE',
    'source' => 'MANUAL',
]);
check('неизвестный код: бронь отклонена', !$result['ok'] && str_contains((string)$result['error'], 'найден'), (string)($result['error'] ?? ''));

if ($fail > 0) {
    echo "\nПровалено: $fail\n";
    exit(1);
}
echo "\nВсе проверки пройдены.\n";
