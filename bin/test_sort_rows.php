<?php
declare(strict_types=1);

/**
 * Сортировка списков по столбцу (стрелки в шапке таблиц номерного фонда).
 * Запуск: php bin/test_sort_rows.php
 */

$tmp = sys_get_temp_dir() . '/sortrows-' . bin2hex(random_bytes(4));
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

$rows = [
    ['id' => 1, 'sort' => 20, 'name' => 'Люкс', 'base_price' => 9000],
    ['id' => 2, 'sort' => 10, 'name' => 'Апартаменты', 'base_price' => 12000],
    ['id' => 3, 'sort' => 30, 'name' => 'Стандарт', 'base_price' => 4000],
];
$ids = static fn(array $list): array => array_column($list, 'id');
$map = ['name' => 'name', 'base' => 'base_price', 'num' => 'sort'];

check('без параметра — исходный порядок', $ids(sort_rows_by($rows, null, 'asc', $map)) === [1, 2, 3]);
check('неизвестный столбец — исходный порядок', $ids(sort_rows_by($rows, 'zzz', 'asc', $map)) === [1, 2, 3]);
check('по названию, А→Я', $ids(sort_rows_by($rows, 'name', 'asc', $map)) === [2, 1, 3],
    implode(',', $ids(sort_rows_by($rows, 'name', 'asc', $map))));
check('по названию, Я→А', $ids(sort_rows_by($rows, 'name', 'desc', $map)) === [3, 1, 2]);
check('по цене, возрастание', $ids(sort_rows_by($rows, 'base', 'asc', $map)) === [3, 1, 2]);
check('по цене, убывание', $ids(sort_rows_by($rows, 'base', 'desc', $map)) === [2, 1, 3]);
check('по номеру порядка', $ids(sort_rows_by($rows, 'num', 'asc', $map)) === [2, 1, 3],
    implode(',', $ids(sort_rows_by($rows, 'num', 'asc', $map))));

// Функция значения: число номеров в категории.
$counts = [1 => 5, 2 => 1, 3 => 3];
$byCount = sort_rows_by($rows, 'rooms', 'asc', [
    'rooms' => static fn(array $r): int => $counts[$r['id']],
]);
check('по вычисляемому значению', $ids($byCount) === [2, 3, 1]);

// Числовая строка «10» не должна вставать перед «9».
$numeric = [
    ['id' => 1, 'val' => '9'],
    ['id' => 2, 'val' => '10'],
];
check('числа сравниваются как числа', $ids(sort_rows_by($numeric, 'val', 'asc', ['val' => 'val'])) === [1, 2]);

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
