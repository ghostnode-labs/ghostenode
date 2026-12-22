<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 9.6: eigene F-Droid-Paketquelle – nur LESEN, was der Server veröffentlicht hat (fdroid/status.json + fdroid/repo/index-v2.json).
 * Erzeugt und signiert wird die Quelle ausschließlich auf dem Server: „ghostnode fdroid init|update“ (server/ghostnode-root.sh,
 * Block gn-fdroid). Die Webseite kennt weder Schlüssel noch Passwort; der Fingerabdruck ist öffentlich (er gehört in den QR-Code).
 * Benutzt von: fdroid.php (Seite), inc/modules/mkstart.php (Karte in „⭐ Start / Hauptdownloads“), inc/admin/fdroid_card.php (Admin → Server).
 * Aufbau von index-v2.json nach der Doku von fdroidserver (gitlab.com/fdroid/fdroidserver, „index-v2“) – eigene Umsetzung.
 */
require_once APP_ROOT . '/inc/core/common.php';

const FD_INDEX_MAX = 8388608;     // größter Index, der gelesen wird (8 MB)
const FD_STATUS_MAX = 65536;
const FD_LANGS = ['de-DE', 'de', 'en-US', 'en'];
/** Anti-Features → deutscher Hinweis (öffentlich: 🔞 nur „***“) */
const FD_ANTI = ['NSFW' => '18+ ***', 'NonFreeNet' => 'nicht freier Netzdienst', 'Tracking' => 'Tracking', 'Ads' => 'Werbung', 'NonFreeDep' => 'nicht freie Abhängigkeit',
    'KnownVuln' => 'bekannte Lücke', 'ApplicationDebuggable' => 'Debug-Version'];

function fd_dir(): string { return defined('FDROID_DIR') ? (string)FDROID_DIR : APP_ROOT . '/fdroid'; }

/** kleine Datei lesen (null bei Fehler/zu groß) */
function fd_read(string $f, int $max): ?string {
    if (!is_file($f) || !is_readable($f)) return null;
    $s = @filesize($f);
    if ($s === false || $s <= 0 || $s > $max) return null;
    $raw = @file_get_contents($f, false, null, 0, $max);
    return is_string($raw) ? $raw : null;
}

/** lokalisierter Text aus index-v2 ({"de-DE": …, "en-US": …} oder Zeichenkette) */
function fd_l10n(mixed $v, int $max = 300): string {
    if (is_array($v)) {
        $pick = null;
        foreach (FD_LANGS as $l) if (isset($v[$l]) && is_string($v[$l])) { $pick = $v[$l]; break; }
        if ($pick === null) foreach ($v as $x) if (is_string($x)) { $pick = $x; break; }
        $v = $pick;
    }
    if (!is_string($v)) return '';
    $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '');
    return mb_substr($v, 0, $max);
}

/** Apps aus index-v2.json (geprüft, neueste Version je App) */
function fd_parse_index(array $j): array {
    $apps = [];
    foreach ((array)($j['packages'] ?? []) as $id => $p) {
        if (!is_string($id) || !preg_match('/^[a-zA-Z][a-zA-Z0-9_]*(\.[a-zA-Z0-9_]+){1,8}$/D', $id) || !is_array($p)) continue;
        $best = null; $count = 0;
        foreach ((array)($p['versions'] ?? []) as $v) {
            if (!is_array($v)) continue;
            $m = is_array($v['manifest'] ?? null) ? $v['manifest'] : [];
            $code = (int)($m['versionCode'] ?? 0); $name = (string)($m['versionName'] ?? '');
            if ($code <= 0 || !preg_match('/^[0-9A-Za-z._+-]{1,40}$/D', $name)) continue;
            $count++;
            if ($best && $best['code'] >= $code) continue;
            $f = is_array($v['file'] ?? null) ? $v['file'] : [];
            $af = [];
            foreach (array_keys((array)($v['antiFeatures'] ?? [])) as $k) if (is_string($k) && preg_match('/^[A-Za-z]{2,40}$/', $k)) $af[] = $k;
            $best = ['code' => $code, 'version' => $name, 'size' => max(0, (int)($f['size'] ?? 0)), 'added' => intdiv(max(0, (int)($v['added'] ?? 0)), 1000), 'anti' => $af];
        }
        if (!$best) continue;
        $md = is_array($p['metadata'] ?? null) ? $p['metadata'] : [];
        $af = $best['anti'];
        foreach (array_keys((array)($md['antiFeatures'] ?? [])) as $k) if (is_string($k) && preg_match('/^[A-Za-z]{2,40}$/', $k) && !in_array($k, $af, true)) $af[] = $k;
        $apps[] = ['id' => $id, 'name' => fd_l10n($md['name'] ?? '', 80) ?: $id, 'summary' => fd_l10n($md['summary'] ?? '', 120), 'version' => $best['version'],
            'code' => $best['code'], 'size' => $best['size'], 'added' => $best['added'], 'versions' => $count, 'anti' => $af];
    }
    usort($apps, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return $apps;
}

/**
 * Zustand der veröffentlichten Quelle:
 * published (bool), fingerprint (64 hex, klein), repo_url, add_url (mit ?fingerprint=, für den QR-Code), updated, tool, apps[], index_ok
 */
function fd_info(?string $dir = null): array {
    static $cache = [];
    $dir = $dir ?? fd_dir();
    if (isset($cache[$dir])) return $cache[$dir];
    $out = ['published' => false, 'fingerprint' => '', 'repo_url' => '', 'add_url' => '', 'updated' => 0, 'tool' => '', 'apps' => [], 'index_ok' => false];
    $st = json_decode((string)fd_read($dir . '/status.json', FD_STATUS_MAX), true);
    if (is_array($st)) {
        $fp = strtolower((string)($st['fingerprint'] ?? ''));
        $url = (string)($st['repo_url'] ?? '');
        if (preg_match('/^[0-9a-f]{64}$/D', $fp)) $out['fingerprint'] = $fp;
        if (preg_match('#^https://[a-z0-9]([a-z0-9.-]{0,250}[a-z0-9])?/fdroid/repo$#D', $url)) $out['repo_url'] = $url;
        $out['updated'] = max(0, (int)($st['updated'] ?? 0));
        $tool = (string)($st['tool'] ?? '');
        if (preg_match('/^[0-9.]{1,20}$/D', $tool)) $out['tool'] = $tool;
    }
    $idx = json_decode((string)fd_read($dir . '/repo/index-v2.json', FD_INDEX_MAX), true);
    if (is_array($idx)) { $out['index_ok'] = true; $out['apps'] = fd_parse_index($idx); }
    $out['published'] = $out['fingerprint'] !== '' && $out['repo_url'] !== '' && $out['index_ok'];
    if ($out['published']) $out['add_url'] = $out['repo_url'] . '?fingerprint=' . strtoupper($out['fingerprint']);
    return $cache[$dir] = $out;
}

/** Fingerabdruck lesbar: Viererblöcke, groß */
function fd_fp_pretty(string $fp): string { return trim(chunk_split(strtoupper($fp), 4, ' ')); }

/** deutsche Hinweise zu Anti-Features */
function fd_anti_labels(array $af): array {
    $o = [];
    foreach ($af as $k) $o[] = FD_ANTI[$k] ?? $k;
    return array_values(array_unique($o));
}
