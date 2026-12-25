<?php
/**
 * 🧩 Marktplatz 2.0 (9.3): Plugins, Widgets, Themes, Automationen und OSC-Szenen an einem Ort – gemeinsame Suche, Bewertungen, Meldungen.
 *
 * Schnittstellen für die Apps (unverändert seit 4.4 / 8.0.5 – VRC Nexus und D2 Nexus verlassen sich darauf):
 *   market.php?api=index                 signierter Plugin-Katalog {index, sig, key}
 *   market.php?dl=<id>&v=<version>       .nxp-Paket
 *   market.php?api=submit|review|delete  (POST, angemeldet) Plugins einreichen/prüfen/löschen
 *   themes.php?api=index|got|submit|…    Themes (eigene Datei, unverändert)
 * Neu in 9.3:
 *   market.php?api=scenes                              signierter Katalog der OSC-Szenen {index, sig, key} (für VRC Nexus 9.3)
 *   market.php?scene=<id>                              OSC-Szene als Text „NXSCENE1.…“, unverändert wie hochgeladen (.nxscene)
 *   market.php?api=packages[&kind=automation|scene]   signierter Katalog aller Pakete (gleicher Schlüssel)
 *   market.php?api=pkg&kind=…&id=…[&dl=1]             Paket (Automation: kanonisches JSON; Szene: Text) – SHA-256 wie im Katalog
 *   market.php?api=theme&id=…                          Theme als JSON-Datei (zum Übernehmen in der App)
 *   POST api=pkg_check | pkg_submit | pkg_delete | rate | report
 * Formate: OSC-Szenen „NXSCENE1“ (Format der App) und „nexus-automation“ v1 – inc/modules/market2.php und docs/market-packages.md.
 * Szenen aus der App: client.php?a=scene_submit (Geräte-Token).
 */
require_once __DIR__ . '/inc/modules/market2.php';
require_once __DIR__ . '/inc/modules/mkstart.php';
require_once __DIR__ . '/inc/modules/admindl.php';
require_once __DIR__ . '/inc/core/format.php';
require_once __DIR__ . '/inc/core/widgets.php';
auth_require_setup();

if (isset($_GET['adl'])) adl_request(is_string($_GET['adl']) ? $_GET['adl'] : '');

if (isset($_GET['dl']) && ($_GET['api'] ?? '') !== 'pkg') mk_download((string)$_GET['dl'], (string)($_GET['v'] ?? ''));
if (isset($_GET['scene'])) {   // 9.3: OSC-Szene für die App – Text unverändert (NXSCENE1.…)
    $p = mkt_pkg_fetch('scene', (string)$_GET['scene'], current_user());
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    if (!$p) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('Nicht gefunden.'); }
    header('Content-Type: text/plain; charset=utf-8');
    header('Access-Control-Allow-Origin: *');
    header('X-Content-SHA256: ' . $p['sha256']);
    header('Content-Disposition: attachment; filename="' . $p['slug'] . '.nxscene"');
    echo $p['data'];
    exit;
}

if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $out = function ($d, int $code = 200) { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; };
    try {
        $act = (string)$_GET['api'];
        if ($act === 'index') { header('Access-Control-Allow-Origin: *'); $out(mk_index()); }
        if ($act === 'scenes') { header('Access-Control-Allow-Origin: *'); $out(mkt_scene_index()); }
        if ($act === 'packages') { header('Access-Control-Allow-Origin: *'); $out(mkt_pkg_index((string)($_GET['kind'] ?? ''))); }
        if ($act === 'pkg') {
            $p = mkt_pkg_fetch((string)($_GET['kind'] ?? ''), (string)($_GET['id'] ?? ''), current_user());
            if (!$p) $out(['error' => 'Nicht gefunden.'], 404);
            header('Access-Control-Allow-Origin: *');
            header('X-Content-SHA256: ' . $p['sha256']);
            if ($p['kind'] === 'scene') header('Content-Type: text/plain; charset=utf-8');
            if (!empty($_GET['dl'])) header('Content-Disposition: attachment; filename="' . $p['slug'] . ($p['kind'] === 'scene' ? '.nxscene' : ($p['kind'] === MKL_KIND ? '.discord-layout.json' : '.nexus-automation.json')) . '"');
            http_response_code(200); echo $p['data']; exit;
        }
        if ($act === 'theme') {
            $t = tm_load()[preg_replace('/[^a-z0-9-]/', '', (string)($_GET['id'] ?? ''))] ?? null;
            if (!$t || ($t['status'] ?? '') !== 'approved') $out(['error' => 'Nicht gefunden.'], 404);
            header('Content-Disposition: attachment; filename="' . $t['id'] . '.theme.json"');
            $out(['format' => 1, 'id' => $t['id'], 'name' => $t['name'], 'author' => $t['author'], 'scheme' => $t['scheme'], 'colors' => $t['colors']]);
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new InvalidArgumentException('Nur per POST.');
        if (!is_logged_in()) throw new InvalidArgumentException('Bitte anmelden.');
        if (!same_origin_request()) throw new InvalidArgumentException('Anfrage abgelehnt (fremde Herkunft).');
        $me = current_user();
        if (($tfw = twofa_no2fa_reason($me)) !== '') { audit('Aktion verweigert (2FA-Hebel)', basename(__FILE__) . ' – Anmeldung ohne zweiten Faktor', 'security'); throw new InvalidArgumentException($tfw); }   // 🔐 Anmeldung ohne 2FA (Schalter der Besitzerin)
        $raw = function (): string {   // Paket aus Textfeld oder Datei
            $j = (string)($_POST['json'] ?? '');
            $f = $_FILES['file'] ?? null;
            if (is_array($f) && ($f['error'] ?? 4) === UPLOAD_ERR_OK && is_uploaded_file((string)$f['tmp_name'])) {
                if ((int)$f['size'] > MKT_MAX_BYTES) throw new InvalidArgumentException('Paket zu groß (max. 256 KB).');
                $j = (string)file_get_contents((string)$f['tmp_name']);
            }
            return $j;
        };
        $meta = fn() => ['name' => (string)($_POST['name'] ?? ''), 'description' => (string)($_POST['description'] ?? ''), 'author' => (string)($_POST['author'] ?? ''), 'tags' => (string)($_POST['tags'] ?? ''), 'category' => (string)($_POST['category'] ?? '')];
        switch ($act) {
            case 'submit': $r = mk_submit($_FILES['file'] ?? [], (string)($_POST['category'] ?? ''), (string)($_POST['changelog'] ?? ''), (string)($_POST['tags'] ?? ''));
                $out(['msg' => $r['plugin']['name'] . ' ' . $r['plugin']['version'] . ($r['status'] === 'approved' ? ' ist veröffentlicht.' : ' ist eingereicht und wartet auf Prüfung.')]);
            case 'review': mk_review((string)($_POST['id'] ?? ''), (string)($_POST['version'] ?? ''), (string)($_POST['decision'] ?? ''), (string)($_POST['note'] ?? '')); $out(['msg' => 'Gespeichert.']);
            case 'delete': mk_delete((string)($_POST['id'] ?? ''), (string)($_POST['version'] ?? '')); $out(['msg' => 'Gelöscht.']);
            case 'pkg_check':
                $kind = (string)($_POST['kind'] ?? '');
                $p = mkt_validate_package($kind, $raw(), $meta());
                $out(['ok' => true, 'name' => $p['data']['name'], 'sha256' => $p['sha256'], 'size' => $p['size'], 'signed' => $p['signed'], 'summary' => mkt_describe($kind, $p['data'])]);
            case 'pkg_submit':
                $kind = (string)($_POST['kind'] ?? '');
                $r = mkt_pkg_submit($me, $kind, $raw(), $meta(), (string)($_POST['update'] ?? ''));
                $out(['msg' => (MKT_TYPES[$kind][0] ?? '') . ' ' . $r['name'] . ($r['status'] === 'approved' ? ' ist veröffentlicht.' : ' ist eingereicht und wartet auf Prüfung.'), 'slug' => $r['slug'], 'status' => $r['status']]);
            case 'start_flag': mks_flag((string)($_POST['kind'] ?? ''), (string)($_POST['ref'] ?? ''), (string)($_POST['on'] ?? '1') === '1', mks_require_manage($me)); $out(['msg' => 'Gespeichert.']);
            case 'start_add': mks_add((string)($_POST['title'] ?? ''), (string)($_POST['description'] ?? ''), (string)($_POST['url'] ?? ''), mks_require_manage($me)); $out(['msg' => 'Eintrag hinzugefügt.']);
            case 'start_del': mks_del((int)($_POST['id'] ?? 0), mks_require_manage($me)); $out(['msg' => 'Entfernt.']);
            case 'pkg_delete': mkt_pkg_delete((int)($_POST['id'] ?? 0), $me); $out(['msg' => 'Gelöscht.']);
            case 'rate':
                $r = mkt_rate($me, (string)($_POST['kind'] ?? ''), (string)($_POST['ref'] ?? ''), (int)($_POST['stars'] ?? 0));
                $out(['msg' => 'Danke für deine Bewertung!', 'rating' => $r]);
            case 'report':
                mkt_report($me, (string)($_POST['kind'] ?? ''), (string)($_POST['ref'] ?? ''), (string)($_POST['reason'] ?? ''), (string)($_POST['detail'] ?? ''));
                $out(['msg' => 'Danke – die Meldung ist bei der Moderation.']);
        }
        throw new InvalidArgumentException('Unbekannte Aktion.');
    } catch (Throwable $e) {
        if (!($e instanceof InvalidArgumentException)) error_log('Marktplatz: ' . $e->getMessage());
        $out(['error' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Interner Fehler.'], $e instanceof InvalidArgumentException ? 400 : 500);
    }
}

$me = current_user();
$canSubmit = $me && (can('market.submit') || can('market.manage'));
$canManage = $me && can('market.manage');
$cfg = mkt_cfg();
$TYPEALIAS = ['layouts' => 'discord-layout', 'discord-layouts' => 'discord-layout', 'plugins' => 'plugin', 'widgets' => 'widget', 'themes' => 'theme', 'automations' => 'automation', 'automationen' => 'automation', 'scenes' => 'scene', 'szenen' => 'scene'];
$TYPEALIAS['alle'] = '';
$type = (string)($_GET['type'] ?? '');
$type = $TYPEALIAS[$type] ?? (isset(MKT_TYPES[$type]) ? $type : '');
$authorId = max(0, (int)($_GET['author'] ?? 0));
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
$items = mkt_catalog($me);
if ($authorId) $items = array_values(array_filter($items, fn($i) => $i['owner'] === $authorId));
$author = $authorId ? mkt_author($authorId) : null;
$counts = array_fill_keys(array_keys(MKT_TYPES), 0);
foreach ($items as $i) $counts[$i['type']]++;
usort($items, fn($a, $b) => $b['downloads'] <=> $a['downloads'] ?: strcasecmp($a['name'], $b['name']));
$myStars = $me ? mkt_my_ratings((int)$me['id']) : [];
$mine = $me ? mkt_mine((int)$me['id']) : [];
$myPkgs = $me ? mkt_pkgs('', '', (int)$me['id']) : [];
$pendingN = 0;
if ($canManage) { foreach (mk_pending() as $_) $pendingN++; foreach (tm_load() as $t) if (($t['status'] ?? '') === 'pending') $pendingN++; $pendingN += count(mkt_pkgs('pending')) + count(mkt_assets(['status' => 'pending'])) + mkt_report_count(); }
$allTags = [];
foreach ($items as $i) foreach ($i['tags'] as $t) $allTags[$t] = ($allTags[$t] ?? 0) + 1;
arsort($allTags);
$permChips = fn(array $perms) => implode('', array_map(fn($p) => '<span class="mk-perm">' . (MK_PERMS[$p][0] ?? '?') . ' ' . e(MK_PERMS[$p][1] ?? $p) . '</span>', $perms)) ?: '<span class="mk-perm ok">keine besonderen Rechte</span>';
/** 9.4 Plugins 2.0: Abzeichen, Einstellungs-Seite, eigenes Panel */
$v2Chips = fn(array $x) => (($x['format'] ?? 1) === 2 ? '<span class="mk-chip mk-v2" title="Neues Plugin-Format: Rechte einzeln wählbar, Einstellungs-Seite, eigenes Panel (VRC Nexus ab 9.4)">✦ Plugins 2.0</span>' : '')
    . (!empty($x['settings']) ? '<span class="mk-chip">Einstellungs-Seite</span>' : '') . (!empty($x['panel']) ? '<span class="mk-chip">Eigenes Panel</span>' : '');
$appChips = fn(array $apps) => implode('', array_map(fn($a) => '<span class="mk-chip">' . (MK_APPS[$a][0] ?? '') . ' ' . e(MK_APPS[$a][2] ?? $a) . '</span>', $apps));
$fmtSize = fn(int $b) => $b > 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, round($b / 1024)) . ' KB';
$stars = function (array $r): string {
    if (!$r[1]) return '<span class="mk-stars none">noch keine Bewertung</span>';
    $full = (int)round($r[0]);
    return '<span class="mk-stars" title="' . e(str_replace('.', ',', (string)$r[0])) . ' von 5 Sternen, ' . (int)$r[1] . ' Bewertung(en)"><span aria-hidden="true">' . str_repeat('★', $full) . str_repeat('☆', 5 - $full) . '</span> ' . e(str_replace('.', ',', (string)$r[0])) . ' <small>(' . (int)$r[1] . ')</small></span>';
};
$authorLink = function (array $i): string {
    $name = $i['author'];
    if ($i['owner'] > 0) {
        $a = mkt_author($i['owner']);
        if ($name === '') $name = $a['name'];
        return 'von <a href="market.php?author=' . $i['owner'] . '">' . e($name !== '' ? $name : 'Unbekannt') . '</a>';
    }
    return $name !== '' ? 'von ' . e($name) : '';
};
$exScene = '';
$exAuto = json_encode(['format' => 'nexus-automation', 'v' => 1, 'name' => 'Freundliche Begrüßung', 'description' => 'Begrüßt Freunde, die deine Instanz betreten, in der Chatbox.', 'author' => '',
    'rules' => [['name' => 'Hallo Freund', 'trigger' => 'player_join', 'arg' => 'friends', 'script' => "chatbox Hallo {spieler_name}!\nwait 5\nchatbox", 'cooldown' => 60, 'window' => '', 'only_game' => true]]],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$exLayout = json_encode(['format' => 'ghostnode-discord-layout', 'version' => 1, 'name' => 'Kleine Community', 'description' => 'Info, Chat und ein Sprachkanal.', 'author' => '', 'adult' => false,
    'roles' => [['key' => 'mod', 'name' => 'Moderation', 'color' => '#3ad8ff', 'hoist' => true, 'mentionable' => false, 'permissions' => ['ManageMessages', 'MuteMembers']]],
    'categories' => [['name' => 'Info', 'overwrites' => [['role' => '@everyone', 'allow' => ['ViewChannel'], 'deny' => ['SendMessages']]], 'channels' => [['name' => '・regeln', 'type' => 'text', 'sync' => true]]],
        ['name' => 'Chat', 'channels' => [['name' => '・allgemein', 'type' => 'text'], ['name' => 'Lounge', 'type' => 'voice', 'user_limit' => 10]]]]],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$exTheme = json_encode(['format' => 1, 'id' => 'mein-theme', 'name' => 'Mein Theme', 'author' => '', 'scheme' => 'dark',
    'colors' => ['bg' => '#0a0710', 'panel' => '#161022', 'panel2' => '#241a38', 'accent' => '#ff7ad9', 'gold' => '#ffd166', 'green' => '#5eead4', 'purple' => '#c4b5fd', 'red' => '#ff5d73', 'text' => '#f3eaff', 'muted' => '#9a8fb3', 'strong' => '#ffffff', 'surface' => '#1a1228', 'line' => '#3b2d55']],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$HOWTO = ['plugin' => 'In der App: <b>Plugins → Marktplatz</b> (VRC Nexus bzw. D2 Nexus). Rechte bestätigst du bei der Installation.',
    'widget' => 'Im <a href="dashboard.php?widgets=1">Dashboard</a> über „＋ Widget“ hinzufügen.',
    'theme' => 'In VRC Nexus: <b>Einstellungen → Aussehen → Themes</b> – oder Datei herunterladen und dort importieren.',
    'automation' => 'Datei herunterladen und in VRC Nexus unter <b>Automatik → Importieren</b> übernehmen. Regeln kommen ausgeschaltet an.',
    'discord-layout' => 'Datei herunterladen und im Discord-Dashboard des GhostNode-Bots unter <b>Layouts</b> importieren – der Bot zeigt vorher, was angelegt oder umbenannt wird. Verwaltungsrechte wendet er nur nach deiner Bestätigung als Server-Inhaber an.',
    'scene' => 'In VRC Nexus 9.3 unter <b>OSC → Szenen → Teilen</b> öffnen oder die <code>.nxscene</code>-Datei dort importieren – die App zeigt vorher, was zu deinem Avatar passt.'];
$ST = MKT_STATUS;
/** 9.4 Startseite „⭐ Hauptdownloads“ – erste Ansicht, solange nichts anderes gewählt ist */
$start = !$authorId && $q === '' && (!isset($_GET['type']) || $_GET['type'] === 'start');
$startCards = $authorId ? [] : mks_cards($canManage);   // Autorenseite: keine Startseite (nur dessen Einträge)
$hl = $authorId ? ['new' => [], 'popular' => [], 'assets' => [], 'counts' => []] : mks_highlights($me);
$mkDate = fn(int $t) => $t > 0 ? date('d.m.Y', $t) : '';
/** geschützte Downloads (inc/modules/admindl.php): ohne Recht steht nichts davon im HTML */
$adl = !$authorId && $me ? adl_areas($me) : [];
$adlView = $adl && ($_GET['type'] ?? '') === 'werkzeuge';
$adlPanel = $adl ? adl_html($me, true) : '';
$adlStart = $adl ? adl_html($me, false) : '';
if ($adl && !headers_sent()) header('Cache-Control: private, no-store');
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>MARKTPLATZ · GHOST NODE</title>
<meta name="description" content="Plugins, Widgets, Themes, Automationen und OSC-Szenen für VRC Nexus, D2 Nexus und das GhostNode-Dashboard – geprüft, bewertet, an einem Ort.">
<?php echo emoji_favicon('marktplatz'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
.mk-wrap { padding-top: 20px; padding-bottom: 60px; }
.mk-eyebrow { color: var(--accent-cyan); font-size: .75rem; letter-spacing: 3px; font-weight: 700; }
.mk-head h1 { margin: 6px 0; font-size: clamp(1.5rem, 3vw, 2.2rem); letter-spacing: 2px; }
.mk-lead { color: var(--text-muted); max-width: 80ch; line-height: 1.55; margin: 6px 0 14px; }
.mk-tabs { display: flex; gap: 8px; flex-wrap: wrap; margin: 12px 0; }
.mk-tabs button, .mk-tabs a { display: inline-flex; align-items: center; gap: 6px; min-height: 36px; padding: 6px 14px; background: transparent; border: 1px solid var(--border-color); color: var(--text-main); cursor: pointer; font: inherit; font-size: .88rem; border-radius: 999px; text-decoration: none; }
.mk-tabs button small { color: var(--text-muted); }
.mk-tabs button[aria-pressed="true"] { border-color: var(--accent-cyan); color: var(--accent-cyan); background: rgba(56, 213, 230, .1); font-weight: 700; }
.mk-tabs a.mk-asset-link { border-style: dashed; color: var(--accent-gold); border-color: var(--accent-gold); }
.mk-bar { display: flex; gap: 8px; flex-wrap: wrap; margin: 0 0 12px; }
.mk-bar input { flex: 1 1 260px; width: auto; }
.mk-bar select { flex: 0 1 220px; width: auto; }
.mk-tagcloud { display: flex; gap: 6px; flex-wrap: wrap; margin: 0 0 14px; }
.mk-tag { display: inline-flex; align-items: center; min-height: 28px; font-size: .78rem; padding: 2px 9px; background: rgba(255, 255, 255, .06); color: #a9b6c8; cursor: pointer; border: 1px solid transparent; border-radius: 999px; font-family: inherit; }
.mk-tag small { margin-left: 4px; color: var(--text-muted); }
.mk-tag[aria-pressed="true"], .mk-tag:hover { border-color: var(--accent-cyan); color: var(--accent-cyan); }
.mk-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
.mk-grid > .sz-s { grid-column: span 1; } .mk-grid > .sz-m { grid-column: span 2; } .mk-grid > .sz-l { grid-column: span 3; } .mk-grid > .sz-xl { grid-column: 1 / -1; }
@media (max-width: 1100px) { .mk-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .mk-grid > .sz-l, .mk-grid > .sz-xl, .mk-grid > .sz-m { grid-column: 1 / -1; } }
@media (max-width: 640px) { .mk-grid { grid-template-columns: minmax(0, 1fr); } .mk-grid > [class*="sz-"] { grid-column: 1 / -1; } }
.mk-card { min-width: 0; margin: 0; background: var(--panel-bg); border: 1px solid var(--border-color); border-radius: 10px; padding: 16px; display: flex; flex-direction: column; gap: 9px; }
.mk-card[hidden] { display: none !important; }
.mk-card:hover, .mk-card:focus-within { border-color: rgba(56, 213, 230, .55); }
.mk-card header { display: flex; gap: 12px; align-items: flex-start; }
.mk-card header { margin: 0; padding: 0; border: 0; }
.mk-card .ic { font-size: 1.9rem; line-height: 1; }
.mk-tl { display: grid; gap: 4px; padding: 8px 10px; border: 1px solid var(--border-color); border-radius: 6px; font-size: .75rem; }
.mk-tl-row { display: grid; grid-template-columns: minmax(0, 40%) 1fr; gap: 8px; align-items: center; min-height: 18px; }
.mk-tl-n { color: var(--text-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-family: ui-monospace, Menlo, Consolas, monospace; }
.mk-tl-v { color: var(--accent-cyan); font-family: ui-monospace, Menlo, Consolas, monospace; }
.mk-tl-bar { position: relative; height: 10px; border-radius: 5px; background: rgba(255, 255, 255, .06); }
.mk-tl-bar i { position: absolute; top: 1px; width: 4px; height: 8px; margin-left: -2px; border-radius: 2px; background: var(--accent-cyan); }
.mk-tl-axis { display: flex; justify-content: space-between; margin-left: calc(40% + 8px); color: var(--text-muted); }
.mk-tl-more { color: var(--text-muted); }
.mk-card h3 { margin: 0; font-size: 1.02rem; overflow-wrap: anywhere; }
.mk-card h2 { margin: 0 0 4px; font-size: 1rem; letter-spacing: 1px; color: var(--accent-cyan); }
.mk-sub { color: var(--text-muted); font-size: .8rem; line-height: 1.45; }
.mk-sub a, .mk-card a { color: var(--accent-cyan); }
.mk-card p { margin: 0; color: #c3ccd8; font-size: .88rem; line-height: 1.5; overflow-wrap: anywhere; }
.mk-type { display: inline-block; font-size: .75rem; padding: 1px 8px; border: 1px solid var(--accent-cyan); color: var(--accent-cyan); border-radius: 999px; margin-right: 4px; }
.mk-chips { display: flex; flex-wrap: wrap; gap: 5px; }
.mk-chip { font-size: .75rem; padding: 2px 8px; border: 1px solid var(--border-color); color: #c3ccd8; border-radius: 999px; }
.mk-perm { font-size: .75rem; padding: 2px 8px; border: 1px solid var(--accent-gold); color: var(--accent-gold); border-radius: 999px; }
.mk-perm.ok { border-color: #4ade80; color: #4ade80; }
.mk-v2 { border-color: var(--accent-cyan, #38d5e6); }
.mk-meta { display: flex; gap: 10px; flex-wrap: wrap; font-size: .78rem; color: var(--text-muted); align-items: center; }
.mk-stars { color: var(--accent-gold); } .mk-stars small { color: var(--text-muted); } .mk-stars.none { color: var(--text-muted); }
.mk-actions { display: flex; gap: 8px; flex-wrap: wrap; margin-top: auto; padding-top: 4px; }
.mk-actions .btn { padding: 7px 12px; font-size: .75rem; letter-spacing: 1px; }
.mk-howto { color: var(--text-muted); font-size: .8rem; line-height: 1.45; margin: 0; }
.mk-card details { font-size: .84rem; }
.mk-card summary { cursor: pointer; color: var(--accent-cyan); display: flex; align-items: center; font-size: .82rem; }
.mk-prev { margin: 6px 0 0; padding: 8px 10px 8px 26px; background: rgba(0, 0, 0, .25); border-radius: 6px; max-height: 260px; overflow: auto; font-size: .8rem; line-height: 1.5; color: #c3ccd8; }
.mk-prev li { overflow-wrap: anywhere; }
.mk-tree, .mk-tree ul { list-style: none; margin: 4px 0 0; padding-left: 14px; font-size: .8rem; line-height: 1.6; color: #c3ccd8; }
.mk-tree { max-height: 280px; overflow: auto; padding-left: 4px; } .mk-tree li { overflow-wrap: anywhere; } .mk-tree b { color: var(--text-main); }
.mk-tree-more { color: var(--text-muted); }
.mk-official { border-color: #4ade80; color: #4ade80; }
.mk-sha { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: .75rem; color: var(--text-muted); overflow-wrap: anywhere; }
.mk-rate { display: flex; gap: 4px; flex-wrap: wrap; align-items: center; margin-top: 6px; }
.mk-rate button { min-width: 32px; min-height: 32px; background: transparent; border: 1px solid var(--border-color); color: var(--accent-gold); cursor: pointer; font-size: 1rem; border-radius: 6px; padding: 0 6px; }
.mk-rate button[aria-pressed="true"] { background: rgba(243, 194, 98, .16); border-color: var(--accent-gold); }
.mk-report { display: grid; gap: 6px; margin-top: 8px; }
.mk-report select, .mk-report input { font-size: .82rem; padding: 7px 10px; }
.tm-prev { display: flex; height: 100px; border-radius: 6px; overflow: hidden; font-size: .75rem; }
.tm-side { width: 28%; border-right: 1px solid; display: flex; flex-direction: column; gap: 6px; padding: 8px; } .tm-side i { display: block; height: 10px; border-radius: 3px; }
.tm-main { flex: 1; padding: 8px; display: flex; flex-direction: column; gap: 4px; } .tm-main b { letter-spacing: 2px; }
.tm-card { border: 1px solid; padding: 6px; border-radius: 4px; margin-top: auto; }
.mk-sec { margin: 34px 0 12px; font-size: 1rem; letter-spacing: 2px; color: var(--accent-cyan); border-bottom: 1px solid var(--border-color); padding-bottom: 6px; }
.mk-form { display: grid; gap: 10px; }
.mk-form[hidden], .mk-form [hidden] { display: none !important; }
.mk-form textarea { font-family: ui-monospace, Menlo, Consolas, monospace; font-size: .8rem; }
.mk-form label { font-size: .82rem; color: #c3ccd8; display: grid; gap: 4px; }
.mk-form .row { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 10px; }
.mk-kinds { display: flex; gap: 6px; flex-wrap: wrap; }
.mk-kinds button { min-height: 36px; padding: 6px 12px; background: transparent; border: 1px solid var(--border-color); color: var(--text-main); cursor: pointer; font: inherit; font-size: .85rem; border-radius: 6px; }
.mk-kinds button[aria-pressed="true"] { border-color: var(--accent-gold); color: var(--accent-gold); background: rgba(243, 194, 98, .1); }
.mk-note { color: var(--text-muted); font-size: .82rem; line-height: 1.5; margin: 0; }
.mk-check { border: 1px solid var(--accent-cyan); border-radius: 8px; padding: 10px 12px; font-size: .82rem; }
.mk-check[hidden] { display: none; }
.mk-tbl { width: 100%; border-collapse: collapse; font-size: .85rem; }
.mk-tbl td, .mk-tbl th { border-bottom: 1px solid var(--border-color); padding: 8px; text-align: left; vertical-align: top; overflow-wrap: anywhere; }
.mk-tbl th { color: var(--text-muted); font-size: .78rem; text-transform: uppercase; letter-spacing: 1px; }
@media (max-width: 640px) { .mk-tbl thead { display: none; } .mk-tbl tr, .mk-tbl td { display: block; } .mk-tbl tr { border-bottom: 1px solid var(--border-color); padding: 6px 0; } .mk-tbl td { border: 0; padding: 3px 0; } }
.mk-empty { color: var(--text-muted); grid-column: 1 / -1; }
.mk-toast { position: fixed; bottom: 18px; left: 50%; transform: translateX(-50%); background: #0a1018; border: 1px solid var(--accent-cyan); color: var(--text-main); padding: 10px 16px; z-index: 50; border-radius: 8px; max-width: min(90vw, 560px); }
.mk-author { border: 1px solid var(--accent-gold); border-radius: 10px; padding: 12px 16px; margin: 0 0 14px; display: flex; gap: 12px; flex-wrap: wrap; align-items: center; }
.mk-nostart[hidden], #mkStart[hidden], .mk-panel[hidden] { display: none !important; }
.mk-start h2 { font-size: 1.05rem; letter-spacing: 2px; text-transform: uppercase; color: var(--accent-cyan); margin: 22px 0 8px; }
.mk-start .mk-card.is-pinned { border-color: var(--accent-gold); }
.mk-start .mk-card.is-hidden { opacity: .75; border-style: dashed; }
.mk-files { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
.mk-files li { display: flex; flex-direction: column; gap: 4px; min-width: 0; }
.mk-files .mk-fl { font-size: .8rem; color: var(--text-muted); }
.mk-files a.btn { word-break: break-all; text-transform: none; letter-spacing: 0; min-height: 36px; }
.mk-meta { font-size: .8rem; color: var(--text-muted); }
.mk-meta b { color: var(--text-main); }
.mk-hl { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
@media (max-width: 1100px) { .mk-hl { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 640px) { .mk-hl { grid-template-columns: minmax(0, 1fr); } }
.mk-hl a.mk-card { text-decoration: none; color: inherit; }
.mk-hl h3 { margin: 0; font-size: 1rem; overflow-wrap: anywhere; }
.mk-admin-row { display: flex; gap: 6px; flex-wrap: wrap; }
.mk-admin-row .btn { min-height: 28px; text-transform: none; letter-spacing: 0; }
.mk-sform { display: grid; gap: 8px; max-width: 640px; margin-top: 8px; }
.mk-sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
</style>
</head>
<body>
<?php auth_corner(); ?>
<main class="wrapper mk-wrap" id="main">
    <div class="nav-bar"><a href="dashboard.php" class="nav-back">&larr; ZUM DASHBOARD</a><div class="nav-tabs"><a href="nexus.php" class="nav-tab">VRC Nexus</a><a href="assets.php" class="nav-tab">Asset-Sammlung</a><a href="dev.php" class="nav-tab">Entwickler</a><?php if ($canManage): ?><a href="admin.php?tab=market" class="nav-tab">Prüfung<?= $pendingN ? ' (' . (int)$pendingN . ')' : '' ?></a><?php endif; ?></div></div>
    <header class="mk-head">
        <div class="mk-eyebrow">VRC NEXUS · D2 NEXUS · DASHBOARD // MARKTPLATZ</div>
        <h1>Marktplatz</h1>
        <p class="mk-lead">Plugins, Widgets, Themes, Automationen und OSC-Szenen an einem Ort. Alles von der Community wird vor der Veröffentlichung geprüft; Automationen und Szenen sind reine Daten (kein Code), Szenen zusätzlich signiert – und zeigen vor dem Herunterladen, was sie tun. Bewerte, was dir gefällt – und melde, was nicht passt.</p>
    </header>
    <?php if ($author): ?>
    <div class="mk-author"><b>Einträge von <?= e($author['name'] !== '' ? $author['name'] : 'Unbekannt') ?></b><?php if ($author['profile'] !== ''): ?> <a class="btn btn-sm" href="<?= e($author['profile']) ?>">Profil ansehen</a><?php endif; ?> <a class="btn btn-sm" href="market.php">Alle Einträge</a></div>
    <?php endif; ?>

    <div class="mk-tabs" role="group" aria-label="Typ">
        <?php if (!$authorId): ?><button type="button" data-type="start" aria-pressed="<?= $start ? 'true' : 'false' ?>">Start</button><?php endif; ?>
        <button type="button" data-type="" aria-pressed="<?= !$start && $type === '' ? 'true' : 'false' ?>">Alle <small><?= count($items) ?></small></button>
        <?php foreach (MKT_TYPES as $k => [$ic, $label]): ?><button type="button" data-type="<?= e($k) ?>" aria-pressed="<?= !$start && $type === $k ? 'true' : 'false' ?>"><?= gn_sym((string)$ic) ?> <?= e($label) ?> <small><?= (int)$counts[$k] ?></small></button><?php endforeach; ?>
        <?php if ($adl): ?><button type="button" data-type="werkzeuge" aria-pressed="<?= $adlView ? 'true' : 'false' ?>"><?= e(ADL_AREAS[$adl[0]]) ?></button><?php endif; ?>
        <a class="mk-asset-link" href="assets.php">Asset-Sammlung ↗</a>
    </div>
    <?php if ($adl): ?><section class="mk-start mk-panel" data-tab="werkzeuge" aria-label="<?= e(ADL_AREAS[$adl[0]]) ?>" <?= $adlView ? '' : 'hidden' ?>><?= $adlPanel ?></section><?php endif; ?>

    <?php if (!$authorId): ?>
    <section class="mk-start" id="mkStart" aria-label="Start und Hauptdownloads" <?= $start ? '' : 'hidden' ?>>
        <h2>Hauptdownloads</h2>
        <p class="mk-note">Alles, was GhostNode zum Herunterladen anbietet – automatisch aus den aktuellen Releases; neue Dateien erscheinen von selbst. <b>signiert</b> / <b>.sig vorhanden</b> heißt: Die Datei hat eine Signatur-Datei (<code>.sig</code>) oder steht in der signierten Prüfliste (<code>-signaturen.json</code>) am Release. Die App prüft sie beim Aktualisieren selbst – du musst nichts tun.</p>
        <?php if (!$startCards): ?><p class="mk-note">Gerade keine Versionen erreichbar (GitHub). Bitte später erneut versuchen.</p><?php endif; ?>
        <div class="mk-grid" id="mkStartGrid">
        <?php $nSC = count($startCards); foreach ($startCards as $ci => $c): $sz = ($ci === $nSC - 1 && $nSC % 2 === 1) ? 'sz-xl' : 'sz-m'; ?>
            <article class="mk-card <?= $sz ?><?= $c['pinned'] ? ' is-pinned' : '' ?><?= $c['hidden'] ? ' is-hidden' : '' ?>" data-card="<?= e($c['key']) ?>">
                <header><span class="ic" aria-hidden="true"><?= gn_sym((string)$c['icon']) ?></span><div><h3><?= e($c['title']) ?><?= $c['pinned'] ? ' ' . gn_ui('anheften') : '' ?></h3>
                    <div class="mk-meta"><?php if ($c['version'] !== ''): ?>Version <b>v<?= e($c['version']) ?></b> · <?php endif; ?><?= e($mkDate((int)$c['date'])) ?><?php if ($c['rel_url'] !== ''): ?> · <a href="<?= e($c['rel_url']) ?>" target="_blank" rel="noopener noreferrer">Release-Notizen</a><?php endif; ?><?php if (!empty($c['list_url'])): ?> · <a href="<?= e($c['list_url']) ?>" target="_blank" rel="noopener noreferrer" title="Signierte Prüfliste (Größe + SHA-256 aller Dateien) am Release">Prüfliste</a><?php endif; ?><?= $c['hidden'] ? ' · ausgeblendet' : '' ?></div></div></header>
                <?php if ($c['desc'] !== ''): ?><p class="mk-note"><?= e($c['desc']) ?></p><?php endif; ?>
                <ul class="mk-files"><?php foreach ($c['files'] as $f): ?>
                    <li><span class="mk-fl"><?= e($f['label']) ?></span>
                        <a class="btn btn-sm" href="<?= e($f['url']) ?>" rel="noopener noreferrer"><?= e($f['name']) ?><?= $f['size'] > 0 ? ' · ' . e($fmtSize((int)$f['size'])) : '' ?></a>
                        <?php if ($f['sig']): ?><span class="mk-perm ok" title="<?= !empty($f['in_list']) ? 'Diese Datei steht in der signierten Prüfliste des Releases; die App prüft sie.' : 'Zu dieser Datei gibt es eine Signatur (.sig) am Release; die App prüft sie.' ?>"><?= !empty($f['in_list']) ? 'signiert ✓' : '.sig vorhanden ✓' ?></span><?php endif; ?></li>
                <?php endforeach; ?></ul>
                <?php if ($canManage): ?><div class="mk-admin-row">
                    <button type="button" class="btn btn-sm" data-start-flag="pin" data-ref="<?= e($c['key']) ?>" data-on="<?= $c['pinned'] ? '0' : '1' ?>"><?= $c['pinned'] ? 'Lösen' : 'Anpinnen' ?></button>
                    <button type="button" class="btn btn-sm" data-start-flag="hide" data-ref="<?= e($c['key']) ?>" data-on="<?= $c['hidden'] ? '0' : '1' ?>"><?= $c['hidden'] ? 'Einblenden' : 'Ausblenden' ?></button>
                    <?php if ($c['manual']): ?><button type="button" class="btn btn-sm btn-danger" data-start-del="<?= (int)$c['id'] ?>">Löschen</button><?php endif; ?></div><?php endif; ?>
            </article>
        <?php endforeach; ?>
        </div>
        <?= $adlStart ?>
        <?php if ($canManage): ?><details class="mk-card" style="margin-top:14px"><summary>Startseite verwalten: eigenen Download hinzufügen</summary>
            <form class="mk-sform" id="mkStartAdd" autocomplete="off">
                <input name="title" maxlength="80" required placeholder="Titel" aria-label="Titel">
                <input name="description" maxlength="300" placeholder="Kurzbeschreibung (optional)" aria-label="Beschreibung">
                <input name="url" type="url" maxlength="500" required placeholder="https://github.com/ghostnode-labs/…" aria-label="Download-Adresse">
                <p class="mk-note">Erlaubt: <code>https://github.com/ghostnode-labs/…</code> oder Uploads dieser Seite (<code>/uploads/…</code>). 18+-Inhalte sind hier nicht möglich.</p>
                <div><button class="btn btn-gold" type="submit">Hinzufügen</button></div>
            </form></details><?php endif; ?>

        <h2>Neu im Marktplatz</h2>
        <div class="mk-hl"><?php foreach ($hl['new'] as $i): ?>
            <a class="mk-card" href="market.php?type=<?= e($i['type']) ?>&amp;q=<?= e(rawurlencode($i['name'])) ?>"><span class="mk-type"><?= gn_sym(MKT_TYPES[$i['type']][0]) ?> <?= e(MKT_TYPES[$i['type']][2]) ?></span><h3><?= e($i['name']) ?></h3><span class="mk-meta"><?= e($mkDate((int)$i['updated'])) ?></span></a>
        <?php endforeach; if (!$hl['new']): ?><p class="mk-note">Noch nichts veröffentlicht.</p><?php endif; ?></div>
        <?php if ($hl['popular']): ?><h2>Beliebt</h2>
        <div class="mk-hl"><?php foreach ($hl['popular'] as $i): ?>
            <a class="mk-card" href="market.php?type=<?= e($i['type']) ?>&amp;q=<?= e(rawurlencode($i['name'])) ?>"><span class="mk-type"><?= gn_sym(MKT_TYPES[$i['type']][0]) ?> <?= e(MKT_TYPES[$i['type']][2]) ?></span><h3><?= e($i['name']) ?></h3><span class="mk-meta"><?= (int)$i['downloads'] ?> Installationen</span></a>
        <?php endforeach; ?></div><?php endif; ?>
        <?php if ($hl['assets']): ?><h2>Neue Assets</h2>
        <div class="mk-hl"><?php foreach ($hl['assets'] as $a): ?>
            <a class="mk-card" href="assets.php"><span class="mk-type">Asset</span><h3><?= e($a['title']) ?></h3><span class="mk-meta"><?= e($mkDate((int)$a['updated'])) ?></span></a>
        <?php endforeach; ?></div><?php endif; ?>
        <h2>Stöbern</h2>
        <div class="mk-tabs"><?php foreach (MKT_TYPES as $k => [$ic, $label]): ?><a href="market.php?type=<?= e($k) ?>"><?= gn_sym((string)$ic) ?> <?= e($label) ?> <small><?= (int)($hl['counts'][$k] ?? 0) ?></small></a><?php endforeach; ?><a class="mk-asset-link" href="assets.php">Asset-Sammlung ↗</a><a href="downloads.php">Alle Downloads mit Prüfsummen ↗</a></div>
    </section>
    <?php endif; ?>
    <div class="mk-bar mk-nostart" <?= $start || $adlView ? 'hidden' : '' ?>>
        <input type="search" id="mkQ" value="<?= e($q) ?>" placeholder="Alles durchsuchen: Name, Beschreibung, Autor, Tags …" aria-label="Marktplatz durchsuchen">
        <select id="mkSort" aria-label="Sortierung"><option value="dl">Beliebt (Downloads)</option><option value="rating">Beste Bewertung</option><option value="new">Neueste zuerst</option><option value="az">Name A–Z</option></select>
    </div>
    <?php if ($allTags): ?><div class="mk-tagcloud mk-nostart" <?= $start || $adlView ? 'hidden' : '' ?> aria-label="Tags"><?php foreach (array_slice($allTags, 0, 30, true) as $t => $n): ?><button type="button" class="mk-tag" data-tag="<?= e($t) ?>" aria-pressed="false">#<?= e($t) ?> <small><?= (int)$n ?></small></button><?php endforeach; ?></div><?php endif; ?>
    <p class="mk-sr" id="mkCount" aria-live="polite"></p>

    <div class="mk-grid mk-nostart" id="mkGrid" <?= $start || $adlView ? 'hidden' : '' ?>>
    <?php if (!$items): ?><p class="mk-empty">Noch nichts veröffentlicht.<?= $me ? ' Reich unten das Erste ein!' : '' ?></p><?php endif; ?>
    <?php foreach ($items as $i): $x = $i['extra']; $own = $me && $i['owner'] === (int)$me['id']; $kindLabel = MKT_TYPES[$i['type']]; ?>
        <article class="mk-card sz-s" <?= $i['type'] === 'plugin' ? 'id="' . e($i['ref']) . '"' : '' ?> data-type="<?= e($i['type']) ?>" data-tags="<?= e(implode(' ', $i['tags'])) ?>" data-dl="<?= (int)$i['downloads'] ?>" data-rating="<?= e((string)($i['rating'][0] * 1000 + $i['rating'][1])) ?>" data-upd="<?= (int)$i['updated'] ?>" data-name="<?= e(mb_strtolower($i['name'])) ?>"
            data-q="<?= e(mb_strtolower($i['name'] . ' ' . $i['description'] . ' ' . $i['author'] . ' ' . ($i['owner'] ? mkt_author($i['owner'])['name'] : '') . ' ' . $i['ref'] . ' ' . $i['category'] . ' ' . $kindLabel[1] . ' ' . implode(' ', $i['tags']))) ?>">
            <header><span class="ic" aria-hidden="true"><?= gn_sym((string)$i['icon']) ?></span><div><h3><?= e($i['name']) ?></h3>
                <div class="mk-sub"><span class="mk-type"><?= gn_sym((string)$kindLabel[0]) ?> <?= e($kindLabel[2]) ?></span><?= isset($x['version']) && $i['type'] === 'plugin' ? e($x['version']) . ' · ' : '' ?><?= $authorLink($i) ?><?= $i['category'] !== '' ? ' · ' . e($i['category']) : '' ?></div></div></header>
            <?php if ($i['type'] === 'theme'): ?><?= tm_preview_html($x['theme']) ?><?php endif; ?>
            <?php if ($i['description'] !== ''): ?><p><?= nl2br(e($i['description'])) ?></p><?php endif; ?>
            <?php if ($i['type'] === 'plugin'): ?><div class="mk-chips"><?= $v2Chips($x) ?><?= $appChips($x['apps']) ?></div><div class="mk-chips"><?= $permChips($x['permissions']) ?></div><?php endif; ?>
            <?php if ($i['type'] === 'widget' && $x['login']): ?><div class="mk-chips"><span class="mk-chip">Anmeldung nötig</span></div><?php endif; ?>
            <?php if ($i['tags']): ?><div class="mk-chips"><?php foreach ($i['tags'] as $t): ?><button type="button" class="mk-tag" data-tag="<?= e($t) ?>" aria-pressed="false">#<?= e($t) ?></button><?php endforeach; ?></div><?php endif; ?>
            <?php if ($i['type'] === MKL_KIND): $lo = $x['layout']; ?>
                <div class="mk-chips"><?php if (!empty($x['official'])): ?><span class="mk-chip mk-official" title="Von GhostNode geprüft und markiert">Offiziell</span><?php endif; ?>
                    <span class="mk-chip"><?= gn_ui('ordner') ?> <?= (int)$lo['categories'] ?> Kategorien</span><span class="mk-chip"><?= gn_ui('chat') ?> <?= (int)$lo['channels'] ?> Kanäle</span><span class="mk-chip"><?= gn_ui('etikett') ?> <?= (int)$lo['roles'] ?> Rollen</span>
                    <?php if ($lo['dangerous']): ?><span class="mk-perm" title="Erlaubt: <?= e(implode(', ', $lo['dangerous'])) ?>. Der Bot wendet das nur nach ausdrücklicher Bestätigung des Server-Inhabers an.">Verwaltungsrechte</span><?php endif; ?>
                    <?php if ($lo['adult']): ?><span class="mk-perm" title="Enthält altersbeschränkte Kanäle – nur mit freigeschaltetem 18+-Bereich">18+</span><?php endif; ?></div>
                <?php if ($x['tree'] !== ''): ?><details><summary>Aufbau ansehen</summary><?= $x['tree'] ?></details><?php endif; ?>
            <?php endif; ?>
            <?php if (isset(MKT_PKG_KINDS[$i['type']])): ?>
                <?php if (($x['timeline'] ?? '') !== ''): ?><?= $x['timeline'] ?><?php endif; ?>
                <details><summary>Vorschau: Was macht das Paket?</summary><ul class="mk-prev"><?php foreach ($x['summary'] as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
                    <p class="mk-sha">SHA-256 <?= e($x['sha256']) ?> · <?= $fmtSize($x['size']) ?> · Rev. <?= (int)$x['rev'] ?><?= $x['fp'] !== '' ? ' · ' . e($x['fp']) : '' ?></p></details>
            <?php elseif ($i['type'] === 'plugin' && ($x['changelog'] ?? '') !== ''): ?>
                <details><summary>Neu in <?= e($x['version']) ?></summary><p class="mk-note"><?= nl2br(e($x['changelog'])) ?></p></details>
            <?php endif; ?>
            <div class="mk-meta"><?= $stars($i['rating']) ?><?php if ($i['type'] !== 'widget'): ?><span><?= gn_ui('herunterladen') ?> <?= (int)$i['downloads'] ?></span><?php endif; ?><span><?= gn_ui('kalender') ?> <?= date('d.m.Y', $i['updated'] ?: time()) ?></span><?php if ($i['type'] === 'plugin'): ?><span><?= gn_ui('paket') ?> <?= $fmtSize($x['size']) ?></span><?php if ($x['homepage']): ?><a href="<?= e($x['homepage']) ?>" target="_blank" rel="noopener nofollow ugc">Website ↗</a><?php endif; ?><?php endif; ?></div>
            <p class="mk-howto"><?= $HOWTO[$i['type']] ?></p>
            <div class="mk-actions">
                <?php if ($i['type'] === 'plugin'): ?><a class="btn" href="market.php?dl=<?= e(rawurlencode($i['ref'])) ?>&amp;v=<?= e(rawurlencode($x['version'])) ?>">.nxp</a>
                <?php elseif ($i['type'] === 'theme'): ?><a class="btn" href="market.php?api=theme&amp;id=<?= e(rawurlencode($i['ref'])) ?>">Theme-Datei</a>
                <?php elseif ($i['type'] === 'widget'): ?><a class="btn" href="dashboard.php?widgets=1">＋ Zum Dashboard</a>
                <?php elseif ($i['type'] === 'scene'): ?><a class="btn" href="market.php?scene=<?= e(rawurlencode($i['ref'])) ?>">.nxscene</a>
                <?php elseif ($i['type'] === MKL_KIND): ?><a class="btn" href="market.php?api=pkg&amp;kind=<?= e($i['type']) ?>&amp;id=<?= e(rawurlencode($i['ref'])) ?>&amp;dl=1">JSON (Layout)</a>
                    <?php if ($canManage): $isOff = !empty($x['official']); ?><button type="button" class="btn btn-sm" data-start-flag="official" data-ref="<?= e(MKL_KIND . ':' . $i['ref']) ?>" data-on="<?= $isOff ? '0' : '1' ?>"><?= $isOff ? 'Offiziell entfernen' : 'Als offiziell markieren' ?></button><?php endif; ?>
                <?php else: ?><a class="btn" href="market.php?api=pkg&amp;kind=<?= e($i['type']) ?>&amp;id=<?= e(rawurlencode($i['ref'])) ?>&amp;dl=1">JSON herunterladen</a><?php endif; ?>
            </div>
            <?php if ($me && !$own): $mineS = (int)($myStars[$i['type']][$i['ref']] ?? 0); ?>
            <details class="mk-more"><summary>★ Bewerten · Melden</summary>
                <div class="mk-rate" role="group" aria-label="Bewerten"><?php for ($s = 1; $s <= 5; $s++): ?><button type="button" data-rate="<?= $s ?>" data-kind="<?= e($i['type']) ?>" data-ref="<?= e($i['ref']) ?>" aria-pressed="<?= $mineS === $s ? 'true' : 'false' ?>" aria-label="<?= $s ?> von 5 Sternen"><?= $s <= $mineS ? '★' : '☆' ?></button><?php endfor; ?>
                    <?php if ($mineS): ?><button type="button" data-rate="0" data-kind="<?= e($i['type']) ?>" data-ref="<?= e($i['ref']) ?>" aria-label="Bewertung zurücknehmen">✕</button><?php endif; ?></div>
                <form class="mk-report" data-kind="<?= e($i['type']) ?>" data-ref="<?= e($i['ref']) ?>">
                    <select name="reason" aria-label="Grund der Meldung" required><option value="">Grund wählen …</option><?php foreach (MKT_REPORT_REASONS as $rk => $rl): ?><option value="<?= e($rk) ?>"><?= e($rl) ?></option><?php endforeach; ?></select>
                    <input name="detail" maxlength="1000" placeholder="Was ist los? (optional)" aria-label="Details zur Meldung">
                    <button class="btn btn-sm btn-danger">Melden</button>
                </form>
            </details>
            <?php endif; ?>
        </article>
    <?php endforeach; ?>
        <p class="mk-empty" id="mkNone" hidden>Nichts gefunden – andere Suche oder anderer Typ?</p>
    </div>

    <?php if ($me): ?>
    <h2 class="mk-sec" id="einreichen">Einreichen</h2>
    <div class="mk-grid">
        <section class="mk-card sz-l">
            <div class="mk-kinds" role="group" aria-label="Was möchtest du einreichen?">
                <?php if ($cfg['pkg_on']): ?><button type="button" data-kindsel="pkg-scene" aria-pressed="true">OSC-Szene</button><button type="button" data-kindsel="pkg-automation" aria-pressed="false">Automation</button><button type="button" data-kindsel="pkg-discord-layout" aria-pressed="false">Discord-Layout</button><?php endif; ?>
                <button type="button" data-kindsel="theme" aria-pressed="<?= $cfg['pkg_on'] ? 'false' : 'true' ?>">Theme</button>
                <?php if ($canSubmit): ?><button type="button" data-kindsel="plugin" aria-pressed="false">Plugin</button><?php endif; ?>
            </div>
            <?php if ($cfg['pkg_on']): ?>
            <form class="mk-form" id="pkSubmit" data-form="pkg">
                <input type="hidden" name="kind" value="scene">
                <p class="mk-note" data-for="scene">Eine OSC-Szene oder Bewegung aus VRC Nexus 9.3 (OSC → Szenen → Teilen): der Text beginnt mit <code>NXSCENE1.</code> oder liegt als <code>.nxscene</code>-Datei vor. Nur signierte Szenen; dein Signaturschlüssel wird beim ersten Upload mit deinem Konto verknüpft. Keine 18+-Inhalte. <a href="https://github.com/ghostnode-labs/ghostenode/blob/main/docs/market-packages.md" target="_blank" rel="noopener">Format</a></p>
                <p class="mk-note" data-for="automation" hidden>Automatik-Regeln als <code>nexus-automation</code> v1 oder der Export aus VRC Nexus (Automatik → Teilen). Erlaubt sind nur Makro-Schritte ohne Netz (kein „webhook“). Die App importiert Regeln ausgeschaltet.</p>
                <p class="mk-note" data-for="discord-layout" hidden>Aufbau eines Discord-Servers (Rollen, Kategorien, Kanäle, Rechte) als <code>ghostnode-discord-layout</code> v1 – ohne IDs, Adressen, Einladungen oder Geheimnisse. Der GhostNode-Bot importiert es mit Vorschau; Verwaltungsrechte werden gekennzeichnet. Altersbeschränkte (18+) Layouts können nur Konten mit Verified 18+ einreichen und sehen. <a href="https://github.com/ghostnode-labs/ghostenode/blob/main/docs/discord-layout-v1.md" target="_blank" rel="noopener">Format</a></p>
                <label><span data-for="scene">Szenen-Text einfügen</span><span data-for="automation" hidden>JSON einfügen</span><span data-for="discord-layout" hidden>Layout-JSON einfügen</span> <textarea name="json" rows="10" spellcheck="false" placeholder="NXSCENE1.…" data-ex-scene="" data-ex-automation="<?= e($exAuto) ?>" data-ex-discord-layout="<?= e($exLayout) ?>"></textarea></label>
                <label>… oder Datei (.nxscene / .json, max. 256 KB) <input type="file" name="file" accept=".nxscene,.json,application/json,text/plain"></label>
                <div class="row">
                    <label data-for="scene">Kategorie <select name="category"><?php foreach (MKT_SCENE_CATS as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?></select></label>
                    <label data-for="automation" hidden>Name (nur für den App-Export nötig) <input name="name" maxlength="60"></label>
                    <label>Tags <input name="tags" maxlength="200" placeholder="z. B. ohren, tanz, begrüßung"></label>
                    <?php if ($myPkgs): ?><label>Aktualisieren <select name="update"><option value="">– neues Paket –</option><?php foreach ($myPkgs as $p): ?><option value="<?= e($p['slug']) ?>" data-k="<?= e($p['kind']) ?>"><?= e(MKT_TYPES[$p['kind']][0] . ' ' . $p['name']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
                </div>
                <div class="mk-check" id="pkCheck" hidden aria-live="polite"></div>
                <div class="mk-actions"><button type="button" class="btn" id="pkPreview">Prüfen &amp; Vorschau</button><button class="btn btn-gold">Einreichen</button><button type="button" class="btn" id="pkExample" data-for="automation discord-layout" hidden>Beispiel einfügen</button></div>
            </form>
            <?php endif; ?>
            <form class="mk-form" id="tmSubmit" data-form="theme"<?= $cfg['pkg_on'] ? ' hidden' : '' ?>>
                <p class="mk-note">Theme als JSON (Export aus der App: Einstellungen → Aussehen → Themes → „Teilen“) oder als <code>.json</code>-Datei. Nur <code>#rrggbb</code>-Farben; Text und Hintergrund brauchen mind. 4,5 : 1 Kontrast. Gleiche ID = Update deines Themes.</p>
                <label>Theme-JSON <textarea name="theme" rows="12" spellcheck="false"><?= e($exTheme) ?></textarea></label>
                <label>… oder Datei <input type="file" name="file" accept=".json,application/json"></label>
                <div class="mk-actions"><button class="btn btn-gold">Einreichen</button></div>
            </form>
            <?php if ($canSubmit): ?>
            <form class="mk-form" id="mkSubmit" data-form="plugin" hidden>
                <p class="mk-note">Eine <code>.nxp</code>-Datei mit <code>plugin.json</code> (siehe <a href="https://github.com/ghostnode-labs/vrc_nexus/blob/main/docs/PLUGINS.md" target="_blank" rel="noopener">Plugin-Doku</a>). Gleiche ID + höhere Version = Update. Für welches Spiel, steht in <code>plugin.json</code> als <code>"apps": ["vrc", "d2"]</code>.</p>
                <label>Paket <input type="file" name="file" accept=".nxp,.zip" required></label>
                <div class="row">
                    <label>Kategorie <select name="category"><?php foreach (MK_CATS as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?></select></label>
                    <label>Tags <input name="tags" maxlength="200" placeholder="z. B. raid, loadout, chatbox"></label>
                </div>
                <label>Was ist neu? <textarea name="changelog" rows="3" maxlength="1000"></textarea></label>
                <div class="mk-actions"><button class="btn btn-gold">Einreichen</button></div>
            </form>
            <?php endif; ?>
        </section>
        <section class="mk-card sz-s">
            <h2>So läuft die Prüfung</h2>
            <p>Einreichungen erscheinen erst nach der Freigabe durch die Moderation<?= $canManage ? ' (deine eigenen sofort)' : '' ?>. Automationen und Szenen werden beim Hochladen streng geprüft: nur bekannte Felder, Größenlimit, kein Code, keine 18+-Inhalte; Szenen nur mit gültiger Signatur. Jede Datei bekommt eine SHA-256-Prüfsumme, die die App beim Laden vergleicht.</p>
            <p class="mk-note">Widgets sind Teil der Webseite und werden nicht hochgeladen. Plugins einreichen braucht das Recht „Plugin-Marktplatz: einreichen“.</p>
        </section>
        <?php if ($mine): ?>
        <section class="mk-card sz-xl">
            <h2>Meine Einträge</h2>
            <table class="mk-tbl"><thead><tr><th>Eintrag</th><th>Typ</th><th>Version</th><th>Status</th><th></th></tr></thead><tbody>
            <?php foreach ($mine as $m): ?>
                <tr><td><?= e($m['name']) ?> <small class="muted"><?= e($m['ref']) ?></small></td><td><?= e(MKT_TYPES[$m['type']][2]) ?></td><td><?= e($m['version']) ?></td>
                    <td><?= e($ST[$m['status']] ?? $m['status']) ?><?= $m['note'] !== '' ? '<br><small class="muted">' . e($m['note']) . '</small>' : '' ?></td>
                    <td><button type="button" class="btn btn-sm btn-danger" data-del="<?= e($m['type']) ?>" data-ref="<?= e($m['ref']) ?>" data-v="<?= e($m['version']) ?>" data-id="<?= (int)$m['id'] ?>">Löschen</button></td></tr>
            <?php endforeach; ?>
            </tbody></table>
        </section>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <p class="mk-note" style="margin-top:30px">Bewerten, melden oder eigene Szenen, Automationen und Themes einreichen? <a href="admin.php?next=market.php">Anmelden</a>.</p>
    <?php endif; ?>
</main>
<script>
(() => {
    const $ = (s, r = document) => r.querySelector(s), $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
    const toast = m => { const t = document.createElement('div'); t.className = 'mk-toast'; t.setAttribute('role', 'status'); t.textContent = m; document.body.appendChild(t); setTimeout(() => t.remove(), 4000); };
    const post = (url, fd) => fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' }).then(r => r.json()).then(d => { if (d.error) throw new Error(d.error); return d; });
    const api = act => 'market.php?api=' + act;
    const grid = $('#mkGrid'), q = $('#mkQ'), sort = $('#mkSort');
    let type = <?= json_encode($adlView ? 'werkzeuge' : ($start ? 'start' : $type)) ?>, tag = '';
    const filter = () => {
        if (type === 'start' && q.value.trim()) type = '';
        const s = q.value.trim().toLowerCase(); let n = 0;
        const isStart = type === 'start'; const ms = $('#mkStart'); if (ms) ms.hidden = !isStart;
        const panel = $$('.mk-panel').find(p => p.dataset.tab === type); $$('.mk-panel').forEach(p => { p.hidden = p !== panel; }); $$('.mk-nostart').forEach(el => { el.hidden = isStart || !!panel; });
        $$('.mk-card[data-type]', grid).forEach(el => { const ok = (!type || el.dataset.type === type) && (!s || el.dataset.q.includes(s)) && (!tag || el.dataset.tags.split(' ').includes(tag)); el.hidden = !ok; if (ok) n++; });
        $$('.mk-tag').forEach(t => t.setAttribute('aria-pressed', t.dataset.tag === tag ? 'true' : 'false'));
        $$('.mk-tabs button').forEach(b => b.setAttribute('aria-pressed', b.dataset.type === type ? 'true' : 'false'));
        const none = $('#mkNone'); if (none) none.hidden = n > 0 || !$$('.mk-card[data-type]', grid).length;
        $('#mkCount').textContent = isStart ? 'Startseite' : panel ? panel.getAttribute('aria-label') : n + ' Einträge';
        const u = new URL(location.href); if (isStart) u.searchParams.delete('type'); else u.searchParams.set('type', type || 'alle'); if (s) u.searchParams.set('q', s); else u.searchParams.delete('q'); history.replaceState(null, '', u);
    };
    const resort = () => {
        const k = sort.value, cards = $$('.mk-card[data-type]', grid);
        const val = el => k === 'az' ? el.dataset.name : -Number(k === 'dl' ? el.dataset.dl : k === 'rating' ? el.dataset.rating : el.dataset.upd);
        cards.sort((a, b) => { const x = val(a), y = val(b); return typeof x === 'string' ? x.localeCompare(y, 'de') : x - y; });
        const none = $('#mkNone'); cards.forEach(c => grid.insertBefore(c, none));
    };
    q.addEventListener('input', filter); sort.addEventListener('change', resort);
    $$('.mk-tabs button').forEach(b => b.addEventListener('click', () => { type = b.dataset.type; filter(); }));
    document.addEventListener('click', e => { const t = e.target.closest('.mk-tag'); if (t) { tag = tag === t.dataset.tag ? '' : t.dataset.tag; filter(); } });
    filter();
    // Startseite (Admin): anpinnen, ausblenden, eigene Einträge
    document.addEventListener('click', e => {
        const f = e.target.closest('[data-start-flag]'), d = e.target.closest('[data-start-del]');
        if (!f && !d) return;
        const fd = new FormData(); let act;
        if (f) { fd.append('kind', f.dataset.startFlag); fd.append('ref', f.dataset.ref); fd.append('on', f.dataset.on); act = 'start_flag'; }
        else { if (!confirm('Eintrag wirklich entfernen?')) return; fd.append('id', d.dataset.startDel); act = 'start_del'; }
        post(api(act), fd).then(x => { toast(x.msg); setTimeout(() => { const u = new URL(location.href); u.searchParams.delete('type'); location.href = u.toString(); }, 600); }).catch(er => toast('' + er.message));
    });
    const sa = $('#mkStartAdd');
    if (sa) sa.addEventListener('submit', e => { e.preventDefault(); post(api('start_add'), new FormData(sa)).then(x => { toast(x.msg); setTimeout(() => location.reload(), 600); }).catch(er => toast('' + er.message)); });

    // Bewerten + Melden
    document.addEventListener('click', e => {
        const b = e.target.closest('[data-rate]'); if (!b) return;
        const fd = new FormData(); fd.append('kind', b.dataset.kind); fd.append('ref', b.dataset.ref); fd.append('stars', b.dataset.rate);
        post(api('rate'), fd).then(d => { toast(d.msg); const box = b.parentElement; $$('[data-rate]', box).forEach(x => { const s = +x.dataset.rate; if (s) { x.textContent = s <= +b.dataset.rate ? '★' : '☆'; x.setAttribute('aria-pressed', s === +b.dataset.rate ? 'true' : 'false'); } }); }).catch(er => toast('' + er.message));
    });
    $$('.mk-report').forEach(f => f.addEventListener('submit', e => { e.preventDefault(); const fd = new FormData(f); fd.append('kind', f.dataset.kind); fd.append('ref', f.dataset.ref);
        post(api('report'), fd).then(d => { toast(d.msg); f.reset(); f.closest('details').open = false; }).catch(er => toast('' + er.message)); }));

    // Einreichen: Typ wählen
    const exKey = k => 'ex' + k.split('-').map(x => x[0].toUpperCase() + x.slice(1)).join('');
    $$('[data-kindsel]').forEach(b => b.addEventListener('click', () => {
        const k = b.dataset.kindsel; $$('[data-kindsel]').forEach(x => x.setAttribute('aria-pressed', x === b ? 'true' : 'false'));
        $$('[data-form]').forEach(f => { f.hidden = !(f.dataset.form === k || (f.dataset.form === 'pkg' && k.startsWith('pkg-'))); });
        const pk = $('#pkSubmit');
        if (pk && k.startsWith('pkg-')) { const kind = k.slice(4); if (pk.kind.value !== kind) { pk.kind.value = kind; pk.json.value = pk.json.dataset[exKey(kind)]; pk.json.placeholder = kind === 'scene' ? 'NXSCENE1.…' : '{ "format": "' + (kind === 'automation' ? 'nexus-automation' : 'ghostnode-discord-layout') + '", … }'; }
            $$('[data-for]', pk).forEach(p => { p.hidden = !p.dataset.for.split(' ').includes(kind); }); $('#pkCheck').hidden = true;
            if (pk.update) $$('option[data-k]', pk.update).forEach(o => { o.hidden = o.dataset.k !== kind; if (o.hidden && o.selected) pk.update.value = ''; }); }
    }));
    const pk = $('#pkSubmit');
    if (pk) {
        if (pk.update) $$('option[data-k]', pk.update).forEach(o => { o.hidden = o.dataset.k !== pk.kind.value; });
        const box = $('#pkCheck');
        const form = () => { const fd = new FormData(pk); if (pk.file.files.length) fd.set('json', ''); return fd; };
        $('#pkExample').addEventListener('click', () => { pk.json.value = pk.json.dataset[exKey(pk.kind.value)]; pk.file.value = ''; });
        $('#pkPreview').addEventListener('click', () => post(api('pkg_check'), form()).then(d => {
            box.hidden = false; box.replaceChildren(); const h = document.createElement('b'); h.textContent = 'Gültig: ' + d.name + ' (' + Math.max(1, Math.round(d.size / 1024)) + ' KB)'; box.append(h);
            const ul = document.createElement('ul'); ul.className = 'mk-prev'; d.summary.forEach(l => { const li = document.createElement('li'); li.textContent = l; ul.append(li); }); box.append(ul);
            const s = document.createElement('p'); s.className = 'mk-sha'; s.textContent = 'SHA-256 ' + d.sha256; box.append(s);
        }).catch(er => { box.hidden = false; box.textContent = '' + er.message; }));
        pk.addEventListener('submit', e => { e.preventDefault(); const b = pk.querySelector('button.btn-gold'); b.disabled = true;
            post(api('pkg_submit'), form()).then(d => { toast(d.msg); setTimeout(() => location.reload(), 1400); }).catch(er => { box.hidden = false; box.textContent = '' + er.message; toast('' + er.message); }).finally(() => { b.disabled = false; }); });
    }
    const tf = $('#tmSubmit');
    if (tf) tf.addEventListener('submit', e => { e.preventDefault(); const fd = new FormData(tf); if (tf.file.files.length) fd.set('theme', ''); post('themes.php?api=submit', fd).then(d => { toast(d.msg); setTimeout(() => location.reload(), 1400); }).catch(er => toast('' + er.message)); });
    const mf = $('#mkSubmit');
    if (mf) mf.addEventListener('submit', e => { e.preventDefault(); const b = mf.querySelector('button'); b.disabled = true; post(api('submit'), new FormData(mf)).then(d => { toast(d.msg); setTimeout(() => location.reload(), 1400); }).catch(er => toast('' + er.message)).finally(() => { b.disabled = false; }); });
    if (location.hash === '#tmSubmit' || location.hash === '#mkSubmit') { const b = $('[data-kindsel="' + (location.hash === '#tmSubmit' ? 'theme' : 'plugin') + '"]'); if (b) { b.click(); $('#einreichen').scrollIntoView(); } }

    // Löschen (eigene Einträge)
    document.addEventListener('click', e => {
        const d = e.target.closest('[data-del]'); if (!d) return;
        if (!confirm('„' + d.dataset.ref + '“' + (d.dataset.v ? ' (' + d.dataset.v + ')' : '') + ' wirklich löschen?')) return;
        const fd = new FormData(), t = d.dataset.del; let url;
        if (t === 'plugin') { fd.append('id', d.dataset.ref); fd.append('version', d.dataset.v); url = api('delete'); }
        else if (t === 'theme') { fd.append('id', d.dataset.ref); url = 'themes.php?api=delete'; }
        else { fd.append('id', d.dataset.id); url = api('pkg_delete'); }
        post(url, fd).then(x => { toast(x.msg); setTimeout(() => location.reload(), 800); }).catch(er => toast('' + er.message));
    });
})();
</script>
<?php if ($adl): ?><?= adl_assets_html($adlPanel . $adlStart) ?><?php endif; ?>
</body>
</html>
