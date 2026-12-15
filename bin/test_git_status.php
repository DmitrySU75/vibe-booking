<?php
declare(strict_types=1);

/**
 * Страж обновления из git: что считается незакоммиченными изменениями.
 * Неотслеживаемые файлы хостинга (.htaccess, защитные index.php) обновление не блокируют.
 * Запуск: php bin/test_git_status.php
 */

require __DIR__ . '/../src/git.php';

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

// Состояние сервера из отчёта об обновлении: только неотслеживаемые файлы.
$porcelain = implode("\n", [
    '?? .htaccess',
    '?? bin/index.php',
    '?? docs/index.php',
    '?? src/index.php',
]);
check('неотслеживаемые файлы не блокируют', git_status_blocking($porcelain) === [],
    implode(', ', git_status_blocking($porcelain)));

// Изменённый файл репозитория блокирует: его снесёт reset --hard.
$porcelain = implode("\n", [
    ' M src/domain.php',
    '?? .htaccess',
]);
$blocking = git_status_blocking($porcelain);
check('изменённый файл блокирует', $blocking === [' M src/domain.php'], implode(', ', $blocking));

// Удалённый установщик — ожидаемое состояние сервера.
$porcelain = " D install.php\n D public/install.php\n";
check('установщик не блокирует', git_status_blocking($porcelain) === [],
    implode(', ', git_status_blocking($porcelain)));

// Добавленный файл блокировать не должен: reset --hard вернёт его в неотслеживаемые, содержимое цело.
$porcelain = "A  bin/index.php\n";
check('добавленный файл не блокирует', git_status_blocking($porcelain) === [],
    implode(', ', git_status_blocking($porcelain)));

// Отчёт с сервера: удалённый установщик, в обеих формах записи статуса.
check('удалённый install.php не блокирует (D первым)', git_status_blocking("D  install.php\n") === [],
    implode(', ', git_status_blocking("D  install.php\n")));
check('удалённый public/install.php не блокирует', git_status_blocking(" D public/install.php\n") === []);

// Удаление обычного файла тоже не блокирует: файл вернётся из репозитория.
$porcelain = " D src/old.php\n";
check('удалённый файл репозитория не блокирует', git_status_blocking($porcelain) === [],
    implode(', ', git_status_blocking($porcelain)));

// Конфликт слияния — блокирует: там правки с двух сторон.
$porcelain = "UU src/domain.php\n";
check('конфликт блокирует', git_status_blocking($porcelain) === ['UU src/domain.php'],
    implode(', ', git_status_blocking($porcelain)));

// Изменение в индексе (M в первой колонке) — тоже блокирует.
$porcelain = "M  src/domain.php\n";
check('изменение в индексе блокирует', git_status_blocking($porcelain) === ['M  src/domain.php'],
    implode(', ', git_status_blocking($porcelain)));

// Пустой вывод — нечего переносить.
check('пустой статус', git_status_blocking('') === []);

if ($fail > 0) {
    echo "\nПровалено: $fail\n";
    exit(1);
}
echo "\nВсе проверки пройдены.\n";
