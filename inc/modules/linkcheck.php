<?php
/**
 * Link-Prüfung für alle Hub-Seiten.
 * Wird von linkcheck.php (Weboberfläche) genutzt; die Ergebnisse landen in linkcheck_cache.json
 * und werden von den Hub-Seiten als kleine Warnhinweise angezeigt.
 */
require_once __DIR__ . '/../core/common.php';
require_once __DIR__ . '/../core/auth.php';   // is_nsfw_link / nsfw_visible

const LINKCHECK_CACHE = DATA_DIR . '/cache/linkcheck_cache.json';

/** Diese Zeile kennzeichnet eine Hub-Datei (steht direkt nach dem \$categories-Array). */
const HUB_MARKER = "if (defined('LINKS_ONLY')) return \$categories;";

/** Alle Hub-Dateien finden (erkennbar an der LINKS_ONLY-Zeile). */
function find_hub_files(): array {
    $dir = APP_ROOT;
    $hubs = [];
    foreach (scandir($dir) as $file) {
        if (substr($file, -4) !== '.php' || $file[0] === '.') continue;
        if (strpos((string)file_get_contents("$dir/$file"), HUB_MARKER) !== false) {
            $hubs[] = $file;
        }
    }
    return $hubs;
}

/** Alle Links aller Hubs einsammeln: [url => ['title', 'hub', 'category']] */
function collect_hub_links(): array {
    if (!defined('LINKS_ONLY')) define('LINKS_ONLY', true);
    $dir = APP_ROOT;
    $links = [];
    foreach (find_hub_files() as $file) {
        $cats = (function () use ($dir, $file) { return include "$dir/$file"; })();
        if (!is_array($cats)) continue;
        foreach ($cats as $category => $items) {
            foreach ($items as $item) {
                $links[$item['url']]['title'] = $item['title'];
                $links[$item['url']]['category'] = $category;
                $links[$item['url']]['hubs'][] = $file;
                $links[$item['url']]['src'][] = ['slug' => $file, 'hub' => $file, 'title' => $item['title'], 'category' => $category];
                $links[$item['url']]['nsfw'] = !empty($links[$item['url']]['nsfw']) || is_nsfw_link((array)$item, (string)$category);
            }
        }
    }
    // Eigene Seiten mit der Vorlage "Link-Hub"
    try {
        require_once __DIR__ . '/../core/pages.php';
        require_once __DIR__ . '/hub.php';
        foreach (site_db()->query("SELECT slug, title FROM pages WHERE kind = 'custom' AND template = 'links'") as $p) {
            foreach (hub_load('page_' . $p['slug'], []) as $category => $items) {
                foreach ($items as $item) {
                    $links[$item['url']]['title'] = $item['title'];
                    $links[$item['url']]['category'] = $category;
                    $links[$item['url']]['hubs'][] = $p['title'];
                    $links[$item['url']]['src'][] = ['slug' => $p['slug'], 'hub' => $p['title'], 'title' => $item['title'], 'category' => $category];
                    $links[$item['url']]['nsfw'] = !empty($links[$item['url']]['nsfw']) || is_nsfw_link((array)$item, (string)$category);
                }
            }
        }
    } catch (Throwable $e) { /* Datenbank (noch) nicht verfügbar */ }
    return $links;
}

/**
 * Nur Links aus Hubs, die diese Person selbst öffnen darf (Zugriffsstufe, Rollen, versteckte Seiten, Kategorie „Nur für Angemeldete“) – Titel,
 * Kategorie und Hub-Name nur aus diesen Hubs. Wer prüfen darf (linkcheck.run), sieht alle. Unbekannte Seite oder Fehler = nicht zeigen.
 */
function linkcheck_visible(array $links): array {
    if (is_logged_in() && can('linkcheck.run')) return $links;
    require_once __DIR__ . '/../core/pages.php';
    $ok = [];
    try {
        foreach (site_db()->query('SELECT * FROM pages')->fetchAll(PDO::FETCH_ASSOC) as $p) $ok[$p['slug']] = page_is_merged($p) ? page_merged_open($p) : page_visible_in_index($p, false) && page_access_ok($p);
    } catch (Throwable $e) { error_log('linkcheck_visible: ' . get_class($e)); return []; }
    $out = [];
    foreach ($links as $url => $l) {
        $src = array_values(array_filter($l['src'] ?? [], fn($s) => !empty($ok[$s['slug']])));
        if ($src) $out[$url] = ['title' => $src[0]['title'], 'category' => $src[0]['category'], 'hubs' => array_column($src, 'hub')] + $l;
    }
    return $out;
}

/**
 * Status-Code einordnen.
 * ok      = erreichbar
 * blocked = Seite existiert, sperrt aber automatische Abrufe (Cloudflare, Login, Rate-Limit) -> im Browser meist ok
 * broken  = Seite fehlt (404/410) oder Serverfehler
 * dead    = Domain/Server gar nicht erreichbar (DNS, Timeout, SSL)
 */
function classify_status(int $code): string {
    if ($code >= 200 && $code < 400) return 'ok';
    if (in_array($code, [401, 403, 405, 406, 429, 451, 503], true)) return 'blocked';
    if ($code === 0) return 'dead';
    return 'broken';
}

/** Alle URLs parallel prüfen (max. $parallel gleichzeitig). 9.4: über den SSRF-Schutz (inc/core/netguard.php) – interne Ziele und
 *  Weiterleitungen dorthin werden nicht abgerufen. */
function check_urls(array $urls, int $parallel = 16, int $timeout = 12): array {
    require_once __DIR__ . '/../core/netguard.php';
    $in = [];
    foreach (array_values($urls) as $i => $u) $in[$i] = ['url' => (string)$u, 'headers' => ['Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.8', 'Accept-Language: de,en;q=0.8']];
    $res = net_fetch_multi($in, ['parallel' => $parallel, 'timeout' => $timeout, 'connect' => 8, 'redirects' => 6, 'range' => '0-65535', 'max' => 262144,
        'agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36']);
    $results = [];
    foreach ($in as $i => $r) {
        $x = $res[$i] ?? ['code' => 0, 'error' => 'nicht geprüft', 'url' => $r['url'], 'ms' => 0];
        $code = (int)$x['code'];
        if ($code === 416 || $code === 206) $code = 200;
        $results[$r['url']] = ['code' => $code, 'status' => classify_status($code), 'final_url' => (string)$x['url'], 'error' => (string)$x['error'], 'ms' => (int)($x['ms'] ?? 0)];
    }
    return $results;
}

/** Hat die Weiterleitung auf eine andere Domain geführt? (Hinweis: Link evtl. aktualisieren) – nur die Hauptdomain zählt (de.x.com = x.com) */
function moved_to_other_host(string $url, string $final): bool {
    $base = fn(string $u): string => implode('.', array_slice(explode('.', strtolower((string)parse_url($u, PHP_URL_HOST))), -2));
    return $final !== '' && $base($url) !== $base($final);
}

const LINKCHECK_JOB = DATA_DIR . '/cache/linkcheck_job.json';
const LINKCHECK_BATCH = 12;        // Links pro Anfrage (hält jede Anfrage deutlich unter üblichen 30-Sekunden-Limits)
const LINKCHECK_RETRY_BATCH = 4;   // zweiter Versuch: weniger auf einmal, mehr Geduld

/** Prüfen (9.4: immer über den SSRF-Schutz; ohne curl_multi fällt net_fetch_multi selbst auf Einzelabrufe zurück) */
function check_urls_any(array $urls, int $parallel, int $timeout): array {
    return check_urls($urls, $parallel, $timeout);
}

/** Zweiten Versuch übernehmen: "nicht erreichbar" nur dann, wenn es beim ersten Mal auch so war */
function linkcheck_merge_retry(array &$results, array $retry_results): void {
    foreach ($retry_results as $url => $r) {
        if ($r['status'] !== 'dead' || ($results[$url]['status'] ?? '') === 'dead') $results[$url] = $r;
    }
}

function linkcheck_finish(array $results): array {
    $report = ['checked_at' => time(), 'results' => $results];
    save_json(LINKCHECK_CACHE, $report);
    @unlink(LINKCHECK_JOB);
    $dead = count(array_filter($results, function ($r) { return $r['code'] === 0; }));
    return ['report' => $report, 'all_dead' => $results && $dead === count($results)];
}

/** Komplette Prüfung in einer Anfrage (Ausweichweg ohne JavaScript). */
function run_linkcheck(): array {
    $results = check_urls_any(array_keys(collect_hub_links()), 16, 10);
    $retry = array_keys(array_filter($results, function ($r) { return in_array($r['status'], ['dead', 'broken'], true); }));
    if ($retry) linkcheck_merge_retry($results, check_urls_any($retry, LINKCHECK_RETRY_BATCH, 15));
    return linkcheck_finish($results)['report'];
}

// ---------- Schrittweise Prüfung (Live-Fortschritt, robust gegen Zeitlimits des Hosters) ----------

function linkcheck_start(): array {
    $urls = array_keys(collect_hub_links());
    save_json(LINKCHECK_JOB, ['urls' => $urls, 'pos' => 0, 'retry' => null, 'rpos' => 0, 'results' => [], 'started' => time()]);
    return ['total' => count($urls)];
}

/** Nächstes Paket prüfen. Liefert Fortschritt; 'finished' => true, wenn alles fertig ist. */
function linkcheck_step(): array {
    $job = load_json(LINKCHECK_JOB, null);
    if (!$job) throw new RuntimeException('Keine laufende Prüfung gefunden – bitte neu starten.');
    @set_time_limit(60);
    $total = count($job['urls']);
    $current = '';

    if ($job['pos'] < $total) {
        // 1. Durchgang: alle Links, parallel, kurzes Zeitlimit
        $slice = array_slice($job['urls'], $job['pos'], LINKCHECK_BATCH);
        $job['results'] = check_urls_any($slice, LINKCHECK_BATCH, 10) + $job['results'];
        $job['pos'] += count($slice);
        $current = (string)parse_url(end($slice), PHP_URL_HOST);
    } else {
        // 2. Durchgang: Ausfälle noch einmal langsamer prüfen (vermeidet Fehlalarme)
        if ($job['retry'] === null) {
            $job['retry'] = array_keys(array_filter($job['results'], function ($r) { return in_array($r['status'], ['dead', 'broken'], true); }));
            // Kann der Server überhaupt nach außen? Wenn ALLES "nicht erreichbar" ist, ist der Zweitversuch sinnlos.
            if ($job['retry'] && count($job['retry']) === $total) $job['retry'] = [];
        }
        $slice = array_slice($job['retry'], $job['rpos'], LINKCHECK_RETRY_BATCH);
        if ($slice) {
            $tmp = $job['results'];
            linkcheck_merge_retry($tmp, check_urls_any($slice, LINKCHECK_RETRY_BATCH, 15));
            $job['results'] = $tmp;
            $job['rpos'] += count($slice);
            $current = (string)parse_url(end($slice), PHP_URL_HOST);
        }
    }

    $retry_total = is_array($job['retry']) ? count($job['retry']) : 0;
    $finished = $job['pos'] >= $total && is_array($job['retry']) && $job['rpos'] >= $retry_total;
    if ($finished) {
        $f = linkcheck_finish($job['results']);
        $bad = count(array_filter($job['results'], function ($r) { return in_array($r['status'], ['dead', 'broken'], true); }));
        return ['finished' => true, 'done' => $total, 'total' => $total, 'bad' => $bad, 'all_dead' => $f['all_dead']];
    }
    save_json(LINKCHECK_JOB, $job);
    return ['finished' => false, 'done' => $job['pos'], 'total' => $total, 'retry_done' => $job['rpos'], 'retry_total' => $retry_total,
            'phase' => $job['pos'] < $total ? 1 : 2, 'current' => $current];
}

function load_linkcheck(): array {
    return load_json(LINKCHECK_CACHE, ['checked_at' => 0, 'results' => []]);
}

/**
 * 🔞 Adressen der NSFW-Links, die die aktuelle Person NICHT sehen darf (18+-Tor, nsfw_visible) – für Zahlen/Fortschritt (kaputte Links,
 * Link-Anzahl, gerade geprüfter Host), damit dort kein Hinweis auf versteckte 18+-Links steht. Fehler → alle NSFW-Adressen (fail closed).
 */
function linkcheck_hidden_urls(?array $links = null): array {
    if (nsfw_visible(['nsfw' => true])) return [];   // einmal je Aufruf (das Tor hängt nur an der Person, nicht am Link)
    $out = [];
    foreach ($links ?? collect_hub_links() as $url => $info) if (!empty($info['nsfw'])) $out[$url] = true;
    return $out;
}
/** Anzahl kaputter Links (tot/Fehler) im letzten Bericht – ohne die für diese Person versteckten NSFW-Links */
function linkcheck_bad_count(?array $report = null): int {
    $report ??= load_linkcheck();
    $bad = [];
    foreach ((array)($report['results'] ?? []) as $url => $r) if (in_array($r['status'] ?? '', ['dead', 'broken'], true)) $bad[$url] = true;
    return $bad ? count(array_diff_key($bad, linkcheck_hidden_urls())) : 0;
}

/** Kleiner Warnhinweis für eine Hub-Karte (leer, wenn alles ok oder ungeprüft). */
function link_badge(string $url): string {
    static $results = null;
    if ($results === null) $results = load_linkcheck()['results'];
    $r = $results[$url] ?? null;
    if (!$r || $r['status'] === 'ok' || $r['status'] === 'blocked') return '';
    $label = $r['status'] === 'dead' ? 'nicht erreichbar' : 'Fehler ' . $r['code'];
    return '<span class="link-warn" title="Link-Check: ' . e($r['error'] ?: 'HTTP ' . $r['code']) . '">' . e($label) . '</span>';
}
