<?php
// Шаблон локальной конфигурации (без секретов).
//
// Скопируйте файл в config.local.php и заполните своими значениями.
// config.local.php в git не попадает — он перечислен в .gitignore.
//
// Блок 'app' необязателен. Если он есть, ключ storage_dir перекрывает
// стандартный путь storage/ проекта — на локальной машине его лучше не задавать.
// Ключи LitePMS можно вместо этого задать переменными окружения
// LITEPMS_LOGIN и LITEPMS_HASH (они имеют приоритет).

return [
    'db' => [
        'driver' => 'mysql',
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'vibebooking',
        'user' => 'vibebooking',
        'pass' => '',
    ],
    'litepms' => [
        'login' => '',
        'hash' => '',
    ],
];
