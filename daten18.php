<?php
declare(strict_types=1);
/**
 * 9.4 🔞 18+: Privatsphäre & Daten – Ein-Klick-Privat (alle Geräte), Export aller 18+-Daten als verschlüsselte Datei, Löschen.
 * <title>18+: Privatsphäre & Daten</title>
 * Nur angemeldet und mit verbundenem VRChat-Konto. Zeigt nie 18+-Inhalte, nur Anzahlen – Löschen und Privat gehen deshalb auch,
 * wenn NSFW aus oder die Altersbestätigung abgelaufen ist (eigene Daten löschen geht immer). Jede Aktion: POST + CSRF (guard_post),
 * Löschen zusätzlich mit Haken + eingetipptem „LÖSCHEN“. Logik: inc/modules/adult94.php.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/adult94.php';
require_once __DIR__ . '/inc/modules/botsso.php';
require_once __DIR__ . '/inc/modules/darkroom.php';   // Datenschutz-Karte, nur hinter dem Tor des Dienstes
require_once __DIR__ . '/inc/modules/auszeit18.php';   // 18+-Auszeit: Einstellung hier; gesperrt → Startseite (az18_enforce, außer Ein-Klick-Privat)

$me = current_user();
require_once __DIR__ . '/inc/modules/hebel18.php';
if (!$me) { hb18_warn_exit($me, 'daten18.php'); header('Location: admin.php?next=daten18.php'); exit; }   // 🔞 Stufe 3: Gäste bekommen die Warnseite
guard_post();
$uid = (int)$me['id'];
$va = vrc_account($uid);
$vid = strtolower((string)($va['vrc_id'] ?? ''));
if (!nx_uid_ok($vid)) $vid = '';
require_once __DIR__ . '/inc/modules/age18acc.php';
$msg = ''; $bad = false;
/** 18+-Protokoll: Details nur ins 18+-Protokoll (log_record_nsfw) – im allgemeinen Audit steht nur „🔞 ***“ */
function d18_log(string $action, array $me, string $detail = '', string $level = 'info'): void {
    try { require_once __DIR__ . '/inc/core/logs.php'; log_record_nsfw('18+: ' . $action, ['actor_id' => (int)$me['id'], 'actor' => (string)($me['username'] ?? ''), 'detail' => $detail, 'level' => $level]); }
    catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
}
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'private_on') $act = A94_PRIVATE_ON_ACT;   // alter Name (offene Seiten) – ohne 2FA-Ausnahme
        if (in_array($act, [A94_PRIVATE_ON_ACT, 'private_off'], true)) {
            a94_private_person($uid, $act === A94_PRIVATE_ON_ACT, 'web');   // alle eigenen Kennungen (GhostID, Webseite, App) – geht auch ohne VRChat-Konto
            d18_log('Ein-Klick-Privat ' . ($act === A94_PRIVATE_ON_ACT ? 'an' : 'aus'), $me);
            $msg = $act === A94_PRIVATE_ON_ACT ? 'Privat ist an – 18+ ist auf der Webseite aus, deine Apps übernehmen es in wenigen Minuten.' : 'Privat auf der Webseite beendet (deine Geräte beendest du je Gerät).';
        } elseif ($act === 'az18_set') {
            try { $m = az18_set($me, (string)($_POST['az18_min'] ?? ''), !empty($_POST['az18_ok'])); }
            catch (InvalidArgumentException $e) { throw new NxError($e->getMessage()); }
            $msg = $m === 0 ? '18+-Auszeit ist aus – du bist selbst verantwortlich, wer an deinen PC geht.' : '18+-Auszeit: Sperre nach ' . $m . ' Minuten ohne Aktivität.';
        } elseif ($act === 'g18f_revoke') {   // eigene Freigaben zurücknehmen – geht immer (kein 18+-Tor)
            require_once __DIR__ . '/inc/modules/gwfeed.php';
            gwf_share_revoke_all($me);
            $msg = 'Freigabe zurückgenommen – wirkt ab dem nächsten Abruf.';
        } elseif ($act === 'export') {
            $data = a94_collect($uid, $vid);
            require_once __DIR__ . '/inc/modules/gwfeed.php';
            if (($x = gwf_export($me)) !== null) { $data['data']['gwf'] = $x; $data['areas'][] = 'gwf'; }
            $bin = a94_seal($data, (string)($_POST['pass'] ?? ''));
            d18_log('Daten exportiert', $me);
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="ghostnode-18plus-' . date('Y-m-d') . '.gn18"');
            header('Content-Length: ' . strlen($bin));
            echo $bin;
            exit;
        } elseif ($act === 'delete') {
            if (empty($_POST['sure']) || mb_strtoupper(trim((string)($_POST['confirm'] ?? ''))) !== 'LÖSCHEN') throw new NxError('Zum Löschen den Haken setzen und „LÖSCHEN“ eintippen.');
            $n = a94_delete($uid, $vid, 'web');
            d18_log('alle 18+-Daten gelöscht', $me, implode(', ', array_keys($n)), 'warn');
            $msg = 'Gelöscht: ' . (array_sum($n) ?: 0) . ' Einträge. NSFW ist aus. Deinen Altersstatus verwaltest du auf „Mein Bereich“.';
        } else throw new NxError('Unbekannte Aktion.');
    } catch (NxError $e) { $msg = $e->getMessage(); $bad = true; }
}
if (az18_blocked($uid)) { header('Location: index.php', true, 303); exit; }   // nach Ein-Klick-Privat während der Auszeit: nichts von hier zeigen
$priv = acc18_private($uid);
$counts = a94_counts($uid, $vid);
$v18 = botsso_verified18($me);
// „Ansicht als Rolle“: Speichern/Export/Löschen nur ansehen (die Sperre lehnt sie ohnehin ab) – „Jetzt privat“ und Freigaben zurück gehen
$dis = vo_active() ? ' disabled' : '';
$roHint = vo_active() ? '<p class="a94-muted">' . e(VO_MSG) . '</p>' : '';
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>18+: Privatsphäre & Daten · GhostNode</title>
<meta name="robots" content="noindex">
<?php echo emoji_favicon('sicherheit'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.a94{padding:0;display:block}
.a94-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.a94-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.a94-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.a94-grid{grid-template-columns:minmax(0,1fr)}}
.a94-grid>.sz-s{grid-column:span 1}.a94-grid>.sz-m{grid-column:span 2}.a94-grid>.sz-l{grid-column:span 3}.a94-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.a94-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.a94-grid>*{grid-column:1 / -1 !important}}
.a94-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.a94-card h1{margin:0 0 6px;font-size:1.5rem}.a94-card h2{margin:0 0 10px;font-size:1rem;color:var(--accent-gold);letter-spacing:.5px}
.a94-muted{color:var(--text-muted);font-size:.85rem;line-height:1.5}
.a94-row{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-top:10px}
.a94-row input[type=password],.a94-row input[type=text]{flex:1;min-width:0;min-height:36px;box-sizing:border-box}
.a94-row select{min-height:36px;min-width:0}
@media (max-width:519px){.a94-row input[type=password],.a94-row input[type=text]{flex-basis:100%}}
.a94-msg{padding:10px 14px;border-left:3px solid var(--accent-gold);background:rgba(243,194,98,.08);margin:0;overflow-wrap:anywhere}
.a94-msg.bad{border-left-color:#ff5c5c}
.a94-list{margin:8px 0 0;padding-left:18px;font-size:.9rem;line-height:1.6;overflow-wrap:anywhere}
.a94-check{display:flex;gap:8px;align-items:flex-start;font-size:.9rem;min-height:28px;margin-top:8px}
.a94-check input{margin-top:3px;min-width:18px;min-height:18px}
.a94-card a{color:var(--accent-cyan)}
.a94-card a:focus-visible,.a94-card button:focus-visible,.a94-card input:focus-visible,.a94-card select:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}
</style></head><body class="a94">
<main class="wrapper a94-wrap" id="main">
<div class="a94-grid nx-masonry">
<section class="a94-card sz-xl">
    <h1><?php echo gn_img('z7', 32); ?> 18+: Privatsphäre & Daten</h1>
    <p class="a94-muted" style="margin:0">Deine 18+-Grenzen und Einstellungen liegen nicht hier, sondern Ende-zu-Ende-verschlüsselt in deinen Apps – die Webseite sieht davon nur Zufallsdaten. Hier steuerst du „Privat“ für alle Geräte und verwaltest, was die Webseite selbst an 18+-Daten zu deinem Konto hat.</p>
</section>
<?php if ($msg !== ''): ?><section class="a94-card sz-xl" role="status"><p class="a94-msg<?php echo $bad ? ' bad' : ''; ?>"><?php echo e($msg); ?></p></section><?php endif; ?>
<?php if ($vid === ''): ?>
<section class="a94-card sz-xl"><h2>Kein VRChat-Konto verbunden</h2><p class="a94-muted">18+-Daten gehören zu deinem Nexus-Konto (VRChat-ID). Verbinde VRChat im Dashboard bzw. in VRC Nexus. Daten der NSFW-Galerie dieser GhostID: <?php echo (int)array_sum(array_intersect_key($counts, array_flip(['nsfw_favs', 'nsfw_saved', 'nsfw_sfav', 'nsfw_age']))); ?> Einträge.</p></section>
<?php endif; ?>
<section class="a94-card sz-m">
    <h2>Ein-Klick-Privat (alle Geräte)</h2>
    <p class="a94-muted">Blendet 18+ hier aus, deine Partner sehen dich als „nicht verfügbar“, und VRC Nexus auf PC, Laptop, Uhr und Handy schaltet in den Privat-Modus. Beenden geht je Gerät – hier nur für die Webseite.</p>
    <form method="post" class="a94-row">
        <?php if ($priv): ?><input type="hidden" name="action" value="private_off"><span>🕶 <b>Privat ist an</b></span><button class="btn"<?php echo $dis; ?>>Privat hier beenden</button>
        <?php else: ?><input type="hidden" name="action" value="a94_private_on"><button class="btn btn-gold">Jetzt privat</button><?php endif; ?>
    </form>
</section>
<?php echo az18_settings_card($me); ?>
<section class="a94-card sz-m">
    <h2>Was die Webseite zu dir hat</h2>
    <?php if ($counts): ?><ul class="a94-list"><?php
        $lbl = ['medien_ablage' => 'Medien-Ablage (Aufträge)', 'account' => 'Nexus-Konto (NSFW-Schalter, Privat)', 'toy_links' => 'Partner-Verbindungen (Fernsteuerung)', 'toy_log' => 'Fernsteuer-Protokoll', 'toy_rate' => 'Fernsteuer-Bremse', 'adult_couples' => 'Paar-Profil', 'adult_templates' => 'eigene 18+-Vorlagen', 'adult_tpl_votes' => 'Bewertungen von Vorlagen', 'adult_req_limits' => 'Grenzen in 18+-Anfragen', 'adult_clubs' => 'Mitgliedschaften in 18+-Clubs', 'nsfw_favs' => 'Galerie-Favoriten', 'nsfw_saved' => 'gespeicherte Galerie-Suchen', 'nsfw_sfav' => 'Such-Favoriten', 'nsfw_age' => 'Galerie-Altersbestätigung', 'g18_vault' => 'Tresor-Blöcke (nur verschlüsselt)', 'g18_consent' => 'Einwilligungen je Funktion', 'g18_optin' => 'Bereich eingeschaltet', 'g18_keys' => 'Schlüssel zum Teilen (nur öffentlicher Teil)', 'g18_share' => 'geteilte Blöcke (nur verschlüsselt)', 'g18_kink_match' => 'Einträge für den Abgleich', 'g18_match_optin' => 'Abgleich-Zustimmungen', 'g18_profile_show' => 'Feld-Freigabe des Ghost18Profils', 'g18_toys' => 'Spielzeug-Einstellungen', 'g18_remote' => 'Fern-Höchststärke', 'g18_tlang' => 'gewählte Textfassung', 'g18_remote_grant' => 'Fernsteuer-Freigaben', 'g18_remote_tok' => 'Live-Anmeldungen der Fernsteuerung'];
        foreach ($counts as $k => $c) echo '<li>' . e($lbl[$k] ?? $k) . ': ' . (int)$c . '</li>'; ?></ul>
    <?php else: ?><p class="a94-muted">Keine 18+-Daten gespeichert.</p><?php endif; ?>
</section>
<?php require_once __DIR__ . '/inc/modules/ghost18feed.php'; if (g18f_has_share($me)): ?>
<section class="a94-card sz-m">
    <h2>Meine Freigaben</h2>
    <p class="a94-muted">Deine Freigaben zum Zeigen deiner Beiträge bleiben bestehen, bis du sie zurücknimmst.</p>
    <form method="post" class="a94-row"><?php echo csrf_field(); ?><input type="hidden" name="action" value="g18f_revoke"><button class="btn">Auch meine Freigaben zurücknehmen</button></form>
</section>
<?php endif; ?>
<section class="a94-card sz-m">
    <h2>Exportieren (verschlüsselt)</h2>
    <p class="a94-muted">Alle oben gezählten Daten als Datei, verschlüsselt mit einem Passwort, das du hier wählst (mind. 10 Zeichen, wird nicht gespeichert). Gleiches Format wie der Export in VRC Nexus.</p>
    <form method="post" class="a94-row"><input type="hidden" name="action" value="export">
        <input type="password" name="pass"<?php echo $dis; ?> minlength="10" required autocomplete="new-password" placeholder="Export-Passwort" aria-label="Export-Passwort (mindestens 10 Zeichen)">
        <button class="btn"<?php echo $dis; ?>>Exportieren</button></form>
    <?php echo $roHint; ?>
</section>
<section class="a94-card sz-m">
    <h2>Alle 18+-Daten löschen</h2>
    <p class="a94-muted">Löscht Partner-Verbindungen, Fernsteuer-Protokoll, Paar-Profil, eigene 18+-Vorlagen, Bewertungen und eigene Meldungen, Grenzen in Anfragen, 18+-Club-Mitgliedschaften, Galerie-Daten sowie Tresor, Einwilligungen und Einschalt-Zustand von Ghost18, und schaltet NSFW aus. Dein Altersstatus bleibt (verwaltest du unter „Mein Bereich“). Meldungen anderer über deine Vorlagen bleiben als Beleg für die Moderation – ohne Bezug zu dir; von der Moderation gesperrte Inhalte bleiben nur als Prüfsumme gesperrt. Das Sicherheitsprotokoll behält die VRChat-ID zu Meldungen auf Minderjährige und zu erneut hochgeladenen gesperrten Inhalten bis zu 365 Tage (Voreinstellung der Protokoll-Frist). Nicht rückgängig zu machen; Server-Sicherungen werden nach 14 Tagen überschrieben.</p>
    <form method="post"><input type="hidden" name="action" value="delete">
        <label class="a94-check"><input type="checkbox" name="sure" value="1" required<?php echo $dis; ?>> Ich möchte alle meine 18+-Daten auf GhostNode endgültig löschen.</label>
        <div class="a94-row"><input type="text" name="confirm"<?php echo $dis; ?> required autocomplete="off" placeholder="LÖSCHEN" aria-label="Zum Bestätigen LÖSCHEN eintippen"><button class="btn btn-danger"<?php echo $dis; ?>>Endgültig löschen</button></div></form>
    <?php echo $roHint; ?>
</section>
<?php echo dr_daten18_card($me); ?>
<?php if (setting('gwf_on', '0') === '1'): ?>
<section class="a94-card sz-m"><h2>Meldungen in „Beiträge“</h2>
<p class="a94-muted">Wird ein Beitrag gemeldet, speichern wir Quelle, Nummer, Konto, Grund, Notiz und Zeitpunkte. Die 18+-Moderation sieht dabei beide Kontonamen (GhostSocials und Webseite).</p>
<p class="a94-muted">Der Inhalt bleibt bis zur Entscheidung erhalten, höchstens 90 Tage, auch wenn du ihn löschst. Bei „möglicherweise minderjährig“ wird nie eine Bildkopie angelegt: nur ein Nachweis ohne Bild (Prüfsumme, Typ, Größe). Ohne Entscheidung wird das Original nach 7 Tagen gelöscht, außer eine Behörde ist verständigt. In den Sicherungen des Servers können gemeldete Inhalte bis zu deren Ablauf stehen. Bei gemeldeten Beiträgen gilt diese Ablage auch ohne deine eigene Freigabe. Löschst du selbst einen Community-Beitrag, zu dem „möglicherweise minderjährig“ offen ist, ist er sofort für alle weg; das Original wird erst nach der Frist von 7 Tagen endgültig gelöscht.</p>
</section>
<?php endif; ?>
<?php if ($v18): ?>
<section class="a94-card sz-m" data-no-i18n>
    <h2>GhostBot auf Discord</h2>
    <p class="a94-muted">Ansehen und löschen kannst du dort mit <b>/meine-daten</b>; Angaben aus dem geschützten Bereich zeigt der Befehl nur in einem altersbeschränkten Kanal nach der Verifizierung. Beim Löschen bleiben: deine Pause „Rot“ (bis du sie selbst aufhebst), eine laufende Safeword-Pause (bis sie endet), die Zuordnung der vom Bot vergebenen Rolle (solange du sie hast) und das Protokoll der Moderation (höchstens 12 Monate und 200 Einträge).</p>
</section>
<?php endif; ?>
<section class="a94-card sz-xl">
    <p class="a94-muted" style="margin:0"><?php if ($v18): ?><a href="regeln18.php">Community-Regeln 18+</a> · <a href="chat18.php">18+ GhostChat-Räume</a> · <?php endif; ?><a href="me.php#age">Altersstatus in „Mein Bereich“</a> · Daten in der App: VRC Nexus → 18+ → 18+-Zentrale → Export & Löschen.</p>
</section>
</div>
</main>
</body></html>
