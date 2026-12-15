<?php
declare(strict_types=1);

/**
 * Окно календаря цен: форматы «7 дней», «месяц», «3 месяца».
 * Запуск: php bin/test_rates_calendar.php
 */

require __DIR__ . '/../src/domain.php';

$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fail;
    if ($ok) {
        echo "ok   $name\n";
        return;
    }
    $fail++;
    echo "FAIL $name" . ($detail !== '' ? " — $detail" : '') . "\n";
}

// Неделя: понедельник–воскресенье вокруг якоря.
$w = rates_calendar_window('week', '2026-12-17');
check('неделя: начало в понедельник', $w['from'] === '2026-12-14', $w['from']);
check('неделя: конец в воскресенье', $w['to'] === '2026-12-20', $w['to']);
check('неделя: шаг назад', $w['prev'] === '2026-12-07', $w['prev']);
check('неделя: шаг вперёд', $w['next'] === '2026-12-21', $w['next']);
check('неделя: подпись', $w['label'] === '14.12 – 20.12.2026', $w['label']);
check('неделя: один месяц', count($w['months']) === 1, json_encode($w['months'], JSON_UNESCAPED_UNICODE));

// Неделя на стыке года: дни идУт в два месяца подряд.
$w = rates_calendar_window('week', '2026-12-31');
check('неделя через год: границы', $w['from'] === '2026-12-28' && $w['to'] === '2027-01-03', $w['from'] . '..' . $w['to']);
check('неделя через год: шаги', $w['prev'] === '2026-12-21' && $w['next'] === '2027-01-04', $w['prev'] . '/' . $w['next']);
check(
    'неделя через год: два месяца',
    count($w['months']) === 2 && $w['months'][0]['key'] === '2026-12' && $w['months'][1]['key'] === '2027-01',
    json_encode($w['months'], JSON_UNESCAPED_UNICODE)
);

// Месяц.
$w = rates_calendar_window('month', '2026-12-15');
check('месяц: границы', $w['from'] === '2026-12-01' && $w['to'] === '2026-12-31', $w['from'] . '..' . $w['to']);
check('месяц: подпись', $w['label'] === 'Декабрь 2026', $w['label']);
check('месяц: шаги', $w['prev'] === '2026-11-01' && $w['next'] === '2027-01-01', $w['prev'] . '/' . $w['next']);

// Три месяца: текущий и два следующих.
$w = rates_calendar_window('quarter', '2026-12-15');
check('3 месяца: границы', $w['from'] === '2026-12-01' && $w['to'] === '2027-02-28', $w['from'] . '..' . $w['to']);
check('3 месяца: подпись', $w['label'] === 'Декабрь 2026 – Февраль 2027', $w['label']);
check('3 месяца: шаги', $w['prev'] === '2026-09-01' && $w['next'] === '2027-03-01', $w['prev'] . '/' . $w['next']);
check('3 месяца: три месяца', count($w['months']) === 3, json_encode($w['months'], JSON_UNESCAPED_UNICODE));
check('3 месяца: формат', $w['view'] === 'quarter', $w['view']);

// Неизвестный формат и плохой якорь.
$w = rates_calendar_window('year', '2026-12-15');
check('неизвестный формат → месяц', $w['view'] === 'month' && $w['to'] === '2026-12-31', $w['view']);

$today = new DateTimeImmutable('today');
$current = $today->modify('first day of this month')->format('Y-m-d');
$w = rates_calendar_window('month', 'не дата');
check('пустой якорь → текущий месяц', $w['from'] === $current, $w['from']);
$w = rates_calendar_window('month', '2026-02-30');
check('несуществующая дата → текущий месяц', $w['from'] === $current, $w['from']);

if ($fail > 0) {
    echo "\nПровалено: $fail\n";
    exit(1);
}
echo "\nВсе проверки пройдены.\n";
