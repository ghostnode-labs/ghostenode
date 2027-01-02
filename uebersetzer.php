<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🌍 GhostTranslate – Texte übersetzen (Logik: inc/modules/ghosttranslate.php). Übersetzt wird nur, was jemand abschickt; der Server
 * speichert keine Texte und keinen Verlauf. uebersetzen.php (Community-Übersetzung der Oberfläche) ist etwas anderes.
 * <title>GhostTranslate</title>
 */
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/ghosttranslate.php';
require_once __DIR__ . '/inc/core/uiicons.php';
require_once __DIR__ . '/inc/core/jsonguard.php';

$me = current_user();
$uid = (int)($me['id'] ?? 0);
$may = gt_may($me);
$h = fn($v) => e((string)$v);
$field = fn(string $k, string $def = '') => is_string($_POST[$k] ?? null) ? $_POST[$k] : $def;
$result = null; $error = ''; $msg = ''; $listError = '';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $json = stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    if ($json) json_guard();
    guard_post();   // angemeldet + gleiche Herkunft + CSRF-Token
    $act = $field('act');
    if ($act !== '') {   // Wortliste und Zustimmung – immer nur die eigenen
        try {
            if (!$may) throw new GtError('Dafür fehlt deinem Konto das Recht „GhostTranslate“.');
            if ($act === 'word_add') $msg = gt_word_save($uid, $_POST);
            elseif ($act === 'word_del') $msg = gt_word_delete($uid, (int)$field('id'));
            elseif ($act === 'consent') $msg = gt_consent_save($uid, !empty($_POST['deepl_auto']));
            else throw new GtError('Unbekannte Aktion.');
        } catch (GtError $e) { $listError = $e->getMessage(); }
    } else {
        session_write_close();   // der Aufruf beim Übersetzer kann dauern: andere Seiten derselben Sitzung nicht blockieren
        $in = $_POST;
        if (!empty($in['privat'])) $in['zweck'] = 'privat';
        if ($field('besser') !== '') $in['provider'] = $field('besser');   // „Besser übersetzen“ ohne JavaScript
        $out = gt_request($me, $in);
        if (isset($out['error'])) $error = $out['error']; else $result = $out;
        if ($json) {
            json_guard_clean();
            if ($error !== '') http_response_code(422);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode($out, JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
}
header('Cache-Control: no-store');

$providers = $may ? gt_providers($uid) : [];
$autoDeepl = $may ? gt_auto_deepl($uid) : '';
$hasAuto = isset($providers['libre']) || $autoDeepl !== '';
// ohne „Automatisch“ und ohne eigenen Server wird DeepL nie vorausgewählt
$provider = isset($providers[$field('provider')]) ? $field('provider') : ($hasAuto ? 'auto' : '');
$ownFree = $may && gt_free_tier('own', $uid);
$consent = $may && gt_consent($uid);
$private = !empty($_POST['privat']);
$quota = $may ? gt_quota($uid, $provider === 'auto' ? (!isset($providers['libre']) ? $autoDeepl : 'libre') : $provider) : null;
$source = $field('source');
$target = isset(TR_LANGS[$field('target')]) ? $field('target') : ($may ? tr_prefs($uid)['ui_target'] : 'DE');
// Zielsprachen, die der eigene Server nicht kann (aus der translate.env, ohne Abruf)
$missing = isset($providers['libre']) && gt_enabled() ? gt_libre_missing() : [];
if (($provider === 'libre' || ($provider === 'auto' && $autoDeepl === '')) && isset($missing[$target])) $target = (string)array_key_first(array_diff_key(TR_LANGS, $missing));
$formality = $field('formality');
$ready = $may && $providers && gt_enabled();
$num = fn(int $n) => number_format($n, 0, ',', '.');
$css = (int)@filemtime(__DIR__ . '/assets/css/ghosttranslate.css');
$js = (int)@filemtime(__DIR__ . '/assets/js/ghosttranslate.js');
$lib = (int)@filemtime(__DIR__ . '/assets/js/ghosttranslate-lib.js');
$libreOnly = $provider === 'libre' || ($provider === 'auto' && $autoDeepl === '');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>GhostTranslate</title>
<meta name="description" content="Texte übersetzen auf GhostNode – nur was du abschickst, ohne Verlauf.">
<?php echo emoji_favicon('ghosttranslate'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/ghosttranslate.css?v=<?php echo $css; ?>">
<script src="assets/js/ghosttranslate-lib.js?v=<?php echo $lib; ?>" defer></script>
<script src="assets/js/ghosttranslate.js?v=<?php echo $js; ?>" defer></script>
</head><body class="gt">
<main class="gt-wrap" id="main">
<div class="gt-head">
    <h1>GhostTranslate</h1>
    <p class="gt-note">Übersetzt wird nur, was du abschickst. GhostNode speichert keinen Verlauf.</p>
</div>
<?php if (!$me): ?>
    <div class="gt-grid"><div class="gt-card sz-xl"><h2>Anmelden</h2><p>GhostTranslate ist für Mitglieder.</p><p><a class="btn" href="admin.php?next=uebersetzer.php">Anmelden</a></p></div></div>
<?php elseif (!$may): ?>
    <div class="gt-grid"><div class="gt-card sz-xl"><h2>Kein Zugang</h2><p><?php echo empty($me['preview']) ? 'Deinem Konto fehlt das Recht „GhostTranslate“. Frag das Team, wenn du es brauchst.' : 'In „Ansicht als Rolle“ wird nichts übersetzt.'; ?></p></div></div>
<?php else: ?>
    <form class="gt-grid" method="post" action="uebersetzer.php" id="gt-form" data-max="<?php echo GT_MAX_TEXT; ?>" data-formal="<?php echo $h(implode(' ', GT_FORMAL)); ?>">
    <?php if (!gt_enabled()): ?><div class="gt-card sz-xl gt-warn" role="status">GhostTranslate ist gerade ausgeschaltet.</div>
    <?php elseif (!$providers): ?><div class="gt-card sz-xl gt-warn" role="status">Noch ist kein Übersetzer eingerichtet.<?php if (in_array('vrcx.access', (array)$me['permissions'], true)): ?> Du kannst deinen eigenen DeepL-Schlüssel in <a href="nexus.php">VRC Nexus Web</a> eintragen.<?php endif; ?></div><?php endif; ?>

        <div class="gt-card gt-bar sz-xl">
            <div class="gt-f"><label for="gt-source">Von</label><select id="gt-source" name="source">
                <option value="">Automatisch erkennen</option>
                <?php foreach (gt_sources() as $code => $name): ?><option value="<?php echo $h($code); ?>"<?php echo $source === $code ? ' selected' : ''; ?>><?php echo $h($name); ?></option><?php endforeach; ?>
            </select></div>
            <button type="button" class="btn gt-swap" id="gt-swap" hidden>Tauschen</button>
            <div class="gt-f"><label for="gt-target">Nach</label><select id="gt-target" name="target">
                <?php foreach (gt_targets() as $code => $name): $no = isset($missing[$code]); ?><option value="<?php echo $h($code); ?>"<?php echo $no ? ' data-nolibre="1"' : ''; ?><?php echo $no && $libreOnly ? ' disabled hidden' : ''; ?><?php echo $target === $code ? ' selected' : ''; ?>><?php echo $h($name); ?></option><?php endforeach; ?>
            </select></div>
            <div class="gt-f" id="gt-formality-f"><label for="gt-formality">Anrede</label><select id="gt-formality" name="formality">
                <?php foreach (['' => 'Standard', 'more' => 'Förmlich (Sie)', 'less' => 'Locker (du)'] as $v => $l): ?><option value="<?php echo $v; ?>"<?php echo $formality === $v ? ' selected' : ''; ?>><?php echo $l; ?></option><?php endforeach; ?>
            </select></div>
            <?php if ($providers): ?><div class="gt-f"><label for="gt-provider">Übersetzer</label><select id="gt-provider" name="provider" required>
                <?php if (!$hasAuto): ?><option value="">Bitte wählen</option><?php endif; ?>
                <?php if ($hasAuto): ?><option value="auto" data-free="<?php echo $autoDeepl !== '' && gt_free_tier($autoDeepl, $uid) ? '1' : '0'; ?>" data-libreonly="<?php echo $autoDeepl === '' ? '1' : '0'; ?>"<?php echo $provider === 'auto' ? ' selected' : ''; ?>>Automatisch (empfohlen)</option><?php endif; ?>
                <?php foreach ($providers as $k => $name): ?><option value="<?php echo $h($k); ?>" data-free="<?php echo gt_free_tier($k, $uid) ? '1' : '0'; ?>"<?php echo $provider === $k ? ' selected' : ''; ?>><?php echo $h($name); ?></option><?php endforeach; ?>
            </select></div><?php endif; ?>
            <input type="hidden" name="zweck" value="normal">
            <?php if (isset($providers['libre'])): ?><label class="gt-check gt-private"><input type="checkbox" id="gt-private" name="privat" value="1"<?php echo $private ? ' checked' : ''; ?>> <span>Privater Text (Nachricht, Chat, Mail) – nur auf dem GhostNode-Server</span></label><?php endif; ?>
        </div>

        <div class="gt-card sz-m">
            <h2><label for="gt-text">Dein Text</label></h2>
            <textarea id="gt-text" name="text" rows="10" required placeholder="Text eingeben …" data-no-i18n><?php echo $h($field('text')); ?></textarea>
            <div class="gt-row">
                <span class="gt-note" id="gt-count" data-no-i18n><?php echo $num(mb_strlen(str_replace("\r\n", "\n", $field('text')))); ?> / <?php echo $num(GT_MAX_TEXT); ?></span>
                <button type="submit" class="btn btn-gold" id="gt-go"<?php echo $ready ? '' : ' disabled'; ?>>Übersetzen</button>
            </div>
        </div>

        <div class="gt-card sz-m">
            <h2>Übersetzung</h2>
            <p class="gt-error" id="gt-error" role="alert"<?php echo $error === '' ? ' hidden' : ''; ?>><?php echo $h($error); ?></p>
            <div class="gt-result" id="gt-result" role="region" aria-label="Übersetzung" aria-live="polite" tabindex="0" data-no-i18n translate="no" data-detected="<?php echo $h($result['detected'] ?? ''); ?>"><?php echo $h($result['text'] ?? ''); ?></div>
            <p class="gt-note" id="gt-by"<?php echo $result ? '' : ' hidden'; ?>><?php echo $h($result['by'] ?? ''); ?></p>
            <p class="gt-note gt-hint" id="gt-hint" role="status"<?php echo ($result['note'] ?? '') === '' ? ' hidden' : ''; ?>><?php echo $h($result['note'] ?? ''); ?></p>
            <?php $better = (string)($result['better'] ?? ''); ?>
            <div class="gt-better" id="gt-better-row"<?php echo $better === '' ? ' hidden' : ''; ?>>
                <button type="submit" class="btn" id="gt-better" name="besser" value="<?php echo $h($better); ?>">Besser übersetzen</button>
                <span class="gt-note">Mit DeepL – der Text geht dann an die DeepL SE in Köln.</span>
                <?php if ($may && gt_deepl_choice($uid) === 'own' && $ownFree): ?><span class="gt-warntext">Kostenloser Tarif: DeepL darf Texte dauerhaft speichern, keine personenbezogenen Daten.</span><?php endif; ?>
            </div>
            <div class="gt-row">
                <span class="gt-note" id="gt-status" role="status"><?php echo !empty($result['cached']) ? 'Aus dem Zwischenspeicher – ohne Zeichenverbrauch.' : ''; ?></span>
                <button type="button" class="btn" id="gt-copy" hidden><?php echo gn_ui('kopieren'); ?> <span>Kopieren</span></button>
            </div>
        </div>
    </form>

    <?php $form = fn(string $act) => '<form method="post" action="uebersetzer.php#' . ($act === 'consent' ? 'gt-consent' : 'gt-list') . '"><input type="hidden" name="act" value="' . $h($act) . '">';
    $note = fn(bool $mine) => !$mine ? '' : ($msg !== '' ? '<p class="gt-hint" role="status">' . $h($msg) . '</p>' : ($listError !== '' ? '<p class="gt-error" role="alert">' . $h($listError) . '</p>' : '')); ?>
    <div class="gt-grid gt-info">
        <?php if (gt_deepl_choice($uid) !== '' || str_starts_with((string)tr_pref_get($uid, 'gt_auto_deepl'), '1')): ?>
        <div class="gt-card sz-xl" id="gt-consent">
            <h2>Automatisch und DeepL</h2>
            <?php echo $note($field('act') === 'consent'); ?>
            <?php echo $form('consent'); ?>
                <label class="gt-check"><input type="checkbox" name="deepl_auto" value="1"<?php echo $consent ? ' checked' : ''; ?>> <span>„Automatisch“ darf DeepL benutzen</span></label>
                <p class="gt-note">Dann geht dein Text, wenn es passt, an die DeepL SE in Köln. DeepL nutzt auch Rechenzentren von Amazon Web Services; die Verarbeitung kann außerhalb der EU stattfinden. Private Texte gehen nie dorthin. Du kannst das jederzeit wieder abschalten.</p>
                <?php if ($ownFree): ?><p class="gt-warntext">Dein Schlüssel ist aus dem kostenlosen Tarif: DeepL darf Texte dauerhaft speichern, keine personenbezogenen Daten.</p><?php endif; ?>
                <p><button class="btn" type="submit">Speichern</button></p>
            </form>
        </div>
        <?php endif; ?>
        <div class="gt-card sz-m" id="gt-where">
            <h2>Wohin geht dein Text?</h2>
            <ul>
                <?php if (isset($providers['libre'])): ?><li><b>GhostNode-Server (LibreTranslate):</b> der Text bleibt auf unserem eigenen Server.</li><?php endif; ?>
                <?php if ($hasAuto): ?><li><b>Automatisch:</b> je Text genau ein Übersetzer. DeepL nur, wenn du es erlaubt hast; als „privat“ markierte Texte nie.</li><?php endif; ?>
                <?php if (isset($providers['deepl']) || isset($providers['own'])): ?><li><b>DeepL:</b> unser Server schickt den Text an die DeepL SE (Köln). DeepL nutzt dafür auch Rechenzentren von Amazon Web Services. Dein Konto und deine IP-Adresse gehen nicht mit.</li><?php endif; ?>
                <?php if (isset($providers['own'])): ?><li>Mit deinem eigenen Schlüssel sieht DeepL, dass die Anfrage zu deinem DeepL-Konto gehört.</li><?php endif; ?>
                <li>Auf unserem Server bleibt höchstens <?php echo GT_CACHE_DAYS + 1; ?> Tage das verschlüsselte Ergebnis im Zwischenspeicher<?php echo gt_cache_on() ? '' : ' (zurzeit ausgeschaltet)'; ?>. Dein Text wird weder gespeichert noch protokolliert.</li>
                <li>Gib keine Passwörter oder vertraulichen Daten ein. <a href="datenschutz.php#ghosttranslate">Datenschutz</a></li>
            </ul>
            <?php $free = $provider !== '' && gt_free_tier($provider === 'auto' ? $autoDeepl : $provider, $uid); ?>
            <p class="gt-warntext" id="gt-free"<?php echo $free ? '' : ' hidden'; ?>>Dieser Übersetzer nutzt den kostenlosen DeepL-Tarif: DeepL darf die Texte dauerhaft speichern. Gib keine personenbezogenen Daten ein.</p>
        </div>
        <div class="gt-card sz-m">
            <h2>Dein Kontingent</h2>
            <?php $countOff = $provider === 'own' ? ' hidden' : ''; ?>
            <p class="gt-big gt-counted" data-no-i18n id="gt-left"<?php echo $countOff; ?>><?php echo $num((int)$quota['left']); ?></p>
            <p class="gt-note gt-counted"<?php echo $countOff; ?>>Zeichen kannst du gerade noch übersetzen.</p>
            <?php $monthOff = $provider === 'deepl' ? '' : ' hidden'; ?>
            <dl class="gt-dl">
                <dt>Heute für dich</dt><dd data-no-i18n id="gt-day" data-n="<?php echo $quota['day_left']; ?>"><?php echo $num($quota['day_left']) . ' / ' . $num(gt_limit('day')); ?></dd>
                <dt class="gt-month"<?php echo $monthOff; ?>>Diesen Monat für alle</dt><dd class="gt-month" data-no-i18n id="gt-month" data-n="<?php echo $quota['month_left']; ?>"<?php echo $monthOff; ?>><?php echo $num($quota['month_left']) . ' / ' . $num(gt_limit('month')); ?></dd>
            </dl>
            <p class="gt-note">Höchstens <?php echo $num(GT_MAX_TEXT); ?> Zeichen je Text. Mit deinem eigenen DeepL-Schlüssel zählt das Kontingent nicht.</p>
        </div>
        <div class="gt-card sz-xl" id="gt-list">
            <h2>Meine Wortliste</h2>
            <?php echo $note(str_starts_with($field('act'), 'word_')); ?>
            <p>Begriffe, die nie oder immer gleich übersetzt werden sollen. Deine Liste geht der gemeinsamen von GhostNode vor; nur du siehst sie.</p>
            <?php echo gt_words_panel(gt_words_list($uid), $form, 'word_add', 'word_del', GT_WORDS_OWN); ?>
        </div>
    </div>
<?php endif; ?>
</main>
</body></html>
