<?php
declare(strict_types=1);

/**
 * Названия групп по клиенту; код G… остаётся идентификатором.
 * Запуск: php bin/test_group_names.php
 */

$tmp = sys_get_temp_dir() . '/group-names-' . bin2hex(random_bytes(4));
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
require __DIR__ . '/../src/group.php';
require __DIR__ . '/../src/domain.php';
require __DIR__ . '/../src/services.php';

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

$pdo = db();
$pdo->prepare('INSERT INTO locations (name, code) VALUES (?,?)')->execute(['Энергетик', 'ENERGETIK']);
$locId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO objects (name, address, location_id) VALUES (?,?,?)')->execute(['Объект', '', $locId]);
$objectId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children,
    base_price, weekend_price) VALUES (?,?,?,?,?,?,?)')
    ->execute([$objectId, 'Стандарт', 'STD', 2, 0, 3000, 3000]);
$typeId = (int)$pdo->lastInsertId();
$roomIds = [];
foreach (['101', '102'] as $roomName) {
    $pdo->prepare('INSERT INTO rooms (room_type_id, name, status) VALUES (?,?,?)')
        ->execute([$typeId, $roomName, 'ACTIVE']);
    $roomIds[] = (int)$pdo->lastInsertId();
}

$guestId = guest_save(null, [
    'last_name' => 'Петрова',
    'first_name' => 'Мария',
    'phone' => '+79005554433',
]);
check('гость сохранён', $guestId > 0);

$make = static function (int $roomId, string $in, string $out, int $guest): int {
    $res = booking_create([
        'room_id' => $roomId, 'date_in' => $in, 'date_out' => $out, 'kind' => 'NIGHT',
        'adults' => 2, 'status' => 'CONFIRMED', 'source' => 'MANUAL', 'guest_id' => $guest,
    ]);
    if (!$res['ok']) {
        throw new RuntimeException((string)$res['error']);
    }
    return (int)$res['id'];
};

$b1 = $make($roomIds[0], '2026-05-10', '2026-05-12', $guestId);
$b2 = $make($roomIds[1], '2026-05-11', '2026-05-13', $guestId);

$res = group_create_from_bookings([$b1, $b2], 'tester');
check('группа создана', $res['ok'], (string)($res['error'] ?? ''));
$groupId = (int)($res['group_id'] ?? 0);

$group = group_get($groupId);
check('в группе записано имя клиента', trim((string)$group['name']) === 'Петрова Мария', (string)$group['name']);
check('group_display_name отдаёт имя', group_display_name($group) === 'Петрова Мария', group_display_name($group));
check('код группы сохранён отдельно', (string)$group['code'] !== '' && $group['code'] !== $group['name']);

$pdo->prepare('UPDATE booking_groups SET name = ? WHERE id = ?')->execute(['', $groupId]);
$empty = group_get($groupId);
check('без имени показывается код', group_display_name($empty) === (string)$empty['code']);

group_apply_name($groupId);
check('имя восстанавливается из броней', group_display_name(group_get($groupId)) === 'Петрова Мария');

$listing = bookings_search(['period' => 'all']);
$row = null;
foreach ($listing as $candidate) {
    if ((int)$candidate['id'] === $b1) {
        $row = $candidate;
        break;
    }
}
check('в списке броней есть название группы',
    $row !== null && (string)($row['group_name'] ?? '') === 'Петрова Мария',
    $row === null ? 'бронь не найдена в выдаче' : (string)($row['group_name'] ?? 'нет'));

$single = booking_get($b1);
check('в карточке брони есть название группы',
    isset($single['group_name']) && (string)$single['group_name'] === 'Петрова Мария');

// Поля берутся целиком: менеджеры пишут по несколько слов, обрезать нельзя.
check('имя с отчеством сохраняется полностью',
    group_person_name('Блюдо', 'Борис Николаевич') === 'Блюдо Борис Николаевич',
    group_person_name('Блюдо', 'Борис Николаевич'));
check('несколько слов в фамилии сохраняются',
    group_person_name('Бражник Александр Афимович', 'Бражник Александр')
        === 'Бражник Александр Афимович Бражник Александр',
    group_person_name('Бражник Александр Афимович', 'Бражник Александр'));
check('ИП не сокращается', group_person_name('ИП Сидельев', 'Иван') === 'ИП Сидельев Иван',
    group_person_name('ИП Сидельев', 'Иван'));
check('пустые поля не ломают название', group_person_name('', 'Сергей') === 'Сергей',
    group_person_name('', 'Сергей'));
check('полный повтор поля не дублируется',
    group_person_name('Иванов', 'Иванов') === 'Иванов',
    group_person_name('Иванов', 'Иванов'));
check('длинное имя не обрезается',
    mb_strlen(group_person_name('Оченьдлиннаяфамилия', str_repeat('Имя ', 40))) > 100,
    (string)mb_strlen(group_person_name('Оченьдлиннаяфамилия', str_repeat('Имя ', 40))));

echo $fail === 0 ? "\nВсе проверки пройдены.\n" : "\nПровалено проверок: {$fail}\n";
exit($fail === 0 ? 0 : 1);
