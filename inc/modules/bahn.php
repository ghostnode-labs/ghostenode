<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostPlaner – Bahn/ÖPNV (bahn.php): Haltestellen, Verbindungen, Abfahrtstafel, einzelne Fahrt neu laden, neutrale „Reise“ und ICS.
 *
 * Zwei Quellen (feste Liste, bahn_quelle()): „transitous“ oder „eigen“ (eigener MOTIS-Server, z. B. mit gtfs.de-Daten; Adresse nur aus
 * der Server-Umgebung GN_BAHN_URL bzw. der Einstellung eines RootAdmins, nur https oder 127.0.0.1, mit eigenem Quellen-/Lizenzhinweis).
 * Ausgeliefert AUS – erst nach Zusage von Transitous einschalten.
 *
 * Quelle: Transitous (https://transitous.org, Nutzungsregeln https://transitous.org/api/, gelesen 2026-12-25) mit der MOTIS-2-API
 * (motis-project/motis, openapi.yaml, MIT; Server meldete v2.11.4). Nur Schnittstellenform gelesen, kein Code übernommen.
 * Regeln von Transitous, die hier gelten: nur nicht kommerziell und quelloffen, User-Agent mit Name, Version und Kontakt-Adresse (Webseite,
 * nie E-Mail), sichtbarer Link auf https://transitous.org/sources/ und OpenStreetMap-Nennung, sparsam (mehr als 720 /plan-Abrufe in
 * 24 Stunden gelten dort als hoher Verbrauch – unsere Grenzen liegen deutlich darunter).
 *
 * Abrufe nur vom Server über net_fetch() an den festen Host der gewählten Quelle (keine Weiterleitungen, Zeit- und Größengrenze). Es geht
 * nie mit, wer sucht. Zwischenspeicher (bahn_cache) und Zähler (bahn_rate) sind getrennt: der Speicher kennt keine Person (Schlüssel =
 * Prüfsumme der Anfrage), die Zähler kennen keine Strecke und statt der Konto-Nummer nur eine Prüfsumme mit einem Tagesschlüssel aus
 * data/cache (kommt in keine Sicherung) – so bleibt auch in Datenbank-Sicherungen kein Bezug. Formulare der Seite schicken per POST,
 * damit Strecken nicht in Zugriffsprotokollen stehen.
 *
 * Übergabe an den Planer: die „Reise“ (bahn_reise()), Format "ghostnode.reise", Fassung BAHN_REISE_VERSION – beschrieben in
 * docs/reise-format.md. Preise gibt es in der Quelle nicht.
 *
 * Test-Haken: $GLOBALS['__net_http'], $GLOBALS['__net_resolve'] (inc/core/netguard.php), $GLOBALS['__bahn_now'].
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/../core/netguard.php';
require_once __DIR__ . '/calendar_ics.php';

const BAHN_HOST = 'api.transitous.org';
const BAHN_VERSION = '1.0';
const BAHN_SOURCES_URL = 'https://transitous.org/sources/';
const BAHN_OSM_URL = 'https://www.openstreetmap.org/copyright';
const BAHN_REISE_VERSION = 1;
const BAHN_TZ = 'Europe/Berlin';
const BAHN_MAX_BYTES = 3145728;
/** Sekunden je Abruf (mit Namensauflösung) und für alle Abrufe eines Seitenaufrufs zusammen */
const BAHN_TIMEOUT = 8;
const BAHN_BUDGET = 12;
/** höchstens so viele Abrufe gleichzeitig */
const BAHN_PARALLEL = 3;
/** Sekunden im Zwischenspeicher je Art */
const BAHN_TTL = ['halte' => 604800, 'plan' => 120, 'tafel' => 60, 'fahrt' => 45];
/**
 * Echte Abrufe (nicht aus dem Zwischenspeicher): je Konto bzw. für alle zusammen, je Minute und Tag; „plan“ = Verbindungssuche, „vor“ =
 * eigener kleiner Topf der Vorschläge beim Tippen. Die Konto-Grenzen gelten nicht für RootAdmin/Besitzerin, die gemeinsamen schon.
 */
const BAHN_LIMITS = [
    'u_min' => 15, 'u_day' => 200, 'u_plan_day' => 60,
    'all_min' => 30, 'all_day' => 1500, 'all_plan_min' => 8, 'all_plan_day' => 300,
    'vor_u_min' => 10, 'vor_u_day' => 120, 'vor_all_min' => 15, 'vor_all_day' => 500,
];
const BAHN_SPERRE_MAX = 3600;
/** Pause, wenn die Quelle uns abweist (401/403) */
const BAHN_SPERRE_ABGEWIESEN = 86400;

/** Verkehrsmittel der Quelle → Anzeigename; FERN/NAH = Filter der Suche */
const BAHN_MODI = [
    'HIGHSPEED_RAIL' => 'Hochgeschwindigkeitszug', 'LONG_DISTANCE' => 'Fernzug', 'NIGHT_RAIL' => 'Nachtzug', 'COACH' => 'Fernbus',
    'REGIONAL_FAST_RAIL' => 'Regionalexpress', 'REGIONAL_RAIL' => 'Regionalzug', 'RAIL' => 'Zug', 'SUBURBAN' => 'S-Bahn', 'METRO' => 'S-Bahn',
    'SUBWAY' => 'U-Bahn', 'TRAM' => 'Straßenbahn', 'BUS' => 'Bus', 'FERRY' => 'Fähre', 'AIRPLANE' => 'Flug', 'FUNICULAR' => 'Standseilbahn',
    'AERIAL_LIFT' => 'Seilbahn', 'AREAL_LIFT' => 'Seilbahn', 'CABLE_CAR' => 'Kabelbahn', 'OTHER' => 'Sonstiges', 'WALK' => 'Fußweg',
];
const BAHN_FERN = ['HIGHSPEED_RAIL', 'LONG_DISTANCE', 'NIGHT_RAIL', 'COACH'];
const BAHN_NAH = ['REGIONAL_FAST_RAIL', 'REGIONAL_RAIL', 'SUBURBAN', 'SUBWAY', 'TRAM', 'BUS', 'FERRY', 'FUNICULAR', 'AERIAL_LIFT', 'CABLE_CAR', 'OTHER'];

class BahnError extends RuntimeException {}

// ---------------------------------------------------------------- Grundlagen

function bahn_now(): int { return (int)($GLOBALS['__bahn_now'] ?? time()); }
function bahn_enabled(): bool { return setting('bahn_on', '0') === '1'; }
/** darf suchen: eigenes Konto mit planer.use – nie Gäste, nie „Ansicht als Rolle“ */
function bahn_may(?array $u): bool {
    return $u && !empty($u['id']) && empty($u['preview']) && in_array('planer.use', (array)($u['permissions'] ?? []), true);
}

/** Adresse der eigenen Webseite für den User-Agent: Einstellung site_url → GN_SITE_URL → aus der Anfrage (nur öffentlicher Name) → '' */
function bahn_site_url(): string {
    $rx = '~^https?://(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}(?::\d{2,5})?(?:/[a-z0-9._\-/]*)?$~iD';
    foreach ([(string)setting('site_url', ''), (string)getenv('GN_SITE_URL')] as $s) if (preg_match($rx, trim($s))) return rtrim(trim($s), '/');
    $h = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    return $h !== '' && preg_match($rx, 'https://' . $h) && !preg_match('/\.(local|internal|lan|home|test|invalid)(:|$)/', $h) ? 'https://' . $h : '';
}
function bahn_agent(): string {
    $url = bahn_site_url();
    if ($url === '') throw new BahnError('Die Adresse der Webseite ist nicht eingestellt. Ohne sie fragen wir die Quelle nicht ab – bitte sag dem Team Bescheid.');
    return 'GhostPlaner-Bahn/' . BAHN_VERSION . ' (+' . $url . ')';
}

/** RootAdmin oder Besitzerin (Konto-Grenzen und eigene Server-Adresse) – nie in „Ansicht als Rolle“ */
function bahn_ist_root(?array $u): bool {
    return $u && !empty($u['id']) && empty($u['preview']) && (roles_is_superuser($u) || (int)$u['id'] === auth_owner_id());
}

// ---------------------------------------------------------------- Quelle

/** Angaben zum eigenen Server: Server-Umgebung geht vor Einstellung */
function bahn_eigen(): array {
    $v = [];
    foreach (['url' => 'GN_BAHN_URL', 'hinweis' => 'GN_BAHN_HINWEIS', 'hinweis_url' => 'GN_BAHN_HINWEIS_URL'] as $k => $env) {
        $e = trim((string)getenv($env));
        $v[$k] = $e !== '' ? $e : trim((string)setting('bahn_' . $k, ''));
        $v['env_' . $k] = $e !== '';
    }
    $v['hinweis'] = bahn_str($v['hinweis'], 300);
    $v['hinweis_url'] = bahn_url($v['hinweis_url']);
    return $v;
}
/** eigene Adresse prüfen: https://name.tld[:port][/pfad] oder http(s)://127.0.0.1:port[/pfad] → [base, host, port, lokal] oder null */
function bahn_basis(string $s): ?array {
    $s = rtrim($s, '/');
    $pfad = '(?:/[a-z0-9_\-]+(?:\.[a-z0-9_\-]+)*)*';
    if (preg_match('~^https?://127\.0\.0\.1:([1-9]\d{0,4})' . $pfad . '$~iD', $s, $m))
        return (int)$m[1] <= 65535 ? ['base' => $s, 'host' => '127.0.0.1', 'port' => (int)$m[1], 'lokal' => true] : null;
    if (preg_match('~^https://((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24})(?::([1-9]\d{0,4}))?' . $pfad . '$~iD', $s, $m))
        return (int)($m[2] ?? 443) <= 65535 ? ['base' => $s, 'host' => strtolower($m[1]), 'port' => (int)($m[2] ?? 443), 'lokal' => false] : null;
    return null;
}
/** die gewählte Quelle: id, name, base/host/port/lokal, nennung + nennung_url (Quellen-/Lizenzhinweis), bereit */
function bahn_quelle(): array {
    if (setting('bahn_quelle', 'transitous') !== 'eigen')
        return ['id' => 'transitous', 'name' => 'Transitous', 'base' => 'https://' . BAHN_HOST, 'host' => BAHN_HOST, 'port' => 443, 'lokal' => false,
            'nennung' => 'Transitous und seine Datenquellen', 'nennung_url' => BAHN_SOURCES_URL, 'bereit' => true];
    $e = bahn_eigen();
    $b = bahn_basis($e['url']);
    return ($b ?? ['base' => '', 'host' => '', 'port' => 0, 'lokal' => false])
        + ['id' => 'eigen', 'name' => 'Eigener Fahrplanserver', 'nennung' => $e['hinweis'], 'nennung_url' => $e['hinweis_url'], 'bereit' => $b !== null && $e['hinweis'] !== ''];
}

// ---------------------------------------------------------------- Grenzen und Pause

/** bucht 1, wenn der Zähler unter $max liegt (eine bedingte Anweisung, sicher bei gleichzeitigen Anfragen) */
function bahn_take(string $scope, string $period, int $max): bool {
    $db = site_db();
    $db->prepare('INSERT OR IGNORE INTO bahn_rate (scope, period, n) VALUES (?, ?, 0)')->execute([$scope, $period]);
    $st = $db->prepare('UPDATE bahn_rate SET n = n + 1 WHERE scope = ? AND period = ? AND n < ?');
    $st->execute([$scope, $period, $max]);
    return $st->rowCount() === 1;
}
function bahn_give(string $scope, string $period): void {
    site_db()->prepare('UPDATE bahn_rate SET n = n - 1 WHERE scope = ? AND period = ? AND n > 0')->execute([$scope, $period]);
}
function bahn_used(string $scope, string $period): int {
    $st = site_db()->prepare('SELECT n FROM bahn_rate WHERE scope = ? AND period = ?'); $st->execute([$scope, $period]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n;
}
function bahn_period(string $kind): string {
    return (new DateTimeImmutable('@' . bahn_now()))->setTimezone(new DateTimeZone('UTC'))->format($kind === 'min' ? 'Y-m-d H:i' : 'Y-m-d');
}

/** Tagesschlüssel für die Zähler: liegt in data/cache (nie in Sicherungen) und wird jeden Tag neu gewürfelt */
function bahn_salz(): string {
    $h = @fopen(data_path('cache/bahn_salz'), 'c+');
    if (!$h) throw new BahnError('Die Fahrplansuche ist gerade nicht möglich (Zwischenablage nicht beschreibbar).');
    try {
        flock($h, LOCK_EX);
        [$tag, $key] = explode("\n", (string)stream_get_contents($h) . "\n");
        if ($tag !== bahn_period('day') || !preg_match('/^[0-9a-f]{64}$/D', $key)) {
            $key = bin2hex(random_bytes(32));
            @chmod(data_path('cache/bahn_salz'), 0600); ftruncate($h, 0); rewind($h); fwrite($h, bahn_period('day') . "\n" . $key); fflush($h);
        }
        return $key;
    } finally { flock($h, LOCK_UN); fclose($h); }
}
/** Konto in den Zählern: Prüfsumme statt Nummer */
function bahn_wer(int $uid): string { return substr(hash_hmac('sha256', (string)$uid, bahn_salz()), 0, 24); }

/** reserviert alle Zähler für einen echten Abruf oder keinen; $topf '' | 'plan' | 'vor'; wirft BahnError */
function bahn_reserve(int $uid, string $topf = ''): void {
    $min = bahn_period('min'); $day = bahn_period('day'); $w = bahn_wer($uid);
    if ($topf === 'vor') $list = [['v' . $w, $min, 'vor_u_min'], ['v' . $w, $day, 'vor_u_day'], ['vor', $min, 'vor_all_min'], ['vor', $day, 'vor_all_day']];
    else {
        $list = [['u' . $w, $min, 'u_min'], ['u' . $w, $day, 'u_day'], ['all', $min, 'all_min'], ['all', $day, 'all_day']];
        if ($topf === 'plan') array_push($list, ['p' . $w, $day, 'u_plan_day'], ['plan', $min, 'all_plan_min'], ['plan', $day, 'all_plan_day']);
    }
    $konto = fn(string $limit) => str_starts_with($limit, 'u_') || str_starts_with($limit, 'vor_u_');
    if (bahn_ist_root(user_load($uid))) $list = array_values(array_filter($list, fn($x) => !$konto($x[2])));
    $done = [];
    foreach ($list as [$scope, $period, $limit]) {
        if (!bahn_take($scope, $period, BAHN_LIMITS[$limit])) {
            foreach ($done as [$s, $p]) bahn_give($s, $p);
            $isDay = str_ends_with($limit, 'day');
            throw new BahnError($konto($limit)
                ? ($isDay ? 'Dein Tageskontingent für die Fahrplansuche ist aufgebraucht. Morgen geht es weiter.' : 'Zu viele Abfragen – bitte eine Minute warten.')
                : ($isDay ? 'Die gemeinsame Tagesgrenze der Fahrplansuche ist erreicht. Morgen geht es weiter.' : 'Gerade fragen sehr viele – bitte eine Minute warten.'));
        }
        $done[] = [$scope, $period];
    }
}
/** einer von BAHN_PARALLEL Plätzen (Dateisperre ohne Warten; fällt auch bei Abbruch von selbst) → Handle oder null */
function bahn_slot() {
    for ($i = 0; $i < BAHN_PARALLEL; $i++) {
        $h = @fopen(data_path('cache/bahn_slot_' . $i . '.lock'), 'c');
        if (!$h) continue;
        if (flock($h, LOCK_EX | LOCK_NB)) return $h;
        fclose($h);
    }
    return null;
}
function bahn_paused_until(): int { $t = bahn_frisch('bahn_pause_until'); return $t > bahn_now() ? $t : 0; }
/** Zeitwert direkt aus der Datenbank: setting() merkt sich den Stand vom Beginn des Seitenaufrufs, parallele Aufrufe setzen aber auch Pausen */
function bahn_frisch(string $k): int { $st = site_db()->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute([$k]); $v = $st->fetchColumn(); $st->closeCursor(); return (int)$v; }
/** bis wann die Quelle uns zuletzt abgewiesen hat (401/403) → Zeit oder 0 */
function bahn_rejected_until(): int { $t = bahn_frisch('bahn_abgewiesen'); return $t > bahn_now() ? $t : 0; }
function bahn_pause_reset(): void { set_setting('bahn_pause_until', '0'); set_setting('bahn_abgewiesen', '0'); }
/**
 * Pause nach einem Fehler; eine längere laufende Pause bleibt. 429/5xx: Retry-After (Sekunden oder Datum), mindestens 5 bzw. 2 Minuten,
 * höchstens BAHN_SPERRE_MAX. Keine Antwort (Code 0): 60–120 s. 401/403: 24 Stunden mit Hinweis in der Zentrale.
 */
function bahn_pause(int $code, string $retry_after = ''): void {
    $ra = trim($retry_after);
    $sec = preg_match('/^\d{1,6}$/D', $ra) ? (int)$ra : (preg_match('/^[A-Za-z]{3}, \d\d [A-Za-z]{3} \d{4} \d\d:\d\d:\d\d GMT$/D', $ra) ? (int)strtotime($ra) - bahn_now() : 0);
    if ($code === 401 || $code === 403) $sec = BAHN_SPERRE_ABGEWIESEN;
    elseif ($code === 0) $sec = random_int(60, 120);
    else $sec = min(BAHN_SPERRE_MAX, max($sec, $code === 429 ? 300 : 120));
    $sperre = @fopen(data_path('cache/bahn_pause.lock'), 'c');   // Lesen und Schreiben am Stück, damit eine längere Pause nie verkürzt wird
    if ($sperre) flock($sperre, LOCK_EX);
    try { set_setting('bahn_pause_until', (string)max(bahn_now() + $sec, bahn_paused_until())); }
    finally { if ($sperre) { flock($sperre, LOCK_UN); fclose($sperre); } }
    if ($code === 401 || $code === 403) set_setting('bahn_abgewiesen', (string)(bahn_now() + $sec));
    error_log('bahn: Quelle antwortet mit ' . $code . ' – Pause ' . $sec . ' s');   // nie die Adresse der Anfrage
}

// ---------------------------------------------------------------- Abruf und Zwischenspeicher

function bahn_cache_key(string $art, array $q): string {
    ksort($q);
    return hash_hmac('sha256', bahn_quelle()['base'] . "\n" . $art . "\n" . json_encode($q, JSON_UNESCAPED_UNICODE), crypto_key('bahn_mac'));
}
function bahn_cache_get(string $h): ?array {
    $st = site_db()->prepare('SELECT data FROM bahn_cache WHERE h = ? AND expires > ?'); $st->execute([$h, bahn_now()]);
    $v = $st->fetchColumn(); $st->closeCursor();
    $d = $v === false ? null : json_decode((string)$v, true);
    return is_array($d) ? $d : null;
}
function bahn_cache_put(string $h, array $d, int $ttl): void {
    try {
        site_db()->prepare('INSERT OR REPLACE INTO bahn_cache (h, data, expires) VALUES (?, ?, ?)')
            ->execute([$h, json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), bahn_now() + $ttl]);
    } catch (Throwable $e) { error_log('bahn: Zwischenspeicher nicht beschreibbar (' . get_class($e) . ')'); }
}
/** abgelaufene Einträge, vergangene Minutenzähler und Tageszähler von gestern (bei jedem echten Abruf und täglich) → Anzahl */
function bahn_purge(): int {
    $db = site_db(); $n = 0;
    $run = function (string $sql, array $p) use ($db, &$n) { $st = $db->prepare($sql); $st->execute($p); $n += $st->rowCount(); };
    $run('DELETE FROM bahn_cache WHERE expires <= ?', [bahn_now()]);
    $run('DELETE FROM bahn_rate WHERE period < ?', [bahn_period('day')]);
    $run('DELETE FROM bahn_rate WHERE LENGTH(period) = 16 AND period < ?', [bahn_period('min')]);
    $f = data_path('cache/bahn_salz');   // Tagesschlüssel von gestern nicht liegen lassen
    if (is_file($f) && !str_starts_with((string)@file_get_contents($f, false, null, 0, 40), bahn_period('day') . "\n")) @unlink($f);
    return $n;
}
function bahn_delete_user(int $uid): void {
    $w = bahn_wer($uid);
    site_db()->prepare('DELETE FROM bahn_rate WHERE scope = ? OR scope = ? OR scope = ?')->execute(['u' . $w, 'p' . $w, 'v' . $w]);
}

function bahn_mono(): float { return (float)($GLOBALS['__bahn_mono'] ?? microtime(true)); }
/** echter Abruf (ohne Zwischenspeicher): Pause, Zeitbudget, Platz, Grenzen, fester Host, strenge Antwort */
function bahn_http(int $uid, string $path, array $q, string $topf = ''): array {
    if (bahn_paused_until()) throw new BahnError('Die Fahrplanquelle macht gerade eine Pause. Bitte versuch es später noch einmal.');
    $quelle = bahn_quelle();
    if (!$quelle['bereit']) throw new BahnError('Die Fahrplanquelle ist noch nicht eingerichtet – bitte sag dem Team Bescheid.');
    $agent = $quelle['id'] === 'transitous' || bahn_site_url() !== '' ? bahn_agent() : 'GhostPlaner-Bahn/' . BAHN_VERSION;
    $start = bahn_mono();
    $GLOBALS['__bahn_budget'] ??= $start + BAHN_BUDGET;   // gilt für alle Abrufe dieses Seitenaufrufs
    $rest = min(BAHN_TIMEOUT, $GLOBALS['__bahn_budget'] - $start);
    if ($rest < 1) throw new BahnError('Die Fahrplanquelle braucht gerade zu lange. Bitte versuch es gleich noch einmal.');
    $url = $quelle['base'] . $path . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    if (strlen($url) > 2000) throw new BahnError('Diese Suche ist zu lang – bitte Start und Ziel neu auswählen.');   // vor Zählern und Pause: nur der eigene Fehler
    $slot = bahn_slot();
    if (!$slot) throw new BahnError('Gerade laufen mehrere Abfragen – bitte gleich noch einmal versuchen.');
    try {
        try { bahn_purge(); } catch (Throwable $e) { error_log('bahn: Aufräumen (' . get_class($e) . ')'); }
        bahn_reserve($uid, $topf);
        $r = net_fetch($url, ['agent' => $agent, 'headers' => ['Accept: application/json'], 'max' => BAHN_MAX_BYTES, 'timeout' => BAHN_TIMEOUT, 'connect' => 6,
            'deadline' => microtime(true) + $rest, 'redirects' => 0, 'schemes' => $quelle['lokal'] ? ['http', 'https'] : ['https'], 'ports' => [$quelle['port']],
            'allow_local' => $quelle['lokal'], 'host_ok' => fn(string $h) => $h === $quelle['host']]);
    } finally { flock($slot, LOCK_UN); fclose($slot); }
    $code = (int)$r['code'];
    if ($code === 0 && ($r['error'] ?? '') === 'Antwort zu groß.') throw new BahnError('Die Antwort der Fahrplanquelle war zu groß – bitte die Suche eingrenzen.');   // keine Störung, keine Pause für alle
    if ($code === 0 || $code === 401 || $code === 403 || $code === 429 || $code >= 500) {
        bahn_pause($code, (string)($r['headers']['retry-after'] ?? ''));
        throw new BahnError($code === 429 || $code >= 500 ? 'Die Fahrplanquelle ist gerade überlastet. Bitte versuch es in einigen Minuten noch einmal.'
            : 'Die Fahrplanquelle ist gerade nicht erreichbar. Bitte versuch es später noch einmal.');
    }
    if ($code === 404) throw new BahnError('Dazu kennt die Quelle nichts (Haltestelle oder Fahrt nicht mehr vorhanden).');
    if ($code !== 200) {
        error_log('bahn: Abruf fehlgeschlagen (' . $code . ')');
        throw new BahnError('Die Fahrplanquelle ist gerade nicht erreichbar. Bitte versuch es später noch einmal.');
    }
    $d = json_decode((string)$r['body'], true, 64);
    if (!is_array($d)) throw new BahnError('Die Fahrplanquelle hat eine unbrauchbare Antwort geschickt.');
    return $d;
}

/** Ergebnis aus dem Zwischenspeicher oder frisch abrufen und $parse anwenden. Gespeichert wird nur, was aus der Antwort stammt. */
function bahn_cached(int $uid, string $art, string $path, array $q, callable $parse, string $topf = ''): array {
    if (!bahn_enabled()) throw new BahnError('Die Fahrplansuche ist gerade ausgeschaltet.');
    $h = bahn_cache_key($art, $q);
    $c = bahn_cache_get($h);
    if ($c !== null) return $c;
    $out = $parse(bahn_http($uid, $path, $q, $art === 'plan' ? 'plan' : $topf));
    bahn_cache_put($h, $out, BAHN_TTL[$art]);
    return $out;
}

// ---------------------------------------------------------------- Prüfen der Antworten

function bahn_str($v, int $max = 200): string {
    if (!is_string($v) && !is_int($v)) return '';
    $v = (string)$v;
    if (!mb_check_encoding($v, 'UTF-8')) return '';
    return trim(mb_substr((string)preg_replace('/[\x00-\x1f\x7f\x{2028}\x{2029}\x{202a}-\x{202e}\x{2066}-\x{2069}]+/u', ' ', $v), 0, $max));
}
/** Kennungen (Halt, Fahrt): ohne Steuerzeichen, begrenzt */
function bahn_id($v): string { return is_string($v) && $v !== '' && strlen($v) <= 400 && mb_check_encoding($v, 'UTF-8') && !preg_match('/[\x00-\x1f\x7f]/', $v) ? $v : ''; }
function bahn_zone($v): string {
    static $all = null;
    $all ??= array_flip(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC));
    return is_string($v) && isset($all[$v]) ? $v : BAHN_TZ;
}
/** Zeit der Quelle (ISO 8601 mit Zone) → Unix-Zeit oder null */
function bahn_time($v): ?int {
    if (!is_string($v) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d(:\d\d(\.\d+)?)?(Z|[+-]\d\d:?\d\d)$/D', $v)) return null;
    try { $t = (new DateTimeImmutable($v))->getTimestamp(); } catch (Exception $e) { return null; }
    return $t > 946684800 && $t < 4102444800 ? $t : null;
}
function bahn_iso(?int $ts, string $zone): ?string { return $ts === null ? null : (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone($zone))->format('c'); }
/** nur https-Adressen mit öffentlichem Namen, ohne Zugangsdaten */
function bahn_url($v): string {
    if (!is_string($v) || strlen($v) > 500 || !preg_match('~^https://[^\s"\'<>\\\\]+$~D', $v)) return '';
    $p = parse_url($v);
    return $p && empty($p['user']) && empty($p['pass']) && preg_match('/^[a-z0-9.-]+\.[a-z]{2,24}$/iD', (string)($p['host'] ?? '')) ? $v : '';
}
function bahn_num($v, float $min, float $max): ?float { return (is_int($v) || is_float($v)) && $v >= $min && $v <= $max ? (float)$v : null; }

/** Ort aus der Antwort (Place) → Halt */
function bahn_halt(array $p): array {
    return ['name' => bahn_str($p['name'] ?? '', 120) ?: 'Unbekannt', 'id' => bahn_id($p['stopId'] ?? null),
        'lat' => bahn_num($p['lat'] ?? null, -90, 90), 'lon' => bahn_num($p['lon'] ?? null, -180, 180), 'zone' => bahn_zone($p['tz'] ?? null)];
}
/** Halt mit Zeit: $kind arrival|departure → ['halt', 'soll', 'ist', 'gleis_soll', 'gleis_ist', 'ausfall'] */
function bahn_punkt(array $p, string $kind, bool $realtime): array {
    $halt = bahn_halt($p);
    $soll = bahn_time($p['scheduled' . ucfirst($kind)] ?? null);
    $ist = bahn_time($p[$kind] ?? null);
    $soll ??= $ist;
    $reason = $p[$kind . 'TimestampReason'] ?? null;
    $rt = $realtime && $reason !== 'NO_RT_DATA' && $ist !== null;
    $gs = bahn_str($p['scheduledTrack'] ?? '', 20);
    $gi = bahn_str($p['track'] ?? '', 20);
    return ['halt' => $halt, 'soll' => bahn_iso($soll, $halt['zone']), 'ist' => $rt ? bahn_iso($ist, $halt['zone']) : null,
        'gleis_soll' => $gs ?: $gi, 'gleis_ist' => $gi ?: $gs, 'ausfall' => !empty($p['cancelled'])];
}
function bahn_hinweise(array $src): array {
    $out = [];
    foreach (array_slice(is_array($src) ? $src : [], 0, 5) as $a) {
        if (!is_array($a)) continue;
        $h = ['titel' => bahn_str($a['headerText'] ?? '', 200), 'text' => bahn_str($a['descriptionText'] ?? '', 600), 'url' => bahn_url($a['url'] ?? null)];
        if ($h['titel'] !== '' || $h['text'] !== '') $out[] = $h;
    }
    return $out;
}
/** ein Abschnitt der Antwort (Leg) → Abschnitt der Reise oder null (Unbekanntes wird verworfen) */
function bahn_leg(array $l): ?array {
    if (!is_array($l['from'] ?? null) || !is_array($l['to'] ?? null)) return null;
    $mode = bahn_str($l['mode'] ?? '', 30);
    $rt = !empty($l['realTime']);
    $ab = bahn_punkt(['departure' => $l['startTime'] ?? null, 'scheduledDeparture' => $l['scheduledStartTime'] ?? null] + $l['from'], 'departure', $rt);
    $an = bahn_punkt(['arrival' => $l['endTime'] ?? null, 'scheduledArrival' => $l['scheduledEndTime'] ?? null] + $l['to'], 'arrival', $rt);
    if ($ab['soll'] === null || $an['soll'] === null) return null;
    $start = bahn_time($l['startTime'] ?? null); $end = bahn_time($l['endTime'] ?? null);
    $dauer = $start !== null && $end !== null ? max(0, (int)round(($end - $start) / 60)) : 0;
    if ($mode === 'WALK') return ['art' => 'fussweg', 'dauer_min' => $dauer, 'meter' => (int)(bahn_num($l['distance'] ?? null, 0, 100000) ?? 0), 'ab' => $ab, 'an' => $an];
    if (!isset(BAHN_MODI[$mode])) return null;
    $stops = [];
    foreach (array_slice(is_array($l['intermediateStops'] ?? null) ? $l['intermediateStops'] : [], 0, 150) as $s) {
        if (!is_array($s)) continue;
        $a = bahn_punkt($s, 'arrival', $rt); $d = bahn_punkt($s, 'departure', $rt);
        $stops[] = ['halt' => $a['halt'], 'an_soll' => $a['soll'], 'an_ist' => $a['ist'], 'ab_soll' => $d['soll'], 'ab_ist' => $d['ist'],
            'gleis_soll' => $d['gleis_soll'], 'gleis_ist' => $d['gleis_ist'], 'ausfall' => !empty($s['cancelled'])];
    }
    $wc = ['ACCESSIBLE' => 'ja', 'PARTIALLY_ACCESSIBLE' => 'teilweise', 'NOT_ACCESSIBLE' => 'nein'];
    $name = bahn_str($l['displayName'] ?? '', 40) ?: (bahn_str($l['routeShortName'] ?? '', 40) ?: BAHN_MODI[$mode]);
    return ['art' => 'fahrt', 'linie' => $name, 'zugnummer' => ltrim(bahn_str($l['tripShortName'] ?? '', 20), '0'),
        'modus' => $mode, 'verkehrsmittel' => BAHN_MODI[$mode], 'betreiber' => bahn_str($l['agencyName'] ?? '', 100),
        'richtung' => bahn_str($l['headsign'] ?? '', 120), 'fahrt_id' => bahn_id($l['tripId'] ?? null),
        'ab' => $ab, 'an' => $an, 'zwischenhalte' => $stops, 'dauer_min' => $dauer, 'echtzeit' => $rt,
        'ausfall' => !empty($l['cancelled']) || $ab['ausfall'] || $an['ausfall'],
        'fahrrad' => isset($l['bikesAllowed']) && is_bool($l['bikesAllowed']) ? $l['bikesAllowed'] : null,
        'rollstuhl' => $wc[(string)($l['wheelchairAccessible'] ?? '')] ?? 'unbekannt',
        'durchgehend' => !empty($l['interlineWithPreviousLeg']),
        'hinweise' => bahn_hinweise(array_merge((array)($l['alerts'] ?? []), (array)($l['from']['alerts'] ?? []))),
        'anbieter_url' => bahn_url($l['agencyFareUrl'] ?? null) ?: (bahn_url($l['routeUrl'] ?? null) ?: bahn_url($l['agencyUrl'] ?? null))];
}
function bahn_ts(?string $iso): ?int { return $iso === null ? null : (new DateTimeImmutable($iso))->getTimestamp(); }
/** beste bekannte Zeit eines Punkts: Ist, sonst Soll */
function bahn_best(array $punkt): int { return (int)bahn_ts($punkt['ist'] ?? $punkt['soll']); }
function bahn_delay_min(array $punkt): ?int { return ($punkt['ist'] ?? null) === null ? null : (int)round((bahn_ts($punkt['ist']) - bahn_ts($punkt['soll'])) / 60); }

/**
 * Die neutrale „Reise“ aus geprüften Abschnitten (Format: docs/reise-format.md) oder null.
 * Jede Fahrt nach der ersten bekommt „umstieg“: Zeit zwischen Ankunft und Abfahrt (Soll/Ist), Fußweg darin und eine Einschätzung.
 */
function bahn_reise(array $legs): ?array {
    $legs = array_values(array_filter($legs));
    $rides = array_values(array_filter($legs, fn($l) => $l['art'] === 'fahrt'));
    if (!$legs || !$rides) return null;
    $prev = null; $walk = 0;
    foreach ($legs as &$l) {
        if ($l['art'] === 'fussweg') { $walk += $l['dauer_min']; continue; }
        if ($prev !== null && !$l['durchgehend']) {
            $soll = (int)round((bahn_ts($l['ab']['soll']) - bahn_ts($prev['an']['soll'])) / 60);
            $ist = $prev['an']['ist'] !== null || $l['ab']['ist'] !== null ? (int)round((bahn_best($l['ab']) - bahn_best($prev['an'])) / 60) : null;
            $rest = ($ist ?? $soll) - $walk;
            $l['umstieg'] = ['halt' => $l['ab']['halt']['name'], 'zeit_soll_min' => $soll, 'zeit_ist_min' => $ist, 'fussweg_min' => $walk,
                'status' => $rest < 0 ? 'verpasst' : ($rest < 4 ? 'knapp' : 'ok')];
        }
        $prev = $l; $walk = 0;
    }
    unset($l);
    $rides = array_values(array_filter($legs, fn($l) => $l['art'] === 'fahrt'));   // neu: jetzt mit „umstieg“
    $first = $legs[0]; $last = $legs[count($legs) - 1];
    $rt = count(array_filter($rides, fn($r) => $r['echtzeit']));
    return ['format' => 'ghostnode.reise', 'version' => BAHN_REISE_VERSION, 'erzeugt' => bahn_iso(bahn_now(), BAHN_TZ),
        'quelle' => bahn_reise_quelle(),
        'von' => $first['ab']['halt'], 'nach' => $last['an']['halt'],
        'abfahrt' => ['soll' => $first['ab']['soll'], 'ist' => $first['ab']['ist']], 'ankunft' => ['soll' => $last['an']['soll'], 'ist' => $last['an']['ist']],
        'dauer_min' => max(0, (int)round((bahn_best($last['an']) - bahn_best($first['ab'])) / 60)),
        'umstiege' => count(array_filter($rides, fn($r) => isset($r['umstieg']))),
        'echtzeit' => $rt === count($rides) ? 'voll' : ($rt ? 'teilweise' : 'keine'),
        'ausfall' => (bool)array_filter($rides, fn($r) => $r['ausfall']), 'abschnitte' => $legs];
}
function bahn_reise_quelle(): array {
    $q = bahn_quelle();
    return ['name' => $q['name'], 'url' => $q['nennung_url'], 'hinweis' => $q['nennung'], 'karte' => '© OpenStreetMap-Mitwirkende', 'karte_url' => BAHN_OSM_URL];
}
function bahn_itinerary(array $it): ?array {
    $legs = [];
    foreach (array_slice(is_array($it['legs'] ?? null) ? $it['legs'] : [], 0, 30) as $l) {
        if (!is_array($l)) return null;
        $p = bahn_leg($l);
        // ein unbekanntes Verkehrsmittel darf keine Lücke in der Reise hinterlassen: dann die ganze Verbindung weglassen
        if ($p === null) return null;
        if ($p['art'] === 'fussweg' && $p['dauer_min'] === 0) continue;
        $legs[] = $p;
    }
    return bahn_reise($legs);
}

// ---------------------------------------------------------------- Haltestellen

/** Anzeige „Name, Ort“ – der Ort nur, wenn er nicht schon im Namen steht */
function bahn_halt_label(string $name, string $ort): string { return $ort === '' || mb_stripos($name, $ort) !== false ? $name : $name . ', ' . $ort; }

/** Haltestellensuche → [['id', 'name' (Anzeige), 'zone', 'lat', 'lon', 'art' => Verkehrsmittel-Namen]] */
function bahn_halte(int $uid, string $text, bool $vorschlag = false): array {
    $text = bahn_str($text, 80);
    if (mb_strlen($text) < ($vorschlag ? 3 : 2)) return [];
    $q = ['text' => mb_strtolower($text), 'type' => 'STOP', 'numResults' => 8, 'language' => 'de'];
    return bahn_cached($uid, 'halte', '/api/v1/geocode', $q, function (array $d): array {
        $out = []; $seen = [];
        foreach (array_slice($d, 0, 12) as $m) {
            if (!is_array($m) || ($m['type'] ?? '') !== 'STOP') continue;
            $id = bahn_id($m['id'] ?? null); $name = bahn_str($m['name'] ?? '', 100);
            if ($id === '' || $name === '') continue;
            $ort = '';
            foreach ((array)($m['areas'] ?? []) as $a) if (is_array($a) && !empty($a['default'])) { $ort = bahn_str($a['name'] ?? '', 60); break; }
            $label = bahn_halt_label($name, $ort);
            if (isset($seen[$label])) $label .= ' (' . (bahn_str($m['country'] ?? '', 2) ?: count($seen)) . ')';
            if (isset($seen[$label])) continue;
            $seen[$label] = true;
            $modes = array_values(array_unique(array_filter(array_map(fn($x) => is_string($x) ? (BAHN_MODI[$x] ?? '') : '', (array)($m['modes'] ?? [])))));
            $out[] = ['id' => $id, 'name' => $label, 'zone' => bahn_zone($m['tz'] ?? null), 'lat' => bahn_num($m['lat'] ?? null, -90, 90),
                'lon' => bahn_num($m['lon'] ?? null, -180, 180), 'art' => array_slice($modes, 0, 4)];
        }
        return $out;
    }, $vorschlag ? 'vor' : '');
}
/** Halt fürs Formular einpacken bzw. prüfen (keine Geheimnisse, nur öffentliche Angaben) */
function bahn_token(array $h): string { return rtrim(strtr(base64_encode((string)json_encode(['i' => $h['id'], 'n' => $h['name'], 'z' => $h['zone']], JSON_UNESCAPED_UNICODE)), '+/', '-_'), '='); }
function bahn_untoken($t): ?array {
    if (!is_string($t) || $t === '' || strlen($t) > 1200) return null;
    $d = json_decode((string)base64_decode(strtr($t, '-_', '+/'), true), true);
    if (!is_array($d) || bahn_id($d['i'] ?? null) === '' || bahn_str($d['n'] ?? '', 180) === '') return null;
    return ['id' => bahn_id($d['i']), 'name' => bahn_str($d['n'], 180), 'zone' => bahn_zone($d['z'] ?? null)];
}
/**
 * Halt aus dem Formular: Text „$feld“, verstecktes „$feld_token“ (gilt nur, solange der Text unverändert ist), Auswahl „$feld_wahl“.
 * Ohne passenden Token sucht der Server und nimmt den ersten Treffer. → ['halt' => Halt, 'weitere' => andere Treffer]
 */
function bahn_wahl(int $uid, array $in, string $feld, string $was): array {
    $s = fn(string $k) => is_string($in[$k] ?? null) ? $in[$k] : '';
    $text = bahn_str($s($feld), 180);
    if ($text === '') throw new BahnError('Bitte ' . $was . ' eingeben.');
    $weitere = [];
    foreach (array_slice(is_array($in[$feld . '_liste'] ?? null) ? $in[$feld . '_liste'] : [], 0, 8) as $t) if ($h = bahn_untoken($t)) $weitere[] = $h;
    $tok = bahn_untoken($s($feld . '_token'));
    if ($tok && $tok['name'] === $text) {
        $ids = array_column($weitere, 'id');
        if (!in_array($tok['id'], $ids, true)) return ['halt' => $tok, 'weitere' => []];   // Liste gehört nicht zu diesem Halt → verwerfen
        $w = bahn_untoken($s($feld . '_wahl'));
        return ['halt' => $w && in_array($w['id'], $ids, true) ? $w : $tok, 'weitere' => $weitere];
    }
    $treffer = bahn_halte($uid, $text);
    if (!$treffer) throw new BahnError('Zu „' . $text . '“ gibt es keine Haltestelle. Versuch es mit Ort und Name.');
    return ['halt' => $treffer[0], 'weitere' => $treffer];
}

// ---------------------------------------------------------------- Verbindungen, Abfahrten, Fahrt

/** Datum (J-M-T) und Uhrzeit (H:M) in der Zone des Halts → Unix-Zeit; leer = jetzt. Die Umstellungsstunde im Frühjahr rückt PHP vor. */
function bahn_zeit(string $datum, string $uhr, string $zone): int {
    $tz = new DateTimeZone(bahn_zone($zone));
    $now = (new DateTimeImmutable('@' . bahn_now()))->setTimezone($tz);
    if ($datum === '' && $uhr === '') return bahn_now();
    $datum = $datum !== '' ? $datum : $now->format('Y-m-d');
    $uhr = $uhr !== '' ? $uhr : $now->format('H:i');
    $d = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $datum . ' ' . $uhr, $tz);
    $err = DateTimeImmutable::getLastErrors();
    if (!$d || ($err && ($err['warning_count'] || $err['error_count'])) || !preg_match('/^\d{4}-\d\d-\d\d$/D', $datum) || !preg_match('/^\d\d:\d\d$/D', $uhr))
        throw new BahnError('Datum oder Uhrzeit ist ungültig.');
    $ts = $d->getTimestamp();
    if ($ts < bahn_now() - 7 * 86400 || $ts > bahn_now() + 400 * 86400) throw new BahnError('Bitte ein Datum zwischen letzter Woche und gut einem Jahr voraus wählen.');
    return $ts;
}

/** geprüfte Such-Optionen aus dem Formular */
function bahn_optionen(array $in): array {
    $s = fn(string $k) => is_string($in[$k] ?? null) ? $in[$k] : '';
    return ['ankunft' => $s('richtung') === 'an',
        'umstiege' => preg_match('/^[0-5]$/D', $s('umstiege')) ? (int)$s('umstiege') : null,
        'verkehr' => in_array($s('verkehr'), ['nah', 'fern'], true) ? $s('verkehr') : 'alle',
        'umsteigezeit' => in_array($s('umsteigezeit'), ['5', '10', '15', '20', '30'], true) ? (int)$s('umsteigezeit') : 0,
        'fahrrad' => !empty($in['fahrrad']), 'barrierearm' => !empty($in['barrierearm'])];
}
/** Seitenzeiger der Quelle („früher“/„später“) */
function bahn_cursor($v): string { return is_string($v) && preg_match('/^(EARLIER|LATER)\|\d{9,11}$/D', $v) ? $v : ''; }

/** Anfrage an /api/v6/plan aus Halten, Zeit und Optionen */
function bahn_plan_query(array $von, array $nach, int $ts, array $o, string $cursor = ''): array {
    $q = ['fromPlace' => $von['id'], 'toPlace' => $nach['id'], 'time' => gmdate('Y-m-d\TH:i:00\Z', $ts - ($ts % 60)),
        'arriveBy' => $o['ankunft'] ? 'true' : 'false', 'numItineraries' => 5, 'maxItineraries' => 6,
        'detailedLegs' => 'false', 'detailedTransfers' => 'false', 'language' => 'de'];
    if ($o['umstiege'] !== null) $q['maxTransfers'] = $o['umstiege'];
    if ($o['verkehr'] !== 'alle') $q['transitModes'] = implode(',', $o['verkehr'] === 'nah' ? BAHN_NAH : BAHN_FERN);
    if ($o['umsteigezeit']) $q['minTransferTime'] = $o['umsteigezeit'];
    if ($o['fahrrad']) $q['requireBikeTransport'] = 'true';
    if ($o['barrierearm']) { $q['pedestrianProfile'] = 'WHEELCHAIR'; $q['useRoutedTransfers'] = 'true'; }
    if ($cursor !== '') $q['pageCursor'] = $cursor;
    return $q;
}
/** → ['reisen' => [Reise, …], 'frueher' => Zeiger, 'spaeter' => Zeiger] */
function bahn_verbindungen(int $uid, array $von, array $nach, int $ts, array $o, string $cursor = ''): array {
    if ($von['id'] === $nach['id']) throw new BahnError('Start und Ziel sind derselbe Halt.');
    return bahn_cached($uid, 'plan', '/api/v6/plan', bahn_plan_query($von, $nach, $ts, $o, $cursor), function (array $d): array {
        if (!is_array($d['itineraries'] ?? null)) throw new BahnError('Die Fahrplanquelle hat eine unbrauchbare Antwort geschickt.');
        $out = [];
        foreach (array_slice($d['itineraries'], 0, 8) as $it) if (is_array($it) && ($r = bahn_itinerary($it))) $out[] = $r;
        usort($out, fn($a, $b) => bahn_ts($a['abfahrt']['soll']) <=> bahn_ts($b['abfahrt']['soll']));
        return ['reisen' => $out, 'frueher' => bahn_cursor($d['previousPageCursor'] ?? null), 'spaeter' => bahn_cursor($d['nextPageCursor'] ?? null)];
    });
}

/** Abfahrts- oder Ankunftstafel → ['halt' => Halt, 'ankunft' => bool, 'zeilen' => […]] */
function bahn_tafel(int $uid, array $halt, int $ts, bool $ankunft = false): array {
    $q = ['stopId' => $halt['id'], 'n' => 20, 'time' => gmdate('Y-m-d\TH:i:00\Z', $ts - ($ts % 60)), 'arriveBy' => $ankunft ? 'true' : 'false',
        'direction' => 'LATER', 'language' => 'de'];
    $t = bahn_cached($uid, 'tafel', '/api/v6/stoptimes', $q, function (array $d) use ($ankunft): array {
        if (!is_array($d['stopTimes'] ?? null)) throw new BahnError('Die Fahrplanquelle hat eine unbrauchbare Antwort geschickt.');
        $kind = $ankunft ? 'arrival' : 'departure';
        $rows = [];
        foreach (array_slice($d['stopTimes'], 0, 40) as $s) {
            if (!is_array($s) || !is_array($s['place'] ?? null)) continue;
            $p = bahn_punkt($s['place'], $kind, !empty($s['realTime']));
            if ($p['soll'] === null) continue;
            $mode = bahn_str($s['mode'] ?? '', 30);
            $ziel = $s[$ankunft ? 'tripFrom' : 'tripTo'] ?? null;
            $rows[] = ['linie' => bahn_str($s['displayName'] ?? '', 40) ?: (bahn_str($s['routeShortName'] ?? '', 40) ?: (BAHN_MODI[$mode] ?? '')),
                'verkehrsmittel' => BAHN_MODI[$mode] ?? 'Sonstiges', 'betreiber' => bahn_str($s['agencyName'] ?? '', 100),
                'ziel' => $ankunft ? bahn_str(is_array($ziel) ? ($ziel['name'] ?? '') : '', 120) : (bahn_str($s['headsign'] ?? '', 120) ?: bahn_str(is_array($ziel) ? ($ziel['name'] ?? '') : '', 120)),
                'fahrt_id' => bahn_id($s['tripId'] ?? null), 'punkt' => $p, 'echtzeit' => $p['ist'] !== null,
                'ausfall' => !empty($s['cancelled']) || !empty($s['tripCancelled']) || $p['ausfall'],
                'hinweise' => bahn_hinweise((array)($s['place']['alerts'] ?? []))];
        }
        $name = is_array($d['place'] ?? null) ? bahn_str($d['place']['name'] ?? '', 120) : '';
        return ['name' => $name, 'zeilen' => $rows];
    });
    // Angaben aus dem Formular erst hier – nie in den gemeinsamen Zwischenspeicher
    return ['halt' => ['name' => $t['name'] ?: $halt['name']] + $halt, 'ankunft' => $ankunft, 'zeilen' => $t['zeilen']];
}

/** eine einzelne Fahrt neu laden → Abschnitt (art „fahrt“) mit allen Halten */
function bahn_fahrt(int $uid, string $fahrtId): array {
    $id = bahn_id($fahrtId);
    if ($id === '') throw new BahnError('Diese Fahrt ist unbekannt.');
    return bahn_cached($uid, 'fahrt', '/api/v6/trip', ['tripId' => $id, 'detailedLegs' => 'false', 'language' => 'de'], function (array $d): array {
        $l = is_array($d['legs'] ?? null) && is_array($d['legs'][0] ?? null) ? bahn_leg($d['legs'][0]) : null;
        if (!$l || $l['art'] !== 'fahrt') throw new BahnError('Zu dieser Fahrt gibt es keine Angaben mehr.');
        return $l;
    });
}

// ---------------------------------------------------------------- Weitergabe: signiert im Formular, JSON, ICS

function bahn_pack(array $reise): string { return (string)base64_encode((string)gzencode((string)json_encode($reise, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 6)); }
function bahn_sign(string $packed): string { return hash_hmac('sha256', $packed, crypto_key('bahn_mac')); }
/** Reise aus dem Formular zurück – nur, was diese Seite selbst ausgegeben hat */
function bahn_unpack($packed, $sig): array {
    $bad = new BahnError('Diese Angaben sind nicht mehr gültig – bitte neu suchen.');
    if (!is_string($packed) || !is_string($sig) || strlen($packed) > 400000 || !hash_equals(bahn_sign($packed), $sig)) throw $bad;
    $raw = @gzdecode((string)base64_decode($packed, true), 4194304);
    $r = $raw === false ? null : json_decode($raw, true);
    if (!is_array($r) || ($r['format'] ?? '') !== 'ghostnode.reise' || ($r['version'] ?? 0) !== BAHN_REISE_VERSION || !is_array($r['abschnitte'] ?? null)) throw $bad;
    return $r;
}

function bahn_ics_utc(string $iso): string { return gmdate('Ymd\THis\Z', (int)bahn_ts($iso)); }
/** ICS: je Fahrt ein Termin (Zeiten in UTC, damit Sommerzeit und Nachtfahrten stimmen) */
function bahn_ics(array $reise): string {
    $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//GhostNode Labs//GhostPlaner Bahn//DE', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH'];
    foreach ($reise['abschnitte'] as $l) {
        if (($l['art'] ?? '') !== 'fahrt') continue;
        $gl = fn(array $p) => $p['gleis_ist'] !== '' ? ' (Gleis ' . $p['gleis_ist'] . ')' : '';
        $desc = $l['verkehrsmittel'] . ' ' . $l['linie'] . ($l['richtung'] !== '' ? ' Richtung ' . $l['richtung'] : '') . "\n"
            . 'Ab ' . $l['ab']['halt']['name'] . $gl($l['ab']) . "\nAn " . $l['an']['halt']['name'] . $gl($l['an']) . "\n"
            . (isset($l['umstieg']) ? 'Umstieg davor: ' . ($l['umstieg']['zeit_ist_min'] ?? $l['umstieg']['zeit_soll_min']) . " Minuten\n" : '')
            . ($l['echtzeit'] ? 'Stand mit Echtzeitdaten vom ' : 'Nur Fahrplan, Stand ') . (new DateTimeImmutable($reise['erzeugt']))->format('d.m.Y H:i') . "\n"
            . 'Fahrplandaten: ' . trim(($reise['quelle']['hinweis'] ?? $reise['quelle']['name']) . ' ' . $reise['quelle']['url']) . ', © OpenStreetMap-Mitwirkende';
        $ev = ['BEGIN:VEVENT', 'UID:' . sha1($l['fahrt_id'] . '|' . $l['ab']['soll'] . '|' . $l['ab']['halt']['id']) . '@ghostplaner',
            'DTSTAMP:' . gmdate('Ymd\THis\Z', bahn_now()),
            'DTSTART:' . bahn_ics_utc($l['ab']['ist'] ?? $l['ab']['soll']), 'DTEND:' . bahn_ics_utc($l['an']['ist'] ?? $l['an']['soll']),
            'SUMMARY:' . ics_escape(($l['ausfall'] ? 'AUSFALL: ' : '') . $l['linie'] . ': ' . $l['ab']['halt']['name'] . ' – ' . $l['an']['halt']['name']),
            'LOCATION:' . ics_escape($l['ab']['halt']['name']), 'DESCRIPTION:' . ics_escape($desc)];
        if ($l['ausfall']) $ev[] = 'STATUS:CANCELLED';
        $ev[] = 'END:VEVENT';
        array_push($lines, ...$ev);
    }
    $lines[] = 'END:VCALENDAR';
    return implode("\r\n", array_map('ics_fold', $lines)) . "\r\n";
}
