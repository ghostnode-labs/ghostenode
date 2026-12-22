<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎮 GhostGames – Phase 2: Darstellung der interaktiven Karten (Kartenliste im Spiel, Kartenseite, Prüf-Karten).
 * Alles Nutzer-Eingegebene wird mit e() ausgegeben; die Daten für das Skript stehen als JSON-Block (<script type="application/json">, mit HEX-Maskierung),
 * das Skript selbst (assets/js/gamehub-map.js) setzt Texte nur über textContent. Die Liste (Tabelle) ist die gleichwertige Alternative zur Karte.
 * Wird von gamehub.php eingebunden (gh_head/gh_grid/gh_foot stehen dort).
 */
require_once __DIR__ . '/gamehub_maps.php';

/** JSON-Block für das Kartenskript: maskiert < > & ' " (kein Ausbruch aus dem Skript-Element möglich) */
function gh_map_json(array $m, array $cats, array $markers, array $found, ?array $me): string {
    $c = []; foreach ($cats as $r) $c[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'color' => (string)$r['color'], 'icon' => (string)$r['icon']];
    $k = []; foreach ($markers as $r) $k[] = ['id' => (int)$r['id'], 'cat' => (int)$r['cat'], 't' => (string)$r['title'], 'd' => (string)$r['body'], 'x' => (int)$r['x'], 'y' => (int)$r['y'], 's' => (int)$r['spoiler'] === 1 ? 1 : 0];
    return json_encode(['id' => (int)$m['id'], 'name' => (string)$m['name'], 'w' => (int)$m['w'], 'h' => (int)$m['h'], 'img' => 'gamehub.php?mapimg=' . (int)$m['id'], 'post' => 'gamehub.php',
        'user' => $me !== null && empty($me['preview']), 'token' => gm_csrf(), 'found' => array_values(array_map('intval', $found)), 'cats' => $c, 'markers' => $k],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
}

function gh_map_link(array $m): string { return 'gamehub.php?map=' . (int)$m['id']; }
function gh_status_chip(string $st): string {
    return '<span class="cm-chip ' . (['approved' => 'on', 'pending' => 'gold', 'rejected' => 'bad', 'removed' => 'bad'][$st] ?? '') . '">' . e(GH_MAP_STATUS[$st] ?? $st) . '</span>';
}
/** Farbpunkt einer Kategorie (Farbe ist geprüft: #rrggbb) */
function gh_dot(array $c): string { return '<span class="gh-dot" style="--c:' . e(preg_match('/^#[0-9a-f]{6}$/', (string)$c['color']) ? $c['color'] : '#3aa0ff') . '" aria-hidden="true"></span>'; }

/** Karte „🗺 Interaktive Karten“ auf der Spielseite: freigegebene Karten + Formular zum Hochladen bzw. Vorschlagen */
function gh_maps_game_card(array $g, ?array $me, string $self): string {
    $qid = (int)$g['qid'];
    $maps = gh_maps_for_game($qid);
    $h = '<h2>Interaktive Karten</h2>';
    if (!$maps) $h .= '<p class="cm-empty">Noch keine Karten für dieses Spiel.</p>';
    else {
        $h .= '<ul class="gh-maplist">';
        foreach ($maps as $m) $h .= '<li><a class="gh-t" href="' . e(gh_map_link($m)) . '" data-no-i18n>' . e($m['name']) . '</a><span class="cm-meta"><span><span data-no-i18n>' . (int)$m['n_markers'] . '</span> Marker</span><span data-no-i18n>' . (int)$m['w'] . '×' . (int)$m['h'] . '</span></span></li>';
        $h .= '</ul>';
    }
    $mod = gh_is_moderator($me); $why = gh_pause_reason();
    if (!$me) return $h . '<p class="cm-hint">Zum Vorschlagen einer Karte bitte <a href="admin.php?next=' . e(rawurlencode($self)) . '">anmelden</a>.</p>';
    if ($why !== '') return $h . '<p class="gh-warn">' . e($why) . '</p>';
    $h .= '<details class="gh-add" id="karte-hochladen"><summary class="btn btn-sm">' . ($mod ? '＋ Karte hinzufügen (sofort freigegeben)' : '＋ Karte vorschlagen') . '</summary>'
        . gm_form('map_create', ['g' => gh_qid_label($qid), 'back' => $self . '#karten'], ' class="cm-form" id="karte-form"', true)
        . '<p class="cm-hint">Nur Bilder, die du verwenden darfst – selbst gezeichnet, mit freier Lizenz oder mit Erlaubnis. Keine Spiel-Dateien ohne Erlaubnis der Rechteinhaber. '
        . ($mod ? 'Als Moderation wird die Karte sofort veröffentlicht.' : 'Die Moderation prüft den Vorschlag, bevor die Karte erscheint.') . '</p>'
        . '<div class="cm-f2"><div><label class="field" for="mp-name">Name der Karte (z. B. Region)</label><input id="mp-name" name="name" maxlength="' . GH_MAP_NAME_MAX . '" required></div>'
        . '<div><label class="field" for="mp-img">Bild (PNG, JPEG oder WebP, höchstens 20 MB, ' . GH_MAP_MIN_SIDE . '–' . GH_MAP_MAX_SIDE . ' Pixel)</label><input id="mp-img" type="file" name="image" accept="image/png,image/jpeg,image/webp" required></div></div>'
        . '<label class="field" for="mp-src">Quelle und Lizenz des Bildes</label><input id="mp-src" name="source" maxlength="' . GH_MAP_SOURCE_MAX . '" required placeholder="z. B. selbst gezeichnet · oder: Wiki-Name, Autor, Lizenz (CC BY 4.0)">'
        . '<label class="cm-check"><input type="checkbox" name="rights" value="1" required><span>Ich darf dieses Bild verwenden und veröffentlichen (eigenes Werk, freie Lizenz oder ausdrückliche Erlaubnis).</span></label>'
        . '<div class="cm-row"><button class="btn btn-gold">' . ($mod ? 'Hochladen' : 'Zur Prüfung einreichen') . '</button></div></form></details>';
    return $h;
}

/** Eine Zeile „Marker“ in der Prüf-Warteschlange (Moderation) */
function gh_marker_review_card(array $k, string $backTo): string {
    $h = '<article class="gh-cheat" id="mk' . (int)$k['id'] . '"><div class="cm-row"><span class="cm-chip gold">Marker wartet auf Prüfung</span>'
        . '<span class="cm-chip on" data-no-i18n>' . e(trim((string)($k['cat_icon'] ?? '') . ' ' . (string)($k['cat_name'] ?? ''))) . '</span>' . ((int)$k['spoiler'] === 1 ? '<span class="cm-chip bad">Spoiler</span>' : '') . '</div>'
        . '<h3><a href="gamehub.php?map=' . (int)$k['map'] . '" data-no-i18n>' . e((string)($k['map_name'] ?? '')) . '</a> · <span data-no-i18n>' . e($k['title']) . '</span></h3>'
        . ((string)$k['body'] !== '' ? '<p class="gh-tip" data-no-i18n>' . e($k['body']) . '</p>' : '')
        . '<div class="cm-meta"><span>von <span data-no-i18n>' . e(gm_user_name((int)$k['author'])) . '</span></span><span data-no-i18n>x ' . (int)$k['x'] . ' · y ' . (int)$k['y'] . '</span><span data-no-i18n>' . e(date('d.m.Y H:i', (int)$k['created'])) . '</span></div>';
    $h .= '<div class="cm-row">' . gm_form('marker_moderate', ['id' => (int)$k['id'], 'map' => (int)$k['map'], 'decision' => 'approve', 'back' => $backTo]) . '<button class="btn btn-gold">Freigeben</button></form>'
        . gm_form('marker_delete', ['id' => (int)$k['id'], 'map' => (int)$k['map'], 'back' => $backTo], ' data-confirm="Diesen Marker endgültig löschen?"') . '<button class="btn btn-sm btn-danger">Löschen</button></form></div>'
        . gm_form('marker_moderate', ['id' => (int)$k['id'], 'map' => (int)$k['map'], 'decision' => 'reject', 'back' => $backTo], ' class="cm-row"')
        . '<input name="note" maxlength="300" required placeholder="Grund der Ablehnung" aria-label="Grund der Ablehnung"><button class="btn btn-sm btn-danger">Ablehnen</button></form></article>';
    return $h;
}
/** Prüf-Karte für einen Kartenvorschlag (mit Vorschau des Bildes) */
function gh_map_review_card(array $m, string $backTo): string {
    $h = '<article class="gh-cheat" id="kp' . (int)$m['id'] . '"><div class="cm-row"><span class="cm-chip gold">Karte wartet auf Prüfung</span><span class="cm-chip" data-no-i18n>' . (int)$m['w'] . '×' . (int)$m['h'] . '</span></div>'
        . '<h3><a href="gamehub.php?g=' . gh_qid_label((int)$m['game']) . '" data-no-i18n>' . e((string)$m['game_title']) . '</a> · <span data-no-i18n>' . e($m['name']) . '</span></h3>'
        . '<p class="cm-hint">Quelle/Lizenz laut Einreichung: <span data-no-i18n>' . e($m['source']) . '</span></p>'
        . '<a class="gh-prev" href="gamehub.php?mapimg=' . (int)$m['id'] . '" target="_blank" rel="noopener noreferrer"><img src="gamehub.php?mapimg=' . (int)$m['id'] . '" alt="Vorschau der vorgeschlagenen Karte ' . e($m['name']) . '" loading="lazy" decoding="async" width="' . (int)$m['w'] . '" height="' . (int)$m['h'] . '"></a>'
        . '<div class="cm-meta"><span>von <span data-no-i18n>' . e(gm_user_name((int)$m['author'])) . '</span></span><span data-no-i18n>' . e(date('d.m.Y H:i', (int)$m['created'])) . '</span></div>'
        . '<div class="cm-row">' . gm_form('map_moderate', ['id' => (int)$m['id'], 'decision' => 'approve', 'back' => $backTo]) . '<button class="btn btn-gold">Freigeben</button></form></div>'
        . gm_form('map_moderate', ['id' => (int)$m['id'], 'decision' => 'reject', 'back' => $backTo], ' class="cm-row"')
        . '<input name="note" maxlength="300" required placeholder="Grund der Ablehnung" aria-label="Grund der Ablehnung"><button class="btn btn-sm btn-danger">Ablehnen</button></form></article>';
    return $h;
}

/** Die Kartenseite (gamehub.php?map=ID) ausgeben und beenden */
function gh_map_view(int $id, ?array $me): void {
    $m = gh_map($id);
    if (!$m || !gh_map_visible($m, $me) || $m['status'] === 'removed' && !gh_is_moderator($me)) { http_response_code(404); render_notice_page(404, '🔍', 'Nicht gefunden', 'Diese Karte gibt es nicht (oder nicht mehr).'); }
    $approved = $m['status'] === 'approved';
    $mod = gh_is_moderator($me);
    $cats = gh_map_cats($id);
    $markers = $approved ? gh_markers($id) : [];
    $found = $me && empty($me['preview']) ? gh_map_found_ids((int)$me['id'], $id) : [];
    $self = 'gamehub.php?map=' . $id;
    $prog = gh_map_progress($markers, $found);
    $foundSet = array_flip($found);
    $extra = '<link rel="stylesheet" href="assets/vendor/leaflet-1.9.4/leaflet.css"><script src="assets/vendor/leaflet-1.9.4/leaflet.js" defer></script><script src="assets/js/gamehub-map.js" defer></script>';
    gh_head((string)$m['name'] . ' – Karte', 'Interaktive Karte ' . $m['name'] . ' zu ' . $m['game_title'] . ': Marker, Filter, Sammel-Fortschritt', $extra);
    $q = gh_qid_label((int)$m['game']);
    echo '<div class="cm-grid nx-masonry"><section class="cm-card sz-xl"><div class="cm-eyebrow">GhostGames · Karte</div><h1 data-no-i18n>' . e($m['name']) . '</h1>'
        . '<p class="cm-lead"><a href="gamehub.php?g=' . $q . '" data-no-i18n>' . e((string)$m['game_title']) . '</a></p>'
        . '<div class="cm-row">' . gh_status_chip((string)$m['status']) . '<span class="cm-chip" data-no-i18n>' . (int)$m['w'] . '×' . (int)$m['h'] . '</span><span class="cm-chip"><span data-no-i18n>' . count($markers) . '</span> Marker</span><span class="cm-sp"></span>'
        . '<a class="btn btn-sm" href="gamehub.php?g=' . $q . '#karten">← Zum Spiel</a>' . ($approved ? '<a class="btn btn-sm" href="gamehub.php?mapexport=' . $id . '" download>Marker exportieren (JSON)</a>' : '') . '</div>'
        . '<p class="gh-src" style="margin-top:10px">Bildquelle und Lizenz laut Einreichung: <span data-no-i18n>' . e($m['source']) . '</span></p></section>';
    if (!$approved) {
        echo '<section class="cm-card sz-xl"><p class="gh-warn">Diese Karte ist noch nicht veröffentlicht (' . e(GH_MAP_STATUS[$m['status']] ?? $m['status']) . ').' . ((string)$m['note'] !== '' ? ' Hinweis: ' . e($m['note']) : '') . '</p>'
            . ($m['file'] !== '' ? '<img class="gh-previmg" src="gamehub.php?mapimg=' . $id . '" alt="Vorschau der Karte ' . e($m['name']) . '" width="' . (int)$m['w'] . '" height="' . (int)$m['h'] . '">' : '') . '</section></div>';
        gh_foot();
        exit;
    }

    // Karte + Filter
    echo '<section class="cm-card sz-xl" id="karte"><h2>Karte</h2><div class="gh-mapbar" role="search"><div><label class="field" for="gh-ms">Marker suchen</label><input id="gh-ms" type="search" maxlength="60" autocomplete="off" placeholder="Titel oder Beschreibung"></div>'
        . '<label class="cm-check gh-chk"><input type="checkbox" id="gh-hf"><span>Gefundene ausblenden</span></label>'
        . '<label class="cm-check gh-chk"><input type="checkbox" id="gh-sp"><span>Spoiler auf der Karte zeigen</span></label></div>';
    if ($cats) {
        echo '<fieldset class="gh-cats"><legend>Kategorien</legend>';
        foreach ($cats as $c) echo '<label class="gh-catchip"><input type="checkbox" class="gh-cf" value="' . (int)$c['id'] . '" checked>' . gh_dot($c) . '<span class="gh-ic" aria-hidden="true" data-no-i18n>' . e($c['icon']) . '</span><span data-no-i18n>' . e($c['name']) . '</span><span class="gh-cn" data-no-i18n>' . (int)($prog['cats'][(int)$c['id']][0] ?? 0) . '</span></label>';
        echo '<span class="gh-catbtns"><button type="button" class="btn btn-sm" data-act="cats-all">Alle</button><button type="button" class="btn btn-sm" data-act="cats-none">Keine</button></span></fieldset>';
    } else echo '<p class="cm-hint">Für diese Karte gibt es noch keine Kategorien.</p>';
    echo '<div class="gh-mapbox"><div id="gh-map" class="gh-map" tabindex="-1"><noscript><p class="gh-warn">Die Karte braucht JavaScript. Alle Marker stehen unten in der Liste.</p></noscript></div></div>'
        . '<p class="cm-hint" id="gh-count" aria-live="polite"></p><p class="cm-hint">Die Liste unten enthält dieselben Marker und ist die gleichwertige Alternative zur Karte (Tastatur, Screenreader). Die Karte zeigt Leaflet – ohne Kachel-Server, das Bild kommt von dieser Webseite.</p>'
        . '<p class="gh-live" id="gh-live" role="status" aria-live="polite"></p></section>';

    // Fortschritt + Marker vorschlagen
    $cards = [];
    $h = '<h2>Fortschritt</h2><p class="gh-big"><span id="gh-ptot" data-no-i18n>' . $prog['found'] . ' / ' . $prog['total'] . '</span> gefunden · <span id="gh-ppct" data-no-i18n>' . ($prog['total'] ? round(100 * $prog['found'] / $prog['total']) . ' %' : '–') . '</span></p>'
        . '<progress id="gh-pbar" class="gh-bar" max="' . max(1, $prog['total']) . '" value="' . $prog['found'] . '" aria-label="Gesamtfortschritt"></progress>';
    if ($cats) {
        $h .= '<ul class="gh-prog">';
        foreach ($cats as $c) { $t = $prog['cats'][(int)$c['id']] ?? [0, 0];
            $h .= '<li data-pc="' . (int)$c['id'] . '">' . gh_dot($c) . '<span class="gh-pl" data-no-i18n>' . gn_sym((string)$c['icon']) . ' ' . e($c['name']) . '</span><progress class="gh-bar" max="' . max(1, $t[0]) . '" value="' . $t[1] . '" aria-label="Fortschritt ' . e($c['name']) . '"></progress><span class="gh-pn" data-no-i18n>' . $t[1] . ' / ' . $t[0] . '</span></li>'; }
        $h .= '</ul>';
    }
    if ($me) {
        $h .= '<p class="cm-hint">Dein Fortschritt wird in deinem Konto gespeichert.</p>'
            . gm_form('map_reset', ['map' => $id, 'back' => $self . '#fortschritt'], ' data-confirm="Den Fortschritt dieser Karte wirklich zurücksetzen? Alle Häkchen gehen verloren."') . '<button class="btn btn-sm btn-danger"' . ($found ? '' : ' disabled') . '>Fortschritt zurücksetzen</button></form>';
    } else {
        $h .= '<p class="cm-hint">Ohne Anmeldung bleibt dein Fortschritt nur in diesem Browser (lokaler Speicher) – nichts geht an den Server. Mit Konto ist er auf allen Geräten da. <a href="admin.php?next=' . e(rawurlencode($self)) . '">Anmelden</a></p>'
            . '<button type="button" class="btn btn-sm btn-danger" data-act="reset-local">Fortschritt zurücksetzen</button>';
    }
    $cards[] = [2, $h];

    $why = gh_pause_reason();
    $h = '<h2>' . ($mod ? 'Marker hinzufügen' : 'Marker vorschlagen') . '</h2>';
    if (!$me) $h .= '<p class="cm-empty">Zum Vorschlagen eines Markers bitte anmelden.</p><p><a class="btn btn-sm" href="admin.php?next=' . e(rawurlencode($self)) . '">Anmelden</a></p>';
    elseif ($why !== '') $h .= '<p class="gh-warn">' . e($why) . '</p>';
    elseif (!$cats) $h .= '<p class="cm-empty">Erst wenn die Moderation Kategorien angelegt hat, können Marker hinzugefügt werden.</p>';
    else {
        $h .= '<p class="cm-hint">' . ($mod ? 'Als Moderation sofort sichtbar.' : 'Die Moderation prüft jeden Vorschlag.') . ' Nur Text, keine Links. Position: Zahlen eintragen oder auf der Karte klicken (Häkchen „Per Klick“).</p>'
            . gm_form('marker_submit', ['map' => $id, 'back' => $self . '#liste'], ' class="cm-form"')
            . '<div class="cm-f2"><div><label class="field" for="mk-cat">Kategorie</label><select id="mk-cat" name="cat" required>';
        foreach ($cats as $c) $h .= '<option value="' . (int)$c['id'] . '" data-no-i18n>' . e($c['icon'] . ' ' . $c['name']) . '</option>';
        $h .= '</select></div><div><label class="field" for="mk-title">Titel</label><input id="mk-title" name="title" maxlength="' . GH_MARKER_TITLE_MAX . '" required></div></div>'
            . '<label class="field" for="mk-body">Beschreibung (optional, nur Text)</label><textarea id="mk-body" name="body" rows="3" maxlength="' . GH_MARKER_BODY_MAX . '"></textarea>'
            . '<div class="cm-f2"><div><label class="field" for="mk-x">x (0–' . (int)$m['w'] . ')</label><input id="mk-x" name="x" inputmode="decimal" required pattern="[0-9]+([.,][0-9]+)?"></div>'
            . '<div><label class="field" for="mk-y">y (0–' . (int)$m['h'] . ', von oben)</label><input id="mk-y" name="y" inputmode="decimal" required pattern="[0-9]+([.,][0-9]+)?"></div></div>'
            . '<label class="cm-check gh-jsonly"><input type="checkbox" id="mk-pick"><span>Position per Klick auf der Karte setzen</span></label>'
            . '<label class="cm-check"><input type="checkbox" name="spoiler" value="1"><span>Spoiler (wird auf der Karte standardmäßig ausgeblendet)</span></label>'
            . '<div class="cm-row"><button class="btn btn-gold">' . ($mod ? 'Hinzufügen' : 'Zur Prüfung einreichen') . '</button></div></form>';
    }
    $cards[] = [2, $h];
    foreach ($cards as $i => [$w, $html]) echo '<section class="cm-card ' . gm_sz($w) . '"' . ($i === 0 ? ' id="fortschritt"' : ' id="vorschlag"') . '>' . $html . '</section>';

    // Liste (gleichwertige Alternative)
    echo '<section class="cm-card sz-xl" id="liste"><h2>Liste der Marker</h2>';
    if (!$markers) echo '<p class="cm-empty">Noch keine freigegebenen Marker.</p>';
    else {
        if ($me) echo gm_form('map_found_sync', ['map' => $id, 'back' => $self . '#liste']);
        echo '<div class="cm-tblwrap"><table class="cm-tbl gh-mt"><caption class="gh-cap">Marker der Karte ' . e($m['name']) . ' – Häkchen = gefunden</caption><thead><tr><th scope="col">Gefunden</th><th scope="col">Kategorie</th><th scope="col">Marker</th><th scope="col">Position</th><th scope="col"><span class="gh-jsonly">Karte</span></th></tr></thead><tbody>';
        foreach ($markers as $k) {
            $c = $cats[(int)$k['cat']] ?? ['name' => '', 'icon' => '', 'color' => '#3aa0ff'];
            $isF = isset($foundSet[(int)$k['id']]);
            $inner = '<strong data-no-i18n>' . e($k['title']) . '</strong>' . ((string)$k['body'] !== '' ? '<div class="gh-desc" data-no-i18n>' . e($k['body']) . '</div>' : '');
            echo '<tr data-id="' . (int)$k['id'] . '"' . ($isF ? ' class="is-found"' : '') . '><td><label class="gh-fl"><input type="checkbox" class="gh-fchk" name="f_' . (int)$k['id'] . '" value="1"' . ($isF ? ' checked' : '') . ' aria-label="Gefunden: ' . e($k['title']) . '"></label></td>'
                . '<td>' . gh_dot($c) . ' <span data-no-i18n>' . gn_sym((string)$c['icon']) . ' ' . e($c['name']) . '</span></td>'
                . '<td>' . ((int)$k['spoiler'] === 1 ? '<details class="gh-spoil"><summary>Spoiler – anzeigen</summary>' . $inner . '</details>' : $inner) . '</td>'
                . '<td data-no-i18n>x ' . (int)$k['x'] . ' · y ' . (int)$k['y'] . '</td>'
                . '<td><button type="button" class="btn btn-sm gh-jsonly" data-act="show" data-id="' . (int)$k['id'] . '" aria-label="Auf der Karte zeigen: ' . e($k['title']) . '">Auf Karte</button></td></tr>';
        }
        echo '</tbody></table></div>';
        if ($me) echo '<div class="cm-row gh-nojs-only"><button class="btn btn-gold">Fortschritt speichern</button><span class="cm-hint">Mit eingeschaltetem JavaScript wird jedes Häkchen sofort gespeichert.</span></div></form>';
        else echo '<p class="cm-hint">Häkchen setzen braucht JavaScript (Speicherung nur in diesem Browser) – mit Konto geht es auch ohne.</p>';
    }
    echo '</section>';

    // Moderation dieser Karte
    if ($mod) {
        $q = gh_marker_queue($id);
        echo '<section class="cm-card sz-xl" id="moderation"><h2>Moderation dieser Karte</h2><h3>Marker in Prüfung · ' . count($q) . '</h3>';
        if (!$q) echo '<p class="cm-empty">Nichts zu prüfen.</p>'; else { echo '<div class="gh-queue">'; foreach ($q as $k) echo gh_marker_review_card($k, $self . '#moderation'); echo '</div>'; }
        echo '<h3 style="margin-top:16px">Kategorien</h3><p class="cm-hint">Name, Farbe und Symbol (ein Emoji) je Kategorie. Eine Kategorie lässt sich nur löschen, wenn kein Marker mehr darin liegt.</p>';
        if ($cats) {
            echo '<div class="cm-tblwrap"><table class="cm-tbl"><thead><tr><th scope="col">Kategorie</th><th scope="col">Aktionen</th></tr></thead><tbody>';
            foreach ($cats as $c) echo '<tr><td>' . gm_form('cat_save', ['map' => $id, 'cat' => (int)$c['id'], 'back' => $self . '#moderation'], ' class="gh-catform"')
                . '<label class="gh-vh" for="cn' . (int)$c['id'] . '">Name</label><input id="cn' . (int)$c['id'] . '" name="name" maxlength="' . GH_MAP_CAT_NAME_MAX . '" value="' . e($c['name']) . '" required>'
                . '<label class="gh-vh" for="cc' . (int)$c['id'] . '">Farbe</label><input id="cc' . (int)$c['id'] . '" name="color" type="color" value="' . e($c['color']) . '">'
                . '<label class="gh-vh" for="ci' . (int)$c['id'] . '">Symbol</label><input id="ci' . (int)$c['id'] . '" name="icon" maxlength="8" value="' . e($c['icon']) . '" size="4"><button class="btn btn-sm">Speichern</button></form></td>'
                . '<td>' . gm_form('cat_delete', ['map' => $id, 'cat' => (int)$c['id'], 'back' => $self . '#moderation'], ' data-confirm="Diese Kategorie löschen?"') . '<button class="btn btn-sm btn-danger">Löschen</button></form></td></tr>';
            echo '</tbody></table></div>';
        }
        echo gm_form('cat_save', ['map' => $id, 'back' => $self . '#moderation'], ' class="gh-catform gh-catnew"')
            . '<label class="field" for="cn-new">Neue Kategorie</label><input id="cn-new" name="name" maxlength="' . GH_MAP_CAT_NAME_MAX . '" required placeholder="Name"><label class="gh-vh" for="cc-new">Farbe</label><input id="cc-new" name="color" type="color" value="#e8a33d">'
            . '<label class="gh-vh" for="ci-new">Symbol</label><input id="ci-new" name="icon" maxlength="8" size="4" placeholder="📍"><button class="btn btn-gold btn-sm">Anlegen</button></form>';
        // Import / Export
        $pv = $_SESSION['gh_mio'] ?? null;
        echo '<h3 style="margin-top:16px" id="mio">Marker importieren / exportieren</h3><p class="cm-hint">Format „' . e(GH_MAP_FORMAT) . '“ (docs/gamehub-maps-json.md). Erst prüfen, dann importieren – neue Marker landen in der Warteschlange, außer „Direkt freigeben“ ist gewählt.</p>'
            . gm_form('mio_check', ['map' => $id, 'back' => $self . '#mio'], ' class="cm-form"', true)
            . '<div class="cm-f2"><div><label class="field" for="mio-f">JSON-Datei (höchstens 2 MB)</label><input id="mio-f" type="file" name="file" accept=".json,application/json"></div>'
            . '<div><label class="field" for="mio-j">oder JSON einfügen</label><textarea id="mio-j" name="json" rows="3"></textarea></div></div><div class="cm-row"><button class="btn">Prüfen</button><a class="btn btn-sm" href="gamehub.php?mapexport=' . $id . '" download>Export dieser Karte</a></div></form>';
        if (is_array($pv) && (int)$pv['map'] === $id) {
            $pl = $pv['plan'];
            echo '<h4 style="margin-top:14px">Vorschau – Quelle <span data-no-i18n>„' . e($pl['source']) . '“</span></h4><p><span class="cm-chip on">' . (int)$pl['new'] . ' neu</span> <span class="cm-chip">' . (int)$pl['dup'] . ' doppelt</span> <span class="cm-chip bad">' . (int)$pl['rejected'] . ' abgelehnt</span>'
                . ($pl['cats_new'] ? ' <span class="cm-chip gold">Neue Kategorien: <span data-no-i18n>' . e(implode(', ', $pl['cats_new'])) . '</span></span>' : '') . '</p>';
            if ($pl['items']) { echo '<div class="cm-tblwrap"><table class="cm-tbl"><thead><tr><th scope="col">Zeile</th><th scope="col">Ergebnis</th><th scope="col">Grund</th></tr></thead><tbody>';
                foreach ($pl['items'] as $it) echo '<tr><td data-no-i18n>' . (int)$it['n'] . '</td><td>' . ($it['status'] === 'dup' ? 'doppelt' : 'abgelehnt') . '</td><td data-no-i18n>' . e($it['reason']) . '</td></tr>';
                echo '</tbody></table></div>'; }
            if ((int)$pl['new'] > 0) echo gm_form('mio_run', ['map' => $id, 'token' => $pv['token'], 'back' => $self . '#mio'], ' class="cm-form"') . '<label class="cm-check"><input type="checkbox" name="approve" value="1"><span>Direkt freigeben (sonst Warteschlange)</span></label><div class="cm-row"><button class="btn btn-gold">Importieren</button></div></form>';
        }
        $imps = gh_mio_list($id);
        if ($imps) { echo '<h4 style="margin-top:14px">Importe dieser Karte</h4><div class="cm-tblwrap"><table class="cm-tbl"><thead><tr><th scope="col">Nr.</th><th scope="col">Quelle</th><th scope="col">Von</th><th scope="col">Neu</th><th scope="col"></th></tr></thead><tbody>';
            foreach ($imps as $im) echo '<tr><td data-no-i18n>#' . (int)$im['id'] . '</td><td data-no-i18n>' . e($im['source']) . '</td><td data-no-i18n>' . e(gm_user_name((int)$im['uid'])) . ' · ' . e(date('d.m.Y', (int)$im['created'])) . '</td><td data-no-i18n>' . (int)$im['n_new'] . '</td><td>'
                . ($im['status'] === 'active' ? gm_form('mio_undo', ['id' => (int)$im['id'], 'map' => $id, 'back' => $self . '#mio'], ' data-confirm="Diesen Import komplett rückgängig machen?"') . '<button class="btn btn-sm btn-danger">Import rückgängig</button></form>' : '<span class="muted small">' . e($im['status'] === 'undone' ? 'rückgängig' : $im['status']) . '</span>') . '</td></tr>';
            echo '</tbody></table></div>'; }
        echo '<h3 style="margin-top:16px">Karte entfernen</h3><p class="cm-hint">Blendet die Karte aus (Marker und Fortschritt bleiben erhalten, die Karte ist nur nicht mehr öffentlich).</p>'
            . gm_form('map_remove', ['map' => $id, 'g' => gh_qid_label((int)$m['game'])], ' data-confirm="Diese Karte wirklich ausblenden?"') . '<button class="btn btn-sm btn-danger">Karte entfernen</button></form></section>';
    }
    echo '</div><script type="application/json" id="gh-map-data">' . gh_map_json($m, $cats, $markers, $found, $me) . '</script>';
    gh_foot();
    exit;
}
