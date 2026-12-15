<?php
declare(strict_types=1);

/**
 * Вместимость категорий: основные и дополнительные места не складываются.
 * «6-и местный глэмп дом» с одним доп. местом — это «6+1», а не «7 взрослых».
 * Запуск: php bin/test_capacity.php
 */

$tmp = sys_get_temp_dir() . '/booking-capacity-' . bin2hex(random_bytes(4));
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

// 1. Основные места из названия категории.
$cases = [
    '6-и местный глэмп дом' => 6,
    '4-местный номер'       => 4,
    '2-х местный стандарт'  => 2,
    'Двухместный люкс'      => 0,
    'Глэмп дом'             => 0,
];
foreach ($cases as $name => $expected) {
    $got = capacity_main_from_name($name);
    check('места из названия «' . $name . '» = ' . $expected, $got === $expected, 'получено ' . $got);
}

// 2. Хелперы мест: дополнительные места отдельно, дети отдельно.
$gemple = room_type_places(['capacity_adults' => 6, 'capacity_extra' => 1, 'capacity_children' => 0]);
check('6 основных + 1 дополнительное = 7 гостей', $gemple['guests'] === 7 && $gemple['main'] === 6 && $gemple['extra'] === 1, json_encode($gemple));
check('подпись «6+1»', capacity_label(['capacity_adults' => 6, 'capacity_extra' => 1]) === '6+1');
check('без доп. мест подпись «2»', capacity_label(['capacity_adults' => 2, 'capacity_extra' => 0]) === '2');

$family = room_type_places(['capacity_adults' => 2, 'capacity_extra' => 0, 'capacity_children' => 2]);
check('дети не входят в число основных мест', $family['guests'] === 2 && $family['children'] === 2, json_encode($family));

$legacy = room_type_places(['capacity_adults' => 4]);
check('старая строка без capacity_extra читается как 4+0', $legacy['extra'] === 0 && $legacy['guests'] === 4, json_encode($legacy));

// 3. Колонка появляется при обновлении базы.
$pdo = db();
$cols = [];
foreach ($pdo->query('PRAGMA table_info(room_types)')->fetchAll() as $col) {
    $cols[(string)$col['name']] = true;
}
check('в room_types есть capacity_extra', isset($cols['capacity_extra']));

// 4. План разделения слипшихся мест — им пользуется скрипт bin/fix_capacity_extra.php.
$plan = capacity_split_plan('6-и местный глэмп дом', 7, 0);
check('7 взрослых → 6 основных + 1 дополнительное',
    $plan === ['main' => 6, 'extra' => 1], json_encode($plan));

$plan = capacity_split_plan('4-местный номер', 4, 0);
check('корректную категорию делить не нужно', $plan === null, json_encode($plan));

$plan = capacity_split_plan('Глэмп дом', 7, 0);
check('без числа в названии не трогаем', $plan === null, json_encode($plan));

$plan = capacity_split_plan('4-местный люкс', 5, 1);
check('существующие доп. места прибавляются к остатку',
    $plan === ['main' => 4, 'extra' => 2], json_encode($plan));

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
