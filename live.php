<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 📺 GhostLive – der eigene Livestream (Logik: inc/modules/ghostlive.php). Zuschauen ohne Konto, nur jugendfrei, keine Aufzeichnung.
 * Senden nur mit Recht „live.stream“ und Zwei-Faktor-Anmeldung; der Stream-Schlüssel steht nur in der einen Antwort, die ihn erzeugt.
 * <title>GhostLive</title>
 */
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/ghostlive.php';
require_once __DIR__ . '/inc/modules/automod.php';
require_once __DIR__ . '/inc/core/uiicons.php';

$me = current_user();
$h = fn($v) => e((string)$v);
$field = fn(string $k) => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
$time = fn(int $ts) => (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone(GLIVE_TZ))->format('H:i');
$installed = glive_installed();

/** Kurzzeichen des sichtbaren Stands – ändert es sich, lädt die Seite neu (assets/js/live.js) */
$sig = function () use ($me, $installed): string {
    if (!$installed) return '0';
    $s = glive_state();
    $p = glive_phase($s);
    $live = $p === 'offen' && glive_online();
    $fest = $me && glive_is_real_owner($me) ? glive_fest_phase($me) : '';
    return ($live ? '1' : '0') . ($s && $p !== 'zu' ? ':' . substr(hash('sha256', $s['id']), 0, 8) : '') . ($me && $s && $s['uid'] === (int)$me['id'] ? ':' . $p : '') . ($fest !== '' ? ':f' . $fest : '');
};
if (isset($_GET['h'])) {   // Hinweise zum Eingang und ungefähre Zuschauerzahl: nur für die sendende Person des offenen Fensters
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $w = $installed ? glive_state() : null;
    $own = $me && empty($me['preview']) && $w && $w['uid'] === (int)$me['id'] && glive_phase($w) === 'offen';
    echo json_encode($own ? glive_input_info($w['modus']) : ['h' => [], 'z' => null], JSON_UNESCAPED_UNICODE);
    exit;
}
if (isset($_GET['s'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['s' => $sig()]);
    exit;
}

$key = ''; $fixed = ''; $error = ''; $done = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $act = $field('act');
    try {
        if ($act === 'report') {   // auch für Gäste: gleiche Herkunft (bzw. CSRF-Token) und Drosselung
            if (!same_origin_request()) { http_response_code(403); exit('Anfrage abgelehnt – bitte die Seite neu laden.'); }
            $done = glive_report($me, $field('reason'), $field('note'), client_ip());
        } else {
            guard_post();
            if ($act === 'open') {
                if ($field('rules') !== '1') throw new GliveError('Bitte die Regeln bestätigen.');
                $hours = $field('hours');   // nur ganze Zahl oder das feste Wort – alles andere fällt durch
                glive_open($me, $hours === GLIVE_UNLIMITED_WORD ? GLIVE_UNLIMITED_HOURS : (preg_match('/^[1-9][0-9]?$/D', $hours) ? (int)$hours : -1), $field('title'),
                    $field('modus') !== '' ? $field('modus') : 'obs', $field('klein') === '1');
                header('Location: live.php'); exit;
            }
            if ($act === 'close') { glive_close($me); header('Location: live.php'); exit; }
            if ($act === 'fest_neu' || $act === 'fest_weg') { glive_fest_request($me, substr($act, 5), $field('trennen') === '1'); header('Location: live.php#fest'); exit; }
            if ($act === 'fest_zeigen') { $fixed = glive_fest_take($me); }
            elseif ($act === 'key') { $key = glive_key($me); }
            else throw new GliveError('Unbekannte Aktion.');
        }
    } catch (GliveError $e) { $error = $e->getMessage(); }
}

header('Cache-Control: no-store');
$conf = glive_conf();
if ($installed) {
    $src = $conf['url'];
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: $src; media-src 'self' blob: $src; "
        . "connect-src 'self' $src; object-src 'none'; base-uri 'self'; frame-ancestors 'self'; form-action 'self'");
}
$s = $installed ? glive_state() : null;
$phase = $installed ? glive_phase($s) : 'zu';
$live = $phase === 'offen' && glive_online();
$sender = $me && glive_has($me, 'live.stream');
$mine = $me && $s && $s['uid'] === (int)$me['id'];
$why = $sender ? glive_stream_why($me) : '';
$mod = glive_may_moderate($me);
$css = (int)@filemtime(__DIR__ . '/assets/css/live.css');
$js = (int)@filemtime(__DIR__ . '/assets/js/live.js');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>GhostLive</title>
<meta name="description" content="Der Livestream von GhostNode – zuschauen ohne Konto.">
<?php echo emoji_favicon('ghostlive'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/live.css?v=<?php echo $css; ?>">
<?php if ($live): ?><script src="assets/vendor/hls.js-1.7.4/hls.min.js" defer></script><?php endif; ?>
<script src="assets/js/live.js?v=<?php echo $js; ?>" defer></script>
</head><body class="lv" data-sig="<?php echo $h($sig()); ?>"<?php echo $key !== '' || $fixed !== '' || !$installed ? ' data-still="1"' : ''; ?>>
<main class="lv-wrap" id="main">
<div class="lv-head">
    <h1>GhostLive</h1>
    <p class="lv-state" role="status"><span class="lv-dot<?php echo $live ? ' lv-on' : ''; ?>" aria-hidden="true"></span> <?php echo $live ? '<b>Jetzt live</b>' : '<span>Gerade ist nichts live.</span>'; ?></p>
</div>
<?php if ($error !== ''): ?><p class="lv-msg lv-error" role="alert"><?php echo $h($error); ?></p><?php endif; ?>
<?php if ($done !== ''): ?><p class="lv-msg lv-ok" role="status"><?php echo $h($done); ?></p><?php endif; ?>

<?php if (!$installed): ?>
    <div class="lv-grid"><section class="lv-card sz-xl">
        <h2>Noch nicht eingerichtet</h2>
        <p>Der Livestream-Dienst läuft auf diesem Server noch nicht.</p>
        <?php if (glive_is_top($me)): ?><p>Einrichten auf dem Server: <code data-no-i18n>ghostnode ghostlive install</code></p><?php endif; ?>
    </section></div>
<?php else: ?>
    <div class="lv-grid">
        <section class="lv-card sz-l lv-player" aria-label="Player">
            <?php if ($live): ?>
                <video id="lv-video" controls playsinline preload="none" poster="<?php echo $h(glive_thumb_url()); ?>" data-src="<?php echo $h(glive_hls_url()); ?>">Dein Browser kann das Video nicht abspielen.</video>
                <p class="lv-error" id="lv-fail" role="alert" hidden>Das Video lässt sich gerade nicht laden. Lade die Seite neu.</p>
                <noscript><p>Zum Abspielen braucht die Seite JavaScript. Die Adresse unten läuft auch in Programmen wie VLC.</p></noscript>
            <?php else: ?>
                <div class="lv-offline">
                    <video id="lv-off" muted loop playsinline preload="none" tabindex="-1" aria-label="GhostLive ist gerade offline." poster="assets/media/ghostlive-offline.jpg" data-src="assets/media/ghostlive-offline.mp4" width="1280" height="720"></video>
                    <button type="button" class="btn" id="lv-off-stop" hidden>Animation anhalten</button>
                </div>
                <p>Gerade ist nichts live.</p>
                <p class="lv-note">Die Seite meldet sich von selbst, sobald eine Sendung beginnt.</p>
            <?php endif; ?>
        </section>
        <section class="lv-card sz-s">
            <?php if ($live): ?>
                <h2 data-no-i18n><?php echo $h($s['titel'] !== '' ? $s['titel'] : 'GhostLive'); ?></h2>
                <p>Es sendet: <b data-no-i18n><?php echo $h($s['name']); ?></b></p>
                <details class="lv-report">
                    <summary class="btn"><?php echo gn_ui('flagge'); ?> <span>Melden</span></summary>
                    <form method="post" action="live.php">
                        <input type="hidden" name="act" value="report">
                        <label for="lv-reason">Grund</label>
                        <select id="lv-reason" name="reason" required><?php foreach (AM_REPORT_REASONS as $k => $label): ?><option value="<?php echo $h($k); ?>"><?php echo $h($label); ?></option><?php endforeach; ?></select>
                        <label for="lv-note">Was ist passiert? (freiwillig)</label>
                        <textarea id="lv-note" name="note" rows="3" maxlength="300"></textarea>
                        <button type="submit" class="btn">Meldung senden</button>
                    </form>
                </details>
            <?php else: ?>
                <h2>Über GhostLive</h2>
                <p>Ein Kanal von GhostNode. Zuschauen geht ohne Konto.</p>
            <?php endif; ?>
            <p class="lv-note">Nur jugendfreie Inhalte. Es wird nichts aufgezeichnet. <a href="datenschutz.php#ghostlive">Datenschutz</a></p>
        </section>

        <section class="lv-card sz-m">
            <h2>In VRChat ansehen</h2>
            <p>Diese Adresse in einen Video-Player der Welt einfügen:</p>
            <div class="lv-copy"><input type="text" id="lv-url" readonly value="<?php echo $h(glive_hls_url()); ?>" aria-label="Adresse für den Video-Player" data-no-i18n>
                <button type="button" class="btn" data-copy="lv-url" hidden><?php echo gn_ui('kopieren'); ?> <span>Kopieren</span></button></div>
            <ul>
                <li>In VRChat „Allow Untrusted URLs“ einschalten (Einstellungen → Komfort und Sicherheit).</li>
                <li>Für Live-Bilder braucht der Player der Welt meist AVPro.</li>
                <li>In öffentlichen Instanzen muss die Welt die Adresse zusätzlich erlauben.</li>
            </ul>
        </section>

        <?php if ($sender): ?>
        <section class="lv-card sz-m" id="senden">
            <h2>Selbst senden</h2>
            <?php if ($why !== ''): ?>
                <p class="lv-warn" role="status"><?php echo $h($why); ?></p>
                <?php if (empty($me['preview'])): ?><p><a href="admin.php?tab=account#tfa-session">Zwei-Faktor und Anmeldung im Konto</a></p><?php endif; ?>
                <?php if ($mine && $phase !== 'zu'): ?><form method="post" action="live.php"><input type="hidden" name="act" value="close"><button type="submit" class="btn">Sendung beenden</button></form><?php endif; ?>
            <?php elseif ($phase !== 'zu' && !$mine): ?>
                <p>Gerade sendet jemand anderes. GhostLive hat nur einen Kanal.</p>
            <?php elseif ($phase === 'wartet'): ?>
                <p role="status">Der Server öffnet dein Sendefenster. Das dauert höchstens eine Minute.</p>
                <form method="post" action="live.php"><input type="hidden" name="act" value="close"><button type="submit" class="btn">Abbrechen</button></form>
            <?php elseif ($phase === 'offen'): ?>
                <?php if ($s['ub']): ?>
                    <p>Dein Sendefenster ist offen – <b>unbegrenzt</b>.</p>
                <?php else: ?>
                    <p>Dein Sendefenster ist offen bis <b data-no-i18n><?php echo $time($s['bis']); ?></b> Uhr.</p>
                    <p>Restzeit: <b data-no-i18n data-rest="<?php echo max(0, $s['bis'] - glive_now()); ?>"><?php echo $h(glive_rest($s['bis'])); ?></b></p>
                <?php endif; ?>
                <p class="lv-note">Kommt 60 Minuten lang kein Bild an, schließt sich das Fenster. Kurze Abbrüche schaden nicht.</p>
                <label for="lv-obs">OBS: Server</label>
                <div class="lv-copy"><input type="text" id="lv-obs" readonly value="<?php echo $h(glive_obs_server()); ?>" data-no-i18n>
                    <button type="button" class="btn" data-copy="lv-obs" hidden><?php echo gn_ui('kopieren'); ?> <span>Kopieren</span></button></div>
                <?php if ($key !== ''): ?>
                    <label for="lv-key">Stream-Schlüssel (nur jetzt sichtbar)</label>
                    <div class="lv-copy"><input type="text" id="lv-key" readonly value="<?php echo $h($key); ?>" autocomplete="off" spellcheck="false" data-no-i18n>
                        <button type="button" class="btn" data-copy="lv-key" hidden><?php echo gn_ui('kopieren'); ?> <span>Kopieren</span></button></div>
                    <p class="lv-warn">Trage ihn jetzt in OBS ein und zeige ihn niemandem. Nach dem Verlassen dieser Seite ist er nicht mehr abrufbar.</p>
                <?php elseif (glive_is_real_owner($me) && !$s['einmal'] && glive_fest_in_window()): ?>
                    <p>Dein fester Schlüssel gilt in diesem Fenster. In OBS ist nichts zu ändern.</p>
                    <form method="post" action="live.php"><input type="hidden" name="act" value="key"><button type="submit" class="btn"><?php echo gn_ui('schluessel'); ?> <span>Stream-Schlüssel anzeigen</span></button></form>
                    <p class="lv-note">Ein Einmal-Schlüssel ersetzt den festen Schlüssel für dieses Fenster.</p>
                <?php else: ?>
                    <form method="post" action="live.php"><input type="hidden" name="act" value="key"><button type="submit" class="btn btn-gold"><?php echo gn_ui('schluessel'); ?> <span>Stream-Schlüssel anzeigen</span></button></form>
                    <p class="lv-note">Jeder neue Schlüssel ersetzt den vorigen.</p>
                <?php endif; ?>
                <?php $inf = GLIVE_MODE_INFO[$s['modus']]; $now = glive_input_info($s['modus']); ?>
                <p><span>Bildqualität:</span> <b><?php echo $h(GLIVE_MODES[$s['modus']]); ?></b><?php if ($s['klein']): ?> <span>mit kleiner Stufe (480p)</span><?php endif; ?></p>
                <p id="lv-viewers"<?php echo $now['z'] === null ? ' hidden' : ''; ?>><span>Es schauen ungefähr zu:</span> <b data-no-i18n id="lv-viewers-n"><?php echo (int)$now['z']; ?></b></p>
                <ul class="lv-hints" id="lv-hints" role="status"<?php echo $now['h'] ? '' : ' hidden'; ?>><?php foreach ($now['h'] as $x): ?><li><?php echo $h($x); ?></li><?php endforeach; ?></ul>
                <ul>
                    <li>Video: H.264 (kein HEVC oder AV1), 8 Bit 4:2:0, konstante Bitrate (CBR), Keyframe alle 2 Sekunden.</li>
                    <li><span>Auflösung in OBS:</span> <span><?php echo $h($inf[1]); ?></span></li>
                    <li><span>Video-Bitrate in OBS:</span> <span data-no-i18n><?php echo $h($inf[2]); ?></span></li>
                    <li>Ton ist nötig: AAC, 128–160 kbit/s. Ohne Tonspur startet die Sendung nicht.</li>
                    <li>Über 8000 kbit/s wird die Verbindung getrennt.</li>
                </ul>
                <form method="post" action="live.php"><input type="hidden" name="act" value="close"><button type="submit" class="btn btn-danger">Sendung beenden</button></form>
            <?php else: ?>
                <?php $ended = $mine && $s ? glive_end_text($s) : ''; if ($ended !== ''): ?><p class="lv-warn" role="status"><?php echo $h($ended); ?></p><?php endif; ?>
                <form method="post" action="live.php" class="lv-form">
                    <input type="hidden" name="act" value="open">
                    <label for="lv-title">Titel (freiwillig, für alle sichtbar)</label>
                    <input type="text" id="lv-title" name="title" maxlength="<?php echo GLIVE_TITLE_MAX; ?>">
                    <fieldset class="lv-seg">
                        <legend>Sendedauer</legend>
                        <?php foreach (GLIVE_HOURS as $n): ?><label><input type="radio" name="hours" value="<?php echo $n; ?>"<?php echo $n === GLIVE_HOURS_DEFAULT ? ' checked' : ''; ?>> <span data-no-i18n><?php echo $n . ' h'; ?></span></label><?php endforeach; ?>
                        <?php if (glive_may_unlimited($me)): ?><label><input type="radio" name="hours" value="<?php echo GLIVE_UNLIMITED_WORD; ?>"> <span>Unbegrenzt</span></label><?php endif; ?>
                    </fieldset>
                    <?php if (glive_may_unlimited($me)): ?><p class="lv-note">„Unbegrenzt“ endet spätestens nach 7 Tagen.</p><?php endif; ?>
                    <?php if (glive_module_old()): ?><p class="lv-warn" role="status"><?php echo $h(GLIVE_OLD_TEXT); ?></p><?php endif; ?>
                    <?php if (glive_module_modes()): ?>
                    <fieldset class="lv-seg">
                        <legend>Bildqualität</legend>
                        <?php foreach (GLIVE_MODES as $k => $label): ?><label><input type="radio" name="modus" value="<?php echo $k; ?>"<?php echo $k === 'obs' ? ' checked' : ''; ?>> <span><?php echo $h($label); ?></span></label><?php endforeach; ?>
                    </fieldset>
                    <ul class="lv-modes"><?php foreach (GLIVE_MODES as $k => $label): ?><li><b><?php echo $h($label); ?>:</b> <span><?php echo $h(GLIVE_MODE_INFO[$k][0]); ?></span></li><?php endforeach; ?></ul>
                    <label class="lv-check"><input type="checkbox" name="klein" value="1"> <span>Bei „Wie in OBS“: zusätzlich eine kleine Stufe (480p) für langsames Internet.</span></label>
                    <?php endif; ?>
                    <label class="lv-check"><input type="checkbox" name="rules" value="1" required> <span>Ich sende nur Jugendfreies, nur Musik, die ich streamen darf, und nur Menschen, die damit einverstanden sind. Mein Anzeigename ist für alle sichtbar.</span></label>
                    <button type="submit" class="btn btn-gold">Sendefenster öffnen</button>
                </form>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if (glive_is_real_owner($me)): $since = glive_fest_since(); $fp = glive_fest_phase($me); $why2 = glive_fest_why($me, 'neu'); $cut = glive_fest_in_window(); ?>
        <section class="lv-card <?php echo $mod && $s && $phase !== 'zu' && !$mine ? 'sz-l' : 'sz-xl'; ?>" id="fest">
            <h2>Fester Stream-Schlüssel</h2>
            <p>Nur für dein Konto: OBS muss nicht jedes Mal neu eingestellt werden. Er wirkt nur, solange dein Sendefenster offen ist.</p>
            <?php if ($since > 0): ?><p>Eingerichtet am: <b data-no-i18n><?php echo (new DateTimeImmutable('@' . $since))->setTimezone(new DateTimeZone(GLIVE_TZ))->format('d.m.Y H:i'); ?></b></p>
            <?php else: ?><p>Noch nicht eingerichtet.</p><?php endif; ?>
            <?php if ($fixed !== ''): ?>
                <label for="lv-fest">Fester Stream-Schlüssel (nur jetzt sichtbar)</label>
                <div class="lv-copy"><input type="text" id="lv-fest" readonly value="<?php echo $h($fixed); ?>" autocomplete="off" spellcheck="false" data-no-i18n>
                    <button type="button" class="btn" data-copy="lv-fest" hidden><?php echo gn_ui('kopieren'); ?> <span>Kopieren</span></button></div>
                <p class="lv-warn">Trage ihn jetzt in OBS ein und zeige ihn niemandem. Er gilt ab deinem nächsten Sendefenster.</p>
            <?php elseif ($fp === 'wartet'): ?><p role="status">Der Server bearbeitet deinen Wunsch. Das dauert höchstens eine Minute.</p>
            <?php elseif ($fp === 'bereit'): ?>
                <form method="post" action="live.php"><input type="hidden" name="act" value="fest_zeigen"><button type="submit" class="btn btn-gold"><?php echo gn_ui('schluessel'); ?> <span>Neuen Schlüssel einmal anzeigen</span></button></form>
            <?php elseif ($fp === 'abgelehnt'): ?><p class="lv-warn" role="status">Der Server hat den Wunsch abgelehnt.</p>
            <?php elseif ($fp === 'zuschnell'): ?><p class="lv-warn" role="status">Zu schnell hintereinander – bitte eine Minute warten.</p>
            <?php elseif ($fp === 'speicher'): ?><p class="lv-warn" role="status">Der Server konnte den Schlüssel nicht speichern. Ist auf dem Server noch Platz?</p>
            <?php elseif ($fp === 'fehler'): ?><p class="lv-warn" role="status">Der Server konnte den Wunsch nicht prüfen. Bitte noch einmal versuchen.</p>
            <?php elseif ($fp === 'stumm'): ?><p class="lv-warn" role="status">Der Server-Dienst hat nicht geantwortet.</p>
            <?php endif; ?>
            <?php if ($fp !== 'wartet'): ?>
                <?php if ($why2 !== ''): ?><p class="lv-warn" role="status"><?php echo $h($why2); ?></p>
                <?php else: ?>
                    <form method="post" action="live.php">
                        <input type="hidden" name="act" value="fest_neu">
                        <?php if ($cut): ?><label class="lv-check"><input type="checkbox" name="trennen" value="1" required> <span>Mein Sendefenster wird dabei geschlossen und die laufende Sendung getrennt.</span></label><?php endif; ?>
                        <button type="submit" class="btn"><?php echo $since > 0 ? 'Schlüssel erneuern' : 'Festen Schlüssel erzeugen'; ?></button>
                    </form>
                <?php endif; ?>
                <?php if ($since > 0 && glive_fest_why($me, 'weg') === ''): ?>
                    <form method="post" action="live.php">
                        <input type="hidden" name="act" value="fest_weg">
                        <?php if ($cut): ?><label class="lv-check"><input type="checkbox" name="trennen" value="1" required> <span>Mein Sendefenster wird dabei geschlossen und die laufende Sendung getrennt.</span></label><?php endif; ?>
                        <button type="submit" class="btn btn-danger">Schlüssel löschen</button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if ($mod && $s && $phase !== 'zu' && !$mine): ?>
        <section class="lv-card sz-s">
            <h2>Moderation</h2>
            <p>Sendefenster von <b data-no-i18n><?php echo $h($s['name']); ?></b></p>
            <?php if ($s['ub']): ?><p>Ende: <b>unbegrenzt</b></p>
            <?php else: ?><p>Ende: <b data-no-i18n><?php echo $time($s['bis']); ?></b> Uhr</p><?php endif; ?>
            <?php if (twofa_session_2fa($me)): ?><form method="post" action="live.php"><input type="hidden" name="act" value="close"><button type="submit" class="btn btn-danger">Sendung beenden</button></form>
            <?php else: ?><p class="lv-warn">Zum Beenden bitte mit Zwei-Faktor anmelden.</p><?php endif; ?>
            <p class="lv-note"><a href="admin.php?tab=ghostlive">Not-Stopp in der Zentrale</a></p>
        </section>
        <?php endif; ?>
    </div>
<?php endif; ?>
</main>
</body></html>
