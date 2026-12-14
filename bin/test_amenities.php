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

echo "Загрузка иконок и санитайзер SVG\n";
$evilSvg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" onload="alert(1)">'
    . '<script>alert(2)</script><a xlink:href="javascript:alert(3)">x</a><circle cx="12" cy="12" r="8" fill="none" stroke="#000"/>'
    . '<image href="https://evil.example/x.png"/></svg>';
$clean = amenity_sanitize_svg($evilSvg);
check('script вырезан из SVG', !str_contains($clean, '<script'));
check('onload вырезан из SVG', !str_contains($clean, 'onload'));
check('javascript: ссылка вырезана', !str_contains($clean, 'javascript:'));
check('внешняя картинка вырезана', !str_contains($clean, '<image'));
check('графика сохранена', str_contains($clean, '<circle'));

$dir = amenity_icons_dir();
$tmpSvg = $dir . '/upload_test.svg';
file_put_contents($tmpSvg, $evilSvg);
$fname = amenity_store_icon_file(['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmpSvg, 'size' => filesize($tmpSvg), 'name' => 'evil.svg'], $customId);
check('файл сохранён в storage/amenities', amenity_icon_path($fname) !== null);
check('сохранённый SVG санитизирован', !str_contains((string)file_get_contents(amenity_icon_path($fname)), '<script'));

$tmpBad = $dir . '/fake.png';
file_put_contents($tmpBad, 'not an image');
$badRejected = false;
try {
    amenity_store_icon_file(['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmpBad, 'size' => 12, 'name' => 'fake.png'], $customId);
} catch (InvalidArgumentException $e) {
    $badRejected = true;
}
check('поддельный PNG отклонён', $badRejected);

echo "Иконки по локациям\n";
$pdo->exec("INSERT INTO locations (name, code, sort, active) VALUES ('Локация А','la',10,1),('Локация Б','lb',10,1)");
$locA = (int)$pdo->query("SELECT id FROM locations WHERE code='la'")->fetchColumn();
$locB = (int)$pdo->query("SELECT id FROM locations WHERE code='lb'")->fetchColumn();
$pdo->exec("INSERT INTO objects (name, address, location_id, active) VALUES ('Объект А','',$locA,1)");
$objA = (int)$pdo->lastInsertId();
$pdo->exec("INSERT INTO room_types (object_id, name, base_price, min_stay) VALUES ($objA,'Тип А',1000,1)");
$typeA = (int)$pdo->lastInsertId();

$localAmenity = amenity_save(0, ['location_id' => $locA, 'name' => 'Беседка А', 'icon' => 'terrace', 'active' => 1]);
$pickerA = array_column(amenities_for_picker($locA), 'name');
$pickerB = array_column(amenities_for_picker($locB), 'name');
check('локальное удобство видно в своей локации', in_array('Беседка А', $pickerA, true));
check('локальное удобство скрыто в чужой локации', !in_array('Беседка А', $pickerB, true));
check('общее удобство видно в обеих', in_array('Wi-Fi', $pickerA, true) && in_array('Wi-Fi', $pickerB, true));

type_amenities_set($typeA, [$wifiId]);
amenity_default_icon_set($wifiId, $fname);
$forA = amenities_for_type($typeA);
check('без переопределения берётся иконка по умолчанию', ($forA[0]['icon_file'] ?? '') === $fname);

$tmpSvg2 = $dir . '/upload_loc.svg';
file_put_contents($tmpSvg2, '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><rect x="2" y="2" width="20" height="20"/></svg>');
$locFile = amenity_store_icon_file(['error' => UPLOAD_ERR_OK, 'tmp_name' => $tmpSvg2, 'size' => filesize($tmpSvg2), 'name' => 'loc.svg'], $wifiId, $locA);
amenity_location_icon_set($wifiId, $locA, $locFile);
$forA = amenities_for_type($typeA);
check('для локации А берётся её иконка', ($forA[0]['icon_file'] ?? '') === $locFile);
check('в img-теге выводится файл иконки', str_contains(amenity_icon_html($forA[0]), '/amenity-icon/' . $locFile));

amenity_location_icon_set($wifiId, $locA, '');
$forA = amenities_for_type($typeA);
check('сброс возвращает иконку по умолчанию', ($forA[0]['icon_file'] ?? '') === $fname);

amenity_location_icon_set($wifiId, $locA, '');
amenity_default_icon_set($wifiId, '');
amenity_remove_icon_file($fname);
amenity_remove_icon_file($locFile);
check('файлы иконок удалены при сбросе', amenity_icon_path($fname) === null && amenity_icon_path($locFile) === null);

echo PHP_EOL, 'Проверок: 27, ошибок: ', $failures, PHP_EOL;
exit($failures > 0 ? 1 : 0);
