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

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    $pdo = sfv_db();

    if ($method === 'GET') {
        sfv_require_admin();
        $rows = $pdo->query(
            'SELECT id, name, email, message, created_at
             FROM contact_messages
             ORDER BY created_at DESC, id DESC
             LIMIT 50'
        )->fetchAll();

        $messages = [];
        foreach ($rows as $r) {
            $messages[] = [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'email' => (string) $r['email'],
                'message' => (string) $r['message'],
                'date' => date('d.m.Y H:i', strtotime((string) $r['created_at'])),
            ];
        }
        sfv_json(['messages' => $messages]);
    }

    if ($method === 'POST') {
        sfv_require_csrf();
        $data = sfv_read_json();

        // Honeypot gegen Spam-Bots
        if (trim((string) ($data['website'] ?? '')) !== '') {
            sfv_json(['ok' => true, 'message' => 'Vielen Dank! Deine Nachricht wurde übermittelt.'], 201);
        }

        $now = time();
        $last = (int) ($_SESSION['last_contact_ts'] ?? 0);
        if ($last > 0 && ($now - $last) < 10) {
            sfv_error('Bitte warte einen kurzen Moment, bevor du erneut sendest.', 429);
        }

        $name = trim((string) ($data['name'] ?? ''));
        $email = strtolower(trim((string) ($data['email'] ?? '')));
        $message = trim((string) ($data['message'] ?? ''));

        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            sfv_error('Bitte gib deinen Namen an (2–120 Zeichen).', 400);
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
            sfv_error('Bitte gib eine gültige E-Mail-Adresse an.', 400);
        }
        if (mb_strlen($message) < 10 || mb_strlen($message) > 4000) {
            sfv_error('Bitte schreibe mindestens 10 Zeichen zu deinem Anliegen.', 400);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO contact_messages (name, email, message) VALUES (:n, :e, :m)'
        );
        $stmt->execute([
            'n' => $name,
            'e' => $email,
            'm' => $message,
        ]);
        $_SESSION['last_contact_ts'] = $now;

        $adminNotify = (string) sfv_config('mail.admin_notify', '');
        if ($adminNotify !== '') {
            sfv_send_mail(
                $adminNotify,
                "Neue Kontaktanfrage über SFV-Website ({$name})",
                "Name: {$name}\nE-Mail: {$email}\n\nNachricht:\n{$message}",
                $email
            );
        }

        sfv_json([
            'ok' => true,
            'id' => (int) $pdo->lastInsertId(),
            'message' => 'Vielen Dank! Deine Nachricht wurde beim SFV gespeichert.',
        ], 201);
    }

    sfv_error('Methode nicht erlaubt.', 405);
} catch (Throwable $e) {
    error_log('[SFV API contact.php] ' . $e->getMessage());
    sfv_error('Nachricht konnte nicht verarbeitet werden.', 500);
}
