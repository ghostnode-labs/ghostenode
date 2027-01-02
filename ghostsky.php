<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostSky im Browser (Etappe 1: verbinden und lesen). Zugang nur über gsw_may() – alle anderen bekommen genau die Antwort einer Adresse,
 * die es nicht gibt. Aufbau wie GhostMedia: links Leiste, Mitte Inhalt, rechts Leiste. Logik: inc/modules/ghostsky_web.php.
 * <title>GhostSky</title>
 */
require_once __DIR__ . '/inc/core/verdeckt.php';
$echt = verdeckt_als_fehlend();
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
if (!verdeckt_besitzerin()) { require __DIR__ . '/go.php'; exit; }
[$_SERVER, $_GET, $_POST, $_REQUEST] = $echt;
require_once __DIR__ . '/inc/modules/ghostsky_web.php';
require_once __DIR__ . '/inc/modules/ghostsky_write.php';
$me = current_user();
if (!gsw_may($me)) { verdeckt_als_fehlend(); require __DIR__ . '/go.php'; exit; }
auth_require_setup();
$uid = (int)$me['id'];
header('Cache-Control: private, no-store');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // selbst prüfen, bevor guard_post() es täte: dessen Protokolleintrag nennt den Seitennamen (andere mit Protokollrecht sähen ihn)
    if (!same_origin_request()) { http_response_code(403); exit('Anfrage abgelehnt (fremde Herkunft oder abgelaufenes Formular) – bitte die Seite neu laden.'); }
    guard_post();   // angemeldet + CSRF + eigene Herkunft
    $act = (string)($_POST['act'] ?? '');
    // Verwaltung: gewöhnliche Formulare, danach zurück
    if (in_array($act, ['connect', 'disconnect', 'switch', 'adult'], true)) {
        $back = 'ghostsky.php';
        try {
            if ($act === 'connect') {
                $bind = bin2hex(random_bytes(24));
                $_SESSION['gsw_bind'] = $bind;
                $handle = is_string($_POST['handle'] ?? null) ? $_POST['handle'] : '';
                $mode = (string)($_POST['mode'] ?? 'lesen');
                $generic = $mode === 'allgemein';
                $write = $mode === 'schreiben' || ($generic && !empty($_POST['write']));
                $mit = !empty($_POST['mit']) || atpc_mit_of($uid, $handle);   // einmal erlaubt, bleibt beim neuen Anmelden
                $ord = !empty($_POST['ord']) || atpc_mit_of($uid, $handle, 'ord');
                if (!$write) atpc_write_off($uid, $handle);
                if ($write && gsw_write_blocked()) throw new AtpcError('Gerade ist das Schreiben gesperrt (Not-Aus oder Wartung).');
                $_SESSION['gsw_try'] = ['handle' => mb_substr($handle, 0, 253), 'write' => $write, 'generic' => $generic, 'mit' => $mit, 'ord' => $ord];
                unset($_SESSION['gsw_offer']);
                $url = atpc_start($uid, $handle, $bind, $write, $generic, $mit, $ord);
                $back = $url;
            } elseif ($act === 'disconnect') {
                $ok = atpc_disconnect($uid, (int)($_POST['account'] ?? 0));
                gsw_log($me);
                $_SESSION['gsw_flash'] = $ok ? ['ok', 'Verbindung getrennt.'] : ['fehler', 'Hier getrennt, vom Server aber nicht bestätigt – bitte dort in den Einstellungen prüfen.'];
            } elseif ($act === 'switch') {
                foreach (atpc_accounts($uid) as $a) if ($a['id'] === (int)($_POST['account'] ?? 0)) set_setting('gsw_acc_' . $uid, (string)$a['id']);
            } else {
                if (!gsw_adult_open($me)) throw new AtpcError('Unbekannte Aktion.');
                set_setting('gsw_adult_' . $uid, empty($_POST['on']) ? '0' : '1');
                gsw_log($me);
            }
        } catch (AtpError $e) {
            $_SESSION['gsw_flash'] = ['fehler', $e->getMessage()];
            if ($e instanceof AtpcError && $e->why === 'fine' && !empty($_SESSION['gsw_try'])) $_SESSION['gsw_offer'] = $_SESSION['gsw_try'];
        }
        catch (Throwable $e) { error_log('ghostsky: ' . $act . ' ' . get_class($e)); $_SESSION['gsw_flash'] = ['fehler', 'Interner Fehler – bitte später erneut versuchen.']; }
        header('Location: ' . $back, true, 303);
        exit;
    }
    // Lesen (JSON)
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    $in = array_filter($_POST, 'is_string');
    echo json_encode(gsw_write_api($me, $act, $in, $_FILES) ?? gsw_api($me, $act, $in), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (isset($_GET['datei'])) { gsw_datei($_GET['datei']); exit; }   // Stil und Skript nur hinter der Zugangsprüfung

$flash = $_SESSION['gsw_flash'] ?? null;
$offer = $_SESSION['gsw_offer'] ?? null;
unset($_SESSION['gsw_flash'], $_SESSION['gsw_offer']);
$accounts = atpc_accounts($uid);
$acc = gsw_account($uid);
$cur = null;
foreach ($accounts as $a) if ($a['id'] === $acc) $cur = $a;
$ctx = null; $composer = '';
if ($cur !== null && $cur['state'] === 'ok') {
    try {
        $ctx = gsw_ctx($me, $acc);
        if ($ctx['write'] && !gsw_write_blocked()) $composer = gsw_composer_html($ctx);
    } catch (Throwable $e) { error_log('ghostsky (seite): ' . get_class($e)); }
}
$canWrite = $composer !== '';
if (!headers_sent() && $cur !== null)
    header('Content-Security-Policy: ' . WEBSEC_CSP_BASE . "; img-src 'self' data: blob: https://cdn.bsky.app https://video.bsky.app; media-src 'self' blob: https://video.bsky.app https://video.cdn.bsky.app; "
        . "connect-src 'self' https://video.bsky.app https://video.cdn.bsky.app; worker-src 'self' blob:");

$connectForm = function (string $id): string {
    return '<form method="post" action="ghostsky.php" class="gsw-connect">' . csrf_field() . '<input type="hidden" name="act" value="connect">'
        . '<label class="gsw-f" for="' . $id . '"><span>Dein Handle</span><input type="text" id="' . $id . '" name="handle" required maxlength="253" placeholder="name.bsky.social" autocomplete="username" autocapitalize="off" spellcheck="false"></label>'
        . '<button type="submit" class="btn btn-gold">Mit Bluesky verbinden</button></form>';
};
$nav = ['home' => ['Start', 'haus'], 'search' => ['Suche', 'suchen'], 'trends' => ['Trends', 'trend'], 'notifications' => ['Mitteilungen', 'glocke'],
    'bookmarks' => ['Lesezeichen', 'lesezeichen'], 'lists' => ['Listen', 'liste'], 'feeds' => ['Feeds', 'gitter'], 'order' => ['Stumm & blockiert', 'auge-zu'], 'me' => ['Mein Profil', 'person']] + ($canWrite ? ['drafts' => ['Entwürfe', 'datei']] : []);
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="same-origin">
    <title>GhostSky · GhostNode</title>
    <?php echo emoji_favicon('ghostsky'); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <link rel="stylesheet" href="assets/css/community.css">
    <link rel="stylesheet" href="assets/css/hubside.css">
    <link rel="stylesheet" href="ghostsky.php?datei=stil&amp;v=<?php echo gsw_datei_stand('stil'); ?>">
</head>
<body class="cm hs-page gsw-page">
<?php auth_corner(); ?>
<div class="wrapper cm-wrap hs-wrap">
<div class="hs-shell gsw-shell">
    <aside class="hs-side gsw-left" aria-label="Bereiche">
        <button type="button" class="hs-side-toggle" data-side="left" aria-expanded="false" aria-controls="gswLeft"><b>Bereiche</b></button>
        <nav class="hs-tabs" id="gswLeft" aria-label="Bereiche">
<?php if ($canWrite): ?>            <button type="button" class="gsw-new" id="gswNew"><?php echo gn_ui('plus'); ?> <b>Neuer Beitrag</b></button>
<?php endif; ?>
<?php foreach ($nav as $k => [$name, $icon]): ?>
            <button type="button" data-go="<?php echo $k; ?>"<?php echo $cur === null ? ' disabled' : ''; ?>><?php echo gn_ui($icon); ?> <b><?php echo e($name); ?></b></button>
<?php endforeach; ?>
        </nav>
    </aside>
    <main class="hs-main" id="main">
        <div class="cm-grid nx-masonry">
            <section class="cm-card sz-xl gsw-head">
                <h1><?php echo gn_img('ghostsky', 32); ?> GhostSky</h1>
                <p class="cm-lead"><?php echo $canWrite ? 'Dein Bluesky-Konto im Browser – lesen und schreiben.' : 'Dein Bluesky-Konto im Browser – nur lesen.'; ?></p>
<?php if ($flash): ?><p class="gsw-flash <?php echo $flash[0] === 'ok' ? 'ok' : 'err'; ?>" role="status"><?php echo gn_ui($flash[0] === 'ok' ? 'ok' : 'fehler'); ?> <span><?php echo e($flash[1]); ?></span></p><?php endif; ?>
            </section>
<?php if ($offer): ?>
            <section class="cm-card sz-xl" aria-labelledby="gswOffer">
                <h2 id="gswOffer">Mit allgemeinen Rechten verbinden</h2>
                <p>Der Server hat die feinen Rechte nicht erteilt. Mit allgemeinen Rechten erlaubt Bluesky GhostNode mehr, als nötig ist – damit sind auch „Mitteilungen“ sowie „Profil und Ordnung“ erlaubt (samt Listen, Sperrlisten, Starterpaketen, Label-Diensten und Live-Status). GhostNode benutzt trotzdem nur die feste Liste seiner Aufrufe, nie Direktnachrichten.</p>
                <form method="post" action="ghostsky.php"><?php echo csrf_field(); ?><input type="hidden" name="act" value="connect"><input type="hidden" name="mode" value="allgemein">
                    <input type="hidden" name="handle" value="<?php echo e($offer['handle']); ?>"><input type="hidden" name="write" value="<?php echo $offer['write'] ? '1' : ''; ?>"><input type="hidden" name="mit" value="<?php echo empty($offer['mit']) ? '' : '1'; ?>"><input type="hidden" name="ord" value="<?php echo empty($offer['ord']) ? '' : '1'; ?>">
                    <button type="submit" class="btn">Mit allgemeinen Rechten verbinden</button></form>
            </section>
<?php endif; ?>
<?php if ($cur === null || $cur['state'] !== 'ok'): ?>
            <section class="cm-card sz-xl" aria-labelledby="gswConn">
<?php if ($cur === null): ?>
                <h2 id="gswConn">Konto verbinden</h2>
                <p>Du meldest dich direkt beim Server deines Kontos an (offizielles OAuth). GhostNode bekommt nie dein Passwort und kein App-Passwort.</p>
                <p class="muted small">Zuerst darf die Verbindung nur lesen: Feeds, Beiträge, Profile, Suche, Listen, Lesezeichen und Mitteilungen. Schreiben erlaubst du danach je Konto. Keine Direktnachrichten.</p>
<?php else: ?>
                <h2 id="gswConn">Verbindung abgelaufen</h2>
                <p><span>Bitte neu verbinden:</span> <b data-no-i18n>@<?php echo e($cur['handle'] ?: $cur['did']); ?></b></p>
<?php endif; echo $connectForm('gswHandle'); ?>
            </section>
<?php else: ?>
            <section class="cm-card sz-xl" aria-live="polite" data-konto="<?php echo $acc; ?>">
                <div id="gswHead"></div>
                <div id="gswList" class="gsw-list" aria-busy="false"></div>
                <p id="gswMsg" class="gsw-note" role="status" hidden></p>
                <p class="gsw-more"><button type="button" class="btn" id="gswMore" hidden>Mehr laden</button></p>
                <noscript><p class="gsw-note">Dafür braucht die Seite JavaScript.</p></noscript>
            </section>
<?php endif; ?>
        </div>
    </main>
    <aside class="hs-side gsw-right" aria-label="Konten und Einstellungen">
        <button type="button" class="hs-side-toggle" data-side="right" aria-expanded="false" aria-controls="gswRight"><b>Konten und Einstellungen</b></button>
        <div class="gsw-panel" id="gswRight">
<?php if ($accounts): ?>
            <h2>Konten</h2>
<?php foreach ($accounts as $a): ?>
            <div class="gsw-acc">
                <form method="post" action="ghostsky.php"><?php echo csrf_field(); ?><input type="hidden" name="act" value="switch"><input type="hidden" name="account" value="<?php echo $a['id']; ?>">
                    <button type="submit" class="btn btn-sm<?php echo $a['id'] === $acc ? ' on' : ''; ?>"<?php echo $a['id'] === $acc ? ' aria-current="true"' : ''; ?>><span data-no-i18n>@<?php echo e($a['handle'] ?: $a['did']); ?></span></button></form>
<?php if ($a['state'] !== 'ok'): ?><span class="gsw-tag">abgelaufen</span><?php else: $m = atpc_mode($uid, $a['id']); ?>
                <p class="gsw-note"><?php echo $m['write'] ? ($m['generic'] ? 'Schreiben erlaubt (allgemeine Rechte)' : 'Schreiben erlaubt') : ($m['generic'] ? 'Nur lesen (allgemeine Rechte)' : 'Nur lesen'); ?></p>
                <form method="post" action="ghostsky.php"><?php echo csrf_field(); ?><input type="hidden" name="act" value="connect"><input type="hidden" name="handle" value="<?php echo e($a['handle'] ?: $a['did']); ?>">
                    <input type="hidden" name="mode" value="<?php echo $m['write'] ? 'lesen' : 'schreiben'; ?>"><button type="submit" class="btn btn-sm"><?php echo $m['write'] ? 'Nur lesen' : 'Schreiben erlauben'; ?></button></form>
<?php endif; ?>
                <form method="post" action="ghostsky.php" data-confirm="Verbindung wirklich trennen?"><?php echo csrf_field(); ?><input type="hidden" name="act" value="disconnect"><input type="hidden" name="account" value="<?php echo $a['id']; ?>">
                    <button type="submit" class="btn btn-sm">Verbindung trennen</button></form>
            </div>
<?php endforeach; ?>
<?php if (count($accounts) < ATPC_MAX_ACCOUNTS && $cur !== null && $cur['state'] === 'ok'): ?>
            <details><summary>Weiteres Konto verbinden</summary><?php echo $connectForm('gswHandle2'); ?></details>
<?php endif; endif; ?>
<?php if (gsw_adult_open($me)): $on = gsw_adult_on($me); ?>
            <h2>18+-Beiträge</h2>
            <form method="post" action="ghostsky.php"><?php echo csrf_field(); ?><input type="hidden" name="act" value="adult"><input type="hidden" name="on" value="<?php echo $on ? '' : '1'; ?>">
                <button type="submit" class="btn btn-sm" aria-pressed="<?php echo $on ? 'true' : 'false'; ?>"><?php echo $on ? '18+ ausschalten' : '18+ einschalten'; ?></button></form>
            <p class="muted small"><?php echo $on ? 'An: 18+-Beiträge werden gezeigt, der Schutzfilter für Minderjährige läuft immer.' : 'Aus: 18+-Beiträge werden weggelassen und nur gezählt.'; ?></p>
<?php endif; ?>
            <p class="muted small"><a href="datenschutz.php">Datenschutz</a></p>
        </div>
    </aside>
</div>
<?php echo $composer; if ($canWrite) echo gsp_dialogs_html($ctx); ?>
<div class="gsw-lb" id="gswLb" hidden role="dialog" aria-modal="true" aria-label="Großansicht">
    <button type="button" class="gsw-lbx" aria-label="Schließen"><?php echo gn_ui('kreuz'); ?></button>
    <figure><img id="gswLbImg" alt=""><figcaption id="gswLbAlt" data-no-i18n></figcaption></figure>
</div>
</div>
<?php echo gsw_dict_html(); ?>
<script src="assets/vendor/hls.js-1.7.4/hls.min.js"></script>
<script src="ghostsky.php?datei=skript&amp;v=<?php echo gsw_datei_stand('skript'); ?>"></script>
<?php if ($canWrite): ?><script src="ghostsky.php?datei=schreiben&amp;v=<?php echo gsw_datei_stand('schreiben'); ?>"></script>
<script src="ghostsky.php?datei=ordnung&amp;v=<?php echo gsw_datei_stand('ordnung'); ?>"></script>
<?php endif; ?>
</body>
</html>
