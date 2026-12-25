<?php
/**
 * Con-Rechner (nur für die Besitzerin): mehrere Conventions planen – Schnellstart, Ausgaben (auch in Fremdwährung), Mitreisende mit
 * Abrechnung, Tagesbudget vor Ort, Rechner, Zeitplan, Packliste, Wunschliste, Notizen, Vergleich, Export/Import.
 * Diese Datei steuert nur Zugriff und Ablauf; Rechnen, Speichern und Ansichten liegen in inc/modules/conplan/.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/conplan.php';
require_once __DIR__ . '/inc/core/templates.php';

require_once __DIR__ . '/inc/modules/conplan/access.php';
$uid = con_require_access();   // die eine Zugangsprüfung (heute: nur die Besitzerin)

require_once __DIR__ . '/inc/modules/conplan/actions.php';
require_once __DIR__ . '/inc/modules/conplan/io.php';

/** Fehlerseite bei nicht lesbaren Daten: nichts wird überschrieben */
$fail = function (Throwable $e) { render_notice_page(500, '⚠', 'Con-Daten', $e->getMessage()); };

try {
    $data = con_load($uid);
} catch (ConStoreError $e) { $fail($e); }

$str = function ($v, string $def = ''): string { return is_string($v) ? $v : $def; };   // Listen in Parametern werden ignoriert
$cid = $str($_GET['c'] ?? $_POST['con'] ?? null, $data['active']);
if (con_index($data, $cid) === null) $cid = $data['active'];

// ---------- Exporte (nur lesen) ----------
if (isset($_GET['export'])) {
    $con = $data['plans'][con_index($data, $cid)];
    $slug = trim((string)preg_replace('/[^a-z0-9]+/i', '_', $con['name']), '_') ?: 'con';
    $kind = $str($_GET['export']);
    $send = function (string $type, string $name, string $body) { header('Content-Type: ' . $type); header('Content-Disposition: attachment; filename="' . $name . '"'); header('X-Content-Type-Options: nosniff'); echo $body; exit; };
    if ($kind === 'ics') $send('text/calendar; charset=utf-8', $slug . '_zeitplan.ics', con_export_ics($con));
    if ($kind === 'json') $send('application/json; charset=utf-8', $slug . '.json', con_export_json($data, $cid));
    if ($kind === 'json_all') $send('application/json; charset=utf-8', 'con-rechner_' . date('Y-m-d') . '.json', con_export_json($data));
    $send('text/csv; charset=utf-8', $slug . '_ausgaben.csv', con_export_csv($con));
}

// ---------- Änderungen ----------
$import_preview = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
    $tab = preg_replace('/\W/', '', $str($_POST['tab'] ?? null, 'overview'));
    $query = ['c' => $cid];
    try {
        if ($act === 'fx_suggest') {   // Kursvorschlag (EZB) – ändert nichts an den Con-Daten
            require_once __DIR__ . '/inc/modules/conplan/fx.php';
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(con_fx_suggest(), JSON_UNESCAPED_UNICODE);
            exit;
        }
        if ($act === 'import_preview') {   // nur ansehen: es wird noch nichts gespeichert
            $f = $_FILES['file'] ?? null;
            if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new InvalidArgumentException('Bitte eine JSON-Datei wählen.');
            if ($f['size'] > CON_IMPORT_MAX_BYTES) throw new InvalidArgumentException('Die Datei ist zu groß (höchstens 2 MB).');
            $raw = (string)file_get_contents($f['tmp_name']);
            $import_preview = ['parsed' => con_import_parse($raw), 'payload' => base64_encode($raw)];
        } else {
            $post = $_POST;
            $res = con_transaction($uid, function (array &$d) use ($cid, $post) { return con_do($d, $cid, $post); });
            if (!empty($_POST['ajax'])) { header('Content-Type: application/json'); echo json_encode(['ok' => true]); exit; }
            $query = ['c' => $res['cid']];
            if ($res['msg'] !== '') $query['msg'] = $res['msg'];
            if ($res['undo']) { $query['undo'] = $res['undo']['action']; $query['uid'] = $res['undo']['id']; }
            $tab = $res['tab'];
        }
    } catch (InvalidArgumentException $e) {
        if (!empty($_POST['ajax'])) { http_response_code(400); header('Content-Type: application/json'); echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE); exit; }
        $query['error'] = $e->getMessage();
    } catch (ConStoreError $e) { $fail($e); }
    if ($import_preview === null) {
        header('Location: conplan.php?' . http_build_query($query) . '#' . $tab, true, 303);
        exit;
    }
}

require __DIR__ . '/inc/modules/conplan/views/page.php';
