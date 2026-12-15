<?php
declare(strict_types=1);

/**
 * Полный бэкап системы в ZIP: база, storage и локальный конфиг.
 *
 * Запуск:
 *   php bin/backup.php            # storage/backups/booking-ГГГГММДД-ЧЧММСС.zip
 *   php bin/backup.php --quiet    # без вывода при успехе (для cron)
 *
 * Старые архивы удаляются по сроку хранения (backup_keep_days, по умолчанию 14 дней).
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/dump.php';
require __DIR__ . '/../src/zip.php';
require __DIR__ . '/../src/git.php';
require __DIR__ . '/../src/backup.php';

$quiet = in_array('--quiet', $argv, true);

$result = backup_create();
if (!$result['ok']) {
    fwrite(STDERR, 'FAIL: ' . (string)$result['error'] . PHP_EOL);
    exit(1);
}

if (!$quiet) {
    fwrite(STDOUT, sprintf(
        'OK: %s (%s, файлов %d, коммит %s)%s',
        $result['path'],
        backup_size_text((int)$result['size']),
        (int)$result['entries'],
        (string)($result['commit'] ?? '—'),
        PHP_EOL
    ));
}
exit(0);
