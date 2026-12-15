<?php
declare(strict_types=1);

/**
 * Работа с git из интерфейса: проверка обновлений и выкладка.
 *
 * Команды фиксированные, пользовательский ввод в них не попадает.
 * Выкладка разрешена только при свежем бэкапе (см. src/backup.php).
 */

function git_root(): string
{
    return dirname(__DIR__);
}

/**
 * Выполнить git (или иную команду) с таймаутом.
 *
 * @param string[] $args
 */
function git_run(array $args, int $timeout = 60): array
{
    if (!function_exists('proc_open')) {
        return ['ok' => false, 'code' => -1, 'out' => 'proc_open отключён на хостинге'];
    }
    $command = 'git ' . implode(' ', array_map('escapeshellarg', $args));
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = @proc_open($command, $descriptors, $pipes, git_root());
    if (!is_resource($process)) {
        return ['ok' => false, 'code' => -1, 'out' => 'не удалось запустить git'];
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $out = '';
    $started = time();
    $status = proc_get_status($process);
    while ($status['running']) {
        $out .= (string)stream_get_contents($pipes[1]);
        $out .= (string)stream_get_contents($pipes[2]);
        if (time() - $started > $timeout) {
            proc_terminate($process, 9);
            break;
        }
        usleep(100000);
        $status = proc_get_status($process);
    }
    $out .= (string)stream_get_contents($pipes[1]);
    $out .= (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    if ($code === -1 && isset($status['exitcode'])) {
        $code = (int)$status['exitcode'];
    }

    return ['ok' => $code === 0, 'code' => $code, 'out' => trim($out)];
}

/**
 * Путь к CLI-бинарнику PHP.
 *
 * Под php-fpm PHP_BINARY указывает на сам FPM, а не на консольный php,
 * поэтому запуск «php-fpm bin/migrate.php» сразу падает. Берём именно CLI:
 * сначала соседний с FPM «php» без fpm/cgi в имени, затем PATH.
 */
function php_cli_binary(): string
{
    static $found = null;
    if ($found !== null) {
        return $found;
    }
    $candidates = [];
    if (PHP_SAPI === 'cli' && defined('PHP_BINARY') && PHP_BINARY !== '') {
        $candidates[] = PHP_BINARY;
    }
    $dir = defined('PHP_BINDIR') ? PHP_BINDIR : '';
    $names = ['php', 'php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION];
    foreach ($names as $name) {
        foreach ([$dir, '/usr/bin', '/usr/local/bin', '/opt/php/bin', '/opt/remi/php' . PHP_MAJOR_VERSION . '/root/usr/bin'] as $base) {
            if ($base !== '') {
                $candidates[] = rtrim($base, '/') . '/' . $name;
            }
        }
    }
    if (defined('PHP_BINARY') && PHP_BINARY !== '') {
        // Последним — как есть: вдруг на хостинге это и есть php.
        $candidates[] = PHP_BINARY;
    }

    foreach ($candidates as $path) {
        $base = strtolower(basename($path));
        if (str_contains($base, 'fpm') || str_contains($base, 'cgi')) {
            continue;
        }
        if (!is_file($path) || !is_executable($path)) {
            continue;
        }
        // Кавычки вокруг кода: в cmd одинарные кавычки не работают, в sh — двойные внутри аргумента.
        $probeCode = PHP_OS_FAMILY === 'Windows' ? '-r "echo PHP_SAPI;"' : "-r 'echo PHP_SAPI;'";
        $probe = @proc_open(
            escapeshellarg($path) . ' ' . $probeCode,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($probe)) {
            continue;
        }
        fclose($pipes[0]);
        $sapi = trim((string)stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($probe);
        if ($sapi === 'cli') {
            return $found = $path;
        }
    }
    // Пусть попробует PATH: на части хостингов php есть только там.
    return $found = 'php';
}

/** Запустить php-скрипт проекта (миграции). */
function php_cli_run(string $script, int $timeout = 120): array
{
    $binary = php_cli_binary();
    if (!function_exists('proc_open')) {
        return ['ok' => false, 'out' => 'proc_open отключён на хостинге'];
    }
    $command = escapeshellarg($binary) . ' ' . escapeshellarg(git_root() . '/' . ltrim($script, '/'));
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = @proc_open($command, $descriptors, $pipes, git_root());
    if (!is_resource($process)) {
        return ['ok' => false, 'out' => 'не удалось запустить php'];
    }
    fclose($pipes[0]);
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    $text = trim($out . ($err !== '' ? "\n" . $err : ''));
    if (strlen($text) > 4000) {
        $text = substr($text, -4000);
    }
    return ['ok' => $code === 0, 'code' => $code, 'out' => $text, 'binary' => $binary];
}

/** Каталог приложения — git-репозиторий и git доступен. */
function git_available(): bool
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    if (!is_dir(git_root() . '/.git')) {
        return $cache = false;
    }
    return $cache = git_run(['rev-parse', '--short', 'HEAD'], 15)['ok'];
}

function git_head(): ?string
{
    if (!git_available()) {
        return null;
    }
    $res = git_run(['rev-parse', '--short', 'HEAD'], 15);
    return $res['ok'] ? trim($res['out']) : null;
}

function git_subject(): string
{
    if (!git_available()) {
        return '';
    }
    $res = git_run(['log', '-1', '--pretty=%s'], 15);
    return $res['ok'] ? trim($res['out']) : '';
}

/**
 * Изменения, которые снесёт reset --hard.
 *
 * Неотслеживаемые файлы (?? — .htaccess и защитные index.php хостинга) сюда не входят:
 * reset --hard их не трогает, а запрет из-за них мешал обновлению.
 * Удаления установщика — ожидаемое состояние сервера, их тоже не считаем.
 */
function git_status_blocking(string $porcelain): array
{
    $dirty = [];
    foreach (explode("\n", $porcelain) as $line) {
        $line = rtrim($line);
        if ($line === '') {
            continue;
        }
        // Формат: два символа состояния, пробел, путь (путь может быть в кавычках).
        if (preg_match('/^(..) (.*)$/u', $line, $m) !== 1) {
            continue;
        }
        $status = $m[1];
        $path = trim($m[2], " \"");
        // Установщик приложение удаляет само — это ожидаемое состояние сервера.
        if ($path === '' || str_ends_with($path, 'install.php')) {
            continue;
        }
        // ?? — файл не в репозитории: reset --hard его не перезапишет и не удалит.
        // D и A — удаление/добавление: код вернётся из репозитория, правки не теряются.
        // Блокируют только изменённые файлы (M) и конфликты (U/AA/DD).
        if (strpbrk($status, 'MU') === false) {
            continue;
        }
        $dirty[] = $line;
    }
    return $dirty;
}

function git_dirty_files(): array
{
    if (!git_available()) {
        return [];
    }
    $res = git_run(['status', '--porcelain'], 20);
    if (!$res['ok']) {
        return [];
    }
    return git_status_blocking((string)$res['out']);
}

/** Забрать изменения с сервера репозитория. */
function git_fetch(): array
{
    $res = git_run(['fetch', '--prune', 'origin'], 120);
    return ['ok' => $res['ok'], 'log' => $res['out']];
}

/** Сколько коммитов ждёт выкладки и какие именно. */
function git_incoming(): array
{
    if (!git_available()) {
        return ['ok' => false, 'count' => 0, 'commits' => [], 'error' => 'Каталог не является git-репозиторием.'];
    }
    $res = git_run(['log', '--pretty=%h %s', 'HEAD..origin/main'], 20);
    if (!$res['ok']) {
        return ['ok' => false, 'count' => 0, 'commits' => [], 'error' => $res['out']];
    }
    $commits = [];
    foreach (explode("\n", (string)$res['out']) as $line) {
        $line = trim($line);
        if ($line !== '') {
            $commits[] = $line;
        }
    }
    return ['ok' => true, 'count' => count($commits), 'commits' => $commits];
}

/**
 * Выкладка origin/main. Без свежего бэкапа не выполняется.
 */
function git_update(): array
{
    if (!git_available()) {
        return ['ok' => false, 'error' => 'Каталог приложения не связан с git.'];
    }
    if (!backup_is_fresh()) {
        return [
            'ok' => false,
            'error' => 'Нет свежего бэкапа (нужен архив за последние ' . backup_max_age_hours() . ' ч). '
                . 'Сначала нажмите «Создать бэкап».',
        ];
    }
    $dirty = git_dirty_files();
    if ($dirty !== []) {
        return [
            'ok' => false,
            'error' => 'На сервере есть незакоммиченные изменения — обновление отменено: '
                . implode(', ', array_slice($dirty, 0, 5)),
        ];
    }

    $before = git_head();
    $log = [];

    $fetch = git_fetch();
    $log[] = '$ git fetch --prune origin' . ($fetch['ok'] ? ' — ok' : ' — ошибка');
    if (!$fetch['ok']) {
        return ['ok' => false, 'error' => 'Не удалось получить изменения: ' . $fetch['log'], 'log' => $log, 'before' => $before];
    }

    $reset = git_run(['reset', '--hard', 'origin/main'], 120);
    $log[] = '$ git reset --hard origin/main — ' . ($reset['ok'] ? 'ok' : 'ошибка: ' . $reset['out']);
    if (!$reset['ok']) {
        return ['ok' => false, 'error' => 'Не удалось переключить код: ' . $reset['out'], 'log' => $log, 'before' => $before];
    }

    foreach (['install.php', 'public/install.php'] as $installer) {
        $path = git_root() . '/' . $installer;
        if (is_file($path)) {
            @unlink($path);
            $log[] = 'удалён ' . $installer;
        }
    }

    $migrate = php_cli_run('bin/migrate.php', 180);
    $log[] = '$ php bin/migrate.php — ' . ($migrate['ok'] ? 'ok' : 'ошибка');
    if ($migrate['out'] !== '') {
        $log[] = $migrate['out'];
    }

    $after = git_head();
    $migrateError = '';
    if (!$migrate['ok']) {
        $migrateError = 'Код обновлён, но миграции завершились ошибкой';
        if (($migrate['code'] ?? null) !== null) {
            $migrateError .= ' (код ' . (int)$migrate['code'] . ')';
        }
        if (($migrate['binary'] ?? '') !== '') {
            $migrateError .= ', php: ' . $migrate['binary'];
        }
        $tail = trim((string)($migrate['out'] ?? ''));
        if ($tail !== '') {
            $migrateError .= '. ' . mb_substr($tail, 0, 300);
        } else {
            $migrateError .= '. Проверьте журнал.';
        }
    }
    return [
        'ok' => $migrate['ok'],
        'error' => $migrateError,
        'before' => $before,
        'after' => $after,
        'log' => $log,
    ];
}
