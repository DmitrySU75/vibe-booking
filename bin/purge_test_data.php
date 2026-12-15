<?php
declare(strict_types=1);

/**
 * Удаление тестовых данных: все брони и все объекты размещения с категориями и номерами.
 *
 * Запуск: php bin/purge_test_data.php            — только показать, что будет удалено
 *         php bin/purge_test_data.php --apply    — удалить
 */

$apply = in_array('--apply', $argv, true);

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;
require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/domain.php';

$pdo = db();
echo 'Драйвер: ' . db_driver() . ($apply ? ' · удаление включено' : ' · холостой прогон (--apply удалит)') . PHP_EOL;

$count = static function (string $sql) use ($pdo): int {
    return (int)$pdo->query($sql)->fetchColumn();
};

$bookings = $count('SELECT COUNT(*) FROM bookings');
$rooms = $count('SELECT COUNT(*) FROM rooms');
$types = $count('SELECT COUNT(*) FROM room_types');
$objects = $count('SELECT COUNT(*) FROM objects');
$guests = $count('SELECT COUNT(*) FROM guests');

echo 'Брони: ' . $bookings . PHP_EOL;
echo 'Номера: ' . $rooms . PHP_EOL;
echo 'Категории: ' . $types . PHP_EOL;
echo 'Объекты: ' . $objects . PHP_EOL;
echo 'Гости: ' . $guests . PHP_EOL;

if ($bookings === 0 && $rooms === 0 && $types === 0 && $objects === 0) {
    echo 'Тестовых данных нет.' . PHP_EOL;
    exit(0);
}

if (!$apply) {
    echo PHP_EOL . 'Ничего не изменено. Повторите с --apply.' . PHP_EOL;
    exit(0);
}

$pdo->beginTransaction();
try {
    // Дочерние таблицы брони — раньше самой брони.
    foreach (['booking_services', 'booking_guests', 'booking_log', 'payments', 'payment_intents',
              'holds', 'sync_outbox', 'b24_outbox', 'one_c_outbox', 'booking_groups', 'bookings'] as $table) {
        $pdo->exec('DELETE FROM ' . $table);
        echo 'Очищено: ' . $table . PHP_EOL;
    }
    foreach (['room_type_services', 'room_type_amenities', 'rate_periods', 'rooms', 'room_types', 'objects'] as $table) {
        $pdo->exec('DELETE FROM ' . $table);
        echo 'Очищено: ' . $table . PHP_EOL;
    }
    // Гости без броней — тоже тестовые.
    $pdo->exec('DELETE FROM guests WHERE id NOT IN (SELECT DISTINCT guest_id FROM bookings WHERE guest_id IS NOT NULL)');
    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    echo 'Ошибка, ничего не удалено: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}

echo PHP_EOL . 'Готово. Осталось: броней ' . $count('SELECT COUNT(*) FROM bookings')
    . ', объектов ' . $count('SELECT COUNT(*) FROM objects')
    . ', категорий ' . $count('SELECT COUNT(*) FROM room_types')
    . ', гостей ' . $count('SELECT COUNT(*) FROM guests') . PHP_EOL;
