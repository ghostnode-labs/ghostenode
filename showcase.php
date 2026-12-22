<?php
/**
 * 9.3 Showcase – wöchentliche Highlights der Community mit Archiv.
 * <title>Showcase</title>
 *   showcase.php            aktuelle Woche (ISO-Woche)
 *   showcase.php?w=2026-W48 eine bestimmte Woche (künftige Wochen nur für die Redaktion)
 * Redaktion (Recht showcase.edit): Einträge hinzufügen, ordnen, bearbeiten, Vorschläge übernehmen. Logik: inc/modules/showcase.php.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
require_once __DIR__ . '/inc/modules/showcase.php';
c93_schema();

$me = current_user();
$canEdit = gm_can($me, 'showcase.edit');
$now = gm_week_now();
$week = gm_week((string)($_GET['w'] ?? '')) ?: $now;
if (!$canEdit && strcmp($week, $now) > 0) $week = $now;
$self = 'showcase.php?w=' . $week;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    gm_guard_post();
    $act = (string)($_POST['action'] ?? '');
    $to = gm_back('showcase.php', 'showcase.php');
    try {
        switch ($act) {
            case 'sc_save':
                $id = sc_save($me, $_POST, $_FILES['image'] ?? null);
                gm_flash((int)($_POST['id'] ?? 0) ? 'Eintrag gespeichert.' : 'Highlight hinzugefügt.');
                $to = 'showcase.php?w=' . (sc_item($id)['week'] ?? $week) . '#h' . $id;
                break;
            case 'sc_delete':
                sc_delete($me, (int)($_POST['id'] ?? 0));
                gm_flash('Eintrag entfernt.');
                break;
            case 'sc_move':
                sc_move($me, (int)($_POST['id'] ?? 0), (int)($_POST['dir'] ?? 1));
                break;
            case 'report':
                gm_report($me, 'showcase', (int)($_POST['ref'] ?? 0), (string)($_POST['reason'] ?? ''));
                gm_flash('Danke – die Redaktion schaut sich das an.');
                break;
            default: throw new InvalidArgumentException('Unbekannte Aktion.');
        }
    } catch (InvalidArgumentException $e) {
        gm_flash($e->getMessage(), true);
    } catch (Throwable $e) {
        error_log('showcase: ' . $e->getMessage());
        gm_flash('Interner Fehler – bitte später erneut versuchen.', true);
    }
    gm_redirect($to);
}

$items = sc_items($week);
$weeks = sc_weeks($canEdit);
$prev = gm_week_shift($week, -1);
$next = gm_week_shift($week, 1);
gm_page_head('Showcase', '✨', 'Wöchentliche Highlights aus der GhostNode-Community: Gewinner, Welten, Avatare, Tutorials und Projekte.');
echo '<div class="cm-grid nx-masonry"><section class="cm-card sz-xl"><div class="cm-eyebrow">Community · Highlights der Woche</div><h1>Showcase</h1>'
    . '<p class="cm-lead">Jede Woche wählt die Redaktion besondere Werke aus der Community: Wettbewerbs-Gewinner, Welten, Avatare, Tutorials und Projekte.</p>'
    . '<div class="cm-weeknav" style="margin-top:12px"><a class="btn btn-sm" href="showcase.php?w=' . e($prev) . '" rel="prev">← Vorwoche</a><b>' . e(gm_week_label($week)) . ($week === $now ? ' <span class="cm-chip on">diese Woche</span>' : '') . '</b>'
    . ($canEdit || strcmp($next, $now) <= 0 ? '<a class="btn btn-sm" href="showcase.php?w=' . e($next) . '" rel="next">Nächste Woche →</a>' : '<span></span>') . '</div></section>';

if (!$items) echo '<section class="cm-card sz-xl"><p class="cm-empty">Für diese Woche gibt es (noch) keine Highlights.' . ($weeks ? ' Im Archiv unten findest du frühere Wochen.' : '') . '</p></section>';
$cards = [];
foreach ($items as $i => $it) {
    [$ic, $kl] = SC_KINDS[$it['kind']] ?? ['🔗', 'Link'];
    $ext = !str_starts_with((string)$it['url'], 'contests.php') && !str_starts_with((string)$it['url'], 'tutorials.php') && !str_starts_with((string)$it['url'], 'market.php');
    $h = '<article class="cm-tile" id="h' . (int)$it['id'] . '">' . gm_img_tag((string)$it['image'], $it['title'], 'cm-img')
        . '<span class="cm-chip' . ($it['kind'] === 'contest' ? ' gold' : '') . '">' . gn_sym((string)$ic) . ' ' . e($kl) . '</span>'
        . '<a class="cm-title" href="' . e($it['url']) . '"' . ($ext ? ' target="_blank" rel="noopener noreferrer nofollow"' : '') . '><h3 data-no-i18n>' . e($it['title']) . ($ext ? ' ↗' : '') . '</h3></a>'
        . ($it['description'] !== '' ? '<p class="small muted" style="margin:0" data-no-i18n>' . e($it['description']) . '</p>' : '');
    if ($canEdit) {
        $h .= '<details><summary class="small">✎ Bearbeiten</summary>' . gm_form('sc_save', ['id' => (int)$it['id'], 'src' => $it['src'], 'kind' => $it['kind']], ' class="cm-form" style="margin-top:8px"', true)
            . '<label class="field" for="hw' . (int)$it['id'] . '">Woche</label><input id="hw' . (int)$it['id'] . '" name="week" value="' . e($it['week']) . '" pattern="\d{4}-W\d{2}" required>'
            . '<label class="field" for="ht' . (int)$it['id'] . '">Titel</label><input id="ht' . (int)$it['id'] . '" name="title" maxlength="100" value="' . e($it['title']) . '" required>'
            . '<label class="field" for="hd' . (int)$it['id'] . '">Beschreibung</label><input id="hd' . (int)$it['id'] . '" name="description" maxlength="300" value="' . e($it['description']) . '">'
            . ($it['src'] === '' ? '<label class="field" for="hu' . (int)$it['id'] . '">Link</label><input id="hu' . (int)$it['id'] . '" name="url" maxlength="500" value="' . e($it['url']) . '" required>' : '')
            . '<label class="field" for="hi' . (int)$it['id'] . '">Bild ersetzen</label><input id="hi' . (int)$it['id'] . '" type="file" name="image" accept="image/png,image/jpeg,image/webp">'
            . '<div class="cm-row"><button class="btn btn-sm">Speichern</button></div></form>'
            . '<div class="cm-row" style="margin-top:8px">' . gm_form('sc_move', ['id' => (int)$it['id'], 'dir' => -1, 'back' => $self]) . '<button class="btn btn-sm"' . ($i === 0 ? ' disabled' : '') . '>← Früher</button></form>'
            . gm_form('sc_move', ['id' => (int)$it['id'], 'dir' => 1, 'back' => $self]) . '<button class="btn btn-sm"' . ($i === count($items) - 1 ? ' disabled' : '') . '>Später →</button></form>'
            . gm_form('sc_delete', ['id' => (int)$it['id'], 'back' => $self], ' data-confirm="Diesen Eintrag aus der Woche entfernen?"') . '<button class="btn btn-sm btn-danger">Entfernen</button></form></div></details>';
    } elseif ($me) $h .= gm_report_form('showcase', (int)$it['id'], $self);
    $cards[] = $h . '</article>';
}
// erstes Highlight etwas größer, Rest gleichmäßig – rechts keine Lücke
$w = array_fill(0, count($cards), 1);
if ($w) $w[0] = 2;
foreach (gm_fill($w) as $i => $x) echo '<section class="cm-card ' . gm_sz($x) . '">' . $cards[$i] . '</section>';
echo '</div>';

if ($canEdit) {
    echo '<div class="cm-grid nx-masonry"><section class="cm-card sz-m">' . gm_form('sc_save', ['week' => $week, 'back' => $self], ' class="cm-form"', true) . '<h2>＋ Highlight hinzufügen</h2>'
        . '<div class="cm-f2"><div><label class="field" for="n-kind">Art</label><select id="n-kind" name="kind">';
    foreach (SC_KINDS as $k => [$ic, $l]) if (!in_array($k, ['contest', 'tutorial', 'plugin'], true)) echo '<option value="' . e($k) . '">' . $ic . ' ' . e($l) . '</option>';
    echo '</select></div><div><label class="field" for="n-week">Woche</label><input id="n-week" name="week" value="' . e($week) . '" pattern="\d{4}-W\d{2}" required></div></div>'
        . '<label class="field" for="n-title">Titel</label><input id="n-title" name="title" maxlength="100" required>'
        . '<label class="field" for="n-desc">Beschreibung</label><input id="n-desc" name="description" maxlength="300">'
        . '<label class="field" for="n-url">Link (https; bei Welt/Avatar auch wrld_…/avtr_…)</label><input id="n-url" name="url" maxlength="500" required placeholder="https://…">'
        . '<label class="field" for="n-img">Bild (PNG/JPG/WebP, max. 3 MB)</label><input id="n-img" type="file" name="image" accept="image/png,image/jpeg,image/webp">'
        . '<p class="cm-hint">Bilder bitte hochladen (mit Erlaubnis der Urheber:innen) – fremde Bilder werden nie direkt eingebunden. Keine 18+-Inhalte.</p>'
        . '<div class="cm-row"><button class="btn btn-gold">Hinzufügen</button></div></form></section>';
    $sug = sc_suggestions($week);
    echo '<section class="cm-card sz-m"><h2>Vorschläge</h2>';
    if (setting('sc_suggest', '1') !== '1') echo '<p class="cm-empty">Vorschläge sind in der Admin-Zentrale ausgeschaltet.</p>';
    elseif (!$sug) echo '<p class="cm-empty">Gerade keine Vorschläge – sie kommen aus beendeten Wettbewerben, hilfreichen/meistgesehenen Tutorials und beliebten Plugins.</p>';
    else {
        echo '<div class="cm-sugg">';
        foreach ($sug as $s) echo gm_form('sc_save', ['week' => $week, 'src' => $s['src'], 'back' => $self]) . '<span><span class="small">' . (SC_KINDS[$s['kind']][0] ?? '') . '</span> <b data-no-i18n>' . e($s['title']) . '</b><br><span class="small muted">' . e($s['why']) . '</span></span><button class="btn btn-sm">Übernehmen</button></form>';
        echo '</div>';
    }
    echo '</section></div>';
}

if ($weeks) {
    echo '<div class="cm-grid nx-masonry"><section class="cm-card sz-xl"><h2>Archiv</h2><nav class="cm-arch" aria-label="Archiv">';
    foreach ($weeks as $r) echo '<a class="cm-chip' . ($r['week'] === $week ? ' on' : '') . '" href="showcase.php?w=' . e($r['week']) . '"' . ($r['week'] === $week ? ' aria-current="page"' : '') . '>' . e(gm_week_label((string)$r['week'])) . ' · ' . (int)$r['n'] . '</a>';
    echo '</nav></section></div>';
}
gm_page_foot();
