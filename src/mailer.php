<?php
declare(strict_types=1);

/**
 * Prüft, ob SMTP-Benutzername und ein echtes Passwort in config/config.php gesetzt sind.
 */
function sfv_mail_configured(): bool
{
    $user = (string) sfv_config('mail.user', '');
    $pass = (string) sfv_config('mail.pass', '');
    return $user !== '' && $pass !== '' && !str_contains($pass, 'HIER_');
}

/**
 * Schlanker SMTP-Mailer ohne externe Abhängigkeiten (SSL-Port 465, Hostinger SMTP).
 * Gibt false zurück (ohne Exception), solange in config/config.php noch kein Passwort hinterlegt ist.
 */
function sfv_send_mail(string $to, string $subject, string $body, ?string $replyTo = null): bool
{
    $host = (string) sfv_config('mail.host', 'smtp.hostinger.com');
    $port = (int) sfv_config('mail.port', 465);
    $user = (string) sfv_config('mail.user', '');
    $pass = (string) sfv_config('mail.pass', '');
    $fromName = (string) sfv_config('mail.from_name', 'Sportförderverein TSV 1848 Hungen e.V.');

    if (!sfv_mail_configured()) {
        return false;
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }
    // RFC 2606 reservierte Test-Domain: niemals echte SMTP-Mails / Bounces erzeugen
    if (str_ends_with(strtolower($to), '.invalid')) {
        return false;
    }

    $ctx = stream_context_create([
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
        ],
    ]);

    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client("ssl://{$host}:{$port}", $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        error_log("[SFV Mailer] Connect fehlgeschlagen: {$errstr} ({$errno})");
        return false;
    }
    stream_set_timeout($fp, 8);

    $read = static function () use ($fp): string {
        $resp = '';
        while (($line = fgets($fp, 515)) !== false) {
            $resp .= $line;
            if (isset($line[3]) && $line[3] === ' ') {
                break;
            }
        }
        return $resp;
    };

    $cmd = static function (string $command, array $expect) use ($fp, $read): bool {
        fwrite($fp, $command . "\r\n");
        $resp = $read();
        $code = (int) substr($resp, 0, 3);
        if (!in_array($code, $expect, true)) {
            error_log("[SFV Mailer] SMTP Fehler auf '{$command}': " . trim($resp));
            return false;
        }
        return true;
    };

    try {
        $greet = $read();
        if ((int) substr($greet, 0, 3) !== 220) {
            error_log('[SFV Mailer] Unerwartetes Greeting: ' . trim($greet));
            return false;
        }

        $ehloHost = preg_replace('/[^a-zA-Z0-9.-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'sfv-tsv-hungen.de')) ?: 'sfv-tsv-hungen.de';
        if (!$cmd("EHLO {$ehloHost}", [250])) {
            return false;
        }
        if (!$cmd('AUTH LOGIN', [334])) {
            return false;
        }
        if (!$cmd(base64_encode($user), [334])) {
            return false;
        }
        if (!$cmd(base64_encode($pass), [235])) {
            return false;
        }
        if (!$cmd("MAIL FROM:<{$user}>", [250])) {
            return false;
        }
        if (!$cmd("RCPT TO:<{$to}>", [250, 251])) {
            return false;
        }
        if (!$cmd('DATA', [354])) {
            return false;
        }

        $encodedFrom = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $safeBody = str_replace(["\r\n", "\r"], "\n", $body);
        $safeBody = str_replace("\n", "\r\n", $safeBody);
        // Dot-stuffing gemäß RFC 5321
        $safeBody = (string) preg_replace('/^\./m', '..', $safeBody);

        $headers = [
            "Date: " . date(DATE_RFC2822),
            "From: {$encodedFrom} <{$user}>",
            "To: <{$to}>",
            "Subject: {$encodedSubject}",
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
        ];
        if ($replyTo !== null && filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            $headers[] = "Reply-To: <{$replyTo}>";
        }

        fwrite($fp, implode("\r\n", $headers) . "\r\n\r\n" . $safeBody . "\r\n.\r\n");
        $dataResp = $read();
        if ((int) substr($dataResp, 0, 3) !== 250) {
            error_log('[SFV Mailer] DATA fehlgeschlagen: ' . trim($dataResp));
            return false;
        }

        fwrite($fp, "QUIT\r\n");
        return true;
    } finally {
        fclose($fp);
    }
}
