<?php
declare(strict_types=1);

/**
 * CLI: снять неоплаченные заявки, у которых истёк срок предоплаты.
 * Пример расписания: каждые 10 минут.
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/domain.php';

try {
    $stmt = db()->prepare("SELECT id FROM bookings
        WHERE status = 'AWAITING' AND prepay_due_at IS NOT NULL AND prepay_due_at < CURRENT_TIMESTAMP
          AND (prepay_required <= 0 OR prepaid < prepay_required)");
    $stmt->execute();
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    foreach ($ids as $id) {
        booking_cancel($id, 'Не оплачена предоплата в срок', 'Система');
    }
    fwrite(STDOUT, sprintf('снято неоплаченных заявок: %d%s', count($ids), PHP_EOL));
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
