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

/**
 * Один вызов метода. Возвращает расшифрованный ответ.
 * Ошибка сервера ({"status":"error",...}) превращается в исключение:
 * молча продолжать обход нельзя, иначе часть данных потеряется.
 */
function litepms_call(string $method, array $params = []): array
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
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'timeout' => $c['timeout'],
        'ignore_errors' => true,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => $body,
    ]]);
    $raw = @file_get_contents($c['base'] . $method, false, $ctx);
    if ($raw === false) {
        throw new RuntimeException('Lite PMS: запрос ' . $method . ' не выполнен.');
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
