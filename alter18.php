<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 🔞 18+ verifizieren – per Ausweis-Kopie mit persönlicher Prüfung durch die Besitzerin oder einen RootAdmin (Rückfall-Weg neben VRChat).
 * <title>18+ verifizieren</title>
 *   alter18.php            Erklärung, Einwilligung, Schwärzen im Browser (assets/js/alter18.js), Hochladen, Stand der eigenen Anfrage
 *   POST action=submit     Bild (nur das im Browser bearbeitete Canvas-Bild) + consent/own/canvas → verschlüsselt gespeichert
 *   POST action=withdraw   eigene offene Anfrage zurückziehen → Bild sofort gelöscht
 *   POST action=vc_task    (JSON) 🎥 Video (PFLICHT seit 2026-12-13): zufällige Aufgabe für die Aufnahme (inc/modules/videocheck.php); die
 *                          Einzelbilder kommen mit action=submit (vc=1, vc_consent, vc_task, vc_frames) und werden danach lokal ausgewertet.
 *                          Ohne Video nimmt der Server nichts an; ohne Auswerte-Dienst ist der Ausweis-Weg geschlossen (IDC_CLOSED).
 *   ?vorschau=1|vrchat|zu  nur Besitzerin und RootAdmins (nx_age_is_owner): Formular-Vorschau – alles sichtbar, Hochladen/Video-Senden abgeschaltet,
 *                          auch ohne verbundenes VRChat-Konto; „vrchat“/„zu“ zeigen die Karte ohne VRChat bzw. bei geschlossenem Weg.
 * Aufbau (4-Spalten-Raster): Kopf (XL) · darunter .a18-split (XL, innen 4 Spalten): links sz-m die EINE Hauptaktion (Formular bzw.
 * „VRChat verbinden“ / Stand), rechts sz-m die Info-Karten. Beide Spalten sind immer gleich hoch (Grid stretch, letzte Karte jeder Spalte
 * wächst mit) – keine Lücke, auch wenn das Formular beim Schwärzen oder mit Kamera wächst. Schmal/Handy: Hauptaktion zuerst, darunter Info.
 * Nur angemeldet, mit verbundenem VRChat-Konto, nie während Not-Aus (Panik). Logik und Regeln: inc/modules/idcheck.php.
 * Prüfung: Zentrale → 🪪 Ausweis-Prüfung (Besitzerin und RootAdmins; Anfragen mit älterer Einwilligung nur die Besitzerin).
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/idcheck.php';
require_once __DIR__ . '/inc/modules/videocheck.php';

$me = current_user();
$uid = $me ? (int)$me['id'] : 0;
if (!$uid) { header('Location: admin.php?next=' . urlencode('alter18.php')); exit; }
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$ajax = $isPost && str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');   // nicht no-referrer: Chromium schickt sonst bei Formularen „Origin: null“ → guard_post lehnt ab; nach außen geht weiterhin nichts
header('X-Robots-Tag: noindex, nofollow');
$vcOn = vc_available();
// 👁 Vorschau nur für Besitzerin und RootAdmins (nie bei POST; alle anderen sehen mit ?vorschau die normale Seite)
$pv = $isPost ? '' : (string)($_GET['vorschau'] ?? '');
$preview = in_array($pv, ['1', 'vrchat', 'zu'], true) && idc_is_owner($me);
if (!$preview) $pv = '';   // alle anderen: ?vorschau wirkt nirgends (auch nicht auf Hinweise)
// 🎥 Kamera nur auf dieser Seite und nur, wenn die Video-Hilfe eingerichtet ist oder Besitzerin/RootAdmin die Vorschau ansehen (sonst bleibt camera=() wie überall)
if ($vcOn || $preview) header('Permissions-Policy: camera=(self), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()');

if ($isPost) {
    guard_post();   // angemeldet + gleiche Herkunft + CSRF-Token
    $act = (string)($_POST['action'] ?? '');
    $extra = []; $after = '';
    try {
        if ($act === 'submit') {
            $f = $_FILES['bild'] ?? null;
            if (!is_array($f) || is_array($f['name'] ?? null)) throw new IdcError('Kein Bild erhalten.');
            $r = idc_submit_upload($me, $_POST, $f, client_ip());
            $out = ['ok', $r['msg']];
            if (!empty($r['video'])) $after = $r['rid'];
        } elseif ($act === 'vc_task') {   // 🎥 Aufgabe für die Aufnahme (nur JSON)
            $extra = ['task' => vc_task_new($me)];
            $out = ['ok', 'Aufgabe bereit'];
        } elseif ($act === 'withdraw') {
            $out = ['ok', idc_withdraw($me)];
        } else throw new IdcError('Unbekannte Aktion.');
    } catch (IdcError $e) { $out = ['err', $e->getMessage(), $e->http]; }
    if ($ajax) {
        http_response_code($out[0] === 'ok' ? 200 : (int)($out[2] ?? 400));
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $out[0] === 'ok', 'msg' => $out[1]] + ($out[0] === 'ok' ? $extra : []), JSON_UNESCAPED_UNICODE);
        if ($after !== '' && function_exists('fastcgi_finish_request')) {   // 🎥 Antwort ist raus – jetzt lokal auswerten (sonst: Aufgabe „idcheck“)
            session_write_close(); fastcgi_finish_request(); ignore_user_abort(true); @set_time_limit(VC_TIMEOUT + 30);
            vc_analyse_rid($after);
        }
        exit;
    }
    $_SESSION['idc_flash'] = [$out[0], $out[1]];
    header('Location: alter18.php'); exit;
}

$msg = $_SESSION['idc_flash'] ?? null; unset($_SESSION['idc_flash']);
idc_task_maybe();   // abgelaufene Kopien auch ohne laufenden Aufgabenplaner löschen (gedrosselt)
$st = idc_age_state($uid);
$why = idc_block_reason($me);
$closed = idc_closed_reason();   // 🎥 Video ist Pflicht: ohne Auswerte-Dienst kein Ausweis-Weg
$open = idc_open_for($uid);
$last = idc_last_for($uid);
$h = fn($v) => e((string)$v);
// EINE Hauptaktion links oben: Formular · VRChat verbinden · Weg geschlossen · Stand (offen, bestätigt, gesperrt …)
if ($preview) $mode = ['1' => 'form', 'vrchat' => 'connect', 'zu' => 'closed'][$pv];
elseif (!empty($st['verified']) || $open) $mode = 'state';
elseif (empty($st['linked'])) $mode = 'connect';
elseif ($closed !== '') $mode = 'closed';
elseif ($why !== '') $mode = 'state';
else $mode = 'form';
$video = $vcOn || $preview;
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>18+ verifizieren · GhostNode</title>
<meta name="robots" content="noindex, nofollow">
<?php echo emoji_favicon('ausweis'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/alter18.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/alter18.css'); ?>">
<script src="assets/js/alter18.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/alter18.js'); ?>" defer></script>
</head><body class="a18">
<main class="wrapper a18-wrap" id="main">
<div class="a18-grid nx-masonry">
<?php if ($preview): ?><div class="a18-card sz-xl a18-msg a18-pv" role="status"><b>Vorschau</b> – so sieht die Seite für Personen aus. Hochladen und Video-Senden sind abgeschaltet, nichts wird gespeichert oder gezählt.
    <span class="a18-pvnav">Ansicht: <?php foreach (['1' => 'Formular', 'vrchat' => 'ohne VRChat', 'zu' => 'Weg geschlossen'] as $k => $l): ?><a href="alter18.php?vorschau=<?php echo $k; ?>"<?php echo $k === $pv ? ' aria-current="page"' : ''; ?>><?php echo $h($l); ?></a> <?php endforeach; ?>· <a href="admin.php?tab=idcheck">← Zentrale</a></span></div><?php endif; ?>
<?php if ($msg): ?><div class="a18-card sz-xl a18-msg<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo $msg[0] === 'err' ? '⚠ ' : '✓ '; ?><?php echo $h($msg[1]); ?></div><?php endif; ?>

<section class="a18-card sz-xl a18-hero">
    <h1><?php echo gn_img('ausweis', 32, '', 'gn-pi-h1', false); ?> 18+ verifizieren</h1>
    <p>Ausweis-Prüfung mit kurzem Video durch die Besitzerin oder einen RootAdmin von GhostNode – ein <b>freiwilliger Rückfall-Weg</b>, falls die Bestätigung über VRChat bei dir nicht klappt.</p>
    <p class="a18-state">
    <?php if ($preview): ?><span class="a18-muted">Vorschau – hier steht sonst der Stand der eigenen Anfrage.</span>
    <?php elseif (!empty($st['verified'])): ?><span class="a18-ok">Du bist Verified 18+ – gültig bis <?php echo $h(date('d.m.Y', (int)$st['until'])); ?>.</span>
    <?php elseif ($open): ?><span class="a18-wait">Deine Anfrage<?php echo ($ov = vc_for_request((int)$open['id'])) && (string)$ov['file'] !== '' ? ' (mit Video)' : ''; ?> vom <?php echo $h(date('d.m.Y H:i', (int)$open['created'])); ?> wartet auf die Prüfung. Spätestens am <?php echo $h(date('d.m.Y', (int)$open['created'] + IDC_KEEP_DAYS * 86400)); ?> wird die Kopie gelöscht.</span>
    <?php elseif ($last && $last['status'] === 'rejected'): ?><span class="a18-bad">Zuletzt nicht bestätigt (<?php echo $h(date('d.m.Y', (int)$last['decided_at'])); ?>): <?php echo $h($last['reason']); ?> – die Kopie ist gelöscht.</span>
    <?php elseif ($last && $last['status'] === 'expired'): ?><span class="a18-bad">Deine letzte Anfrage wurde nach <?php echo IDC_KEEP_DAYS; ?> Tagen ohne Entscheidung gelöscht.</span>
    <?php elseif ($last && $last['status'] === 'approved' && (int)$last['valid_until'] === 0): ?><span class="a18-wait">Geprüft – Verified 18+ wird eingetragen, sobald die Besitzerin es auf ihrem Gerät bestätigt hat.</span>
    <?php else: ?><span class="a18-muted">Noch nicht bestätigt.</span><?php endif; ?>
    </p>
</section>

<?php // Info-Karten einmal erzeugen; ohne Formular stehen „Wozu?“ und „Ehrlich gesagt“ unter der kurzen Hauptaktion (beide Spalten etwa gleich hoch)
$info = []; ?>
<?php ob_start(); ?>
<section class="a18-card">
    <h2>Wozu?</h2>
    <p>„Verified 18+“ schaltet – nur wenn du es selbst willst – den 18+-Bereich auf der Webseite, in VRC Nexus und im Discord-Bot frei. Normalerweise bestätigst du das über VRChats eigene Altersverifizierung (<a href="me.php?tab=age#age">Mein Bereich → Altersfreigabe</a>). Wenn das nicht geht, kann die Besitzerin oder ein RootAdmin dein Alter <b>persönlich</b> anhand einer Ausweis-Kopie und eines kurzen Videos prüfen.</p>
    <p>Andere Wege bleiben: VRChat-Verifizierung jederzeit, später auch die EU-Wallet (EUDI). Die Ausweis-Prüfung ist <b>freiwillig</b>.</p>
</section>
<?php $info['wozu'] = ob_get_clean(); ?>
<?php ob_start(); ?>
<section class="a18-card">
    <h2>Ehrlich gesagt</h2>
    <p>Eine Sichtprüfung einer Ausweis-Kopie ist <b>kein</b> von der KJM anerkanntes Altersverifikationssystem. Sie ist die persönliche Prüfung durch die Besitzerin oder einen RootAdmin. Das Video und seine automatische Auswertung sind nur eine Hilfe dafür; „Verified 18+“ vergibt nach der Prüfung <b>nur ein Mensch</b> (Besitzerin oder RootAdmin), nie ein Programm. Wer sich als 18+ ausgibt, ohne es zu sein, wird gesperrt.</p>
    <p>Nach dem Personalausweisgesetz (§ 20) darf eine Kopie nur mit deiner Einwilligung gemacht werden, muss als Kopie erkennbar sein, und du darfst alles schwärzen, was nicht gebraucht wird.</p>
</section>
<?php $info['ehrlich'] = ob_get_clean(); ?>
<?php ob_start(); ?>
<section class="a18-card">
    <h2>Was wird gespeichert – und wann gelöscht?</h2>
    <ul class="a18-list">
        <li>Nur die <b>Vorderseite</b>, so wie du sie im Browser geschwärzt hast, mit dem Aufdruck „<?php echo $h(IDC_WATERMARK); ?>“.</li>
        <li>Auf dem Server neu erzeugt (keine Metadaten, kein Standort) und <b>sofort verschlüsselt</b> (AES-256-GCM, eigener Schlüssel je Anfrage). Unverschlüsselt nur kurz als Zwischendatei beim Hochladen, die sofort gelöscht wird. Nicht in Backups.</li>
        <li>Das <b>kurze Video</b> (Pflicht, ca. 7 Sekunden, eigene Einwilligung): 10–20 Einzelbilder, lokal auf unserem Server ausgewertet, ohne US-Cloud – nur als Hilfe für die prüfende Person, verschlüsselt und gelöscht wie die Kopie.</li>
        <li>Ansehen können <b>nur die Besitzerin und RootAdmins</b> (RootAdmins nur mit eigenem gültigem Verified 18+), aus einer Anmeldung mit zweitem Faktor; jeder Abruf wird protokolliert. Keine automatische Freigabe, keine Weitergabe.</li>
        <li>Gelöscht <b>sofort nach der Entscheidung</b>, spätestens nach <b><?php echo IDC_KEEP_DAYS; ?> Tagen</b>, beim Zurückziehen oder bei Kontolöschung.</li>
        <li>Danach bleibt nur: Ergebnis, Methode „Ausweis-Upload“, Datum, prüfende Person und Ablaufdatum (höchstens <?php echo NX_MANUAL_MAX_DAYS; ?> Tage) – dazu der Vorgang im geschützten Protokoll, ohne Bild und ohne Ausweisdaten.</li>
    </ul>
    <p class="a18-muted">Mehr: <a href="datenschutz.php#ausweis">Datenschutz → Ausweis-Prüfung</a></p>
</section>
<?php $info['gespeichert'] = ob_get_clean(); ?>
<?php ob_start(); ?>
<section class="a18-card">
    <h2>So geht’s</h2>
    <ol class="a18-list">
        <li>Foto oder Scan der <b>Vorderseite</b> auswählen (JPEG, PNG oder WebP).</li>
        <li>Im Bild Rechtecke aufziehen, um zu schwärzen. Empfehlung: <b>alles außer Foto, Geburtsdatum und „Gültig bis“</b> – also Ausweisnummer, Zugangsnummer (CAN), Unterschrift, Name auf Wunsch.</li>
        <li>Einwilligen. Der Aufdruck „KOPIE …“ kommt automatisch ins Bild; hochgeladen wird nur das fertige Bild.</li>
        <li><b>Kurzes Video</b> (Pflicht, ca. 7 Sekunden) mit drei zufälligen Kopfbewegungen aufnehmen – eigene Einwilligung. Dann hochladen.</li>
    </ol>
</section>
<?php $info['sogehts'] = ob_get_clean(); ?>
<div class="a18-split sz-xl">
<div class="a18-col sz-m a18-colmain">
<?php if ($mode === 'connect'): ?>
<section class="a18-card a18-main" id="a18-main">
    <h2>Zuerst: VRChat verbinden</h2>
    <p>„Verified 18+“ hängt an deinem Nexus-Konto (VRChat-ID). Verbinde dein VRChat-Konto mit der Webseite – danach hast du zwei Wege:</p>
    <ul class="a18-list">
        <li><b>Über VRChat</b> (empfohlen): VRChats eigene Altersverifizierung übernehmen – ohne Ausweis, ein Klick in Mein Bereich.</li>
        <li><b>Per Ausweis mit Video</b> (hier): geschwärzte Vorderseite + kurzes Video, die Besitzerin oder ein RootAdmin prüft persönlich.</li>
    </ul>
    <p class="a18-act"><a class="btn btn-gold a18-big" href="nexus.php">VRChat verbinden</a></p>
    <?php if ($closed !== '' || $pv === 'zu'): ?><p class="a18-muted">Hinweis: <?php echo $h(IDC_CLOSED); ?></p><?php endif; ?>
</section>
<?php elseif ($mode === 'closed'): ?>
<section class="a18-card a18-main" id="a18-main" role="status">
    <h2>Ausweis-Prüfung gerade nicht verfügbar</h2>
    <p><?php echo $h(IDC_CLOSED); ?></p>
    <p>Zur Ausweis-Prüfung gehört immer ein kurzes Video, das unser eigener Server auswertet. Dieser Dienst läuft gerade nicht – deshalb nehmen wir keine Kopien an.</p>
    <p class="a18-act"><a class="btn btn-gold a18-big" href="me.php?tab=age#age">18+ über VRChat bestätigen</a></p>
</section>
<?php elseif ($mode === 'state'): ?>
<section class="a18-card a18-main" id="a18-main">
    <h2>Dein Stand</h2>
    <?php if (!empty($st['verified'])): ?><p class="a18-ok">Du bist schon „Verified 18+“ – eine Ausweis-Prüfung ist nicht nötig.</p><p class="a18-act"><a class="btn a18-big" href="me.php?tab=age#age">Zu Mein Bereich → Altersfreigabe</a></p>
    <?php elseif ($open): ?><p class="a18-wait">Deine Anfrage wartet auf die persönliche Prüfung durch die Besitzerin oder einen RootAdmin (höchstens <?php echo IDC_KEEP_DAYS; ?> Tage). Du bekommst Bescheid im Postfach.</p>
    <form method="POST" action="alter18.php" data-a18-confirm="Anfrage zurückziehen und Kopie + Video sofort löschen?"><input type="hidden" name="action" value="withdraw"><button class="btn btn-danger">Anfrage zurückziehen &amp; Kopie löschen</button></form>
    <?php else: ?><p class="a18-bad" role="alert"><?= gn_ui('warnung') ?> <?php echo $h($why); ?></p><p class="a18-act"><a class="btn a18-big" href="me.php?tab=age#age">Zu Mein Bereich → Altersfreigabe</a></p><?php endif; ?>
</section>
<?php else: ?>
<noscript><div class="a18-card a18-msg err" role="alert"><?= gn_ui('warnung') ?> Zum Schwärzen, für das Video und zum Hochladen braucht diese Seite JavaScript – ohne JavaScript wird kein Bild angenommen, damit nie ein ungeschwärztes Original übertragen wird.</div></noscript>
<form class="a18-card a18-tool a18-main" id="a18-form" method="POST" action="alter18.php" enctype="multipart/form-data" hidden data-max="<?php echo IDC_MAX_BYTES; ?>" data-mark="<?php echo $h(IDC_WATERMARK); ?>"<?php echo $preview ? ' data-preview="1"' : ''; ?>>
    <h2>Ausweis-Vorderseite vorbereiten</h2>
    <p class="a18-small">Vier Schritte: Bild wählen, schwärzen, einwilligen, kurzes Video aufnehmen – dann hochladen. <b>Das Video ist Pflicht.</b></p>
    <input type="hidden" name="action" value="submit"><input type="hidden" name="canvas" value="1"><input type="hidden" name="consent_ver" value="<?php echo IDC_CONSENT_VER; ?>">
    <label class="a18-file"><span>1. Bild auswählen (JPEG, PNG oder WebP – bleibt bis zum Hochladen nur in deinem Browser)</span><input type="file" id="a18-file" accept="image/jpeg,image/png,image/webp"></label>
    <div class="a18-bar" role="toolbar" aria-label="Werkzeuge zum Schwärzen">
        <button type="button" class="btn btn-sm" data-a18="undo" disabled>↶ Rückgängig</button>
        <button type="button" class="btn btn-sm" data-a18="clear" disabled>Alles zurücksetzen</button>
        <button type="button" class="btn btn-sm" data-a18="rotate" disabled>⟳ Drehen</button>
        <span class="a18-muted" id="a18-count" aria-live="polite"></span>
    </div>
    <div class="a18-stage"><canvas id="a18-canvas" tabindex="0" role="img" aria-label="Ausweis-Vorschau. Mit der Maus oder dem Finger Rechtecke zum Schwärzen aufziehen. Tastatur: Pfeiltasten verschieben den Rahmen, Umschalt + Pfeiltasten ändern die Größe, Eingabe schwärzt." aria-describedby="a18-help"></canvas><p class="a18-empty" id="a18-empty">Noch kein Bild ausgewählt.</p></div>
    <p class="a18-muted" id="a18-help">2. Rechtecke aufziehen = schwärzen. Tastatur: Bild anwählen, Pfeiltasten verschieben den Rahmen, Umschalt + Pfeiltasten ändern die Größe, Eingabe schwärzt.</p>
    <fieldset class="a18-consent"><legend>3. Einwilligung zur Ausweis-Kopie</legend>
        <label><input type="checkbox" name="consent" value="1" required> <span>Ich willige ein, dass GhostNode diese als Kopie gekennzeichnete Ausweis-Kopie verschlüsselt speichert und die Besitzerin oder ein RootAdmin sie <b>nur zur Altersprüfung</b> ansieht (§ 20 PAuswG, Art. 6 Abs. 1 lit. a DSGVO). Gelöscht wird sie nach der Entscheidung, spätestens nach <?php echo IDC_KEEP_DAYS; ?> Tagen. Ich kann die Einwilligung jederzeit widerrufen (Anfrage zurückziehen).</span></label>
        <label><input type="checkbox" name="own" value="1" required> <span>Es ist mein eigener, gültiger Ausweis (Personalausweis, Reisepass oder Führerschein).</span></label>
    </fieldset>
<?php if ($video): ?>
    <fieldset class="a18-consent a18-vc" id="a18-vc"<?php echo $preview ? " data-moves='" . $h(json_encode(VC_MOVES, JSON_UNESCAPED_UNICODE)) . "'" : ''; ?>>
        <legend>4. Kurzes Video (Pflicht, ca. 7 Sekunden)</legend>
        <p class="a18-small">Ohne Video wird keine Kopie angenommen. Du nimmst mit deiner Kamera etwa 7 Sekunden auf und machst drei <b>zufällige</b> Kopfbewegungen zu Zeitpunkten, die der Server vorgibt (höchstens <?php echo VC_TASK_DAY; ?> Aufgaben in 24 Stunden). Unser eigener Server prüft daraus <b>lokal, ohne US-Cloud</b>: ob du die Aufgabe erfüllt hast (nur ein Hinweis, kein Beweis), ob dein Gesicht zum Foto auf der Kopie passt, und er liest das Geburtsdatum. Die prüfende Person (Besitzerin oder RootAdmin) sieht das Ergebnis (z. B. „Gesicht passt, Aufgabe erfüllt, 23 Jahre“) und auf Wunsch die Einzelbilder – entscheiden tut <b>nur sie selbst</b>, nie das Programm.</p>
        <p class="a18-small">Gespeichert werden 10–20 Einzelbilder (kein Ton, keine Videodatei), sofort verschlüsselt, gelöscht mit der Kopie: nach der Entscheidung, spätestens nach <?php echo IDC_KEEP_DAYS; ?> Tagen. Möchtest du kein Video: bestätige über VRChat (<a href="me.php?tab=age#age">Mein Bereich → Altersfreigabe</a>). Mehr: <a href="datenschutz.php#ausweis-video">Datenschutz → Video</a></p>
        <label><input type="checkbox" name="vc_consent" value="1" id="a18-vc-consent" required> <span>Ich willige <b>ausdrücklich</b> ein, dass GhostNode die Einzelbilder meines Gesichts und das Foto auf der Kopie <b>automatisch vergleicht</b> (biometrische Daten, Art. 9 Abs. 2 lit. a DSGVO) und das Geburtsdatum ausliest – nur zur Altersprüfung, nur auf dem eigenen Server, ohne Weitergabe. Freiwillig; widerrufen kann ich jederzeit (Anfrage zurückziehen = alles gelöscht).</span></label>
        <div class="a18-bar" role="toolbar" aria-label="Video">
            <button type="button" class="btn btn-sm" data-vc="start" disabled>Kamera starten</button>
            <button type="button" class="btn btn-sm" data-vc="rec" disabled>Aufnahme starten</button>
            <button type="button" class="btn btn-sm" data-vc="drop" disabled>Video verwerfen</button>
        </div>
        <div class="a18-cam" id="a18-cam" hidden>
            <video id="a18-video" playsinline muted aria-label="Kamera-Vorschau (gespiegelt)"></video>
            <div class="a18-cue" id="a18-cue" aria-live="assertive"></div>
            <div class="a18-prog" aria-hidden="true"><span id="a18-prog"></span></div>
        </div>
        <p class="a18-muted" id="a18-vc-status" role="status" aria-live="polite">Erst einwilligen, dann die Kamera starten. Die Bilder bleiben bis zum Hochladen nur im Arbeitsspeicher deines Browsers.</p>
    </fieldset>
<?php endif; ?>
    <div class="a18-bar"><button type="submit" class="btn btn-gold" id="a18-send" disabled><?php echo $preview ? 'Hochladen (in der Vorschau aus)' : 'Kopie mit Video hochladen'; ?></button><span class="a18-muted" id="a18-status" role="status" aria-live="polite"><?php echo $preview ? 'Vorschau – Hochladen und Video-Senden sind abgeschaltet.' : 'Hochladen geht, sobald Bild und Video fertig sind.'; ?></span></div>
</form>
<?php endif; ?>
<?php if ($mode !== 'form') echo $info['wozu'] . $info['ehrlich']; ?>
</div>
<div class="a18-col sz-m a18-colinfo">
<?php echo ($mode === 'form' ? $info['wozu'] . $info['ehrlich'] : '') . $info['gespeichert'] . $info['sogehts']; ?>
</div>
</div>
</div>
</main>
</body></html>
