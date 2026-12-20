<?php
declare(strict_types=1);

$appRoot = is_dir(dirname(__DIR__, 2) . '/src')
    ? dirname(__DIR__, 2)
    : dirname(__DIR__) . '/_app';

define('SFV_APP_ROOT', $appRoot);
require_once SFV_APP_ROOT . '/src/bootstrap.php';
require_once SFV_APP_ROOT . '/src/auth.php';
require_once SFV_APP_ROOT . '/src/mailer.php';

sfv_require_preview_gate();
sfv_start_auth_session();

$action = (string) ($_GET['action'] ?? 'me');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    if ($action === 'me' && $method === 'GET') {
        $user = sfv_current_user();
        sfv_json([
            'backend' => true,
            'authenticated' => $user !== null,
            'user' => $user,
            'csrf_token' => sfv_csrf_token(),
        ]);
    }

    if ($action === 'register' && $method === 'POST') {
        sfv_require_csrf();
        $data = sfv_read_json();

        $name = trim((string) ($data['name'] ?? ''));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $password = (string) ($data['password'] ?? '');
        $department = trim((string) ($data['department'] ?? ''));

        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            sfv_error('Bitte gib deinen Vor- und Nachnamen an (2–120 Zeichen).', 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
            sfv_error('Bitte gib eine gültige E-Mail-Adresse an.', 400);
        }
        if (strlen($password) < 8 || strlen($password) > 128) {
            sfv_error('Das Passwort muss mindestens 8 Zeichen lang sein.', 400);
        }
        if (mb_strlen($department) > 120) {
            $department = mb_substr($department, 0, 120);
        }

        $pdo = sfv_db();
        $check = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $check->execute(['email' => $email]);
        if ($check->fetch()) {
            sfv_error('Diese E-Mail-Adresse ist bereits registriert.', 409);
        }

        $insert = $pdo->prepare(
            'INSERT INTO users (name, email, department, password_hash, role, status)
             VALUES (:name, :email, :department, :hash, "member", "pending")'
        );
        $insert->execute([
            'name' => $name,
            'email' => $email,
            'department' => $department !== '' ? $department : null,
            'hash' => sfv_hash_password($password),
        ]);

        $adminNotify = (string) sfv_config('mail.admin_notify', '');
        if ($adminNotify !== '') {
            sfv_send_mail(
                $adminNotify,
                'Neue SFV-Registrierung wartet auf Freischaltung',
                "Hallo SFV-Vorstand,\n\neine neue Person hat sich für den internen Bereich registriert:\nName: {$name}\nE-Mail: {$email}\nAbteilung: " . ($department !== '' ? $department : '—') . "\n\nBitte prüfe den Zugang im Vorstand/Admin-Bereich."
            );
        }

        sfv_json([
            'ok' => true,
            'message' => 'Vielen Dank! Deine Registrierung ist eingegangen. Sobald der SFV-Vorstand deinen Zugang freischaltet, kannst du dich einloggen.',
        ], 201);
    }

    if ($action === 'login' && $method === 'POST') {
        sfv_require_csrf();
        $data = sfv_read_json();

        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $password = (string) ($data['password'] ?? '');

        if ($email === '' || $password === '') {
            sfv_error('Bitte E-Mail-Adresse und Passwort eingeben.', 400);
        }

        $stmt = sfv_db()->prepare(
            'SELECT id, name, email, department, password_hash, role, status, created_at
             FROM users
             WHERE email = :email
             LIMIT 1'
        );
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($password, (string) $row['password_hash'])) {
            sfv_error('E-Mail oder Passwort ist nicht korrekt.', 401);
        }

        if ($row['status'] === 'pending') {
            sfv_error('Dein Zugang wartet noch auf die Freischaltung durch den SFV-Vorstand.', 403);
        }

        if ($row['status'] === 'blocked') {
            sfv_error('Dein Zugang wurde gesperrt. Bitte wende dich an den Vorstand.', 403);
        }

        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $row['id'];
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

        $safeUser = [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'email' => (string) $row['email'],
            'department' => (string) ($row['department'] ?? ''),
            'role' => (string) $row['role'],
            'status' => (string) $row['status'],
            'created_at' => (string) $row['created_at'],
        ];

        sfv_json([
            'ok' => true,
            'authenticated' => true,
            'user' => $safeUser,
            'csrf_token' => sfv_csrf_token(),
        ]);
    }

    if ($action === 'logout' && $method === 'POST') {
        sfv_require_csrf();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();

        // Neue leere Session für frisches CSRF-Token starten
        unset($_COOKIE[session_name()]);
        sfv_start_auth_session();

        sfv_json([
            'ok' => true,
            'authenticated' => false,
            'user' => null,
            'csrf_token' => sfv_csrf_token(),
        ]);
    }

    if ($action === 'change_password' && $method === 'POST') {
        sfv_require_csrf();
        $user = sfv_require_auth();
        $data = sfv_read_json();

        $currentPassword = (string) ($data['current_password'] ?? '');
        $newPassword = (string) ($data['new_password'] ?? '');

        if ($currentPassword === '') {
            sfv_error('Bitte gib dein aktuelles Passwort ein.', 400);
        }
        if (strlen($newPassword) < 8 || strlen($newPassword) > 128) {
            sfv_error('Das neue Passwort muss mindestens 8 Zeichen lang sein.', 400);
        }

        $pdo = sfv_db();
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $user['id']]);
        $row = $stmt->fetch();

        if (!$row || !password_verify($currentPassword, (string) $row['password_hash'])) {
            sfv_error('Das aktuelle Passwort ist nicht korrekt.', 400);
        }

        $pdo->prepare('UPDATE users SET password_hash = :hash WHERE id = :id')->execute([
            'hash' => sfv_hash_password($newPassword),
            'id' => $user['id'],
        ]);

        session_regenerate_id(true);
        sfv_json([
            'ok' => true,
            'message' => 'Dein Passwort wurde erfolgreich geändert.',
        ]);
    }

    sfv_error('Unbekannte Aktion oder HTTP-Methode.', 404);
} catch (Throwable $e) {
    error_log('[SFV API auth.php] ' . $e->getMessage());
    sfv_error('Authentifizierung fehlgeschlagen. Bitte versuche es erneut.', 500);
}
