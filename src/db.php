<?php
declare(strict_types=1);

final class DbUnavailable extends RuntimeException
{
}

/**
 * Кандидаты подключения. Порядок: явный DSN → DB_* → MYSQL_* → локальный дефолт.
 * Пароли не логируются и не выводятся.
 */
function db_candidates(): array
{
    $list = [];

    // Конфигурация, записанная установщиком.
    $fileDb = $GLOBALS['APP_CONFIG']['db'] ?? null;
    if (is_array($fileDb) && ($fileDb['driver'] ?? 'mysql') === 'mysql') {
        $list[] = [
            'dsn'  => sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                (string)($fileDb['host'] ?? '127.0.0.1'),
                (int)($fileDb['port'] ?? 3306),
                (string)($fileDb['name'] ?? 'avs_booking')),
            'user'   => (string)($fileDb['user'] ?? 'root'),
            'pass'   => (string)($fileDb['pass'] ?? ''),
            'dbname' => (string)($fileDb['name'] ?? 'avs_booking'),
            'host'   => (string)($fileDb['host'] ?? '127.0.0.1'),
            'port'   => (int)($fileDb['port'] ?? 3306),
        ];
    }

    $dsn = env('DB_DSN');
    if ($dsn) {
        $list[] = ['dsn' => $dsn, 'user' => env('DB_USER', 'root'), 'pass' => env('DB_PASSWORD', '')];
    }

    $url = env('DATABASE_URL');
    if ($url && str_starts_with($url, 'mysql')) {
        $p = parse_url($url);
        if (is_array($p)) {
            $dbname = ltrim((string)($p['path'] ?? ''), '/');
            $list[] = [
                'dsn'  => sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                    $p['host'] ?? '127.0.0.1', (int)($p['port'] ?? 3306), $dbname),
                'user' => urldecode((string)($p['user'] ?? 'root')),
                'pass' => urldecode((string)($p['pass'] ?? '')),
            ];
        }
    }

    $pairs = [
        ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'],
        ['MYSQL_HOST', 'MYSQL_TCP_PORT', 'MYSQL_DATABASE', 'MYSQL_USER', 'MYSQL_PASSWORD'],
        ['MARIADB_HOST', 'MARIADB_PORT', 'MARIADB_DATABASE', 'MARIADB_USER', 'MARIADB_PASSWORD'],
    ];

    foreach ($pairs as [$h, $pt, $n, $u, $pw]) {
        $host = env($h);
        if (!$host) {
            continue;
        }
        $name = env($n, 'avs_booking');
        $list[] = [
            'dsn'  => sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, (int)env($pt, '3306'), $name),
            'user' => env($u, 'root'),
            'pass' => env($pw, ''),
            'dbname' => $name,
            'host'   => $host,
            'port'   => (int)env($pt, '3306'),
        ];
    }

    // Локальная установка MySQL на том же сервере (в т.ч. provision рантайма php83-mysql).
    $rootPasswords = array_unique([
        (string)env('MYSQL_ROOT_PASSWORD', ''),
        (string)env('DB_ROOT_PASSWORD', ''),
        (string)env('MARIADB_ROOT_PASSWORD', ''),
        '',
    ]);
    foreach ($rootPasswords as $rootPass) {
        foreach ([['127.0.0.1', 3306, 'root'], ['localhost', 3306, 'root']] as [$h, $p, $u]) {
            $list[] = [
                'dsn'  => sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $h, $p, 'avs_booking'),
                'user' => $u,
                'pass' => $rootPass,
                'dbname' => 'avs_booking',
                'host'   => $h,
                'port'   => $p,
            ];
        }
    }
    // Unix-socket установка (частый случай на Linux-образе).
    foreach (['/var/run/mysqld/mysqld.sock', '/tmp/mysql.sock'] as $socket) {
        if (!file_exists($socket)) {
            continue;
        }
        foreach ($rootPasswords as $rootPass) {
            $list[] = [
                'dsn'  => sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $socket, 'avs_booking'),
                'user' => 'root',
                'pass' => $rootPass,
                'dbname' => 'avs_booking',
            ];
        }
    }

    return $list;
}

function db_connect_one(array $c): PDO
{
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
    ];
    if (defined('PDO::MYSQL_ATTR_INIT_COMMAND')) {
        $options[PDO::MYSQL_ATTR_INIT_COMMAND] = "SET NAMES utf8mb4";
    }

    try {
        return new PDO($c['dsn'], $c['user'], $c['pass'], $options);
    } catch (PDOException $e) {
        // Базы может не быть — создаём, если есть права.
        if (!isset($c['dbname'], $c['host'])) {
            throw $e;
        }
        $serverDsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $c['host'], $c['port']);
        $root = new PDO($serverDsn, $c['user'], $c['pass'], $options);
        $root->exec('CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', (string)$c['dbname'])
            . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        return new PDO($c['dsn'], $c['user'], $c['pass'], $options);
    }
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    // Установщик мог явно выбрать файловый режим.
    $fileDb = $GLOBALS['APP_CONFIG']['db'] ?? null;
    if (is_array($fileDb) && ($fileDb['driver'] ?? '') === 'sqlite') {
        $pdo = db_connect_sqlite();
        $GLOBALS['DB_DRIVER'] = 'sqlite';
        db_migrate($pdo);
        return $pdo;
    }

    $errors = [];
    foreach (db_candidates() as $candidate) {
        if (isset($candidate['host']) && !db_port_open((string)$candidate['host'], (int)($candidate['port'] ?? 3306))) {
            continue;
        }
        try {
            $pdo = db_connect_one($candidate);
            $GLOBALS['DB_DRIVER'] = 'mysql';
            db_migrate($pdo);
            return $pdo;
        } catch (Throwable $e) {
            $errors[] = $e->getMessage();
        }
    }

    // MySQL недоступен — приложение работает на локальном SQLite.
    if (env('DB_DRIVER', '') !== 'mysql') {
        try {
            $pdo = db_connect_sqlite();
            $GLOBALS['DB_DRIVER'] = 'sqlite';
            db_migrate($pdo);
            return $pdo;
        } catch (Throwable $e) {
            $errors[] = 'sqlite: ' . $e->getMessage();
        }
    }

    app_log('DB connection failed', ['errors' => $errors]);
    throw new DbUnavailable('Database is not reachable');
}

function db_migrate(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $schema = require __DIR__ . '/schema.php';
    $statements = db_is_mysql() ? $schema : sqlite_statements($schema);
    $indexStatements = [];
    foreach ($statements as $ddl) {
        // В SQLite индексы отдельными DDL: создаём их после db_upgrade(),
        // иначе на существующей базе индекс по новой колонке упадёт раньше,
        // чем сама колонка будет добавлена.
        if (preg_match('/^\s*CREATE\s+(?:UNIQUE\s+)?INDEX\b/i', $ddl)) {
            $indexStatements[] = $ddl;
            continue;
        }
        $pdo->exec($ddl);
    }

    db_upgrade($pdo);

    foreach ($indexStatements as $ddl) {
        $pdo->exec($ddl);
    }

    objects_locations_sync();

    require_once __DIR__ . '/companies.php';
    if (function_exists('companies_migrate')) {
        companies_migrate($pdo);
    }

    require_once __DIR__ . '/settings.php';
    if (function_exists('settings_migrate')) {
        settings_migrate($pdo);
    }

    db_seed_catalog($pdo);

    $seeded = $pdo->query("SELECT v FROM schema_meta WHERE k = 'seed_version'")->fetchColumn();
    if ($seeded === false) {
        db_seed($pdo);
        $stmt = $pdo->prepare("INSERT INTO schema_meta (k, v) VALUES ('seed_version', ?)");
        $stmt->execute(['1']);
    }

    require_once __DIR__ . '/amenities.php';
    if (function_exists('amenities_seed')) {
        amenities_seed($pdo);
    }
}

function db_table_columns(PDO $pdo, string $table): array
{
    if (db_is_mysql()) {
        $stmt = $pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
    $columns = [];
    try {
        foreach ($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll() as $row) {
            $columns[] = (string)$row['name'];
        }
    } catch (Throwable $e) {
        // таблицы нет — добавит create-миграция выше
    }
    return $columns;
}

/**
 * Синхронизация «объектов размещения» с локациями.
 *
 * Понятия объединены: локация — единый список размещений, а запись в objects
 * — её физический профиль (адрес, вместимость, площадь), строго один на
 * локацию. Здесь поддерживается это соответствие: каждой локации не хватает
 * профиля — создаём; объект без локации — привязываем по имени или создаём
 * локацию. Идемпотентно, безопасно запускать при каждом старте.
 */
function objects_locations_sync(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo = db();

        // 1. Объектам без локации — ищем локацию по имени, иначе создаём её.
        // Порядок важен: сначала привязываем существующие объекты, потом
        // создаём недостающие профили — иначе одна локация получила бы два.
        $orphans = $pdo->query('SELECT * FROM objects WHERE location_id IS NULL ORDER BY id')->fetchAll();
        if ($orphans) {
            $find = $pdo->prepare('SELECT id FROM locations WHERE LOWER(TRIM(name)) = LOWER(TRIM(?)) ORDER BY id LIMIT 1');
            $link = $pdo->prepare('UPDATE objects SET location_id = ? WHERE id = ?');
            $mkLoc = $pdo->prepare('INSERT INTO locations (name, code, sort, active) VALUES (?,?,100,?)');
            $allLocs = $pdo->query('SELECT id, name FROM locations ORDER BY id')->fetchAll();
            foreach ($orphans as $o) {
                $name = trim((string)$o['name']);
                $find->execute([$name]);
                $locId = $find->fetchColumn();
                if ($locId === false) {
                    // Мягкий поиск: «База отдыха «Энергетик»» → локация «Энергетик».
                    // Берём самое длинное вхождение, чтобы не привязать к короткому
                    // общему куску вроде «Отель».
                    $bestId = 0;
                    $bestLen = 0;
                    foreach ($allLocs as $l) {
                        $locName = trim((string)$l['name']);
                        if ($locName === '') {
                            continue;
                        }
                        $hit = mb_stripos($name, $locName) !== false || mb_stripos($locName, $name) !== false;
                        if ($hit && mb_strlen($locName) > $bestLen) {
                            $bestId = (int)$l['id'];
                            $bestLen = mb_strlen($locName);
                        }
                    }
                    if ($bestId > 0) {
                        $locId = $bestId;
                    } else {
                        $mkLoc->execute([$name, '', (int)$o['active']]);
                        $locId = (int)$pdo->lastInsertId();
                        $allLocs[] = ['id' => $locId, 'name' => $name];
                    }
                }
                $link->execute([(int)$locId, (int)$o['id']]);
            }
        }

        // 2. Каждой локации — профиль объекта.
        $linked = array_map('intval', $pdo->query('SELECT location_id FROM objects WHERE location_id IS NOT NULL')
            ->fetchAll(PDO::FETCH_COLUMN) ?: []);
        $ins = $pdo->prepare('INSERT INTO objects (name, address, capacity_places, extra_place, area_m2, location_id, active)
            VALUES (?,?,2,0,0,?,?)');
        foreach ($pdo->query('SELECT id, name, active FROM locations ORDER BY id')->fetchAll() as $loc) {
            if (!in_array((int)$loc['id'], $linked, true)) {
                $ins->execute([(string)$loc['name'], '', (int)$loc['id'], (int)$loc['active']]);
            }
        }
    } catch (Throwable $e) {
        app_log('objects_locations_sync failed', ['error' => $e->getMessage()]);
    }
}

/**
 * Догоняющие миграции: добавляет новые колонки в уже работающую базу,
 * не трогая данные. Безопасно запускать при каждом старте.
 */
function db_upgrade(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $mysql = [
        'objects' => [
            'capacity_places' => "TINYINT UNSIGNED NOT NULL DEFAULT 2",
            'extra_place'     => "TINYINT(1) NOT NULL DEFAULT 0",
            'area_m2'         => "DECIMAL(8,2) NOT NULL DEFAULT 0",
            'location_id'     => "INT UNSIGNED NULL",
        ],
        'channels' => [
            'location_id'        => "INT UNSIGNED NULL",
            'external_hotel_id'  => "VARCHAR(64) NOT NULL DEFAULT ''",
            'sync_status'        => "VARCHAR(16) NOT NULL DEFAULT 'CONFIRMED'",
            'booking_label'      => "VARCHAR(64) NOT NULL DEFAULT ''",
            'price_type'         => "VARCHAR(16) NOT NULL DEFAULT 'BASE'",
            'markup_percent'     => "DECIMAL(6,2) NOT NULL DEFAULT 0",
            'rooms_synced_at'    => "DATETIME NULL",
        ],
        'rooms' => [
            'building'            => "VARCHAR(40) NOT NULL DEFAULT ''",
            'housekeeping_status' => "VARCHAR(16) NOT NULL DEFAULT 'CLEAN'",
            'housekeeping_at'     => "DATETIME NULL",
            'hourly_enabled'     => "TINYINT(1) NOT NULL DEFAULT 0",
            'hourly_from'        => "VARCHAR(5) NOT NULL DEFAULT '08:00'",
            'hourly_to'          => "VARCHAR(5) NOT NULL DEFAULT '22:00'",
            'hourly_block_hours' => "TINYINT UNSIGNED NOT NULL DEFAULT 2",
            'hourly_step_min'    => "SMALLINT UNSIGNED NOT NULL DEFAULT 30",
            'hourly_price'       => "DECIMAL(12,2) NOT NULL DEFAULT 0",
            'hourly_price_next'  => "DECIMAL(12,2) NOT NULL DEFAULT 0",
            'direction_id'       => "INT UNSIGNED NULL",
            'full_day_only'      => "TINYINT(1) NOT NULL DEFAULT 0",
            'buffer_min'         => "SMALLINT UNSIGNED NULL",
            'min_stay_min'       => "SMALLINT UNSIGNED NULL",
            'prepay_type'        => "VARCHAR(8) NULL",
            'prepay_value'       => "DECIMAL(12,2) NULL",
        ],
        'room_types' => [
            'prepay_required' => "TINYINT(1) NOT NULL DEFAULT 0",
            'prepay_type'     => "VARCHAR(8) NOT NULL DEFAULT 'PERCENT'",
            'prepay_value'    => "DECIMAL(12,2) NOT NULL DEFAULT 30",
            'weekend_price'   => "DECIMAL(12,2) NOT NULL DEFAULT 0",
            'capacity_extra'  => "TINYINT UNSIGNED NOT NULL DEFAULT 0",
            'extra_price'     => "DECIMAL(12,2) NOT NULL DEFAULT 0",
        ],
        'bookings' => [
            'kind'            => "VARCHAR(8) NOT NULL DEFAULT 'NIGHT'",
            'time_from'       => "VARCHAR(5) NOT NULL DEFAULT ''",
            'time_to'         => "VARCHAR(5) NOT NULL DEFAULT ''",
            'lodging_total'   => "DECIMAL(12,2) NOT NULL DEFAULT 0",
            'company_id'      => "INT UNSIGNED NULL",
            'prepay_required' => "DECIMAL(12,2) NOT NULL DEFAULT 0",
            'prepay_due_at'   => "DATETIME NULL",
            'roistat_visit'   => "VARCHAR(64) NOT NULL DEFAULT ''",
            'group_id'        => "INT UNSIGNED NULL",
            'company_id'        => "INT UNSIGNED NULL",
            'payment_method_id' => "INT UNSIGNED NULL",
            'payment_option_id' => "INT UNSIGNED NULL",
            'bank_account_id'   => "INT UNSIGNED NULL",
            'b24_entity_id'     => "INT UNSIGNED NULL",
            'b24_entity_type'   => "VARCHAR(8) NOT NULL DEFAULT ''",
            'tax_rate'          => "DECIMAL(5,2) NOT NULL DEFAULT 0",
            'tax_amount'        => "DECIMAL(12,2) NOT NULL DEFAULT 0",
            'tariff_id'         => "INT UNSIGNED NULL",
            'promo_code'        => "VARCHAR(40) NOT NULL DEFAULT ''",
            'discount'          => "DECIMAL(12,2) NOT NULL DEFAULT 0",
            'extra_count'       => "TINYINT UNSIGNED NOT NULL DEFAULT 0",
            'extra_amount'      => "DECIMAL(12,2) NOT NULL DEFAULT 0",
        ],
        'guests' => [
            'b24_contact_id' => "INT UNSIGNED NULL",
        ],
        'rate_periods' => [
            'location_id' => "INT UNSIGNED NULL",
        ],
        'booking_groups' => [
            'name' => "VARCHAR(160) NOT NULL DEFAULT ''",
            'b24_entity_id'   => "INT UNSIGNED NULL",
            'b24_entity_type' => "VARCHAR(8) NOT NULL DEFAULT ''",
        ],
        'amenities' => [
            'location_id' => "INT UNSIGNED NULL",
            'icon_file'   => "VARCHAR(120) NOT NULL DEFAULT ''",
        ],
        'directions' => [
            'checkin_time'  => "VARCHAR(5) NOT NULL DEFAULT ''",
            'checkout_time' => "VARCHAR(5) NOT NULL DEFAULT ''",
        ],
        'payments' => [
            'company_id'        => "INT UNSIGNED NULL",
            'payment_method_id' => "INT UNSIGNED NULL",
            'bank_account_id'   => "INT UNSIGNED NULL",
        ],
        'locations' => [
            'company_id' => "INT UNSIGNED NULL",
            'domains'    => "VARCHAR(255) NOT NULL DEFAULT ''",
        ],
        'booking_guests' => [
            'last_name'       => "VARCHAR(80) NOT NULL DEFAULT ''",
            'first_name'      => "VARCHAR(80) NOT NULL DEFAULT ''",
            'middle_name'     => "VARCHAR(80) NOT NULL DEFAULT ''",
            'birth_date'      => "DATE NULL",
            'phone'           => "VARCHAR(32) NOT NULL DEFAULT ''",
            'doc_type'        => "VARCHAR(32) NOT NULL DEFAULT ''",
            'doc_series'      => "VARCHAR(16) NOT NULL DEFAULT ''",
            'doc_number'      => "VARCHAR(32) NOT NULL DEFAULT ''",
            'doc_issued_by'   => "VARCHAR(255) NOT NULL DEFAULT ''",
            'doc_issue_date'  => "DATE NULL",
            'country'         => "VARCHAR(80) NOT NULL DEFAULT ''",
        ],
        'staff' => [
            'position'         => "VARCHAR(160) NOT NULL DEFAULT ''",
            'b24_imported_at'  => "DATETIME NULL",
        ],
    ];

    $sqlite = [
        'objects' => [
            'capacity_places' => 'INTEGER NOT NULL DEFAULT 2',
            'extra_place'     => 'INTEGER NOT NULL DEFAULT 0',
            'area_m2'         => 'REAL NOT NULL DEFAULT 0',
            'location_id'     => 'INTEGER NULL',
        ],
        'channels' => [
            'location_id'       => 'INTEGER NULL',
            'external_hotel_id' => "TEXT NOT NULL DEFAULT ''",
            'sync_status'       => "VARCHAR(16) NOT NULL DEFAULT 'CONFIRMED'",
            'booking_label'     => "TEXT NOT NULL DEFAULT ''",
            'price_type'        => "VARCHAR(16) NOT NULL DEFAULT 'BASE'",
            'markup_percent'    => 'NUMERIC NOT NULL DEFAULT 0',
            'rooms_synced_at'   => 'DATETIME NULL',
        ],
        'rooms' => [
            'building'            => "TEXT NOT NULL DEFAULT ''",
            'housekeeping_status' => "VARCHAR(16) NOT NULL DEFAULT 'CLEAN'",
            'housekeeping_at'     => "DATETIME NULL",
            'hourly_enabled'     => 'INTEGER NOT NULL DEFAULT 0',
            'hourly_from'        => "TEXT NOT NULL DEFAULT '08:00'",
            'hourly_to'          => "TEXT NOT NULL DEFAULT '22:00'",
            'hourly_block_hours' => 'INTEGER NOT NULL DEFAULT 2',
            'hourly_step_min'    => 'INTEGER NOT NULL DEFAULT 30',
            'hourly_price'       => 'NUMERIC NOT NULL DEFAULT 0',
            'hourly_price_next'  => 'NUMERIC NOT NULL DEFAULT 0',
            'direction_id'       => 'INTEGER NULL',
            'full_day_only'      => 'INTEGER NOT NULL DEFAULT 0',
            'buffer_min'         => 'INTEGER NULL',
            'min_stay_min'       => 'INTEGER NULL',
            'prepay_type'        => 'TEXT NULL',
            'prepay_value'       => 'NUMERIC NULL',
        ],
        'room_types' => [
            'prepay_required' => 'INTEGER NOT NULL DEFAULT 0',
            'prepay_type'     => "TEXT NOT NULL DEFAULT 'PERCENT'",
            'prepay_value'    => 'NUMERIC NOT NULL DEFAULT 30',
            'weekend_price'   => 'NUMERIC NOT NULL DEFAULT 0',
            'capacity_extra'  => 'INTEGER NOT NULL DEFAULT 0',
            'extra_price'     => 'NUMERIC NOT NULL DEFAULT 0',
        ],
        'bookings' => [
            'kind'            => "TEXT NOT NULL DEFAULT 'NIGHT'",
            'time_from'       => "TEXT NOT NULL DEFAULT ''",
            'time_to'         => "TEXT NOT NULL DEFAULT ''",
            'lodging_total'   => 'NUMERIC NOT NULL DEFAULT 0',
            'company_id'      => 'INTEGER NULL',
            'prepay_required' => 'NUMERIC NOT NULL DEFAULT 0',
            'prepay_due_at'   => 'TEXT NULL',
            'roistat_visit'   => "TEXT NOT NULL DEFAULT ''",
            'group_id'        => 'INTEGER NULL',
            'company_id'        => 'INTEGER NULL',
            'payment_method_id' => 'INTEGER NULL',
            'payment_option_id' => 'INTEGER NULL',
            'bank_account_id'   => 'INTEGER NULL',
            'b24_entity_id'     => 'INTEGER NULL',
            'b24_entity_type'   => "TEXT NOT NULL DEFAULT ''",
            'tax_rate'          => 'NUMERIC NOT NULL DEFAULT 0',
            'tax_amount'        => 'NUMERIC NOT NULL DEFAULT 0',
            'tariff_id'         => 'INTEGER NULL',
            'promo_code'        => "TEXT NOT NULL DEFAULT ''",
            'discount'          => 'NUMERIC NOT NULL DEFAULT 0',
            'extra_count'       => 'INTEGER NOT NULL DEFAULT 0',
            'extra_amount'      => 'NUMERIC NOT NULL DEFAULT 0',
        ],
        'guests' => [
            'b24_contact_id' => 'INTEGER NULL',
        ],
        'rate_periods' => [
            'location_id' => 'INTEGER NULL',
        ],
        'booking_groups' => [
            'name'            => "TEXT NOT NULL DEFAULT ''",
            'b24_entity_id'   => 'INTEGER NULL',
            'b24_entity_type' => "TEXT NOT NULL DEFAULT ''",
        ],
        'amenities' => [
            'location_id' => 'INTEGER NULL',
            'icon_file'   => "TEXT NOT NULL DEFAULT ''",
        ],
        'directions' => [
            'checkin_time'  => "TEXT NOT NULL DEFAULT ''",
            'checkout_time' => "TEXT NOT NULL DEFAULT ''",
        ],
        'payments' => [
            'company_id'        => 'INTEGER NULL',
            'payment_method_id' => 'INTEGER NULL',
            'bank_account_id'   => 'INTEGER NULL',
        ],
        'locations' => [
            'company_id' => 'INTEGER NULL',
            'domains'    => "TEXT NOT NULL DEFAULT ''",
        ],
        'booking_guests' => [
            'last_name'      => "TEXT NOT NULL DEFAULT ''",
            'first_name'     => "TEXT NOT NULL DEFAULT ''",
            'middle_name'    => "TEXT NOT NULL DEFAULT ''",
            'birth_date'     => 'TEXT NULL',
            'phone'          => "TEXT NOT NULL DEFAULT ''",
            'doc_type'       => "TEXT NOT NULL DEFAULT ''",
            'doc_series'     => "TEXT NOT NULL DEFAULT ''",
            'doc_number'     => "TEXT NOT NULL DEFAULT ''",
            'doc_issued_by'  => "TEXT NOT NULL DEFAULT ''",
            'doc_issue_date' => 'TEXT NULL',
            'country'        => "TEXT NOT NULL DEFAULT ''",
        ],
        'staff' => [
            'position'        => "TEXT NOT NULL DEFAULT ''",
            'b24_imported_at' => 'TEXT NULL',
        ],
    ];

    $map = db_is_mysql() ? $mysql : $sqlite;
    foreach ($map as $table => $columns) {
        $existing = db_table_columns($pdo, $table);
        if (!$existing) {
            continue;
        }
        foreach ($columns as $column => $definition) {
            if (in_array($column, $existing, true)) {
                continue;
            }
            try {
                $pdo->exec(sprintf('ALTER TABLE %s ADD COLUMN %s %s', $table, $column, $definition));
            } catch (Throwable $e) {
                app_log('upgrade column failed', ['table' => $table, 'column' => $column, 'error' => $e->getMessage()]);
            }
        }
    }

    // Поля ФИО и названия групп расширены до 255 символов: менеджеры пишут
    // в «Имя» и «Фамилию» по несколько слов, и обрезать содержимое нельзя.
    if (db_is_mysql()) {
        $widen = [
            'guests'          => ['last_name', 'first_name', 'middle_name'],
            'booking_guests'  => ['last_name', 'first_name', 'middle_name'],
        ];
        foreach ($widen as $table => $columns) {
            $existing = db_table_columns($pdo, $table);
            if (!$existing) {
                continue;
            }
            foreach ($columns as $column) {
                if (!in_array($column, $existing, true)) {
                    continue;
                }
                try {
                    $pdo->exec(sprintf("ALTER TABLE %s MODIFY %s VARCHAR(255) NOT NULL DEFAULT ''", $table, $column));
                } catch (Throwable $e) {
                    app_log('upgrade column widening failed', [
                        'table' => $table, 'column' => $column, 'error' => $e->getMessage(),
                    ]);
                }
            }
        }
        $groupColumns = db_table_columns($pdo, 'booking_groups');
        if ($groupColumns && in_array('name', $groupColumns, true)) {
            try {
                $pdo->exec("ALTER TABLE booking_groups MODIFY name VARCHAR(255) NOT NULL DEFAULT ''");
            } catch (Throwable $e) {
                app_log('upgrade group name widening failed', ['error' => $e->getMessage()]);
            }
        }
    }

    // Выходные раньше задавались наценкой в процентах. Проценты теряли копейки
    // (5200 + 5.77% = 5500.04), поэтому цена стала абсолютной: переносим старые
    // значения один раз и обнуляем процент, чтобы миграция была безопасна к повтору.
    $typeColumns = db_table_columns($pdo, 'room_types');
    if ($typeColumns && in_array('weekend_pct', $typeColumns, true) && in_array('weekend_price', $typeColumns, true)) {
        try {
            $pdo->exec('UPDATE room_types SET weekend_price = ROUND(base_price * (1 + weekend_pct / 100), 2)
                WHERE weekend_pct > 0 AND weekend_price = 0');
            $pdo->exec('UPDATE room_types SET weekend_pct = 0 WHERE weekend_pct <> 0');
        } catch (Throwable $e) {
            app_log('upgrade weekend price failed', ['error' => $e->getMessage()]);
        }
    }

    // Раньше этаж и корпус были одним полем «Этаж / корпус». Разделяем сохранённые
    // значения «2/А» на этаж «2» и корпус «А». Нераспознанное остаётся в этаже,
    // а заполненный корпус делает миграцию безопасной к повтору.
    try {
        $rows = $pdo->query("SELECT id, floor FROM rooms
            WHERE building = '' AND floor LIKE '%/%'")->fetchAll();
        $upd = $pdo->prepare('UPDATE rooms SET floor = ?, building = ? WHERE id = ?');
        foreach ($rows as $row) {
            $parts = explode('/', (string)$row['floor'], 2);
            $floor = trim($parts[0]);
            $building = trim($parts[1] ?? '');
            if ($building === '') {
                continue;
            }
            $upd->execute([mb_substr($floor, 0, 20), mb_substr($building, 0, 40), (int)$row['id']]);
        }
    } catch (Throwable $e) {
        app_log('upgrade room building failed', ['error' => $e->getMessage()]);
    }
}

/**
 * Справочник локаций и направлений. Создаётся один раз; данные не трогает.
 */
function db_seed_catalog(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $count = (int)$pdo->query('SELECT COUNT(*) FROM locations')->fetchColumn();
    if ($count > 0) {
        return;
    }

    $locations = [
        'ENERGETIK' => 'Энергетик',
        'AVS'       => 'AVS Отель',
        'MV'        => 'УК Место Встречи',
    ];
    $directions = [
        'ENERGETIK' => [
            ['Номерной фонд', 'EF-ROOM', 'NIGHT'],
            ['Глэмпинг', 'EF-GLAMP', 'NIGHT'],
            ['Беседки и барбекю', 'EF-GAZEBO', 'HOUR'],
        ],
        'AVS' => [
            ['Номерной фонд', 'AVS-ROOM', 'NIGHT'],
            ['Victory Park', 'AVS-VP', 'HOUR'],
            ['Victory Park у озера', 'AVS-VPL', 'HOUR'],
        ],
        'MV' => [
            ['Чемоданчик', 'MV-CH', 'HOUR'],
            ['Шарташ', 'MV-SH', 'HOUR'],
        ],
    ];

    $sort = 10;
    $insLoc = $pdo->prepare('INSERT INTO locations (name, code, sort) VALUES (?,?,?)');
    $insDir = $pdo->prepare('INSERT INTO directions (location_id, name, code, kind, sort) VALUES (?,?,?,?,?)');
    foreach ($locations as $code => $name) {
        $insLoc->execute([$name, $code, $sort]);
        $locId = (int)$pdo->lastInsertId();
        $dirSort = 10;
        foreach ($directions[$code] as [$dName, $dCode, $dKind]) {
            $insDir->execute([$locId, $dName, $dCode, $dKind, $dirSort]);
            $dirSort += 10;
        }
        $sort += 10;
    }
}

function db_seed(PDO $pdo): void
{
    $hasObjects = (int)$pdo->query('SELECT COUNT(*) FROM objects')->fetchColumn();
    if ($hasObjects > 0) {
        return;
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec("INSERT INTO objects (name, address) VALUES ('База отдыха «Энергетик»', 'Московская обл.')");
        $objectId = (int)$pdo->lastInsertId();

        $types = [
            ['Стандарт', 'STD', 2, 1, 5400, 10, 1, 'Wi-Fi, ТВ, душ, кондиционер'],
            ['Стандарт комфорт', 'STDC', 2, 1, 6300, 10, 1, 'Wi-Fi, ТВ, душ, кондиционер, балкон'],
            ['Семейный', 'FAM', 2, 2, 8200, 15, 2, 'Wi-Fi, ТВ, кухня, 2 комнаты'],
            ['Люкс', 'LUX', 2, 2, 11500, 20, 2, 'Wi-Fi, ТВ, гостиная, кухня, терраса'],
            ['Домик у леса', 'CAB', 4, 2, 13800, 20, 2, 'Wi-Fi, баня, терраса, мангал'],
            ['Апартаменты', 'APT', 3, 2, 9600, 15, 2, 'Wi-Fi, кухня, стиральная машина'],
        ];

        $insType = $pdo->prepare('INSERT INTO room_types (object_id, name, code, capacity_adults, capacity_children, base_price, weekend_price, min_stay, amenities, description, sort)
            VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        $insRoom = $pdo->prepare('INSERT INTO rooms (room_type_id, name, floor, status, sort) VALUES (?,?,?,?,?)');

        $typeIds = [];
        $sort = 10;
        foreach ($types as $i => [$name, $code, $adults, $kids, $price, $pct, $minStay, $amenities]) {
            $weekendPrice = round($price * (1 + $pct / 100), 2);
            $insType->execute([$objectId, $name, $code, $adults, $kids, $price, $weekendPrice, $minStay, $amenities,
                'Просторный номер категории «' . $name . '».', $sort]);
            $typeId = (int)$pdo->lastInsertId();
            $typeIds[$code] = $typeId;
            $sort += 10;
        }

        $layout = [
            'STD'  => ['101', '102', '103', '104'],
            'STDC' => ['201', '202', '203'],
            'FAM'  => ['204', '205'],
            'LUX'  => ['301', '302'],
            'CAB'  => ['Д-1', 'Д-2', 'Д-3'],
            'APT'  => ['401', '402'],
        ];
        foreach ($layout as $code => $names) {
            foreach ($names as $n => $roomName) {
                $insRoom->execute([$typeIds[$code], $roomName, substr($roomName, 0, 1) === 'Д' ? 'Территория' : substr($roomName, 0, 1), 'ACTIVE', 100 + $n]);
            }
        }

        $today = new DateTimeImmutable('today');
        $insRate = $pdo->prepare('INSERT INTO rate_periods (room_type_id, name, date_from, date_to, price, min_stay, priority) VALUES (?,?,?,?,?,?,?)');
        // Высокий сезон: +25 % к базовой цене
        $highFrom = $today->modify('+20 days')->format('Y-m-d');
        $highTo   = $today->modify('+75 days')->format('Y-m-d');
        foreach ($typeIds as $code => $typeId) {
            $base = 0;
            foreach ($types as $t) {
                if ($t[1] === $code) {
                    $base = (float)$t[4];
                }
            }
            $insRate->execute([$typeId, 'Высокий сезон', $highFrom, $highTo, round($base * 1.25, 2), 2, 20]);
        }
        // Новогодние праздники: отдельная цена на все категории
        $insRate->execute([null, 'Новогодние праздники', '2026-12-28', '2027-01-10', 0, 2, 30]);
        $pdo->exec("DELETE FROM rate_periods WHERE name = 'Новогодние праздники'");

        $pdo->exec("INSERT INTO channels (code, name, kind, enabled, notes) VALUES
            ('OSTROVOK', 'Островок', 'OTA', 1, 'Канал продаж, обмен по API'),
            ('YANDEX', 'Яндекс.Путешествия', 'OTA', 0, 'Ожидает подключения'),
            ('SITE', 'Собственный сайт', 'SITE', 1, 'Прямые брони с формы /book')");

        $pdo->exec("INSERT INTO settings (k, v, updated_at) VALUES
            ('hotel_titles', '{\"name\":\"База отдыха «Энергетик»\",\"tagline\":\"Тишина леса, воздух и вода\"}', NOW()),
            ('payment_providers', '{\"yookassa\":{\"enabled\":false,\"shop_id\":\"\",\"secret\":\"\"},\"sbp\":{\"enabled\":false,\"shop_id\":\"\",\"secret\":\"\"}}', NOW()),
            ('b24', '{\"enabled\":false,\"webhook\":\"\"}', NOW())");

        // Первый управляющий: локальный вход (работает только на localhost или при APP_ALLOW_LOCAL_LOGIN=1)
        $st = $pdo->prepare('INSERT INTO staff (login, pass_hash, name, email, role, active) VALUES (?,?,?,?,?,1)');
        $st->execute(['admin', password_hash(env('APP_DEV_PASSWORD', 'admin12345'), PASSWORD_DEFAULT),
            'Администратор системы', env('APP_ADMIN_EMAIL', 'admin@localhost'), 'DIRECTOR']);

        // Демонстрационные гости и брони — чтобы шахматка была живой
        $guests = [
            ['Иванов', 'Пётр', 'Сергеевич', '+7 916 100-20-30', 'ivanov@example.com', 'Россия'],
            ['Смирнова', 'Анна', 'Игоревна', '+7 916 200-30-40', 'smirnova@example.com', 'Россия'],
            ['Кузнецов', 'Дмитрий', '', '+7 916 300-40-50', 'kuznetsov@example.com', 'Россия'],
            ['Петрова', 'Мария', 'Андреевна', '+7 916 400-50-60', 'petrova@example.com', 'Беларусь'],
            ['Sokolov', 'Alexey', '', '+7 916 500-60-70', 'sokolov@example.com', 'Россия'],
        ];
        $insGuest = $pdo->prepare('INSERT INTO guests (last_name, first_name, middle_name, phone, email, country) VALUES (?,?,?,?,?,?)');
        $guestIds = [];
        foreach ($guests as $g) {
            $insGuest->execute($g);
            $guestIds[] = (int)$pdo->lastInsertId();
        }

        $roomIds = $pdo->query('SELECT id, room_type_id FROM rooms ORDER BY id')->fetchAll();
        $insBooking = $pdo->prepare('INSERT INTO bookings (code, group_code, object_id, room_id, room_type_id, guest_id, date_in, date_out, adults, children, status, total, prepaid, source, channel_id, created_by, created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');

        $demo = [
            [0, -3, 2, 'CHECKIN', 10800, 5000, 'MANUAL', null],
            [1, 0, 4, 'CONFIRMED', 25200, 10000, 'SITE', 3],
            [2, 1, 3, 'CONFIRMED', 18900, 0, 'CHANNEL', 1],
            [3, 5, 2, 'PENDING', 6300, 0, 'CHANNEL', 1],
            [4, 12, 2, 'CONFIRMED', 12600, 3000, 'MANUAL', null],
            [0, 6, 7, 'CONFIRMED', 37800, 15000, 'SITE', 3],
            [2, 20, 2, 'PENDING', 16400, 0, 'MANUAL', null],
        ];
        $n = 1;
        foreach ($demo as [$gi, $from, $nights, $status, $total, $prepaid, $source, $channelId]) {
            $room = $roomIds[($n * 2) % count($roomIds)];
            $in = $today->modify(sprintf('%+d days', (int)$from))->format('Y-m-d');
            $out = $today->modify(sprintf('%+d days', (int)$from + (int)$nights))->format('Y-m-d');
            $code = 'B' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
            $insBooking->execute([$code, $code, $objectId, (int)$room['id'], (int)$room['room_type_id'], $guestIds[$gi],
                $in, $out, 2, 0, $status, $total, $prepaid, $source, $channelId, 'Демо-данные', date('Y-m-d H:i:s')]);
            $bid = (int)$pdo->lastInsertId();
            if ($prepaid > 0) {
                $pdo->prepare('INSERT INTO payments (booking_id, amount, method, status, paid_at, comment, created_by) VALUES (?,?,?,?,?,?,?)')
                    ->execute([$bid, $prepaid, 'CARD', 'PAID', date('Y-m-d H:i:s', time() - 86400 * 3), 'Предоплата', 'Демо-данные']);
            }
            $n++;
        }

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        app_log('seed failed', ['error' => $e->getMessage()]);
    }
}

function &setting_cache(): array
{
    static $cache = [];
    return $cache;
}

/** Сбросить кеш настроек: после записи настройка должна читаться из базы. */
function setting_forget(?string $key = null): void
{
    $cache = &setting_cache();
    if ($key === null) {
        $cache = [];
        return;
    }
    unset($cache[$key]);
}

function setting_get(string $key, ?string $default = null): ?string
{
    $cache = &setting_cache();
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    $stmt = db()->prepare('SELECT v FROM settings WHERE k = ?');
    $stmt->execute([$key]);
    $v = $stmt->fetchColumn();
    $cache[$key] = $v === false ? $default : (string)$v;
    return $cache[$key];
}

function setting_set(string $key, string $value): void
{
    $pdo = db();
    if (db_is_mysql()) {
        $stmt = $pdo->prepare('INSERT INTO settings (k, v, updated_at) VALUES (?,?,CURRENT_TIMESTAMP)
            ON DUPLICATE KEY UPDATE v = VALUES(v), updated_at = CURRENT_TIMESTAMP');
        $stmt->execute([$key, $value]);
        return;
    }

    $check = $pdo->prepare('SELECT COUNT(*) FROM settings WHERE k = ?');
    $check->execute([$key]);
    if ((int)$check->fetchColumn() > 0) {
        $pdo->prepare('UPDATE settings SET v = ?, updated_at = CURRENT_TIMESTAMP WHERE k = ?')
            ->execute([$value, $key]);
        return;
    }
    $pdo->prepare('INSERT INTO settings (k, v, updated_at) VALUES (?,?,CURRENT_TIMESTAMP)')
        ->execute([$key, $value]);
}

function app_log(string $message, array $context = []): void
{
    $config = $GLOBALS['APP_CONFIG'] ?? [];
    $dir = $config['storage_dir'] ?? dirname(__DIR__) . '/storage';
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    $line = json_encode([
        'ts'    => date('c'),
        'msg'   => $message,
        'ctx'   => $context,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    @file_put_contents($dir . '/app.log', $line . PHP_EOL, FILE_APPEND);
}

/* ---------- Драйвер данных: MySQL основной, SQLite — режим без MySQL ---------- */

function db_driver(): string
{
    return $GLOBALS['DB_DRIVER'] ?? 'mysql';
}

function db_is_mysql(): bool
{
    return db_driver() === 'mysql';
}

function db_port_open(string $host, int $port, float $timeout = 0.4): bool
{
    if (!in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true)) {
        return true;
    }
    $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
    if (is_resource($fp)) {
        fclose($fp);
        return true;
    }
    return false;
}

function db_data_dir(): string
{
    $config = $GLOBALS['APP_CONFIG'] ?? [];
    // /data — постоянный том платформы: переживает публикацию.
    // Остальные пути только для локального запуска.
    $candidates = DIRECTORY_SEPARATOR === '/' ? ['/data'] : [];
    if (!empty($config['storage_dir'])) {
        $candidates[] = (string)$config['storage_dir'];
    }
    $candidates[] = dirname(__DIR__) . '/storage';
    $candidates[] = sys_get_temp_dir();

    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0770, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            return $dir;
        }
    }
    return sys_get_temp_dir();
}

function db_connect_sqlite(): PDO
{
    $path = db_data_dir() . '/booking.sqlite';
    // Если база ещё не в постоянном каталоге, но лежит в прежнем месте
    // (каталог приложения), переносим её вместе с журналом WAL.
    if (!is_file($path)) {
        foreach (db_legacy_sqlite_paths() as $legacy) {
            if (!is_file($legacy) || realpath($legacy) === realpath($path)) {
                continue;
            }
            @copy($legacy, $path);
            foreach (['-wal', '-shm'] as $suffix) {
                if (is_file($legacy . $suffix)) {
                    @copy($legacy . $suffix, $path . $suffix);
                }
            }
            app_log('sqlite moved to persistent dir', ['from' => $legacy, 'to' => $path]);
            break;
        }
    }
    $pdo = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    if (method_exists($pdo, 'sqliteCreateFunction')) {
        $pdo->sqliteCreateFunction('NOW', static fn(): string => date('Y-m-d H:i:s'));
        $pdo->sqliteCreateFunction('CURDATE', static fn(): string => date('Y-m-d'));
    }
    return $pdo;
}

/** Прежние места хранения SQLite — для переноса в постоянный каталог. */
function db_legacy_sqlite_paths(): array
{
    $config = $GLOBALS['APP_CONFIG'] ?? [];
    $paths = [];
    if (!empty($config['storage_dir'])) {
        $paths[] = rtrim((string)$config['storage_dir'], '/\\') . '/booking.sqlite';
    }
    $paths[] = dirname(__DIR__) . '/storage/booking.sqlite';
    $paths[] = sys_get_temp_dir() . '/booking.sqlite';
    return $paths;
}

/**
 * Перевод MySQL-DDL в SQLite: одна схема — два диалекта.
 */
function sqlite_statements(array $schema): array
{
    $tables = [];
    $indexes = [];

    foreach ($schema as $ddl) {
        if (!preg_match('/CREATE TABLE IF NOT EXISTS\s+(\w+)/i', $ddl, $m)) {
            continue;
        }
        $table = $m[1];
        $lines = preg_split('/\n/', $ddl) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            if (preg_match('/^\s*(UNIQUE\s+)?KEY\s+(\w+)\s*\(([^)]+)\)\s*,?\s*$/i', $line, $km)) {
                $unique = trim($km[1]) !== '' ? 'UNIQUE ' : '';
                $indexes[] = sprintf('CREATE %sINDEX IF NOT EXISTS %s ON %s (%s)',
                    $unique, $km[2], $table, $km[3]);
                continue;
            }
            if (preg_match('/^\s*CONSTRAINT\s+/i', $line)) {
                continue;
            }
            $kept[] = $line;
        }
        $sql = implode("\n", $kept);

        $sql = preg_replace('/\)\s*ENGINE=[^\n]*/i', ')', $sql) ?? $sql;
        $sql = preg_replace('/,\s*\)/', ')', $sql) ?? $sql;
        $sql = preg_replace('/INT\s+UNSIGNED\s+AUTO_INCREMENT\s+PRIMARY\s+KEY/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql) ?? $sql;
        $sql = preg_replace('/TINYINT\(\d+\)\s+UNSIGNED/i', 'INTEGER', $sql) ?? $sql;
        $sql = preg_replace('/TINYINT\(\d+\)/i', 'INTEGER', $sql) ?? $sql;
        $sql = preg_replace('/BIGINT\s+UNSIGNED/i', 'INTEGER', $sql) ?? $sql;
        $sql = preg_replace('/INT\s+UNSIGNED/i', 'INTEGER', $sql) ?? $sql;
        $sql = preg_replace('/MEDIUMTEXT/i', 'TEXT', $sql) ?? $sql;
        $sql = preg_replace('/DECIMAL\(\d+,\d+\)/i', 'NUMERIC', $sql) ?? $sql;
        $sql = preg_replace('/VARCHAR\(\d+\)/i', 'TEXT', $sql) ?? $sql;
        $sql = preg_replace('/\bDATETIME\b/i', 'TEXT', $sql) ?? $sql;
        $sql = preg_replace('/\bDATE\b/i', 'TEXT', $sql) ?? $sql;
        $sql = preg_replace('/\bINT\b/i', 'INTEGER', $sql) ?? $sql;

        $tables[] = $sql;
    }

    return array_merge($tables, $indexes);
}
