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

function sfv_role_label(string $role): string
{
    return match ($role) {
        'admin' => 'Vorstand / Admin',
        'guest' => 'Gast / Helfer',
        default => 'SFV-Mitglied',
    };
}

/**
 * Stellt sicher, dass users.role die Rolle 'guest' enthält und site_settings.setting_value TEXT ist.
 */
function sfv_ensure_roles_schema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }

    $col = $pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch();
    if ($col && !str_contains(strtolower((string) ($col['Type'] ?? '')), "'guest'")) {
        $pdo->exec("ALTER TABLE users MODIFY COLUMN role ENUM('guest', 'member', 'admin') NOT NULL DEFAULT 'member'");
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS site_settings (
            setting_key VARCHAR(80) NOT NULL PRIMARY KEY,
            setting_value TEXT NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $valCol = $pdo->query("SHOW COLUMNS FROM site_settings LIKE 'setting_value'")->fetch();
    if ($valCol && stripos((string) ($valCol['Type'] ?? ''), 'varchar') !== false) {
        $pdo->exec('ALTER TABLE site_settings MODIFY COLUMN setting_value TEXT NOT NULL');
    }

    $checked = true;
}

function sfv_default_role_permissions(): array
{
    return [
        'guest' => [
            'view_shifts' => true,
            'join_shifts' => true,
            'view_shift_helpers' => false,
            'view_donors' => false,
            'export_donors_csv' => false,
        ],
        'member' => [
            'view_shifts' => true,
            'join_shifts' => true,
            'view_shift_helpers' => true,
            'view_donors' => true,
            'export_donors_csv' => true,
        ],
        'admin' => [
            'view_shifts' => true,
            'join_shifts' => true,
            'view_shift_helpers' => true,
            'view_donors' => true,
            'export_donors_csv' => true,
        ],
    ];
}

function sfv_normalize_role_permissions(array $raw): array
{
    $defaults = sfv_default_role_permissions();
    $keys = ['view_shifts', 'join_shifts', 'view_shift_helpers', 'view_donors', 'export_donors_csv'];
    $out = $defaults;

    foreach (['guest', 'member'] as $role) {
        if (isset($raw[$role]) && is_array($raw[$role])) {
            foreach ($keys as $k) {
                if (array_key_exists($k, $raw[$role])) {
                    $out[$role][$k] = filter_var($raw[$role][$k], FILTER_VALIDATE_BOOLEAN);
                }
            }
        }
        if (!$out[$role]['view_shifts']) {
            $out[$role]['join_shifts'] = false;
            $out[$role]['view_shift_helpers'] = false;
        }
        if (!$out[$role]['view_donors']) {
            $out[$role]['export_donors_csv'] = false;
        }
    }

    $out['admin'] = array_fill_keys($keys, true);
    return $out;
}

function sfv_get_role_permissions(?PDO $pdo = null): array
{
    try {
        $conn = $pdo ?? sfv_db();
        $stmt = $conn->prepare('SELECT setting_value FROM site_settings WHERE setting_key = "role_permissions" LIMIT 1');
        $stmt->execute();
        $val = $stmt->fetchColumn();
        if (is_string($val) && $val !== '') {
            $decoded = json_decode($val, true);
            if (is_array($decoded)) {
                return sfv_normalize_role_permissions($decoded);
            }
        }
    } catch (Throwable $_e) {
        // Fallback auf Standardwerte, falls Tabelle/Zeile noch fehlt
    }

    return sfv_default_role_permissions();
}

function sfv_save_role_permissions(PDO $pdo, array $input): array
{
    sfv_ensure_roles_schema($pdo);
    $normalized = sfv_normalize_role_permissions($input);
    $json = json_encode($normalized, JSON_UNESCAPED_UNICODE);

    $stmt = $pdo->prepare(
        'INSERT INTO site_settings (setting_key, setting_value)
         VALUES ("role_permissions", :v)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $stmt->execute(['v' => $json]);

    return $normalized;
}

function sfv_user_permissions(array $user, ?PDO $pdo = null): array
{
    $role = (string) ($user['role'] ?? 'guest');
    $all = sfv_get_role_permissions($pdo);
    return $all[$role] ?? sfv_default_role_permissions()['guest'];
}

function sfv_user_can(array $user, string $perm, ?PDO $pdo = null): bool
{
    $perms = sfv_user_permissions($user, $pdo);
    return !empty($perms[$perm]);
}

function sfv_current_user(): ?array
{
    $uid = (int) ($_SESSION['user_id'] ?? 0);
    if ($uid <= 0) {
        return null;
    }

    $pdo = sfv_db();
    $stmt = $pdo->prepare(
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

    $safe = [
        'id' => (int) $user['id'],
        'name' => (string) $user['name'],
        'email' => (string) $user['email'],
        'department' => (string) ($user['department'] ?? ''),
        'role' => (string) $user['role'],
        'status' => (string) $user['status'],
        'created_at' => (string) $user['created_at'],
    ];
    $safe['permissions'] = sfv_user_permissions($safe, $pdo);
    return $safe;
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
    $roleLabel = sfv_role_label($role);

    if ($purpose === 'invite') {
        $subject = 'Einladung zum internen Bereich – SFV TSV 1848 Hungen e.V.';
        $body = "Hallo {$name},\n\nfür dich wurde ein Zugang zum internen Bereich des Sportfördervereins TSV 1848 Hungen e.V. eingerichtet (Rolle: {$roleLabel}).\n\nBitte klicke auf den folgenden Link, um dein persönliches Passwort festzulegen (der Link ist 48 Stunden gültig):\n{$link}\n\nNach dem Festlegen kannst du dich jederzeit unter {$base}/#intern anmelden.\n\nViele Grüße\nSportförderverein TSV 1848 Hungen e.V.";
    } else {
        $subject = 'Passwort zurücksetzen – SFV TSV 1848 Hungen e.V.';
        $body = "Hallo {$name},\n\nfür dein Konto im internen Bereich des Sportfördervereins TSV 1848 Hungen e.V. wurde ein neues Passwort angefordert.\n\nÜber folgenden Link kannst du ein neues Passwort festlegen (der Link ist 60 Minuten gültig):\n{$link}\n\nFalls du diese Anfrage nicht selbst gestellt hast, kannst du diese E-Mail einfach ignorieren – dein bisheriges Passwort bleibt unverändert.\n\nViele Grüße\nSportförderverein TSV 1848 Hungen e.V.";
    }

    return sfv_send_mail($to, $subject, $body);
}

/**
 * Stellt sicher, dass die Tabelle admin_audit_log auch auf bestehenden DBs existiert.
 */
function sfv_ensure_audit_table(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS admin_audit_log (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            actor_id INT UNSIGNED DEFAULT NULL,
            actor_name VARCHAR(120) NOT NULL,
            category VARCHAR(40) NOT NULL,
            action_key VARCHAR(60) NOT NULL,
            summary VARCHAR(255) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_audit_created (created_at),
            INDEX idx_audit_cat (category, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $done = true;
}

/**
 * Protokolliert eine schreibende Vorstands-Aktion (DSGVO-sparend: ohne Passwörter/IPs).
 * Begrenzt die Tabelle automatisch auf die neuesten 500 Einträge.
 */
function sfv_log_admin_action(PDO $pdo, array $admin, string $category, string $actionKey, string $summary): void
{
    try {
        sfv_ensure_audit_table($pdo);

        $actorId = isset($admin['id']) ? (int) $admin['id'] : null;
        $actorName = mb_substr(trim((string) ($admin['name'] ?? 'Admin')), 0, 120);
        if ($actorName === '') {
            $actorName = 'Admin';
        }
        $cat = mb_substr(trim($category), 0, 40);
        $act = mb_substr(trim($actionKey), 0, 60);
        $sum = mb_substr(trim($summary), 0, 255);

        $stmt = $pdo->prepare(
            'INSERT INTO admin_audit_log (actor_id, actor_name, category, action_key, summary, created_at)
             VALUES (:aid, :aname, :cat, :act, :sum, :ts)'
        );
        $stmt->execute([
            'aid' => ($actorId !== null && $actorId > 0) ? $actorId : null,
            'aname' => $actorName,
            'cat' => $cat,
            'act' => $act,
            'sum' => $sum,
            'ts' => date('Y-m-d H:i:s'),
        ]);

        // Automatisch auf die neuesten 500 Einträge begrenzen
        $pdo->exec(
            'DELETE FROM admin_audit_log
             WHERE id NOT IN (
                 SELECT id FROM (
                     SELECT id FROM admin_audit_log ORDER BY id DESC LIMIT 500
                 ) AS keep_ids
             )'
        );
    } catch (Throwable $e) {
        error_log('[SFV Audit] ' . $e->getMessage());
    }
}

/**
 * Liest das Vorstands-Protokoll (neueste zuerst) mit optionalem Bereichs- und Textfilter.
 */
function sfv_fetch_audit_log(PDO $pdo, string $category = '', string $search = '', int $limit = 200): array
{
    sfv_ensure_audit_table($pdo);

    $allowedCats = ['users', 'donations', 'campaigns', 'news', 'events', 'settings'];
    $lim = max(1, min(500, $limit));
    $where = [];
    $params = [];

    if ($category !== '' && in_array($category, $allowedCats, true)) {
        $where[] = 'category = :cat';
        $params['cat'] = $category;
    }

    $q = trim($search);
    if ($q !== '') {
        $where[] = '(actor_name LIKE :q1 OR summary LIKE :q2)';
        $like = '%' . $q . '%';
        $params['q1'] = $like;
        $params['q2'] = $like;
    }

    $sql = 'SELECT id, actor_name, category, action_key, summary, created_at
            FROM admin_audit_log';
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY id DESC LIMIT ' . $lim;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $out = [];
    foreach ($rows as $r) {
        $out[] = [
            'id' => (int) $r['id'],
            'date' => date('d.m.Y H:i', strtotime((string) $r['created_at'])),
            'actor_name' => (string) $r['actor_name'],
            'category' => (string) $r['category'],
            'action_key' => (string) $r['action_key'],
            'summary' => (string) $r['summary'],
        ];
    }

    return $out;
}
