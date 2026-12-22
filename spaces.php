<?php
declare(strict_types=1);
/**
 * 9.4 Community-Räume – verwaltete Räume für Gruppen und Clubs, die nicht von GhostNode betrieben werden.
 * <title>Community-Räume</title>
 *   spaces.php                     öffentliche Räume + eigene Räume, Raum anlegen (wenn der Dienst eingeschaltet ist)
 *   spaces.php?new=1               Raum anlegen (angemeldet, Bedingungen bestätigen)
 *   spaces.php?s=<kürzel>          Raum: Überblick (öffentlich), Tabs je nach Rolle IN DIESEM Raum:
 *       &tab=rules|board|members|events|review|log|invites|settings|data
 *   spaces.php?invite=<code>       Einladungslink annehmen
 * Logik, Rollen, Grenzen und Datenschutz: inc/modules/spaces.php; Auto-Moderation: inc/modules/automod.php.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/spaces.php';

$me = current_user();
$uid = $me ? (int)$me['id'] : 0;
$flash = function (string $k, string $v) { if (session_status() === PHP_SESSION_ACTIVE) $_SESSION['cs_flash'] = [$k, $v]; };
$go = function (string $q) { header('Location: spaces.php' . ($q !== '' ? '?' . $q : '')); exit; };
$cfg = cs_settings();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    guard_post();   // angemeldet + gleiche Herkunft + CSRF
    $act = (string)($_POST['action'] ?? '');
    $s = isset($_POST['s']) ? cs_space((string)$_POST['s']) : null;
    $tab = preg_replace('/[^a-z]/', '', (string)($_POST['tab'] ?? ''));
    $back = $s ? 's=' . rawurlencode($s['slug']) . ($tab !== '' ? '&tab=' . $tab : '') : '';
    $t = (int)($_POST['target'] ?? 0); $id = (int)($_POST['id'] ?? 0);
    try {
        if ($act === 'create') { $nid = cs_create($uid, $_POST); $flash('ok', 'Raum angelegt – richte jetzt Regeln, Rollen und Termine ein.'); $go('s=' . rawurlencode(cs_space_by_id($nid)['slug']) . '&tab=settings'); }
        if ($act === 'invite_accept') { [$sp, $m] = cs_invite_accept($uid, (string)($_POST['code'] ?? '')); $flash('ok', $m); $go('s=' . rawurlencode($sp['slug'])); }
        if (!$s) throw new CsError('Raum nicht gefunden.');
        switch ($act) {
            case 'update': $m = cs_update($uid, $s, $_POST); break;
            case 'rules': $m = cs_rules_save($uid, $s, (string)($_POST['rules'] ?? '')); break;
            case 'automod': $m = cs_automod_save($uid, $s, $_POST); break;
            case 'join': $m = cs_join($uid, $s, (string)($_POST['application'] ?? '')); break;
            case 'leave': $m = cs_leave($uid, $s); break;
            case 'app_decide': $m = cs_decide_application($uid, $s, $t, !empty($_POST['accept']), (string)($_POST['reason'] ?? '')); break;
            case 'role': $m = cs_set_role($uid, $s, $t, (string)($_POST['role'] ?? '')); break;
            case 'kick': $m = cs_kick($uid, $s, $t, (string)($_POST['reason'] ?? '')); break;
            case 'ban': $m = cs_ban($uid, $s, $t, (string)($_POST['reason'] ?? '')); break;
            case 'unban': $m = cs_unban($uid, $s, $t); break;
            case 'transfer': $m = cs_transfer($uid, $s, $t); break;
            case 'invite_new': $code = cs_invite_new($uid, $s, (int)($_POST['uses'] ?? 1), (int)($_POST['days'] ?? 7)); $m = 'Einladungslink erstellt: spaces.php?invite=' . $code; break;
            case 'invite_delete': $m = cs_invite_delete($uid, $s, $id); break;
            case 'event_save': cs_event_save($uid, $s, $_POST, $id); $m = 'Termin gespeichert.'; break;
            case 'event_cancel': $m = cs_event_cancel($uid, $s, $id); break;
            case 'post':
                $r = cs_post_create($uid, $s, (string)($_POST['body'] ?? ''), (int)($_POST['parent'] ?? 0));
                $m = $r['state'] === 'held' ? 'Dein Beitrag wird kurz von einem Menschen geprüft, bevor andere ihn sehen (Grund: ' . $r['reason'] . '). Den Stand siehst du hier und unter „Moderations-Hinweise“.' : 'Beitrag veröffentlicht.';
                break;
            case 'post_delete': $m = cs_post_delete_own($uid, $id); break;
            case 'post_mod': $m = cs_post_mod($uid, $s, $id, (string)($_POST['do'] ?? ''), (string)($_POST['reason'] ?? '')); break;
            case 'post_report': $m = cs_post_report($uid, $s, $id, (string)($_POST['reason'] ?? '')); break;
            case 'am_decide':
                $e = am_entry($id);
                if (!$e || (int)$e['scope_id'] !== (int)$s['id']) throw new CsError('Eintrag nicht gefunden.');   // nur Einträge DIESES Raums
                $m = am_decide($id, user_load($uid) ?? [], (string)($_POST['decision'] ?? ''), (string)($_POST['reason'] ?? '')); break;
            case 'am_appeal_decide':
                $e = am_entry($id);
                if (!$e || (int)$e['scope_id'] !== (int)$s['id']) throw new CsError('Eintrag nicht gefunden.');
                $m = am_appeal_decide($id, user_load($uid) ?? [], !empty($_POST['accept']), (string)($_POST['note'] ?? '')); break;
            case 'export':
                $data = cs_export($uid, $s);
                header('Content-Type: application/json; charset=utf-8');
                header('Content-Disposition: attachment; filename="community-' . $s['slug'] . '-' . date('Ymd') . '.json"');
                header('Cache-Control: no-store');
                echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                exit;
            case 'delete': cs_delete($uid, $s, (string)($_POST['confirm'] ?? '')); $flash('ok', 'Der Raum und alle seine Daten sind gelöscht.'); $go('');
            case 'platform_report': $m = cs_platform_report($uid, $s, (string)($_POST['reason'] ?? ''), (string)($_POST['note'] ?? '')); break;
            default: throw new CsError('Unbekannte Aktion.');
        }
        $flash('ok', $m);
    } catch (CsError | AmError $e) {
        $flash('err', $e->getMessage());
        if ($act === 'create') { $_SESSION['cs_form'] = array_intersect_key($_POST, array_flip(['slug', 'name', 'descr', 'join_mode', 'visibility', 'vrc_group', 'apply_question'])); $go('new=1'); }
        if ($act === 'invite_accept') $go('invite=' . rawurlencode((string)($_POST['code'] ?? '')));
    }
    $go($back);
}

$msg = $_SESSION['cs_flash'] ?? null; unset($_SESSION['cs_flash']);
$old = $_SESSION['cs_form'] ?? []; unset($_SESSION['cs_form']);
$s = isset($_GET['s']) ? cs_space((string)$_GET['s']) : null;
$view = $s ? 'space' : (isset($_GET['s']) ? 'missing' : (isset($_GET['new']) ? 'new' : (isset($_GET['invite']) ? 'invite' : 'list')));
if (in_array($view, ['new', 'invite'], true) && !$uid) { header('Location: admin.php?next=' . urlencode('spaces.php?' . (string)($_SERVER['QUERY_STRING'] ?? ''))); exit; }
if ($view === 'missing') http_response_code(404);
$tab = 'home'; $tabs = [];
if ($s) {
    $rank = cs_rank($s, $uid);
    $all = ['home' => ['🏠 Überblick', null], 'rules' => ['📜 Regeln', null], 'board' => ['💬 Pinnwand', 'board'], 'members' => ['👥 Mitglieder', 'members'], 'events' => ['📅 Termine', null],
        'review' => ['🛡 Prüfen', 'review'], 'log' => ['🧾 Protokoll', 'log'], 'invites' => ['🔗 Einladungen', 'invites'], 'settings' => ['⚙ Einstellungen', 'settings'], 'data' => ['📦 Daten', 'export']];
    $avail = $s['status'] !== 'active' ? array_intersect_key($all, ['home' => 1, 'data' => 1]) : $all;   // gesperrt: nur Hinweis + (Besitzer:in) Export/Löschen
    foreach ($avail as $k => $v) if ($v[1] === null || cs_can($s, $uid, $v[1])) $tabs[$k] = $v[0];
    $tab = (string)($_GET['tab'] ?? 'home');
    if (!isset($tabs[$tab])) { if (isset($all[$tab])) http_response_code(403); $tab = 'home'; }
    if ($s['visibility'] === 'unlisted' || $s['status'] !== 'active') header('X-Robots-Tag: noindex');
}
$inv = $view === 'invite' ? cs_invite_find((string)$_GET['invite']) : null;
$invSpace = $inv ? cs_space_by_id((int)$inv['space_id']) : null;
$hid = fn(string $act, array $more = []) => '<input type="hidden" name="action" value="' . e($act) . '">' . ($s ? '<input type="hidden" name="s" value="' . e($s['slug']) . '"><input type="hidden" name="tab" value="' . e($tab) . '">' : '')
    . implode('', array_map(fn($k, $v) => '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">', array_keys($more), $more));
$dt = fn(int $ts) => date('d.m.Y H:i', $ts);
header('Referrer-Policy: strict-origin-when-cross-origin');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?php echo $s ? e($s['name']) . ' · ' : ''; ?>Community-Räume · GhostNode</title>
<meta name="description" content="Verwaltete Räume für VRChat-Gruppen und Clubs: Mitglieder, Rollen, Termine, Regeln, Beitritts-Anfragen, Pinnwand und Moderation – mit Export und Löschen für die Community.">
<?php if ($s && ($s['visibility'] === 'unlisted' || $s['status'] !== 'active')): ?><meta name="robots" content="noindex"><?php endif; ?>
<?php echo emoji_favicon('🏘'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.cs{padding:0;display:block}
.cs-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.cs-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.cs-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.cs-grid{grid-template-columns:minmax(0,1fr)}}
.cs-grid>.sz-s{grid-column:span 1}.cs-grid>.sz-m{grid-column:span 2}.cs-grid>.sz-l{grid-column:span 3}.cs-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.cs-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.cs-grid>*{grid-column:1 / -1 !important}}
.cs-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.cs-card h1{margin:0 0 6px;font-size:1.5rem;overflow-wrap:anywhere}.cs-card h2{margin:0 0 10px;font-size:1rem;color:var(--accent-gold);letter-spacing:.5px;overflow-wrap:anywhere}
.cs-card h2 a{color:inherit;text-decoration:none}.cs-card h2 a:hover,.cs-card h2 a:focus-visible{text-decoration:underline}
.cs-muted{color:var(--text-muted);font-size:.85rem}
.cs-row{display:flex;flex-wrap:wrap;gap:10px;align-items:center}.cs-row .sp{flex:1}
.cs-tag{font-size:.78rem;padding:2px 8px;border:1px solid currentColor;border-radius:6px;white-space:nowrap;color:var(--accent-cyan)}
.cs-tag.gold{color:var(--accent-gold)}.cs-tag.red{color:var(--accent-red)}
.cs-text{white-space:pre-wrap;line-height:1.55;margin:0;overflow-wrap:anywhere}
.cs-tabs{display:flex;flex-wrap:wrap;gap:6px;margin-top:12px}.cs-tabs a{display:inline-flex;align-items:center;min-height:32px;padding:0 12px;border:1px solid var(--border-color);border-radius:8px;text-decoration:none;color:var(--text-main,inherit);font-size:.9rem}
.cs-tabs a[aria-current=page]{border-color:var(--accent-gold);color:var(--accent-gold)}.cs-tabs a:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}
.cs-form{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 16px}.cs-form .wide{grid-column:1 / -1}
@media (max-width:640px){.cs-form{grid-template-columns:minmax(0,1fr)}}
.cs-form label,.cs-inline label{display:flex;flex-direction:column;gap:5px;font-size:.85rem;color:var(--text-muted);min-width:0}
.cs-form input[type=text],.cs-form input[type=number],.cs-form input[type=datetime-local],.cs-form textarea,.cs-form select{width:100%;box-sizing:border-box;min-height:36px}
.cs-check{display:flex !important;flex-direction:row !important;gap:8px;align-items:flex-start;min-height:28px}
.cs-msg{padding:12px 16px;border:1px solid var(--accent-green)}.cs-msg.err{border-color:var(--accent-red)}
.cs-dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:6px 12px;margin:0;font-size:.9rem}.cs-dl dt{color:var(--text-muted)}.cs-dl dd{margin:0;overflow-wrap:anywhere}
.cs-tbl{width:100%;border-collapse:collapse;font-size:.88rem}.cs-tbl th,.cs-tbl td{border-bottom:1px solid var(--border-color);padding:6px;text-align:left;vertical-align:top;overflow-wrap:anywhere}
.cs-tbl th{color:var(--text-muted);font-size:.78rem}.cs-scroll{overflow-x:auto}
@media (max-width:640px){.cs-tbl,.cs-tbl tbody{display:block}.cs-tbl tr{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:2px 10px;border-bottom:1px solid var(--border-color);padding:8px 0}
 .cs-tbl tr:first-child{display:none}.cs-tbl td{border:0;padding:2px 0}.cs-tbl td:first-child{font-weight:600}.cs-tbl td:nth-child(n+3){grid-column:1 / -1}.cs-acts input[type=text],.cs-acts select{max-width:none;flex:1 1 140px}}
.cs-acts{display:flex;flex-wrap:wrap;gap:6px}.cs-acts form{display:flex;flex-wrap:wrap;gap:6px;margin:0;align-items:center}.cs-acts input[type=text],.cs-acts select{min-height:32px;min-width:0;max-width:220px}
.cs-post{border-top:1px solid var(--border-color);padding-top:10px;margin-top:10px}.cs-post:first-of-type{border-top:0;margin-top:0;padding-top:0}
.cs-comment{margin:8px 0 0 14px;padding-left:10px;border-left:2px solid var(--border-color)}
.cs-note{border:1px dashed var(--accent-gold);padding:8px 12px;margin:8px 0;font-size:.88rem}
details.cs-more summary{cursor:pointer;min-height:28px;display:flex;align-items:center;font-size:.85rem;color:var(--text-muted)}
<?php echo AM_UI_CSS; ?>
</style></head><body class="cs">
<main class="wrapper cs-wrap" id="main">
<div class="cs-grid nx-masonry">
<?php if ($msg): ?><div class="cs-card sz-xl cs-msg<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo $msg[0] === 'err' ? '⚠ ' : '✓ '; ?><?php echo e($msg[1]); ?></div><?php endif; ?>

<?php if ($view === 'list'): $mine = cs_list_mine($uid); $q = trim(mb_substr((string)($_GET['q'] ?? ''), 0, 60)); $pub = cs_list_public($q); ?>
<section class="cs-card sz-xl">
    <div class="cs-row"><div><h1>🏘 Community-Räume</h1>
    <p class="cs-muted" style="margin:0">Ein verwalteter Raum für eure VRChat-Gruppe oder euren Club – auch wenn ihr nicht zu GhostNode gehört: Mitglieder und Team-Rollen nur für euren Raum, Termine, Regeln, Beitritts-Anfragen, Pinnwand, Moderations-Protokoll und Einladungslinks. Eure Daten gehören euch: jederzeit exportieren und löschen.</p></div>
    <span class="sp"></span>
    <?php if ($cfg['enabled'] && $uid): ?><a class="btn btn-gold" href="spaces.php?new=1">＋ Raum anlegen</a><?php elseif ($cfg['enabled']): ?><a class="btn btn-gold" href="admin.php?next=<?php echo e(urlencode('spaces.php?new=1')); ?>">Anmelden &amp; Raum anlegen</a><?php endif; ?></div>
    <?php if (!$cfg['enabled']): ?><p class="cs-note">Neue Räume können gerade nicht angelegt werden – der Dienst ist auf dieser Webseite noch nicht eingeschaltet.</p><?php endif; ?>
</section>
<?php if ($mine): ?><section class="cs-card sz-xl"><h2>Meine Räume</h2><div class="cs-row">
    <?php foreach ($mine as $m): $r = (int)$m['owner_id'] === $uid ? 'owner' : ($m['my_status'] === 'active' ? $m['my_role'] : $m['my_status']); ?>
    <a class="btn" href="spaces.php?s=<?php echo e(rawurlencode($m['slug'])); ?>"><span data-no-i18n><?php echo e($m['name']); ?></span>&nbsp;<span class="cs-tag<?php echo $r === 'banned' ? ' red' : ($r === 'pending' ? ' gold' : ''); ?>"><?php echo e(CS_ROLES[$r] ?? ($r === 'pending' ? 'Anfrage offen' : ($r === 'banned' ? 'gesperrt' : $r))); ?></span></a>
    <?php endforeach; ?></div></section><?php endif; ?>
<form class="cs-card sz-xl cs-row" method="GET" action="spaces.php" role="search" aria-label="Räume suchen"><label class="cs-inline" style="flex:1">Suche<input type="search" name="q" maxlength="60" value="<?php echo e($q); ?>" style="min-height:36px;width:100%;box-sizing:border-box"></label><button class="btn" style="align-self:flex-end">Suchen</button></form>
<?php if (!$pub): ?><section class="cs-card sz-xl"><p class="cs-muted" style="margin:0"><?php echo $q !== '' ? 'Nichts gefunden.' : 'Noch keine öffentlichen Räume.'; ?></p></section><?php endif; ?>
<?php foreach ($pub as $p): ?>
<article class="cs-card sz-m"><h2><a href="spaces.php?s=<?php echo e(rawurlencode($p['slug'])); ?>" data-no-i18n><?php echo e($p['name']); ?></a></h2>
    <p class="cs-text cs-muted" data-no-i18n><?php echo e(mb_strimwidth((string)$p['descr'], 0, 220, ' …')); ?></p>
    <div class="cs-row" style="margin-top:10px"><span class="cs-tag"><?php echo cs_member_count($p); ?> Mitglieder</span><span class="cs-muted"><?php echo e(CS_JOIN[$p['join_mode']] ?? ''); ?></span></div></article>
<?php endforeach; ?>

<?php elseif ($view === 'new'): $v = $old + ['slug' => '', 'name' => '', 'descr' => '', 'join_mode' => 'apply', 'visibility' => 'public', 'vrc_group' => '', 'apply_question' => '']; ?>
<form class="cs-card sz-xl" method="POST" action="spaces.php">
    <?php echo $hid('create'); ?>
    <div class="cs-row" style="margin-bottom:12px"><h1 style="margin:0">＋ Community-Raum anlegen</h1><span class="sp"></span><a class="btn" href="spaces.php">Abbrechen</a></div>
    <?php if (!$cfg['enabled']): ?><p class="cs-note">Der Dienst ist auf dieser Webseite noch nicht eingeschaltet – Anlegen ist noch nicht möglich.</p><?php endif; ?>
    <div class="cs-form">
        <label>Name (3–60 Zeichen)<input type="text" name="name" minlength="3" maxlength="60" required value="<?php echo e($v['name']); ?>"></label>
        <label>Kürzel für die Adresse (a–z, 0–9, -)<input type="text" name="slug" minlength="3" maxlength="32" pattern="[a-z0-9][a-z0-9\-]{2,31}" required value="<?php echo e($v['slug']); ?>" autocomplete="off"></label>
        <label class="wide">Beschreibung<textarea name="descr" rows="4" maxlength="1500"><?php echo e($v['descr']); ?></textarea></label>
        <label>Beitritt<select name="join_mode"><?php foreach (CS_JOIN as $k => $l) echo '<option value="' . $k . '"' . ($v['join_mode'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
        <label>Sichtbarkeit<select name="visibility"><?php foreach (CS_VIS as $k => $l) echo '<option value="' . $k . '"' . ($v['visibility'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
        <label>VRChat-Gruppe (optional, grp_…)<input type="text" name="vrc_group" maxlength="40" value="<?php echo e($v['vrc_group']); ?>" autocomplete="off"></label>
        <label>Frage bei Beitritts-Anfragen (optional)<input type="text" name="apply_question" maxlength="200" value="<?php echo e($v['apply_question']); ?>"></label>
    </div>
    <div class="cs-note"><b>Bedingungen (Version <?php echo CS_TERMS_VERSION; ?>)</b><br>
    Ihr seid für die Inhalte eures Raums und für den Umgang mit den Daten eurer Mitglieder verantwortlich (Verantwortliche im Sinne der DSGVO für euren Raum); GhostNode stellt die Technik bereit.
    Keine rechtswidrigen Inhalte, keine 18+-Inhalte, keine Belästigung. Bei Missbrauch kann GhostNode den Raum sperren – exportieren und löschen könnt ihr dann weiterhin.
    Die Auto-Moderation hält auffällige Beiträge nur zur Prüfung an; entscheiden müsst ihr selbst. Ihr könnt jederzeit alles exportieren und den Raum samt allen Daten löschen.
    Eine VRChat-Gruppen-ID wird nicht geprüft und nur angezeigt.</div>
    <label class="cs-check"><input type="checkbox" name="terms" value="1" required> Ich habe die Bedingungen gelesen und lege den Raum für meine Community an.</label>
    <button class="btn btn-gold" style="margin-top:12px"<?php echo $cfg['enabled'] ? '' : ' disabled'; ?>>🏘 Raum anlegen</button>
</form>

<?php elseif ($view === 'invite'): ?>
<section class="cs-card sz-xl">
    <?php if (!$inv || !$invSpace || $invSpace['status'] !== 'active'): ?><h1>🔗 Einladung ungültig</h1><p class="cs-muted">Dieser Einladungslink ist ungültig, abgelaufen oder aufgebraucht.</p><a class="btn" href="spaces.php">← Alle Räume</a>
    <?php else: ?><h1>🔗 Einladung in „<span data-no-i18n><?php echo e($invSpace['name']); ?></span>“</h1>
    <p class="cs-text cs-muted" data-no-i18n><?php echo e(mb_strimwidth((string)$invSpace['descr'], 0, 400, ' …')); ?></p>
    <form method="POST" action="spaces.php" class="cs-row" style="margin-top:12px"><?php echo $hid('invite_accept', ['code' => (string)$_GET['invite']]); ?><button class="btn btn-gold">Beitreten</button><a class="btn" href="spaces.php?s=<?php echo e(rawurlencode($invSpace['slug'])); ?>&amp;tab=rules">Regeln lesen</a></form>
    <?php endif; ?>
</section>

<?php elseif ($view === 'missing'): ?>
<section class="cs-card sz-xl"><h1>🔍 Raum nicht gefunden</h1><p class="cs-muted">Den Raum gibt es nicht (mehr).</p><a class="btn" href="spaces.php">← Alle Räume</a></section>

<?php else: $role = cs_role($s, $uid); $isMember = $rank >= 1; $sl = e(rawurlencode($s['slug'])); ?>
<section class="cs-card sz-xl">
    <div class="cs-row"><div style="min-width:0"><h1 data-no-i18n><?php echo e($s['name']); ?></h1>
    <div class="cs-row"><span class="cs-muted">Community-Raum · nicht von GhostNode betrieben</span>
    <?php if ($role !== ''): ?><span class="cs-tag<?php echo $role === 'banned' ? ' red' : ($role === 'pending' ? ' gold' : ''); ?>"><?php echo e(CS_ROLES[$role] ?? ($role === 'pending' ? 'Anfrage offen' : 'gesperrt')); ?></span><?php endif; ?>
    <?php if ($s['status'] !== 'active'): ?><span class="cs-tag red">gesperrt</span><?php endif; ?></div></div>
    <span class="sp"></span><a class="btn" href="spaces.php">← Alle Räume</a></div>
    <?php if ($s['status'] !== 'active'): ?><p class="cs-note">Dieser Raum wurde von GhostNode gesperrt<?php echo $s['suspend_reason'] !== '' ? ' – Grund: <span data-no-i18n>' . e($s['suspend_reason']) . '</span>' : ''; ?>. Die Besitzer:in kann die Daten weiterhin exportieren oder den Raum löschen.</p><?php endif; ?>
    <nav class="cs-tabs" aria-label="Bereiche des Raums"><?php foreach ($tabs as $k => $l) echo '<a href="spaces.php?s=' . $sl . ($k !== 'home' ? '&amp;tab=' . $k : '') . '"' . ($tab === $k ? ' aria-current="page"' : '') . '>' . e($l) . '</a>'; ?></nav>
</section>

<?php if ($tab === 'home' && $s['status'] !== 'active'): ?>
<section class="cs-card sz-xl"><p class="cs-muted" style="margin:0">Solange der Raum gesperrt ist, sind seine Inhalte nicht sichtbar.<?php echo $rank >= CS_RANK['owner'] ? ' Unter „Daten“ kannst du alles exportieren oder den Raum löschen.' : ''; ?></p></section>
<?php elseif ($tab === 'home'): $ev = cs_events($s, $uid); ?>
<section class="cs-card sz-l"><h2>Über den Raum</h2><p class="cs-text" data-no-i18n><?php echo $s['descr'] !== '' ? e($s['descr']) : '<span class="cs-muted">Noch keine Beschreibung.</span>'; ?></p></section>
<section class="cs-card sz-s"><h2>Eckdaten</h2><dl class="cs-dl">
    <dt>Mitglieder</dt><dd><?php echo cs_member_count($s); ?></dd><dt>Beitritt</dt><dd><?php echo e(CS_JOIN[$s['join_mode']] ?? ''); ?></dd>
    <?php if ($s['vrc_group'] !== ''): ?><dt>VRChat</dt><dd><a href="https://vrchat.com/home/group/<?php echo e($s['vrc_group']); ?>" rel="nofollow noopener noreferrer" target="_blank">Gruppe öffnen ↗</a> <span class="cs-muted">(nicht geprüft)</span></dd><?php endif; ?>
    <dt>Seit</dt><dd><?php echo e(date('d.m.Y', $s['created'])); ?></dd></dl>
    <?php if ($s['status'] === 'active'): ?><div style="margin-top:12px">
    <?php if (!$uid): ?><a class="btn btn-gold" href="admin.php?next=<?php echo e(urlencode('spaces.php?s=' . $s['slug'])); ?>">Anmelden, um beizutreten</a>
    <?php elseif ($role === '' && $s['join_mode'] === 'open'): ?><form method="POST" action="spaces.php"><?php echo $hid('join'); ?><button class="btn btn-gold">Beitreten</button></form>
    <?php elseif ($role === '' && $s['join_mode'] === 'apply'): ?><form method="POST" action="spaces.php" class="cs-form" style="grid-template-columns:minmax(0,1fr)"><?php echo $hid('join'); ?>
        <label><?php echo e($s['apply_question'] !== '' ? $s['apply_question'] : 'Warum möchtest du beitreten?'); ?><textarea name="application" rows="3" minlength="10" maxlength="1000" required></textarea></label><button class="btn btn-gold">Anfrage schicken</button></form>
    <?php elseif ($role === '' && $s['join_mode'] === 'invite'): ?><p class="cs-muted">Beitritt nur mit Einladungslink.</p>
    <?php elseif ($role === 'pending' || ($isMember && $role !== 'owner')): ?><form method="POST" action="spaces.php"><?php echo $hid('leave'); ?><button class="btn"><?php echo $role === 'pending' ? 'Anfrage zurückziehen' : 'Austreten'; ?></button></form>
    <?php elseif ($role === 'banned'): ?><p class="cs-muted">Du bist in diesem Raum gesperrt.</p><?php endif; ?>
    </div><?php endif; ?>
</section>
<section class="cs-card sz-m"><h2>📅 Nächste Termine</h2>
    <?php if (!$ev): ?><p class="cs-muted" style="margin:0">Keine anstehenden Termine<?php echo $isMember ? '' : ' (öffentlich)'; ?>.</p><?php endif; ?>
    <?php foreach (array_slice($ev, 0, 5) as $x): ?><div class="cs-post"><b data-no-i18n><?php echo e($x['title']); ?></b><?php echo $x['status'] === 'cancelled' ? ' <span class="cs-tag red">abgesagt</span>' : ''; ?><div class="cs-muted"><?php echo e($dt((int)$x['starts'])); ?><?php echo $x['location'] !== '' ? ' · <span data-no-i18n>' . e($x['location']) . '</span>' : ''; ?></div></div><?php endforeach; ?>
</section>
<section class="cs-card sz-m"><h2>📜 Regeln</h2><p class="cs-text" data-no-i18n><?php echo $s['rules'] !== '' ? e(mb_strimwidth($s['rules'], 0, 600, ' …')) : '<span class="cs-muted">Noch keine Regeln hinterlegt.</span>'; ?></p>
    <?php if (mb_strlen($s['rules']) > 600): ?><a class="btn btn-sm" href="spaces.php?s=<?php echo $sl; ?>&amp;tab=rules">Alle Regeln</a><?php endif; ?></section>
<?php if ($uid && $rank < CS_RANK['owner']): ?>
<section class="cs-card sz-xl"><details class="cs-more"><summary>⚑ Diesen Raum bei GhostNode melden (Missbrauch, rechtswidrige Inhalte)</summary>
    <form method="POST" action="spaces.php" class="cs-form" style="margin-top:10px"><?php echo $hid('platform_report'); ?>
    <label>Grund<select name="reason" required><?php foreach (CS_PLATFORM_REASONS as $k => $l) echo '<option value="' . $k . '">' . e($l) . '</option>'; ?></select></label>
    <label>Hinweis (optional)<input type="text" name="note" maxlength="1000"></label><div class="wide"><button class="btn">Meldung schicken</button></div></form></details></section>
<?php endif; ?>

<?php elseif ($tab === 'rules'): ?>
<section class="cs-card sz-xl"><h2>📜 Regeln</h2><p class="cs-text" data-no-i18n><?php echo $s['rules'] !== '' ? e($s['rules']) : '<span class="cs-muted">Noch keine Regeln hinterlegt.</span>'; ?></p></section>
<?php if (cs_can($s, $uid, 'settings')): ?><form class="cs-card sz-xl" method="POST" action="spaces.php"><?php echo $hid('rules'); ?><h2>✏ Regeln bearbeiten</h2>
    <div class="cs-form"><label class="wide">Text (bis 8000 Zeichen; ohne Formatierung)<textarea name="rules" rows="12" maxlength="8000"><?php echo e($s['rules']); ?></textarea></label></div><button class="btn btn-gold" style="margin-top:10px">💾 Speichern</button></form><?php endif; ?>

<?php elseif ($tab === 'board'): $board = cs_board($s, $uid); $canMod = cs_can($s, $uid, 'posts_mod'); ?>
<form class="cs-card sz-xl" method="POST" action="spaces.php"><?php echo $hid('post'); ?><h2>💬 Neuer Beitrag</h2>
    <div class="cs-form"><label class="wide">Text (bis 2000 Zeichen, keine 18+-Inhalte)<textarea name="body" rows="3" minlength="2" maxlength="2000" required></textarea></label></div>
    <p class="cs-muted">Auffällige Beiträge (z. B. viele Links, Wörter aus der Wortliste) hält die Auto-Moderation kurz an, bis ein Mensch aus dem Team geprüft hat – du siehst dann den Grund.</p><button class="btn btn-gold">Veröffentlichen</button></form>
<?php if (!$board): ?><section class="cs-card sz-xl"><p class="cs-muted" style="margin:0">Noch keine Beiträge.</p></section><?php endif; ?>
<?php $renderPost = function (array $p, bool $top) use ($hid, $dt, $canMod, $uid): string {
    $h = '<div class="' . ($top ? 'cs-post' : 'cs-comment') . '" id="p' . $p['id'] . '"><div class="cs-row"><b data-no-i18n>' . e($p['author']) . '</b><span class="cs-muted">' . e($dt($p['created'])) . '</span>'
        . ($p['state'] !== 'visible' ? '<span class="cs-tag gold">' . e(['held' => 'wartet auf Prüfung', 'hidden' => 'ausgeblendet bis zur Prüfung', 'rejected' => 'ausgeblendet'][$p['state']] ?? $p['state']) . '</span>' : '') . '</div>'
        . (!empty($p['gone']) ? '<p class="cs-text cs-muted">🗑 Beitrag gelöscht</p></div>' : '<p class="cs-text" data-no-i18n>' . e($p['body']) . '</p>');
    if (!empty($p['gone'])) return $h;   // Konto gelöscht: nur Platzhalter, die Antworten darunter bleiben
    if ($p['notice'] !== '') $h .= '<div class="cs-note">Nur für dich sichtbar: ' . e($p['notice']) . ' · <a href="moderation.php">Moderations-Hinweise</a></div>';
    $h .= '<div class="cs-acts" style="margin-top:6px">';
    if ($p['own']) $h .= '<form method="POST" action="spaces.php">' . $hid('post_delete', ['id' => $p['id']]) . '<button class="btn btn-sm">🗑 Löschen</button></form>';
    elseif ($p['state'] === 'visible') $h .= '<form method="POST" action="spaces.php">' . $hid('post_report', ['id' => $p['id']]) . '<select name="reason" aria-label="Grund der Meldung">' . implode('', array_map(fn($k, $l) => '<option value="' . $k . '">' . e($l) . '</option>', array_keys(AM_REPORT_REASONS), AM_REPORT_REASONS)) . '</select><button class="btn btn-sm">⚑ Melden</button></form>';
    if ($canMod && $p['state'] === 'visible' && !$p['own']) $h .= '<form method="POST" action="spaces.php">' . $hid('post_mod', ['id' => $p['id'], 'do' => 'hide']) . '<input type="text" name="reason" minlength="3" maxlength="300" required placeholder="Grund" aria-label="Grund zum Ausblenden"><button class="btn btn-sm">Ausblenden</button></form>';
    return $h . '</div>';
};
foreach ($board as $p): ?>
<article class="cs-card sz-m"><?php echo $renderPost($p, true); ?>
    <?php foreach ($p['comments'] as $c) echo $renderPost($c, false); ?>
    <?php if ($p['state'] === 'visible'): ?><form method="POST" action="spaces.php" class="cs-acts" style="margin-top:10px"><?php echo $hid('post', ['parent' => $p['id']]); ?><input type="text" name="body" minlength="2" maxlength="2000" required placeholder="Kommentar …" aria-label="Kommentar schreiben" style="flex:1;max-width:none"><button class="btn btn-sm">Antworten</button></form><?php endif; ?>
</article>
<?php endforeach; ?>

<?php elseif ($tab === 'members'): $mem = cs_members_list($s, $uid); $staff = cs_can($s, $uid, 'applications'); $pend = array_filter($mem, fn($m) => $m['status'] === 'pending'); ?>
<?php if ($staff && $pend): ?><section class="cs-card sz-xl"><h2>📨 Offene Beitritts-Anfragen (<?php echo count($pend); ?>)</h2>
    <?php foreach ($pend as $m): ?><div class="cs-post"><div class="cs-row"><b data-no-i18n><?php echo e($m['name']); ?></b><span class="cs-muted"><?php echo e($dt($m['joined'])); ?></span></div><p class="cs-text" data-no-i18n><?php echo e($m['application']); ?></p>
        <div class="cs-acts"><form method="POST" action="spaces.php"><?php echo $hid('app_decide', ['target' => $m['user_id'], 'accept' => 1]); ?><button class="btn btn-sm btn-gold">✓ Annehmen</button></form>
        <form method="POST" action="spaces.php"><?php echo $hid('app_decide', ['target' => $m['user_id'], 'accept' => 0]); ?><input type="text" name="reason" maxlength="300" placeholder="Notiz (optional)" aria-label="Notiz zur Ablehnung"><button class="btn btn-sm">✕ Ablehnen</button></form></div></div><?php endforeach; ?></section><?php endif; ?>
<section class="cs-card sz-xl"><h2>👥 Mitglieder (<?php echo count(array_filter($mem, fn($m) => $m['status'] === 'active')); ?>)</h2><div class="cs-scroll"><table class="cs-tbl">
    <tr><th>Name</th><th>Rolle</th><th>Seit</th><?php if ($staff): ?><th>Team-Aktionen</th><?php endif; ?></tr>
    <?php foreach ($mem as $m): if ($m['status'] === 'pending') continue; ?>
    <tr><td data-no-i18n><?php echo e($m['name']); ?></td><td><?php echo $m['status'] === 'banned' ? '<span class="cs-tag red">gesperrt</span> <span class="cs-muted" data-no-i18n>' . e($m['reason']) . '</span>' : e($m['role_label']); ?></td><td><?php echo e(date('d.m.Y', $m['joined'])); ?></td>
    <?php if ($staff): $c = $m['can']; ?><td><div class="cs-acts">
        <?php if ($c['roles']): ?><form method="POST" action="spaces.php"><?php echo $hid('role', ['target' => $m['user_id']]); ?><select name="role" aria-label="Rolle"><?php foreach ($c['roles'] as $r) echo '<option value="' . $r . '"' . ($m['role'] === $r ? ' selected' : '') . '>' . e(CS_ROLES[$r]) . '</option>'; ?></select><button class="btn btn-sm">Rolle setzen</button></form><?php endif; ?>
        <?php if ($c['kick']): ?><form method="POST" action="spaces.php"><?php echo $hid('kick', ['target' => $m['user_id']]); ?><button class="btn btn-sm">Entfernen</button></form><?php endif; ?>
        <?php if ($c['ban']): ?><form method="POST" action="spaces.php"><?php echo $hid('ban', ['target' => $m['user_id']]); ?><input type="text" name="reason" minlength="3" maxlength="300" required placeholder="Grund" aria-label="Grund der Sperre"><button class="btn btn-sm">Sperren</button></form><?php endif; ?>
        <?php if ($c['unban']): ?><form method="POST" action="spaces.php"><?php echo $hid('unban', ['target' => $m['user_id']]); ?><button class="btn btn-sm">Sperre aufheben</button></form><?php endif; ?>
        <?php if ($c['transfer']): ?><form method="POST" action="spaces.php"><?php echo $hid('transfer', ['target' => $m['user_id']]); ?><button class="btn btn-sm">Raum übertragen</button></form><?php endif; ?>
    </div></td><?php endif; ?></tr>
    <?php endforeach; ?></table></div>
    <p class="cs-muted">Die Liste sehen nur Mitglieder dieses Raums. Rollen gelten nur hier: Moderation (Anfragen, Entfernen, Sperren, Prüfen, Protokoll), Verwaltung (zusätzlich Einstellungen, Rollen, Einladungen, Auto-Moderation), Besitzer:in (zusätzlich Export, Übertragen, Löschen).</p></section>

<?php elseif ($tab === 'events'): $ev = cs_events($s, $uid); $past = $isMember ? cs_events($s, $uid, true) : []; $canEv = cs_can($s, $uid, 'events'); $edit = $canEv && isset($_GET['edit']) ? cs_event($s, (int)$_GET['edit']) : null; ?>
<section class="cs-card <?php echo $canEv ? 'sz-m' : 'sz-xl'; ?>"><h2>📅 Anstehend</h2>
    <?php if (!$ev): ?><p class="cs-muted" style="margin:0">Keine anstehenden Termine.</p><?php endif; ?>
    <?php foreach ($ev as $x): ?><div class="cs-post"><div class="cs-row"><b data-no-i18n><?php echo e($x['title']); ?></b><span class="cs-tag"><?php echo e(CS_EVIS[$x['visibility']] ?? ''); ?></span><?php echo $x['status'] === 'cancelled' ? '<span class="cs-tag red">abgesagt</span>' : ''; ?></div>
        <div class="cs-muted"><?php echo e($dt((int)$x['starts'])); ?><?php echo (int)$x['ends'] ? ' – ' . e($dt((int)$x['ends'])) : ''; ?><?php echo $x['location'] !== '' ? ' · <span data-no-i18n>' . e($x['location']) . '</span>' : ''; ?></div>
        <?php if ($x['descr'] !== ''): ?><p class="cs-text" data-no-i18n><?php echo e($x['descr']); ?></p><?php endif; ?>
        <?php if ($canEv && $x['status'] === 'planned'): ?><div class="cs-acts" style="margin-top:6px"><a class="btn btn-sm" href="spaces.php?s=<?php echo $sl; ?>&amp;tab=events&amp;edit=<?php echo (int)$x['id']; ?>">Bearbeiten</a><form method="POST" action="spaces.php"><?php echo $hid('event_cancel', ['id' => (int)$x['id']]); ?><button class="btn btn-sm">Absagen</button></form></div><?php endif; ?></div><?php endforeach; ?>
    <?php if ($past): ?><details class="cs-more" style="margin-top:10px"><summary>Vergangene Termine (<?php echo count($past); ?>)</summary><?php foreach ($past as $x): ?><div class="cs-muted"><?php echo e(date('d.m.Y', (int)$x['starts'])); ?> · <span data-no-i18n><?php echo e($x['title']); ?></span></div><?php endforeach; ?></details><?php endif; ?>
</section>
<?php if ($canEv): $ve = $edit ?: ['id' => 0, 'title' => '', 'descr' => '', 'starts' => 0, 'ends' => 0, 'location' => '', 'visibility' => 'members']; ?>
<form class="cs-card sz-m" method="POST" action="spaces.php"><?php echo $hid('event_save', ['id' => (int)$ve['id']]); ?><h2><?php echo $edit ? '✏ Termin bearbeiten' : '＋ Neuer Termin'; ?></h2><div class="cs-form">
    <label class="wide">Titel<input type="text" name="title" minlength="3" maxlength="100" required value="<?php echo e($ve['title']); ?>"></label>
    <label>Beginn<input type="datetime-local" name="starts" required value="<?php echo (int)$ve['starts'] ? e(date('Y-m-d\TH:i', (int)$ve['starts'])) : ''; ?>"></label>
    <label>Ende (optional)<input type="datetime-local" name="ends" value="<?php echo (int)$ve['ends'] ? e(date('Y-m-d\TH:i', (int)$ve['ends'])) : ''; ?>"></label>
    <label>Ort (Welt, Instanz, Discord …)<input type="text" name="location" maxlength="200" value="<?php echo e($ve['location']); ?>"></label>
    <label>Sichtbar für<select name="visibility"><?php foreach (CS_EVIS as $k => $l) echo '<option value="' . $k . '"' . ($ve['visibility'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
    <label class="wide">Beschreibung<textarea name="descr" rows="3" maxlength="2000"><?php echo e($ve['descr']); ?></textarea></label></div>
    <div class="cs-row" style="margin-top:10px"><button class="btn btn-gold">💾 Speichern</button><?php if ($edit): ?><a class="btn" href="spaces.php?s=<?php echo $sl; ?>&amp;tab=events">Abbrechen</a><?php endif; ?></div></form>
<?php endif; ?>

<?php elseif ($tab === 'review'): $mode = in_array($_GET['q'] ?? '', ['appeals', 'done'], true) ? (string)$_GET['q'] : 'open'; $me2 = user_load($uid) ?? []; $rows = am_queue($me2, (int)$s['id'], $mode); $cnt = am_counts((int)$s['id'], $me2);
    $form = fn(string $act, int $id) => '<form method="POST" action="spaces.php">' . $hid($act, ['id' => $id]); ?>
<section class="cs-card sz-xl"><h2>🛡 Prüf-Warteschlange dieses Raums</h2>
    <nav class="cs-tabs" aria-label="Filter"><?php foreach (['open' => 'Offen (' . $cnt['open'] . ')', 'appeals' => 'Einsprüche (' . $cnt['appeals'] . ')', 'done' => 'Entschieden'] as $k => $l) echo '<a href="spaces.php?s=' . $sl . '&amp;tab=review' . ($k !== 'open' ? '&amp;q=' . $k : '') . '"' . ($mode === $k ? ' aria-current="page"' : '') . '>' . e($l) . '</a>'; ?></nav>
    <p class="cs-muted">Hier landet, was die Auto-Moderation dieses Raums markiert, zurückgehalten oder nach Meldungen ausgeblendet hat. Freigeben macht den Inhalt sichtbar; Ablehnen lässt ihn verborgen (nichts wird gelöscht). Die Person sieht Grund und Stand und kann einmal Einspruch einlegen.</p>
    <?php echo am_ui_queue($rows, $form, 'cs_name', $mode); ?></section>

<?php elseif ($tab === 'log'): $log = cs_log_list($s, $uid); ?>
<section class="cs-card sz-xl"><h2>🧾 Moderations-Protokoll</h2><div class="cs-scroll"><table class="cs-tbl"><tr><th>Zeit</th><th>Wer</th><th>Aktion</th><th>Betrifft</th><th>Details</th></tr>
    <?php if (!$log): ?><tr><td colspan="5" class="cs-muted">Noch keine Einträge.</td></tr><?php endif; ?>
    <?php foreach ($log as $l): ?><tr><td><?php echo e($dt($l['ts'])); ?></td><td data-no-i18n><?php echo e($l['actor']); ?></td><td><?php echo e($l['action']); ?></td><td data-no-i18n><?php echo e($l['target']); ?></td><td data-no-i18n><?php echo e($l['detail']); ?></td></tr><?php endforeach; ?>
</table></div><p class="cs-muted">Einträge bleiben 400 Tage. Team-Aktionen stehen zusätzlich im Protokoll der Webseite.</p></section>

<?php elseif ($tab === 'invites'): $invs = cs_invites($s, $uid); ?>
<form class="cs-card sz-s" method="POST" action="spaces.php"><?php echo $hid('invite_new'); ?><h2>＋ Einladungslink</h2><div class="cs-form" style="grid-template-columns:minmax(0,1fr)">
    <label>Wie oft nutzbar<input type="number" name="uses" min="1" max="500" value="1"></label><label>Gültig (Tage, 0 = ohne Ablauf)<input type="number" name="days" min="0" max="90" value="7"></label></div>
    <p class="cs-muted">Mit dem Link tritt man direkt bei – auch wenn der Raum sonst Anfragen verlangt.</p><button class="btn btn-gold">Erstellen</button></form>
<section class="cs-card sz-l"><h2>🔗 Einladungslinks</h2><div class="cs-scroll"><table class="cs-tbl"><tr><th>Link</th><th>Genutzt</th><th>Gültig bis</th><th></th></tr>
    <?php if (!$invs): ?><tr><td colspan="4" class="cs-muted">Noch keine Links.</td></tr><?php endif; ?>
    <?php foreach ($invs as $i): $dead = ((int)$i['expires'] && (int)$i['expires'] < time()) || (int)$i['uses'] >= (int)$i['max_uses']; ?>
    <tr><td><code data-no-i18n>spaces.php?invite=<?php echo e($i['code']); ?></code><?php echo $dead ? ' <span class="cs-tag red">verbraucht/abgelaufen</span>' : ''; ?></td><td><?php echo (int)$i['uses']; ?> / <?php echo (int)$i['max_uses']; ?></td><td><?php echo (int)$i['expires'] ? e($dt((int)$i['expires'])) : 'ohne Ablauf'; ?></td>
    <td><form method="POST" action="spaces.php"><?php echo $hid('invite_delete', ['id' => (int)$i['id']]); ?><button class="btn btn-sm">Löschen</button></form></td></tr><?php endforeach; ?></table></div></section>

<?php elseif ($tab === 'settings'): ?>
<form class="cs-card sz-m" method="POST" action="spaces.php"><?php echo $hid('update'); ?><h2>⚙ Einstellungen</h2><div class="cs-form">
    <label class="wide">Name<input type="text" name="name" minlength="3" maxlength="60" required value="<?php echo e($s['name']); ?>"></label>
    <label class="wide">Beschreibung<textarea name="descr" rows="4" maxlength="1500"><?php echo e($s['descr']); ?></textarea></label>
    <label>Beitritt<select name="join_mode"><?php foreach (CS_JOIN as $k => $l) echo '<option value="' . $k . '"' . ($s['join_mode'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
    <label>Sichtbarkeit<select name="visibility"><?php foreach (CS_VIS as $k => $l) echo '<option value="' . $k . '"' . ($s['visibility'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></label>
    <label>VRChat-Gruppe (grp_…)<input type="text" name="vrc_group" maxlength="40" value="<?php echo e($s['vrc_group']); ?>"></label>
    <label>Frage bei Anfragen<input type="text" name="apply_question" maxlength="200" value="<?php echo e($s['apply_question']); ?>"></label></div>
    <button class="btn btn-gold" style="margin-top:10px">💾 Speichern</button></form>
<?php if (cs_can($s, $uid, 'automod')): ?><form class="cs-card sz-m" method="POST" action="spaces.php"><?php echo $hid('automod'); ?><h2>🤖 Auto-Moderation dieses Raums</h2>
    <?php echo am_ui_config_fields(am_config((int)$s['id']), false); ?><button class="btn btn-gold" style="margin-top:10px">💾 Regeln speichern</button></form><?php endif; ?>

<?php elseif ($tab === 'data'): $admins = $s['status'] === 'active' ? array_filter(cs_members_list($s, $uid), fn($m) => $m['role'] === 'admin' && $m['status'] === 'active') : []; ?>
<section class="cs-card sz-m"><h2>📦 Alles exportieren</h2><p class="cs-muted">Einstellungen, Mitglieder (Nummer und Anzeigename), Termine, Beiträge, Einladungen, Protokoll und die Auto-Moderation (Regeln, Warteschlange, Meldungen) als JSON-Datei. Die Daten gehören eurer Community.</p>
    <form method="POST" action="spaces.php"><?php echo $hid('export'); ?><button class="btn btn-gold">⬇ Export herunterladen</button></form></section>
<section class="cs-card sz-m"><h2>🔁 Raum übertragen</h2>
    <?php if (!$admins || $s['status'] !== 'active'): ?><p class="cs-muted">Übertragen geht an ein Mitglied mit der Rolle „Verwaltung“<?php echo $s['status'] !== 'active' ? ' (nicht, solange der Raum gesperrt ist)' : ' – vergib die Rolle zuerst unter „Mitglieder“'; ?>.</p>
    <?php else: ?><form method="POST" action="spaces.php" class="cs-acts"><?php echo $hid('transfer'); ?><select name="target" aria-label="Neue Besitzer:in"><?php foreach ($admins as $a) echo '<option value="' . (int)$a['user_id'] . '">' . e($a['name']) . '</option>'; ?></select><button class="btn">Übertragen</button></form><?php endif; ?></section>
<form class="cs-card sz-xl" method="POST" action="spaces.php"><?php echo $hid('delete'); ?><h2 style="color:var(--accent-red)">🗑 Raum endgültig löschen</h2>
    <p class="cs-muted">Löscht den Raum mit allen Mitgliedschaften, Terminen, Beiträgen, Einladungen, dem Protokoll und den Daten der Auto-Moderation. Das lässt sich nicht rückgängig machen – lade vorher den Export herunter. Im Protokoll der Webseite bleibt nur „Raum gelöscht“.</p>
    <div class="cs-form"><label>Zur Bestätigung das Kürzel „<?php echo e($s['slug']); ?>“ eintippen<input type="text" name="confirm" required autocomplete="off"></label></div><button class="btn" style="margin-top:10px">Endgültig löschen</button></form>
<?php endif; ?>
<?php endif; ?>
</div>
</main>
</body></html>
