<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostTranslate (uebersetzer.php): übersetzt nur, was jemand bewusst abschickt. Eigene Umsetzung; gelesen, nichts übernommen:
 * DeepL-Doku (developers.deepl.com: getting-started/auth, translate/request-translation, usage-and-quota, resources/usage-limits) und
 * LibreTranslate (docs.libretranslate.com/guides/api_usage, libretranslate/app.py + language.py, AGPL-3.0, läuft als eigener Dienst).
 *
 * Anbieter: 'libre' = LibreTranslate auf dem eigenen Server (GN_LIBRETRANSLATE_URL, nur http://127.0.0.1:<Port>), 'deepl' = zentraler
 * Schlüssel (GN_DEEPL_KEY), 'own' = eigener DeepL-Schlüssel der Person (translate.php). Adresse und zentraler Schlüssel kommen nur aus der
 * Server-Umgebung bzw. /etc/ghostnode/translate.env – nie aus Datenbank oder Formular, nie in HTML oder Protokoll.
 * Zentrales DeepL ist standardmäßig AUS (Schalter in der Zentrale) und läuft nie mit einem Schlüssel des kostenlosen Tarifs (:fx).
 * Kostenbremse: Zeichen werden VOR dem Aufruf mit einer bedingten UPDATE-Anweisung reserviert (sicher bei gleichzeitigen Anfragen) und nur
 * zurückgebucht, wenn die Anfrage sicher nicht berechnet wurde (TrNotBilled). Tagesgrenze je Person: eigener Server und zentrales DeepL;
 * Monatsgrenze: nur zentrales DeepL; der eigene Schlüssel zählt nicht. Dazu 20 Anfragen je Minute und 2 gleichzeitige je Person. Zwischenspeicher: HMAC der Anfrage → verschlüsseltes Ergebnis, 7 Tage.
 * Keine Texte in Protokollen, kein Verlauf. Test-Haken: $GLOBALS['__tr_http'], $GLOBALS['__gt_env'], $GLOBALS['__gt_now'].
 */
require_once __DIR__ . '/translate.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/crypto.php';

const GT_ENV_FILE = '/etc/ghostnode/translate.env';
const GT_MAX_TEXT = 5000;
const GT_MONTH_DEFAULT = 400000;
const GT_DAY_DEFAULT = 10000;
const GT_CACHE_DAYS = 6;   // zugesagt sind höchstens 7 Tage; aufgeräumt wird einmal am Tag
const GT_USAGE_DAYS = 40;
const GT_PER_MINUTE = 20;
const GT_PARALLEL = 2;
/** DeepL-Verbrauch in der Zentrale so lange merken (Sekunden) */
const GT_USAGE_TTL = 600;
/** LibreTranslate auf dem eigenen Server: lange Texte brauchen auf kleinen Servern über eine halbe Minute (PHP-Grenze 120 s, nginx 120 s) */
const GT_LIBRE_TIMEOUT = 100;
/** Sprachliste des eigenen Servers so lange merken; ein Fehlschlag wird nur kurz gemerkt */
const GT_LANGS_TTL = 600;
const GT_LANGS_FAIL_TTL = 60;
/** Wartezeit auf die Sprachliste beim Seitenaufbau (deckt einen Kaltstart) */
const GT_LANGS_TIMEOUT = 8;
const GT_TZ = 'Europe/Berlin';
/** Zielsprachen mit Anrede-Stufen bei DeepL (für den Hinweis in der Oberfläche; gesendet wird immer prefer_*, also nie ein Fehler) */
const GT_FORMAL = ['DE', 'FR', 'IT', 'ES', 'NL', 'PL', 'PT-BR', 'RU', 'JA'];

class GtError extends RuntimeException {}

function gt_now(): int { return (int)($GLOBALS['__gt_now'] ?? time()); }
function gt_period(string $kind): string {
    return (new DateTimeImmutable('@' . gt_now()))->setTimezone(new DateTimeZone(GT_TZ))->format($kind === 'month' ? 'Y-m' : 'Y-m-d');
}

/** → ['libre' => 'http://127.0.0.1:Port' | '', 'libre_key' => Schlüssel | '', 'deepl' => Schlüssel | ''] */
function gt_env(): array {
    $v = ['GN_LIBRETRANSLATE_URL' => '', 'GN_LIBRETRANSLATE_KEY' => '', 'GN_DEEPL_KEY' => ''];
    if (isset($GLOBALS['__gt_env'])) $v = array_merge($v, $GLOBALS['__gt_env']);
    else {
        foreach ($v as $k => $_) $v[$k] = (string)($_SERVER[$k] ?? '') ?: (string)getenv($k);
        $f = (string)(getenv('GN_TRANSLATE_ENV') ?: GT_ENV_FILE);
        if (@is_file($f) && @is_readable($f)) foreach (preg_split('/\R/', (string)@file_get_contents($f)) as $line)   // Format NAME='wert' – gelesen, nie ausgeführt
            if (preg_match("/^(GN_LIBRETRANSLATE_URL|GN_LIBRETRANSLATE_KEY|GN_DEEPL_KEY)='([^']*)'$/", $line, $m) && $v[$m[1]] === '') $v[$m[1]] = $m[2];
    }
    $url = trim((string)$v['GN_LIBRETRANSLATE_URL']);
    $key = trim((string)$v['GN_DEEPL_KEY']);
    $lk = trim((string)$v['GN_LIBRETRANSLATE_KEY']);
    return ['libre' => preg_match('~^http://127\.0\.0\.1:([1-9][0-9]{1,4})/?$~D', $url, $m) && (int)$m[1] <= 65535 ? rtrim($url, '/') : '',
            'libre_key' => preg_match('/^[\x21-\x7e]{8,200}$/D', $lk) ? $lk : '',
            'deepl' => preg_match('/^[\w:.\-]{20,120}$/D', $key) ? $key : ''];
}

// ---------------------------------------------------------------- Einstellungen und Rechte

function gt_enabled(): bool { return setting('ghosttranslate_on', '1') === '1'; }
function gt_cache_on(): bool { return setting('ghosttranslate_cache', '1') === '1' && function_exists('openssl_encrypt'); }
function gt_limit(string $kind): int {
    $v = setting('ghosttranslate_' . $kind, '');
    return preg_match('/^\d{1,9}$/', $v) ? (int)$v : ($kind === 'month' ? GT_MONTH_DEFAULT : GT_DAY_DEFAULT);
}
/** Schalter der Zentrale für das zentrale DeepL (Standard aus) */
function gt_central_on(): bool { return setting('ghosttranslate_deepl', '0') === '1'; }
/** zentrales DeepL benutzbar: eingeschaltet, Schlüssel da und nicht aus dem kostenlosen Tarif */
function gt_central_ready(): bool { $k = gt_env()['deepl']; return $k !== '' && !tr_deepl_free($k) && gt_central_on(); }
/** darf übersetzen: eigenes Konto mit ghosttranslate.use – nie Gäste, nie „Ansicht als Rolle“ */
function gt_may(?array $u): bool {
    return $u && !empty($u['id']) && empty($u['preview']) && in_array('ghosttranslate.use', (array)($u['permissions'] ?? []), true);
}

/** Einstellungen der Zentrale (Recht und 2FA prüft der Aufrufer, inc/admin/ghosttranslate_tab.php) */
function gt_settings_save(array $in): string {
    foreach (['month' => [0, 100000000], 'day' => [0, 10000000]] as $k => [$min, $max]) {
        $v = trim((string)($in[$k] ?? ''));
        if (!preg_match('/^\d{1,9}$/', $v) || (int)$v < $min || (int)$v > $max) throw new GtError(($k === 'month' ? 'Monatsgrenze' : 'Tagesgrenze') . ': Zahl von ' . $min . ' bis ' . $max . '.');
    }
    set_setting('ghosttranslate_month', (string)(int)$in['month']);
    set_setting('ghosttranslate_day', (string)(int)$in['day']);
    set_setting('ghosttranslate_deepl', !empty($in['deepl']) ? '1' : '0');
    set_setting('ghosttranslate_on', !empty($in['on']) ? '1' : '0');
    set_setting('ghosttranslate_cache', !empty($in['cache']) ? '1' : '0');
    if (empty($in['cache'])) site_db()->exec('DELETE FROM gt_cache');
    audit('GhostTranslate: Einstellungen', 'an: ' . (gt_enabled() ? 'ja' : 'nein') . ', zentrales DeepL: ' . (gt_central_on() ? 'ja' : 'nein') . ', Monat ' . gt_limit('month') . ', Tag ' . gt_limit('day') . ', Zwischenspeicher: ' . (gt_cache_on() ? 'ja' : 'nein'));
    return 'Einstellungen gespeichert.';
}

// ---------------------------------------------------------------- Anbieter und Sprachen

/** eigener DeepL-Schlüssel der Person ('' = keiner) */
function gt_own_key(int $uid): string {
    try { return (string)(tr_keys($uid)['deepl'] ?? ''); } catch (Throwable $e) { return ''; }
}
/** Anbieter in der Reihenfolge der Vorauswahl → [Schlüssel => Name] */
function gt_providers(int $uid): array {
    $env = gt_env(); $out = [];
    if ($env['libre'] !== '') $out['libre'] = 'GhostNode-Server (LibreTranslate)';
    if (gt_central_ready()) $out['deepl'] = 'DeepL (GhostNode)';
    if (gt_own_key($uid) !== '') $out['own'] = 'DeepL (dein Schlüssel)';
    return $out;
}
/** geht der Text bei diesem Anbieter an den kostenlosen DeepL-Tarif? (dessen Bedingungen: keine personenbezogenen Daten) */
function gt_free_tier(string $provider, int $uid): bool {
    $key = $provider === 'own' ? gt_own_key($uid) : '';   // zentral läuft nie mit :fx
    return $key !== '' && tr_deepl_free($key);
}
/** Zielsprachen wie im VRC-Nexus-Übersetzer (TR_LANGS) → [Code => Name] */
function gt_targets(): array { return array_map(fn($l) => $l[1], TR_LANGS); }
/** Quellsprachen: die Grundsprachen davon (ohne Varianten) → [Code => Name] */
function gt_sources(): array {
    $out = [];
    foreach (TR_LANGS as $code => [, $name]) {
        $base = explode('-', $code)[0];
        if (!isset($out[$base])) $out[$base] = trim((string)preg_replace('/\s*\(.*\)$/', '', $name));
    }
    return $out;
}
/** Name am Ergebnis */
function gt_by_text(string $provider): string { return $provider === 'libre' ? 'Übersetzt auf dem GhostNode-Server' : 'Übersetzt mit DeepL'; }
/** Sprachkennung für LibreTranslate (libretranslate/language.py: zh-Hans, zh-Hant, nb). Portugiesisch gibt es als Modell nur als „pt“. */
function gt_libre_code(string $code): string {
    return ['ZH' => 'zh-Hans', 'ZH-HANS' => 'zh-Hans', 'ZH-HANT' => 'zh-Hant', 'PT' => 'pt', 'PT-BR' => 'pt', 'PT-PT' => 'pt', 'EN-US' => 'en', 'EN-GB' => 'en'][$code] ?? strtolower($code);
}

/** Sprachen, die der eigene Server kann (GET /languages), kurz gemerkt → Liste der LibreTranslate-Kennungen oder null (unbekannt) */
function gt_libre_langs(): ?array {
    $base = gt_env()['libre'];
    if ($base === '') return null;
    $c = json_decode(setting('ghosttranslate_libre_langs', ''), true);
    if (is_array($c) && ($c['base'] ?? '') === $base && is_int($c['until'] ?? null) && $c['until'] > gt_now()) return is_array($c['langs'] ?? null) ? $c['langs'] : null;
    [$code, $raw] = tr_http($base . '/languages', ['Accept: application/json'], null,
        [CURLOPT_TIMEOUT => GT_LANGS_TIMEOUT, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_PROXY => '']);
    $d = $code === 200 && $raw !== false ? json_decode($raw, true) : null;
    $langs = [];
    foreach (is_array($d) ? $d : [] as $l) if (is_array($l) && is_string($l['code'] ?? null) && preg_match('/^[A-Za-z-]{2,10}$/D', $l['code'])) $langs[] = $l['code'];
    $langs = $langs ?: null;
    set_setting('ghosttranslate_libre_langs', (string)json_encode(['base' => $base, 'until' => gt_now() + ($langs ? GT_LANGS_TTL : GT_LANGS_FAIL_TTL), 'langs' => $langs]));
    return $langs;
}
/** Zielsprachen, die der eigene Server nicht kann → [Code => true]. Unbekannte Liste: nichts ausblenden. */
function gt_libre_missing(): array {
    $langs = gt_libre_langs();
    if ($langs === null) return [];
    $out = [];
    foreach (array_keys(TR_LANGS) as $code) if (!in_array(gt_libre_code($code), $langs, true)) $out[$code] = true;
    return count($out) === count(TR_LANGS) ? [] : $out;
}

function gt_libre(string $base, string $key, string $text, string $target, string $source): array {
    $body = ['q' => $text, 'source' => $source === '' ? 'auto' : gt_libre_code($source), 'target' => gt_libre_code($target), 'format' => 'text'];
    if ($key !== '') $body['api_key'] = $key;
    [$code, $raw, , $sent] = tr_http($base . '/translate', ['Content-Type: application/json', 'Accept: application/json'], (string)json_encode($body, JSON_UNESCAPED_UNICODE),
        [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => GT_LIBRE_TIMEOUT, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_PROXY => '']);
    // gesendet, aber keine Antwort (Zeitgrenze): 408 nur als Kennzeichen für die Meldung – bleibt gebucht wie jeder Fehler nach dem Senden
    if ($raw === false && $sent && $code === 0) throw new RuntimeException('LibreTranslate: keine Antwort', 408);
    if ($raw === false) throw tr_fail('LibreTranslate nicht erreichbar', $code, $sent);
    $d = json_decode($raw, true);
    if ($code !== 200 || !is_array($d) || !is_string($d['translatedText'] ?? null)) throw tr_fail('LibreTranslate: Fehler', $code, $sent);
    $lang = is_array($d['detectedLanguage'] ?? null) ? ($d['detectedLanguage']['language'] ?? '') : '';
    return ['text' => $d['translatedText'], 'detected' => is_string($lang) ? strtoupper($lang) : ''];
}

// ---------------------------------------------------------------- Kontingent

/** bucht $n Zeichen, wenn sie noch unter $max passen – eine bedingte Anweisung, daher auch bei gleichzeitigen Anfragen dicht */
function gt_take(string $scope, string $period, int $n, int $max): bool {
    $db = site_db();
    $db->prepare('INSERT OR IGNORE INTO gt_usage (scope, period, chars) VALUES (?, ?, 0)')->execute([$scope, $period]);
    // „chars <= ? - ?“ statt „chars + ? <= ?“: gebundene Werte sind für SQLite Text, und eine Zahl ist dort immer kleiner als Text
    $st = $db->prepare('UPDATE gt_usage SET chars = chars + ? WHERE scope = ? AND period = ? AND chars <= ? - ?');
    $st->execute([$n, $scope, $period, $max, $n]);
    return $st->rowCount() === 1;
}
function gt_give(string $scope, string $period, int $n): void {
    site_db()->prepare('UPDATE gt_usage SET chars = CASE WHEN chars >= ? THEN chars - ? ELSE 0 END WHERE scope = ? AND period = ?')->execute([$n, $n, $scope, $period]);
}
function gt_used(string $scope, string $period): int {
    $st = site_db()->prepare('SELECT chars FROM gt_usage WHERE scope = ? AND period = ?'); $st->execute([$scope, $period]);
    $v = (int)$st->fetchColumn(); $st->closeCursor();
    return $v;
}
/** → ['day_left', 'month_left', 'left']; 'left' je Anbieter: Monatsgrenze nur beim zentralen DeepL, eigener Schlüssel ohne Grenze (null) */
function gt_quota(int $uid, string $provider = 'deepl'): array {
    $d = max(0, gt_limit('day') - gt_used('u' . $uid, gt_period('day')));
    $m = max(0, gt_limit('month') - gt_used('all', gt_period('month')));
    return ['day_left' => $d, 'month_left' => $m, 'left' => $provider === 'own' ? null : ($provider === 'deepl' ? min($d, $m) : $d)];
}
/** Reserviert den Tag (Person) und mit $central auch den Monat (alle) → Rückbuch-Funktion; wirft GtError, wenn eine Grenze erreicht ist */
function gt_reserve(int $uid, int $n, bool $central): callable {
    $day = gt_period('day'); $month = gt_period('month'); $u = 'u' . $uid;
    if (!gt_take($u, $day, $n, gt_limit('day'))) throw new GtError('Dein Tageskontingent reicht dafür nicht mehr. Morgen geht es weiter.');
    if ($central && !gt_take('all', $month, $n, gt_limit('month'))) { gt_give($u, $day, $n); throw new GtError('Das gemeinsame Monatskontingent ist aufgebraucht.'); }
    return function () use ($u, $day, $month, $n, $central) { gt_give($u, $day, $n); if ($central) gt_give('all', $month, $n); };
}

/** höchstens GT_PER_MINUTE Anfragen je Person und Minute (gleiche sichere Buchung wie die Zeichen) */
function gt_rate_ok(int $uid): bool {
    $min = (new DateTimeImmutable('@' . gt_now()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i');
    return gt_take('r' . $uid, $min, 1, GT_PER_MINUTE);
}
/** einer von GT_PARALLEL Plätzen je Person (Dateisperre: fällt auch bei Abbruch oder Absturz des Prozesses von selbst) → Handle oder null */
function gt_slot(int $uid) {
    for ($i = 0; $i < GT_PARALLEL; $i++) {
        $h = @fopen(data_path('cache/gt_slot_' . $uid . '_' . $i . '.lock'), 'c');
        if (!$h) { error_log('ghosttranslate: Sperrdatei nicht anlegbar (data/cache beschreibbar?)'); continue; }
        if (flock($h, LOCK_EX | LOCK_NB)) return $h;
        fclose($h);
    }
    return null;
}
function gt_slot_free($h): void { if (is_resource($h)) { flock($h, LOCK_UN); fclose($h); } }

// ---------------------------------------------------------------- Zwischenspeicher und Aufräumen

/** Schlüssel des Zwischenspeichers: je Person und Anfrage, ohne Rückschluss auf den Text */
function gt_cache_key(int $uid, string $provider, string $source, string $target, string $formality, string $text): string {
    return hash_hmac('sha256', implode("\0", [(string)$uid, $provider, $source, $target, $formality, $text]), crypto_key('ghosttranslate_mac'));
}
function gt_cache_get(string $h): ?array {
    try {
        $st = site_db()->prepare('SELECT data FROM gt_cache WHERE h = ? AND expires > ?'); $st->execute([$h, gt_now()]);
        $v = $st->fetchColumn(); $st->closeCursor();
        $d = $v === false ? null : crypto_decrypt('ghosttranslate', (string)$v);
        return is_array($d) && is_string($d['text'] ?? null) && is_string($d['detected'] ?? null) ? $d : null;
    } catch (Throwable $e) { error_log('ghosttranslate: Zwischenspeicher nicht lesbar (' . get_class($e) . ')'); return null; }
}
function gt_cache_put(string $h, array $r): void {
    try {
        $enc = crypto_encrypt('ghosttranslate', ['text' => $r['text'], 'detected' => $r['detected']]);
        if (strpos($enc, 'gcm:') !== 0) return;
        site_db()->prepare('INSERT OR REPLACE INTO gt_cache (h, data, expires) VALUES (?, ?, ?)')->execute([$h, $enc, gt_now() + GT_CACHE_DAYS * 86400]);
    } catch (Throwable $e) { error_log('ghosttranslate: Zwischenspeicher nicht beschreibbar (' . get_class($e) . ')'); }   // die Übersetzung kommt trotzdem
}
/** abgelaufene Einträge und alte Zähler entfernen (täglich aus tasks_cleanup, auch bei ausgeschaltetem Dienst) → Anzahl */
function gt_purge(): int {
    $db = site_db(); $n = 0;
    $old = fn(string $mod, string $fmt, string $tz = GT_TZ) => (new DateTimeImmutable('@' . gt_now()))->setTimezone(new DateTimeZone($tz))->modify($mod)->format($fmt);
    $run = function (string $sql, array $p) use ($db, &$n) { $st = $db->prepare($sql); $st->execute($p); $n += $st->rowCount(); };
    $run('DELETE FROM gt_cache WHERE expires <= ?', [gt_now()]);
    $run("DELETE FROM gt_usage WHERE scope LIKE 'u%' AND period <= ?", [$old('-' . GT_USAGE_DAYS . ' days', 'Y-m-d')]);
    $run("DELETE FROM gt_usage WHERE scope LIKE 'r%' AND period < ?", [$old('-1 hour', 'Y-m-d H:i', 'UTC')]);
    $run("DELETE FROM gt_usage WHERE scope = 'all' AND period < ?", [$old('-13 months', 'Y-m')]);
    return $n;
}
function gt_delete_user(int $uid): void {
    site_db()->prepare('DELETE FROM gt_usage WHERE scope = ? OR scope = ?')->execute(['u' . $uid, 'r' . $uid]);
    for ($i = 0; $i < GT_PARALLEL; $i++) @unlink(data_path('cache/gt_slot_' . $uid . '_' . $i . '.lock'));
}
function gt_export_user(int $uid): array {
    $st = site_db()->prepare('SELECT period, chars FROM gt_usage WHERE scope = ? ORDER BY period'); $st->execute(['u' . $uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------- Übersetzen

/**
 * $in: text, source ('' = erkennen), target, formality ('', 'more', 'less'), provider ('' = Vorauswahl)
 * → ['text', 'detected', 'target', 'provider', 'cached']. Wirft GtError mit einer Meldung für die Person (ohne Text und Schlüssel).
 */
function gt_translate(?array $u, array $in): array {
    if (!gt_may($u)) throw new GtError('Dafür fehlt deinem Konto das Recht „GhostTranslate“.');
    if (!gt_enabled()) throw new GtError('GhostTranslate ist gerade ausgeschaltet.');
    $uid = (int)$u['id'];
    if (!gt_rate_ok($uid)) throw new GtError('Zu viele Anfragen – bitte eine Minute warten.');
    $s = fn(string $k) => is_string($in[$k] ?? null) ? $in[$k] : '';
    $text = str_replace("\r\n", "\n", $s('text'));
    if (!mb_check_encoding($text, 'UTF-8') || trim($text) === '') throw new GtError('Bitte einen Text eingeben.');
    $n = mb_strlen($text);
    if ($n > GT_MAX_TEXT) throw new GtError('Der Text ist zu lang (höchstens ' . GT_MAX_TEXT . ' Zeichen).');
    $source = $s('source'); $target = $s('target'); $formality = $s('formality');
    if ($source !== '' && !isset(gt_sources()[$source])) throw new GtError('Unbekannte Ausgangssprache.');
    if (!isset(TR_LANGS[$target])) throw new GtError('Bitte eine Zielsprache wählen.');
    if (!in_array($formality, ['', 'more', 'less'], true)) $formality = '';
    $list = gt_providers($uid);
    if (!$list) throw new GtError('Noch ist kein Übersetzer eingerichtet. Du kannst deinen eigenen DeepL-Schlüssel eintragen.');
    $provider = $s('provider') !== '' ? $s('provider') : (string)array_key_first($list);
    if (!isset($list[$provider])) throw new GtError('Dieser Anbieter steht gerade nicht zur Verfügung.');
    if ($provider === 'libre') $formality = '';   // LibreTranslate kennt keine Anrede

    ignore_user_abort(true);
    if (random_int(1, 50) === 1) gt_purge();
    $h = gt_cache_on() ? gt_cache_key($uid, $provider, $source, $target, $formality, $text) : '';
    if ($h !== '' && ($c = gt_cache_get($h))) return ['text' => (string)$c['text'], 'detected' => (string)$c['detected'], 'target' => $target, 'provider' => $provider, 'cached' => true];

    $slot = gt_slot($uid);
    if (!$slot) throw new GtError('Es laufen schon zwei Übersetzungen von dir – bitte kurz warten.');
    try {
        $refund = $provider === 'own' ? null : gt_reserve($uid, $n, $provider === 'deepl');
        try {
            $env = gt_env();
            $r = $provider === 'libre' ? gt_libre($env['libre'], $env['libre_key'], $text, $target, $source)
                : tr_deepl($provider === 'own' ? gt_own_key($uid) : $env['deepl'], $text, $target, $source, $formality);
            if ($r['text'] === '') throw new RuntimeException('leere Antwort', 0);
        } catch (Throwable $e) {
            // nur zurückbuchen, wenn sicher nichts berechnet wurde; Zeitüberschreitung nach dem Senden, 5xx und unbrauchbare Antworten bleiben gebucht
            if ($refund && $e instanceof TrNotBilled) $refund();
            // nur Anbieter und Status protokollieren – nie Text, Schlüssel oder Antwort
            error_log('ghosttranslate: ' . $provider . ' Fehler ' . (int)$e->getCode() . ' (' . get_class($e) . ')');
            throw new GtError(gt_error_text($provider, (int)$e->getCode()));
        }
        if ($h !== '') gt_cache_put($h, $r);
    } finally { gt_slot_free($slot); }
    return ['text' => $r['text'], 'detected' => $r['detected'], 'target' => $target, 'provider' => $provider, 'cached' => false];
}

function gt_error_text(string $provider, int $code): string {
    if ($code === 429) return 'Der Übersetzer bekommt gerade zu viele Anfragen – bitte kurz warten.';
    if ($code === 456) return $provider === 'own' ? 'Das Kontingent deines DeepL-Schlüssels ist aufgebraucht.' : 'Das DeepL-Kontingent von GhostNode ist aufgebraucht.';
    if ($code === 401 || $code === 403) return $provider === 'own' ? 'DeepL lehnt deinen Schlüssel ab.' : 'Der Übersetzer ist falsch eingerichtet – bitte sag dem Team Bescheid.';
    if ($code === 408 && $provider === 'libre') return 'Der GhostNode-Server braucht zu lange für diesen Text. Bitte kürze oder teile ihn und versuch es noch einmal.';
    if ($code === 400 && $provider === 'libre') return 'Diese Sprachkombination kann der GhostNode-Server nicht übersetzen.';
    return 'Die Übersetzung hat nicht geklappt. Bitte versuch es später noch einmal.';
}

/** DeepL-Nutzung des Schlüssels (GET /v2/usage) → ['count', 'limit'] oder null. Nur für die Zentrale bzw. den eigenen Schlüssel. */
function gt_deepl_usage(string $key): ?array {
    if ($key === '') return null;
    [$code, $raw] = tr_http(tr_deepl_base($key) . '/v2/usage', ['Authorization: DeepL-Auth-Key ' . $key, 'Accept: application/json'], null,
        [CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | (getenv('NEXUS_TR_TEST') ? CURLPROTO_HTTP : 0)]);
    $d = $raw === false ? null : json_decode($raw, true);
    return $code === 200 && is_array($d) && is_int($d['character_count'] ?? null) && is_int($d['character_limit'] ?? null) ? ['count' => $d['character_count'], 'limit' => $d['character_limit']] : null;
}
/** Verbrauch des zentralen Schlüssels für die Zentrale, 10 Minuten gemerkt (auch „keine Antwort“); in „Ansicht als Rolle“ nie ein Abruf */
function gt_central_usage(?array $u): ?array {
    if (!$u || !empty($u['preview']) || !gt_central_ready()) return null;
    $c = json_decode(setting('ghosttranslate_usage', ''), true);
    if (is_array($c) && is_int($c['at'] ?? null) && $c['at'] > gt_now() - GT_USAGE_TTL) return is_array($c['usage'] ?? null) ? $c['usage'] : null;
    $usage = gt_deepl_usage(gt_env()['deepl']);
    set_setting('ghosttranslate_usage', (string)json_encode(['at' => gt_now(), 'usage' => $usage]));
    return $usage;
}
