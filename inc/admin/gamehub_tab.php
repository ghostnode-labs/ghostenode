<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale – Bereich „🎮 GhostGames“: Stand der Spiele-Datenbank (Wikidata), „Import starten“, News-Feeds, Schalter (Steam-Titelbilder, Gratis-Spiele),
 * Prüf-Warteschlange für Cheats & Codes. Sichtbar mit gamehub.moderate oder system.manage; jede Karte und jede Aktion prüft ihr eigenes Recht.
 * Der Import selbst läuft auf dem Server (ghostnode gamehub …, Cron) – hier wird er nur angefordert (der Server startet ihn innerhalb von 5 Minuten).
 */
require_once __DIR__ . '/../modules/gamehub_data.php';
require_once __DIR__ . '/../modules/gamehub_maps.php';   // Phase 2: Karten/Marker (Prüf-Zahlen)

const GH_ADMIN_TABS = ['gamehub' => ['🎮', 'GhostGames', ['gamehub.moderate', 'system.manage']]];
/** Aktion => nötiges Recht */
const GH_ADMIN_ACTIONS = ['gh_settings' => 'system.manage', 'gh_feeds' => 'system.manage', 'gh_import' => 'system.manage'];

function admin_gh_post(string $act, array $in): string {
    if (!isset(GH_ADMIN_ACTIONS[$act])) throw new InvalidArgumentException('Unbekannte Aktion.');
    $need = GH_ADMIN_ACTIONS[$act];
    $u = current_user();
    if (!$u || !empty($u['preview']) || !can($need)) {
        audit('Aktion verweigert', 'Fehlendes Recht: ' . $need . ' für ' . $act, 'warn');
        throw new InvalidArgumentException('Dafür fehlt deiner Rolle das Recht „' . (PERMISSIONS[$need][0] ?? $need) . '“.');
    }
    switch ($act) {
        case 'gh_settings':
            set_setting('gh_steam_covers', !empty($in['covers']) ? '1' : '0');
            set_setting('gh_gog_covers', !empty($in['gog_covers']) ? '1' : '0');
            set_setting('gh_commons_covers', !empty($in['commons_covers']) ? '1' : '0');
            set_setting('gh_giveaways', !empty($in['giveaways']) ? '1' : '0');
            audit('GhostGames: Einstellungen gespeichert', 'Steam-Titelbilder ' . (gh_covers_on() ? 'an' : 'aus') . ', GOG-Titelbilder ' . (gh_gog_covers_on() ? 'an' : 'aus') . ', Wikimedia-Commons-Bilder ' . (gh_commons_covers_on() ? 'an' : 'aus') . ', Gratis-Spiele ' . (gh_giveaways_on() ? 'an' : 'aus'));
            return 'Einstellungen gespeichert.';
        case 'gh_feeds':
            $rows = [];
            foreach ((array)($in['feed_name'] ?? []) as $i => $name) {
                $rows[] = ['name' => (string)$name, 'url' => (string)($in['feed_url'][$i] ?? ''), 'lang' => (string)($in['feed_lang'][$i] ?? 'de'), 'enabled' => !empty($in['feed_on'][$i])];
            }
            try { $l = gh_feeds_save($rows); } catch (GhRule $e) { throw new InvalidArgumentException($e->getMessage()); }
            audit('GhostGames: News-Feeds gespeichert', count($l) . ' Feeds');
            return count($l) . ' Feeds gespeichert.';
        case 'gh_import':
            try { gh_import_request($u); } catch (GhRule $e) { throw new InvalidArgumentException($e->getMessage()); }
            return 'Import angefordert – der Server startet ihn innerhalb von 5 Minuten (Stand: unten oder „ghostnode gamehub status“).';
    }
    return '';
}

function gh_admin_form(string $act, array $hidden = [], string $attrs = ''): string {
    $h = '<form method="POST"' . $attrs . '><input type="hidden" name="tab" value="gamehub"><input type="hidden" name="action" value="' . e($act) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">';
    return $h;
}

function admin_gh_view(): void {
    $s = gh_import_status();
    $st = $s['stats'];
    $mod = can('gamehub.moderate'); $sys = can('system.manage');
    echo '<div class="kpis"><div class="kpi"><span class="k">Spiele</span><span class="v">' . number_format($st['games'], 0, ',', '.') . '</span></div>'
        . '<div class="kpi"><span class="k">News</span><span class="v">' . (int)$st['news'] . '</span></div>'
        . '<div class="kpi"><span class="k">Cheats freigegeben</span><span class="v">' . (int)$st['cheats'] . '</span></div>'
        . '<div class="kpi"><span class="k">In Prüfung</span><span class="v"' . ($st['pending'] ? ' style="color:var(--accent-gold)"' : '') . '>' . (int)$st['pending'] . '</span></div></div>';
    if ($mod) echo '<div class="panel"><div class="panel-title"><span>// ' . gn_img('suche', 22) . ' Prüf-Warteschlange</span><a class="btn btn-sm" href="gamehub.php#pruefung">Beiträge prüfen</a></div>'
        . '<p class="muted small">' . ($st['pending'] ? (int)$st['pending'] . ' Beitrag/Beiträge warten auf Freigabe oder Ablehnung. Geprüft wird auf der Seite „GhostGames“ – jede Entscheidung steht im Protokoll.' : 'Nichts zu prüfen.')
        . ' Regeln: nur Einzelspieler/Offline, nur Text, keine Links, Downloads oder Online-Cheats. Ab ' . GH_REPORT_LIMIT . ' Meldungen geht ein freigegebener Beitrag automatisch zurück in die Warteschlange.</p></div>';
    if ($mod) {
        $qm = gh_marker_queue_by_map();
        echo '<div class="kpis"><div class="kpi"><span class="k">Karten</span><span class="v">' . (int)$st['maps'] . '</span></div><div class="kpi"><span class="k">Marker</span><span class="v">' . (int)$st['markers'] . '</span></div>'
            . '<div class="kpi"><span class="k">Karten in Prüfung</span><span class="v"' . ($st['maps_pending'] ? ' style="color:var(--accent-gold)"' : '') . '>' . (int)$st['maps_pending'] . '</span></div>'
            . '<div class="kpi"><span class="k">Marker in Prüfung</span><span class="v"' . ($st['markers_pending'] ? ' style="color:var(--accent-gold)"' : '') . '>' . (int)$st['markers_pending'] . '</span></div></div>'
            . '<div class="panel"><div class="panel-title"><span>// ' . gn_img('roadmap', 22) . ' Karten &amp; Marker (interaktive Spielkarten)</span><a class="btn btn-sm" href="gamehub.php#pruefung">Karten prüfen</a></div>'
            . '<p class="muted small">Karten-Bilder und Marker kommen von der Community und werden hier wie die Cheats geprüft: Kartenvorschläge auf der Seite „GhostGames“ (Karte „Zur Prüfung“), wartende Marker je Karte (Bereich „Moderation dieser Karte“). '
            . 'Pflicht bei jedem Bild: Quelle/Lizenz-Hinweis und die Bestätigung „Ich darf dieses Bild verwenden“. Es liegen keine Spiel-Dateien im Repository; Bilder liegen unter <code>data/uploads/gamehub/maps/</code> (wird im täglichen Backup mitgesichert). '
            . 'Import/Export der Marker: Format <code>' . e(GH_MAP_FORMAT) . '</code> (docs/gamehub-maps-json.md), Import nur mit dem Recht „GhostGames moderieren“, jede Aktion steht im Protokoll.</p>';
        if ($qm) { echo '<ul class="muted small" style="margin:0;padding-left:18px;display:grid;gap:2px">'; foreach ($qm as $r) echo '<li><a href="gamehub.php?map=' . (int)$r['id'] . '#moderation">' . e((string)$r['game_title'] . ' – ' . $r['name']) . '</a>: ' . (int)$r['n'] . ' Marker warten</li>'; echo '</ul>'; }
        echo '</div>';
    }
    if (!$sys) return;
    $l = $s['last']; $ok = $s['last_ok'];
    echo '<div class="grid2"><div class="panel"><div class="panel-title"><span>// ' . gn_img('speicher', 22) . ' Spiele-Datenbank (Wikidata, CC0)</span></div>'
        . '<p class="muted small" style="margin-top:0">Letzter Lauf: ' . ($l ? e(date('d.m.Y H:i', (int)$l['started']) . ' · ' . $l['status'] . ' · ' . $l['n_games'] . ' Spiele · ' . $l['note']) : 'noch keiner') . '<br>'
        . 'Letzter erfolgreicher Import: ' . ($ok ? e(date('d.m.Y H:i', (int)$ok['finished'])) : 'noch keiner') . ' · entfernt markiert: ' . (int)$st['deleted'] . '</p>'
        . (setting('gh_import_req', '') !== '' ? '<p class="muted small">Import angefordert (' . e(date('H:i', (int)setting('gh_import_req'))) . ') – der Server startet ihn gleich.</p>' : '')
        . gh_admin_form('gh_import') . '<button class="btn btn-gold"' . ($l && $l['status'] === 'running' ? ' disabled' : '') . '>Import starten</button></form>'
        . '<p class="muted small">Der Server holt die Daten selbst (nie die Besucher): wöchentlicher Voll-Import, danach nur neue und geänderte Spiele. Auf dem Server: <code>ghostnode gamehub status|import|news</code>.</p></div>';
    echo gh_admin_form('gh_settings', [], ' class="panel"') . '<div class="panel-title"><span>// ' . gn_img('einstellungen', 22) . ' Schalter</span></div>'
        . '<label class="small" style="display:flex;gap:8px;align-items:flex-start;margin:8px 0"><input type="checkbox" name="covers" value="1"' . (gh_covers_on() ? ' checked' : '') . '><span>Steam-Titelbilder zeigen – der <b>Server</b> holt jedes Bild einmal bei Valve (US-Anbieter, CLOUD Act) und liefert es selbst aus; Besucher kontaktieren Steam nie. Standard: aus (eigene Platzhalter-Grafik).</span></label>'
        . '<label class="small" style="display:flex;gap:8px;align-items:flex-start;margin:8px 0"><input type="checkbox" name="gog_covers" value="1"' . (gh_gog_covers_on() ? ' checked' : '') . '><span>GOG-Titelbilder zeigen – der <b>Server</b> holt jedes Bild einmal bei GOG (CD PROJEKT, Polen – EU) und liefert es selbst aus; Besucher kontaktieren GOG nie. Nur für Spiele mit GOG-Kennung. Standard: aus.</span></label>'
        . '<label class="small" style="display:flex;gap:8px;align-items:flex-start;margin:8px 0"><input type="checkbox" name="commons_covers" value="1"' . (gh_commons_covers_on() ? ' checked' : '') . '><span>Freie Bilder von Wikimedia Commons zeigen (Wikidata-Bild bzw. -Logo) – der <b>Server</b> holt jedes Bild einmal bei der Wikimedia-Stiftung (US-Stiftung, CLOUD Act) und liefert es selbst aus; Besucher kontaktieren Wikimedia nie. Unter dem Bild steht „Bild: Wikimedia Commons“ mit Link zur Datei. Standard: aus.</span></label>'
        . '<p class="muted small">Reihenfolge: hochgeladenes Bild der Moderation (Seite des Spiels → „Titelbild verwalten“) → GOG → Steam → Wikimedia Commons → Platzhalter. Neue Abrufe: höchstens 40 je Stunde.</p>'
        . '<label class="small" style="display:flex;gap:8px;align-items:flex-start;margin:8px 0"><input type="checkbox" name="giveaways" value="1"' . (gh_giveaways_on() ? ' checked' : '') . '><span>Gratis-Spiele von GamerPower anzeigen (Server ruft höchstens stündlich ab, Quelle wird genannt).</span></label>'
        . '<button class="btn btn-gold" style="margin-top:8px">Speichern</button></form></div>';
    // Feeds
    $fs = json_decode(setting('gh_feed_state', ''), true) ?: [];
    $feeds = gh_feeds_all();
    for ($k = 0; $k < 2 && count($feeds) < GH_FEEDS_MAX; $k++) $feeds[] = ['key' => '', 'name' => '', 'url' => '', 'lang' => 'de', 'enabled' => true];   // zwei leere Zeilen zum Ergänzen
    echo gh_admin_form('gh_feeds', [], ' class="panel"') . '<div class="panel-title"><span>// ' . gn_img('newsletter', 22) . ' News-Feeds (nur Titel, Kurztext, Link, Datum)</span></div><table class="tbl"><tr><th>An</th><th>Name</th><th>Feed-Adresse (https)</th><th>Sprache</th><th>Stand</th></tr>';
    foreach ($feeds as $i => $f) {
        $x = $fs[$f['key']] ?? null;
        echo '<tr><td><input type="checkbox" name="feed_on[' . $i . ']" value="1"' . ($f['enabled'] ? ' checked' : '') . ' aria-label="Feed an"></td>'
            . '<td><input name="feed_name[' . $i . ']" maxlength="40" value="' . e($f['name']) . '" aria-label="Name"></td>'
            . '<td><input name="feed_url[' . $i . ']" maxlength="400" value="' . e($f['url']) . '" aria-label="Feed-Adresse" placeholder="https://…"></td>'
            . '<td><select name="feed_lang[' . $i . ']" aria-label="Sprache">';
        foreach (['de' => 'Deutsch', 'en' => 'Englisch', 'fr' => 'Französisch', 'ja' => 'Japanisch'] as $k => $n) echo '<option value="' . $k . '"' . ($f['lang'] === $k ? ' selected' : '') . '>' . e($n) . '</option>';
        echo '</select></td><td class="small">' . ($x ? ($x['ok'] ? e(date('d.m. H:i', (int)$x['at'])) : '<span style="color:var(--accent-red)">' . gn_ui('kreuz') . ' ' . e((string)$x['error']) . '</span>') : '–') . '</td></tr>';
    }
    echo '</table><p class="muted small">Höchstens ' . GH_FEEDS_MAX . ' Feeds; leere Zeilen werden ignoriert. Vorgaben: GameStar, PC Games, GamingOnLinux (GameStar antwortete beim Test aus der Entwicklungsumgebung mit einer Sperrseite – bei Fehler hier den Stand prüfen). '
        . 'Übernommen werden nur Überschrift, ein Kurztext (höchstens 300 Zeichen), Link und Datum – nie der Volltext. Abruf stündlich durch den Server.</p><button class="btn btn-gold">Feeds speichern</button></form>';
    echo '<div class="panel"><div class="panel-title"><span>// ' . gn_img('m-quellen', 22) . ' Kurzhilfe</span></div><ul class="muted small" style="margin:0;padding-left:18px;display:grid;gap:4px">'
        . '<li><b>Spieldaten</b> kommen von Wikidata (CC0) – der Server lädt sie selbst; nichts davon wird im Browser der Besucher abgerufen. Angabe „Spieldaten: Wikidata (CC0)“ steht auf der Seite.</li>'
        . '<li><b>Cheats &amp; Codes</b>: nur Einzelspieler/Offline-Texte, jede Einreichung wird geprüft (Recht „GhostGames moderieren“). Links, Downloads, Trainer, Online-Cheats werden schon beim Einreichen abgelehnt.</li>'
        . '<li><b>Panik/Wartung</b>: bei Not-Aus oder Wartungsmodus sind Einreichen, Bewerten und Melden gesperrt; Lesen bleibt möglich.</li>'
        . '<li><b>Kein 18+</b>: der GhostGames kennt kein 18+-Tor und liest nichts aus den NSFW-Modulen.</li>'
        . '<li><b>Merkliste</b>: je Konto höchstens ' . GH_WATCH_MAX . ' Spiele; sie liegt nur in der Spiele-Datenbank dieser Webseite.</li></ul></div>';
}
