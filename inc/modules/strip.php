<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 GhostStrip – geschlossene API für freigegebene Darkroom-Beiträge (Besitzerin 2026-12-13: „nur Bot und NSFW-Seite“). Eigene Umsetzung.
 * Details nur in CHANGELOG-NSFW.md; öffentliche Texte schreiben „🔞 ***“. NICHT Teil der GhostSocial-API (server/socialapi), nicht im
 * Claude-Konnektor (mcpconn), nicht in der Web-API (api.php) – eigener Weg mit genau zwei Verbrauchern.
 *
 * Datenweg (nur serverseitig, fail closed):
 *   1. Root (server/module/68-darkroom.sh, „Wache“ jede Minute, Export höchstens alle 2 min) fragt die Webseite nach der Liste der Konten mit
 *      Freigabe (tools/darkroom-oidc.php strip-liste = strip_export_subs) und liest im Darkroom (als Benutzer „darkroom“, Laravel) NUR Beiträge
 *      mit Sichtbarkeit „public“ (visibility UND scope), keine Antworten/Geteilten, kein privates Profil, nur Bilder. Root kopiert die Bilder
 *      (geprüft: reguläre Datei des darkroom-Benutzers, ohne Symlinks, Signatur = Bildtyp, ≤ 15 MB) nach STRIP_DIR/m/ und schreibt
 *      STRIP_DIR/index.json (0640 root:Web-Benutzer) – darin nur Anzeigename, Benutzername, Bildtext, Zeit, undurchsichtige IDs, keine
 *      E-Mail, keine IP, keine Darkroom-Adresse. Not-Aus/aus/Fehler → leerer Index, Bilder gelöscht.
 *   2. Die Webseite liest den Index bei JEDER Anfrage und filtert LIVE: GhostStrip an, kein Not-Aus, keine Wartung, Darkroom eingerichtet,
 *      Index ≤ STRIP_MAX_AGE alt, Konto hat die Freigabe (Tabelle strip_optin, Standard aus) UND dürfte jetzt in den Darkroom
 *      (dr_deny_reason($u, true)). Freigabe zurücknehmen wirkt sofort beim nächsten Abruf; gelöschte Beiträge nach dem nächsten Export (≤ 2 min,
 *      spätestens STRIP_MAX_AGE, dann gibt es gar nichts).
 *   3. Bilder sehen Besucher NUR über strip.php?m=… (gleiches Tor wie die Seite, kein Zwischenspeicher: Cache-Control no-store).
 *
 * Verbraucher (je eigener Schlüssel aus /etc/ghostnode/strip.env, 0640 root:Web-Benutzer, Bereich „strip“) – sonst niemand:
 *   web  NSFW-Seite der Webseite (medien.php im NSFW-Modus) – Tor: NSFW-Tor (nsfw.browse + Verified 18+ + Alter bestätigt + NSFW-Modus) UND
 *        Darkroom-Tor dr_issue_reason (inkl. Zwei-Faktor dieser Anmeldung)
 *   bot  GhostNode-Discord-Bot (stripapi.php, HMAC-signiert, Zeitstempel ± 120 s, Einmal-Nummer) – Tor je Discord-Konto: NSFW-Tor ohne
 *        Modus (nsfw.browse + Verified 18+) UND dr_deny_reason UND Konto mit Zwei-Faktor; der Bot prüft zusätzlich sein eigenes 18+-Tor
 *        (adult.js). Bilder an den Bot nur, wenn die Besitzerin „Vorschau in Discord“ erlaubt hat (US-Anbieter, CLOUD Act).
 */
require_once __DIR__ . '/darkroom.php';

const STRIP_SCOPE = 'strip';
/** die einzigen Verbraucher → Bereich; jeder andere Name (app, api, mcp, mcpconn, socialapi, public …) wird abgelehnt */
const STRIP_CONSUMERS = ['web' => STRIP_SCOPE, 'bot' => STRIP_SCOPE];
const STRIP_ON_SETTING = 'strip_on';                       // Besitzerin: GhostStrip an (Standard aus)
const STRIP_PREVIEW_SETTING = 'strip_discord_preview';     // Besitzerin: Bild-Vorschau in Discord erlauben (Standard aus, US-Anbieter)
const STRIP_MAX_AGE = 600;                                 // Index älter → nichts (Export alle 2 min; Ausfall des Exports fällt so zu)
const STRIP_MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
const STRIP_MEDIA_MAX = 15728640;                          // 15 MB je Bild (wie der Export)
const STRIP_BOT_MEDIA_MAX = 8388608;                       // 8 MB je Bild an den Bot (Grenze für Discord-Anhänge)
const STRIP_SIG_CONTEXT = 'gn-strip-v1|';
const STRIP_WINDOW = 120;
const STRIP_MAX_BODY = 4096;
/** Formular-Aktion „Freigabe zurücknehmen“ – eigener Name, steht in TWOFA_NO2FA_FREE (Schutz steigt: geht auch aus einer Anmeldung ohne 2FA) */
const STRIP_OPTOUT_ACT = 'strip_optout';
const STRIP_OPTIN_TEXT = 'Meine Beiträge dürfen im 18+-Bereich der GhostNode-Webseite und im 18+-Discord gezeigt werden.';

final class StripError extends RuntimeException {}

/** Pfade (Tests: Umgebung GN_STRIP_CONF / GN_STRIP_DIR – setzt nur root bzw. der Test, nie ein Besucher) */
function strip_conf_file(): string { $f = getenv('GN_STRIP_CONF'); return is_string($f) && $f !== '' ? $f : '/etc/ghostnode/strip.env'; }
function strip_dir(): string { $d = getenv('GN_STRIP_DIR'); return rtrim(is_string($d) && $d !== '' ? $d : '/var/lib/ghostnode-strip', '/'); }

/**
 * Schlüssel der Verbraucher (Format VAR='wert' wie save_kv): STRIP_WEB_KEY, STRIP_BOT_KEY – je 48–256 Buchstaben/Ziffern, verschieden.
 * null = nicht eingerichtet oder unsicher (Datei für Andere lesbar/schreibbar, Symlink, Schlüssel zu kurz/gleich) → GhostStrip liefert nichts.
 */
function strip_conf(bool $fresh = false): ?array {
    static $cache = [];
    $f = strip_conf_file();
    if (!$fresh && array_key_exists($f, $cache)) return $cache[$f];
    clearstatcache(true, $f);
    if (!@is_file($f) || is_link($f) || !@is_readable($f)) return $cache[$f] = null;
    $mode = @fileperms($f);
    if ($mode === false || ($mode & 0007)) return $cache[$f] = null;
    $c = [];
    foreach (preg_split('/\R/', (string)@file_get_contents($f)) as $line) {
        if (preg_match("/^(STRIP_[A-Z_]+)='([^'\\n]*)'$/", trim($line), $m)) $c[$m[1]] = $m[2];
    }
    $web = $c['STRIP_WEB_KEY'] ?? ''; $bot = $c['STRIP_BOT_KEY'] ?? '';
    $ok = preg_match('/^[A-Za-z0-9]{48,256}$/', $web) && preg_match('/^[A-Za-z0-9]{48,256}$/', $bot) && !hash_equals($web, $bot);
    return $cache[$f] = $ok ? ['web' => $web, 'bot' => $bot] : null;
}

/** eigene Tabellen (additiv, SQLite + MySQL, einmal angelegt): Freigaben je Konto, Abruf-Zähler je Tag und Verbraucher */
function strip_schema(): void {
    static $done = false;
    if ($done) return;
    $db = site_db();
    if (setting('strip_schema', '0') !== '2' || !in_array('strip_optin', db_tables($db), true)) {
        // uname: Benutzername beim Erteilen – die Freigabe gilt nur, solange Konto-ID UND Name passen (Review 2026-12-13: nie auf ein neues Konto
        // mit wiederverwendeter ID übertragen, z. B. MySQL/MariaDB setzt AUTO_INCREMENT nach Neustart zurück; umbenannt → Freigabe neu erteilen)
        $db->exec("CREATE TABLE IF NOT EXISTS strip_optin (user_id INTEGER PRIMARY KEY, created INTEGER NOT NULL DEFAULT 0, uname TEXT NOT NULL DEFAULT '')");
        if (!in_array('uname', db_columns($db, 'strip_optin'), true)) $db->exec("ALTER TABLE strip_optin ADD COLUMN uname TEXT NOT NULL DEFAULT ''");
        $db->exec("CREATE TABLE IF NOT EXISTS strip_stats (day TEXT NOT NULL, consumer TEXT NOT NULL, n INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (day, consumer))");
        set_setting('strip_schema', '2');
    }
    $done = true;
}

// ---------------------------------------------------------------- Zustand

/** Ist GhostStrip gerade aus? '' = an, sonst Grund (fail closed: jeder Fehler = aus) */
function strip_off_reason(): string {
    try {
        if (setting(STRIP_ON_SETTING, '0') !== '1') return 'aus';
        require_once __DIR__ . '/nexusacct.php';
        if (nx_panic_on()) return 'panik';
        if (setting('maintenance', '0') === '1') return 'wartung';
        if (!dr_conf()) return 'darkroom';
        if (!strip_conf()) return 'schluessel';
        return '';
    } catch (Throwable $e) {
        error_log('strip: Zustand nicht lesbar – ' . $e->getMessage());
        return 'fehler';
    }
}
/** Bild-Vorschau in Discord erlaubt? (Besitzerin; Standard aus) */
function strip_preview_allowed(): bool {
    try { return setting(STRIP_PREVIEW_SETTING, '0') === '1'; } catch (Throwable $e) { return false; }
}

function strip_reason_text(string $why): string {
    return [
        'aus' => 'GhostStrip ist ausgeschaltet.',
        'panik' => 'Der Not-Aus der Webseite ist aktiv – alle 18+-Bereiche sind geschlossen.',
        'wartung' => 'Die Webseite ist gerade in Wartung.',
        'darkroom' => 'Der Darkroom ist auf diesem Server nicht eingerichtet.',
        'schluessel' => 'GhostStrip ist auf diesem Server nicht eingerichtet.',
        'nsfw' => 'Nur im NSFW-Modus der Medien (Recht „NSFW“, Verified 18+, Alter bestätigt).',
        'konto' => 'Keine aktive GhostID mit diesem Discord-Konto verknüpft.',
        'zugang' => 'Kein Zugang.',
        'fehler' => 'Die Prüfung ist gerade nicht möglich – bitte später erneut versuchen.',
    ][$why] ?? dr_reason_text($why);
}

// ---------------------------------------------------------------- Verbraucher + Schlüssel

/** Darf $consumer mit $key im Bereich $scope lesen? Nur die zwei Verbraucher, nur Bereich „strip“, nur der eigene Schlüssel. */
function strip_auth(string $consumer, string $scope, string $key): bool {
    if (!array_key_exists($consumer, STRIP_CONSUMERS) || STRIP_CONSUMERS[$consumer] !== $scope || $scope !== STRIP_SCOPE) return false;
    $c = strip_conf();
    if (!$c || !preg_match('/^[A-Za-z0-9]{48,256}$/', $key)) return false;
    return hash_equals($c[$consumer], $key);
}

/** Signatur einer Bot-Anfrage (base64url HMAC-SHA256 über den rohen JSON-Text) */
function strip_sign(string $body, string $key): string {
    return rtrim(strtr(base64_encode(hash_hmac('sha256', STRIP_SIG_CONTEXT . $body, $key, true)), '+/', '-_'), '=');
}

/** Abruf zählen (je Tag + Verbraucher – keine Angaben zu Personen) */
function strip_count(string $consumer): void {
    if (!array_key_exists($consumer, STRIP_CONSUMERS)) return;
    try {
        strip_schema();
        site_db()->prepare('INSERT INTO strip_stats (day, consumer, n) VALUES (?, ?, 1) ON CONFLICT (day, consumer) DO UPDATE SET n = n + 1')->execute([date('Y-m-d'), $consumer]);
    } catch (Throwable $e) { error_log('strip: Zähler – ' . $e->getMessage()); }
}
/** Abrufe der letzten $days Tage je Verbraucher */
function strip_stats(int $days = 7): array {
    $out = array_fill_keys(array_keys(STRIP_CONSUMERS), 0);
    try {
        strip_schema();
        $st = site_db()->prepare('SELECT consumer, SUM(n) AS n FROM strip_stats WHERE day >= ? GROUP BY consumer');
        $st->execute([date('Y-m-d', time() - max(0, $days - 1) * 86400)]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($out[$r['consumer']])) $out[$r['consumer']] = (int)$r['n'];
    } catch (Throwable $e) { /* nur Anzeige */ }
    return $out;
}

// ---------------------------------------------------------------- Freigabe (Opt-in je Konto, Standard aus)

/** passt eine Freigabe-Zeile zu diesem Konto? (gleiche ID UND gleicher Benutzername wie beim Erteilen – sonst gilt sie nicht) */
function strip_optin_match(?array $u, string $uname): bool {
    return $u && !empty($u['id']) && $uname !== '' && mb_strtolower((string)($u['username'] ?? '')) === mb_strtolower($uname);
}
function strip_optin_on(int $uid): bool {
    if ($uid <= 0) return false;
    try {
        strip_schema();
        $st = site_db()->prepare('SELECT uname FROM strip_optin WHERE user_id = ?'); $st->execute([$uid]);
        $v = $st->fetchColumn(); $st->closeCursor();
        return $v !== false && strip_optin_match(user_load($uid), (string)$v);
    } catch (Throwable $e) { return false; }
}
/**
 * alle Konten mit GÜLTIGER Freigabe → [ID => Konto] (ID + Name passen). Zeilen gelöschter Konten werden dabei entfernt ($prune, nur der Export –
 * so kann eine alte Freigabe nie an ein späteres Konto mit derselben ID fallen).
 */
function strip_optin_users(bool $prune = false): array {
    strip_schema();
    $db = site_db(); $out = [];
    foreach ($db->query('SELECT user_id, uname FROM strip_optin ORDER BY user_id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $id = (int)$r['user_id']; $u = $id > 0 ? user_load($id) : null;
        if (strip_optin_match($u, (string)$r['uname'])) { $out[$id] = $u; continue; }
        if ($prune && !$u) { $db->prepare('DELETE FROM strip_optin WHERE user_id = ?')->execute([$id]); audit('GhostStrip: Freigabe eines gelöschten Kontos entfernt', 'Konto-ID ' . $id, 'security'); }
    }
    return $out;
}
/** alle Konten mit gültiger Freigabe (IDs) */
function strip_optin_ids(): array { return array_keys(strip_optin_users()); }
/**
 * Freigabe setzen. Einschalten nur, wer gerade durch das Darkroom-Tor dürfte (dr_issue_reason – inkl. Zwei-Faktor dieser Anmeldung) und
 * GhostStrip an ist; Zurücknehmen geht IMMER (jede angemeldete Person für sich selbst). Audit (security). → true = geändert
 */
function strip_optin_set(array $u, bool $on): bool {
    $uid = (int)($u['id'] ?? 0);
    if ($uid <= 0 || ($on && !empty($u['preview']))) throw new StripError(dr_reason_text(!empty($u['preview']) ? 'vorschau' : 'login'), 403);   // Zurücknehmen geht auch in „Ansicht als Rolle“
    strip_schema();
    $db = site_db();
    if (!$on) {
        $st = $db->prepare('DELETE FROM strip_optin WHERE user_id = ?'); $st->execute([$uid]);
        if ($st->rowCount() < 1) return false;
        audit('GhostStrip: Freigabe zurückgenommen', 'Beiträge erscheinen ab dem nächsten Abruf nicht mehr (Webseite + Discord)', 'security', $u);
        return true;
    }
    $why = strip_off_reason() ?: dr_issue_reason($u) ?: strip_viewer_2fa_reason($u);
    if ($why !== '') throw new StripError(strip_reason_text($why), 403);
    if (strip_optin_on($uid)) return false;
    require_once __DIR__ . '/gwfeed.php';
    if (gwf_share_locked($uid)) throw new StripError(GWF_LOCKED_TEXT, 403);
    $full = user_load($uid);
    if (!$full || (string)($full['username'] ?? '') === '') throw new StripError(strip_reason_text('konto'), 403);
    $db->prepare('DELETE FROM strip_optin WHERE user_id = ?')->execute([$uid]);   // alte, nicht mehr passende Zeile (z. B. umbenannt)
    $db->prepare('INSERT INTO strip_optin (user_id, created, uname) VALUES (?, ?, ?)')->execute([$uid, time(), (string)$full['username']]);
    audit('GhostStrip: Freigabe erteilt', STRIP_OPTIN_TEXT, 'security', $u);
    return true;
}

/**
 * Für den Export (tools/darkroom-oidc.php strip-liste, nur root): Konten mit Freigabe, die gerade ein Darkroom-Konto haben dürften
 * (dr_deny_reason($u, true)). GhostStrip aus/Not-Aus/Wartung → keine (on = false).
 */
function strip_export_subs(): array {
    $why = strip_off_reason();
    if ($why !== '') return ['on' => false, 'why' => $why, 'subs' => []];
    $subs = [];
    foreach (strip_optin_users(true) as $id => $u) if (dr_deny_reason($u, true) === '') $subs[] = (string)$id;
    return ['on' => true, 'why' => '', 'subs' => $subs];
}

// ---------------------------------------------------------------- Index (vom Root-Export)

/**
 * Text bereinigen: Steuerzeichen und unsichtbare Zeichen weg, Länge begrenzen, Darkroom-Adressen in jeder Schreibweise entfernen (Punkt als
 * „.“, „%2e“, „[.]“, „(.)“, „。“/„．“/„｡“, mit/ohne Schema/Unterdomain), Erwähnungen anderer Darkroom-Konten (@name, @name@host) unkenntlich –
 * die haben NICHT freigegeben ($self = eigener Benutzername bleibt). Nie ein Weg am Tor vorbei.
 */
function strip_clean_text(string $s, int $max, string $host, string $self = ''): string {
    $s = (string)preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2060}-\x{2064}\x{feff}\x{00ad}]/u', '', $s);
    if ($host !== '') {
        $dot = '(?:\.|%2e|\[\.\]|\(\.\)|\{\.\}|\s*\[dot\]\s*|\s*\(dot\)\s*|\x{3002}|\x{ff0e}|\x{ff61})';
        $rx = implode($dot, array_map(fn($l) => preg_quote($l, '~'), explode('.', $host)));
        $s = (string)preg_replace('~(?:[a-z][a-z0-9+.-]*:(?://)?)?(?:[\p{L}\p{N}-]+' . $dot . ')*' . $rx . '(?![\p{L}\p{N}-])\S*~iu', '[Link entfernt]', $s);
    }
    $s = (string)preg_replace_callback('~(?<![\p{L}\p{N}_./@])@([A-Za-z0-9_.-]{1,64})(?:@[\p{L}\p{N}.-]+)?~u',
        fn($m) => ($self !== '' && strcasecmp($m[1], $self) === 0 && !str_contains($m[0], '@' . $m[1] . '@')) ? $m[0] : '@…', $s);
    $s = trim($s);
    return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
}

/** Ein Beitrag aus dem Index – streng geprüft; null = ungültig (wird ausgelassen) */
function strip_post_ok($p, string $host): ?array {
    if (!is_array($p)) return null;
    $id = $p['id'] ?? null; $sub = $p['sub'] ?? null; $user = $p['user'] ?? null; $at = $p['at'] ?? null; $media = $p['media'] ?? null;
    if (!is_string($id) || !preg_match('/^[0-9a-f]{24}$/', $id) || !is_string($sub) || !preg_match('/^[1-9][0-9]{0,11}$/', $sub)) return null;
    if (!is_string($user) || !preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $user) || !is_int($at) || $at <= 0) return null;
    if (!is_array($media) || !$media || count($media) > 10) return null;
    $ms = [];
    foreach ($media as $m) {
        if (!is_array($m) || !is_string($m['f'] ?? null) || !is_string($m['mime'] ?? null)) return null;
        $ext = STRIP_MIMES[$m['mime']] ?? '';
        if ($ext === '' || !preg_match('/^[0-9a-f]{32}\.' . $ext . '$/', $m['f'])) return null;
        $ms[] = ['f' => $m['f'], 'mime' => $m['mime'], 'w' => max(0, min(20000, (int)($m['w'] ?? 0))), 'h' => max(0, min(20000, (int)($m['h'] ?? 0))),
                 'alt' => strip_clean_text(is_string($m['alt'] ?? null) ? $m['alt'] : '', 1000, $host, $user)];
    }
    return ['id' => $id, 'sub' => $sub, 'user' => $user, 'name' => strip_clean_text(is_string($p['name'] ?? null) ? $p['name'] : '', 80, $host, $user),
            'caption' => strip_clean_text(is_string($p['caption'] ?? null) ? $p['caption'] : '', 2200, $host, $user), 'at' => $at, 'media' => $ms];
}

/** Index lesen → ['t' => Zeit, 'posts' => [...], 'why' => ''] – ohne Datei, unsicher, kaputt oder zu alt: leer mit Grund */
function strip_index(?int $now = null): array {
    $now = $now ?? time();
    $f = strip_dir() . '/index.json';
    clearstatcache(true, $f);
    if (!@is_file($f) || is_link($f) || !@is_readable($f)) return ['t' => 0, 'posts' => [], 'why' => 'kein-index'];
    $mode = @fileperms($f);
    if ($mode === false || ($mode & 0007)) return ['t' => 0, 'posts' => [], 'why' => 'unsicher'];
    $raw = (string)@file_get_contents($f, false, null, 0, 33554432);
    $d = json_decode($raw, true);
    if (!is_array($d) || ($d['v'] ?? 0) !== 1 || !is_int($d['t'] ?? null) || !is_array($d['posts'] ?? null)) return ['t' => 0, 'posts' => [], 'why' => 'kaputt'];
    if ($d['t'] > $now + 60 || $now - $d['t'] > STRIP_MAX_AGE) return ['t' => $d['t'], 'posts' => [], 'why' => 'veraltet'];
    $host = (string)(dr_conf()['host'] ?? '');
    $out = [];
    foreach ($d['posts'] as $p) if (($q = strip_post_ok($p, $host)) !== null) $out[] = $q;
    usort($out, fn($a, $b) => $b['at'] <=> $a['at']);
    return ['t' => $d['t'], 'posts' => $out, 'why' => ''];
}

/** freigegebene Beiträge (live gefiltert: Freigabe + Darkroom-Konto erlaubt + feste Sperrliste) – ohne Verbraucher-Prüfung, nur intern */
function strip_visible_posts(?int $now = null): array {
    if (strip_off_reason() !== '') return [];
    $ix = strip_index($now);
    if (!$ix['posts']) return [];
    $opt = strip_optin_users();
    require_once __DIR__ . '/gwfeed.php';
    $gone = gwf_moderated_refs('strip');   // von der Moderation ausgeblendet – gilt für alle Wege
    $ok = [];
    $out = [];
    foreach ($ix['posts'] as $p) {
        $uid = (int)$p['sub'];
        if (!isset($opt[$uid]) || isset($gone[$p['id']])) continue;
        if (!array_key_exists($uid, $ok)) $ok[$uid] = dr_deny_reason($opt[$uid], true) === '';
        // feste Sperrliste (Minderjährige) für ALLE Wege – Bereich der NSFW-Seite, strip.php, Bild-Proxy, Galerie-Quelle, Bot (Review 2026-12-19)
        if ($ok[$uid] && !strip_text_blocked($p['name'] . "\n" . $p['caption'] . "\n" . implode("\n", array_column($p['media'], 'alt')))) $out[] = $p;
    }
    return $out;
}

/**
 * DIE Schnittstelle (für beide Verbraucher): Schlüssel + Bereich prüfen, dann freigegebene Beiträge. Fremde Schlüssel/Bereiche → StripError 403.
 * $o: limit (1–50), before (Zeit, nur ältere), id (genau ein Beitrag), viewer (Konto der betrachtenden Person: blockierte Personen fehlen)
 */
function strip_api(string $consumer, string $scope, string $key, array $o = [], ?int $now = null): array {
    if (!strip_auth($consumer, $scope, $key)) throw new StripError(strip_reason_text('zugang'), 403);
    $why = strip_off_reason();
    if ($why !== '') return ['on' => false, 'why' => $why, 'posts' => []];
    $posts = strip_visible_posts($now);
    strip_count($consumer);
    if (!empty($o['viewer'])) $posts = strip_unblocked($o['viewer'], $posts);
    if (isset($o['id'])) return ['on' => true, 'why' => '', 'posts' => array_values(array_filter($posts, fn($p) => hash_equals($p['id'], (string)$o['id'])))];
    if (isset($o['q']) && trim((string)$o['q']) !== '') {   // Suche (nur Webseite: NSFW-Medien) – Text, #Hashtag, @Konto, -Ausschluss
        $terms = strip_query_parse((string)$o['q']);
        $posts = array_values(array_filter($posts, fn($p) => strip_query_match($p, $terms)));
    }
    $after = isset($o['after']) && is_string($o['after']) && preg_match('/^[0-9a-f]{24}$/', $o['after']) ? $o['after'] : '';
    $pos = $after !== '' ? array_search($after, array_column($posts, 'id'), true) : false;
    if ($pos !== false) $posts = array_slice($posts, $pos + 1);   // Blättern: genau nach dem letzten gezeigten Beitrag (gleiche Zeit ⇒ nichts doppelt/verloren)
    elseif (!empty($o['before'])) $posts = array_values(array_filter($posts, fn($p) => $p['at'] < (int)$o['before']));   // Beitrag inzwischen weg ⇒ nach Zeit
    return ['on' => true, 'why' => '', 'posts' => array_slice($posts, 0, max(1, min(50, (int)($o['limit'] ?? 12))))];
}

/** ohne Beiträge von Personen, die die betrachtende Person blockiert hat oder von denen sie blockiert ist (über alle Kennungen beider). Wirft, wenn nicht prüfbar. */
function strip_unblocked(array $viewer, array $posts): array {
    if (!$posts || empty($viewer['id'])) return $posts;
    require_once __DIR__ . '/ghostid.php'; require_once __DIR__ . '/nexuscomm.php';
    return nc_person_cached(function () use ($viewer, $posts): array {
        $bl = [];
        foreach (nc_person_ids(gid_cid((int)$viewer['id'])) as $id) $bl += gid_block_set($id);
        if (!$bl) return $posts;
        $out = [];
        foreach (array_unique(array_column($posts, 'sub')) as $sub) $out[$sub] = !array_intersect_key(array_flip(array_map('strtolower', nc_person_ids(gid_cid((int)$sub)))), $bl);
        return array_values(array_filter($posts, fn($p) => $out[$p['sub']]));
    });
}

/** Suchbegriffe zerlegen: „@konto“, „#hashtag“, sonst Text; „-“ davor = ausschließen. Höchstens 12, je 1–64 Zeichen. → [[art, wert, aus], …] */
function strip_query_parse(string $q): array {
    $out = [];
    foreach (preg_split('/\s+/u', mb_strtolower(trim(mb_substr($q, 0, 300)))) ?: [] as $w) {
        $neg = $w !== '' && $w[0] === '-';
        if ($neg) $w = substr($w, 1);
        if ($w === '') continue;
        if ($w[0] === '@') { $v = substr($w, 1); $k = 'user'; if (!preg_match('/^[a-z0-9_.-]{1,64}$/', $v)) continue; }
        elseif ($w[0] === '#') { $v = mb_substr($w, 1); $k = 'tag'; if (!preg_match('/^[\p{L}\p{N}_]{1,64}$/u', $v)) continue; }
        else { $v = mb_substr($w, 0, 64); $k = 'text'; }
        $out[] = [$k, $v, $neg];
        if (count($out) >= 12) break;
    }
    return $out;
}
/** Hashtags eines Bildtexts (klein, ohne #, eindeutig) */
function strip_hashtags(string $caption): array {
    preg_match_all('/(?<![\p{L}\p{N}_&\/])#([\p{L}\p{N}_]{1,64})/u', $caption, $m);
    return array_values(array_unique(array_map('mb_strtolower', $m[1] ?? [])));
}
/** passt ein Beitrag zu ALLEN Suchbegriffen? */
function strip_query_match(array $p, array $terms): bool {
    $tags = null;
    $hay = null;
    foreach ($terms as [$k, $v, $neg]) {
        if ($k === 'user') $hit = strtolower($p['user']) === $v;
        elseif ($k === 'tag') { $tags ??= strip_hashtags($p['caption']); $hit = in_array($v, $tags, true); }
        else { $hay ??= mb_strtolower($p['user'] . "\n" . $p['name'] . "\n" . $p['caption'] . "\n" . implode("\n", array_column($p['media'], 'alt'))); $hit = mb_strpos($hay, $v) !== false; }
        if ($hit === $neg) return false;
    }
    return true;
}

/** Bild-Datei eines freigegebenen Beitrags (Pfad + Typ) oder null – nur Dateinamen aus dem gefilterten Index, nur im Export-Ordner */
function strip_media_file(array $posts, string $f): ?array {
    if (!preg_match('/^[0-9a-f]{32}\.(jpg|png|gif|webp)$/', $f)) return null;
    foreach ($posts as $p) foreach ($p['media'] as $m) {
        if (!hash_equals($m['f'], $f)) continue;
        $path = strip_dir() . '/m/' . $f;
        clearstatcache(true, $path);
        if (!@is_file($path) || is_link($path) || (int)@filesize($path) <= 0 || (int)@filesize($path) > STRIP_MEDIA_MAX) return null;
        return ['path' => $path, 'mime' => $m['mime'], 'size' => (int)filesize($path)];
    }
    return null;
}

/**
 * Aufbewahrte Kopien gemeldeter Beiträge, die aus dem Export gefallen sind (Ordner h/, vom Root-Export; höchstens 90 Tage). NUR für die 18+-
 * Moderation (inc/modules/gwfmod.php prüft das Recht) – nie in Ansicht, Galerie, Proxy oder Bot.
 */
function strip_held_posts(?int $now = null): array {
    $now = $now ?? time();
    $f = strip_dir() . '/h/index.json';
    clearstatcache(true, $f);
    if (!@is_file($f) || is_link($f) || !@is_readable($f) || ((int)@fileperms($f) & 0007)) return [];
    $d = json_decode((string)@file_get_contents($f, false, null, 0, 33554432), true);
    if (!is_array($d) || ($d['v'] ?? 0) !== 1 || !is_array($d['posts'] ?? null)) return [];
    $host = (string)(dr_conf()['host'] ?? '');
    $out = [];
    foreach ($d['posts'] as $p)
        if (is_array($p) && is_int($p['since'] ?? null) && $now - $p['since'] <= 7776000 && ($q = strip_post_ok($p, $host)) !== null) $out[] = $q;
    return $out;
}
/** Bild einer aufbewahrten Kopie (wie strip_media_file, aus h/m) */
function strip_held_media(array $posts, string $f): ?array {
    if (!preg_match('/^[0-9a-f]{32}\.(jpg|png|gif|webp)$/', $f)) return null;
    foreach ($posts as $p) foreach ($p['media'] as $m) {
        if (!hash_equals($m['f'], $f)) continue;
        $path = strip_dir() . '/h/m/' . $f;
        clearstatcache(true, $path);
        if (!@is_file($path) || is_link($path) || (int)@filesize($path) <= 0 || (int)@filesize($path) > STRIP_MEDIA_MAX) return null;
        return ['path' => $path, 'mime' => $m['mime'], 'size' => (int)filesize($path)];
    }
    return null;
}

// ---------------------------------------------------------------- Tore der Betrachter

/** Website-Betrachter (NSFW-Seite, strip.php): '' = darf sehen. NSFW-Tor (wie medien.php im NSFW-Modus) UND Darkroom-Tor inkl. Zwei-Faktor. */
function strip_viewer_reason(?array $u): string {
    try {
        $off = strip_off_reason();
        if ($off !== '') return $off;
        if (!$u || empty($u['id'])) return 'login';
        if (!empty($u['preview'])) return 'vorschau';
        require_once __DIR__ . '/medien.php';
        if (medien_gate($u)['mode'] !== 'nsfw') return 'nsfw';
        require_once __DIR__ . '/gwfeed.php'; require_once __DIR__ . '/ghostid.php';
        foreach (gwf_author_ids((int)$u['id']) as $id) if (nx_private_on($id)) return 'nsfw';   // Ein-Klick-Privat auch an einer nur über die App verbundenen VRChat-ID (v18_allowed kennt nur die der Webseite)
        return dr_issue_reason($u) ?: strip_viewer_2fa_reason($u);
    } catch (Throwable $e) {
        error_log('strip: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

/**
 * 🔐 Anmeldung ohne zweiten Faktor (2FA-Hebel, inc/core/twofa.php: Schalter der Besitzerin, Markierung „no2fa“) zählt NIE – auch nicht, wenn
 * dr_2fa_reason() sie einmal anders sähe (doppelt, fail closed). '' = ok
 */
function strip_viewer_2fa_reason(array $u): string {
    if (!function_exists('twofa_session_unproved')) require_once dirname(__DIR__) . '/core/twofa.php';
    if (!empty($_SESSION['auth']['no2fa']) && !twofa_session_proved($u)) return 'zweifaktor_anmeldung';   // Markierung der Anmeldung (auch ohne aktive Sitzung)
    if (twofa_session_unproved($u)) return 'zweifaktor_anmeldung';
    return '';
}

/** Discord-Betrachter (Bot): '' = darf sehen. Verknüpftes, aktives Konto + NSFW-Tor (nsfw.browse, Verified 18+) + Darkroom-Tor + Zwei-Faktor am Konto. */
function strip_discord_reason(string $discordId): string {
    try {
        $off = strip_off_reason();
        if ($off !== '') return $off;
        if (!preg_match('/^\d{15,22}$/', $discordId)) return 'konto';
        require_once dirname(__DIR__) . '/core/accounts.php';
        acc_schema();
        $st = site_db()->prepare("SELECT id FROM users WHERE discord_id = ? AND discord_id <> ''"); $st->execute([$discordId]);
        $id = (int)$st->fetchColumn(); $st->closeCursor();
        $u = $id ? user_load($id) : null;
        if (!$u || empty($u['active']) || user_expired($u)) return 'konto';
        require_once __DIR__ . '/medien.php';
        if (!medien_nsfw_allowed($u)) return 'nsfw';
        $why = dr_deny_reason($u);
        if ($why !== '') return $why;
        if (!empty($u['must_change_pw'])) return 'passwort';
        return dr_2fa_reason($u);   // Zwei-Faktor am Konto Pflicht (wie der Darkroom)
    } catch (Throwable $e) {
        error_log('strip: Prüfung (Discord) fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

// ---------------------------------------------------------------- Bot-Schnittstelle (stripapi.php)

/** Nur das, was der Bot braucht – keine Bildtexte der Bilder, keine Konten-IDs */
function strip_bot_post(array $p, string $site): array {
    return ['id' => $p['id'], 'user' => $p['user'], 'name' => $p['name'], 'caption' => mb_substr($p['caption'], 0, 1000), 'at' => $p['at'],
            'n' => count($p['media']), 'url' => $site . '/strip.php?p=' . $p['id']];
}

/**
 * Bot-Anfrage prüfen und ausführen → [HTTP-Code, Antwort]. Kopfzeile X-GN-Strip = strip_sign(roher Text, Bot-Schlüssel); im JSON:
 * a (feed|media), ts (± 120 s), n (32 hex, einmalig), discord (ID der fragenden Person), limit/before (feed), id + i (media).
 * Andere Schlüssel (Web-Schlüssel, Bot-SSO/botapi, Web-API, Claude-Konnektor, Social-API) passen nie.
 */
function strip_bot_handle(string $raw, string $sig, ?int $now = null): array {
    $now = $now ?? time();
    try {
        $c = strip_conf();
        if (!$c) throw new StripError(strip_reason_text('schluessel'), 503);
        if ($raw === '' || strlen($raw) > STRIP_MAX_BODY) throw new StripError('Ungültige Anfrage.', 400);
        if (!preg_match('/^[A-Za-z0-9_-]{43}$/', $sig) || !strip_auth('bot', STRIP_SCOPE, $c['bot']) || !hash_equals(strip_sign($raw, $c['bot']), $sig)) throw new StripError('Signatur falsch.', 403);
        $in = json_decode($raw, true);
        if (!is_array($in)) throw new StripError('Ungültiges JSON.', 400);
        if (abs($now - (int)($in['ts'] ?? 0)) > STRIP_WINDOW) throw new StripError('Zeitstempel abgelaufen.', 403);
        require_once __DIR__ . '/botapi.php';
        if (!preg_match('/^[0-9a-f]{32}$/', (string)($in['n'] ?? '')) || !botapi_nonce_ok('strip:' . $in['n'], $now)) throw new StripError('Anfrage schon benutzt.', 403);
        $a = (string)($in['a'] ?? '');
        if (!in_array($a, ['feed', 'media'], true)) throw new StripError('Unbekannte Aktion.', 400);
        $off = strip_off_reason();
        if ($off !== '') return [200, ['on' => false, 'why' => $off, 'posts' => []]];   // Not-Aus/aus/Wartung: nichts
        $why = strip_discord_reason((string)($in['discord'] ?? ''));
        if ($why !== '') return [200, ['on' => true, 'allowed' => false, 'why' => $why, 'text' => strip_reason_text($why), 'posts' => []]];
        $site = rtrim((string)(dr_conf()['site'] ?? ''), '/');
        if ($a === 'feed') {
            $r = strip_api('bot', STRIP_SCOPE, $c['bot'], ['limit' => max(1, min(5, (int)($in['limit'] ?? 3))), 'before' => (int)($in['before'] ?? 0)], $now);
            return [200, ['on' => true, 'allowed' => true, 'why' => '', 'preview' => strip_preview_allowed(), 'posts' => array_map(fn($p) => strip_bot_post($p, $site), $r['posts'])]];
        }
        // media: nur mit Erlaubnis der Besitzerin (Bild landet bei Discord = US-Anbieter)
        if (!strip_preview_allowed()) return [200, ['on' => true, 'allowed' => true, 'preview' => false, 'why' => 'vorschau-aus']];
        $id = (string)($in['id'] ?? ''); $i = (int)($in['i'] ?? 0);
        if (!preg_match('/^[0-9a-f]{24}$/', $id) || $i < 0 || $i > 9) throw new StripError('Ungültige Angabe.', 400);
        $r = strip_api('bot', STRIP_SCOPE, $c['bot'], ['id' => $id], $now);
        $p = $r['posts'][0] ?? null;
        $m = $p['media'][$i] ?? null;
        $file = $m ? strip_media_file([$p], $m['f']) : null;
        if (!$file || $file['size'] > STRIP_BOT_MEDIA_MAX) return [200, ['on' => true, 'allowed' => true, 'preview' => true, 'why' => 'kein-bild']];
        $bin = (string)@file_get_contents($file['path']);
        if ($bin === '') return [200, ['on' => true, 'allowed' => true, 'preview' => true, 'why' => 'kein-bild']];
        return [200, ['on' => true, 'allowed' => true, 'preview' => true, 'mime' => $file['mime'], 'name' => 'ghoststrip.' . STRIP_MIMES[$file['mime']], 'b64' => base64_encode($bin)]];
    } catch (StripError $e) {
        return [$e->getCode() ?: 400, ['error' => $e->getMessage()]];
    } catch (Throwable $e) {
        error_log('stripapi: ' . $e->getMessage());
        return [500, ['error' => 'Interner Fehler.']];
    }
}

/** Einstieg für stripapi.php */
function strip_bot_endpoint(): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); echo json_encode(['error' => 'Nur POST.']); return; }
    try {
        require_once __DIR__ . '/nexuswarn.php';
        if (nw_rate_over('stripapi|' . client_ip(), 240)) { http_response_code(429); echo json_encode(['error' => 'Zu viele Anfragen.']); return; }
    } catch (Throwable $e) { http_response_code(503); echo json_encode(['error' => 'Gerade nicht möglich.']); return; }
    $raw = (string)file_get_contents('php://input', false, null, 0, STRIP_MAX_BODY + 1);
    [$code, $out] = strip_bot_handle($raw, (string)($_SERVER['HTTP_X_GN_STRIP'] ?? ''));
    http_response_code($code);
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// ---------------------------------------------------------------- Ansicht (NSFW-Seite + strip.php)

/** Beiträge für die Webseite (Verbraucher „web“ mit eigenem Schlüssel) – leer bei jedem Fehler. $viewer: wer schaut (Blockierungen gelten) */
function strip_web_posts(array $o = [], ?array $viewer = null): array {
    if ($viewer) $o['viewer'] = $viewer;
    try {
        $c = strip_conf();
        if (!$c) return [];
        return strip_api('web', STRIP_SCOPE, $c['web'], $o)['posts'];
    } catch (Throwable $e) {
        error_log('strip: ' . $e->getMessage());
        return [];
    }
}

/** ein Beitrag als HTML-Karte (alles escaped; Bilder nur über strip.php) */
function strip_card_html(array $p, bool $full = false): string {
    $h = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $imgs = '';
    foreach ($full ? $p['media'] : array_slice($p['media'], 0, 1) as $m) {
        $imgs .= '<img src="strip.php?m=' . $h($m['f']) . '&amp;p=' . $h($p['id']) . '" alt="' . $h($m['alt'] !== '' ? $m['alt'] : 'Bild von @' . $p['user']) . '"'
            . ($m['w'] && $m['h'] ? ' width="' . (int)$m['w'] . '" height="' . (int)$m['h'] . '"' : '') . ' loading="lazy" decoding="async" referrerpolicy="no-referrer"'
            . ' style="display:block;width:100%;height:auto;border-radius:10px;margin-bottom:8px">';
    }
    $cap = $p['caption'];
    if (!$full && mb_strlen($cap) > 200) $cap = mb_substr($cap, 0, 199) . '…';
    $more = !$full && count($p['media']) > 1 ? ' · ' . count($p['media']) . ' Bilder' : '';
    return '<article class="gs-post" id="gs-' . $h($p['id']) . '">'
        . ($full ? $imgs : '<a href="strip.php?p=' . $h($p['id']) . '" style="display:block">' . $imgs . '</a>')
        . '<div class="gs-meta"><b>' . $h($p['name'] !== '' ? $p['name'] : $p['user']) . '</b> <span class="muted">@' . $h($p['user']) . ' · ' . $h(date('d.m.Y H:i', $p['at'])) . $h($more) . '</span></div>'
        . ($cap !== '' ? '<p style="white-space:pre-wrap;margin:.4rem 0 0">' . $h($cap) . '</p>' : '')
        . '</article>';
}

/** Freigabe-Formular (an/aus) – Text der Einwilligung steht wörtlich dabei */
function strip_optin_form_html(int $uid, string $back = 'medien'): string {
    $on = strip_optin_on($uid);
    if (!$on && strip_optin_locked($uid)) return '<p class="gs-optin gs-optin-locked muted" style="margin:.6rem 0">Neu freigeben kannst du gerade nicht – nur die 18+-Moderation kann es wieder erlauben.</p>';
    $also = !$on && setting('gwf_on', '0') === '1';   // vor dem Erteilen sagen, wo die Freigabe noch gilt
    return '<form method="post" action="strip.php" class="gs-optin" style="display:flex;flex-wrap:wrap;align-items:center;gap:10px;margin:.6rem 0">' . csrf_field()
        . '<input type="hidden" name="act" value="' . ($on ? STRIP_OPTOUT_ACT : 'optin') . '"><input type="hidden" name="back" value="' . ($back === 'strip' ? 'strip' : 'medien') . '">'
        . '<span><b>' . ($on ? 'Freigabe an' : 'Freigabe aus (Standard)') . '</b> – „' . htmlspecialchars(STRIP_OPTIN_TEXT, ENT_QUOTES, 'UTF-8') . '“ '
        . '<span class="muted small">Nur deine öffentlichen Darkroom-Beiträge, nie Follower-/private Beiträge oder Nachrichten. Zurücknehmen wirkt beim nächsten Abruf.'
        . ($also ? ' Gilt auch für „Beiträge“ im 18+-Bereich – sichtbar nur für verifizierte Erwachsene (Verified 18+) mit eigener Einwilligung.' : '') . '</span></span>' . ($also ? '<input type="hidden" name="hinweis" value="1">' : '')
        . '<button type="submit" class="btn btn-sm' . ($on ? '' : ' btn-gold') . '" style="min-height:44px"' . (!$on && vo_active() ? ' disabled title="' . htmlspecialchars(VO_MSG, ENT_QUOTES, 'UTF-8') . '"' : '') . '>' . ($on ? 'Freigabe zurücknehmen' : 'Meine Beiträge freigeben') . '</button></form>'
        . ($on ? strip_optin_hint_html($uid, $back) : '');
}

/** Neu freigeben gesperrt (gwf_share_locked)? Nicht prüfbar = gesperrt – strip_optin_set prüft es selbst noch einmal */
function strip_optin_locked(int $uid): bool {
    try { require_once __DIR__ . '/gwfeed.php'; return gwf_share_locked($uid); } catch (Throwable $e) { error_log('strip: Freigabe-Sperre – ' . get_class($e)); return true; }
}

/** einmaliger Hinweis, wo die bestehende Freigabe noch gilt – nur solange die Ansicht dafür an ist, sonst nichts im HTML; nie werfend */
function strip_optin_hint_html(int $uid, string $back): string {
    try {
        if (setting('gwf_on', '0') !== '1') return '';
        require_once __DIR__ . '/ghost18feed.php';
        return g18f_strip_manage_hint($uid, $back);
    } catch (Throwable $e) { error_log('strip: Hinweis – ' . get_class($e)); return ''; }
}

/** Abschnitt „🔞 GhostStrip“ auf der NSFW-Seite – '' (nichts im HTML), wenn das Tor nicht erfüllt ist */
function medien_strip_html(?array $u): string {
    if (strip_viewer_reason($u) !== '') return '';
    $posts = strip_web_posts(['limit' => 12], $u);
    $grid = '';
    foreach ($posts as $p) $grid .= strip_card_html($p);
    return '<div class="nl-grid" style="margin-top:18px"><section class="panel sz-xl gs-strip" aria-label="GhostStrip"><div class="panel-title"><span>// 18+ GhostStrip</span></div>'
        . '<p class="muted small">Freigegebene, öffentliche Beiträge aus dem Darkroom – nur für verifizierte Erwachsene mit Zwei-Faktor. Nichts davon ist öffentlich.</p>'
        . strip_optin_form_html((int)$u['id'])
        . ($grid !== '' ? '<div class="gs-grid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:14px">' . $grid . '</div>'
                        : '<div class="ns-empty">Noch keine freigegebenen Beiträge.</div>')
        . '</section></div>';
}

// ---------------------------------------------------------------- Quelle „🔞 GhostStrip“ in den NSFW-Medien (Suche, Lightbox)

/** Name der Quelle in den NSFW-Medien – steht NICHT in NSFW_PROVIDERS (nie Bot/Automatik/Discord/Favoriten/gespeicherte Suchen, nie SFW) */
const STRIP_GALLERY_ID = 'strip';

/**
 * Eintrag für die Quellen-Liste der NSFW-Medien – null, wenn das volle Tor (strip_viewer_reason: Not-Aus/Wartung/aus, NSFW-Modus, Darkroom-Tor,
 * Zwei-Faktor dieser Anmeldung) nicht erfüllt ist. Dann taucht die Quelle nirgends auf (nicht in der Liste, nicht im JSON der Seite).
 */
function strip_gallery_source(?array $u): ?array {
    if (strip_viewer_reason($u) !== '') return null;
    return ['name' => 'GhostStrip', 'icon' => '🔞', 'hint' => 'Freigegebene, öffentliche Beiträge aus dem Darkroom – Text, #Hashtag oder @Konto, leer = neueste. Nur hier, nie im Bot, nicht nach Discord, keine Favoriten.',
            'nsfw' => true, 'sfw' => false, 'fmt' => 'strip', 'auto' => false, 'cats' => null, 'needs_key' => false, 'user' => '', 'has_key' => false];
}

/** ein Beitrag im Format der NSFW-Medien (Bilder nur über strip.php mit Tor, keine fremden Rechner) */
function strip_gallery_post(array $p, string $drUrl = ''): array {
    $src = fn(array $m) => 'strip.php?m=' . rawurlencode($m['f']) . '&p=' . rawurlencode($p['id']);
    $first = $p['media'][0];
    $one = $src($first);
    $title = ($p['name'] !== '' ? $p['name'] . ' ' : '') . '@' . $p['user'];
    return ['key' => 'strip:' . $p['id'], 'provider' => STRIP_GALLERY_ID, 'id' => $p['id'], 'url' => $one, 'sample' => $one, 'preview' => $one,
            'v_url' => $one, 'v_sample' => $one, 'v_preview' => $one, 'x_url' => $one, 'x_sample' => $one, 'x_preview' => $one,
            'ext' => STRIP_MIMES[$first['mime']] ?? '', 'video' => false, 'w' => $first['w'], 'h' => $first['h'], 'rating' => 'e', 'score' => 0, 'favs' => 0,
            'tags' => array_slice(strip_hashtags($p['caption']), 0, 40), 'artists' => [$p['user']], 'sources' => [], 'acct' => $p['user'],
            'media' => array_map(fn($m) => ['t' => 'image', 'src' => $src($m), 'alt' => $m['alt'], 'w' => $m['w'], 'h' => $m['h']], $p['media']),
            'page' => 'strip.php?p=' . $p['id'], 'title' => $title, 'text' => $p['caption'], 'at' => date('c', $p['at']),
            // „Im Darkroom öffnen“: der Index kennt bewusst keine Darkroom-Adressen der Beiträge – also das Profil der Person, nur wenn der Darkroom-Link
            // für die betrachtende Person ohnehin erscheint (dr_link_url, wie „🔞 Darkroom öffnen“ auf derselben Seite)
            'dr' => $drUrl !== '' ? $drUrl . rawurlencode($p['user']) : '', 'fav' => false];
}

/** eindeutige Begriffe der festen Sperrliste, die auch als Wortteil sperren („#TeenLoli“, „lolis“, „schoolgirls“) – mehrdeutige („teen“ in „eighteen“) nicht */
const STRIP_BLOCK_INFIX = ['loli', 'shota', 'jailbait', 'underage', 'preteen', 'toddler', 'schoolgirl'];

/** Wörter eines Texts in Reihenfolge: NFKC (Vollbreite/Sonderformen → normal), klein, getrennt an allem außer Buchstaben/Ziffern (auch „_“, „#“, „.“) */
function strip_block_words(string $s): array {
    if (class_exists('Normalizer')) { $n = Normalizer::normalize($s, Normalizer::FORM_KC); if (is_string($n)) $s = $n; }
    return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($s)) ?: [], 'strlen'));
}

/**
 * true = Text enthält einen gesperrten Begriff: feste Sperrliste (NSFW_FORCED_BLACKLIST) und $own (eigene Sperrliste der Galerie) als ganzes Wort
 * bzw. Wortfolge („female_child“ = „female child“/„#female_child“), eindeutige Begriffe (STRIP_BLOCK_INFIX) auch als Wortteil, die feste Liste dazu in
 * Schreibvarianten (strip_variant_blocked). Im Zweifel sperren.
 */
function strip_text_blocked(string $s, array $own = []): bool {
    require_once __DIR__ . '/nsfw.php';
    if (!mb_check_encoding($s, 'UTF-8')) return true;   // nicht prüfbar → gesperrt
    $w = strip_block_words($s);
    if (!$w) return strip_variant_blocked($s);   // z. B. nur Flaggen-Buchstaben
    $joined = '_' . implode('_', $w) . '_';
    foreach (array_merge(NSFW_FORCED_BLACKLIST, $own) as $b) {
        $bw = strip_block_words((string)$b);
        if ($bw && str_contains($joined, '_' . implode('_', $bw) . '_')) return true;
    }
    foreach ($w as $x) foreach (STRIP_BLOCK_INFIX as $b) if (str_contains($x, $b)) return true;
    return strip_variant_blocked($s);
}

/** gleich aussehende Buchstaben anderer Schriften (nur in Wörtern, die sie mit lateinischen mischen), Kapitälchen */
const STRIP_BLOCK_LOOKALIKE = ['а' => 'a', 'в' => 'b', 'с' => 'c', 'ԁ' => 'd', 'е' => 'e', 'ё' => 'e', 'һ' => 'h', 'н' => 'h', 'і' => 'i', 'ј' => 'j', 'к' => 'k', 'ӏ' => 'l', 'м' => 'm',
    'о' => 'o', 'р' => 'p', 'ѕ' => 's', 'т' => 't', 'υ' => 'u', 'ц' => 'u', 'у' => 'y', 'х' => 'x', 'α' => 'a', 'β' => 'b', 'ϲ' => 'c', 'ε' => 'e', 'η' => 'n', 'ι' => 'i', 'κ' => 'k', 'ν' => 'v',
    'ο' => 'o', 'ρ' => 'p', 'σ' => 'o', 'τ' => 't', 'χ' => 'x', 'γ' => 'y'];
const STRIP_BLOCK_SMALLCAPS = ['ᴀ' => 'a', 'ʙ' => 'b', 'ᴄ' => 'c', 'ᴅ' => 'd', 'ᴇ' => 'e', 'ɢ' => 'g', 'ʜ' => 'h', 'ɪ' => 'i', 'ı' => 'i', 'ᴊ' => 'j', 'ᴋ' => 'k', 'ʟ' => 'l', 'ᴍ' => 'm', 'ɴ' => 'n', 'ᴏ' => 'o',
    'ᴘ' => 'p', 'ʀ' => 'r', 'ꜱ' => 's', 'ᴛ' => 't', 'ᴜ' => 'u', 'ʏ' => 'y', 'ł' => 'l', 'ø' => 'o', 'đ' => 'd'];

/**
 * Schreibvarianten der festen Sperrliste (nur zusätzlich, macht nie etwas wieder erlaubt): unsichtbare Zeichen und Akzente im Wort, gleich aussehende
 * Buchstaben anderer Schriften, Ziffern/Zeichen statt Buchstaben, gedehnte Buchstaben, einzeln geschriebene Buchstaben („x y z“), Satzzeichen im Wort,
 * Mehrzahl, dazu die japanischen Begriffe der Pixiv-Liste und die deutschen/französischen (nsfw_minor_defr, nsfw.php). Nicht erkennbar: Umschreibungen und mitten im Wort gesetzte Leerzeichen.
 */
function strip_variant_blocked(string $s): bool {
    require_once __DIR__ . '/nsfw.php';
    if (nsfw_minor_defr($s)) return true;   // deutsche und französische Begriffe: dieselbe Liste wie GhostMedia
    static $one = null, $long = null, $ja = null, $infix = null;
    if ($one === null) {
        require_once __DIR__ . '/nsfwpixiv.php';   // NSFW_PIXIV_BLOCK_JA
        $one = $long = [];
        foreach (NSFW_FORCED_BLACKLIST as $b) { $bw = strip_block_words($b); if (count($bw) === 1) $one[$bw[0]] = strlen($bw[0]) > 2; }
        foreach ($one as $b => $l) if ($l) $long[] = preg_quote((string)$b, '/');
        $long = '/' . implode('|', $long) . '/';
        $infix = '/' . implode('|', array_map(fn($b) => preg_quote($b, '/'), STRIP_BLOCK_INFIX)) . '/';
        $ja = '/' . implode('|', array_filter(NSFW_PIXIV_BLOCK_JA, fn($b) => !preg_match('/^[a-z]+$/', $b))) . '/u';
    }
    $clean = fn(string $x): string => (string)preg_replace('/[\p{Cf}\x{00}-\x{08}\x{0b}\x{0c}\x{0e}-\x{1f}\x{7f}\x{034f}\x{115f}\x{1160}\x{17b4}\x{17b5}\x{180b}-\x{180e}\x{3164}\x{fe00}-\x{fe0f}\x{ffa0}]+/u', '', $x);
    $kc = class_exists('Normalizer') ? (string)Normalizer::normalize($clean($s), Normalizer::FORM_KC) : $clean($s);
    if (preg_match($ja, $kc) || preg_match(NSFW_PIXIV_BLOCK_RX, $kc) !== 0) return true;
    $t = class_exists('Normalizer') ? (string)Normalizer::normalize($kc, Normalizer::FORM_KD) : $kc;
    $t = mb_strtolower((string)preg_replace('/\p{M}+/u', '', $t));
    if (preg_match('/[^\x00-\x7f]/', $t)) {
        $t = (string)preg_replace_callback('/[\x{1f1e6}-\x{1f1ff}]/u', fn($m) => chr(mb_ord($m[0]) - 0x1f1e6 + 97), $t);   // Flaggen-Buchstaben
        $t = strtr($t, STRIP_BLOCK_SMALLCAPS);
        $t = (string)preg_replace_callback('/[\p{L}\p{N}]+/u', fn($m) => preg_match('/[a-z]/', $m[0]) ? strtr($m[0], STRIP_BLOCK_LOOKALIKE) : $m[0], $t);
    }
    $t = (string)preg_replace(['/@(?=[\p{L}\p{N}])/u', '/\$(?=\p{L})/u', '/(?<=\p{L})[!|](?=\p{L})/u'], ['a', 's', 'i'], $t) . "\n" . $t;
    // $x als ganzes Wort (auch Mehrzahl; nicht bei „minor“: „no minors“ ist der übliche Hinweis)
    $word = function (string $x) use ($one): bool {
        if (isset($one[$x])) return true;
        $st = str_ends_with($x, 'ies') ? substr($x, 0, -3) . 'y' : (str_ends_with($x, 's') ? substr($x, 0, -1) : '');
        return $st !== 'minor' && !empty($one[$st]);
    };
    $forms = function (string $x): array {
        $o = [$x];
        if (preg_match('/(\p{L})\1{2}/u', $x)) { $o[] = (string)preg_replace('/(\p{L})\1{2,}/u', '$1', $x); $o[] = (string)preg_replace('/(\p{L})\1{2,}/u', '$1$1', $x); }
        if (preg_match('/[013457]/', $x) && preg_match('/\p{L}/u', $x)) foreach ($o as $y) { $l = strtr($y, '03457', 'oeast'); $o[] = strtr($l, '1', 'l'); $o[] = strtr($l, '1', 'i'); }
        return $o;
    };
    $run = '';
    foreach (array_merge(preg_split('/[^\p{L}\p{N}]+/u', $t) ?: [], ['']) as $x) {
        if (mb_strlen($x) === 1) { $run .= $x; continue; }
        if (mb_strlen($run) > 2) foreach ($forms($run) as $y) if (preg_match($long, $y)) return true;
        $run = '';
        if ($x !== '') foreach ($forms($x) as $y) if ($word($y) || preg_match($infix, $y)) return true;
    }
    foreach (preg_split('/\s+/u', $t) ?: [] as $x) {   // Satzzeichen im Wort: nur als ganzes Wort („Screenshot-Album“ ist keins)
        $y = (string)preg_replace('/[^\p{L}\p{N}]+/u', '', $x);
        if ($y === $x || strlen($y) < 3 || strlen($y) > 24) continue;
        foreach ($forms($y) as $z) if ($word($z)) return true;
    }
    return false;
}

/**
 * Suche/Feed der Quelle GhostStrip für die NSFW-Medien → ['posts', 'more', 'hidden', 'cursor'] oder null (Tor nicht erfüllt – der Aufrufer
 * antwortet dann wie bei jeder unbekannten Quelle). Feste Sperrliste + eigene Blacklist der Galerie gelten für Suchbegriffe und alles Sichtbare (strip_text_blocked).
 * $cursor = „<Zeit>.<Beitrags-ID>“ des letzten gezeigten Beitrags.
 */
function strip_gallery_search(?array $u, string $q, string $cursor = '', int $limit = 40): ?array {
    if (strip_viewer_reason($u) !== '') return null;
    require_once __DIR__ . '/nsfw.php';
    $q = trim(mb_substr($q, 0, 300));
    foreach (strip_query_parse($q) as [$k, $v, $neg]) {   // Sperrliste: wie die Booru-Suche UND wortweise (Text-Suche ist Teilwort-Suche, „#te_en“/„teen.“/Vollbreite …)
        if ($neg || $k === 'user') continue;
        nsfw_parse_tags($v);   // wirft „Diese Suche ist gesperrt.“
        if (strip_text_blocked($v)) throw new NsfwError('Diese Suche ist gesperrt.');
    }
    $limit = max(1, min(48, $limit));
    $o = ['limit' => $limit + 1, 'q' => $q];
    if (preg_match('/^(\d{1,12})\.([0-9a-f]{24})$/', $cursor, $m)) $o += ['before' => (int)$m[1], 'after' => $m[2]];
    $posts = strip_web_posts($o, $u);
    $more = count($posts) > $limit;
    $posts = array_slice($posts, 0, $limit);
    $last = $posts ? end($posts) : null;
    $own = nsfw_user_blacklist_active();   // Besitzerin ohne Filter: nur Minderjährigen-Einträge (nsfw.php); feste Liste + Teilwörter gelten immer
    $hidden = 0;
    $dr = dr_link_url($u);
    $out = [];
    foreach ($posts as $p) {
        // eigene Sperrliste der Galerie auf ALLES Sichtbare (Name, Bildtext inkl. Hashtags, Bildbeschreibungen); die feste gilt schon in strip_visible_posts
        if (strip_text_blocked($p['name'] . "\n" . $p['caption'] . "\n" . implode("\n", array_column($p['media'], 'alt')), $own)) { $hidden++; continue; }
        $out[] = strip_gallery_post($p, $dr);
    }
    return ['posts' => $out, 'more' => $more, 'hidden' => $hidden, 'cursor' => $more && $last ? $last['at'] . '.' . $last['id'] : ''];
}
