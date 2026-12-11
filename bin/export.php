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

$target = $argv[1] ?? (db_data_dir() . '/export-' . date('Ymd-His') . '.sql');
$pdo = db();

$schema = require __DIR__ . '/../src/schema.php';

// Порядок важен: сначала справочники, затем зависимые таблицы.
$order = [
    'objects', 'room_types', 'rooms', 'rate_periods', 'guests', 'channels',
    'bookings', 'blocks', 'payments', 'payment_intents', 'staff',
    'booking_log', 'sync_outbox', 'settings', 'schema_meta',
];

$ddlByTable = [];
foreach ($schema as $ddl) {
    if (preg_match('/CREATE TABLE IF NOT EXISTS\s+(\w+)/i', $ddl, $m)) {
        $ddlByTable[$m[1]] = $ddl;
    }
}

$out = [];
$out[] = '-- Дамп системы бронирования: ' . date('d.m.Y H:i:s');
$out[] = '-- Драйвер источника: ' . db_driver();
$out[] = 'SET NAMES utf8mb4;';
$out[] = 'SET FOREIGN_KEY_CHECKS = 0;';
$out[] = '';

$totalRows = 0;
foreach ($order as $table) {
    if (!isset($ddlByTable[$table])) {
        continue;
    }
    $out[] = '-- ' . $table;
    $out[] = $ddlByTable[$table] . ';';

    try {
        $rows = $pdo->query('SELECT * FROM ' . $table)->fetchAll();
    } catch (Throwable $e) {
        $out[] = '-- пропущено: ' . $e->getMessage();
        $out[] = '';
        continue;
    }
    if (!$rows) {
        $out[] = '';
        continue;
    }

    $columns = array_keys($rows[0]);
    $columnList = '`' . implode('`, `', $columns) . '`';
    foreach (array_chunk($rows, 100) as $chunk) {
        $values = [];
        foreach ($chunk as $row) {
            $parts = [];
            foreach ($columns as $col) {
                $value = $row[$col] ?? null;
                if ($value === null) {
                    $parts[] = 'NULL';
                } elseif (is_int($value) || is_float($value)) {
                    $parts[] = (string)$value;
                } else {
                    $parts[] = $pdo->quote((string)$value);
                }
            }
            $values[] = '(' . implode(',', $parts) . ')';
            $totalRows++;
        }
        $out[] = 'INSERT INTO `' . $table . '` (' . $columnList . ') VALUES';
        $out[] = implode(",\n", $values) . ';';
    }
    $out[] = '';
}

$out[] = 'SET FOREIGN_KEY_CHECKS = 1;';
$out[] = '';

if (@file_put_contents($target, implode("\n", $out)) === false) {
    fwrite(STDERR, 'FAIL: не удалось записать ' . $target . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, sprintf('OK: %s, строк %d, драйвер %s%s', $target, $totalRows, db_driver(), PHP_EOL));
