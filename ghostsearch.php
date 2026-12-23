<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔎 GhostSearch – Suchfeld mit freier Wahl der Suchmaschine. Die Anfrage geht direkt vom Browser zur gewählten Suchmaschine (Formular
 * in neuem Tab); unser Server erfährt den Suchbegriff nicht: nichts wird an uns geschickt, kein Protokoll, keine Vorschläge.
 * Berechtigte (inc/modules/ghostsearch.php gs_link_url) sehen zusätzlich die eigene Suche; für alle anderen steht davon nichts im HTML.
 * <title>GhostSearch</title>
 */
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/ghostsearch.php';

$me = current_user();
$own = gs_link_url($me);
$h = fn($v) => e((string)$v);
$engines = gs_engines();
// eigene Suche: Bereiche = Reiter ihrer Oberfläche; Anfrage per POST
if ($own !== '') $engines = ['own' => ['name' => 'GhostSearch – eigene Suche', 'where' => 'unser Server', 'us' => false, 'filter' => 'strenger Filter', 'post' => true, 'areas' => [
    'web' => [$own . 'search', 'q', ['category_general' => 'on']], 'images' => [$own . 'search', 'q', ['category_images' => 'on']],
    'videos' => [$own . 'search', 'q', ['category_videos' => 'on']], 'maps' => [$own . 'search', 'q', ['category_map' => 'on']]]]] + $engines;
$default = $own !== '' ? 'own' : GS_DEFAULT_ENGINE;
[$action, $field, $params] = $engines[$default]['areas']['web'];
$post = !empty($engines[$default]['post']);
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');   // nach außen geht keine Herkunft mit
$css = (int)@filemtime(__DIR__ . '/assets/css/ghostsearch.css');
$js = (int)@filemtime(__DIR__ . '/assets/js/ghostsearch.js');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>GhostSearch</title>
<meta name="description" content="Suchfeld mit freier Wahl der Suchmaschine. Die Anfrage geht direkt von deinem Browser dorthin.">
<?php echo emoji_favicon('suche'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/ghostsearch.css?v=<?php echo $css; ?>">
<script src="assets/js/ghostsearch.js?v=<?php echo $js; ?>" defer></script>
</head><body class="gs">
<main class="gs-wrap" id="main">
<div class="gs-head">
    <h1>GhostSearch</h1>
    <p class="gs-note">Du wählst die Suchmaschine, die Anfrage geht direkt aus deinem Browser dorthin. GhostNode sieht deinen Suchbegriff nicht.</p>
</div>
<div class="gs-grid">
    <form class="gs-card sz-xl" id="gs-form" action="<?php echo $h($action); ?>" method="<?php echo $post ? 'post' : 'get'; ?>"<?php echo $post ? '' : ' target="_blank" rel="noopener noreferrer"'; ?>>
        <?php foreach ($params as $k => $v): ?><input type="hidden" class="gs-p" name="<?php echo $h($k); ?>" value="<?php echo $h($v); ?>"><?php endforeach; ?>
        <label class="gs-label" for="gs-q">Suchbegriff</label>
        <div class="gs-line">
            <input type="search" id="gs-q" name="<?php echo $h($field); ?>" required autocomplete="off" maxlength="500" data-no-i18n>
            <button type="submit" class="btn btn-gold" id="gs-go">Suchen mit <span id="gs-name" data-no-i18n><?php echo $h($default === 'own' ? 'GhostSearch' : $engines[$default]['name']); ?></span></button>
        </div>
        <div class="gs-row" id="gs-controls" hidden>
            <div class="gs-f"><label for="gs-engine">Suchmaschine</label><select id="gs-engine" data-default="<?php echo $h($default); ?>">
                <?php foreach (['Außerhalb der USA' => false, 'US-Anbieter (CLOUD Act)' => true] as $group => $us): ?>
                <optgroup label="<?php echo $h($group); ?>">
                    <?php foreach ($engines as $k => $e): if ((bool)$e['us'] !== $us) continue; ?>
                    <option value="<?php echo $h($k); ?>"<?php echo $k === $default ? ' selected' : ''; ?> data-no-i18n
                        data-post="<?php echo empty($e['post']) ? '0' : '1'; ?>" data-areas="<?php echo $h(json_encode($e['areas'], JSON_UNESCAPED_SLASHES)); ?>"
                        data-name="<?php echo $h($k === 'own' ? 'GhostSearch' : $e['name']); ?>"><?php echo $h($e['name'] . ($k === 'own' ? '' : ' (' . $e['where'] . ')')); ?></option>
                    <?php endforeach; ?>
                </optgroup>
                <?php endforeach; ?>
            </select></div>
            <div class="gs-f"><label for="gs-area">Bereich</label><select id="gs-area">
                <?php foreach (GS_AREAS as $k => $name): ?><option value="<?php echo $h($k); ?>"><?php echo $h($name); ?></option><?php endforeach; ?>
            </select></div>
        </div>
        <p class="gs-note">Taste <kbd>/</kbd> springt ins Suchfeld. Deine letzte Wahl merkt sich nur dein Browser.</p>
    </form>

    <div class="gs-card sz-m">
        <h2>Die Suchmaschinen</h2>
        <ul>
            <?php foreach (gs_engines() as $e): ?>
            <li><b data-no-i18n><?php echo $h($e['name']); ?></b> – <?php echo $h($e['where']); ?><?php if ($e['us']): ?> <span class="gs-us">US-Anbieter (CLOUD Act)</span><?php endif; ?><?php echo $e['filter'] !== '' ? ', ' . $h($e['filter']) : ''; ?></li>
            <?php endforeach; ?>
        </ul>
        <p class="gs-note">Filter werden nur mitgegeben, wo die Suchmaschine das über die Adresse anbietet. Ob er greift, entscheidet sie selbst.</p>
    </div>
    <div class="gs-card sz-m">
        <h2>Datenschutz</h2>
        <p>Die gewählte Suchmaschine bekommt deinen Suchbegriff und deine IP-Adresse, als hättest du dort selbst gesucht. Bei US-Anbietern gilt der US CLOUD Act.</p>
        <p class="gs-note"><a href="datenschutz.php#ghostsearch">Mehr im Datenschutz</a></p>
    </div>
<?php if ($own !== ''): ?>
    <div class="gs-card sz-xl" data-no-i18n>
        <h2>Deine eigene Suche</h2>
        <p>Unser Server fragt die Quellen ab; er speichert keine Suchbegriffe und keinen Verlauf. Sicherer Modus ist fest auf „streng“, das ist aber keine Garantie.
            Quellen stellst du <a href="<?php echo $h($own); ?>preferences" rel="noreferrer">in den Einstellungen</a> ein. „(us)“ heißt US-Anbieter (CLOUD Act).</p>
        <p class="gs-note">Ist deine Sitzung abgelaufen, meldest du dich einmal an und suchst dann noch einmal. Als Suchmaschine im Browser: auf
            <a href="<?php echo $h($own); ?>" rel="noreferrer"><?php echo $h(rtrim(substr($own, 8), '/')); ?></a> gehen und dort die Suchmaschine hinzufügen.
            Firefox schickt die Anfrage per POST, Chrome nur in der Adresse (sie steht dann in deinem Browserverlauf).
            <?php if (!gs_is_owner($me)): ?>Grenzen: <?php echo gs_limit('day'); ?> Suchen am Tag, <?php echo gs_limit('minute'); ?> in der Minute.<?php endif; ?></p>
    </div>
<?php endif; ?>
</div>
</main>
</body></html>
