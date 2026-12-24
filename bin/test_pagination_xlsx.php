<?php
declare(strict_types=1);

/**
 * Постраничный вывод и сборка .xlsx без внешних библиотек.
 * Запуск: php bin/test_pagination_xlsx.php
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

mb_internal_encoding('UTF-8');
require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/pagination.php';
require __DIR__ . '/../src/xlsx.php';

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

// Границы страниц
$first = pagination_state(1657, 1, 50);
check('страниц 34 при 1657 и по 50', $first['pages'] === 34, (string)$first['pages']);
check('первая страница: 1–50', $first['from'] === 1 && $first['to'] === 50, $first['from'] . '–' . $first['to']);
check('смещение первой страницы 0', $first['offset'] === 0);

$last = pagination_state(1657, 34, 50);
check('последняя страница: 1651–1657', $last['from'] === 1651 && $last['to'] === 1657, $last['from'] . '–' . $last['to']);
check('смещение последней страницы 1650', $last['offset'] === 1650, (string)$last['offset']);

$over = pagination_state(10, 99, 50);
check('страница за пределом подрезается', $over['page'] === 1, (string)$over['page']);

$empty = pagination_state(0, 1, 50);
check('пустой список: 0–0', $empty['from'] === 0 && $empty['to'] === 0, $empty['from'] . '–' . $empty['to']);
check('пустой список: одна страница', $empty['pages'] === 1, (string)$empty['pages']);

$big = pagination_state(5000, 3, 500);
check('по 500: третья страница 1001–1500', $big['from'] === 1001 && $big['to'] === 1500, $big['from'] . '–' . $big['to']);

// Ссылки сохраняют фильтры
$_GET = ['q' => 'Петров', 'location' => '2', 'page' => '5', 'per' => '100'];
$_SERVER['REQUEST_URI'] = '/guests?q=Петров&location=2&page=5&per=100';
$link = pagination_url(['page' => 2, 'per' => 100], []);
check('ссылка ведёт на другую страницу', strpos($link, 'page=2') !== false, $link);
check('фильтр поиска сохранён', strpos($link, '%D0%9F%D0%B5%D1%82%D1%80%D0%BE%D0%B2') !== false
    || strpos($link, 'q=') !== false, $link);
check('локация сохранена', strpos($link, 'location=2') !== false, $link);

// ZIP и xlsx
$zip = zip_store(['a.txt' => 'hello', 'b/c.txt' => 'world']);
check('архив начинается с PK', substr($zip, 0, 2) === 'PK');
check('архив заканчивается EOCD', substr($zip, -22, 4) === "PK\x05\x06");
$eocdCount = unpack('v', substr($zip, -22 + 10, 2))[1] ?? 0;
check('в архиве 2 файла', $eocdCount === 2, (string)$eocdCount);
check('содержимое внутри архива', strpos($zip, 'hello') !== false && strpos($zip, 'b/c.txt') !== false);

check('колонка 1 — A', xlsx_col(1) === 'A', xlsx_col(1));
check('колонка 26 — Z', xlsx_col(26) === 'Z', xlsx_col(26));
check('колонка 27 — AA', xlsx_col(27) === 'AA', xlsx_col(27));
check('колонка 52 — AZ', xlsx_col(52) === 'AZ', xlsx_col(52));

$book = xlsx_build(
    ['Фамилия', 'Телефон', 'Сумма'],
    [['Иванов', '+7 (912) 044-74-44', 1500.5], ['Петров', '', 0]],
    'Гости'
);
check('xlsx начинается с PK', substr($book, 0, 2) === 'PK');
check('в книге есть лист', strpos($book, 'xl/worksheets/sheet1.xml') !== false);
check('в книге есть стили', strpos($book, 'xl/styles.xml') !== false);
check('имя листа записано', strpos($book, 'Гости') !== false);
check('заголовок в таблице', strpos($book, 'Фамилия') !== false);
check('строка данных в таблице', strpos($book, 'Иванов') !== false);
check('телефон в таблице', strpos($book, '044-74-44') !== false);
check('число записано значением', strpos($book, '<v>1500.5</v>') !== false);
check('дробное не стало текстом', strpos($book, 't="inlineStr"><is><t xml:space="preserve">1500.5') === false);

// Запись файла и проверка сигнатуры на диске
$path = sys_get_temp_dir() . '/xlsx-test-' . bin2hex(random_bytes(4)) . '.xlsx';
file_put_contents($path, $book);
$size = (int)filesize($path);
$head = (string)file_get_contents($path, false, null, 0, 2);
check('файл записан', $size > 500, (string)$size);
check('сигнатура файла на диске', $head === 'PK', $head);
@unlink($path);

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено: $fail\n";
exit($fail === 0 ? 0 : 1);
