<?php
declare(strict_types=1);
/**
 * 📬 Postfach (9.6) – Mails an die eigenen Adressen; 9.7 mit eingeschaltetem Mailserver („ghostnode mail an“) auch von außen,
 * mit Spam-Ordner, Schreiben, Antworten und „Gesendet“.
 * <title>Postfach</title>
 *   postfach.php                    Posteingang, Adressen, „Alle gelesen“, „Postfach leeren“
 *   postfach.php?ordner=spam        Spam (von rspamd markiert oder selbst verschoben)
 *   postfach.php?ordner=gesendet    gesendete Mails (&gesendet=N öffnet eine)
 *   postfach.php?id=N               Lesen (wird dabei als gelesen markiert); &ansicht=html zeigt die bereinigte HTML-Fassung
 *   postfach.php?neu=1 | ?antwort=N Schreiben / Antworten (nur mit Recht mail.send, siehe mail_send_denied)
 *   postfach.php?ordner=papierkorb  Papierkorb (Löschen dort = endgültig) · ?ordner=f<ID> eigener Ordner
 *   postfach.php?ordner=filter      ⚙ Filter: Regeln (&test=ID prüft gegen die letzten 20 Mails), Ordner, Absender sperren/erlauben, Abwesenheitsnotiz
 * Logik der Filter: inc/modules/inbox_filter.php.
 * Immer nur die eigenen Mails (inbox_get/inbox_list/mail_sent_* prüfen user_id). Logik: inc/modules/inbox.php.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/inbox.php';

$me = current_user();
$uid = $me ? (int)$me['id'] : 0;
if (!$uid) { header('Location: admin.php?next=' . urlencode('postfach.php')); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    guard_post();
    $id = (int)($_POST['id'] ?? 0);
    $back = 'postfach.php';
    switch ((string)($_POST['action'] ?? '')) {
        case 'unread': inbox_mark($uid, $id, false); $_SESSION['pf_flash'] = ['ok', 'Als ungelesen markiert.']; break;
        case 'read':   inbox_mark($uid, $id, true); $back .= '?id=' . $id; break;
        case 'delete':   // erst Papierkorb, im Papierkorb endgültig
            $row = inbox_get($uid, $id);
            if ($row && $row['trashed_at'] === null) { inbox_trash($uid, $id); $_SESSION['pf_flash'] = ['ok', 'In den Papierkorb verschoben.']; }
            else { $_SESSION['pf_flash'] = inbox_delete($uid, $id) ? ['ok', 'Nachricht endgültig gelöscht.'] : ['err', 'Nachricht nicht gefunden.']; if ($row) $back .= '?ordner=papierkorb'; }
            break;
        case 'star': case 'unstar': inbox_star($uid, $id, $_POST['action'] === 'star'); $back .= '?id=' . $id; break;
        case 'move': $_SESSION['pf_flash'] = inbox_move($uid, $id, (int)($_POST['folder'] ?? 0)) ? ['ok', 'Verschoben.'] : ['err', 'Nachricht oder Ordner nicht gefunden.']; break;
        case 'trash_empty': $_SESSION['pf_flash'] = ['ok', 'Papierkorb geleert (' . inbox_trash_empty($uid) . ' Nachricht(en)).']; $back .= '?ordner=papierkorb'; break;
        case 'folder_add': case 'folder_rename': case 'folder_delete': case 'rule_save': case 'rule_delete': case 'rule_up': case 'rule_down':
        case 'sender_add': case 'sender_del': case 'vacation_save':
            $back .= '?ordner=filter';
            try {
                $a = (string)$_POST['action'];
                if ($a === 'folder_add') { inbox_folder_add($uid, (string)($_POST['name'] ?? '')); $_SESSION['pf_flash'] = ['ok', 'Ordner angelegt.']; }
                elseif ($a === 'folder_rename') $_SESSION['pf_flash'] = inbox_folder_rename($uid, $id, (string)($_POST['name'] ?? '')) ? ['ok', 'Ordner umbenannt.'] : ['err', 'Ordner nicht gefunden.'];
                elseif ($a === 'folder_delete') $_SESSION['pf_flash'] = inbox_folder_delete($uid, $id) ? ['ok', 'Ordner gelöscht – seine Mails sind wieder im Posteingang.'] : ['err', 'Ordner nicht gefunden.'];
                elseif ($a === 'rule_save') { inbox_rule_save($uid, ['enabled' => !empty($_POST['enabled']), 'action' => (string)($_POST['rule_action'] ?? '')] + $_POST, $id); $_SESSION['pf_flash'] = ['ok', 'Regel gespeichert.']; }
                elseif ($a === 'rule_delete') $_SESSION['pf_flash'] = inbox_rule_delete($uid, $id) ? ['ok', 'Regel gelöscht.'] : ['err', 'Regel nicht gefunden.'];
                elseif ($a === 'rule_up' || $a === 'rule_down') inbox_rule_move($uid, $id, $a === 'rule_up' ? -1 : 1);
                elseif ($a === 'sender_add') { inbox_sender_add($uid, (string)($_POST['kind'] ?? ''), (string)($_POST['pattern'] ?? '')); $_SESSION['pf_flash'] = ['ok', 'Eingetragen.']; }
                elseif ($a === 'sender_del') $_SESSION['pf_flash'] = inbox_sender_del($uid, $id) ? ['ok', 'Eintrag entfernt.'] : ['err', 'Eintrag nicht gefunden.'];
                elseif ($a === 'vacation_save') { inbox_vacation_save($uid, !empty($_POST['enabled']), (string)($_POST['subject'] ?? ''), (string)($_POST['body'] ?? ''), (string)($_POST['date_from'] ?? ''), (string)($_POST['date_to'] ?? '')); $_SESSION['pf_flash'] = ['ok', 'Abwesenheitsnotiz gespeichert.']; }
            } catch (InboxError $e) { $_SESSION['pf_flash'] = ['err', $e->getMessage()]; }
            break;
        case 'spam':   $_SESSION['pf_flash'] = inbox_mark_spam($uid, $id, true) ? ['ok', 'In den Spam-Ordner verschoben.'] : ['err', 'Nachricht nicht gefunden.']; break;
        case 'nospam': $_SESSION['pf_flash'] = inbox_mark_spam($uid, $id, false) ? ['ok', 'Zurück in den Posteingang verschoben.'] : ['err', 'Nachricht nicht gefunden.']; $back .= '?ordner=spam'; break;
        case 'readall': $_SESSION['pf_flash'] = ['ok', inbox_mark_all($uid) . ' Nachricht(en) als gelesen markiert.']; break;
        case 'empty':
            if (($_POST['confirm'] ?? '') !== '1') { $_SESSION['pf_flash'] = ['err', 'Bitte das Leeren bestätigen.']; break; }
            $_SESSION['pf_flash'] = ['ok', 'Postfach geleert (' . inbox_empty($uid) . ' Nachricht(en)).']; break;
        case 'sent_delete': $_SESSION['pf_flash'] = mail_sent_delete($uid, $id) ? ['ok', 'Gesendete Nachricht gelöscht.'] : ['err', 'Nachricht nicht gefunden.']; $back .= '?ordner=gesendet'; break;
        case 'send':
            $draft = ['to' => mb_substr((string)($_POST['to'] ?? ''), 0, 3000), 'subject' => mb_substr((string)($_POST['subject'] ?? ''), 0, 300),
                'body' => mb_substr((string)($_POST['body'] ?? ''), 0, MAIL_MAX_BODY + 1), 'reply' => (int)($_POST['reply'] ?? 0)];
            try {
                mail_send($me, $draft['to'], $draft['subject'], $draft['body'], $draft['reply']);
                unset($_SESSION['pf_draft']);
                $_SESSION['pf_flash'] = ['ok', 'Nachricht gesendet. Kommt sie nicht an, meldet sich der Mailserver hier im Posteingang.'];
                $back .= '?ordner=gesendet';
            } catch (InboxError $e) {
                $_SESSION['pf_draft'] = $draft; $_SESSION['pf_flash'] = ['err', $e->getMessage()]; $back .= '?neu=1';
            }
            break;
        default: $_SESSION['pf_flash'] = ['err', 'Unbekannte Aktion.'];
    }
    header('Location: ' . $back); exit;
}

$msg = $_SESSION['pf_flash'] ?? null; unset($_SESSION['pf_flash']);
$folders = inbox_folders($uid);
$fids = array_map(fn($f) => (int)$f['id'], $folders);
$og = (string)($_GET['ordner'] ?? '');
$folder = in_array($og, ['spam', 'gesendet', 'papierkorb', 'filter'], true) || (preg_match('/^f(\d{1,10})$/', $og, $fm) && in_array((int)$fm[1], $fids, true)) ? $og : 'eingang';
$cur = isset($_GET['id']) ? inbox_get($uid, (int)$_GET['id']) : null;
if ($cur) $folder = $cur['trashed_at'] !== null ? 'papierkorb' : ((int)$cur['spam'] === 1 ? 'spam' : ($cur['folder_id'] !== null ? 'f' . (int)$cur['folder_id'] : 'eingang'));
$lf = ['eingang' => 'inbox', 'spam' => 'spam', 'papierkorb' => 'trash'][$folder] ?? $folder;
$back2 = $folder === 'eingang' ? 'postfach.php' : 'postfach.php?ordner=' . $folder;
if ($cur && $cur['read_at'] === null) { inbox_mark($uid, (int)$cur['id'], true); $cur['read_at'] = time(); }
$html = $cur && ($_GET['ansicht'] ?? '') === 'html' && (string)$cur['body_html_sanitized'] !== '';
$sentCur = isset($_GET['gesendet']) ? mail_sent_get($uid, (int)$_GET['gesendet']) : null;
if ($sentCur) $folder = 'gesendet';
$deny = mail_send_denied($me);
$canSend = $deny === '';
$compose = null;
if ($canSend && (isset($_GET['neu']) || isset($_GET['antwort']))) {
    $compose = ['to' => '', 'subject' => '', 'body' => '', 'reply' => 0];
    $orig = isset($_GET['antwort']) ? inbox_get($uid, (int)$_GET['antwort']) : null;
    if ($orig) {
        $compose['reply'] = (int)$orig['id'];
        if ($orig['kind'] !== 'bounce' && filter_var((string)$orig['from_addr'], FILTER_VALIDATE_EMAIL)) $compose['to'] = (string)$orig['from_addr'];
        $compose['subject'] = preg_match('/^\s*(re|aw)\s*:/i', (string)$orig['subject']) ? (string)$orig['subject'] : 'Re: ' . $orig['subject'];
        $q = array_slice(explode("\n", (string)$orig['body_text']), 0, 200);
        $compose['body'] = "\n\nAm " . date('d.m.Y H:i', (int)$orig['received']) . ' schrieb ' . ($orig['from_name'] !== '' ? $orig['from_name'] : $orig['from_addr']) . ":\n> " . implode("\n> ", $q);
    }
    if (isset($_GET['neu']) && is_array($_SESSION['pf_draft'] ?? null)) $compose = $_SESSION['pf_draft'] + $compose;
    unset($_SESSION['pf_draft']);
}
$list = in_array($folder, ['gesendet', 'filter'], true) ? [] : inbox_list($uid, 100, 0, $lf);
$sent = $folder === 'gesendet' ? mail_sent_list($uid, 100) : [];
$cnt = inbox_counts($uid);
$addr = inbox_address($uid);
$main = inbox_user_address($me);
$aliases = mail_enabled() ? inbox_aliases($uid) : [];
$left = max(0, MAIL_DAILY_CAP - mail_sent_today($uid));
$fmtSize = fn(int $b) => $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : max(1, (int)ceil($b / 1024)) . ' KB';
$sender = fn(array $r) => (string)($r['from_name'] !== '' ? $r['from_name'] : ($r['from_addr'] !== '' ? $r['from_addr'] : 'Unbekannt'));
$wide = $cur || $sentCur || $compose;
$fname = []; foreach ($folders as $f) $fname['f' . (int)$f['id']] = (string)$f['name'];
$title = ['eingang' => 'Nachrichten', 'spam' => 'Spam', 'papierkorb' => 'Papierkorb'][$folder] ?? ($fname[$folder] ?? 'Nachrichten');

// Mail-Inhalte kommen von außen: keine fremden Bilder/Medien/Rahmen, Formulare nur an die eigene Seite (zusätzlich zur Bereinigung)
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; img-src 'self' data:; media-src 'none'; "
    . "font-src 'self' data: https://fonts.gstatic.com; connect-src 'self'; frame-src 'none'; form-action 'self'; frame-ancestors 'self'; base-uri 'self'; object-src 'none'");
header('Referrer-Policy: no-referrer');
header('Cache-Control: private, no-store');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Postfach · GhostNode</title>
<meta name="robots" content="noindex">
<?php echo emoji_favicon('📬'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.pf{padding:0;display:block}
.pf-wrap{box-sizing:border-box;width:100%;padding-top:28px;padding-bottom:60px}
.pf-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;align-items:start}
@media (max-width:979px){.pf-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.pf-grid{grid-template-columns:minmax(0,1fr)}}
.pf-grid>.sz-s{grid-column:span 1}.pf-grid>.sz-m{grid-column:span 2}.pf-grid>.sz-l{grid-column:span 3}.pf-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.pf-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.pf-grid>*{grid-column:1 / -1 !important}}
.pf-card{border:1px solid var(--border-color);border-radius:10px;background:var(--panel-bg);padding:18px 20px;min-width:0;box-sizing:border-box}
.pf-card h1{margin:0 0 6px;font-size:1.5rem}.pf-card h2{margin:0 0 10px;font-size:1.05rem;color:var(--accent-gold);overflow-wrap:anywhere}
.pf-muted{color:var(--text-muted);font-size:.85rem}
.pf-addr{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:10px 0}.pf-addr code{font-size:1rem;padding:6px 10px;border:1px solid var(--border-color);border-radius:6px;overflow-wrap:anywhere}
.pf-addr .pf-muted{flex-basis:100%;margin:0}
.pf-acts{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:10px}.pf-acts form{display:inline-flex;gap:8px;align-items:center;margin:0}
.pf-acts label{font-size:.85rem;color:var(--text-muted);display:inline-flex;gap:6px;align-items:center;min-height:28px}
.pf-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:12px 0 0;padding:0;list-style:none}
.pf-tabs a{display:inline-flex;align-items:center;gap:6px;min-height:32px;padding:4px 12px;border:1px solid var(--border-color);border-radius:16px;color:inherit;text-decoration:none;font-size:.9rem}
.pf-tabs a[aria-current="page"]{border-color:var(--accent-cyan);background:rgba(56,213,230,.12)}
.pf-tabs a:focus-visible,.pf-list a:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}
.pf-list{list-style:none;margin:0;padding:0}
.pf-list a{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:2px 10px;padding:10px 12px;margin:0 -12px;border-radius:8px;color:inherit;text-decoration:none;min-height:44px;box-sizing:border-box}
.pf-list a:hover{background:rgba(56,213,230,.08)}.pf-list a.on{background:rgba(243,194,98,.10);outline:1px solid rgba(243,194,98,.4)}
.pf-list .pf-from{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.pf-list .pf-sub{grid-column:1 / -1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--text-muted);font-size:.85rem}
.pf-list .pf-when{font-size:.75rem;color:var(--text-muted);white-space:nowrap}
.pf-list .new .pf-from,.pf-list .new .pf-sub{font-weight:700;color:var(--text-color,#e2e8f0)}.pf-dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--accent-cyan);margin-right:6px;vertical-align:middle}
.pf-dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:4px 12px;margin:0 0 12px;font-size:.9rem}.pf-dl dt{color:var(--text-muted)}.pf-dl dd{margin:0;overflow-wrap:anywhere}
.pf-body{white-space:pre-wrap;overflow-wrap:anywhere;font-size:.95rem;line-height:1.55;padding:12px 14px;border:1px solid var(--border-color);border-radius:8px;max-height:70vh;overflow:auto}
.pf-html{white-space:normal}.pf-html a{color:var(--accent-cyan)}.pf-html table{border-collapse:collapse;max-width:100%}.pf-html td,.pf-html th{padding:4px 6px;vertical-align:top}
.pf-img{display:inline-block;font-size:.8rem;color:var(--text-muted);border:1px dashed var(--border-color);border-radius:4px;padding:1px 6px}
.pf-msg{padding:12px 16px;border:1px solid var(--accent-green)}.pf-msg.err{border-color:var(--accent-red)}
.pf-warn{color:var(--accent-gold);font-size:.85rem}
.pf-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.pf-form{display:grid;gap:10px}.pf-form label{display:grid;gap:4px;font-size:.85rem;color:var(--text-muted)}
.pf-form input,.pf-form textarea{width:100%;box-sizing:border-box;font:inherit;font-size:.95rem;padding:8px 10px;min-height:36px}
.pf-form textarea{min-height:16em;resize:vertical;line-height:1.5}
.pf-form select,.pf-acts select{font:inherit;font-size:.9rem;min-height:32px;padding:4px 8px}
.pf-rules{list-style:none;margin:0;padding:0;display:grid;gap:8px}.pf-rules li{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:6px 10px;align-items:center;padding:8px 10px;border:1px solid var(--border-color);border-radius:8px}
.pf-rules li.off{opacity:.7}.pf-rules .pf-acts{margin:0}.pf-row2{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px}
.pf-chk{display:flex !important;grid-auto-flow:column;align-items:center;gap:8px;min-height:28px}
.pf-card .btn{min-height:28px}
@media (pointer:coarse){.pf-card .btn,.pf-acts label,.pf-tabs a{min-height:44px}}
</style></head><body class="pf">
<main class="wrapper pf-wrap" id="main">
<div class="pf-grid nx-masonry">
<?php if ($msg): ?><div class="pf-card sz-xl pf-msg<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo e($msg[1]); ?></div><?php endif; ?>
<section class="pf-card sz-xl"><h1>📬 Postfach</h1>
<?php if (mail_enabled()): ?>
    <p class="pf-muted" style="margin:0">Deine E-Mail-Adresse auf diesem Server. Mails von außen und von Diensten dieses Servers (Gameserver-Panel, Mastodon …) landen hier; verdächtige Mails sortiert der Spamfilter in den Ordner „Spam“.</p>
    <div class="pf-addr"><code data-no-i18n id="pf-addr"><?php echo e($main); ?></code><button type="button" class="btn btn-sm" data-pf-copy="<?php echo e($main); ?>" aria-label="Adresse kopieren">⧉ Kopieren</button>
        <?php if ($main !== $addr): ?><p class="pf-muted">Feste Adresse (bleibt immer gleich, auch nach einer Namensänderung): <code data-no-i18n><?php echo e($addr); ?></code></p><?php else: ?><p class="pf-muted">Dein Benutzername taugt nicht als E-Mail-Adresse (Umlaute, Sonderzeichen oder ein reservierter Name) – du hast die feste Adresse oben.</p><?php endif; ?>
        <?php foreach ($aliases as $a): ?><p class="pf-muted">Alte Adresse nach Namensänderung, gilt bis <?php echo e(date('d.m.Y', (int)$a['expires'])); ?>: <code data-no-i18n><?php echo e($a['local'] . '@' . mail_domain()); ?></code></p><?php endforeach; ?>
    </div>
<?php else: ?>
    <p class="pf-muted" style="margin:0">Deine interne Adresse für Dienste auf diesem Server, zum Beispiel das Gameserver-Panel und Mastodon. Bestätigungen, Passwort-Links und Hinweise dieser Dienste landen hier – auch wenn du keine eigene E-Mail-Adresse hinterlegt hast.</p>
    <div class="pf-addr"><code data-no-i18n id="pf-addr"><?php echo e($addr); ?></code><button type="button" class="btn btn-sm" data-pf-copy="<?php echo e($addr); ?>" aria-label="Adresse kopieren">⧉ Kopieren</button></div>
<?php endif; ?>
    <p class="pf-muted" style="margin:0"><?php echo mail_enabled() ? '' : 'Nur Mails von Diensten dieses Servers kommen an. '; ?><?php echo $cnt['n']; ?> Nachricht(en), <?php echo $cnt['unread']; ?> ungelesen, <?php echo e($fmtSize($cnt['bytes'])); ?> von <?php echo INBOX_CAP_BYTES / 1048576; ?> MB · Nachrichten werden nach <?php echo INBOX_RETENTION_DAYS; ?> Tagen gelöscht, Anhänge nie gespeichert.</p>
    <nav aria-label="Ordner"><ul class="pf-tabs">
        <li><a href="postfach.php"<?php echo $folder === 'eingang' && !$compose ? ' aria-current="page"' : ''; ?>>📥 Posteingang<?php echo $cnt['unread'] ? ' (' . $cnt['unread'] . ')' : ''; ?></a></li>
        <?php foreach ($folders as $f): ?><li><a href="postfach.php?ordner=f<?php echo (int)$f['id']; ?>"<?php echo $folder === 'f' . (int)$f['id'] ? ' aria-current="page"' : ''; ?> data-no-i18n>📁 <?php echo e((string)$f['name']); ?><?php echo (int)$f['unread'] ? ' (' . (int)$f['unread'] . ')' : ''; ?></a></li><?php endforeach; ?>
        <li><a href="postfach.php?ordner=spam"<?php echo $folder === 'spam' ? ' aria-current="page"' : ''; ?>>🚫 Spam<?php echo $cnt['spam'] ? ' (' . $cnt['spam'] . ')' : ''; ?></a></li>
        <li><a href="postfach.php?ordner=papierkorb"<?php echo $folder === 'papierkorb' ? ' aria-current="page"' : ''; ?>>🗑 Papierkorb<?php echo $cnt['trash'] ? ' (' . $cnt['trash'] . ')' : ''; ?></a></li>
        <li><a href="postfach.php?ordner=filter"<?php echo $folder === 'filter' ? ' aria-current="page"' : ''; ?>>⚙ Filter</a></li>
        <?php if (mail_enabled()): ?><li><a href="postfach.php?ordner=gesendet"<?php echo $folder === 'gesendet' ? ' aria-current="page"' : ''; ?>>📤 Gesendet</a></li>
        <li><?php if ($canSend): ?><a href="postfach.php?neu=1"<?php echo $compose ? ' aria-current="page"' : ''; ?>>✏ Neue Nachricht</a><?php else: ?><span class="pf-muted" data-pf-deny><?php echo e($deny); ?></span><?php endif; ?></li><?php endif; ?>
    </ul></nav>
    <?php if ($cnt['n'] && $folder === 'eingang'): ?><div class="pf-acts">
        <?php if ($cnt['unread']): ?><form method="POST" action="postfach.php"><input type="hidden" name="action" value="readall"><button class="btn btn-sm">✓ Alle als gelesen markieren</button></form><?php endif; ?>
        <form method="POST" action="postfach.php"><input type="hidden" name="action" value="empty"><label><input type="checkbox" name="confirm" value="1" required> alle Nachrichten endgültig löschen</label><button class="btn btn-sm btn-danger">🗑 Postfach leeren</button></form>
    </div><?php endif; ?>
</section>
<?php if ($folder === 'gesendet'): ?>
<section class="pf-card <?php echo $wide ? 'sz-m' : 'sz-xl'; ?>" aria-label="Gesendet"><h2>Gesendet</h2>
<?php if (!$sent): ?><p class="pf-muted" style="margin:0">Noch nichts gesendet.</p><?php else: ?>
    <ul class="pf-list">
    <?php foreach ($sent as $r): ?>
        <li><a href="postfach.php?gesendet=<?php echo (int)$r['id']; ?>"<?php echo $sentCur && (int)$sentCur['id'] === (int)$r['id'] ? ' class="on" aria-current="true"' : ''; ?>>
            <span class="pf-from" data-no-i18n>An: <?php echo e((string)$r['to_addrs']); ?></span>
            <span class="pf-when"><?php echo e(date('d.m.Y H:i', (int)$r['sent_at'])); ?></span>
            <span class="pf-sub" data-no-i18n><?php echo e($r['subject'] !== '' ? $r['subject'] : '(ohne Betreff)'); ?><?php echo $r['status'] !== 'sent' ? ' · ⚠ nicht gesendet' : ''; ?></span></a></li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
    <p class="pf-muted">Heute noch <?php echo $left; ?> von <?php echo MAIL_DAILY_CAP; ?> Empfängern.</p>
</section>
<?php elseif ($folder === 'filter'): require __DIR__ . '/inc/modules/inbox_filter_view.php'; ?>
<?php else: ?>
<section class="pf-card <?php echo $wide ? 'sz-m' : 'sz-xl'; ?>" aria-label="<?php echo e($title); ?>"><h2 data-no-i18n><?php echo e($title); ?></h2>
<?php if ($folder === 'papierkorb' && $list): ?><form method="POST" action="postfach.php" class="pf-acts" style="margin:0 0 10px"><input type="hidden" name="action" value="trash_empty"><button class="btn btn-sm btn-danger">🗑 Papierkorb leeren</button><span class="pf-muted">Wird nach <?php echo INBOX_TRASH_DAYS; ?> Tagen automatisch geleert.</span></form><?php endif; ?>
<?php if (!$list): ?><p class="pf-muted" style="margin:0"><?php echo $folder === 'spam' ? 'Kein Spam.' : ($folder === 'papierkorb' ? 'Der Papierkorb ist leer.' : 'Noch keine Nachrichten.'); ?></p><?php else: ?>
    <?php if ($folder === 'spam'): ?><p class="pf-muted">Vom Spamfilter markiert – Links und Absender mit Vorsicht behandeln.</p><?php endif; ?>
    <ul class="pf-list">
    <?php foreach ($list as $r): $isNew = $r['read_at'] === null; ?>
        <li class="<?php echo $isNew ? 'new' : ''; ?>"><a href="postfach.php?id=<?php echo (int)$r['id']; ?>"<?php echo $cur && (int)$cur['id'] === (int)$r['id'] ? ' class="on" aria-current="true"' : ''; ?>>
            <span class="pf-from" data-no-i18n><?php echo $isNew ? '<span class="pf-dot" aria-hidden="true"></span><span class="pf-sr">Ungelesen: </span>' : ''; ?><?php echo (int)$r['starred'] ? '⭐ ' : ''; ?><?php echo $r['kind'] === 'bounce' ? '↩ ' : ''; ?><?php echo e($sender($r)); ?></span>
            <span class="pf-when"><?php echo e(date('d.m.Y H:i', (int)$r['received'])); ?></span>
            <span class="pf-sub" data-no-i18n><?php echo e($r['subject'] !== '' ? $r['subject'] : '(ohne Betreff)'); ?><?php echo (int)$r['attachments'] ? ' · 📎 entfernt' : ''; ?></span></a></li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
</section>
<?php endif; ?>
<?php if ($compose): ?>
<section class="pf-card sz-m" aria-labelledby="pf-new"><h2 id="pf-new"><?php echo $compose['reply'] ? '↩ Antworten' : '✏ Neue Nachricht'; ?></h2>
    <form method="POST" action="postfach.php" class="pf-form"><input type="hidden" name="action" value="send"><input type="hidden" name="reply" value="<?php echo (int)$compose['reply']; ?>">
        <p class="pf-muted" style="margin:0">Von: <code data-no-i18n><?php echo e(user_label($me) . ' <' . $main . '>'); ?></code></p>
        <label>An (Adressen mit Komma getrennt, höchstens <?php echo MAIL_MAX_RCPT; ?>)<input name="to" required maxlength="3000" autocomplete="off" inputmode="email" value="<?php echo e((string)$compose['to']); ?>" data-no-i18n></label>
        <label>Betreff<input name="subject" maxlength="200" value="<?php echo e((string)$compose['subject']); ?>" data-no-i18n></label>
        <label>Nachricht (nur Text, keine Anhänge)<textarea name="body" maxlength="<?php echo MAIL_MAX_BODY; ?>" data-no-i18n><?php echo e((string)$compose['body']); ?></textarea></label>
        <div class="pf-acts" style="margin:0"><button class="btn btn-gold">📤 Senden</button><a class="btn btn-sm" href="postfach.php">Abbrechen</a>
            <span class="pf-muted">Heute noch <?php echo $left; ?> von <?php echo MAIL_DAILY_CAP; ?> Empfängern · jede gesendete Mail wird protokolliert.</span></div>
    </form>
</section>
<?php elseif ($cur): ?>
<article class="pf-card sz-m" aria-labelledby="pf-subj">
    <h2 id="pf-subj" data-no-i18n><?php echo e($cur['subject'] !== '' ? $cur['subject'] : '(ohne Betreff)'); ?></h2>
    <?php if ((int)$cur['spam'] === 1): ?><p class="pf-warn" role="note">⚠ Vom Spamfilter markiert – nicht auf Links klicken, wenn du den Absender nicht kennst.</p><?php endif; ?>
    <?php if ($cur['kind'] === 'bounce'): ?><p class="pf-warn" role="note">↩ Unzustellbar-Meldung: eine deiner Mails ist nicht angekommen (Grund steht unten).</p><?php endif; ?>
    <dl class="pf-dl"><dt>Von</dt><dd data-no-i18n><?php echo e($cur['from_name'] !== '' ? $cur['from_name'] . ' <' . $cur['from_addr'] . '>' : $cur['from_addr']); ?></dd>
        <?php if ((string)$cur['rcpt'] !== ''): ?><dt>An</dt><dd data-no-i18n><?php echo e((string)$cur['rcpt']); ?></dd><?php endif; ?>
        <dt>Empfangen</dt><dd><?php echo e(date('d.m.Y H:i', (int)$cur['received'])); ?> · <?php echo e($fmtSize((int)$cur['size'])); ?></dd></dl>
    <div class="pf-acts" style="margin:0 0 12px">
        <?php if ($canSend && $cur['kind'] !== 'bounce'): ?><a class="btn btn-sm btn-gold" href="postfach.php?antwort=<?php echo (int)$cur['id']; ?>">↩ Antworten</a><?php endif; ?>
        <?php if ((string)$cur['body_html_sanitized'] !== ''): ?><a class="btn btn-sm" href="postfach.php?id=<?php echo (int)$cur['id']; ?><?php echo $html ? '' : '&amp;ansicht=html'; ?>"><?php echo $html ? '📝 Als Text' : '🖼 HTML-Ansicht (ohne Bilder)'; ?></a><?php endif; ?>
        <form method="POST" action="postfach.php"><input type="hidden" name="action" value="unread"><input type="hidden" name="id" value="<?php echo (int)$cur['id']; ?>"><button class="btn btn-sm">✉ Ungelesen</button></form>
        <form method="POST" action="postfach.php"><input type="hidden" name="action" value="<?php echo (int)$cur['starred'] ? 'unstar' : 'star'; ?>"><input type="hidden" name="id" value="<?php echo (int)$cur['id']; ?>"><button class="btn btn-sm" aria-pressed="<?php echo (int)$cur['starred'] ? 'true' : 'false'; ?>"><?php echo (int)$cur['starred'] ? '⭐ Stern entfernen' : '☆ Stern'; ?></button></form>
        <form method="POST" action="postfach.php"><input type="hidden" name="action" value="<?php echo (int)$cur['spam'] === 1 ? 'nospam' : 'spam'; ?>"><input type="hidden" name="id" value="<?php echo (int)$cur['id']; ?>"><button class="btn btn-sm"><?php echo (int)$cur['spam'] === 1 ? '📥 Kein Spam' : '🚫 Spam'; ?></button></form>
        <form method="POST" action="postfach.php"><input type="hidden" name="action" value="move"><input type="hidden" name="id" value="<?php echo (int)$cur['id']; ?>"><label class="pf-sr" for="pf-mv">Verschieben nach</label><select name="folder" id="pf-mv"><option value="0">📥 Posteingang</option><?php foreach ($folders as $f): ?><option value="<?php echo (int)$f['id']; ?>"<?php echo (int)($cur['folder_id'] ?? 0) === (int)$f['id'] ? ' selected' : ''; ?> data-no-i18n>📁 <?php echo e((string)$f['name']); ?></option><?php endforeach; ?></select><button class="btn btn-sm">↪ Verschieben</button></form>
        <form method="POST" action="postfach.php"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?php echo (int)$cur['id']; ?>"><button class="btn btn-sm btn-danger"><?php echo $cur['trashed_at'] !== null ? '🗑 Endgültig löschen' : '🗑 Löschen'; ?></button></form>
        <a class="btn btn-sm" href="<?php echo e($back2); ?>">✕ Schließen</a>
    </div>
    <?php if ($html): ?><div class="pf-body pf-html" data-no-i18n><?php echo (string)$cur['body_html_sanitized']; /* bereits streng bereinigt: inbox_html_sanitize() */ ?></div>
    <?php else: ?><div class="pf-body" data-no-i18n><?php echo e((string)$cur['body_text'] !== '' ? $cur['body_text'] : '(kein Text)'); ?></div><?php endif; ?>
</article>
<?php elseif ($sentCur): ?>
<article class="pf-card sz-m" aria-labelledby="pf-subj">
    <h2 id="pf-subj" data-no-i18n><?php echo e($sentCur['subject'] !== '' ? $sentCur['subject'] : '(ohne Betreff)'); ?></h2>
    <dl class="pf-dl"><dt>Von</dt><dd data-no-i18n><?php echo e((string)$sentCur['from_addr']); ?></dd><dt>An</dt><dd data-no-i18n><?php echo e((string)$sentCur['to_addrs']); ?></dd>
        <dt>Gesendet</dt><dd><?php echo e(date('d.m.Y H:i', (int)$sentCur['sent_at'])); ?><?php echo $sentCur['status'] !== 'sent' ? ' · ⚠ vom Mailserver nicht angenommen' : ''; ?></dd></dl>
    <div class="pf-acts" style="margin:0 0 12px">
        <form method="POST" action="postfach.php"><input type="hidden" name="action" value="sent_delete"><input type="hidden" name="id" value="<?php echo (int)$sentCur['id']; ?>"><button class="btn btn-sm btn-danger">🗑 Löschen</button></form>
        <a class="btn btn-sm" href="postfach.php?ordner=gesendet">✕ Schließen</a>
    </div>
    <div class="pf-body" data-no-i18n><?php echo e((string)$sentCur['body_text'] !== '' ? (string)$sentCur['body_text'] : '(kein Text)'); ?></div>
</article>
<?php elseif (isset($_GET['id']) || isset($_GET['gesendet'])): ?><section class="pf-card sz-xl" role="alert"><p style="margin:0">Diese Nachricht gibt es nicht (mehr).</p></section><?php endif; ?>
</div>
</main>
<script src="assets/js/postfach.js"></script>
</body></html>
