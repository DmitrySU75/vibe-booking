<?php
declare(strict_types=1);

/**
 * Разовое разделение слипшихся мест в категориях.
 *
 * Старый импорт LitePMS складывал основные и дополнительные места в capacity_adults,
 * из-за чего «6-и местный дом» с одним доп. местом становился «7 взрослых».
 * Скрипт берёт основные места из названия категории и переносит остаток
 * в capacity_extra, где уже указано число дополнительных мест.
 *
 * Запуск: php bin/fix_capacity_extra.php            — холостой прогон
 *         php bin/fix_capacity_extra.php --apply    — записать изменения
 */

$apply = in_array('--apply', $argv, true);

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;
require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/domain.php';

$pdo = db();
db_upgrade($pdo);
echo 'Драйвер: ' . db_driver() . ($apply ? ' · запись включена' : ' · холостой прогон (--apply запишет)') . PHP_EOL;

$rows = $pdo->query('SELECT id, name, capacity_adults, capacity_extra, capacity_children
    FROM room_types ORDER BY id')->fetchAll();

$changed = 0;
$skipped = 0;
$update = $pdo->prepare('UPDATE room_types SET capacity_adults = ?, capacity_extra = ? WHERE id = ?');

foreach ($rows as $row) {
    $adults = (int)$row['capacity_adults'];
    $extra = (int)($row['capacity_extra'] ?? 0);
    $plan = capacity_split_plan((string)$row['name'], $adults, $extra);
    if ($plan === null) {
        $main = capacity_main_from_name((string)$row['name']);
        if ($main < 1) {
            echo sprintf('#%d «%s»: число мест в названии не найдено — оставлено %d%s' . PHP_EOL,
                $row['id'], $row['name'], $adults, $extra > 0 ? '+' . $extra : '');
        } else {
            echo sprintf('#%d «%s»: уже корректно — %d%s' . PHP_EOL,
                $row['id'], $row['name'], $main, $extra > 0 ? '+' . $extra : '');
        }
        $skipped++;
        continue;
    }
    echo sprintf('#%d «%s»: %d%s → %d+%d' . PHP_EOL,
        $row['id'], $row['name'], $adults, $extra > 0 ? '+' . $extra : '', $plan['main'], $plan['extra']);
    if ($apply) {
        $update->execute([$plan['main'], $plan['extra'], (int)$row['id']]);
    }
    $changed++;
}

echo PHP_EOL . ($apply ? 'Изменено категорий: ' : 'К изменению категорий: ') . $changed
    . ', без изменений: ' . $skipped . PHP_EOL;

// Цена доп. места: импорт раньше писал её только в описание («Доп. место: 1 500 ₽/сутки»).
// Переносим в отдельное поле, откуда её берёт расчёт брони.
$priceRows = $pdo->query("SELECT id, name, description FROM room_types
    WHERE COALESCE(extra_price, 0) <= 0 AND description LIKE '%Доп. место%'")->fetchAll();
$priceChanged = 0;
$priceUpdate = $pdo->prepare('UPDATE room_types SET extra_price = ? WHERE id = ?');
foreach ($priceRows as $row) {
    if (!preg_match('/Доп\.\s*место:\s*([\d\s.,]+)\s*₽/u', (string)$row['description'], $m)) {
        echo sprintf('#%d «%s»: цену доп. места в описании не разобрать' . PHP_EOL, $row['id'], $row['name']);
        continue;
    }
    $num = (float)str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim($m[1]));
    if ($num <= 0) {
        continue;
    }
    echo sprintf('#%d «%s»: доп. место %s ₽/сутки' . PHP_EOL, $row['id'], $row['name'], number_format($num, 0, '.', ' '));
    if ($apply) {
        $priceUpdate->execute([$num, (int)$row['id']]);
    }
    $priceChanged++;
}
echo ($apply ? 'Заполнено цен доп. места: ' : 'К заполнению цен доп. места: ') . $priceChanged . PHP_EOL;
