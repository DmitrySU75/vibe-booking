<?php
declare(strict_types=1);

/**
 * Тарифы: базовая цена, сезонные цены тарифа, четыре типа условий,
 * ограничения тарифа (длительность, дни заезда/выезда, дней до заезда) и закрытие дат.
 * Запуск: php bin/test_tariffs.php
 */

$tmp = sys_get_temp_dir() . '/booking-tariffs-' . bin2hex(random_bytes(4));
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
$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')
    ->execute(['Корпус', '', $locId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, base_price, weekend_price) VALUES (?,?,?,?,?)')
    ->execute([$objectId, 'Двухместный', 'STD', 5000, 6000]);
$typeId = (int)$pdo->lastInsertId();

function tariff_make(array $fields = []): int
{
    $row = array_merge([
        'location_id' => null,
        'name' => 'Основной',
        'active' => 1,
        'is_default' => 1,
        'min_stay' => 1,
        'max_stay' => 0,
        'arrive_days' => '',
        'depart_days' => '',
        'days_before_arrival' => 0,
    ], $fields);
    $stmt = db()->prepare('INSERT INTO tariffs (location_id, name, active, is_default, min_stay, max_stay,
        arrive_days, depart_days, days_before_arrival) VALUES (?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        $row['location_id'], $row['name'], $row['active'], $row['is_default'], $row['min_stay'],
        $row['max_stay'], $row['arrive_days'], $row['depart_days'], $row['days_before_arrival'],
    ]);
    return (int)db()->lastInsertId();
}

function tariff_clear(int $tariffId): void
{
    foreach (['tariff_conditions', 'tariff_periods', 'tariff_closures'] as $table) {
        db()->prepare("DELETE FROM $table WHERE tariff_id = ?")->execute([$tariffId]);
    }
}

function cond_add(int $tariffId, array $fields): void
{
    $row = array_merge([
        'name' => 'Условие', 'price_type' => 'PERCENT_BASE', 'value' => 100,
        'date_from' => null, 'date_to' => null, 'min_nights' => null, 'max_nights' => null,
        'arrive_days' => '', 'adults' => null, 'room_type_id' => null, 'active' => 1, 'priority' => 10,
    ], $fields);
    $stmt = db()->prepare('INSERT INTO tariff_conditions (tariff_id, name, price_type, value, date_from, date_to,
        min_nights, max_nights, arrive_days, adults, room_type_id, active, priority)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
    $stmt->execute([
        $tariffId, $row['name'], $row['price_type'], $row['value'], $row['date_from'], $row['date_to'],
        $row['min_nights'], $row['max_nights'], $row['arrive_days'], $row['adults'], $row['room_type_id'],
        $row['active'], $row['priority'],
    ]);
}

// 1. База: будни и выходные.
$tid = tariff_make();
$q = tariff_quote($tid, $typeId, '2026-12-17', '2026-12-19');
check('база: доступен', $q['available'], $q['reason']);
check('база: чт 5000, пт 6000', ($q['nights']['2026-12-17'] ?? 0) === 5000.0 && ($q['nights']['2026-12-18'] ?? 0) === 6000.0, json_encode($q['nights']));
check('база: сумма', $q['total'] === 11000.0, (string)$q['total']);

// 2. Сезонная цена тарифа перекрывает базу.
$pdo->prepare('INSERT INTO tariff_periods (tariff_id, name, date_from, date_to, price, priority) VALUES (?,?,?,?,?,?)')
    ->execute([$tid, 'Высокий сезон', '2026-12-15', '2026-12-31', 7000, 10]);
$q = tariff_quote($tid, $typeId, '2026-12-17', '2026-12-19');
check('период тарифа: 7000 за ночь', ($q['nights']['2026-12-17'] ?? 0) === 7000.0 && ($q['nights']['2026-12-18'] ?? 0) === 7000.0, json_encode($q['nights']));
tariff_clear($tid);

// 3. Скидка от длительности: от 3 ночей −10 %.
cond_add($tid, ['name' => 'от 3 ночей −10 %', 'price_type' => 'PERCENT_BASE', 'value' => 90, 'min_nights' => 3]);
$q = tariff_quote($tid, $typeId, '2026-12-17', '2026-12-19');
check('длительность: 2 ночи без скидки', $q['total'] === 11000.0, (string)$q['total']);
$q = tariff_quote($tid, $typeId, '2026-12-17', '2026-12-20');
// База: 5000 + 6000 + 6000 = 17 000, −10 % → 15 300.
check('длительность: 3 ночи −10 %', $q['total'] === 15300.0, (string)$q['total'] . ' ' . json_encode($q['nights']));
tariff_clear($tid);

// 4. Цена за 1-местное размещение.
cond_add($tid, ['name' => '1-местное −500', 'price_type' => 'OFFSET_BASE', 'value' => -500, 'adults' => 1]);
$q = tariff_quote($tid, $typeId, '2026-12-17', '2026-12-19', 2);
check('размещение: 2 гостя без скидки', $q['total'] === 11000.0, (string)$q['total']);
$q = tariff_quote($tid, $typeId, '2026-12-17', '2026-12-19', 1);
check('размещение: 1 гость −500', $q['total'] === 10000.0, (string)$q['total'] . ' ' . json_encode($q['nights']));
tariff_clear($tid);

// 5. Процент от предыдущего условия.
cond_add($tid, ['name' => '−20 % от базы', 'price_type' => 'PERCENT_BASE', 'value' => 80, 'priority' => 10]);
cond_add($tid, ['name' => '−10 % от предыдущей', 'price_type' => 'PERCENT_PREV', 'value' => 90, 'priority' => 20]);
$q = tariff_quote($tid, $typeId, '2026-12-17', '2026-12-18', 2);
check('проценты: 5000 → 4000 → 3600', ($q['nights']['2026-12-17'] ?? 0) === 3600.0, json_encode($q['nights']));
check('проценты: оба условия применены', count($q['applied']) === 2, json_encode($q['applied'], JSON_UNESCAPED_UNICODE));
tariff_clear($tid);

// 6. Заезд только по пятницам.
$tid2 = tariff_make(['name' => 'Только пятница', 'arrive_days' => '5']);
$q = tariff_quote($tid2, $typeId, '2026-12-17', '2026-12-19');
check('день заезда: четверг отклонён', !$q['available'] && str_contains($q['reason'], 'Заезд'), $q['reason']);
$q = tariff_quote($tid2, $typeId, '2026-12-18', '2026-12-20');
check('день заезда: пятница принята', $q['available'], $q['reason']);

// 7. Закрытие на заезд.
$pdo->prepare('INSERT INTO tariff_closures (tariff_id, close_date, no_checkin, no_checkout) VALUES (?,?,?,?)')
    ->execute([$tid2, '2026-12-18', 1, 0]);
$q = tariff_quote($tid2, $typeId, '2026-12-18', '2026-12-20');
check('закрытие: заезд закрыт', !$q['available'] && str_contains($q['reason'], 'закрыт'), $q['reason']);
tariff_clear($tid2);

// 8. Дней до заезда.
$tid3 = tariff_make(['name' => 'Раннее бронирование', 'days_before_arrival' => 30]);
$q = tariff_quote($tid3, $typeId, '2026-12-20', '2026-12-22', 2, '2026-12-01');
check('раннее: 19 дней — отклонено', !$q['available'] && str_contains($q['reason'], '30'), $q['reason']);
$q = tariff_quote($tid3, $typeId, '2026-12-20', '2026-12-22', 2, '2026-11-01');
check('раннее: 49 дней — принято', $q['available'], $q['reason']);
tariff_clear($tid3);

// 9. Максимальная длительность.
$tid4 = tariff_make(['name' => 'Короткий', 'max_stay' => 2]);
$q = tariff_quote($tid4, $typeId, '2026-12-17', '2026-12-20');
check('макс. длительность: 3 ночи отклонены', !$q['available'] && str_contains($q['reason'], 'Максимум'), $q['reason']);

if ($fail > 0) {
    echo "\nПровалено: $fail\n";
    exit(1);
}
echo "\nВсе проверки пройдены.\n";
