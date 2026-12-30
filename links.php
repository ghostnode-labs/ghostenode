<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔗 GhostLinks – Kurzlinks verwalten und QR-Codes gestalten.
 * <title>GhostLinks</title>
 *   „Meine Links“   nur angemeldet mit Recht ghostlinks.create (Logik: inc/modules/ghostlinks.php, Aufruf der Links: l.php)
 *   „QR-Code“, „Stapel“, „Scanner“, „Verlauf“   für alle, auch ohne Konto – läuft komplett im Browser (assets/js/gl-*.js), nichts wird gesendet
 *                   (Ausnahme Scanner, inc/modules/gl_article.php: „Artikel nachschlagen“ schickt nur die Artikelnummer, die Suche nur den Suchbegriff; Bilder holt unser Server)
 */
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/ghostlinks.php';

$me = current_user();
// Scanner: Artikel nachschlagen (auch ohne Konto) – nur auf Klick, der Server fragt den Anbieter
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array($_POST['action'] ?? '', ['article', 'article_search', 'article_similar', 'article_img'], true)) {
    require_once __DIR__ . '/inc/modules/gl_article.php';
    gl_article_endpoint($me);
}
$may = gl_has($me, 'ghostlinks.create');
$h = fn($v) => e((string)$v);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    guard_post();   // angemeldet + gleiche Herkunft + CSRF-Token
    require_once __DIR__ . '/inc/modules/gl_favicon.php';
    $act = (string)($_POST['action'] ?? ''); $id = (int)($_POST['id'] ?? 0);
    try {
        $msg = match ($act) {
            'create' => (function () use ($me) { $c = gl_create($me, $_POST)['code']; gl_fav_later($c); return 'Kurzlink angelegt: ' . gl_short_url($c); })(),
            'update' => (function () use ($me, $id) { gl_update($me, $id, $_POST); gl_fav_later(gl_own($me, $id)['code']); return 'Gespeichert.'; })(),
            'toggle' => gl_toggle($me, $id) ? 'Link eingeschaltet.' : 'Link ausgeschaltet.',
            'delete' => 'Link ' . gl_delete($me, $id) . ' gelöscht. Das Kürzel bleibt ' . GL_HOLD_DAYS . ' Tage gesperrt.',
            default => throw new GlError('Unbekannte Aktion.'),
        };
        $_SESSION['gl_flash'] = ['ok', $msg];
    } catch (GlError $e) { $_SESSION['gl_flash'] = ['err', $e->getMessage()]; $_SESSION['gl_old'] = $act === 'create' ? array_diff_key(array_filter($_POST, 'is_string'), ['password' => 1, '_csrf' => 1]) : []; }
    header('Location: links.php');
    exit;
}
$flash = $me ? ($_SESSION['gl_flash'] ?? null) : null;
$old = $me ? ($_SESSION['gl_old'] ?? []) : [];
if ($me) unset($_SESSION['gl_flash'], $_SESSION['gl_old']);
$links = $me ? gl_list((int)$me['id']) : [];
$stats = $links ? gl_stats(array_column($links, 'id')) : [];
$adult = gl_adult_ok($me);
$favOn = setting('ghostlinks_favicon', GL_DEFAULTS['ghostlinks_favicon']) === '1';
$tab = $may || $links ? 'links' : 'qr';

// Kamera nur hier (Scanner); sonst wie überall gesperrt. Apache: server/module/04-web.sh und lnk_apache_migrate (81-links.sh)
header('Permissions-Policy: camera=(self), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=()');

/** Felder des Link-Formulars */
$fields = function (array $v, string $p) use ($h, $adult): string {
    $exp = (int)($v['expires'] ?? 0) > 100000 ? date('Y-m-d\TH:i', (int)$v['expires']) : (string)($v['expires'] ?? '');
    $f = fn(string $label, string $input, string $for) => '<div class="gl-f"><label for="' . $for . '">' . $label . '</label>' . $input . '</div>';
    $o = $f('Ziel (http oder https)', '<input id="' . $p . 't" type="text" name="target" inputmode="url" required maxlength="2000" value="' . $h($v['target'] ?? '') . '" placeholder="https://…" data-no-i18n>', $p . 't')
        . $f('Titel (nur für dich)', '<input id="' . $p . 'n" type="text" name="title" maxlength="100" value="' . $h($v['title'] ?? '') . '">', $p . 'n');
    $more = $f('Notiz (nur für dich)', '<textarea id="' . $p . 'o" name="note" rows="2" maxlength="500">' . $h($v['note'] ?? '') . '</textarea>', $p . 'o')
        . $f('Läuft ab (leer = nie)', '<input id="' . $p . 'e" type="datetime-local" name="expires" value="' . $h($exp) . '">', $p . 'e')
        . $f('Höchstzahl Aufrufe (0 = ohne)', '<input id="' . $p . 'm" type="number" name="max_hits" min="0" max="1000000000" value="' . (int)($v['max_hits'] ?? 0) . '">', $p . 'm')
        . $f('Passwort (leer = ' . (($v['pass_hash'] ?? '') !== '' ? 'unverändert' : 'keins') . ')', '<input id="' . $p . 'w" type="password" name="password" maxlength="72" autocomplete="new-password">', $p . 'w')
        . (($v['pass_hash'] ?? '') !== '' ? '<label class="gl-check"><input type="checkbox" name="password_off" value="1"> Passwort entfernen</label>' : '')
        . $f('Aushang-Kennungen (z. B. plakat1, plakat2)', '<input id="' . $p . 'k" type="text" name="marks" maxlength="500" value="' . $h($v['marks'] ?? '') . '" data-no-i18n>', $p . 'k')
        . ($adult ? '<label class="gl-check"><input type="checkbox" name="adult" value="1"' . (!empty($v['adult']) ? ' checked' : '') . '> Nur für Verified 18+ (weiter erst nach der Prüfung)</label>' : '');
    return $o . '<details class="gl-more"><summary>Mehr Optionen</summary>' . $more . '</details>';
};
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>GhostLinks</title>
<meta name="description" content="Kurzlinks mit eigenem QR-Code-Generator. Der Generator läuft komplett im Browser, ohne Konto.">
<?php echo emoji_favicon('ghostlinks'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/ghostlinks.css">
<script src="assets/js/qr.js" defer></script>
<script src="assets/js/gl-content.js" defer></script>
<script src="assets/js/gl-render.js" defer></script>
<script src="assets/js/gl-decode.js" defer></script>
<script src="assets/js/gl-export.js" defer></script>
<script src="assets/js/gl-app.js" defer></script>
<script src="assets/js/gl-tools.js" defer></script>
<script src="assets/js/gl-code.js" defer></script>
<script src="assets/js/gl-scan.js" defer></script>
</head><body class="gl">
<main class="wrapper gl-wrap" id="main">
<div id="gl-gen" data-site="<?php echo $h(gl_site()); ?>" data-tab="<?php echo $tab; ?>">
<div class="gl-head">
    <h1>GhostLinks</h1>
    <p class="gl-note">Kurzlinks mit eigenem QR-Code. Der QR-Generator läuft in deinem Browser – nichts davon wird gesendet.</p>
    <div class="gl-tabs" role="tablist" aria-label="Bereiche">
        <?php foreach (['links' => 'Meine Links', 'qr' => 'QR-Code', 'batch' => 'Stapel', 'scan' => 'Scanner', 'history' => 'Verlauf'] as $k => $l): ?>
        <button type="button" role="tab" data-gl-tab="<?php echo $k; ?>" aria-selected="<?php echo $k === $tab ? 'true' : 'false'; ?>"><?php echo $l; ?></button>
        <?php endforeach; ?>
    </div>
    <p class="gl-msg" id="gl-msg" role="status" aria-live="polite"></p>
</div>

<section data-gl-panel="links" class="gl-grid"<?php echo $tab === 'links' ? '' : ' hidden'; ?>>
<?php if ($flash): ?><div class="gl-card sz-xl gl-flash<?php echo $flash[0] === 'err' ? ' err' : ''; ?>" role="<?php echo $flash[0] === 'err' ? 'alert' : 'status'; ?>"><?php echo $h($flash[1]); ?></div><?php endif; ?>
<?php if (!$me): ?>
    <div class="gl-card sz-xl"><h2>Kurzlinks</h2><p>Für eigene Kurzlinks brauchst du ein Konto mit dem Recht „GhostLinks“. Den QR-Generator kannst du ohne Anmeldung nutzen.</p><a class="btn" href="admin.php?next=links.php">Anmelden</a></div>
<?php else: ?>
    <?php if ($may): ?>
    <form class="gl-card sz-m" method="post" action="links.php">
        <h2>Neuer Kurzlink</h2>
        <input type="hidden" name="action" value="create">
        <div class="gl-f"><label for="gl-target">Ziel (http oder https)</label><input id="gl-target" type="text" name="target" inputmode="url" required maxlength="2000" value="<?php echo $h($old['target'] ?? ''); ?>" placeholder="https://…" data-no-i18n></div>
        <div class="gl-f"><label for="gl-code">Eigenes Kürzel (leer = zufällig)</label><input id="gl-code" type="text" name="code" maxlength="40" pattern="[A-Za-z0-9][A-Za-z0-9_\-]{2,39}" value="<?php echo $h($old['code'] ?? ''); ?>" autocomplete="off" data-no-i18n></div>
        <?php echo preg_replace('#^<div class="gl-f">.*?</div>#s', '', $fields($old, 'n-')); ?>
        <button type="submit" class="btn btn-gold">Kurzlink anlegen</button>
        <p class="gl-note">Adresse: <span data-no-i18n><?php echo $h(gl_short_url('kürzel')); ?></span></p>
        <p class="gl-note">Du bist für deine Links verantwortlich. Für den Inhalt der verlinkten Seiten haftet deren Betreiber, nicht GhostNode. Rechtswidrige Ziele sperren wir.</p>
    </form>
    <?php else: ?>
    <div class="gl-card sz-m"><h2>Neue Kurzlinks</h2><p>Deinem Konto fehlt das Recht „GhostLinks“. Frag das Team, wenn du es brauchst.</p></div>
    <?php endif; ?>
    <div class="gl-card sz-m">
        <h2>Meine Links</h2>
        <?php if (!$links): ?><p class="gl-note">Noch keine Links.</p><?php endif; ?>
        <ul class="gl-links">
        <?php foreach ($links as $r): $url = gl_short_url($r['code']); $state = gl_state($r + ['u_active' => 1]); $s = $stats[(int)$r['id']]; $hide = gl_hidden($r, $adult); ?>
            <li class="<?php echo $state !== '' ? 'off' : ''; ?>">
                <p class="gl-url"><?php if ($favOn): ?><img class="gl-fav" src="l.php?c=<?php echo $h(rawurlencode($r['code'])); ?>&amp;icon=1" alt="" width="20" height="20" loading="lazy"> <?php endif; ?><a href="<?php echo $h($url); ?>+" data-no-i18n rel="noopener"><?php echo $h(preg_replace('#^https://#', '', $url)); ?></a>
                    <?php if ((int)$r['blocked']): ?><span class="gl-tag warn">gesperrt</span><?php elseif (!(int)$r['active']): ?><span class="gl-tag">aus</span><?php elseif ($state === 'gone'): ?><span class="gl-tag">abgelaufen</span><?php endif; ?>
                    <?php if ((int)$r['adult'] && $adult): ?><span class="gl-tag">18+</span><?php endif; ?>
                    <?php if ($r['pass_hash'] !== ''): ?><span class="gl-tag">Passwort</span><?php endif; ?></p>
                <?php if ($r['title'] !== '' && !$hide): ?><p><b data-no-i18n><?php echo $h($r['title']); ?></b></p><?php endif; ?>
                <?php if ($hide): ?><p class="gl-target">Einzelheiten sind gerade nicht verfügbar.</p><?php else: ?><p class="gl-target" data-no-i18n><?php echo $h($r['target']); ?></p><?php endif; ?>
                <p class="gl-note"><?php echo (int)$r['hits']; ?> Aufrufe<?php echo (int)$r['max_hits'] ? ' von ' . (int)$r['max_hits'] : ''; ?> · letzte 30 Tage: Desktop <?php echo $s['d']; ?>, Handy <?php echo $s['m']; ?>, Bot <?php echo $s['b']; ?><?php
                    if ($s['marks']) { $o = []; foreach ($s['marks'] as $mk => $n) $o[] = $h($mk) . ' ' . (int)$n; echo ' · Aushänge: <span data-no-i18n>' . implode(', ', $o) . '</span>'; } ?></p>
                <div class="gl-row">
                    <button type="button" class="btn btn-sm" data-copy="<?php echo $h($url); ?>">Kopieren</button>
                    <a class="btn btn-sm" href="links.php#qr=<?php echo $h(rawurlencode($url)); ?>">QR-Code</a>
                    <form method="post" action="links.php"><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>"><button type="submit" class="btn btn-sm"<?php echo $may ? '' : ' disabled'; ?>><?php echo (int)$r['active'] ? 'Ausschalten' : 'Einschalten'; ?></button></form>
                    <form method="post" action="links.php" data-confirm="Link wirklich löschen? Gedruckte QR-Codes dazu funktionieren dann nicht mehr."><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>"><button type="submit" class="btn btn-sm btn-danger">Löschen</button></form>
                </div>
                <?php if ($may && !$hide): ?>
                <details class="gl-edit"><summary>Bearbeiten</summary>
                    <form method="post" action="links.php"><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?php echo (int)$r['id']; ?>">
                        <?php echo $fields($r, 'e' . (int)$r['id'] . '-'); ?>
                        <label class="gl-check"><input type="checkbox" name="active" value="1"<?php echo (int)$r['active'] ? ' checked' : ''; ?>> Link ist eingeschaltet</label>
                        <button type="submit" class="btn btn-sm">Speichern</button></form>
                </details>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ul>
        <p class="gl-note">Gezählt wird nur je Tag und Geräteart – ohne IP-Adresse, Cookie oder Browser-Kennung.</p>
    </div>
<?php endif; ?>
</section>

<section data-gl-panel="qr" class="gl-grid gl-studio"<?php echo $tab === 'qr' ? '' : ' hidden'; ?>>
    <noscript><div class="gl-card sz-xl">Der QR-Generator braucht JavaScript.</div></noscript>
    <div class="gl-controls sz-m">
        <details class="gl-card" open><summary><h2>1 · Inhalt</h2></summary><div id="gl-content" class="gl-body"></div></details>
        <details class="gl-card" open><summary><h2>2 · Aussehen</h2></summary><div id="gl-style" class="gl-body"></div></details>
        <details class="gl-card"><summary><h2>3 · Ausgabe</h2></summary><div class="gl-body">
            <div class="gl-f"><label for="gl-format">Dateiformat</label><select id="gl-format"><option value="png">PNG</option><option value="svg">SVG (Vektor)</option><option value="pdf">PDF (Vektor)</option><option value="jpg">JPG</option><option value="webp">WebP</option></select></div>
            <div class="gl-f"><label for="gl-size">Breite in Pixeln (256 bis 4096)</label><input id="gl-size" type="number" min="256" max="4096" step="1" value="1024"></div>
            <div class="gl-f"><label for="gl-distance">Scan-Abstand in Metern</label><input id="gl-distance" type="text" inputmode="decimal" value="1"></div>
            <p class="gl-note" id="gl-size-hint"></p>
            <div class="gl-row"><button type="button" class="btn" id="gl-copy">In die Zwischenablage</button><button type="button" class="btn" id="gl-share">Teilen</button><button type="button" class="btn" id="gl-print">Drucken</button></div>
        </div></details>
    </div>
    <aside class="gl-card gl-preview sz-m" aria-label="Vorschau">
        <div class="gl-stage"><canvas id="gl-canvas" role="img" aria-label="Vorschau des QR-Codes" hidden></canvas><p id="gl-empty">Bitte den Inhalt ausfüllen.</p></div>
        <p class="gl-lamp" id="gl-lamp" data-level="off" role="status">Noch kein Code</p>
        <ul class="gl-why" id="gl-why"></ul>
        <div class="gl-row">
            <button type="button" class="btn btn-gold" id="gl-download" disabled>Herunterladen</button>
            <button type="button" class="btn" id="gl-undo" disabled>Rückgängig</button>
            <button type="button" class="btn" id="gl-fix" hidden>Automatisch verbessern</button>
        </div>
    </aside>
</section>

<section data-gl-panel="batch" class="gl-grid" hidden><div class="gl-card sz-xl"><h2>Stapel: viele Codes auf einmal</h2><div id="gl-batch" class="gl-body"></div></div></section>
<section data-gl-panel="scan" class="gl-grid" hidden>
    <div class="gl-controls gl-scanleft sz-m">
        <div class="gl-card"><h2>QR- und Strichcode lesen</h2><div id="gl-scan" class="gl-body"><noscript>Der Scanner braucht JavaScript.</noscript></div></div>
        <div class="gl-card gl-scanpast"><h2>Zuletzt gelesen</h2><div id="gl-scan-hist" class="gl-body"></div></div>
    </div>
    <div class="gl-card sz-m"><h2>Ergebnis</h2><div id="gl-scan-out" class="gl-body gl-result" aria-live="polite"><p class="gl-note">Noch nichts gelesen.</p></div></div>
    <div class="gl-card sz-xl" id="gl-scan-compare" hidden><h2>Vergleich</h2><div id="gl-scan-compare-body" class="gl-body"></div></div>
</section>
<section data-gl-panel="history" class="gl-grid" hidden><div class="gl-card sz-xl"><h2>Verlauf</h2><div id="gl-history" class="gl-body"></div></div></section>
</div>
<div id="gl-printarea" aria-hidden="true"></div>
</main>
</body></html>
