<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** GhostPlaner: ein Plan (Kopf, Plan-Auswahl, Reiter der Planart); die Reiter liegen in eigenen Dateien. */
if (!defined('CON_FILE')) { http_response_code(404); exit; }
require_once __DIR__ . '/../ui.php';

$ci = con_index($data, $cid);
$con = $data['plans'][$ci];
$r = con_calc($con);
$d = $r['days'];
$people = array_column($con['people'], null, 'id');
$pname = function ($id) use ($people) { return $people[$id]['name'] ?? '?'; };
$cf = ['con' => $con['id']];
$today = con_today();
$de = function (string $x) { return $x ? date('d.m.Y', strtotime($x)) : ''; };
$when = $con['start'] ? $de($con['start']) . ($con['end'] && $con['end'] !== $con['start'] ? ' – ' . $de($con['end']) : '') : '';
$phase = ['before' => $d['until'] === 1 ? 'morgen geht\'s los!' : 'noch ' . con_days_text((int)$d['until']), 'running' => 'läuft – Tag ' . $d['day_no'] . ' von ' . $d['days'], 'after' => 'vorbei', 'unknown' => 'Datum noch offen'][$d['phase']];
$art = CON_ARTS[$con['art']];
$tabs = array_intersect_key(CON_TABS, array_flip($art['tabs']));
$tabs = array_replace(array_flip($art['tabs']), $tabs);
require_once APP_ROOT . '/inc/modules/bahn.php';
if (!bahn_enabled()) unset($tabs['bahn']);   // bei ausgeschalteter Bahn-Suche verschwindet der Reiter (Daten bleiben)
// zuletzt verwendete Kategorien zuerst (Schnellerfassung)
$lastCats = [];
foreach (array_reverse($con['expenses']) as $x) $lastCats[$x['category']] = CON_CATS[$x['category']];
$cats = $lastCats + CON_CATS;
$asset = function (string $f) { return $f . '?v=' . (@filemtime(APP_ROOT . '/' . $f) ?: 1); };
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>GhostPlaner – <?php echo e($con['name']); ?></title>
    <?php echo emoji_favicon($con['icon'] ?: '🎪'); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <link rel="stylesheet" href="assets/css/page.css">
    <link rel="stylesheet" href="<?php echo $asset('assets/css/conplan.css'); ?>">
</head>
<body class="cn-body">
<?php auth_corner(); ?>
<main class="wrapper cn-wrap" data-today="<?php echo e($today); ?>">
    <div class="nav-bar">
        <a href="planer.php" class="nav-back">&larr; ALLE PLÄNE</a>
    </div>

    <nav class="cn-switch" aria-label="Pläne">
        <?php foreach ($data['plans'] as $x): if (!empty($x['archived']) && $x['id'] !== $con['id']) continue; $xd = con_days($x); ?>
            <a href="planer.php?c=<?php echo e(urlencode($x['id'])); ?>" class="cn-pick<?php echo $x['id'] === $con['id'] ? ' on' : ''; ?> st-<?php echo e($x['status']); ?>"<?php echo $x['id'] === $con['id'] ? ' aria-current="page"' : ''; ?>>
                <span class="cn-pick-ic" aria-hidden="true" data-no-i18n><?php echo gn_sym((string)$x['icon']); ?></span>
                <span><b data-no-i18n><?php echo e($x['name']); ?></b><small><?php echo $x['start'] ? e($de($x['start'])) : e(CON_STATUS[$x['status']][1]); ?><?php echo $xd['phase'] === 'before' ? ' · in ' . $xd['until'] . ($xd['until'] === 1 ? ' Tag' : ' Tagen') : ''; ?></small></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <header class="cn-head">
        <div>
            <div class="hud-tag">GhostPlaner // <span><?php echo e($art['name']); ?></span> · <?php echo gn_ui(CON_STATUS[$con['status']][0]) . ' <span>' . e(CON_STATUS[$con['status']][1]) . '</span>'; ?></div>
            <h1><span class="cn-icon" aria-hidden="true" data-no-i18n><?php echo gn_sym((string)$con['icon']); ?></span><span data-no-i18n><?php echo e($con['name']); ?></span></h1>
            <div class="cn-sub">
                <?php if ($when): ?><span><?php echo gn_ui('kalender') . ' ' . e($when); ?></span><?php if ($d['days']): ?><span><?php echo e(con_days_text((int)$d['days']) . ' / ' . con_nights_text((int)$d['nights'])); ?></span><?php endif; endif; ?>
                <span class="cn-phase ph-<?php echo e($d['phase']); ?>"><?php echo e($phase); ?></span>
                <?php if ($con['city'] || $con['venue']): ?><span><?php echo gn_ui('ort'); ?> <span data-no-i18n><?php echo e(trim($con['venue'] . ', ' . $con['city'], ', ')); ?></span></span><?php endif; ?>
                <?php if ($con['website']): ?><a href="<?php echo e($con['website']); ?>" target="_blank" rel="noopener noreferrer">Webseite ↗</a><?php endif; ?>
                <?php foreach ($con['rates'] as $k => $rt): ?><span data-no-i18n>1 <?php echo e($k); ?> = <?php echo e(str_replace('.', ',', $rt)); ?> €</span><?php endforeach; ?>
            </div>
        </div>
        <div class="cn-actions">
            <button type="button" class="btn btn-gold cn-primary" data-open="quickModal"><?php echo gn_ui('plus'); ?> Ausgabe eintragen</button>
            <button type="button" class="btn btn-sm" data-open="conModal" data-title="Plan bearbeiten" data-fill="<?php echo tpl_fill(['id' => $con['id'], 'name' => $con['name'], 'icon' => $con['icon'], 'start' => $con['start'], 'end' => $con['end'], 'city' => $con['city'], 'venue' => $con['venue'], 'website' => $con['website'], 'hotel' => $con['hotel'], 'budget' => $con['budget'] ? number_format((float)$con['budget'], 2, ',', '') : '', 'currency' => $con['currency'], 'status' => $con['status'], 'fx_rate' => str_replace('.', ',', $con['rates'][$con['currency']] ?? ''), 'buffer_pct' => (string)$con['buffer_pct']]); ?>"><?php echo gn_ui('bearbeiten'); ?> Bearbeiten</button>
            <details class="cn-menu"><summary class="btn btn-sm">Mehr</summary>
                <div class="cn-menu-body">
                    <?php echo con_btn('con_duplicate', $cf, gn_ui('kopieren') . ' Als Vorlage +1 Jahr');
                          echo con_btn('con_archive', $cf, gn_ui('ordner') . (empty($con['archived']) ? ' Archivieren' : ' Aus dem Archiv holen'));
                          if ($data['active'] !== $con['id']) echo con_btn('con_main', $cf, gn_ui('anheften') . ' Als Haupt-Plan zeigen');
                          if (con_may('countdown')) echo con_btn('countdown', $cf, gn_ui('uhr') . ' Countdown anlegen');
                          if (con_may('calendar')) echo con_btn('calendar', $cf, gn_ui('kalender') . ' In den Webseiten-Kalender', '', 'btn btn-sm', 'Der Termin ist für alle sichtbar, die private Termine sehen dürfen. Eintragen?');
                          if (con_may('budget')) echo con_btn('to_budget', $cf, gn_ui('muenze') . ' Ins Budget übernehmen');
                    foreach (['csv' => 'CSV (Excel)', 'json' => 'Diesen Plan als JSON', 'json_all' => 'Alles als JSON'] as $k => $l): ?>
                        <a class="btn btn-sm" href="planer.php?c=<?php echo e(urlencode($con['id'])); ?>&amp;export=<?php echo $k; ?>"><?php echo gn_ui('herunterladen'); ?> <?php echo $l; ?></a>
                    <?php endforeach; ?>
                    <button type="button" class="btn btn-sm" data-open="importModal"><?php echo gn_ui('hochladen'); ?> JSON importieren</button>
                    <button type="button" class="btn btn-sm" data-print><?php echo gn_ui('drucken'); ?> Drucken</button>
                    <?php echo con_btn('con_delete', $cf, gn_ui('loeschen') . ' Plan löschen', '', 'btn btn-sm btn-danger', 'Diesen Plan mit allen Ausgaben, Zeitplan und Listen wirklich löschen?'); ?>
                </div>
            </details>
        </div>
    </header>

    <?php if (!empty($_GET['msg']) && is_string($_GET['msg'])): ?><div class="flash ok" role="status"><span><?php echo e($_GET['msg']); ?></span>
        <?php if (in_array($_GET['undo'] ?? '', ['exp_undelete', 'con_undelete'], true)) echo con_btn((string)$_GET['undo'], $cf + ['id' => $str($_GET['uid'] ?? null), 'tab' => 'expenses'], gn_ui('neu-laden') . ' Rückgängig'); ?></div><?php endif; ?>
    <?php if (!empty($_GET['error']) && is_string($_GET['error'])): ?><div class="flash err" role="alert"><?php echo e($_GET['error']); ?></div><?php endif; ?>
    <?php if ($r['missing']): ?><div class="flash err cn-missing" role="alert"><span><b><?php echo count($r['missing']); ?> Ausgabe(n): Kurs fehlt</b></span> <span>Sie sind in keiner Summe enthalten.</span>
        <span data-no-i18n><?php echo e(implode(', ', array_unique(array_column($r['missing'], 'currency')))); ?></span> <a href="#expenses" data-tabjump="expenses">Kurs eintragen</a></div><?php endif; ?>

    <?php if ($import_preview) require __DIR__ . '/import.php'; ?>

    <nav class="cn-tabs" id="cnTabs" role="tablist" aria-label="Bereiche">
        <?php foreach ($tabs as $k => $l): ?><button type="button" class="cn-tab" id="tab-<?php echo $k; ?>" data-tab="<?php echo $k; ?>" role="tab" aria-selected="false" aria-controls="pane-<?php echo $k; ?>"><?php echo $l; ?></button><?php endforeach; ?>
    </nav>

    <?php foreach (array_keys($tabs) as $k): ?>
        <section class="cn-pane" id="pane-<?php echo $k; ?>" data-pane="<?php echo $k; ?>" role="tabpanel" aria-labelledby="tab-<?php echo $k; ?>"<?php echo $k === ($estimate_q !== null ? 'start' : 'overview') ? '' : ' hidden'; ?>>
            <?php require __DIR__ . '/' . $k . '.php'; ?>
        </section>
    <?php endforeach; ?>

    <div class="cn-bottom" role="region" aria-label="Schnellerfassung">
        <?php if ($d['phase'] === 'running'): ?><div><small><?php echo $r['left_today'] !== null ? ($r['left_today'] < 0 ? 'Heute drüber' : 'Heute noch') : 'Heute ausgegeben'; ?></small><b><?php echo con_money(abs($r['left_today'] ?? $r['spent_today'])); ?></b></div><?php endif; ?>
        <button type="button" class="btn btn-gold" data-open="quickModal"><?php echo gn_ui('plus'); ?> Ausgabe eintragen</button>
    </div>
</main>
<?php require __DIR__ . '/dialogs.php'; ?>
<script src="assets/js/page.js"></script>
<script src="assets/js/editor.js"></script>
<script src="<?php echo $asset('assets/js/conplan.js'); ?>"></script>
</body>
</html>
