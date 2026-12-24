<?php
declare(strict_types=1);

/**
 * Единая точка входа. Работает и как router-скрипт встроенного сервера PHP.
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;

date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');

// Предупреждения никогда не уходят посетителю: только в лог.
error_reporting(E_ALL);
if (getenv('APP_DEBUG') === '1') {
    ini_set('display_errors', '1');
} else {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/group.php';
require __DIR__ . '/../src/payments.php';
require __DIR__ . '/../src/channels.php';
require __DIR__ . '/../src/mailer.php';
require __DIR__ . '/../src/notify.php';
require __DIR__ . '/../src/one_c.php';
require __DIR__ . '/../src/b24.php';
require __DIR__ . '/../src/b24_crm.php';
require __DIR__ . '/../src/scope.php';
require __DIR__ . '/../src/audit.php';
require __DIR__ . '/../src/companies.php';
require __DIR__ . '/../src/services.php';
require __DIR__ . '/../src/pagination.php';
require __DIR__ . '/../src/xlsx.php';
require __DIR__ . '/../src/litepms.php';
require __DIR__ . '/../src/amenities.php';
require __DIR__ . '/../src/settings.php';
require __DIR__ . '/../src/dump.php';
require __DIR__ . '/../src/zip.php';
require __DIR__ . '/../src/git.php';
require __DIR__ . '/../src/backup.php';

// Сессия: своё имя, httpOnly, SameSite. Куку с именем "session" не используем —
// это имя занято платформой на родительском домене.
session_name($config['session_name']);
// Приложение часто открывается внутри Битрикс24 (iframe) — там кука нужна
// как SameSite=None, иначе браузер её не отдаёт и сессия теряется на каждом шаге.
$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'secure'   => $isHttps,
    'samesite' => $isHttps ? 'None' : 'Lax',
]);
session_start();

$path = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
$path = rtrim($path, '/');
if ($path === '') {
    $path = '/';
}
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

require __DIR__ . '/../src/routes/embed.php';
security_headers($path);

// Статику встроенный сервер отдаёт сам, но при прогоне через другой SAPI — тоже.
if (str_starts_with($path, '/assets/')) {
    $file = __DIR__ . $path;
    if (is_file($file)) {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $types = ['css' => 'text/css', 'js' => 'application/javascript', 'svg' => 'image/svg+xml',
            'png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'woff2' => 'font/woff2'];
        header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream') . '; charset=utf-8');
        header('Cache-Control: public, max-age=3600');
        readfile($file);
        exit;
    }
    http_response_code(404);
    exit;
}

// Загруженные иконки удобств — публичная статика из storage/amenities.
if (preg_match('#^/amenity-icon/([a-zA-Z0-9_\-]+\.(?:svg|png|webp|jpg))$#', $path, $m) && $method === 'GET') {
    amenity_serve_icon($m[1]);
    return;
}

// Установщик обслуживается напрямую, пока система не настроена.
// Health-check: отвечает всегда, даже когда база недоступна, — нужен мониторингу и публикации.
// Намеренно не раскрывает ни путей, ни версий библиотек, ни данных портала.
if ($path === '/api/health' && $method === 'GET') {
    $dbOk = true;
    $dbError = '';
    $schemaVersion = '';
    try {
        $pdo = db();
        $st = $pdo->query("SELECT v FROM schema_meta WHERE k = 'seed_version'");
        $schemaVersion = (string)($st ? $st->fetchColumn() : '');
    } catch (Throwable $e) {
        $dbOk = false;
        $dbError = $e instanceof DbUnavailable ? 'unavailable' : 'error';
    }
    json_out([
        'ok'        => $dbOk,
        'app'       => (string)($config['app_name'] ?? 'booking'),
        'time'      => date('c'),
        'db'        => $dbOk ? 'ok' : $dbError,
        'installed' => is_file(dirname(__DIR__) . '/storage/installed.lock'),
        'schema'    => $schemaVersion,
    ], $dbOk ? 200 : 503);
}

if ($path === '/install.php') {
    $installer = dirname(__DIR__) . '/install.php';
    if (is_file($installer)) {
        require $installer;
        exit;
    }
    http_response_code(404);
    exit('Установщик не найден');
}

// Проверка БД: если база недоступна — понятный экран, а не белый лист.
try {
    db();
} catch (DbUnavailable) {
    http_response_code(200);
    view('db_error', [], 'plain');
    exit;
}

require __DIR__ . '/../src/routes/pages.php';
require __DIR__ . '/../src/routes/groups.php';
require __DIR__ . '/../src/routes/actions.php';
require __DIR__ . '/../src/routes/staff_admin.php';
require __DIR__ . '/../src/routes/structure.php';
require __DIR__ . '/../src/routes/companies.php';
require __DIR__ . '/../src/routes/services.php';
require __DIR__ . '/../src/routes/export.php';
require __DIR__ . '/../src/routes/cashbox.php';
require __DIR__ . '/../src/routes/settings_scope.php';
require __DIR__ . '/../src/routes/settings_dev.php';
require __DIR__ . '/../src/routes/api.php';
require __DIR__ . '/../src/routes/api_booking.php';
require __DIR__ . '/../src/routes/public.php';

try {
    dispatch($method, $path);
} catch (Throwable $e) {
    app_log('unhandled error', ['error' => $e->getMessage(), 'path' => $path]);
    http_response_code(500);
    view('error500', [], 'plain');
}

function dispatch(string $method, string $path): void
{
    // Публичные страницы
    if ($path === '/book' && $method === 'GET') {
        public_booking_page();
        return;
    }
    if ($path === '/book' && $method === 'POST') {
        csrf_check();
        public_booking_submit();
        return;
    }
    if ($path === '/embed/book' && $method === 'GET') {
        page_embed_book();
        return;
    }
    if ($path === '/embed/book' && $method === 'POST') {
        embed_book_submit();
        return;
    }
    if ($path === '/embed.js' && $method === 'GET') {
        $file = __DIR__ . '/embed.js';
        if (is_file($file)) {
            header('Content-Type: application/javascript; charset=utf-8');
            header('Cache-Control: public, max-age=600');
            readfile($file);
            exit;
        }
        http_response_code(404);
        exit('not found');
    }
    if ($path === '/book/done' && $method === 'GET') {
        public_booking_done();
        return;
    }
    if ($path === '/pay/return' && $method === 'GET') {
        public_pay_return();
        return;
    }
    if ($path === '/pay/webhook/yookassa' && $method === 'POST') {
        api_yookassa_webhook();
        return;
    }

    // Внешний API бронирования: авторизация по ключу, без входа сотрудника.
    $apiRoutes = [
        '/booking/order' => 'order',
        '/booking/action/changeOrderStatus' => 'action/changeOrderStatus',
        '/booking/get_free_tables' => 'get_free_tables',
    ];
    if (isset($apiRoutes[$path])) {
        api_booking($apiRoutes[$path], $method);
        return;
    }

    // Вход (только локально)
    if ($path === '/login' && $method === 'GET') {
        page_login();
        return;
    }
    if ($path === '/login' && $method === 'POST') {
        csrf_check();
        action_login();
        return;
    }
    if ($path === '/logout' && $method === 'POST') {
        csrf_check();
        action_logout();
        return;
    }

    // API каналов (авторизация по ключу канала, без сессии сотрудника)
    if (preg_match('#^/api/channel/([A-Za-z0-9_\-]{2,32})(/.*)?$#', $path, $m)) {
        api_channel($m[1], $m[2] ?? '', $method);
        return;
    }
    if ($path === '/api/outbox/flush' && $method === 'POST') {
        require_perm('channels.manage');
        csrf_check();
        json_out(['ok' => true, 'result' => outbox_flush(50)]);
    }
    // События от CRM: исходящий вебхук Битрикс24 (смена стадии сделки/лида).
    if ($path === '/api/b24/event' && $method === 'POST') {
        api_b24_event();
        return;
    }

    // Всё остальное — кабинет
    require_login();

    if ($path === '/' && $method === 'GET') {
        page_home();
        return;
    }
    if ($path === '/grid' && $method === 'GET') {
        require_perm('grid.view');
        page_grid();
        return;
    }
    if ($path === '/api/grid' && $method === 'GET') {
        require_perm('grid.view');
        api_grid();
        return;
    }
    if ($path === '/bookings' && $method === 'GET') {
        require_perm('booking.view');
        page_bookings();
        return;
    }
    if ($path === '/api/group/availability' && $method === 'GET') {
        require_perm('booking.view');
        api_group_availability();
        return;
    }
    if ($path === '/groups' && $method === 'GET') {
        require_perm('booking.view');
        page_groups();
        return;
    }
    if ($path === '/groups/new' && $method === 'GET') {
        require_perm('booking.create');
        page_group_new();
        return;
    }
    if ($path === '/groups/create' && $method === 'POST') {
        require_perm('booking.create');
        csrf_check();
        action_group_create();
        return;
    }
    if (preg_match('#^/groups/(\d+)$#', $path, $m) && $method === 'GET') {
        require_perm('booking.view');
        page_group((int)$m[1]);
        return;
    }
    if (preg_match('#^/groups/(\d+)/cancel$#', $path, $m) && $method === 'POST') {
        require_perm('booking.cancel');
        csrf_check();
        action_group_cancel((int)$m[1]);
        return;
    }
    if (preg_match('#^/groups/(\d+)/update$#', $path, $m) && $method === 'POST') {
        require_perm('booking.edit');
        csrf_check();
        action_group_update((int)$m[1]);
        return;
    }
    if (preg_match('#^/groups/(\d+)/status$#', $path, $m) && $method === 'POST') {
        require_perm('booking.edit');
        csrf_check();
        action_group_status((int)$m[1]);
        return;
    }
    if (preg_match('#^/groups/(\d+)/pay$#', $path, $m) && $method === 'POST') {
        require_perm('payment.edit');
        csrf_check();
        action_group_payment((int)$m[1]);
        return;
    }
    if (preg_match('#^/groups/(\d+)/item-add$#', $path, $m) && $method === 'POST') {
        require_perm('booking.edit');
        csrf_check();
        action_group_item_add((int)$m[1]);
        return;
    }
    if (preg_match('#^/groups/(\d+)/item-remove$#', $path, $m) && $method === 'POST') {
        require_perm('booking.edit');
        csrf_check();
        action_group_item_remove((int)$m[1]);
        return;
    }
    if (preg_match('#^/groups/(\d+)/attach$#', $path, $m) && $method === 'POST') {
        require_perm('booking.edit');
        csrf_check();
        action_group_attach((int)$m[1]);
        return;
    }
    if ($path === '/booking/new' && $method === 'GET') {
        require_perm('booking.create');
        page_booking_new();
        return;
    }
    if (preg_match('#^/booking/(\d+)$#', $path, $m) && $method === 'GET') {
        require_perm('booking.view');
        page_booking((int)$m[1]);
        return;
    }
    if (preg_match('#^/booking/(\d+)/edit$#', $path, $m) && $method === 'GET') {
        require_perm('booking.edit');
        page_booking_edit((int)$m[1]);
        return;
    }
    if ($path === '/bookings/create' && $method === 'POST') {
        require_perm('booking.create');
        csrf_check();
        action_booking_create();
        return;
    }
    if (preg_match('#^/booking/(\d+)/update$#', $path, $m) && $method === 'POST') {
        require_perm('booking.edit');
        csrf_check();
        action_booking_update((int)$m[1]);
        return;
    }
    if (preg_match('#^/booking/(\d+)/cancel$#', $path, $m) && $method === 'POST') {
        require_perm('booking.cancel');
        csrf_check();
        action_booking_cancel((int)$m[1]);
        return;
    }
    if (preg_match('#^/booking/(\d+)/status$#', $path, $m) && $method === 'POST') {
        require_perm('booking.edit');
        csrf_check();
        action_booking_status((int)$m[1]);
        return;
    }
    if ($path === '/bookings/group' && $method === 'POST') {
        require_perm('booking.edit');
        csrf_check();
        action_bookings_group();
        return;
    }
    if (preg_match('#^/booking/(\d+)/detach-group$#', $path, $m) && $method === 'POST') {
        require_perm('booking.edit');
        csrf_check();
        action_booking_detach_group((int)$m[1]);
        return;
    }
    if (preg_match('#^/booking/(\d+)/services$#', $path, $m) && $method === 'POST') {
        require_perm('booking.edit');
        csrf_check();
        action_booking_services((int)$m[1]);
        return;
    }
    if (preg_match('#^/booking/(\d+)/payment$#', $path, $m) && $method === 'POST') {
        require_perm('payment.edit');
        csrf_check();
        action_booking_payment((int)$m[1]);
        return;
    }
    if (preg_match('#^/booking/(\d+)/refund$#', $path, $m) && $method === 'POST') {
        require_perm('payment.edit');
        csrf_check();
        action_booking_refund((int)$m[1]);
        return;
    }
    if (preg_match('#^/booking/(\d+)/pay-link$#', $path, $m) && $method === 'POST') {
        require_perm('payment.edit');
        csrf_check();
        action_booking_pay_link((int)$m[1]);
        return;
    }
    if ($path === '/export/guests.xlsx' && $method === 'GET') {
        export_guests();
        return;
    }
    if ($path === '/export/bookings.xlsx' && $method === 'GET') {
        export_bookings();
        return;
    }
    if ($path === '/export/rooms.xlsx' && $method === 'GET') {
        export_rooms();
        return;
    }
    if ($path === '/export/cashbox.xlsx' && $method === 'GET') {
        export_cashbox();
        return;
    }
    if ($path === '/cashbox' && $method === 'GET') {
        page_cashbox();
        return;
    }
    if ($path === '/guests/merge' && $method === 'GET') {
        page_guests_merge();
        return;
    }
    if ($path === '/guests/merge' && $method === 'POST') {
        action_guests_merge();
        return;
    }
    if ($path === '/guests' && $method === 'GET') {
        require_perm('guest.view');
        page_guests();
        return;
    }
    if (preg_match('#^/guest/(\d+)$#', $path, $m) && $method === 'GET') {
        require_perm('guest.view');
        page_guest((int)$m[1]);
        return;
    }
    if ($path === '/guest/save' && $method === 'POST') {
        require_perm('guest.edit');
        csrf_check();
        action_guest_save();
        return;
    }
    if ($path === '/services' && $method === 'GET') {
        require_perm('rooms.view');
        page_services();
        return;
    }
    if ($path === '/services/save' && $method === 'POST') {
        require_perm('rooms.edit');
        csrf_check();
        action_service_save();
        return;
    }
    if ($path === '/services/delete' && $method === 'POST') {
        require_perm('rooms.edit');
        csrf_check();
        action_service_delete();
        return;
    }
    if ($path === '/rooms' && $method === 'GET') {
        require_perm('rooms.view');
        page_rooms();
        return;
    }
    if ($path === '/rooms/type-save' && $method === 'POST') {
        require_perm('rooms.edit');
        csrf_check();
        action_room_type_save();
        return;
    }
    if ($path === '/amenities/save' && $method === 'POST') {
        require_perm('rooms.edit');
        csrf_check();
        action_amenity_save();
        return;
    }
    if ($path === '/amenities/toggle' && $method === 'POST') {
        require_perm('rooms.edit');
        csrf_check();
        action_amenity_toggle();
        return;
    }
    if ($path === '/amenities/icon' && $method === 'POST') {
        require_perm('settings.manage');
        csrf_check();
        action_amenity_icon();
        return;
    }
    if ($path === '/objects/save' && $method === 'POST') {
        require_perm('rooms.edit');
        csrf_check();
        action_object_save();
        return;
    }
    if ($path === '/rooms/save' && $method === 'POST') {
        require_perm('rooms.edit');
        csrf_check();
        action_room_save();
        return;
    }
    if ($path === '/rooms/type-move' && $method === 'POST') {
        require_perm('rooms.edit');
        csrf_check();
        action_room_type_move();
        return;
    }
    if ($path === '/rooms/move' && $method === 'POST') {
        require_perm('rooms.edit');
        csrf_check();
        action_room_move();
        return;
    }

    if ($path === '/rooms/housekeeping' && $method === 'POST') {
        require_perm('rooms.edit');
        csrf_check();
        action_room_housekeeping();
        return;
    }
    if ($path === '/rooms/delete' && $method === 'POST') {
        require_perm('rooms.edit');
        csrf_check();
        action_room_delete();
        return;
    }
    if ($path === '/rooms/hourly-rule' && $method === 'POST') {
        require_perm('rooms.edit');
        csrf_check();
        action_hourly_rule_save();
        return;
    }
    if ($path === '/rooms/hourly-rule-delete' && $method === 'POST') {
        require_perm('rooms.edit');
        csrf_check();
        action_hourly_rule_delete();
        return;
    }
    if ($path === '/rates' && $method === 'GET') {
        require_perm('rates.view');
        page_rates();
        return;
    }
    if ($path === '/rates/save' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_rate_save();
        return;
    }
    if ($path === '/rates/delete' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_rate_delete();
        return;
    }
    if ($path === '/rates/calendar' && $method === 'GET') {
        require_perm('rates.view');
        page_rates_calendar();
        return;
    }
    if ($path === '/rates/day-price' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_rate_day_price();
        return;
    }
    if ($path === '/tariffs' && $method === 'GET') {
        require_perm('rates.view');
        page_tariffs();
        return;
    }
    if ($path === '/tariffs/save' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_tariff_save();
        return;
    }
    if ($path === '/tariffs/delete' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_tariff_delete();
        return;
    }
    if ($path === '/tariffs/condition/save' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_tariff_condition_save();
        return;
    }
    if ($path === '/tariffs/condition/delete' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_tariff_condition_delete();
        return;
    }
    if ($path === '/tariffs/period/save' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_tariff_period_save();
        return;
    }
    if ($path === '/tariffs/period/delete' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_tariff_period_delete();
        return;
    }
    if ($path === '/tariffs/closure/save' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_tariff_closure_save();
        return;
    }
    if ($path === '/tariffs/closure/delete' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_tariff_closure_delete();
        return;
    }
    if ($path === '/promos' && $method === 'GET') {
        require_perm('rates.view');
        page_promos();
        return;
    }
    if ($path === '/promos/save' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_promo_save();
        return;
    }
    if ($path === '/promos/toggle' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_promo_toggle();
        return;
    }
    if ($path === '/promos/delete' && $method === 'POST') {
        require_perm('rates.edit');
        csrf_check();
        action_promo_delete();
        return;
    }
    if ($path === '/reports' && $method === 'GET') {
        require_perm('reports.view');
        page_reports();
        return;
    }
    if ($path === '/reports/export.csv' && $method === 'GET') {
        require_perm('reports.view');
        page_reports_export();
        return;
    }
    if ($path === '/staff' && $method === 'GET') {
        require_perm('staff.manage');
        page_staff();
        return;
    }
    if ($path === '/staff/save' && $method === 'POST') {
        require_perm('staff.manage');
        csrf_check();
        action_staff_save();
        return;
    }
    if ($path === '/staff/import' && $method === 'POST') {
        require_perm('staff.manage');
        csrf_check();
        action_staff_import();
        return;
    }
    if ($path === '/staff/directions' && $method === 'POST') {
        require_perm('staff.manage');
        csrf_check();
        action_staff_directions();
        return;
    }
    if ($path === '/staff/permissions' && $method === 'POST') {
        require_perm('staff.manage');
        csrf_check();
        action_permissions_save();
        return;
    }
    if ($path === '/structure' && $method === 'GET') {
        require_perm('structure.manage');
        page_structure();
        return;
    }
    if ($path === '/companies' && $method === 'GET') {
        page_companies();
        return;
    }
    if ($path === '/companies/save' && $method === 'POST') {
        csrf_check();
        action_company_save();
        return;
    }
    if ($path === '/companies/bank' && $method === 'POST') {
        csrf_check();
        action_bank_save();
        return;
    }
    if ($path === '/companies/bank/toggle' && $method === 'POST') {
        csrf_check();
        action_bank_toggle();
        return;
    }
    if ($path === '/companies/method' && $method === 'POST') {
        csrf_check();
        action_payment_method_save();
        return;
    }
    if ($path === '/companies/method/toggle' && $method === 'POST') {
        csrf_check();
        action_payment_method_toggle();
        return;
    }
    if (str_starts_with($path, '/structure/') && $method === 'POST') {
        require_perm('structure.manage');
        csrf_check();
        $action = substr($path, strlen('/structure/'));
        if ($action === 'location') {
            action_location_save();
        } elseif ($action === 'location/delete') {
            action_location_delete();
        } elseif ($action === 'direction') {
            action_direction_save();
        } elseif ($action === 'direction/delete') {
            action_direction_delete();
        } elseif ($action === 'season') {
            action_season_save();
        } elseif ($action === 'season/delete') {
            action_season_delete();
        }
        http_response_code(404);
        exit('Неизвестное действие');
    }
    if ($path === '/recover/dev' && $method === 'POST') {
        csrf_check();
        action_recover_dev();
        return;
    }
    if ($path === '/channels' && $method === 'GET') {
        require_perm('channels.view');
        page_channels();
        return;
    }
    if ($path === '/channels/save' && $method === 'POST') {
        require_perm('channels.manage');
        csrf_check();
        action_channel_save();
        return;
    }
    if ($path === '/channels/key' && $method === 'POST') {
        require_perm('channels.manage');
        csrf_check();
        action_channel_key();
        return;
    }
    if ($path === '/channels/seed' && $method === 'POST') {
        require_perm('channels.manage');
        csrf_check();
        action_channel_seed();
        return;
    }
    if ($path === '/channels/settings' && $method === 'POST') {
        require_perm('channels.manage');
        csrf_check();
        action_channel_settings();
        return;
    }
    if ($path === '/channels/room' && $method === 'POST') {
        require_perm('channels.manage');
        csrf_check();
        action_channel_room_save();
        return;
    }
    if ($path === '/channels/room/delete' && $method === 'POST') {
        require_perm('channels.manage');
        csrf_check();
        action_channel_room_delete();
        return;
    }
    if ($path === '/channels/rate' && $method === 'POST') {
        require_perm('channels.manage');
        csrf_check();
        action_channel_rate_save();
        return;
    }
    if ($path === '/channels/rate/delete' && $method === 'POST') {
        require_perm('channels.manage');
        csrf_check();
        action_channel_rate_delete();
        return;
    }
    if ($path === '/channels/refresh' && $method === 'POST') {
        require_perm('channels.manage');
        csrf_check();
        action_channel_refresh();
        return;
    }
    if ($path === '/channels/delete' && $method === 'POST') {
        require_perm('channels.manage');
        csrf_check();
        action_channel_delete();
        return;
    }
    if ($path === '/settings' && $method === 'GET') {
        require_perm('settings.manage');
        page_settings_scope();
        return;
    }
    if ($path === '/settings/scope/save' && $method === 'POST') {
        csrf_check();
        action_settings_scope_save();
        return;
    }
    if ($path === '/audit' && $method === 'GET') {
        require_login();
        if (!audit_can_view()) {
            http_response_code(403);
            view('denied', ['message' => 'Недостаточно прав для этого раздела.'], 'plain');
            exit;
        }
        page_audit();
        return;
    }
    if ($path === '/settings/save' && $method === 'POST') {
        require_perm('settings.manage');
        csrf_check();
        action_settings_save();
        return;
    }
    if ($path === '/settings/api-keys' && $method === 'POST') {
        require_perm('settings.manage');
        csrf_check();
        action_api_keys();
        return;
    }
    if ($path === '/settings/payment-option' && $method === 'POST') {
        require_perm('settings.manage');
        csrf_check();
        action_payment_option_save();
        return;
    }
    if ($path === '/settings/payment-option/delete' && $method === 'POST') {
        require_perm('settings.manage');
        csrf_check();
        action_payment_option_delete();
        return;
    }
    if ($path === '/settings/mail-test' && $method === 'POST') {
        require_perm('settings.manage');
        csrf_check();
        action_mail_test();
        return;
    }
    if ($path === '/settings/one-c-test' && $method === 'POST') {
        require_perm('settings.manage');
        csrf_check();
        action_one_c_test();
        return;
    }
    if ($path === '/settings/b24-test' && $method === 'POST') {
        require_perm('settings.manage');
        csrf_check();
        action_settings_b24_test();
        return;
    }
    if ($path === '/settings/backup' && $method === 'POST') {
        csrf_check();
        action_settings_backup();
        return;
    }
    if ($path === '/settings/git/check' && $method === 'POST') {
        csrf_check();
        action_settings_git_check();
        return;
    }
    if ($path === '/settings/git/update' && $method === 'POST') {
        csrf_check();
        action_settings_git_update();
        return;
    }

    http_response_code(404);
    view('notfound', [], 'plain');
}
