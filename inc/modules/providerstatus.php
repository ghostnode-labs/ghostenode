<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Provider-Status – Karte „Provider: MC-HOST24“ auf status.php (unser Server-Hoster). Eigene Umsetzung.
 * Quelle: die öffentliche, nur lesende JSON-API der Uptime-Kuma-Statusseite von MC-HOST24 (Aufbau der Antworten selbst geprüft; Uptime Kuma
 * nur zur Orientierung gelesen): /api/status-page/<slug> (Gruppen, Monitore, Meldungen, Wartung) und /api/status-page/heartbeat/<slug>
 * (letzte Messungen, 24-h-Verfügbarkeit). Abruf nur vom Server aus, nie aus dem Browser der Besucher; es werden keine Nutzerdaten gesendet.
 *
 * Abruf: net_fetch (SSRF-Schutz), je ≤ 5 s, ≤ 1 MB, keine Weiterleitungen. Antwort streng geprüft (nur erwartete Felder und Typen, Texte
 * gekürzt, Statuswerte per Whitelist). Zwischenspeicher 5 Minuten (Einstellung „providerstatus_cache“); nach einem Fehlschlag 60 s Pause.
 * Uptime-Kuma-Status: 0 = gestört, 1 = in Betrieb, 2 = wird geprüft, 3 = Wartung.
 */
require_once __DIR__ . '/../core/netguard.php';

const PROVSTATUS_SLUG = 'mchost24';
const PROVSTATUS_PAGE = 'https://status.mc-host24.de/status/' . PROVSTATUS_SLUG;
const PROVSTATUS_URL = 'https://status.mc-host24.de/api/status-page/' . PROVSTATUS_SLUG;
const PROVSTATUS_HB_URL = 'https://status.mc-host24.de/api/status-page/heartbeat/' . PROVSTATUS_SLUG;
const PROVSTATUS_TTL = 300;
const PROVSTATUS_RETRY = 60;
const PROVSTATUS_TIMEOUT = 5;

function provstatus_str($v, int $max): string {
    if (!is_string($v)) return '';
    $v = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/u', ' ', $v) ?? '';
    $v = trim((string)preg_replace('/\s+/u', ' ', $v));
    return mb_strlen($v) > $max ? rtrim(mb_substr($v, 0, $max - 1)) . '…' : $v;
}
function provstatus_ts($v): int {
    if (!is_string($v) || $v === '' || strlen($v) > 40) return 0;
    try { $t = (new DateTimeImmutable($v, new DateTimeZone('UTC')))->getTimestamp(); } catch (Throwable $e) { return 0; }
    return $t > 946684800 && $t < 4102444800 ? $t : 0;
}

/** Beide Antworten (JSON-Text) prüfen und auf das Nötige verkleinern → Array oder null (ungültig) */
function provstatus_parse(string $pageJson, string $hbJson): ?array {
    if ($pageJson === '' || $hbJson === '' || strlen($pageJson) > 1048576 || strlen($hbJson) > 1048576) return null;
    $p = json_decode($pageJson, true, 16);
    $h = json_decode($hbJson, true, 16);
    if (!is_array($p) || !is_array($h) || !isset($p['publicGroupList']) || !is_array($p['publicGroupList']) || !is_array($h['heartbeatList'] ?? null)) return null;
    $beats = $h['heartbeatList'];
    $ups = is_array($h['uptimeList'] ?? null) ? $h['uptimeList'] : [];
    $groups = [];
    foreach (array_slice(array_values($p['publicGroupList']), 0, 12) as $g) {
        if (!is_array($g) || !is_array($g['monitorList'] ?? null)) continue;
        $mons = [];
        foreach (array_slice(array_values($g['monitorList']), 0, 40) as $m) {
            if (!is_array($m) || !isset($m['id']) || !is_int($m['id']) || $m['id'] < 0) continue;
            $name = provstatus_str($m['name'] ?? '', 80);
            if ($name === '') continue;
            $list = $beats[(string)$m['id']] ?? null;
            $st = 'unknown';
            if (is_array($list) && $list) {
                $last = end($list);
                $code = is_array($last) ? ($last['status'] ?? null) : null;
                $st = [0 => 'down', 1 => 'up', 2 => 'pending', 3 => 'maintenance'][is_int($code) ? $code : -1] ?? 'unknown';
            }
            $u = $ups[$m['id'] . '_24'] ?? null;
            $mons[] = ['name' => $name, 'status' => $st, 'up24' => is_int($u) || is_float($u) ? round(max(0.0, min(1.0, (float)$u)) * 100, 2) : null];
        }
        if ($mons) $groups[] = ['name' => provstatus_str($g['name'] ?? '', 60) ?: 'Allgemein', 'monitors' => $mons];
    }
    if (!$groups) return null;
    $inc = [];
    foreach (array_slice(is_array($p['incidents'] ?? null) ? array_values($p['incidents']) : [], 0, 5) as $i) {
        if (!is_array($i)) continue;
        $title = provstatus_str($i['title'] ?? '', 120);
        if ($title === '') continue;
        $cd = (string)($i['createdDate'] ?? '');
        $inc[] = ['title' => $title, 'text' => provstatus_str($i['content'] ?? '', 300), 'since' => provstatus_ts($cd)];
    }
    $mt = [];
    foreach (array_slice(is_array($p['maintenanceList'] ?? null) ? array_values($p['maintenanceList']) : [], 0, 5) as $w) {
        if (!is_array($w)) continue;
        $title = provstatus_str($w['title'] ?? '', 120);
        if ($title !== '') $mt[] = ['title' => $title];
    }
    return ['groups' => $groups, 'incidents' => $inc, 'maintenance' => $mt];
}

/** Eine Abfrage ohne Zwischenspeicher → geprüfte Daten oder null. $fetch(url): net_fetch-förmige Antwort (Tests). */
function provstatus_fetch(?callable $fetch = null): ?array {
    $get = function (string $url) use ($fetch): ?string {
        $r = $fetch ? (array)$fetch($url)
            : net_fetch($url, ['timeout' => PROVSTATUS_TIMEOUT, 'connect' => 3, 'redirects' => 0, 'max' => 1048576, 'headers' => ['Accept: application/json'], 'agent' => 'GhostNode/1 (+https://ghostnode-labs.dev; Status-Karte)']);
        return (int)($r['code'] ?? 0) === 200 ? (string)($r['body'] ?? '') : null;
    };
    $a = $get(PROVSTATUS_URL);
    if ($a === null) return null;
    $b = $get(PROVSTATUS_HB_URL);
    if ($b === null) return null;
    return provstatus_parse($a, $b);
}

/** Daten mit Zwischenspeicher → ['data' => ?array, 'stale' => bool, 'at' => int]. data = null: nie etwas erhalten. */
function provstatus_get(?callable $fetch = null, ?int $now = null): array {
    $now = $now ?? time();
    $c = json_decode(setting('providerstatus_cache', ''), true);
    $c = is_array($c) ? $c : [];
    $data = is_array($c['d'] ?? null) ? $c['d'] : null;
    $t = (int)($c['t'] ?? 0);
    if ($data && $t > $now - PROVSTATUS_TTL) return ['data' => $data, 'stale' => false, 'at' => $t];
    if ((int)($c['fail'] ?? 0) > $now - PROVSTATUS_RETRY) return ['data' => $data, 'stale' => $data !== null, 'at' => $t];
    $new = null;
    try { $new = provstatus_fetch($fetch); } catch (Throwable $e) { $new = null; }
    if ($new) {
        set_setting('providerstatus_cache', json_encode(['t' => $now, 'd' => $new], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return ['data' => $new, 'stale' => false, 'at' => $now];
    }
    set_setting('providerstatus_cache', json_encode(['t' => $t, 'd' => $data, 'fail' => $now], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return ['data' => $data, 'stale' => $data !== null, 'at' => $t];
}

/** Gesamtzustand: ok | warn (Störung oder Meldung) | down (alles gestört) | maint | unknown */
function provstatus_level(array $d): string {
    $all = []; foreach ($d['groups'] as $g) foreach ($g['monitors'] as $m) $all[] = $m['status'];
    $n = count($all); $down = count(array_filter($all, fn($s) => $s === 'down'));
    if ($d['maintenance'] || in_array('maintenance', $all, true)) return 'maint';
    if ($down > 0) return $down >= $n ? 'down' : 'warn';
    if ($d['incidents'] || in_array('pending', $all, true)) return 'warn';
    return count(array_filter($all, fn($s) => $s === 'up')) === $n ? 'ok' : 'unknown';
}
const PROVSTATUS_LEVELS = [
    'ok' => ['✔', 'Alles bei MC-HOST24 in Betrieb'], 'warn' => ['▲', 'Störung bei MC-HOST24'], 'down' => ['✖', 'Störung bei MC-HOST24'],
    'maint' => ['🛠', 'Wartung bei MC-HOST24'], 'unknown' => ['?', 'Status von MC-HOST24 unbekannt'],
];
const PROVSTATUS_MON_TXT = ['up' => ['✔', 'in Betrieb'], 'down' => ['✖', 'gestört'], 'pending' => ['▲', 'wird geprüft'], 'maintenance' => ['🛠', 'Wartung'], 'unknown' => ['?', 'unbekannt']];

/** Nur Zusammenfassung für status.php?format=json */
function provstatus_summary(?array $res = null): array {
    $res = $res ?? provstatus_get();
    $d = $res['data'] ?? null;
    if (!$d) return ['name' => 'MC-HOST24', 'available' => false];
    $all = []; foreach ($d['groups'] as $g) foreach ($g['monitors'] as $m) $all[] = $m['status'];
    return ['name' => 'MC-HOST24', 'available' => true, 'stale' => !empty($res['stale']), 'level' => provstatus_level($d), 'monitors' => count($all),
        'down' => count(array_filter($all, fn($s) => $s === 'down')), 'incidents' => count($d['incidents']), 'checked' => (int)($res['at'] ?? 0)];
}

/** Fremder Text: escaped und von der Seitenübersetzung ausgenommen */
function provstatus_ext(string $t, string $tag = 'span'): string { return '<' . $tag . ' data-no-i18n>' . e($t) . '</' . $tag . '>'; }

/** Karte als HTML; jeder feste Text steht in einem eigenen Element (Seitenübersetzung). */
function provstatus_card_html(?array $res = null): string {
    $res = $res ?? provstatus_get();
    $link = '<a href="' . PROVSTATUS_PAGE . '" target="_blank" rel="noopener noreferrer"><span>Volle Statusseite von MC-HOST24</span></a>';
    $h = '<section class="st-card sz-l ps-card" aria-labelledby="st-h-prov"><h2 id="st-h-prov">Provider: MC-HOST24</h2>';
    $d = $res['data'] ?? null;
    if (!$d) return $h . '<p class="ps-muted">Status von MC-HOST24 gerade nicht abrufbar</p><p class="ps-foot">' . $link . '</p></section>';
    $lv = provstatus_level($d);
    [$ic, $txt] = PROVSTATUS_LEVELS[$lv];
    $h .= '<p class="ps-line"><span class="ps-pill ps-' . $lv . '" role="status"><span aria-hidden="true">' . gn_sym((string)$ic) . '</span><span>' . $txt . '</span></span>';
    if (!empty($res['stale'])) $h .= '<span class="ps-muted">veraltet – Abruf gerade nicht möglich</span>';
    $h .= '</p>';
    foreach ($d['incidents'] as $i) {
        $h .= '<div class="ps-evt"><span aria-hidden="true">▲</span> <b>' . provstatus_ext($i['title']) . '</b>'
            . ($i['since'] ? ' <span class="ps-muted"><span>seit</span> ' . provstatus_ext(date('d.m.Y H:i', $i['since']) . ' Uhr') . '</span>' : '')
            . ($i['text'] !== '' ? '<p>' . provstatus_ext($i['text']) . '</p>' : '') . '</div>';
    }
    foreach ($d['maintenance'] as $w) $h .= '<div class="ps-evt"><span aria-hidden="true">' . gn_ui('werkzeug') . '</span> <b>' . provstatus_ext($w['title']) . '</b></div>';
    $h .= '<div class="ps-groups">';
    foreach ($d['groups'] as $g) {
        $h .= '<div><h3 class="ps-group">' . provstatus_ext($g['name']) . '</h3><ul class="ps-list">';
        foreach ($g['monitors'] as $m) {
            [$mi, $mt] = PROVSTATUS_MON_TXT[$m['status']];
            $h .= '<li class="ps-mon ps-m-' . $m['status'] . '"><span class="ps-name">' . provstatus_ext($m['name']) . '</span><span class="ps-st"><span aria-hidden="true">' . gn_sym((string)$mi) . '</span> <span>' . $mt . '</span></span>'
                . '<span class="ps-up">' . ($m['up24'] !== null ? provstatus_ext(number_format($m['up24'], 1, ',', '') . ' %') . ' <span>24 h</span>' : '–') . '</span></li>';
        }
        $h .= '</ul></div>';
    }
    $h .= '</div><p class="ps-foot">' . (($res['at'] ?? 0) > 0 ? '<span>Stand:</span> ' . provstatus_ext(date('d.m.Y H:i', (int)$res['at']) . ' Uhr') . ' · ' : '') . $link . '</p></section>';
    return $h;
}
