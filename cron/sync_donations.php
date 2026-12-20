<?php
declare(strict_types=1);

/**
 * Hostinger Cronjob (z. B. alle 10 Minuten):
 *   /usr/bin/php /home/u165928037/domains/sfv-tsv-hungen.de/cron/sync_donations.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Nur per CLI/Cronjob ausführbar.\n");
}

define('SFV_APP_ROOT', dirname(__DIR__));
require_once SFV_APP_ROOT . '/src/bootstrap.php';
require_once SFV_APP_ROOT . '/src/twingle.php';

try {
    $result = sfv_twingle_sync_api(sfv_db());
    echo json_encode(['timestamp' => date(DATE_ATOM), 'result' => $result], JSON_UNESCAPED_UNICODE) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, '[SFV Cron] Fehler: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
