<?php
declare(strict_types=1);

/**
 * Запуск PHP-скриптов из интерфейса (миграции при обновлении).
 * Под php-fpm PHP_BINARY указывает на FPM — проверяем, что берётся CLI.
 * Запуск: php bin/test_php_cli.php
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

$binary = php_cli_binary();
check('бинарник найден', $binary !== '', $binary);
check('это не php-fpm и не cgi', !str_contains(strtolower(basename($binary)), 'fpm')
    && !str_contains(strtolower(basename($binary)), 'cgi'), $binary);

$probe = php_cli_run('bin/test_git_status.php', 60);
check('скрипт запускается и завершается с кодом 0', $probe['ok'] === true,
    'код ' . ($probe['code'] ?? 'нет') . ': ' . mb_substr((string)($probe['out'] ?? ''), 0, 200));
check('вывод скрипта виден в ответе', str_contains((string)($probe['out'] ?? ''), 'Все проверки пройдены'),
    mb_substr((string)($probe['out'] ?? ''), 0, 200));

$missing = php_cli_run('bin/no-such-script.php', 30);
check('ошибка запуска видна: ok=false', $missing['ok'] === false);
check('ошибка запуска: ненулевой код', (int)($missing['code'] ?? 0) !== 0, (string)($missing['code'] ?? 'нет'));
check('ошибка запуска: есть текст', trim((string)($missing['out'] ?? '')) !== '');

if ($fail > 0) {
    echo "\nПровалено: $fail\n";
    exit(1);
}
echo "\nВсе проверки пройдены.\n";
