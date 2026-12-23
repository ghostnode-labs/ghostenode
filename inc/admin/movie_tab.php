<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale – Karte „🎬 GhostMovie“ (P1a, ausgebaut in P1e): Stand der Datenquelle (TMDB), Zwischenspeicher, Bilder, Kalender-Läufe, Anime-Einstufung, Schalter, „Alles von TMDB löschen“. Sichtbar mit movie.manage;
 * jede Aktion prüft ihr Recht selbst (nie über „Ansicht als Rolle“) und steht im Protokoll. Der Schlüssel selbst wird nie angezeigt – nur „vorhanden: ja/nein“.
 * 18+: in P1 fest gesperrt – hier gibt es dafür keinen Schalter.
 */
require_once __DIR__ . '/../modules/ghostmovie_tmdb.php';
require_once __DIR__ . '/../modules/ghostmovie_cat.php';
require_once __DIR__ . '/../modules/ghostmovie_cal.php';

const MV_ADMIN_TABS = ['movie' => ['🎬', 'GhostMovie', ['movie.manage']]];
/** Aktion => nötiges Recht */
const MV_ADMIN_ACTIONS = ['mv_check' => 'movie.manage', 'mv_cache_clear' => 'movie.manage', 'mv_purge' => 'movie.manage', 'mv_settings' => 'movie.manage',
    'mv_img_clear' => 'movie.manage', 'mv_cal_req' => 'movie.manage', 'mv_class_set' => 'movie.manage', 'mv_wipe' => 'movie.manage'];

function admin_mv_post(string $act, array $in): string {
    if (!isset(MV_ADMIN_ACTIONS[$act])) throw new InvalidArgumentException('Unbekannte Aktion.');
    $need = MV_ADMIN_ACTIONS[$act];
    $u = current_user();
    if (!$u || !empty($u['preview']) || !can($need)) {
        audit('Aktion verweigert', 'Fehlendes Recht: ' . $need . ' für ' . $act, 'warn');
        throw new InvalidArgumentException('Dafür fehlt deiner Rolle das Recht „' . (PERMISSIONS[$need][0] ?? $need) . '“.');
    }
    switch ($act) {
        case 'mv_check':
            $r = mv_tmdb_check();
            set_setting('movie_last_check', json_encode(['at' => time(), 'ok' => $r['ok'], 'msg' => $r['msg']], JSON_UNESCAPED_UNICODE));
            audit('GhostMovie: Verbindung geprüft', $r['ok'] ? 'gültig' : $r['msg']);
            return 'Verbindung zu TMDB: ' . $r['msg'] . '.';
        case 'mv_cache_clear':
            $kind = (string)($in['kind'] ?? '');
            if ($kind !== '' && !preg_match('/^[a-z]{3,24}$/', $kind)) throw new InvalidArgumentException('Ungültige Art.');
            $n = mv_cache_clear($kind);
            audit('GhostMovie: Zwischenspeicher geleert', ($kind !== '' ? $kind : 'alles') . ', ' . $n . ' Einträge');
            return $n . ' Einträge gelöscht' . ($kind !== '' ? ' (Art „' . $kind . '“)' : '') . '.';
        case 'mv_purge':
            $n = mv_purge();
            audit('GhostMovie: Bereinigung', $n . ' Einträge');
            return 'Bereinigt: ' . $n . ' Einträge (älter als 150 Tage, alte Suchanfragen, abgelaufene Reste).';
        case 'mv_settings':
            $mode = (string)($in['img_mode'] ?? 'proxy');
            if (!in_array($mode, ['proxy', 'off'], true)) throw new InvalidArgumentException('Unbekannter Bilder-Modus.');
            $mb = (string)($in['img_max_mb'] ?? '2048');
            if (!preg_match('/^\d{2,5}$/', $mb) || (int)$mb < 50 || (int)$mb > 20000) throw new InvalidArgumentException('Bild-Speicher: 50 bis 20000 MB.');
            set_setting('movie_enabled', !empty($in['enabled']) ? '1' : '0');
            set_setting('movie_img_mode', $mode);
            set_setting('movie_img_max_mb', (string)(int)$mb);
            audit('GhostMovie: Einstellungen gespeichert', 'Seite ' . (mv_enabled() ? 'an' : 'aus') . ', Bilder: ' . $mode . ', Bild-Speicher höchstens ' . (int)$mb . ' MB');
            return 'Einstellungen gespeichert.';
        case 'mv_img_clear':
            $n = mv_img_clear();
            audit('GhostMovie: Bild-Speicher geleert', $n . ' Dateien');
            return $n . ' Bilder gelöscht.';
        case 'mv_cal_req':
            if (mv_conf_state(true) !== 'ok') throw new InvalidArgumentException('Es ist kein gültiger TMDB-Schlüssel eingetragen.');
            set_setting('movie_sync_req', (string)time());
            audit('GhostMovie: Kalender-Abgleich angefordert', '');
            return 'Angefordert – der Server gleicht den Kalender innerhalb weniger Minuten ab.';
        case 'mv_class_set':
            $mt = (string)($in['mtype'] ?? ''); $id = (string)($in['id'] ?? ''); $cls = (string)($in['cls'] ?? '');
            if (!in_array($mt, MV_MEDIA_TYPES, true) || !preg_match('/^[1-9]\d{0,9}$/', $id) || !in_array($cls, ['anime', 'none', 'auto'], true)) throw new InvalidArgumentException('Ungültige Angabe.');
            $db = mv_db();
            $db->prepare('DELETE FROM class_override WHERE mtype = ? AND tmdb_id = ?')->execute([$mt, (int)$id]);
            if ($cls !== 'auto') $db->prepare('INSERT INTO class_override (mtype, tmdb_id, cls, by_uid, created) VALUES (?, ?, ?, ?, ?)')->execute([$mt, (int)$id, $cls, (int)$u['id'], time()]);
            audit('GhostMovie: Einstufung geändert', $mt . ' #' . (int)$id . ' → ' . ($cls === 'auto' ? 'automatisch' : ($cls === 'anime' ? 'Anime' : 'kein Anime')));
            return 'Einstufung gespeichert (' . ($cls === 'auto' ? 'automatisch' : ($cls === 'anime' ? 'Anime' : 'kein Anime')) . ').';
        case 'mv_wipe':
            if (trim((string)($in['confirm'] ?? '')) !== 'LÖSCHEN') throw new InvalidArgumentException('Zur Bestätigung bitte LÖSCHEN eintippen.');
            $r = mv_wipe_tmdb();
            audit('GhostMovie: alle TMDB-Inhalte gelöscht', $r['cache'] . ' Zwischenspeicher, ' . $r['index'] . ' Index, ' . $r['kalender'] . ' Kalender, ' . $r['bilder'] . ' Bilder', 'warn');
            return 'Alle TMDB-Inhalte gelöscht (' . $r['cache'] . ' Zwischenspeicher-Einträge, ' . $r['index'] . ' Index-Einträge, ' . $r['kalender'] . ' Kalendertermine, ' . $r['bilder'] . ' Bilder). Merklisten bleiben.';
    }
    return '';
}

function mv_admin_form(string $act, array $hidden = [], string $attrs = ''): string {
    $h = '<form method="POST"' . $attrs . '><input type="hidden" name="tab" value="movie"><input type="hidden" name="action" value="' . e($act) . '">';
    foreach ($hidden as $k => $v) $h .= '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">';
    return $h;
}

function admin_mv_view(): void {
    if (!can('movie.manage')) return;
    $state = mv_conf_state(true);
    $c = mv_cache_stats(); $a = mv_api_stats_24h();
    $chk = json_decode(setting('movie_last_check', ''), true);
    $backoff = (int)setting('movie_backoff_until', '0');
    $age = $c['oldest'] > 0 ? (int)floor((time() - $c['oldest']) / 86400) : 0;
    $keyTxt = $state === 'ok' ? 'ja' : ($state === 'fehlt' ? 'nein' : 'vorhanden, aber unsicher');
    echo '<div class="kpis"><div class="kpi"><span class="k">Schlüssel vorhanden</span><span class="v"' . ($state === 'ok' ? '' : ' style="color:var(--accent-gold)"') . '>' . e($keyTxt) . '</span></div>'
        . '<div class="kpi"><span class="k">Zwischenspeicher</span><span class="v">' . (int)$c['entries'] . ' · ' . e(number_format($c['bytes'] / 1048576, 1, ',', '.')) . ' MB</span></div>'
        . '<div class="kpi"><span class="k">Abrufe 24 Std.</span><span class="v">' . (int)$a['req'] . ' (Fehler ' . (int)$a['err'] . ', 429: ' . (int)$a['r429'] . ')</span></div>'
        . '<div class="kpi"><span class="k">Bild-Speicher</span><span class="v">' . e(number_format(mv_img_size() / 1048576, 1, ',', '.')) . ' MB</span></div>'
        . '<div class="kpi"><span class="k">Älteste Daten</span><span class="v"' . ($age >= 120 ? ' style="color:var(--accent-gold)"' : '') . '>' . ($c['oldest'] > 0 ? $age . ' Tage' : '–') . '</span></div></div>';
    echo '<div class="grid2"><div class="panel"><div class="panel-title"><span>// ' . gn_img('konnektor', 22) . ' Datenquelle (TMDB)</span></div>'
        . '<p class="muted small" style="margin-top:0">Der Schlüssel liegt nur in <code>/etc/ghostnode/tmdb.env</code> (auf dem Server: <code>ghostnode movie zugang</code>) und wird hier nie angezeigt.'
        . ($state === 'unsicher' ? ' <b>Die Datei ist unsicher</b> (Rechte 0640 root:Webgruppe, kein Symlink, Format <code>TMDB_READ_TOKEN=\'…\'</code>) – der Schlüssel wird deshalb nicht benutzt.' : '') . '</p>'
        . '<p class="muted small">Letzte Prüfung: ' . (is_array($chk) ? e(date('d.m.Y H:i', (int)($chk['at'] ?? 0)) . ' · ' . (string)($chk['msg'] ?? '')) : 'noch keine')
        . ($backoff > time() ? '<br>TMDB hat um eine Pause gebeten (bis ' . e(date('H:i:s', $backoff)) . ') – bis dahin nur Zwischenspeicher.' : '') . '</p>'
        . mv_admin_form('mv_check') . '<button class="btn btn-gold"' . ($state === 'ok' ? '' : ' disabled') . '>Verbindung testen</button></form>'
        . '<p class="muted small">Auf dem Server: <code>ghostnode movie status</code>. TMDB-Daten werden höchstens 150 Tage gehalten (Bedingung: höchstens 6 Monate).</p></div>'
        . mv_admin_form('mv_settings', [], ' class="panel"') . '<div class="panel-title"><span>// ' . gn_img('einstellungen', 22) . ' Schalter</span></div>'
        . '<label class="small" style="display:flex;gap:8px;align-items:flex-start;margin:8px 0"><input type="checkbox" name="enabled" value="1"' . (mv_enabled() ? ' checked' : '') . '><span>GhostMovie ist eingeschaltet (aus = Seite zeigt nur einen Hinweis, keine neuen Abrufe)</span></label>'
        . '<label class="small" style="display:grid;gap:4px;margin:8px 0">Bilder (Plakate, Fotos)<select name="img_mode"><option value="proxy"' . (mv_img_mode() === 'proxy' ? ' selected' : '') . '>über unseren Server (Standard)</option>'
        . '<option value="off"' . (mv_img_mode() === 'off' ? ' selected' : '') . '>aus (nur Platzhalter)</option></select></label>'
        . '<label class="small" style="display:grid;gap:4px;margin:8px 0">Bild-Speicher höchstens (MB, 50 bis 20000)<input type="number" name="img_max_mb" min="50" max="20000" step="50" value="' . (int)max(50, min(20000, (int)setting('movie_img_max_mb', '2048'))) . '"></label>'
        . '<p class="muted small">Bilder „direkt von TMDB“ gibt es bewusst nicht: dabei würde die Adresse deiner Besucher an TMDB gehen. Ältestes zuerst gelöscht, nach höchstens 150 Tagen ohnehin.</p>'
        . '<p class="muted small"><b>18+:</b> gesperrt (feste Sperre, kein Schalter) – 18+-Titel werden nie abgerufen, gespeichert oder angezeigt.</p>'
        . '<button class="btn btn-gold" style="margin-top:8px">Speichern</button></form></div>';
    echo '<div class="panel"><div class="panel-title"><span>// ' . gn_img('speicher', 22) . ' Zwischenspeicher</span></div><table class="tbl"><tr><th>Art</th><th>Einträge</th><th>Größe</th><th>Ältester</th><th></th></tr>';
    foreach ($c['kinds'] as $r) {
        echo '<tr><td data-no-i18n>' . e((string)$r['kind']) . '</td><td>' . (int)$r['n'] . '</td><td>' . e(number_format(((int)$r['bytes']) / 1024, 0, ',', '.')) . ' KB</td><td>' . ((int)$r['oldest'] > 0 ? e(date('d.m.Y', (int)$r['oldest'])) : '–') . '</td>'
            . '<td>' . mv_admin_form('mv_cache_clear', ['kind' => (string)$r['kind']], ' style="display:inline"') . '<button class="btn btn-sm" aria-label="Art leeren: ' . e((string)$r['kind']) . '">Leeren</button></form></td></tr>';
    }
    if (!$c['kinds']) echo '<tr><td colspan="5" class="muted">Noch nichts zwischengespeichert.</td></tr>';
    echo '</table><div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">'
        . mv_admin_form('mv_purge') . '<button class="btn btn-sm">Bereinigung jetzt</button></form>'
        . mv_admin_form('mv_cache_clear', [], ' onsubmit="return confirm(\'Den ganzen Zwischenspeicher leeren?\')"') . '<button class="btn btn-sm">Alles leeren</button></form>'
        . mv_admin_form('mv_img_clear', [], ' onsubmit="return confirm(\'Den ganzen Bild-Speicher leeren?\')"') . '<button class="btn btn-sm">Bild-Speicher leeren</button></form></div></div>';
    // Kalender: Stand, Anforderung, letzte Läufe
    $nEv = 0; try { $nEv = (int)mv_db()->query('SELECT COUNT(*) FROM release_events')->fetchColumn(); } catch (Throwable $e) { $nEv = 0; }
    $lastCal = mv_cal_last_run(); $req = (int)setting('movie_sync_req', '0');
    echo '<div class="grid2"><div class="panel"><div class="panel-title"><span>// ' . gn_img('kalender', 22) . ' Kalender</span></div>'
        . '<p class="muted small" style="margin-top:0">' . $nEv . ' Termine gespeichert · letzter Abgleich: ' . ($lastCal > 0 ? e(date('d.m.Y H:i', $lastCal)) : 'noch keiner') . '</p>'
        . ($req > 0 ? '<p class="muted small">Abgleich angefordert (' . e(date('H:i', $req)) . ') – der Server startet ihn innerhalb weniger Minuten.</p>' : '')
        . '<ul class="muted small" style="margin:0 0 8px;padding-left:18px">';
    $calJobs = 0;
    foreach (mv_last_jobs(30) as $j) { if (strncmp((string)$j['kind'], 'cal-', 4) !== 0 || $calJobs >= 5) continue; $calJobs++; echo '<li>' . e(date('d.m. H:i', (int)$j['started']) . ' · ' . $j['kind'] . ' · ' . $j['status'] . ' · ' . (int)$j['n_items'] . ' Termine' . ($j['note'] !== '' ? ' · ' . $j['note'] : '')) . '</li>'; }
    if (!$calJobs) echo '<li>Noch keine Kalender-Läufe.</li>';
    echo '</ul>' . mv_admin_form('mv_cal_req') . '<button class="btn btn-sm"' . ($state === 'ok' && $req === 0 ? '' : ' disabled') . '>Kalender jetzt aktualisieren</button></form></div>';
    // Anime-Einstufung: Suche und Korrektur
    $q = isset($_GET['mvq']) && is_string($_GET['mvq']) ? mb_substr(trim($_GET['mvq']), 0, 80) : '';
    echo '<div class="panel"><div class="panel-title"><span>// ' . gn_img('m-anime', 22) . ' Anime-Einstufung</span></div>'
        . '<p class="muted small" style="margin-top:0">Automatisch: Genre „Animation“ und Originalsprache Japanisch. Hier kannst du einen Titel von Hand als Anime oder „kein Anime“ einstufen (steht im Protokoll). Gesucht wird in den schon geladenen Titeln – Name oder TMDB-Nummer.</p>'
        . '<form method="GET" class="mv-adm-search" style="display:flex;gap:8px;flex-wrap:wrap"><input type="hidden" name="tab" value="movie"><label class="small" style="display:grid;gap:4px">Titel oder Nummer<input type="search" name="mvq" value="' . e($q) . '" maxlength="80"></label><button class="btn btn-sm" style="align-self:end">Suchen</button></form>';
    if ($q !== '') {
        try {
            if (preg_match('/^\d{1,10}$/', $q)) { $st = mv_db()->prepare('SELECT m.mtype, m.tmdb_id, m.title, m.year, m.cls, m.cls_src, o.cls AS ov FROM media m LEFT JOIN class_override o ON o.mtype = m.mtype AND o.tmdb_id = m.tmdb_id WHERE m.tmdb_id = ? ORDER BY m.mtype LIMIT 20'); $st->execute([(int)$q]); }
            else { $st = mv_db()->prepare("SELECT m.mtype, m.tmdb_id, m.title, m.year, m.cls, m.cls_src, o.cls AS ov FROM media m LEFT JOIN class_override o ON o.mtype = m.mtype AND o.tmdb_id = m.tmdb_id WHERE m.title LIKE ? ESCAPE '!' ORDER BY m.popularity DESC LIMIT 20"); $st->execute(['%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q) . '%']); }
            $found = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { $found = []; }
        if (!$found) echo '<p class="muted small">Nichts gefunden (nur schon einmal geladene Titel stehen im Index).</p>';
        else {
            echo '<table class="tbl"><tr><th>Titel</th><th>Art</th><th>Einstufung</th><th></th></tr>';
            foreach ($found as $r) {
                $now = (string)$r['ov'] !== '' ? ((string)$r['ov'] === 'anime' ? 'Anime (von Hand)' : 'kein Anime (von Hand)') : ((string)$r['cls'] === 'anime' ? 'Anime (automatisch)' : 'kein Anime (automatisch)');
                echo '<tr><td>' . e((string)$r['title']) . ((int)$r['year'] > 0 ? ' (' . (int)$r['year'] . ')' : '') . ' <span class="muted" data-no-i18n>#' . (int)$r['tmdb_id'] . '</span></td><td>' . ($r['mtype'] === 'tv' ? 'Serie' : 'Film') . '</td><td>' . e($now) . '</td><td style="white-space:nowrap">';
                foreach (['anime' => 'Anime', 'none' => 'Kein Anime', 'auto' => 'Automatisch'] as $c => $l) {
                    echo mv_admin_form('mv_class_set', ['mtype' => (string)$r['mtype'], 'id' => (int)$r['tmdb_id'], 'cls' => $c], ' style="display:inline"') . '<button class="btn btn-sm" aria-label="' . e($l . ': ' . $r['title']) . '">' . e($l) . '</button></form> ';
                }
                echo '</td></tr>';
            }
            echo '</table>';
        }
    }
    echo '</div></div>';
    $jobs = mv_last_jobs(5);
    if ($jobs) {
        echo '<div class="panel"><div class="panel-title"><span>// ' . gn_img('countdown', 22) . ' Letzte Läufe</span></div><ul class="muted small" style="margin:0;padding-left:18px">';
        foreach ($jobs as $j) echo '<li>' . e(date('d.m. H:i', (int)$j['started']) . ' · ' . $j['kind'] . ' · ' . $j['status'] . ' · ' . (int)$j['n_items'] . ' Einträge' . ($j['note'] !== '' ? ' · ' . $j['note'] : '')) . '</li>';
        echo '</ul></div>';
    }
    echo '<div class="panel"><div class="panel-title"><span>// ' . gn_img('besen', 22) . ' Alle TMDB-Inhalte löschen</span></div>'
        . '<p class="muted small" style="margin-top:0">Entfernt Zwischenspeicher, Titel-Index, Anbieter, Kalender und Bilder – für den Fall, dass TMDB das verlangt oder die Nutzung endet. Merklisten, Fortschritt und manuelle Einstufungen bleiben. Die Seite füllt sich danach nur langsam wieder (aus, wenn du sie vorher ausschaltest).</p>'
        . mv_admin_form('mv_wipe') . '<label class="small" style="display:grid;gap:4px;max-width:320px">Zur Bestätigung LÖSCHEN eintippen<input type="text" name="confirm" autocomplete="off" required pattern="LÖSCHEN"></label>'
        . '<button class="btn btn-sm btn-danger" style="margin-top:8px">Alles von TMDB löschen</button></form></div>';
}
