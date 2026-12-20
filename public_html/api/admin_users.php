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
$admin = sfv_require_admin();

function sfv_list_users_payload(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT id, name, email, department, role, status, created_at
         FROM users
         ORDER BY FIELD(status, "pending", "active", "blocked"), created_at DESC'
    )->fetchAll();

    $pending = [];
    $users = [];
    foreach ($rows as $r) {
        $entry = [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'email' => (string) $r['email'],
            'department' => (string) ($r['department'] ?? ''),
            'role' => (string) $r['role'],
            'status' => (string) $r['status'],
            'created_at' => date('d.m.Y H:i', strtotime((string) $r['created_at'])),
        ];
        $users[] = $entry;
        if ($entry['status'] === 'pending') {
            $pending[] = $entry;
        }
    }

    return [
        'pending' => $pending,
        'users' => $users,
        'role_permissions' => sfv_get_role_permissions($pdo),
    ];
}

try {
    $pdo = sfv_db();
    sfv_ensure_roles_schema($pdo);
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

    if ($method === 'GET') {
        sfv_json(sfv_list_users_payload($pdo));
    }

    if ($method === 'POST') {
        sfv_require_csrf();
        $data = sfv_read_json();
        $action = (string) ($data['action'] ?? '');

        if ($action === 'update_role_permissions') {
            $perms = is_array($data['permissions'] ?? null) ? $data['permissions'] : [];
            $saved = sfv_save_role_permissions($pdo, $perms);
            sfv_log_admin_action($pdo, $admin, 'users', 'update_role_permissions', 'Rollen & Rechte für Gast / Mitglied aktualisiert');
            sfv_json([
                'ok' => true,
                'role_permissions' => $saved,
            ]);
        }

        if ($action === 'create_user') {
            $name = trim((string) ($data['name'] ?? ''));
            $email = strtolower(trim((string) ($data['email'] ?? '')));
            $department = trim((string) ($data['department'] ?? ''));
            $role = (string) ($data['role'] ?? 'member');
            $password = (string) ($data['password'] ?? '');

            if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
                sfv_error('Bitte gib Vor- und Nachnamen an (2–120 Zeichen).', 400);
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
                sfv_error('Bitte gib eine gültige E-Mail-Adresse an.', 400);
            }
            if (mb_strlen($department) > 120) {
                $department = mb_substr($department, 0, 120);
            }
            if (!in_array($role, ['guest', 'member', 'admin'], true)) {
                $role = 'member';
            }

            $inviteMode = $password === '';
            if (!$inviteMode && (strlen($password) < 8 || strlen($password) > 128)) {
                sfv_error('Das Start-Passwort muss mindestens 8 Zeichen lang sein.', 400);
            }

            $chk = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
            $chk->execute(['email' => $email]);
            if ($chk->fetch()) {
                sfv_error('Diese E-Mail-Adresse ist bereits registriert.', 409);
            }

            $initialPassword = $inviteMode ? bin2hex(random_bytes(24)) : $password;

            $pdo->prepare(
                'INSERT INTO users (name, email, department, password_hash, role, status)
                 VALUES (:name, :email, :department, :hash, :role, "active")'
            )->execute([
                'name' => $name,
                'email' => $email,
                'department' => $department !== '' ? $department : null,
                'hash' => sfv_hash_password($initialPassword),
                'role' => $role,
            ]);
            $newId = (int) $pdo->lastInsertId();

            $fallbackLink = null;
            if ($inviteMode) {
                $token = sfv_create_password_token($pdo, $newId, 'invite', 172800);
                $mailSent = sfv_send_password_link_mail($email, $name, $role, $token, 'invite');
                if (!$mailSent) {
                    $fallbackLink = sfv_build_password_link($token);
                }
            } else {
                $mailSent = sfv_send_mail(
                    $email,
                    'Dein SFV-Zugang wurde angelegt',
                    "Hallo {$name},\n\nfür dich wurde ein Zugang zum internen Bereich des Sportfördervereins TSV 1848 Hungen e.V. eingerichtet.\nRolle: " . sfv_role_label($role) . "\n\nDu kannst dich unter " . sfv_base_url() . "/#intern mit deinem Start-Passwort anmelden und es dort jederzeit ändern."
                );
            }

            sfv_log_admin_action($pdo, $admin, 'users', 'create_user', "Neuen Zugang angelegt: {$name} ({$email}) als " . sfv_role_label($role));

            $payload = sfv_list_users_payload($pdo);
            $payload['ok'] = true;
            $payload['user_id'] = $newId;
            $payload['invite_mode'] = $inviteMode;
            $payload['mail_sent'] = $mailSent;
            $payload['fallback_link'] = $fallbackLink;
            sfv_json($payload, 201);
        }

        $userId = (int) ($data['user_id'] ?? 0);

        if ($userId <= 0) {
            sfv_error('Ungültige Benutzer-ID.', 400);
        }

        $targetStmt = $pdo->prepare('SELECT id, name, email, role, status FROM users WHERE id = :id LIMIT 1');
        $targetStmt->execute(['id' => $userId]);
        $target = $targetStmt->fetch();
        if (!$target) {
            sfv_error('Benutzer wurde nicht gefunden.', 404);
        }

        $mailSent = null;
        $fallbackLink = null;
        $targetEmail = null;

        if ($action === 'approve') {
            $approveRole = (string) ($data['role'] ?? '');
            if (in_array($approveRole, ['guest', 'member', 'admin'], true)) {
                $pdo->prepare('UPDATE users SET status = "active", role = :role WHERE id = :id')->execute(['role' => $approveRole, 'id' => $userId]);
                $finalRole = $approveRole;
            } else {
                $pdo->prepare('UPDATE users SET status = "active" WHERE id = :id')->execute(['id' => $userId]);
                $finalRole = (string) $target['role'];
            }
            $mailSent = sfv_send_mail(
                (string) $target['email'],
                'Dein SFV-Zugang wurde freigeschaltet',
                "Hallo {$target['name']},\n\ndein Zugang zum internen Bereich des Sportfördervereins TSV 1848 Hungen e.V. wurde soeben durch den Vorstand freigeschaltet (Rolle: " . sfv_role_label($finalRole) . ").\n\nDu kannst dich ab sofort unter " . sfv_base_url() . "/#intern anmelden."
            );
            sfv_log_admin_action($pdo, $admin, 'users', 'approve', "Zugang freigeschaltet: {$target['name']} ({$target['email']}) als " . sfv_role_label($finalRole));
        } elseif ($action === 'resend_invite') {
            if ($target['status'] !== 'active') {
                sfv_error('Nur für aktive Benutzer kann ein Einladungs-Link gesendet werden.', 400);
            }
            $token = sfv_create_password_token($pdo, $userId, 'invite', 172800);
            $mailSent = sfv_send_password_link_mail(
                (string) $target['email'],
                (string) $target['name'],
                (string) $target['role'],
                $token,
                'invite'
            );
            $targetEmail = (string) $target['email'];
            if (!$mailSent) {
                $fallbackLink = sfv_build_password_link($token);
            }
            sfv_log_admin_action($pdo, $admin, 'users', 'resend_invite', "Neuen 48h-Passwort-Link erzeugt für {$target['name']} ({$target['email']})");
        } elseif ($action === 'reject') {
            if ($target['status'] !== 'pending') {
                sfv_error('Nur wartende Registrierungen können abgelehnt werden.', 400);
            }
            $pdo->prepare('DELETE FROM users WHERE id = :id AND status = "pending"')->execute(['id' => $userId]);
            sfv_log_admin_action($pdo, $admin, 'users', 'reject', "Registrierung abgelehnt: {$target['name']} ({$target['email']})");
        } elseif ($action === 'block') {
            if ($userId === $admin['id']) {
                sfv_error('Du kannst deinen eigenen Admin-Zugang nicht sperren.', 400);
            }
            $pdo->prepare('UPDATE users SET status = "blocked" WHERE id = :id')->execute(['id' => $userId]);
            sfv_log_admin_action($pdo, $admin, 'users', 'block', "Zugang gesperrt: {$target['name']} ({$target['email']})");
        } elseif ($action === 'unblock') {
            $pdo->prepare('UPDATE users SET status = "active" WHERE id = :id')->execute(['id' => $userId]);
            sfv_log_admin_action($pdo, $admin, 'users', 'unblock', "Zugang wieder aktiviert: {$target['name']} ({$target['email']})");
        } elseif ($action === 'delete') {
            if ($userId === $admin['id']) {
                sfv_error('Du kannst deinen eigenen Admin-Zugang nicht löschen.', 400);
            }
            $pdo->prepare('DELETE FROM users WHERE id = :id')->execute(['id' => $userId]);
            sfv_log_admin_action($pdo, $admin, 'users', 'delete', "Benutzer dauerhaft gelöscht: {$target['name']} ({$target['email']})");
        } elseif ($action === 'set_role') {
            $role = (string) ($data['role'] ?? '');
            if (!in_array($role, ['guest', 'member', 'admin'], true)) {
                sfv_error('Ungültige Rolle.', 400);
            }
            if ($userId === $admin['id'] && $role !== 'admin') {
                sfv_error('Du kannst dir die Admin-Rolle nicht selbst entziehen.', 400);
            }
            if ($target['role'] === 'admin' && $role !== 'admin') {
                $adminCount = (int) $pdo->query('SELECT COUNT(*) FROM users WHERE role = "admin" AND status = "active"')->fetchColumn();
                if ($adminCount <= 1) {
                    sfv_error('Mindestens ein aktiver Admin muss bestehen bleiben.', 400);
                }
            }
            $pdo->prepare('UPDATE users SET role = :role WHERE id = :id')->execute(['role' => $role, 'id' => $userId]);
            sfv_log_admin_action($pdo, $admin, 'users', 'set_role', "Rolle geändert: {$target['name']} → " . sfv_role_label($role));
        } else {
            sfv_error('Unbekannte Admin-Aktion.', 400);
        }

        $payload = sfv_list_users_payload($pdo);
        $payload['ok'] = true;
        if ($mailSent !== null) {
            $payload['mail_sent'] = $mailSent;
        }
        if ($fallbackLink !== null) {
            $payload['fallback_link'] = $fallbackLink;
        }
        if ($targetEmail !== null) {
            $payload['target_email'] = $targetEmail;
        }
        sfv_json($payload);
    }

    sfv_error('Methode nicht erlaubt.', 405);
} catch (Throwable $e) {
    error_log('[SFV API admin_users.php] ' . $e->getMessage());
    sfv_error('Benutzerverwaltung konnte nicht aktualisiert werden.', 500);
}
