<?php
declare(strict_types=1);

function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function json_out($data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function redirect(string $to, int $status = 303): never
{
    header('Location: ' . $to, true, $status);
    exit;
}

function post(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? null;
    return is_string($v) ? trim($v) : $default;
}

function q(string $key, string $default = ''): string
{
    $v = $_GET[$key] ?? null;
    return is_string($v) ? trim($v) : $default;
}

function q_int(string $key, int $default = 0): int
{
    $v = q($key);
    return $v === '' ? $default : (int)$v;
}

function post_int(string $key, int $default = 0): int
{
    $v = post($key);
    return $v === '' ? $default : (int)$v;
}

function post_float(string $key, float $default = 0.0): float
{
    $v = str_replace([' ', ','], ['', '.'], post($key));
    return is_numeric($v) ? (float)$v : $default;
}

function valid_date(?string $value): ?string
{
    if (!$value || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return null;
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    return ($d && $d->format('Y-m-d') === $value) ? $value : null;
}

/**
 * Секрет для токенов вне сессии. Хранится в настройках, создаётся один раз.
 */
function csrf_secret(): string
{
    static $secret = null;
    if ($secret !== null) {
        return $secret;
    }
    $fromConfig = $GLOBALS['APP_CONFIG']['csrf_secret'] ?? '';
    if (is_string($fromConfig) && $fromConfig !== '') {
        return $secret = $fromConfig;
    }
    $stored = setting_get('csrf_secret');
    if (!is_string($stored) || $stored === '') {
        $stored = bin2hex(random_bytes(32));
        setting_set('csrf_secret', $stored);
    }
    return $secret = $stored;
}

function csrf_token(): string
{
    // Внутри Битрикс24 приложение живёт в iframe, и кука сессии может не
    // доходить до сервера (третья сторона). Поэтому для пользователя,
    // пришедшего через шлюз, токен считается от его личности и секрета
    // сервера — он не зависит от куки и не подделывается без секрета.
    if (function_exists('gateway_user')) {
        $gw = gateway_user();
        if (is_array($gw) && !empty($gw['vibe_id'])) {
            return 'g1.' . hash_hmac('sha256', 'csrf|' . (int)$gw['vibe_id'], csrf_secret());
        }
    }
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $token = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($token) || $token === '' || !hash_equals(csrf_token(), $token)) {
        http_response_code(419);
        exit('Сессия устарела. Обновите страницу и повторите действие.');
    }
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = ['type' => $type, 'message' => $message];
}

function take_flashes(): array
{
    $all = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return is_array($all) ? $all : [];
}

/**
 * Рендер шаблона с экранированием данных в шаблонах через e().
 */
function view(string $template, array $data = [], ?string $layout = 'layout'): void
{
    $path = __DIR__ . '/views/' . $template . '.php';
    if (!is_file($path)) {
        http_response_code(500);
        exit('Шаблон не найден');
    }

    extract($data, EXTR_SKIP);
    ob_start();
    require $path;
    $content = (string)ob_get_clean();

    if ($layout === null) {
        echo $content;
        return;
    }

    $layoutPath = __DIR__ . '/views/' . $layout . '.php';
    require $layoutPath;
}

function money(float $value): string
{
    return number_format($value, 0, '.', ' ') . ' ₽';
}

function money2(float $value): string
{
    return number_format($value, 2, ',', ' ');
}

function dd(?string $value): string
{
    if (!$value) {
        return '—';
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));
    return $d ? $d->format('d.m.Y') : $value;
}

function nights_between(string $from, string $to): int
{
    $a = new DateTimeImmutable($from);
    $b = new DateTimeImmutable($to);
    return max(0, (int)$a->diff($b)->days);
}

function now(): string
{
    return date('Y-m-d H:i:s');
}

function client_ip(): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

/**
 * Ограничитель частоты для публичных форм: считает попытки по IP.
 * Возвращает true, если лимит уже исчерпан (запрос нужно отклонить).
 */
function throttle_hit(string $bucket, int $limit = 5, int $window = 600): bool
{
    $key = hash('sha256', $bucket . '|' . client_ip());
    $pdo = db();

    try {
        $pdo->prepare('DELETE FROM throttle WHERE ts < ?')
            ->execute([date('Y-m-d H:i:s', time() - $window)]);
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM throttle WHERE k = ?');
        $stmt->execute([$key]);
        if ((int)$stmt->fetchColumn() >= $limit) {
            return true;
        }
        $pdo->prepare('INSERT INTO throttle (k, ts) VALUES (?, ?)')
            ->execute([$key, date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {
        // без таблицы ограничение просто не работает — форму не ломаем
    }
    return false;
}

/**
 * Простейший клиент для исходящих HTTPS-запросов к фиксированным хостам
 * (платёжные API, каналы). URL никогда не приходит от пользователя.
 */
function http_request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 20): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => array_merge(['Content-Type: application/json'], $headers),
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    return ['status' => $code, 'body' => is_string($raw) ? $raw : '', 'error' => $err];
}

/**
 * Заголовки безопасности. Без CDN и внешних скриптов, поэтому CSP строгая.
 */
function security_headers(string $path = '/'): void
{
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');

    $ancestors = "'self'";
    if (str_starts_with($path, '/embed/')) {
        $ancestors = function_exists('embed_frame_ancestors') ? embed_frame_ancestors() : "'self'";
    } else {
        header('X-Frame-Options: SAMEORIGIN');
    }

    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; "
        . "style-src 'self' 'unsafe-inline'; script-src 'self'; form-action 'self'; "
        . "frame-ancestors " . $ancestors . "; base-uri 'self'; object-src 'none'");
}

/**
 * Разрешён ли исходящий запрос на этот адрес: только https и только публичный хост.
 * Защита от SSRF при выгрузке в каналы.
 */
function is_public_https_url(string $url): bool
{
    $parts = parse_url($url);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
        return false;
    }
    $host = strtolower((string)($parts['host'] ?? ''));
    if ($host === '' || $host === 'localhost') {
        return false;
    }
    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips[] = $host;
    } else {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach (is_array($records) ? $records : [] as $record) {
            if (!empty($record['ip'])) {
                $ips[] = (string)$record['ip'];
            }
            if (!empty($record['ipv6'])) {
                $ips[] = (string)$record['ipv6'];
            }
        }
    }
    if (!$ips) {
        return false;
    }
    foreach ($ips as $ip) {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
    }
    return true;
}
