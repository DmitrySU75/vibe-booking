<?php
declare(strict_types=1);

/**
 * Точка входа установщика, когда веб-корень указывает на public/.
 * Сам мастер лежит в корне проекта: ../install.php
 */

$installer = dirname(__DIR__) . '/install.php';
if (!is_file($installer)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Файл установщика не найден. Загрузите install.php в корень проекта.');
}

require $installer;
