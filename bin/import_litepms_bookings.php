<?php
declare(strict_types=1);

/**
 * Пакетный импорт броней из Lite PMS с учётом лимитов API.
 *
 *   php bin/import_litepms_bookings.php                          # чтение: что нашлось (100 с начала)
 *   php bin/import_litepms_bookings.php --limit=500               # чтение, 500 броней
 *   php bin/import_litepms_bookings.php --from=2025-01-01         # чтение с даты
 *   php bin/import_litepms_bookings.php --apply                   # запись в нашу базу
 *
 * По умолчанию ничего не пишется: скрипт только читает API и показывает отчёт.
 * Ограничитель частоты (4/сек, 190/мин, 4900/час) и повтор на 429 работают
 * внутри litepms_call(), поэтому обход страниц не превышает лимиты LitePMS.
 *
 * Каналы продаж не изменяются: импортированные брони помечаются источником
 * LitePMS и привязываются к каналу MBron, если он есть, иначе к «Своему сайту».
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

$opts = $argv ?? [];
$arg = static function (string $name, ?string $default = null) use ($opts): ?string {
    foreach ($opts as $one) {
        if (str_starts_with((string)$one, '--' . $name . '=')) {
            return substr((string)$one, strlen($name) + 3);
        }
    }
    return $default;
};

$apply = in_array('--apply', $opts, true);
$paymentsOnly = in_array('--payments', $opts, true);
$servicesOnly = in_array('--services', $opts, true);
$showFields = in_array('--show-fields', $opts, true);
$limit = max(1, min(5000, (int)($arg('limit', '100') ?? 100)));
$from = (string)($arg('from', '2000-01-01') ?? '2000-01-01');   // «с начала»
$to = (string)($arg('to', date('Y-m-d')) ?? date('Y-m-d'));
$type = (string)($arg('type', 'booking') ?? 'booking');

if (!valid_date($from) || !valid_date($to) || $to < $from) {
    fwrite(STDERR, "Неверный период: {$from} — {$to}\n");
    exit(2);
}
if (!in_array($type, ['booking', 'stay', 'checkin', 'checkout'], true)) {
    fwrite(STDERR, "Неверный тип поиска: {$type}\n");
    exit(2);
}
if (!litepms_enabled()) {
    fwrite(STDERR, "Не заданы LITEPMS_LOGIN и LITEPMS_HASH — читать нечего.\n");
    fwrite(STDERR, "Ключи вписываются в config.local.php ('litepms' => ['login' => …, 'hash' => …])\n");
    fwrite(STDERR, "или в переменные окружения LITEPMS_LOGIN и LITEPMS_HASH.\n");
    exit(3);
}

echo "LitePMS: {$from} — {$to}, тип «{$type}», лимит {$limit} броней\n";
echo $apply ? "Режим: ЗАПИСЬ в базу\n" : "Режим: только чтение (для записи добавьте --apply)\n";

/**
 * Значение брони по нескольким возможным именам полей LitePMS.
 */
$pick = static function (array $row, array $keys, string $default = ''): string {
    foreach ($keys as $key) {
        if (isset($row[$key]) && !is_array($row[$key]) && (string)$row[$key] !== '') {
            return (string)$row[$key];
        }
    }
    return $default;
};

$dateOf = static function (array $row, array $keys): ?string {
    foreach ($keys as $key) {
        $raw = (string)($row[$key] ?? '');
        if ($raw === '') {
            continue;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $m)) {
            return $m[1];
        }
        $ts = strtotime($raw);
        if ($ts !== false) {
            return date('Y-m-d', $ts);
        }
    }
    return null;
};

/** Разбор услуги LitePMS (getBookingServices) в поля booking_services. */
$mapService = static function (array $row): array {
    $name = '';
    foreach (['title', 'name', 'service_name', 'service'] as $k) {
        if (isset($row[$k]) && is_scalar($row[$k]) && (string)$row[$k] !== '') {
            $name = (string)$row[$k];
            break;
        }
    }
    $qty = 1;
    foreach (['quantity', 'qty', 'count', 'persons'] as $k) {
        if (isset($row[$k]) && is_numeric($row[$k]) && (float)$row[$k] > 0) {
            $qty = max(1, (int)$row[$k]);
            break;
        }
    }
    $price = 0.0;
    foreach (['price', 'cost', 'rate'] as $k) {
        if (isset($row[$k]) && is_numeric($row[$k])) {
            $price = (float)$row[$k];
            break;
        }
    }
    $amount = 0.0;
    foreach (['sum', 'amount', 'total', 'service_sum'] as $k) {
        if (isset($row[$k]) && is_numeric($row[$k]) && (float)$row[$k] != 0.0) {
            $amount = (float)$row[$k];
            break;
        }
    }
    if ($amount == 0.0 && $price > 0) {
        $amount = $price * $qty;
    }
    $serviceId = 0;
    foreach (['service_id', 'id'] as $k) {
        if (isset($row[$k]) && is_numeric($row[$k])) {
            $serviceId = (int)$row[$k];
            break;
        }
    }
    return ['name' => $name, 'qty' => $qty, 'price' => $price, 'amount' => $amount, 'service_id' => $serviceId];
};

/** Пересчитать итог брони: проживание (lodging_total) + все услуги. */
$recalcTotal = static function (int $bookingId): void {
    db()->prepare('UPDATE bookings SET total = ROUND(lodging_total + COALESCE(
        (SELECT SUM(amount) FROM booking_services WHERE booking_id = ?), 0), 2) WHERE id = ?')
        ->execute([$bookingId, $bookingId]);
};

$collected = [];
$page = 1;
$pages = 1;
$requests = 0;
try {
    do {
        $res = litepms_call('searchBooking', [
            'from_date' => $from,
            'to_date' => $to,
            'type' => $type,
            'page' => $page,
        ]);
        $requests++;
        $rows = $res['data'] ?? [];
        if (!is_array($rows) || $rows === []) {
            break;
        }
        foreach ($rows as $row) {
            $collected[] = $row;
            if (count($collected) >= $limit) {
                break 2;
            }
        }
        $pages = max(1, (int)($res['pages'] ?? 1));
        $page++;
    } while ($page <= $pages);
} catch (Throwable $e) {
    fwrite(STDERR, "Ошибка чтения: " . $e->getMessage() . "\n");
    exit(4);
}

echo "Запросов к API: {$requests}; получено броней: " . count($collected) . "\n";

if ($collected === []) {
    echo "За этот период LitePMS не вернул броней.\n";
    exit(0);
}

if ($showFields) {
    echo "\nПоля первой брони (для сверки сопоставления):\n";
    foreach (array_keys($collected[0]) as $key) {
        $value = $collected[0][$key];
        echo '  ' . $key . ' = ' . (is_scalar($value) ? (string)$value : json_encode($value, JSON_UNESCAPED_UNICODE)) . "\n";
    }
    echo "\n";
}

// Разбор и отчёт: что готово к записи.
$mappedRoom = 0;
$unmappedRoom = 0;
$already = 0;
$badDates = 0;
$ready = [];
$existingRows = [];
foreach ($collected as $row) {
    $externalId = $pick($row, ['id', 'booking_id', 'reservation_id', 'code']);
    $dateIn = $dateOf($row, ['date_in', 'date_from', 'from_date', 'arrival', 'checkin', 'date_begin']);
    $dateOut = $dateOf($row, ['date_out', 'date_to', 'to_date', 'departure', 'checkout', 'date_end']);
    $extRoom = $pick($row, ['room_id', 'room', 'room_number', 'unit_id', 'apartment_id']);
    $extType = $pick($row, ['category_id', 'room_type_id', 'type_id', 'category']);

    if ($dateIn === null || $dateOut === null || $dateOut <= $dateIn) {
        $badDates++;
        continue;
    }
    if ($externalId !== '') {
        $stmt = db()->prepare("SELECT local_id FROM import_map WHERE source = 'litepms' AND entity = 'booking' AND external_id = ?");
        $stmt->execute([$externalId]);
        $existingLocalId = (int)$stmt->fetchColumn();
        if ($existingLocalId > 0) {
            $already++;
            $existingRows[] = [
                'external_id' => $externalId,
                'local_id' => $existingLocalId,
                'payed' => (float)$pick($row, ['payed', 'paid', 'payment', 'prepay'], '0'),
                'sum' => (float)$pick($row, ['sum', 'total', 'price', 'amount', 'cost'], '0'),
            ];
            continue;
        }
    }
    $roomId = 0;
    if ($extRoom !== '') {
        $stmt = db()->prepare("SELECT local_id FROM import_map WHERE source = 'litepms' AND entity = 'room' AND external_id = ?");
        $stmt->execute([$extRoom]);
        $roomId = (int)$stmt->fetchColumn();
    }
    if ($roomId <= 0 && $extType !== '') {
        $stmt = db()->prepare("SELECT local_id FROM import_map WHERE source = 'litepms' AND entity = 'room_type' AND external_id = ?");
        $stmt->execute([$extType]);
        $typeId = (int)$stmt->fetchColumn();
        if ($typeId > 0) {
            // В одной категории несколько физических номеров: берём свободный
            // на эти даты, иначе исторические брони накладываются друг на друга.
            $stmt = db()->prepare("SELECT id FROM rooms WHERE room_type_id = ? AND status = 'ACTIVE' ORDER BY id");
            $stmt->execute([$typeId]);
            $candidates = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            foreach ($candidates as $candidateId) {
                if (room_is_free($candidateId, $dateIn, $dateOut)) {
                    $roomId = $candidateId;
                    break;
                }
            }
        }
    }
    if ($roomId > 0) {
        $mappedRoom++;
    } else {
        $unmappedRoom++;
    }
    $ready[] = [
        'external_id' => $externalId,
        'date_in' => $dateIn,
        'date_out' => $dateOut,
        'room_id' => $roomId,
        'guest' => $pick($row, ['guest_name', 'fio', 'name', 'client_name', 'customer']),
        // В LitePMS фамилия и имя лежат раздельно — берём их как есть.
        'surname' => $pick($row, ['client_surname', 'surname', 'last_name']),
        'first_name' => $pick($row, ['client_name', 'first_name']),
        'phone' => $pick($row, ['phone', 'guest_phone', 'client_phone', 'tel']),
        'email' => $pick($row, ['email', 'guest_email', 'client_email']),
        'sum' => (float)$pick($row, ['sum', 'total', 'price', 'amount', 'cost'], '0'),
        'payed' => (float)$pick($row, ['payed', 'paid', 'payment', 'prepay'], '0'),
    ];
}

echo "Готовы к записи: " . count($ready) . " (номер сопоставлен: {$mappedRoom}, без сопоставления: {$unmappedRoom})\n";
echo "Уже импортированы ранее: {$already}; пропущены из-за дат: {$badDates}\n";

// Режим «только оплаты»: обновляет prepaid у уже импортированных броней.
if ($paymentsOnly) {
    $withPayed = 0;
    $payedSum = 0.0;
    $toUpdate = [];
    foreach ($existingRows as $row) {
        if ($row['payed'] <= 0) {
            continue;
        }
        $withPayed++;
        $payedSum += $row['payed'];
        $stmt = db()->prepare('SELECT total, prepaid FROM bookings WHERE id = ?');
        $stmt->execute([$row['local_id']]);
        $local = $stmt->fetch();
        if (!$local) {
            continue;
        }
        // payed включает доп. услуги, поэтому берём его целиком, без обрезки по сумме брони.
        $target = round($row['payed'], 2);
        if (abs((float)$local['prepaid'] - $target) > 0.005) {
            $toUpdate[] = ['id' => $row['local_id'], 'prepaid' => $target, 'external_id' => $row['external_id']];
        }
    }
    printf("Из %d импортированных оплачено в LitePMS: %d на сумму %s ₽\n",
        count($existingRows), $withPayed, number_format($payedSum, 2, '.', ' '));
    $servicesCount = 0;
    $servicesSum = 0.0;
    foreach ($existingRows as $row) {
        if ($row['payed'] > 0 && $row['sum'] > 0 && $row['payed'] > $row['sum']) {
            $servicesCount++;
            $servicesSum += $row['payed'] - $row['sum'];
        }
    }
    printf("Из них с оплатой сверх проживания (услуги): %d на сумму %s ₽\n",
        $servicesCount, number_format($servicesSum, 2, '.', ' '));
    printf("К обновлению суммы оплаты: %d\n", count($toUpdate));
    if (!$apply) {
        echo "\nПроверочный прогон завершён: база не изменена.\n";
        exit(0);
    }
    $upd = db()->prepare('UPDATE bookings SET prepaid = ?, updated_at = NOW() WHERE id = ?');
    $done = 0;
    foreach ($toUpdate as $item) {
        $upd->execute([$item['prepaid'], $item['id']]);
        $done++;
    }
    echo "Обновлено броней: {$done}\n";
    exit(0);
}

if (!$apply && !$servicesOnly) {
    echo "\nПроверочный прогон завершён: база не изменена.\n";
    exit(0);
}

// Режим «только услуги»: тянет услуги каждой брони методом getBookingServices.
if ($servicesOnly) {
    $withServices = 0;
    $servicesTotal = 0;
    $servicesSum = 0.0;
    $sample = null;
    $errors = 0;
    $del = db()->prepare('DELETE FROM booking_services WHERE booking_id = ?');
    $ins = db()->prepare('INSERT INTO booking_services (booking_id, service_id, name, qty, price, amount)
        VALUES (?,?,?,?,?,?)');

    foreach ($existingRows as $row) {
        if ($row['external_id'] === '' || !ctype_digit((string)$row['external_id'])) {
            continue;
        }
        try {
            $list = litepms_booking_services((int)$row['external_id']);
        } catch (Throwable $e) {
            $errors++;
            echo '  ! ' . $row['external_id'] . ': ' . $e->getMessage() . "\n";
            continue;
        }
        if (!$list) {
            continue;
        }
        $withServices++;
        if ($sample === null) {
            $sample = $list[0];
        }
        if ($apply) {
            $del->execute([$row['local_id']]);
        }
        foreach ($list as $service) {
            $m = $mapService($service);
            $servicesTotal++;
            $servicesSum += $m['amount'];
            if ($apply) {
                $ins->execute([
                    $row['local_id'],
                    $m['service_id'] > 0 ? $m['service_id'] : null,
                    mb_substr($m['name'], 0, 120),
                    $m['qty'],
                    round($m['price'], 2),
                    round($m['amount'], 2),
                ]);
            }
        }
        // Итог брони пересчитываем сразу: проживание + услуги.
        $recalcTotal($row['local_id']);
    }

    printf("Броней с услугами: %d из %d; услуг: %d на сумму %s ₽\n",
        $withServices, count($existingRows), $servicesTotal, number_format($servicesSum, 2, '.', ' '));
    if ($errors > 0) {
        echo "Ошибок запроса: {$errors}\n";
    }
    if ($sample !== null) {
        echo "Поля первой услуги:\n";
        foreach (array_keys($sample) as $key) {
            $value = $sample[$key];
            echo '  ' . $key . ' = ' . (is_scalar($value) ? (string)$value : json_encode($value, JSON_UNESCAPED_UNICODE)) . "\n";
        }
    }
    if (!$apply) {
        echo "\nПроверочный прогон завершён: база не изменена.\n";
        exit(0);
    }
    echo "Записано услуг: {$servicesTotal}\n";
    exit(0);
}

$created = 0;
$failed = [];
$channelId = null;
$stmt = db()->prepare("SELECT id FROM channels WHERE code = 'LITEPMS' LIMIT 1");
$stmt->execute();
$channelId = (int)$stmt->fetchColumn() ?: null;

foreach ($ready as $item) {
    if ((int)$item['room_id'] <= 0) {
        $failed[] = $item['external_id'] . ': не сопоставлен номер';
        continue;
    }
    $guestId = null;
    if ($item['guest'] !== '' || $item['phone'] !== '') {
        $parts = preg_split('/\s+/u', trim($item['guest'])) ?: [];
        $lastName = trim((string)($item['surname'] ?? ''));
        $firstName = trim((string)($item['first_name'] ?? ''));
        if ($lastName === '') {
            $lastName = $parts[0] ?? trim((string)$item['guest']);
        }
        if ($firstName === '') {
            $firstName = $parts[1] ?? '';
        }
        $guestId = guest_save(null, [
            'last_name' => $lastName,
            'first_name' => $firstName,
            'phone' => $item['phone'],
            'email' => $item['email'],
            'note' => 'Импорт из LitePMS',
        ]);
    }
    $result = booking_create([
        'room_id' => (int)$item['room_id'],
        'date_in' => $item['date_in'],
        'date_out' => $item['date_out'],
        'adults' => 2,
        'children' => 0,
        'guest_id' => $guestId,
        'status' => 'CONFIRMED',
        'source' => 'LITEPMS',
        'channel_id' => $channelId,
        'total' => $item['sum'] > 0 ? $item['sum'] : null,
        // payed в LitePMS — все деньги по брони, включая доп. услуги,
        // поэтому сумма не ограничивается стоимостью проживания.
        'prepaid' => $item['payed'] > 0 ? $item['payed'] : 0,
        'comment' => 'Импорт из LitePMS, бронь ' . $item['external_id'],
        'created_by' => 'Импорт LitePMS',
        // История LitePMS содержит наложения на один номер — переносим как есть.
        'allow_overlap' => true,
    ]);
    if (!$result['ok']) {
        $failed[] = $item['external_id'] . ': ' . (string)($result['error'] ?? 'не создана');
        continue;
    }
    $localId = (int)$result['id'];
    // booking_create всегда пишет prepaid = 0, поэтому сумму оплаты ставим отдельно.
    if ((float)$item['payed'] > 0) {
        // payed включает доп. услуги — пишем как есть, без обрезки по сумме брони.
        $paid = (float)$item['payed'];
        db()->prepare('UPDATE bookings SET prepaid = ?, updated_at = NOW() WHERE id = ?')
            ->execute([round($paid, 2), $localId]);
    }
    if ($item['external_id'] !== '') {
        db()->prepare('INSERT INTO import_map (source, entity, external_id, local_id, updated_at)
            VALUES (?,?,?,?,NOW())')->execute(['litepms', 'booking', $item['external_id'], $localId]);
    }
    // Услуги брони подтягиваем сразу, чтобы сумма услуг не терялась.
    if ($item['external_id'] !== '' && ctype_digit((string)$item['external_id'])) {
        try {
            foreach (litepms_booking_services((int)$item['external_id']) as $service) {
                $m = $mapService($service);
                db()->prepare('INSERT INTO booking_services (booking_id, service_id, name, qty, price, amount)
                    VALUES (?,?,?,?,?,?)')->execute([
                    $localId,
                    $m['service_id'] > 0 ? $m['service_id'] : null,
                    mb_substr($m['name'], 0, 120),
                    $m['qty'],
                    round($m['price'], 2),
                    round($m['amount'], 2),
                ]);
            }
        } catch (Throwable $e) {
            echo '  ! услуги ' . $item['external_id'] . ': ' . $e->getMessage() . "\n";
        }
    }
    // Итог = проживание + услуги: услуги могли добавиться только что.
    $recalcTotal($localId);
    $created++;
}

echo "\nСоздано броней: {$created}\n";
if ($failed) {
    echo "Не создано: " . count($failed) . "\n";
    foreach (array_slice($failed, 0, 20) as $line) {
        echo '  - ' . $line . "\n";
    }
    if (count($failed) > 20) {
        echo '  … ещё ' . (count($failed) - 20) . "\n";
    }
}
echo "Лимиты LitePMS (остатки): " . json_encode(litepms_remaining(), JSON_UNESCAPED_UNICODE) . "\n";
