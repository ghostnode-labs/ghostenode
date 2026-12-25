<?php
// SPDX-License-Identifier: AGPL-3.0-only
/** Reiseabschnitte des Plans (aus GhostPlaner – Bahn übernommen) */
if (!defined('CON_FILE')) { http_response_code(404); exit; }
// Ortszeit der Haltestelle beibehalten (der Zeitversatz steht in der Angabe)
$when = function (string $iso) { try { return $iso === '' ? '' : (new DateTimeImmutable($iso))->format('d.m.Y H:i'); } catch (Exception $e) { return ''; } };
?>
<div class="tb"><a class="btn btn-sm" href="bahn.php"><?php echo gn_ui('suchen'); ?> Verbindung suchen</a></div>
<?php if (!$con['segments']): ?><p class="empty-msg">Noch keine Verbindung. In der Bahn-Suche bei einer Verbindung „In einen Plan übernehmen“ wählen.</p><?php endif; ?>
<div class="cn-wishes">
    <?php foreach ($con['segments'] as $g): ?>
        <div class="panel cn-seg">
            <b data-no-i18n><?php echo e($g['from']); ?> → <?php echo e($g['to']); ?></b>
            <small data-no-i18n><?php echo e(trim($when($g['dep']) . ' – ' . $when($g['arr']) . ($g['mode'] !== '' ? ' · ' . $g['mode'] : ''))); ?></small>
            <form method="POST" class="cn-row">
                <?php echo con_hidden('segment_save', $con, ['id' => $g['id'], 'tab' => 'bahn']); ?>
                <label class="field cn-f">Buchungsnummer<input type="text" name="ref" maxlength="60" value="<?php echo e($g['ref']); ?>"></label>
                <label class="field cn-f">Notiz<input type="text" name="note" maxlength="300" value="<?php echo e($g['note']); ?>"></label>
                <button class="btn btn-sm">Speichern</button>
            </form>
            <?php echo con_btn('segment_delete', $cf + ['id' => $g['id'], 'tab' => 'bahn'], gn_ui('kreuz') . ' Entfernen', '', 'btn btn-sm', 'Diesen Abschnitt entfernen?'); ?>
        </div>
    <?php endforeach; ?>
</div>
<p class="muted small">Fahrplandaten: Transitous. Zeiten können sich ändern – vor der Fahrt noch einmal prüfen.</p>
