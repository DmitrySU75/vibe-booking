<?php
declare(strict_types=1);

/**
 * Установщик системы бронирования.
 *
 * Скопируйте папку проекта на хостинг и откройте этот файл в браузере.
 * Мастер проверит окружение, подключит базу, развернёт схему, создаст
 * администратора и запишет config.local.php. После установки файл
 * блокируется замком storage/installed.lock — удалите install.php.
 */

$ROOT = __DIR__;
$CONFIG_FILE = getenv('APP_CONFIG_FILE') ?: $ROOT . '/config.local.php';
$STORAGE_DIR = $ROOT . '/storage';
$LOCK_FILE = getenv('APP_LOCK_FILE') ?: $STORAGE_DIR . '/installed.lock';

// На уже опубликованном демо-контуре установщик выключается переменной окружения,
// чтобы посторонний не мог перехватить установку.
if (getenv('INSTALL_DISABLED') === '1') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Установщик отключён на этом сервере.');
}

if (!is_dir($STORAGE_DIR)) {
    @mkdir($STORAGE_DIR, 0770, true);
}

$baseConfig = $GLOBALS['APP_CONFIG'] ?? null;
if (!is_array($baseConfig)) {
    $baseConfig = require $ROOT . '/src/config.php';
}
$GLOBALS['APP_CONFIG'] = $baseConfig;

// Установщик запускают и напрямую, и через public/index.php — грузим один раз.
require_once $ROOT . '/src/http.php';
require_once $ROOT . '/src/db.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('avs_install');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'samesite' => 'Lax',
    ]);
    session_start();
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'");

/* ---------------------------------------------------------------- helpers */

function h(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ist(): array
{
    $state = $_SESSION['install'] ?? [];
    return is_array($state) ? $state : [];
}

function ist_set(string $key, $value): void
{
    $state = ist();
    $state[$key] = $value;
    $_SESSION['install'] = $state;
}

function ist_get(string $key, $default = null)
{
    return ist()[$key] ?? $default;
}

function icsrf(): string
{
    if (empty($_SESSION['icsrf'])) {
        $_SESSION['icsrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['icsrf'];
}

function icsrf_check(): void
{
    $token = $_POST['csrf'] ?? '';
    if (!is_string($token) || $token === '' || !hash_equals(icsrf(), $token)) {
        http_response_code(419);
        exit('Сессия устарела. Обновите страницу.');
    }
}

function ipost(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? null;
    return is_string($value) ? trim($value) : $default;
}

function install_root(): string
{
    return dirname(__FILE__);
}

function install_storage(): string
{
    return install_root() . '/storage';
}

function web_root_is_project(): bool
{
    $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
    if ($docRoot === '') {
        return false;
    }
    return realpath($docRoot) === realpath(install_root());
}

function requirements(): array
{
    $checks = [];
    $checks[] = [
        'name' => 'PHP 8.2 или новее',
        'ok'   => version_compare(PHP_VERSION, '8.2.0', '>='),
        'hint' => 'сейчас ' . PHP_VERSION,
    ];
    foreach (['pdo', 'mbstring', 'curl', 'openssl', 'json'] as $ext) {
        $checks[] = [
            'name' => 'Расширение ' . $ext,
            'ok'   => extension_loaded($ext),
            'hint' => extension_loaded($ext) ? 'подключено' : 'не найдено',
        ];
    }
    $hasPdoMysql = extension_loaded('pdo_mysql');
    $hasPdoSqlite = extension_loaded('pdo_sqlite');
    $checks[] = [
        'name' => 'Драйвер базы данных',
        'ok'   => $hasPdoMysql || $hasPdoSqlite,
        'hint' => $hasPdoMysql ? 'pdo_mysql' : ($hasPdoSqlite ? 'только pdo_sqlite (файловый режим)' : 'нет ни pdo_mysql, ни pdo_sqlite'),
    ];
    $checks[] = [
        'name' => 'Запись в каталог storage/',
        'ok'   => is_dir(install_storage()) && is_writable(install_storage()),
        'hint' => is_writable(install_storage()) ? 'доступ есть' : 'нужны права на запись',
    ];
    $checks[] = [
        'name' => 'Запись config.local.php',
        'ok'   => is_writable(install_root()),
        'hint' => is_writable(install_root()) ? 'доступ есть' : 'корень папки должен быть доступен на запись',
    ];
    $checks[] = [
        'name' => 'Веб-корень указывает на public/',
        'ok'   => !web_root_is_project(),
        'hint' => web_root_is_project()
            ? 'сейчас корень папки — мастер создаст .htaccess и заглушки, для nginx потребуется правка конфига'
            : 'настроено верно',
        'soft' => true,
    ];
    return $checks;
}

function requirements_ok(): bool
{
    foreach (requirements() as $check) {
        if (empty($check['ok']) && empty($check['soft'])) {
            return false;
        }
    }
    return true;
}

/**
 * Подключение по данным из сессии. Возвращает [PDO|null, ошибка|null].
 */
function installer_connect(bool $withDatabase = true): array
{
    $db = ist_get('db', []);
    if (!is_array($db) || empty($db['driver'])) {
        return [null, 'Параметры базы не заданы.'];
    }

    if ($db['driver'] === 'sqlite') {
        try {
            $pdo = db_connect_sqlite();
            return [$pdo, null];
        } catch (Throwable $e) {
            return [null, 'Не удалось открыть файловую базу: ' . $e->getMessage()];
        }
    }

    $host = (string)($db['host'] ?? '127.0.0.1');
    $port = (int)($db['port'] ?? 3306);
    $name = (string)($db['name'] ?? 'avs_booking');
    $user = (string)($db['user'] ?? 'root');
    $pass = (string)($db['pass'] ?? '');

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT            => 5,
    ];
    if (!$withDatabase) {
        $name = '';
    }

    $dsn = $name === ''
        ? sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port)
        : sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name);

    try {
        return [new PDO($dsn, $user, $pass, $options), null];
    } catch (PDOException $e) {
        return [null, $e->getMessage()];
    }
}

function deploy_schema(PDO $pdo, bool $demo): array
{
    $driver = ist_get('db', [])['driver'] ?? 'mysql';
    $schema = require install_root() . '/src/schema.php';
    $statements = $driver === 'mysql' ? $schema : sqlite_statements($schema);

    foreach ($statements as $ddl) {
        $pdo->exec($ddl);
    }

    db_seed($pdo);

    if (!$demo) {
        foreach (['booking_log', 'payments', 'payment_intents', 'bookings', 'guests', 'blocks', 'sync_outbox'] as $table) {
            try {
                $pdo->exec('DELETE FROM ' . $table);
            } catch (Throwable $e) {
                // таблицы может не быть — не критично
            }
        }
    }

    return ['tables' => count($statements)];
}

function install_setting(PDO $pdo, string $key, string $value): void
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM settings WHERE k = ?');
    $stmt->execute([$key]);
    if ((int)$stmt->fetchColumn() > 0) {
        $pdo->prepare('UPDATE settings SET v = ? WHERE k = ?')->execute([$value, $key]);
        return;
    }
    $pdo->prepare('INSERT INTO settings (k, v) VALUES (?,?)')->execute([$key, $value]);
}

function install_url(int $step, string $extra = ''): string
{
    $base = (string)($_SERVER['SCRIPT_NAME'] ?? '/install.php');
    return $base . '?step=' . $step . $extra;
}

function redirect_step(int $step): never
{
    header('Location: ' . install_url($step), true, 303);
    exit;
}

/* --------------------------------------------------------------- действия */

$errors = [];
$step = (int)($_GET['step'] ?? 0);
$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? ipost('action') : '';

if ($action !== '') {
    icsrf_check();
}

if ($action === 'db') {
    $driver = ipost('driver', 'mysql');
    $driver = $driver === 'sqlite' ? 'sqlite' : 'mysql';

    if ($driver === 'sqlite') {
        if (!is_dir(install_storage()) || !is_writable(install_storage())) {
            $errors[] = 'Каталог storage/ должен быть доступен на запись.';
        } else {
            ist_set('db', ['driver' => 'sqlite']);
            redirect_step(2);
        }
    } else {
        $host = ipost('host', '127.0.0.1');
        $port = (int)ipost('port', '3306');
        $name = ipost('name', 'avs_booking');
        $user = ipost('user', 'root');
        $pass = (string)($_POST['pass'] ?? '');

        if ($host === '' || $name === '' || $user === '' || $port < 1 || $port > 65535) {
            $errors[] = 'Заполните хост, порт, имя базы и пользователя.';
        } elseif (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $name)) {
            $errors[] = 'Имя базы: только латиница, цифры и подчёркивание.';
        } else {
            ist_set('db', ['driver' => 'mysql', 'host' => $host, 'port' => $port,
                'name' => $name, 'user' => $user, 'pass' => $pass]);

            [$pdo, $error] = installer_connect(true);
            if ($pdo === null) {
                // Базы может не быть — создаём её от имени пользователя.
                [$server, $serverError] = installer_connect(false);
                if ($server !== null) {
                    try {
                        $server->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', $name)
                            . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                        [$pdo, $error] = installer_connect(true);
                    } catch (Throwable $e) {
                        $error = $e->getMessage();
                    }
                } else {
                    $error = $serverError;
                }
            }

            if ($pdo === null) {
                ist_set('db', []);
                $errors[] = 'Подключиться не удалось: ' . (string)$error;
                $errors[] = 'Проверьте данные и права пользователя. База создаётся автоматически, если у пользователя есть право CREATE.';
            } else {
                try {
                    $pdo->query('SELECT 1');
                    ist_set('db_checked_at', date('c'));
                    redirect_step(2);
                } catch (Throwable $e) {
                    $errors[] = 'База отвечает ошибкой: ' . $e->getMessage();
                }
            }
        }
    }
    $step = 1;
}

if ($action === 'sqlite') {
    ist_set('db', ['driver' => 'sqlite']);
    redirect_step(2);
}

if ($action === 'deploy') {
    [$pdo, $error] = installer_connect(true);
    if ($pdo === null) {
        $errors[] = 'Нет подключения к базе: ' . (string)$error;
        $step = 1;
    } else {
        $demo = ipost('demo', '1') === '1';
        try {
            $result = deploy_schema($pdo, $demo);
            ist_set('deployed', ['tables' => $result['tables'], 'demo' => $demo, 'at' => date('c')]);
            redirect_step(3);
        } catch (Throwable $e) {
            $errors[] = 'Схема не развернулась: ' . $e->getMessage();
            $step = 2;
        }
    }
}

if ($action === 'site') {
    $hotel = ipost('hotel_name');
    $phone = ipost('hotel_phone');
    $email = ipost('hotel_email');
    $login = ipost('admin_login');
    $password = (string)($_POST['admin_password'] ?? '');
    $password2 = (string)($_POST['admin_password2'] ?? '');
    $adminName = ipost('admin_name', 'Управляющий');

    if ($hotel === '') {
        $errors[] = 'Укажите название отеля или базы отдыха.';
    }
    if (!preg_match('/^[A-Za-z0-9_\.\-]{3,64}$/', $login)) {
        $errors[] = 'Логин администратора: латиница, цифры, точка или дефис, от 3 символов.';
    }
    if (mb_strlen($password) < 8) {
        $errors[] = 'Пароль администратора — не короче 8 символов.';
    }
    if ($password !== $password2) {
        $errors[] = 'Пароли не совпадают.';
    }

    if (!$errors) {
        [$pdo, $error] = installer_connect(true);
        if ($pdo === null) {
            $errors[] = 'Нет подключения к базе: ' . (string)$error;
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->exec('DELETE FROM staff');
                $stmt = $pdo->prepare('INSERT INTO staff (login, pass_hash, name, email, role, active)
                    VALUES (?,?,?,?,?,1)');
                $stmt->execute([$login, password_hash($password, PASSWORD_DEFAULT), $adminName,
                    filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '', 'DIRECTOR']);

                install_setting($pdo, 'hotel_titles', (string)json_encode([
                    'name' => $hotel,
                    'tagline' => 'Прямое бронирование без комиссии',
                    'phone' => $phone,
                    'email' => $email,
                ], JSON_UNESCAPED_UNICODE));
                $pdo->commit();

                ist_set('site', [
                    'hotel_name' => $hotel, 'phone' => $phone, 'email' => $email,
                    'admin_login' => $login, 'admin_name' => $adminName,
                ]);
                redirect_step(4);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $errors[] = 'Не удалось создать администратора: ' . $e->getMessage();
            }
        }
    }
    $step = 3;
}

if ($action === 'finish') {
    $providers = [
        'yookassa' => [
            'enabled' => ipost('enabled_yookassa') === '1',
            'shop_id' => ipost('shop_id_yookassa'),
            'secret'  => (string)($_POST['secret_yookassa'] ?? ''),
        ],
        'sbp' => [
            'enabled' => ipost('enabled_sbp') === '1',
            'shop_id' => ipost('shop_id_sbp'),
            'secret'  => (string)($_POST['secret_sbp'] ?? ''),
        ],
    ];
    [$pdo, $error] = installer_connect(true);
    if ($pdo !== null) {
        try {
            install_setting($pdo, 'payment_providers', (string)json_encode($providers, JSON_UNESCAPED_UNICODE));
        } catch (Throwable $e) {
            $errors[] = 'Настройки оплаты не сохранились: ' . $e->getMessage();
        }
    }

    if (!$errors) {
        $written = write_install_config();
        if (!$written) {
            $errors[] = 'Не удалось записать config.local.php в корень папки. Проверьте права.';
            $step = 4;
        } else {
            @file_put_contents($LOCK_FILE, 'installed ' . date('c') . PHP_EOL);
            $guards = write_guards();
            $step = 5;
        }
    }
}

/* -------------------------------------------------------------- финализация */

function write_install_config(): bool
{
    $db = ist_get('db', []);
    $site = ist_get('site', []);
    if (!is_array($db) || !is_array($site)) {
        return false;
    }

    $config = [
        'db' => $db,
        'app' => [
            'allow_local_login' => true,
            'hotel_name'        => (string)($site['hotel_name'] ?? 'Отель'),
            'timezone'          => (string)($site['timezone'] ?? 'Europe/Moscow'),
            'storage_dir'       => install_storage(),
        ],
    ];

    $php = "<?php\n"
        . "// Создано установщиком " . date('d.m.Y H:i') . "\n"
        . "// Файл содержит доступы к базе. Наружу не отдавать, в git не коммитить.\n"
        . "return " . var_export($config, true) . ";\n";

    $configFile = getenv('APP_CONFIG_FILE') ?: install_root() . '/config.local.php';
    $tmp = $configFile . '.tmp';
    if (@file_put_contents($tmp, $php) === false) {
        return false;
    }
    @chmod($tmp, 0640);
    if (!@rename($tmp, $configFile)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

function write_guards(): array
{
    if (getenv('INSTALL_SKIP_GUARDS') === '1') {
        return [];
    }
    $written = [];
    $htaccess = install_root() . '/.htaccess';
    if (!is_file($htaccess)) {
        $rules = <<<'HT'
Options -Indexes
DirectoryIndex index.php

<IfModule mod_rewrite.c>
    RewriteEngine On
    # Служебные каталоги закрыты и в подкаталоге сайта.
    RewriteRule ^(src|bin|storage|docs|\.git)(/|$) - [F,L]
    # Всё, чего нет отдельным файлом, уходит во фронт-контроллер.
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteRule ^ index.php [L]
</IfModule>

<FilesMatch "^(config\.local\.php|install\.php)$">
    Require all denied
</FilesMatch>
HT;
        if (@file_put_contents($htaccess, $rules) !== false) {
            $written[] = '.htaccess';
        }
    }

    $stub = "<?php\nhttp_response_code(403);\nexit('Forbidden');\n";
    foreach (['src', 'bin', 'storage', 'docs'] as $dir) {
        $path = install_root() . '/' . $dir . '/index.php';
        if (is_dir(install_root() . '/' . $dir) && !is_file($path)) {
            if (@file_put_contents($path, $stub) !== false) {
                $written[] = $dir . '/index.php';
            }
        }
    }
    return $written;
}

/* --------------------------------------------------------------- отрисовка */

function render_shell(string $title, int $current, string $body): void
{
    $steps = ['Проверка', 'База данных', 'Развёртывание', 'Отель и вход', 'Оплата'];
    $pct = (int)round(($current / (count($steps) - 1)) * 100);
    $pct = max(4, min(100, $pct));
    ?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?> — установка</title>
<style>
:root{--paper:#f6f2e9;--card:#fffdf8;--ink:#1b1917;--soft:#4a4540;--mute:#8a8279;--line:rgba(27,25,23,.13);--clay:#b9522b;--sage:#5f7355;--danger:#a33222}
*{box-sizing:border-box}
body{margin:0;background:var(--paper);color:var(--ink);font:15px/1.5 "Segoe UI",Arial,sans-serif;-webkit-font-smoothing:antialiased}
.wrap{max-width:760px;margin:0 auto;padding:44px 24px 70px}
.head{display:flex;justify-content:space-between;align-items:baseline;gap:16px;margin-bottom:8px}
.brand{font-family:"Palatino Linotype",Palatino,Georgia,serif;font-size:21px;font-weight:600}
.stepnum{font:12px/1 ui-monospace,Consolas,monospace;color:var(--mute)}
.bar{height:4px;background:rgba(27,25,23,.09);border-radius:99px;overflow:hidden;margin:14px 0 26px}
.bar i{display:block;height:100%;background:var(--clay);transition:width .3s}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:26px 28px;box-shadow:0 16px 40px -30px rgba(27,25,23,.5)}
h1{font-family:"Palatino Linotype",Palatino,Georgia,serif;font-size:25px;margin:0 0 6px;font-weight:600}
.lead{color:var(--soft);font-size:14px;margin:0 0 20px}
label{display:block;font-size:12.5px;color:var(--soft);margin-bottom:12px}
input,select{display:block;width:100%;margin-top:5px;padding:9px 11px;border:1px solid rgba(27,25,23,.22);border-radius:7px;font:14px "Segoe UI",Arial,sans-serif;background:#fff;color:var(--ink)}
input:focus,select:focus{outline:none;border-color:var(--clay);box-shadow:0 0 0 3px rgba(185,82,43,.12)}
.row{display:grid;grid-template-columns:1fr 1fr;gap:0 14px}
.btn{display:inline-block;background:var(--ink);color:#fff;border:0;border-radius:7px;padding:11px 20px;font:14px "Segoe UI",Arial,sans-serif;cursor:pointer}
.btn:hover{background:#2c2823}
.btn[disabled]{opacity:.35;cursor:not-allowed}
.btn-ghost{background:transparent;color:var(--ink);border:1px solid rgba(27,25,23,.22)}
.actions{display:flex;gap:12px;align-items:center;margin-top:22px;flex-wrap:wrap}
.check{display:flex;gap:10px;align-items:flex-start;padding:9px 0;border-bottom:1px solid var(--line);font-size:13.5px}
.check:last-child{border-bottom:0}
.mark{flex:0 0 auto;width:19px;height:19px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:11px;color:#fff;margin-top:1px}
.mark.ok{background:var(--sage)}
.mark.bad{background:var(--danger)}
.mark.warn{background:#b8862a}
.check b{display:block;font-weight:600}
.check span{color:var(--mute);font-size:12.5px}
.flash{border-radius:8px;padding:11px 14px;margin-bottom:16px;font-size:13.5px;background:#f7e4e0;color:#7d2618;border:1px solid rgba(163,50,34,.3)}
.flash.ok{background:#e3eade;color:#34452c;border-color:rgba(95,115,85,.35)}
.muted{color:var(--mute);font-size:12.5px}
dl{display:grid;grid-template-columns:150px 1fr;gap:7px 14px;margin:0 0 18px;font-size:13.5px}
dt{color:var(--mute);font-size:12.5px}dd{margin:0}
code{font:12.5px ui-monospace,Consolas,monospace;background:rgba(27,25,23,.06);padding:1px 5px;border-radius:4px}
hr{border:0;border-top:1px solid var(--line);margin:20px 0}
</style>
</head>
<body>
<div class="wrap">
    <div class="head">
        <span class="brand">Система бронирования</span>
        <span class="stepnum">шаг <?= min($current + 1, count($steps)) ?> из <?= count($steps) ?></span>
    </div>
    <div class="bar"><i style="width:<?= $pct ?>%"></i></div>
    <div class="card"><?= $body ?></div>
</div>
</body>
</html>
    <?php
}

function render_errors(array $errors): string
{
    if (!$errors) {
        return '';
    }
    $out = '';
    foreach ($errors as $error) {
        $out .= '<div class="flash">' . h($error) . '</div>';
    }
    return $out;
}

/* ------------------------------------------------------------------- шаги */

if (is_file($LOCK_FILE) && $step !== 5) {
    render_shell('Уже установлено', 5,
        '<h1>Система уже установлена</h1>'
        . '<p class="lead">Повторный запуск установщика заблокирован — так защищены данные.</p>'
        . '<dl><dt>Приложение</dt><dd><a href="/">открыть</a></dd>'
        . '<dt>Публичная форма</dt><dd><a href="/book">/book</a></dd></dl>'
        . '<p class="muted">Если нужна переустановка: удалите файл <code>storage/installed.lock</code> '
        . 'и <code>config.local.php</code>, затем обновите эту страницу. Данные в базе сохранятся.</p>');
    exit;
}

$db = ist_get('db');
if ($step >= 2 && !is_array($db)) {
    $step = 1;
}
if ($step >= 3 && !ist_get('deployed')) {
    $step = 2;
}
if ($step >= 4 && !ist_get('site')) {
    $step = 3;
}

if ($step === 0) {
    $checks = requirements();
    $body = '<h1>Проверка окружения</h1>'
        . '<p class="lead">Установщик проверит сервер и покажет, чего не хватает.</p>';
    foreach ($checks as $check) {
        $class = !empty($check['ok']) ? 'ok' : (empty($check['soft']) ? 'bad' : 'warn');
        $sign = !empty($check['ok']) ? '✓' : '!';
        $body .= '<div class="check"><span class="mark ' . $class . '">' . $sign . '</span><div>'
            . '<b>' . h($check['name']) . '</b><span>' . h($check['hint']) . '</span></div></div>';
    }
    $ok = requirements_ok();
    $body .= '<div class="actions">'
        . '<a class="btn' . ($ok ? '' : ' btn-ghost') . '" href="' . ($ok ? h(install_url(1)) : '#') . '">'
        . ($ok ? 'Начать настройку' : 'Исправьте замечания и обновите страницу') . '</a></div>';
    render_shell('Проверка окружения', 0, $body);
    exit;
}

if ($step === 1) {
    $dbState = is_array($db) ? $db : [];
    $hasMysql = extension_loaded('pdo_mysql');
    $hasSqlite = extension_loaded('pdo_sqlite');
    $body = render_errors($errors)
        . '<h1>База данных</h1>'
        . '<p class="lead">Установщик сам создаст базу и таблицы. Нужен существующий пользователь MySQL.</p>'
        . '<form method="post" action="' . h(install_url(1)) . '">'
        . '<input type="hidden" name="csrf" value="' . h(icsrf()) . '">'
        . '<input type="hidden" name="action" value="db">';

    if ($hasMysql) {
        $body .= '<div class="row">'
            . '<label>Сервер MySQL<input name="host" value="' . h((string)($dbState['host'] ?? '127.0.0.1')) . '" required></label>'
            . '<label>Порт<input name="port" value="' . h((string)($dbState['port'] ?? '3306')) . '" required></label>'
            . '</div>'
            . '<label>Имя базы<input name="name" value="' . h((string)($dbState['name'] ?? 'avs_booking')) . '" required></label>'
            . '<div class="row">'
            . '<label>Пользователь<input name="user" value="' . h((string)($dbState['user'] ?? 'root')) . '" required></label>'
            . '<label>Пароль<input type="password" name="pass" value="" autocomplete="new-password"></label>'
            . '</div>'
            . '<input type="hidden" name="driver" value="mysql">'
            . '<div class="actions"><button class="btn" type="submit">Проверить подключение</button>';
        if ($hasSqlite) {
            $body .= '</div></form>'
                . '<hr><form method="post" action="' . h(install_url(1)) . '">'
                . '<input type="hidden" name="csrf" value="' . h(icsrf()) . '">'
                . '<input type="hidden" name="action" value="sqlite">'
                . '<p class="muted">Если MySQL недоступен, система может работать на встроенной файловой базе. '
                . 'Данные хранятся в <code>storage/booking.sqlite</code>. Для отеля это допустимый режим, '
                . 'но MySQL надёжнее при нескольких администраторах одновременно.</p>'
                . '<div class="actions"><button class="btn btn-ghost" type="submit">Использовать файловую базу</button></div></form>';
        } else {
            $body .= '</div></form>';
        }
    } else {
        $body .= '<p class="lead">Расширение <code>pdo_mysql</code> на сервере не подключено.</p>';
        if ($hasSqlite) {
            $body .= '<form method="post" action="' . h(install_url(1)) . '">'
                . '<input type="hidden" name="csrf" value="' . h(icsrf()) . '">'
                . '<input type="hidden" name="action" value="sqlite">'
                . '<div class="actions"><button class="btn" type="submit">Продолжить на файловой базе</button></div></form>';
        }
    }
    render_shell('База данных', 1, $body);
    exit;
}

if ($step === 2) {
    $body = render_errors($errors)
        . '<h1>Развёртывание схемы</h1>'
        . '<p class="lead">Установщик создаст таблицы и заполнит справочники.</p>'
        . '<dl><dt>Режим базы</dt><dd>' . ((($db['driver'] ?? '') === 'sqlite') ? 'файловая (SQLite)' : 'MySQL') . '</dd>';
    if (($db['driver'] ?? '') === 'mysql') {
        $body .= '<dt>Сервер</dt><dd>' . h((string)($db['host'] ?? '')) . ':' . (int)($db['port'] ?? 3306) . '</dd>'
            . '<dt>База</dt><dd>' . h((string)($db['name'] ?? '')) . '</dd>';
    }
    $body .= '</dl>'
        . '<form method="post" action="' . h(install_url(2)) . '">'
        . '<input type="hidden" name="csrf" value="' . h(icsrf()) . '">'
        . '<input type="hidden" name="action" value="deploy">'
        . '<label>Наполнение<select name="demo">'
        . '<option value="1">Демо-данные: номера, тарифы и примеры броней</option>'
        . '<option value="0">Только справочники: номера и категории, без броней</option>'
        . '</select></label>'
        . '<div class="actions"><button class="btn" type="submit">Развернуть базу</button>'
        . '<a class="btn btn-ghost" href="' . h(install_url(1)) . '">Назад</a></div></form>';
    render_shell('Развёртывание', 2, $body);
    exit;
}

if ($step === 3) {
    $deployed = ist_get('deployed', []);
    $body = render_errors($errors)
        . '<div class="flash ok">База готова: таблиц ' . (int)($deployed['tables'] ?? 0)
        . ($deployed['demo'] ? ', с демо-данными' : ', без демо-данных') . '.</div>'
        . '<h1>Отель и вход</h1>'
        . '<p class="lead">Название увидят гости. Логин и пароль — ваш вход в панель.</p>'
        . '<form method="post" action="' . h(install_url(3)) . '">'
        . '<input type="hidden" name="csrf" value="' . h(icsrf()) . '">'
        . '<input type="hidden" name="action" value="site">'
        . '<label>Название отеля или базы отдыха<input name="hotel_name" value="' . h(ipost('hotel_name', 'База отдыха')) . '" required maxlength="120"></label>'
        . '<div class="row">'
        . '<label>Телефон<input name="hotel_phone" value="' . h(ipost('hotel_phone')) . '" maxlength="40" placeholder="+7 ..."></label>'
        . '<label>E-mail<input name="hotel_email" value="' . h(ipost('hotel_email')) . '" maxlength="120"></label>'
        . '</div>'
        . '<hr>'
        . '<label>Имя администратора<input name="admin_name" value="' . h(ipost('admin_name', 'Управляющий')) . '" maxlength="120"></label>'
        . '<div class="row">'
        . '<label>Логин<input name="admin_login" value="' . h(ipost('admin_login', 'admin')) . '" required maxlength="64"></label>'
        . '<label>Пароль (от 8 символов)<input type="password" name="admin_password" required minlength="8" autocomplete="new-password"></label>'
        . '</div>'
        . '<label>Пароль ещё раз<input type="password" name="admin_password2" required minlength="8" autocomplete="new-password"></label>'
        . '<div class="actions"><button class="btn" type="submit">Сохранить и продолжить</button></div></form>';
    render_shell('Отель и вход', 3, $body);
    exit;
}

if ($step === 4) {
    $body = render_errors($errors)
        . '<h1>Онлайн-оплата</h1>'
        . '<p class="lead">Шаг можно пропустить — включите позже в разделе «Настройки».</p>'
        . '<form method="post" action="' . h(install_url(4)) . '">'
        . '<input type="hidden" name="csrf" value="' . h(icsrf()) . '">'
        . '<input type="hidden" name="action" value="finish">'
        . '<label>ЮKassa (карты)<select name="enabled_yookassa">'
        . '<option value="0">Не включать</option><option value="1">Включить</option></select></label>'
        . '<div class="row">'
        . '<label>shopId<input name="shop_id_yookassa" maxlength="120"></label>'
        . '<label>Секретный ключ<input type="password" name="secret_yookassa" maxlength="255"></label>'
        . '</div>'
        . '<hr>'
        . '<label>СБП<select name="enabled_sbp">'
        . '<option value="0">Не включать</option><option value="1">Включить</option></select></label>'
        . '<div class="row">'
        . '<label>shopId<input name="shop_id_sbp" maxlength="120"></label>'
        . '<label>Секретный ключ<input type="password" name="secret_sbp" maxlength="255"></label>'
        . '</div>'
        . '<div class="actions"><button class="btn" type="submit">Завершить установку</button></div></form>';
    render_shell('Оплата', 4, $body);
    exit;
}

/* ------------------------------------------------------------- готово */

$site = ist_get('site', []);
$dbInfo = ist_get('db', []);
$appUrl = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http')
    . '://' . (preg_replace('/[^a-zA-Z0-9\.\-:]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost');
$rootHint = web_root_is_project();

$body = '<div class="flash ok">Установка завершена. Конфигурация записана, установщик заблокирован.</div>'
    . '<h1>Готово</h1>'
    . '<dl>'
    . '<dt>Панель</dt><dd><a href="' . h($appUrl) . '/">' . h($appUrl) . '/</a></dd>'
    . '<dt>Бронирование для гостей</dt><dd><a href="' . h($appUrl) . '/book">' . h($appUrl) . '/book</a></dd>'
    . '<dt>Логин</dt><dd><code>' . h((string)($site['admin_login'] ?? 'admin')) . '</code></dd>'
    . '<dt>База</dt><dd>' . ((($dbInfo['driver'] ?? '') === 'sqlite')
        ? 'файловая, storage/booking.sqlite'
        : 'MySQL, ' . h((string)($dbInfo['name'] ?? ''))) . '</dd>'
    . '</dl>'
    . '<hr>'
    . '<p><b>Осталось два действия:</b></p>'
    . '<p>1. Удалите <code>install.php</code> с сервера — он больше не нужен.</p>';
if ($rootHint) {
    $body .= '<p>2. Веб-корень сайта указывает на корень папки. Установщик создал <code>.htaccess</code> '
        . 'и заглушки в служебных каталогах. Для nginx добавьте в конфиг сайта:'
        . '<br><code>root /путь/к/папке/public;</code> — это надёжнее.</p>';
} else {
    $body .= '<p>2. Проверьте вход в панель и откройте форму бронирования для гостей.</p>';
}
$body .= '<div class="actions"><a class="btn" href="' . h($appUrl) . '/">Открыть панель</a>'
    . '<a class="btn btn-ghost" href="' . h($appUrl) . '/book">Страница бронирования</a></div>';

render_shell('Установка завершена', 5, $body);
