<?php
declare(strict_types=1);

/**
 * Восстановление системы из архива, который делает bin/backup.php.
 *
 * Запуск (только из консоли):
 *   php bin/restore.php storage/backups/booking-20261215-031500.zip --yes
 *   php bin/restore.php <архив> --yes --db-only     # только база
 *   php bin/restore.php <архив> --yes --files-only  # только storage и конфиг
 *
 * Что делает:
 *   1. распаковывает архив во временный каталог и читает manifest.json;
 *   2. сохраняет текущее состояние (storage переименовывается, конфиг копируется);
 *   3. очищает таблицы и загружает дамп (или подменяет файл SQLite);
 *   4. возвращает storage и config.local.php;
 *   5. прогоняет bin/migrate.php и печатает итог.
 *
 * Ничего не делает без флага --yes: восстановление перезаписывает данные.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "Восстановление доступно только из консоли.\n";
    exit(1);
}

$args = array_slice($argv, 1);
$archive = '';
$confirmed = false;
$dbOnly = false;
$filesOnly = false;
foreach ($args as $arg) {
    if ($arg === '--yes' || $arg === '-y') {
        $confirmed = true;
    } elseif ($arg === '--db-only') {
        $dbOnly = true;
    } elseif ($arg === '--files-only') {
        $filesOnly = true;
    } elseif ($arg !== '' && !str_starts_with($arg, '-')) {
        $archive = $arg;
    }
}

if ($archive === '') {
    fwrite(STDERR, "Укажите архив: php bin/restore.php <файл.zip> --yes\n");
    exit(2);
}
if (!is_file($archive) || !is_readable($archive)) {
    fwrite(STDERR, "Архив не найден или недоступен: $archive\n");
    exit(2);
}
if (!$confirmed) {
    fwrite(STDERR, "Восстановление перезапишет данные. Повторите с флагом --yes.\n");
    exit(3);
}

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/dump.php';
require __DIR__ . '/../src/zip.php';
require __DIR__ . '/../src/git.php';
require __DIR__ . '/../src/backup.php';

$stamp = date('Ymd-His');
$work = sys_get_temp_dir() . '/restore-' . $stamp . '-' . bin2hex(random_bytes(3));
$log = static function (string $line): void {
    fwrite(STDOUT, $line . PHP_EOL);
};

$log('Архив: ' . $archive);
$entries = zip_entries($archive);
if ($entries === []) {
    fwrite(STDERR, "Архив пуст или повреждён.\n");
    exit(4);
}
if (!isset($entries['manifest.json'])) {
    fwrite(STDERR, "В архиве нет manifest.json — это не бэкап системы.\n");
    exit(4);
}

$extracted = zip_extract($archive, $work);
if ($extracted === []) {
    fwrite(STDERR, "Не удалось распаковать архив.\n");
    exit(4);
}

$manifest = json_decode((string)@file_get_contents($work . '/manifest.json'), true);
if (!is_array($manifest)) {
    fwrite(STDERR, "manifest.json повреждён.\n");
    exit(4);
}

$log('Бэкап от ' . (string)($manifest['created_at'] ?? '—')
    . ', драйвер ' . (string)($manifest['driver'] ?? '—')
    . ', коммит ' . (string)($manifest['commit'] ?? '—'));

if ((string)($manifest['driver'] ?? '') !== db_driver()) {
    $log('ВНИМАНИЕ: бэкап снят с ' . (string)($manifest['driver'] ?? '?')
        . ', сейчас работает ' . db_driver() . ' — данные загружаются в текущую базу.');
}

$dumpPath = $work . '/db/dump.sql';
$sqlitePath = $work . '/db/booking.sqlite';
$hasDump = is_file($dumpPath);
$hasSqlite = is_file($sqlitePath);
if (!$dbOnly && !$filesOnly && !$hasDump && !$hasSqlite) {
    fwrite(STDERR, "В архиве нет ни дампа базы, ни файла SQLite.\n");
    exit(4);
}

/* ---------- 1. Страховка: сохранить текущее состояние ---------- */

$storageRoot = rtrim(db_data_dir(), '/');
$stash = $storageRoot . '.before-' . $stamp;
$configFile = git_root() . '/config.local.php';

if (!$dbOnly && is_dir($storageRoot)) {
    if (@rename($storageRoot, $stash)) {
        $log('Текущий storage сохранён: ' . $stash);
    } else {
        $log('ВНИМАНИЕ: не удалось переименовать storage — файлы будут перезаписаны поверх.');
    }
}
if (is_file($configFile)) {
    @copy($configFile, $configFile . '.bak-' . $stamp);
}
if (!is_dir($storageRoot)) {
    @mkdir($storageRoot, 0770, true);
}

/* ---------- 2. База ---------- */

if (!$filesOnly) {
    if ($hasSqlite && db_driver() === 'sqlite') {
        $target = $storageRoot . '/booking.sqlite';
        foreach (['-wal', '-shm'] as $suffix) {
            @unlink($target . $suffix);
        }
        if (!@copy($sqlitePath, $target)) {
            fwrite(STDERR, "Не удалось восстановить файл SQLite.\n");
            exit(5);
        }
        $log('База SQLite восстановлена из файла архива.');
    } elseif ($hasDump) {
        $pdo = db();
        $statements = sql_split((string)file_get_contents($dumpPath));
        $log('Запросов в дампе: ' . count($statements));

        $pdo->beginTransaction();
        try {
            if (db_is_mysql()) {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            }
            foreach (dump_table_order() as $table) {
                try {
                    // Дамп поднимает структуру и данные целиком: чистим таблицу,
                    // иначе INSERT упрётся в первичные ключи.
                    $pdo->exec('DELETE FROM `' . $table . '`');
                } catch (Throwable $e) {
                    // Таблицы может не быть в старом бэкапе — это не ошибка.
                }
            }
            foreach ($statements as $statement) {
                if (preg_match('/^SET\s+/i', $statement)) {
                    try {
                        $pdo->exec($statement);
                    } catch (Throwable $e) {
                        // SET NAMES/FOREIGN_KEY_CHECKS могут не поддерживаться SQLite.
                    }
                    continue;
                }
                $pdo->exec($statement);
            }
            if (db_is_mysql()) {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
            $pdo->commit();
            $log('Дамп загружен.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            fwrite(STDERR, 'Ошибка загрузки дампа: ' . $e->getMessage() . PHP_EOL);
            fwrite(STDERR, 'Текущий storage сохранён в ' . $stash . PHP_EOL);
            exit(5);
        }
    } else {
        $log('В архиве нет базы для текущего драйвера — база оставлена как есть.');
    }
}

/* ---------- 3. Файлы и конфиг ---------- */

if (!$dbOnly) {
    $restored = 0;
    foreach ($extracted as $name) {
        if (!str_starts_with($name, 'storage/')) {
            continue;
        }
        $relative = substr($name, strlen('storage/'));
        if ($relative === '') {
            continue;
        }
        $from = $work . '/' . $name;
        $to = $storageRoot . '/' . $relative;
        $dir = dirname($to);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            continue;
        }
        if (@copy($from, $to)) {
            $restored++;
        }
    }
    $log('Файлов storage восстановлено: ' . $restored);

    $backupConfig = $work . '/config/config.local.php';
    if (is_file($backupConfig)) {
        if (@copy($backupConfig, $configFile)) {
            $log('config.local.php восстановлен (прежний — рядом с суффиксом .bak-' . $stamp . ').');
        } else {
            $log('ВНИМАНИЕ: не удалось записать config.local.php.');
        }
    }
}

/* ---------- 4. Миграции и проверка ---------- */

$migrate = php_cli_run('bin/migrate.php', 180);
$log('php bin/migrate.php — ' . ($migrate['ok'] ? 'ok' : 'ошибка'));
if ($migrate['out'] !== '') {
    $log($migrate['out']);
}

try {
    $counts = [];
    foreach (['bookings', 'guests', 'payments', 'staff'] as $table) {
        $counts[$table] = (int)db()->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }
    $log('Проверка: ' . json_encode($counts, JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    fwrite(STDERR, 'Проверка базы не удалась: ' . $e->getMessage() . PHP_EOL);
}

foreach (['manifest.json', 'db', 'storage', 'config'] as $dir) {
    $path = $work . '/' . $dir;
    if (is_file($path)) {
        @unlink($path);
        continue;
    }
    if (!is_dir($path)) {
        continue;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($path);
}
@rmdir($work);

$log('Готово. Прежнее состояние storage: ' . $stash);
exit(0);
