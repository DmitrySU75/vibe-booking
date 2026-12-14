<?php
declare(strict_types=1);

/**
 * Отправка почты напрямую по SMTP — без внешних библиотек.
 * Поддерживает SSL (465), STARTTLS (587) и обычное соединение.
 */

function mail_config(?int $locationId = null): array
{
    $stored = null;
    if (function_exists('setting_eff')) {
        $stored = setting_eff('mail', $locationId)['value'];
    }
    if (($stored === null || $stored === '') && $locationId === null) {
        $stored = setting_get('mail', '');
    }
    $raw = json_decode((string)($stored ?? '{}'), true);
    $cfg = is_array($raw) ? $raw : [];
    // Совместимость со старыми ключами формы (user/pass/from) и новыми (username/password/from_email).
    $cfg['username'] = (string)($cfg['username'] ?? ($cfg['user'] ?? ''));
    $cfg['password'] = (string)($cfg['password'] ?? ($cfg['pass'] ?? ''));
    $cfg['from_email'] = (string)($cfg['from_email'] ?? ($cfg['from'] ?? ''));
    if (!array_key_exists('enabled', $cfg)) {
        // Форма раньше не имела флажка «включено»: заполненный ящик считаем активным.
        $cfg['enabled'] = ($cfg['host'] ?? '') !== '' && $cfg['from_email'] !== '';
    }
    return array_merge([
        'enabled'    => false,
        'host'       => '',
        'port'       => 465,
        'secure'     => 'ssl',
        'username'   => '',
        'password'   => '',
        'from_email' => '',
        'from_name'  => '',
        'admin_email'=> '',
        'events'     => [],
        'templates'  => [],
    ], $cfg);
}

/** Ящик первой локации с заполненным SMTP (для тестового письма без выбора локации). */
function mail_first_configured_location(): int
{
    try {
        $ids = db()->query('SELECT DISTINCT scope_id FROM setting_values WHERE scope_type = \'location\' AND `key` = \'mail\' ORDER BY scope_id')
            ->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $cfg = mail_config((int)$id);
            if (!empty($cfg['host']) && !empty($cfg['from_email'])) {
                return (int)$id;
            }
        }
    } catch (Throwable $e) {
        // нет таблицы — вернём 0
    }
    return 0;
}

function smtp_read($fp, array $expect = [220]): array
{
    $lines = [];
    $code = 0;
    while (!feof($fp)) {
        $line = fgets($fp, 2048);
        if ($line === false) {
            break;
        }
        $lines[] = rtrim($line, "\r\n");
        $code = (int)substr($line, 0, 3);
        if (strlen($line) < 4 || $line[3] !== '-') {
            break;
        }
    }
    if ($expect && !in_array($code, $expect, true)) {
        throw new RuntimeException('SMTP: ' . implode(' | ', $lines));
    }
    return ['code' => $code, 'text' => implode("\n", $lines)];
}

function smtp_cmd($fp, string $cmd, array $expect): array
{
    fwrite($fp, $cmd . "\r\n");
    return smtp_read($fp, $expect);
}

/**
 * Отправка одного письма. Возвращает ['ok' => bool, 'error' => string].
 */
function mail_send(array $cfg, string $to, string $subject, string $body): array
{
    if (empty($cfg['host']) || empty($cfg['from_email'])) {
        return ['ok' => false, 'error' => 'SMTP не настроен: нет сервера или адреса отправителя'];
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !filter_var($cfg['from_email'], FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => 'Некорректный адрес'];
    }

    $host = (string)$cfg['host'];
    $port = (int)$cfg['port'];
    $secure = strtolower((string)$cfg['secure']);
    $scheme = $secure === 'ssl' ? 'ssl://' : 'tcp://';
    $timeout = 15;

    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client($scheme . $host . ':' . $port, $errno, $errstr, $timeout);
    if (!$fp) {
        return ['ok' => false, 'error' => 'Соединение: ' . ($errstr !== '' ? $errstr : 'ошибка ' . $errno)];
    }
    stream_set_timeout($fp, $timeout);

    try {
        smtp_read($fp, [220]);
        $ehlo = 'EHLO ' . (parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'), PHP_URL_HOST) ?: 'localhost');
        smtp_cmd($fp, $ehlo, [250]);

        if ($secure === 'tls') {
            smtp_cmd($fp, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('STARTTLS не включился');
            }
            smtp_cmd($fp, $ehlo, [250]);
        }

        if ((string)$cfg['username'] !== '') {
            smtp_cmd($fp, 'AUTH LOGIN', [334]);
            smtp_cmd($fp, base64_encode((string)$cfg['username']), [334]);
            smtp_cmd($fp, base64_encode((string)$cfg['password']), [235]);
        }

        smtp_cmd($fp, 'MAIL FROM:<' . $cfg['from_email'] . '>', [250]);
        smtp_cmd($fp, 'RCPT TO:<' . $to . '>', [250, 251]);
        smtp_cmd($fp, 'DATA', [354]);

        $fromName = (string)($cfg['from_name'] ?? '');
        $headers = [
            'Date: ' . date('r'),
            'From: ' . ($fromName !== ''
                ? '=?UTF-8?B?' . base64_encode($fromName) . '?= <' . $cfg['from_email'] . '>'
                : '<' . $cfg['from_email'] . '>'),
            'To: <' . $to . '>',
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . $host . '>',
        ];
        $data = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($body), 76, "\r\n");
        // точка в начале строки экранируется
        $data = preg_replace('/^\./m', '..', $data) ?? $data;
        fwrite($fp, $data . "\r\n.\r\n");
        smtp_read($fp, [250]);
        fwrite($fp, "QUIT\r\n");
    } catch (Throwable $e) {
        @fclose($fp);
        return ['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 480)];
    }

    @fclose($fp);
    return ['ok' => true, 'error' => ''];
}

/**
 * Подстановка переменных в шаблон: {code}, {guest}, {dates} и т.д.
 */
function mail_render(string $template, array $vars): string
{
    $replace = [];
    foreach ($vars as $k => $v) {
        $replace['{' . $k . '}'] = (string)$v;
    }
    return strtr($template, $replace);
}
