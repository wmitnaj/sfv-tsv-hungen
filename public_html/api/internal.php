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
$user = sfv_require_auth();

function sfv_fetch_events_with_shifts(PDO $pdo, int $currentUserId, bool $showHelperNames = true): array
{
    $eventsRows = $pdo->query(
        'SELECT id, title, event_date, location, description
         FROM work_events
         ORDER BY event_date ASC, id ASC'
    )->fetchAll();

    if (!$eventsRows) {
        return [];
    }

    $shiftsRows = $pdo->query(
        'SELECT id, event_id, title, time_range, slots_needed
         FROM work_shifts
         ORDER BY id ASC'
    )->fetchAll();

    $signupsRows = $pdo->query(
        'SELECT ws.shift_id, ws.user_id, ws.note, u.name
         FROM work_signups ws
         INNER JOIN users u ON u.id = ws.user_id
         ORDER BY ws.created_at ASC, ws.id ASC'
    )->fetchAll();

    $signupsByShift = [];
    foreach ($signupsRows as $s) {
        $sid = (int) $s['shift_id'];
        $signupsByShift[$sid][] = [
            'user_id' => (int) $s['user_id'],
            'name' => (string) $s['name'],
            'note' => (string) ($s['note'] ?? ''),
        ];
    }

    $shiftsByEvent = [];
    foreach ($shiftsRows as $sh) {
        $sid = (int) $sh['id'];
        $eid = (int) $sh['event_id'];
        $helpers = $signupsByShift[$sid] ?? [];
        $helpersCount = count($helpers);
        $joined = false;
        $ownEntry = [];
        foreach ($helpers as $h) {
            if ($h['user_id'] === $currentUserId) {
                $joined = true;
                $ownEntry[] = $h;
                break;
            }
        }
        $shiftsByEvent[$eid][] = [
            'id' => $sid,
            'title' => (string) $sh['title'],
            'time_range' => (string) $sh['time_range'],
            'slots_needed' => (int) $sh['slots_needed'],
            'helpers' => $showHelperNames ? $helpers : $ownEntry,
            'helpers_count' => $helpersCount,
            'helpers_hidden' => !$showHelperNames,
            'joined' => $joined,
        ];
    }

    $events = [];
    foreach ($eventsRows as $ev) {
        $eid = (int) $ev['id'];
        $rawDate = (string) $ev['event_date'];
        $ts = strtotime($rawDate);
        $events[] = [
            'id' => $eid,
            'title' => (string) $ev['title'],
            'event_date' => $ts ? date('d.m.Y', $ts) : $rawDate,
            'event_date_iso' => $rawDate,
            'location' => (string) ($ev['location'] ?? ''),
            'description' => (string) ($ev['description'] ?? ''),
            'shifts' => $shiftsByEvent[$eid] ?? [],
        ];
    }

    return $events;
}

function sfv_fetch_internal_donors(PDO $pdo, string $search = ''): array
{
    $stmt = $pdo->query(
        'SELECT d.id, d.donor_name, d.amount_cents, d.department, d.item_summary, d.item_count, d.visibility, d.source, d.donated_at, c.title AS campaign_title
         FROM donations_cache d
         INNER JOIN campaigns c ON c.id = d.campaign_id
         ORDER BY d.donated_at DESC, d.id DESC'
    );

    $q = mb_strtolower(trim($search));
    $out = [];
    foreach ($stmt->fetchAll() as $d) {
        $vis = (string) $d['visibility'];
        // DSGVO: Anonyme Spenden zeigen auch intern keinen Klarnamen
        $displayName = $vis === 'anonymous' ? 'Anonym (DSGVO)' : (string) ($d['donor_name'] ?? 'Unbekannt');
        $dept = (string) ($d['department'] ?? 'Allgemein');
        $items = (string) ($d['item_summary'] ?? 'Unterstützung');
        $srcRaw = (string) $d['source'];
        $srcLabel = $srcRaw === 'offline' ? 'Offline / Admin' : 'twingle API';

        if ($q !== '') {
            $hay = mb_strtolower($displayName . ' ' . $dept . ' ' . $items . ' ' . $srcLabel);
            if (mb_strpos($hay, $q) === false) {
                continue;
            }
        }

        $out[] = [
            'id' => (int) $d['id'],
            'date' => date('d.m.Y', strtotime((string) $d['donated_at'])),
            'name' => $displayName,
            'dept' => $dept,
            'items' => $items,
            'item_count' => (int) $d['item_count'],
            'vis' => $vis,
            'src' => $srcLabel,
            'amount' => (int) round(((int) $d['amount_cents']) / 100),
            'campaign' => (string) $d['campaign_title'],
        ];
    }

    return $out;
}

$action = (string) ($_GET['action'] ?? 'shifts');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    $pdo = sfv_db();

    if ($action === 'shifts' && $method === 'GET') {
        if (!sfv_user_can($user, 'view_shifts', $pdo)) {
            sfv_error('Deine Rolle hat keinen Zugriff auf Arbeitseinsätze.', 403);
        }
        $showHelpers = sfv_user_can($user, 'view_shift_helpers', $pdo);
        sfv_json([
            'events' => sfv_fetch_events_with_shifts($pdo, $user['id'], $showHelpers),
        ]);
    }

    if ($action === 'toggle_shift' && $method === 'POST') {
        sfv_require_csrf();
        if (!sfv_user_can($user, 'view_shifts', $pdo) || !sfv_user_can($user, 'join_shifts', $pdo)) {
            sfv_error('Deine Rolle darf sich nicht für Arbeitseinsätze eintragen.', 403);
        }
        $data = sfv_read_json();
        $shiftId = (int) ($data['shift_id'] ?? 0);
        $note = trim((string) ($data['note'] ?? ''));
        if (mb_strlen($note) > 255) {
            $note = mb_substr($note, 0, 255);
        }

        if ($shiftId <= 0) {
            sfv_error('Ungültige Schicht-ID.', 400);
        }

        $pdo->beginTransaction();
        try {
            $shiftStmt = $pdo->prepare('SELECT id, title, slots_needed FROM work_shifts WHERE id = :id FOR UPDATE');
            $shiftStmt->execute(['id' => $shiftId]);
            $shift = $shiftStmt->fetch();

            if (!$shift) {
                $pdo->rollBack();
                sfv_error('Schicht wurde nicht gefunden.', 404);
            }

            $checkStmt = $pdo->prepare('SELECT id FROM work_signups WHERE shift_id = :sid AND user_id = :uid LIMIT 1');
            $checkStmt->execute(['sid' => $shiftId, 'uid' => $user['id']]);
            $existing = $checkStmt->fetch();

            if ($existing) {
                $pdo->prepare('DELETE FROM work_signups WHERE id = :id')->execute(['id' => (int) $existing['id']]);
                $joined = false;
                $msg = 'Du wurdest aus „' . $shift['title'] . '“ ausgetragen.';
            } else {
                $countStmt = $pdo->prepare('SELECT COUNT(*) FROM work_signups WHERE shift_id = :sid');
                $countStmt->execute(['sid' => $shiftId]);
                $taken = (int) $countStmt->fetchColumn();

                if ($taken >= (int) $shift['slots_needed']) {
                    $pdo->rollBack();
                    sfv_error('Diese Schicht ist leider bereits voll besetzt.', 409);
                }

                $pdo->prepare(
                    'INSERT INTO work_signups (shift_id, user_id, note) VALUES (:sid, :uid, :note)'
                )->execute([
                    'sid' => $shiftId,
                    'uid' => $user['id'],
                    'note' => $note !== '' ? $note : null,
                ]);
                $joined = true;
                $msg = 'Super! Du bist für „' . $shift['title'] . '“ eingetragen.';
            }

            $pdo->commit();
        } catch (Throwable $txErr) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $txErr;
        }

        $showHelpers = sfv_user_can($user, 'view_shift_helpers', $pdo);
        sfv_json([
            'ok' => true,
            'joined' => $joined,
            'message' => $msg,
            'events' => sfv_fetch_events_with_shifts($pdo, $user['id'], $showHelpers),
        ]);
    }

    if ($action === 'donors' && $method === 'GET') {
        if (!sfv_user_can($user, 'view_donors', $pdo)) {
            sfv_error('Deine Rolle hat keinen Zugriff auf die interne Spenderliste.', 403);
        }
        $q = (string) ($_GET['q'] ?? '');
        sfv_json([
            'donors' => sfv_fetch_internal_donors($pdo, $q),
        ]);
    }

    if ($action === 'donors_csv' && $method === 'GET') {
        if (!sfv_user_can($user, 'view_donors', $pdo) || !sfv_user_can($user, 'export_donors_csv', $pdo)) {
            sfv_error('Deine Rolle darf die Spenderliste nicht exportieren.', 403);
        }
        $donors = sfv_fetch_internal_donors($pdo, '');
        $filename = 'SFV_Spenderliste_' . date('Y-m-d') . '.csv';

        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store, no-cache, must-revalidate');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Datum', 'Spender', 'Abteilung', 'Bauteile / Zweck', 'Sichtbarkeit', 'Quelle', 'Betrag_EUR'], ';');
        foreach ($donors as $d) {
            fputcsv($out, [$d['date'], $d['name'], $d['dept'], $d['items'], $d['vis'], $d['src'], $d['amount']], ';');
        }
        fclose($out);
        exit;
    }

    sfv_error('Unbekannte Aktion oder HTTP-Methode.', 404);
} catch (Throwable $e) {
    error_log('[SFV API internal.php] ' . $e->getMessage());
    sfv_error('Interne Daten konnten nicht verarbeitet werden.', 500);
}
