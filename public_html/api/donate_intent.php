<?php
declare(strict_types=1);

$appRoot = is_dir(dirname(__DIR__, 2) . '/src')
    ? dirname(__DIR__, 2)
    : dirname(__DIR__) . '/_app';

define('SFV_APP_ROOT', $appRoot);
require_once SFV_APP_ROOT . '/src/bootstrap.php';
require_once SFV_APP_ROOT . '/src/auth.php';
require_once SFV_APP_ROOT . '/src/twingle.php';

sfv_require_preview_gate();
sfv_start_auth_session();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sfv_error('Methode nicht erlaubt.', 405);
}

sfv_require_csrf();
$data = sfv_read_json();

try {
    $pdo = sfv_db();
    $requestedItems = $data['items'] ?? [];
    $customAmountEur = (int) ($data['custom_amount_eur'] ?? 0);
    $requestedCampaignId = (int) ($data['campaign_id'] ?? 0);

    $department = trim((string) ($data['department'] ?? 'Allgemein'));
    if ($department === '') {
        $department = 'Allgemein';
    }
    $department = mb_substr($department, 0, 120);

    $visibility = (string) ($data['visibility'] ?? 'internal');
    if (!in_array($visibility, ['public', 'internal', 'anonymous'], true)) {
        $visibility = 'internal';
    }

    $donorName = $visibility === 'anonymous'
        ? 'Anonym'
        : mb_substr(trim((string) ($data['donor_name'] ?? 'SFV-Unterstützer')), 0, 160);
    if ($donorName === '') {
        $donorName = 'Anonym';
    }

    // Gewählte Kampagne laden (oder Fallback: Hauptkampagne)
    if ($requestedCampaignId > 0) {
        $campStmt = $pdo->prepare(
            'SELECT id, title, status, external_form_url FROM campaigns WHERE id = :id LIMIT 1'
        );
        $campStmt->execute(['id' => $requestedCampaignId]);
        $camp = $campStmt->fetch();
    } else {
        $camp = $pdo->query(
            'SELECT id, title, status, external_form_url FROM campaigns ORDER BY is_featured DESC, FIELD(status, "active", "upcoming", "archived"), id ASC LIMIT 1'
        )->fetch();
    }

    if (!$camp) {
        sfv_error('Spendenaktion wurde nicht gefunden.', 404);
    }
    if ((string) ($camp['status'] ?? 'active') === 'archived') {
        sfv_error('Diese Förderaktion ist bereits abgeschlossen.', 400);
    }

    $cid = (int) $camp['id'];
    $totalCents = 0;
    $totalCount = 0;
    $itemSummary = '';

    if (is_array($requestedItems) && count($requestedItems) > 0) {
        $catalogStmt = $pdo->prepare('SELECT id, name, price_cents, total_qty, sold_offset FROM campaign_items WHERE campaign_id = :cid');
        $catalogStmt->execute(['cid' => $cid]);

        $byId = [];
        $byName = [];
        foreach ($catalogStmt->fetchAll() as $row) {
            $byId[(int) $row['id']] = $row;
            $byName[mb_strtolower((string) $row['name'])] = $row;
        }

        // Serverseitige Preisberechnung (nie Client-Summen vertrauen!)
        $summaryParts = [];

        foreach ($requestedItems as $req) {
            if (!is_array($req)) {
                continue;
            }
            $qty = max(0, min(500, (int) ($req['qty'] ?? 0)));
            if ($qty <= 0) {
                continue;
            }

            $item = null;
            if (!empty($req['id']) && isset($byId[(int) $req['id']])) {
                $item = $byId[(int) $req['id']];
            } elseif (!empty($req['name'])) {
                $key = mb_strtolower(trim((string) $req['name']));
                if (isset($byName[$key])) {
                    $item = $byName[$key];
                }
            }

            if (!$item) {
                continue;
            }

            $priceCents = (int) $item['price_cents'];
            $totalCents += $priceCents * $qty;
            $totalCount += $qty;
            $summaryParts[] = "{$qty}× " . $item['name'];
        }

        if ($totalCents <= 0 || $totalCount <= 0) {
            sfv_error('Keine gültigen Förderartikel für diese Förderaktion im Spendenkorb gefunden.', 400);
        }

        $itemSummary = mb_substr(implode(', ', $summaryParts), 0, 255);
    } elseif ($customAmountEur >= 1 && $customAmountEur <= 1000000) {
        $totalCents = $customAmountEur * 100;
        $totalCount = 1;
        $itemSummary = mb_substr('Freie Spende (' . $camp['title'] . ')', 0, 255);
    } else {
        sfv_error('Bitte wähle mindestens einen Förderartikel oder einen Spendenbetrag (ab 1 €).', 400);
    }

    $intentCode = 'sfv_' . bin2hex(random_bytes(6));

    $pdo->prepare(
        'INSERT INTO donation_intents (intent_code, campaign_id, donor_name, department, item_summary, item_count, amount_cents, visibility, status)
         VALUES (:code, :cid, :name, :dept, :items, :cnt, :cents, :vis, "pending")'
    )->execute([
        'code' => $intentCode,
        'cid' => $cid,
        'name' => $donorName,
        'dept' => $department,
        'items' => $itemSummary,
        'cnt' => $totalCount,
        'cents' => $totalCents,
        'vis' => $visibility,
    ]);

    $amountEur = (int) round($totalCents / 100);
    $baseFormUrl = trim((string) ($camp['external_form_url'] ?? ''));
    if ($baseFormUrl === '') {
        $baseFormUrl = trim((string) sfv_config('donation_provider.widget_url', ''));
    }

    if ($baseFormUrl !== '' && preg_match('#^https://#i', $baseFormUrl)) {
        $purpose = "{$camp['title']} – {$department}: {$itemSummary}";
        $redirectUrl = sfv_twingle_build_url($baseFormUrl, $amountEur, $purpose, $intentCode);
        sfv_json([
            'ok' => true,
            'mode' => 'twingle_redirect',
            'campaign_id' => $cid,
            'campaign_title' => (string) $camp['title'],
            'intent_code' => $intentCode,
            'amount_eur' => $amountEur,
            'item_summary' => $itemSummary,
            'redirect_url' => $redirectUrl,
        ], 201);
    }

    sfv_json([
        'ok' => true,
        'mode' => 'preview_saved',
        'campaign_id' => $cid,
        'campaign_title' => (string) $camp['title'],
        'intent_code' => $intentCode,
        'amount_eur' => $amountEur,
        'item_summary' => $itemSummary,
        'message' => 'Dein Spendenpaket wurde für „' . $camp['title'] . '“ vorgemerkt! Sobald twingle.de freigeschaltet und die Formular-URL im Vorstand-Tab eingetragen ist, öffnet sich hier automatisch das vorausgefüllte Spendenformular.',
    ], 201);
} catch (Throwable $e) {
    error_log('[SFV API donate_intent.php] ' . $e->getMessage());
    sfv_error('Spendenpaket konnte nicht vorbereitet werden.', 500);
}
