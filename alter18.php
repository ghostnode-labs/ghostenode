<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 🔞 18+ verifizieren – per Ausweis-Kopie mit persönlicher Prüfung durch die Besitzerin (Rückfall-Weg neben VRChat).
 * <title>18+ verifizieren</title>
 *   alter18.php            Erklärung, Einwilligung, Schwärzen im Browser (assets/js/alter18.js), Hochladen, Stand der eigenen Anfrage
 *   POST action=submit     Bild (nur das im Browser bearbeitete Canvas-Bild) + consent/own/canvas → verschlüsselt gespeichert
 *   POST action=withdraw   eigene offene Anfrage zurückziehen → Bild sofort gelöscht
 * Nur angemeldet, mit verbundenem VRChat-Konto, nie während Not-Aus (Panik). Logik und Regeln: inc/modules/idcheck.php.
 * Prüfung: Zentrale → 🪪 Ausweis-Prüfung (nur die Besitzerin).
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/idcheck.php';

$me = current_user();
$uid = $me ? (int)$me['id'] : 0;
if (!$uid) { header('Location: admin.php?next=' . urlencode('alter18.php')); exit; }
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$ajax = $isPost && str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');

if ($isPost) {
    guard_post();   // angemeldet + gleiche Herkunft + CSRF-Token
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'submit') {
            $f = $_FILES['bild'] ?? null;
            if (!is_array($f) || is_array($f['name'] ?? null)) throw new IdcError('Kein Bild erhalten.');
            $r = idc_submit_upload($me, $_POST, $f, client_ip());
            $out = ['ok', $r['msg']];
        } elseif ($act === 'withdraw') {
            $out = ['ok', idc_withdraw($me)];
        } else throw new IdcError('Unbekannte Aktion.');
    } catch (IdcError $e) { $out = ['err', $e->getMessage(), $e->http]; }
    if ($ajax) {
        http_response_code($out[0] === 'ok' ? 200 : (int)($out[2] ?? 400));
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $out[0] === 'ok', 'msg' => $out[1]], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $_SESSION['idc_flash'] = [$out[0], $out[1]];
    header('Location: alter18.php'); exit;
}

$msg = $_SESSION['idc_flash'] ?? null; unset($_SESSION['idc_flash']);
idc_task_maybe();   // abgelaufene Kopien auch ohne laufenden Aufgabenplaner löschen (gedrosselt)
$st = idc_age_state($uid);
$why = idc_block_reason($me);
$open = idc_open_for($uid);
$last = idc_last_for($uid);
$h = fn($v) => e((string)$v);
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>18+ verifizieren · GhostNode</title>
<meta name="robots" content="noindex, nofollow">
<?php echo emoji_favicon('🪪'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/alter18.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/alter18.css'); ?>">
<script src="assets/js/alter18.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/alter18.js'); ?>" defer></script>
</head><body class="a18">
<main class="wrapper a18-wrap" id="main">
<div class="a18-grid nx-masonry">
<?php if ($msg): ?><div class="a18-card sz-xl a18-msg<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo $msg[0] === 'err' ? '⚠ ' : '✓ '; ?><?php echo $h($msg[1]); ?></div><?php endif; ?>

<section class="a18-card sz-xl a18-hero">
    <h1>🪪 18+ verifizieren</h1>
    <p>Ausweis-Prüfung durch die Besitzerin von GhostNode – ein <b>freiwilliger Rückfall-Weg</b>, falls die Bestätigung über VRChat bei dir nicht klappt.</p>
    <p class="a18-state">
    <?php if (!empty($st['verified'])): ?><span class="a18-ok">✔ Du bist Verified 18+<?php echo !empty($st['manual']) ? ' (manuell freigegeben)' : ''; ?> – gültig bis <?php echo $h(date('d.m.Y', (int)$st['until'])); ?>.</span>
    <?php elseif ($open): ?><span class="a18-wait">⏳ Deine Anfrage vom <?php echo $h(date('d.m.Y H:i', (int)$open['created'])); ?> wartet auf die Prüfung. Spätestens am <?php echo $h(date('d.m.Y', (int)$open['created'] + IDC_KEEP_DAYS * 86400)); ?> wird die Kopie gelöscht.</span>
    <?php elseif ($last && $last['status'] === 'rejected'): ?><span class="a18-bad">✖ Zuletzt nicht bestätigt (<?php echo $h(date('d.m.Y', (int)$last['decided_at'])); ?>): <?php echo $h($last['reason']); ?> – die Kopie ist gelöscht.</span>
    <?php elseif ($last && $last['status'] === 'expired'): ?><span class="a18-bad">⌛ Deine letzte Anfrage wurde nach <?php echo IDC_KEEP_DAYS; ?> Tagen ohne Entscheidung gelöscht.</span>
    <?php elseif ($last && $last['status'] === 'approved' && (int)$last['valid_until'] === 0): ?><span class="a18-wait">⏳ Geprüft – Verified 18+ wird eingetragen, sobald die Besitzerin es auf ihrem Gerät bestätigt hat.</span>
    <?php else: ?><span class="a18-muted">Noch nicht bestätigt.</span><?php endif; ?>
    </p>
    <?php if ($open): ?><form method="POST" action="alter18.php" data-a18-confirm="Anfrage zurückziehen und die Kopie sofort löschen?"><input type="hidden" name="action" value="withdraw"><button class="btn btn-danger">Anfrage zurückziehen &amp; Kopie löschen</button></form><?php endif; ?>
</section>

<section class="a18-card sz-m">
    <h2>Wozu?</h2>
    <p>„Verified 18+“ schaltet – nur wenn du es selbst willst – den 18+-Bereich auf der Webseite, in VRC Nexus und im Discord-Bot frei. Normalerweise bestätigst du das über VRChats eigene Altersverifizierung (<a href="me.php?tab=notes#age">Mein Bereich → Verified 18+</a>). Wenn das nicht geht, kann die Besitzerin dein Alter <b>persönlich</b> anhand einer Ausweis-Kopie prüfen.</p>
    <p>Andere Wege bleiben: VRChat-Verifizierung jederzeit, später auch die EU-Wallet (EUDI). Die Ausweis-Prüfung ist <b>freiwillig</b>.</p>
</section>

<section class="a18-card sz-m">
    <h2>Was wird gespeichert – und wann gelöscht?</h2>
    <ul class="a18-list">
        <li>Nur die <b>Vorderseite</b>, so wie du sie im Browser geschwärzt hast, mit dem Aufdruck „<?php echo $h(IDC_WATERMARK); ?>“.</li>
        <li>Auf dem Server neu erzeugt (keine Metadaten, kein Standort) und <b>sofort verschlüsselt</b> (AES-256-GCM, eigener Schlüssel je Anfrage). Unverschlüsselt nur kurz als Zwischendatei beim Hochladen, die sofort gelöscht wird. Nicht in Backups.</li>
        <li>Ansehen kann <b>nur die Besitzerin</b> – nach erneuter Anmeldung mit Passwort + 2FA; jeder Abruf wird protokolliert. Keine KI, keine automatische Freigabe, keine Weitergabe.</li>
        <li>Gelöscht <b>sofort nach der Entscheidung</b>, spätestens nach <b><?php echo IDC_KEEP_DAYS; ?> Tagen</b>, beim Zurückziehen oder bei Kontolöschung.</li>
        <li>Danach bleibt nur: Ergebnis, Methode „Ausweis-Upload“, Datum, Prüferin und Ablaufdatum (höchstens <?php echo NX_MANUAL_MAX_DAYS; ?> Tage).</li>
    </ul>
    <p class="a18-muted">Mehr: <a href="datenschutz.php#ausweis">Datenschutz → Ausweis-Prüfung</a></p>
</section>

<section class="a18-card sz-m">
    <h2>Ehrlich gesagt</h2>
    <p>Eine Sichtprüfung einer Ausweis-Kopie ist <b>kein</b> von der KJM anerkanntes Altersverifikationssystem. Sie ist die persönliche Prüfung der Besitzerin – sie trägt dafür die Verantwortung. Wer sich als 18+ ausgibt, ohne es zu sein, wird gesperrt.</p>
    <p>Nach dem Personalausweisgesetz (§ 20) darf eine Kopie nur mit deiner Einwilligung gemacht werden, muss als Kopie erkennbar sein, und du darfst alles schwärzen, was nicht gebraucht wird.</p>
</section>

<section class="a18-card sz-m">
    <h2>So geht’s</h2>
    <ol class="a18-list">
        <li>Foto oder Scan der <b>Vorderseite</b> auswählen (JPEG, PNG oder WebP).</li>
        <li>Im Bild Rechtecke aufziehen, um zu schwärzen. Empfehlung: <b>alles außer Foto, Geburtsdatum und „Gültig bis“</b> – also Ausweisnummer, Zugangsnummer (CAN), Unterschrift, Name auf Wunsch.</li>
        <li>Der Aufdruck „KOPIE …“ kommt automatisch ins Bild. Hochgeladen wird nur das fertige Bild.</li>
    </ol>
</section>

<?php if ($why !== '' && !$open && empty($st['verified'])): ?>
<div class="a18-card sz-xl a18-msg err" role="alert">⚠ <?php echo $h($why); ?><?php if (empty($st['linked'])): ?> <a href="nexus.php">→ VRChat verbinden</a><?php endif; ?></div>
<?php elseif ($why === ''): ?>
<noscript><div class="a18-card sz-xl a18-msg err" role="alert">⚠ Zum Schwärzen und Hochladen braucht diese Seite JavaScript – ohne JavaScript wird kein Bild angenommen, damit nie ein ungeschwärztes Original übertragen wird.</div></noscript>
<form class="a18-card sz-xl a18-tool" id="a18-form" method="POST" action="alter18.php" enctype="multipart/form-data" hidden data-max="<?php echo IDC_MAX_BYTES; ?>" data-mark="<?php echo $h(IDC_WATERMARK); ?>">
    <h2>Ausweis-Vorderseite vorbereiten</h2>
    <input type="hidden" name="action" value="submit"><input type="hidden" name="canvas" value="1">
    <label class="a18-file"><span>1. Bild auswählen (JPEG, PNG oder WebP – bleibt bis zum Hochladen nur in deinem Browser)</span><input type="file" id="a18-file" accept="image/jpeg,image/png,image/webp"></label>
    <div class="a18-bar" role="toolbar" aria-label="Werkzeuge zum Schwärzen">
        <button type="button" class="btn btn-sm" data-a18="undo" disabled>↶ Rückgängig</button>
        <button type="button" class="btn btn-sm" data-a18="clear" disabled>Alles zurücksetzen</button>
        <button type="button" class="btn btn-sm" data-a18="rotate" disabled>⟳ Drehen</button>
        <span class="a18-muted" id="a18-count" aria-live="polite"></span>
    </div>
    <div class="a18-stage"><canvas id="a18-canvas" tabindex="0" role="img" aria-label="Ausweis-Vorschau. Mit der Maus oder dem Finger Rechtecke zum Schwärzen aufziehen. Tastatur: Pfeiltasten verschieben den Rahmen, Umschalt + Pfeiltasten ändern die Größe, Eingabe schwärzt." aria-describedby="a18-help"></canvas><p class="a18-empty" id="a18-empty">Noch kein Bild ausgewählt.</p></div>
    <p class="a18-muted" id="a18-help">2. Rechtecke aufziehen = schwärzen. Tastatur: Bild anwählen, Pfeiltasten verschieben den Rahmen, Umschalt + Pfeiltasten ändern die Größe, Eingabe schwärzt.</p>
    <fieldset class="a18-consent"><legend>3. Einwilligung</legend>
        <label><input type="checkbox" name="consent" value="1" required> <span>Ich willige ein, dass GhostNode diese als Kopie gekennzeichnete Ausweis-Kopie verschlüsselt speichert und die Besitzerin sie <b>nur zur Altersprüfung</b> ansieht (§ 20 PAuswG, Art. 6 Abs. 1 lit. a DSGVO). Gelöscht wird sie nach der Entscheidung, spätestens nach <?php echo IDC_KEEP_DAYS; ?> Tagen. Ich kann die Einwilligung jederzeit widerrufen (Anfrage zurückziehen).</span></label>
        <label><input type="checkbox" name="own" value="1" required> <span>Es ist mein eigener, gültiger Ausweis (Personalausweis, Reisepass oder Führerschein).</span></label>
    </fieldset>
    <div class="a18-bar"><button type="submit" class="btn btn-gold" id="a18-send" disabled>Geschwärzte Kopie hochladen</button><span class="a18-muted" id="a18-status" role="status" aria-live="polite"></span></div>
</form>
<?php endif; ?>
</div>
</main>
</body></html>
