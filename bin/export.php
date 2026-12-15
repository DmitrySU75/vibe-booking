<?php
declare(strict_types=1);

/**
 * Выгрузка всех данных в MySQL-дамп — для переноса на собственный хостинг.
 *
 * Запуск:
 *   php bin/export.php                 # storage/export-ГГГГММДД-ЧЧММСС.sql
 *   php bin/export.php dump.sql        # свой путь
 *
 * Дамп содержит схему (CREATE TABLE IF NOT EXISTS) и данные (INSERT),
 * и загружается на новом сервере командой:
 *   mysql -u booking -p avs_booking < dump.sql
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/dump.php';

$target = $argv[1] ?? (db_data_dir() . '/export-' . date('Ymd-His') . '.sql');

try {
    $batches = db_dump_write($target);
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, sprintf('OK: %s, вставок %d, драйвер %s%s', $target, $batches, db_driver(), PHP_EOL));
