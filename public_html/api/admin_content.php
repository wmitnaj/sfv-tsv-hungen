<?php
declare(strict_types=1);

$appRoot = is_dir(dirname(__DIR__, 2) . '/src')
    ? dirname(__DIR__, 2)
    : dirname(__DIR__) . '/_app';

define('SFV_APP_ROOT', $appRoot);
require_once SFV_APP_ROOT . '/src/bootstrap.php';
require_once SFV_APP_ROOT . '/src/auth.php';

sfv_require_preview_gate();
sfv_start_auth_session();
$admin = sfv_require_admin();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sfv_error('Methode nicht erlaubt.', 405);
}

sfv_require_csrf();
$action = (string) ($_GET['action'] ?? '');
$data = sfv_read_json();

try {
    $pdo = sfv_db();

    if ($action === 'offline_donation') {
        $donorName = trim((string) ($data['donor_name'] ?? ''));
        $amountEur = (int) ($data['amount_eur'] ?? 0);
        $department = trim((string) ($data['department'] ?? 'Allgemein'));
        $itemSummary = trim((string) ($data['item_summary'] ?? 'Offline-/Barspende'));
        $itemCount = max(1, min(1000, (int) ($data['item_count'] ?? 1)));
        $visibility = (string) ($data['visibility'] ?? 'internal');

        if (mb_strlen($donorName) < 2 || mb_strlen($donorName) > 160) {
            sfv_error('Bitte gib einen Spender-Namen an (2–160 Zeichen).', 400);
        }
        if ($amountEur < 1 || $amountEur > 1000000) {
            sfv_error('Bitte gib einen gültigen Betrag zwischen 1 € und 1.000.000 € an.', 400);
        }
        if (!in_array($visibility, ['public', 'internal', 'anonymous'], true)) {
            $visibility = 'internal';
        }
        if ($itemSummary === '') {
            $itemSummary = 'Offline-/Barspende';
        }
        if (mb_strlen($department) > 120) {
            $department = mb_substr($department, 0, 120);
        }
        if (mb_strlen($itemSummary) > 255) {
            $itemSummary = mb_substr($itemSummary, 0, 255);
        }

        $amountCents = $amountEur * 100;
        $storedName = $visibility === 'anonymous' ? 'Anonym' : $donorName;

        $cid = (int) $pdo->query('SELECT id FROM campaigns ORDER BY is_featured DESC, id ASC LIMIT 1')->fetchColumn();
        if ($cid <= 0) {
            sfv_error('Keine aktive Spendenaktion vorhanden.', 400);
        }

        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO donations_cache (campaign_id, external_tx_id, donor_name, amount_cents, department, item_summary, item_count, visibility, source, donated_at)
                 VALUES (:cid, :tx, :name, :cents, :dept, :items, :cnt, :vis, "offline", NOW())'
            );
            $stmt->execute([
                'cid' => $cid,
                'tx' => 'offline-' . bin2hex(random_bytes(8)),
                'name' => $storedName,
                'cents' => $amountCents,
                'dept' => $department,
                'items' => $itemSummary,
                'cnt' => $itemCount,
                'vis' => $visibility,
            ]);
            $newId = (int) $pdo->lastInsertId();

            $pdo->prepare('UPDATE campaigns SET offline_cents = offline_cents + :cents WHERE id = :cid')
                ->execute(['cents' => $amountCents, 'cid' => $cid]);

            $pdo->commit();
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $txErr;
        }

        sfv_json(['ok' => true, 'id' => $newId], 201);
    }

    if ($action === 'create_event') {
        $title = trim((string) ($data['title'] ?? ''));
        $eventDate = trim((string) ($data['event_date'] ?? ''));
        $location = trim((string) ($data['location'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));
        $shifts = $data['shifts'] ?? [];

        if (mb_strlen($title) < 3 || mb_strlen($title) > 180) {
            sfv_error('Bitte gib einen Titel für den Arbeitseinsatz an (3–180 Zeichen).', 400);
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $eventDate)) {
            sfv_error('Bitte gib ein gültiges Datum (JJJJ-MM-TT) an.', 400);
        }
        if (!is_array($shifts) || count($shifts) === 0) {
            sfv_error('Bitte lege mindestens eine Schicht an.', 400);
        }

        $cleanShifts = [];
        foreach ($shifts as $sh) {
            $sTitle = trim((string) ($sh['title'] ?? ''));
            $sTime = trim((string) ($sh['time_range'] ?? ''));
            $sSlots = max(1, min(200, (int) ($sh['slots_needed'] ?? 1)));
            if ($sTitle === '' || $sTime === '') {
                sfv_error('Jede Schicht benötigt Titel und Uhrzeit.', 400);
            }
            $cleanShifts[] = [
                'title' => mb_substr($sTitle, 0, 180),
                'time_range' => mb_substr($sTime, 0, 80),
                'slots_needed' => $sSlots,
            ];
        }

        $pdo->beginTransaction();
        try {
            $evStmt = $pdo->prepare(
                'INSERT INTO work_events (title, event_date, location, description, created_by)
                 VALUES (:t, :d, :l, :desc, :uid)'
            );
            $evStmt->execute([
                't' => $title,
                'd' => $eventDate,
                'l' => mb_substr($location, 0, 180),
                'desc' => $description,
                'uid' => $admin['id'],
            ]);
            $eventId = (int) $pdo->lastInsertId();

            $shStmt = $pdo->prepare(
                'INSERT INTO work_shifts (event_id, title, time_range, slots_needed)
                 VALUES (:eid, :t, :tr, :sn)'
            );
            foreach ($cleanShifts as $cs) {
                $shStmt->execute([
                    'eid' => $eventId,
                    't' => $cs['title'],
                    'tr' => $cs['time_range'],
                    'sn' => $cs['slots_needed'],
                ]);
            }
            $pdo->commit();
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $txErr;
        }

        sfv_json(['ok' => true, 'event_id' => $eventId], 201);
    }

    if ($action === 'delete_event') {
        $eventId = (int) ($data['event_id'] ?? 0);
        if ($eventId <= 0) {
            sfv_error('Ungültige Event-ID.', 400);
        }
        $pdo->prepare('DELETE FROM work_events WHERE id = :id')->execute(['id' => $eventId]);
        sfv_json(['ok' => true]);
    }

    if ($action === 'create_news') {
        $title = trim((string) ($data['title'] ?? ''));
        $category = trim((string) ($data['category'] ?? 'Allgemein'));
        $excerpt = trim((string) ($data['excerpt'] ?? ''));
        $iconKey = (string) ($data['icon_key'] ?? 'home');

        if (mb_strlen($title) < 3 || mb_strlen($title) > 200) {
            sfv_error('Bitte gib eine Überschrift an (3–200 Zeichen).', 400);
        }
        if (mb_strlen($excerpt) < 5 || mb_strlen($excerpt) > 1000) {
            sfv_error('Bitte gib einen Kurztext an (5–1000 Zeichen).', 400);
        }
        if (!in_array($iconKey, ['home', 'event', 'jersey'], true)) {
            $iconKey = 'home';
        }
        if ($category === '') {
            $category = 'Allgemein';
        }

        $stmt = $pdo->prepare(
            'INSERT INTO news_posts (title, category, excerpt, body, icon_key, published_at, author_id)
             VALUES (:t, :c, :e, :b, :i, NOW(), :aid)'
        );
        $stmt->execute([
            't' => $title,
            'c' => mb_substr($category, 0, 80),
            'e' => $excerpt,
            'b' => $excerpt,
            'i' => $iconKey,
            'aid' => $admin['id'],
        ]);

        sfv_json(['ok' => true, 'news_id' => (int) $pdo->lastInsertId()], 201);
    }

    if ($action === 'delete_news') {
        $newsId = (int) ($data['news_id'] ?? 0);
        if ($newsId <= 0) {
            sfv_error('Ungültige News-ID.', 400);
        }
        $pdo->prepare('DELETE FROM news_posts WHERE id = :id')->execute(['id' => $newsId]);
        sfv_json(['ok' => true]);
    }

    if ($action === 'delete_contact') {
        $contactId = (int) ($data['contact_id'] ?? 0);
        if ($contactId <= 0) {
            sfv_error('Ungültige Nachrichten-ID.', 400);
        }
        $pdo->prepare('DELETE FROM contact_messages WHERE id = :id')->execute(['id' => $contactId]);
        sfv_json(['ok' => true]);
    }

    if ($action === 'update_campaign_twingle') {
        $campaignId = (int) ($data['campaign_id'] ?? 0);
        $goalEur = (int) ($data['goal_eur'] ?? 0);
        $projectId = trim((string) ($data['external_project_id'] ?? ''));
        $formUrl = trim((string) ($data['external_form_url'] ?? ''));

        if ($campaignId <= 0) {
            $campaignId = (int) $pdo->query('SELECT id FROM campaigns ORDER BY is_featured DESC, id ASC LIMIT 1')->fetchColumn();
        }
        if ($campaignId <= 0) {
            sfv_error('Kampagne wurde nicht gefunden.', 404);
        }
        if ($goalEur < 100 || $goalEur > 10000000) {
            sfv_error('Bitte gib ein gültiges Spendenziel (mind. 100 €) an.', 400);
        }
        if ($formUrl !== '' && (!filter_var($formUrl, FILTER_VALIDATE_URL) || !preg_match('#^https://#i', $formUrl))) {
            sfv_error('Die twingle Formular-URL muss mit https:// beginnen.', 400);
        }

        $pdo->prepare(
            'UPDATE campaigns
             SET goal_cents = :goal,
                 external_project_id = :pid,
                 external_form_url = :url
             WHERE id = :id'
        )->execute([
            'goal' => $goalEur * 100,
            'pid' => $projectId !== '' ? mb_substr($projectId, 0, 120) : null,
            'url' => $formUrl !== '' ? mb_substr($formUrl, 0, 500) : null,
            'id' => $campaignId,
        ]);

        sfv_json(['ok' => true, 'campaign_id' => $campaignId]);
    }

    if ($action === 'create_campaign') {
        $title = trim((string) ($data['title'] ?? ''));
        $subtitle = trim((string) ($data['subtitle'] ?? ''));
        $goalEur = (int) ($data['goal_eur'] ?? 0);
        $status = (string) ($data['status'] ?? 'upcoming');
        $formUrl = trim((string) ($data['external_form_url'] ?? ''));

        if (mb_strlen($title) < 3 || mb_strlen($title) > 180) {
            sfv_error('Bitte gib einen Titel für die Förderaktion an (3–180 Zeichen).', 400);
        }
        if ($goalEur < 50 || $goalEur > 10000000) {
            sfv_error('Bitte gib ein gültiges Spendenziel an.', 400);
        }
        if (!in_array($status, ['active', 'upcoming', 'archived'], true)) {
            $status = 'upcoming';
        }
        if ($formUrl !== '' && (!filter_var($formUrl, FILTER_VALIDATE_URL) || !preg_match('#^https://#i', $formUrl))) {
            sfv_error('Die twingle Formular-URL muss mit https:// beginnen.', 400);
        }

        $slugBase = preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($title));
        $slug = trim((string) $slugBase, '-') . '-' . substr(bin2hex(random_bytes(2)), 0, 4);

        $pdo->prepare(
            'INSERT INTO campaigns (slug, title, subtitle, goal_cents, provider, external_form_url, visual_type, is_featured, status)
             VALUES (:slug, :title, :sub, :goal, "twingle", :url, "progress", 0, :status)'
        )->execute([
            'slug' => mb_substr($slug, 0, 100),
            'title' => $title,
            'sub' => mb_substr($subtitle, 0, 255),
            'goal' => $goalEur * 100,
            'url' => $formUrl !== '' ? mb_substr($formUrl, 0, 500) : null,
            'status' => $status,
        ]);

        sfv_json(['ok' => true, 'campaign_id' => (int) $pdo->lastInsertId()], 201);
    }

    sfv_error('Unbekannte Admin-Aktion.', 404);
} catch (Throwable $e) {
    error_log('[SFV API admin_content.php] ' . $e->getMessage());
    sfv_error('Änderung konnte nicht gespeichert werden.', 500);
}
