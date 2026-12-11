<?php
declare(strict_types=1);

/**
 * CLI: применить схему и засеять справочники.
 * Запуск: php bin/migrate.php
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';

try {
    $pdo = db();
    if (db_is_mysql()) {
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    } else {
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    }
    fwrite(STDOUT, sprintf('OK: драйвер %s, таблиц %d%s', db_driver(), count($tables), PHP_EOL));
    foreach (['objects', 'room_types', 'rooms', 'bookings', 'guests', 'channels', 'staff'] as $t) {
        if (in_array($t, $tables, true)) {
            $count = (int)$pdo->query('SELECT COUNT(*) FROM ' . $t)->fetchColumn();
            fwrite(STDOUT, sprintf("  %-12s %d%s", $t, $count, PHP_EOL));
        }
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
