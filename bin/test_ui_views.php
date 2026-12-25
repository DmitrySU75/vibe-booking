<?php
declare(strict_types=1);

/**
 * Разметка изменённых страниц: гости, номерной фонд, тарифы, календарь цен, условия.
 * Смотрим готовый HTML, не заходя в браузер.
 * Запуск: php bin/test_ui_views.php
 */

$tmp = sys_get_temp_dir() . '/booking-views-' . bin2hex(random_bytes(4));
mkdir($tmp, 0770, true);

$config = require __DIR__ . '/../src/config.php';
$config['storage_dir'] = $tmp;
$config['db'] = ['driver' => 'sqlite'];
$config['allow_local_login'] = true;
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
require __DIR__ . '/../src/pagination.php';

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

function render(string $template, array $data): string
{
    $path = __DIR__ . '/../src/views/' . $template . '.php';
    extract($data, EXTR_SKIP);
    ob_start();
    require $path;
    return (string)ob_get_clean();
}

$pdo = db();
// Директор: без прав формы создания не рендерятся, а их разметка нам и нужна.
$pdo->exec('DELETE FROM staff');
$pdo->exec("INSERT INTO staff (id, login, pass_hash, name, email, role, active) VALUES (1, 'ui-test', '', 'Тест', '', 'DIRECTOR', 1)");
$_SESSION['staff_id'] = 1;
// Демо-данные схемы не должны мешать: очищаем справочники перед своими.
foreach (['tariff_periods', 'tariff_room_types', 'tariff_conditions', 'tariff_closures', 'tariffs',
             'rooms', 'room_types', 'directions', 'objects', 'locations'] as $table) {
    $pdo->exec('DELETE FROM ' . $table);
}
$pdo->exec("INSERT INTO locations (id, name) VALUES (1, 'База «Энергетик»')");
$pdo->exec("INSERT INTO objects (id, location_id, name) VALUES (1, 1, 'Корпус А')");
$pdo->exec("INSERT INTO room_types (id, object_id, name, code, base_price, capacity_adults, capacity_children, min_stay)
    VALUES (1, 1, 'Стандарт', 'STD', 5000, 2, 0, 1)");
$pdo->exec("INSERT INTO rooms (id, room_type_id, name, floor, status) VALUES (1, 1, '101', '1', 'ACTIVE')");
$pdo->exec("INSERT INTO tariffs (id, location_id, name, is_default, active, min_stay, max_stay, days_before_arrival, prepay_pct)
    VALUES (1, 1, 'Основной', 1, 1, 1, 0, 0, 0)");
$pdo->exec("INSERT INTO tariff_periods (tariff_id, room_type_id, name, price, date_from, date_to, priority)
    VALUES (1, 1, 'Высокий сезон', 7000, '2026-12-31', '2027-02-24', 10)");

// 1. Гости: колонки «Бронирований» и «Оплачено», значения из статистики.
$html = render('guests', [
    'list' => [[
        'id' => 1, 'last_name' => 'Иванов', 'first_name' => 'Пётр', 'middle_name' => '',
        'phone' => '+7 900 000-00-00', 'email' => 'p@example.com', 'country' => 'Россия',
        'created_at' => '2026-12-01 10:00:00',
    ]],
    'stats' => [1 => ['stays' => 3, 'paid' => 21500.0]],
    'search' => '', 'locations' => [], 'locationSel' => null,
]);
check('гости: колонка «Бронирований»', str_contains($html, 'Бронирований'));
check('гости: колонка «Оплачено»', str_contains($html, 'Оплачено'));
check('гости: число броней в строке', (bool)preg_match('~<td class="num"><b>3</b></td>~u', $html));
check('гости: сумма в строке', str_contains($html, '21 500') || str_contains($html, '21500'));

// 2. Номерной фонд: блок «Номера» без двухколоночной сетки.
$html = render('rooms', [
    'types' => [], 'rooms' => [], 'objects' => [], 'locations' => [], 'directions' => [],
    'services' => [], 'typeServices' => [], 'typeAmenities' => [], 'amenityBadges' => [],
    'amenities' => [], 'amenityIcons' => [], 'rules' => [], 'counts' => [], 'typeLoc' => [], 'locationSel' => null,
    'amenityPicker' => static fn(array $a, ?int $l): string => '',
]);
check('номерной фонд: нет сетки .cols вокруг номеров', !str_contains($html, 'class="cols"'), 'найдена .cols');
check('номерной фонд: заголовок страницы', str_contains($html, 'Номерной фонд'));

// 3. Тарифы: вкладки, блоки на всю ширину, форма периода внутри объекта.
$html = render('rates', [
    'groups' => [[
        'id' => 1, 'name' => 'База «Энергетик»',
        'types' => [[
            'id' => 1, 'name' => 'Стандарт', 'code' => 'STD', 'base_price' => 5000,
            'weekend_price' => 6000, 'min_stay' => 1,
        ]],
        'periods' => [[
            'id' => 1, 'name' => 'Высокий сезон', 'type_name' => 'Стандарт', 'room_type_id' => 1,
            'date_from' => '2026-12-31', 'date_to' => '2027-02-24', 'price' => 7000,
            'min_stay' => 1, 'priority' => 10,
        ]],
    ]],
    'globalPeriods' => [], 'types' => [], 'typeLocations' => [], 'locations' => [], 'locationSel' => null,
]);
check('тарифы: полоса вкладок из трёх ссылок', substr_count($html, 'rate-tabs') === 1
    && str_contains($html, '/rates/calendar') && str_contains($html, '/tariffs'));
check('тарифы: вкладка «Тарифы» активна', (bool)preg_match('~<a href="/rates" class="on"~u', $html));
check('тарифы: нет сетки .cols', !str_contains($html, 'class="cols"'));
check('тарифы: форма периода под объектом', str_contains($html, 'Добавить период — База «Энергетик»'));
check('тарифы: категория у периода', str_contains($html, '<td>Стандарт</td>'));
check('тарифы: локация в форме фиксирована', (bool)preg_match('~name="location_id" value="1"~u', $html));

// 4. Календарь цен: шапка пн–вс и пустые клетки до первого дня.
$days = [];
$first = new DateTimeImmutable('2026-02-01'); // воскресенье: 6 пустых клеток до него
for ($i = 0; $i < 5; $i++) {
    $d = $first->modify('+' . $i . ' days');
    $days[] = ['date' => $d->format('Y-m-d'), 'dow' => (int)$d->format('N'), 'price' => 5000, 'rate' => null];
}
$html = render('rates_calendar', [
    'types' => [['id' => 1, 'name' => 'Стандарт']], 'typeId' => 1, 'type' => ['base_price' => 5000],
    'days' => $days,
    'window' => ['view' => 'month', 'from' => '2026-02-01', 'to' => '2026-02-28', 'prev' => '2026-01-01',
        'next' => '2026-03-01', 'label' => 'Февраль 2026', 'months' => [['key' => '2026-02', 'label' => 'Февраль 2026']]],
]);
check('календарь: шапка дней недели', str_contains($html, 'rpc-weekdays'));
check('календарь: неделя начинается с понедельника',
    (bool)preg_match('~rpc-weekdays.*?>пн<.*?>вт<.*?>ср<.*?>чт<.*?>пт<.*?>сб<.*?>вс<~us', $html));
check('календарь: шесть пустых клеток перед 1 февраля', substr_count($html, 'rpc-blank') === 6,
    'пустых: ' . substr_count($html, 'rpc-blank'));
check('календарь: вкладка «Календарь цен» активна', (bool)preg_match('~href="/rates/calendar" class="on"~u', $html));

// 5. Условия: у сезонных цен видно категорию и пояснение.
$tariff = [
    'id' => 1, 'name' => 'Основной', 'location_name' => 'База «Энергетик»', 'description' => '', 'sort' => 10,
    'is_default' => 1, 'active' => 1, 'min_stay' => 1, 'max_stay' => 0, 'days_before_arrival' => 0,
    'prepay_pct' => 0, 'arrive_days' => '', 'depart_days' => '', 'type_ids' => [],
    'conditions' => [], 'closures' => [],
    'periods' => [[
        'id' => 1, 'name' => 'Высокий сезон', 'room_type_id' => 1, 'date_from' => '2026-12-31',
        'date_to' => '2027-02-24', 'price' => 7000, 'min_stay' => 1,
    ]],
];
$html = render('tariffs', [
    'tariffs' => [$tariff], 'types' => [], 'typeNames' => [1 => 'Стандарт'],
    'locations' => [], 'locationSel' => null,
]);
check('условия: вкладка «Условия» активна', (bool)preg_match('~href="/tariffs" class="on"~u', $html));
check('условия: пояснение к сезонным ценам', str_contains($html, 'Перекрывает базовую цену категории'));
check('условия: категория в строке периода', str_contains($html, '<td>Стандарт</td>'));

if ($fail > 0) {
    echo "\nПровалено: $fail\n";
    exit(1);
}
echo "\nВсе проверки пройдены.\n";
