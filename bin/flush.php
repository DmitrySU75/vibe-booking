<?php
declare(strict_types=1);

/**
 * CLI: отправить очередь выгрузки в каналы. Ставится в cron.
 * Расписание примерное: каждые 5 минут, /usr/bin/php /var/www/booking/bin/flush.php
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/domain.php';

try {
    $result = outbox_flush(100);
    fwrite(STDOUT, sprintf("очередь: отправлено %d, ошибок %d, всего %d%s",
        $result['sent'], $result['failed'], $result['total'], PHP_EOL));
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
