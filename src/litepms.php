<?php
declare(strict_types=1);

/**
 * Клиент API Lite PMS (https://litepms.ru/api/{method}).
 *
 * Авторизация — пара login + hash. Ключ задаётся переменными окружения
 * LITEPMS_LOGIN и LITEPMS_HASH либо блоком 'litepms' в config.local.php,
 * чтобы импорт можно было запускать из cron без правки кода.
 *
 * Запросы идут POST (сервер принимает и GET, но часть методов без тела
 * отвечает «from_date or to_date is not defined»), ответ — JSON.
 *
 * Ограничения API: 5 запросов в секунду, 200 в минуту, 5000 в час;
 * при превышении сервер отвечает 429. Остаток приходит в заголовках
 * x-ratelimit-remaining-second|minute|hour. Ограничитель ниже держит
 * окна с небольшим запасом и ждёт освобождения слота вместо 429.
 */

function litepms_config(): array
{
    $cfg = $GLOBALS['APP_CONFIG']['litepms'] ?? [];
    $login = (string)(getenv('LITEPMS_LOGIN') ?: ($cfg['login'] ?? ''));
    $hash = (string)(getenv('LITEPMS_HASH') ?: ($cfg['hash'] ?? ''));
    return [
        'login' => $login,
        'hash' => $hash,
        'base' => rtrim((string)($cfg['base'] ?? 'https://litepms.ru/api/'), '/') . '/',
        'timeout' => (int)($cfg['timeout'] ?? 120),
    ];
}

function litepms_enabled(): bool
{
    $c = litepms_config();
    return $c['login'] !== '' && $c['hash'] !== '';
}

/* ---------- Ограничитель частоты ---------- */

/**
 * Лимиты LitePMS. Небольшой запас (4/сек, 190/мин, 4900/час) оставлен,
 * чтобы сетевая задержка и чужие запросы не упирались в границу.
 */
function litepms_limits_config(): array
{
    $cfg = $GLOBALS['APP_CONFIG']['litepms_limits'] ?? [];
    return [
        'per_second' => max(1, (int)($cfg['per_second'] ?? 4)),
        'per_minute' => max(1, (int)($cfg['per_minute'] ?? 190)),
        'per_hour'   => max(1, (int)($cfg['per_hour'] ?? 4900)),
        'max_retries' => max(0, (int)($cfg['max_retries'] ?? 3)),
    ];
}

/** Часы ограничителя; в тестах подменяются. */
function litepms_clock(): float
{
    return isset($GLOBALS['__litepms_clock']) ? (float)$GLOBALS['__litepms_clock'] : microtime(true);
}

/** Сон ограничителя; в тестах подменяется, чтобы не ждать по-настоящему. */
function litepms_sleep(float $seconds): void
{
    if ($seconds <= 0) {
        return;
    }
    if (isset($GLOBALS['__litepms_sleep']) && is_callable($GLOBALS['__litepms_sleep'])) {
        ($GLOBALS['__litepms_sleep'])($seconds);
        return;
    }
    usleep((int)round(max(0.001, $seconds) * 1000000));
}

/** Файл журнала ограничителя: общий для веба и cron. */
function litepms_rate_file(): string
{
    $dir = (string)($GLOBALS['APP_CONFIG']['storage_dir'] ?? sys_get_temp_dir());
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    return rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'litepms-rate.json';
}

function litepms_rate_log_file(): string
{
    return dirname(litepms_rate_file()) . DIRECTORY_SEPARATOR . 'litepms-rate.log';
}

/** Содержимое журнала: отметки запросов и последние остатки лимитов. */
function litepms_rate_read(): array
{
    $file = litepms_rate_file();
    if (!is_file($file)) {
        return ['ts' => [], 'remaining' => []];
    }
    $data = json_decode((string)@file_get_contents($file), true);
    if (!is_array($data)) {
        return ['ts' => [], 'remaining' => []];
    }
    return [
        'ts' => array_values(array_filter((array)($data['ts'] ?? []), 'is_numeric')),
        'remaining' => is_array($data['remaining'] ?? null) ? $data['remaining'] : [],
    ];
}

/** Текущее состояние окон: сколько запросов сделано за секунду/минуту/час. */
function litepms_rate_state(): array
{
    $data = litepms_rate_read();
    $now = litepms_clock();
    $ts = array_values(array_filter($data['ts'], static fn($v): bool => (float)$v > $now - 3600.0));
    $count = static fn(float $window): int => count(array_filter($ts, static fn($v): bool => (float)$v > $now - $window));
    return [
        'count_second' => $count(1.0),
        'count_minute' => $count(60.0),
        'count_hour' => $count(3600.0),
        'remaining' => $data['remaining'],
    ];
}

function litepms_rate_reset(): void
{
    $file = litepms_rate_file();
    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        return;
    }
    flock($fp, LOCK_EX);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode(['ts' => [], 'remaining' => []]));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
}

/** Запись события ограничителя (429, низкий остаток) в журнал. */
function litepms_rate_log(string $event, string $detail = ''): void
{
    $line = json_encode([
        'at' => date('c', (int)litepms_clock()),
        'event' => $event,
        'detail' => $detail,
    ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
    @file_put_contents(litepms_rate_log_file(), $line, FILE_APPEND | LOCK_EX);
}

function litepms_rate_log_tail(int $limit = 20): array
{
    $file = litepms_rate_log_file();
    if (!is_file($file)) {
        return [];
    }
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $out = [];
    foreach (array_slice($lines, -max(1, $limit)) as $line) {
        $row = json_decode((string)$line, true);
        if (is_array($row)) {
            $out[] = $row;
        }
    }
    return $out;
}

/**
 * Занять слот запроса: если окно заполнено, ждать до освобождения.
 * Журнал защищён flock, поэтому cron и веб-запросы не мешают друг другу.
 */
function litepms_rate_wait(): void
{
    $limits = litepms_limits_config();
    $windows = ['second' => 1.0, 'minute' => 60.0, 'hour' => 3600.0];
    $file = litepms_rate_file();

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $fp = @fopen($file, 'c+');
        if ($fp === false) {
            return; // без журнала не блокируем работу
        }
        flock($fp, LOCK_EX);
        $raw = stream_get_contents($fp);
        $data = json_decode((string)$raw, true);
        $ts = array_values(array_filter((array)($data['ts'] ?? []), 'is_numeric'));
        $remaining = is_array($data['remaining'] ?? null) ? $data['remaining'] : [];
        $now = litepms_clock();
        $ts = array_values(array_filter($ts, static fn($v): bool => (float)$v > $now - 3600.0));

        $wait = 0.0;
        foreach ($windows as $name => $window) {
            $limit = (int)$limits['per_' . $name];
            $inside = array_values(array_filter($ts, static fn($v): bool => (float)$v > $now - $window));
            sort($inside);
            if (count($inside) >= $limit) {
                $mustExpire = $inside[count($inside) - $limit];
                $wait = max($wait, (float)$mustExpire + $window - $now + 0.02);
            }
        }

        if ($wait <= 0.0) {
            $ts[] = $now;
            $payload = json_encode(['ts' => array_values($ts), 'remaining' => $remaining]);
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string)$payload);
            fflush($fp);
            flock($fp, LOCK_UN);
            fclose($fp);
            return;
        }

        flock($fp, LOCK_UN);
        fclose($fp);
        litepms_rate_log('wait', 'ожидание ' . round($wait, 2) . ' с');
        litepms_sleep($wait);
    }
}

/** Сохранить остатки лимитов из заголовков ответа. */
function litepms_remaining_save(array $headers): void
{
    $map = [
        'x-ratelimit-remaining-second' => 'second',
        'x-ratelimit-remaining-second-' => 'second',
        'x-ratelimit-remaining-minute' => 'minute',
        'x-ratelimit-remaining-hour' => 'hour',
    ];
    $remaining = [];
    foreach ($headers as $name => $value) {
        $key = strtolower((string)$name);
        foreach ($map as $prefix => $slot) {
            if ($key === $prefix || str_starts_with($key, $prefix)) {
                $remaining[$slot] = (int)trim((string)(is_array($value) ? end($value) : $value));
            }
        }
    }
    if (!$remaining) {
        return;
    }

    $limits = litepms_limits_config();
    foreach ($remaining as $slot => $left) {
        $limit = (int)$limits['per_' . $slot];
        if ($left <= (int)floor($limit * 0.1)) {
            litepms_rate_log('low_remaining', $slot . ': ' . $left . ' из ' . $limit);
        }
    }

    $file = litepms_rate_file();
    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        return;
    }
    flock($fp, LOCK_EX);
    $data = json_decode((string)stream_get_contents($fp), true);
    $data = is_array($data) ? $data : ['ts' => []];
    $data['remaining'] = array_merge((array)($data['remaining'] ?? []), $remaining);
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, (string)json_encode($data));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
}

function litepms_remaining(): array
{
    return litepms_rate_read()['remaining'];
}

/* ---------- Запросы ---------- */

/**
 * Один HTTP-запрос к API: статус, заголовки (имена в нижнем регистре), тело.
 * В тестах транспорт подменяется через $GLOBALS['__litepms_transport'].
 */
function litepms_http(string $url, ?string $body, int $timeout): array
{
    if (isset($GLOBALS['__litepms_transport']) && is_callable($GLOBALS['__litepms_transport'])) {
        $res = ($GLOBALS['__litepms_transport'])($url, (string)$body, $timeout);
        return is_array($res) ? $res : ['status' => 0, 'headers' => [], 'body' => ''];
    }

    if (function_exists('curl_init')) {
        $headers = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if ($body === null) {
            // Часть методов LitePMS читает параметры только из строки запроса (GET).
            curl_setopt($ch, CURLOPT_HTTPGET, true);
        } else {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        return [
            'status' => $status,
            'headers' => $headers,
            'body' => is_string($raw) ? $raw : '',
            'error' => $err,
        ];
    }

    // Без curl: заголовки достаём из $http_response_header.
    $ctx = stream_context_create(['http' => [
        'method' => $body === null ? 'GET' : 'POST',
        'timeout' => $timeout,
        'ignore_errors' => true,
        'header' => $body === null ? '' : "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => (string)$body,
    ]]);
    $raw = @file_get_contents($url, false, $ctx);
    $headers = [];
    $status = 0;
    foreach ((array)($http_response_header ?? []) as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$line, $m)) {
            $status = (int)$m[1];
            continue;
        }
        $parts = explode(':', (string)$line, 2);
        if (count($parts) === 2) {
            $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
        }
    }
    return ['status' => $status, 'headers' => $headers, 'body' => is_string($raw) ? $raw : ''];
}

/**
 * Один вызов метода с учётом лимитов и повтором на 429.
 * Ошибка сервера ({"status":"error",...}) превращается в исключение:
 * молча продолжать обход нельзя, иначе часть данных потеряется.
 */
/**
 * Вызов метода LitePMS.
 *
 * $asGet = true — параметры уходят в строку запроса (GET). Некоторые методы
 * (например, getBookingServices) читают только query и иначе отвечают
 * «reservation id is not defined».
 */
function litepms_call(string $method, array $params = [], bool $asGet = false): array
{
    $c = litepms_config();
    if ($c['login'] === '' || $c['hash'] === '') {
        throw new RuntimeException('Не заданы LITEPMS_LOGIN и LITEPMS_HASH.');
    }
    $body = 'login=' . rawurlencode($c['login']) . '&hash=' . rawurlencode($c['hash']);
    foreach ($params as $k => $v) {
        if (is_array($v)) {
            foreach ($v as $one) {
                $body .= '&' . rawurlencode($k . '[]') . '=' . rawurlencode((string)$one);
            }
            continue;
        }
        $body .= '&' . rawurlencode((string)$k) . '=' . rawurlencode((string)$v);
    }

    $limits = litepms_limits_config();
    $retries = 0;
    while (true) {
        litepms_rate_wait();
        $res = $asGet
            ? litepms_http($c['base'] . $method . '?' . $body, null, $c['timeout'])
            : litepms_http($c['base'] . $method, $body, $c['timeout']);
        $status = (int)($res['status'] ?? 0);
        $headers = is_array($res['headers'] ?? null) ? $res['headers'] : [];
        litepms_remaining_save($headers);
        $raw = (string)($res['body'] ?? '');

        if ($status === 429) {
            if ($retries >= (int)$limits['max_retries']) {
                litepms_rate_log('429_give_up', $method);
                throw new RuntimeException('Lite PMS: ' . $method . ': превышен лимит запросов (429), '
                    . 'повторы исчерпаны (' . $retries . '). Попробуйте позже.');
            }
            $retryAfter = (float)($headers['retry-after'] ?? 0);
            $delay = $retryAfter > 0 ? $retryAfter : [2.0, 5.0, 10.0][min($retries, 2)];
            litepms_rate_log('429', $method . ', пауза ' . $delay . ' с');
            litepms_sleep($delay);
            $retries++;
            continue;
        }

        if ($status >= 500) {
            if ($retries >= (int)$limits['max_retries']) {
                throw new RuntimeException('Lite PMS: ' . $method . ': сервер ответил ' . $status . '.');
            }
            litepms_sleep(3.0);
            $retries++;
            continue;
        }

        if ($raw === '') {
            throw new RuntimeException('Lite PMS: запрос ' . $method . ' не выполнен ('
                . ($status > 0 ? 'HTTP ' . $status : 'сетевая ошибка') . ').');
        }
        $json = json_decode($raw, true);
        if (!is_array($json)) {
            throw new RuntimeException('Lite PMS: ответ не JSON (' . $method . '): ' . mb_substr($raw, 0, 160));
        }
        if (isset($json['status']) && $json['status'] === 'error') {
            throw new RuntimeException('Lite PMS: ' . $method . ': ' . (string)($json['error'] ?? 'неизвестная ошибка'));
        }
        if (isset($json['success']) && $json['success'] === false) {
            throw new RuntimeException('Lite PMS: ' . $method . ': ответ success=false');
        }
        return $json;
    }
}

/**
 * Все страницы постраничного метода. $limit — предохранитель от
 * бесконечного цикла, если сервер начнёт повторять одну и ту же страницу.
 */
function litepms_pages(string $method, array $params = [], int $limit = 400): array
{
    $out = [];
    $page = 1;
    $pages = 1;
    do {
        $r = litepms_call($method, $params + ['page' => $page]);
        $rows = $r['data'] ?? [];
        if (!is_array($rows) || $rows === []) {
            break;
        }
        foreach ($rows as $row) {
            $out[] = $row;
        }
        $pages = max(1, (int)($r['pages'] ?? 1));
        $page++;
    } while ($page <= $pages && $page <= $limit);

    return $out;
}

/** Брони за период по типу поиска: booking | stay | checkin | checkout. */
function litepms_bookings(string $from, string $to, string $type = 'booking'): array
{
    return litepms_pages('searchBooking', [
        'from_date' => $from,
        'to_date' => $to,
        'type' => $type,
    ]);
}

/**
 * Услуги конкретной брони: метод getBookingServices (id — ID брони в LitePMS).
 * Возвращает список услуг брони; пустой список, если услуг нет.
 */
function litepms_booking_services(int $bookingId): array
{
    if ($bookingId <= 0) {
        return [];
    }
    // Метод читает параметры только из строки запроса, поэтому GET.
    $res = litepms_call('getBookingServices', ['id' => $bookingId], true);
    $rows = $res['data'] ?? [];
    return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
}

/**
 * Справочник всех полей, используемых в бронировании: метод getBookingFields.
 * Возвращает полный ответ API: структура полей может отличаться по объектам,
 * поэтому разбор оставляем вызывающему коду.
 */
function litepms_booking_fields(): array
{
    // Справочный метод, параметров не требует; читает query — поэтому GET.
    return litepms_call('getBookingFields', [], true);
}

/**
 * Одна страница операций кассы LitePMS за период.
 *
 * Важно: API принимает параметры ТОЛЬКО в query-строке. Если передать их
 * в теле запроса, в ответ приходит status=success и пустой список.
 */
function litepms_cashbox_page(string $from, string $to, array $filters = [], int $page = 0, int $limit = 200): array
{
    $c = litepms_config();
    if ($c['login'] === '' || $c['hash'] === '') {
        throw new RuntimeException('Не заданы LITEPMS_LOGIN и LITEPMS_HASH.');
    }
    $query = array_merge([
        'login'       => $c['login'],
        'hash'        => $c['hash'],
        'from_date'   => $from,
        'to_date'     => $to,
        'type'        => 0,
        'pay_type_id' => 0,
        'receiver_id' => 0,
        'expense_id'  => 0,
        'income_id'   => 0,
        'page'        => $page,
        'limit'       => $limit,
    ], $filters);

    litepms_rate_wait();
    $ch = curl_init($c['base'] . 'getCashboxTransaction?' . http_build_query($query));
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => '',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $c['timeout'],
    ]);
    $raw = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    $data = json_decode($raw, true);
    if ($status !== 200 || !is_array($data) || (string)($data['status'] ?? '') !== 'success') {
        throw new RuntimeException('Lite PMS: getCashboxTransaction: HTTP ' . $status . ', '
            . mb_substr($raw, 0, 200));
    }
    return [
        'items' => is_array($data['data'] ?? null) ? $data['data'] : [],
        'count' => (int)($data['count'] ?? 0),
        'page'  => (int)($data['page'] ?? $page),
    ];
}

/**
 * Все операции кассы за период (постранично).
 */
function litepms_cashbox(string $from, string $to, array $filters = [], int $perPage = 200, int $maxPages = 60): array
{
    $all = [];
    for ($page = 0; $page < $maxPages; $page++) {
        $res = litepms_cashbox_page($from, $to, $filters, $page, $perPage);
        if (!$res['items']) {
            break;
        }
        foreach ($res['items'] as $item) {
            $all[] = $item;
        }
        if (count($all) >= $res['count']) {
            break;
        }
    }
    return $all;
}
