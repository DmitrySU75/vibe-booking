<?php
declare(strict_types=1);

/**
 * Платёжные провайдеры. Реестр расширяемый: добавьте код в providers() и
 * реализуйте ветку в create_intent(). Секреты хранятся в настройках БД,
 * в логи не попадают.
 */

function payment_providers(): array
{
    $raw = setting_get('payment_providers', '{}');
    $config = json_decode((string)$raw, true);
    if (!is_array($config)) {
        $config = [];
    }

    $registry = [
        'yookassa' => [
            'name'  => 'ЮKassa',
            'kind'  => 'card',
            'hint'  => 'Банковские карты через ЮKassa',
        ],
        'sbp' => [
            'name'  => 'СБП',
            'kind'  => 'sbp',
            'hint'  => 'Система быстрых платежей (через ЮKassa)',
        ],
        'manual' => [
            'name'  => 'Оплата на месте',
            'kind'  => 'manual',
            'hint'  => 'Наличные или карта на ресепшн, без онлайн-платежа',
        ],
    ];

    foreach ($registry as $code => &$item) {
        $item['code'] = $code;
        $item['enabled'] = (bool)($config[$code]['enabled'] ?? ($code === 'manual'));
        $item['configured'] = $code === 'manual'
            || (!empty($config[$code]['shop_id']) && !empty($config[$code]['secret']));
    }
    unset($item);

    return $registry;
}

function payment_provider_config(string $code, ?int $locationId = null): array
{
    $raw = null;
    if (function_exists('setting_eff')) {
        $raw = setting_eff('payment_providers', $locationId)['value'];
    }
    if ($raw === null || $raw === '') {
        $raw = setting_get('payment_providers', '{}');
    }
    $config = json_decode((string)$raw, true);
    return is_array($config) && isset($config[$code]) && is_array($config[$code]) ? $config[$code] : [];
}

function payment_provider_save(string $code, array $data): void
{
    $raw = setting_get('payment_providers', '{}');
    $config = json_decode((string)$raw, true);
    if (!is_array($config)) {
        $config = [];
    }
    $config[$code] = [
        'enabled' => !empty($data['enabled']),
        'shop_id' => mb_substr(trim((string)($data['shop_id'] ?? '')), 0, 120),
        'secret'  => mb_substr(trim((string)($data['secret'] ?? '')), 0, 255),
    ];
    setting_set('payment_providers', (string)json_encode($config, JSON_UNESCAPED_UNICODE));
}

function base_url(): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[a-zA-Z0-9\.\-:]+$/', $host)) {
        $host = 'localhost';
    }
    return $scheme . '://' . $host;
}

/**
 * Создание платёжного намерения. Возвращает ['ok'=>bool, 'pay_url'=>string, 'error'=>string].
 */
function payment_create_intent(int $bookingId, string $provider, float $amount): array
{
    $booking = booking_get($bookingId);
    if (!$booking) {
        return ['ok' => false, 'error' => 'Бронь не найдена.'];
    }
    if ($amount <= 0) {
        return ['ok' => false, 'error' => 'Сумма должна быть больше нуля.'];
    }

    $providers = payment_providers();
    if (!isset($providers[$provider]) || !$providers[$provider]['enabled']) {
        return ['ok' => false, 'error' => 'Способ оплаты недоступен.'];
    }

    $pdo = db();
    $pdo->prepare('INSERT INTO payment_intents (booking_id, provider, amount, status, created_at) VALUES (?,?,?,?,NOW())')
        ->execute([$bookingId, $provider, $amount, 'PENDING']);
    $intentId = (int)$pdo->lastInsertId();

    if ($provider === 'manual') {
        $pdo->prepare("UPDATE payment_intents SET status = 'MANUAL' WHERE id = ?")->execute([$intentId]);
        return ['ok' => true, 'pay_url' => '/booking/' . $bookingId, 'intent_id' => $intentId, 'manual' => true];
    }

    $cfg = payment_provider_config($provider);
    if (empty($cfg['shop_id']) || empty($cfg['secret'])) {
        $pdo->prepare("UPDATE payment_intents SET status = 'FAILED' WHERE id = ?")->execute([$intentId]);
        return ['ok' => false, 'error' => 'Провайдер не настроен: укажите shopId и секретный ключ в разделе «Оплаты».'];
    }

    $payload = [
        'amount' => ['value' => number_format($amount, 2, '.', ''), 'currency' => 'RUB'],
        'capture' => true,
        'confirmation' => [
            'type' => 'redirect',
            'return_url' => base_url() . '/pay/return?intent=' . $intentId,
        ],
        'description' => mb_substr('Бронь ' . $booking['code'] . ' — ' . ($booking['type_name'] ?? ''), 0, 128),
        'metadata' => ['booking_id' => $bookingId, 'intent_id' => $intentId],
    ];
    if ($provider === 'sbp') {
        $payload['payment_method_data'] = ['type' => 'sbp'];
    }

    $res = http_request(
        'POST',
        'https://api.yookassa.ru/v3/payments',
        [
            'Authorization: Basic ' . base64_encode($cfg['shop_id'] . ':' . $cfg['secret']),
            'Idempotence-Key: intent-' . $intentId . '-' . bin2hex(random_bytes(4)),
        ],
        (string)json_encode($payload, JSON_UNESCAPED_UNICODE)
    );

    $data = json_decode($res['body'], true);
    if ($res['status'] >= 200 && $res['status'] < 300 && is_array($data) && !empty($data['confirmation']['confirmation_url'])) {
        $pdo->prepare("UPDATE payment_intents SET status = 'WAITING', external_id = ?, pay_url = ?, updated_at = NOW() WHERE id = ?")
            ->execute([(string)($data['id'] ?? ''), (string)$data['confirmation']['confirmation_url'], $intentId]);
        return ['ok' => true, 'pay_url' => (string)$data['confirmation']['confirmation_url'], 'intent_id' => $intentId];
    }

    app_log('payment provider error', ['provider' => $provider, 'status' => $res['status'], 'error' => $res['error']]);
    $pdo->prepare("UPDATE payment_intents SET status = 'FAILED', updated_at = NOW() WHERE id = ?")->execute([$intentId]);
    return ['ok' => false, 'error' => 'Платёжная система не приняла запрос. Проверьте настройки и попробуйте снова.'];
}

/**
 * Сверка платежа с провайдером — доверять телу вебхука нельзя.
 */
function payment_sync_intent(int $intentId): array
{
    $stmt = db()->prepare('SELECT * FROM payment_intents WHERE id = ?');
    $stmt->execute([$intentId]);
    $intent = $stmt->fetch();
    if (!$intent) {
        return ['ok' => false, 'error' => 'Платёж не найден.'];
    }
    if ($intent['external_id'] === '') {
        return ['ok' => false, 'error' => 'Платёж ещё не создан в платёжной системе.'];
    }

    $cfg = payment_provider_config((string)$intent['provider']);
    if (empty($cfg['shop_id']) || empty($cfg['secret'])) {
        return ['ok' => false, 'error' => 'Провайдер не настроен.'];
    }

    $res = http_request('GET', 'https://api.yookassa.ru/v3/payments/' . rawurlencode((string)$intent['external_id']), [
        'Authorization: Basic ' . base64_encode($cfg['shop_id'] . ':' . $cfg['secret']),
    ]);
    $data = json_decode($res['body'], true);
    if (!is_array($data) || empty($data['status'])) {
        return ['ok' => false, 'error' => 'Не удалось получить статус платежа.'];
    }

    $status = (string)$data['status'];
    $paidAmount = (float)($data['amount']['value'] ?? 0);

    if ($status === 'succeeded' && abs($paidAmount - (float)$intent['amount']) < 0.01) {
        db()->prepare("UPDATE payment_intents SET status = 'PAID', updated_at = NOW() WHERE id = ?")->execute([$intentId]);
        $already = (int)db()->query("SELECT COUNT(*) FROM payments WHERE external_id = " . db()->quote((string)$intent['external_id']) . " AND provider = " . db()->quote((string)$intent['provider']))->fetchColumn();
        if ($already === 0) {
            payment_add((int)$intent['booking_id'], $paidAmount, 'ONLINE', 'Онлайн-оплата ' . $intent['provider'],
                'Платёжная система', (string)$intent['provider'], (string)$intent['external_id']);

            // Деньги пришли по уже отменённой брони: слот мог быть продан,
            // поэтому не оживляем автоматически, а помечаем для возврата.
            $booking = booking_get((int)$intent['booking_id']);
            if ($booking && (string)$booking['status'] === 'CANCELLED') {
                db()->prepare("UPDATE bookings
                    SET comment = CONCAT(COALESCE(comment, ''), ' | Оплата после отмены — требуется возврат')
                    WHERE id = ?")->execute([(int)$intent['booking_id']]);
                booking_log((int)$intent['booking_id'], 'Платёжная система', 'payment_after_cancel', [
                    'amount' => $paidAmount,
                    'provider' => (string)$intent['provider'],
                ]);
                app_log('payment after cancel', [
                    'booking' => (string)$booking['code'],
                    'amount' => $paidAmount,
                ]);
            }
        }
        return ['ok' => true, 'status' => 'PAID'];
    }

    if (in_array($status, ['canceled', 'cancelled'], true)) {
        db()->prepare("UPDATE payment_intents SET status = 'CANCELLED', updated_at = NOW() WHERE id = ?")->execute([$intentId]);
        return ['ok' => true, 'status' => 'CANCELLED'];
    }

    return ['ok' => true, 'status' => 'WAITING'];
}
