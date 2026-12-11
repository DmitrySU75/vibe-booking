<?php
declare(strict_types=1);

/**
 * Идентификация. На платформе личность приходит от шлюза в заголовках X-Vibe-*,
 * подделать их нельзя. Локальный вход по паролю — только для разработки.
 */

function gateway_user(): ?array
{
    $id = $_SERVER['HTTP_X_VIBE_USER_ID'] ?? '';
    if (!is_string($id) || !preg_match('/^\d{1,18}$/', $id)) {
        return null;
    }
    $name = '';
    $encoded = $_SERVER['HTTP_X_VIBE_USER_NAME_ENCODED'] ?? '';
    if (is_string($encoded) && $encoded !== '') {
        $name = (string)rawurldecode($encoded);
    }
    $role = strtoupper((string)($_SERVER['HTTP_X_VIBE_USER_ROLE'] ?? ''));
    return [
        'vibe_id' => (int)$id,
        'name'    => $name !== '' ? $name : 'Сотрудник #' . $id,
        'portal_role' => $role,
    ];
}

function local_login_allowed(): bool
{
    $config = $GLOBALS['APP_CONFIG'];
    if (!empty($config['allow_local_login'])) {
        return true;
    }
    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host) ?? '';
    return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
}

function current_user(): ?array
{
    static $resolved = false;
    static $user = null;
    if ($resolved) {
        return $user;
    }
    $resolved = true;

    $gw = gateway_user();
    $pdo = db();

    if ($gw !== null) {
        $stmt = $pdo->prepare('SELECT * FROM staff WHERE vibe_user_id = ? AND active = 1');
        $stmt->execute([$gw['vibe_id']]);
        $row = $stmt->fetch();
        if (!$row) {
            // Первый администратор портала становится управляющим.
            if ($gw['portal_role'] === 'ADMIN') {
                $pdo->prepare('INSERT INTO staff (vibe_user_id, name, role, active) VALUES (?,?,?,1)')
                    ->execute([$gw['vibe_id'], $gw['name'], 'DIRECTOR']);
                $stmt->execute([$gw['vibe_id']]);
                $row = $stmt->fetch();
            } else {
                $user = ['id' => 0, 'name' => $gw['name'], 'role' => 'GUEST', 'anonymous' => true, 'via' => 'gateway'];
                return $user;
            }
        }
        if ($row) {
            $pdo->prepare('UPDATE staff SET last_seen_at = NOW() WHERE id = ?')->execute([(int)$row['id']]);
            $user = [
                'id'     => (int)$row['id'],
                'name'   => (string)($row['name'] !== '' ? $row['name'] : $gw['name']),
                'role'   => (string)$row['role'],
                'email'  => (string)$row['email'],
                'via'    => 'gateway',
                'anonymous' => false,
            ];
        }
        if ($user !== null && empty($user['anonymous']) && function_exists('audit_login_once')) {
            audit_login_once($user, 'gateway');
        }
        return $user;
    }

    // Локальный вход (только dev/локальный хост)
    $staffId = $_SESSION['staff_id'] ?? null;
    if ($staffId && local_login_allowed()) {
        $stmt = $pdo->prepare('SELECT * FROM staff WHERE id = ? AND active = 1');
        $stmt->execute([(int)$staffId]);
        $row = $stmt->fetch();
        if ($row) {
            $user = [
                'id'   => (int)$row['id'],
                'name' => (string)$row['name'],
                'role' => (string)$row['role'],
                'email' => (string)$row['email'],
                'via'  => 'local',
                'anonymous' => false,
            ];
            if (function_exists('audit_login_once')) {
                audit_login_once($user, 'local');
            }
            return $user;
        }
    }

    return null;
}

function user_role(): string
{
    $u = current_user();
    return $u['role'] ?? 'GUEST';
}

/**
 * Сохранённые в базе изменения матрицы прав: {роль: [права]}.
 * Пустое значение — берём матрицу из конфига.
 */
function permission_overrides(): array
{
    static $cache = null;
    if (is_array($cache)) {
        return $cache;
    }
    $cache = [];
    $raw = setting_get('role_permissions');
    $data = $raw ? json_decode((string)$raw, true) : null;
    if (is_array($data)) {
        foreach ($data as $role => $perms) {
            if (is_string($role) && is_array($perms)) {
                $cache[$role] = array_values(array_filter($perms, 'is_string'));
            }
        }
    }
    return $cache;
}

/**
 * Действующие права роли: конфиг + сохранённые изменения + неснимаемые права.
 */
function effective_permissions(string $role): array
{
    $base = $GLOBALS['APP_CONFIG']['permissions'][$role] ?? [];
    $overrides = permission_overrides();
    $allowed = array_key_exists($role, $overrides) ? $overrides[$role] : $base;

    foreach (($GLOBALS['APP_CONFIG']['permission_locked'][$role] ?? []) as $perm) {
        if (!in_array($perm, $allowed, true)) {
            $allowed[] = $perm;
        }
    }
    return $allowed;
}

/** Владелец приложения: его учётке доступна кнопка возврата роли Разработчик. */
function is_owner(): bool
{
    $gw = gateway_user();
    if ($gw === null) {
        return false;
    }
    $owners = array_map('intval', $GLOBALS['APP_CONFIG']['owner_vibe_ids'] ?? []);
    return in_array((int)$gw['vibe_id'], $owners, true);
}

function can(string $permission): bool
{
    $role = user_role();
    $allowed = effective_permissions($role);
    if (in_array('*', $allowed, true)) {
        return true;
    }
    if (in_array($permission, $allowed, true)) {
        return true;
    }
    // Разрешение вида "booking.edit" подразумевает "booking.view"
    if (str_ends_with($permission, '.view')) {
        $base = substr($permission, 0, -5);
        foreach (['.edit', '.create', '.cancel'] as $suffix) {
            if (in_array($base . $suffix, $allowed, true)) {
                return true;
            }
        }
    }
    return false;
}

function require_login(): void
{
    $u = current_user();
    if ($u === null || ($u['anonymous'] ?? false)) {
        // Система ещё не установлена — ведём в мастер, а не в тупик с 403.
        $installer = dirname(__DIR__) . '/install.php';
        $notInstalled = !is_file(dirname(__DIR__) . '/config.local.php')
            && !getenv('APP_CONFIG_FILE');
        if ($notInstalled && is_file($installer) && getenv('INSTALL_DISABLED') !== '1') {
            redirect('/install.php');
        }
        if (local_login_allowed()) {
            redirect('/login');
        }
        // Обычная страница, а не ошибка: человеку нужно понять, что делать.
        view('denied', ['message' => 'Нет доступа к системе. Обратитесь к управляющему.'], 'plain');
        exit;
    }
}

function require_perm(string $permission): void
{
    require_login();
    if (!can($permission)) {
        http_response_code(403);
        view('denied', ['message' => 'Недостаточно прав для этого раздела.'], 'plain');
        exit;
    }
}

function attempt_local_login(string $login, string $password): bool
{
    $stmt = db()->prepare('SELECT * FROM staff WHERE login = ? AND active = 1 LIMIT 1');
    $stmt->execute([$login]);
    $row = $stmt->fetch();
    if (!$row || !is_string($row['pass_hash']) || $row['pass_hash'] === '') {
        return false;
    }
    if (!password_verify($password, (string)$row['pass_hash'])) {
        return false;
    }
    session_regenerate_id(true);
    $_SESSION['staff_id'] = (int)$row['id'];
    return true;
}

function user_label(): string
{
    $u = current_user();
    return $u['name'] ?? 'Гость';
}
