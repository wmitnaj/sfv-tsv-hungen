<?php
declare(strict_types=1);

if (!defined('SFV_APP_ROOT')) {
    define('SFV_APP_ROOT', dirname(__DIR__));
}

date_default_timezone_set('Europe/Berlin');
error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once __DIR__ . '/response.php';
require_once __DIR__ . '/db.php';

/**
 * Lädt Konfigurationswerte aus config/config.php (Dot-Notation z. B. 'db.host').
 */
function sfv_config(?string $key = null, mixed $default = null): mixed
{
    static $config = null;

    if ($config === null) {
        $configFile = SFV_APP_ROOT . '/config/config.php';
        if (!is_file($configFile)) {
            throw new RuntimeException('Konfigurationsdatei config/config.php fehlt.');
        }
        $loaded = require $configFile;
        if (!is_array($loaded)) {
            throw new RuntimeException('Ungültige Konfigurationsdatei.');
        }
        $config = $loaded;
    }

    if ($key === null || $key === '') {
        return $config;
    }

    $cursor = $config;
    foreach (explode('.', $key) as $segment) {
        if (!is_array($cursor) || !array_key_exists($segment, $cursor)) {
            return $default;
        }
        $cursor = $cursor[$segment];
    }

    return $cursor;
}

/**
 * Ermittelt die aktuelle Basis-URL: Auf der Vorschau-Subdomain (mit .preview_gate)
 * wird automatisch der aktuelle Host verwendet, sonst app.base_url aus config.php.
 */
function sfv_base_url(): string
{
    if (is_file(SFV_APP_ROOT . '/.preview_gate')) {
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($host !== '' && preg_match('/^[a-z0-9.-]+(:[0-9]{1,5})?$/i', $host)) {
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
            return ($isHttps ? 'https://' : 'http://') . $host;
        }
    }

    return rtrim((string) sfv_config('app.base_url', 'https://sfv-tsv-hungen.de'), '/');
}

/**
 * Auf der Vorschau-Subdomain liegt die Marker-Datei .preview_gate im App-Root.
 * Wenn sie existiert, müssen API-Aufrufe eine gültige Vorschau-Session haben.
 */
function sfv_require_preview_gate(): void
{
    if (!is_file(SFV_APP_ROOT . '/.preview_gate')) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_name('SFV_PREVIEW');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    if (empty($_SESSION['sfv_preview_ok'])) {
        sfv_error('Vorschau-Login erforderlich.', 401);
    }

    // Session-Lock direkt wieder freigeben für parallele Requests
    session_write_close();
}
