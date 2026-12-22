<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Fur Affinity – Status (Karte auf der Medien-Seite, SFW und NSFW, und im Furry Hub). Eigene Umsetzung.
 * Quelle: die öffentliche, nur lesende Status-API von Fur Affinity (OpenAPI-Schema: https://status.furaffinity.net/api/v1/schema/?format=json,
 * nur gelesen zur Orientierung). Ein einziger Abruf GET /api/v1/status/ liefert alles Nötige: overall_status, monitors[], active_incidents[],
 * active_maintenance[], active_alerts[] – darum kein zweiter Abruf. Es werden keine Nutzerdaten gesendet (kein Cookie, kein Konto, keine IP-Weitergabe
 * außer der des Servers).
 *
 * Abruf: net_fetch (SSRF-Schutz), Timeout ≤ 5 s, höchstens 1 MB, keine Weiterleitungen. Antwort streng geprüft (nur erwartete Felder, Texte gekürzt,
 * Statuswerte per Whitelist, Zahlen begrenzt). Zwischenspeicher 5 Minuten (Einstellung „fastatus_cache“); bei Fehler gilt der letzte Stand als „veraltet“,
 * ein Fehlschlag wird 60 s lang nicht wiederholt (die Seite soll nie mehrfach auf eine tote Quelle warten).
 */
require_once __DIR__ . '/../core/netguard.php';

const FASTATUS_URL = 'https://status.furaffinity.net/api/v1/status/';
const FASTATUS_PAGE = 'https://status.furaffinity.net';
const FASTATUS_TTL = 300;        // Sekunden frisch
const FASTATUS_RETRY = 60;       // Sekunden Pause nach einem Fehlschlag
const FASTATUS_TIMEOUT = 5;      // Sekunden je Abruf (gesamt)
const FASTATUS_MON = ['up', 'down', 'unknown', 'maintenance'];
const FASTATUS_INC = ['investigating', 'identified', 'monitoring', 'resolved'];

function fastatus_str($v, int $max): string {
    if (!is_string($v)) return '';
    $v = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/u', ' ', $v) ?? '';
    $v = trim((string)preg_replace('/\s+/u', ' ', $v));
    return mb_strlen($v) > $max ? rtrim(mb_substr($v, 0, $max - 1)) . '…' : $v;
}
function fastatus_ts($v): int {
    if (!is_string($v) || $v === '' || strlen($v) > 40) return 0;
    try { $t = (new DateTimeImmutable($v))->getTimestamp(); } catch (Throwable $e) { return 0; }
    return $t > 946684800 && $t < 4102444800 ? $t : 0;   // 2000 … 2100
}
function fastatus_pct($v): ?float {
    if (!is_int($v) && !is_float($v)) return null;
    return round(max(0.0, min(100.0, (float)$v)), 2);
}

/** Antwort prüfen und auf das Nötige verkleinern → Array oder null (ungültig) */
function fastatus_parse(string $json): ?array {
    if ($json === '' || strlen($json) > 1048576) return null;
    $d = json_decode($json, true, 16);
    if (!is_array($d) || !isset($d['overall_status'], $d['monitors']) || !is_array($d['monitors'])) return null;
    $overall = (string)$d['overall_status'];
    if (!in_array($overall, FASTATUS_MON, true)) return null;
    $mons = [];
    foreach (array_slice(array_values($d['monitors']), 0, 40) as $m) {
        if (!is_array($m)) continue;
        $name = fastatus_str($m['name'] ?? '', 80);
        $st = (string)($m['status'] ?? '');
        if ($name === '' || !in_array($st, FASTATUS_MON, true)) continue;
        $g = is_array($m['group'] ?? null) ? $m['group'] : [];
        $mons[] = ['name' => $name, 'status' => $st, 'group' => fastatus_str($g['name'] ?? '', 60) ?: 'Allgemein',
            'order' => max(-1000, min(1000, (int)($g['order'] ?? 0))), 'up24' => fastatus_pct($m['uptime_24h'] ?? null), 'up72' => fastatus_pct($m['uptime_72h'] ?? null), 'up7d' => fastatus_pct($m['uptime_7d'] ?? null)];
    }
    if (!$mons) return null;
    $inc = [];
    foreach (array_slice(is_array($d['active_incidents'] ?? null) ? array_values($d['active_incidents']) : [], 0, 5) as $i) {
        if (!is_array($i)) continue;
        $title = fastatus_str($i['title'] ?? '', 120);
        $st = (string)($i['status'] ?? '');
        if ($title === '' || !in_array($st, FASTATUS_INC, true) || $st === 'resolved') continue;
        $inc[] = ['title' => $title, 'status' => $st, 'since' => fastatus_ts($i['started_at'] ?? null), 'text' => fastatus_str($i['description'] ?? '', 240)];
    }
    $mt = [];
    foreach (array_slice(is_array($d['active_maintenance'] ?? null) ? array_values($d['active_maintenance']) : [], 0, 5) as $w) {
        if (!is_array($w)) continue;
        $title = fastatus_str($w['title'] ?? '', 120);
        if ($title === '' || !empty($w['is_completed'])) continue;
        $mt[] = ['title' => $title, 'from' => fastatus_ts($w['start_time'] ?? null), 'to' => fastatus_ts($w['end_time'] ?? null), 'text' => fastatus_str($w['description'] ?? '', 240)];
    }
    $al = [];
    foreach (array_slice(is_array($d['active_alerts'] ?? null) ? array_values($d['active_alerts']) : [], 0, 3) as $a) {
        if (!is_array($a)) continue;
        $title = fastatus_str($a['title'] ?? '', 120);
        $ty = (string)($a['alert_type'] ?? 'info');
        if ($title === '' || (array_key_exists('is_active', $a) && !$a['is_active'])) continue;
        $al[] = ['title' => $title, 'type' => in_array($ty, ['info', 'warning', 'critical'], true) ? $ty : 'info'];
    }
    return ['overall' => $overall, 'generated' => fastatus_ts($d['generated_at'] ?? null), 'monitors' => $mons, 'incidents' => $inc, 'maintenance' => $mt, 'alerts' => $al];
}

/** Eine Abfrage ohne Zwischenspeicher → geprüfte Daten oder null. $fetch(url): net_fetch-förmige Antwort (Tests). */
function fastatus_fetch(?callable $fetch = null): ?array {
    $hdr = ['Accept: application/json'];
    $r = $fetch ? (array)$fetch(FASTATUS_URL)
        : net_fetch(FASTATUS_URL, ['timeout' => FASTATUS_TIMEOUT, 'connect' => 3, 'redirects' => 0, 'max' => 1048576, 'headers' => $hdr, 'agent' => 'GhostNode/1 (+https://ghostnode-labs.dev; Status-Karte)']);
    if ((int)($r['code'] ?? 0) !== 200) return null;
    return fastatus_parse((string)($r['body'] ?? ''));
}

/**
 * Daten mit Zwischenspeicher → ['data' => ?array, 'stale' => bool, 'at' => int (Zeitpunkt des Abrufs)]. data = null: nie etwas erhalten.
 */
function fastatus_get(?callable $fetch = null, ?int $now = null): array {
    $now = $now ?? time();
    $c = json_decode(setting('fastatus_cache', ''), true);
    $c = is_array($c) ? $c : [];
    $data = is_array($c['d'] ?? null) ? $c['d'] : null;
    $t = (int)($c['t'] ?? 0);
    if ($data && $t > $now - FASTATUS_TTL) return ['data' => $data, 'stale' => false, 'at' => $t];
    if ((int)($c['fail'] ?? 0) > $now - FASTATUS_RETRY) return ['data' => $data, 'stale' => $data !== null, 'at' => $t];   // gerade erst gescheitert
    $new = null;
    try { $new = fastatus_fetch($fetch); } catch (Throwable $e) { $new = null; }
    if ($new) {
        set_setting('fastatus_cache', json_encode(['t' => $now, 'd' => $new], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return ['data' => $new, 'stale' => false, 'at' => $now];
    }
    set_setting('fastatus_cache', json_encode(['t' => $t, 'd' => $data, 'fail' => $now], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    return ['data' => $data, 'stale' => $data !== null, 'at' => $t];
}

/** Gesamtzustand für die Anzeige: ok | warn | down | maint | unknown (Text und Symbol kommen dazu – nie nur Farbe) */
function fastatus_level(array $d): string {
    $down = count(array_filter($d['monitors'], fn($m) => $m['status'] === 'down'));
    if ($d['overall'] === 'maintenance' || $d['maintenance']) return 'maint';
    if ($down > 0) return $down >= count($d['monitors']) ? 'down' : 'warn';
    if ($d['incidents']) return 'warn';
    return $d['overall'] === 'up' ? 'ok' : 'unknown';
}
const FASTATUS_LEVELS = ['ok' => ['✔', 'läuft'], 'warn' => ['▲', 'gestört'], 'down' => ['✖', 'ausgefallen'], 'maint' => ['🛠', 'Wartung'], 'unknown' => ['?', 'unbekannt']];
const FASTATUS_MON_TXT = ['up' => ['✔', 'läuft'], 'down' => ['✖', 'ausgefallen'], 'maintenance' => ['🛠', 'Wartung'], 'unknown' => ['?', 'unbekannt']];
const FASTATUS_INC_TXT = ['investigating' => 'wird untersucht', 'identified' => 'Ursache gefunden', 'monitoring' => 'wird beobachtet'];

/** UTC-Zeitstempel → deutsche Ortszeit der Seite (Europe/Berlin), wie sonst auf der Seite */
function fastatus_time(int $ts): string { return $ts > 0 ? date('d.m.Y H:i', $ts) . ' Uhr' : ''; }

/** Fremder Text (Englisch, von Fur Affinity): escaped und von der Seitenübersetzung ausgenommen */
function fastatus_ext(string $t, string $tag = 'span'): string { return '<' . $tag . ' data-no-i18n>' . e($t) . '</' . $tag . '>'; }

/**
 * Karte als HTML. $style: 'cm' (Medien SFW, Klasse cm-card), 'panel' (Medien NSFW), 'fh' (Furry Hub). Alle fremden Texte escaped.
 * Jeder feste Text steht in einem eigenen Element, damit die Seitenübersetzung (site.tsv) ihn einzeln findet.
 */
function fastatus_card_html(?array $res = null, string $style = 'cm'): string {
    $res = $res ?? fastatus_get();
    $cls = ['cm' => 'cm-card sz-m', 'panel' => 'panel sz-m', 'fh' => 'fh-card'][$style] ?? 'cm-card sz-m';
    $id = 'faTitle' . preg_replace('/[^a-z]/', '', $style);
    $link = '<a href="' . FASTATUS_PAGE . '" target="_blank" rel="noopener noreferrer">Status-Seite</a>';
    $h = '<section class="' . $cls . ' fa-card" aria-labelledby="' . $id . '"><h2 id="' . $id . '" class="fa-title">Fur Affinity – Status</h2>';
    $d = $res['data'] ?? null;
    if (!$d) return $h . '<p class="fa-muted">Status gerade nicht abrufbar.</p><p class="fa-foot">' . $link . '</p></section>';
    $lv = fastatus_level($d);
    [$ic, $txt] = FASTATUS_LEVELS[$lv];
    $h .= '<p class="fa-line"><span class="fa-pill fa-' . $lv . '"><span aria-hidden="true">' . gn_sym((string)$ic) . '</span><span>' . $txt . '</span></span>';
    if (!empty($res['stale'])) $h .= '<span class="fa-stale">veraltet – Abruf gerade nicht möglich</span>';
    $h .= '</p>';
    foreach ($d['alerts'] as $a) $h .= '<p class="fa-note"><span aria-hidden="true">' . gn_ui('glocke') . '</span> ' . fastatus_ext($a['title']) . '</p>';
    foreach ($d['incidents'] as $i) {
        $h .= '<div class="fa-evt"><span aria-hidden="true">▲</span> <b>' . fastatus_ext($i['title']) . '</b> <span class="fa-muted"><span>' . FASTATUS_INC_TXT[$i['status']] . '</span>'
            . ($i['since'] ? ' · <span>seit</span> ' . fastatus_ext(fastatus_time($i['since'])) : '') . '</span></div>';
    }
    foreach ($d['maintenance'] as $w) {
        $h .= '<div class="fa-evt"><span aria-hidden="true">' . gn_ui('werkzeug') . '</span> <b>' . fastatus_ext($w['title']) . '</b> <span class="fa-muted">'
            . ($w['from'] ? fastatus_ext(fastatus_time($w['from'])) : '') . ($w['to'] ? ' <span>bis</span> ' . fastatus_ext(fastatus_time($w['to'])) : '') . '</span></div>';
    }
    $groups = [];
    foreach ($d['monitors'] as $m) $groups[$m['order'] . '|' . $m['group']][] = $m;
    ksort($groups, SORT_NATURAL);
    foreach ($groups as $key => $list) {
        $h .= '<h3 class="fa-group">' . fastatus_ext(substr($key, strpos($key, '|') + 1)) . '</h3><ul class="fa-list">';
        foreach ($list as $m) {
            [$mi, $mt] = FASTATUS_MON_TXT[$m['status']];
            $h .= '<li class="fa-mon fa-m-' . $m['status'] . '"><span class="fa-name">' . fastatus_ext($m['name']) . '</span><span class="fa-st"><span aria-hidden="true">' . gn_sym((string)$mi) . '</span> <span>' . $mt . '</span></span>'
                . '<span class="fa-up">' . ($m['up24'] !== null ? fastatus_ext(number_format($m['up24'], 1, ',', '') . ' %') . ' <span>24 h</span>' : '–') . '</span></li>';
        }
        $h .= '</ul>';
    }
    $stand = fastatus_time((int)($d['generated'] ?: ($res['at'] ?? 0)));
    $h .= '<p class="fa-foot">' . ($stand !== '' ? '<span>Stand:</span> ' . fastatus_ext($stand) . ' · ' : '') . $link . '</p></section>';
    return $h;
}
