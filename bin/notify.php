<?php
declare(strict_types=1);

/**
 * CLI: отправка писем, напоминаний о заезде и обмен с 1С. Ставится в cron.
 * Расписание: каждые 5 минут запускать /usr/bin/php /var/www/booking/bin/notify.php
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/mailer.php';
require __DIR__ . '/../src/notify.php';
require __DIR__ . '/../src/one_c.php';

try {
    $reminders = notify_due_reminders();
    $mail = notify_dispatch(100);
    $oneC = one_c_flush(100);
    fwrite(STDOUT, sprintf(
        "Напоминаний поставлено: %d. Письма: отправлено %d, ошибок %d, всего %d. 1С: отправлено %d, ошибок %d.%s",
        $reminders, $mail['sent'], $mail['failed'], $mail['total'], $oneC['sent'], $oneC['failed'], PHP_EOL
    ));
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
