<?php
declare(strict_types=1);

/**
 * Проверки справочника удобств: иконки, выбор в категории, синхронизация текста.
 * Запуск: php bin/test_amenities.php
 */

$tmp = sys_get_temp_dir() . '/booking-amenities-' . bin2hex(random_bytes(4));
mkdir($tmp, 0770, true);
touch($tmp . '/booking.sqlite');

$config = require __DIR__ . '/../src/config.php';
$config['storage_dir'] = $tmp;
$config['db'] = ['driver' => 'sqlite'];
$GLOBALS['APP_CONFIG'] = $config;

date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/amenities.php';

$failures = 0;
function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL '), $name, PHP_EOL;
    if (!$ok) {
        $failures++;
    }
}

$pdo = db();
$all = amenities_all();
check('справочник наполнен по умолчанию', count($all) >= 20);
check('SVG-иконка рендерится', str_starts_with(amenity_icon('wifi'), '<svg') && str_contains(amenity_icon('wifi'), '<path'));
check('неизвестная иконка → star', amenity_icon('no_such') === amenity_icon('star'));

$byName = array_column($all, 'id', 'name');
check('Wi-Fi из справочника', isset($byName['Wi-Fi']));
$wifiId = (int)$byName['Wi-Fi'];
$tvId = (int)$byName['ТВ'];

$customId = amenity_save(0, ['name' => 'Тестовая сауна', 'icon' => 'bath', 'description' => 'Парная на 4 человека', 'sort' => 50, 'active' => 1]);
check('создано своё удобство', $customId > 0);
$rejected = false;
try {
    amenity_save(0, ['name' => '   ']);
} catch (InvalidArgumentException $e) {
    $rejected = true;
}
check('пустое название отклонено', $rejected);

$typeId = (int)$pdo->query('SELECT id FROM room_types ORDER BY id LIMIT 1')->fetchColumn();
type_amenities_set($typeId, [$wifiId, $tvId, $customId, $wifiId, 999999]);
$chosen = type_amenity_ids($typeId);
check('дубли и несуществующие id отброшены', count($chosen) === 3);

$txt = (string)$pdo->query("SELECT amenities FROM room_types WHERE id = " . $typeId)->fetchColumn();
check('текстовая строка синхронизирована', str_contains($txt, 'Wi-Fi') && str_contains($txt, 'Тестовая сауна') && str_contains($txt, 'ТВ'));

$badges = amenities_badges_html(amenities_for_type($typeId));
check('значки выводятся с иконками и описанием', substr_count($badges, '<svg') === 3 && str_contains($badges, 'title='));

amenity_save($customId, ['name' => 'Баня VIP', 'icon' => 'bath', 'description' => 'Парная', 'sort' => 50, 'active' => 1]);
$txtAfter = (string)$pdo->query("SELECT amenities FROM room_types WHERE id = " . $typeId)->fetchColumn();
check('переименование удобства обновляет текст категории', str_contains($txtAfter, 'Баня VIP') && !str_contains($txtAfter, 'Тестовая сауна'));

type_amenities_set($typeId, []);
$txtEmpty = (string)$pdo->query("SELECT amenities FROM room_types WHERE id = " . $typeId)->fetchColumn();
check('очистка удобств обнуляет строку', type_amenity_ids($typeId) === [] && $txtEmpty === '');

echo PHP_EOL, 'Проверок: 12, ошибок: ', $failures, PHP_EOL;
exit($failures > 0 ? 1 : 0);
