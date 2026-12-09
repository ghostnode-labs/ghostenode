<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 📤 GhostNode Upload – Bilder hochladen und teilen (Dateien kommen von https://up.<DOMAIN>, nie von dieser Seite).
 * <title>GhostNode Upload</title>
 *   upload.php                  Hochladen (angemeldet): Ziehen & Ablegen, Einfügen aus der Zwischenablage, Dateiauswahl, mehrere Dateien;
 *                               Ergebnis mit Direktlink, Ansichtsseite, BBCode, HTML, Markdown; „Meine Uploads“ mit Kontingent und Löschen
 *   upload.php?melden=ID        Datei melden (ohne Anmeldung; Honigtopf + Zeitprüfung, gebremst)
 *   upload.php?del=ID&t=…       Löschen mit dem einmal angezeigten Lösch-Link (ohne Anmeldung, mit Bestätigung)
 * Logik und Regeln: inc/modules/upload.php. Moderation: Admin → 📤 Upload (Recht upload.moderate).
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
// Melden und Löschen per Lösch-Link bleiben auch in der Wartung für Gäste erreichbar (Pflicht zur Meldestelle, DSA) – alles andere wie immer
$pubPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
// POST: nur Melden/Lösch-Link zählt (sonst ginge z. B. „?melden=x“ + action=upload an Seitenrechten und Passwortwechsel vorbei); GET: nur die beiden Ansichten
$pubReq = $pubPost ? in_array((string)($_POST['action'] ?? ''), ['report', 'deltoken'], true) : (isset($_GET['melden']) || isset($_GET['del']));
if ($pubReq) { if (!auth_configured()) { header('Location: admin.php'); exit; } ip_block_check(); }
else auth_require_setup();
require_once __DIR__ . '/inc/modules/upload.php';

$me = current_user();
$ip = client_ip();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
$ajax = $isPost && (($_POST['ajax'] ?? '') === '1' || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json'));
$json = function (int $code, array $d): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
    echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};
$flash = function (string $k, string $v) { if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['upl_flash'] = [$k, $v]; };
$back = function (string $q = '') { header('Location: upload.php' . ($q !== '' ? '?' . $q : '')); exit; };
$result = function (array $res, string $name): array {
    $r = $res['row'];
    return ['ok' => true, 'id' => $r['id'], 'name' => upl_clean_name($name), 'type' => UPL_TYPE_NAMES[$r['ext']] ?? '', 'size' => upl_human((int)$r['size']),
        'dims' => (int)$r['width'] . ' × ' . (int)$r['height'] . ' px', 'expires' => (int)$r['expires'] ? date('d.m.Y H:i', (int)$r['expires']) : 'nie',
        'links' => $res['links']];
};

if ($isPost) {
    $act = (string)($_POST['action'] ?? '');
    if ($act === 'report' || $act === 'deltoken') {
        // ohne Anmeldung: nur von dieser Seite (Origin/Referer; mit Sitzung zusätzlich das CSRF-Token)
        if (!same_origin_request()) { http_response_code(403); exit('Anfrage abgelehnt (fremde Herkunft) – bitte die Seite neu laden.'); }
        // Ergebnis direkt anzeigen (Gäste haben oft keine Sitzung für eine Weiterleitung mit Hinweis)
        $id = (string)($_POST['id'] ?? '');
        try { $pubNow = ['ok', $act === 'report' ? upl_report($id, $_POST, $ip, $me) : upl_delete_token($id, (string)($_POST['t'] ?? ''), $ip)]; $_GET['done'] = '1'; }
        catch (UplError $e) { $pubNow = ['err', $e->getMessage()]; http_response_code($e->http); }
        $_GET[$act === 'report' ? 'melden' : 'del'] = $id;
    }
    if ($act === 'report' || $act === 'deltoken') { /* oben erledigt */ } else {
    if (!$me && $ajax) $json(401, ['ok' => false, 'error' => 'Bitte anmelden.']);
    guard_post();   // angemeldet + gleiche Herkunft + CSRF-Token
    try {
        switch ($act) {
            case 'upload':
                if (empty($_POST['terms'])) throw new UplError('Bitte bestätige, dass du nur jugendfreie Inhalte hochlädst, an denen du die Rechte hast.');
                $files = [];
                if (isset($_FILES['file']) && is_array($_FILES['file']) && !is_array($_FILES['file']['name'] ?? null)) $files[] = $_FILES['file'];
                if (isset($_FILES['files']) && is_array($_FILES['files']['name'] ?? null))
                    foreach ($_FILES['files']['name'] as $i => $n) $files[] = ['name' => $n, 'type' => '', 'tmp_name' => $_FILES['files']['tmp_name'][$i] ?? '', 'error' => $_FILES['files']['error'][$i] ?? UPLOAD_ERR_NO_FILE, 'size' => $_FILES['files']['size'][$i] ?? 0];
                $files = array_values(array_filter($files, fn($f) => (int)($f['error'] ?? 4) !== UPLOAD_ERR_NO_FILE));
                if (!$files) throw new UplError('Keine Datei ausgewählt.');
                if (count($files) > 20) throw new UplError('Höchstens 20 Dateien auf einmal.');
                $out = [];
                foreach ($files as $f) {
                    try { $out[] = $result(upl_store_upload($me, $f, (string)($_POST['expiry'] ?? '30d'), $ip), (string)$f['name']); }
                    catch (UplError $e) { if ($ajax) throw $e; $out[] = ['ok' => false, 'name' => upl_clean_name((string)$f['name']), 'error' => $e->getMessage()]; }
                }
                if ($ajax) $json(200, $out[0]);
                $_SESSION['upl_results'] = $out;
                $back();
            case 'delete':
                $flash('ok', upl_delete_own($me, (string)($_POST['id'] ?? '')));
                $back();
        }
        throw new UplError('Unbekannte Aktion.');
    } catch (UplError $e) {
        if ($ajax) $json($e->http >= 400 && $e->http < 600 ? $e->http : 400, ['ok' => false, 'error' => $e->getMessage()]);
        $flash('err', $e->getMessage());
        $back();
    }
    }
}

$msg = $_SESSION['upl_flash'] ?? null; unset($_SESSION['upl_flash']);
$pub = $pubNow ?? null;
$results = $_SESSION['upl_results'] ?? []; unset($_SESSION['upl_results']);
$view = isset($_GET['melden']) ? 'report' : (isset($_GET['del']) ? 'del' : 'main');
$fid = (string)($_GET[$view === 'report' ? 'melden' : 'del'] ?? '');
$file = $view !== 'main' ? upl_row($fid) : null;
if ($view !== 'main' && (!$file || $file['status'] === 'deleted') && !$pub) http_response_code(404);
$s = upl_settings();
$why = $me ? upl_block_reason($me) : '';
$uid = $me ? (int)$me['id'] : 0;
$quota = $uid ? upl_quota($uid) : 0; $used = $uid ? upl_used($uid) : 0;
$mine = $uid ? upl_list_user($uid) : [];
$h = fn($v) => e((string)$v);
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Robots-Tag: noindex');

/** Feld mit Kopieren-Knopf */
$copy = function (string $label, string $value, string $key) use ($h): string {
    $id = 'upc-' . substr(md5($key . $value), 0, 10);
    return '<div class="up-copy"><label for="' . $id . '">' . $h($label) . '</label><div class="up-copy-row"><input id="' . $id . '" type="text" readonly value="' . $h($value) . '" spellcheck="false" data-no-i18n>'
        . '<button type="button" class="btn btn-sm" data-copy="' . $id . '" aria-label="' . $h($label) . ' kopieren">Kopieren</button></div></div>';
};
/** Ergebnis-Karte (ohne Skript nach dem Hochladen; mit Skript baut upload.js dieselbe Karte) */
$resultCard = function (array $r) use ($h, $copy): string {
    if (!$r['ok']) return '<article class="up-card sz-m up-res up-res-err" role="alert"><h2>⚠ ' . $h($r['name']) . '</h2><p>' . $h($r['error']) . '</p></article>';
    $l = $r['links'];
    $o = '<article class="up-card sz-m up-res"><div class="up-res-head">' . ($l['thumb'] !== '' ? '<img src="' . $h($l['thumb']) . '" alt="Vorschau ' . $h($r['id']) . '" loading="lazy">' : '<span class="up-ph" aria-hidden="true">?</span>')
        . '<div><h2 data-no-i18n>' . $h($r['name'] !== '' ? $r['name'] : $r['id']) . '</h2><p class="up-muted">' . $h(trim($r['type'] . ' · ' . ($r['dims'] !== '' ? $r['dims'] . ' · ' : '') . $r['size'])) . ' · läuft ab: ' . $h($r['expires']) . '</p></div></div>';
    $o .= $copy('Direktlink', $l['direct'], 'd' . $r['id']) . $copy('Ansichtsseite', $l['viewer'], 'v' . $r['id']) . $copy('BBCode', $l['bbcode'], 'b' . $r['id']);
    if ($l['thumb'] !== '') $o .= $copy('BBCode (Vorschau mit Link)', $l['bbthumb'], 't' . $r['id']);
    $o .= $copy('HTML', $l['html'], 'h' . $r['id']) . $copy('Markdown', $l['md'], 'm' . $r['id']);
    if (!empty($l['delete'])) $o .= '<div class="up-del">' . $copy('Lösch-Link – wird nur jetzt angezeigt, bitte aufheben', $l['delete'], 'x' . $r['id']) . '</div>';
    return $o . '</article>';
};
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo $view === 'report' ? 'Datei melden · ' : ($view === 'del' ? 'Datei löschen · ' : ''); ?>GhostNode Upload</title>
<meta name="description" content="Bilder hochladen und teilen – Direktlink, BBCode, HTML und Markdown. Nur mit Link sichtbar, mit Ablaufdatum, ohne Metadaten.">
<meta name="robots" content="noindex">
<?php echo emoji_favicon('📤'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/upload.css">
<script src="assets/js/upload.js" defer></script>
</head><body class="up">
<main class="wrapper up-wrap" id="main">
<div class="up-grid nx-masonry">
<?php if ($msg): ?><div class="up-card sz-xl up-msg<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo $msg[0] === 'err' ? '⚠ ' : '✓ '; ?><?php echo $h($msg[1]); ?></div><?php endif; ?>
<?php if ($pub): ?><div class="up-card sz-xl up-msg<?php echo $pub[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $pub[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo $pub[0] === 'err' ? '⚠ ' : '✓ '; ?><?php echo $h($pub[1]); ?></div><?php endif; ?>

<?php if ($view === 'report'): ?>
<?php if (!empty($_GET['done']) && $pub && $pub[0] === 'ok'): ?>
<section class="up-card sz-xl"><h1>⚑ Meldung gesendet</h1><p>Die Moderation prüft die Datei. Bei rechtswidrigen Inhalten wird sie gesperrt; dann liefert der Upload-Server nur noch „451 – aus rechtlichen Gründen nicht verfügbar“.</p><a class="btn" href="datenschutz.php#verantwortlicher">Kontakt &amp; Impressum</a></section>
<?php elseif (!$file || $file['status'] === 'deleted'): ?>
<section class="up-card sz-xl"><h1>🔍 Datei nicht gefunden</h1><p class="up-muted">Diese Datei gibt es nicht (mehr) – sie wurde gelöscht oder ist abgelaufen.</p></section>
<?php else: $ts = time(); ?>
<form class="up-card sz-l up-form" method="POST" action="upload.php?melden=<?php echo $h($fid); ?>">
    <h1>⚑ Datei melden</h1>
    <p>Du meldest <b data-no-i18n><?php echo $h($fid . '.' . $file['ext']); ?></b><?php echo $file['status'] === 'blocked' ? ' (ist schon vorläufig gesperrt)' : ''; ?>. Die Meldung geht an die Moderation von GhostNode – eine Anmeldung ist nicht nötig.</p>
    <input type="hidden" name="action" value="report"><input type="hidden" name="id" value="<?php echo $h($fid); ?>">
    <input type="hidden" name="ts" value="<?php echo $ts; ?>"><input type="hidden" name="sig" value="<?php echo $h(upl_form_sig($fid, $ts)); ?>">
    <div class="up-hp" aria-hidden="true"><label>Webseite (bitte leer lassen)<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
    <fieldset class="up-reasons"><legend>Grund</legend>
    <?php foreach (UPL_REPORT_REASONS as $k => $l): ?><label><input type="radio" name="reason" value="<?php echo $h($k); ?>" required> <?php echo $h($l); ?></label><?php endforeach; ?>
    </fieldset>
    <label class="up-lbl">Was ist das Problem? (optional, hilft bei der Prüfung)<textarea name="note" rows="4" maxlength="1000"></textarea></label>
    <label class="up-lbl">Kontakt für Rückfragen (optional, z. B. E-Mail – sieht nur die Moderation)<input type="text" name="contact" maxlength="200" autocomplete="email"></label>
    <button class="btn btn-gold">Meldung senden</button>
</form>
<aside class="up-card sz-s"><h2>Was passiert dann?</h2><ul class="up-list">
    <li>Die Moderation prüft die Meldung so schnell wie möglich.</li>
    <li>Rechtswidrige oder nicht jugendfreie Inhalte werden gesperrt (451) oder gelöscht (410).</li>
    <li>Melden mehrere Personen dieselbe Datei, wird sie bis zur Prüfung automatisch gesperrt.</li>
    <li>Gespeichert wird deine IP nur als Prüfsumme (30 Tage), zum Schutz vor Missbrauch.</li>
</ul><p><a href="datenschutz.php#upload">Datenschutz</a> · <a href="datenschutz.php#verantwortlicher">Kontakt &amp; Impressum</a></p></aside>
<?php endif; ?>

<?php elseif ($view === 'del'): $tok = (string)($_POST['t'] ?? ''); /* Schlüssel kommt aus dem Fragment (#t=…, setzt upload.js) oder wird eingefügt – nie in der Adresse an den Server */ ?>
<?php if (!empty($_GET['done']) && $pub && $pub[0] === 'ok'): ?>
<section class="up-card sz-xl"><h1>🗑 Gelöscht</h1><p>Die Datei ist weg. Der Upload-Server antwortet unter ihrer Adresse jetzt mit „410 – gelöscht“.</p><?php if ($me): ?><a class="btn" href="upload.php">Zu GhostNode Upload</a><?php endif; ?></section>
<?php elseif (!$file || $file['status'] === 'deleted'): ?>
<section class="up-card sz-xl"><h1>🔍 Datei nicht gefunden</h1><p class="up-muted">Diese Datei gibt es nicht (mehr) – sie wurde schon gelöscht oder ist abgelaufen.</p></section>
<?php else: ?>
<form class="up-card sz-m up-form" method="POST" action="upload.php?del=<?php echo $h($fid); ?>" data-confirm="Datei <?php echo $h($fid); ?> endgültig löschen?">
    <h1>🗑 Datei löschen</h1>
    <p>Mit diesem Lösch-Link löschst du <b data-no-i18n><?php echo $h($fid . '.' . $file['ext']); ?></b> endgültig. Das lässt sich nicht rückgängig machen.</p>
    <input type="hidden" name="action" value="deltoken"><input type="hidden" name="id" value="<?php echo $h($fid); ?>">
    <label class="up-lbl">Lösch-Schlüssel (steht im Lösch-Link hinter „#t=“ – wird automatisch eingesetzt)<input type="text" name="t" id="up-deltok" required pattern="[0-9A-Za-z]{32}" maxlength="32" autocomplete="off" spellcheck="false" value="<?php echo $h($tok); ?>" data-no-i18n></label>
    <button class="btn btn-danger">Endgültig löschen</button>
</form>
<?php endif; ?>

<?php elseif (!$me): ?>
<section class="up-card sz-xl up-hero"><h1>📤 GhostNode Upload</h1>
    <p>Bilder hochladen und teilen – mit Direktlink, BBCode für Foren, HTML und Markdown. Dateien sind nur mit Link sichtbar, laufen auf Wunsch ab und werden ohne Metadaten (EXIF/GPS) gespeichert.</p>
    <a class="btn btn-gold" href="admin.php?next=<?php echo $h(urlencode('upload.php')); ?>">Anmelden zum Hochladen</a></section>

<?php else: ?>
<section class="up-card sz-xl up-hero">
    <div class="up-row"><div><h1>📤 GhostNode Upload</h1>
    <p class="up-muted">Bilder hochladen und teilen. Ausgeliefert von <b data-no-i18n><?php echo $h(upl_configured() ? upl_conf()['host'] : 'up.<Domain>'); ?></b> – nur mit Link sichtbar, ohne Metadaten.</p></div>
    <span class="sp"></span>
    <div class="up-quota" aria-label="Speicher">
        <span><?php echo $h(upl_human($used)); ?> von <?php echo $h(upl_human($quota)); ?> belegt</span>
        <meter min="0" max="<?php echo max(1, $quota); ?>" value="<?php echo $used; ?>" high="<?php echo (int)($quota * 0.9); ?>"><?php echo $quota ? (int)round($used * 100 / $quota) : 0; ?> %</meter>
    </div></div>
</section>
<?php if ($why !== ''): ?><div class="up-card sz-xl up-msg err" role="alert">⚠ <?php echo $h($why); ?></div><?php endif; ?>

<form class="up-card sz-l up-form" id="up-form" method="POST" action="upload.php" enctype="multipart/form-data"<?php echo $why !== '' ? ' aria-disabled="true"' : ''; ?> data-max="<?php echo $s['max_mb'] * 1048576; ?>">
    <input type="hidden" name="action" value="upload">
    <div class="up-drop" id="up-drop" tabindex="0" role="button" aria-describedby="up-drop-hint">
        <span class="up-drop-ic" aria-hidden="true">⬆</span>
        <b>Dateien hierher ziehen</b>
        <span id="up-drop-hint" class="up-muted">oder auswählen · Bilder mit Strg+V einfügen · bis <?php echo $s['max_mb']; ?> MB je Datei · PNG, JPEG, WebP, GIF</span>
        <label class="btn" for="up-files">Dateien auswählen</label>
        <input type="file" id="up-files" name="files[]" multiple accept="image/png,image/jpeg,image/webp,image/gif" class="up-file"<?php echo $why !== '' ? ' disabled' : ''; ?>>
    </div>
    <ul class="up-queue" id="up-queue" aria-live="polite"></ul>
    <div class="up-opts">
        <label class="up-lbl">Läuft ab nach<select name="expiry"><?php foreach (UPL_EXPIRY as $k => [, $l]) echo '<option value="' . $k . '"' . ($k === '30d' ? ' selected' : '') . '>' . $h($l) . '</option>'; ?></select></label>
        <div class="up-lbl"><span>Sichtbarkeit</span><span class="up-fixed">🔗 Nur mit Link (keine öffentliche Galerie)</span></div>
    </div>
    <label class="up-terms"><input type="checkbox" name="terms" value="1" required><span>Ich lade nur <b>jugendfreie</b> Inhalte hoch, an denen ich die Rechte habe – keine 18+-Inhalte, nichts Rechtswidriges, keine Bilder von Personen ohne deren Zustimmung.</span></label>
    <button class="btn btn-gold up-go" id="up-go"<?php echo $why !== '' ? ' disabled' : ''; ?>>Hochladen</button>
</form>
<aside class="up-card sz-s"><h2>Regeln &amp; Schutz</h2><ul class="up-list">
    <li><b>Nur jugendfrei.</b> 18+ ist hier nie erlaubt.</li>
    <li>Bilder werden neu gespeichert: EXIF, GPS-Ort und andere Metadaten sind danach weg.</li>
    <li>Sichtbar nur für Leute mit dem Link. Jede Ansichtsseite hat „Melden“.</li>
    <li>Ablauf: 1, 7 oder 30 Tage oder nie. Löschen jederzeit in „Meine Uploads“ oder mit dem Lösch-Link.</li>
    <li>Zur Missbrauchsabwehr speichern wir dein Konto und die IP als Prüfsumme (30 Tage).</li>
</ul><p class="up-muted"><a href="datenschutz.php#upload">Datenschutz</a></p></aside>

<div class="up-results sz-xl" id="up-results" aria-live="polite"><?php foreach ($results as $r) echo $resultCard($r); ?></div>

<section class="up-card sz-xl"><div class="up-row"><h2>🗂 Meine Uploads (<?php echo count($mine); ?>)</h2><span class="sp"></span><span class="up-muted"><?php echo $h(upl_human($used)); ?> von <?php echo $h(upl_human($quota)); ?></span></div>
<?php if (!$mine): ?><p class="up-muted">Noch nichts hochgeladen.</p><?php else: ?>
<ul class="up-mine">
<?php foreach ($mine as $m): $l = upl_configured() ? upl_links(upl_row((string)$m['id'])) : null; ?>
    <li class="up-item<?php echo $m['status'] === 'blocked' ? ' is-blocked' : ''; ?>">
        <?php if ($l && $l['thumb'] !== '' && $m['status'] === 'active'): ?><img src="<?php echo $h($l['thumb']); ?>" alt="Vorschau <?php echo $h($m['id']); ?>" loading="lazy" width="72" height="72"><?php else: ?><span class="up-ph" aria-hidden="true"><?php echo $m['status'] === 'blocked' ? '451' : '?'; ?></span><?php endif; ?>
        <div class="up-item-txt"><b data-no-i18n><?php echo $h($m['orig_name'] !== '' ? $m['orig_name'] : $m['id']); ?></b>
            <span class="up-muted"><?php echo $h(UPL_TYPE_NAMES[$m['ext']] ?? '') . ' · ' . $h(upl_human((int)$m['size'])) . ' · ' . $h(date('d.m.Y', (int)$m['created'])) . ' · läuft ab: ' . $h((int)$m['expires'] ? date('d.m.Y', (int)$m['expires']) : 'nie'); ?></span>
            <?php if ($m['status'] === 'blocked'): ?><span class="up-warn">Von der Moderation gesperrt<?php echo $m['mod_reason'] !== '' ? ': ' . $h($m['mod_reason']) : ''; ?> – Einspruch über <a href="moderation.php">Moderations-Hinweise</a>.</span><?php endif; ?>
        </div>
        <div class="up-item-act">
            <?php if ($l && $m['status'] === 'active'): ?><a class="btn btn-sm" href="<?php echo $h($l['viewer']); ?>" target="_blank" rel="noopener">Ansehen</a>
            <input type="hidden" id="upm-<?php echo $h($m['id']); ?>" value="<?php echo $h($l['direct']); ?>"><button type="button" class="btn btn-sm" data-copy="upm-<?php echo $h($m['id']); ?>" aria-label="Direktlink von <?php echo $h($m['id']); ?> kopieren">Link kopieren</button><?php endif; ?>
            <?php if ($m['status'] !== 'blocked'): /* gesperrt: nur die Moderation löscht (Beweissicherung) */ ?><form method="POST" action="upload.php" data-confirm="Upload <?php echo $h($m['id']); ?> endgültig löschen?"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?php echo $h($m['id']); ?>"><button class="btn btn-sm btn-danger" aria-label="Upload <?php echo $h($m['id']); ?> löschen">Löschen</button></form><?php endif; ?>
        </div>
    </li>
<?php endforeach; ?>
</ul><?php endif; ?>
</section>
<?php endif; ?>
</div>
</main>
<?php echo site_i18n_tags(); ?>
</body></html>
