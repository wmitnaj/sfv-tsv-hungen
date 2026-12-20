<?php
declare(strict_types=1);

$appRoot = is_dir(dirname(__DIR__, 2) . '/src')
    ? dirname(__DIR__, 2)
    : dirname(__DIR__) . '/_app';

define('SFV_APP_ROOT', $appRoot);
require_once SFV_APP_ROOT . '/src/bootstrap.php';

// Auf der Vorschau-Subdomain gilt zusätzlich der Vorschau-Login
sfv_require_preview_gate();

try {
    $pdo = sfv_db();

    // 1. Alle Kampagnen laden
    $campaignsRaw = $pdo->query(
        'SELECT id, slug, title, subtitle, goal_cents, offline_cents, provider, external_project_id, external_form_url, visual_type, is_featured, status
         FROM campaigns
         ORDER BY is_featured DESC, FIELD(status, "active", "upcoming", "archived"), id ASC'
    )->fetchAll();

    // Aggregierte Spenden-Summen je Kampagne aus donations_cache
    // Hinweis: api_cents trennt Online-Spenden von Offline-Spenden, damit offline_cents nicht doppelt gezählt wird.
    $totalsByCampaign = [];
    $totalsStmt = $pdo->query(
        'SELECT campaign_id,
                COUNT(*) AS tx_count,
                COALESCE(SUM(amount_cents), 0) AS total_cents,
                COALESCE(SUM(CASE WHEN source = "api" THEN amount_cents ELSE 0 END), 0) AS api_cents,
                COALESCE(SUM(item_count), 0) AS total_items
         FROM donations_cache
         GROUP BY campaign_id'
    );
    foreach ($totalsStmt->fetchAll() as $row) {
        $totalsByCampaign[(int) $row['campaign_id']] = [
            'tx_count' => (int) $row['tx_count'],
            'total_cents' => (int) $row['total_cents'],
            'api_cents' => (int) $row['api_cents'],
            'total_items' => (int) $row['total_items'],
        ];
    }

    // Alle Bauteile / Spendenpakete je Kampagne vorab laden
    $itemsByCampaign = [];
    $allItemsStmt = $pdo->query(
        'SELECT id, campaign_id, name, price_cents, total_qty, sold_offset, icon_key, sort_order
         FROM campaign_items
         ORDER BY sort_order ASC, id ASC'
    );
    foreach ($allItemsStmt->fetchAll() as $itRow) {
        $itCid = (int) $itRow['campaign_id'];
        $itemsByCampaign[$itCid][] = [
            'id' => (int) $itRow['id'],
            'campaign_id' => $itCid,
            'name' => (string) $itRow['name'],
            'price' => (int) round(((int) $itRow['price_cents']) / 100),
            'total' => (int) $itRow['total_qty'],
            'sold' => (int) $itRow['sold_offset'],
            'icon_key' => (string) ($itRow['icon_key'] ?? 'brick'),
            'sort_order' => (int) ($itRow['sort_order'] ?? 0),
        ];
    }

    $campaigns = [];
    $featured = null;
    foreach ($campaignsRaw as $c) {
        $cid = (int) $c['id'];
        $agg = $totalsByCampaign[$cid] ?? ['tx_count' => 0, 'total_cents' => 0, 'api_cents' => 0, 'total_items' => 0];
        $goalEur = round(((int) $c['goal_cents']) / 100, 2);
        $raisedEur = round((((int) $c['offline_cents']) + $agg['api_cents']) / 100, 2);
        $pct = $goalEur > 0 ? min(100, (int) round(($raisedEur / $goalEur) * 100)) : 0;

        $entry = [
            'id' => $cid,
            'slug' => (string) $c['slug'],
            'title' => (string) $c['title'],
            'subtitle' => (string) ($c['subtitle'] ?? ''),
            'goal_eur' => $goalEur,
            'raised_eur' => $raisedEur,
            'pct' => $pct,
            'donors_count' => $agg['tx_count'],
            'parts_count' => $agg['total_items'],
            'provider' => (string) $c['provider'],
            'external_project_id' => (string) ($c['external_project_id'] ?? ''),
            'external_form_url' => (string) ($c['external_form_url'] ?? ''),
            'visual_type' => (string) $c['visual_type'],
            'is_featured' => ((int) $c['is_featured']) === 1,
            'status' => (string) $c['status'],
            'items' => $itemsByCampaign[$cid] ?? [],
        ];
        $campaigns[] = $entry;
        if ($featured === null && $entry['is_featured']) {
            $featured = $entry;
        }
    }

    if ($featured === null && !empty($campaigns)) {
        $featured = $campaigns[0];
    }

    $items = [];
    $departmentTable = [];
    $publicWall = [];
    $ticker = [];

    if ($featured !== null) {
        $fid = $featured['id'];

        // 2. Bauteile der Hauptkampagne
        $itemsStmt = $pdo->prepare(
            'SELECT id, name, price_cents, total_qty, sold_offset, icon_key
             FROM campaign_items
             WHERE campaign_id = :cid
             ORDER BY sort_order ASC, id ASC'
        );
        $itemsStmt->execute(['cid' => $fid]);
        $itemPartsTotal = 0;
        $itemValueCents = 0;
        foreach ($itemsStmt->fetchAll() as $it) {
            $sold = (int) $it['sold_offset'];
            $priceCents = (int) $it['price_cents'];
            $itemPartsTotal += $sold;
            $itemValueCents += $sold * $priceCents;
            $items[] = [
                'id' => (int) $it['id'],
                'name' => (string) $it['name'],
                'price' => (int) round($priceCents / 100),
                'total' => (int) $it['total_qty'],
                'sold' => $sold,
                'icon_key' => (string) ($it['icon_key'] ?? 'brick'),
            ];
        }

        // Hinweis: Beim Vereinsheim kombinieren wir verkaufte Bauteile (sold_offset * price) + offline_cents
        if ($featured['visual_type'] === 'clubhouse' && $itemValueCents > 0) {
            $offlineCents = 0;
            foreach ($campaignsRaw as $cr) {
                if ((int) $cr['id'] === $fid) {
                    $offlineCents = (int) $cr['offline_cents'];
                    break;
                }
            }
            $combinedRaised = round(($itemValueCents + $offlineCents) / 100, 2);
            $featured['raised_eur'] = $combinedRaised;
            $featured['parts_count'] = $itemPartsTotal;
            $featured['pct'] = $featured['goal_eur'] > 0
                ? min(100, (int) round(($combinedRaised / $featured['goal_eur']) * 100))
                : 0;
            foreach ($campaigns as &$cRef) {
                if ($cRef['id'] === $fid) {
                    $cRef['raised_eur'] = $combinedRaised;
                    $cRef['parts_count'] = $itemPartsTotal;
                    $cRef['pct'] = $featured['pct'];
                }
            }
            unset($cRef);
        }

        // 3. Abteilungstabelle (aggregiert, OHNE Namen → DSGVO-unbedenklich)
        $deptStmt = $pdo->prepare(
            'SELECT COALESCE(NULLIF(department, ""), "Allgemein") AS department,
                    COALESCE(SUM(item_count), 0) AS parts,
                    COALESCE(SUM(amount_cents), 0) AS amount_cents
             FROM donations_cache
             WHERE campaign_id = :cid
             GROUP BY COALESCE(NULLIF(department, ""), "Allgemein")
             ORDER BY amount_cents DESC'
        );
        $deptStmt->execute(['cid' => $fid]);
        foreach ($deptStmt->fetchAll() as $d) {
            $departmentTable[] = [
                'department' => (string) $d['department'],
                'parts' => (int) $d['parts'],
                'amount_eur' => (int) round(((int) $d['amount_cents']) / 100),
            ];
        }

        // 4. Öffentliche Spenderwand — STRIKT NUR visibility = 'public'!
        $wallStmt = $pdo->prepare(
            'SELECT donor_name, department, item_summary, amount_cents, donated_at
             FROM donations_cache
             WHERE campaign_id = :cid AND visibility = "public"
             ORDER BY amount_cents DESC, donated_at DESC'
        );
        $wallStmt->execute(['cid' => $fid]);
        foreach ($wallStmt->fetchAll() as $w) {
            $publicWall[] = [
                'name' => (string) ($w['donor_name'] ?? ''),
                'dept' => (string) ($w['department'] ?? 'Allgemein'),
                'items' => (string) ($w['item_summary'] ?? 'Unterstützung'),
                'amount' => (int) round(((int) $w['amount_cents']) / 100),
                'date' => date('d.m.Y', strtotime((string) $w['donated_at'])),
            ];
        }

        // 5. Ticker — die letzten 6 öffentlichen Spenden
        $tickerStmt = $pdo->prepare(
            'SELECT donor_name, department, item_summary, amount_cents, donated_at
             FROM donations_cache
             WHERE campaign_id = :cid AND visibility = "public"
             ORDER BY donated_at DESC
             LIMIT 6'
        );
        $tickerStmt->execute(['cid' => $fid]);
        foreach ($tickerStmt->fetchAll() as $t) {
            $ticker[] = [
                'name' => (string) ($t['donor_name'] ?? ''),
                'dept' => (string) ($t['department'] ?? 'Allgemein'),
                'items' => (string) ($t['item_summary'] ?? 'Unterstützung'),
                'amount' => (int) round(((int) $t['amount_cents']) / 100),
                'date' => date('d.m.Y', strtotime((string) $t['donated_at'])),
            ];
        }
    }

    // 6. News (neueste 24 Beiträge inkl. optionalem Bildpfad)
    $newsStmt = $pdo->query(
        'SELECT id, title, category, excerpt, image_path, icon_key, published_at
         FROM news_posts
         ORDER BY published_at DESC, id DESC
         LIMIT 24'
    );
    $news = [];
    foreach ($newsStmt->fetchAll() as $n) {
        $news[] = [
            'id' => (int) $n['id'],
            'date' => date('d.m.Y', strtotime((string) $n['published_at'])),
            'category' => (string) $n['category'],
            'title' => (string) $n['title'],
            'excerpt' => (string) $n['excerpt'],
            'image_path' => (string) ($n['image_path'] ?? ''),
            'icon_key' => (string) ($n['icon_key'] ?? 'home'),
        ];
    }

    $departmentTablesByCampaign = [];
    $allDeptStmt = $pdo->query(
        'SELECT campaign_id,
                COALESCE(NULLIF(department, ""), "Allgemein") AS department,
                COALESCE(SUM(item_count), 0) AS parts,
                COALESCE(SUM(amount_cents), 0) AS amount_cents
         FROM donations_cache
         GROUP BY campaign_id, COALESCE(NULLIF(department, ""), "Allgemein")
         ORDER BY campaign_id ASC, amount_cents DESC'
    );
    foreach ($allDeptStmt->fetchAll() as $d) {
        $dcid = (int) $d['campaign_id'];
        $departmentTablesByCampaign[$dcid][] = [
            'department' => (string) $d['department'],
            'parts' => (int) $d['parts'],
            'amount_eur' => (int) round(((int) $d['amount_cents']) / 100),
        ];
    }

    // Öffentliche Spenderwände je Kampagne — STRIKT NUR visibility = 'public'!
    $publicWallsByCampaign = [];
    $allWallsStmt = $pdo->query(
        'SELECT campaign_id, donor_name, department, item_summary, amount_cents, donated_at
         FROM donations_cache
         WHERE visibility = "public"
         ORDER BY campaign_id ASC, amount_cents DESC, donated_at DESC'
    );
    foreach ($allWallsStmt->fetchAll() as $w) {
        $wcid = (int) $w['campaign_id'];
        $publicWallsByCampaign[$wcid][] = [
            'name' => (string) ($w['donor_name'] ?? ''),
            'dept' => (string) ($w['department'] ?? 'Allgemein'),
            'items' => (string) ($w['item_summary'] ?? 'Unterstützung'),
            'amount' => (int) round(((int) $w['amount_cents']) / 100),
            'date' => date('d.m.Y', strtotime((string) $w['donated_at'])),
        ];
    }

    // Öffentliche Seiteneinstellungen (z. B. Saison-Theme)
    $siteSettings = [
        'seasonal_theme' => 'default',
        'seasonal_greeting' => '',
    ];
    try {
        $stStmt = $pdo->query(
            'SELECT setting_key, setting_value FROM site_settings WHERE setting_key IN ("seasonal_theme", "seasonal_greeting")'
        );
        foreach ($stStmt->fetchAll() as $sr) {
            $k = (string) $sr['setting_key'];
            $v = (string) $sr['setting_value'];
            if (array_key_exists($k, $siteSettings)) {
                $siteSettings[$k] = $v;
            }
        }
    } catch (Throwable $_ignore) {
        // Tabelle site_settings wird erst beim ersten Speichern im Admin-Bereich angelegt
    }

    sfv_json([
        'source' => 'mysql',
        'generated_at' => date(DATE_ATOM),
        'site_settings' => $siteSettings,
        'featured_campaign' => $featured,
        'campaigns' => $campaigns,
        'items' => $items,
        'department_table' => $departmentTable,
        'department_tables_by_campaign' => (object) $departmentTablesByCampaign,
        'public_wall' => $publicWall,
        'public_walls_by_campaign' => (object) $publicWallsByCampaign,
        'ticker' => $ticker,
        'news' => $news,
    ]);
} catch (Throwable $e) {
    error_log('[SFV API public.php] ' . $e->getMessage());
    sfv_error('Live-Daten konnten derzeit nicht geladen werden.', 500);
}
