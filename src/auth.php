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

/**
 * Stellt sicher, dass die Tabelle password_reset_tokens auch auf bestehenden DBs existiert.
 */
function sfv_ensure_password_reset_table(PDO $pdo): void
{
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS password_reset_tokens (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            purpose ENUM(\'invite\', \'reset\') NOT NULL DEFAULT \'reset\',
            expires_at DATETIME NOT NULL,
            used_at DATETIME DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            CONSTRAINT fk_pwreset_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            INDEX idx_pwreset_user_expires (user_id, expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
}

/**
 * Erzeugt einen einmalig gültigen Token (nur SHA-256-Hash in der DB).
 * Nutzt MySQL DATE_ADD(NOW(), ...) zur Vermeidung von Zeitzonen-Abweichungen.
 */
function sfv_create_password_token(PDO $pdo, int $userId, string $purpose = 'reset', int $ttlSeconds = 3600): string
{
    sfv_ensure_password_reset_table($pdo);

    if (!in_array($purpose, ['invite', 'reset'], true)) {
        $purpose = 'reset';
    }
    $ttl = max(60, $ttlSeconds);

    $pdo->exec('DELETE FROM password_reset_tokens WHERE expires_at < NOW()');
    $del = $pdo->prepare('DELETE FROM password_reset_tokens WHERE user_id = :uid AND used_at IS NULL');
    $del->execute(['uid' => $userId]);

    $raw = bin2hex(random_bytes(32));
    $hash = hash('sha256', $raw);

    $ins = $pdo->prepare(
        'INSERT INTO password_reset_tokens (user_id, token_hash, purpose, expires_at)
         VALUES (:uid, :hash, :purpose, DATE_ADD(NOW(), INTERVAL :ttl SECOND))'
    );
    $ins->bindValue(':uid', $userId, PDO::PARAM_INT);
    $ins->bindValue(':hash', $hash, PDO::PARAM_STR);
    $ins->bindValue(':purpose', $purpose, PDO::PARAM_STR);
    $ins->bindValue(':ttl', $ttl, PDO::PARAM_INT);
    $ins->execute();

    return $raw;
}

/**
 * Prüft einen Einmal-Token und liefert Token- + Benutzerdaten (oder null).
 */
function sfv_find_valid_password_token(PDO $pdo, string $rawToken): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/i', $rawToken)) {
        return null;
    }

    sfv_ensure_password_reset_table($pdo);
    $hash = hash('sha256', strtolower($rawToken));

    $stmt = $pdo->prepare(
        'SELECT t.id AS token_id, t.user_id, t.purpose, t.expires_at,
                u.name, u.email, u.department, u.role, u.status, u.created_at
         FROM password_reset_tokens t
         INNER JOIN users u ON u.id = t.user_id
         WHERE t.token_hash = :hash
           AND t.used_at IS NULL
           AND t.expires_at >= NOW()
           AND u.status = "active"
         LIMIT 1'
    );
    $stmt->execute(['hash' => $hash]);
    $row = $stmt->fetch();

    return $row ?: null;
}

function sfv_build_password_link(string $rawToken): string
{
    return sfv_base_url() . '/#passwort-setzen?token=' . urlencode($rawToken);
}

function sfv_send_password_link_mail(string $to, string $name, string $role, string $rawToken, string $purpose = 'invite'): bool
{
    require_once __DIR__ . '/mailer.php';

    $base = sfv_base_url();
    $link = sfv_build_password_link($rawToken);
    $roleLabel = $role === 'admin' ? 'Vorstand / Admin' : 'SFV-Mitglied';

    if ($purpose === 'invite') {
        $subject = 'Einladung zum internen Bereich – SFV TSV 1848 Hungen e.V.';
        $body = "Hallo {$name},\n\nfür dich wurde ein Zugang zum internen Bereich des Sportfördervereins TSV 1848 Hungen e.V. eingerichtet (Rolle: {$roleLabel}).\n\nBitte klicke auf den folgenden Link, um dein persönliches Passwort festzulegen (der Link ist 48 Stunden gültig):\n{$link}\n\nNach dem Festlegen kannst du dich jederzeit unter {$base}/#intern anmelden.\n\nViele Grüße\nSportförderverein TSV 1848 Hungen e.V.";
    } else {
        $subject = 'Passwort zurücksetzen – SFV TSV 1848 Hungen e.V.';
        $body = "Hallo {$name},\n\nfür dein Konto im internen Bereich des Sportfördervereins TSV 1848 Hungen e.V. wurde ein neues Passwort angefordert.\n\nÜber folgenden Link kannst du ein neues Passwort festlegen (der Link ist 60 Minuten gültig):\n{$link}\n\nFalls du diese Anfrage nicht selbst gestellt hast, kannst du diese E-Mail einfach ignorieren – dein bisheriges Passwort bleibt unverändert.\n\nViele Grüße\nSportförderverein TSV 1848 Hungen e.V.";
    }

    return sfv_send_mail($to, $subject, $body);
}
