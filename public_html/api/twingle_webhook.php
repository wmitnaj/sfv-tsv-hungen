<?php
declare(strict_types=1);

$appRoot = is_dir(dirname(__DIR__, 2) . '/src')
    ? dirname(__DIR__, 2)
    : dirname(__DIR__) . '/_app';

define('SFV_APP_ROOT', $appRoot);
require_once SFV_APP_ROOT . '/src/bootstrap.php';
require_once SFV_APP_ROOT . '/src/auth.php';
require_once SFV_APP_ROOT . '/src/twingle.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sfv_error('Methode nicht erlaubt.', 405);
}

$secret = trim((string) sfv_config('donation_provider.webhook_secret', ''));
if ($secret === '') {
    sfv_error('Webhook ist noch nicht konfiguriert.', 503);
}

$got = (string) ($_SERVER['HTTP_X_WEBHOOK_TOKEN'] ?? ($_GET['token'] ?? ''));
if ($got === '' || !hash_equals($secret, $got)) {
    sfv_error('Unauthorized', 403);
}

try {
    $data = sfv_read_json();
    $txId = (string) ($data['transaction_id'] ?? $data['id'] ?? '');
    $amountCents = isset($data['amount_cents'])
        ? (int) $data['amount_cents']
        : (int) round(((float) ($data['amount'] ?? 0)) * 100);

    $result = sfv_twingle_ingest_transaction(sfv_db(), [
        'external_tx_id' => $txId !== '' ? 'twingle-' . $txId : '',
        'amount_cents' => $amountCents,
        'cid' => (string) ($data['tw_cid'] ?? $data['cid'] ?? ''),
        'donor_name' => (string) ($data['donor_name'] ?? trim(((string) ($data['firstname'] ?? '')) . ' ' . ((string) ($data['lastname'] ?? '')))),
        'department' => (string) ($data['department'] ?? 'Allgemein'),
        'item_summary' => (string) ($data['target'] ?? $data['purpose'] ?? 'twingle.de Spende'),
        'visibility' => (string) ($data['visibility'] ?? 'internal'),
        'donated_at' => (string) ($data['paid_at'] ?? $data['created_at'] ?? date('Y-m-d H:i:s')),
    ]);

    if (empty($result['ok'])) {
        sfv_error((string) ($result['reason'] ?? 'Transaktion abgelehnt.'), 400);
    }

    sfv_json($result);
} catch (Throwable $e) {
    error_log('[SFV Webhook twingle] ' . $e->getMessage());
    sfv_error('Webhook-Verarbeitung fehlgeschlagen.', 500);
}
