<?php
declare(strict_types=1);

/**
 * Входной файл для случая, когда веб-корень сайта указывает на корень папки,
 * а не на public/. Передаёт запрос фронт-контроллеру приложения.
 */

$front = __DIR__ . '/public/index.php';
if (!is_file($front)) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Не найден public/index.php — загрузите файлы приложения полностью.');
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

require $front;
