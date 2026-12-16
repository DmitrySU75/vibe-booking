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
            // Успешная оплата переводит бронь в статус из настроек платёжного модуля.
            if ($booking && !in_array((string)$booking['status'], ['CHECKIN', 'CHECKOUT', 'CANCELLED', 'NOSHOW'], true)) {
                $newStatus = payment_status_after_pay();
                if ((string)$booking['status'] !== $newStatus) {
                    db()->prepare('UPDATE bookings SET status = ? WHERE id = ?')
                        ->execute([$newStatus, (int)$intent['booking_id']]);
                    booking_log((int)$intent['booking_id'], 'Платёжная система', 'status', [
                        'status' => $newStatus,
                        'reason' => 'paid_online',
                    ]);
                }
            }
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

/**
 * Настройки платёжного модуля (аналог раздела «Платежный модуль» LitePMS).
 * Хранятся одной строкой настроек, значений по умолчанию достаточно для старта.
 */
function payment_module_config(): array
{
    $raw = json_decode((string)setting_get('payment_module', '{}'), true);
    $data = is_array($raw) ? $raw : [];
    return [
        'enabled'        => (bool)($data['enabled'] ?? false),
        'methods'        => array_values(array_intersect(
            (array)($data['methods'] ?? ['onsite', 'card', 'sbp', 'requisites']),
            ['onsite', 'card', 'sbp', 'requisites']
        )),
        'onsite_days'    => (int)($data['onsite_days'] ?? 0),
        'prepay_mode'    => (string)($data['prepay_mode'] ?? 'FULL'),
        'prepay_value'   => (float)($data['prepay_value'] ?? 0),
        'status_after'   => (string)($data['status_after'] ?? 'CONFIRMED'),
        'unpaid_days'    => (int)($data['unpaid_days'] ?? 0),
        'unpaid_status'  => (string)($data['unpaid_status'] ?? 'CANCELLED'),
        'remind'         => (bool)($data['remind'] ?? false),
        'message'        => (string)($data['message'] ?? ''),
    ];
}

function payment_module_save(array $data): void
{
    $methods = array_values(array_intersect(
        array_map('strval', (array)($data['methods'] ?? [])),
        ['onsite', 'card', 'sbp', 'requisites']
    ));
    $statuses = ['PENDING', 'CONFIRMED', 'CHECKIN'];
    $after = in_array((string)($data['status_after'] ?? ''), $statuses, true) ? (string)$data['status_after'] : 'CONFIRMED';
    $unpaidStatus = in_array((string)($data['unpaid_status'] ?? ''), ['CANCELLED', 'NOSHOW', 'PENDING'], true)
        ? (string)$data['unpaid_status'] : 'CANCELLED';
    setting_set('payment_module', (string)json_encode([
        'enabled'       => !empty($data['enabled']),
        'methods'       => $methods ?: ['onsite'],
        'onsite_days'   => max(0, min(365, (int)($data['onsite_days'] ?? 0))),
        'prepay_mode'   => in_array((string)($data['prepay_mode'] ?? ''), ['FULL', 'FIRST_NIGHT', 'FIXED', 'PERCENT'], true)
            ? (string)$data['prepay_mode'] : 'FULL',
        'prepay_value'  => max(0, (float)($data['prepay_value'] ?? 0)),
        'status_after'  => $after,
        'unpaid_days'   => max(0, min(365, (int)($data['unpaid_days'] ?? 0))),
        'unpaid_status' => $unpaidStatus,
        'remind'        => !empty($data['remind']),
        'message'       => mb_substr((string)($data['message'] ?? ''), 0, 1000),
    ], JSON_UNESCAPED_UNICODE));
    setting_forget('payment_module');
}

/** Справочник вариантов оплаты: название, описание, инструкция, доля предоплаты. */
function payment_options_all(bool $onlyActive = false): array
{
    $sql = 'SELECT * FROM payment_options' . ($onlyActive ? ' WHERE active = 1' : '') . ' ORDER BY sort, id';
    return db()->query($sql)->fetchAll();
}

function payment_option_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM payment_options WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function payment_option_save(int $id, array $data): int
{
    $name = mb_substr(trim((string)($data['name'] ?? '')), 0, 120);
    if ($name === '') {
        throw new InvalidArgumentException('Укажите название варианта оплаты.');
    }
    $mode = in_array((string)($data['pay_mode'] ?? ''), ['FULL', 'FIRST_NIGHT', 'FIXED', 'PERCENT'], true)
        ? (string)$data['pay_mode'] : 'FULL';
    $percent = max(0, min(100, (float)($data['percent'] ?? 0)));
    if ($mode === 'PERCENT' && $percent <= 0) {
        $percent = 30;
    }
    $params = [
        $name,
        mb_substr(trim((string)($data['description'] ?? '')), 0, 500),
        mb_substr((string)($data['instruction'] ?? ''), 0, 4000),
        $mode,
        max(0, (float)($data['fixed_amount'] ?? 0)),
        $percent,
        !empty($data['active']) ? 1 : 0,
        (int)($data['sort'] ?? 100),
    ];
    if ($id > 0) {
        $params[] = $id;
        db()->prepare('UPDATE payment_options SET name=?, description=?, instruction=?, pay_mode=?,
            fixed_amount=?, percent=?, active=?, sort=? WHERE id=?')->execute($params);
        return $id;
    }
    db()->prepare('INSERT INTO payment_options (name, description, instruction, pay_mode, fixed_amount,
        percent, active, sort) VALUES (?,?,?,?,?,?,?,?)')->execute($params);
    return (int)db()->lastInsertId();
}

function payment_option_delete(int $id): void
{
    db()->prepare('DELETE FROM payment_options WHERE id = ?')->execute([$id]);
}

/**
 * Сколько гость платит сразу по выбранному варианту.
 * FIRST_NIGHT — стоимость первых суток (ночь считается по сумме брони).
 */
function payment_option_amount(array $option, float $total, ?float $nightPrice = null): float
{
    $mode = (string)($option['pay_mode'] ?? 'FULL');
    if ($mode === 'FIXED') {
        return min($total, max(0, (float)($option['fixed_amount'] ?? 0)));
    }
    if ($mode === 'PERCENT') {
        return round($total * max(0, min(100, (float)($option['percent'] ?? 0))) / 100, 2);
    }
    if ($mode === 'FIRST_NIGHT' && $nightPrice !== null && $nightPrice > 0) {
        return min($total, round($nightPrice, 2));
    }
    return $total;
}

/** Общая доля предоплаты из настроек модуля, если вариант не выбран. */
function payment_module_amount(float $total, ?float $nightPrice = null): float
{
    $cfg = payment_module_config();
    $option = [
        'pay_mode'     => $cfg['prepay_mode'],
        'fixed_amount' => $cfg['prepay_value'],
        'percent'      => $cfg['prepay_value'],
    ];
    return payment_option_amount($option, $total, $nightPrice);
}

/** Статус брони, который ставится после успешной онлайн-оплаты. */
function payment_status_after_pay(): string
{
    $cfg = payment_module_config();
    return in_array($cfg['status_after'], ['PENDING', 'CONFIRMED', 'CHECKIN'], true) ? $cfg['status_after'] : 'CONFIRMED';
}

/**
 * Отмена неоплаченных броней через N дней, как в настройках платёжного модуля.
 * Вызывается при открытии сводки и списка броней; повторный вызов безопасен.
 */
function payment_expire_unpaid(): int
{
    $cfg = payment_module_config();
    $days = (int)$cfg['unpaid_days'];
    if ($days <= 0) {
        return 0;
    }
    $limit = date('Y-m-d H:i:s', strtotime('-' . $days . ' days'));
    $stmt = db()->prepare("SELECT id FROM bookings
        WHERE status IN ('PENDING', 'CONFIRMED') AND prepaid <= 0 AND created_at <= ?");
    $stmt->execute([$limit]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    if (!$ids) {
        return 0;
    }
    $upd = db()->prepare('UPDATE bookings SET status = ? WHERE id = ?');
    foreach ($ids as $id) {
        $upd->execute([$cfg['unpaid_status'], $id]);
        booking_log($id, 'Система', 'unpaid_expired', ['days' => $days, 'status' => $cfg['unpaid_status']]);
    }
    return count($ids);
}

/** Подпись доли оплаты варианта: «вся сумма», «первые сутки», «30%», «1 500 ₽». */
function payment_option_label(array $option): string
{
    $mode = (string)($option['pay_mode'] ?? 'FULL');
    if ($mode === 'FIRST_NIGHT') {
        return 'стоимость первых суток';
    }
    if ($mode === 'FIXED') {
        return money((float)($option['fixed_amount'] ?? 0));
    }
    if ($mode === 'PERCENT') {
        return rtrim(rtrim(number_format((float)($option['percent'] ?? 0), 1, '.', ''), '0'), '.') . '%';
    }
    return 'вся сумма';
}
