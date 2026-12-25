<?php
/**
 * GhostPlaner (früher Con-Rechner): eigene Pläne für Cons, Reisen, Events und Alltag – Kosten, Personen, Zeitplan, Aufgaben, Packliste.
 * Für alle angemeldeten Konten mit dem Recht planer.use; jedes Konto sieht nur Eigenes.
 * Diese Datei steuert nur Zugriff und Ablauf; Rechnen, Speichern und Ansichten liegen in inc/modules/conplan/.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/conplan.php';
require_once __DIR__ . '/inc/core/templates.php';
require_once __DIR__ . '/inc/modules/conplan/access.php';
require_once __DIR__ . '/inc/modules/conplan/actions.php';
require_once __DIR__ . '/inc/modules/conplan/io.php';

$str = function ($v, string $def = ''): string { return is_string($v) ? $v : $def; };   // Listen in Parametern werden ignoriert

// ---------- Kalender-Abo: ohne Anmeldung, nur mit der geheimen Adresse ----------
if (isset($_GET['feed'])) {
    [$status, $body] = con_feed_serve($str($_GET['feed']));
    http_response_code($status);
    header('Cache-Control: private, max-age=900');
    header('Referrer-Policy: no-referrer');
    if ($status !== 200) exit($status === 429 ? 'Zu viele Abrufe.' : 'Unbekannter Kalender-Link.');
    header('Content-Type: text/calendar; charset=utf-8');
    header('Content-Disposition: inline; filename="ghostplaner.ics"');
    exit($body);
}

$uid = con_require_access();   // die eine Zugangsprüfung; 0 = „Ansicht als Rolle“ (leer)

/** Fehlerseite bei nicht lesbaren Daten: nichts wird überschrieben */
$fail = function (Throwable $e) { render_notice_page(500, '⚠', 'Planer-Daten', $e->getMessage()); };

try {
    $data = $uid ? con_load($uid) : con_upgrade(['version' => CON_VERSION]);
} catch (ConStoreError $e) { $fail($e); }

$cid = $str($_GET['c'] ?? $_POST['con'] ?? null);
if ($cid !== '' && con_index($data, $cid) === null) $cid = '';   // fremde oder gelöschte Nummer: zur eigenen Übersicht

// ---------- Exporte (nur lesen) ----------
if ($str($_GET['export'] ?? null) !== '' && $uid) {
    $kind = $str($_GET['export']);
    $send = function (string $type, string $name, string $body) { header('Content-Type: ' . $type); header('Content-Disposition: attachment; filename="' . $name . '"'); header('X-Content-Type-Options: nosniff'); echo $body; exit; };
    if ($kind === 'json_all') $send('application/json; charset=utf-8', 'ghostplaner_' . date('Y-m-d') . '.json', con_export_json($data));
    if ($cid === '') render_notice_page(404, '⚠', 'Nicht gefunden', 'Diesen Plan gibt es nicht.');
    $con = $data['plans'][con_index($data, $cid)];
    $slug = trim((string)preg_replace('/[^a-z0-9]+/i', '_', $con['name']), '_') ?: 'plan';
    if ($kind === 'ics') $send('text/calendar; charset=utf-8', $slug . '_zeitplan.ics', con_export_ics($con));
    if ($kind === 'json') $send('application/json; charset=utf-8', $slug . '.json', con_export_json($data, $cid));
    $send('text/csv; charset=utf-8', $slug . '_ausgaben.csv', con_export_csv($con));
}

// ---------- Änderungen ----------
$import_preview = null;
$estimate_q = null;   // Schnellstart: rechnet per POST, damit Beträge nicht in Adressen und Protokollen stehen
$feed_url = '';
$flash = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $str($_POST['action'] ?? null);
    $tab = preg_replace('/\W/', '', $str($_POST['tab'] ?? null, 'overview'));
    $query = $cid !== '' ? ['c' => $cid] : [];
    try {
        if ($act === 'fx_suggest') {   // Kursvorschlag (EZB) – ändert nichts an den Plan-Daten
            require_once __DIR__ . '/inc/modules/conplan/fx.php';
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(con_fx_suggest(), JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($act === 'estimate') {   // Schnellstart: nur rechnen, nichts speichern
            $estimate_q = array_filter($_POST, 'is_string');
        } elseif ($act === 'import_preview') {   // nur ansehen: es wird noch nichts gespeichert
            $f = $_FILES['file'] ?? null;
            if ($f && in_array($f['error'] ?? 1, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) throw new InvalidArgumentException('Die Datei ist größer, als dieser Server beim Hochladen annimmt.');
            if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new InvalidArgumentException('Bitte eine JSON-Datei wählen.');
            if ($f['size'] > CON_IMPORT_MAX_BYTES) throw new InvalidArgumentException('Die Datei ist zu groß (höchstens 10 MB).');
            $raw = (string)file_get_contents($f['tmp_name']);
            $import_preview = ['parsed' => con_import_parse($raw), 'payload' => base64_encode((string)gzencode($raw))];
        } elseif ($act === 'feed_create') {   // die Adresse wird nur jetzt angezeigt
            $token = con_feed_create($uid);
            $feed_url = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . preg_replace('/[^a-z0-9.:\[\]-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? '')) . rtrim(dirname((string)$_SERVER['SCRIPT_NAME']), '/\\') . '/planer.php?feed=' . $token;
            $flash = 'Neue Kalender-Adresse erzeugt. Sie wird nur jetzt angezeigt.';
        } elseif ($act === 'feed_revoke') {
            con_feed_revoke($uid);
            header('Location: planer.php?msg=' . urlencode('Kalender-Adresse widerrufen.'), true, 303);
            exit;
        } elseif ($act === 'segment_add') {   // Übergabe aus der Bahn-Suche: nur die signierten Daten von bahn.php
            require_once __DIR__ . '/inc/modules/bahn.php';
            if (!bahn_enabled() || !bahn_may(current_user())) throw new InvalidArgumentException('Die Bahn-Suche ist gerade ausgeschaltet.');
            try { $reise = bahn_unpack($_POST['reise'] ?? null, $_POST['sig'] ?? null); } catch (BahnError $e) { throw new InvalidArgumentException($e->getMessage()); }
            $post = ['action' => 'segment_add', '_reise' => $reise];
            $target = $str($_POST['target'] ?? null);
            if ($target !== '' && con_index($data, $target) === null) throw new InvalidArgumentException('Diesen Plan gibt es nicht mehr.');
            $res = con_transaction($uid, function (array &$d) use ($target, $post, $uid) { return con_do($d, $target, $post, $uid); });
            header('Location: planer.php?' . http_build_query(['c' => $res['cid'], 'msg' => $res['msg']]) . '#bahn', true, 303);
            exit;
        } elseif ($act === 'planer_pause') {
            if (!con_may('pause')) throw new InvalidArgumentException('Dafür fehlt dir das Recht.');
            set_setting('planer_on', con_planer_on() ? '0' : '1');
            audit(con_planer_on() ? 'GhostPlaner eingeschaltet' : 'GhostPlaner pausiert', '', 'warn');
            header('Location: planer.php?msg=' . urlencode('Gespeichert.'), true, 303);
            exit;
        } else {
            $post = $_POST;
            unset($post['_reise']);
            $res = con_transaction($uid, function (array &$d) use ($cid, $post, $uid) { return con_do($d, $cid, $post, $uid); });
            if (!empty($_POST['ajax'])) { header('Content-Type: application/json'); echo json_encode(['ok' => true]); exit; }
            $query = $res['cid'] !== '' && ($cid !== '' || in_array($act, ['plan_new', 'con_duplicate', 'estimate_apply'], true)) ? ['c' => $res['cid']] : [];
            if ($act === 'con_delete' || $str($_POST['from'] ?? null) === 'list') $query = [];
            if ($res['msg'] !== '') $query['msg'] = $res['msg'];
            if ($res['undo']) { $query['undo'] = $res['undo']['action']; $query['uid'] = $res['undo']['id']; }
            $tab = $res['tab'];
            if ($cid !== '' && ctype_digit($str($_GET['n'] ?? null))) $query['n'] = $_GET['n'];   // Länge der Ausgabenliste behalten
        }
    } catch (InvalidArgumentException $e) {
        if (!empty($_POST['ajax'])) { http_response_code(400); header('Content-Type: application/json'); echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE); exit; }
        $query['error'] = $e->getMessage();
    } catch (ConStoreError $e) { $fail($e); }
    if ($import_preview === null && $feed_url === '' && $estimate_q === null) {
        header('Location: planer.php' . ($query ? '?' . http_build_query($query) : '') . (isset($query['c']) ? '#' . $tab : ''), true, 303);
        exit;
    }
    if ($feed_url !== '') $cid = '';
}

require __DIR__ . '/inc/modules/conplan/views/' . ($cid !== '' && !$import_preview ? 'page.php' : 'plans.php');
