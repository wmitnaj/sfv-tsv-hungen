<?php
declare(strict_types=1);

/**
 * Startet eine dedizierte Auth-Session (SFV_SESSION), sauber isoliert von SFV_PREVIEW.
 */
function sfv_start_auth_session(): void
{
    $sessionName = (string) sfv_config('app.session_name', 'SFV_SESSION');

    if (session_status() === PHP_SESSION_ACTIVE) {
        if (session_name() === $sessionName) {
            return;
        }
        session_write_close();
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_name($sessionName);

    $incomingId = (string) ($_COOKIE[$sessionName] ?? '');
    if ($incomingId !== '' && preg_match('/^[A-Za-z0-9,-]{16,128}$/', $incomingId)) {
        session_id($incomingId);
    } else {
        session_id(bin2hex(random_bytes(16)));
    }

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function sfv_csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function sfv_require_csrf(): void
{
    $expected = (string) ($_SESSION['csrf_token'] ?? '');
    $got = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($expected === '' || $got === '' || !hash_equals($expected, $got)) {
        sfv_error('Ungültiges Sicherheitstoken (CSRF). Bitte lade die Seite neu.', 403);
    }
}

function sfv_read_json(): array
{
    $raw = file_get_contents('php://input', false, null, 0, 65536);
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        sfv_error('Ungültiges JSON-Format.', 400);
    }
    return $decoded;
}

function sfv_hash_password(string $password): string
{
    $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    return password_hash($password, $algo);
}

function sfv_current_user(): ?array
{
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    if ($uid <= 0) {
        return null;
    }

    $stmt = sfv_db()->prepare(
        'SELECT id, name, email, department, role, status, created_at
         FROM users
         WHERE id = :id
         LIMIT 1'
    );
    $stmt->execute(['id' => $uid]);
    $user = $stmt->fetch();

    if (!$user || $user['status'] !== 'active') {
        unset($_SESSION['user_id']);
        return null;
    }

    return [
        'id' => (int) $user['id'],
        'name' => (string) $user['name'],
        'email' => (string) $user['email'],
        'department' => (string) ($user['department'] ?? ''),
        'role' => (string) $user['role'],
        'status' => (string) $user['status'],
        'created_at' => (string) $user['created_at'],
    ];
}

function sfv_require_auth(): array
{
    $user = sfv_current_user();
    if ($user === null) {
        sfv_error('Bitte melde dich zuerst an.', 401);
    }
    return $user;
}

function sfv_require_admin(): array
{
    $user = sfv_require_auth();
    if ($user['role'] !== 'admin') {
        sfv_error('Nur für den SFV-Vorstand (Admin) zugänglich.', 403);
    }
    return $user;
}
