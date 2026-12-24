<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔎 GhostSearch – Suchfeld mit freier Wahl der Suchmaschine. Das Formular geht an diese Seite; sie prüft den Begriff nur auf die feste
 * Suchsperre (inc/modules/searchblock.php) und leitet dann weiter: 303 zur gewählten Suchmaschine bzw. 307 (Anfrage bleibt im Inhalt, nie in
 * der Adresse) zur eigenen Suche. Der Begriff wird nicht gespeichert, nicht protokolliert, nicht gezählt. Kein Vorschlagsdienst.
 * Berechtigte (inc/modules/ghostsearch.php gs_link_url) sehen zusätzlich die eigene Suche; für alle anderen steht davon nichts im HTML.
 * <title>GhostSearch</title>
 */
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/ghostsearch.php';
require_once __DIR__ . '/inc/modules/searchblock.php';

$me = current_user();
$own = gs_link_url($me);
$h = fn($v) => e((string)$v);
$engines = gs_choices($own);
$default = $own !== '' ? 'own' : GS_DEFAULT_ENGINE;
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');   // nach außen geht keine Herkunft mit

$blocked = '';   // Stufe der festen Sperre
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $do = gs_public_target($_POST, $own);
    if ($do['was'] === 'weiter') {
        header('Referrer-Policy: no-referrer');
        header('Location: ' . $do['url'], true, $do['code']);
        exit;
    }
    $blocked = $do['was'] === 'gesperrt' ? $do['stufe'] : '';
}
$css = (int)@filemtime(__DIR__ . '/assets/css/ghostsearch.css');
$js = (int)@filemtime(__DIR__ . '/assets/js/ghostsearch.js');
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>GhostSearch</title>
<meta name="description" content="Suchfeld mit freier Wahl der Suchmaschine. Der Begriff wird nur kurz geprüft und nicht gespeichert.">
<?php echo emoji_favicon('suche'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/ghostsearch.css?v=<?php echo $css; ?>">
<script src="assets/js/ghostsearch.js?v=<?php echo $js; ?>" defer></script>
</head><body class="gs">
<main class="gs-wrap" id="main">
<div class="gs-head">
    <h1>GhostSearch</h1>
    <p class="gs-note">Du wählst die Suchmaschine. GhostNode prüft den Begriff nur auf die feste Sperre, speichert ihn nicht und leitet dich dorthin weiter.</p>
</div>
<div class="gs-grid">
<?php if ($blocked !== ''): ?>
    <div class="gs-card sz-xl gs-block" role="alert">
        <h2><?php echo $h(SB_TITLE); ?></h2>
<?php if ($blocked !== 'a'): ?>
        <p><?php echo $h(SB_NEUTRAL); ?></p>
<?php endif; ?>
        <p>Wenn dich sexuelle Gedanken an Kinder beschäftigen: <a href="<?php echo $h(SB_HELP); ?>" rel="noreferrer noopener">kein-taeter-werden.de</a> hilft kostenlos und vertraulich.
            Inhalte, die Kindern schaden, kannst du bei der <a href="<?php echo $h(SB_REPORT); ?>" rel="noreferrer noopener">Internet-Beschwerdestelle</a> melden.</p>
        <p>Bist du selbst betroffen? Kostenlose, anonyme Beratung gibt das Hilfe-Telefon Sexueller Missbrauch: <a href="tel:<?php echo $h(str_replace(' ', '', SB_VICTIM_PHONE)); ?>" data-no-i18n><?php echo $h(SB_VICTIM_PHONE); ?></a> ·
            <a href="<?php echo $h(SB_VICTIM); ?>" rel="noreferrer noopener" data-no-i18n>hilfe-portal-missbrauch.de</a></p>
        <p>Sind Nacktbilder von dir von vor deinem 18. Geburtstag im Netz? Beim Entfernen hilft (US-Angebot): <a href="<?php echo $h(SB_TAKEDOWN); ?>" rel="noreferrer noopener" data-no-i18n>takeitdown.ncmec.org</a></p>
    </div>
<?php endif; ?>
    <form class="gs-card sz-xl" id="gs-form" action="ghostsearch.php" method="post" target="_blank" rel="noopener noreferrer">
        <label class="gs-label" for="gs-q">Suchbegriff</label>
        <div class="gs-line">
            <input type="search" id="gs-q" name="q" required autocomplete="off" maxlength="500" data-no-i18n>
            <button type="submit" class="btn btn-gold" id="gs-go">Suchen mit <span id="gs-name" data-no-i18n><?php echo $h($default === 'own' ? 'GhostSearch' : $engines[$default]['name']); ?></span></button>
        </div>
        <div class="gs-row">
            <div class="gs-f"><label for="gs-engine">Suchmaschine</label><select id="gs-engine" name="engine">
                <?php foreach (['Außerhalb der USA' => false, 'US-Anbieter (CLOUD Act)' => true] as $group => $us): ?>
                <optgroup label="<?php echo $h($group); ?>">
                    <?php foreach ($engines as $k => $e): if ((bool)$e['us'] !== $us) continue; ?>
                    <option value="<?php echo $h($k); ?>"<?php echo $k === $default ? ' selected' : ''; ?> data-no-i18n data-areas="<?php echo $h(implode(' ', array_keys($e['areas']))); ?>"
                        data-name="<?php echo $h($k === 'own' ? 'GhostSearch' : $e['name']); ?>"><?php echo $h($e['name'] . ($k === 'own' ? '' : ' (' . $e['where'] . ')')); ?></option>
                    <?php endforeach; ?>
                </optgroup>
                <?php endforeach; ?>
            </select></div>
            <div class="gs-f"><label for="gs-area">Suchbereich</label><select id="gs-area" name="area">
                <?php foreach (GS_AREAS as $k => $name): ?><option value="<?php echo $h($k); ?>"><?php echo $h($name); ?></option><?php endforeach; ?>
            </select></div>
        </div>
        <p class="gs-note">Taste <kbd>/</kbd> springt ins Suchfeld. Deine letzte Wahl merkt sich nur dein Browser. Manche Suchbegriffe sind zum Schutz von Kindern gesperrt.</p>
    </form>

    <div class="gs-card sz-m">
        <h2>Die Suchmaschinen</h2>
        <ul>
            <?php foreach (gs_engines() as $e): ?>
            <li><b data-no-i18n><?php echo $h($e['name']); ?></b> – <span><?php echo $h($e['where']); ?></span><?php if ($e['us']): ?> <span class="gs-us">US-Anbieter (CLOUD Act)</span><?php endif; ?><?php echo $e['filter'] !== '' ? ', <span>' . $h($e['filter']) . '</span>' : ''; ?></li>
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
