<?php
declare(strict_types=1);

/**
 * Встраиваемый блок бронирования для сторонних сайтов.
 *
 * Работает без cookie: CSRF-токен подписан сервером, метка Roistat приходит
 * от скрипта клиента параметром rv или через postMessage.
 */

function embed_secret(): string
{
    $secret = (string)setting_get('embed_secret', '');
    if ($secret === '') {
        $secret = bin2hex(random_bytes(32));
        setting_set('embed_secret', $secret);
    }
    return $secret;
}

function embed_token(): string
{
    $ts = time();
    return $ts . '.' . hash_hmac('sha256', (string)$ts, embed_secret());
}

function embed_token_valid(string $token): bool
{
    if (!preg_match('/^(\d{9,12})\.([a-f0-9]{64})$/', $token, $m)) {
        return false;
    }
    if (abs(time() - (int)$m[1]) > 7200) {
        return false;
    }
    return hash_equals(hash_hmac('sha256', $m[1], embed_secret()), $m[2]);
}

/**
 * Разрешённые домены клиента для встраивания: пусто — встраивание выключено.
 */
function embed_domains(): array
{
    $raw = (string)setting_get('embed', '{}');
    $config = json_decode($raw, true);
    if (!is_array($config) || empty($config['enabled'])) {
        return [];
    }
    $list = [];
    foreach (preg_split('/[\r\n,]+/', (string)($config['domains'] ?? '')) ?: [] as $line) {
        $line = strtolower(trim($line));
        $line = preg_replace('#^https?://#', '', $line) ?? '';
        $line = rtrim($line, '/');
        if ($line !== '' && preg_match('/^[a-z0-9\.\-]+(:\d+)?$/', $line)) {
            $list[] = $line;
        }
    }
    return array_values(array_unique($list));
}

function embed_frame_ancestors(): string
{
    $parts = ["'self'"];
    foreach (embed_domains() as $domain) {
        $parts[] = 'https://' . $domain;
        $parts[] = 'http://' . $domain;
    }
    return implode(' ', $parts);
}

function embed_visit(): string
{
    $rv = $_POST['rv'] ?? ($_GET['rv'] ?? '');
    if (!is_string($rv)) {
        return '';
    }
    $rv = preg_replace('/[^A-Za-z0-9_\-\.]/', '', $rv) ?? '';
    return mb_substr($rv, 0, 64);
}

function embed_hex_color(string $value): string
{
    $value = trim($value);
    return preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $value) ? $value : '';
}

/**
 * Тема виджета под стиль сайта: настройки локации (embed.theme) +
 * необязательные переопределения в URL (accent, bg, ink, transparent).
 */
function embed_theme(int $locationId = 0): array
{
    $theme = ['accent' => '#b9522b', 'bg' => '#fffdf8', 'ink' => '#1b1917', 'transparent' => false];
    $saved = null;
    if ($locationId > 0 && function_exists('setting_value_at')) {
        $saved = setting_value_at('location', $locationId, 'embed');
    }
    if ($saved === null || $saved === '') {
        $saved = (string)setting_get('embed', '');
    }
    $cfg = json_decode((string)$saved, true);
    if (is_array($cfg)) {
        foreach (['accent', 'bg', 'ink'] as $k) {
            $c = embed_hex_color((string)($cfg[$k] ?? ''));
            if ($c !== '') {
                $theme[$k] = $c;
            }
        }
        $theme['transparent'] = !empty($cfg['transparent']);
    }
    foreach (['accent', 'bg', 'ink'] as $k) {
        $c = embed_hex_color((string)($_REQUEST[$k] ?? ''));
        if ($c !== '') {
            $theme[$k] = $c;
        }
    }
    if (isset($_REQUEST['transparent'])) {
        $theme['transparent'] = in_array((string)$_REQUEST['transparent'], ['1', 'true', 'yes'], true);
    }
    return $theme;
}

/** Скрытые поля, сохраняющие тему и локацию при переходах внутри виджета. */
function embed_theme_fields(int $locationId = 0): string
{
    $out = '';
    if ($locationId > 0) {
        $out .= '<input type="hidden" name="location" value="' . $locationId . '">';
    }
    foreach (['accent', 'bg', 'ink', 'transparent'] as $k) {
        $v = (string)($_REQUEST[$k] ?? '');
        if ($v !== '') {
            $out .= '<input type="hidden" name="' . $k . '" value="' . e($v) . '">';
        }
    }
    return $out;
}

function embed_shell(string $title, string $body, string $extraScript = '', ?array $theme = null, int $locationId = 0): void
{
    $hotel = hotel_info();
    $theme = $theme ?? embed_theme($locationId);
    $accent = embed_hex_color((string)$theme['accent']) ?: '#b9522b';
    $bg = !empty($theme['transparent']) ? 'transparent' : (embed_hex_color((string)$theme['bg']) ?: '#fffdf8');
    $ink = embed_hex_color((string)$theme['ink']) ?: '#1b1917';
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?></title>
<base target="_blank">
<style>
:root{--paper:<?= e($bg) ?>;--ink:<?= e($ink) ?>;--soft:#4a4540;--mute:#8a8279;--line:rgba(127,127,127,.22);--clay:<?= e($accent) ?>;--sage:#5f7355}
*{box-sizing:border-box}
html{background:transparent}
body{margin:0;background:var(--paper);color:var(--ink);font:15px/1.5 "Segoe UI",Arial,sans-serif}
.wrap{padding:14px}
h1{font:600 20px/1.2 "Palatino Linotype",Palatino,Georgia,serif;margin:0 0 4px}
.muted{color:var(--mute);font-size:12.5px}
.row{display:grid;grid-template-columns:1fr 1fr;gap:10px}
label{display:block;font-size:12.5px;color:var(--soft);margin-bottom:10px}
input,select{display:block;width:100%;margin-top:4px;padding:9px 10px;border:1px solid rgba(127,127,127,.35);border-radius:7px;font:14px "Segoe UI",Arial,sans-serif;background:#fff;color:#1b1917}
.btn{display:block;width:100%;background:var(--ink);color:#fff;border:0;border-radius:7px;padding:11px 16px;font:14px "Segoe UI",Arial,sans-serif;cursor:pointer}
.btn:hover{opacity:.92}
.card{border:1px solid var(--line);border-radius:10px;padding:12px 14px;margin-bottom:10px}
.card h3{font:600 15px/1.3 "Palatino Linotype",Palatino,Georgia,serif;margin:0 0 4px}
.price{font-family:ui-monospace,Consolas,monospace;font-weight:600}
.flash{border-radius:8px;padding:9px 12px;margin-bottom:10px;font-size:13px;background:#f7e4e0;color:#7d2618}
.flash.ok{background:#e3eade;color:#34452c}
.amenity-badges{display:flex;flex-wrap:wrap;gap:5px;margin:4px 0 6px}
.amenity-badge{display:inline-flex;align-items:center;gap:4px;padding:2px 7px;border-radius:6px;background:rgba(127,127,127,.09);font-size:12px;line-height:1.4;color:var(--ink)}
.amenity-ico{width:15px;height:15px;flex-shrink:0}
</style>
</head>
<body>
<div class="wrap">
    <h1><?= e($hotel['name']) ?></h1>
    <p class="muted">Прямое бронирование</p>
    <?= $body ?>
</div>
<script>
(function () {
    function sendHeight() {
        var h = Math.ceil(document.body.getBoundingClientRect().height);
        if (window.parent && window.parent !== window) {
            window.parent.postMessage({ type: 'avs:height', height: h }, '*');
        }
    }
    window.addEventListener('load', sendHeight);
    window.addEventListener('resize', sendHeight);
    if (window.ResizeObserver) {
        new ResizeObserver(sendHeight).observe(document.body);
    }
    setTimeout(sendHeight, 200);
})();
</script>
<?= $extraScript ?>
</body>
</html>
    <?php
}

function page_embed_book(): void
{
    if (!embed_domains()) {
        embed_shell('Бронирование недоступно',
            '<div class="flash">Встраивание выключено администратором отеля.</div>');
        return;
    }

    $roomId = q_int('room');
    if ($roomId > 0) {
        embed_room_page($roomId);
        return;
    }

    $dateIn = valid_date(q('in')) ?? date('Y-m-d');
    $dateOut = valid_date(q('out')) ?? date('Y-m-d', strtotime($dateIn . ' +2 days'));
    $guests = max(1, min(8, q_int('guests', 2)));
    $rv = embed_visit();
    $searched = q('in') !== '' && q('out') !== '';
    // Локация модуля: домен сайта, затем ?location= / ?object= (старые ссылки).
    $locationId = public_location_id() ?: q_int('location') ?: q_int('object');
    $theme = embed_theme($locationId);

    $typeFilter = q_int('type');
    $types = $searched ? channel_available_room_types($dateIn, $dateOut, $guests, $locationId) : [];
    if ($typeFilter > 0) {
        $types = array_values(array_filter($types, static fn(array $t): bool => (int)$t['room_type_id'] === $typeFilter));
    }
    if ($locationId > 0 && $types) {
        $objLoc = [];
        foreach (objects_all() as $o) {
            $objLoc[(int)$o['id']] = (int)($o['location_id'] ?? 0);
        }
        $types = array_values(array_filter($types, static function (array $t) use ($objLoc, $locationId): bool {
            $row = room_type_get((int)$t['room_type_id']);
            return $row !== null && ($objLoc[(int)$row['object_id']] ?? 0) === $locationId;
        }));
    }
    $nights = max(1, nights_between($dateIn, $dateOut));

    $body = '';
    if (!empty($flash)) {
        $body .= $flash;
    }

    $body .= '<form method="get" action="/embed/book" class="card" id="room-check">'
        . '<div class="row">'
        . '<label>Заезд<input type="date" name="in" value="' . e($dateIn) . '" required></label>'
        . '<label>Выезд<input type="date" name="out" value="' . e($dateOut) . '" required></label>'
        . '</div>'
        . '<label>Гостей<select name="guests">';
    for ($i = 1; $i <= 8; $i++) {
        $body .= '<option value="' . $i . '"' . ($guests === $i ? ' selected' : '') . '>' . $i . '</option>';
    }
    $body .= '</select></label>'
        . '<input type="hidden" name="rv" value="' . e($rv) . '">'
        . embed_theme_fields($locationId)
        . '<button class="btn" type="submit">Показать свободные номера</button>'
        . '</form>';

    if ($searched && !$types) {
        $body .= '<div class="flash">На выбранные даты свободных номеров нет.</div>';
    }

    foreach ($types as $type) {
        $typeId = (int)$type['room_type_id'];
        $row = room_type_get($typeId);
        $body .= '<form method="post" action="/embed/book" class="card">'
            . '<input type="hidden" name="token" value="' . e(embed_token()) . '">'
            . '<input type="hidden" name="rv" value="' . e($rv) . '">'
            . '<input type="hidden" name="room_type_id" value="' . $typeId . '">'
            . '<input type="hidden" name="date_in" value="' . e($dateIn) . '">'
            . '<input type="hidden" name="date_out" value="' . e($dateOut) . '">'
            . '<input type="hidden" name="guests" value="' . $guests . '">'
            . embed_theme_fields($locationId)
            . '<h3>' . e((string)$type['name']) . '</h3>'
            . amenities_badges_html(amenities_for_type($typeId))
            . '<p class="muted">Свободно: ' . (int)$type['free_rooms'] . ' · мест: ' . e((string)($type['capacity_label'] ?? (int)$type['capacity'])) . '</p>'
            . ((float)($row['extra_price'] ?? 0) > 0
                ? '<p class="muted">Доп. место: ' . e(money((float)$row['extra_price'])) . '/сутки</p>'
                : '')
            . '<p><span class="price">' . e(money(round((float)$type['price_total'] + (float)stay_extra($row ?: [], $guests, $nights)['amount'], 2))) . '</span>'
            . ' <span class="muted">за ' . $nights . ' ноч.</span></p>'
            . '<label>Имя<input name="name" required maxlength="120" autocomplete="name"></label>'
            . '<label>Телефон<input name="phone" required maxlength="32" autocomplete="tel"></label>'
            . '<label>E-mail<input type="email" name="email" required maxlength="120" autocomplete="email"></label>'
            . implode('', array_map(
                static fn(int $i): string => '<label>ФИО гостя ' . $i . '<input name="guest_name[]" required maxlength="160"></label>',
                range(1, max(1, (int)$guests))
            ))
            . '<button class="btn" type="submit">Забронировать</button>'
            . '</form>';
    }

    embed_shell('Бронирование', $body, '', $theme, $locationId);
}

/**
 * Карточка одного номера: даты, время заезда/выезда, гости и бронь именно этого номера.
 */
function embed_room_page(int $roomId): void
{
    $room = room_get($roomId);
    if (!$room || (string)$room['status'] !== 'ACTIVE') {
        embed_shell('Номер недоступен',
            '<div class="flash">Этот номер сейчас не принимает брони.</div>');
        return;
    }

    $dateIn = valid_date(q('in')) ?? date('Y-m-d');
    $dateOut = valid_date(q('out')) ?? date('Y-m-d', strtotime($dateIn . ' +2 days'));
    $places = room_type_places($room);
    $guests = max(1, min($places['guests'], q_int('guests', 2)));
    $rv = embed_visit();
    $isHourly = (int)$room['hourly_enabled'] === 1;
    $type = room_type_get((int)$room['room_type_id']) ?? [];
    $maxGuests = $places['guests'];
    $objRow = !empty($type['object_id']) ? object_get((int)$type['object_id']) : null;
    $locationId = (int)($objRow['location_id'] ?? 0);
    // Сайт показывает только свои объекты: чужой номер по прямой ссылке не откроется.
    $siteLocation = public_location_id();
    if ($siteLocation > 0 && $siteLocation !== $locationId) {
        embed_shell('Номер недоступен',
            '<div class="flash">Этот номер не относится к этому сайту.</div>');
        return;
    }
    $theme = embed_theme($locationId);

    if ($isHourly) {
        $timeFrom = valid_time(q('from')) ?? (string)$room['hourly_from'];
        $timeTo = valid_time(q('to')) ?? min_to_time(min(23 * 60 + 59, time_to_min((string)$room['hourly_from']) + max(30, ((int)$room['hourly_block_hours']) * 60)));
        $free = !hourly_conflicts($roomId, $dateIn, $timeFrom, $timeTo) && hourly_allowed_on($room, $dateIn);
        $price = hourly_price($room, $timeFrom, $timeTo);
    } else {
        $timeFrom = valid_time(q('from')) ?? '14:00';
        $timeTo = valid_time(q('to')) ?? '12:00';
        $free = room_is_free($roomId, $dateIn, $dateOut);
        $price = stay_total((int)$room['room_type_id'], $dateIn, $dateOut);
    }

    $body = '<div class="card">'
        . '<h3>' . e((string)$room['name']) . ' · ' . e((string)($type['name'] ?? '')) . '</h3>'
        . amenities_badges_html(amenities_for_type((int)$room['room_type_id']))
        . '<p class="muted">До ' . $maxGuests . ' гостей'
        . ($isHourly ? ' · окно ' . e((string)$room['hourly_from']) . '–' . e((string)$room['hourly_to']) : '')
        . '</p>'
        . '</div>';

    // Доп. места: цена фиксированная, из карточки категории, и не зависит от тарифов.
    $nightsStay = $isHourly ? 0 : max(1, nights_between($dateIn, $dateOut));
    $extraQuote = stay_extra($type ?: [], $guests, $nightsStay);
    $stayPrice = $isHourly ? $price : (float)$price;
    $priceAll = round($stayPrice + (float)$extraQuote['amount'], 2);

    $body .= '<form method="get" action="/embed/book" class="card">'
        . '<input type="hidden" name="room" value="' . $roomId . '">'
        . '<input type="hidden" name="rv" value="' . e($rv) . '">'
        . embed_theme_fields($locationId)
        . '<div class="row">'
        . '<label>' . ($isHourly ? 'Дата' : 'Заезд') . '<input type="date" name="in" value="' . e($dateIn) . '" required></label>'
        . ($isHourly ? '<label>Гостей<select name="guests">' : '<label>Выезд<input type="date" name="out" value="' . e($dateOut) . '" required></label>')
        . ($isHourly ? embed_guest_options($guests, $maxGuests) . '</select></label>' : '')
        . '</div>'
        . ($isHourly ? '' : '<label>Гостей<select name="guests">' . embed_guest_options($guests, $maxGuests) . '</select></label>')
        . '<div class="row">'
        . '<label>Время заезда<input type="time" name="from" value="' . e($timeFrom) . '"></label>'
        . '<label>Время выезда<input type="time" name="to" value="' . e($timeTo) . '"></label>'
        . '</div>'
        . '<p class="small ' . ($free ? 'st-CONFIRMED' : 'st-CANCELLED') . '" id="room-status">'
        . ($free ? 'Свободно на выбранный интервал' : ($isHourly ? 'Это время занято' : 'Номер занят на выбранные даты'))
        . '</p>'
        . '<button class="btn" type="submit">Проверить</button>'
        . '</form>';

    if (!$free) {
        $body .= '<div class="flash">' . ($isHourly ? 'Это время занято.' : 'Номер занят на выбранные даты.') . '</div>';
    }

    $body .= '<form method="post" action="/embed/book" class="card">'
        . '<input type="hidden" name="token" value="' . e(embed_token()) . '">'
        . '<input type="hidden" name="rv" value="' . e($rv) . '">'
        . '<input type="hidden" name="room_id" value="' . $roomId . '">'
        . '<input type="hidden" name="kind" value="' . ($isHourly ? 'HOUR' : 'NIGHT') . '">'
        . '<input type="hidden" name="date_in" value="' . e($dateIn) . '">'
        . '<input type="hidden" name="date_out" value="' . e($dateOut) . '">'
        . '<input type="hidden" name="time_from" value="' . e($timeFrom) . '">'
        . '<input type="hidden" name="time_to" value="' . e($timeTo) . '">'
        . '<input type="hidden" name="guests" value="' . $guests . '">'
        . embed_theme_fields($locationId)
        . '<p class="muted">' . e(dd($dateIn))
        . ($isHourly ? ', ' . e($timeFrom) . '–' . e($timeTo) : ' → ' . e(dd($dateOut)) . ' · заезд с ' . e($timeFrom) . ', выезд до ' . e($timeTo))
        . '</p>'
        . '<p><span class="price">' . e(money($priceAll)) . '</span>'
        . ($isHourly ? '' : ' <span class="muted">за ' . $nightsStay . ' ноч.</span>') . '</p>'
        . ((int)$extraQuote['count'] > 0
            ? '<p class="muted">В т.ч. доп. места: ' . (int)$extraQuote['count'] . ' × ' . e(money((float)$extraQuote['price']))
                . ' × ' . $nightsStay . ' = ' . e(money((float)$extraQuote['amount'])) . '</p>'
            : '')
        . '<label>Имя<input name="name" required maxlength="120" autocomplete="name"></label>'
        . '<label>Телефон<input name="phone" required maxlength="32" autocomplete="tel"></label>'
        . '<label>E-mail<input type="email" name="email" required maxlength="120" autocomplete="email"></label>'
        . implode('', array_map(
            static fn(int $i): string => '<label>ФИО гостя ' . $i . '<input name="guest_name[]" required maxlength="160"></label>',
            range(1, max(1, (int)$guests))
        ))
        . '<button class="btn" type="submit">Забронировать этот номер</button>'
        . '</form>';

    // Занятость пересчитывается сама, как только гость меняет дату или время.
    $autoCheck = '<script>(function(){var f=document.getElementById("room-check");if(!f){return;}'
        . 'f.querySelectorAll("input[type=date],input[type=time],select[name=guests]").forEach(function(el){'
        . 'el.addEventListener("change",function(){f.submit();});});})();</script>';
    embed_shell('Бронирование номера ' . (string)$room['name'], $body, $autoCheck, $theme, $locationId);
}

function embed_guest_options(int $selected, int $max): string
{
    $out = '';
    for ($i = 1; $i <= max(1, $max); $i++) {
        $out .= '<option value="' . $i . '"' . ($selected === $i ? ' selected' : '') . '>' . $i . '</option>';
    }
    return $out;
}

function embed_book_submit(): void
{
    $token = (string)($_POST['token'] ?? '');
    if (!embed_token_valid($token)) {
        embed_shell('Сессия истекла',
            '<div class="flash">Форма устарела. Обновите страницу и попробуйте снова.</div>');
        return;
    }

    if (throttle_hit('embed-booking', 8, 900)) {
        embed_shell('Слишком много заявок',
            '<div class="flash">Слишком много заявок с этого адреса. Позвоните в отель.</div>');
        return;
    }

    $dateIn = valid_date(post('date_in'));
    $dateOut = valid_date(post('date_out'));
    $typeId = post_int('room_type_id');
    $roomId = post_int('room_id');
    $kind = post('kind') === 'HOUR' ? 'HOUR' : 'NIGHT';
    $timeFrom = post('time_from');
    $timeTo = post('time_to');
    $guests = max(1, min(8, post_int('guests', 1)));
    $name = mb_substr(post('name'), 0, 120);
    $phone = mb_substr(post('phone'), 0, 32);
    $email = mb_substr(post('email'), 0, 120);
    $rv = embed_visit();
    // ФИО каждого гостя: ребёнок — такое же полноценное место.
    $guestNames = array_values(array_filter(array_map(
        static fn($v): string => mb_substr(trim((string)$v), 0, 160),
        (array)($_POST['guest_name'] ?? [])
    ), static fn(string $v): bool => $v !== ''));

    if (!$dateIn || $name === '' || $phone === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        embed_shell('Проверьте данные',
            '<div class="flash">Заполните даты, имя, телефон и корректный e-mail — на него придёт подтверждение.</div>');
        return;
    }
    if (count($guestNames) < $guests) {
        embed_shell('Проверьте данные',
            '<div class="flash">Укажите ФИО каждого гостя — для ' . $guests . ' гостей нужно ' . $guests . ' имён.</div>');
        return;
    }

    if ($kind === 'HOUR') {
        // Почасовая бронь живёт в пределах выбранной даты.
        $dateOut = date('Y-m-d', strtotime($dateIn . ' +1 day'));
        $roomId = $roomId > 0 ? $roomId : 0;
    } elseif (!$dateOut || $dateOut <= $dateIn) {
        embed_shell('Проверьте даты',
            '<div class="flash">Дата выезда должна быть позже даты заезда.</div>');
        return;
    }

    if ($roomId > 0) {
        $room = room_get($roomId);
        if (!$room || (string)$room['status'] !== 'ACTIVE') {
            embed_shell('Номер недоступен', '<div class="flash">Этот номер сейчас не принимает брони.</div>');
            return;
        }
        $busy = $kind === 'HOUR'
            ? hourly_conflicts($roomId, $dateIn, $timeFrom, $timeTo)
            : !room_is_free($roomId, $dateIn, $dateOut);
        if ($busy) {
            embed_shell('Номер занят', '<div class="flash">Этот номер уже занят на выбранное время.</div>');
            return;
        }
        $roomIds = [$roomId];
    } else {
        if ($typeId <= 0) {
            embed_shell('Проверьте данные', '<div class="flash">Выберите категорию.</div>');
            return;
        }
        $free = free_rooms_for_type($typeId, $dateIn, $dateOut);
        if (!$free) {
            embed_shell('Номер занят',
                '<div class="flash">Категория занята на эти даты. Выберите другие даты.</div>');
            return;
        }
        $roomIds = [(int)$free[0]['id']];
    }

    $parts = preg_split('/\s+/u', trim($name)) ?: [];
    $guestId = guest_save(null, [
        'last_name'  => $parts[0] ?? $name,
        'first_name' => $parts[1] ?? '',
        'phone'      => $phone,
        'email'      => $email,
        'note'       => 'Встроенный блок на сайте партнёра',
    ]);

    $channelId = null;
    $stmt = db()->prepare("SELECT id FROM channels WHERE code = 'SITE' LIMIT 1");
    $stmt->execute();
    $channelId = (int)$stmt->fetchColumn() ?: null;

    $result = booking_create([
        'room_id'    => $roomIds[0],
        'date_in'    => $dateIn,
        'date_out'   => $dateOut,
        'kind'       => $kind,
        'time_from'  => $timeFrom,
        'time_to'    => $timeTo,
        'adults'     => $guests,
        'guest_names' => array_slice($guestNames, 0, max(1, $guests)),
        'guest_id'   => $guestId,
        'status'     => 'PENDING',
        'source'     => 'SITE',
        'channel_id' => $channelId,
        'roistat_visit' => $rv,
        'comment'    => 'Заявка из встроенного блока',
        'created_by' => 'Встроенный блок',
    ]);

    if (!$result['ok']) {
        embed_shell('Не удалось забронировать',
            '<div class="flash">' . e($result['error']) . '</div>');
        return;
    }

    $booking = booking_get((int)$result['id']);
    notify_event('booking_created', (int)$result['id']);
    one_c_push('booking_created', $booking);
    $notify = '<script>(function(){try{window.parent.postMessage({type:"avs:booking",'
        . 'code:' . json_encode((string)$result['code']) . ','
        . 'sum:' . json_encode((float)($booking['total'] ?? 0)) . ','
        . 'visit:' . json_encode($rv) . '},"*");}catch(e){}})();</script>';

    embed_shell('Заявка принята',
        '<div class="flash ok">Заявка принята. Мы свяжемся для подтверждения.</div>'
        . '<div class="card"><h3>Бронь ' . e((string)$result['code']) . '</h3>'
        . '<p class="muted">' . e(dd((string)$booking['date_in'])) . ' → ' . e(dd((string)$booking['date_out'])) . '</p>'
        . '<p><span class="price">' . e(money((float)($booking['total'] ?? 0))) . '</span></p></div>',
        $notify);
}
