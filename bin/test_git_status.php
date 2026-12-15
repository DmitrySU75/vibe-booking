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

// Новая версия файла, который лежит на сервере как неотслеживаемый, — блокирует.
$porcelain = "A  bin/index.php\n";
check('добавленный в индекс файл блокирует', git_status_blocking($porcelain) === ['A  bin/index.php'],
    implode(', ', git_status_blocking($porcelain)));

// Пустой вывод — нечего переносить.
check('пустой статус', git_status_blocking('') === []);

if ($fail > 0) {
    echo "\nПровалено: $fail\n";
    exit(1);
}
echo "\nВсе проверки пройдены.\n";
