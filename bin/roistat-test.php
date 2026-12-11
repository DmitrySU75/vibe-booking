<?php
declare(strict_types=1);

/**
 * Проверка связки с Roistat: печатает настройки и отправляет тестовое событие.
 *   php bin/roistat-test.php [номер-брони]
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/domain.php';

$settings = json_decode((string)setting_get('roistat', '{}'), true);
if (!is_array($settings)) {
    $settings = [];
}

fwrite(STDOUT, 'Roistat: ' . (empty($settings['enabled']) ? 'выключен' : 'включён') . PHP_EOL);
fwrite(STDOUT, 'Вебхук: ' . (($settings['webhook'] ?? '') !== '' ? 'задан' : 'не задан') . PHP_EOL);

$id = (int)($argv[1] ?? 0);
if ($id <= 0) {
    $last = db()->query('SELECT id FROM bookings ORDER BY id DESC LIMIT 1')->fetchColumn();
    $id = (int)$last;
}

$booking = $id > 0 ? booking_get($id) : null;
if (!$booking) {
    fwrite(STDERR, 'Броней нет — отправлять нечего.' . PHP_EOL);
    exit(1);
}

fwrite(STDOUT, sprintf('Бронь %s, метка визита: %s%s',
    (string)$booking['code'],
    ($booking['roistat_visit'] ?? '') !== '' ? (string)$booking['roistat_visit'] : 'нет',
    PHP_EOL));

roistat_push('booking.test', $booking);
fwrite(STDOUT, 'Событие отправлено (ошибки, если были, — в storage/app.log).' . PHP_EOL);
