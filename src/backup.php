<?php
declare(strict_types=1);

/**
 * Полный бэкап системы в ZIP: база, storage и локальный конфиг.
 *
 * Архив кладётся в storage/backups (каталог storage не отдаётся веб-сервером:
 * веб-корень — public/). Старые архивы удаляются по сроку хранения.
 */

function backup_dir(): string
{
    $configured = (string)($GLOBALS['APP_CONFIG']['backup_dir'] ?? '');
    $dir = $configured !== '' ? $configured : db_data_dir() . '/backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    return rtrim($dir, '/');
}

function backup_keep_days(): int
{
    return max(1, (int)($GLOBALS['APP_CONFIG']['backup_keep_days'] ?? 14));
}

/**
 * Свежесть бэкапа для гейта обновления: по умолчанию сутки с запасом.
 */
function backup_max_age_hours(): int
{
    return max(1, (int)($GLOBALS['APP_CONFIG']['backup_max_age_hours'] ?? 30));
}

/** Список архивов: свежие сверху. */
function backup_files(): array
{
    $dir = backup_dir();
    $list = [];
    foreach ((array)@scandir($dir) as $name) {
        if (!is_string($name) || !str_ends_with($name, '.zip')) {
            continue;
        }
        $path = $dir . '/' . $name;
        if (!is_file($path)) {
            continue;
        }
        $list[] = [
            'name' => $name,
            'path' => $path,
            'size' => (int)filesize($path),
            'time' => (int)filemtime($path),
        ];
    }
    usort($list, static fn(array $a, array $b): int => $b['time'] <=> $a['time']);
    return $list;
}

function backup_latest(): ?array
{
    $list = backup_files();
    return $list[0] ?? null;
}

/**
 * Есть ли бэкап не старше допустимого возраста — условие обновления из git.
 */
function backup_is_fresh(): bool
{
    $latest = backup_latest();
    if ($latest === null) {
        return false;
    }
    return (time() - (int)$latest['time']) <= backup_max_age_hours() * 3600;
}

/**
 * Файлы storage для архива: всё, кроме самих архивов и файла SQLite
 * (база кладётся отдельной записью).
 */
function backup_storage_files(): array
{
    $root = rtrim(db_data_dir(), '/');
    $skipDir = rtrim(backup_dir(), '/');
    $files = [];
    if (!is_dir($root)) {
        return $files;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $path = $file->getPathname();
        $normalized = str_replace('\\', '/', $path);
        if ($normalized === $skipDir || str_starts_with($normalized, $skipDir . '/')) {
            continue;
        }
        if (str_ends_with($path, '.sqlite') || str_ends_with($path, '.sqlite-wal') || str_ends_with($path, '.sqlite-shm')) {
            continue;
        }
        $relative = ltrim(substr($normalized, strlen(str_replace('\\', '/', $root))), '/');
        $files['storage/' . $relative] = $path;
    }
    return $files;
}

/**
 * Создать полный архив. Возвращает сведения о файле и ошибку, если не вышло.
 */
function backup_create(): array
{
    $dir = backup_dir();
    if (!is_dir($dir) || !is_writable($dir)) {
        return ['ok' => false, 'error' => 'Каталог бэкапов недоступен для записи: ' . $dir];
    }

    $stamp = date('Ymd-His');
    $name = 'booking-' . $stamp . '.zip';
    $target = $dir . '/' . $name;
    $work = $dir . '/tmp-' . $stamp . '-' . bin2hex(random_bytes(3));
    if (!@mkdir($work, 0770, true)) {
        return ['ok' => false, 'error' => 'Не удалось создать рабочий каталог для архива.'];
    }

    try {
        $files = [];
        $dumpPath = $work . '/dump.sql';
        db_dump_write($dumpPath);
        $files['db/dump.sql'] = $dumpPath;

        if (db_driver() === 'sqlite') {
            $sqlitePath = db_data_dir() . '/booking.sqlite';
            if (is_file($sqlitePath)) {
                $copy = $work . '/booking.sqlite';
                if (@copy($sqlitePath, $copy)) {
                    $files['db/booking.sqlite'] = $copy;
                }
            }
        }
        foreach (backup_storage_files() as $archiveName => $path) {
            $files[$archiveName] = $path;
        }

        $configFile = dirname(__DIR__) . '/config.local.php';
        if (is_file($configFile)) {
            $copy = $work . '/config.local.php';
            if (@copy($configFile, $copy)) {
                $files['config/config.local.php'] = $copy;
            }
        }

        $manifest = [
            'created_at' => date('c'),
            'app' => (string)($GLOBALS['APP_CONFIG']['app_name'] ?? 'booking'),
            'driver' => db_driver(),
            'php' => PHP_VERSION,
            'commit' => function_exists('git_head') ? git_head() : null,
            'files' => array_keys($files),
        ];
        $manifestPath = $work . '/manifest.json';
        file_put_contents($manifestPath, json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $files['manifest.json'] = $manifestPath;

        $result = zip_write($target, $files);
        if (!$result['ok']) {
            return ['ok' => false, 'error' => (string)$result['error']];
        }
        @chmod($target, 0640);
        backup_prune();

        return [
            'ok' => true,
            'name' => $name,
            'path' => $target,
            'size' => (int)filesize($target),
            'entries' => (int)$result['files'],
            'commit' => $manifest['commit'],
        ];
    } catch (Throwable $e) {
        @unlink($target);
        app_log('backup failed', ['error' => $e->getMessage()]);
        return ['ok' => false, 'error' => $e->getMessage()];
    } finally {
        foreach ((array)@scandir($work) as $name) {
            if (is_string($name) && $name !== '.' && $name !== '..') {
                @unlink($work . '/' . $name);
            }
        }
        @rmdir($work);
    }
}

/** Удалить архивы старше срока хранения. */
function backup_prune(): int
{
    $limit = time() - backup_keep_days() * 86400;
    $removed = 0;
    foreach (backup_files() as $file) {
        if ((int)$file['time'] < $limit && @unlink((string)$file['path'])) {
            $removed++;
        }
    }
    return $removed;
}

/** Человекочитаемый размер. */
function backup_size_text(int $bytes): string
{
    if ($bytes >= 1048576) {
        return sprintf('%.1f МБ', $bytes / 1048576);
    }
    if ($bytes >= 1024) {
        return sprintf('%.0f КБ', $bytes / 1024);
    }
    return $bytes . ' Б';
}
