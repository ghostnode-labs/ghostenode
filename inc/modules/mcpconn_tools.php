<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔌 Werkzeuge der Claude-Konnektoren (Endpunkte in mcpconn.php, Anmeldung in mcpconn.php/inc/modules/mcpconn.php, Transport in mcp_http.php).
 *  - server  (server.read): nur lesen – Status-Seite, letztes Backup, Schutzschalter, GhostSocial API, Versionen. Keine Aktionen.
 *  - medien  (medien.read): nur SFW – GhostSocial API mit dem normalen Schlüssel (nie der Besitzerin-Schlüssel, nie adult=1), nur Anbieter mit
 *            Freigabe „alle“ (nie Grauzone), jeder Beitrag mit nsfw === false, dazu eine feste Sperrliste; nur Text + Links (kein Medien-Proxy).
 *  - social  (social.read/social.write): Werkzeuge liefert das Zusatzmodul (ext_mcp('instagram')) – dieselben Funktionen und Schutzregeln wie das Dashboard.
 *  - aktionen (aktionen.read/aktionen.write): Server-Aktionen der Besitzerin (inc/modules/mcpconn_aktionen.php) – feste Liste, Änderungen nur nach Freigabe.
 *  - mail    (mail.read/mail.draft): 📬 GhostMail – eigenes mailcow-Postfach lesen + Entwürfe (inc/modules/mcpconn_mail.php), nie senden.
 * Antworten enthalten nie Geheimnisse, Rechner-Namen oder interne Fehlertexte.
 */
require_once __DIR__ . '/mcp_http.php';
require_once __DIR__ . '/mcpconn.php';

// ======================================================================= server (nur lesen)

function mccs_tools(): array {
    $ro = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false];
    $none = ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false];
    return [
        ['name' => 'get_overview', 'title' => 'Überblick', 'scope' => 'server.read', 'annotations' => $ro, 'inputSchema' => $none, 'handler' => fn($a) => mccs_overview(),
         'description' => 'Kurzer Gesamtüberblick über die GhostNode-Webseite und ihre Dienste: Status, Backup, Schutzschalter, GhostSocial API, Versionen. Nur lesen.'],
        ['name' => 'get_status', 'title' => 'Status der Dienste', 'scope' => 'server.read', 'annotations' => $ro, 'inputSchema' => $none, 'handler' => fn($a) => mccs_status(),
         'description' => 'Daten der öffentlichen Status-Seite: Zustand, Antwortzeit und Verfügbarkeit (24 h / 7 Tage / 90 Tage) je Dienst, Störungen, Hinweise.'],
        ['name' => 'get_backup', 'title' => 'Letztes Backup', 'scope' => 'server.read', 'annotations' => $ro, 'inputSchema' => $none, 'handler' => fn($a) => mccs_backup(),
         'description' => 'Letztes Server-Backup (Zeit, Größe, verschlüsselt?), letzter Lauf, Prüfung des neuesten Archivs und Warnungen.'],
        ['name' => 'get_safety', 'title' => 'Schutzschalter', 'scope' => 'server.read', 'annotations' => $ro, 'inputSchema' => $none, 'handler' => fn($a) => mccs_safety(),
         'description' => 'Zustand von Wartungsmodus und Social-Bot-Pause (der Not-Aus schaltet diese Schnittstelle ganz ab).'],
        ['name' => 'get_social_api', 'title' => 'GhostSocial API', 'scope' => 'server.read', 'annotations' => $ro, 'inputSchema' => $none, 'handler' => fn($a) => mccs_socialapi(),
         'description' => 'Zusammenfassung der GhostSocial API: eingerichtet?, Anbieter mit Freigabe (aus/besitzerin/alle) und Modus.'],
        ['name' => 'get_versions', 'title' => 'Versionen', 'scope' => 'server.read', 'annotations' => $ro, 'inputSchema' => $none, 'handler' => fn($a) => mccs_versions(),
         'description' => 'Installierte Stände (Webseite, Bot, HypeRate/Live, Installer, Social-Bot-Modul) und verfügbare Updates laut täglicher Prüfung.'],
    ];
}
function mccs_sv(): ?array {
    if (!function_exists('sv_status')) require_once APP_ROOT . '/inc/admin/server_tab.php';
    return sv_status();
}
function mccs_iso(int $t): string { return $t > 0 ? date('c', $t) : ''; }
function mccs_status(): array {
    require_once __DIR__ . '/status.php';
    $s = st_summary();
    $svc = array_map(fn($x) => ['name' => (string)$x['name'], 'state' => (string)$x['state'], 'ms' => (int)$x['ms'], 'note' => (string)$x['msg'],
        'uptime_24h' => $x['up24'], 'uptime_7d' => $x['up7'], 'uptime_90d' => $x['up90'], 'checked' => mccs_iso((int)$x['at'])], $s['services']);
    $data = ['ok' => (bool)$s['ok'], 'down' => (int)$s['down'], 'degraded' => (int)$s['degraded'], 'checked' => mccs_iso((int)$s['checked']), 'stale' => (bool)$s['stale'], 'services' => $svc,
        'incidents' => array_map(fn($i) => ['service' => (string)$i['name'], 'start' => mccs_iso((int)$i['start']), 'end' => mccs_iso((int)$i['end'])], array_slice($s['incidents'], 0, 10)),
        'notes' => array_map(fn($n) => ['title' => mb_substr((string)($n['title'] ?? ''), 0, 200), 'state' => (string)($n['state'] ?? '')], array_slice((array)$s['notes'], 0, 10))];
    $txt = ($s['ok'] ? 'Alle Dienste erreichbar' : (int)$s['down'] . ' Dienst(e) gestört') . ($s['degraded'] ? ', ' . (int)$s['degraded'] . ' langsam' : '') . ($s['stale'] ? ' (Prüfung veraltet)' : '') . '.';
    return ['text' => $txt, 'data' => $data];
}
function mccs_backup(): array {
    $s = mccs_sv();
    if (!function_exists('bk_health')) require_once APP_ROOT . '/inc/admin/backup_tab.php';
    require_once APP_ROOT . '/inc/core/backup.php';
    $web = []; try { $web = backup_list(); } catch (Throwable $e) { $web = []; }
    $now = time();
    $h = bk_health($s, $web, $now);
    $data = ['agent' => $s !== null, 'level' => $h['level'], 'warnings' => array_map(fn($i) => ['level' => $i[0], 'text' => $i[1]], $h['items'])];
    if ($s) {
        $arch = bk_archives($s); $last = bk_last_run($s); $vf = bk_verify($s);
        $data['latest'] = $arch ? ['time' => mccs_iso($arch[0]['time']), 'size_bytes' => $arch[0]['size'], 'encrypted' => $arch[0]['enc']] : null;
        $data['archives'] = count($arch);
        $data['last_run'] = $last ? ['time' => mccs_iso($last['time']), 'ok' => $last['state'] === 'laeuft' ? null : ($last['state'] === 'fertig' && in_array($last['rc'], [0, 3], true)),
            'state' => ['fertig' => 'fertig', 'laeuft' => 'läuft', 'offen' => 'nicht zu Ende gekommen'][$last['state']], 'archive' => $last['file']] : null;
        $data['verify'] = $vf ? ['time' => mccs_iso($vf['time']), 'ok' => $vf['rc'] === 0] : null;
        $data['keep_days'] = bk_keep_days($s);
        $data['local_newest_only'] = bk_local_newest($s);   // lokal nur das neueste Archiv, keep_days gilt dann nur ohne Cloud-Kopie
        $data['schedule'] = bk_hm(bk_schedule($s));
    } else $data['latest_web'] = $web ? ['time' => mccs_iso((int)$web[0]['time'])] : null;
    $lt = $data['latest']['time'] ?? ($data['latest_web']['time'] ?? '');
    return ['text' => 'Backup: ' . ['ok' => 'in Ordnung', 'warn' => 'Hinweise', 'bad' => 'Problem'][$h['level']] . ($lt !== '' ? ' · letztes ' . $lt : ' · noch keins'), 'data' => $data];
}
function mccs_safety(): array {
    $st = site_settings();
    $pause = setting('ig_paused', '') === '1';
    $data = ['panic' => mcc_panic(), 'maintenance' => (bool)$st['maintenance'], 'maintenance_planned' => (bool)$st['maintenance_flag'] && !$st['maintenance'],
        'maintenance_from' => (string)$st['maintenance_from'], 'maintenance_until' => (string)$st['maintenance_until'], 'social_bot_paused' => $pause];
    return ['text' => 'Wartung: ' . ($data['maintenance'] ? 'AN' : 'aus') . ' · Social-Bot: ' . ($pause ? 'pausiert' : 'läuft') . ' · Not-Aus: aus', 'data' => $data];
}
function mccs_socialapi(): array {
    require_once __DIR__ . '/socialapi.php';
    if (!sa_ready()) return ['text' => 'GhostSocial API ist nicht eingerichtet.', 'data' => ['ready' => false, 'providers' => []]];
    $rows = mccm_provider_rows(true);
    $prov = [];
    foreach ($rows as $id => $p) $prov[] = ['id' => $id, 'label' => mb_substr((string)($p['label'] ?? $id), 0, 40), 'enabled' => !empty($p['enabled']), 'access' => mccm_access($p),
        'verdict' => mb_substr((string)($p['verdict'] ?? ''), 0, 20), 'mode' => mb_substr((string)($p['mode'] ?? ''), 0, 20)];
    return ['text' => 'GhostSocial API: ' . ($rows ? count(array_filter($prov, fn($p) => $p['enabled'])) . ' von ' . count($prov) . ' Anbietern an' : 'nicht erreichbar') . '.', 'data' => ['ready' => true, 'reachable' => (bool)$rows, 'providers' => $prov]];
}
function mccs_versions(): array {
    $s = mccs_sv();
    $v = [];
    foreach (['webseite' => 'Webseite', 'bot' => 'Discord-Bot', 'hyperate' => 'HypeRate + Live', 'installer' => 'Installer'] as $k => $n) {
        $x = $s['versions'][$k] ?? null;
        $v[] = ['part' => $n, 'commit' => is_array($x) && preg_match('/^[0-9a-f]{7,40}$/', (string)($x['hash'] ?? '')) ? (string)$x['hash'] : '', 'date' => is_array($x) ? mb_substr((string)($x['date'] ?? ''), 0, 30) : ''];
    }
    require_once __DIR__ . '/ext.php';
    $ig = ext_state('instagram');
    $v[] = ['part' => 'Social-Bot-Modul', 'version' => $ig['state'] === 'ready' ? (string)$ig['version'] : '', 'state' => $ig['state']];
    $up = [];
    if (!function_exists('sv_ver_item')) require_once APP_ROOT . '/inc/admin/versionen_card.php';
    foreach ((array)($s['available_updates'] ?? []) as $t) if (($i = sv_ver_item($t)) !== null) $up[] = $i;
    return ['text' => count($up) ? count($up) . ' Update(s) verfügbar.' : 'Keine bekannten Updates.', 'data' => ['installed' => $v, 'updates' => $up, 'checked' => isset($s['versions_checked']) ? mccs_iso((int)$s['versions_checked']) : '']];
}
function mccs_overview(): array {
    $parts = []; $data = [];
    foreach (['status' => 'mccs_status', 'backup' => 'mccs_backup', 'safety' => 'mccs_safety', 'social_api' => 'mccs_socialapi', 'versions' => 'mccs_versions'] as $k => $fn) {
        try { $r = $fn(); $parts[] = $r['text']; $data[$k] = $r['data']; }
        catch (Throwable $e) { $parts[] = $k . ': nicht verfügbar'; $data[$k] = null; }
    }
    return ['text' => implode("\n", $parts), 'data' => $data];
}

// ======================================================================= medien (nur SFW)

/** feste SFW-Anbieter dieses Konnektors (id der GhostSocial API) => [Name, Hinweis zu „source“] */
const MCCM_PROVIDERS = [
    'reddit'   => ['Reddit', 'Subreddit ohne „r/“, z. B. VRchat'],
    'bluesky'  => ['Bluesky', 'Handle, z. B. bsky.app'],
    'mastodon' => ['Mastodon', 'Konto @name@instanz'],
    'ghostsocials'  => ['GhostSocials', 'Konto name (eigenes Mastodon) oder timeline:lokal'],
    'ghostpictures' => ['GhostPictures', 'Konto name (eigenes Pixelfed) oder timeline:lokal'],
    'youtube'  => ['YouTube', 'Kanal @name oder UC…-Kennung'],
];
/** feste Sperrliste (zusätzlich zu nsfw === false): Treffer in Suche, Titel oder Text ⇒ verworfen */
const MCCM_BLOCK_RX = '/🔞|\b18\s*\+|\bnsfw\b|\bnsfl\b|\bporn|\bhentai\b|\bnude|\bnudes\b|\bnackt|\blewd|\bexplicit\b|\berotik|\bfetisch|\bfetish|\bkink|\bxxx\b|\br18\b|\bonlyfans\b|\bfansly\b|\brule\s*34\b|\bsex(y|ual)?\b|\bgore\b/iu';

function mccm_tools(): array {
    $ro = ['readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => true];
    $prov = ['type' => 'string', 'enum' => array_keys(MCCM_PROVIDERS), 'description' => 'Quelle: ' . implode(', ', array_keys(MCCM_PROVIDERS))];
    $lim = ['type' => 'integer', 'minimum' => 1, 'maximum' => 25, 'description' => 'Anzahl (1–25, Standard 10)'];
    return [
        ['name' => 'list_providers', 'title' => 'Quellen', 'scope' => 'medien.read', 'annotations' => $ro, 'handler' => fn($a) => mccm_list(),
         'inputSchema' => ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false],
         'description' => 'Welche Quellen gerade nutzbar sind (nur jugendfreie, für alle freigegebene Quellen) und was sie können.'],
        ['name' => 'search', 'title' => 'Suchen', 'scope' => 'medien.read', 'annotations' => $ro, 'handler' => fn($a) => mccm_search($a),
         'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['provider', 'query'],
            'properties' => ['provider' => $prov, 'query' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 100, 'description' => 'Suchbegriff'], 'limit' => $lim]],
         'description' => 'Öffentliche Beiträge suchen. Liefert Titel, Text (gekürzt), Autor, Zeit und Link – keine Bilder/Videos. Nur SFW.'],
        ['name' => 'feed', 'title' => 'Neueste Beiträge', 'scope' => 'medien.read', 'annotations' => $ro, 'handler' => fn($a) => mccm_feed($a),
         'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['provider', 'source'],
            'properties' => ['provider' => $prov, 'source' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 100, 'description' => 'Reddit: Subreddit · Bluesky: Handle · Mastodon: @name@instanz · GhostSocials/GhostPictures: name oder timeline:lokal · YouTube: @kanal'], 'limit' => $lim]],
         'description' => 'Neueste Beiträge einer Quelle (Subreddit, Konto oder Kanal). Nur SFW, nur Text und Links.'],
        ['name' => 'get_post', 'title' => 'Beitrag lesen', 'scope' => 'medien.read', 'annotations' => $ro, 'handler' => fn($a) => mccm_post($a),
         'inputSchema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['provider', 'id'],
            'properties' => ['provider' => $prov, 'id' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 300, 'description' => 'Kennung aus „search“ oder „feed“']]],
         'description' => 'Einen Beitrag (Kennung aus search/feed) ausführlicher lesen. Nur SFW.'],
    ];
}
/** Zeilen aus GET /v1/providers (normaler Schlüssel; nur Status) – einmal je Anfrage */
function mccm_provider_rows(bool $fresh = false): array {
    static $rows = null;
    if ($rows && !$fresh) return $rows;   // leer (nicht erreichbar) wird beim nächsten Mal neu versucht
    require_once __DIR__ . '/socialapi.php';
    $rows = [];
    if (!sa_ready()) return $rows;
    [$code, $j] = sa_call('/v1/providers', [], ['timeout' => 4]);
    if ($code === 200 && !empty($j['ok'])) foreach ((array)($j['providers'] ?? []) as $p) if (is_array($p) && is_string($p['id'] ?? null) && preg_match('/^[a-z0-9-]{2,20}$/', $p['id'])) $rows[$p['id']] = $p;
    return $rows;
}
/** Freigabe wie im Dienst (server.js accessOf): aus | besitzerin | alle */
function mccm_access(array $p): string {
    if (empty($p['enabled'])) return 'aus';
    return in_array($p['access'] ?? '', ['aus', 'besitzerin', 'alle'], true) ? (string)$p['access'] : (!empty($p['grey']) ? 'besitzerin' : 'alle');
}
/** nutzbar NUR bei Freigabe „alle“ und nicht Grauzone */
function mccm_usable(string $id): ?array {
    if (!isset(MCCM_PROVIDERS[$id])) return null;
    $p = mccm_provider_rows()[$id] ?? null;
    if (!is_array($p) || mccm_access($p) !== 'alle' || !empty($p['grey']) || ($p['verdict'] ?? '') === 'grauzone') return null;
    return $p;
}
function mccm_blocked(string $s): bool { return (bool)preg_match(MCCM_BLOCK_RX, $s); }
function mccm_https(string $u): string {
    if ($u === '' || strlen($u) > 2000 || preg_match('/["\'<>\s\\\\`]/', $u)) return '';
    $p = parse_url($u);
    return is_array($p) && ($p['scheme'] ?? '') === 'https' && !empty($p['host']) && !isset($p['user']) && !isset($p['pass']) ? $u : '';
}
/** Beitrag der GhostSocial API → schlanke, geprüfte Ansicht oder null (verworfen) */
function mccm_item(string $prov, $it, int $textMax = 600): ?array {
    if (!is_array($it) || !array_key_exists('nsfw', $it) || $it['nsfw'] !== false) return null;   // unbekannt oder 18+ ⇒ weg
    if ($prov === 'youtube' && (($it['platform']['nsfw_known'] ?? null) !== true)) return null;  // Altersbeschränkung unbekannt ⇒ weg
    $title = mb_substr(trim((string)($it['title'] ?? '')), 0, 300);
    $text = trim((string)($it['description'] ?? ''));
    $tags = implode(' ', array_map('strval', array_slice((array)($it['tags'] ?? []), 0, 30)));
    if (mccm_blocked($title . "\n" . $text . "\n" . $tags . "\n" . (string)($it['source'] ?? ''))) return null;
    $url = mccm_https((string)($it['url'] ?? ''));
    if ($url === '') return null;
    $st = (array)($it['statistics'] ?? []);
    return ['provider' => $prov, 'id' => mb_substr((string)($it['id'] ?? ''), 0, 300), 'title' => $title, 'text' => mb_substr($text, 0, $textMax),
        'author' => mb_substr((string)($it['author']['name'] ?? ''), 0, 100), 'handle' => mb_substr((string)($it['author']['handle'] ?? ''), 0, 100),
        'url' => $url, 'created_at' => mb_substr((string)($it['created_at'] ?? ''), 0, 30), 'source' => mb_substr((string)($it['source'] ?? ''), 0, 100),
        'likes' => is_int($st['likes'] ?? null) ? $st['likes'] : null, 'comments' => is_int($st['comments'] ?? null) ? $st['comments'] : null];
}
function mccm_call(string $prov, string $path, array $q): array {
    if (mccm_usable($prov) === null) throw new McpToolError(MCCM_PROVIDERS[$prov][0] . ' ist hier gerade nicht verfügbar.');
    require_once __DIR__ . '/socialapi.php';
    unset($q['adult'], $q['nsfw']);   // nie 18+
    [$code, $j] = sa_call($path, $q, ['timeout' => 15]);   // normaler Schlüssel – nie der Besitzerin-Schlüssel
    if ($code === 429) throw new McpToolError('Kontingent der Quelle aufgebraucht – bitte später noch einmal.');
    if ($code === 404 || $code === 410) throw new McpToolError('Nicht gefunden.');
    if ($code === 400) throw new McpToolError('Eingabe passt nicht zur Quelle.');
    if ($code !== 200 || empty($j['ok'])) throw new McpToolError('Die Quelle ist gerade nicht erreichbar.');
    return $j;
}
function mccm_render(array $items): string {
    if (!$items) return 'Keine (jugendfreien) Treffer.';
    $l = [];
    foreach ($items as $i => $it) $l[] = ($i + 1) . '. ' . ($it['title'] !== '' ? $it['title'] : mb_substr($it['text'], 0, 120)) . ($it['author'] !== '' ? ' — ' . $it['author'] : '') . ' (' . $it['url'] . ')';
    return implode("\n", $l);
}
function mccm_list(): array {
    $out = [];
    foreach (MCCM_PROVIDERS as $id => [$name, $hint]) {
        $p = mccm_usable($id);
        $out[] = ['provider' => $id, 'name' => $name, 'available' => $p !== null, 'source_hint' => $hint, 'can' => $p ? array_keys(array_filter((array)($p['caps'] ?? []), fn($v) => $v === true)) : []];
    }
    $on = array_column(array_filter($out, fn($x) => $x['available']), 'name');
    return ['text' => $on ? 'Verfügbar: ' . implode(', ', $on) . ' (nur SFW).' : 'Gerade ist keine Quelle verfügbar.', 'data' => ['providers' => $out, 'sfw_only' => true]];
}
function mccm_search(array $a): array {
    $q = trim((string)$a['query']);
    if (mccm_blocked($q)) throw new McpToolError('Diese Suche ist hier gesperrt (nur jugendfreie Inhalte).');
    $j = mccm_call($a['provider'], '/v1/' . $a['provider'] . '/search', ['q' => $q, 'limit' => (int)($a['limit'] ?? 10)]);
    $items = array_values(array_filter(array_map(fn($x) => mccm_item($a['provider'], $x), (array)($j['items'] ?? []))));
    return ['text' => mccm_render($items), 'data' => ['provider' => $a['provider'], 'query' => $q, 'items' => $items, 'sfw_only' => true]];
}
function mccm_feed(array $a): array {
    $src = trim((string)$a['source']);
    if ($a['provider'] === 'reddit') $src = preg_replace('#^/?r/#i', '', $src);
    if (!preg_match('/^@?[A-Za-z0-9._:@-]{2,100}$/', $src) || mccm_blocked($src)) throw new McpToolError('Quelle ungültig oder gesperrt.');
    $j = mccm_call($a['provider'], '/v1/' . $a['provider'] . '/feed/' . rawurlencode($src), ['limit' => (int)($a['limit'] ?? 10)]);
    $items = array_values(array_filter(array_map(fn($x) => mccm_item($a['provider'], $x), (array)($j['items'] ?? []))));
    return ['text' => mccm_render($items), 'data' => ['provider' => $a['provider'], 'source' => $src, 'items' => $items, 'sfw_only' => true]];
}
function mccm_post(array $a): array {
    $id = trim((string)$a['id']);
    if (!preg_match('#^[A-Za-z0-9._:@/~-]{1,300}$#', $id) || strpos($id, '..') !== false) throw new McpToolError('Kennung ungültig.');
    $j = mccm_call($a['provider'], '/v1/' . $a['provider'] . '/post/' . implode('/', array_map('rawurlencode', explode('/', $id))), []);
    $it = mccm_item($a['provider'], $j['item'] ?? null, 4000);
    if (!$it) throw new McpToolError('Dieser Beitrag ist hier nicht verfügbar (nur jugendfreie Inhalte).');
    return ['text' => ($it['title'] !== '' ? $it['title'] . "\n" : '') . $it['text'] . "\n" . $it['url'], 'data' => ['item' => $it, 'sfw_only' => true]];
}

// ======================================================================= social (Zusatzmodul)

/** Werkzeuge des Social-Bot-Moduls (ext_mcp) – Scope nur social.read|social.write (fehlt er: social.write, das Strengere) */
function mccsb_tools(array $user, array $ctx): array {
    require_once __DIR__ . '/ext.php';
    $m = ext_mcp('instagram');
    if (!$m) {
        return [['name' => 'get_account', 'title' => 'Social-Bot', 'scope' => 'social.read', 'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass(), 'additionalProperties' => false], 'description' => 'Zustand des Social-Bots.',
            'handler' => fn($a) => ['text' => 'Das Social-Bot-Modul ist auf dieser Webseite nicht installiert.', 'data' => ['installed' => false]]]];
    }
    $out = [];
    foreach ((array)($m['tools'])() as $t) {
        if (!is_array($t) || !preg_match('/^[a-z][a-z_]{2,39}$/', (string)($t['name'] ?? '')) || !is_array($t['inputSchema'] ?? null)) continue;
        $scope = in_array($t['scope'] ?? '', ['social.read', 'social.write'], true) ? $t['scope'] : 'social.write';
        $name = $t['name'];
        $out[] = ['name' => $name, 'title' => mb_substr((string)($t['title'] ?? $name), 0, 60), 'description' => mb_substr((string)($t['description'] ?? ''), 0, 2000),
            'inputSchema' => $t['inputSchema'], 'scope' => $scope, 'annotations' => (array)($t['annotations'] ?? []),
            'handler' => function (array $a) use ($m, $name, $user, $ctx) {
                try { $r = ($m['call'])($name, $a, $user, $ctx); }
                catch (InvalidArgumentException $e) { throw new McpToolError(mb_substr($e->getMessage(), 0, 600)); }
                return is_array($r) ? $r : ['text' => (string)$r];
            }];
    }
    return $out;
}

// ======================================================================= Verteiler

/** Anfrage an Endpunkt $ep (Anmeldung schon geprüft: $ctx aus mcc_auth) → HTTP-Antwort von mcph_handle */
function mcc_dispatch(string $ep, array $ctx, array $req): array {
    $user = $ctx['user']; $cname = (string)$ctx['client']['name'];
    if ($ep === 'server') $tools = mccs_tools();
    elseif ($ep === 'medien') $tools = mccm_tools();
    elseif ($ep === 'aktionen') { require_once __DIR__ . '/mcpconn_aktionen.php'; $tools = mcca_tools($user, $ctx); }
    elseif ($ep === 'mail') { require_once __DIR__ . '/mcpconn_mail.php'; $tools = mccmail_tools($user, $ctx); }
    else $tools = mccsb_tools($user, ['client' => $cname, 'connection' => mcc_tag($ctx['family'])]);
    foreach ($tools as &$t) {
        $h = $t['handler'];
        if ($ep === 'social' && $t['scope'] === 'social.write') {   // Schreiben: Wartung und Pause halten alles an (zusätzlich zu den Regeln des Moduls)
            $t['handler'] = function (array $a) use ($h) {
                if (mcc_panic() || site_settings()['maintenance']) throw new McpToolError('Wartungsmodus ist aktiv – gerade wird nichts angelegt, geändert oder gesendet.');
                if (setting('ig_paused', '') === '1') throw new McpToolError('Der Social-Bot ist pausiert – gerade wird nichts angelegt, geändert oder gesendet.');
                return $h($a);
            };
        } elseif ($ep === 'aktionen') {   // 🛠 Not-Aus sperrt alles (zusätzlich zur 503 in mcpconn.php), Bremse je Konto für jeden Aufruf
            $uid = (int)$user['id'];
            $t['handler'] = function (array $a) use ($h, $uid) {
                if (mcc_panic()) throw new McpToolError('Not-Aus ist an – Server-Aktionen sind gesperrt.');
                if (mcc_rate_over('akt|' . $uid, 30)) throw new McpToolError('Zu viele Aufrufe – bitte eine Minute warten.');
                return $h($a);
            };
        } elseif ($ep === 'mail') {   // 📬 Not-Aus sperrt alles (zusätzlich zur 503 in mcpconn.php); Wartung wie bei den anderen Endpunkten: lesen ja, Entwürfe nein; Bremse je Konto, Entwürfe enger
            $uid = (int)$user['id']; $draft = $t['scope'] === 'mail.draft';
            $t['handler'] = function (array $a) use ($h, $uid, $draft) {
                if (mcc_panic()) throw new McpToolError('Not-Aus ist an – GhostMail ist über Claude gesperrt.');
                if ($draft && site_settings()['maintenance']) throw new McpToolError('Wartungsmodus ist aktiv – gerade werden keine Entwürfe angelegt (lesen geht weiter).');
                if (mcc_rate_over('mail|' . $uid, 30)) throw new McpToolError('Zu viele Aufrufe – bitte eine Minute warten.');
                if ($draft && mcc_rate_over('maild|' . $uid, 10)) throw new McpToolError('Zu viele Entwürfe in kurzer Zeit – bitte eine Minute warten.');
                return $h($a);
            };
        } elseif ($ep === 'medien') {
            $uid = (int)$user['id'];
            $t['handler'] = function (array $a) use ($h, $uid) {
                if (mcc_rate_over('med|' . $uid, 30)) throw new McpToolError('Zu viele Suchen – bitte eine Minute warten.');
                return $h($a);
            };
        }
    }
    unset($t);
    $sc = implode(' ', array_values(array_unique(array_merge($ctx['scopes']))));
    return mcph_handle($req, [
        'name' => 'ghostnode-' . $ep, 'title' => 'GhostNode ' . MCC_ENDPOINTS[$ep][1], 'version' => '1.0.0',
        'instructions' => MCC_ENDPOINTS[$ep][4] . '. Zeiten in Europe/Berlin (ISO 8601 mit Zeitzone). Antworten sind deutsch.',
        'tools' => $tools, 'scopes' => $ctx['scopes'],
        'insufficient' => fn(string $scope) => mcph_out(403, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'Dafür fehlt die Freigabe „' . $scope . '“.']],
            ['WWW-Authenticate' => mcc_www_auth($ep, 'insufficient_scope', 'Freigabe fehlt', trim($sc . ' ' . $scope))]),
        'audit' => function (string $tool, bool $ok, string $detail) use ($ep, $user, $cname, $ctx) {
            audit('Claude-Konnektor: ' . $ep . '/' . $tool, 'Client „' . $cname . '“ (Verbindung ' . mcc_tag($ctx['family']) . ') · ' . ($ok ? 'ok' : 'Fehler') . ($detail !== '' ? ': ' . mb_substr($detail, 0, 300) : ''),
                $ok ? 'info' : 'warn', $user);
        },
    ]);
}
