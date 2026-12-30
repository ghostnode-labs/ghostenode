<?php
declare(strict_types=1);
/**
 * 6.6 Öffentliche Profilseite (freiwillig, in „Mein Bereich“ einzuschalten): /u/<adresse> (Rewrite in .htaccess) bzw. u.php?n=<adresse>
 * 9.2: nur Felder, die die Person einzeln freigegeben hat (inc/modules/me.php, ME_PUB_FIELDS); nie E-Mail, nie 18+-Daten,
 * VRChat-ID nur mit Freigabe „Link zum VRChat-Profil“. Suchmaschinen: noindex, außer die Person erlaubt es ausdrücklich.
 * <title>Profil</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/me.php';

require_once __DIR__ . '/inc/modules/signalpn.php';
// Moderation: Signal-Feld leeren (Recht automod.review, CSRF über guard_post, Audit)
$sgMsg = '';
if (($_GET['do'] ?? '') === 'signal_clear' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    guard_post();
    $mu = current_user();
    try { $sgMsg = $mu ? sg_mod_clear((int)($_POST['u'] ?? 0), $mu, (string)($_POST['reason'] ?? '')) : 'Bitte anmelden.'; } catch (Throwable $e) { $sgMsg = $e->getMessage(); }
}
$pr = me_public((string)($_GET['n'] ?? ''));
if (!$pr) http_response_code(404);
$index = $pr && $pr['index'];
header('X-Robots-Tag: ' . ($index ? 'index, follow' : 'noindex, nofollow'));
header('Referrer-Policy: strict-origin-when-cross-origin');
$name = $pr ? $pr['name'] : 'Profil nicht gefunden';
// über /u/<adresse> aufgerufen: relative Pfade (CSS, Menü) auf das Verzeichnis der Webseite beziehen
$baseDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/u.php'))), '/') . '/';
$rc = $pr && preg_match('/^#[0-9a-f]{6}$/i', $pr['role_color']) ? $pr['role_color'] : '#38d5e6';
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<base href="<?php echo e($baseDir); ?>">
<title<?php echo $pr ? ' data-no-i18n' : ''; ?>><?php echo e($name); ?> · GhostNode</title>
<meta name="robots" content="<?php echo $index ? 'index, follow' : 'noindex, nofollow'; ?>">
<?php if ($pr): ?><link rel="canonical" href="<?php echo e(me_profile_url($pr['slug'])); ?>"><?php if ($index && $pr['bio'] !== ''): ?><meta name="description" content="<?php echo e(mb_substr((string)preg_replace('/\s+/u', ' ', $pr['bio']), 0, 160)); ?>"><?php endif; endif; ?>
<?php echo emoji_favicon('profilkarte'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.up{padding:0;display:block}
.up-wrap{box-sizing:border-box;width:100%;padding-top:30px;padding-bottom:60px}
.up-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px}
@media (max-width:979px){.up-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media (max-width:519px){.up-grid{grid-template-columns:minmax(0,1fr)}}
.up-grid>.sz-s{grid-column:span 1}.up-grid>.sz-m{grid-column:span 2}.up-grid>.sz-l{grid-column:span 3}.up-grid>.sz-xl{grid-column:1 / -1}
@media (max-width:979px){.up-grid>.sz-l{grid-column:1 / -1}}
@media (max-width:519px){.up-grid>*{grid-column:1 / -1 !important}}
.up-card{border:1px solid var(--border-color);background:var(--panel-bg);padding:20px 22px;min-width:0}
.up-card h2{margin:0 0 10px;font-size:1rem;color:var(--accent-gold);letter-spacing:1px}
.up-av{flex:0 0 auto;width:84px;height:84px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:2.2rem;font-weight:800;background:linear-gradient(135deg,var(--accent-cyan),var(--accent-gold));color:#04060a}
.up-av-img{object-fit:cover;background:#0b121b;border:2px solid var(--border-color)}
.up-rep{margin-top:8px;font-size:.85rem}.up-rep summary{cursor:pointer;color:var(--text-muted);min-height:28px;display:inline-flex;align-items:center}.up-rep form{display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-top:6px}.up-rep select,.up-rep input{min-height:32px}
.up-head{display:flex;gap:18px;align-items:center;flex-wrap:wrap}.up-head h1{margin:0;overflow-wrap:anywhere}
.up-role{display:inline-block;margin-top:6px;padding:2px 10px;border:1px solid;font-size:.75rem;letter-spacing:1px}
.up-roles{margin-top:6px}
.up-bio{white-space:pre-wrap;line-height:1.55;margin:0;overflow-wrap:anywhere}
.up-links a{display:flex;align-items:center;min-height:28px;margin:4px 0;word-break:break-all}
.up-dot{display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:8px;background:#8696ab;vertical-align:middle}.up-dot.on{background:var(--accent-green,#4ade80)}
.muted{color:var(--text-muted);font-size:.85rem}
.pb-fig{margin:0}.pb-fig img{max-width:100%;height:auto;border-radius:6px;display:block}.pb-fig figcaption{margin-top:6px}
.pb-gal{display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:8px}.pb-gal a{display:block;min-height:44px}.pb-gal img{width:100%;height:auto;aspect-ratio:4/3;object-fit:cover;border-radius:6px;display:block}
.pb-events{list-style:none;margin:0;padding:0}.pb-events li{margin:6px 0;overflow-wrap:anywhere}.pb-events time{color:var(--accent-gold);font-weight:700}
</style><?php echo roles_badges_css(); ?></head><body class="up">
<main class="wrapper up-wrap" id="main">
<div class="up-grid nx-masonry">
<?php if (!$pr): ?>
<section class="up-card sz-xl"><h1>Profil nicht gefunden</h1><p class="muted">Diese Adresse gibt es nicht oder das Profil ist nicht öffentlich.</p></section>
<?php else: ?>
<?php
// 9.3: Karten nach der Anordnung der Person (eigene oder Standard); Karten ohne Inhalt bzw. Freigabe fehlen immer
// 9.6: Profilbild der Webseite (inc/modules/avatar.php) + „Bild melden“ für angemeldete Besucher (nie 18+, öffentlich sichtbar)
require_once __DIR__ . '/inc/modules/avatar.php';
$pst = site_db()->prepare('SELECT user_id FROM user_prefs WHERE slug = ?'); $pst->execute([$pr['slug']]); $puid = (int)$pst->fetchColumn(); $pst->closeCursor();
$viewer = current_user();
$avRep = '';
if ($puid > 0 && $viewer && (int)$viewer['id'] !== $puid && av_state($puid)['file'] !== '') {
    $opts = ''; foreach (AV_REPORT_REASONS as $k => $l) $opts .= '<option value="' . e($k) . '">' . e($l) . '</option>';
    $avRep = '<details class="up-rep"><summary>⚑ Profilbild melden</summary><form method="POST" action="avatar.php?do=report"><input type="hidden" name="u" value="' . $puid . '">'
        . '<input type="hidden" name="back" value="u/' . e($pr['slug']) . '"><label>Grund <select name="reason" required>' . $opts . '</select></label>'
        . '<input type="text" name="note" maxlength="300" placeholder="Hinweis (freiwillig)" aria-label="Hinweis"><button class="btn btn-sm">Melden</button></form></details>';
}
$avHtml = $puid > 0 ? '<img class="up-av up-av-img" src="' . e(user_avatar_url($puid, 512)) . '" width="84" height="84" alt="Profilbild von ' . e($pr['name']) . '" data-no-i18n>'
    : '<div class="up-av" aria-hidden="true" data-no-i18n>' . e(mb_strtoupper(mb_substr($pr['name'], 0, 1))) . '</div>';
$head = (isset($_GET['gemeldet']) ? '<p class="muted" role="status">✓ Danke für die Meldung – die Moderation schaut es sich an.</p>' : '')
    . '<div class="up-head">' . $avHtml . '<div>'
    . '<h1 data-no-i18n>' . e($pr['name']) . '</h1>'
    . ($pr['role'] !== '' ? (($pr['role_badges'] ?? '') !== '' ? '<div class="up-roles" data-no-i18n>' . $pr['role_badges'] . '</div>' : '<span class="up-role" style="color:' . e($rc) . ';--rc:' . e($rc) . '" data-no-i18n>' . e($pr['role']) . '</span>') : '')
    . ($pr['since'] !== '' ? '<div class="muted">Mitglied seit <span data-no-i18n>' . e(date('m/Y', strtotime($pr['since']) ?: time())) . '</span></div>' : '') . $avRep . '</div></div>';
$html = ['head' => $head];
if ($pr['bio'] !== '') $html['bio'] = '<h2>Über mich</h2><p class="up-bio user-content">' . e($pr['bio']) . '</p>';
if ($pr['links']) { $h = ''; foreach ($pr['links'] as $l) $h .= '<a href="' . e($l) . '" target="_blank" rel="noopener noreferrer nofollow ugc">' . e((string)preg_replace('#^https://#', '', $l)) . '</a>'; $html['links'] = '<h2>Links</h2><div class="up-links user-content">' . $h . '</div>'; }
if ($pr['vrc_name'] !== '' || $pr['vrc_url'] !== '') $html['vrchat'] = '<h2>VRChat</h2>' . ($pr['vrc_name'] !== '' ? '<p style="margin:0 0 6px" data-no-i18n>' . e($pr['vrc_name']) . '</p>' : '')
    . ($pr['vrc_url'] !== '' ? '<a class="btn btn-sm" href="' . e($pr['vrc_url']) . '" target="_blank" rel="noopener noreferrer nofollow">Profil auf VRChat öffnen ↗</a>' : '');
if ($pr['online'] !== null) $html['status'] = '<h2>Status</h2><p style="margin:0"><span class="up-dot' . ($pr['online'] ? ' on' : '') . '" aria-hidden="true"></span>' . ($pr['online'] ? 'Gerade in VRChat' : 'Gerade nicht in VRChat') . '</p>';
if ($pr['projects']) { $h = ''; foreach ($pr['projects'] as $x) $h .= '<a href="collab.php?id=' . (int)$x['id'] . '" data-no-i18n>' . e($x['title']) . '</a>'; $html['projects'] = '<h2>Kollab-Gesuche</h2><div class="up-links">' . $h . '</div>'; }
// 9.3: öffentliche Creator-Seite unter derselben Adresse (nur wenn sie veröffentlicht ist)
try { require_once __DIR__ . '/inc/modules/creator.php'; $crp = cr_on() ? cr_public($pr['slug'], null) : null; } catch (Throwable $e) { $crp = null; }
if ($crp) $html['creator'] = '<h2>Creator</h2><p style="margin:0 0 8px">' . ($crp['page']['comm_status'] === 'open' ? 'Nimmt gerade Aufträge an.' : 'Portfolio, Shops und Warteliste.') . '</p><a class="btn btn-sm" href="' . e(cr_url($crp['slug'])) . '">Creator-Seite öffnen</a>';
// PN über Signal / GhostChat: nur für angemeldete Mitglieder, nur wenn die Person es freigegeben hat (inc/modules/signalpn.php)
if ($puid > 0) {
    $sgc = sg_card($puid, $viewer);
    if ($viewer && in_array('automod.review', (array)($viewer['permissions'] ?? []), true)) {
        if (!empty(me_get($puid)['d']['signal']))
            $sgc .= '<details class="up-rep"><summary>Signal-Eintrag leeren (Moderation)</summary><form method="POST" action="u.php?do=signal_clear"><input type="hidden" name="u" value="' . $puid . '">'
                . '<input type="text" name="reason" maxlength="200" placeholder="Grund" aria-label="Grund" required><button class="btn btn-sm">Leeren</button></form></details>';
    }
    if ($sgMsg !== '') $sgc .= '<p class="muted" role="status">' . e($sgMsg) . '</p>';
    if ($sgc !== '') $html['signal'] = $sgc;
}
$W = ['s' => 1, 'm' => 2, 'l' => 3, 'xl' => 4];
if ($pr['custom']) {
    $widths = [];
    foreach ($pr['layout'] as $w) if ($w['on'] && isset($html[$w['id']])) $widths[$w['id']] = $W[$w['sz']];
    if (isset($html['signal'])) $widths['signal'] = 2;
    if (isset($html['creator']) && !isset($widths['creator'])) $widths['creator'] = 1;   // Creator-Karte erscheint immer, wenn die Seite veröffentlicht ist
    $widths = me_layout_fill($widths);   // Lücke rechts in der letzten Reihe füllen
} else {
    // Standard (wie bisher): Kopf XL, kleine Karten auf M (dann bleibt auch im 2er-Raster keine Lücke), dann die letzte Karte strecken
    $rest = [];
    foreach (ME_WIDGET_DEFAULT as $w) if ($w['id'] !== 'head' && isset($html[$w['id']]) && ($w['on'] || $w['id'] === 'projects' && $pr['projects'])) $rest[$w['id']] = $W[$w['sz']];
    if (isset($html['creator'])) $rest['creator'] = 1;
    if (isset($html['signal'])) $rest['signal'] = 2;
    $keys = array_keys($rest);
    for ($i = count($keys) - 1; $i >= 0 && array_sum($rest) % 4; $i--) if ($rest[$keys[$i]] === 1) $rest[$keys[$i]] = 2;
    $widths = ['head' => 4] + me_layout_fill($rest);
}
// 9.9: Seiten-Baukasten (inc/modules/pageblocks.php): eigene Blöcke der Person nach den Standardkarten, jeder Block mit seiner Größe im 4er-Raster
try {
    require_once __DIR__ . '/inc/modules/pageblocks.php';
    $pbw = [];
    if ($puid > 0) foreach (pb_cards($puid) as $i => $c) { $html['pb' . $i] = $c['html']; $pbw['pb' . $i] = $W[$c['sz']]; }
    if ($pbw) $widths += me_layout_fill($pbw);
} catch (Throwable $e) { error_log('u.php pageblocks: ' . $e->getMessage()); }
foreach ($widths as $id => $w) echo '<section class="up-card sz-' . ['', 's', 'm', 'l', 'xl'][$w] . '" data-w="' . e($id) . '">' . $html[$id] . '</section>';
?>
<?php endif; ?>
</div>
</main>
</body></html>
