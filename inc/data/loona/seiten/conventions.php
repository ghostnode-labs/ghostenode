<?php if (!defined('LOONA_URL')) { http_response_code(404); exit; } ?>
<?php
$heute = loona_jetzt()->format('Y-m-d');
$formular = static function (array $t, string $knopf): void { ?>
    <form method="post" action="<?php echo e(loona_href('conventions')); ?>" class="lo-formular">
        <?php echo csrf_field(); ?><input type="hidden" name="aktion" value="termin"><input type="hidden" name="id" value="<?php echo e($t['id'] ?? ''); ?>">
        <label class="lo-ganz">Titel<input name="titel" required maxlength="100" value="<?php echo e($t['titel'] ?? ''); ?>"></label>
        <label>Art<select name="kat"><?php foreach (LOONA_KATEGORIEN as $k => $n) echo '<option value="' . $k . '"' . (($t['kat'] ?? '') === $k ? ' selected' : '') . '>' . e($n) . '</option>'; ?></select></label>
        <label>Wie sicher?<select name="status"><?php foreach (LOONA_STATUS as $k => $n) echo '<option value="' . $k . '"' . (($t['status'] ?? '') === $k ? ' selected' : '') . '>' . e($n) . '</option>'; ?></select></label>
        <label>Von<input type="date" name="von" value="<?php echo e($t['von'] ?? ''); ?>"></label>
        <label>Bis (kann leer bleiben)<input type="date" name="bis" value="<?php echo e($t['bis'] ?? ''); ?>"></label>
        <label class="lo-ganz">Ort<input name="ort" maxlength="100" value="<?php echo e($t['ort'] ?? ''); ?>"></label>
        <label class="lo-ganz">Notiz<textarea name="notiz" maxlength="300" rows="2"><?php echo e($t['notiz'] ?? ''); ?></textarea></label>
        <label class="lo-haken lo-ganz"><input type="checkbox" name="wichtig" value="1"<?php echo !empty($t['wichtig']) ? ' checked' : ''; ?>> groß hervorheben</label>
        <p class="lo-ganz"><button type="submit" class="lo-btn lo-btn-voll"><?php echo e($knopf); ?></button></p>
    </form>
<?php };
$einleitung = loona_absatz('conventions.einleitung', 'Hier steht, wo ich hin will oder voraussichtlich bin. Versprochen ist damit nichts: Züge, Geld und das Leben reden mit.', 'lo-einleitung');
$text = loona_absatz('conventions.text', "Am meisten freue ich mich auf die Freunde, die ich sonst nur mit Headset sehe, und auf Leute, die ich noch gar nicht kenne. Zur Eurofurence möchte ich am liebsten jedes Jahr.\n\nWenn du mich irgendwo entdeckst, sprich mich gern an. Vor dem Umarmen bitte kurz fragen, mehr dazu steht bei [meinen Grenzen](grenzen).");
$leer = loona_text('conventions.leer', 'Gerade steht nichts an. Neue Termine folgen.');
$alle = loona_termine();
$zeigen = array_values(array_filter($alle, static fn($t) => $ich || ($t['von'] ?? '') === '' || (($t['bis'] ?? '') ?: $t['von']) >= $heute));
?>
<?php echo $einleitung !== '' ? $einleitung . "\n" : ''; ?>
<?php if ($text !== ''): ?><div class="lo-text lo-abstand">
    <?php echo $text; ?>

</div>
<?php endif; ?>
<ul class="lo-marken lo-arten" aria-label="Arten von Veranstaltungen"><?php foreach (LOONA_KATEGORIEN as $n) echo '<li>' . e($n) . '</li>'; ?></ul>
<?php if (!$zeigen && $leer !== ''): ?><p class="lo-zettel"><?php echo $leer; ?></p><?php endif; ?>
<ol class="lo-zeit">
<?php foreach ($zeigen as $t):
    $von = (string)($t['von'] ?? ''); $bis = (string)($t['bis'] ?? '');
    $vorbei = $von !== '' && ($bis ?: $von) < $heute; ?>
    <li class="<?php echo !empty($t['wichtig']) ? 'lo-wichtig' : ''; ?><?php echo $vorbei ? ' lo-vorbei' : ''; ?>">
        <p class="lo-wann"><?php
            if ($von === '') echo 'Datum folgt';
            else { echo '<time datetime="' . e($von) . '">' . e(loona_datum($von)) . '</time>'; if ($bis !== '' && $bis !== $von) echo ' bis <time datetime="' . e($bis) . '">' . e(loona_datum($bis)) . '</time>'; }
        ?></p>
        <h2><?php echo e($t['titel']); ?></h2>
        <p class="lo-etiketten"><span><?php echo e(LOONA_KATEGORIEN[$t['kat'] ?? ''] ?? 'Sonstiges Treffen'); ?></span><span class="lo-status"><?php echo e(LOONA_STATUS[$t['status'] ?? ''] ?? 'geplant'); ?></span><?php if (($noch = loona_noch($von, $bis)) !== ''): ?><span class="lo-noch"><?php echo e($noch); ?></span><?php endif; ?><?php if ($vorbei): ?><span>vorbei, siehst nur du</span><?php endif; ?></p>
        <?php if (($t['ort'] ?? '') !== ''): ?><p><?php echo e($t['ort']); ?></p><?php endif; ?>
        <?php if (($t['notiz'] ?? '') !== ''): ?><p><?php echo e($t['notiz']); ?></p><?php endif; ?>
        <?php if ($ich): ?>
        <details class="lo-bearbeiten"><summary>Bearbeiten<span class="lo-nur-leser">: <?php echo e($t['titel']); ?></span></summary>
            <?php $formular($t, 'Speichern'); ?>
            <form method="post" action="<?php echo e(loona_href('conventions')); ?>" data-frage="Diesen Termin wirklich löschen?">
                <?php echo csrf_field(); ?><input type="hidden" name="aktion" value="termin_weg"><input type="hidden" name="id" value="<?php echo e($t['id']); ?>">
                <button type="submit" class="lo-btn lo-btn-weg">Termin löschen</button>
            </form>
        </details>
        <?php endif; ?>
    </li>
<?php endforeach; ?>
</ol>
<?php if ($ich): ?>
<details class="lo-zettel lo-bearbeiten lo-neu"><summary>Neuen Termin eintragen</summary><?php $formular([], 'Termin eintragen'); ?></details>
<?php endif; ?>
