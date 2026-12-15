<?php
declare(strict_types=1);

/**
 * Настройки по уровням: общие, локация, направление.
 * Интеграции хранятся только на локации и не наследуются.
 */

function settings_scope_current(): array
{
    $scope = q('scope', 'global');
    if (!isset(setting_scopes()[$scope])) {
        $scope = 'global';
    }
    $locationId = q_int('loc');
    $directionId = q_int('dir');
    if ($scope === 'location' && $locationId <= 0) {
        $managed = setting_locations_managed();
        $locationId = $managed[0] ?? 0;
    }
    if ($scope === 'direction') {
        if ($directionId <= 0) {
            $managed = setting_directions_managed();
            $directionId = $managed[0] ?? 0;
        }
        if ($directionId > 0 && $locationId <= 0) {
            $stmt = db()->prepare('SELECT location_id FROM directions WHERE id = ?');
            $stmt->execute([$directionId]);
            $locationId = (int)$stmt->fetchColumn();
        }
    }
    return ['scope' => $scope, 'location_id' => $locationId, 'direction_id' => $directionId];
}

function settings_scope_json(string $key, array $ctx): array
{
    if (setting_is_integration($key)) {
        $raw = setting_integration($key, $ctx['location_id']);
    } else {
        $raw = setting_eff($key, $ctx['location_id'], $ctx['direction_id'])['value'];
    }
    if ($raw === null || $raw === '') {
        return [];
    }
    $data = json_decode((string)$raw, true);
    return is_array($data) ? $data : [];
}

function page_settings_scope(): void
{
    require_login();
    $ctx = settings_scope_current();
    if (!setting_can_manage($ctx['scope'], $ctx['location_id'], $ctx['direction_id'])) {
        http_response_code(403);
        view('denied', ['message' => 'Настройки этого уровня вам недоступны.'], 'plain');
        exit;
    }

    $locations = array_values(array_filter(
        db()->query('SELECT * FROM locations ORDER BY sort, id')->fetchAll(),
        static fn(array $l): bool => in_array((int)$l['id'], setting_locations_managed(), true)
    ));
    $directions = [];
    if ($ctx['location_id'] > 0) {
        $stmt = db()->prepare('SELECT id, name FROM directions WHERE location_id = ? ORDER BY sort, id');
        $stmt->execute([$ctx['location_id']]);
        $directions = $stmt->fetchAll();
    }

    $values = [
        'mail'              => settings_scope_json('mail', $ctx),
        'one_c'             => settings_scope_json('one_c', $ctx),
        'payment_providers' => settings_scope_json('payment_providers', $ctx),
        'roistat'           => settings_scope_json('roistat', $ctx),
        'embed'             => settings_scope_json('embed', $ctx),
        'hotel_titles'      => settings_scope_json('hotel_titles', $ctx),
        'notify'            => settings_scope_json('notify', $ctx),
        'b24'               => settings_scope_json('b24', $ctx),
    ];

    $effective = [];
    foreach (['prepay_ttl_minutes', 'cancel_hours', 'price_round'] as $key) {
        $effective[$key] = setting_eff($key, $ctx['location_id'], $ctx['direction_id']);
    }

    $b24Queue = [];
    try {
        $b24Queue = db()->query("SELECT status, COUNT(*) AS c FROM b24_outbox GROUP BY status")
            ->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
    } catch (Throwable $e) {
        // таблица появится после миграции — не ломаем страницу
    }

    view('settings_scope', [
        'ctx'        => $ctx,
        'locations'  => $locations,
        'directions' => $directions,
        'values'     => $values,
        'effective'  => $effective,
        'scopeAll'   => setting_scopes(),
        'b24Queue'   => $b24Queue,
        'dev'        => user_role() === 'DEV' ? settings_dev_state() : null,
        'active'     => 'settings',
    ], 'layout');
}

function settings_scope_target(string $scope, int $locationId, int $directionId): array
{
    if ($scope === 'location') {
        return ['location', $locationId];
    }
    if ($scope === 'direction') {
        return ['direction', $directionId];
    }
    return ['global', 0];
}

function action_settings_scope_save(): void
{
    require_login();
    $scope = post('scope', 'global');
    if (!isset(setting_scopes()[$scope])) {
        $scope = 'global';
    }
    $locationId = post_int('loc');
    $directionId = post_int('dir');
    if (!setting_can_manage($scope, $locationId, $directionId)) {
        http_response_code(403);
        view('denied', ['message' => 'Настройки этого уровня вам недоступны.'], 'plain');
        exit;
    }

    [$targetType, $targetId] = settings_scope_target($scope, $locationId, $directionId);
    $section = post('section');

    $payload = null;
    $key = null;
    if ($section === 'mail') {
        $key = 'mail';
        $prevRaw = setting_value_at($targetType, $targetId, 'mail');
        $prev = json_decode((string)($prevRaw ?? '{}'), true);
        $prev = is_array($prev) ? $prev : [];
        $pass = (string)post('mail_pass');
        if ($pass === '') {
            $pass = (string)($prev['password'] ?? ($prev['pass'] ?? ''));
        }
        $payload = [
            'enabled'    => post('mail_enabled') === '1',
            'host'       => mb_substr(post('mail_host'), 0, 160),
            'port'       => post_int('mail_port', 465),
            'secure'     => in_array(post('mail_secure'), ['ssl', 'tls', 'none'], true) ? post('mail_secure') : 'ssl',
            'username'   => mb_substr(post('mail_user'), 0, 160),
            'password'   => mb_substr($pass, 0, 200),
            'from_email' => mb_substr(post('mail_from'), 0, 160),
            'from_name'  => mb_substr(post('mail_from_name'), 0, 160),
            'admin_email'=> mb_substr(post('mail_admin_email'), 0, 160),
        ];
        if ($payload['from_email'] !== '' && !filter_var($payload['from_email'], FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Адрес отправителя должен быть корректным e-mail.');
            redirect(settings_scope_redirect($scope, $locationId, $directionId));
        }
    } elseif ($section === 'one_c') {
        $key = 'one_c';
        $payload = [
            'enabled' => post('one_c_enabled') === '1',
            'url' => mb_substr(post('one_c_url'), 0, 255),
            'user' => mb_substr(post('one_c_user'), 0, 120),
            'pass' => mb_substr(post('one_c_pass'), 0, 200),
        ];
    } elseif ($section === 'payments') {
        $key = 'payment_providers';
        $payload = [
            'yookassa' => [
                'enabled' => post('enabled_yookassa') === '1',
                'shop_id' => mb_substr(post('shop_id_yookassa'), 0, 80),
                'secret' => mb_substr(post('secret_yookassa'), 0, 200),
            ],
            'sbp' => [
                'enabled' => post('enabled_sbp') === '1',
                'merchant' => mb_substr(post('shop_id_sbp'), 0, 80),
                'secret' => mb_substr(post('secret_sbp'), 0, 200),
            ],
        ];
    } elseif ($section === 'roistat') {
        $key = 'roistat';
        $webhook = mb_substr(post('roistat_webhook'), 0, 255);
        if ($webhook !== '' && !is_public_https_url($webhook)) {
            flash('error', 'Адрес вебхука Roistat должен быть публичным https-адресом.');
            redirect(settings_scope_redirect($scope, $locationId, $directionId));
        }
        $payload = ['webhook' => $webhook, 'counter' => mb_substr(post('roistat_counter'), 0, 60)];
    } elseif ($section === 'embed') {
        $key = 'embed';
        $accent = embed_hex_color(post('embed_accent'));
        $bg = embed_hex_color(post('embed_bg'));
        $ink = embed_hex_color(post('embed_ink'));
        $payload = [
            'enabled' => post('embed_enabled') === '1',
            'title' => mb_substr(post('embed_title'), 0, 120),
            'domains' => mb_substr(post('embed_domains'), 0, 500),
            'accent' => $accent,
            'bg' => $bg,
            'ink' => $ink,
            'transparent' => post('embed_transparent') === '1',
        ];
    } elseif ($section === 'hotel') {
        $key = 'hotel_titles';
        $payload = [
            'name' => mb_substr(post('hotel_name'), 0, 120),
            'tagline' => mb_substr(post('hotel_tagline'), 0, 160),
            'phone' => mb_substr(post('hotel_phone'), 0, 40),
            'email' => mb_substr(post('hotel_email'), 0, 120),
        ];
    } elseif ($section === 'object') {
        $key = 'object_profile';
        // Турналог задаётся только для конкретной локации: на других уровнях
        // поля не показываются, а уже сохранённые значения не затираются.
        $taxEnabled = null;
        $taxRate = null;
        if ($scope === 'location') {
            $taxEnabled = post('tax_enabled') === '1';
            $taxRate = max(0, min(100, post_float('tax_rate')));
        } else {
            $existing = json_decode((string)(setting_value_at($targetType, $targetId, 'object_profile') ?? '{}'), true);
            $existing = is_array($existing) ? $existing : [];
            $taxEnabled = !empty($existing['tax_enabled']);
            $taxRate = max(0, min(100, (float)($existing['tax_rate'] ?? 0)));
        }
        $modes = ['ROOMS' => 1, 'CATEGORIES' => 1];
        $places = ['ROOM' => 1, 'ROOM_BED' => 1, 'APARTMENT' => 1, 'HOUSE' => 1,
            'COTTAGE' => 1, 'BUNGALOW' => 1, 'PLACE' => 1, 'GAZEBO' => 1, 'NONE' => 1];
        $payModes = ['STAGED' => 1, 'FULL' => 1];
        $mode = (string)post('booking_mode');
        $place = (string)post('placement_type');
        $payMode = (string)post('payment_mode');
        $payload = [
            'booking_mode'      => isset($modes[$mode]) ? $mode : 'CATEGORIES',
            'placement_type'    => isset($places[$place]) ? $place : 'ROOM',
            'children_enabled'  => post('children_enabled') === '1',
            'child_age'         => max(0, min(18, post_int('child_age', 5))),
            'checkin_time'      => valid_time(post('checkin_time')) ?? '14:00',
            'checkout_time'     => valid_time(post('checkout_time')) ?? '12:00',
            'currency'          => mb_substr(post('currency') ?: 'RUB', 0, 8),
            'price_decimals'    => max(0, min(2, post_int('price_decimals', 0))),
            'payment_mode'      => isset($payModes[$payMode]) ? $payMode : 'STAGED',
            'tax_enabled'       => $taxEnabled,
            'tax_rate'          => $taxRate,
            'vat_rate'          => max(0, min(100, post_float('vat_rate'))),
            'auto_status_out'   => mb_substr(post('auto_status_out'), 0, 12),
            'calendar_days'     => post('calendar_days') === '1',
        ];
    }

    if ($key !== null && $payload !== null) {
        if (setting_is_integration($key) && $targetType !== 'location') {
            flash('error', 'Интеграции настраиваются на уровне локации.');
            redirect(settings_scope_redirect($scope, $locationId, $directionId));
        }
        setting_set_at($targetType, $targetId, $key, (string)json_encode($payload, JSON_UNESCAPED_UNICODE));
        flash('success', 'Настройки сохранены.');
        redirect(settings_scope_redirect($scope, $locationId, $directionId));
    }

    if ($section === 'rule') {
        $ruleKey = post('rule_key');
        $allowed = ['prepay_ttl_minutes', 'cancel_hours', 'price_round'];
        if (in_array($ruleKey, $allowed, true)) {
            $value = mb_substr(trim(post('rule_value')), 0, 24);
            if ($value === '') {
                setting_unset_at($targetType, $targetId, $ruleKey);
            } else {
                setting_set_at($targetType, $targetId, $ruleKey, $value);
            }
            flash('success', 'Правило сохранено.');
        }
        redirect(settings_scope_redirect($scope, $locationId, $directionId));
    }

    flash('error', 'Неизвестный раздел настроек.');
    redirect(settings_scope_redirect($scope, $locationId, $directionId));
}

function settings_scope_redirect(string $scope, int $locationId, int $directionId): string
{
    $url = '/settings?scope=' . urlencode($scope);
    if ($locationId > 0) {
        $url .= '&loc=' . $locationId;
    }
    if ($directionId > 0) {
        $url .= '&dir=' . $directionId;
    }
    return $url;
}
