<?php
/**
 * 📬 Postfach → ⚙ Filter (eingebunden von postfach.php, Variablen der Seite: $uid, $folders) – Regeln, Regel-Test gegen die letzten 20 Mails,
 * eigene Ordner, Absender sperren/erlauben, Abwesenheitsnotiz. Alle Formulare gehen per POST an postfach.php (guard_post, nur eigene Daten).
 * Raster: Regeln + Formular (je M), Ordner + Absender (je M), Abwesenheitsnotiz (XL), Test-Ergebnis (XL).
 */
if (!isset($uid, $folders)) { http_response_code(404); exit; }
$rules = inbox_rules($uid);
$edit = null;
if (isset($_GET['regel'])) foreach ($rules as $r) if ((int)$r['id'] === (int)$_GET['regel']) $edit = $r;
$test = null; $testHits = [];
if (isset($_GET['test'])) foreach ($rules as $r) if ((int)$r['id'] === (int)$_GET['test']) { $test = $r; $testHits = inbox_rule_test($uid, $r); }
$vac = inbox_vacation($uid);
$sel = fn(string $a, string $b) => $a === $b ? ' selected' : '';
?>
<section class="pf-card sz-m" aria-labelledby="pf-rules-h"><h2 id="pf-rules-h">Regeln</h2>
    <p class="pf-muted" style="margin-top:0">Wirken bei jeder neuen Mail, von oben nach unten. Nach dem ersten Treffer ist Schluss – außer bei „weiter prüfen“. Höchstens <?php echo INBOX_MAX_RULES; ?> Regeln. Was der Mailserver schon abweist, kommt hier nie an.</p>
    <?php if (!$rules): ?><p class="pf-muted">Noch keine Regeln.</p><?php else: ?>
    <ol class="pf-rules">
    <?php foreach ($rules as $i => $r): ?>
        <li class="<?php echo (int)$r['enabled'] ? '' : 'off'; ?>"><span data-no-i18n><?php echo e(inbox_rule_label($r, $folders)); ?><?php echo (int)$r['enabled'] ? '' : ' · aus'; ?> <span class="pf-muted">(<?php echo (int)$r['hits']; ?>×)</span></span>
            <span class="pf-acts">
                <?php if ($i > 0): ?><form method="POST" action="postfach.php"><input type="hidden" name="action" value="rule_up"><input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>"><button class="btn btn-sm" aria-label="Nach oben">↑</button></form><?php endif; ?>
                <?php if ($i < count($rules) - 1): ?><form method="POST" action="postfach.php"><input type="hidden" name="action" value="rule_down"><input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>"><button class="btn btn-sm" aria-label="Nach unten">↓</button></form><?php endif; ?>
                <a class="btn btn-sm" href="postfach.php?ordner=filter&amp;test=<?php echo (int)$r['id']; ?>">Testen</a>
                <a class="btn btn-sm" href="postfach.php?ordner=filter&amp;regel=<?php echo (int)$r['id']; ?>">✎ Ändern</a>
                <form method="POST" action="postfach.php"><input type="hidden" name="action" value="rule_delete"><input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>"><button class="btn btn-sm btn-danger" aria-label="Regel löschen"><?= gn_ui('loeschen') ?></button></form>
            </span></li>
    <?php endforeach; ?>
    </ol>
    <?php endif; ?>
</section>
<section class="pf-card sz-m" aria-labelledby="pf-rule-f"><h2 id="pf-rule-f"><?php echo $edit ? 'Regel ändern' : 'Neue Regel'; ?></h2>
    <form method="POST" action="postfach.php" class="pf-form"><input type="hidden" name="action" value="rule_save"><input type="hidden" name="id" value="<?php echo (int)($edit['id'] ?? 0); ?>">
        <div class="pf-row2">
            <label>Wenn<select name="field"><?php foreach (INBOX_RULE_FIELDS as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo $sel($k, (string)($edit['field'] ?? 'from')); ?>><?php echo e($l); ?></option><?php endforeach; ?></select></label>
            <label>Vergleich<select name="op"><?php foreach (['contains', 'equals', 'ends'] as $k): ?><option value="<?php echo $k; ?>"<?php echo $sel($k, (string)($edit['op'] ?? 'contains')); ?>><?php echo e(INBOX_RULE_OPS[$k]); ?></option><?php endforeach; ?></select></label>
        </div>
        <label>Suchtext bzw. Punktzahl (bei „Spam-Punkte“; bei „Anhang entfernt“ leer)<input name="value" maxlength="200" value="<?php echo e((string)($edit['value'] ?? '')); ?>" data-no-i18n></label>
        <div class="pf-row2">
            <label>Dann<select name="rule_action"><?php foreach (INBOX_RULE_ACTIONS as $k => $l): ?><option value="<?php echo $k; ?>"<?php echo $sel($k, (string)($edit['action'] ?? 'move')); ?>><?php echo e($l); ?></option><?php endforeach; ?></select></label>
            <label>Ordner (bei „verschieben“)<select name="arg"><option value="0">–</option><?php foreach ($folders as $f): ?><option value="<?php echo (int)$f['id']; ?>"<?php echo (int)($edit['arg'] ?? 0) === (int)$f['id'] ? ' selected' : ''; ?> data-no-i18n><?php echo e((string)$f['name']); ?></option><?php endforeach; ?></select></label>
        </div>
        <label class="pf-chk"><input type="checkbox" name="continue" value="1"<?php echo $edit && (int)$edit['stop'] === 0 ? ' checked' : ''; ?>> danach weitere Regeln prüfen</label>
        <label class="pf-chk"><input type="checkbox" name="enabled" value="1"<?php echo !$edit || (int)$edit['enabled'] ? ' checked' : ''; ?>> eingeschaltet</label>
        <div class="pf-acts" style="margin:0"><button class="btn btn-gold">Speichern</button><?php if ($edit): ?><a class="btn btn-sm" href="postfach.php?ordner=filter">Abbrechen</a><?php endif; ?></div>
        <p class="pf-muted" style="margin:0">Vergleiche ohne Groß-/Kleinschreibung, ohne Platzhalter oder reguläre Ausdrücke. „Löschen“ legt die Mail in den Papierkorb – nie endgültig.</p>
    </form>
</section>
<section class="pf-card sz-m" aria-labelledby="pf-fold-h"><h2 id="pf-fold-h">Ordner</h2>
    <?php foreach ($folders as $f): ?>
    <div class="pf-acts" style="margin:0 0 8px">
        <form method="POST" action="postfach.php"><input type="hidden" name="action" value="folder_rename"><input type="hidden" name="id" value="<?php echo (int)$f['id']; ?>"><label class="pf-sr" for="pf-fn<?php echo (int)$f['id']; ?>">Ordnername</label><input id="pf-fn<?php echo (int)$f['id']; ?>" name="name" maxlength="40" required value="<?php echo e((string)$f['name']); ?>" data-no-i18n><button class="btn btn-sm">Umbenennen</button></form>
        <form method="POST" action="postfach.php"><input type="hidden" name="action" value="folder_delete"><input type="hidden" name="id" value="<?php echo (int)$f['id']; ?>"><button class="btn btn-sm btn-danger" aria-label="Ordner löschen"><?= gn_ui('loeschen') ?></button></form>
        <span class="pf-muted"><?php echo (int)$f['n']; ?> Mail(s)</span>
    </div>
    <?php endforeach; ?>
    <form method="POST" action="postfach.php" class="pf-acts"><input type="hidden" name="action" value="folder_add"><label class="pf-sr" for="pf-fnew">Neuer Ordner</label><input id="pf-fnew" name="name" maxlength="40" required placeholder="Neuer Ordner"><button class="btn btn-sm">Anlegen</button></form>
    <p class="pf-muted">Höchstens <?php echo INBOX_MAX_FOLDERS; ?> eigene Ordner. Gelöschte Ordner geben ihre Mails an den Posteingang zurück.</p>
</section>
<section class="pf-card sz-m" aria-labelledby="pf-snd-h"><h2 id="pf-snd-h">Absender sperren &amp; erlauben</h2>
    <?php foreach (['block' => ['Gesperrt', 'Mails landen sofort im Papierkorb.'], 'allow' => ['Erlaubt', 'Nie im Spam-Ordner (die Prüfung des Mailservers bleibt).']] as $kind => [$lbl, $hint]): $lst = inbox_senders($uid, $kind); ?>
    <h3 style="margin:10px 0 4px;font-size:.95rem"><?php echo $lbl; ?></h3><p class="pf-muted" style="margin:0 0 6px"><?php echo e($hint); ?></p>
    <?php foreach ($lst as $x): ?><div class="pf-acts" style="margin:0 0 4px"><code data-no-i18n><?php echo e((string)$x['pattern']); ?></code><form method="POST" action="postfach.php"><input type="hidden" name="action" value="sender_del"><input type="hidden" name="id" value="<?php echo (int)$x['id']; ?>"><button class="btn btn-sm" aria-label="Eintrag entfernen">✕</button></form></div><?php endforeach; ?>
    <form method="POST" action="postfach.php" class="pf-acts" style="margin:4px 0 0"><input type="hidden" name="action" value="sender_add"><input type="hidden" name="kind" value="<?php echo $kind; ?>"><label class="pf-sr" for="pf-s<?php echo $kind; ?>">Adresse oder Domain</label><input id="pf-s<?php echo $kind; ?>" name="pattern" maxlength="200" required placeholder="name@domain.de oder domain.de"><button class="btn btn-sm">＋ Eintragen</button></form>
    <?php endforeach; ?>
</section>
<section class="pf-card sz-xl" aria-labelledby="pf-vac-h"><h2 id="pf-vac-h">Abwesenheitsnotiz</h2>
<?php if (!mail_enabled()): ?><p class="pf-muted" style="margin:0">Gibt es, sobald der Mailserver eingeschaltet ist (ghostnode mail an).</p>
<?php else: ?>
    <p class="pf-muted" style="margin-top:0">Antwortet automatisch – höchstens einmal je Absender in <?php echo INBOX_VAC_DAYS; ?> Tagen und nie auf Spam, Mailinglisten, automatische Mails, noreply-/System-Adressen oder deine eigenen Adressen. Braucht das Recht zum Schreiben nach außen.<?php echo inbox_vacation_active($vac, time()) ? ' <b>Gerade aktiv.</b>' : ''; ?></p>
    <form method="POST" action="postfach.php" class="pf-form"><input type="hidden" name="action" value="vacation_save">
        <label class="pf-chk"><input type="checkbox" name="enabled" value="1"<?php echo (int)$vac['enabled'] ? ' checked' : ''; ?>> eingeschaltet</label>
        <div class="pf-row2"><label>Von (leer = ab sofort)<input type="date" name="date_from" value="<?php echo e((string)$vac['date_from']); ?>"></label><label>Bis (leer = bis zum Ausschalten)<input type="date" name="date_to" value="<?php echo e((string)$vac['date_to']); ?>"></label></div>
        <label>Betreff (leer = „Automatische Antwort: …“)<input name="subject" maxlength="150" value="<?php echo e((string)$vac['subject']); ?>" data-no-i18n></label>
        <label>Text<textarea name="body" maxlength="5000" style="min-height:8em" data-no-i18n><?php echo e((string)$vac['body']); ?></textarea></label>
        <div class="pf-acts" style="margin:0"><button class="btn btn-gold">Speichern</button></div>
    </form>
<?php endif; ?>
    <p class="pf-muted">Automatisches Weiterleiten an andere Adressen gibt es bewusst noch nicht (Spam-Rückläufer, braucht SRS).</p>
</section>
<?php if ($test): ?>
<section class="pf-card sz-xl" aria-labelledby="pf-test-h" role="status"><h2 id="pf-test-h">Test: <span data-no-i18n><?php echo e(inbox_rule_label($test, $folders)); ?></span></h2>
    <p class="pf-muted" style="margin-top:0"><?php echo count($testHits); ?> von den letzten 20 Mails würden passen (nur Anzeige – es wird nichts verändert).</p>
    <?php if ($testHits): ?><ul class="pf-list"><?php foreach ($testHits as $r): ?><li><a href="postfach.php?id=<?php echo (int)$r['id']; ?>"><span class="pf-from" data-no-i18n><?php echo e($r['from_name'] !== '' ? (string)$r['from_name'] : (string)$r['from_addr']); ?></span><span class="pf-when"><?php echo e(date('d.m.Y H:i', (int)$r['received'])); ?></span><span class="pf-sub" data-no-i18n><?php echo e($r['subject'] !== '' ? (string)$r['subject'] : '(ohne Betreff)'); ?></span></a></li><?php endforeach; ?></ul><?php endif; ?>
</section>
<?php endif; ?>
