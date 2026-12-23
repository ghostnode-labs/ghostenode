<?php
/**
 * 9.4 Statistik-Center für die Besitzerin (Admin → 📈 Statistik, Recht stats.view).
 *
 * Nur zusammengefasste Zahlen: keine Einzelpersonen, keine IP-Adressen, kein Tracking der Besucher.
 *  - Registrierte Konten im Zeitverlauf (users.created_at, nur Tageszähler)
 *  - Aktive Konten je Tag/Woche: Tagesstand aus user_sessions.last_seen und users.last_login, als reine Zahlen in
 *    stats_daily festgehalten (stc_snapshot, Aufgabe „stats“ und beim Öffnen der Seite) – nie eine Liste von Konten
 *  - Downloads je Version: nur aus den bereits zwischengespeicherten GitHub-Release-Daten (data/cache/releases_*.json,
 *    changelog_releases.json) – kein neuer Netzzugriff
 *  - Marktplatz (Pakete, Installationen), Rückmeldungen nach Status, Community/Clubs (ohne 18+), API-Schlüssel (Anzahl, Nutzung)
 *  - 18+: keine Einzelzahlen; nur EINE Gesamtzahl „Verified 18+“, und nur wer das Recht nsfw.view hat
 * Diagramme: eigenes SVG ohne Text (Beschriftung als HTML), jede Grafik mit Datentabelle; Export als CSV.
 * Läuft auf SQLite und MySQL: Gruppierung über SUBSTR, keine Datumsfunktionen der Datenbank.
 */
require_once __DIR__ . '/../core/auth.php';

const STC_SCHEMA = '1';
const STC_MAX_DAYS = 366;
const STC_STATUS_LABEL = ['new' => 'neu', 'checked' => 'geprüft', 'planned' => 'geplant', 'done' => 'erledigt', 'rejected' => 'abgelehnt'];

function stc_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('stats_schema', '0') === STC_SCHEMA && in_array('stats_daily', db_tables($db), true)) return;
    $db->exec('CREATE TABLE IF NOT EXISTS stats_daily (day TEXT PRIMARY KEY, users_total INTEGER NOT NULL DEFAULT 0, active_day INTEGER NOT NULL DEFAULT 0, active_week INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)');
    set_setting('stats_schema', STC_SCHEMA);
}

function stc_ok_day(string $d): bool { return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)); }

/** Zeitraum aus ?from/?to/?days → [von, bis] als Tage (YYYY-MM-DD), höchstens 366 Tage, Standard 30 Tage */
function stc_range(array $q, ?int $now = null): array {
    $now = $now ?? time();
    $today = date('Y-m-d', $now);
    $to = isset($q['to']) && stc_ok_day((string)$q['to']) ? min((string)$q['to'], $today) : $today;
    if (isset($q['from']) && stc_ok_day((string)$q['from'])) $from = (string)$q['from'];
    else { $days = in_array((int)($q['days'] ?? 30), [7, 30, 90, 365], true) ? (int)($q['days'] ?? 30) : 30; $from = date('Y-m-d', strtotime($to . ' -' . ($days - 1) . ' days')); }
    if ($from > $to) [$from, $to] = [$to, $from];
    $min = date('Y-m-d', strtotime($to . ' -' . (STC_MAX_DAYS - 1) . ' days'));
    if ($from < $min) $from = $min;
    return [$from, $to];
}
function stc_days(string $from, string $to): array {
    $out = [];
    for ($t = strtotime($from . ' 12:00:00'), $end = strtotime($to . ' 12:00:00'); $t <= $end && count($out) <= STC_MAX_DAYS; $t += 86400) $out[] = date('Y-m-d', $t);
    return $out;
}

function stc_q(PDO $db, string $sql, array $a = []): array { $st = $db->prepare($sql); $st->execute($a); $r = $st->fetchAll(PDO::FETCH_ASSOC); $st->closeCursor(); return $r; }
function stc_n(PDO $db, string $sql, array $a = []): int { $st = $db->prepare($sql); $st->execute($a); $v = $st->fetchColumn(); $st->closeCursor(); return (int)$v; }

/** Zahl der aktiven Konten seit $since (Y-m-d H:i:s): Sitzungen und letzter Login, jedes Konto nur einmal – es wird nur gezählt */
function stc_active_since(PDO $db, string $since): int {
    $ids = [];
    foreach (stc_q($db, 'SELECT DISTINCT user_id FROM user_sessions WHERE last_seen >= ?', [$since]) as $r) $ids[(int)$r['user_id']] = true;
    foreach (stc_q($db, 'SELECT id FROM users WHERE last_login IS NOT NULL AND last_login >= ?', [$since]) as $r) $ids[(int)$r['id']] = true;
    return count($ids);
}

/** Heutigen Tageszähler festhalten (nur Zahlen). Mehrfaches Aufrufen am selben Tag aktualisiert die Zeile; der Tageswert wächst nur. */
function stc_snapshot(?int $now = null): array {
    stc_schema();
    $now = $now ?? time();
    $db = site_db();
    $day = date('Y-m-d', $now);
    $row = [
        'users_total' => stc_n($db, 'SELECT COUNT(*) FROM users'),
        'active_day' => stc_active_since($db, $day . ' 00:00:00'),
        'active_week' => stc_active_since($db, date('Y-m-d', $now - 6 * 86400) . ' 00:00:00'),
    ];
    $old = stc_q($db, 'SELECT active_day, active_week FROM stats_daily WHERE day = ?', [$day])[0] ?? null;
    if ($old) { $row['active_day'] = max($row['active_day'], (int)$old['active_day']); $row['active_week'] = max($row['active_week'], (int)$old['active_week']); }
    $db->prepare('INSERT OR REPLACE INTO stats_daily (day, users_total, active_day, active_week, updated) VALUES (?, ?, ?, ?, ?)')->execute([$day, $row['users_total'], $row['active_day'], $row['active_week'], $now]);
    return ['day' => $day] + $row;
}

/** Aufgabe „stats“: Tageszähler festhalten, Zeilen älter als 2 Jahre löschen */
function stc_task(): string {
    $r = stc_snapshot();
    site_db()->prepare('DELETE FROM stats_daily WHERE day < ?')->execute([date('Y-m-d', time() - 730 * 86400)]);
    return 'Heute: ' . $r['active_day'] . ' aktiv, ' . $r['users_total'] . ' Konten';
}

// ---------- Abschnitte ----------
function stc_users(PDO $db, string $from, string $to): array {
    $before = stc_n($db, 'SELECT COUNT(*) FROM users WHERE created_at < ?', [$from . ' 00:00:00']);
    $by = [];
    foreach (stc_q($db, 'SELECT SUBSTR(created_at, 1, 10) AS d, COUNT(*) AS n FROM users WHERE created_at >= ? AND created_at <= ? GROUP BY SUBSTR(created_at, 1, 10)', [$from . ' 00:00:00', $to . ' 23:59:59']) as $r) $by[(string)$r['d']] = (int)$r['n'];
    $series = []; $cum = $before;
    foreach (stc_days($from, $to) as $d) { $n = $by[$d] ?? 0; $cum += $n; $series[] = ['day' => $d, 'new' => $n, 'total' => $cum]; }
    return ['total' => stc_n($db, 'SELECT COUNT(*) FROM users'), 'new' => array_sum($by), 'series' => $series];
}
function stc_active(PDO $db, string $from, string $to): array {
    stc_snapshot();
    $by = [];
    foreach (stc_q($db, 'SELECT day, active_day, active_week FROM stats_daily WHERE day >= ? AND day <= ?', [$from, $to]) as $r) $by[(string)$r['day']] = [(int)$r['active_day'], (int)$r['active_week']];
    $series = []; $have = 0;
    foreach (stc_days($from, $to) as $d) { $v = $by[$d] ?? null; if ($v) $have++; $series[] = ['day' => $d, 'day_n' => $v[0] ?? null, 'week_n' => $v[1] ?? null]; }
    $today = $by[date('Y-m-d')] ?? [0, 0];
    return ['today' => $today[0], 'week' => $today[1], 'series' => $series, 'days_with_data' => $have];
}
/** Downloads je Release – nur aus den vorhandenen Zwischenspeicher-Dateien (kein Netzzugriff) */
function stc_downloads(int $limit = 12): array {
    $out = [];
    $names = ['vrc' => 'VRC Nexus', 'd2' => 'D2 Nexus', 'bot' => 'Discord-Bot'];
    foreach ($names as $id => $name) {
        $f = data_path('cache/releases_' . $id . '.json');
        if ($id === 'vrc' && !is_file($f)) $f = data_path('cache/changelog_releases.json');
        $list = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        if (!is_array($list)) continue;
        $n = 0;
        foreach ($list as $r) {
            if (!is_array($r) || !isset($r['v']) || ++$n > $limit) continue;
            $sum = 0; foreach ((array)($r['assets'] ?? []) as $a) $sum += (int)($a['downloads'] ?? 0);
            $out[] = ['project' => $name, 'version' => (string)$r['v'], 'date' => substr((string)($r['date'] ?? ''), 0, 10), 'downloads' => $sum];
        }
    }
    return $out;
}
function stc_market(PDO $db, string $from, string $to): array {
    require_once __DIR__ . '/market2.php';
    mkt_schema();
    $by = [];
    foreach (stc_q($db, 'SELECT kind, status, COUNT(*) AS n, COALESCE(SUM(downloads), 0) AS d FROM mkt_packages GROUP BY kind, status') as $r) {
        $k = (string)$r['kind'];
        $by[$k] ??= ['kind' => $k, 'items' => 0, 'live' => 0, 'pending' => 0, 'installs' => 0];
        $by[$k]['items'] += (int)$r['n'];
        if ($r['status'] === 'approved' || $r['status'] === 'published') $by[$k]['live'] += (int)$r['n'];
        if ($r['status'] === 'pending') $by[$k]['pending'] += (int)$r['n'];
        $by[$k]['installs'] += (int)$r['d'];
    }
    foreach (stc_q($db, 'SELECT status, COUNT(*) AS n FROM mkt_assets GROUP BY status') as $r) {   // Assets sind Verweise: Einträge zählen, keine Installationen
        $by['asset'] ??= ['kind' => 'asset', 'items' => 0, 'live' => 0, 'pending' => 0, 'installs' => 0];
        $by['asset']['items'] += (int)$r['n'];
        if ($r['status'] === 'approved') $by['asset']['live'] += (int)$r['n'];
        if ($r['status'] === 'pending') $by['asset']['pending'] += (int)$r['n'];
    }
    $new = stc_n($db, 'SELECT COUNT(*) FROM mkt_packages WHERE created >= ? AND created <= ?', [strtotime($from . ' 00:00:00'), strtotime($to . ' 23:59:59')])
        + stc_n($db, 'SELECT COUNT(*) FROM mkt_assets WHERE created >= ? AND created <= ?', [strtotime($from . ' 00:00:00'), strtotime($to . ' 23:59:59')]);
    return ['kinds' => array_values($by), 'items' => array_sum(array_column($by, 'items')), 'installs' => array_sum(array_column($by, 'installs')), 'new' => $new];
}
function stc_feedback(PDO $db, string $from, string $to): array {
    require_once __DIR__ . '/feedback.php';
    fb_schema();
    $rows = [];
    foreach (stc_q($db, 'SELECT status, COUNT(*) AS n FROM feedback_items WHERE merged_into = 0 AND hold < 2 GROUP BY status') as $r) $rows[(string)$r['status']] = (int)$r['n'];
    $by = [];
    foreach (STC_STATUS_LABEL as $k => $l) $by[] = ['status' => $k, 'label' => $l, 'n' => $rows[$k] ?? 0];
    $new = stc_n($db, 'SELECT COUNT(*) FROM feedback_items WHERE merged_into = 0 AND hold < 2 AND created >= ? AND created <= ?', [strtotime($from . ' 00:00:00'), strtotime($to . ' 23:59:59')]);
    return ['by_status' => $by, 'total' => array_sum(array_column($by, 'n')), 'new' => $new];
}
function stc_community(string $from, string $to): array {
    require_once __DIR__ . '/nexusacct.php';
    require_once __DIR__ . '/clubs.php';
    $v = nx_db();
    $out = ['accounts' => stc_n($v, 'SELECT COUNT(*) FROM nexus_accounts'), 'posts' => 0, 'clubs' => 0, 'club_members' => 0, 'events' => 0];
    $t0 = strtotime($from . ' 00:00:00'); $t1 = strtotime($to . ' 23:59:59');
    $out['accounts_new'] = stc_n($v, 'SELECT COUNT(*) FROM nexus_accounts WHERE created >= ? AND created <= ?', [$t0, $t1]);
    $out['posts'] = stc_n($v, "SELECT COUNT(*) FROM comm_posts WHERE rating = 'sfw' AND status = 'visible'");
    $out['posts_new'] = stc_n($v, "SELECT COUNT(*) FROM comm_posts WHERE rating = 'sfw' AND status = 'visible' AND created >= ? AND created <= ?", [$t0, $t1]);
    cl_db();
    $adult = in_array('adult', db_columns($v, 'clubs'), true) ? ' AND adult = 0' : '';
    $out['clubs'] = stc_n($v, "SELECT COUNT(*) FROM clubs WHERE status = 'active'" . $adult);
    $out['club_members'] = stc_n($v, "SELECT COUNT(*) FROM club_members WHERE status = 'active' AND club_id IN (SELECT id FROM clubs WHERE status = 'active'" . $adult . ')');
    $out['events'] = stc_n($v, 'SELECT COUNT(*) FROM club_events WHERE status = \'active\' AND club_id IN (SELECT id FROM clubs WHERE status = \'active\'' . $adult . ') AND starts >= ? AND starts <= ?', [$t0, $t1]);
    return $out;
}
function stc_api(PDO $db, string $from, string $to): array {
    require_once __DIR__ . '/webapi.php';
    wa_schema();
    $t0 = strtotime($from . ' 00:00:00'); $t1 = strtotime($to . ' 23:59:59');
    return ['keys' => stc_n($db, 'SELECT COUNT(*) FROM api_keys'), 'used_in_range' => stc_n($db, 'SELECT COUNT(*) FROM api_keys WHERE last_used >= ? AND last_used <= ?', [$t0, $t1]),
        'never_used' => stc_n($db, 'SELECT COUNT(*) FROM api_keys WHERE uses = 0'), 'calls' => stc_n($db, 'SELECT COALESCE(SUM(uses), 0) FROM api_keys')];
}
/** EINE Gesamtzahl hinter dem 18+-Tor: bestätigte Konten (Verified 18+ über das eigene Profil oder manuell von der Besitzerin – dieselbe Regel wie nx_verified18). Nie als Verlauf, nie je Bereich. */
function stc_adult_total(): int {
    require_once __DIR__ . '/nexusacct.php';
    $t = time();
    return stc_n(nx_db(), "SELECT COUNT(*) FROM nexus_accounts WHERE age_until > ? AND banned = 0 AND (age_src = 'web' OR (age_src = 'manual' AND age_manual_until > ? AND age_manual_by <> ''))", [$t, $t]);
}

/** Alles für Seite und CSV. Jeder Abschnitt fällt einzeln aus, ohne die anderen zu stören. */
function stc_collect(string $from, string $to, bool $adultGate): array {
    stc_schema();
    $db = site_db();
    $out = ['from' => $from, 'to' => $to, 'errors' => []];
    $parts = [
        'users' => fn() => stc_users($db, $from, $to), 'active' => fn() => stc_active($db, $from, $to), 'downloads' => fn() => stc_downloads(),
        'market' => fn() => stc_market($db, $from, $to), 'feedback' => fn() => stc_feedback($db, $from, $to), 'community' => fn() => stc_community($from, $to), 'api' => fn() => stc_api($db, $from, $to),
    ];
    foreach ($parts as $k => $f) { try { $out[$k] = $f(); } catch (Throwable $e) { error_log('stats ' . $k . ': ' . $e->getMessage()); $out[$k] = null; $out['errors'][] = $k; } }
    $out['adult_total'] = null;
    if ($adultGate) { try { $out['adult_total'] = stc_adult_total(); } catch (Throwable $e) { $out['errors'][] = 'adult'; } }
    return $out;
}

// ---------- CSV ----------
function stc_csv_cell($v): string {
    $s = (string)$v;
    if ($s !== '' && strpos("=+-@\t\r", $s[0]) !== false && !is_numeric($s)) $s = "'" . $s;
    return '"' . str_replace('"', '""', $s) . '"';
}
function stc_csv(array $d): string {
    $rows = [['Bereich', 'Zeile', 'Wert 1', 'Wert 2', 'Wert 3']];
    $add = function (string $a, $b, $c = '', $e = '', $f = '') use (&$rows) { $rows[] = [$a, $b, $c, $e, $f]; };
    $add('Zeitraum', $d['from'] . ' bis ' . $d['to']);
    if ($d['users']) { $add('Konten', 'gesamt', $d['users']['total']); $add('Konten', 'neu im Zeitraum', $d['users']['new']); foreach ($d['users']['series'] as $r) $add('Konten je Tag (Tag; neu; gesamt)', $r['day'], $r['new'], $r['total']); }
    if ($d['active']) { $add('Aktiv', 'heute', $d['active']['today']); $add('Aktiv', '7 Tage', $d['active']['week']); foreach ($d['active']['series'] as $r) $add('Aktiv je Tag (Tag; Tag; 7 Tage)', $r['day'], $r['day_n'] ?? '', $r['week_n'] ?? ''); }
    if ($d['downloads']) foreach ($d['downloads'] as $r) $add('Downloads je Version (Projekt Version; Datum; Downloads)', $r['project'] . ' ' . $r['version'], $r['date'], $r['downloads']);
    if ($d['market']) { foreach ($d['market']['kinds'] as $r) $add('Marktplatz (Art; Einträge; freigegeben; Installationen)', $r['kind'], $r['items'], $r['live'], $r['installs']); $add('Marktplatz', 'neu im Zeitraum', $d['market']['new']); }
    if ($d['feedback']) { foreach ($d['feedback']['by_status'] as $r) $add('Rückmeldungen nach Status', $r['label'], $r['n']); $add('Rückmeldungen', 'neu im Zeitraum', $d['feedback']['new']); }
    if ($d['community']) foreach ($d['community'] as $k => $v) $add('Community', $k, $v);
    if ($d['api']) foreach ($d['api'] as $k => $v) $add('API-Schlüssel', $k, $v);
    if ($d['adult_total'] !== null) $add('18+ ***', 'Gesamtzahl', $d['adult_total']);
    return "\xEF\xBB\xBF" . implode("\r\n", array_map(fn($r) => implode(';', array_map('stc_csv_cell', $r)), $rows)) . "\r\n";
}

// ---------- Diagramme (eigenes SVG, ohne Text) ----------
/** Liniendiagramm als SVG: $vals = Liste von Zahlen oder null (Lücke). Beschriftung macht der Aufrufer in HTML. */
function stc_svg_line(array $vals, string $label, string $color = 'var(--accent-cyan)'): string {
    $w = 600; $h = 160; $pad = 8; $n = count($vals);
    $nums = array_filter($vals, fn($v) => $v !== null);
    $max = $nums ? max($nums) : 0; $max = max($max, 1);
    $x = fn(int $i) => $n > 1 ? $pad + ($w - 2 * $pad) * $i / ($n - 1) : $w / 2;
    $y = fn($v) => $h - $pad - ($h - 2 * $pad) * $v / $max;
    $segs = []; $cur = [];
    foreach ($vals as $i => $v) { if ($v === null) { if ($cur) $segs[] = $cur; $cur = []; continue; } $cur[] = [round($x($i), 1), round($y($v), 1)]; }
    if ($cur) $segs[] = $cur;
    $svg = '<svg class="st-svg" viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" role="img" aria-label="' . e($label) . '" focusable="false"><title>' . e($label) . '</title>'
        . '<line x1="' . $pad . '" y1="' . ($h - $pad) . '" x2="' . ($w - $pad) . '" y2="' . ($h - $pad) . '" stroke="var(--border-color)" stroke-width="1"/>';
    foreach ($segs as $s) {
        if (count($s) === 1) { $svg .= '<circle cx="' . $s[0][0] . '" cy="' . $s[0][1] . '" r="3" fill="' . $color . '"/>'; continue; }
        $pts = implode(' ', array_map(fn($p) => $p[0] . ',' . $p[1], $s));
        $svg .= '<polyline points="' . $pts . '" fill="none" stroke="' . $color . '" stroke-width="2.5" vector-effect="non-scaling-stroke" stroke-linejoin="round"/>';
    }
    return $svg . '</svg>';
}
/** Balken als HTML-Meter (scharf in jeder Größe, mit Text) */
function stc_bars(array $rows, string $caption): string {
    $max = max(1, ...array_map(fn($r) => (int)$r[1], $rows ?: [['', 0]]));
    $h = '<ul class="st-bars" aria-label="' . e($caption) . '">';
    foreach ($rows as [$label, $n]) $h .= '<li><span class="st-bl">' . e($label) . '</span><span class="st-bt" aria-hidden="true"><i style="width:' . round(100 * (int)$n / $max, 1) . '%"></i></span><b>' . number_format((int)$n, 0, ',', '.') . '</b></li>';
    return $h . '</ul>';
}
