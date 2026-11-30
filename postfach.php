<?php
declare(strict_types=1);
/**
 * 📬 Postfach (9.6) – Mails von Diensten auf diesem Server (Gameserver-Panel, Mastodon …) an die interne Adresse u<ID>@post.<domain>.
 * <title>Postfach</title>
 *   postfach.php            Liste der eigenen Mails, interne Adresse, „Alle gelesen“, „Postfach leeren“
 *   postfach.php?id=N       Lesen (wird dabei als gelesen markiert); &ansicht=html zeigt die bereinigte HTML-Fassung
 * Immer nur die eigenen Mails (inbox_get/inbox_list prüfen user_id). Logik: inc/modules/inbox.php.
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
        case 'delete': $_SESSION['pf_flash'] = inbox_delete($uid, $id) ? ['ok', 'Nachricht gelöscht.'] : ['err', 'Nachricht nicht gefunden.']; break;
        case 'readall': $_SESSION['pf_flash'] = ['ok', inbox_mark_all($uid) . ' Nachricht(en) als gelesen markiert.']; break;
        case 'empty':
            if (($_POST['confirm'] ?? '') !== '1') { $_SESSION['pf_flash'] = ['err', 'Bitte das Leeren bestätigen.']; break; }
            $_SESSION['pf_flash'] = ['ok', 'Postfach geleert (' . inbox_empty($uid) . ' Nachricht(en)).']; break;
        default: $_SESSION['pf_flash'] = ['err', 'Unbekannte Aktion.'];
    }
    header('Location: ' . $back); exit;
}

$msg = $_SESSION['pf_flash'] ?? null; unset($_SESSION['pf_flash']);
$cur = isset($_GET['id']) ? inbox_get($uid, (int)$_GET['id']) : null;
if ($cur && $cur['read_at'] === null) { inbox_mark($uid, (int)$cur['id'], true); $cur['read_at'] = time(); }
$html = $cur && ($_GET['ansicht'] ?? '') === 'html' && (string)$cur['body_html_sanitized'] !== '';
$list = inbox_list($uid, 100);
$cnt = inbox_counts($uid);
$addr = inbox_address($uid);
$fmtSize = fn(int $b) => $b >= 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : max(1, (int)ceil($b / 1024)) . ' KB';
$sender = fn(array $r) => (string)($r['from_name'] !== '' ? $r['from_name'] : ($r['from_addr'] !== '' ? $r['from_addr'] : 'Unbekannt'));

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
.pf-acts{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:10px}.pf-acts form{display:inline-flex;gap:8px;align-items:center;margin:0}
.pf-acts label{font-size:.85rem;color:var(--text-muted);display:inline-flex;gap:6px;align-items:center;min-height:28px}
.pf-list{list-style:none;margin:0;padding:0}
.pf-list a{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:2px 10px;padding:10px 12px;margin:0 -12px;border-radius:8px;color:inherit;text-decoration:none;min-height:44px;box-sizing:border-box}
.pf-list a:hover,.pf-list a:focus-visible{background:rgba(56,213,230,.08)}.pf-list a.on{background:rgba(243,194,98,.10);outline:1px solid rgba(243,194,98,.4)}
.pf-list .pf-from{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.pf-list .pf-sub{grid-column:1 / -1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--text-muted);font-size:.85rem}
.pf-list .pf-when{font-size:.75rem;color:var(--text-muted);white-space:nowrap}
.pf-list .new .pf-from,.pf-list .new .pf-sub{font-weight:700;color:var(--text-color,#e2e8f0)}.pf-dot{display:inline-block;width:8px;height:8px;border-radius:50%;background:var(--accent-cyan);margin-right:6px;vertical-align:middle}
.pf-dl{display:grid;grid-template-columns:auto minmax(0,1fr);gap:4px 12px;margin:0 0 12px;font-size:.9rem}.pf-dl dt{color:var(--text-muted)}.pf-dl dd{margin:0;overflow-wrap:anywhere}
.pf-body{white-space:pre-wrap;overflow-wrap:anywhere;font-size:.95rem;line-height:1.55;padding:12px 14px;border:1px solid var(--border-color);border-radius:8px;max-height:70vh;overflow:auto}
.pf-html{white-space:normal}.pf-html a{color:var(--accent-cyan)}.pf-html table{border-collapse:collapse;max-width:100%}.pf-html td,.pf-html th{padding:4px 6px;vertical-align:top}
.pf-img{display:inline-block;font-size:.8rem;color:var(--text-muted);border:1px dashed var(--border-color);border-radius:4px;padding:1px 6px}
.pf-msg{padding:12px 16px;border:1px solid var(--accent-green)}.pf-msg.err{border-color:var(--accent-red)}
.pf-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.pf-card .btn{min-height:28px}
@media (pointer:coarse){.pf-card .btn,.pf-acts label{min-height:44px}}
</style></head><body class="pf">
<main class="wrapper pf-wrap" id="main">
<div class="pf-grid nx-masonry">
<?php if ($msg): ?><div class="pf-card sz-xl pf-msg<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo e($msg[1]); ?></div><?php endif; ?>
<section class="pf-card sz-xl"><h1>📬 Postfach</h1>
    <p class="pf-muted" style="margin:0">Deine interne Adresse für Dienste auf diesem Server, zum Beispiel das Gameserver-Panel und Mastodon. Bestätigungen, Passwort-Links und Hinweise dieser Dienste landen hier – auch wenn du keine eigene E-Mail-Adresse hinterlegt hast.</p>
    <div class="pf-addr"><code data-no-i18n id="pf-addr"><?php echo e($addr); ?></code><button type="button" class="btn btn-sm" data-pf-copy="<?php echo e($addr); ?>" aria-label="Adresse kopieren">⧉ Kopieren</button></div>
    <p class="pf-muted" style="margin:0">Nur Mails von Diensten dieses Servers kommen an. <?php echo $cnt['n']; ?> Nachricht(en), <?php echo $cnt['unread']; ?> ungelesen, <?php echo e($fmtSize($cnt['bytes'])); ?> von <?php echo INBOX_CAP_BYTES / 1048576; ?> MB · Nachrichten werden nach <?php echo INBOX_RETENTION_DAYS; ?> Tagen gelöscht, Anhänge nie gespeichert.</p>
    <?php if ($cnt['n']): ?><div class="pf-acts">
        <?php if ($cnt['unread']): ?><form method="POST" action="postfach.php"><input type="hidden" name="action" value="readall"><button class="btn btn-sm">✓ Alle als gelesen markieren</button></form><?php endif; ?>
        <form method="POST" action="postfach.php"><input type="hidden" name="action" value="empty"><label><input type="checkbox" name="confirm" value="1" required> alle Nachrichten endgültig löschen</label><button class="btn btn-sm btn-danger">🗑 Postfach leeren</button></form>
    </div><?php endif; ?>
</section>
<section class="pf-card <?php echo $cur ? 'sz-m' : 'sz-xl'; ?>" aria-label="Nachrichten"><h2>Nachrichten</h2>
<?php if (!$list): ?><p class="pf-muted" style="margin:0">Noch keine Nachrichten.</p><?php else: ?>
    <ul class="pf-list">
    <?php foreach ($list as $r): $isNew = $r['read_at'] === null; ?>
        <li class="<?php echo $isNew ? 'new' : ''; ?>"><a href="postfach.php?id=<?php echo (int)$r['id']; ?>"<?php echo $cur && (int)$cur['id'] === (int)$r['id'] ? ' class="on" aria-current="true"' : ''; ?>>
            <span class="pf-from" data-no-i18n><?php echo $isNew ? '<span class="pf-dot" aria-hidden="true"></span><span class="pf-sr">Ungelesen: </span>' : ''; ?><?php echo e($sender($r)); ?></span>
            <span class="pf-when"><?php echo e(date('d.m.Y H:i', (int)$r['received'])); ?></span>
            <span class="pf-sub" data-no-i18n><?php echo e($r['subject'] !== '' ? $r['subject'] : '(ohne Betreff)'); ?><?php echo (int)$r['attachments'] ? ' · 📎 entfernt' : ''; ?></span></a></li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
</section>
<?php if ($cur): ?>
<article class="pf-card sz-m" aria-labelledby="pf-subj">
    <h2 id="pf-subj" data-no-i18n><?php echo e($cur['subject'] !== '' ? $cur['subject'] : '(ohne Betreff)'); ?></h2>
    <dl class="pf-dl"><dt>Von</dt><dd data-no-i18n><?php echo e($cur['from_name'] !== '' ? $cur['from_name'] . ' <' . $cur['from_addr'] . '>' : $cur['from_addr']); ?></dd>
        <dt>Empfangen</dt><dd><?php echo e(date('d.m.Y H:i', (int)$cur['received'])); ?> · <?php echo e($fmtSize((int)$cur['size'])); ?></dd></dl>
    <div class="pf-acts" style="margin:0 0 12px">
        <?php if ((string)$cur['body_html_sanitized'] !== ''): ?><a class="btn btn-sm" href="postfach.php?id=<?php echo (int)$cur['id']; ?><?php echo $html ? '' : '&amp;ansicht=html'; ?>"><?php echo $html ? '📝 Als Text' : '🖼 HTML-Ansicht (ohne Bilder)'; ?></a><?php endif; ?>
        <form method="POST" action="postfach.php"><input type="hidden" name="action" value="unread"><input type="hidden" name="id" value="<?php echo (int)$cur['id']; ?>"><button class="btn btn-sm">✉ Ungelesen</button></form>
        <form method="POST" action="postfach.php"><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?php echo (int)$cur['id']; ?>"><button class="btn btn-sm btn-danger">🗑 Löschen</button></form>
        <a class="btn btn-sm" href="postfach.php">✕ Schließen</a>
    </div>
    <?php if ($html): ?><div class="pf-body pf-html" data-no-i18n><?php echo (string)$cur['body_html_sanitized']; /* bereits streng bereinigt: inbox_html_sanitize() */ ?></div>
    <?php else: ?><div class="pf-body" data-no-i18n><?php echo e((string)$cur['body_text'] !== '' ? $cur['body_text'] : '(kein Text)'); ?></div><?php endif; ?>
</article>
<?php elseif (isset($_GET['id'])): ?><section class="pf-card sz-xl" role="alert"><p style="margin:0">Diese Nachricht gibt es nicht (mehr).</p></section><?php endif; ?>
</div>
</main>
<script src="assets/js/postfach.js"></script>
</body></html>
