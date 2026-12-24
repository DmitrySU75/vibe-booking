<?php
declare(strict_types=1);

/**
 * Телефон в едином виде и поиск гостя по ФИО + телефону.
 * Запуск: php bin/test_guest_phone.php
 */

$tmp = sys_get_temp_dir() . '/guest-phone-' . bin2hex(random_bytes(4));
mkdir($tmp, 0770, true);

$config = require __DIR__ . '/../src/config.php';
$config['storage_dir'] = $tmp;
$config['db'] = ['driver' => 'sqlite'];
$GLOBALS['APP_CONFIG'] = $config;

date_default_timezone_set($config['timezone']);
mb_internal_encoding('UTF-8');
$_SESSION = [];

require __DIR__ . '/../src/http.php';
require __DIR__ . '/../src/db.php';
require __DIR__ . '/../src/auth.php';
require __DIR__ . '/../src/audit.php';
require __DIR__ . '/../src/companies.php';
require __DIR__ . '/../src/settings.php';
require __DIR__ . '/../src/scope.php';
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
    echo "FAIL $name" . ($detail !== '' ? ' — ' . $detail : '') . "\n";
}

// Нормализация
check('10 цифр без изменений', phone_digits('9120447444') === '9120447444', phone_digits('9120447444'));
check('номер с 8 и дефисами', phone_digits('8-908-925-49-42') === '9089254942', phone_digits('8-908-925-49-42'));
check('номер с +7 и пробелами', phone_digits('+7 965 511 18 16') === '9655111816', phone_digits('+7 965 511 18 16'));
check('скобки и дефисы', phone_digits('8 (912) 044-74-44') === '9120447444', phone_digits('8 (912) 044-74-44'));
check('мусор не распознаётся', phone_digits('123') === '', phone_digits('123'));
check('пусто остаётся пустым', phone_digits('') === '');
check(
    'два номера в поле — берётся первый',
    phone_digits('+7-903-086-26-55(+7-900-200-11-99') === '9030862655',
    phone_digits('+7-903-086-26-55(+7-900-200-11-99')
);
check(
    'лишняя цифра перед номером отбрасывается',
    phone_digits('+789123006127') === '8912300612',
    phone_digits('+789123006127')
);

check('формат +7 (___) ___-__-__', phone_format('9120447444') === '+7 (912) 044-74-44', phone_format('9120447444'));
check('формат из 8-ки', phone_format('8-908-925-49-42') === '+7 (908) 925-49-42', phone_format('8-908-925-49-42'));
check('формат из +7', phone_format('+7 965 511 18 16') === '+7 (965) 511-18-16', phone_format('+7 965 511 18 16'));
check('повторный формат стабилен', phone_format('+7 (912) 044-74-44') === '+7 (912) 044-74-44');
check('нераспознанное отдаётся как есть', phone_format('  доб. 12 ') === 'доб. 12', phone_format('  доб. 12 '));

// Поиск перед созданием
$id1 = guest_save(null, [
    'last_name' => 'Гончаров',
    'first_name' => 'Сергей',
    'phone' => '8-912-044-74-44',
]);
check('гость создан', $id1 > 0);
$row = db()->prepare('SELECT phone FROM guests WHERE id = ?');
$row->execute([$id1]);
check('телефон сохранён в едином виде', (string)$row->fetchColumn() === '+7 (912) 044-74-44', (string)$row->fetchColumn());

$same = guest_save(null, [
    'last_name' => 'Гончаров',
    'first_name' => 'Сергей',
    'phone' => '+7 (912) 044-74-44',
]);
check('тот же человек не дублируется', $same === $id1, $id1 . ' vs ' . $same);

$caps = guest_save(null, [
    'last_name' => 'ГОНЧАРОВ',
    'first_name' => 'сергей',
    'phone' => '9120447444',
]);
check('регистр ФИО не создаёт дубль', $caps === $id1, $id1 . ' vs ' . $caps);

$otherPerson = guest_save(null, [
    'last_name' => 'Гончаров',
    'first_name' => 'Пётр',
    'phone' => '9120447444',
]);
check('другое имя с тем же номером — отдельный гость', $otherPerson !== $id1);

$noPhone1 = guest_save(null, ['last_name' => 'Гончаров', 'first_name' => 'Сергей', 'phone' => '']);
$noPhone2 = guest_save(null, ['last_name' => 'Гончаров', 'first_name' => 'Сергей', 'phone' => '']);
check('без телефона не склеиваются', $noPhone1 !== $noPhone2);

check(
    'поиск находит созданного',
    guest_find_by_name_phone('Гончаров', 'Сергей', '', '+7 912 044 74 44') === $id1
);
check(
    'поиск не находит чужого',
    guest_find_by_name_phone('Гончаров', 'Сергей', 'Иванович', '9120447444') === null
);

// Названия организаций — только они склеиваются без телефона
check('«Федерация Профсоюзов» — организация', guest_is_organization_name('Федерация Профсоюзов'));
check('ООО в названии — организация', guest_is_organization_name('ООО Ромашка'));
check('АО отдельным словом', guest_is_organization_name('АО', 'Прогресс'));
check('название в кавычках', guest_is_organization_name('Гостиница «Ветерок»'));
check('обычное ФИО — не организация', !guest_is_organization_name('Иванов', 'Иван', 'Иванович'));
check('«Ипполитов» — не ИП', !guest_is_organization_name('Ипполитов', 'Пётр'));
check('пустое имя — не организация', !guest_is_organization_name('', ''));
check('«Петров» без телефона — не организация', !guest_is_organization_name('', 'Петров'));

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено: $fail\n";
exit($fail === 0 ? 0 : 1);
