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

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = (string) ($_GET['action'] ?? '');

if ($method === 'GET' && $action === 'audit_log') {
    try {
        $cat = trim((string) ($_GET['category'] ?? ''));
        $q = trim((string) ($_GET['q'] ?? ''));
        sfv_json(['entries' => sfv_fetch_audit_log(sfv_db(), $cat, $q, 200)]);
    } catch (Throwable $e) {
        error_log('[SFV API admin_content.php audit_log] ' . $e->getMessage());
        sfv_error('Protokoll konnte nicht geladen werden.', 500);
    }
}

if ($method !== 'POST') {
    sfv_error('Methode nicht erlaubt.', 405);
}

sfv_require_csrf();

function sfv_validate_news_image_path(string $path): ?string
{
    $p = trim($path);
    if ($p === '') {
        return null;
    }
    if (!preg_match('#^uploads/news_[a-zA-Z0-9_-]+\.(jpg|png|webp)$#', $p)) {
        sfv_error('Ungültiger Bildpfad.', 400);
    }
    return $p;
}

function sfv_delete_news_image_file(?string $path): void
{
    if ($path === null || $path === '') {
        return;
    }
    if (!preg_match('#^uploads/news_[a-zA-Z0-9_-]+\.(jpg|png|webp)$#', $path)) {
        return;
    }
    $full = dirname(__DIR__) . '/' . $path;
    if (is_file($full)) {
        @unlink($full);
    }
}

// Bild-Upload (multipart/form-data) vor sfv_read_json() verarbeiten
if ($action === 'upload_news_image') {
    if (!isset($_FILES['image']) || !is_array($_FILES['image'])) {
        sfv_error('Keine Bilddatei empfangen.', 400);
    }
    $file = $_FILES['image'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        sfv_error('Bild-Upload fehlgeschlagen (Fehlercode ' . (int) ($file['error'] ?? -1) . ').', 400);
    }
    $maxBytes = 3 * 1024 * 1024;
    $size = (int) ($file['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        sfv_error('Bitte wähle ein Bild bis maximal 3 MB.', 400);
    }
    $tmpName = (string) ($file['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        sfv_error('Ungültige Upload-Quelle.', 400);
    }

    $mime = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $mime = (string) finfo_file($finfo, $tmpName);
            finfo_close($finfo);
        }
    } elseif (function_exists('getimagesize')) {
        $info = @getimagesize($tmpName);
        if (is_array($info) && isset($info['mime'])) {
            $mime = (string) $info['mime'];
        }
    }

    $mimeMap = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($mimeMap[$mime])) {
        sfv_error('Nur JPG-, PNG- oder WebP-Bilder sind erlaubt.', 400);
    }

    $ext = $mimeMap[$mime];
    $uploadDir = dirname(__DIR__) . '/uploads';
    if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true)) {
        sfv_error('Upload-Verzeichnis konnte nicht erstellt werden.', 500);
    }

    $filename = 'news_' . date('Ymd') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $dest = $uploadDir . '/' . $filename;
    if (!move_uploaded_file($tmpName, $dest)) {
        sfv_error('Bild konnte nicht gespeichert werden.', 500);
    }
    @chmod($dest, 0644);

    sfv_json(['ok' => true, 'image_path' => 'uploads/' . $filename], 201);
}

$data = sfv_read_json();
$itemIconWhitelist = ['brick', 'roof', 'window', 'bench', 'shower', 'chair', 'trophy', 'bar', 'jersey', 'ball', 'equipment', 'medal', 'heart'];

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

        $reqCid = (int) ($data['campaign_id'] ?? 0);
        if ($reqCid > 0) {
            $chkCamp = $pdo->prepare('SELECT id FROM campaigns WHERE id = :id LIMIT 1');
            $chkCamp->execute(['id' => $reqCid]);
            $cid = (int) $chkCamp->fetchColumn();
            if ($cid <= 0) {
                sfv_error('Ausgewählte Förderaktion wurde nicht gefunden.', 404);
            }
        } else {
            $cid = (int) $pdo->query('SELECT id FROM campaigns ORDER BY is_featured DESC, id ASC LIMIT 1')->fetchColumn();
            if ($cid <= 0) {
                sfv_error('Keine aktive Spendenaktion vorhanden.', 400);
            }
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

        sfv_log_admin_action($pdo, $admin, 'donations', 'offline_donation', "Offline-Spende nachgebucht: {$amountEur} € ({$storedName}, {$department}, {$visibility})");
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

        sfv_log_admin_action($pdo, $admin, 'events', 'create_event', "Arbeitseinsatz angelegt: {$title} ({$eventDate})");
        sfv_json(['ok' => true, 'event_id' => $eventId], 201);
    }

    if ($action === 'delete_event') {
        $eventId = (int) ($data['event_id'] ?? 0);
        if ($eventId <= 0) {
            sfv_error('Ungültige Event-ID.', 400);
        }
        $selEv = $pdo->prepare('SELECT title FROM work_events WHERE id = :id LIMIT 1');
        $selEv->execute(['id' => $eventId]);
        $evTitle = (string) ($selEv->fetchColumn() ?: "#{$eventId}");
        $pdo->prepare('DELETE FROM work_events WHERE id = :id')->execute(['id' => $eventId]);
        sfv_log_admin_action($pdo, $admin, 'events', 'delete_event', "Arbeitseinsatz gelöscht: {$evTitle}");
        sfv_json(['ok' => true]);
    }

    if ($action === 'add_shift') {
        $eventId = (int) ($data['event_id'] ?? 0);
        $title = trim((string) ($data['title'] ?? ''));
        $timeRange = trim((string) ($data['time_range'] ?? ''));
        $slotsNeeded = (int) ($data['slots_needed'] ?? 1);

        if ($eventId <= 0) {
            sfv_error('Ungültige Event-ID.', 400);
        }
        if (mb_strlen($title) < 2 || mb_strlen($title) > 180) {
            sfv_error('Bitte gib einen Schicht-Namen an (2–180 Zeichen).', 400);
        }
        if (mb_strlen($timeRange) < 2 || mb_strlen($timeRange) > 80) {
            sfv_error('Bitte gib eine Uhrzeit an (2–80 Zeichen).', 400);
        }
        $slotsNeeded = max(1, min(200, $slotsNeeded));

        $chk = $pdo->prepare('SELECT id FROM work_events WHERE id = :id LIMIT 1');
        $chk->execute(['id' => $eventId]);
        if (!$chk->fetch()) {
            sfv_error('Arbeitseinsatz wurde nicht gefunden.', 404);
        }

        $pdo->prepare(
            'INSERT INTO work_shifts (event_id, title, time_range, slots_needed)
             VALUES (:eid, :t, :tr, :sn)'
        )->execute([
            'eid' => $eventId,
            't' => $title,
            'tr' => $timeRange,
            'sn' => $slotsNeeded,
        ]);

        $newShiftId = (int) $pdo->lastInsertId();
        sfv_log_admin_action($pdo, $admin, 'events', 'add_shift', "Schicht hinzugefügt: {$title} ({$timeRange}, {$slotsNeeded} Helfer)");
        sfv_json(['ok' => true, 'shift_id' => $newShiftId], 201);
    }

    if ($action === 'delete_shift') {
        $shiftId = (int) ($data['shift_id'] ?? 0);
        if ($shiftId <= 0) {
            sfv_error('Ungültige Schicht-ID.', 400);
        }
        $selSh = $pdo->prepare('SELECT title FROM work_shifts WHERE id = :id LIMIT 1');
        $selSh->execute(['id' => $shiftId]);
        $shTitle = (string) ($selSh->fetchColumn() ?: "#{$shiftId}");
        $pdo->prepare('DELETE FROM work_shifts WHERE id = :id')->execute(['id' => $shiftId]);
        sfv_log_admin_action($pdo, $admin, 'events', 'delete_shift', "Schicht gelöscht: {$shTitle}");
        sfv_json(['ok' => true]);
    }

    if ($action === 'create_news') {
        $title = trim((string) ($data['title'] ?? ''));
        $category = trim((string) ($data['category'] ?? 'Allgemein'));
        $excerpt = trim((string) ($data['excerpt'] ?? ''));
        $iconKey = (string) ($data['icon_key'] ?? 'home');
        $imagePath = sfv_validate_news_image_path((string) ($data['image_path'] ?? ''));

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
            'INSERT INTO news_posts (title, category, excerpt, body, image_path, icon_key, published_at, author_id)
             VALUES (:t, :c, :e, :b, :img, :i, NOW(), :aid)'
        );
        $stmt->execute([
            't' => $title,
            'c' => mb_substr($category, 0, 80),
            'e' => $excerpt,
            'b' => $excerpt,
            'img' => $imagePath,
            'i' => $iconKey,
            'aid' => $admin['id'],
        ]);

        $newNewsId = (int) $pdo->lastInsertId();
        sfv_log_admin_action($pdo, $admin, 'news', 'create_news', "Neue Meldung veröffentlicht: {$title}");
        sfv_json(['ok' => true, 'news_id' => $newNewsId], 201);
    }

    if ($action === 'update_news') {
        $newsId = (int) ($data['news_id'] ?? 0);
        $title = trim((string) ($data['title'] ?? ''));
        $category = trim((string) ($data['category'] ?? 'Allgemein'));
        $excerpt = trim((string) ($data['excerpt'] ?? ''));
        $iconKey = (string) ($data['icon_key'] ?? 'home');

        if ($newsId <= 0) {
            sfv_error('Ungültige News-ID.', 400);
        }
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

        $chk = $pdo->prepare('SELECT id, image_path FROM news_posts WHERE id = :id LIMIT 1');
        $chk->execute(['id' => $newsId]);
        $existing = $chk->fetch();
        if (!$existing) {
            sfv_error('Meldung wurde nicht gefunden.', 404);
        }

        $oldImage = isset($existing['image_path']) ? (string) $existing['image_path'] : '';
        $hasImageField = array_key_exists('image_path', $data);
        $newImage = $hasImageField
            ? sfv_validate_news_image_path((string) ($data['image_path'] ?? ''))
            : ($oldImage !== '' ? $oldImage : null);

        $pdo->prepare(
            'UPDATE news_posts
             SET title = :t, category = :c, excerpt = :e, body = :b, image_path = :img, icon_key = :i
             WHERE id = :id'
        )->execute([
            't' => $title,
            'c' => mb_substr($category, 0, 80),
            'e' => $excerpt,
            'b' => $excerpt,
            'img' => $newImage,
            'i' => $iconKey,
            'id' => $newsId,
        ]);

        if ($hasImageField && $oldImage !== '' && $oldImage !== (string) $newImage) {
            sfv_delete_news_image_file($oldImage);
        }

        sfv_log_admin_action($pdo, $admin, 'news', 'update_news', "Meldung bearbeitet: {$title}");
        sfv_json(['ok' => true, 'news_id' => $newsId]);
    }

    if ($action === 'delete_news') {
        $newsId = (int) ($data['news_id'] ?? 0);
        if ($newsId <= 0) {
            sfv_error('Ungültige News-ID.', 400);
        }
        $sel = $pdo->prepare('SELECT title, image_path FROM news_posts WHERE id = :id LIMIT 1');
        $sel->execute(['id' => $newsId]);
        $newsRow = $sel->fetch();
        $newsTitle = $newsRow ? (string) ($newsRow['title'] ?? "#{$newsId}") : "#{$newsId}";
        $img = $newsRow ? ($newsRow['image_path'] ?? '') : '';

        $pdo->prepare('DELETE FROM news_posts WHERE id = :id')->execute(['id' => $newsId]);
        if (is_string($img) && $img !== '') {
            sfv_delete_news_image_file($img);
        }
        sfv_log_admin_action($pdo, $admin, 'news', 'delete_news', "Meldung gelöscht: {$newsTitle}");
        sfv_json(['ok' => true]);
    }

    if ($action === 'delete_contact') {
        $contactId = (int) ($data['contact_id'] ?? 0);
        if ($contactId <= 0) {
            sfv_error('Ungültige Nachrichten-ID.', 400);
        }
        $pdo->prepare('DELETE FROM contact_messages WHERE id = :id')->execute(['id' => $contactId]);
        sfv_log_admin_action($pdo, $admin, 'settings', 'delete_contact', "Kontaktanfrage gelöscht (ID #{$contactId})");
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

        sfv_log_admin_action($pdo, $admin, 'donations', 'update_twingle', "twingle-Verknüpfung aktualisiert (Ziel: {$goalEur} €)");
        sfv_json(['ok' => true, 'campaign_id' => $campaignId]);
    }

    if ($action === 'create_campaign') {
        $title = trim((string) ($data['title'] ?? ''));
        $subtitle = trim((string) ($data['subtitle'] ?? ''));
        $goalEur = (int) ($data['goal_eur'] ?? 0);
        $status = (string) ($data['status'] ?? 'upcoming');
        $visualType = (string) ($data['visual_type'] ?? 'progress');
        $projectId = trim((string) ($data['external_project_id'] ?? ''));
        $formUrl = trim((string) ($data['external_form_url'] ?? ''));
        $setFeatured = !empty($data['set_featured']);

        if (mb_strlen($title) < 3 || mb_strlen($title) > 180) {
            sfv_error('Bitte gib einen Titel für die Förderaktion an (3–180 Zeichen).', 400);
        }
        if ($goalEur < 50 || $goalEur > 10000000) {
            sfv_error('Bitte gib ein gültiges Spendenziel (50 € – 10.000.000 €) an.', 400);
        }
        if (!in_array($status, ['active', 'upcoming', 'archived'], true)) {
            $status = 'upcoming';
        }
        if (!in_array($visualType, ['clubhouse', 'progress'], true)) {
            $visualType = 'progress';
        }
        if ($formUrl !== '' && (!filter_var($formUrl, FILTER_VALIDATE_URL) || !preg_match('#^https://#i', $formUrl))) {
            sfv_error('Die twingle Formular-URL muss mit https:// beginnen.', 400);
        }
        if ($setFeatured) {
            $status = 'active';
        }

        $slugBase = preg_replace('/[^a-z0-9]+/', '-', mb_strtolower($title));
        $slug = trim((string) $slugBase, '-') . '-' . substr(bin2hex(random_bytes(2)), 0, 4);

        $pdo->beginTransaction();
        try {
            if ($setFeatured) {
                $pdo->exec('UPDATE campaigns SET is_featured = 0');
            }
            $pdo->prepare(
                'INSERT INTO campaigns (slug, title, subtitle, goal_cents, provider, external_project_id, external_form_url, visual_type, is_featured, status)
                 VALUES (:slug, :title, :sub, :goal, "twingle", :pid, :url, :vtype, :feat, :status)'
            )->execute([
                'slug' => mb_substr($slug, 0, 100),
                'title' => $title,
                'sub' => mb_substr($subtitle, 0, 255),
                'goal' => $goalEur * 100,
                'pid' => $projectId !== '' ? mb_substr($projectId, 0, 120) : null,
                'url' => $formUrl !== '' ? mb_substr($formUrl, 0, 500) : null,
                'vtype' => $visualType,
                'feat' => $setFeatured ? 1 : 0,
                'status' => $status,
            ]);
            $newCid = (int) $pdo->lastInsertId();
            $pdo->commit();
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $txErr;
        }

        sfv_log_admin_action($pdo, $admin, 'campaigns', 'create_campaign', "Neue Förderaktion angelegt: {$title} (Ziel: {$goalEur} €)");
        sfv_json(['ok' => true, 'campaign_id' => $newCid], 201);
    }

    if ($action === 'update_campaign') {
        $campaignId = (int) ($data['campaign_id'] ?? 0);
        $title = trim((string) ($data['title'] ?? ''));
        $subtitle = trim((string) ($data['subtitle'] ?? ''));
        $goalEur = (int) ($data['goal_eur'] ?? 0);
        $status = (string) ($data['status'] ?? 'active');
        $visualType = (string) ($data['visual_type'] ?? 'progress');
        $projectId = trim((string) ($data['external_project_id'] ?? ''));
        $formUrl = trim((string) ($data['external_form_url'] ?? ''));

        if ($campaignId <= 0) {
            sfv_error('Ungültige Kampagnen-ID.', 400);
        }
        if (mb_strlen($title) < 3 || mb_strlen($title) > 180) {
            sfv_error('Bitte gib einen Titel für die Förderaktion an (3–180 Zeichen).', 400);
        }
        if ($goalEur < 50 || $goalEur > 10000000) {
            sfv_error('Bitte gib ein gültiges Spendenziel (50 € – 10.000.000 €) an.', 400);
        }
        if (!in_array($status, ['active', 'upcoming', 'archived'], true)) {
            $status = 'active';
        }
        if (!in_array($visualType, ['clubhouse', 'progress'], true)) {
            $visualType = 'progress';
        }
        if ($formUrl !== '' && (!filter_var($formUrl, FILTER_VALIDATE_URL) || !preg_match('#^https://#i', $formUrl))) {
            sfv_error('Die twingle Formular-URL muss mit https:// beginnen.', 400);
        }

        $chk = $pdo->prepare('SELECT id FROM campaigns WHERE id = :id LIMIT 1');
        $chk->execute(['id' => $campaignId]);
        if (!$chk->fetch()) {
            sfv_error('Förderaktion wurde nicht gefunden.', 404);
        }

        $pdo->prepare(
            'UPDATE campaigns
             SET title = :title,
                 subtitle = :sub,
                 goal_cents = :goal,
                 status = :status,
                 visual_type = :vtype,
                 external_project_id = :pid,
                 external_form_url = :url
             WHERE id = :id'
        )->execute([
            'title' => $title,
            'sub' => mb_substr($subtitle, 0, 255),
            'goal' => $goalEur * 100,
            'status' => $status,
            'vtype' => $visualType,
            'pid' => $projectId !== '' ? mb_substr($projectId, 0, 120) : null,
            'url' => $formUrl !== '' ? mb_substr($formUrl, 0, 500) : null,
            'id' => $campaignId,
        ]);

        sfv_log_admin_action($pdo, $admin, 'campaigns', 'update_campaign', "Förderaktion bearbeitet: {$title}");
        sfv_json(['ok' => true, 'campaign_id' => $campaignId]);
    }

    if ($action === 'set_featured_campaign') {
        $campaignId = (int) ($data['campaign_id'] ?? 0);
        if ($campaignId <= 0) {
            sfv_error('Ungültige Kampagnen-ID.', 400);
        }
        $chk = $pdo->prepare('SELECT id, title FROM campaigns WHERE id = :id LIMIT 1');
        $chk->execute(['id' => $campaignId]);
        $featRow = $chk->fetch();
        if (!$featRow) {
            sfv_error('Förderaktion wurde nicht gefunden.', 404);
        }

        $pdo->beginTransaction();
        try {
            $pdo->exec('UPDATE campaigns SET is_featured = 0');
            $pdo->prepare('UPDATE campaigns SET is_featured = 1, status = "active" WHERE id = :id')
                ->execute(['id' => $campaignId]);
            $pdo->commit();
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $txErr;
        }

        sfv_log_admin_action($pdo, $admin, 'campaigns', 'set_featured', "Hauptaktion umgestellt auf: {$featRow['title']}");
        sfv_json(['ok' => true, 'campaign_id' => $campaignId]);
    }

    if ($action === 'delete_campaign') {
        $campaignId = (int) ($data['campaign_id'] ?? 0);
        if ($campaignId <= 0) {
            sfv_error('Ungültige Kampagnen-ID.', 400);
        }

        $count = (int) $pdo->query('SELECT COUNT(*) FROM campaigns')->fetchColumn();
        if ($count <= 1) {
            sfv_error('Mindestens eine Förderaktion muss bestehen bleiben.', 400);
        }

        $deletedCampTitle = "#{$campaignId}";
        $pdo->beginTransaction();
        try {
            $chk = $pdo->prepare('SELECT id, title, is_featured FROM campaigns WHERE id = :id LIMIT 1');
            $chk->execute(['id' => $campaignId]);
            $row = $chk->fetch();
            if (!$row) {
                $pdo->rollBack();
                sfv_error('Förderaktion wurde nicht gefunden.', 404);
            }
            $deletedCampTitle = (string) ($row['title'] ?? "#{$campaignId}");

            $wasFeatured = ((int) $row['is_featured']) === 1;
            $pdo->prepare('DELETE FROM campaigns WHERE id = :id')->execute(['id' => $campaignId]);

            if ($wasFeatured) {
                $nextId = (int) $pdo->query(
                    'SELECT id FROM campaigns ORDER BY FIELD(status, "active", "upcoming", "archived"), id ASC LIMIT 1'
                )->fetchColumn();
                if ($nextId > 0) {
                    $pdo->prepare('UPDATE campaigns SET is_featured = 1 WHERE id = :id')
                        ->execute(['id' => $nextId]);
                }
            }
            $pdo->commit();
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $txErr;
        }

        sfv_log_admin_action($pdo, $admin, 'campaigns', 'delete_campaign', "Förderaktion gelöscht: {$deletedCampTitle}");
        sfv_json(['ok' => true]);
    }

    if ($action === 'create_item') {
        $campaignId = (int) ($data['campaign_id'] ?? 0);
        $name = trim((string) ($data['name'] ?? ''));
        $priceEur = (int) ($data['price_eur'] ?? 0);
        $totalQty = (int) ($data['total_qty'] ?? 1);
        $soldOffset = (int) ($data['sold_offset'] ?? 0);
        $iconKey = (string) ($data['icon_key'] ?? 'brick');

        if ($campaignId <= 0) {
            $campaignId = (int) $pdo->query('SELECT id FROM campaigns ORDER BY is_featured DESC, id ASC LIMIT 1')->fetchColumn();
        }
        $chk = $pdo->prepare('SELECT id FROM campaigns WHERE id = :id LIMIT 1');
        $chk->execute(['id' => $campaignId]);
        if (!$chk->fetch()) {
            sfv_error('Förderaktion wurde nicht gefunden.', 404);
        }

        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            sfv_error('Bitte gib einen Namen für den Förderartikel / das Paket an (2–120 Zeichen).', 400);
        }
        if ($priceEur < 1 || $priceEur > 1000000) {
            sfv_error('Bitte gib einen gültigen Preis (1 € – 1.000.000 €) an.', 400);
        }
        if ($totalQty < 1 || $totalQty > 100000) {
            sfv_error('Bitte gib eine gültige Gesamtanzahl (1 – 100.000) an.', 400);
        }
        $soldOffset = max(0, min($totalQty, $soldOffset));
        if (!in_array($iconKey, $itemIconWhitelist, true)) {
            $iconKey = 'brick';
        }

        $maxSortStmt = $pdo->prepare('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM campaign_items WHERE campaign_id = :cid');
        $maxSortStmt->execute(['cid' => $campaignId]);
        $nextSort = (int) $maxSortStmt->fetchColumn();

        $pdo->prepare(
            'INSERT INTO campaign_items (campaign_id, name, price_cents, total_qty, sold_offset, icon_key, sort_order)
             VALUES (:cid, :name, :price, :qty, :sold, :icon, :sort)'
        )->execute([
            'cid' => $campaignId,
            'name' => $name,
            'price' => $priceEur * 100,
            'qty' => $totalQty,
            'sold' => $soldOffset,
            'icon' => $iconKey,
            'sort' => $nextSort,
        ]);

        $newItemId = (int) $pdo->lastInsertId();
        sfv_log_admin_action($pdo, $admin, 'campaigns', 'create_item', "Förderartikel angelegt: {$name} ({$priceEur} €, {$totalQty} Stk.)");
        sfv_json(['ok' => true, 'item_id' => $newItemId], 201);
    }

    if ($action === 'update_item') {
        $itemId = (int) ($data['item_id'] ?? 0);
        $name = trim((string) ($data['name'] ?? ''));
        $priceEur = (int) ($data['price_eur'] ?? 0);
        $totalQty = (int) ($data['total_qty'] ?? 1);
        $iconKey = (string) ($data['icon_key'] ?? 'brick');

        if ($itemId <= 0) {
            sfv_error('Ungültige Bauteil-ID.', 400);
        }
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            sfv_error('Bitte gib einen Namen für den Förderartikel / das Paket an (2–120 Zeichen).', 400);
        }
        if ($priceEur < 1 || $priceEur > 1000000) {
            sfv_error('Bitte gib einen gültigen Preis (1 € – 1.000.000 €) an.', 400);
        }
        if ($totalQty < 1 || $totalQty > 100000) {
            sfv_error('Bitte gib eine gültige Gesamtanzahl (1 – 100.000) an.', 400);
        }
        if (!in_array($iconKey, $itemIconWhitelist, true)) {
            $iconKey = 'brick';
        }

        $chk = $pdo->prepare('SELECT id, sold_offset FROM campaign_items WHERE id = :id LIMIT 1');
        $chk->execute(['id' => $itemId]);
        $existing = $chk->fetch();
        if (!$existing) {
            sfv_error('Bauteil wurde nicht gefunden.', 404);
        }

        $soldOffset = array_key_exists('sold_offset', $data)
            ? (int) $data['sold_offset']
            : (int) $existing['sold_offset'];
        $soldOffset = max(0, min($totalQty, $soldOffset));

        $pdo->prepare(
            'UPDATE campaign_items
             SET name = :name, price_cents = :price, total_qty = :qty, sold_offset = :sold, icon_key = :icon
             WHERE id = :id'
        )->execute([
            'name' => $name,
            'price' => $priceEur * 100,
            'qty' => $totalQty,
            'sold' => $soldOffset,
            'icon' => $iconKey,
            'id' => $itemId,
        ]);

        sfv_log_admin_action($pdo, $admin, 'campaigns', 'update_item', "Förderartikel bearbeitet: {$name} ({$priceEur} €)");
        sfv_json(['ok' => true, 'item_id' => $itemId]);
    }

    if ($action === 'delete_item') {
        $itemId = (int) ($data['item_id'] ?? 0);
        if ($itemId <= 0) {
            sfv_error('Ungültige Bauteil-ID.', 400);
        }
        $selIt = $pdo->prepare('SELECT name FROM campaign_items WHERE id = :id LIMIT 1');
        $selIt->execute(['id' => $itemId]);
        $itemName = (string) ($selIt->fetchColumn() ?: "#{$itemId}");
        $pdo->prepare('DELETE FROM campaign_items WHERE id = :id')->execute(['id' => $itemId]);
        sfv_log_admin_action($pdo, $admin, 'campaigns', 'delete_item', "Förderartikel gelöscht: {$itemName}");
        sfv_json(['ok' => true]);
    }

    if ($action === 'update_site_settings') {
        $allowedThemes = ['default', 'christmas', 'carnival', 'easter', 'summer', 'halloween'];
        $theme = (string) ($data['seasonal_theme'] ?? 'default');
        if (!in_array($theme, $allowedThemes, true)) {
            $theme = 'default';
        }
        $greeting = trim((string) ($data['seasonal_greeting'] ?? ''));
        if (mb_strlen($greeting) > 160) {
            $greeting = mb_substr($greeting, 0, 160);
        }

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS site_settings (
                setting_key VARCHAR(80) NOT NULL PRIMARY KEY,
                setting_value VARCHAR(255) NOT NULL DEFAULT "",
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $upsert = $pdo->prepare(
            'INSERT INTO site_settings (setting_key, setting_value)
             VALUES (:k, :v)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $upsert->execute(['k' => 'seasonal_theme', 'v' => $theme]);
        $upsert->execute(['k' => 'seasonal_greeting', 'v' => $greeting]);

        sfv_log_admin_action($pdo, $admin, 'settings', 'update_theme', "Saison-Design gespeichert: {$theme}" . ($greeting !== '' ? ' (eigener Gruß aktiv)' : ''));
        sfv_json([
            'ok' => true,
            'site_settings' => [
                'seasonal_theme' => $theme,
                'seasonal_greeting' => $greeting,
            ],
        ]);
    }

    sfv_error('Unbekannte Admin-Aktion.', 404);
} catch (Throwable $e) {
    error_log('[SFV API admin_content.php] ' . $e->getMessage());
    sfv_error('Änderung konnte nicht gespeichert werden.', 500);
}
