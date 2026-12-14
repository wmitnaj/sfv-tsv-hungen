<?php
/**
 * Konfigurationsvorlage für Hostinger (PHP 8.2/8.3 + MySQL).
 *
 * Anleitung:
 * 1. Datei kopieren nach: config/config.php
 * 2. Zugangsdaten eintragen (config/config.php steht in .gitignore und landet NICHT im Git-Repo!)
 */

return [
    'app' => [
        'env' => 'production', // 'local' | 'production'
        'base_url' => 'https://sfv-tsv-hungen.de',
        'session_name' => 'SFV_SESSION',
    ],

    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'u000000000_sfv_hungen',
        'user' => 'u000000000_sfv_user',
        'pass' => 'HIER_SICHERES_DB_PASSWORT_EINTRAGEN',
        'charset' => 'utf8mb4',
    ],

    'donation_provider' => [
        'type' => 'twingle', // 'twingle' | 'betterplace'
        'project_id' => '',
        'api_key' => '',
        'widget_url' => '',
    ],

    'mail' => [
        'host' => 'smtp.hostinger.com',
        'port' => 465,
        'encryption' => 'ssl',
        'user' => 'info@sfv-tsv-hungen.de',
        'pass' => 'HIER_MAIL_PASSWORT_EINTRAGEN',
        'from_name' => 'Sportförderverein TSV Hungen',
        'admin_notify' => 'vorstand@sfv-tsv-hungen.de',
    ],
];
