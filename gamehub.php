<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎮 GhostGames – Spiele-Datenbank (Wikidata, CC0), Neuerscheinungen, News, Gratis-Spiele, Cheats & Codes (Community), Merkliste.
 * <title>GhostGames</title>
 *   gamehub.php                      Start: Suche + Karten (Termine, News, Gratis-Spiele, neueste Cheats, Merkliste, Prüf-Warteschlange)
 *   gamehub.php?q=…&platform=…       Suche mit Filtern (Titel, Plattform, Genre, Jahr, Einzelspieler), seitenweise
 *   gamehub.php?ansicht=emulatoren   Emulatoren & Mods (feste Texte, inc/modules/gamehub_emu.php)
 *   gamehub.php?g=Q12345             Spiel: Fakten, News, Cheats & Codes, Links, Merken
 *   gamehub.php?cover=Q12345         Titelbild (Upload der Moderation, GOG/Steam/Commons-Bild vom Server zwischengespeichert – je mit Schalter – oder Platzhalter)
 *   gamehub.php?map=12               Interaktive Spielkarte (Leaflet, Marker, Filter, Fortschritt, Liste) · ?mapimg=12 Kartenbild · ?mapexport=12 Marker als JSON
 * Logik: inc/modules/gamehub.php (Datenbank, Suche, Cheats), inc/modules/gamehub_data.php (Wikidata, News, GamerPower).
 * Kein 18+-Inhalt. Besucher kontaktieren nie Steam, Wikidata oder GamerPower – das macht nur der Server.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/gamehub_data.php';
require_once __DIR__ . '/inc/modules/gamehub_cheats_io.php';
require_once __DIR__ . '/inc/modules/gamehub_maps_view.php';   // Phase 2: interaktive Karten (Logik: gamehub_maps.php)
require_once __DIR__ . '/inc/modules/gamehub_emu.php';

$me = current_user();
$back = fn(string $fallback): string => gm_back('gamehub.php', $fallback);
// nur einfache Werte (Text) zulassen – ?q[]=… oder POST-Felder als Liste werden ignoriert, statt Fehlermeldungen auszulösen
foreach (['_GET', '_POST'] as $__g) foreach ($GLOBALS[$__g] as $__k => $__v) if (!is_string($__v)) unset($GLOBALS[$__g][$__k]);
unset($__g, $__k, $__v);

// ---------- Export der freigegebenen Cheats (Moderation) ----------
if (isset($_GET['export'])) {
    if (!gh_is_moderator($me)) { http_response_code(403); render_notice_page(403, '⛔', 'Kein Zugriff', 'Der Export ist der Moderation vorbehalten.'); }
    $q = isset($_GET['g']) ? gh_qid_parse((string)$_GET['g']) : 0;
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="gamehub-cheats' . ($q > 0 ? '-' . gh_qid_label($q) : '') . '.json"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo gh_cio_export($q);
    exit;
}
// ---------- Titelbild ----------
if (isset($_GET['cover'])) {
    $qid = gh_qid_parse('Q' . ltrim((string)$_GET['cover'], 'Qq'));
    [$ct, $body, $ttl] = gh_cover_response($qid);
    header('Content-Type: ' . $ct);
    header('Content-Length: ' . strlen($body));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox");
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Cache-Control: public, max-age=' . (int)$ttl);
    echo $body;
    exit;
}

// ---------- Kartenbild (Phase 2): freigegeben für alle; wartend nur Moderation und Einreichende(r) ----------
if (isset($_GET['mapimg'])) {
    $m = gh_map((int)$_GET['mapimg']);
    $path = $m && gh_map_file_ok((string)$m['file']) ? gh_map_dir() . '/' . $m['file'] : '';
    if (!$m || !gh_map_visible($m, $me) || $path === '' || !is_file($path) || !in_array($m['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) { http_response_code(404); exit; }
    header('Content-Type: ' . $m['mime']);
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; sandbox");
    header('Cross-Origin-Resource-Policy: same-origin');
    header('Cache-Control: ' . ($m['status'] === 'approved' ? 'public, max-age=604800' : 'private, no-store'));
    readfile($path);
    exit;
}
// ---------- Export der freigegebenen Marker einer Karte (jeder darf) ----------
if (isset($_GET['mapexport'])) {
    $json = gh_mio_export((int)$_GET['mapexport']);
    if ($json === null) { http_response_code(404); render_notice_page(404, '🔍', 'Nicht gefunden', 'Diese Karte gibt es nicht (oder nicht mehr).'); }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="gamehub-karte-' . (int)$_GET['mapexport'] . '.json"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    echo $json;
    exit;
}

// ---------- Aktionen ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    gm_guard_post();
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'map_found' && ($_POST['ajax'] ?? '') === '1') {   // Abhaken ohne Neuladen (assets/js/gamehub-map.js)
        header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
        try { gh_map_found_set($me, (int)($_POST['m'] ?? 0), ($_POST['on'] ?? '') === '1'); echo json_encode(['ok' => true]); }
        catch (InvalidArgumentException $e) { http_response_code(400); echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE); }
        catch (Throwable $e) { error_log('gamehub: ' . $e->getMessage()); http_response_code(500); echo json_encode(['ok' => false, 'error' => 'Interner Fehler']); }
        exit;
    }
    $mapId = (int)($_POST['map'] ?? 0);
    $toMap = $mapId > 0 ? 'gamehub.php?map=' . $mapId : 'gamehub.php';
    $qid = gh_qid_parse('Q' . ltrim((string)($_POST['g'] ?? ''), 'Qq'));
    $to = $qid > 0 ? 'gamehub.php?g=' . gh_qid_label($qid) : 'gamehub.php';
    try {
        switch ($act) {
            case 'watch':
                $on = gh_watch_toggle($me, $qid);
                gm_flash($on ? 'Zur Merkliste hinzugefügt.' : 'Von der Merkliste entfernt.');
                $to = $back($to);
                break;
            case 'cover_upload':   // Titelbild der Moderation (Quelle Pflicht)
                gh_cover_upload($me, $qid, (string)($_POST['credit'] ?? ''), $_FILES['image'] ?? null);
                gm_flash('Titelbild gespeichert.');
                $to = $back($to);
                break;
            case 'cover_remove':
                gh_cover_remove($me, $qid);
                gm_flash('Titelbild entfernt.');
                $to = $back($to);
                break;
            case 'cheat_submit':
                gh_cheat_submit($me, $qid, $_POST);
                gm_flash('Danke! Dein Beitrag wartet auf die Prüfung durch die Moderation und erscheint nach der Freigabe.');
                $to .= '#cheats';
                break;
            case 'cheat_vote':
                gh_cheat_vote($me, (int)($_POST['id'] ?? 0), ($_POST['works'] ?? '') === '1');
                gm_flash('Danke für deine Rückmeldung!');
                $to .= '#cheats';
                break;
            case 'cheat_report':
                gh_cheat_report($me, (int)($_POST['id'] ?? 0), (string)($_POST['reason'] ?? ''));
                gm_flash('Danke – die Moderation schaut sich das an.');
                $to .= '#cheats';
                break;
            case 'cheat_moderate':
                gh_cheat_moderate($me, (int)($_POST['id'] ?? 0), (string)($_POST['decision'] ?? ''), (string)($_POST['note'] ?? ''));
                gm_flash(($_POST['decision'] ?? '') === 'approve' ? 'Freigegeben.' : 'Abgelehnt.');
                $to = 'gamehub.php#pruefung';
                break;
            case 'cio_check':   // Cheats-JSON prüfen (Trockenlauf): Datei oder eingefügter Text → Vorschau
                gh_cio_allowed($me);
                $raw = '';
                $f = $_FILES['file'] ?? null;
                if (is_array($f) && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $tmp = (string)($f['tmp_name'] ?? '');
                    if (($f['error'] ?? 1) !== UPLOAD_ERR_OK || !(is_uploaded_file($tmp) || !empty($GLOBALS['__gm_test_upload']))) throw new GhRule('Upload fehlgeschlagen oder Datei zu groß (höchstens 2 MB).');
                    if ((int)@filesize($tmp) > GH_CIO_MAX_BYTES) throw new GhRule('Die Datei ist zu groß (höchstens 2 MB).');
                    $raw = (string)file_get_contents($tmp);
                } else $raw = (string)($_POST['json'] ?? '');
                if (trim($raw) === '') throw new GhRule('Bitte eine Datei wählen oder JSON einfügen.');
                $plan = gh_cio_plan($raw);
                $tok = bin2hex(random_bytes(16));
                $dir = DATA_DIR . '/cache'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
                foreach (glob($dir . '/gamehub-cio-*.json') ?: [] as $old) if (@filemtime($old) < time() - 3600) @unlink($old);   // liegengebliebene Vorschauen aufräumen
                if (file_put_contents($dir . '/gamehub-cio-' . $tok . '.json', $raw, LOCK_EX) === false) throw new GhRule('Zwischenspeichern fehlgeschlagen.');
                $_SESSION['gh_cio'] = ['token' => $tok, 'plan' => ['source' => $plan['source'], 'new' => $plan['new'], 'dup' => $plan['dup'], 'rejected' => $plan['rejected'], 'items' => array_slice(array_values(array_filter($plan['items'], fn($i) => $i['status'] !== 'new')), 0, 200)]];
                gm_flash('Prüfung fertig – bitte die Vorschau ansehen und dann „Importieren“.');
                $to = 'gamehub.php#import';
                break;
            case 'cio_run':
                gh_cio_allowed($me);
                $tok = (string)($_POST['token'] ?? '');
                if (!preg_match('/^[0-9a-f]{32}$/', $tok) || !hash_equals((string)($_SESSION['gh_cio']['token'] ?? ''), $tok)) throw new GhRule('Die Vorschau ist abgelaufen – bitte noch einmal prüfen.');
                $file = DATA_DIR . '/cache/gamehub-cio-' . $tok . '.json';
                if (!is_file($file)) throw new GhRule('Die Vorschau ist abgelaufen – bitte noch einmal prüfen.');
                $rep = gh_cio_commit($me, (string)file_get_contents($file), ($_POST['approve'] ?? '') === '1');
                @unlink($file); unset($_SESSION['gh_cio']);
                gm_flash('Import #' . $rep['import_id'] . ': ' . $rep['new'] . ' neu, ' . $rep['dup'] . ' doppelt, ' . $rep['rejected'] . ' abgelehnt.');
                $to = 'gamehub.php#import';
                break;
            case 'cio_undo':
                $n = gh_cio_undo($me, (int)($_POST['id'] ?? 0));
                gm_flash('Import rückgängig gemacht – ' . $n . ' Beiträge entfernt.');
                $to = 'gamehub.php#import';
                break;
            // ----- Phase 2: interaktive Karten -----
            case 'map_create':
                $newId = gh_map_create($me, $qid, $_POST, $_FILES['image'] ?? null);
                if (gh_is_moderator($me)) { gm_flash('Karte veröffentlicht.'); $to = 'gamehub.php?map=' . $newId; }
                else { gm_flash('Danke! Deine Karte wartet auf die Prüfung durch die Moderation und erscheint nach der Freigabe.'); $to .= '#karten'; }
                break;
            case 'map_moderate':
                gh_map_moderate($me, (int)($_POST['id'] ?? 0), (string)($_POST['decision'] ?? ''), (string)($_POST['note'] ?? ''));
                gm_flash(($_POST['decision'] ?? '') === 'approve' ? 'Karte freigegeben.' : 'Karte abgelehnt.');
                $to = 'gamehub.php#pruefung';
                break;
            case 'map_remove':
                gh_map_remove($me, $mapId);
                gm_flash('Karte entfernt (ausgeblendet).');
                $to = $qid > 0 ? 'gamehub.php?g=' . gh_qid_label($qid) . '#karten' : 'gamehub.php';
                break;
            case 'cat_save':
                $to = $toMap . '#moderation';
                gh_map_cat_save($me, $mapId, ['id' => (int)($_POST['cat'] ?? 0), 'name' => (string)($_POST['name'] ?? ''), 'color' => (string)($_POST['color'] ?? ''), 'icon' => (string)($_POST['icon'] ?? '')]);
                gm_flash('Kategorie gespeichert.');
                $to = $back($to);
                break;
            case 'cat_delete':
                $to = $toMap . '#moderation';
                gh_map_cat_delete($me, (int)($_POST['cat'] ?? 0));
                gm_flash('Kategorie gelöscht.');
                $to = $back($to);
                break;
            case 'marker_submit':
                $to = $toMap . '#liste';
                gh_marker_submit($me, $mapId, $_POST);
                gm_flash(gh_is_moderator($me) ? 'Marker hinzugefügt.' : 'Danke! Dein Marker wartet auf die Prüfung durch die Moderation und erscheint nach der Freigabe.');
                $to = $back($to);
                break;
            case 'marker_moderate':
                $to = $toMap . '#moderation';
                gh_marker_moderate($me, (int)($_POST['id'] ?? 0), (string)($_POST['decision'] ?? ''), (string)($_POST['note'] ?? ''));
                gm_flash(($_POST['decision'] ?? '') === 'approve' ? 'Marker freigegeben.' : 'Marker abgelehnt.');
                $to = $back($to);
                break;
            case 'marker_delete':
                $to = $toMap . '#moderation';
                gh_marker_delete($me, (int)($_POST['id'] ?? 0));
                gm_flash('Marker gelöscht.');
                $to = $back($to);
                break;
            case 'map_found':   // ohne Skript (mit Skript siehe oben): einzelnes Häkchen
                $to = $toMap . '#liste';
                gh_map_found_set($me, (int)($_POST['m'] ?? 0), ($_POST['on'] ?? '') === '1');
                $to = $back($to);
                break;
            case 'map_found_sync':   // Formular der Liste (ohne Skript): alle Häkchen der Karte
                $to = $toMap . '#liste';
                $ids = [];
                foreach ($_POST as $k => $v) if (preg_match('/^f_(\d{1,10})$/', (string)$k, $mm)) $ids[] = (int)$mm[1];
                if (count($ids) > GH_MAP_MARKERS_MAX) throw new GhRule('Zu viele Häkchen.');
                $n = gh_map_found_sync($me, $mapId, $ids);
                gm_flash('Fortschritt gespeichert (' . $n . ' gefunden).');
                $to = $back($to);
                break;
            case 'map_reset':
                $to = $toMap . '#fortschritt';
                $n = gh_map_reset($me, $mapId);
                gm_flash('Fortschritt zurückgesetzt (' . $n . ' Häkchen entfernt).');
                $to = $back($to);
                break;
            case 'mio_check':   // Marker-JSON prüfen (Trockenlauf): Datei oder eingefügter Text → Vorschau
                $to = $toMap . '#mio';
                gh_map_mod_only($me, 'Karten-Import');
                $raw = '';
                $f = $_FILES['file'] ?? null;
                if (is_array($f) && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                    $tmp = (string)($f['tmp_name'] ?? '');
                    if (($f['error'] ?? 1) !== UPLOAD_ERR_OK || !(is_uploaded_file($tmp) || !empty($GLOBALS['__gm_test_upload']))) throw new GhRule('Upload fehlgeschlagen oder Datei zu groß (höchstens 2 MB).');
                    if ((int)@filesize($tmp) > GH_MIO_MAX_BYTES) throw new GhRule('Die Datei ist zu groß (höchstens 2 MB).');
                    $raw = (string)file_get_contents($tmp);
                } else $raw = (string)($_POST['json'] ?? '');
                if (trim($raw) === '') throw new GhRule('Bitte eine Datei wählen oder JSON einfügen.');
                $plan = gh_mio_plan($raw, $mapId);
                $tok = bin2hex(random_bytes(16));
                $dir = DATA_DIR . '/cache'; if (!is_dir($dir)) @mkdir($dir, 0755, true);
                foreach (glob($dir . '/gamehub-mio-*.json') ?: [] as $old) if (@filemtime($old) < time() - 3600) @unlink($old);
                if (file_put_contents($dir . '/gamehub-mio-' . $tok . '.json', $raw, LOCK_EX) === false) throw new GhRule('Zwischenspeichern fehlgeschlagen.');
                $_SESSION['gh_mio'] = ['token' => $tok, 'map' => $mapId, 'plan' => ['source' => $plan['source'], 'new' => $plan['new'], 'dup' => $plan['dup'], 'rejected' => $plan['rejected'], 'cats_new' => $plan['cats_new'],
                    'items' => array_slice(array_values(array_filter($plan['items'], fn($i) => $i['status'] !== 'new')), 0, 200)]];
                gm_flash('Prüfung fertig – bitte die Vorschau ansehen und dann „Importieren“.');
                break;
            case 'mio_run':
                $to = $toMap . '#mio';
                gh_map_mod_only($me, 'Karten-Import');
                $tok = (string)($_POST['token'] ?? '');
                if (!preg_match('/^[0-9a-f]{32}$/', $tok) || !hash_equals((string)($_SESSION['gh_mio']['token'] ?? ''), $tok) || (int)($_SESSION['gh_mio']['map'] ?? 0) !== $mapId) throw new GhRule('Die Vorschau ist abgelaufen – bitte noch einmal prüfen.');
                $file = DATA_DIR . '/cache/gamehub-mio-' . $tok . '.json';
                if (!is_file($file)) throw new GhRule('Die Vorschau ist abgelaufen – bitte noch einmal prüfen.');
                $rep = gh_mio_commit($me, (string)file_get_contents($file), $mapId, ($_POST['approve'] ?? '') === '1');
                @unlink($file); unset($_SESSION['gh_mio']);
                gm_flash('Import #' . $rep['import_id'] . ': ' . $rep['new'] . ' neu, ' . $rep['dup'] . ' doppelt, ' . $rep['rejected'] . ' abgelehnt.');
                break;
            case 'mio_undo':
                $to = $toMap . '#mio';
                $n = gh_mio_undo($me, (int)($_POST['id'] ?? 0));
                gm_flash('Import rückgängig gemacht – ' . $n . ' Marker entfernt.');
                break;
            default: throw new GhRule('Unbekannte Aktion.');
        }
    } catch (InvalidArgumentException $e) {   // GhRule und die Regeln aus gnmedia.php
        gm_flash($e->getMessage(), true);
        $to = $back($to);
    } catch (Throwable $e) {
        error_log('gamehub: ' . $e->getMessage());
        gm_flash('Interner Fehler – bitte später erneut versuchen.', true);
    }
    gm_redirect($to);
}

// ---------- Seitengerüst ----------
function gh_head(string $title, string $desc = '', string $extra = ''): void {
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: object-src 'none'; base-uri 'self'; frame-ancestors 'self'");
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($title) . ' · GhostNode</title>' . ($desc !== '' ? '<meta name="description" content="' . e($desc) . '">' : '')
        . emoji_favicon('ghostservers') . '<link rel="stylesheet" href="assets/css/hud.css"><link rel="stylesheet" href="assets/css/community.css"><link rel="stylesheet" href="assets/css/gamehub.css"><script src="assets/js/gamehub.js" defer></script>' . $extra . '</head>'
        . '<body class="cm"><main class="wrapper cm-wrap" id="main">' . gm_flash_html();
}
function gh_foot(): void { echo '</main></body></html>'; }
const GH_SRC_WIKIDATA = '<p class="gh-src">Spieldaten: <a href="https://www.wikidata.org/" target="_blank" rel="noopener noreferrer"><span data-no-i18n>Wikidata</span></a> (<span data-no-i18n>CC0</span>)</p>';
/** Karten ins 4er-Raster setzen: [[Breite, HTML], …] – gm_fill gleicht die Breiten aus, damit rechts keine Lücke bleibt */
function gh_grid(array $cards): void {
    if (!$cards) return;
    $w = gm_fill(array_column($cards, 0));
    foreach ($cards as $i => [, $html]) echo '<section class="cm-card ' . gm_sz($w[$i]) . '">' . $html . '</section>';
}
function gh_fmt_date(int $ymd): string { return $ymd > 0 ? sprintf('%02d.%02d.%04d', $ymd % 100, intdiv($ymd % 10000, 100), intdiv($ymd, 10000)) : ''; }
function gh_game_link(array $g): string { return 'gamehub.php?g=' . gh_qid_label((int)$g['qid']); }
/** Eine Zeile „Titel … Datum“ */
function gh_mini_list(array $rows, string $empty): string {
    if (!$rows) return '<p class="cm-empty">' . e($empty) . '</p>';
    $h = '<ul class="gh-mini">';
    foreach ($rows as $g) $h .= '<li><a href="' . e(gh_game_link($g)) . '" data-no-i18n>' . e($g['title']) . '</a><span class="gh-d" data-no-i18n>' . e(gh_fmt_date((int)$g['rel_date'])) . '</span></li>';
    return $h . '</ul>';
}
function gh_news_list(array $rows, string $empty): string {
    if (!$rows) return '<p class="cm-empty">' . e($empty) . '</p>';
    $h = '<ul class="gh-mini gh-news">';
    foreach ($rows as $n) {
        $u = gh_safe_url((string)$n['url']);
        $h .= '<li style="display:block"><a href="' . e($u) . '" target="_blank" rel="noopener noreferrer nofollow" data-no-i18n>' . e($n['title']) . '</a>'
            . '<div class="cm-meta"><span data-no-i18n>' . e($n['source']) . '</span><span data-no-i18n>' . e(date('d.m.Y', (int)$n['published'])) . '</span></div></li>';
    }
    return $h . '</ul>';
}
function gh_pager(array $f, int $page, int $pages): string {
    if ($pages <= 1) return '';
    $q = fn(int $p) => 'gamehub.php?' . http_build_query(array_filter(['q' => $f['q'], 'platform' => $f['platform'] ?: '', 'genre' => $f['genre'] ?: '', 'year' => $f['year'] ?: '', 'solo' => $f['solo'], 'sort' => $f['sort'] === 'rel' ? '' : $f['sort'], 'page' => $p > 1 ? $p : ''], fn($v) => $v !== '' && $v !== null));
    $nums = array_unique(array_filter([1, 2, $page - 2, $page - 1, $page, $page + 1, $page + 2, $pages - 1, $pages], fn($p) => $p >= 1 && $p <= $pages));
    sort($nums);
    $h = '<nav class="gh-pager" aria-label="Seiten">';
    if ($page > 1) $h .= '<a href="' . e($q($page - 1)) . '" rel="prev">← Zurück</a>';
    $last = 0;
    foreach ($nums as $p) {
        if ($last && $p > $last + 1) $h .= '<span aria-hidden="true">…</span>';
        $h .= $p === $page ? '<span class="on" aria-current="page">' . $p . '</span>' : '<a href="' . e($q($p)) . '">' . $p . '</a>';
        $last = $p;
    }
    if ($page < $pages) $h .= '<a href="' . e($q($page + 1)) . '" rel="next">Weiter →</a>';
    return $h . '</nav>';
}
function gh_cheat_card(array $c, ?array $me, string $backTo): string {
    $mine = $me && (int)$me['id'] === (int)$c['author'];
    $vote = $me && !$mine ? gh_cheat_my_vote((int)$me['id'], (int)$c['id']) : null;
    $h = '<article class="gh-cheat" id="c' . (int)$c['id'] . '"><div class="cm-row"><span class="cm-chip on">' . e(GH_CHEAT_KINDS[$c['kind']] ?? $c['kind']) . '</span>'
        . ($c['platform'] !== '' ? '<span class="cm-chip" data-no-i18n>' . e($c['platform']) . '</span>' : '')
        . ($c['version'] !== '' ? '<span class="cm-chip" data-no-i18n>' . e($c['version']) . '</span>' : '') . '</div>'
        . '<h3 data-no-i18n>' . e($c['title']) . '</h3>'
        . ($c['kind'] === 'tipp' ? '<p class="gh-tip" data-no-i18n>' . e($c['body']) . '</p>' : '<pre data-no-i18n>' . e($c['body']) . '</pre>')
        . '<div class="cm-meta"><span>von <span data-no-i18n>' . e(gm_user_name((int)$c['author'])) . '</span></span><span data-no-i18n>' . e(date('d.m.Y', (int)$c['created'])) . '</span>'
        . '<span>👍 <span data-no-i18n>' . (int)$c['v_yes'] . '</span></span><span>👎 <span data-no-i18n>' . (int)$c['v_no'] . '</span></span></div>';
    if ($me && !$mine && $c['status'] === 'approved') {
        $h .= '<div class="gh-vote">' . gm_form('cheat_vote', ['g' => gh_qid_label((int)$c['game']), 'id' => (int)$c['id'], 'works' => 1, 'back' => $backTo]) . '<button class="btn btn-sm" aria-pressed="' . ($vote === true ? 'true' : 'false') . '">Funktioniert</button></form>'
            . gm_form('cheat_vote', ['g' => gh_qid_label((int)$c['game']), 'id' => (int)$c['id'], 'works' => 0, 'back' => $backTo]) . '<button class="btn btn-sm" aria-pressed="' . ($vote === false ? 'true' : 'false') . '">Funktioniert nicht</button></form></div>'
            . '<details class="cm-report"><summary class="small muted">⚑ Melden</summary>' . gm_form('cheat_report', ['g' => gh_qid_label((int)$c['game']), 'id' => (int)$c['id'], 'back' => $backTo], ' class="cm-form"')
            . '<label class="field" for="rp' . (int)$c['id'] . '">Grund</label><input id="rp' . (int)$c['id'] . '" name="reason" maxlength="300" required placeholder="z. B. Online-Cheat, Link, falsche Angabe">'
            . '<div class="cm-row"><button class="btn btn-sm">Meldung senden</button></div></form></details>';
    }
    return $h . '</article>';
}
/** Prüf-Karte für die Moderation (freigeben / ablehnen) */
function gh_review_card(array $c, string $backTo): string {
    $h = '<article class="gh-cheat" id="q' . (int)$c['id'] . '"><div class="cm-row"><span class="cm-chip gold">Wartet auf Prüfung</span><span class="cm-chip on">' . e(GH_CHEAT_KINDS[$c['kind']] ?? $c['kind']) . '</span>'
        . ($c['platform'] !== '' ? '<span class="cm-chip" data-no-i18n>' . e($c['platform']) . '</span>' : '') . ($c['version'] !== '' ? '<span class="cm-chip" data-no-i18n>' . e($c['version']) . '</span>' : '')
        . ((int)$c['reports'] > 0 ? '<span class="cm-chip bad">⚑ <span data-no-i18n>' . (int)$c['reports'] . '</span></span>' : '') . '</div>'
        . '<h3><a href="gamehub.php?g=' . gh_qid_label((int)$c['game']) . '" data-no-i18n>' . e((string)$c['game_title']) . '</a> · <span data-no-i18n>' . e($c['title']) . '</span></h3>'
        . ($c['kind'] === 'tipp' ? '<p class="gh-tip" data-no-i18n>' . e($c['body']) . '</p>' : '<pre data-no-i18n>' . e($c['body']) . '</pre>')
        . '<div class="cm-meta"><span>von <span data-no-i18n>' . e(gm_user_name((int)$c['author'])) . '</span></span><span data-no-i18n>' . e(date('d.m.Y H:i', (int)$c['created'])) . '</span>'
        . ((string)$c['note'] !== '' ? '<span data-no-i18n>' . e($c['note']) . '</span>' : '') . '</div>';
    foreach (gh_cheat_reports_of((int)$c['id']) as $r) $h .= '<p class="cm-hint">⚑ <span data-no-i18n>' . e(gm_user_name((int)$r['uid'])) . ': ' . e($r['reason']) . '</span></p>';
    $h .= '<div class="cm-row">' . gm_form('cheat_moderate', ['id' => (int)$c['id'], 'decision' => 'approve', 'back' => $backTo]) . '<button class="btn btn-gold">Freigeben</button></form></div>'
        . gm_form('cheat_moderate', ['id' => (int)$c['id'], 'decision' => 'reject', 'back' => $backTo], ' class="cm-row"')
        . '<input name="note" maxlength="300" required placeholder="Grund der Ablehnung" aria-label="Grund der Ablehnung"><button class="btn btn-sm btn-danger">Ablehnen</button></form></article>';
    return $h;
}

// ---------- Emulatoren & Mods ----------
if (($_GET['ansicht'] ?? '') === 'emulatoren') { gh_emu_view(); exit; }

// ---------- Eine Karte (Phase 2) ----------
if (isset($_GET['map'])) gh_map_view((int)$_GET['map'], $me);

// ---------- Ein Spiel ----------
if (isset($_GET['g'])) {
    $qid = gh_qid_parse((string)$_GET['g']);
    $g = $qid > 0 ? gh_game($qid) : null;
    if (!$g) { http_response_code(404); render_notice_page(404, '🔍', 'Nicht gefunden', 'Dieses Spiel gibt es in der Datenbank nicht (oder nicht mehr).'); }
    $self = 'gamehub.php?g=' . gh_qid_label($qid);
    gh_head((string)$g['title'], 'Spiel-Datenbank: Fakten, News, Cheats und Codes zu ' . $g['title']);
    $watching = $me ? gh_watching((int)$me['id'], $qid) : false;
    $other = $g['title_en'] !== '' && $g['title_de'] !== '' && $g['title_en'] !== $g['title_de'] ? ($g['title'] === $g['title_de'] ? $g['title_en'] : $g['title_de']) : '';
    echo '<div class="cm-grid nx-masonry"><section class="cm-card sz-xl"><div class="gh-hero"><div class="gh-coverbox">' . gh_cover_html($g, 'big') . gh_cover_credit_html($g) . gh_cover_admin_html($g, $me, $self) . '</div><div><div class="cm-eyebrow">GhostGames</div><h1 data-no-i18n>' . e($g['title']) . '</h1>'
        . ($other !== '' ? '<p class="cm-lead" data-no-i18n>' . e($other) . '</p>' : '')
        . '<div class="cm-row" style="margin-top:10px"><span class="cm-chip" data-no-i18n>' . e(gh_date_label($g)) . '</span>'
        . ((int)$g['solo'] === 1 ? '<span class="cm-chip on">Einzelspieler</span>' : '') . ((int)$g['multi'] === 1 ? '<span class="cm-chip">Mehrspieler</span>' : '')
        . '<span class="cm-sp"></span><a class="btn btn-sm" href="gamehub.php">← Alle Spiele</a>'
        . ($me ? gm_form('watch', ['g' => gh_qid_label($qid), 'back' => $self]) . '<button class="btn btn-sm' . ($watching ? '' : ' btn-gold') . '" aria-pressed="' . ($watching ? 'true' : 'false') . '">' . ($watching ? '★ Gemerkt' : '☆ Merken') . '</button></form>'
            : '<a class="btn btn-sm" href="admin.php?next=' . e(rawurlencode($self)) . '">Anmelden zum Merken</a>') . '</div>';
    $links = gh_links($g);
    if ($links) { echo '<div class="gh-links" style="margin-top:12px">'; foreach ($links as [$ic, $label, $url]) echo '<a class="btn btn-sm" href="' . e($url) . '" target="_blank" rel="noopener noreferrer nofollow"><span aria-hidden="true">' . gn_sym((string)$ic) . '</span> ' . e($label) . ' ↗</a>'; echo '</div>'; }
    echo '</div></div></section>';

    $facts = '<dl class="gh-facts"><dt>Erscheinung</dt><dd data-no-i18n>' . e(gh_date_label($g)) . '</dd>';
    foreach (['platform' => 'Plattformen', 'genre' => 'Genres', 'developer' => 'Entwickler', 'publisher' => 'Publisher', 'mode' => 'Spielmodus', 'usk' => 'Altersfreigabe (USK)'] as $role => $label)
        if ($g['terms'][$role]) $facts .= '<dt>' . e($label) . '</dt><dd data-no-i18n>' . e(implode(', ', array_slice($g['terms'][$role], 0, 14))) . '</dd>';
    $facts .= '<dt>Wikidata</dt><dd><a href="https://www.wikidata.org/wiki/' . gh_qid_label($qid) . '" target="_blank" rel="noopener noreferrer" data-no-i18n>' . gh_qid_label($qid) . ' ↗</a></dd></dl>';
    gh_grid([[2, '<h2>Fakten</h2>' . $facts . GH_SRC_WIKIDATA], [2, '<h2>News zu diesem Spiel</h2>' . gh_news_list(gh_news_for_game($qid), 'Keine passenden News gefunden.')]]);

    // Interaktive Karten (Phase 2)
    echo '<section class="cm-card sz-xl" id="karten">' . gh_maps_game_card($g, $me, $self) . '</section>';

    // Cheats & Codes
    $cheats = gh_cheats_for_game($qid);
    $why = gh_pause_reason();
    echo '<section class="cm-card sz-xl" id="cheats"><h2>Cheats &amp; Codes</h2><ul class="gh-rules">';
    foreach (GH_CHEAT_RULES as $r) echo '<li>' . e($r) . '</li>';
    echo '</ul>';
    if (gh_multi_only($g)) echo '<p class="gh-warn">Laut Wikidata ist dieses Spiel nur ein Mehrspieler-Spiel. Cheats für Online- oder Mehrspieler-Modi sind nicht erlaubt – bitte nur einreichen, wenn es einen echten Offline-/Einzelspieler-Teil gibt.</p>';
    if (!$cheats) echo '<p class="cm-empty">Noch keine freigegebenen Beiträge.</p>';
    foreach ($cheats as $c) echo gh_cheat_card($c, $me, $self);
    echo '<h3 style="margin-top:14px">Beitrag einreichen</h3>';
    if (!$me) echo '<p class="cm-empty">Zum Einreichen eines Beitrags bitte anmelden.</p><p><a class="btn btn-sm" href="admin.php?next=' . e(rawurlencode($self)) . '">Anmelden</a></p>';
    elseif ($why !== '') echo '<p class="gh-warn">' . e($why) . '</p>';
    else {
        echo gm_form('cheat_submit', ['g' => gh_qid_label($qid)], ' class="cm-form"')
            . '<div class="cm-f2"><div><label class="field" for="ch-kind">Art</label><select id="ch-kind" name="kind">';
        foreach (GH_CHEAT_KINDS as $k => $l) echo '<option value="' . e($k) . '">' . e($l) . '</option>';
        echo '</select></div><div><label class="field" for="ch-plat">Plattform (z. B. PC, PS5)</label><input id="ch-plat" name="platform" maxlength="40"></div>'
            . '<div><label class="field" for="ch-ver">Gilt für Version (optional)</label><input id="ch-ver" name="version" maxlength="40"></div></div>'
            . '<label class="field" for="ch-title">Titel</label><input id="ch-title" name="title" maxlength="' . GH_CHEAT_TITLE_MAX . '" required>'
            . '<label class="field" for="ch-body">Text (Code, Befehl oder Tipp – nur Text, keine Links)</label><textarea id="ch-body" name="body" rows="5" maxlength="' . GH_CHEAT_BODY_MAX . '" required></textarea>'
            . '<label class="cm-check"><input type="checkbox" name="offline" value="1" required><span>Dieser Beitrag gilt nur für den Einzelspieler- bzw. Offline-Modus und enthält keine Links, Downloads oder Online-Cheats.</span></label>'
            . '<div class="cm-row"><button class="btn btn-gold">Zur Prüfung einreichen</button></div></form>';
    }
    echo '</section></div>';
    gh_foot();
    exit;
}

// ---------- Start / Suche ----------
$f = gh_filter($_GET);
$searching = $f['q'] !== '' || $f['platform'] || $f['genre'] || $f['year'] || $f['solo'] !== '' || isset($_GET['page']) || isset($_GET['sort']);
$stats = gh_stats();
$facets = $stats['games'] > 0 ? gh_facets() : ['platform' => [], 'genre' => [], 'year_min' => 0, 'year_max' => 0];
gh_head('GhostGames', 'Spiele-Datenbank mit Neuerscheinungen, News, Gratis-Spielen, Cheats und Codes – Daten von Wikidata (CC0).');
echo '<div class="cm-grid nx-masonry"><section class="cm-card sz-xl">' . gh_nav('games') . '<div class="cm-eyebrow">Spiele</div><h1>GhostGames</h1>'
    . '<p class="cm-lead">Die Spiele-Datenbank der Community: Erscheinungstermine, News, Gratis-Spiele sowie Cheats und Codes für Einzelspieler-Spiele – ohne Werbung, ohne Tracking.</p>'
    . '<form method="GET" class="gh-search" role="search"><div class="gh-q"><label class="field" for="gh-q">Titel</label><input id="gh-q" type="search" name="q" value="' . e($f['q']) . '" maxlength="' . GH_MAX_Q . '" placeholder="Spiel suchen …"></div>'
    . '<div><label class="field" for="gh-pl">Plattform</label><select id="gh-pl" name="platform"><option value="">Alle</option>';
foreach ($facets['platform'] as $o) echo '<option value="' . (int)$o['id'] . '"' . ($f['platform'] === (int)$o['id'] ? ' selected' : '') . ' data-no-i18n>' . e($o['name']) . '</option>';
echo '</select></div><div><label class="field" for="gh-ge">Genre</label><select id="gh-ge" name="genre"><option value="">Alle</option>';
foreach ($facets['genre'] as $o) echo '<option value="' . (int)$o['id'] . '"' . ($f['genre'] === (int)$o['id'] ? ' selected' : '') . ' data-no-i18n>' . e($o['name']) . '</option>';
echo '</select></div><div><label class="field" for="gh-yr">Jahr</label><input id="gh-yr" type="number" name="year" min="1940" max="2100" value="' . ($f['year'] ?: '') . '" placeholder="z. B. 2024"></div>'
    . '<div><label class="field" for="gh-so">Einzelspieler</label><select id="gh-so" name="solo"><option value="">Egal</option><option value="1"' . ($f['solo'] === '1' ? ' selected' : '') . '>Ja</option><option value="0"' . ($f['solo'] === '0' ? ' selected' : '') . '>Nein (nur Mehrspieler)</option></select></div>'
    . '<div><label class="field" for="gh-sort">Sortierung</label><select id="gh-sort" name="sort">';
foreach (['rel' => 'Passend', 'new' => 'Neueste zuerst', 'old' => 'Älteste zuerst', 'az' => 'A–Z'] as $k => $l) echo '<option value="' . $k . '"' . ($f['sort'] === $k ? ' selected' : '') . '>' . e($l) . '</option>';
echo '</select></div><div><button class="btn btn-gold">Suchen</button></div></form>'
    . '<p class="gh-src" style="margin-top:10px">' . number_format($stats['games'], 0, ',', '.') . ' Spiele in der Datenbank</p>' . GH_SRC_WIKIDATA . '</section>';

if ($stats['games'] === 0) {
    echo '<section class="cm-card sz-xl"><p class="cm-empty">Die Spiele-Datenbank wird gerade aufgebaut. Der erste Import läuft auf dem Server und dauert etwas – danach ist hier alles durchsuchbar.</p></section>';
}
if ($searching && $stats['games'] > 0) {
    $res = gh_search($f);
    $plat = gh_platforms_for(array_column($res['rows'], 'qid'));
    echo '<section class="cm-card sz-xl" id="treffer"><h2>' . number_format($res['total'], 0, ',', '.') . ' Treffer</h2>';
    if (!$res['rows']) echo '<p class="cm-empty">Keine Spiele für diese Auswahl.</p>';
    else {
        echo '<ul class="gh-list">';
        foreach ($res['rows'] as $g) echo '<li class="gh-item">' . gh_cover_html($g) . '<div><a class="gh-t" href="' . e(gh_game_link($g)) . '" data-no-i18n>' . e($g['title']) . '</a><div class="cm-meta"><span data-no-i18n>' . e(gh_date_label($g)) . '</span>'
            . ($plat[(int)$g['qid']] ?? [] ? '<span data-no-i18n>' . e(implode(' · ', $plat[(int)$g['qid']])) . '</span>' : '')
            . ((int)$g['solo'] === 1 ? '<span>Einzelspieler</span>' : '') . ((int)$g['multi'] === 1 ? '<span>Mehrspieler</span>' : '') . '</div></div></li>';
        echo '</ul>' . gh_pager($res['f'], $res['page'], $res['pages']);
    }
    echo '</section>';
}

$cards = [];
if ($stats['games'] > 0) {
    $cal = gh_calendar();
    $cards[] = [2, '<h2>Neu &amp; demnächst</h2><p class="cm-hint" style="margin-bottom:6px">Die nächsten 60 Tage</p>' . gh_mini_list($cal['upcoming'], 'Keine Termine in den nächsten 60 Tagen.')];
    $cards[] = [2, '<h2>Zuletzt erschienen</h2><p class="cm-hint" style="margin-bottom:6px">Die letzten 30 Tage</p>' . gh_mini_list($cal['recent'], 'Keine Erscheinungen in den letzten 30 Tagen.')];
}
$cards[] = [2, '<h2>Neueste News</h2>' . gh_news_list(gh_news_latest(8), 'Noch keine News abgerufen.') . '<p class="gh-src" style="margin-top:8px">Nur Titel und Links – gelesen wird bei den Quellen.</p>'];
// Gratis-Spiele
if (gh_giveaways_on()) {
    $gp = (string)($_GET['gp'] ?? '');
    $gv = gh_giveaways(isset(GH_GP_PLATFORMS[$gp]) ? $gp : '');
    $h = '<h2>Gratis-Spiele</h2><form method="GET" class="gh-giveaway-form"><label class="field" for="gp" style="margin:0">Plattform</label><select id="gp" name="gp"><option value="">Alle</option>';
    foreach (GH_GP_PLATFORMS as $k => [$l]) $h .= '<option value="' . e($k) . '"' . ($gp === $k ? ' selected' : '') . ' data-no-i18n>' . e($l) . '</option>';
    $h .= '</select><button class="btn btn-sm">Filtern</button></form>';
    if (!$gv['items']) $h .= '<p class="cm-empty">' . ($gv['error'] !== '' ? 'Gerade nicht abrufbar.' : 'Gerade keine Angebote für diese Auswahl.') . '</p>';
    else {
        $h .= '<ul class="gh-mini">';
        foreach (array_slice($gv['items'], 0, 10) as $i) $h .= '<li style="display:block"><a href="' . e($i['url']) . '" target="_blank" rel="noopener noreferrer nofollow" data-no-i18n>' . e($i['title']) . '</a><div class="cm-meta">'
            . ($i['worth'] !== '' && $i['worth'] !== 'N/A' ? '<span class="gh-worth" data-no-i18n>' . e($i['worth']) . '</span>' : '') . '<span data-no-i18n>' . e($i['platforms']) . '</span>'
            . ($i['end'] > 0 ? '<span>bis <span data-no-i18n>' . e(date('d.m.Y', (int)$i['end'])) . '</span></span>' : '') . '</div></li>';
        $h .= '</ul>';
    }
    $cards[] = [2, $h . '<p class="gh-src" style="margin-top:8px">Daten: <a href="https://www.gamerpower.com/" target="_blank" rel="noopener noreferrer"><span data-no-i18n>GamerPower</span></a>' . ($gv['stale'] ? ' · Stand älter als 1 Stunde' : '') . '</p>'];
}
// Neueste Cheats
$lc = gh_cheats_latest(6);
$h = '<h2>Neueste Cheats &amp; Codes</h2>';
if (!$lc) $h .= '<p class="cm-empty">Noch keine freigegebenen Beiträge.</p>';
else { $h .= '<ul class="gh-mini">'; foreach ($lc as $c) $h .= '<li><a href="gamehub.php?g=' . gh_qid_label((int)$c['game']) . '#c' . (int)$c['id'] . '" data-no-i18n>' . e($c['game_title'] . ' – ' . $c['title']) . '</a><span class="gh-d">' . e(GH_CHEAT_KINDS[$c['kind']] ?? $c['kind']) . '</span></li>'; $h .= '</ul>'; }
$cards[] = [2, $h . '<p class="gh-src" style="margin-top:8px">Nur Einzelspieler/Offline – von der Community, von der Moderation geprüft.</p>'];
// Neueste interaktive Karten (Phase 2)
$lm = gh_maps_latest(6);
$h = '<h2>Interaktive Karten</h2>';
if (!$lm) $h .= '<p class="cm-empty">Noch keine Karten – auf der Seite eines Spiels lässt sich eine Karte vorschlagen.</p>';
else { $h .= '<ul class="gh-mini">'; foreach ($lm as $c) $h .= '<li><a href="gamehub.php?map=' . (int)$c['id'] . '" data-no-i18n>' . e($c['game_title'] . ' – ' . $c['name']) . '</a><span class="gh-d"><span data-no-i18n>' . (int)$c['n_markers'] . '</span> Marker</span></li>'; $h .= '</ul>'; }
$cards[] = [2, $h . '<p class="gh-src" style="margin-top:8px">Bildkarten mit Markern, Filtern und Sammel-Fortschritt – die Bilder stammen von der Community.</p>'];
// Merkliste
if ($me) {
    $wo = gh_watch_overview((int)$me['id']);
    $h = '<h2>Meine Merkliste</h2>';
    if (!$wo['list']) $h .= '<p class="cm-empty">Noch nichts gemerkt – auf der Seite eines Spiels „Merken“ wählen.</p>';
    else {
        $h .= '<p class="cm-hint">Kommende Termine</p>' . gh_mini_list($wo['upcoming'], 'Keine kommenden Termine.');
        if ($wo['news']) $h .= '<p class="cm-hint" style="margin-top:10px">News zu deinen Spielen</p>' . gh_news_list($wo['news'], '');
        $h .= '<p class="cm-hint" style="margin-top:10px">' . count($wo['list']) . ' gemerkt: ';
        foreach (array_slice($wo['list'], 0, 8) as $i => $g) $h .= ($i ? ', ' : '') . '<a href="' . e(gh_game_link($g)) . '" data-no-i18n>' . e($g['title']) . '</a>';
        $h .= '</p>';
    }
    $cards[] = [2, $h];
    $mine = gh_cheats_mine((int)$me['id']);
    $mineMaps = array_filter(gh_maps_mine((int)$me['id']), fn($x) => $x['status'] !== 'removed');
    $mineMarks = gh_markers_mine((int)$me['id']);
    if ($mine || $mineMaps || $mineMarks) {
        $h = '<h2>Meine Beiträge</h2><ul class="gh-mini">';
        foreach (array_slice($mineMaps, 0, 5) as $c) $h .= '<li style="display:block"><a href="' . ($c['status'] === 'rejected' ? 'gamehub.php?g=' . gh_qid_label((int)$c['game']) : e(gh_map_link($c))) . '" data-no-i18n>' . e((string)$c['game_title'] . ' – ' . $c['name']) . '</a><div class="cm-meta">' . gh_status_chip((string)$c['status']) . ($c['status'] === 'rejected' && $c['note'] !== '' ? '<span data-no-i18n>' . e($c['note']) . '</span>' : '') . '</div></li>';
        foreach (array_slice($mineMarks, 0, 5) as $c) $h .= '<li style="display:block"><a href="gamehub.php?map=' . (int)$c['map'] . '" data-no-i18n>' . e((string)$c['map_name'] . ' – ' . $c['title']) . '</a><div class="cm-meta">' . gh_status_chip((string)$c['status']) . ($c['status'] === 'rejected' && $c['note'] !== '' ? '<span data-no-i18n>' . e($c['note']) . '</span>' : '') . '</div></li>';
        foreach (array_slice($mine, 0, 10) as $c) $h .= '<li style="display:block"><a href="gamehub.php?g=' . gh_qid_label((int)$c['game']) . '" data-no-i18n>' . e((string)$c['game_title'] . ' – ' . $c['title']) . '</a><div class="cm-meta"><span class="cm-chip '
            . ['approved' => 'on', 'pending' => 'gold', 'rejected' => 'bad'][$c['status']] . '">' . e(['approved' => 'Freigegeben', 'pending' => 'In Prüfung', 'rejected' => 'Abgelehnt'][$c['status']] ?? $c['status']) . '</span>'
            . ($c['status'] === 'rejected' && $c['note'] !== '' ? '<span data-no-i18n>' . e($c['note']) . '</span>' : '') . '</div></li>';
        $cards[] = [2, $h . '</ul>'];
    }
} else {
    $cards[] = [2, '<h2>Meine Merkliste</h2><p class="cm-empty">Zum Merken von Spielen – mit Terminen und News dazu – bitte anmelden.</p><p><a class="btn btn-sm" href="admin.php?next=gamehub.php">Anmelden</a></p>'];
}
gh_grid($cards);
// Prüf-Warteschlange (nur Moderation)
if (gh_is_moderator($me)) {
    $q = gh_cheat_queue();
    echo '<section class="cm-card sz-xl" id="pruefung"><h2>Zur Prüfung · ' . count($q) . '</h2>';
    if (!$q) echo '<p class="cm-empty">Nichts zu prüfen.</p>';
    else { echo '<div class="gh-queue">'; foreach ($q as $c) echo gh_review_card($c, 'gamehub.php#pruefung'); echo '</div>'; }
    $mq = gh_map_queue(); $mkq = gh_marker_queue_by_map();
    if ($mq || $mkq) {
        echo '<h3 style="margin-top:16px">Karten &amp; Marker zur Prüfung</h3>';
        if ($mq) { echo '<div class="gh-queue">'; foreach ($mq as $c) echo gh_map_review_card($c, 'gamehub.php#pruefung'); echo '</div>'; }
        if ($mkq) { echo '<ul class="gh-mini">'; foreach ($mkq as $c) echo '<li><a href="gamehub.php?map=' . (int)$c['id'] . '#moderation" data-no-i18n>' . e((string)$c['game_title'] . ' – ' . $c['name']) . '</a><span class="gh-d"><span data-no-i18n>' . (int)$c['n'] . '</span> Marker warten</span></li>'; echo '</ul>'; }
    }
    echo '</section>';
    $pv = $_SESSION['gh_cio'] ?? null;
    echo '<section class="cm-card sz-xl" id="import"><h2>⇅ Cheats importieren / exportieren</h2><p class="cm-hint">Format „ghostnode-cheats-v1“ (nur Text, keine Links; Einzelspieler/Offline). Erst prüfen, dann importieren – neue Beiträge landen in der Warteschlange.</p>'
        . gm_form('cio_check', [], ' class="cm-form"', true)
        . '<div class="cm-f2"><div><label class="field" for="cio-f">JSON-Datei (höchstens 2 MB)</label><input id="cio-f" type="file" name="file" accept=".json,application/json"></div>'
        . '<div><label class="field" for="cio-j">oder JSON einfügen</label><textarea id="cio-j" name="json" rows="3"></textarea></div></div><div class="cm-row"><button class="btn">Prüfen</button><a class="btn btn-sm" href="gamehub.php?export=cheats">Alle freigegebenen exportieren</a></div></form>';
    if (is_array($pv)) {
        $pl = $pv['plan'];
        echo '<h3 style="margin-top:14px">Vorschau – Quelle <span data-no-i18n>„' . e($pl['source']) . '“</span></h3><p><span class="cm-chip on">' . (int)$pl['new'] . ' neu</span> <span class="cm-chip">' . (int)$pl['dup'] . ' doppelt</span> <span class="cm-chip bad">' . (int)$pl['rejected'] . ' abgelehnt</span></p>';
        if ($pl['items']) { echo '<div class="cm-tblwrap"><table class="cm-tbl"><thead><tr><th>Zeile</th><th>Ergebnis</th><th>Grund</th></tr></thead><tbody>';
            foreach ($pl['items'] as $it) echo '<tr><td data-no-i18n>' . (int)$it['n'] . '</td><td>' . ($it['status'] === 'dup' ? 'doppelt' : 'abgelehnt') . '</td><td data-no-i18n>' . e($it['reason']) . '</td></tr>';
            echo '</tbody></table></div>'; }
        if ((int)$pl['new'] > 0) echo gm_form('cio_run', ['token' => $pv['token']], ' class="cm-form"') . '<label class="cm-check"><input type="checkbox" name="approve" value="1"><span>Direkt freigeben (sonst Warteschlange)</span></label><div class="cm-row"><button class="btn btn-gold">Importieren</button></div></form>';
    }
    $imps = gh_cio_list();
    if ($imps) { echo '<h3 style="margin-top:14px">Importe</h3><div class="cm-tblwrap"><table class="cm-tbl"><thead><tr><th>Nr.</th><th>Quelle</th><th>Von</th><th>Neu</th><th></th></tr></thead><tbody>';
        foreach ($imps as $im) echo '<tr><td data-no-i18n>#' . (int)$im['id'] . '</td><td data-no-i18n>' . e($im['source']) . '</td><td data-no-i18n>' . e(gm_user_name((int)$im['uid'])) . ' · ' . e(date('d.m.Y', (int)$im['created'])) . '</td><td data-no-i18n>' . (int)$im['n_new'] . '</td><td>'
            . ($im['status'] === 'active' ? gm_form('cio_undo', ['id' => (int)$im['id']], ' data-confirm="Diesen Import komplett rückgängig machen?"') . '<button class="btn btn-sm btn-danger">Import rückgängig</button></form>' : '<span class="muted small">' . e($im['status'] === 'undone' ? 'rückgängig' : $im['status']) . '</span>') . '</td></tr>';
        echo '</tbody></table></div>'; }
    echo '</section>';
}
echo '</div>';
gh_foot();
