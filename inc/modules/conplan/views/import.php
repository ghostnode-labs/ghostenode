<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Vorschau eines Imports: nichts wird gespeichert, bis bestätigt wird */
if (!defined('CON_FILE')) { http_response_code(404); exit; }
?>
<div class="panel cn-preview" role="region" aria-label="Import-Vorschau">
    <h2 class="panel-title">Import-Vorschau – noch nichts gespeichert</h2>
    <ul>
        <?php foreach ($import_preview['parsed']['cons'] as $x): $xr = con_calc($x); ?>
            <li><b data-no-i18n><?php echo e($x['name']); ?></b> <span><?php echo $x['start'] ? e(date('d.m.Y', strtotime($x['start']))) : ''; ?></span> · <span><?php echo count($x['expenses']); ?> Ausgaben</span> · <span><?php echo con_money($xr['my']); ?></span><?php echo con_index($data, $x['id']) !== null ? ' · <span>wird als Kopie ergänzt</span>' : ''; ?></li>
        <?php endforeach; ?>
    </ul>
    <p class="muted small">Vorhandene Cons werden nie überschrieben.</p>
    <form method="POST" class="inl">
        <?php echo con_hidden('import_apply', $con, ['tab' => 'overview']); ?>
        <input type="hidden" name="payload" value="<?php echo e($import_preview['payload']); ?>">
        <button class="btn btn-sm btn-gold">Jetzt importieren</button>
    </form>
    <a class="btn btn-sm" href="conplan.php?c=<?php echo e(urlencode($con['id'])); ?>">Abbrechen</a>
</div>
