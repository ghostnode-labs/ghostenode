<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Discord-Serverkarte für die Startseite (index.php). Eigene Umsetzung.
 * Quelle: das öffentliche Server-Widget von Discord (GET /api/guilds/<id>/widget.json, nur gelesen zur Orientierung; Felder: id, name,
 * instant_invite, presence_count, channels[], members[]). Der Abruf läuft auf dem Server (net_fetch, SSRF-Schutz) – der Besucher
 * sendet nichts an Discord (CLOUD Act: US-Anbieter), es sei denn, er klickt selbst auf „Live-Widget von Discord laden“ (Zwei-Klick, assets/js/dcwidget.js).
 *
 * Abruf: Timeout ≤ 5 s, höchstens 256 KB, keine Weiterleitungen. Antwort streng geprüft (nur erwartete Felder, Texte gekürzt, Status per Whitelist,
 * Zahlen begrenzt, Einladungsadresse nur discord.com/invite/… oder discord.gg/…). Zwischenspeicher 5 Minuten (Einstellung „dcwidget_cache“);
 * bei Fehler (auch Rate-Limit-/„blocked“-Antwort) gilt der letzte Stand als „veraltet“, ein Fehlschlag wird 60 s lang nicht wiederholt.
 * Avatare werden nicht geladen (kein eigener Bilder-Proxy für Discord-Avatare) – es gibt Initialen-Kreise.
 */
require_once __DIR__ . '/../core/netguard.php';

const DCWIDGET_GUILD = '1571517746439528529';   // überschreibbar: Einstellung „dcwidget_guild“
const DCWIDGET_TTL = 300;
const DCWIDGET_RETRY = 60;
const DCWIDGET_TIMEOUT = 5;
const DCWIDGET_STATUS = ['online' => ['●', 'online'], 'idle' => ['◐', 'abwesend'], 'dnd' => ['⛔', 'nicht stören']];
const DCWIDGET_SHOW = 12;

function dcwidget_guild(): string {
    $g = trim(setting('dcwidget_guild', ''));
    return preg_match('/^\d{15,22}$/', $g) ? $g : DCWIDGET_GUILD;
}
function dcwidget_url(?string $guild = null): string { return 'https://discord.com/api/guilds/' . ($guild ?? dcwidget_guild()) . '/widget.json'; }

function dcwidget_str($v, int $max): string {
    if (!is_string($v)) return '';
    $v = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/u', ' ', $v) ?? '';
    $v = trim((string)preg_replace('/\s+/u', ' ', $v));
    return mb_strlen($v) > $max ? rtrim(mb_substr($v, 0, $max - 1)) . '…' : $v;
}
function dcwidget_invite($v): string {
    return is_string($v) && strlen($v) <= 120 && preg_match('#^https://(discord\.com/invite|discord\.gg)/[A-Za-z0-9-]+$#', $v) ? $v : '';
}
function dcwidget_id($v): string { return (is_string($v) || is_int($v)) && preg_match('/^\d{1,22}$/', (string)$v) ? (string)$v : ''; }

/** Antwort prüfen und verkleinern → Array oder null (ungültig, auch Sperr-Antworten wie {"code":0,"message":"You are being blocked…"}) */
function dcwidget_parse(string $json): ?array {
    if ($json === '' || strlen($json) > 262144) return null;
    $d = json_decode($json, true, 12);
    if (!is_array($d) || isset($d['code']) || !isset($d['name'], $d['id'])) return null;
    $name = dcwidget_str($d['name'], 100);
    if ($name === '' || dcwidget_id($d['id']) === '') return null;
    $chan = [];
    foreach (array_slice(is_array($d['channels'] ?? null) ? array_values($d['channels']) : [], 0, 30) as $c) {
        if (!is_array($c) || ($id = dcwidget_id($c['id'] ?? '')) === '') continue;
        $n = dcwidget_str($c['name'] ?? '', 60);
        if ($n !== '') $chan[$id] = $n;
    }
    $members = [];
    foreach (array_slice(is_array($d['members'] ?? null) ? array_values($d['members']) : [], 0, 100) as $m) {
        if (!is_array($m)) continue;
        $st = (string)($m['status'] ?? '');
        $n = dcwidget_str($m['username'] ?? '', 40);
        if ($n === '' || !isset(DCWIDGET_STATUS[$st])) continue;
        $members[] = ['name' => $n, 'status' => $st, 'voice' => $chan[dcwidget_id($m['channel_id'] ?? '')] ?? ''];
    }
    $pc = $d['presence_count'] ?? null;
    return ['name' => $name, 'invite' => dcwidget_invite($d['instant_invite'] ?? ''), 'online' => max(0, min(1000000, is_int($pc) ? $pc : count($members))), 'members' => $members];
}

function dcwidget_fetch(?callable $fetch = null): ?array {
    $url = dcwidget_url();
    $r = $fetch ? (array)$fetch($url)
        : net_fetch($url, ['timeout' => DCWIDGET_TIMEOUT, 'connect' => 3, 'redirects' => 0, 'max' => 262144, 'headers' => ['Accept: application/json'], 'agent' => 'GhostNode/1 (+https://ghostnode-labs.dev; Discord-Karte)']);
    if ((int)($r['code'] ?? 0) !== 200) return null;
    return dcwidget_parse((string)($r['body'] ?? ''));
}

/** → ['data' => ?array, 'stale' => bool, 'at' => int] */
function dcwidget_get(?callable $fetch = null, ?int $now = null): array {
    $now = $now ?? time();
    $c = json_decode(setting('dcwidget_cache', ''), true);
    $c = is_array($c) ? $c : [];
    $data = is_array($c['d'] ?? null) ? $c['d'] : null;
    $t = (int)($c['t'] ?? 0);
    if ($data && $t > $now - DCWIDGET_TTL) return ['data' => $data, 'stale' => false, 'at' => $t];
    if ((int)($c['fail'] ?? 0) > $now - DCWIDGET_RETRY) return ['data' => $data, 'stale' => $data !== null, 'at' => $t];
    $new = null;
    try { $new = dcwidget_fetch($fetch); } catch (Throwable $e) { $new = null; }
    $f = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    if ($new) { set_setting('dcwidget_cache', json_encode(['t' => $now, 'd' => $new], $f)); return ['data' => $new, 'stale' => false, 'at' => $now]; }
    set_setting('dcwidget_cache', json_encode(['t' => $t, 'd' => $data, 'fail' => $now], $f));
    return ['data' => $data, 'stale' => $data !== null, 'at' => $t];
}

/** Karte als HTML. $join = Rückfall-Link (LANDING_LINKS['discord']). Fremde Texte escaped und von der Seitenübersetzung ausgenommen. */
function dcwidget_card_html(string $join, ?array $res = null): string {
    $res = $res ?? dcwidget_get();
    $d = $res['data'] ?? null;
    $e = fn(string $s) => '<span data-no-i18n>' . e($s) . '</span>';
    $link = ($d['invite'] ?? '') !== '' ? $d['invite'] : $join;
    $h = '<section class="dc-card sz-xl" id="discord" aria-labelledby="dcTitle"><h3 id="dcTitle" class="dc-title">' . gn_ui('chat') . ' ' . ($d ? $e($d['name']) : 'Discord-Server') . '</h3>';
    if (!$d) {
        $h .= '<p class="dc-muted">Server-Status gerade nicht abrufbar.</p>';
    } else {
        $h .= '<p class="dc-line"><span class="dc-pill"><span aria-hidden="true">●</span> <span>' . (int)$d['online'] . '</span> <span>online</span></span>';
        if (!empty($res['stale'])) $h .= '<span class="dc-muted">veraltet – Abruf gerade nicht möglich</span>';
        $h .= '</p>';
        $online = $d['members']; $voice = [];
        foreach ($online as $m) if ($m['voice'] !== '') $voice[$m['voice']][] = $m['name'];
        if ($online) {
            $h .= '<ul class="dc-list">';
            foreach (array_slice($online, 0, DCWIDGET_SHOW) as $m) {
                [$ic, $tx] = DCWIDGET_STATUS[$m['status']];
                $ini = mb_strtoupper(mb_substr($m['name'], 0, 1));
                $h .= '<li class="dc-m dc-s-' . $m['status'] . '"><span class="dc-av" aria-hidden="true">' . e($ini) . '</span><span class="dc-name">' . $e($m['name']) . '</span>'
                    . '<span class="dc-st"><span aria-hidden="true">' . gn_sym((string)$ic) . '</span> <span>' . $tx . '</span></span></li>';
            }
            $h .= '</ul>';
            if (count($online) > DCWIDGET_SHOW) $h .= '<p class="dc-muted">+ ' . (count($online) - DCWIDGET_SHOW) . ' <span>weitere online</span></p>';
        }
        foreach ($voice as $ch => $names) {
            $h .= '<p class="dc-voice"><span aria-hidden="true">' . gn_ui('ton') . '</span> ' . $e($ch) . ': ' . $e(implode(', ', array_slice($names, 0, 8))) . '</p>';
        }
    }
    $h .= '<p class="dc-join"><a class="btn" href="' . e($link) . '" target="_blank" rel="noopener noreferrer">Discord beitreten</a></p>';
    $h .= '<div class="dc-live" data-dc-live data-guild="' . e(dcwidget_guild()) . '"><p class="dc-note">Lädt Inhalte von Discord (US-Anbieter, CLOUD Act) – dabei wird deine IP-Adresse an Discord übertragen.</p>'
        . '<button type="button" class="btn" data-dc-load>Live-Widget von Discord laden</button></div></section>';
    return $h;
}
