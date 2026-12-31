<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLabels – freiwillige Abzeichen für das eigene Bluesky-Konto (Logik: inc/modules/ghostlabels.php).
 * Anmeldung per AT-Protokoll-OAuth, ohne GhostID; danach 30 Minuten eigene Sitzung. Kein JavaScript nötig.
 * Im Wartungsmodus gehen (ohne Admin-Zugang) nur Anmelden, Abwählen, Ablehnen, „Alles entfernen“ und Abmelden – ein Widerruf muss immer möglich sein.
 * <title>GhostLabels</title>
 */
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/ghostlabels.php';
$conf = lbl_conf();
auth_require_setup($conf !== null);   // nicht eingerichtet: im Wartungsmodus wie jede andere Seite gesperrt
$maint = $conf && site_settings()['maintenance'] && !can('admin.access');
require_once __DIR__ . '/inc/core/uiicons.php';

header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');   // nicht no-referrer: Chromium schickt sonst bei Formularen „Origin: null“ → abgelehnt; nach außen geht weiterhin nichts
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
$h = fn($v) => e((string)$v);
$go = function (string $to = 'labels.php'): void { header('Location: ' . $to, true, 303); exit; };
$flash = function (string $type, string $msg): void { $_SESSION['labels_flash'] = [$type, $msg]; };

// client_id und Rücksprung gehören zur Haupt-Adresse – nur dort passt auch das Sitzungs-Cookie
if ($conf && $method === 'GET') {
    $want = (string)parse_url(lbl_site(), PHP_URL_HOST);
    $have = preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($want !== 'localhost' && $have !== '' && $have !== $want) { header('Location: ' . lbl_site() . '/labels.php', true, 302); exit; }
}

$me = current_user();
if (auth_has_cookie()) auth_session();
$who = null;   // Bluesky-Nachweis dieser Sitzung
if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['labels'])) {
    if ((int)($_SESSION['labels']['until'] ?? 0) > time()) $who = $_SESSION['labels'];
    else unset($_SESSION['labels']);
}

// Rückkehr vom Anmeldeserver
if ($conf && $method === 'GET' && isset($_GET['cb'])) {
    auth_session();
    try {
        $r = lbl_login_finish($_GET, (string)($_SESSION['labels_flow'] ?? ''));
        session_regenerate_id(true);   // neue Sitzungs-ID nach der Anmeldung
        if (!empty($_SESSION['auth']['remember'])) {   // „angemeldet bleiben“ der GhostID: Cookie behält sein Ablaufdatum (wie auth_start_session)
            $p = session_get_cookie_params();
            setcookie(session_name(), session_id(), ['expires' => time() + AUTH_REMEMBER, 'path' => $p['path'], 'httponly' => true, 'samesite' => 'Lax', 'secure' => $p['secure']]);
        }
        $_SESSION['labels'] = ['did' => $r['did'], 'handle' => $r['handle'], 'until' => time() + LBL_SESSION];
        unset($_SESSION['labels_flow']);
        lbl_nachtragen($r['did']);   // nach einem Datenbank-Rückspiel: alles Veröffentlichte muss sichtbar und abwählbar sein
        $flash('ok', 'Angemeldet. Die Sitzung gilt 30 Minuten.');
    } catch (AtpError | LblError $e) { $flash('err', $e->getMessage()); }
    catch (CryptoUnavailable $e) { $flash('err', 'Die Anmeldung ist gerade nicht möglich.'); }
    $go();
}

if ($conf && $method === 'POST') {
    if (!same_origin_request()) { http_response_code(403); exit('Anfrage abgelehnt (fremde Herkunft oder abgelaufenes Formular) – bitte die Seite neu laden und noch einmal versuchen.'); }
    auth_session();
    $str = fn(string $k) => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
    $act = $str('action');
    try {
        if ($act === 'login') {
            $bin = @inet_pton(client_ip());   // IPv6 je /64 – sonst ließe sich die Bremse durch Adresswechsel umgehen
            $ip = substr(hash_hmac('sha256', $bin !== false && strlen($bin) === 16 ? substr($bin, 0, 8) : client_ip(), crypto_key('labels')), 0, 32);
            if (!lbl_rate('login:' . $ip, 10, 600) || !lbl_rate('login:*', 300, 600)) throw new LblError('Zu viele Anmeldeversuche. Bitte in ein paar Minuten noch einmal.');
            if (empty($_SESSION['labels_flow'])) $_SESSION['labels_flow'] = bin2hex(random_bytes(32));
            $flow = $_SESSION['labels_flow'];
            session_write_close();   // die Abrufe können dauern
            try { $url = lbl_login_start($str('handle'), $flow); }
            catch (Throwable $e) { auth_session(); throw $e; }
            header('Location: ' . $url, true, 303);
            exit;
        }
        if ($maint && !in_array($act, ['off', 'decline', 'delete', 'logout'], true)) throw new LblError('Wartungsmodus: Gerade gehen nur Abwählen und „Alles entfernen“.');
        if (!$who) throw new LblError('Deine Sitzung ist abgelaufen. Bitte neu anmelden.');
        $did = $who['did']; $val = $str('val'); $consent = $str('consent') === '1';
        if ($act === 'on') { lbl_enable($did, $val, $consent); $flash('ok', 'Gespeichert. Das Abzeichen erscheint meist innerhalb weniger Minuten.'); }
        elseif ($act === 'accept') { lbl_accept($did, $val, $consent); $flash('ok', 'Einladung angenommen. Das Abzeichen erscheint meist innerhalb weniger Minuten.'); }
        elseif ($act === 'off') { lbl_off($did, $val, 'self', 'aus'); $flash('ok', 'Abgewählt. Die Rücknahme wird meist innerhalb weniger Minuten sichtbar.'); }
        elseif ($act === 'decline') { lbl_off($did, $val, 'self', 'abgelehnt'); $flash('ok', 'Einladung abgelehnt.'); }
        elseif ($act === 'delete') {
            if ($str('sure') !== '1') throw new LblError('Bitte zuerst das Häkchen zur Bestätigung setzen.');
            lbl_forget($did); $flash('ok', 'Alle Abzeichen wurden abgewählt und deine Daten gelöscht.');
        }
        elseif ($act === 'link' && $me && empty($me['preview'])) { lbl_link($did, (int)$me['id']); $flash('ok', 'Mit deiner GhostID verknüpft.'); }
        elseif ($act === 'unlink') { lbl_unlink($did); $flash('ok', 'Verknüpfung gelöst.'); }
        elseif ($act === 'logout') { unset($_SESSION['labels'], $_SESSION['labels_flow']); $flash('ok', 'Abgemeldet.'); }
        else throw new LblError('Unbekannte Aktion.');
    } catch (AtpError | LblError $e) { $flash('err', $e->getMessage()); }
    catch (CryptoUnavailable $e) { $flash('err', 'Die Anmeldung ist gerade nicht möglich.'); }
    $go();
}

// Auskunft als Datei
if ($conf && $who && !$maint && isset($_GET['export'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="ghostlabels.json"');
    echo json_encode(lbl_export($who['did']), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$msg = null;
if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['labels_flash'])) { $msg = $_SESSION['labels_flash']; unset($_SESSION['labels_flash']); }
$did = $who['did'] ?? '';
$handle = $who ? ($who['handle'] !== '' ? '@' . $who['handle'] : $who['did']) : '';
$defs = $conf ? lbl_defs() : [];
$badges = $who ? lbl_badges($did) : [];
$invites = $who ? lbl_invites($did) : [];
foreach ($badges as $val => $r) if ($r['state'] === 'on' && !isset($defs[$val])) $defs[$val] = ['val' => $val, 'art' => '', 'zustand' => 'stillgelegt', 'name_de' => $val, 'text_de' => '', 'eigen' => true];   // Definition verloren: trotzdem abwählbar
$paused = $conf && lbl_paused();
$blocked = $who && lbl_blocked($did);
$linked = $who ? lbl_linked_uid($did) : 0;
$link = $me && empty($me['preview']) && !$maint;   // Karte „GhostID“
$css = (int)@filemtime(__DIR__ . '/assets/css/labels.css');

/** Formular mit einer Aktion */
$form = fn(string $act, string $val, string $inner) => '<form method="post" action="labels.php" class="lb-form"><input type="hidden" name="action" value="' . $act . '">'
    . ($val !== '' ? '<input type="hidden" name="val" value="' . $h($val) . '">' : '') . $inner . '</form>';
$consentBox = fn(string $val) => '<label class="lb-check"><input type="checkbox" name="consent" value="1" required><span><span>Ich bin mindestens 16 und willige ausdrücklich ein, dass dieses Abzeichen für mein Konto veröffentlicht wird:</span> <b data-no-i18n>„'
    . $h($defs[$val]['name_de']) . '“ · ' . $h($handle) . '</b></span></label>';
$text = fn(array $d) => '<h2' . ($d['eigen'] ? ' data-no-i18n' : '') . '>' . $h($d['name_de']) . '</h2><p class="lb-note"' . ($d['eigen'] ? ' data-no-i18n' : '') . '>' . $h($d['text_de']) . '</p>';
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>GhostLabels</title>
<meta name="description" content="Freiwillige Abzeichen für dein Bluesky-Konto.">
<?php echo emoji_favicon('ghostlabels'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/labels.css?v=<?php echo $css; ?>">
</head><body class="lb">
<main class="lb-wrap" id="main">
<div class="lb-head">
    <h1>GhostLabels</h1>
    <p class="lb-note">Freiwillige, rein informative Abzeichen für dein Bluesky-Konto. Sie blenden nie Beiträge aus.</p>
</div>
<?php if ($msg): ?><p class="lb-msg<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo $h($msg[1]); ?></p><?php endif; ?>
<?php if (!$conf): ?>
<div class="lb-grid"><section class="lb-card sz-xl"><h2>Noch nicht eingerichtet</h2><p>GhostLabels ist auf diesem Server noch nicht eingerichtet.</p></section></div>
<?php else: ?>
<?php if ($maint): ?><p class="lb-msg" role="status">Wartungsmodus: Gerade gehen nur Abwählen und „Alles entfernen“.</p>
<?php elseif ($paused): ?><p class="lb-msg" role="status">Gerade werden keine neuen Abzeichen vergeben. Abwählen geht weiterhin.</p><?php endif; ?>
<?php if (!$who): ?>
<div class="lb-grid">
    <section class="lb-card sz-m">
        <h2>Mit Bluesky anmelden</h2>
        <p class="lb-note">Du meldest dich bei deinem Bluesky-Anbieter an. Wir erfahren nur, dass das Konto dir gehört – kein Passwort, kein Zugriff auf Beiträge.</p>
        <?php echo $form('login', '', '<label for="lb-handle">Dein Handle</label><input id="lb-handle" type="text" name="handle" required maxlength="253" autocomplete="username" autocapitalize="none" spellcheck="false" placeholder="name.bsky.social" data-no-i18n><button type="submit" class="btn btn-gold">Anmelden</button>'); ?>
    </section>
    <section class="lb-card sz-m">
        <h2>So geht's</h2>
        <ol>
            <li>Anmelden und das Abzeichen wählen.</li>
            <li>Den Labeler in Bluesky öffnen und abonnieren. Sichtbar sind Abzeichen nur für Leute, die ihn abonnieren.</li>
            <li>Abwählen geht jederzeit.</li>
        </ol>
        <p><a href="https://bsky.app/profile/<?php echo $h($conf['did']); ?>" rel="noopener noreferrer" target="_blank" data-no-i18n>@<?php echo $h($conf['host']); ?></a></p>
    </section>
</div>
<?php else: ?>
<div class="lb-grid">
    <section class="lb-card sz-xl">
        <div class="lb-row"><p><span>Angemeldet als</span> <b data-no-i18n><?php echo $h($handle); ?></b></p>
            <?php echo $form('logout', '', '<button type="submit" class="btn">Abmelden</button>'); ?></div>
    </section>
<?php if (!$maint): ?>
    <section class="lb-card sz-xl">
        <h2>Bevor du zustimmst</h2>
        <p>Ein Abzeichen ist <b>weltweit öffentlich</b>. Jede Person und jeder Dienst kann abrufen, dass dein Konto es hat – auch als Teil einer Gesamtliste, und auch ohne Bluesky-Konto. Daraus können andere Schlüsse über dich ziehen. Du kannst es jederzeit abwählen; dann wird es in Bluesky entfernt. Kopien, die andere schon gespeichert haben, können wir nicht zurückholen, und in unserem Verzeichnis bleibt der Vermerk, dass es zurückgezogen wurde. Dabei gehen Daten in die USA (Bluesky) und an andere Stellen im Netzwerk.</p>
        <p class="lb-note"><span>Sichtbar ist es in Bluesky nur für Leute, die diesen Labeler abonnieren:</span> <a href="https://bsky.app/profile/<?php echo $h($conf['did']); ?>" rel="noopener noreferrer" target="_blank" data-no-i18n>@<?php echo $h($conf['host']); ?></a></p>
    </section>
<?php endif; ?>
<?php foreach ($invites as $val => $r): if (!isset($defs[$val])) continue; $d = $defs[$val]; ?>
    <section class="lb-card sz-m lb-invite">
        <p class="lb-state">Einladung für dich</p>
        <?php echo $text($d); ?>
        <p class="lb-note"><span>Gültig bis</span> <span data-no-i18n><?php echo date('d.m.Y', (int)$r['invite_expires']); ?></span></p>
        <?php if (!$paused && !$blocked && $d['zustand'] === 'aktiv') echo $form('accept', $val, $consentBox($val) . '<button type="submit" class="btn btn-gold">Annehmen</button>'); ?>
        <?php echo $form('decline', $val, '<button type="submit" class="btn">Ablehnen</button>'); ?>
    </section>
<?php endforeach; ?>
<?php
    $show = array_filter($defs, fn($d, $val) => ($badges[$val]['state'] ?? 'off') === 'on' || ($d['art'] === 'selbst' && $d['zustand'] === 'aktiv' && !$blocked && !$maint), ARRAY_FILTER_USE_BOTH);
    $rest = (2 * count(array_intersect_key($invites, $defs)) + count($show)) % 4;   // 4er-Raster: die letzte Karte füllt die Zeile
    foreach ($show as $val => $d):
    $state = $badges[$val]['state'] ?? 'off'; ?>
    <section class="lb-card <?php echo $rest && $val === array_key_last($show) ? ['', 'sz-xl', 'sz-l', 'sz-m'][$rest] : 'sz-s'; ?>">
        <p class="lb-state<?php echo $state === 'on' ? ' on' : ''; ?>"><?php echo $state === 'on' ? gn_ui('haken') . ' <span>Angezeigt</span>' : '<span>Nicht angezeigt</span>'; ?></p>
        <?php echo $text($d); ?>
        <?php if ($state === 'on') echo $form('off', $val, '<button type="submit" class="btn">Abwählen</button>');
        elseif (!$paused) echo $form('on', $val, $consentBox($val) . '<button type="submit" class="btn">Anzeigen</button>'); ?>
    </section>
<?php endforeach; ?>
<?php if ($blocked): ?><section class="lb-card sz-xl"><p>Für dieses Konto werden keine neuen Abzeichen vergeben.</p></section><?php endif; ?>
    <section class="lb-card <?php echo $link ? 'sz-m' : 'sz-xl'; ?>">
        <h2>Deine Daten</h2>
        <?php if (!$maint): ?><p><a class="btn" href="labels.php?export=1">Als Datei herunterladen</a></p><?php endif; ?>
        <?php echo $form('delete', '', '<label class="lb-check"><input type="checkbox" name="sure" value="1" required><span>Ja, alle Abzeichen abwählen und meine Daten löschen.</span></label><button type="submit" class="btn btn-danger">Alles entfernen</button>'); ?>
        <p class="lb-note">Übrig bleibt nur der Vermerk „zurückgezogen“, damit die Rücknahme ankommt.</p>
        <?php if ($blocked): ?><p class="lb-note">Die Sperre für neue Abzeichen bleibt bestehen.</p><?php endif; ?>
    </section>
<?php if ($link): ?>
    <section class="lb-card sz-m">
        <h2>GhostID</h2>
        <?php if ($linked === (int)$me['id']): ?>
            <p>Dieses Bluesky-Konto ist mit deiner GhostID verknüpft.</p>
            <?php echo $form('unlink', '', '<button type="submit" class="btn">Verknüpfung lösen</button>'); ?>
        <?php else: ?>
            <p class="lb-note">Freiwillig: Verknüpft erscheinen die Angaben auch in deinem Datenexport und werden mit deinem GhostNode-Konto gelöscht.</p>
            <?php echo $form('link', '', '<button type="submit" class="btn">Mit meiner GhostID verknüpfen</button>'); ?>
        <?php endif; ?>
    </section>
<?php endif; ?>
</div>
<?php endif; ?>
<div class="lb-grid">
    <section class="lb-card sz-xl lb-us">
        <p><b>US-Anbieter:</b> <span>Bluesky ist ein US-Unternehmen (CLOUD Act). Die Anmeldung und angezeigte Abzeichen laufen über Bluesky bzw. deinen Anbieter im Netzwerk. Alles ist freiwillig.</span> <a href="datenschutz.php#ghostlabels">Datenschutz</a></p>
    </section>
</div>
<?php endif; ?>
</main>
</body></html>
