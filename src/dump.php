<?php
declare(strict_types=1);

/**
 * Полный SQL-дамп базы: схема (CREATE TABLE IF NOT EXISTS) и данные (INSERT).
 * Один источник правды для bin/export.php и для архивного бэкапа.
 */

/**
 * Таблицы в порядке вставки: сначала справочники, затем зависимые данные.
 */
function dump_table_order(): array
{
    return [
        'objects', 'room_types', 'rooms', 'rate_periods', 'guests', 'channels',
        'bookings', 'blocks', 'payments', 'payment_intents', 'staff',
        'booking_log', 'sync_outbox', 'settings', 'schema_meta',
    ];
}

function db_dump_sql(): string
{
    $pdo = db();
    $schema = require __DIR__ . '/schema.php';

    $ddlByTable = [];
    foreach ($schema as $ddl) {
        if (preg_match('/CREATE TABLE IF NOT EXISTS\s+(\w+)/i', $ddl, $m)) {
            $ddlByTable[$m[1]] = $ddl;
        }
    }

    $out = [];
    $out[] = '-- Дамп системы бронирования: ' . date('d.m.Y H:i:s');
    $out[] = '-- Драйвер источника: ' . db_driver();
    $out[] = 'SET NAMES utf8mb4;';
    $out[] = 'SET FOREIGN_KEY_CHECKS = 0;';
    $out[] = '';

    foreach (dump_table_order() as $table) {
        if (!isset($ddlByTable[$table])) {
            continue;
        }
        $out[] = '-- ' . $table;
        $out[] = $ddlByTable[$table] . ';';

        try {
            $rows = $pdo->query('SELECT * FROM ' . $table)->fetchAll();
        } catch (Throwable $e) {
            $out[] = '-- пропущено: ' . $e->getMessage();
            $out[] = '';
            continue;
        }
        if (!$rows) {
            $out[] = '';
            continue;
        }

        $columns = array_keys($rows[0]);
        $columnList = '`' . implode('`, `', $columns) . '`';
        foreach (array_chunk($rows, 100) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                $parts = [];
                foreach ($columns as $col) {
                    $value = $row[$col] ?? null;
                    if ($value === null) {
                        $parts[] = 'NULL';
                    } elseif (is_int($value) || is_float($value)) {
                        $parts[] = (string)$value;
                    } else {
                        $parts[] = $pdo->quote((string)$value);
                    }
                }
                $values[] = '(' . implode(',', $parts) . ')';
            }
            $out[] = 'INSERT INTO `' . $table . '` (' . $columnList . ') VALUES';
            $out[] = implode(",\n", $values) . ';';
        }
        $out[] = '';
    }

    $out[] = 'SET FOREIGN_KEY_CHECKS = 1;';
    $out[] = '';

    return implode("\n", $out);
}

/**
 * Записать дамп в файл. Возвращает число строк данных.
 */
function db_dump_write(string $path): int
{
    $sql = db_dump_sql();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException('Не удалось создать каталог для дампа: ' . $dir);
    }
    if (@file_put_contents($path, $sql) === false) {
        throw new RuntimeException('Не удалось записать дамп: ' . $path);
    }
    return substr_count($sql, 'INSERT INTO');
}

/**
 * Разбить SQL-файл на отдельные запросы: учитываются кавычки и экранирование,
 * поэтому точки с запятой внутри значений не ломают разбор.
 *
 * @return string[]
 */
function sql_split(string $sql): array
{
    $statements = [];
    $current = '';
    $inSingle = false;
    $inDouble = false;
    $length = strlen($sql);
    for ($i = 0; $i < $length; $i++) {
        $char = $sql[$i];
        $prev = $i > 0 ? $sql[$i - 1] : '';
        if ($inSingle) {
            $current .= $char;
            if ($char === "'" && $prev !== '\\') {
                $inSingle = false;
            }
            continue;
        }
        if ($inDouble) {
            $current .= $char;
            if ($char === '"' && $prev !== '\\') {
                $inDouble = false;
            }
            continue;
        }
        if ($char === "'") {
            $inSingle = true;
            $current .= $char;
            continue;
        }
        if ($char === '"') {
            $inDouble = true;
            $current .= $char;
            continue;
        }
        if ($char === ';') {
            $statement = trim($current);
            if ($statement !== '' && !str_starts_with($statement, '--')) {
                $statements[] = $statement;
            }
            $current = '';
            continue;
        }
        $current .= $char;
    }
    $tail = trim($current);
    if ($tail !== '' && !str_starts_with($tail, '--')) {
        $statements[] = $tail;
    }
    return $statements;
}
