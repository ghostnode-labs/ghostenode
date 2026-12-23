<?php
declare(strict_types=1);
/**
 * 9.9 Öffentliche Event-Seite: event.php?id=<Event> – Termin, Ort, Plätze, Anmeldung (mit VRChat-verbundenem Konto), Kalender-Export (iCal mit Erinnerung)
 * und die Unterstützer-Ziele des Clubs (nur Links, keine Zahlung hier). Nur Events gelisteter Clubs ohne „nur Mitglieder“ und ohne 18+.
 * Erinnerung: das iCal bringt eine Erinnerung 30 Minuten vorher mit; angemeldete Nexus-Nutzer bekommen zusätzlich die Push-Meldung
 * „zugesagte Club-Events“ (nexus_push.php, Einstellung Vorlaufzeit). Anmeldung ändert hier nur die eigene Zusage (gleiche Regeln wie die App).
 * <title>Event</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/clubs.php';

$id = (int)($_GET['id'] ?? 0);
$page = $id > 0 ? cl4_event_page($id) : null;
if (!$page) { http_response_code(404); }
$msg = ''; $err = ''; $mine = ''; $linked = false;
$me = $page ? current_user() : null;
if ($page && $me) {
    try {
        require_once __DIR__ . '/inc/modules/nexusweb.php';
        $who = nxweb_who((int)$me['id']); $linked = true;
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            if (!csrf_valid()) throw new NcError('Sitzung abgelaufen – bitte die Seite neu laden.');
            $want = (string)($_POST['status'] ?? '');
            $r = cl_rsvp($who, $id, in_array($want, ['going', 'maybe', 'no'], true) ? $want : 'x');
            $msg = (string)$r['msg']; $page = cl4_event_page($id) ?: $page;
        }
        $st = cl_db()->prepare('SELECT status FROM club_rsvp WHERE event_id = ? AND vrc_id = ?'); $st->execute([$id, $who['vrc_id']]); $mine = (string)$st->fetchColumn();
    } catch (NcError $e) { $err = $e->getMessage(); }
    catch (Throwable $e) { $linked = false; }   // kein VRChat-Konto verbunden o. Ä.: nur ansehen
}
$ev = $page['event'] ?? null; $club = $page['club'] ?? null;
$WD = ['So', 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa'];
$over = $ev && ($ev['ends'] < time() || $ev['status'] !== 'active');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?php echo $ev ? e($ev['title']) . ' · ' : ''; ?>Event · GhostNode</title>
<meta name="robots" content="<?php echo $ev ? 'index,follow' : 'noindex'; ?>">
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.ev{padding:0;display:block}.ev-wrap{box-sizing:border-box;max-width:820px;margin:0 auto;padding:20px 16px 60px}
.ev-card{border:1px solid var(--border-color);background:var(--panel-bg);padding:14px 16px;margin:12px 0;clip-path:var(--cut-md)}
.ev-card h1{margin:0 0 4px}.muted{color:var(--text-muted);font-size:.85rem}.ev-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:10px}
.ev-ok{color:var(--accent-cyan)}.ev-bad{color:#ff8a8a}.ev-bar{height:10px;background:rgba(255,255,255,.12);border-radius:5px;overflow:hidden;margin:6px 0}
.ev-bar i{display:block;height:100%;background:var(--accent-gold)}
.ev-card .btn{min-height:44px;display:inline-flex;align-items:center}
</style></head><body class="ev"><div class="ev-wrap">
<p class="muted"><a href="events.php">← Alle Events</a></p>
<?php if (!$ev): ?>
<div class="ev-card"><h1>Event nicht gefunden</h1><p class="muted">Dieses Event gibt es nicht, es ist nur für Mitglieder oder der Club ist nicht öffentlich gelistet.</p></div>
<?php else: ?>
<div class="ev-card"<?php if ($club['color']) echo ' style="border-left:4px solid ' . e($club['color']) . '"'; ?>>
<h1><?php echo e($ev['title']); ?><?php if ($ev['status'] === 'cancelled') echo ' <span class="ev-bad">abgesagt</span>'; ?></h1>
<div class="muted"><a href="nexus.php?club=<?php echo e(rawurlencode($club['slug'])); ?>"><?php echo e($club['name']); ?></a> · <?php echo e(CL_TOPICS[$club['topic']] ?? ''); ?> · <?php echo e(CL_LANGS[$club['lang']] ?? ''); ?></div>
<p><b><?= gn_ui('uhr') ?> <?php echo e($WD[(int)date('w', $ev['starts'])] . ', ' . date('d.m.Y H:i', $ev['starts']) . ' – ' . date('H:i', $ev['ends'])); ?></b></p>
<?php if ($ev['place'] !== ''): ?><p><?= gn_ui('ort') ?> <?php echo e($ev['place']); ?></p><?php endif; ?>
<?php if ($ev['descr'] !== ''): ?><p style="white-space:pre-wrap"><?php echo e($ev['descr']); ?></p><?php endif; ?>
<p class="muted"><?= gn_ui('personen') ?> <?php echo (int)$ev['going'] . ($ev['capacity'] ? ' / ' . (int)$ev['capacity'] . ((int)$ev['going'] >= (int)$ev['capacity'] ? ' · ausgebucht (Warteliste ' . (int)$ev['wait'] . ')' : '') : ''); ?><?php if ($ev['maybe']) echo ' · vielleicht ' . (int)$ev['maybe']; ?></p>
<?php if ($msg): ?><p class="ev-ok" role="status"><?php echo e($msg); ?></p><?php endif; ?>
<?php if ($err): ?><p class="ev-bad" role="alert"><?php echo e($err); ?></p><?php endif; ?>
<div class="ev-row">
<?php if (!$over && $linked): ?>
<form method="post" class="ev-row" style="margin:0"><?php echo csrf_field(); ?>
<?php if ($mine !== 'going' && $mine !== 'wait'): ?><button class="btn btn-gold" name="status" value="going">Dabei</button><?php endif; ?>
<?php if ($mine !== 'maybe'): ?><button class="btn" name="status" value="maybe">Vielleicht</button><?php endif; ?>
<?php if ($mine !== ''): ?><button class="btn" name="status" value="no">Abmelden</button><?php endif; ?></form>
<?php if ($mine !== ''): ?><span class="muted"><?php echo e(['going' => 'Du bist angemeldet.', 'wait' => 'Du stehst auf der Warteliste.', 'maybe' => 'Du hast „vielleicht“ gewählt.'][$mine] ?? ''); ?></span><?php endif; ?>
<?php elseif (!$over): ?><a class="btn btn-gold" href="nexus.php?club=<?php echo e(rawurlencode($club['slug'])); ?>"><?php echo $me ? 'Mit VRChat verbinden und anmelden' : 'Anmelden und zusagen'; ?></a><?php endif; ?>
<?php if ($ev['status'] === 'active'): ?><a class="btn" href="nexusclubs.php?ics_event=<?php echo (int)$ev['id']; ?>" title="Mit Erinnerung 30 Minuten vorher">In meinen Kalender (iCal)</a><?php endif; ?>
<?php if ($ev['status'] === 'active' && can('ghostlinks.create')): require_once __DIR__ . '/inc/modules/ghostlinks.php'; ?><a class="btn" href="links.php#ziel=<?php echo e(rawurlencode(gl_site() . '/event.php?id=' . (int)$ev['id'])); ?>">Kurzlink + QR</a><?php endif; ?>
</div>
<p class="muted" style="margin-top:10px">Erinnerung: Die Kalender-Datei erinnert 30 Minuten vorher. Wer zusagt, bekommt außerdem die Nexus-Meldung „zugesagte Club-Events“ (Handy/Browser, in den Nexus-Einstellungen unter Push).</p>
</div>
<?php foreach ($page['goals'] as $g): ?>
<div class="ev-card"><b><?= gn_ui('ziel') ?> <?php echo e($g['title']); ?></b>
<?php if ($g['target'] > 0): ?><div class="ev-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo (int)$g['percent']; ?>"><i style="width:<?php echo (int)$g['percent']; ?>%"></i></div>
<div class="muted"><?php echo (int)$g['current'] . ' / ' . (int)$g['target'] . ' ' . e($g['unit']) . ' (' . (int)$g['percent'] . ' %) · vom Club von Hand gepflegt'; ?></div><?php endif; ?>
<?php if ($g['url'] !== ''): ?><div class="ev-row"><a class="btn" href="<?php echo e($g['url']); ?>" target="_blank" rel="noopener noreferrer">↗ <?php echo e($g['host']); ?></a><span class="muted">Externe Seite des Clubs – GhostNode wickelt keine Zahlung ab und nimmt keine Provision.</span></div><?php endif; ?></div>
<?php endforeach; ?>
<?php endif; ?>
</div></body></html>
