<?php
declare(strict_types=1);

/**
 * Справочник полей бронирования LitePMS: GET /getBookingFields.
 *
 *   php bin/litepms_booking_fields.php            # список полей
 *   php bin/litepms_booking_fields.php --json     # полный ответ API как JSON
 *   php bin/litepms_booking_fields.php --raw      # без сокращения строк
 *
 * Только чтение: в базу ничего не пишется.
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/audit.php';
require __DIR__ . '/../src/companies.php';
require __DIR__ . '/../src/settings.php';
require __DIR__ . '/../src/scope.php';
require __DIR__ . '/../src/group.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/litepms.php';

$args = $argv ?? [];
$asJson = in_array('--json', $args, true);
$raw = in_array('--raw', $args, true);

if (!litepms_enabled()) {
    fwrite(STDERR, "Не заданы LITEPMS_LOGIN и LITEPMS_HASH.\n");
    exit(3);
}

try {
    $response = litepms_booking_fields();
} catch (Throwable $e) {
    fwrite(STDERR, 'Ошибка запроса: ' . $e->getMessage() . "\n");
    exit(4);
}

if ($asJson) {
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

$data = $response['data'] ?? $response;
if (!is_array($data)) {
    echo "Ответ без данных: ", json_encode($response, JSON_UNESCAPED_UNICODE), "\n";
    exit(0);
}

/**
 * Плоский список «поле => описание» из ответа произвольной вложенности:
 * API может вернуть список полей массивом или сгруппировать по разделам.
 */
$rows = [];
// API отдаёт поля объектом «имя поля => {title, type, items?}»,
// поэтому такую форму разбираем сразу, не спускаясь глубже.
$isFieldMap = static function (array $node): bool {
    if ($node === []) {
        return false;
    }
    foreach ($node as $key => $value) {
        if (!is_string($key) || !is_array($value)) {
            return false;
        }
        if (!isset($value['title']) && !isset($value['type'])) {
            return false;
        }
    }
    return true;
};
$walk = static function ($node, string $prefix = '') use (&$walk, &$rows, $isFieldMap): void {
    if (!is_array($node)) {
        return;
    }
    if ($isFieldMap($node)) {
        foreach ($node as $field => $meta) {
            $rows[] = [
                $prefix . $field,
                (string)($meta['type'] ?? ''),
                (string)($meta['title'] ?? ''),
            ];
        }
        return;
    }
    $isList = array_keys($node) === range(0, count($node) - 1);
    foreach ($node as $key => $value) {
        if (is_array($value)) {
            if ($isList) {
                // Элемент списка: считаем его описанием одного поля.
                $name = '';
                foreach (['name', 'code', 'field', 'key', 'id', 'title'] as $k) {
                    if (isset($value[$k]) && is_scalar($value[$k]) && (string)$value[$k] !== '') {
                        $name = (string)$value[$k];
                        break;
                    }
                }
                $title = (string)($value['title'] ?? $value['label'] ?? $value['description'] ?? '');
                $type = (string)($value['type'] ?? $value['field_type'] ?? '');
                $rows[] = [$prefix . ($name !== '' ? $name : '#' . $key), $type, $title];
                continue;
            }
            $walk($value, $prefix . (is_string($key) ? $key . '.' : ''));
        }
    }
};
$walk($data);

if (!$rows) {
    echo "Полей не найдено. Ответ API:\n";
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    exit(0);
}

printf("Полей: %d\n\n", count($rows));
printf("%-34s %-12s %s\n", 'Поле', 'Тип', 'Название');
foreach ($rows as [$name, $type, $title]) {
    $name = $raw ? $name : (mb_strlen($name) > 33 ? mb_substr($name, 0, 32) . '…' : $name);
    $title = $raw ? $title : (mb_strlen($title) > 70 ? mb_substr($title, 0, 69) . '…' : $title);
    printf("%-34s %-12s %s\n", $name, $type, $title);
}
echo "\nЛимиты LitePMS (остатки): ", json_encode(litepms_remaining(), JSON_UNESCAPED_UNICODE), "\n";
