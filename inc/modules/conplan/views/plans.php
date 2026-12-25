<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** GhostPlaner: Start-Ansicht mit allen eigenen Plänen, Suche, Archiv, Duplizieren, neuer Plan, Kalender-Abo. */
if (!defined('CON_FILE')) { http_response_code(404); exit; }
require_once __DIR__ . '/../ui.php';
$de = function (string $x) { return $x ? date('d.m.Y', strtotime($x)) : ''; };
$plans = $data['plans'];
usort($plans, function ($a, $b) use ($data) { return [(int)!empty($a['archived']), (int)($a['id'] !== $data['active']), $a['start'] ?: '9999'] <=> [(int)!empty($b['archived']), (int)($b['id'] !== $data['active']), $b['start'] ?: '9999']; });
$asset = function (string $f) { return $f . '?v=' . (@filemtime(APP_ROOT . '/' . $f) ?: 1); };
$feed = $uid ? con_feed_info($uid) : null;
$con = ['id' => ''];
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>GhostPlaner</title>
    <?php echo emoji_favicon('🎪'); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <link rel="stylesheet" href="assets/css/page.css">
    <link rel="stylesheet" href="<?php echo $asset('assets/css/conplan.css'); ?>">
</head>
<body class="cn-body">
<?php auth_corner(); ?>
<main class="wrapper cn-wrap" data-today="<?php echo e(con_today()); ?>">
    <div class="nav-bar"><a href="dashboard.php" class="nav-back">&larr; ZUM DASHBOARD</a></div>
    <header class="cn-head">
        <div>
            <div class="hud-tag">GhostPlaner</div>
            <h1>Meine Pläne</h1>
            <div class="cn-sub"><span>Cons, Reisen, Events und Alltag – nur für dich sichtbar.</span></div>
        </div>
        <?php if ($uid): ?>
            <div class="cn-actions">
                <button type="button" class="btn btn-gold" data-open="planModal"><?php echo gn_ui('plus'); ?> Neuer Plan</button>
                <button type="button" class="btn btn-sm" data-open="importModal"><?php echo gn_ui('hochladen'); ?> JSON importieren</button>
                <?php if ($plans): ?><a class="btn btn-sm" href="planer.php?export=json_all"><?php echo gn_ui('herunterladen'); ?> Alles als JSON</a><?php endif; ?>
                <?php if (con_may('pause')) echo con_btn('planer_pause', [], con_planer_on() ? 'Planer für alle pausieren' : 'Planer wieder einschalten', '', 'btn btn-sm', con_planer_on() ? 'Den Planer für alle außer der Verwaltung ausschalten?' : ''); ?>
            </div>
        <?php endif; ?>
    </header>

    <?php if ($flash): ?><div class="flash ok" role="status"><span><?php echo e($flash); ?></span></div><?php endif; ?>
    <?php if (!empty($_GET['msg']) && is_string($_GET['msg'])): ?><div class="flash ok" role="status"><span><?php echo e($_GET['msg']); ?></span>
        <?php if (($_GET['undo'] ?? '') === 'con_undelete') echo con_btn('con_undelete', ['id' => is_string($_GET['uid'] ?? null) ? $_GET['uid'] : '', 'from' => 'list'], gn_ui('neu-laden') . ' Rückgängig'); ?></div><?php endif; ?>
    <?php if (!empty($_GET['error']) && is_string($_GET['error'])): ?><div class="flash err" role="alert"><?php echo e($_GET['error']); ?></div><?php endif; ?>
    <?php if (!$uid): ?><div class="flash err" role="status">Ansicht als Rolle: hier stehen keine echten Daten, geändert wird nichts.</div><?php endif; ?>
    <?php if ($import_preview) require __DIR__ . '/import.php'; ?>

    <?php if ($plans): ?>
        <div class="tb">
            <input type="search" class="tb-search" id="planSearch" placeholder="Pläne durchsuchen …" aria-label="Pläne durchsuchen">
            <select id="planArt" aria-label="Planart"><option value="">Alle Arten</option><?php foreach (CON_ARTS as $k => $a) echo '<option value="' . $k . '">' . e($a['name']) . '</option>'; ?></select>
            <label class="cn-chk"><input type="checkbox" id="planOld"> Archiv zeigen</label>
        </div>
    <?php else: ?>
        <p class="empty-msg">Noch kein Plan. Fang mit einer Vorlage an.</p>
    <?php endif; ?>

    <div class="cn-grid nx-masonry">
        <?php foreach ($plans as $p): $r = con_calc($p); $h = con_headline($p, $r); $a = CON_ARTS[$p['art']]; ?>
            <div class="panel sz-s cn-plan<?php echo !empty($p['archived']) ? ' old' : ''; ?>" data-art="<?php echo e($p['art']); ?>" data-old="<?php echo !empty($p['archived']) ? 1 : 0; ?>" data-search="<?php echo e(mb_strtolower($p['name'] . ' ' . $p['city'] . ' ' . $a['name'])); ?>"<?php echo !empty($p['archived']) ? ' hidden' : ''; ?>>
                <h2 class="panel-title"><a href="planer.php?c=<?php echo e(urlencode($p['id'])); ?>"><span aria-hidden="true" data-no-i18n><?php echo gn_sym((string)$p['icon']); ?></span> <span data-no-i18n><?php echo e($p['name']); ?></span></a></h2>
                <p class="muted small"><span><?php echo e($a['name']); ?></span><?php echo $p['start'] ? ' · ' . e($de($p['start'])) : ''; ?><?php echo !empty($p['archived']) ? ' · <span>archiviert</span>' : ''; ?></p>
                <p class="cn-plan-head"><small><?php echo e($h['label']); ?></small><?php if ($h['value'] !== null): ?><b class="<?php echo $h['over'] ? 'neg' : ''; ?>"><?php echo con_money($h['value']); ?></b><?php endif; ?></p>
                <div class="cn-exp-acts">
                    <a class="btn btn-sm" href="planer.php?c=<?php echo e(urlencode($p['id'])); ?>">Öffnen</a>
                    <?php echo con_btn('con_duplicate', ['con' => $p['id'], 'from' => 'list'], gn_ui('kopieren'), 'Duplizieren', 'ic') . con_btn('con_archive', ['con' => $p['id'], 'from' => 'list'], gn_ui('ordner'), empty($p['archived']) ? 'Archivieren' : 'Aus dem Archiv holen', 'ic')
                        . con_btn('con_delete', ['con' => $p['id'], 'from' => 'list'], gn_ui('loeschen'), 'Löschen', 'ic danger', 'Diesen Plan mit allen Ausgaben, Zeitplan und Listen wirklich löschen?'); ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <p class="empty-msg" id="planNone" hidden>Kein Plan passt zur Suche.</p>

    <?php if ($uid):
        $nPlans = count($data['trash_plans']);
        $nExp = array_sum(array_map(function ($p) { return count($p['trash']); }, $data['plans'])); ?>
    <div class="cn-grid nx-masonry">
        <?php if ($nPlans + $nExp): ?>
        <div class="panel sz-xl">
            <h2 class="panel-title">Papierkorb</h2>
            <p class="muted small">Gelöschtes bleibt 30 Tage im Papierkorb, dann wird es endgültig entfernt.</p>
            <p><span><?php echo $nPlans; ?> Pläne und <?php echo $nExp; ?> Ausgaben im Papierkorb.</span></p>
            <div class="cn-exp-acts"><?php echo con_btn('trash_empty', ['from' => 'list'], gn_ui('loeschen') . ' Papierkorb leeren', '', 'btn btn-sm btn-danger', 'Den Papierkorb endgültig leeren?'); ?></div>
        </div>
        <?php endif; ?>
        <div class="panel sz-xl">
            <h2 class="panel-title">Kalender-Abo</h2>
            <p class="muted small">Alle nicht archivierten Pläne mit Programm, fälligen Aufgaben und Zahlungen als Abo für den Handy-Kalender. Wer die Adresse kennt, kann die Termine lesen. Standard ist aus.</p>
            <?php if ($feed_url !== ''): ?>
                <label class="field cn-f">Deine Adresse (nur jetzt sichtbar, gespeichert wird nur eine Prüfsumme)<input type="text" readonly id="feedUrl" value="<?php echo e($feed_url); ?>" data-no-i18n></label>
                <button type="button" class="btn btn-sm" data-copy="#feedUrl"><?php echo gn_ui('kopieren'); ?> Kopieren</button>
            <?php elseif ($feed): ?><p><span>Eingeschaltet seit</span> <?php echo e(date('d.m.Y', (int)$feed['created'])); ?></p><?php else: ?><p>Ausgeschaltet.</p><?php endif; ?>
            <div class="cn-exp-acts">
                <?php echo con_btn('feed_create', [], $feed ? 'Neue Adresse erzeugen' : 'Kalender-Abo einschalten', '', 'btn btn-sm', $feed ? 'Die bisherige Adresse gilt dann nicht mehr. Fortfahren?' : '');
                      if ($feed) echo con_btn('feed_revoke', [], 'Adresse widerrufen', '', 'btn btn-sm btn-danger', 'Kalender-Abo ausschalten?'); ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
</main>
<?php if ($uid):
    tpl_modal_open('planModal', 'Neuer Plan', 'plan_new', false, '560px'); ?>
    <label class="field cn-f">Art<select name="art"><?php foreach (CON_ARTS as $k => $a) echo '<option value="' . $k . '">' . e($a['name']) . '</option>'; ?></select></label>
    <label class="field cn-f">Name<input type="text" name="name" maxlength="80" placeholder="z. B. Eurofurence 30"></label>
    <div class="cn-row">
        <label class="field cn-f">Beginn<input type="date" name="start"></label>
        <label class="field cn-f">Ende<input type="date" name="end"></label>
    </div>
    <label class="cn-chk"><input type="checkbox" name="template" value="1"> Mit Vorlage (Packliste und Aufgaben)</label>
<?php tpl_modal_close('Anlegen');
    tpl_modal_open('importModal', 'JSON importieren', 'import_preview', true); ?>
    <label class="field cn-f">Datei (höchstens 10 MB)<input type="file" name="file" accept=".json,application/json" required></label>
    <p class="muted small">Zuerst kommt eine Vorschau. Vorhandene Pläne werden nie überschrieben.</p>
<?php tpl_modal_close('Vorschau anzeigen');
endif; ?>
<script src="assets/js/page.js"></script>
<script src="<?php echo $asset('assets/js/conplan.js'); ?>"></script>
</body>
</html>
