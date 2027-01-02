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
 *
 * Zweck (GT_ZWECKE): 'privat' (Direktnachrichten, Chats, 18+, Mails) geht NUR an den eigenen Server – nie DeepL, auch nicht auf Wunsch oder
 * beim Ausweichen. Fehlt der Zweck oder ist er unbekannt, gilt 'privat'. 'lesen' nimmt zuerst den eigenen Server (DeepL, wenn die Sprache
 * dort fehlt, schwach ist oder der Text lang ist), 'veroeffentlichen' und 'normal' zuerst DeepL. DeepL im Anbieter 'auto' nur, wenn die
 * Person es erlaubt (gt_auto_deepl). Je Text genau ein Anbieter. Wortliste: ghosttranslate_woerter.php.
 *
 * Schnittstelle für andere Seiten (GhostSky …):
 *   gt_request(current_user(), ['text' =>, 'target' => 'DE', 'zweck' => 'lesen', 'provider' => 'auto'])  → Antwort-Feld (wirft nie)
 *   gt_translate(...) dieselben Eingaben → ['text', 'detected', 'target', 'provider', 'cached', 'note', 'better'] oder GtError
 *   Im Browser: assets/js/ghosttranslate-lib.js (GhostTranslate.senden) gegen einen eigenen Endpunkt mit guard_post() oder uebersetzer.php.
 * 18+-Bereiche müssen immer zweck 'privat' senden.
 *
 * Keine Texte in Protokollen, kein Verlauf. Test-Haken: $GLOBALS['__tr_http'], $GLOBALS['__gt_env'], $GLOBALS['__gt_now'].
 */
require_once __DIR__ . '/translate.php';
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/ghosttranslate_woerter.php';

const GT_ZWECKE = ['privat', 'lesen', 'veroeffentlichen', 'normal'];
/** Grundsprachen, bei denen das Modell des eigenen Servers schwach ist */
const GT_WEAK = ['JA', 'KO', 'ZH', 'TH'];
/** ab so vielen Zeichen gilt ein Text beim Lesen als lang */
const GT_LONG = 400;
/** Wortlisten-Ausweichen: höchstens so viele Einzelaufrufe (LT_BATCH_LIMIT=1) */
const GT_SEGMENTS = 30;
/** Gesamtfrist je Anfrage in Sekunden (unter PHP/nginx 120) und Mindestrest für einen weiteren Aufruf */
const GT_DEADLINE = 110;
const GT_MIN_REST = 5;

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
const GT_TZ = 'Europe/Berlin';
/** Zielsprachen mit Anrede-Stufen bei DeepL (für den Hinweis in der Oberfläche; gesendet wird immer prefer_*, also nie ein Fehler) */
const GT_FORMAL = ['DE', 'FR', 'IT', 'ES', 'NL', 'PL', 'PT-BR', 'RU', 'JA'];

class GtError extends RuntimeException {}

function gt_now(): int { return (int)($GLOBALS['__gt_now'] ?? time()); }
function gt_clock(): float { return (float)($GLOBALS['__gt_clock'] ?? microtime(true)); }
/** Restzeit der Anfrage in ganzen Sekunden; zu wenig → 408 */
function gt_rest(float $deadline): int {
    $r = (int)floor($deadline - gt_clock());
    if ($r < GT_MIN_REST) throw new RuntimeException('Zeit der Anfrage aufgebraucht', 408);
    return $r;
}
function gt_period(string $kind): string {
    return (new DateTimeImmutable('@' . gt_now()))->setTimezone(new DateTimeZone(GT_TZ))->format($kind === 'month' ? 'Y-m' : 'Y-m-d');
}

/** → ['libre' => 'http://127.0.0.1:Port' | '', 'libre_key' => Schlüssel | '', 'deepl' => Schlüssel | ''] */
function gt_env(): array {
    $v = ['GN_LIBRETRANSLATE_URL' => '', 'GN_LIBRETRANSLATE_KEY' => '', 'GN_LIBRETRANSLATE_LANGS' => '', 'GN_DEEPL_KEY' => ''];
    if (isset($GLOBALS['__gt_env'])) $v = array_merge($v, $GLOBALS['__gt_env']);
    else {
        foreach ($v as $k => $_) $v[$k] = (string)($_SERVER[$k] ?? '') ?: (string)getenv($k);
        $f = (string)(getenv('GN_TRANSLATE_ENV') ?: GT_ENV_FILE);
        if (@is_file($f) && @is_readable($f)) foreach (preg_split('/\R/', (string)@file_get_contents($f)) as $line)   // Format NAME='wert' – gelesen, nie ausgeführt
            if (preg_match("/^(GN_LIBRETRANSLATE_URL|GN_LIBRETRANSLATE_KEY|GN_LIBRETRANSLATE_LANGS|GN_DEEPL_KEY)='([^']*)'$/", $line, $m) && $v[$m[1]] === '') $v[$m[1]] = $m[2];
    }
    $url = trim((string)$v['GN_LIBRETRANSLATE_URL']);
    $key = trim((string)$v['GN_DEEPL_KEY']);
    $lk = trim((string)$v['GN_LIBRETRANSLATE_KEY']);
    return ['libre' => preg_match('~^http://127\.0\.0\.1:([1-9][0-9]{1,4})/?$~D', $url, $m) && (int)$m[1] <= 65535 ? rtrim($url, '/') : '',
            'libre_langs' => preg_match('/^[a-z]{2,3}(?: [a-z]{2,3}){0,60}$/D', $ll = trim((string)$v['GN_LIBRETRANSLATE_LANGS'])) ? explode(' ', $ll) : [],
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
function gt_by_text(string $provider): string { return $provider === 'none' ? 'Nichts zu übersetzen – nur Links, Namen oder feste Begriffe.' : ($provider === 'libre' ? 'Übersetzt auf dem GhostNode-Server' : 'Übersetzt mit DeepL'); }
/** Sprachkennung für LibreTranslate (libretranslate/language.py: zh-Hans, zh-Hant, nb). Portugiesisch gibt es als Modell nur als „pt“. */
function gt_libre_code(string $code): string {
    return ['ZH' => 'zh-Hans', 'ZH-HANS' => 'zh-Hans', 'ZH-HANT' => 'zh-Hant', 'PT' => 'pt', 'PT-BR' => 'pt', 'PT-PT' => 'pt', 'EN-US' => 'en', 'EN-GB' => 'en'][$code] ?? strtolower($code);
}

/**
 * Sprachen des eigenen Servers → Liste der LibreTranslate-Kennungen oder null (unbekannt). „ghostnode translate“ schreibt sie in die
 * translate.env (GN_LIBRETRANSLATE_LANGS='de en fr') – nie nachfragen: der Seitenaufbau würde sonst auf den schlafenden Dienst warten und ihn wecken.
 */
function gt_libre_langs(): ?array {
    $e = gt_env();
    return $e['libre'] === '' || !$e['libre_langs'] ? null : array_map(fn($l) => $l === 'zh' ? 'zh-Hans' : $l, $e['libre_langs']);
}
/** Zielsprachen, die der eigene Server nicht kann → [Code => true]. Unbekannte Liste: nichts ausblenden. */
function gt_libre_missing(): array {
    $langs = gt_libre_langs();
    if ($langs === null) return [];
    $out = [];
    foreach (array_keys(TR_LANGS) as $code) if (!in_array(gt_libre_code($code), $langs, true)) $out[$code] = true;
    return count($out) === count(TR_LANGS) ? [] : $out;
}

function gt_libre(string $base, string $key, string $text, string $target, string $source, int $timeout = GT_LIBRE_TIMEOUT): array {
    $body = ['q' => $text, 'source' => $source === '' ? 'auto' : gt_libre_code($source), 'target' => gt_libre_code($target), 'format' => 'text'];
    if ($key !== '') $body['api_key'] = $key;
    [$code, $raw, , $sent, $no] = tr_http($base . '/translate', ['Content-Type: application/json', 'Accept: application/json'], (string)json_encode($body, JSON_UNESCAPED_UNICODE),
        [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => min(GT_LIBRE_TIMEOUT, $timeout), CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_PROXY => '']);
    // echte Zeitgrenze (curl 28): 408 als Kennzeichen, bleibt gebucht – der Server rechnet weiter, das Kontingent ist hier die Lastbremse
    if ($raw === false && $sent && $code === 0 && $no === CURLE_OPERATION_TIMEDOUT) throw new RuntimeException('LibreTranslate: Zeitgrenze', 408);
    // Abbruch, Neustart, 5xx des eigenen Servers: kostet nichts und liegt nicht an der Person → zurückbuchen
    if ($raw === false) throw $code === 200 ? new RuntimeException('LibreTranslate: Antwort zu groß oder unvollständig', $code) : new TrNotBilled('LibreTranslate nicht erreichbar', $code);
    $d = json_decode($raw, true);
    if ($code !== 200 || !is_array($d) || !is_string($d['translatedText'] ?? null)) throw $code === 200 ? new RuntimeException('LibreTranslate: unbrauchbare Antwort', $code) : new TrNotBilled('LibreTranslate: Fehler', $code);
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
    if ($uid > 0) {   // 0 ist die gemeinsame Wortliste
        site_db()->prepare('DELETE FROM gt_words WHERE user_id = ?')->execute([$uid]);
        vrc_db()->prepare("DELETE FROM user_prefs WHERE user_id = ? AND k = 'gt_auto_deepl'")->execute([$uid]);
    }
}
function gt_export_user(int $uid): array {
    $st = site_db()->prepare('SELECT period, chars FROM gt_usage WHERE scope = ? ORDER BY period'); $st->execute(['u' . $uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
/** eigene Wortliste und Zustimmung für den Datenexport (nur die eigenen Einträge) */
function gt_export_own(int $uid): array {
    if ($uid <= 0) return [];
    $words = array_map(fn($e) => ['begriff' => $e['term'], 'uebersetzungen' => $e['trans'], 'gross_klein_egal' => $e['nocase']], gt_words_list($uid));
    $c = (string)tr_pref_get($uid, 'gt_auto_deepl');
    return array_filter(['wortliste' => $words, 'deepl_automatisch' => $c === '' ? null : ['erlaubt' => $c[0] === '1', 'seit' => substr($c, 2, 10), 'kostenloser_tarif' => str_ends_with($c, ' fx')]]);
}

// ---------------------------------------------------------------- Weiche und Zustimmung

/**
 * Gespeicherte Zustimmung „Automatisch darf DeepL benutzen“ und passend zum jetzigen Stand: 'fx' steht nur dabei, wenn beim Zustimmen der
 * eigene Schlüssel aus dem kostenlosen Tarif war. Anderer Tarif als damals = neu fragen.
 */
function gt_consent(int $uid): bool {
    $c = explode(' ', (string)tr_pref_get($uid, 'gt_auto_deepl'));
    return $c[0] === '1' && (($c[2] ?? '') === 'fx') === gt_free_tier('own', $uid);
}
/** DeepL, das 'auto' für diese Person nehmen darf: 'own' | 'deepl' | ''. Ohne Zustimmung nie – auch nicht mit eigenem Schlüssel. */
function gt_auto_deepl(int $uid): string {
    if (!gt_consent($uid)) return '';
    return gt_own_key($uid) !== '' ? 'own' : (gt_central_ready() ? 'deepl' : '');
}
/** Zustimmung speichern oder widerrufen (mit Datum als Nachweis und Tarif des eigenen Schlüssels) */
function gt_consent_save(int $uid, bool $on): string {
    tr_pref_set($uid, 'gt_auto_deepl', ($on ? '1 ' : '0 ') . (new DateTimeImmutable('@' . gt_now()))->setTimezone(new DateTimeZone(GT_TZ))->format('Y-m-d') . ($on && gt_free_tier('own', $uid) ? ' fx' : ''));
    return $on ? 'DeepL ist für „Automatisch“ erlaubt.' : 'DeepL ist für „Automatisch“ abgeschaltet.';
}
/** DeepL für „Besser übersetzen“ (bewusster Klick): eigener Schlüssel vor dem zentralen, '' = keins */
function gt_deepl_choice(int $uid): string {
    return gt_own_key($uid) !== '' ? 'own' : (gt_central_ready() ? 'deepl' : '');
}
/** sollte beim Lesen DeepL zuerst? (Sprache fehlt auf dem eigenen Server, schwaches Modell, langer Text) */
function gt_prefers_deepl(string $text, string $source, string $target): bool {
    if (mb_strlen($text) >= GT_LONG) return true;
    foreach ([$source, $target] as $code) if ($code !== '' && in_array(explode('-', $code)[0], GT_WEAK, true)) return true;
    if ($source === '' && preg_match('/[\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $text)) return true;
    $langs = gt_libre_langs();
    if ($langs !== null) foreach (array_filter([$source, $target]) as $code) if (!in_array(gt_libre_code($code), $langs, true)) return true;
    return false;
}
/** Reihenfolge der Anbieter für diese Anfrage (nie leer); wirft GtError */
function gt_plan(int $uid, string $zweck, string $wanted, string $text, string $source, string $target): array {
    $list = gt_providers($uid);
    if ($zweck === 'privat') {
        if ($wanted === 'deepl' || $wanted === 'own') throw new GtError('Private Texte bleiben auf dem GhostNode-Server – DeepL wird dafür nie benutzt.');
        if ($wanted !== '' && $wanted !== 'auto' && $wanted !== 'libre') throw new GtError('Dieser Anbieter steht gerade nicht zur Verfügung.');
        if (!isset($list['libre'])) throw new GtError('Private Texte gehen nur über den eigenen GhostNode-Server, und der ist nicht eingerichtet. An DeepL gehen sie nie.');
        return ['libre'];
    }
    if (!$list) throw new GtError('Noch ist kein Übersetzer eingerichtet. Du kannst deinen eigenen DeepL-Schlüssel eintragen.');
    if ($wanted !== '' && $wanted !== 'auto') {   // ohne Angabe = 'auto': DeepL nur mit Zustimmung
        if (!isset($list[$wanted])) throw new GtError('Dieser Anbieter steht gerade nicht zur Verfügung.');
        return [$wanted];
    }
    $libre = isset($list['libre']) ? 'libre' : '';
    $deepl = gt_auto_deepl($uid);
    $plan = $zweck === 'lesen' && !gt_prefers_deepl($text, $source, $target) ? [$libre, $deepl] : [$deepl, $libre];
    $plan = array_values(array_filter($plan));
    if (!$plan) throw new GtError('Für „Automatisch“ fehlt ein Übersetzer. Erlaube DeepL für „Automatisch“ oder wähle einen Anbieter.');
    return $plan;
}

// ---------------------------------------------------------------- ein Anbieter, mit Wortliste

/** ein Aufruf beim Anbieter → ['text', 'detected']; $xml nur bei DeepL mit Platzhaltern. Zeitgrenze = Rest der Anfrage */
function gt_call(string $provider, int $uid, string $text, string $target, string $source, string $formality, float $deadline, bool $xml = false): array {
    $env = gt_env(); $rest = gt_rest($deadline);
    if ($provider === 'libre') return gt_libre($env['libre'], $env['libre_key'], $text, $target, $source, $rest);
    return tr_deepl($provider === 'own' ? gt_own_key($uid) : $env['deepl'], $text, $target, $source, $formality,
        $xml ? ['tag_handling' => 'xml', 'ignore_tags' => ['x'], 'non_splitting_tags' => ['x'], 'preserve_formatting' => true] : [], min(15, $rest));
}
/** Text an Links/@/# und Zeilenenden teilen → [Stücke, Nummern der Stücke, die übersetzt werden müssen, Zeichen dieser Stücke] */
function gt_pieces(string $text): array {
    $parts = preg_split('~(' . GT_KEEP_RE . '|\n)~u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
    $todo = []; $chars = 0;
    foreach ($parts as $k => $p) if (!($k % 2) && preg_match('/\p{L}/u', $p)) { $todo[] = $k; $chars += mb_strlen(trim($p)); }
    return [$parts, $todo, $chars];
}
/** stückweise übersetzen: Links/@/# und Zeilenumbrüche bleiben garantiert stehen. $done zählt die schon übersetzten Zeichen */
function gt_segments(string $provider, int $uid, array $pieces, string $target, string $source, string $formality, float $deadline, int &$done, ?callable $erlaubt = null): array {
    [$parts, $todo] = $pieces; $detected = '';
    foreach ($todo as $k) {
        if ($erlaubt && !$erlaubt()) throw new TrNotBilled('Zustimmung widerrufen', 0);   // ein Widerruf stoppt auch die restlichen Stücke
        preg_match('/^(\s*)(.*?)(\s*)$/su', $parts[$k], $m);
        $r = gt_call($provider, $uid, $m[2], $target, $source, $formality, $deadline);
        $done += mb_strlen($m[2]);
        if ($r['text'] === '') throw new RuntimeException('leere Antwort', 0);
        $parts[$k] = $m[1] . $r['text'] . $m[3]; $detected = $detected ?: $r['detected'];
    }
    return ['text' => implode('', $parts), 'detected' => $detected];
}
/**
 * Übersetzen mit geschützten Teilen → ['text', 'detected', 'degraded']. Kommt ein Platzhalter beschädigt oder gar nicht zurück, folgt ein
 * zweiter Anlauf ohne Wortliste: ohne Links ein Aufruf, mit Links stückweise (bis GT_SEGMENTS Aufrufe; bei mehr Stücken nimmt der eigene
 * Server den ganzen Text, DeepL bekommt keinen zweiten Anlauf). $reserve(Zeichen) bucht den zweiten Anlauf → Rückbuch-Funktion oder null.
 * Die Person wird dafür nicht noch einmal belastet; Fehler nach dem ersten Aufruf gelten als berechnet.
 */
function gt_run(string $provider, int $uid, string $text, string $target, string $source, string $formality, array $mask, array $frame, callable $reserve, float $deadline, ?callable $erlaubt = null): array {
    if (!$mask['items']) return gt_call($provider, $uid, $text, $target, $source, $formality, $deadline) + ['degraded' => $mask['degraded']];
    $xml = $provider !== 'libre' && $frame['send']['items'];
    $send = gt_masked_text($frame['send'], $xml);
    $keep = (bool)array_filter($mask['items'], fn($i) => $i['keep']);
    $pieces = $keep ? gt_pieces($text) : null;   // vor dem ersten Aufruf gezählt
    $billed = false;
    try {
        if ($xml || mb_strlen($send) <= GT_MAX_TEXT) {   // LT_CHAR_LIMIT = GT_MAX_TEXT
            $r = gt_call($provider, $uid, $send, $target, $source, $formality, $deadline, $xml);
            $billed = true;
            $res = $r['text'] === '' ? null : ($frame['send']['items'] ? gt_unmask($r['text'], $frame['send'], $xml) : $r['text']);
            if ($res !== null && ($res = gt_unframe($frame, $res)) !== null) return ['text' => $res, 'detected' => $r['detected'], 'degraded' => $mask['degraded']];
        }
        if ($pieces && count($pieces[1]) > GT_SEGMENTS) {
            if ($provider !== 'libre') throw new RuntimeException('zu viele Stücke', 0);
            $pieces = null;
        }
        $chars = $pieces ? $pieces[2] : mb_strlen($text);
        gt_rest($deadline);
        $back = $reserve($chars);
        if (!$back) throw new RuntimeException('Kontingent für den zweiten Anlauf', 456);
        $done = 0;
        try { $r = $pieces ? gt_segments($provider, $uid, $pieces, $target, $source, $formality, $deadline, $done, $erlaubt) : gt_call($provider, $uid, $text, $target, $source, $formality, $deadline); }
        catch (TrNotBilled $e) { $back($chars - $done); if ($done) $billed = true; throw $e; }
    } catch (TrNotBilled $e) {
        if ($billed) throw new RuntimeException($e->getMessage(), (int)$e->getCode());
        throw $e;
    }
    return $r + ['degraded' => (bool)array_filter($mask['items'], fn($i) => !$i['keep'])];
}

/**
 * $in: text, source ('' = erkennen), target, formality ('', 'more', 'less'), provider ('' = Vorauswahl, 'auto' = Weiche), zweck (GT_ZWECKE)
 * → ['text', 'detected', 'target', 'provider', 'cached', 'note' (ehrlicher Hinweis oder ''), 'better' ('' | 'own' | 'deepl')].
 * Wirft GtError mit einer Meldung für die Person (ohne Text und Schlüssel).
 */
function gt_translate(?array $u, array $in): array {
    if (!gt_may($u)) throw new GtError('Dafür fehlt deinem Konto das Recht „GhostTranslate“.');
    if (!gt_enabled()) throw new GtError('GhostTranslate ist gerade ausgeschaltet.');
    $uid = (int)$u['id'];
    if (!gt_rate_ok($uid)) throw new GtError('Zu viele Anfragen – bitte eine Minute warten.');
    $s = fn(string $k) => is_string($in[$k] ?? null) ? $in[$k] : '';
    $text = str_replace("\r\n", "\n", $s('text'));
    $text = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text);   // Steuerzeichen machen das XML für DeepL ungültig
    if (!mb_check_encoding($text, 'UTF-8') || trim($text) === '') throw new GtError('Bitte einen Text eingeben.');
    $n = mb_strlen($text);
    if ($n > GT_MAX_TEXT) throw new GtError('Der Text ist zu lang (höchstens ' . GT_MAX_TEXT . ' Zeichen).');
    $source = $s('source'); $target = $s('target'); $formality = $s('formality');
    if ($source !== '' && !isset(gt_sources()[$source])) throw new GtError('Unbekannte Ausgangssprache.');
    if (!isset(TR_LANGS[$target])) throw new GtError('Bitte eine Zielsprache wählen.');
    if (!in_array($formality, ['', 'more', 'less'], true)) $formality = '';
    $zweck = in_array($s('zweck'), GT_ZWECKE, true) ? $s('zweck') : 'privat';
    $auto = in_array($s('provider'), ['', 'auto'], true);
    $plan = gt_plan($uid, $zweck, $s('provider'), $text, $source, $target);
    if (PHP_SAPI === 'cli' && isset($GLOBALS['__gt_plan'])) $plan = $GLOBALS['__gt_plan'];   // Test-Haken für die zweite Sicherung
    $deadline = gt_clock() + GT_DEADLINE;

    ignore_user_abort(true);
    if (random_int(1, 50) === 1) try { gt_purge(); } catch (Throwable $e) { error_log('ghosttranslate: Aufräumen (' . get_class($e) . ')'); }   // nur nebenbei – die Übersetzung hängt nicht daran
    $mask = gt_mask($text, gt_words_for($uid, $target), $target);
    $frame = gt_frame($mask);
    // Wortliste im Schlüssel: Wörter UND ihre Stellen
    $tag = $mask['items'] ? "\0" . json_encode([gt_masked_text($mask, false), array_column($mask['items'], 'out')], JSON_UNESCAPED_UNICODE) : '';
    $key = fn(string $p) => gt_cache_on() ? gt_cache_key($uid, $p, $source, $target, $p === 'libre' ? '' : $formality, $text . $tag) : '';
    $done = function (string $p, array $r, bool $cached, string $note) use ($uid, $zweck, $target): array {
        return ['text' => (string)$r['text'], 'detected' => (string)$r['detected'], 'target' => $target, 'provider' => $p, 'cached' => $cached, 'note' => $note,
                'better' => $p === 'libre' && $zweck !== 'privat' ? gt_deepl_choice($uid) : ''];
    };
    // nur Links, Namen oder Begriffe: nichts zu senden, nichts zu buchen
    if ($mask['items'] && !preg_match('/\p{L}/u', implode(' ', $frame['send']['plain']))) {
        $res = '';
        foreach ($mask['plain'] as $i => $p) $res .= $p . ($mask['items'][$i]['out'] ?? '');
        return ['text' => $res, 'detected' => '', 'target' => $target, 'provider' => 'none', 'cached' => false, 'note' => '', 'better' => ''];
    }
    $h = $key($plan[0]);
    if ($h !== '' && ($c = gt_cache_get($h))) return $done($plan[0], $c, true, '');

    $slot = gt_slot($uid);
    if (!$slot) throw new GtError('Es laufen schon zwei Übersetzungen von dir – bitte kurz warten.');
    $day = gt_period('day'); $month = gt_period('month'); $me = 'u' . $uid;
    $dayTaken = false; $billed = false; $errs = []; $why = '';
    try {
        foreach ($plan as $i => $provider) {
            if ($zweck === 'privat' && $provider !== 'libre') throw new GtError('Private Texte bleiben auf dem GhostNode-Server – DeepL wird dafür nie benutzt.');   // zweite Sicherung
            // Widerruf gilt auch für laufende Anfragen
            if ($auto && $provider !== 'libre' && gt_auto_deepl($uid) !== $provider) continue;
            if ($i > 0 && $deadline - gt_clock() < GT_MIN_REST) break;
            $h = $key($provider);
            if ($i > 0 && $h !== '' && ($c = gt_cache_get($h))) return $done($provider, $c, true, gt_fallback_note($plan[0], $provider, $why));
            $monthTaken = false;
            if ($provider !== 'own') {   // eigener Schlüssel zählt nicht; Tag je Anfrage nur einmal buchen
                if (!$dayTaken && !gt_take($me, $day, $n, gt_limit('day'))) { $errs[] = 'Dein Tageskontingent reicht dafür nicht mehr. Morgen geht es weiter.'; $why = 'limit'; continue; }
                $dayTaken = true;
                if ($provider === 'deepl' && !($monthTaken = gt_take('all', $month, $n, gt_limit('month')))) { $errs[] = 'Das gemeinsame Monatskontingent ist aufgebraucht.'; $why = 'limit'; continue; }
            }
            $reserve = function (int $chars) use ($uid, $provider, $auto, $month): ?callable {   // zweiter Anlauf: Monat mit den echten Zeichen
                if ($auto && $provider !== 'libre' && gt_auto_deepl($uid) !== $provider) return null;
                if ($provider !== 'deepl') return function (int $c): void {};
                return gt_take('all', $month, $chars, gt_limit('month')) ? function (int $c) use ($month): void { if ($c > 0) gt_give('all', $month, $c); } : null;
            };
            try {
                $r = gt_run($provider, $uid, $text, $target, $source, $provider === 'libre' ? '' : $formality, $mask, $frame, $reserve, $deadline,
                    $auto && $provider !== 'libre' ? fn() => gt_auto_deepl($uid) === $provider : null);
                if ($r['text'] === '') throw new RuntimeException('leere Antwort', 0);
            } catch (Throwable $e) {
                // nur zurückbuchen, wenn sicher nichts berechnet wurde; Zeitüberschreitung nach dem Senden, 5xx und unbrauchbare Antworten bleiben gebucht
                if ($e instanceof TrNotBilled) { if ($monthTaken) gt_give('all', $month, $n); }
                elseif ($provider !== 'own') $billed = true;
                // nur Anbieter und Status protokollieren – nie Text, Schlüssel oder Antwort
                error_log('ghosttranslate: ' . $provider . ' Fehler ' . (int)$e->getCode() . ' (' . get_class($e) . ')');
                $errs[] = gt_error_text($provider, (int)$e->getCode());
                $why = (int)$e->getCode() === 456 ? 'limit' : 'down';
                continue;
            }
            if ($provider !== 'own') $billed = true;
            $note = $i > 0 ? gt_fallback_note($plan[0], $provider, $why) : '';
            if (!empty($r['degraded'])) $note = trim($note . ' Die Wortliste ließ sich bei diesem Text nicht anwenden.');
            elseif ($h !== '') gt_cache_put($h, $r);
            return $done($provider, $r, false, $note);
        }
        throw new GtError(implode(' · ', array_unique($errs)) ?: 'Die Übersetzung hat nicht geklappt. Bitte versuch es später noch einmal.');
    } finally {
        if ($dayTaken && !$billed) gt_give($me, $day, $n);
        gt_slot_free($slot);
    }
}
/** ehrlicher Hinweis, wenn nicht der erste Anbieter der Weiche übersetzt hat */
function gt_fallback_note(string $first, string $used, string $why): string {
    if ($first === $used) return '';
    if ($used === 'libre') return $why === 'limit' ? 'Das DeepL-Kontingent reicht gerade nicht – übersetzt auf dem GhostNode-Server.' : 'DeepL hat gerade nicht geklappt – übersetzt auf dem GhostNode-Server.';
    if ($first === 'libre') return $why === 'limit' ? 'Dein Kontingent reicht nicht – übersetzt mit deinem DeepL-Schlüssel.' : 'Der GhostNode-Server hat gerade nicht geklappt – übersetzt mit DeepL.';
    return '';
}
/** für Seiten und den JSON-Weg: wirft nie → ['error'] oder das Ergebnis mit 'by'; 'quota' für Personen mit Recht */
function gt_request(?array $u, array $in): array {
    try { $out = gt_translate($u, $in); $out['by'] = gt_by_text($out['provider']); }
    catch (GtError $e) { $out = ['error' => $e->getMessage()]; }
    if (gt_may($u)) $out['quota'] = gt_quota((int)$u['id']);
    return $out;
}

function gt_error_text(string $provider, int $code): string {
    if ($code === 429) return 'Der Übersetzer bekommt gerade zu viele Anfragen – bitte kurz warten.';
    if ($code === 456) return $provider === 'own' ? 'Das Kontingent deines DeepL-Schlüssels ist aufgebraucht.' : 'Das DeepL-Kontingent von GhostNode ist aufgebraucht.';
    if ($code === 401 || $code === 403) return $provider === 'own' ? 'DeepL lehnt deinen Schlüssel ab.' : 'Der Übersetzer ist falsch eingerichtet – bitte sag dem Team Bescheid.';
    if ($code === 408 && $provider === 'libre') return 'Der GhostNode-Server braucht zu lange für diesen Text. Bitte kürze oder teile ihn und versuch es noch einmal. Die Zeichen wurden gezählt.';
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
