<?php
declare(strict_types=1);

/**
 * CLI: отправить очередь событий в Битрикс24. Ставится в cron рядом с flush.php,
 * например каждые 3 минуты: /usr/bin/php /var/www/booking/bin/b24_flush.php
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/b24_crm.php';

try {
    $result = b24_flush(50);
    fwrite(STDOUT, sprintf("Б24: отправлено %d, ошибок %d, всего %d%s",
        $result['sent'], $result['failed'], $result['total'], PHP_EOL));
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
