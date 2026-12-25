<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Geschützte Downloads im Marktplatz („Admin-Werkzeuge“ und „weitere Werkzeuge“, Besitzerin 2026-12-25) – eigene Umsetzung.
 *
 * Die Dateien holt der Server als root (server/libexec/ghostnode-admindl.py, „ghostnode admindl“) in einen Ordner außerhalb des Webroots:
 * liste.json (streng geprüft), dateien/<Ordner>/<Datei>, status.json. Die Webseite liest nur.
 *
 * Rechte: „downloads.admin“ (Besitzerin und RootAdmin von selbst, sonst Einzelrecht) → Bereich „admin“; „downloads.extra“ (nur Besitzerin von
 * selbst, sonst Einzelrecht) → Bereich „extra“. Immer mit 2FA-Anmeldung, nie in „Ansicht als Rolle“. Ohne Recht steht nirgends etwas davon:
 * die Seite gibt nichts aus, die Datei-Adresse antwortet wie bei einer unbekannten Kennung. Texte/Übersetzungen nur hier und in
 * inc/data/admindl.tsv (nie im öffentlichen Wörterbuch). Downloads stehen in einer eigenen Liste, im allgemeinen Protokoll nur neutral.
 *
 * Test-Haken: $GLOBALS['__adl_dir'] (Ordner), $GLOBALS['__adl_sink'] / ['__adl_recheck'] (Ausliefern).
 */
require_once __DIR__ . '/../core/userperms.php';

const ADL_DIR = '/var/lib/ghostnode/admindl';
const ADL_LOG = 'admindl_log';
const ADL_LOG_MAX = 200;
const ADL_STREAMS = 3;      // gleichzeitige Abrufe je Konto
const ADL_PER_MIN = 60;     // Abrufe je Konto und Minute (Fortsetzen zählt mit)
/** feste Reihen: Kennung → [Name, Beschreibung] – zusätzliche Reihen bringen Name und Text aus der Liste mit */
const ADL_ROWS = [
    'windows' => ['Admin-App für Windows', 'Server-Verwaltung als Windows-Programm – als Installationsprogramm und als portable Fassung.'],
    'android' => ['Admin-App für Android', 'Server-Verwaltung auf dem Handy (APK zum direkten Installieren).'],
    'wear'    => ['Admin-App für die Uhr', 'Server-Verwaltung auf einer Wear-OS-Uhr (APK).'],
    'edge'    => ['Corsair Xeneon Edge', 'Widgets und Starter für das Xeneon-Edge-Display.'],
    'welt'    => ['Unity-Welt-Panel', 'Admin-Panel für eigene VRChat-Welten als Unity-Paket.'],
];
const ADL_AREAS = ['admin' => 'Admin-Werkzeuge', 'extra' => 'Weitere Werkzeuge'];

// ---------------------------------------------------------------- Rechte

/** Bereiche, die dieses Konto JETZT sehen und laden darf (jedes Mal frisch) */
function adl_areas(?array $u): array {
    if (!$u || empty($u['id']) || !empty($u['preview']) || (isset($u['active']) && !$u['active']) || (function_exists('user_expired') && user_expired($u))) return [];
    if (!twofa_session_2fa($u)) return [];
    $have = uperm_active((int)$u['id']);
    $out = [];
    if (roles_is_owner($u) || in_array('downloads.admin', $have, true)) $out[] = 'admin';
    if (roles_is_real_owner($u) || in_array('downloads.extra', $have, true)) $out[] = 'extra';
    return $out;
}

// ---------------------------------------------------------------- Liste

function adl_dir(): string { return (string)($GLOBALS['__adl_dir'] ?? ADL_DIR); }
function adl_json(string $file): ?array {
    $f = adl_dir() . '/' . $file;
    if (is_link($f) || !is_file($f) || (int)@filesize($f) > 262144) return null;
    $j = json_decode((string)@file_get_contents($f), true);
    return is_array($j) ? $j : null;
}
function adl_text($v, int $max): string { return is_string($v) ? mb_substr(trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $v)), 0, $max) : ''; }

/** Gültige Reihen der Liste (streng geprüft; alles Unpassende fällt weg). null = es gibt (noch) keine lesbare Liste. */
function adl_rows(): ?array {
    $j = adl_json('liste.json');
    if ($j === null || ($j['format'] ?? null) !== 1 || !is_array($j['reihen'] ?? null)) return null;
    $out = []; $ids = [];
    foreach (array_slice($j['reihen'], 0, 30) as $r) {
        if (!is_array($r)) continue;
        $key = $r['reihe'] ?? null; $area = $r['bereich'] ?? null; $dir = $r['ordner'] ?? null; $ver = $r['version'] ?? null;
        if (!is_string($key) || !preg_match('/^[a-z0-9-]{1,32}$/D', $key) || !is_string($area) || !isset(ADL_AREAS[$area])) continue;
        if (!is_string($dir) || !preg_match('/^[a-z0-9][a-z0-9._-]{0,80}$/D', $dir) || str_contains($dir, '..')) continue;
        if (!is_string($ver) || !preg_match('/^\d{1,6}(\.\d{1,6}){0,3}$/D', $ver)) continue;
        $files = [];
        foreach (array_slice(is_array($r['dateien'] ?? null) ? $r['dateien'] : [], 0, 30) as $f) {
            if (!is_array($f)) continue;
            $id = $f['id'] ?? null; $name = $f['name'] ?? null; $size = $f['size'] ?? null; $sha = $f['sha256'] ?? null;
            if (!is_string($id) || !preg_match('/^[a-f0-9]{24}$/D', $id) || isset($ids[$id])) continue;
            if (!is_string($name) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,120}$/D', $name) || str_contains($name, '..')) continue;
            if (!is_int($size) || $size <= 0 || !is_string($sha) || !preg_match('/^[a-f0-9]{64}$/D', $sha)) continue;
            $ids[$id] = true;
            $files[] = ['id' => $id, 'name' => $name, 'size' => $size, 'sha256' => $sha];
        }
        if (!$files) continue;
        if ($area === 'admin' && !isset(ADL_ROWS[$key])) continue;
        [$name, $desc] = $area === 'admin' ? ADL_ROWS[$key] : [adl_text($r['name'] ?? '', 80), adl_text($r['desc'] ?? '', 300)];
        $out[] = ['reihe' => $key, 'bereich' => $area, 'ordner' => $dir, 'version' => $ver, 'datum' => max(0, (int)($r['datum'] ?? 0)),
            'name' => $name !== '' ? $name : $key, 'desc' => $desc, 'dateien' => $files];
    }
    return $out;
}

/** Datei zu einer Kennung → ['name','size','sha256','pfad','bereich'] – nur aus erlaubten Bereichen, nie über einen Namen aus der Anfrage */
function adl_file(array $areas, string $id): ?array {
    if (!$areas || !preg_match('/^[a-f0-9]{24}$/D', $id)) return null;
    foreach (adl_rows() ?? [] as $r) {
        if (!in_array($r['bereich'], $areas, true)) continue;
        foreach ($r['dateien'] as $f) {
            if ($f['id'] !== $id) continue;
            $base = realpath(adl_dir() . '/dateien');
            $path = $base !== false ? $base . '/' . $r['ordner'] . '/' . $f['name'] : '';
            if ($path === '' || is_link($path) || !is_file($path) || realpath($path) !== $path) return null;
            clearstatcache(true, $path);
            if (filesize($path) !== $f['size']) return null;
            return $f + ['pfad' => $path, 'bereich' => $r['bereich']];
        }
    }
    return null;
}

// ---------------------------------------------------------------- Ausliefern

/** → null (unbekannt oder nicht erlaubt – beides gleich) | ['code','headers','file','start','len','name','id','bereich'] */
function adl_serve(?array $u, string $id, string $range = '', string $ifRange = ''): ?array {
    $areas = adl_areas($u);
    if (!$areas || ($f = adl_file($areas, $id)) === null) return null;
    $size = $f['size'];
    $etag = '"' . $f['sha256'] . '"';
    $h = ['Content-Type: application/octet-stream', 'Content-Disposition: attachment; filename="' . $f['name'] . '"', 'X-Content-Type-Options: nosniff',
        'Cache-Control: private, no-store', 'Accept-Ranges: bytes', "Content-Security-Policy: default-src 'none'", 'X-Accel-Buffering: no', 'ETag: ' . $etag];
    if ($ifRange !== '' && trim($ifRange) !== $etag) $range = '';   // RFC 9110: passt If-Range nicht, kommt die ganze Datei
    $start = 0; $end = $size - 1; $code = 200;
    if (preg_match('/^bytes=(\d{0,15})-(\d{0,15})$/D', trim($range), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') $start = max(0, $size - (int)$m[2]);
        else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
        if ($start > $end || $start >= $size) return ['code' => 416, 'headers' => array_merge($h, ['Content-Range: bytes */' . $size]), 'file' => $f['pfad'], 'start' => 0, 'len' => 0, 'name' => $f['name'], 'id' => $id, 'bereich' => $f['bereich']];
        $code = 206;
        $h[] = 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size;
    }
    $len = $end - $start + 1;
    $h[] = 'Content-Length: ' . $len;
    return ['code' => $code, 'headers' => $h, 'file' => $f['pfad'], 'start' => $start, 'len' => $len, 'name' => $f['name'], 'id' => $id, 'bereich' => $f['bereich']];
}

/** Datei stückweise ausgeben (nie ganz im Speicher); $still() etwa alle 5 s – false bricht ab (Recht entzogen) */
function adl_emit(array $r, bool $head, ?callable $still = null): void {
    if (!headers_sent()) { header_remove('Content-Security-Policy'); http_response_code($r['code']); foreach ($r['headers'] as $x) header($x); }
    if ($head || $r['len'] <= 0) return;
    @set_time_limit(0);
    $sink = $GLOBALS['__adl_sink'] ?? null;
    if ($sink === null) while (ob_get_level() > 0) @ob_end_clean();
    $fh = fopen($r['file'], 'rb');
    if (!$fh) return;
    fseek($fh, $r['start']);
    $every = (float)($GLOBALS['__adl_recheck'] ?? 5);
    for ($left = $r['len'], $next = microtime(true) + $every; $left > 0 && !connection_aborted();) {
        if ($still && microtime(true) >= $next) {
            if (!$still()) break;
            $next = microtime(true) + $every;
        }
        $d = fread($fh, (int)min(262144, $left));
        if ($d === false || $d === '') break;
        if ($sink) $sink($d); else { echo $d; flush(); }
        $left -= strlen($d);
    }
    fclose($fh);
}

/** Bremse: höchstens ADL_PER_MIN Abrufe je Minute und ADL_STREAMS gleichzeitig → offene Sperrdatei (bis zum Ende behalten) oder null */
function adl_slot(int $uid) {
    $d = DATA_DIR . '/admindl';
    if (!is_dir($d)) { @mkdir($d, 0700, true); @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n"); }
    $c = @fopen($d . '/' . $uid . '.zahl', 'c+');
    if (!$c) return null;
    flock($c, LOCK_EX);
    [$min, $n] = array_pad(array_map('intval', explode(' ', (string)stream_get_contents($c))), 2, 0);
    $now = intdiv(time(), 60);
    $n = $min === $now ? $n + 1 : 1;
    ftruncate($c, 0); rewind($c); fwrite($c, $now . ' ' . $n); flock($c, LOCK_UN); fclose($c);
    if ($n > ADL_PER_MIN) return null;
    for ($i = 0; $i < ADL_STREAMS; $i++) {
        $fh = fopen($d . '/' . $uid . '-' . $i . '.lock', 'c');
        if ($fh && flock($fh, LOCK_EX | LOCK_NB)) return $fh;
        if ($fh) fclose($fh);
    }
    return null;
}

/** market.php?adl=<Kennung>: beendet die Anfrage immer. Unbekannt, ohne Recht oder ohne Anmeldung: dieselbe 404. */
function adl_request(string $id): void {
    $method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $me = current_user();
    $r = in_array($method, ['GET', 'HEAD'], true) ? adl_serve($me, $id, (string)($_SERVER['HTTP_RANGE'] ?? ''), (string)($_SERVER['HTTP_IF_RANGE'] ?? '')) : null;
    if ($r === null) { http_response_code(404); exit('Nicht gefunden.'); }
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $slot = $method === 'GET' ? adl_slot((int)$me['id']) : null;
    if ($method === 'GET' && $slot === null) { http_response_code(429); header('Retry-After: 30'); exit; }
    if ($method === 'GET' && $r['len'] > 0) adl_logged($me, $r['id'], $r['name'], $r['bereich']);
    // Bereich einmal festgehalten: die offene Datei läuft auch dann zu Ende, wenn inzwischen eine neue Ausgabe die Liste ersetzt hat
    adl_emit($r, $method === 'HEAD', fn() => adl_may_still((int)$me['id'], $r['bereich']));
    exit;
}

/** während des Abrufs (die Anmeldung samt 2FA ist oben geprüft): bestehen Konto und Recht für diesen Bereich noch? */
function adl_may_still(int $uid, string $area): bool {
    $f = user_load($uid);
    if (!$f || empty($f['active']) || (function_exists('user_expired') && user_expired($f))) return false;
    $have = uperm_active($uid);
    if ($area === 'admin') return roles_is_real_owner($f) || roles_is_superuser($f) || in_array('downloads.admin', $have, true);
    return $area === 'extra' && (roles_is_real_owner($f) || in_array('downloads.extra', $have, true));
}

// ---------------------------------------------------------------- Protokoll

function adl_log(): array {
    $j = json_decode(setting(ADL_LOG, '[]'), true);
    return is_array($j) ? $j : [];
}
/** nur die eigene Liste (wer, was, wann) – nie das allgemeine Protokoll; Fortsetzen innerhalb von 10 Minuten zählt nicht neu */
function adl_logged(array $u, string $id, string $name, string $area): void {
    try {
        $l = adl_log(); $uid = (int)$u['id']; $now = time();
        foreach ($l as $x) if ((int)($x['uid'] ?? 0) === $uid && ($x['id'] ?? '') === $id && $now - (int)($x['at'] ?? 0) < 600) return;
        array_unshift($l, ['at' => $now, 'uid' => $uid, 'wer' => (string)($u['username'] ?? ''), 'id' => $id, 'datei' => $name, 'bereich' => $area]);
        set_setting(ADL_LOG, (string)json_encode(array_slice($l, 0, ADL_LOG_MAX), JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) { error_log('adl_logged: ' . get_class($e)); }
}
/** Datenexport (Mein Bereich): die eigenen Abrufe */
function adl_export(int $uid): array {
    $own = array_filter(adl_log(), fn($x) => (int)($x['uid'] ?? 0) === $uid);
    return array_values(array_map(fn($x) => ['am' => date('Y-m-d H:i:s', (int)($x['at'] ?? 0)), 'datei' => (string)($x['datei'] ?? '')], $own));
}
/** Konto wird gelöscht: Einträge und Dateien der Bremse */
function adl_forget(int $uid): void {
    $all = adl_log();
    $keep = array_values(array_filter($all, fn($x) => (int)($x['uid'] ?? 0) !== $uid));
    if (count($keep) !== count($all)) set_setting(ADL_LOG, (string)json_encode($keep, JSON_UNESCAPED_UNICODE));
    if ($uid > 0) foreach (array_merge([DATA_DIR . '/admindl/' . $uid . '.zahl'], glob(DATA_DIR . '/admindl/' . $uid . '-*.lock') ?: []) as $f) if (is_file($f)) @unlink($f);
}

// ---------------------------------------------------------------- Oberfläche (nur mit adl_areas() != [])

function adl_size(int $b): string { return $b >= 1048576 ? str_replace('.', ',', (string)round($b / 1048576, 1)) . ' MB' : max(1, (int)round($b / 1024)) . ' KB'; }

/** Karten eines Bereichs im 4er-Raster; bei ungerader Zahl füllt die letzte die Zeile */
function adl_cards_html(array $rows): string {
    $h = '<div class="mk-grid">';
    $n = count($rows);
    foreach ($rows as $i => $r) {
        $h .= '<article class="mk-card ' . ($i === $n - 1 && $n % 2 === 1 ? 'sz-xl' : 'sz-m') . '"><header><span class="ic" aria-hidden="true">' . gn_ui('herunterladen') . '</span><div>'
            . '<h3>' . e($r['name']) . '</h3><div class="mk-meta">Version <b data-no-i18n>v' . e($r['version']) . '</b>' . ($r['datum'] > 0 ? ' · <span data-no-i18n>' . e(date('d.m.Y', $r['datum'])) . '</span>' : '') . '</div></div></header>'
            . ($r['desc'] !== '' ? '<p class="mk-note">' . e($r['desc']) . '</p>' : '') . '<ul class="mk-files">';
        foreach ($r['dateien'] as $f) {
            $h .= '<li><span class="mk-fl"><span data-no-i18n>' . e($f['name']) . '</span> · <span data-no-i18n>' . e(adl_size($f['size'])) . '</span></span>'
                . '<a class="btn btn-sm" href="market.php?adl=' . $f['id'] . '" rel="nofollow" aria-label="Herunterladen: ' . e($f['name']) . '">Herunterladen</a>'
                . '<span class="mk-sha">SHA-256: <span data-no-i18n>' . e($f['sha256']) . '</span></span></li>';
        }
        $h .= '</ul></article>';
    }
    return $h . '</div>';
}

/** Alle erlaubten Bereiche (ohne eigene Hülle); $full mit Hinweis „nicht eingerichtet“ und eigener Liste */
function adl_html(array $u, bool $full): string {
    $areas = adl_areas($u);
    if (!$areas) return '';
    $rows = adl_rows();
    $admin = roles_is_owner($u);
    $h = '';
    foreach ($areas as $a) {
        $list = array_values(array_filter($rows ?? [], fn($r) => $r['bereich'] === $a));
        if ($a === 'extra' && !$list) continue;
        $h .= '<h2>' . e(ADL_AREAS[$a]) . '</h2>';
        if ($list) $h .= adl_cards_html($list);
        elseif ($admin) $h .= '<p class="mk-note">Noch nicht eingerichtet oder noch nichts geladen. Auf dem Server: <code data-no-i18n>ghostnode admindl schluessel</code>, danach <code data-no-i18n>ghostnode admindl status</code>.</p>';
        else $h .= '<p class="mk-note">Noch keine Dateien vorhanden.</p>';
    }
    if ($full) {
        // Meldungen nach Bereich: die des zweiten Bereichs nur für die Besitzerin
        $st = adl_json('status.json') ?? [];
        $msgs = array_filter([$admin ? adl_text($st['fehler'] ?? '', 600) : '', roles_is_real_owner($u) ? adl_text($st['fehler_extra'] ?? '', 600) : '']);
        foreach ($msgs as $m) $h .= '<p class="mk-note">Letzter Abruf vom Server: <span data-no-i18n>' . e($m) . '</span></p>';
    }
    if ($full && $admin) {
        $real = roles_is_real_owner($u);
        $log = array_slice(array_values(array_filter(adl_log(), fn($x) => $real || ($x['bereich'] ?? '') === 'admin')), 0, 20);
        if ($log) {
            $h .= '<details class="mk-card" style="margin-top:14px"><summary>Letzte Downloads</summary><ul class="mk-files">';
            foreach ($log as $x) $h .= '<li data-no-i18n><span class="mk-fl">' . e(date('d.m.Y H:i', (int)($x['at'] ?? 0)) . ' · ' . ($x['wer'] ?? '') . ' · ' . ($x['datei'] ?? '')) . '</span></li>';
            $h .= '</ul></details>';
        }
    }
    return $h;
}

/** Übersetzungen (inc/data/admindl.tsv) als Datenblock – nur für Texte, die in $html wirklich stehen (sonst verrieten sie andere Bereiche) */
function adl_assets_html(string $html): string {
    $out = ['en' => [], 'fr' => [], 'ja' => []];
    foreach (@file(APP_ROOT . '/inc/data/admindl.tsv', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if ($line === '' || str_starts_with($line, '//')) continue;
        $c = array_map('trim', explode("\t", $line));
        if (count($c) === 4 && str_contains($html, e($c[0]))) { $out['en'][$c[0]] = $c[1]; $out['fr'][$c[0]] = $c[2]; $out['ja'][$c[0]] = $c[3]; }
    }
    return '<script type="application/json" class="gn-dict-extra">' . json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP)
        . '</script><script src="assets/js/dict-extra.js"></script>';
}
