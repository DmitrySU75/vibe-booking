<?php
declare(strict_types=1);

/**
 * Конфигурация приложения. Секретов в коде нет: всё приходит из окружения.
 */

function env(string $key, ?string $default = null): ?string
{
    $value = getenv($key);
    if ($value === false || $value === '') {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
    }
    if ($value === null || $value === '') {
        return $default;
    }
    return is_string($value) ? $value : $default;
}

function env_bool(string $key, bool $default = false): bool
{
    $value = env($key);
    if ($value === null) {
        return $default;
    }
    return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
}

$config = [
    'app_name'    => env('APP_NAME', 'Бронирование'),
    'hotel_name'  => env('HOTEL_NAME', 'База отдыха «Энергетик»'),
    'timezone'    => env('APP_TZ', 'Europe/Moscow'),
    'storage_dir' => env('DATA_DIR', dirname(__DIR__) . '/storage'),
    'allow_local_login' => env_bool('APP_ALLOW_LOCAL_LOGIN', false),
    'session_name' => 'avs_pms_sid',

    // Роли персонала: код => подпись
    'roles' => [
        'DIRECTOR'   => 'Управляющий',
        'ACCOUNTING' => 'Бухгалтерия',
        'FRONTDESK'  => 'Администратор / ресепшн',
        'MANAGER'    => 'Менеджер',
        'DEV'        => 'Разработчик',
    ],

    // Права по ролям. * — все права.
    'permissions' => [
        // Управляющий бизнесом: всё операционное и аналитика, без системных
        // настроек (settings.manage), сотрудников и доступов (staff.manage)
        // и правки каналов обмена (channels.manage).
        'DIRECTOR'   => [
            'grid.view',
            'booking.view', 'booking.create', 'booking.edit', 'booking.cancel',
            'guest.view', 'guest.edit',
            'payment.view', 'payment.edit',
            'rooms.view', 'rooms.edit',
            'rates.view', 'rates.edit',
            'reports.view',
            'channels.view',
        ],
        'DEV'        => ['*'],
        'ACCOUNTING' => ['grid.view', 'booking.view', 'guest.view', 'payment.view', 'payment.edit', 'reports.view', 'channels.view'],
        'FRONTDESK'  => ['grid.view', 'booking.view', 'booking.create', 'booking.edit', 'booking.cancel', 'guest.view', 'guest.edit', 'payment.view', 'payment.edit', 'rooms.view', 'reports.view', 'channels.view'],
        'MANAGER'    => ['grid.view', 'booking.view', 'booking.create', 'guest.view', 'guest.edit', 'rates.view', 'rates.edit', 'rooms.view', 'reports.view', 'channels.view'],
    ],

    // Каталог прав для редактора: код => подпись. Порядок = порядок в интерфейсе.
    'permission_catalog' => [
        'grid.view'       => 'Шахматка',
        'booking.view'    => 'Брони — просмотр',
        'booking.create'  => 'Брони — создание',
        'booking.edit'    => 'Брони — изменение',
        'booking.cancel'  => 'Брони — отмена',
        'guest.view'      => 'Гости — просмотр',
        'guest.edit'      => 'Гости — изменение',
        'payment.view'    => 'Оплаты — просмотр',
        'payment.edit'    => 'Оплаты — изменение',
        'rooms.view'      => 'Номерной фонд — просмотр',
        'rooms.edit'      => 'Номерной фонд — изменение',
        'rates.view'      => 'Тарифы — просмотр',
        'rates.edit'      => 'Тарифы — изменение',
        'reports.view'    => 'Отчёты',
        'channels.view'   => 'Обмен с каналами — просмотр',
        'channels.manage' => 'Обмен с каналами — настройка',
        'structure.manage' => 'Структура: локации и направления',
        'staff.manage'    => 'Сотрудники и доступы',
        'settings.manage' => 'Настройки системы',
    ],

    // Права, которые редактор не даёт снять у роли «Разработчик»:
    // иначе разработчик заблокирует сам себе доступ к редактору.
    'permission_locked' => [
        'DEV' => ['settings.manage', 'staff.manage'],
    ],

    // Учётные записи владельца: только они видят кнопку «Вернуть роль Разработчик».
    'owner_vibe_ids' => [1183],

    'booking_statuses' => [
        'PENDING'   => 'Новая',
        'AWAITING'  => 'Ожидает оплаты',
        'CONFIRMED' => 'Подтверждена',
        'CHECKIN'   => 'Заселён',
        'CHECKOUT'  => 'Выехал',
        'CANCELLED' => 'Отменена',
        'NOSHOW'    => 'Не заехал',
    ],

    'payment_methods' => [
        'CASH'     => 'Наличные',
        'CARD'     => 'Карта',
        'TRANSFER' => 'Перевод',
        'ONLINE'   => 'Онлайн',
    ],

    'sources' => [
        'MANUAL'  => 'Ресепшн',
        'SITE'    => 'Сайт',
        'CHANNEL' => 'Канал',
    ],
];

/*
 * Установщик пишет config.local.php рядом с приложением (вне веб-корня).
 * Файл перекрывает умолчания; переменные окружения по-прежнему в приоритете
 * за счёт env() при чтении, здесь задаются только те значения, которых нет.
 */
$configFile = env('APP_CONFIG_FILE') ?: dirname(__DIR__) . '/config.local.php';
if (is_file($configFile) && is_readable($configFile)) {
    $local = require $configFile;
    if (is_array($local)) {
        if (isset($local['db']) && is_array($local['db'])) {
            $config['db'] = $local['db'];
        }
        foreach (($local['app'] ?? []) as $key => $value) {
            if (is_string($key)) {
                // storage_dir из серверного конфига локально указывает на несуществующий
                // путь: берём его, только если каталог (или его родитель) доступен,
                // иначе остаётся стандартный storage/ проекта.
                if ($key === 'storage_dir' && is_string($value) && $value !== '') {
                    $usable = is_dir($value) || is_dir(dirname($value));
                    if (!$usable) {
                        continue;
                    }
                }
                $config[$key] = $value;
            }
        }
        // Ключи LitePMS можно держать в config.local.php, как и доступы к базе.
        if (isset($local['litepms']) && is_array($local['litepms'])) {
            $config['litepms'] = array_merge((array)($config['litepms'] ?? []), $local['litepms']);
        }
        if (isset($local['litepms_limits']) && is_array($local['litepms_limits'])) {
            $config['litepms_limits'] = array_merge((array)($config['litepms_limits'] ?? []), $local['litepms_limits']);
        }
    }
}

return $config;
