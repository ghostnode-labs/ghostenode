<?php
/**
 * 🖼 VRChat-Poster – Dashboard für feste Bild-Adressen (Logik: inc/modules/posters.php, Auslieferung: p.php).
 * Gäste sehen nur öffentliche Slots/Bilder; alles andere hängt an den Rollenrechten posters.* und den Freigaben je Slot/Bild.
 */
require_once __DIR__ . '/inc/modules/posters.php';
require_once __DIR__ . '/inc/core/format.php';

auth_require_setup();

// ---------- Vorschaubilder ----------
if (isset($_GET['thumb'])) ps_thumb((int)$_GET['thumb']);

// ---------- JSON-Schnittstelle ----------
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $act = (string)$_GET['api'];
    $in = $_POST;
    $out = function ($d) { echo json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit; };
    try {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!is_logged_in()) throw new InvalidArgumentException('Bitte anmelden.');
            if (!same_origin_request()) { audit('Anfrage abgelehnt', 'Poster: fremde Herkunft', 'security'); throw new InvalidArgumentException('Anfrage abgelehnt (fremde Herkunft).'); }
            if (($tfw = twofa_no2fa_reason(current_user())) !== '') { audit('Aktion verweigert (2FA-Hebel)', 'Poster – Anmeldung ohne zweiten Faktor', 'security'); throw new InvalidArgumentException($tfw); }   // 🔐 z. B. Upload-Token
        } elseif (!in_array($act, ['list', 'slot', 'schedule', 'stats'], true)) throw new InvalidArgumentException('Nur per POST.');
        $id = (int)($in['id'] ?? $_GET['id'] ?? 0);
        $u = current_user();
        switch ($act) {
            case 'list':
                $c = ps_cfg();
                $res = ['slots' => ps_slots_visible(), 'me' => $u ? ['id' => (int)$u['id'], 'name' => user_label($u), 'perms' => array_values(array_filter($u['permissions'], fn($p) => strpos($p, 'posters.') === 0)),
                        'used' => ps_used_bytes((int)$u['id']), 'gl' => in_array('ghostlinks.create', $u['permissions'], true)] : null,
                        'cfg' => ['max_mb' => $c['max_mb'], 'max_dim' => $c['max_dim'], 'quota_mb' => $c['quota_mb'], 'ftp' => $c['ftp'], 'links' => $c['links'], 'live_min' => $c['live_min']],
                        'levels' => PS_LEVEL_LABEL, 'vis' => PS_VIS, 'modes' => PS_MODES, 'fits' => PS_FITS];
                if ($u && array_intersect(['posters.edit', 'posters.manage'], $u['permissions'])) $res['users'] = array_map(fn($x) => ['id' => (int)$x['id'], 'name' => $x['display_name'] !== '' ? $x['display_name'] . ' (@' . $x['username'] . ')' : $x['username']], ps_users_list());
                $out($res);
            case 'slot':
                $s = ps_need_slot($id, 'view');
                $lvl = ps_slot_level($s);
                $r = ['slot' => ps_slot_public($s, $u), 'images' => ps_images_visible($s)];
                if (PS_LEVELS[$lvl] >= PS_LEVELS['edit']) { $r['hits'] = ps_hits($id); $r['log'] = ps_log_list($id); }
                if ($lvl === 'manage') { $r['acl'] = ps_acl($id); $r['groups'] = ps_group_acl($id); $r['group_opts'] = ps_group_options($u); }
                $out($r);
            case 'schedule':   // 9.3: Zeitplan-Kalender (Zeitraum als Unix-Zeit)
                if (!$u) throw new InvalidArgumentException('Bitte anmelden.');
                $out(ps_schedule((int)($_GET['from'] ?? 0), (int)($_GET['to'] ?? 0), (int)($_GET['slot'] ?? 0)));
            case 'stats':      // 9.3: Abrufe je Tag
                if (!$u) throw new InvalidArgumentException('Bitte anmelden.');
                $out(ps_stats_data((int)($_GET['days'] ?? 30), (int)($_GET['slot'] ?? 0)));
            case 'plan':
                $img = ps_plan($id, (int)($in['img'] ?? 0), (string)($in['start_at'] ?? ''), (string)($in['end_at'] ?? ''), ($in['set_mode'] ?? '') === '1');
                $out(['msg' => 'Eingeplant.', 'image' => ['id' => (int)$img['id'], 'start' => (int)$img['start_at'], 'end' => (int)$img['end_at']]]);
            case 'group_set': ps_group_set($id, (string)($in['kind'] ?? ''), (int)($in['ref'] ?? 0), (string)($in['level'] ?? '')); $out(['groups' => ps_group_acl($id)]);
            case 'create': $s = ps_slot_create($in); $out(['slot' => ps_slot_public($s, $u)]);
            case 'save': $s = ps_slot_save($id, $in); $out(['slot' => ps_slot_public($s, $u), 'msg' => 'Gespeichert.']);
            case 'delete': ps_slot_delete($id); $out(['msg' => 'Slot gelöscht.']);
            case 'token': $t = ps_token_new($id); $s = ps_slot($id); $out(['token' => $t, 'endpoint' => ps_base_url() . '/p.php/' . $s['slug'], 'url' => ps_public_url($s)]);
            case 'upload':
                $s = ps_need_slot($id, 'upload');
                if (empty($_FILES['files'])) throw new InvalidArgumentException('Keine Datei – evtl. größer als upload_max_filesize (' . ini_get('upload_max_filesize') . ').');
                $r = ps_upload_files($s, $_FILES['files'], ['activate' => ($in['activate'] ?? '') === '1' && ps_can($s, 'edit')]);
                $out(['added' => count(array_filter($r['images'], fn($i) => empty($i['duplicate']))), 'dupes' => count(array_filter($r['images'], fn($i) => !empty($i['duplicate']))), 'errors' => $r['errors']]);
            case 'url':
                $s = ps_need_slot($id, 'upload');
                $img = ps_add_url($s, (string)($in['url'] ?? ''), ($in['live'] ?? '') === '1', ($in['activate'] ?? '') === '1' && ps_can($s, 'edit'));
                $out(['msg' => !empty($img['duplicate']) ? 'Dieses Bild ist schon im Slot.' : 'Bild übernommen.']);
            case 'ftp':
                ps_need_slot($id, 'upload');
                $r = ps_ftp_import($id);
                $out(['msg' => $r['n'] . ' Bild(er) aus dem FTP-Ordner übernommen.', 'errors' => $r['errors']]);
            case 'activate': ps_activate($id, (int)($in['img'] ?? 0)); $out(['msg' => 'Ist jetzt das aktive Bild.']);
            case 'reorder': ps_reorder($id, json_decode((string)($in['ids'] ?? '[]'), true) ?: []); $out(['msg' => 'Reihenfolge gespeichert.']);
            case 'image_save': ps_image_save((int)($in['img'] ?? 0), $in); $out(['msg' => 'Bild gespeichert.']);
            case 'image_delete': ps_image_delete((int)($in['img'] ?? 0)); $out(['msg' => 'Bild gelöscht.']);
            case 'image_move': ps_move_image((int)($in['img'] ?? 0), (int)($in['to'] ?? 0)); $out(['msg' => 'Bild verschoben.']);
            case 'acl_set': ps_acl_set($id, (int)($in['user'] ?? 0), (string)($in['level'] ?? '')); $out(['acl' => ps_acl($id)]);
            case 'owner_set': ps_owner_set($id, (int)($in['user'] ?? 0)); $out(['msg' => 'Besitzer geändert.']);
            case 'image_acl': $out(['acl' => ps_image_acl((int)($in['img'] ?? 0))]);
            case 'image_acl_set': ps_image_acl_set((int)($in['img'] ?? 0), (int)($in['user'] ?? 0), (string)($in['level'] ?? '')); $out(['acl' => ps_image_acl((int)($in['img'] ?? 0))]);
        }
        throw new InvalidArgumentException('Unbekannte Aktion.');
    } catch (Throwable $e) {
        http_response_code($e instanceof InvalidArgumentException ? 400 : 500);
        if (!($e instanceof InvalidArgumentException)) error_log('Poster: ' . $e->getMessage());
        $out(['error' => $e instanceof InvalidArgumentException || $e instanceof RuntimeException ? $e->getMessage() : 'Interner Fehler.']);
    }
}
$me = current_user();
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>VRCHAT-POSTER · GHOST NODE</title>
    <?php echo emoji_favicon('medien'); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <link rel="stylesheet" href="assets/css/poster.css">
</head>
<body>
<?php auth_corner(); ?>
<div class="wrapper ps-wrap">
    <div class="nav-bar">
        <a href="dashboard.php" class="nav-back">&larr; ZUM DASHBOARD</a>
        <div class="nav-tabs">
            <a href="nexus.php" class="nav-tab">VRC Nexus</a>
            <?php if (can('posters.manage') && can('admin.access')): ?><a href="admin.php?tab=posters" class="nav-tab">Poster-Admin</a><?php endif; ?>
        </div>
    </div>
    <header class="ps-head">
        <div>
            <div class="ps-eyebrow">VRCHAT // POSTER // FESTE BILD-ADRESSEN</div>
            <h1>VRChat-Poster</h1>
            <p class="muted">Eine Adresse pro Poster – das Bild dahinter tauschst du jederzeit: hochladen (Drag &amp; Drop, Einfügen), per Bildlink oder per FTP. Mit Rotation, Zeitplan, Verlauf und Rechten je Benutzer.</p>
        </div>
        <div class="ps-me" id="psMe"></div>
    </header>
    <?php if ($me): ?>
    <div class="ps-views-nav" role="group" aria-label="Ansicht">
        <button type="button" class="btn btn-sm on" data-view="slots" aria-pressed="true">Slots</button>
        <button type="button" class="btn btn-sm" data-view="plan" aria-pressed="false">Zeitplan</button>
        <button type="button" class="btn btn-sm" data-view="stats" aria-pressed="false">Statistik</button>
    </div>
    <?php endif; ?>
    <div class="ps-bar" id="psSlotsBar">
        <input type="search" id="psSearch" placeholder="Slots suchen (Titel, Adresse, Ordner) …" aria-label="Slots suchen">
        <select id="psFolder" aria-label="Ordner"><option value="">Alle Ordner</option></select>
        <select id="psSort" aria-label="Sortierung"><option value="folder">Ordner</option><option value="updated">Zuletzt geändert</option><option value="hits">Meiste Abrufe</option><option value="title">Titel A–Z</option></select>
        <span class="ps-sp"></span>
        <button type="button" class="btn btn-gold" id="psNew" style="display:none">＋ Neuer Slot</button>
    </div>
    <div id="psGrid" class="ps-grid"><div class="muted">Lade …</div></div>
    <?php if ($me): ?>
    <div class="ps-v nx-masonry" id="psPlan" hidden>
        <section class="panel sz-xl ps-calp" aria-labelledby="psCalH">
            <div class="panel-title"><span id="psCalH">// Zeitplan-Kalender</span>
                <span class="ps-calctl">
                    <select id="psCalSlot" aria-label="Slot"><option value="0">Alle Slots</option></select>
                    <span class="ps-seg" role="group" aria-label="Zeitraum"><button type="button" class="btn btn-sm on" data-calmode="month" aria-pressed="true">Monat</button><button type="button" class="btn btn-sm" data-calmode="week" aria-pressed="false">Woche</button></span>
                    <button type="button" class="btn btn-sm" data-calnav="-1" aria-label="Zurück">◀</button><button type="button" class="btn btn-sm" data-calnav="0">Heute</button><button type="button" class="btn btn-sm" data-calnav="1" aria-label="Weiter">▶</button>
                </span>
            </div>
            <h3 class="ps-calrange" id="psCalRange" aria-live="polite"></h3>
            <div id="psCal" class="ps-cal"></div>
            <p class="muted small">Geplante Bilder ziehst du auf einen anderen Tag (Uhrzeit und Dauer bleiben) oder klickst sie an, um sie im Formular zu ändern. Ein Klick auf die Tageszahl plant einen ganzen Tag. = Konflikt.</p>
        </section>
        <section class="panel sz-m" aria-labelledby="psConfH"><div class="panel-title"><span id="psConfH">// Konflikte &amp; Hinweise</span></div><div id="psConf" class="ps-conf"></div></section>
        <section class="panel sz-m" aria-labelledby="psPlanH"><div class="panel-title"><span id="psPlanH">// ＋ Bild einplanen</span></div>
            <form id="psPlanForm" class="ps-form">
                <label>Slot<select name="slot" id="psPlSlot" required></select></label>
                <label>Bild<select name="img" id="psPlImg" required></select></label>
                <label>Zeigen ab<input type="datetime-local" name="start_at" id="psPlStart"></label>
                <label>Zeigen bis<input type="datetime-local" name="end_at" id="psPlEnd"></label>
                <label class="chk wide" id="psPlModeL"><input type="checkbox" name="set_mode" value="1" checked> Slot auf „Nach Zeitplan“ stellen</label>
                <div class="wide ps-ia"><button class="btn btn-gold">Einplanen</button><button type="button" class="btn" id="psPlClear">Zeitfenster entfernen</button></div>
            </form>
            <p class="muted small">Leer = ohne Grenze. Im Modus „Nach Zeitplan“ zeigt die Poster-URL das Bild mit dem jüngsten „Zeigen ab“, das gerade gilt.</p>
        </section>
    </div>
    <div class="ps-v nx-masonry" id="psStats" hidden>
        <section class="panel sz-xl" aria-labelledby="psStH">
            <div class="panel-title"><span id="psStH">// Abrufe je Tag</span>
                <span class="ps-calctl"><select id="psStSlot" aria-label="Slot"><option value="0">Alle meine Slots</option></select>
                <select id="psStDays" aria-label="Zeitraum"><option value="7">7 Tage</option><option value="30" selected>30 Tage</option><option value="90">90 Tage</option></select></span>
            </div>
            <div id="psStKpi" class="ps-kpis"></div>
            <div id="psStChart" class="ps-chart"></div>
            <details class="ps-sttbl"><summary>Als Tabelle anzeigen</summary><div id="psStTable" class="tbl-wrap"></div></details>
            <p class="muted small">Gezählt wird nur eine Zahl je Slot und Tag – keine IP-Adressen, keine Benutzerdaten. „Aus VRChat“ erkennt die Webseite am Programm-Kennzeichen des Unity-Bildladers (Schätzung).</p>
        </section>
        <section class="panel sz-m" aria-labelledby="psStTopH"><div class="panel-title"><span id="psStTopH">// Meiste Abrufe</span></div><div id="psStTop"></div></section>
        <section class="panel sz-m" aria-labelledby="psStIdxH"><div class="panel-title"><span id="psStIdxH">// # Feste Adressen (?i=N)</span></div><div id="psStIdx"></div></section>
    </div>
    <?php endif; ?>
    <p class="muted small ps-foot">Tipp: Dateien direkt auf eine Slot-Kachel ziehen lädt sie in diesen Slot hoch. In VRChat lädt der Bildlader nur Adressen von vertrauenswürdigen Seiten – für eigene Domains muss in VRChat „Allow Untrusted URLs“ aktiv sein, oder die Welt nutzt einen eigenen Lader.</p>
</div>

<div class="ps-modal" id="psModal" hidden><div class="ps-box" role="dialog" aria-modal="true" aria-labelledby="psTitle"><button type="button" class="ps-x" data-close aria-label="Schließen">✕</button><div id="psBody"></div></div></div>
<div class="ps-toast" id="psToast" hidden></div>
<script>window.PS_LOGGED_IN = <?php echo $me ? 'true' : 'false'; ?>;</script>
<script src="assets/js/qr.js"></script>
<script src="assets/js/poster.js"></script>
</body>
</html>
