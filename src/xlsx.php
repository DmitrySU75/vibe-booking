<?php
declare(strict_types=1);

/**
 * Выгрузка в Excel (.xlsx) без внешних библиотек и расширения zip.
 *
 * Файл .xlsx — это ZIP-архив с XML. Архив собираем сами методом store
 * (без сжатия): так работает на любом PHP, где есть crc32().
 */

/**
 * Минимальный ZIP-архив из набора файлов (метод STORE).
 * @param array<string,string> $files имя файла => содержимое
 */
function zip_store(array $files): string
{
    $local = '';
    $central = '';
    $offset = 0;
    $count = 0;

    foreach ($files as $name => $content) {
        $name = (string)$name;
        $content = (string)$content;
        $crc = crc32($content);
        $size = strlen($content);
        $nameLen = strlen($name);

        // Время и дата DOS: фиксируем, чтобы файл был воспроизводим.
        $time = 0;
        $date = (1 << 5) | 1; // 1980-01-01

        $header = pack('V', 0x04034b50)   // signature
            . pack('v', 20)               // version needed
            . pack('v', 0)                // flags
            . pack('v', 0)                // method: store
            . pack('v', $time)
            . pack('v', $date)
            . pack('V', $crc)
            . pack('V', $size)
            . pack('V', $size)
            . pack('v', $nameLen)
            . pack('v', 0)
            . $name;

        $local .= $header . $content;

        $central .= pack('V', 0x02014b50) // signature
            . pack('v', 20)               // version made by
            . pack('v', 20)               // version needed
            . pack('v', 0)                // flags
            . pack('v', 0)                // method
            . pack('v', $time)
            . pack('v', $date)
            . pack('V', $crc)
            . pack('V', $size)
            . pack('V', $size)
            . pack('v', $nameLen)
            . pack('v', 0)                // extra
            . pack('v', 0)                // comment
            . pack('v', 0)                // disk
            . pack('v', 0)                // internal attrs
            . pack('V', 0)                // external attrs
            . pack('V', $offset)
            . $name;

        $offset += strlen($header) + $size;
        $count++;
    }

    $eocd = pack('V', 0x06054b50)
        . pack('v', 0)
        . pack('v', 0)
        . pack('v', $count)
        . pack('v', $count)
        . pack('V', strlen($central))
        . pack('V', $offset)
        . pack('v', 0);

    return $local . $central . $eocd;
}

/**
 * Экранирование текста для XML.
 */
function xlsx_esc(string $value): string
{
    return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

/**
 * Имя колонки по номеру: 1 → A, 27 → AA.
 */
function xlsx_col(int $index): string
{
    $name = '';
    while ($index > 0) {
        $mod = ($index - 1) % 26;
        $name = chr(65 + $mod) . $name;
        $index = intdiv($index - 1, 26);
    }
    return $name;
}

/**
 * Лист Excel из набора строк.
 * @param array<int,string> $headers
 * @param array<int,array<int,string|int|float|null>> $rows
 */
function xlsx_sheet(array $headers, array $rows, string $sheetName = 'Лист1'): string
{
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetData>';

    $line = 1;
    if ($headers) {
        $xml .= '<row r="' . $line . '">';
        foreach (array_values($headers) as $i => $title) {
            $ref = xlsx_col($i + 1) . $line;
            $xml .= '<c r="' . $ref . '" t="inlineStr" s="1"><is><t xml:space="preserve">'
                . xlsx_esc((string)$title) . '</t></is></c>';
        }
        $xml .= '</row>';
        $line++;
    }

    foreach ($rows as $row) {
        $xml .= '<row r="' . $line . '">';
        $i = 0;
        foreach (array_values($row) as $value) {
            $i++;
            $ref = xlsx_col($i) . $line;
            if ($value === null || $value === '') {
                $xml .= '<c r="' . $ref . '"/>';
                continue;
            }
            if (is_int($value) || is_float($value)) {
                $xml .= '<c r="' . $ref . '"><v>' . $value . '</v></c>';
                continue;
            }
            $text = (string)$value;
            if (preg_match('/^-?\d+(\.\d+)?$/', $text) && mb_strlen($text) < 15) {
                $xml .= '<c r="' . $ref . '"><v>' . $text . '</v></c>';
                continue;
            }
            $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">'
                . xlsx_esc($text) . '</t></is></c>';
        }
        $xml .= '</row>';
        $line++;
    }

    $xml .= '</sheetData></worksheet>';
    return $xml;
}

/**
 * Полный .xlsx: один лист с заголовком и строками.
 */
function xlsx_build(array $headers, array $rows, string $sheetName = 'Лист1'): string
{
    $contentTypes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . '</Types>';

    $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>';

    $workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
        . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="' . xlsx_esc($sheetName) . '" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>';

    $workbookRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
        . '</Relationships>';

    // Стиль 1 — жирный заголовок.
    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
        . '<fills count="1"><fill><patternFill patternType="none"/></fill></fills>'
        . '<borders count="1"><border/></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
        . '</styleSheet>';

    return zip_store([
        '[Content_Types].xml'        => $contentTypes,
        '_rels/.rels'                => $rels,
        'xl/workbook.xml'            => $workbook,
        'xl/_rels/workbook.xml.rels' => $workbookRels,
        'xl/styles.xml'              => $styles,
        'xl/worksheets/sheet1.xml'   => xlsx_sheet($headers, $rows, $sheetName),
    ]);
}

/**
 * Отдача файла .xlsx в браузер.
 */
function xlsx_download(string $filename, array $headers, array $rows, string $sheetName = 'Лист1'): void
{
    $body = xlsx_build($headers, $rows, $sheetName);
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . rawurlencode($filename) . '"; '
        . "filename*=UTF-8''" . rawurlencode($filename));
    header('Content-Length: ' . strlen($body));
    header('Cache-Control: no-store');
    echo $body;
}
