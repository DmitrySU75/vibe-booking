<?php
declare(strict_types=1);

/**
 * Юрлица, банковские счета и способы оплаты.
 * Локация принадлежит ровно одному юрлицу; у юрлица локаций может быть много.
 */

function companies_all(bool $onlyActive = false): array
{
    $sql = 'SELECT * FROM companies' . ($onlyActive ? ' WHERE active = 1' : '') . ' ORDER BY sort, id';
    return db()->query($sql)->fetchAll();
}

function company_get(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM companies WHERE id = ?');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function bank_accounts_all(int $companyId, bool $onlyActive = false): array
{
    $sql = 'SELECT * FROM bank_accounts WHERE company_id = ?'
        . ($onlyActive ? ' AND active = 1' : '') . ' ORDER BY is_default DESC, id';
    $stmt = db()->prepare($sql);
    $stmt->execute([$companyId]);
    return $stmt->fetchAll();
}

function payment_methods_all(int $companyId, bool $onlyActive = false): array
{
    $sql = 'SELECT pm.*, ba.bank_name AS bank_name, ba.account AS account
        FROM payment_methods pm
        LEFT JOIN bank_accounts ba ON ba.id = pm.bank_account_id
        WHERE pm.company_id = ?' . ($onlyActive ? ' AND pm.active = 1' : '')
        . ' ORDER BY pm.sort, pm.id';
    $stmt = db()->prepare($sql);
    $stmt->execute([$companyId]);
    return $stmt->fetchAll();
}

/** Юрлицо направления: направление → локация → юрлицо. */
function company_for_direction(int $directionId): ?array
{
    $stmt = db()->prepare(
        'SELECT c.* FROM directions d
         JOIN locations l ON l.id = d.location_id
         JOIN companies c ON c.id = l.company_id
         WHERE d.id = ?'
    );
    $stmt->execute([$directionId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** Юрлицо, к которому относится объект бронирования. */
function company_for_room(int $roomId): ?array
{
    $stmt = db()->prepare(
        'SELECT c.* FROM rooms r
         JOIN directions d ON d.id = r.direction_id
         JOIN locations l ON l.id = d.location_id
         JOIN companies c ON c.id = l.company_id
         WHERE r.id = ?'
    );
    $stmt->execute([$roomId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Юрлица, которыми управляет сотрудник: через его направления.
 * Разработчик и владелец видят все.
 */
function user_company_ids(): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }
    if (user_role() === 'DEV' || is_owner()) {
        $cache = array_map('intval', array_column(companies_all(), 'id'));
        return $cache;
    }
    $uid = (int)(current_user()['id'] ?? 0);
    if ($uid <= 0) {
        return $cache = [];
    }
    $stmt = db()->prepare(
        'SELECT DISTINCT l.company_id FROM staff_directions sd
         JOIN directions d ON d.id = sd.direction_id
         JOIN locations l ON l.id = d.location_id
         WHERE sd.staff_id = ? AND l.company_id IS NOT NULL'
    );
    $stmt->execute([$uid]);
    return $cache = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function can_manage_company(int $companyId): bool
{
    if (user_role() === 'DEV' || is_owner()) {
        return true;
    }
    return in_array($companyId, user_company_ids(), true);
}

/**
 * Первичное наполнение: три юрлица, привязка локаций и разметка старых броней.
 * Выполняется один раз, дальше безопасно вызывать при каждом старте.
 */
function companies_migrate(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $count = (int)$pdo->query('SELECT COUNT(*) FROM companies')->fetchColumn();
    if ($count === 0) {
        $seed = [
            ['Энергетик', 'ЭН'],
            ['AVS Отель', 'ОТ'],
            ['Место Встречи', 'МВ'],
        ];
        $stmt = $pdo->prepare('INSERT INTO companies (name, contract_prefix, sort) VALUES (?,?,?)');
        foreach ($seed as $i => $row) {
            $stmt->execute([$row[0], $row[1], ($i + 1) * 10]);
        }
    }

    companies_backfill($pdo);
}

/**
 * Привязка локаций без юрлица и разметка старых броней.
 * Можно вызывать повторно: трогает только записи с пустым company_id.
 */
function companies_backfill(PDO $pdo): void
{
    $companies = [];
    foreach ($pdo->query('SELECT id, name FROM companies ORDER BY id')->fetchAll() as $row) {
        $companies[(int)$row['id']] = (string)$row['name'];
    }
    if (!$companies) {
        return;
    }

    $byCompany = [];
    foreach ($companies as $id => $name) {
        $byCompany[mb_strtolower($name)] = $id;
    }
    $defaultId = (int)array_key_first($companies);
    $pick = static function (string $name) use ($byCompany, $defaultId): int {
        $low = mb_strtolower($name);
        foreach ($byCompany as $companyName => $id) {
            if ($companyName !== '' && str_contains($low, $companyName)) {
                return $id;
            }
        }
        if (str_contains($low, 'энергет')) {
            return $byCompany['энергетик'] ?? $defaultId;
        }
        if (str_contains($low, 'avs') || str_contains($low, 'отель')) {
            return $byCompany['avs отель'] ?? $defaultId;
        }
        if (str_contains($low, 'встреч')) {
            return $byCompany['место встречи'] ?? $defaultId;
        }
        return $defaultId;
    };

    $locations = $pdo->query('SELECT id, name, company_id FROM locations')->fetchAll();
    $update = $pdo->prepare('UPDATE locations SET company_id = ? WHERE id = ?');
    foreach ($locations as $loc) {
        if ((int)($loc['company_id'] ?? 0) > 0) {
            continue;
        }
        $update->execute([$pick((string)$loc['name']), (int)$loc['id']]);
    }

    // Старые брони и оплаты получают юрлицо по своему объекту.
    $pdo->exec('UPDATE bookings SET company_id = (
            SELECT l.company_id FROM rooms r
            JOIN directions d ON d.id = r.direction_id
            JOIN locations l ON l.id = d.location_id
            WHERE r.id = bookings.room_id)
        WHERE company_id IS NULL');
    $pdo->exec('UPDATE payments SET company_id = (
            SELECT b.company_id FROM bookings b WHERE b.id = payments.booking_id)
        WHERE company_id IS NULL');
}
