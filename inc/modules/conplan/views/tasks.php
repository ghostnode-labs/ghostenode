<?php
// SPDX-License-Identifier: AGPL-3.0-only
if (!defined('CON_FILE')) { http_response_code(404); exit; }
$tasks = con_tasks($con);
$open = count(array_filter($tasks, function ($t) { return empty($t['done']); }));
?>
<div class="tb">
    <button type="button" class="btn btn-sm" data-open="taskModal" data-title="Neue Aufgabe" data-fill="<?php echo tpl_fill(['id' => '', 'repeat' => '']); ?>"><?php echo gn_ui('plus'); ?> Aufgabe</button>
    <?php echo con_btn('task_template', $cf + ['tab' => 'tasks'], 'Aufgaben aus Vorlage'); ?>
    <span class="muted small"><?php echo $open; ?> offen</span>
</div>
<?php if (!$tasks): ?><p class="empty-msg">Noch keine Aufgaben.</p><?php endif; ?>
<div class="cn-wishes">
    <?php foreach ($tasks as $t): $late = !$t['done'] && $t['due'] !== '' && $t['due'] < $today; ?>
        <div class="panel cn-task<?php echo $t['done'] ? ' done' : ''; ?>">
            <form method="POST" class="inl"><?php echo con_hidden('task_toggle', $con, ['id' => $t['id'], 'tab' => 'tasks']); ?><button class="cn-check<?php echo $t['done'] ? ' on' : ''; ?>" aria-pressed="<?php echo $t['done'] ? 'true' : 'false'; ?>" aria-label="Aufgabe erledigt"><?php echo gn_ui('haken'); ?></button></form>
            <div class="cn-task-t"><b data-no-i18n><?php echo e($t['title']); ?></b>
                <small class="<?php echo $late ? 'neg' : ''; ?>"><?php if ($t['due'] !== '') echo '<span>' . ($late ? 'überfällig seit ' : 'fällig ') . e($de($t['due'])) . '</span>'; if ($t['repeat'] !== '') echo ' · <span>' . e(CON_REPEAT[$t['repeat']] ?? '') . '</span>'; if ($t['who'] !== '') echo ' · <span data-no-i18n>' . e($t['who']) . '</span>'; if ($t['done_at'] !== '') echo ' · <span>zuletzt erledigt ' . e($de($t['done_at'])) . '</span>'; ?></small>
                <?php if ($t['note'] !== ''): ?><small data-no-i18n><?php echo e($t['note']); ?></small><?php endif; ?></div>
            <span class="cn-sacts">
                <button type="button" class="ic" title="Bearbeiten" aria-label="Bearbeiten" data-open="taskModal" data-title="Aufgabe bearbeiten" data-fill="<?php echo tpl_fill(['id' => $t['id'], 'title' => $t['title'], 'due' => $t['due'], 'who' => $t['who'], 'repeat' => $t['repeat'], 'note' => $t['note']]); ?>"><?php echo gn_ui('bearbeiten'); ?></button>
                <?php echo con_btn('task_delete', $cf + ['id' => $t['id'], 'tab' => 'tasks'], gn_ui('kreuz'), 'Löschen', 'ic danger', 'Aufgabe löschen?'); ?>
            </span>
        </div>
    <?php endforeach; ?>
</div>
