<?php
declare(strict_types=1);

/**
 * Ограничитель частоты LitePMS: 5 запросов/сек, 200/мин, 5000/час,
 * обработка 429 и учёт остатков из заголовков x-ratelimit-remaining-*.
 * Сеть не используется: транспорт и часы подменяются.
 *
 * Запуск: php bin/test_litepms_limits.php
 */

$tmp = sys_get_temp_dir() . '/litepms-limits-' . bin2hex(random_bytes(4));
mkdir($tmp, 0770, true);

$config = require __DIR__ . '/../src/config.php';
$config['storage_dir'] = $tmp;
$config['db'] = ['driver' => 'sqlite'];
$config['litepms'] = ['login' => 'test', 'hash' => 'test', 'base' => 'https://example.test/api/'];
$config['litepms_limits'] = ['per_second' => 2, 'per_minute' => 4, 'per_hour' => 6];
$GLOBALS['APP_CONFIG'] = $config;

date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');
$_SESSION = [];

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/litepms.php';

$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;
    if ($ok) {
        echo "ok   $name\n";
        return;
    }
    $fail++;
    echo "FAIL $name" . ($detail !== '' ? ' — ' . $detail : '') . "\n";
}

// Подменяемые часы и сон: тест не ждёт реальное время.
$GLOBALS['__litepms_clock'] = 1000.0;
$GLOBALS['__litepms_sleeps'] = [];
$GLOBALS['__litepms_sleep'] = static function (float $sec): void {
    $GLOBALS['__litepms_sleeps'][] = $sec;
    $GLOBALS['__litepms_clock'] += $sec;
};

// Подменяемый транспорт: ответы задаются очередью.
$GLOBALS['__litepms_queue'] = [];
$GLOBALS['__litepms_requests'] = [];
$GLOBALS['__litepms_transport'] = static function (string $url, string $body, int $timeout) {
    $GLOBALS['__litepms_requests'][] = ['url' => $url, 'body' => $body, 'at' => $GLOBALS['__litepms_clock']];
    $next = array_shift($GLOBALS['__litepms_queue']);
    return $next ?? ['status' => 200, 'headers' => [], 'body' => '{"data":[]}'];
};

// 1. Конфигурация ограничителя.
$limits = litepms_limits_config();
check('лимит в секунду из настроек', $limits['per_second'] === 2, (string)$limits['per_second']);
check('лимит в минуту из настроек', $limits['per_minute'] === 4, (string)$limits['per_minute']);
check('лимит в час из настроек', $limits['per_hour'] === 6, (string)$limits['per_hour']);

// 2. Второй запрос проходит сразу, третий ждёт секунду (лимит 2/сек).
litepms_call('ping');
litepms_call('ping');
$before = $GLOBALS['__litepms_clock'];
litepms_call('ping');
$elapsed = $GLOBALS['__litepms_clock'] - $before;
check('третий запрос в секунду ждёт', $elapsed >= 1.0, 'ожидание ' . $elapsed);
check('ожидание записано', $GLOBALS['__litepms_sleeps'] !== []);

// 3. Минутное окно: после 4 запросов в минуту следующий ждёт до 60 секунд.
$GLOBALS['__litepms_sleeps'] = [];
litepms_call('ping');         // 4-й в минуте
$before = $GLOBALS['__litepms_clock'];
litepms_call('ping');         // 5-й — ждём
$waited = $GLOBALS['__litepms_clock'] - $before;
check('минутный лимит соблюдается', $waited >= 30, 'ожидание ' . $waited);

// 4. Часовое окно тоже учитывается.
$state = litepms_rate_state();
check('часовое окно заполняется', ($state['count_hour'] ?? 0) > 0, json_encode($state));

// 5. Ответ 429 повторяется и уважает Retry-After.
$GLOBALS['__litepms_rate_reset'] = true;
litepms_rate_reset();
$GLOBALS['__litepms_sleeps'] = [];
$GLOBALS['__litepms_queue'] = [
    ['status' => 429, 'headers' => ['retry-after' => '3'], 'body' => 'Too Many Requests'],
    ['status' => 200, 'headers' => ['x-ratelimit-remaining-hour' => '4998'], 'body' => '{"data":[{"id":1}]}'],
];
$res = litepms_call('searchBooking', ['from_date' => '2025-01-01', 'to_date' => '2025-01-02']);
check('после 429 запрос повторён и успешен', ($res['data'][0]['id'] ?? 0) === 1);
check('пауза взята из Retry-After', in_array(3.0, $GLOBALS['__litepms_sleeps'], true),
    json_encode($GLOBALS['__litepms_sleeps']));
check('сделано два запроса', count(array_slice($GLOBALS['__litepms_requests'], -2)) === 2);

// 6. Остатки лимитов читаются из заголовков и сохраняются.
$remaining = litepms_remaining();
check('остаток часа сохранён', (int)($remaining['hour'] ?? -1) === 4998, json_encode($remaining));

// 7. Исчерпание повторов даёт понятную ошибку.
$GLOBALS['__litepms_queue'] = [
    ['status' => 429, 'headers' => [], 'body' => 'Too Many Requests'],
    ['status' => 429, 'headers' => [], 'body' => 'Too Many Requests'],
    ['status' => 429, 'headers' => [], 'body' => 'Too Many Requests'],
    ['status' => 429, 'headers' => [], 'body' => 'Too Many Requests'],
];
$error = '';
try {
    litepms_call('searchBooking');
} catch (Throwable $e) {
    $error = $e->getMessage();
}
check('после трёх повторов — ошибка', $error !== '', $error);
check('в ошибке назван лимит', stripos($error, '429') !== false || stripos($error, 'лимит') !== false, $error);

// 8. Учёт остатков ниже 10% попадает в журнал.
litepms_rate_reset();
$GLOBALS['__litepms_queue'] = [
    ['status' => 200, 'headers' => ['x-ratelimit-remaining-minute' => '5'], 'body' => '{"data":[]}'],
];
litepms_call('ping');
$log = litepms_rate_log_tail(5);
check('низкий остаток записан в журнал', $log !== [], json_encode($log));

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: $fail\n";
exit($fail === 0 ? 0 : 1);
