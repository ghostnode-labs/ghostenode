<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🖥 GhostBuild – PC-Konfigurator (docs/pcbau.md): ein ganzes Setup zusammenstellen und prüfen, ob alles zusammenpasst.
 * <title>GhostBuild</title>
 *   pcbau.php                    Konfigurator (für alle, ohne Konto im Browser gespeichert)
 *   pcbau.php?daten=cpu&v=…      Teile einer Kategorie (assets/data/pcteile/, .json ist im Webordner gesperrt) · ?daten=lizenz
 *   pcbau.php?teilen=<32 hex>    geteiltes Setup, nur ansehen, noindex
 *   POST (angemeldet)            Speichern, Umbenennen, Kopieren, Löschen, Teilen (inc/modules/pcbau.php)
 * Enthält Daten aus BuildCores OpenDB (ODC-By v1.0). Besucher kontaktieren beim Laden keinen fremden Server.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/modules/pcbau_daten.php';

// ---------- Teile-Daten: ohne Sitzung, lange zwischenspeicherbar ----------
if (isset($_GET['daten'])) {
    $k = is_string($_GET['daten']) ? $_GET['daten'] : '';
    $datei = $k === 'lizenz' ? PCT_DIR . '/LICENSE.txt' : (isset(PCT_KATS[$k]) ? PCT_DIR . '/' . $k . '.json' : '');
    while (ob_get_level() > 0) ob_end_clean();
    header('X-Content-Type-Options: nosniff');
    if ($datei === '' || !is_file($datei)) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); exit('Nicht gefunden.'); }
    $body = (string)file_get_contents($datei);
    $etag = '"' . substr(hash('sha256', $body), 0, 12) . '"';
    header('Content-Type: ' . ($k === 'lizenz' ? 'text/plain' : 'application/json') . '; charset=utf-8');
    header('Content-Security-Policy: default-src \'none\'; sandbox');
    header('ETag: ' . $etag);
    header('Vary: Accept-Encoding');
    header('Cache-Control: public, max-age=' . (($_GET['v'] ?? '') === trim($etag, '"') ? '31536000, immutable' : '3600'));
    if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
    if (str_contains((string)($_SERVER['HTTP_ACCEPT_ENCODING'] ?? ''), 'gzip') && function_exists('gzencode')) { header('Content-Encoding: gzip'); $body = (string)gzencode($body, 6); }
    header('Content-Length: ' . strlen($body));
    echo $body;
    exit;
}

require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/pcbau.php';
auth_require_setup();

$me = current_user();
$uid = $me && empty($me['preview']) ? (int)$me['id'] : 0;   // „Ansicht als Rolle“ sieht und ändert keine echten Setups

// ---------- Änderungen ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $antwort = function (int $code, array $d) { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG); exit; };
    if (!$uid) $antwort(403, ['error' => 'Bitte anmelden – ohne Konto bleibt dein Setup im Browser gespeichert.']);
    if (!same_origin_request()) $antwort(403, ['error' => 'Anfrage abgelehnt – bitte die Seite neu laden und noch einmal versuchen.']);
    $str = fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    $id = (int)$str('id');
    try {
        $extra = [];
        switch ($str('action')) {
            case 'save':   $extra['id'] = pb_speichern($uid, $id, $str('setup')); break;
            case 'rename': pb_umbenennen($uid, $id, $str('name')); break;
            case 'copy':   $extra['id'] = pb_kopieren($uid, $id); break;
            case 'delete': pb_loeschen($uid, $id); break;
            case 'share':  $extra['token'] = pb_teilen($uid, $id); break;
            case 'unshare': pb_teilen_aus($uid, $id); break;
            default: throw new InvalidArgumentException('Unbekannte Aktion.');
        }
        $antwort(200, ['ok' => true] + $extra + ['setups' => pb_liste($uid)]);
    } catch (InvalidArgumentException $e) {
        $antwort(400, ['error' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('pcbau: ' . $e->getMessage());
        $antwort(500, ['error' => 'Interner Fehler – bitte später erneut versuchen.']);
    }
}

function pb_kopf(string $titel, string $extra = ''): void {
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: object-src 'none'; base-uri 'self'; frame-ancestors 'self'");
    echo '<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($titel) . ' · GhostNode</title><meta name="description" content="PC und Arbeitsplatz zusammenstellen und prüfen, ob alles zusammenpasst.">'
        . emoji_favicon() . '<link rel="stylesheet" href="assets/css/hud.css"><link rel="stylesheet" href="assets/css/community.css"><link rel="stylesheet" href="assets/css/pcbau.css">' . $extra . '</head>'
        . '<body class="cm"><main class="wrapper cm-wrap" id="main">';
}
const PB_QUELLE = '<p class="pb-quelle">Enthält Daten aus <a href="https://github.com/buildcores/buildcores-open-db" target="_blank" rel="noopener noreferrer" data-no-i18n>BuildCores OpenDB</a>, verfügbar unter der '
    . '<a href="https://opendatacommons.org/licenses/by/1-0/" target="_blank" rel="noopener noreferrer" data-no-i18n>Open Data Commons Attribution License (ODC-By) v1.0</a> · <a href="pcbau.php?daten=lizenz">Lizenztext</a> · <a href="lizenzen.php">Quellen &amp; Lizenzen</a></p>';

// ---------- Geteiltes Setup ansehen ----------
if (isset($_GET['teilen'])) {
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store');
    $s = pb_geteilt(is_string($_GET['teilen']) ? $_GET['teilen'] : '');
    if (!$s) render_notice_page(404, '🔍', 'Nicht gefunden', 'Diesen Link gibt es nicht (oder nicht mehr).');
    pb_kopf('GhostBuild', '<meta name="robots" content="noindex, nofollow">');
    $zeilen = pb_zeilen($s); $summe = 0; $ohne = 0;
    echo '<section class="pb-card"><h1>GhostBuild</h1><p class="cm-lead">Geteiltes Setup, nur zum Ansehen: <strong data-no-i18n>' . e((string)($s['name'] ?? '')) . '</strong></p>'
        . '<div class="cm-tblwrap"><table class="cm-tbl pb-liste"><thead><tr><th scope="col">Bauteil</th><th scope="col">Teil</th><th scope="col">Menge</th><th scope="col">Preis</th></tr></thead><tbody>';
    foreach ($zeilen as [$kat, $name, $q, $p]) {
        if ($p === null) $ohne++; else $summe += $p * $q;
        echo '<tr><th scope="row">' . e($kat) . '</th><td data-no-i18n>' . e($name) . '</td><td data-no-i18n>' . $q . '</td><td data-no-i18n>' . ($p === null ? '–' : e(pb_euro($p * $q))) . '</td></tr>';
    }
    if (!$zeilen) echo '<tr><td colspan="4">Dieses Setup ist leer.</td></tr>';
    echo '</tbody></table></div><p class="pb-summe"><span>Summe der eingetragenen Preise:</span> <strong data-no-i18n>' . e(pb_euro($summe)) . '</strong></p>'
        . ($ohne ? '<p class="cm-hint">Teile ohne eingetragenen Preis sind nicht mitgezählt.</p>' : '')
        . '<p><a class="btn" href="pcbau.php">Eigenes Setup zusammenstellen</a></p>' . PB_QUELLE . '</section></main></body></html>';
    exit;
}

// ---------- Konfigurator ----------
$index = json_decode((string)@file_get_contents(PCT_DIR . '/index.json'), true);
$kats = [];
foreach (PCT_KATS as $k => [, $name, $mehr, $gruppe]) {
    $kats[$k] = ['name' => $name, 'mehr' => $mehr, 'gruppe' => $gruppe, 'anzahl' => (int)($index['kat'][$k]['anzahl'] ?? 0), 'stempel' => (string)($index['kat'][$k]['stempel'] ?? ''), 'felder' => pb_eigen_felder($k)];
}
$marken = [];
foreach ((array)($index['kat'] ?? []) as $k) foreach ((array)($k['hersteller'] ?? []) as $h => $n) $marken[(string)$h] = ($marken[(string)$h] ?? 0) + (int)$n;
$marken = array_keys(array_filter($marken, fn($n) => $n >= 40));
natcasesort($marken);
$conf = ['kats' => $kats, 'marken' => array_values($marken), 'konto' => $uid > 0, 'max' => PB_MAX_TEILE, 'setups' => $uid ? pb_liste($uid) : []];
$v = fn(string $f) => $f . '?v=' . (int)@filemtime(__DIR__ . '/' . $f);

pb_kopf('GhostBuild', '<script src="' . $v('assets/js/pcbau-check.js') . '" defer></script><script src="' . $v('assets/js/pcbau.js') . '" defer></script>');
?>
<header class="pb-card pb-intro">
    <h1>GhostBuild</h1>
    <p class="cm-lead">PC und Arbeitsplatz zusammenstellen und prüfen, ob alles zusammenpasst. Fehlt eine Angabe, steht dort „unbekannt“ – dann bitte beim Hersteller nachsehen.</p>
    <noscript><p class="pb-fehler">Der Konfigurator braucht JavaScript.</p></noscript>
</header>
<p class="pb-meldung" id="pb-meldung" role="status" aria-live="polite"></p>
<div class="pb-app" id="pb-app">
    <nav class="pb-card pb-teile" aria-labelledby="pb-h-teile">
        <h2 id="pb-h-teile">Bauteile</h2>
        <div id="pb-slots"></div>
    </nav>
    <section class="pb-card pb-wahl" aria-labelledby="pb-h-wahl" id="pb-wahl">
        <div class="pb-kopf">
            <h2 id="pb-h-wahl" tabindex="-1">Auswahl</h2>
            <button type="button" class="btn btn-sm" id="pb-eigen">Eigenes Teil eintragen</button>
        </div>
        <div id="pb-gewaehlt"></div>
        <form class="pb-filter" id="pb-filter" role="search">
            <label class="pb-breit"><span>Suchen</span><input type="search" id="pb-suche" autocomplete="off"></label>
            <label><span>Hersteller</span><select id="pb-hersteller"></select></label>
            <label><span>Farbe</span><select id="pb-farbe"></select></label>
            <label id="pb-extra-l"><span id="pb-extra-n">Filter</span><select id="pb-extra"></select></label>
            <label><span>Sortierung</span><select id="pb-sort"></select></label>
            <label class="pb-check"><input type="checkbox" id="pb-rgb"> <span>Nur mit RGB</span></label>
            <label class="pb-check"><input type="checkbox" id="pb-passend" checked> <span>Nur Passendes zeigen</span></label>
        </form>
        <p class="cm-hint" id="pb-anzahl" role="status" aria-live="polite">Lädt…</p>
        <ul class="pb-treffer" id="pb-treffer"></ul>
        <button type="button" class="btn pb-mehr" id="pb-mehr" hidden>Mehr anzeigen</button>
    </section>
    <section class="pb-card pb-summe-karte" aria-labelledby="pb-h-summe">
        <h2 id="pb-h-summe">Zusammenfassung</h2>
        <label class="pb-feld"><span>Name des Setups</span><input type="text" id="pb-name" maxlength="80"></label>
        <p class="pb-gesamt" id="pb-gesamt"></p>
        <label class="pb-feld"><span>Budget (€)</span><input type="text" inputmode="decimal" id="pb-budget" maxlength="12"></label>
        <p id="pb-budget-hinweis" class="cm-hint"></p>
        <p id="pb-watt"></p>
        <h3>Prüfungen</h3>
        <div id="pb-pruef"></div>
        <h3>Marken-Setup</h3>
        <label class="pb-feld"><span>Bevorzugte Marke</span><select id="pb-marke"><option value="">Keine</option></select></label>
        <button type="button" class="btn btn-sm" id="pb-vorschlag">Setup der Marke vorschlagen</button>
        <h3>Mitnehmen</h3>
        <div class="cm-row">
            <button type="button" class="btn btn-sm" id="pb-druck">Drucken</button>
            <button type="button" class="btn btn-sm" id="pb-text">Als Text</button>
            <button type="button" class="btn btn-sm" id="pb-json">Als JSON</button>
            <button type="button" class="btn btn-sm btn-danger" id="pb-neu">Alles leeren</button>
        </div>
    </section>
</div>
<section class="pb-card pb-konto" aria-labelledby="pb-h-konto">
    <h2 id="pb-h-konto">Meine Setups</h2>
<?php if ($uid): ?>
    <div class="cm-row">
        <button type="button" class="btn" id="pb-speichern">Im Konto speichern</button>
        <button type="button" class="btn btn-sm" id="pb-speichern-neu">Als neues Setup speichern</button>
        <button type="button" class="btn btn-sm" id="pb-vergleich" disabled>Zwei vergleichen</button>
    </div>
    <p class="cm-hint">Zum Vergleichen zwei Setups ankreuzen. Ein Teilen-Link zeigt das Setup samt deinen Preisen – ohne deinen Namen.</p>
    <p class="pb-link" id="pb-link" hidden><label><span>Teilen-Link (wird nur jetzt angezeigt)</span><input type="text" id="pb-link-feld" readonly></label></p>
    <ul class="pb-setups" id="pb-setups"></ul>
<?php else: ?>
    <p class="cm-hint">Dein Setup wird nur in diesem Browser gespeichert. Mit einem Konto kannst du mehrere Setups speichern, vergleichen und teilen.</p>
    <p><a class="btn btn-sm" href="admin.php?next=pcbau.php">Anmelden</a></p>
<?php endif; ?>
</section>
<?= PB_QUELLE ?>
<section class="pb-druckblatt" id="pb-druckblatt" aria-hidden="true"></section>
<dialog class="pb-dialog" id="pb-dialog" aria-labelledby="pb-dialog-h">
    <h2 id="pb-dialog-h">GhostBuild</h2>
    <div id="pb-dialog-inhalt"></div>
</dialog>
<script type="application/json" id="pb-conf"><?= json_encode($conf, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
</main></body></html>
