<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Medien (Besitzerin 2026-12-07): Bilder und GIFs aus offenen Bilder-Quellen – für alle (auch ohne Anmeldung) im SFW-Modus.
 * Mit Recht nsfw.browse + Verified 18+ + Panik aus gibt es zusätzlich den Schalter SFW / NSFW (NSFW = frühere 18+-Galerie,
 * inc/modules/medien_nsfw.php). Tore, Modus und SFW-Prüfung: inc/modules/medien.php – bei JEDER Anfrage neu geprüft.
 *   medien.php                 Startansicht (Modus je Konto, Standard SFW)
 *   medien.php?modus=sfw|nsfw  Modus wechseln (NSFW nur mit allen Toren; beim ersten Mal Altersbestätigung)
 *   medien.php?img=…&s=…[&m=sfw]  Bild-Proxy (signiert; im SFW-Modus nur SFW-Signatur und SFW-Rechner)
 *   POST act=…                 Aktionen (JSON). Gäste: nur „search“ (Herkunft geprüft, Rate-Limit je IP); alles andere braucht Anmeldung + CSRF.
 */
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/medien.php';

auth_require_setup();
$me = current_user();
$G = medien_gate($me);
$uid = $G['uid'];
$guest = $uid === 0;
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');

// ---------------------------------------------------------------- Modus wechseln (Link/Formular ohne Skript)
$askAge = false;
if ($method === 'GET' && isset($_GET['modus']) && !$guest && !isset($_GET['img'])) {
    $want = (string)$_GET['modus'];
    if ($want === 'sfw') medien_mode_set($uid, 'sfw');
    elseif ($want === 'nsfw' && $G['nsfw_ok']) {
        if ($G['age']) medien_mode_set($uid, 'nsfw');
        else $askAge = true;
    }
    $G = medien_gate($me);
}

// ---------------------------------------------------------------- Bild-Proxy
if (isset($_GET['img'])) {
    if (!in_array($method, ['GET', 'HEAD'], true)) { http_response_code(405); exit; }
    if (medien_rate_over('img', $guest)) { http_response_code(429); header('Retry-After: 30'); exit; }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    nsfw_proxy((string)$_GET['img'], (string)($_GET['s'] ?? ''), $G['mode'] !== 'nsfw');   // SFW ⇒ nur SFW-Signatur + SFW-Rechner
    exit;
}

// ---------------------------------------------------------------- Aktionen (JSON)
if ($method === 'POST') {
    $act = (string)($_POST['act'] ?? '');
    $json = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'json') !== false || $act !== 'age_ok';
    $send = function (int $code, array $out) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    };
    if ($guest) {
        if (!same_origin_request()) $send(403, ['error' => 'Anfrage abgelehnt (fremde Herkunft).']);
        if ($act !== 'search') $send(401, ['error' => 'Bitte anmelden – Favoriten und gespeicherte Suchen gibt es mit einem Konto.', 'login' => true]);
    } else guard_post();   // angemeldet + CSRF + eigene Herkunft
    $in = $_POST;
    try {
        if ($act === 'age_ok' || $act === 'mode_set') {
            $want = $act === 'age_ok' ? 'nsfw' : (string)($in['mode'] ?? 'sfw');
            if ($want !== 'nsfw') { medien_mode_set($uid, 'sfw'); $send(200, ['ok' => true, 'mode' => 'sfw']); }
            if (!$G['nsfw_ok']) throw new NsfwError('Unbekannte Aktion.');   // keine Auskunft über einen 18+-Modus
            if (!$G['age']) {
                if (empty($in['confirm'])) throw new NsfwError('Bitte bestätigen.');
                set_setting('nsfw_age_' . $uid, date('c'));
                audit('Medien: Alter bestätigt (18+)');
            }
            medien_mode_set($uid, 'nsfw');
            if (!$json) { header('Location: medien.php', true, 303); exit; }
            $send(200, ['ok' => true, 'mode' => 'nsfw']);
        }
        if ($act === 'search' && medien_rate_over('search', $guest)) $send(429, ['error' => 'Zu viele Suchen – bitte kurz warten.']);
        if ($G['mode'] === 'nsfw') {
            require_once __DIR__ . '/inc/modules/medien_nsfw.php';
            $send(200, medien_nsfw_api($G, $act, $in));
        }
        // ---- SFW-Modus
        $needMember = ['favs', 'fav_toggle', 'saved', 'saved_add', 'saved_delete'];
        if (in_array($act, $needMember, true) && !$G['member']) throw new NsfwError('Dafür fehlt deiner Rolle das Recht „Medien“.');
        session_write_close();
        switch ($act) {
            case 'search':
                $favs = $G['member'] ? array_flip(array_column(medien_sfw_favs($uid), 'key')) : [];
                $send(200, medien_sfw_search($uid, (string)($in['provider'] ?? 'e926'), (string)($in['q'] ?? ''), (string)($in['order'] ?? 'new'), (int)($in['page'] ?? 1), (int)($in['limit'] ?? 40),
                    (string)($in['cursor'] ?? ''), $favs));
            case 'favs':
                $send(200, ['posts' => medien_sfw_filter(medien_sfw_favs($uid), array_flip(array_column(medien_sfw_favs($uid), 'key')))]);
            case 'fav_toggle':
                $p = medien_sfw_post_from_input((string)($in['post'] ?? ''));
                $on = medien_sfw_fav_toggle($uid, $p);
                $send(200, ['fav' => $on, 'msg' => $on ? '⭐ Zu den Favoriten.' : 'Aus den Favoriten entfernt.']);
            case 'saved':
                $send(200, ['items' => medien_sfw_saved($uid)]);
            case 'saved_add':
                $send(200, ['msg' => 'Suche gespeichert.', 'items' => medien_sfw_saved_add($uid, (string)($in['provider'] ?? ''), (string)($in['q'] ?? ''), (string)($in['name'] ?? ''), (string)($in['order'] ?? 'new'))]);
            case 'saved_delete':
                $send(200, ['items' => medien_sfw_saved_delete($uid, (string)($in['id'] ?? ''))]);
            default:
                throw new NsfwError('Unbekannte Aktion.');
        }
    } catch (Throwable $e) {
        $send(400, ['error' => $e instanceof NsfwError ? $e->getMessage() : 'Interner Fehler – bitte später erneut versuchen.']);
    }
}

// ---------------------------------------------------------------- Seite
if (PHP_SAPI !== 'cli' && !headers_sent()) header('Content-Security-Policy: ' . medien_csp($G['mode']));
$switch = medien_switch_html($G);
if ($askAge) { require_once __DIR__ . '/inc/modules/medien_nsfw.php'; medien_age_page($switch); exit; }
if ($G['mode'] === 'nsfw') { require_once __DIR__ . '/inc/modules/medien_nsfw.php'; medien_nsfw_page($G, $switch); exit; }

$sources = medien_sfw_sources($uid);
$saved = $G['member'] ? medien_sfw_saved($uid) : [];
$favCount = $G['member'] ? count(medien_sfw_favs($uid)) : 0;
$index = $guest && ($_SERVER['QUERY_STRING'] ?? '') === '';   // nur die Startansicht für Gäste darf in Suchmaschinen
$data = ['sources' => $sources, 'member' => $G['member'], 'guest' => $guest, 'uid' => $uid, 'saved' => $saved, 'default' => isset($sources['e926']) ? 'e926' : (string)array_key_first($sources)];
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="<?php echo $index ? 'index, follow' : 'noindex, nofollow'; ?>">
    <meta name="referrer" content="no-referrer">
    <meta name="description" content="Bilder und GIFs aus offenen Bilder-Quellen durchsuchen – Furry-Kunst, Anime-Kunst, Wallpaper und Reaktions-GIFs.">
    <title>Medien · GhostNode</title>
    <?php echo emoji_favicon('🖼️'); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <link rel="stylesheet" href="assets/css/community.css">
    <link rel="stylesheet" href="assets/css/medien.css">
</head>
<body class="cm md-body">
<?php auth_corner(); ?>
<main class="wrapper cm-wrap" id="main">
    <div class="cm-grid nx-masonry">
        <section class="cm-card sz-xl md-head" aria-labelledby="mdTitle">
            <div class="md-headrow">
                <div>
                    <div class="cm-eyebrow">Community · Bilder &amp; GIFs</div>
                    <h1 id="mdTitle">🖼️ Medien</h1>
                    <p class="cm-lead">Stöbere in offenen Bilder-Quellen: Furry- und Anime-Kunst, Wallpaper und Reaktions-GIFs. Alles wird vor der Anzeige auf unserem Server geprüft.</p>
                </div>
                <?php echo $switch; ?>
            </div>
            <nav class="md-tabs" id="mdTabs" aria-label="Bereiche">
                <button type="button" data-tab="start" class="on" aria-pressed="true">🏠 Start</button>
                <button type="button" data-tab="search" aria-pressed="false">🔎 Suche</button>
                <?php if ($G['member']): ?>
                <button type="button" data-tab="favs" aria-pressed="false">⭐ Favoriten</button>
                <button type="button" data-tab="saved" aria-pressed="false">📌 Gespeichert</button>
                <?php endif; ?>
            </nav>
        </section>
    </div>

    <div data-pane="start" class="cm-grid nx-masonry">
<?php foreach ($sources as $id => $s): ?>
        <section class="cm-card sz-s md-src">
            <h2><?php echo e($s['icon'] . ' ' . $s['name']); ?></h2>
            <p class="muted small"><?php echo e($s['hint']); ?></p>
            <button type="button" class="btn btn-sm" data-src="<?php echo e($id); ?>">Durchsuchen</button>
        </section>
<?php endforeach; ?>
        <section class="cm-card sz-m">
            <h2>💡 Tipps</h2>
            <ul class="md-list">
                <li>Mehrere Tags mit Leerzeichen trennen, z. B. <code>fox solo</code>; ein Minus schließt aus: <code>-sketch</code>.</li>
                <li>Danbooru erlaubt ohne Konto höchstens zwei Tags je Suche.</li>
                <li>Bei waifu.im und waifu.pics wählst du statt Tags eine Kategorie.</li>
                <li>Pfeiltasten blättern in der Großansicht, Esc schließt sie.</li>
                <li>Bilder laden direkt von der Quelle; klappt das nicht, springt unser Server ein.</li>
            </ul>
        </section>
<?php if ($G['member']): ?>
        <section class="cm-card sz-m">
            <h2>⭐ Deine Favoriten</h2>
            <p class="muted small"><?php echo $favCount ? 'Du hast ' . $favCount . ' Bild' . ($favCount === 1 ? '' : 'er') . ' gemerkt.' : 'Noch keine Favoriten – in der Großansicht „☆ Favorit“ wählen.'; ?></p>
            <button type="button" class="btn btn-sm" data-go="favs">Favoriten öffnen</button>
        </section>
        <section class="cm-card sz-m">
            <h2>📌 Gespeicherte Suchen</h2>
<?php if ($saved): ?>
            <ul class="md-saved">
<?php foreach (array_slice($saved, 0, 8) as $s): ?>
                <li><button type="button" class="btn btn-sm" data-run="<?php echo e($s['id']); ?>"><?php echo e(($sources[$s['provider']]['icon'] ?? '') . ' ' . $s['name']); ?></button></li>
<?php endforeach; ?>
            </ul>
<?php else: ?>
            <p class="muted small">Noch keine gespeicherten Suchen – in der Suche mit 📌 merken.</p>
<?php endif; ?>
        </section>
<?php else: ?>
        <section class="cm-card sz-m">
            <h2>🔑 Mit Konto mehr</h2>
            <p class="muted small"><?php echo $guest ? 'Angemeldet kannst du Bilder als Favoriten merken und Suchen speichern.' : 'Favoriten und gespeicherte Suchen sind für deine Rolle nicht freigegeben.'; ?></p>
            <?php if ($guest): ?><a class="btn btn-sm" href="admin.php?next=medien.php">Anmelden</a><?php endif; ?>
        </section>
<?php endif; ?>
    </div>

    <div data-pane="search" class="cm-grid" hidden>
        <section class="cm-card sz-xl">
            <form id="mdForm" class="md-search" role="search">
                <label class="md-f"><span>Quelle</span><select name="provider" id="mdProv"></select></label>
                <label class="md-f md-q"><span>Tags oder Kategorie</span><input type="search" name="q" id="mdQ" autocomplete="off" maxlength="200" placeholder="z. B. fox solo"></label>
                <label class="md-f"><span>Sortierung</span><select name="order" id="mdOrder"><option value="new">neueste</option><option value="score">beste Bewertung</option><option value="favs">meiste Favoriten</option><option value="random">zufällig</option></select></label>
                <button class="btn btn-gold" type="submit">Suchen</button>
                <?php if ($G['member']): ?><button type="button" class="btn" id="mdSave" aria-label="Suche speichern" title="Suche speichern">📌</button><?php endif; ?>
            </form>
            <p class="muted small" id="mdHint" aria-live="polite"></p>
            <div class="md-cats" id="mdCats" hidden></div>
        </section>
        <section class="cm-card sz-xl" aria-label="Ergebnisse">
            <div id="mdResults" class="md-grid" aria-live="polite"><p class="muted">Wähle eine Quelle und suche – oder einfach „Suchen“ für die neuesten Bilder.</p></div>
            <div class="md-more"><button type="button" class="btn" id="mdMore" hidden>Mehr laden</button></div>
        </section>
    </div>

<?php if ($G['member']): ?>
    <div data-pane="favs" class="cm-grid" hidden>
        <section class="cm-card sz-xl" aria-label="Favoriten"><div id="mdFavs" class="md-grid"></div></section>
    </div>
    <div data-pane="saved" class="cm-grid" hidden>
        <section class="cm-card sz-xl" aria-label="Gespeicherte Suchen"><h2>📌 Gespeicherte Suchen</h2><div id="mdSavedBox"></div></section>
    </div>
<?php endif; ?>

    <div class="md-lb" id="mdLb" hidden role="dialog" aria-modal="true" aria-label="Großansicht">
        <button type="button" class="md-lbx" data-close aria-label="Schließen">&times;</button>
        <button type="button" class="md-nav prev" data-nav="-1" aria-label="Vorheriges">‹</button>
        <button type="button" class="md-nav next" data-nav="1" aria-label="Nächstes">›</button>
        <div class="md-lbmedia" id="mdLbMedia"></div>
        <aside class="md-lbside" id="mdLbSide"></aside>
    </div>
</main>
<script type="application/json" id="mdData"><?php echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
<script src="assets/js/medien.js"></script>
</body>
</html>
