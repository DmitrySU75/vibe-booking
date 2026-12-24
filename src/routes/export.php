<?php
declare(strict_types=1);

/**
 * Выгрузка сводных таблиц в Excel: /export/guests.xlsx, /export/bookings.xlsx,
 * /export/rooms.xlsx. Фильтры берутся те же, что у списков в адресе.
 */

const EXPORT_ROW_LIMIT = 50000;

function export_guests(): void
{
    require_perm('booking.view');
    $search = q('q');
    $locationSel = q_int('location', 0) > 0 ? q_int('location') : null;
    $total = guests_count($search, $locationSel);
    $rows = [];
    $offset = 0;
    while ($offset < $total && $offset < EXPORT_ROW_LIMIT) {
        $chunk = guests_search($search, 1000, $locationSel, $offset);
        if (!$chunk) {
            break;
        }
        foreach ($chunk as $guest) {
            $rows[] = [
                (string)($guest['last_name'] ?? ''),
                (string)($guest['first_name'] ?? ''),
                (string)($guest['middle_name'] ?? ''),
                (string)($guest['phone'] ?? ''),
                (string)($guest['email'] ?? ''),
                (string)($guest['country'] ?? ''),
                (string)($guest['note'] ?? ''),
            ];
        }
        $offset += count($chunk);
    }
    xlsx_download(
        'Гости-' . date('Y-m-d') . '.xlsx',
        ['Фамилия', 'Имя', 'Отчество', 'Телефон', 'E-mail', 'Страна', 'Заметка'],
        $rows,
        'Гости'
    );
}

function export_bookings(): void
{
    require_perm('booking.view');
    $hasManualDates = valid_date(q('from')) !== null || valid_date(q('to')) !== null;
    $period = $hasManualDates
        ? ''
        : (in_array(q('period'), ['all', 'today', 'week', 'month'], true) ? q('period') : 'today');
    $filters = [
        'from' => valid_date(q('from')) ?? '',
        'to' => valid_date(q('to')) ?? '',
        'period' => $period,
        'status' => q('status'),
        'q' => q('q'),
        'location' => q_int('location', 0) > 0 ? q_int('location') : null,
        'direction' => q_int('direction', 0) > 0 ? q_int('direction') : null,
        'event' => in_array(q('event'), ['arrival', 'departure', 'stay'], true) ? q('event') : '',
        'sort' => q('sort'),
        'dir' => q('dir') === 'asc' ? 'asc' : 'desc',
        'scope' => scope_directions(q_int('direction', 0) > 0 ? q_int('direction') : null),
    ];
    $total = bookings_count($filters);
    $statuses = (array)($GLOBALS['APP_CONFIG']['booking_statuses'] ?? []);
    $rows = [];
    $offset = 0;
    while ($offset < $total && $offset < EXPORT_ROW_LIMIT) {
        $chunk = bookings_search($filters, 1000, $offset);
        if (!$chunk) {
            break;
        }
        foreach ($chunk as $booking) {
            $rows[] = [
                (string)$booking['code'],
                trim(((string)($booking['last_name'] ?? '') . ' ' . (string)($booking['first_name'] ?? ''))),
                (string)($booking['phone'] ?? ''),
                (string)($booking['room_name'] ?? ''),
                (string)($booking['type_name'] ?? ''),
                (string)$booking['date_in'],
                (string)$booking['date_out'],
                (string)($statuses[(string)$booking['status']] ?? $booking['status']),
                (float)$booking['total'],
                (string)($booking['created_at'] ?? ''),
            ];
        }
        $offset += count($chunk);
    }
    xlsx_download(
        'Брони-' . date('Y-m-d') . '.xlsx',
        ['Код', 'Гость', 'Телефон', 'Номер', 'Категория', 'Заезд', 'Выезд', 'Статус', 'Сумма', 'Создана'],
        $rows,
        'Брони'
    );
}

function export_rooms(): void
{
    require_perm('booking.view');
    $allowed = rooms_scope_direction_ids();
    $locationSel = q_int('location', 0) > 0 ? q_int('location') : null;
    $rooms = rooms_all(false, $locationSel);
    if ($allowed !== null) {
        $rooms = array_values(array_filter($rooms, static fn(array $room): bool =>
            in_array((int)($room['direction_id'] ?? 0), $allowed, true)));
    }
    $rows = [];
    foreach ($rooms as $room) {
        $rows[] = [
            (string)($room['name'] ?? ''),
            (string)($room['type_name'] ?? ''),
            (string)($room['floor'] ?? ''),
            (string)($room['direction_name'] ?? ''),
            (string)($room['status'] ?? ''),
        ];
    }
    xlsx_download(
        'Номера-' . date('Y-m-d') . '.xlsx',
        ['Номер', 'Категория', 'Этаж', 'Направление', 'Статус'],
        $rows,
        'Номера'
    );
}
