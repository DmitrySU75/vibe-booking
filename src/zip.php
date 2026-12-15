<?php
declare(strict_types=1);

/**
 * Минимальный ZIP без расширения ext-zip.
 *
 * Запись: без сжатия (STORED) — архив открывается любым архиватором, а код
 * не зависит от наличия php-zip на хостинге.
 * Чтение: STORED и DEFLATE (через zlib). Имена проверяются от path traversal.
 */

const ZIP_SIG_LOCAL = "PK\x03\x04";
const ZIP_SIG_CENTRAL = "PK\x01\x02";
const ZIP_SIG_END = "PK\x05\x06";

/** Время DOS: (дата << 16) | время. */
function zip_dos_time(int $timestamp): array
{
    $d = getdate($timestamp);
    $year = max(1980, min(2107, (int)$d['year']));
    $date = (($year - 1980) << 9) | ((int)$d['mon'] << 5) | (int)$d['mday'];
    $time = ((int)$d['hours'] << 11) | ((int)$d['minutes'] << 5) | intdiv((int)$d['seconds'], 2);
    return [$date, $time];
}

/**
 * Записать ZIP без сжатия.
 *
 * @param array<string,string> $files имя в архиве => путь к локальному файлу
 */
function zip_write(string $target, array $files): array
{
    $handle = @fopen($target, 'wb');
    if (!$handle) {
        return ['ok' => false, 'error' => 'Не удалось создать архив: ' . $target];
    }

    $central = '';
    $count = 0;
    $total = 0;
    $now = time();
    [$dosDate, $dosTime] = zip_dos_time($now);

    foreach ($files as $name => $path) {
        if (!is_file($path) || !is_readable($path)) {
            continue;
        }
        $name = str_replace('\\', '/', ltrim((string)$name, '/'));
        if ($name === '' || str_contains($name, '../')) {
            continue;
        }
        $size = (int)filesize($path);
        // hash_file('crc32b') отдаёт hex — переводим в беззнаковое число.
        $crcHex = (string)hash_file('crc32b', $path);
        $crc = (int)hexdec($crcHex === '' ? '0' : $crcHex);
        $offset = (int)ftell($handle);

        $local = ZIP_SIG_LOCAL
            . pack('v', 20)          // версия
            . pack('v', 0x0800)      // имена в UTF-8
            . pack('v', 0)           // STORED
            . pack('v', $dosTime)
            . pack('v', $dosDate)
            . pack('V', $crc)
            . pack('V', $size)
            . pack('V', $size)
            . pack('v', strlen($name))
            . pack('v', 0)
            . $name;

        if (fwrite($handle, $local) === false) {
            fclose($handle);
            @unlink($target);
            return ['ok' => false, 'error' => 'Ошибка записи архива.'];
        }
        $in = fopen($path, 'rb');
        if (!$in) {
            fclose($handle);
            @unlink($target);
            return ['ok' => false, 'error' => 'Не удалось прочитать ' . $path];
        }
        $copied = stream_copy_to_stream($in, $handle);
        fclose($in);
        if ($copied !== $size) {
            fclose($handle);
            @unlink($target);
            return ['ok' => false, 'error' => 'Файл изменился во время архивации: ' . $path];
        }

        $central .= ZIP_SIG_CENTRAL
            . pack('v', 20)          // кем создан
            . pack('v', 20)          // нужная версия
            . pack('v', 0x0800)
            . pack('v', 0)           // STORED
            . pack('v', $dosTime)
            . pack('v', $dosDate)
            . pack('V', $crc)
            . pack('V', $size)
            . pack('V', $size)
            . pack('v', strlen($name))
            . pack('v', 0)           // extra
            . pack('v', 0)           // comment
            . pack('v', 0)           // диск
            . pack('v', 0)           // внутренние атрибуты
            . pack('V', 0)           // внешние атрибуты
            . pack('V', $offset)
            . $name;

        $count++;
        $total += $size;
    }

    $centralOffset = (int)ftell($handle);
    fwrite($handle, $central);
    fwrite($handle, ZIP_SIG_END
        . pack('v', 0)
        . pack('v', 0)
        . pack('v', $count)
        . pack('v', $count)
        . pack('V', strlen($central))
        . pack('V', $centralOffset)
        . pack('v', 0));
    fflush($handle);
    $archiveSize = (int)ftell($handle);
    fclose($handle);

    return ['ok' => true, 'files' => $count, 'bytes' => $archiveSize, 'raw_bytes' => $total];
}

/**
 * Список файлов архива: ['name' => [...], ...].
 */
function zip_entries(string $archive): array
{
    $data = @file_get_contents($archive);
    if ($data === false || strlen($data) < 22) {
        return [];
    }
    $endPos = strrpos($data, ZIP_SIG_END);
    if ($endPos === false) {
        return [];
    }
    $end = unpack('vdisk/vcdDisk/ventries/vtotal/VcdSize/VcdOffset/vcomment', substr($data, $endPos + 4, 18));
    if (!is_array($end)) {
        return [];
    }
    $entries = [];
    $pos = (int)$end['cdOffset'];
    for ($i = 0; $i < (int)$end['total']; $i++) {
        if (substr($data, $pos, 4) !== ZIP_SIG_CENTRAL) {
            break;
        }
        $h = unpack(
            'vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnameLen/vextraLen/vcommentLen/vdisk/vintAttr/VextAttr/Voffset',
            substr($data, $pos + 4, 42)
        );
        if (!is_array($h)) {
            break;
        }
        $name = substr($data, $pos + 46, (int)$h['nameLen']);
        $entries[$name] = [
            'method' => (int)$h['method'],
            'crc' => (int)$h['crc'],
            'size' => (int)$h['usize'],
            'csize' => (int)$h['csize'],
            'offset' => (int)$h['offset'],
        ];
        $pos += 46 + (int)$h['nameLen'] + (int)$h['extraLen'] + (int)$h['commentLen'];
    }
    return $entries;
}

/** Безопасное имя внутри каталога: без .., абсолютных путей и двоеточий. */
function zip_safe_name(string $name): ?string
{
    $name = str_replace('\\', '/', $name);
    if ($name === '' || str_contains($name, "\0") || str_starts_with($name, '/')) {
        return null;
    }
    $parts = [];
    foreach (explode('/', $name) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            return null;
        }
        $parts[] = $part;
    }
    return $parts === [] ? null : implode('/', $parts);
}

/**
 * Распаковать архив в каталог. Возвращает список извлечённых файлов.
 */
function zip_extract(string $archive, string $targetDir): array
{
    $data = @file_get_contents($archive);
    if ($data === false) {
        return [];
    }
    if (!is_dir($targetDir) && !@mkdir($targetDir, 0770, true) && !is_dir($targetDir)) {
        return [];
    }

    $written = [];
    foreach (zip_entries($archive) as $name => $meta) {
        $safe = zip_safe_name((string)$name);
        if ($safe === null) {
            continue;
        }
        $header = substr($data, (int)$meta['offset'], 30);
        if (strlen($header) < 30 || substr($header, 0, 4) !== ZIP_SIG_LOCAL) {
            continue;
        }
        $lh = unpack('vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnameLen/vextraLen', substr($header, 4, 26));
        if (!is_array($lh)) {
            continue;
        }
        $start = (int)$meta['offset'] + 30 + (int)$lh['nameLen'] + (int)$lh['extraLen'];
        $raw = substr($data, $start, (int)$meta['csize']);
        if ($meta['method'] === 8) {
            $raw = @gzinflate($raw);
            if ($raw === false) {
                continue;
            }
        } elseif ($meta['method'] !== 0) {
            continue;
        }
        $destination = rtrim($targetDir, '/') . '/' . $safe;
        $dir = dirname($destination);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            continue;
        }
        if (@file_put_contents($destination, $raw) === false) {
            continue;
        }
        $written[] = $safe;
    }
    return $written;
}
