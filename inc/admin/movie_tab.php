<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale – Karte „🎬 GhostMovie“ (Etappe P1a): Stand der Datenquelle (TMDB), Zwischenspeicher, Schalter. Sichtbar mit movie.manage;
 * jede Aktion prüft ihr Recht selbst (nie über „Ansicht als Rolle“) und steht im Protokoll. Der Schlüssel selbst wird nie angezeigt – nur „vorhanden: ja/nein“.
 * 18+: in P1 fest gesperrt – hier gibt es dafür keinen Schalter.
 */
require_once __DIR__ . '/../modules/ghostmovie_tmdb.php';

const MV_ADMIN_TABS = ['movie' => ['🎬', 'GhostMovie', ['movie.manage']]];
/** Aktion => nötiges Recht */
const MV_ADMIN_ACTIONS = ['mv_check' => 'movie.manage', 'mv_cache_clear' => 'movie.manage', 'mv_purge' => 'movie.manage', 'mv_settings' => 'movie.manage'];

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
            set_setting('movie_enabled', !empty($in['enabled']) ? '1' : '0');
            audit('GhostMovie: Einstellungen gespeichert', 'Seite ' . (mv_enabled() ? 'an' : 'aus'));
            return 'Einstellungen gespeichert.';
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
        . '<div class="kpi"><span class="k">Älteste Daten</span><span class="v"' . ($age >= 120 ? ' style="color:var(--accent-gold)"' : '') . '>' . ($c['oldest'] > 0 ? $age . ' Tage' : '–') . '</span></div></div>';
    echo '<div class="grid2"><div class="panel"><div class="panel-title"><span>// 🔌 Datenquelle (TMDB)</span></div>'
        . '<p class="muted small" style="margin-top:0">Der Schlüssel liegt nur in <code>/etc/ghostnode/tmdb.env</code> (auf dem Server: <code>ghostnode movie zugang</code>) und wird hier nie angezeigt.'
        . ($state === 'unsicher' ? ' <b>Die Datei ist unsicher</b> (Rechte 0640 root:Webgruppe, kein Symlink, Format <code>TMDB_READ_TOKEN=\'…\'</code>) – der Schlüssel wird deshalb nicht benutzt.' : '') . '</p>'
        . '<p class="muted small">Letzte Prüfung: ' . (is_array($chk) ? e(date('d.m.Y H:i', (int)($chk['at'] ?? 0)) . ' · ' . (string)($chk['msg'] ?? '')) : 'noch keine')
        . ($backoff > time() ? '<br>⏳ TMDB hat um eine Pause gebeten (bis ' . e(date('H:i:s', $backoff)) . ') – bis dahin nur Zwischenspeicher.' : '') . '</p>'
        . mv_admin_form('mv_check') . '<button class="btn btn-gold"' . ($state === 'ok' ? '' : ' disabled') . '>Verbindung testen</button></form>'
        . '<p class="muted small">Auf dem Server: <code>ghostnode movie status</code>. TMDB-Daten werden höchstens 150 Tage gehalten (Bedingung: höchstens 6 Monate).</p></div>'
        . mv_admin_form('mv_settings', [], ' class="panel"') . '<div class="panel-title"><span>// ⚙ Schalter</span></div>'
        . '<label class="small" style="display:flex;gap:8px;align-items:flex-start;margin:8px 0"><input type="checkbox" name="enabled" value="1"' . (mv_enabled() ? ' checked' : '') . '><span>GhostMovie ist eingeschaltet (aus = Seite zeigt nur einen Hinweis, keine neuen Abrufe)</span></label>'
        . '<p class="muted small"><b>18+:</b> gesperrt (feste Sperre, kein Schalter) – 18+-Titel werden nie abgerufen, gespeichert oder angezeigt.</p>'
        . '<button class="btn btn-gold" style="margin-top:8px">Speichern</button></form></div>';
    echo '<div class="panel"><div class="panel-title"><span>// 🗄 Zwischenspeicher</span></div><table class="tbl"><tr><th>Art</th><th>Einträge</th><th>Größe</th><th>Ältester</th><th></th></tr>';
    foreach ($c['kinds'] as $r) {
        echo '<tr><td data-no-i18n>' . e((string)$r['kind']) . '</td><td>' . (int)$r['n'] . '</td><td>' . e(number_format(((int)$r['bytes']) / 1024, 0, ',', '.')) . ' KB</td><td>' . ((int)$r['oldest'] > 0 ? e(date('d.m.Y', (int)$r['oldest'])) : '–') . '</td>'
            . '<td>' . mv_admin_form('mv_cache_clear', ['kind' => (string)$r['kind']], ' style="display:inline"') . '<button class="btn btn-sm" aria-label="Art leeren: ' . e((string)$r['kind']) . '">Leeren</button></form></td></tr>';
    }
    if (!$c['kinds']) echo '<tr><td colspan="5" class="muted">Noch nichts zwischengespeichert.</td></tr>';
    echo '</table><div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px">'
        . mv_admin_form('mv_purge') . '<button class="btn btn-sm">Bereinigung jetzt</button></form>'
        . mv_admin_form('mv_cache_clear', [], ' onsubmit="return confirm(\'Den ganzen Zwischenspeicher leeren?\')"') . '<button class="btn btn-sm">Alles leeren</button></form></div></div>';
    $jobs = mv_last_jobs(5);
    if ($jobs) {
        echo '<div class="panel"><div class="panel-title"><span>// 🕒 Letzte Läufe</span></div><ul class="muted small" style="margin:0;padding-left:18px">';
        foreach ($jobs as $j) echo '<li>' . e(date('d.m. H:i', (int)$j['started']) . ' · ' . $j['kind'] . ' · ' . $j['status'] . ' · ' . (int)$j['n_items'] . ' Einträge' . ($j['note'] !== '' ? ' · ' . $j['note'] : '')) . '</li>';
        echo '</ul></div>';
    }
}
