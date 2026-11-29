<?php
declare(strict_types=1);
/**
 * 9.3 Kollaborations-Suche – Leute für Projekte finden (Modelling, Rigging, Scripting, Welten-Bau, Kunst, Musik, Testen …).
 * <title>Kollab-Suche</title>
 *   collab.php                 Liste mit Filtern (Rolle, Vergütung, Suche, Sortierung) – auch für Gäste lesbar
 *   collab.php?id=N            Gesuch ansehen; angemeldet: Kontaktanfrage schicken, melden; eigenes: Anfragen annehmen/ablehnen, bearbeiten, schließen, verlängern, löschen
 *   collab.php?new=1 | edit=N  Gesuch anlegen / bearbeiten (angemeldet)
 *   collab.php?mine=1          eigene Gesuche in jedem Status
 * Logik und Regeln (Ablauf 60 Tage, Ratenbegrenzung, Meldungen, Datenschutz): inc/modules/collab.php. Moderation: Admin → 🤝 Kollab-Suche (Recht collab.moderate).
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/collab.php';

$me = current_user();
$uid = $me ? (int)$me['id'] : 0;
$flash = function (string $k = '', string $v = '') { if ($k !== '' && session_status() === PHP_SESSION_ACTIVE) $_SESSION['cb_flash'] = [$k, $v]; };
$back = function (string $q) { header('Location: collab.php' . ($q !== '' ? '?' . $q : '')); exit; };

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    guard_post();   // angemeldet + gleiche Herkunft
    $act = (string)($_POST['action'] ?? ''); $id = (int)($_POST['id'] ?? 0);
    try {
        switch ($act) {
            case 'save':
                if ($id > 0) { cb_update($uid, $id, $_POST); $flash('ok', 'Gesuch gespeichert.'); }
                else { $id = cb_create($uid, $_POST); $p = cb_row($id); $flash('ok', ($p['status'] ?? '') === 'review' ? 'Gesuch angelegt – es wird kurz von der Moderation geprüft, bevor es öffentlich erscheint.' : 'Gesuch veröffentlicht – es läuft nach ' . CB_DAYS . ' Tagen ab.'); }
                $back('id=' . $id);
            case 'owner': $flash('ok', cb_owner_act($uid, $id, (string)($_POST['do'] ?? ''))); $back(($_POST['do'] ?? '') === 'delete' ? 'mine=1' : 'id=' . $id);
            case 'request': cb_request($uid, $id, (string)($_POST['message'] ?? ''), (string)($_POST['contact'] ?? '')); $flash('ok', 'Anfrage gesendet. Sobald sie angenommen wird, siehst du hier den Kontakt.'); $back('id=' . $id);
            case 'answer': $flash('ok', cb_request_answer($uid, (int)($_POST['rid'] ?? 0), ($_POST['accept'] ?? '') === '1')); $back('id=' . $id);
            case 'withdraw': $flash('ok', cb_request_withdraw($uid, (int)($_POST['rid'] ?? 0))); $back('id=' . $id);
            case 'report': $flash('ok', cb_report($uid, $id, (string)($_POST['reason'] ?? ''), (string)($_POST['note'] ?? ''))); $back('id=' . $id);
        }
        throw new CbError('Unbekannte Aktion.');
    } catch (CbError $e) {
        $flash('err', $e->getMessage());
        $_SESSION['cb_form'] = $act === 'save' ? array_intersect_key($_POST, array_flip(['title', 'roles', 'descr', 'timeframe', 'comp', 'contact'])) : ($act === 'request' ? array_intersect_key($_POST, array_flip(['message', 'contact'])) : []);
        $back($act === 'save' ? ($id > 0 ? 'edit=' . $id : 'new=1') : 'id=' . $id);
    }
}

$msg = $_SESSION['cb_flash'] ?? null; unset($_SESSION['cb_flash']);
$old = $_SESSION['cb_form'] ?? []; unset($_SESSION['cb_form']);
$view = isset($_GET['id']) ? 'one' : (isset($_GET['new']) || isset($_GET['edit']) ? 'form' : (isset($_GET['mine']) ? 'mine' : 'list'));
if (in_array($view, ['form', 'mine'], true) && !$uid) { header('Location: admin.php?next=' . urlencode('collab.php?' . ($view === 'mine' ? 'mine=1' : 'new=1'))); exit; }
$mod = $uid > 0 && can('collab.moderate');
$post = null; $edit = null;
if ($view === 'one') { $post = cb_view((int)$_GET['id'], $uid, $mod); if (!$post) http_response_code(404); }
if ($view === 'form' && isset($_GET['edit'])) { try { $edit = cb_own($uid, (int)$_GET['edit']); } catch (CbError $e) { http_response_code(404); $view = 'one'; $post = null; } }
$f = ['role' => (string)($_GET['role'] ?? ''), 'comp' => (string)($_GET['comp'] ?? ''), 'q' => (string)($_GET['q'] ?? ''), 'sort' => (string)($_GET['sort'] ?? '')];
$items = $view === 'list' ? cb_list($f) : ($view === 'mine' ? cb_list(['mine' => 1], $uid) : []);
$days = fn(int $ts) => max(0, (int)ceil(($ts - time()) / 86400));
$chips = fn(array $roles) => '<div class="cb-chips">' . implode('', array_map(fn($r) => '<span class="cb-chip">' . e(CB_ROLES[$r] ?? $r) . '</span>', $roles)) . '</div>';
$stLabel = fn(string $s) => '<span class="cb-st cb-st-' . e($s) . '">' . e(CB_STATUS[$s] ?? $s) . '</span>';
header('Referrer-Policy: strict-origin-when-cross-origin');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo $post ? e($post['title']) . ' · ' : ''; ?>Kollab-Suche · GhostNode</title>
<meta name="description" content="Leute für VRChat- und Creator-Projekte finden: Modelling, Rigging, Scripting, Welten-Bau, Kunst, Musik und Tests.">
<?php echo emoji_favicon('🤝'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.cb{padding:0;display:block}
.cb-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.cb-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.cb-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.cb-grid{grid-template-columns:minmax(0,1fr)}}
.cb-grid>.sz-s{grid-column:span 1}.cb-grid>.sz-m{grid-column:span 2}.cb-grid>.sz-l{grid-column:span 3}.cb-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.cb-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.cb-grid>*{grid-column:1 / -1 !important}}
.cb-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.cb-card h1{margin:0 0 6px;font-size:1.5rem;overflow-wrap:anywhere}.cb-card h2{margin:0 0 10px;font-size:1rem;color:var(--accent-gold);letter-spacing:.5px;overflow-wrap:anywhere}
.cb-card h2 a{color:inherit;text-decoration:none}.cb-card h2 a:hover,.cb-card h2 a:focus-visible{text-decoration:underline}
.cb-muted{color:var(--text-muted);font-size:.85rem}
.cb-row{display:flex;flex-wrap:wrap;gap:10px;align-items:center}.cb-row .sp{flex:1}
.cb-chips{display:flex;flex-wrap:wrap;gap:6px;margin:6px 0 10px}
.cb-chip{border:1px solid var(--border-color);padding:3px 9px;border-radius:999px;font-size:.78rem;line-height:1.4}
.cb-text{white-space:pre-wrap;line-height:1.55;margin:0;overflow-wrap:anywhere}
.cb-st{font-size:.78rem;padding:2px 8px;border:1px solid currentColor;border-radius:6px;white-space:nowrap}
.cb-st-open{color:var(--accent-green)}.cb-st-review,.cb-st-hidden{color:var(--accent-gold)}.cb-st-closed,.cb-st-expired{color:var(--text-muted)}
.cb-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 16px}.cb-form .wide{grid-column:1 / -1}
@media (max-width:640px){.cb-form{grid-template-columns:minmax(0,1fr)}}
.cb-form label,.cb-filter label{display:flex;flex-direction:column;gap:5px;font-size:.85rem;color:var(--text-muted);min-width:0}
.cb-form input[type=text],.cb-form textarea,.cb-form select,.cb-filter input,.cb-filter select{width:100%;box-sizing:border-box;min-height:36px}
.cb-roles{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:6px;border:0;padding:0;margin:0}
.cb-roles legend{font-size:.85rem;color:var(--text-muted);margin-bottom:6px;padding:0}
.cb-roles label{flex-direction:row;align-items:center;gap:8px;min-height:32px;color:inherit;font-size:.9rem}
.cb-filter{display:grid;grid-template-columns:repeat(4,minmax(0,1fr)) auto;gap:10px;align-items:end}
@media (max-width:979px){.cb-filter{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.cb-filter{grid-template-columns:minmax(0,1fr)}}
.cb-req{border-top:1px solid var(--border-color);padding:12px 0}.cb-req:first-of-type{border-top:0}
.cb-msg{padding:12px 16px;border:1px solid var(--accent-green)}.cb-msg.err{border-color:var(--accent-red)}
.cb-dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:6px 12px;margin:0;font-size:.9rem}.cb-dl dt{color:var(--text-muted)}.cb-dl dd{margin:0;overflow-wrap:anywhere}
details.cb-det summary{cursor:pointer;min-height:28px;display:flex;align-items:center}
.cb-contact{border:1px dashed var(--accent-green);padding:10px 12px;margin-top:8px;overflow-wrap:anywhere}
</style></head><body class="cb">
<main class="wrapper cb-wrap" id="main">
<div class="cb-grid nx-masonry">
<?php if ($msg): ?><div class="cb-card sz-xl cb-msg<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo $msg[0] === 'err' ? '⚠ ' : '✓ '; ?><?php echo e($msg[1]); ?></div><?php endif; ?>

<?php if ($view === 'list' || $view === 'mine'): ?>
<section class="cb-card sz-xl">
    <div class="cb-row"><div><h1>🤝 Kollab-Suche</h1>
    <p class="cb-muted" style="margin:0">Leute für Projekte finden – Modelling, Rigging, Scripting, Welten-Bau, Kunst, Musik und Tests. Gesuche laufen nach <?php echo CB_DAYS; ?> Tagen ab. Bitte keine 18+-Inhalte.</p></div>
    <span class="sp"></span>
    <?php if ($view === 'mine'): ?><a class="btn" href="collab.php">← Alle Gesuche</a><?php elseif ($uid): ?><a class="btn" href="collab.php?mine=1">Meine Gesuche</a><?php endif; ?>
    <a class="btn btn-gold" href="<?php echo $uid ? 'collab.php?new=1' : 'admin.php?next=' . e(urlencode('collab.php?new=1')); ?>">＋ Gesuch erstellen</a></div>
</section>
<?php if ($view === 'list'): ?>
<form class="cb-card sz-xl cb-filter" method="GET" action="collab.php" role="search" aria-label="Gesuche filtern">
    <label>Gesuchte Rolle<select name="role"><option value="">alle Rollen</option><?php foreach (CB_ROLES as $k => $l) echo '<option value="' . $k . '"' . ($f['role'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
    <label>Vergütung<select name="comp"><option value="">egal</option><?php foreach (CB_COMP as $k => $l) echo '<option value="' . $k . '"' . ($f['comp'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
    <label>Suche<input type="search" name="q" maxlength="60" value="<?php echo e($f['q']); ?>" placeholder="z. B. Avatar, Club-Welt …"></label>
    <label>Sortierung<select name="sort"><option value="">neueste zuerst</option><option value="ending"<?php echo $f['sort'] === 'ending' ? ' selected' : ''; ?>>läuft bald ab</option></select></label>
    <button class="btn">Filtern</button>
</form>
<?php endif; ?>
<?php if (!$items): ?><section class="cb-card sz-xl"><p class="cb-muted" style="margin:0"><?php echo $view === 'mine' ? 'Du hast noch keine Gesuche.' : 'Gerade keine passenden Gesuche – vielleicht startest du eins?'; ?></p></section><?php endif; ?>
<?php foreach ($items as $it): ?>
<article class="cb-card sz-m">
    <h2><a href="collab.php?id=<?php echo (int)$it['id']; ?>" data-no-i18n><?php echo e($it['title']); ?></a></h2>
    <?php echo $chips($it['roles']); ?>
    <p class="cb-muted" style="margin:0 0 10px"><?php echo e(CB_TIMES[$it['timeframe']] ?? ''); ?> · <?php echo e(CB_COMP[$it['comp']] ?? ''); ?> · von <span data-no-i18n><?php echo e($it['author']); ?></span></p>
    <p class="cb-text" style="margin-bottom:10px" data-no-i18n><?php echo e(mb_strimwidth($it['descr'], 0, 220, ' …')); ?></p>
    <div class="cb-row"><?php echo $stLabel($it['status']); ?><span class="cb-muted"><?php echo $it['status'] === 'open' ? 'noch ' . $days($it['expires']) . ' Tage' : ''; ?></span><?php if (!empty($it['pending'])): ?><span class="cb-chip">📨 <?php echo (int)$it['pending']; ?> neue Anfrage(n)</span><?php endif; ?><span class="sp"></span><a class="btn btn-sm" href="collab.php?id=<?php echo (int)$it['id']; ?>" aria-label="Gesuch ansehen: <?php echo e($it['title']); ?>">Ansehen</a></div>
</article>
<?php endforeach; ?>

<?php elseif ($view === 'form'): $v = $old ?: ($edit ? ['title' => $edit['title'], 'roles' => cb_roles_of($edit), 'descr' => $edit['descr'], 'timeframe' => $edit['timeframe'], 'comp' => $edit['comp'], 'contact' => $edit['contact']] : []); $vr = (array)($v['roles'] ?? []); ?>
<form class="cb-card sz-xl" method="POST" action="collab.php">
    <input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?php echo $edit ? (int)$edit['id'] : 0; ?>">
    <div class="cb-row" style="margin-bottom:12px"><h1 style="margin:0"><?php echo $edit ? '✏ Gesuch bearbeiten' : '＋ Neues Gesuch'; ?></h1><span class="sp"></span><a class="btn" href="<?php echo $edit ? 'collab.php?id=' . (int)$edit['id'] : 'collab.php'; ?>">Abbrechen</a></div>
    <div class="cb-form">
        <label class="wide">Titel (5–80 Zeichen)<input type="text" name="title" minlength="5" maxlength="80" required value="<?php echo e($v['title'] ?? ''); ?>" placeholder="z. B. Rigger:in für Fuchs-Avatar gesucht"></label>
        <fieldset class="cb-roles wide"><legend>Wen suchst du? (mindestens eine Rolle)</legend><?php foreach (CB_ROLES as $k => $l) echo '<label><input type="checkbox" name="roles[]" value="' . $k . '"' . (in_array($k, $vr, true) ? ' checked' : '') . '> ' . e($l) . '</label>'; ?></fieldset>
        <label class="wide">Beschreibung – worum geht es, was ist schon da, was wird gebraucht? (mindestens 20 Zeichen)<textarea name="descr" rows="7" minlength="20" maxlength="3000" required><?php echo e($v['descr'] ?? ''); ?></textarea></label>
        <label>Zeitraum<select name="timeframe"><?php foreach (CB_TIMES as $k => $l) echo '<option value="' . $k . '"' . (($v['timeframe'] ?? 'open') === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
        <label>Vergütung<select name="comp"><?php foreach (CB_COMP as $k => $l) echo '<option value="' . $k . '"' . (($v['comp'] ?? 'free') === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
        <label class="wide">Dein Kontakt (z. B. Discord-Name) – sehen nur Personen, deren Anfrage du annimmst<input type="text" name="contact" maxlength="200" value="<?php echo e($v['contact'] ?? ''); ?>" autocomplete="off"></label>
    </div>
    <p class="cb-muted">Keine 18+-Inhalte, keine Werbung. Das Gesuch zeigt deinen Anzeigenamen und läuft nach <?php echo CB_DAYS; ?> Tagen ab (verlängern geht jederzeit). Gemeldete Gesuche prüft die Moderation.</p>
    <button class="btn btn-gold"><?php echo $edit ? '💾 Speichern' : '🚀 Veröffentlichen'; ?></button>
</form>

<?php elseif (!$post): ?>
<section class="cb-card sz-xl"><h1>🔍 Gesuch nicht gefunden</h1><p class="cb-muted">Das Gesuch gibt es nicht (mehr) oder es wird gerade geprüft.</p><a class="btn" href="collab.php">← Alle Gesuche</a></section>

<?php else: $pid = (int)$post['id']; ?>
<article class="cb-card sz-l">
    <div class="cb-row" style="margin-bottom:6px"><a class="btn btn-sm" href="collab.php">← Alle Gesuche</a><span class="sp"></span><?php echo $stLabel($post['status']); ?></div>
    <h1 data-no-i18n><?php echo e($post['title']); ?></h1>
    <?php echo $chips($post['roles']); ?>
    <p class="cb-text" data-no-i18n><?php echo e($post['descr']); ?></p>
</article>
<section class="cb-card sz-s"><h2>Details</h2><dl class="cb-dl">
    <dt>Von</dt><dd data-no-i18n><?php echo e($post['author']); ?></dd>
    <dt>Zeitraum</dt><dd><?php echo e(CB_TIMES[$post['timeframe']] ?? ''); ?></dd>
    <dt>Vergütung</dt><dd><?php echo e(CB_COMP[$post['comp']] ?? ''); ?></dd>
    <dt>Erstellt</dt><dd><?php echo e(date('d.m.Y', $post['created'])); ?></dd>
    <dt><?php echo $post['status'] === 'open' ? 'Läuft ab' : 'Ablauf'; ?></dt><dd><?php echo e(date('d.m.Y', $post['expires'])); ?><?php echo $post['status'] === 'open' ? ' (noch ' . $days($post['expires']) . ' Tage)' : ''; ?></dd>
</dl></section>

<?php if ($post['own']): $reqs = $post['requests']; $pend = count(array_filter($reqs, fn($r) => $r['status'] === 'pending')); ?>
<section class="cb-card sz-l"><h2>📨 Kontaktanfragen (<?php echo count($reqs); ?><?php echo $pend ? ', ' . $pend . ' offen' : ''; ?>)</h2>
    <?php if (!$reqs): ?><p class="cb-muted" style="margin:0">Noch keine Anfragen.</p><?php endif; ?>
    <?php foreach ($reqs as $r): ?><div class="cb-req">
        <div class="cb-row"><b data-no-i18n><?php echo e($r['name']); ?></b><span class="cb-muted"><?php echo e(date('d.m.Y H:i', $r['created'])); ?></span><span class="sp"></span><span class="cb-muted"><?php echo e(['pending' => '⏳ offen', 'accepted' => '✅ angenommen', 'declined' => 'abgelehnt'][$r['status']] ?? $r['status']); ?></span></div>
        <p class="cb-text" data-no-i18n><?php echo e($r['message']); ?></p>
        <?php if ($r['status'] === 'accepted'): ?><div class="cb-contact">Kontakt: <b data-no-i18n><?php echo e($r['contact']); ?></b></div><?php endif; ?>
        <?php if ($r['status'] === 'pending'): ?><form method="POST" class="cb-row" style="margin-top:8px"><input type="hidden" name="action" value="answer"><input type="hidden" name="id" value="<?php echo $pid; ?>"><input type="hidden" name="rid" value="<?php echo (int)$r['id']; ?>">
            <button class="btn btn-sm btn-gold" name="accept" value="1">Annehmen – Kontakte tauschen</button><button class="btn btn-sm" name="accept" value="0">Ablehnen</button></form><?php endif; ?>
    </div><?php endforeach; ?>
    <p class="cb-muted">Erst nach dem Annehmen seht ihr gegenseitig eure Kontaktangaben. Dein Kontakt: <?php echo $post['contact'] !== '' ? '<b data-no-i18n>' . e($post['contact']) . '</b>' : '<i>nicht angegeben – bitte im Gesuch eintragen</i>'; ?></p>
</section>
<section class="cb-card sz-s"><h2>⚙ Dein Gesuch</h2>
    <?php if (($post['mod_note'] ?? '') !== ''): ?><p class="cb-muted">Hinweis der Moderation: <span data-no-i18n><?php echo e($post['mod_note']); ?></span></p><?php endif; ?>
    <div class="cb-row" style="flex-direction:column;align-items:stretch">
    <?php if ($post['status'] !== 'hidden'): ?><a class="btn" href="collab.php?edit=<?php echo $pid; ?>">✏ Bearbeiten</a><?php endif; ?>
    <form method="POST"><input type="hidden" name="action" value="owner"><input type="hidden" name="id" value="<?php echo $pid; ?>">
        <?php if (in_array($post['status'], ['open', 'review'], true)): ?><button class="btn" name="do" value="close" style="width:100%">Schließen</button><?php endif; ?>
        <?php if ($post['status'] !== 'hidden'): ?><button class="btn" name="do" value="extend" style="width:100%;margin-top:8px"><?php echo $post['status'] === 'open' ? '⏳ Auf ' . CB_DAYS . ' Tage verlängern' : '↺ Wieder öffnen (' . CB_DAYS . ' Tage)'; ?></button><?php endif; ?>
    </form>
    <form method="POST" onsubmit="return confirm('Gesuch mit allen Anfragen löschen?')"><input type="hidden" name="action" value="owner"><input type="hidden" name="id" value="<?php echo $pid; ?>"><button class="btn" name="do" value="delete" style="width:100%;border-color:var(--accent-red);color:var(--accent-red)">🗑 Löschen</button></form>
    </div>
</section>

<?php elseif (!$uid): ?>
<section class="cb-card sz-xl"><h2>📨 Interesse?</h2><p class="cb-muted">Melde dich an, um eine Kontaktanfrage zu schicken.</p><a class="btn btn-gold" href="admin.php?next=<?php echo e(urlencode('collab.php?id=' . $pid)); ?>">Anmelden</a></section>

<?php else: $mr = $post['my_request'] ?? null; ?>
<section class="cb-card sz-l"><h2>📨 Kontaktanfrage</h2>
<?php if ($mr): ?>
    <p><?php echo e(['pending' => '⏳ Deine Anfrage wartet auf eine Antwort.', 'accepted' => '✅ Deine Anfrage wurde angenommen.', 'declined' => 'Deine Anfrage wurde abgelehnt.'][$mr['status']] ?? ''); ?></p>
    <?php if ($mr['status'] === 'accepted'): ?><div class="cb-contact"><?php echo $mr['contact'] !== '' ? 'Kontakt: <b data-no-i18n>' . e($mr['contact']) . '</b>' : 'Die Person hat keinen Kontakt eingetragen und meldet sich über deine Angabe bei dir.'; ?></div><?php endif; ?>
    <?php if ($mr['status'] === 'pending'): ?><form method="POST" style="margin-top:10px"><input type="hidden" name="action" value="withdraw"><input type="hidden" name="id" value="<?php echo $pid; ?>"><input type="hidden" name="rid" value="<?php echo (int)$mr['id']; ?>"><button class="btn btn-sm">Anfrage zurückziehen</button></form><?php endif; ?>
<?php elseif ($post['status'] !== 'open'): ?><p class="cb-muted" style="margin:0">Dieses Gesuch nimmt keine Anfragen mehr an.</p>
<?php else: ?>
    <form method="POST" class="cb-form"><input type="hidden" name="action" value="request"><input type="hidden" name="id" value="<?php echo $pid; ?>">
        <label class="wide">Was kannst du beitragen? (10–1000 Zeichen)<textarea name="message" rows="4" minlength="10" maxlength="1000" required><?php echo e($old['message'] ?? ''); ?></textarea></label>
        <label class="wide">Wie erreicht man dich? (z. B. Discord-Name) – sichtbar erst nach dem Annehmen<input type="text" name="contact" minlength="3" maxlength="200" required value="<?php echo e($old['contact'] ?? ''); ?>" autocomplete="off"></label>
        <div class="wide"><button class="btn btn-gold">Anfrage senden</button></div>
    </form>
<?php endif; ?>
</section>
<section class="cb-card sz-s"><h2>🚩 Melden</h2>
<?php if (!empty($post['reported'])): ?><p class="cb-muted" style="margin:0">Du hast dieses Gesuch gemeldet – danke.</p>
<?php else: ?><details class="cb-det"><summary>Problem mit diesem Gesuch?</summary>
    <form method="POST" style="margin-top:10px" class="cb-form"><input type="hidden" name="action" value="report"><input type="hidden" name="id" value="<?php echo $pid; ?>">
        <label class="wide">Grund<select name="reason"><?php foreach (CB_REPORT as $k => $l) echo '<option value="' . $k . '">' . e($l) . '</option>'; ?></select></label>
        <label class="wide">Hinweis (optional)<input type="text" name="note" maxlength="300"></label>
        <div class="wide"><button class="btn btn-sm">Melden</button></div></form></details><?php endif; ?>
</section>
<?php endif; ?>
<?php endif; ?>
</div>
</main>
</body></html>
