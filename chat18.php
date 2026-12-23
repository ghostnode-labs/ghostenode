<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 🔞 GhostChat-Räume („🔞 GhostStrip Chat“) – Zustimmung zu den 18+-Räumen in GhostChat. Logik: inc/modules/chat18.php.
 * <title>🔞 GhostChat-Räume</title>
 * Darkroom-Tor: Inhalt (Raumliste, Link zum Space, Zustimmen) nur, wenn ch18_deny_reason($me, true) = '' (Verified 18+ mit eigenem
 * NSFW-Schalter, Zwei-Faktor auch für DIESE Anmeldung, Recht darkroom.access bei Sperre „hart“, Recht chat.access, kein Not-Aus, keine
 * Sperre). Sonst nur der Grund. Widerrufen geht immer (auch ohne 18+). Jede Aktion: POST + Formular-Schlüssel (guard_post), Audit-Log.
 * Nie im Menü/Register (PAGE_IGNORE), nie von Suchmaschinen.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/chat18.php';

$me = current_user();
if (!$me) { require_once __DIR__ . '/inc/modules/hebel18.php'; hb18_warn_exit($me, 'chat18.php'); header('Location: admin.php?next=chat18.php'); exit; }   // 🔞 Stufe 3: Gäste bekommen die Warnseite (kein Inhalt)
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');
header('X-Frame-Options: DENY');
$msg = ''; $bad = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    guard_post();   // angemeldet + gleiche Herkunft + Formular-Schlüssel
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'join') $msg = ch18_optin_set($me, true);
        elseif ($act === 'leave') $msg = ch18_optin_set($me, false);
        else throw new InvalidArgumentException('Unbekannte Aktion.');
    } catch (InvalidArgumentException $e) { $msg = $e->getMessage(); $bad = true; }
    catch (Throwable $e) { error_log('chat18.php: ' . $e->getMessage()); $msg = ch18_reason_text('fehler'); $bad = true; }
}
$why = ch18_deny_reason($me, true);
$opt = 0;
try { $opt = ch18_optin_time((int)$me['id']); } catch (Throwable $e) { $why = $why ?: 'fehler'; }
if ($why !== '' && $opt === 0 && $msg === '') { require_once __DIR__ . '/inc/modules/hebel18.php'; hb18_warn_exit($me, 'chat18.php'); }   // ohne Altersprüfung: Seite „403 · 18+“ (eigene Zustimmung zurücknehmen geht weiter)
$rooms = []; $space = ''; $stat = [];
if ($why === '') {
    try { $rooms = ch18_rooms(); $stat = ch18_status(); } catch (Throwable $e) { $rooms = []; }
    foreach ($rooms as $r) if ($r['kind'] === 'space' && ch18_room_id_ok((string)$r['room_id'])) $space = (string)$r['room_id'];
}
if (!function_exists('sitenav_service_urls')) require_once __DIR__ . '/inc/core/sitenav.php';
$web = (string)(sitenav_service_urls()['chat'] ?? '');
$web = preg_match('#^https://[a-z0-9.-]+/$#', $web) ? $web : '';
$noAcct = $why === '' && $opt > 0 && in_array((string)(int)$me['id'], (array)($stat['ohne_konto'] ?? []), true);
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>18+ GhostChat-Räume · GhostNode</title>
<meta name="robots" content="noindex, nofollow">
<?php echo emoji_favicon('sicherheit'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.c18{padding:0;display:block}
.c18-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.c18-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.c18-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.c18-grid{grid-template-columns:minmax(0,1fr)}}
.c18-grid>.sz-s{grid-column:span 1}.c18-grid>.sz-m{grid-column:span 2}.c18-grid>.sz-l{grid-column:span 3}.c18-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.c18-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.c18-grid>*{grid-column:1 / -1 !important}}
.c18-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.c18-card h1{margin:0 0 6px;font-size:1.5rem}.c18-card h2{margin:0 0 10px;font-size:1rem;color:var(--accent-gold);letter-spacing:.5px}
.c18-muted{color:var(--text-muted);font-size:.85rem;line-height:1.5}
.c18-row{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-top:12px}
.c18-row form{margin:0}
.c18-row .btn{min-height:44px}
.c18-msg{padding:10px 14px;border-left:3px solid var(--accent-gold);background:rgba(243,194,98,.08);margin:0;overflow-wrap:anywhere}
.c18-msg.bad{border-left-color:#ff5c5c}
.c18-list{margin:8px 0 0;padding-left:18px;font-size:.9rem;line-height:1.6;overflow-wrap:anywhere}
.c18-card a{color:var(--accent-cyan)}
.c18-card a:focus-visible,.c18-card button:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}
@media (prefers-contrast:more){.c18-muted{color:var(--text-color,#e2e8f0)}}
</style></head><body class="c18">
<main class="wrapper c18-wrap" id="main">
<div class="c18-grid nx-masonry">
<section class="c18-card sz-xl">
    <h1><?php echo gn_img('z6', 32); ?> GhostChat-Räume</h1>
    <p class="c18-muted" style="margin:0">Eigener Space „<?php echo e(CH18_NAME); ?>“ in GhostChat – nur für verifizierte Erwachsene, nur auf Einladung, Ende-zu-Ende-verschlüsselt, ohne Föderation. Eingeladen wird nur, wer hier zustimmt und durchs Darkroom-Tor kommt.</p>
</section>
<?php if ($msg !== ''): ?><section class="c18-card sz-xl" role="<?php echo $bad ? 'alert' : 'status'; ?>"><p class="c18-msg<?php echo $bad ? ' bad' : ''; ?>"><?php echo e($msg); ?></p></section><?php endif; ?>
<?php if ($why !== ''): ?>
<section class="c18-card sz-m">
    <h2>Kein Zugang</h2>
    <p class="c18-muted" style="margin:0"><?php echo e(ch18_reason_text($why)); ?></p>
    <?php if (in_array($why, ['zweifaktor', 'zweifaktor_anmeldung', 'sicherheit'], true)): ?><p class="c18-muted"><a href="<?php echo e(DR_2FA_SETUP); ?>">Zwei-Faktor / diese Anmeldung bestätigen</a></p><?php endif; ?>
</section>
<section class="c18-card sz-m">
    <h2>Zustimmung</h2>
    <?php if ($opt > 0): ?>
    <p class="c18-muted" style="margin:0">Du hast den 18+-Räumen zugestimmt. Solange du keinen Zugang hast, wirst du nicht eingeladen und aus allen Räumen entfernt.</p>
    <div class="c18-row"><form method="post" action="chat18.php"><?php echo csrf_field(); ?><input type="hidden" name="action" value="leave"><button class="btn">Zustimmung widerrufen</button></form></div>
    <?php else: ?><p class="c18-muted" style="margin:0">Keine Zustimmung – du bekommst keine Einladungen.</p><?php endif; ?>
</section>
<?php else: ?>
<section class="c18-card sz-m">
    <h2><?php echo $opt > 0 ? 'Du bist dabei' : 'Beitreten'; ?></h2>
    <?php if ($opt > 0): ?>
        <p class="c18-muted" style="margin:0">Zugestimmt am <?php echo e(date('d.m.Y H:i', $opt)); ?>. Die Einladungen findest du in GhostChat; neue Räume kommen automatisch dazu.</p>
        <?php if ($noAcct): ?><p class="c18-msg">Du hast noch kein GhostChat-Konto – melde dich einmal in GhostChat mit GhostID an, dann kommen die Einladungen beim nächsten Abgleich.</p><?php endif; ?>
        <div class="c18-row">
            <?php if ($web !== '' && $space !== ''): ?><a class="btn btn-gold" href="<?php echo e($web . '#/room/' . rawurlencode($space)); ?>" rel="noopener">Space in GhostChat öffnen</a><?php endif; ?>
            <form method="post" action="chat18.php"><?php echo csrf_field(); ?><input type="hidden" name="action" value="join"><button class="btn">Einladungen erneut senden</button></form>
            <form method="post" action="chat18.php" onsubmit="return confirm('Aus allen 18+-Räumen austreten und keine Einladungen mehr bekommen?')"><?php echo csrf_field(); ?><input type="hidden" name="action" value="leave"><button class="btn btn-danger">Austreten (Zustimmung widerrufen)</button></form>
        </div>
    <?php else: ?>
        <p class="c18-muted" style="margin:0">Mit „18+-Räume beitreten“ stimmst du zu, in die 18+-Räume eingeladen zu werden. Du kannst jederzeit austreten.</p>
        <div class="c18-row"><form method="post" action="chat18.php"><?php echo csrf_field(); ?><input type="hidden" name="action" value="join"><button class="btn btn-gold">18+-Räume beitreten</button></form></div>
    <?php endif; ?>
</section>
<section class="c18-card sz-m">
    <h2>Räume</h2>
    <?php $list = array_values(array_filter($rooms, fn($r) => $r['kind'] === 'room')); ?>
    <?php if (!$list): ?><p class="c18-muted" style="margin:0">Noch keine Räume eingerichtet.</p>
    <?php else: ?><ul class="c18-list"><?php foreach ($list as $r): ?><li><?php echo e((string)$r['name']); ?><?php echo $r['status'] !== 'aktiv' ? ' <span class="c18-muted">(' . e($r['status'] === 'wunsch' ? 'wird angelegt' : 'gerade nicht verfügbar') . ')</span>' : ''; ?></li><?php endforeach; ?></ul><?php endif; ?>
</section>
<?php endif; ?>
<section class="c18-card sz-xl">
    <h2>Gut zu wissen</h2>
    <ul class="c18-list">
        <li>Wer keinen Zugang mehr hat (Verified 18+ abgelaufen, NSFW-Schalter aus, Bann, Recht entzogen …) oder austritt, wird innerhalb einer Minute aus allen Räumen entfernt. Beim Not-Aus werden alle sofort entfernt.</li>
        <li><b>Nachrichten, die schon auf einem Gerät geladen sind, bleiben dort</b>, bis du sie in deinem Chat-Programm löschst (oder dich dort abmeldest) – das Entfernen aus einem Raum löscht keine Kopien auf Geräten.</li>
        <li>Neue Mitglieder sehen nur Nachrichten ab ihrem Beitritt. Die Räume sind Ende-zu-Ende-verschlüsselt und nicht mit anderen Servern verbunden; Brücken und Bots sind dort ausgeschlossen.</li>
        <li><a href="regeln18.php">Community-Regeln 18+</a> · <a href="daten18.php">18+: Privatsphäre & Daten</a></li>
    </ul>
</section>
</div>
</main>
</body></html>
