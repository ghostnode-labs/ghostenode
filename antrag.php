<?php
// SPDX-License-Identifier: AGPL-3.0-only
declare(strict_types=1);
/**
 * 📨 Anträge & Tickets an das Team (Besitzerin, 2026-12-18) – eigene Umsetzung.
 * <title>Anträge & Tickets</title>
 *   antrag.php?kat=allgemein   Ticket an das Team (Betreff + Anliegen), eigene Tickets mit Antwort, offenes zurückziehen
 *   antrag.php?kat=speicher    Stand des Speicher-Antrags – gestellt wird er wie bisher unter Mein Bereich (inc/modules/gsantrag.php)
 *   antrag.php?kat=gameserver  dasselbe für Gameserver
 *   antrag.php?kat=pp          🔞 18++-Antrag – Reiter und Inhalt NUR mit gültigem Verified 18+ (tt_pp_block), nie bei Not-Aus/Wartung.
 *                              Ohne Tor gibt es den Reiter nicht und ?kat=pp zeigt „Allgemein“ (kein Hinweis auf 18++).
 *   POST action=create|cancel  (guard_post: angemeldet, gleiche Herkunft, CSRF)
 * Entschieden wird in der Zentrale: 📨 Team-Tickets (Allgemein), 🎮 Anträge (Speicher/Gameserver), 🔞 18++ (nur die Besitzerin).
 * Logik: inc/modules/adultpp.php. 4-Spalten-Raster, keine Inline-Skripte.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/adultpp.php';
require_once __DIR__ . '/inc/modules/gsantrag.php';

$me = current_user();
$uid = $me ? (int)$me['id'] : 0;
if (!$uid) { header('Location: admin.php?next=' . urlencode('antrag.php')); exit; }
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');   // nicht no-referrer: Chromium schickt sonst bei Formularen „Origin: null“ → guard_post lehnt ab; nach außen geht weiterhin nichts
header('X-Robots-Tag: noindex, nofollow');

$ppOk = tt_pp_block($me) === '';   // 🔞 Tor: gültiges Verified 18+, kein Not-Aus – sonst existiert die Kategorie hier nicht
$cats = array_filter(TT_CATS, fn($k) => $k !== 'pp' || $ppOk, ARRAY_FILTER_USE_KEY);
$kat = (string)($_GET['kat'] ?? $_POST['kat'] ?? 'allgemein');
if (!isset($cats[$kat])) $kat = 'allgemein';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    guard_post();
    $act = (string)($_POST['action'] ?? '');
    try {
        if ($act === 'create') {
            if (!in_array($kat, TT_OWN, true)) throw new PpError('Diese Anträge stellst du unter Mein Bereich.');
            $r = tt_create($me, $kat, $_POST);
            $out = ['ok', $kat === 'pp' ? 'Dein Antrag ist angekommen – du bekommst Bescheid im Postfach.' : 'Dein Ticket #' . (int)$r['ticket']['id'] . ' ist angekommen – das Team antwortet hier und im Postfach.'];
        } elseif ($act === 'cancel') {
            $t = tt_get((int)($_POST['id'] ?? 0));
            if (!$t || (int)$t['user_id'] !== $uid || ((string)$t['cat'] === 'pp' && !$ppOk)) throw new PpError('Ticket nicht (mehr) offen.');
            $out = ['ok', tt_cancel($me, (int)$t['id'])];
        } else throw new PpError('Unbekannte Aktion.');
    } catch (PpError $e) { $out = ['err', $e->getMessage()]; $_SESSION['tt_form'] = array_intersect_key($_POST, array_flip(['subject', 'body'])); }
    $_SESSION['tt_flash'] = $out;
    header('Location: antrag.php?kat=' . rawurlencode($kat)); exit;
}

$msg = $_SESSION['tt_flash'] ?? null; unset($_SESSION['tt_flash']);
$old = $_SESSION['tt_form'] ?? []; unset($_SESSION['tt_form']);
$h = fn($v) => e((string)$v);
$state = fn(string $s) => $h(TT_STATES[$s] ?? $s);
$lang = 'de';
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Anträge &amp; Tickets · GhostNode</title>
<meta name="robots" content="noindex, nofollow">
<?php echo emoji_favicon('antrag'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/antrag.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/antrag.css'); ?>">
</head><body class="tt">
<main class="wrapper tt-wrap" id="main">
<div class="tt-grid nx-masonry">
<?php if ($msg): ?><div class="tt-card sz-xl tt-msg<?php echo $msg[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $msg[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo $msg[0] === 'err' ? '⚠ ' : '✓ '; ?><?php echo $h($msg[1]); ?></div><?php endif; ?>

<section class="tt-card sz-xl">
    <h1>Anträge &amp; Tickets</h1>
    <p>Dein Draht zum Team: allgemeine Anliegen als Ticket, dazu der Stand deiner Anträge. Antworten kommen hier und in dein Postfach.</p>
    <nav aria-label="Kategorien"><ul class="tt-tabs">
    <?php foreach ($cats as $k => [$ic, $name]): ?><li><a href="antrag.php?kat=<?php echo $h($k); ?>"<?php echo $k === $kat ? ' aria-current="page"' : ''; ?>><span aria-hidden="true"><?php echo gn_sym((string)$ic); ?></span> <?php echo $h($name); ?></a></li><?php endforeach; ?>
    </ul></nav>
</section>

<?php if ($kat === 'allgemein'):
    $mine = tt_mine($uid, 'allgemein'); ?>
<form class="tt-card sz-m tt-form" method="POST" action="antrag.php?kat=allgemein">
    <h2>Neues Ticket</h2>
    <input type="hidden" name="action" value="create"><input type="hidden" name="kat" value="allgemein">
    <label>Betreff<input type="text" name="subject" required minlength="3" maxlength="<?php echo TT_SUBJ_MAX; ?>" value="<?php echo $h($old['subject'] ?? ''); ?>"></label>
    <label>Dein Anliegen<textarea name="body" required minlength="10" maxlength="<?php echo TT_BODY_MAX; ?>"><?php echo $h($old['body'] ?? ''); ?></textarea></label>
    <p class="tt-muted">Keine Passwörter oder Zugangsdaten hineinschreiben. Höchstens <?php echo TT_MAX_OPEN; ?> offene Tickets gleichzeitig.</p>
    <div><button class="btn btn-gold">Ticket senden</button></div>
</form>
<section class="tt-card sz-m">
    <h2>Deine Tickets</h2>
    <?php if (!$mine): ?><p class="tt-muted">Noch keine.</p><?php endif; ?>
    <?php foreach ($mine as $t): ?><div class="tt-item">
        <p><b>#<?php echo (int)$t['id']; ?> · <span data-no-i18n><?php echo $h($t['subject']); ?></span></b> · <?php echo $state((string)$t['status']); ?> · <span class="tt-muted"><?php echo $h(date('d.m.Y H:i', (int)$t['created'])); ?></span></p>
        <p class="tt-text" data-no-i18n><?php echo $h($t['body']); ?></p>
        <?php if ((string)$t['answer'] !== ''): ?><div class="tt-reply"><span class="tt-muted">Antwort vom Team</span><p class="tt-text" data-no-i18n><?php echo $h($t['answer']); ?></p></div><?php endif; ?>
        <?php if ((string)$t['status'] === 'offen'): ?><form method="POST" action="antrag.php?kat=allgemein"><input type="hidden" name="action" value="cancel"><input type="hidden" name="kat" value="allgemein"><input type="hidden" name="id" value="<?php echo (int)$t['id']; ?>"><button class="btn btn-sm">Zurückziehen</button></form><?php endif; ?>
    </div><?php endforeach; ?>
</section>

<?php elseif ($kat === 'speicher' || $kat === 'gameserver'):
    $gp = gsa_profile($me)[$kat]; ?>
<section class="tt-card sz-m">
    <h2><?php echo $h(TT_CATS[$kat][0] . ' ' . GSA_KINDS[$kat][1]); ?></h2>
    <?php if ($gp['grant']): ?><p class="tt-ok">Genehmigt.</p>
    <?php elseif ($gp['open']): ?><p class="tt-wait">Dein Antrag vom <?php echo $h(date('d.m.Y', (int)$gp['open']['created'])); ?> wartet auf die Entscheidung<?php echo (string)$gp['open']['status'] === 'warteliste' ? ' (Warteliste)' : ''; ?>.</p>
    <?php elseif ($gp['last']): ?><p class="tt-bad">Zuletzt nicht genehmigt.<?php echo (string)$gp['last']['note'] !== '' ? ' Grund: <span data-no-i18n>' . $h($gp['last']['note']) . '</span>' : ''; ?></p><?php if ($gp['wait'] !== ''): ?><p class="tt-muted"><?php echo $h($gp['wait']); ?></p><?php endif; ?>
    <?php else: ?><p class="tt-muted">Noch kein Antrag.</p><?php endif; ?>
    <p><a class="btn btn-gold" href="me.php?tab=<?php echo $h($kat); ?>">Zum Antrag in Mein Bereich</a></p>
</section>
<section class="tt-card sz-m">
    <h2>So läuft es</h2>
    <p>Vorteile gibt es nur auf Antrag und Genehmigung – nie für Geld. Den Antrag stellst und verfolgst du in Mein Bereich; entschieden wird in der Zentrale, Bescheid kommt ins Postfach.</p>
</section>

<?php elseif ($kat === 'pp' && $ppOk):
    $s = pp_texts_stored();
    $txt = function (string $k) use ($s, $lang, $h) { $t = pp_text($k, $lang, $s); return isset($s[$lang][$k]) ? $h($t) : '<span class="tt-ph">' . $h($t) . '</span>'; };
    $has = acc18_is_real_owner($me) || pp_active($uid);   // 18++ „hat“ nur die echte Besitzerin von selbst – RootAdmin nur mit eigener Freigabe
    $mine = tt_mine($uid, 'pp', 5);
    $openPp = array_values(array_filter($mine, fn($t) => in_array((string)$t['status'], ['offen', 'wartet'], true)));
    $lastNo = array_values(array_filter($mine, fn($t) => (string)$t['status'] === 'abgelehnt'))[0] ?? null; ?>
<section class="tt-card sz-m">
    <h2>18++</h2>
    <p class="tt-text" data-no-i18n><?php echo $txt('pp_intro'); ?></p>
    <h2>Regeln</h2>
    <ul class="tt-list" data-no-i18n><?php foreach (explode("\n", pp_text('pp_rules', $lang, $s)) as $line) if (trim($line) !== '') echo '<li' . (str_starts_with($line, '[[') ? ' class="tt-ph"' : '') . '>' . $h($line) . '</li>'; ?></ul>
</section>
<?php if ($has): ?>
<section class="tt-card sz-m"><h2>Dein Stand</h2><p class="tt-ok">18++ ist aktiv.</p><p data-no-i18n><?php echo $txt('pp_granted'); ?></p></section>
<?php elseif ($openPp): ?>
<section class="tt-card sz-m"><h2>Dein Stand</h2><p class="tt-wait">Dein Antrag vom <?php echo $h(date('d.m.Y', (int)$openPp[0]['created'])); ?> wartet auf die Entscheidung.</p><p data-no-i18n><?php echo $txt('pp_waiting'); ?></p>
    <?php if ((string)$openPp[0]['status'] === 'offen'): ?><form method="POST" action="antrag.php?kat=pp"><input type="hidden" name="action" value="cancel"><input type="hidden" name="kat" value="pp"><input type="hidden" name="id" value="<?php echo (int)$openPp[0]['id']; ?>"><button class="btn btn-sm">Antrag zurückziehen</button></form><?php endif; ?>
</section>
<?php else: ?>
<form class="tt-card sz-m tt-form" method="POST" action="antrag.php?kat=pp">
    <h2>Antrag stellen</h2>
    <?php if ($lastNo): ?><p class="tt-bad">Dein letzter Antrag (<?php echo $h(date('d.m.Y', (int)$lastNo['decided_at'])); ?>) wurde abgelehnt.<?php echo (string)$lastNo['answer'] !== '' ? ' Begründung: <span data-no-i18n>' . $h($lastNo['answer']) . '</span>' : ''; ?></p><p data-no-i18n><?php echo $txt('pp_rejected'); ?></p><?php endif; ?>
    <input type="hidden" name="action" value="create"><input type="hidden" name="kat" value="pp">
    <label><span data-no-i18n><?php echo $txt('pp_ask'); ?></span><textarea name="body" required minlength="<?php echo PP_BODY_MIN; ?>" maxlength="<?php echo PP_BODY_MAX; ?>"><?php echo $h($old['body'] ?? ''); ?></textarea></label>
    <label class="tt-chk"><input type="checkbox" name="rules" value="1" required> <span data-no-i18n><?php echo $h(pp_text('pp_confirm', $lang, $s)); ?></span></label>
    <p class="tt-muted">Dein Antrag ist nur für die Besitzerin sichtbar. Das Team bekommt nur den Hinweis, dass ein Antrag da ist – ohne Inhalt.</p>
    <div><button class="btn btn-gold">Antrag senden</button></div>
</form>
<?php endif; ?>
<?php endif; ?>
</div>
</main>
</body></html>
