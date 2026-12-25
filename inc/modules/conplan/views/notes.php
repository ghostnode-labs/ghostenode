<?php
// SPDX-License-Identifier: AGPL-3.0-only
if (!defined('CON_FILE')) { http_response_code(404); exit; }
?>
<div class="cn-grid nx-masonry">
    <div class="panel sz-m">
        <h2 class="panel-title">Notizen &amp; Infos</h2>
        <?php if (trim($con['notes']) !== ''): ?><div class="fmt" data-no-i18n><?php echo format_text($con['notes']); ?></div><?php else: ?><p class="cn-empty">Noch keine Notizen.</p><?php endif; ?>
        <?php if ($con['hotel'] !== ''): ?><p class="cn-hotel"><?php echo gn_ui('haus'); ?> <b>Hotel:</b> <span data-no-i18n><?php echo e($con['hotel']); ?></span> · <a href="https://www.openstreetmap.org/search?query=<?php echo e(rawurlencode($con['hotel'])); ?>" target="_blank" rel="noopener noreferrer">Karte ↗</a></p><?php endif; ?>
    </div>
    <form method="POST" class="panel sz-m">
        <?php echo con_hidden('notes_save', $con, ['tab' => 'notes']); ?>
        <h2 class="panel-title">Bearbeiten</h2>
        <label class="field cn-f">Hotel / Unterkunft (Name &amp; Adresse)<input type="text" name="hotel" maxlength="200" value="<?php echo e($con['hotel']); ?>"></label>
        <label class="field cn-f">Notizen (Anreise, Zimmernummer, Orga-Links, Treffpunkte …)<textarea name="notes" rows="12" data-format="text"><?php echo e($con['notes']); ?></textarea></label>
        <button class="btn btn-sm">Speichern</button>
    </form>
</div>
