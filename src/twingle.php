<?php
declare(strict_types=1);

/**
 * Baut die vorausgefüllte twingle.de Spendenformular-URL gemäß offiziellen tw_-Parametern.
 */
function sfv_twingle_build_url(string $baseFormUrl, int $amountEur, string $purpose, string $intentCode): string
{
    $url = trim($baseFormUrl);
    if ($url === '') {
        return '';
    }

    $params = http_build_query([
        'tw_amount' => max(1, $amountEur),
        'tw_rhythm' => 'one_time',
        'tw_target' => mb_substr(trim($purpose), 0, 120),
        'tw_cid' => $intentCode,
        'tw_lang' => 'de',
    ], '', '&', PHP_QUERY_RFC3986);

    $sep = str_contains($url, '?') ? '&' : '?';
    return $url . $sep . $params;
}

/**
 * Verarbeitet eine bestätigte twingle-Transaktion (für Webhook & Cronjob gleichermaßen).
 * Idempotent durch UNIQUE external_tx_id in donations_cache.
 */
function sfv_twingle_ingest_transaction(PDO $pdo, array $tx): array
{
    $externalTxId = trim((string) ($tx['external_tx_id'] ?? ''));
    $amountCents = (int) ($tx['amount_cents'] ?? 0);
    $cid = trim((string) ($tx['cid'] ?? ''));

    if ($externalTxId === '' || $amountCents <= 0) {
        return ['ok' => false, 'reason' => 'Ungültige Transaktionsdaten (ID oder Betrag fehlt).'];
    }

    // Duplikat-Schutz
    $dup = $pdo->prepare('SELECT id FROM donations_cache WHERE external_tx_id = :tx LIMIT 1');
    $dup->execute(['tx' => $externalTxId]);
    if ($dup->fetch()) {
        return ['ok' => true, 'duplicate' => true, 'external_tx_id' => $externalTxId];
    }

    $campaignId = (int) $pdo->query('SELECT id FROM campaigns ORDER BY is_featured DESC, id ASC LIMIT 1')->fetchColumn();
    if ($campaignId <= 0) {
        return ['ok' => false, 'reason' => 'Keine Kampagne in der Datenbank gefunden.'];
    }

    $donorName = trim((string) ($tx['donor_name'] ?? 'Online-Spender'));
    $department = trim((string) ($tx['department'] ?? 'Allgemein'));
    $itemSummary = trim((string) ($tx['item_summary'] ?? 'twingle.de Spende'));
    $itemCount = max(1, (int) ($tx['item_count'] ?? 1));
    $visibility = (string) ($tx['visibility'] ?? 'internal');
    $donatedAt = (string) ($tx['donated_at'] ?? date('Y-m-d H:i:s'));
    $matchedIntent = false;

    if ($cid !== '') {
        $intentStmt = $pdo->prepare(
            'SELECT id, campaign_id, donor_name, department, item_summary, item_count, visibility
             FROM donation_intents
             WHERE intent_code = :cid
             LIMIT 1'
        );
        $intentStmt->execute(['cid' => $cid]);
        $intent = $intentStmt->fetch();

        if ($intent) {
            $matchedIntent = true;
            $campaignId = (int) $intent['campaign_id'];
            if (!empty($intent['donor_name'])) {
                $donorName = (string) $intent['donor_name'];
            }
            if (!empty($intent['department'])) {
                $department = (string) $intent['department'];
            }
            if (!empty($intent['item_summary'])) {
                $itemSummary = (string) $intent['item_summary'];
            }
            $itemCount = max(1, (int) $intent['item_count']);
            $visibility = (string) $intent['visibility'];
        }
    }

    if (!in_array($visibility, ['public', 'internal', 'anonymous'], true)) {
        $visibility = 'internal';
    }
    if ($visibility === 'anonymous') {
        $donorName = 'Anonym';
    }

    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare(
            'INSERT INTO donations_cache (campaign_id, external_tx_id, donor_name, amount_cents, department, item_summary, item_count, visibility, source, donated_at)
             VALUES (:cid, :tx, :name, :cents, :dept, :items, :cnt, :vis, "api", :dt)'
        );
        $ins->execute([
            'cid' => $campaignId,
            'tx' => $externalTxId,
            'name' => mb_substr($donorName, 0, 160),
            'cents' => $amountCents,
            'dept' => mb_substr($department, 0, 120),
            'items' => mb_substr($itemSummary, 0, 255),
            'cnt' => $itemCount,
            'vis' => $visibility,
            'dt' => date('Y-m-d H:i:s', strtotime($donatedAt) ?: time()),
        ]);

        if ($matchedIntent) {
            $pdo->prepare(
                'UPDATE donation_intents SET status = "completed", completed_at = NOW() WHERE intent_code = :cid'
            )->execute(['cid' => $cid]);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return [
        'ok' => true,
        'duplicate' => false,
        'matched_intent' => $matchedIntent,
        'external_tx_id' => $externalTxId,
    ];
}

/**
 * Synchronisiert bezahlte Transaktionen über die twingle REST-API (für Hostinger Cronjob).
 */
function sfv_twingle_sync_api(PDO $pdo): array
{
    $apiKey = trim((string) sfv_config('donation_provider.api_key', ''));
    $baseUrl = rtrim((string) sfv_config('donation_provider.api_base_url', 'https://api.twingle.de/v1'), '/');
    $projectId = trim((string) sfv_config('donation_provider.project_id', ''));

    if ($apiKey === '') {
        return ['ok' => true, 'skipped' => true, 'reason' => 'twingle API-Key noch nicht hinterlegt.'];
    }

    $query = http_build_query(array_filter([
        'project_id' => $projectId !== '' ? $projectId : null,
        'status' => 'paid',
        'limit' => 100,
    ]));
    $endpoint = $baseUrl . '/transactions' . ($query !== '' ? '?' . $query : '');

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Authorization: Bearer ' . $apiKey,
        ],
    ]);
    $raw = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $httpCode < 200 || $httpCode >= 300) {
        return [
            'ok' => false,
            'http_code' => $httpCode,
            'error' => $curlErr !== '' ? $curlErr : 'Unerwartete Antwort von twingle API.',
        ];
    }

    $decoded = json_decode((string) $raw, true);
    $items = is_array($decoded['data'] ?? null) ? $decoded['data'] : (is_array($decoded) ? $decoded : []);

    $inserted = 0;
    $duplicates = 0;
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $txId = (string) ($item['id'] ?? $item['transaction_id'] ?? '');
        $amountCents = isset($item['amount_cents'])
            ? (int) $item['amount_cents']
            : (int) round(((float) ($item['amount'] ?? 0)) * 100);
        if ($txId === '' || $amountCents <= 0) {
            continue;
        }

        $res = sfv_twingle_ingest_transaction($pdo, [
            'external_tx_id' => 'twingle-' . $txId,
            'amount_cents' => $amountCents,
            'cid' => (string) ($item['cid'] ?? $item['campaign_id'] ?? $item['tw_cid'] ?? ''),
            'donor_name' => trim(((string) ($item['firstname'] ?? '')) . ' ' . ((string) ($item['lastname'] ?? ''))) ?: (string) ($item['donor_name'] ?? 'Online-Spender'),
            'department' => (string) ($item['department'] ?? 'Allgemein'),
            'item_summary' => (string) ($item['target'] ?? $item['purpose'] ?? 'twingle.de Spende'),
            'donated_at' => (string) ($item['created_at'] ?? $item['paid_at'] ?? date('Y-m-d H:i:s')),
        ]);

        if (!empty($res['ok']) && empty($res['duplicate'])) {
            $inserted++;
        } elseif (!empty($res['duplicate'])) {
            $duplicates++;
        }
    }

    return ['ok' => true, 'skipped' => false, 'inserted' => $inserted, 'duplicates' => $duplicates];
}
