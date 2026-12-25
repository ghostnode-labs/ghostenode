<?php
// SPDX-License-Identifier: AGPL-3.0-only
if (!defined('CON_FILE')) { http_response_code(404); exit; }
$sched = con_schedule($con);
$now = date('Y-m-d H:i');
$current = []; $upcoming = null;
foreach ($sched as $s) {
    if ($s['from'] === '') continue;
    if ($s['from'] <= $now && $now < $s['to']) $current[] = $s;
    elseif ($s['from'] > $now && $upcoming === null) $upcoming = $s;
}
$byday = [];
foreach ($sched as $s) $byday[$s['date']][] = $s;
$wd = ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'];
?>
<div class="tb">
    <button type="button" class="btn btn-sm" data-open="schedModal" data-title="Neuer Programmpunkt" data-fill="<?php echo tpl_fill(['id' => '', 'date' => $con['start'] ?: $today]); ?>"><?php echo gn_ui('plus'); ?> Programmpunkt</button>
    <a class="btn btn-sm" href="planer.php?c=<?php echo e(urlencode($con['id'])); ?>&amp;export=ics">In Kalender-App (.ics)</a>
    <label class="cn-chk"><input type="checkbox" id="onlyFav"> nur Favoriten</label>
</div>
<?php if ($current || ($upcoming && $d['phase'] === 'running')): ?>
    <div class="panel cn-now">
        <?php foreach ($current as $s): ?><p><b>Jetzt:</b> <span data-no-i18n><?php echo e($s['title']); ?></span> <small data-no-i18n><?php echo e($s['time'] . ($s['end'] ? ' – ' . $s['end'] : '') . ($s['place'] ? ' · ' . $s['place'] : '')); ?></small></p><?php endforeach; ?>
        <?php if ($upcoming): ?><p><b>Als Nächstes:</b> <span data-no-i18n><?php echo e($upcoming['title']); ?></span> <small><?php echo e($de($upcoming['date']) . ' ' . $upcoming['time']); ?></small></p><?php endif; ?>
    </div>
<?php endif; ?>
<?php if (!$byday): ?><p class="empty-msg"><?php echo e(['con' => 'Noch kein Programm. Panels, Treffen, Fursuit-Walk, Abreise … alles hier eintragen.', 'reise' => 'Noch nichts geplant. Abfahrt, Unterkunft, Ausflüge, Rückfahrt … alles hier eintragen.',
    'event' => 'Noch kein Ablauf. Aufbau, Programmpunkte, Abbau … alles hier eintragen.', 'alltag' => 'Noch keine Termine. Treffen, Fristen, Lieferungen … alles hier eintragen.'][$con['art']]); ?></p><?php endif; ?>
<?php foreach ($byday as $day => $items): $day = (string)$day; $dn = con_date($con['start']) && con_date($day) ? con_diff_days($con['start'], $day) + 1 : 0; ?>
    <div class="cn-sday">
        <h3><?php if (con_date($day)): echo '<span>' . e($wd[(int)date('w', strtotime($day))]) . '</span> ' . e($de($day)); endif; ?><?php echo $dn >= 1 && $dn <= $d['days'] ? ' <small>Tag ' . $dn . '</small>' : ''; ?></h3>
        <?php foreach ($items as $s): ?>
            <div class="cn-sitem<?php echo $s['fav'] ? ' fav' : ''; ?><?php echo $s['overlap'] ? ' clash' : ''; ?>" data-fav="<?php echo $s['fav'] ? 1 : 0; ?>">
                <span class="cn-time"><?php echo $s['time'] ? e($s['time']) : '<span>ganztags</span>'; ?><?php echo $s['end'] ? '<small>– ' . e($s['end']) . '</small>' : ''; ?></span>
                <div><b data-no-i18n><?php echo e($s['title']); ?></b><?php if ($s['place']): ?><small><?php echo gn_ui('ort'); ?> <span data-no-i18n><?php echo e($s['place']); ?></span></small><?php endif; ?>
                    <?php if ($s['address'] !== ''): ?><small data-no-i18n><?php echo e($s['address']); ?> · <a href="https://www.openstreetmap.org/search?query=<?php echo e(rawurlencode($s['address'])); ?>" target="_blank" rel="noopener noreferrer">Karte ↗</a></small><?php endif; ?>
                    <?php if ($s['ref'] !== ''): ?><small><span>Buchungsnummer:</span> <span data-no-i18n><?php echo e($s['ref']); ?></span></small><?php endif; ?>
                    <?php if ($s['link'] !== '' && safe_url($s['link']) !== '#'): ?><small><a href="<?php echo e($s['link']); ?>" target="_blank" rel="noopener noreferrer">Link ↗</a></small><?php endif; ?>
                    <?php if ($s['overlap']): ?><small class="cn-clash"><?php echo gn_ui('warnung'); ?> <span>Überschneidung</span></small><?php endif; ?>
                    <?php if (trim($s['note']) !== ''): ?><div class="fmt cn-docs" data-no-i18n><?php echo format_text($s['note']); ?></div><?php endif; ?></div>
                <span class="cn-sacts">
                    <?php echo con_btn('sched_fav', $cf + ['id' => $s['id'], 'tab' => 'schedule'], gn_ui('stern'), $s['fav'] ? 'Favorit entfernen' : 'Als Favorit markieren', 'ic' . ($s['fav'] ? ' on' : '')); ?>
                    <button type="button" class="ic" title="Bearbeiten" aria-label="Bearbeiten" data-open="schedModal" data-title="Programmpunkt bearbeiten" data-fill="<?php echo tpl_fill(['id' => $s['id'], 'date' => $s['date'], 'time' => $s['time'], 'end' => $s['end'], 'title' => $s['title'], 'place' => $s['place'], 'note' => $s['note'], 'fav' => $s['fav'], 'address' => $s['address'], 'ref' => $s['ref'], 'link' => $s['link']]); ?>"><?php echo gn_ui('bearbeiten'); ?></button>
                    <?php echo con_btn('sched_delete', $cf + ['id' => $s['id'], 'tab' => 'schedule'], gn_ui('kreuz'), 'Löschen', 'ic danger', 'Programmpunkt löschen?'); ?>
                </span>
            </div>
        <?php endforeach; ?>
    </div>
<?php endforeach; ?>
