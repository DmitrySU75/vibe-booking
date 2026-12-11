<?php
declare(strict_types=1);

/**
 * Проверки чистой логики интеграции с Битрикс24 без сети.
 * Запуск: php bin/test_b24_crm.php
 */

$config = require __DIR__ . '/../src/config.php';
$GLOBALS['APP_CONFIG'] = $config;
date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/b24_crm.php';

$fail = 0;
function check(string $title, bool $ok): void
{
    global $fail;
    echo ($ok ? '  ok   ' : '  FAIL '), $title, PHP_EOL;
    if (!$ok) {
        $fail++;
    }
}

echo "Стадии сделки для статусов брони", PHP_EOL;
check('Новая → NEW', b24_stage_for_status('PENDING', 'deal') === 'NEW');
check('Ожидает оплаты → NEW', b24_stage_for_status('AWAITING', 'deal') === 'NEW');
check('Подтверждена → EXECUTING', b24_stage_for_status('CONFIRMED', 'deal') === 'EXECUTING');
check('Заселён → FINAL_INVOICE', b24_stage_for_status('CHECKIN', 'deal') === 'FINAL_INVOICE');
check('Выехал → WON', b24_stage_for_status('CHECKOUT', 'deal') === 'WON');
check('Отменена → LOSE', b24_stage_for_status('CANCELLED', 'deal') === 'LOSE');
check('Не заехал → LOSE', b24_stage_for_status('NOSHOW', 'deal') === 'LOSE');

echo "Стадии лида", PHP_EOL;
check('Новая → NEW', b24_stage_for_status('PENDING', 'lead') === 'NEW');
check('Подтверждена → IN_PROCESS', b24_stage_for_status('CONFIRMED', 'lead') === 'IN_PROCESS');
check('Выехал → CONVERTED', b24_stage_for_status('CHECKOUT', 'lead') === 'CONVERTED');
check('Отменена → JUNK', b24_stage_for_status('CANCELLED', 'lead') === 'JUNK');

echo "Обратная карта: стадия → статус брони", PHP_EOL;
check('WON → Выехал', b24_status_for_stage('WON', 'deal') === 'CHECKOUT');
check('LOSE → Отменена', b24_status_for_stage('LOSE', 'deal') === 'CANCELLED');
check('EXECUTING → Подтверждена', b24_status_for_stage('EXECUTING', 'deal') === 'CONFIRMED');
check('NEW → Новая', b24_status_for_stage('NEW', 'deal') === 'PENDING');
check('Чужая стадия → пусто', b24_status_for_stage('PREPARATION', 'deal') === '');
check('CONVERTED → Выехал (лид)', b24_status_for_stage('converted', 'lead') === 'CHECKOUT');
check('JUNK → Отменена (лид)', b24_status_for_stage('JUNK', 'lead') === 'CANCELLED');

echo "Нормализация телефона", PHP_EOL;
check('только цифры', b24_phone_digits('+7 (912) 345-67-89') === '79123456789');
check('пусто на мусор', b24_phone_digits('нет телефона') === '');

echo "Поля сделки", PHP_EOL;
$p = [
    'code' => 'A-123', 'status' => 'CONFIRMED', 'total' => 15000.0, 'date_in' => '2026-01-10',
    'date_out' => '2026-01-12', 'room' => '№5', 'room_type' => 'Стандарт',
    'guest_name' => 'Петров Иван', 'guest_last' => 'Петров', 'guest_first' => 'Иван',
    'phone' => '+7912', 'email' => 'i@example.ru', 'comment' => 'окно',
    'adults' => 2, 'children' => 1, 'kind' => 'NIGHT', 'paid' => 5000.0,
];
$fields = b24_entity_fields('deal', $p, 77);
check('есть STAGE_ID', ($fields['STAGE_ID'] ?? '') === 'EXECUTING');
check('нет STATUS_ID у сделки', !isset($fields['STATUS_ID']));
check('контакт привязан', ($fields['CONTACT_ID'] ?? 0) === 77);
check('код брони в UF', ($fields['UF_CRM_BOOKING_CODE'] ?? '') === 'A-123');
check('заголовок с гостем', str_contains((string)$fields['TITLE'], 'Петров Иван'));
check('комментарий с датами', str_contains((string)$fields['COMMENTS'], '2026-01-10'));

echo "Поля лида", PHP_EOL;
$lead = b24_entity_fields('lead', $p, 0);
check('есть STATUS_ID', ($lead['STATUS_ID'] ?? '') === 'IN_PROCESS');
check('нет STAGE_ID у лида', !isset($lead['STAGE_ID']));
check('контакт не привязывается', !isset($lead['CONTACT_ID']));
check('телефон в лиде', ($lead['PHONE'][0]['VALUE'] ?? '') === '+7912');

echo PHP_EOL, 'Проверок: 26, ошибок: ', $fail, PHP_EOL;
exit($fail > 0 ? 1 : 0);
