<?php
declare(strict_types=1);

/**
 * Проверки разбора ответов прокси VibeCode на /users/search.
 * Запуск: php bin/test_b24.php
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;
date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/b24.php';

$fail = 0;
function check(string $title, bool $ok): void
{
    global $fail;
    echo ($ok ? '  ok   ' : '  FAIL '), $title, PHP_EOL;
    if (!$ok) {
        $fail++;
    }
}

echo "Успешный ответ", PHP_EOL;
$r = b24_users_parse([
    'success' => true,
    'data' => [
        ['id' => 5, 'name' => 'Иван', 'lastName' => 'Петров', 'email' => 'ivan@example.ru'],
        ['id' => 7, 'name' => 'Анна', 'lastName' => 'Сидорова', 'email' => 'anna@example.ru'],
    ],
], 200);
check('признан успешным', $r['ok'] === true);
check('двое сотрудников', count($r['users']) === 2);
check('имя «Фамилия Имя»', $r['users'][0]['name'] === 'Петров Иван');
check('id прочитан', $r['users'][1]['id'] === 7);
check('получено 2 записи', $r['received'] === 2);

echo "Пустая страница", PHP_EOL;
$r = b24_users_parse(['success' => true, 'data' => []], 200);
check('успех без записей', $r['ok'] === true && $r['received'] === 0);

echo "Отказ по праву", PHP_EOL;
$r = b24_users_parse([
    'success' => false,
    'error' => ['code' => 'SCOPE_DENIED', 'message' => "This endpoint requires 'user' scope"],
], 403);
check('вид scope_denied', $r['kind'] === 'scope_denied');
check('текст про право user', str_contains($r['error'], 'user'));

echo "Плоская ошибка", PHP_EOL;
$r = b24_users_parse(['success' => false, 'error' => 'nope', 'code' => 'SCOPE_DENIED'], 403);
check('код прочитан сверху', $r['kind'] === 'scope_denied');

echo "Неверный маршрут", PHP_EOL;
$r = b24_users_parse([], 404);
check('вид bad_route', $r['kind'] === 'bad_route');
check('сообщение не пустое', $r['error'] !== '');

echo "Без ключа", PHP_EOL;
check('no_key', b24_failure_message('no_key') !== '');

echo "Неизвестный код отказа", PHP_EOL;
$r = b24_users_parse([
    'success' => false,
    'error' => ['code' => 'UNKNOWN_SORT_FIELD', 'message' => "Unknown sort field 'lastName'"],
], 400);
check('вид failed', $r['kind'] === 'failed');
check('в тексте есть HTTP 400', str_contains($r['error'], 'HTTP 400'));
check('в тексте есть код', str_contains($r['error'], 'UNKNOWN_SORT_FIELD'));

echo PHP_EOL, 'Проверок: ', 14, ', ошибок: ', $fail, PHP_EOL;
exit($fail > 0 ? 1 : 0);
