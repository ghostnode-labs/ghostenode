<?php
declare(strict_types=1);
/**
 * ✉️ Mailcow statt eigenem Mail-Stack (9.6) – die Seite der Webseite. Der Server-Teil steht in server/ghostnode-root.sh (Block
 * „gn-mailcow“: ghostnode mailcow install|status|update|umschalten|zurueck|sync|remove).
 *
 *   • Schalter         mcow_installed(): Mailcow ist eingerichtet (API erreichbar, läuft evtl. noch parallel zum alten Stack).
 *                      mcow_active(): umgeschaltet – das Postfach der Webseite liest/schreibt über IMAP/SMTP von Mailcow.
 *                      Beides kommt nur aus /etc/ghostnode/mailcow.env (0640 root:Web-Benutzer, vom Root-Script geschrieben);
 *                      ohne die Datei läuft alles unverändert mit dem alten Stack (Postfix-Pipe, sendmail).
 *   • Abgleich         mcow_sync(): Domains, Postfächer aus den Webseiten-Konten, Aliasse, Admin-Postfach, no-reply – über die
 *                      Mailcow-API (nur 127.0.0.1). Mit Recht mail.webmail oder mail.send → Postfach an (1); aktives Konto ohne diese
 *                      Rechte → nur Empfang, Anmeldung gesperrt (2; Einstellung mailcow_scope = rechte: gar kein Postfach);
 *                      gebannt/abgelaufen/gelöscht → gesperrt (0). Nie löscht der Abgleich ein Postfach (das macht nur die Kontolöschung, konto_dienste.php); fremde (von Hand angelegte)
 *                      Postfächer und Aliasse werden nie angefasst.
 *   • Admin-Postfach   geteiltes Postfach contact@ mit den Aliassen admin@, mail@, postmaster@, abuse@ … (+ dmarc@ für DMARC-Berichte),
 *                      Zugriff über eine Mailcow-Postfach-Gruppe (IMAP-Freigabe „Shared/contact@…“ + Senden als) für alle mit Recht
 *                      mail.admin. no-reply@ (+ noreply@) für System-Mails; Mails dorthin bekommen eine kurze automatische Antwort.
 *   • Übersicht        Das Postfach der Webseite bleibt die schnelle Übersicht (eigene Ordner, Filter, Suche): mcow_pull() holt neue
 *                      Mails per IMAP (Dovecot-Master-Benutzer, nie ein Passwort der Person) und gibt sie an inbox_deliver(); gelesen/
 *                      gelöscht wird zurückgespiegelt (mcow_mirror). Senden: SMTP-Submission + Kopie nach „Sent“ (mail_transport_mailcow).
 *   • Anmeldung        Mailcow/SOGo melden über „Mit GhostID anmelden“ an (Dienst-App „mailcow“, generischer OIDC-Anbieter von Mailcow).
 *                      Nur diese App bekommt im userinfo die Postfach-Adresse als „email“ (so findet Mailcow das Postfach) und, falls
 *                      vorhanden, das Profilbild („picture“).
 *
 * Eigene Umsetzung. Studiert (nur zur Orientierung, kein fremder Code übernommen): mailcow-dockerized 2026-11b (GPL-3.0) – docs.mailcow.email
 * (API, Reverse Proxy, Identity Provider) und data/web/json_api.php zur Form der API-Aufrufe (add/edit/get: domain, mailbox, alias,
 * mailbox-group, filter); RFC 3501 (IMAP4rev1), RFC 5321 + RFC 4954 (SMTP, AUTH PLAIN), RFC 3207 (STARTTLS), RFC 5230 (Sieve „vacation“).
 */
require_once __DIR__ . '/inbox.php';

if (!defined('MCOW_ENV_FILE')) define('MCOW_ENV_FILE', '/etc/ghostnode/mailcow.env');

/** geteiltes Admin-Postfach + Adressen, die dort landen (alle für Benutzernamen gesperrt: USERNAME_RESERVED / MAIL_RESERVED) */
const MCOW_ADMIN_BOX = 'contact';
const MCOW_ADMIN_ALIASES = ['admin', 'mail', 'postmaster', 'abuse', 'hostmaster', 'webmaster', 'root', 'security', 'dmarc', 'info', 'support'];   // info/support: 📮 Team-Adressen (inbox.php TEAM_BOXES) – mit Mailcow sonst unzustellbar
const MCOW_NOREPLY = 'no-reply';
const MCOW_NOREPLY_ALIASES = ['noreply'];
const MCOW_GROUP_NAME = 'GhostNode Admin-Postfach';
const MCOW_MARK = 'ghostnode-sync';        // Kennzeichen (private_comment) der Aliasse, die der Abgleich angelegt hat – nur die ändert er
const MCOW_FILTER_DESC = 'GhostNode no-reply';
const MCOW_PULL_MAX = 40;                  // Mails je Konto und Lauf
const MCOW_PULL_EVERY = 30;                // beim Öffnen des Postfachs höchstens alle 30 s neu holen
const MCOW_TIMEOUT = 8;                    // Sekunden je Verbindung (IMAP/SMTP/API laufen lokal)

class McowError extends RuntimeException {}

// ------------------------------------------------------------------ Einstellungen vom Server
/** mailcow.env (Format VAR='wert' wie save_kv im Root-Script) – nur die bekannten Namen mit streng geprüften Werten */
function mcow_env(bool $reset = false): array {
    static $cache = [];
    $f = MCOW_ENV_FILE;
    if ($reset) unset($cache[$f]);
    if (isset($cache[$f])) return $cache[$f];
    $rx = [
        'MCOW_API_URL' => '#^http://127\.0\.0\.1:[1-9][0-9]{1,4}$#',
        'MCOW_API_KEY' => '/^[A-Za-z0-9-]{24,128}$/',
        'MCOW_HOST' => '/^(?=.{4,200}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/',
        'MCOW_LIVE' => '/^[01]$/',
        'MCOW_IMAP' => '/^127\.0\.0\.1:[1-9][0-9]{1,4}$/',
        'MCOW_SMTP' => '/^127\.0\.0\.1:[1-9][0-9]{1,4}$/',
        'MCOW_MASTER_USER' => '/^[a-z0-9]{6,40}$/',
        'MCOW_MASTER_PASS' => '/^[A-Za-z0-9]{24,128}$/',
        'MCOW_NOREPLY_PASS' => '/^[A-Za-z0-9]{24,128}$/',
    ];
    $out = [];
    if (@is_readable($f)) foreach ((array)@file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        if (preg_match("/^(MCOW_[A-Z_]{2,30})='([^']*)'$/", (string)$l, $m) && isset($rx[$m[1]]) && preg_match($rx[$m[1]], $m[2])) $out[$m[1]] = $m[2];
    }
    return $cache[$f] = $out;
}
/** Mailcow eingerichtet (API-Zugang da)? */
function mcow_installed(): bool { $e = mcow_env(); return isset($e['MCOW_API_URL'], $e['MCOW_API_KEY'], $e['MCOW_HOST']); }
/** umgeschaltet: Postfach der Webseite über Mailcow (IMAP/SMTP)? Sonst bleibt der alte Stack. */
function mcow_active(): bool {
    $e = mcow_env();
    return mcow_installed() && ($e['MCOW_LIVE'] ?? '0') === '1' && isset($e['MCOW_IMAP'], $e['MCOW_SMTP'], $e['MCOW_MASTER_USER'], $e['MCOW_MASTER_PASS']) && mail_enabled();
}
function mcow_host(): string { return (string)(mcow_env()['MCOW_HOST'] ?? ''); }
/** Adressen für die Karte: Mailcow-Oberfläche (Postfach-Einstellungen, App-Passwörter), SOGo, Verwaltung */
function mcow_urls(): array {
    $h = mcow_host();
    return $h === '' ? ['ui' => '', 'sogo' => '', 'admin' => ''] : ['ui' => 'https://' . $h . '/', 'sogo' => 'https://' . $h . '/SOGo/', 'admin' => 'https://' . $h . '/admin'];
}
function mcow_quota_mb(): int { return max(100, min(102400, (int)setting('mailcow_quota_mb', '1024'))); }

// ------------------------------------------------------------------ Soll-Stand aus den Webseiten-Konten
/** Stand des Postfachs für ein Konto: 1 an · 2 nur Empfang (Anmeldung gesperrt) · 0 gesperrt · -1 kein Postfach */
function mcow_box_state(?array $u): int {
    if (!$u || (int)$u['active'] !== 1 || user_expired($u)) return 0;
    $p = (array)($u['permissions'] ?? []);
    if (in_array('mail.webmail', $p, true) || in_array('mail.send', $p, true)) return 1;
    return setting('mailcow_scope', 'alle') === 'rechte' ? -1 : 2;
}
/** bestätigte Postfächer (Tabelle mailcow_box) → [Konto-ID => Zeile] */
function mcow_boxes(): array {
    $out = [];
    foreach (site_db()->query('SELECT user_id, address, state, created, updated FROM mailcow_box ORDER BY user_id')->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['user_id']] = $r;
    return $out;
}
function mcow_box(int $uid): ?array {
    $st = site_db()->prepare('SELECT user_id, address, state, created, updated FROM mailcow_box WHERE user_id = ?');
    $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/**
 * 📮 Postfach für die Übersicht: Konto (> 0) → Zeile aus mailcow_box; Team-Postfach (< 0) → nur „contact“ = das geteilte Admin-Postfach
 * contact@<domain> (admin@, info@ … sind dort Aliasse). Gleiche Form wie mcow_box() (address, state).
 */
function mcow_pull_box(int $uid): ?array {
    if ($uid > 0) return mcow_box($uid);
    if (team_box_name($uid) !== MCOW_ADMIN_BOX || ($main = mail_domain()) === '') return null;
    return ['user_id' => $uid, 'address' => MCOW_ADMIN_BOX . '@' . $main, 'state' => 1];
}
function mcow_addr_ok(string $a): bool { return (bool)preg_match('/^[a-z0-9](?:[a-z0-9._-]{0,62}[a-z0-9])?@(?=.{4,200}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $a); }
// ------------------------------------------------------------------ Zweite Adresse je Konto (zusätzliche Domains für alle)
const MCOW_ZUSATZ_MAX = 5;
/** Domains, auf denen jedes Konto zusätzlich <name>@… bekommt (Einstellung mailcow_all_domains; leer = aus) – nie Haupt- oder interne Domain */
function mcow_all_domains(): array {
    $out = [];
    foreach (explode(',', strtolower(setting('mailcow_all_domains', ''))) as $d) {
        $d = trim($d);
        if (preg_match('/^(?=.{4,200}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d) && $d !== mail_domain() && $d !== inbox_domain() && !in_array($d, $out, true)) $out[] = $d;
    }
    return array_slice($out, 0, MCOW_ZUSATZ_MAX);
}
/** Zusatz-Domain für alle ein-/ausschalten (nur Domains, die es in Mailcow gibt) – Rechte prüft der Aufrufer. → neue Liste */
function mcow_all_domain_set(string $dom, bool $an, ?callable $transport = null): array {
    $dom = strtolower(trim($dom));
    $list = mcow_all_domains();
    if ($an) {
        if (in_array($dom, array_filter([mail_domain(), inbox_domain()]), true)) throw new McowError('Das ist schon eine Domain von GhostNode.');
        if (!isset(mcow_domains($transport)[$dom])) throw new McowError('Die Domain gibt es nicht in Mailcow (ghostnode mailcow domain add ' . preg_replace('/[^a-z0-9.-]/', '', $dom) . ').');
        if (!in_array($dom, $list, true)) $list[] = $dom;
        if (count($list) > MCOW_ZUSATZ_MAX) throw new McowError('Höchstens ' . MCOW_ZUSATZ_MAX . ' zusätzliche Domains.');
    } else $list = array_values(array_diff($list, [$dom]));
    set_setting('mailcow_all_domains', implode(',', $list));
    return $list;
}
/** Konflikte des letzten Abgleichs: [['a' => Adresse, 'uid' => Konto, 'g' => Grund]] */
function mcow_zweit_konflikte(): array { $j = json_decode(setting('mailcow_zweit_konflikte', ''), true); return is_array($j) ? $j : []; }
/**
 * Zusätzliche Adressen dieses Kontos → [adresse => bereit (vom Abgleich angelegt, als Absender nutzbar)]. Leer, solange die Einstellung aus ist,
 * das Konto kein Postfach bekommt oder sein Name keine <name>@-Adresse ergibt. Belegte Adressen (Konflikt) fehlen.
 */
function mcow_zweit_for(?array $u, ?int $now = null): array {
    if (!$u || empty($u['id']) || !mcow_installed() || !($doms = mcow_all_domains())) return [];
    $full = user_load((int)$u['id']);
    if (mcow_box_state($full) <= 0) return [];
    $main = mail_domain(); $addr = inbox_user_address($full, $now);
    if ($main === '' || !str_ends_with($addr, '@' . $main)) return [];
    $local = substr($addr, 0, -strlen($main) - 1);
    $belegt = array_column(mcow_zweit_konflikte(), 'uid', 'a');
    $st = site_db()->prepare('SELECT user_id, senden FROM mailcow_zweit WHERE address = ?');
    $out = [];
    foreach ($doms as $d) {
        $a = $local . '@' . $d;
        if (isset($belegt[$a])) continue;
        $st->execute([$a]); $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if ($r && (int)$r['user_id'] !== (int)$u['id']) continue;   // gehört noch jemand anderem (früherer Name): nicht als eigene Adresse nennen
        $out[$a] = $r && (int)$r['senden'] === 1;
    }
    return $out;
}
/** Anmeldung für den Versand als $from: eine zweite Adresse gehört zum Postfach des Kontos (Anmeldung dort), sonst $from selbst */
function mcow_login_for(string $from): string {
    $st = site_db()->prepare('SELECT user_id FROM mailcow_zweit WHERE address = ? AND senden = 1'); $st->execute([strtolower($from)]);
    $uid = (int)$st->fetchColumn(); $st->closeCursor();
    if ($uid <= 0 && preg_match('/^u([1-9][0-9]{0,9})@(.+)$/', strtolower($from), $m) && $m[2] === inbox_domain()) $uid = (int)$m[1];   // Postfach heißt noch wie früher (mcow_desired)
    return $uid > 0 && ($b = mcow_box($uid)) ? (string)$b['address'] : $from;
}
/** Ziel direkt nach der Registrierung: mit zweiter Adresse die Seite, die beide nennt */
function mcow_welcome_url(?array $u, string $default): string { return mcow_zweit_for($u) !== [] ? 'me.php?tab=ghostmail&neu=1' : $default; }

/**
 * Soll-Stand → ['domains' => […], 'boxes' => [adresse => [uid, state, name, prev]], 'aliases' => [alias => ziel], 'shared' => adresse,
 * 'shared_aliases' => […], 'members' => […], 'noreply' => adresse,
 * 'zweit' => [alias => [uid, goto, send]], 'konflikte' => [[a, uid, g]]]. Leer (domains = []), solange der Mailserver keine Domain hat.
 */
function mcow_desired(?int $now = null): array {
    $now = $now ?? time();
    $main = mail_domain(); $post = inbox_domain();
    $d = ['domains' => [], 'boxes' => [], 'aliases' => [], 'shared' => '', 'shared_aliases' => [], 'members' => [], 'noreply' => '', 'zweit' => [], 'konflikte' => [], 'senden' => []];
    if ($main === '') return $d;
    $extra = mcow_all_domains();
    if ($extra) require_once __DIR__ . '/namenssperre.php';
    $d['domains'] = [$main, $post];
    $known = mcow_boxes();
    $db = site_db();
    $seen = [];
    // ✉️ Adressen der GhostMail-Anträge (inc/modules/mailreg.php) gehören einem anderen Konto – nie als automatisches Postfach übernehmen
    // (sonst bekäme ein später registriertes Konto mit diesem Namen das fremde Postfach samt GhostID-Anmeldung)
    try { require_once __DIR__ . '/mailreg.php'; $held = mrg_held_addresses(); } catch (Throwable $e) { $held = []; }
    $ids = array_map('intval', $db->query('SELECT id FROM users ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)); $inhaber = [];
    foreach ($known as $kid => $b) $inhaber[strtolower((string)$b['address'])][(int)$kid] = true;   // Adresse => Konten, die dieses Postfach haben
    foreach ($ids as $id) {
        $seen[$id] = true;
        $u = user_load($id);
        $state = mcow_box_state($u);
        $box = $known[$id] ?? null;
        if ($state <= 0) {   // gesperrt (0) oder kein Postfach vorgesehen (-1): ein vorhandenes Postfach wird gesperrt, nie gelöscht
            if ($box && mcow_addr_ok((string)$box['address'])) $d['boxes'][(string)$box['address']] = ['uid' => $id, 'state' => 0, 'name' => $u ? user_label($u) : '', 'prev' => ''];
            continue;
        }
        $addr = inbox_user_address($u, $now);
        // Neuer Name ohne eigene Adresse (Umlaut, oder noch der alte Name einer anderen Person): Das Postfach behält seinen bisherigen Namen. Ein neues,
        // leeres würde das alte samt Mails herrenlos zurücklassen – für das nächste Konto mit diesem Namen.
        if ($box && str_ends_with((string)$box['address'], '@' . $main) && !str_ends_with($addr, '@' . $main)) {
            $d['senden'][$addr] = true;   // die angezeigte Adresse bleibt als Absender nutzbar
            $addr = (string)$box['address'];
        }
        if (!mcow_addr_ok($addr) || isset($d['boxes'][$addr]) || isset($held[$addr])) continue;
        // Postfach eines ANDEREN Kontos (gelöscht und noch nicht entfernt, oder umbenannt und das Postfach heißt noch wie früher): nie samt alter
        // Mails an ein neues Konto mit demselben Namen geben. Das neue Konto wartet, bis das alte Postfach einen anderen Namen hat oder weg ist.
        if (array_diff_key($inhaber[$addr] ?? [], [$id => true])) continue;
        $prev = $box && (string)$box['address'] !== $addr && mcow_addr_ok((string)$box['address']) ? (string)$box['address'] : '';
        $d['boxes'][$addr] = ['uid' => $id, 'state' => $state, 'name' => mb_substr(trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1f\x7f<>]+/u', ' ', user_label($u)))), 0, 80), 'prev' => $prev];
        if (in_array('mail.admin', (array)$u['permissions'], true) && $state === 1) $d['members'][] = $addr;
        $u1 = inbox_address($id);
        if ($u1 !== $addr && mcow_addr_ok($u1)) $d['aliases'][$u1] = $addr;
        foreach (inbox_aliases($id, $now) as $a) {
            $al = (string)$a['local'] . '@' . $main;
            if (inbox_local_ok((string)$a['local']) && !in_array($a['local'], MAIL_RESERVED, true) && $al !== $addr) $d['aliases'][$al] = $addr;
        }
        // Zusatz-Domains: derselbe Name (auch alte Namen) als Alias auf DIESES Postfach; als Absender nur der aktuelle Name
        if (!$extra || !str_ends_with($addr, '@' . $main)) continue;
        $locals = [substr($addr, 0, -strlen($main) - 1) => true];
        foreach (inbox_aliases($id, $now) as $a) {
            $l = (string)$a['local'];
            if (inbox_local_ok($l) && !in_array($l, MAIL_RESERVED, true) && !isset($locals[$l])) $locals[$l] = false;
        }
        foreach ($extra as $ex) foreach ($locals as $l => $send) {
            $al = $l . '@' . $ex;
            if (isset($held[$al])) $d['konflikte'][] = ['a' => $al, 'uid' => $id, 'g' => 'GhostMail-Antrag bzw. eigenes Postfach'];
            elseif (ns_adresse_gesperrt($al)) $d['konflikte'][] = ['a' => $al, 'uid' => $id, 'g' => 'Adresse eines gelöschten Kontos (Sperrfrist)'];
            elseif (!isset($d['zweit'][$al])) $d['zweit'][$al] = ['uid' => $id, 'goto' => $addr, 'send' => $send];
        }
    }
    foreach ($known as $id => $box) {   // Konto gelöscht → Postfach bleibt, gesperrt
        if (!isset($seen[$id]) && mcow_addr_ok((string)$box['address']) && !isset($d['boxes'][(string)$box['address']])) $d['boxes'][(string)$box['address']] = ['uid' => $id, 'state' => 0, 'name' => '', 'prev' => ''];
    }
    foreach ($d['zweit'] as $al => $z) $d['aliases'][$al] = $z['goto'];
    foreach (array_keys($d['aliases']) as $al) if (isset($d['boxes'][$al])) unset($d['aliases'][$al]);   // eine Adresse ist nie Postfach UND Alias
    $d['shared'] = MCOW_ADMIN_BOX . '@' . $main;
    foreach (MCOW_ADMIN_ALIASES as $l) { $d['shared_aliases'][] = $l . '@' . $main; $d['aliases'][$l . '@' . $main] = $d['shared']; }
    foreach (['postmaster', 'abuse'] as $l) {
        $d['aliases'][$l . '@' . $post] = $d['shared'];
        foreach ($extra as $ex) if (!isset($held[$l . '@' . $ex])) $d['aliases'][$l . '@' . $ex] = $d['shared'];   // „sofern frei“: fremde Einträge bleiben (Abgleich)
    }
    $d['noreply'] = MCOW_NOREPLY . '@' . $main;
    foreach (MCOW_NOREPLY_ALIASES as $l) $d['aliases'][$l . '@' . $main] = $d['noreply'];
    sort($d['members']);
    return $d;
}
/** Soll-Stand als Zeilen (für „ghostnode mailcow status“ und Tests) – ohne Geheimnisse */
function mcow_export(?int $now = null): array {
    $d = mcow_desired($now); $out = [];
    foreach ($d['domains'] as $x) $out[] = 'D ' . $x;
    foreach ($d['boxes'] as $a => $b) $out[] = 'M ' . $a . ' ' . $b['uid'] . ' ' . $b['state'] . ($b['prev'] !== '' ? ' ' . $b['prev'] : '');
    if ($d['shared'] !== '') $out[] = 'X ' . $d['shared'];
    if ($d['noreply'] !== '') $out[] = 'N ' . $d['noreply'];
    foreach ($d['aliases'] as $a => $g) $out[] = 'A ' . $a . ' ' . $g;
    foreach ($d['members'] as $m) $out[] = 'G ' . $m;
    return $out;
}

// ------------------------------------------------------------------ Mailcow-API (nur lokal, Schlüssel aus mailcow.env)
/** Standard-Übertragung: HTTP ohne Umleitungen an 127.0.0.1 → [Status, Antworttext] */
function mcow_http(string $method, string $url, array $headers, ?string $body): array {
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body ?? '', 'timeout' => 30, 'ignore_errors' => true, 'follow_location' => 0]]);
    $r = @file_get_contents($url, false, $ctx);
    if ($r === false) throw new McowError('Mailcow-API nicht erreichbar.');
    $st = 0;
    foreach ((array)($http_response_header ?? []) as $h) if (preg_match('#^HTTP/\S+ (\d{3})#', (string)$h, $m)) $st = (int)$m[1];
    return [$st, (string)$r];
}
/**
 * Ein API-Aufruf: GET get/…, POST add/… | edit/… ($body = Array, wird JSON). → dekodierte Antwort. Fehler → McowError mit kurzer,
 * bereinigter Meldung (die Antwort von Mailcow enthält bei Schreibaufrufen die gesendeten Daten – sie wird nie protokolliert).
 * $transport(method, url, headers, body) → [Status, Text] (Tests: Attrappe).
 */
const MCOW_ALIAS_WEG = 'delete/alias';   // einziger erlaubter Lösch-Pfad: eigene Weiterleitung (mcow_sync), nie Postfach oder Domain
function mcow_api(string $method, string $path, ?array $body = null, ?callable $transport = null): array {
    $e = mcow_env();
    if (!mcow_installed()) throw new McowError('Mailcow ist nicht eingerichtet.');
    if ((!preg_match('#^(get|add|edit)/[A-Za-z0-9_./@,+-]{1,300}$#', $path) && $path !== MCOW_ALIAS_WEG) || strpos($path, '..') !== false) throw new McowError('Ungültiger API-Pfad.');
    $json = $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $headers = ['Host: ' . $e['MCOW_HOST'], 'X-API-Key: ' . $e['MCOW_API_KEY'], 'Accept: application/json'];
    if ($json !== null) $headers[] = 'Content-Type: application/json';
    [$st, $txt] = ($transport ?? 'mcow_http')($method, $e['MCOW_API_URL'] . '/api/v1/' . $path, $headers, $json);
    if ($st < 200 || $st >= 300) throw new McowError('Mailcow-API: HTTP ' . $st . ' bei ' . explode('/', $path)[0] . '/' . (explode('/', $path)[1] ?? ''));
    $r = json_decode($txt, true);
    if (!is_array($r)) throw new McowError('Mailcow-API: unlesbare Antwort bei ' . $path);
    if ($method !== 'GET') {
        foreach (isset($r['type']) ? [$r] : $r as $item) {
            if (is_array($item) && in_array((string)($item['type'] ?? ''), ['danger', 'error'], true)) {
                $msg = $item['msg'] ?? '';
                $msg = is_array($msg) ? (string)($msg[0] ?? '') : (string)$msg;
                throw new McowError('Mailcow lehnt ab (' . preg_replace('/[^a-z0-9_ -]/i', '', mb_substr($msg, 0, 60)) . ') bei ' . explode('/', $path)[0] . '/' . (explode('/', $path)[1] ?? ''));
            }
        }
    }
    return $r;
}
/** Liste aus einer GET-Antwort („{}“ = leer) */
function mcow_list(string $path, ?callable $transport = null): array {
    $r = mcow_api('GET', $path, null, $transport);
    return array_values(array_filter($r, 'is_array'));
}
function mcow_random_pw(): string { return rtrim(strtr(base64_encode(random_bytes(36)), '+/', 'Aa'), '=') . 'x9!'; }
/** Sieve-Skript für no-reply@: kurze automatische Antwort (höchstens eine je Absender und Tag), Mail verwerfen */
function mcow_noreply_sieve(string $noreply, string $contact, array $aliases): string {
    $q = fn(string $s) => '"' . addcslashes($s, '"\\') . '"';
    return "require [\"vacation\"];\r\n"
        . 'vacation :days 1 :subject ' . $q('Automatische Antwort: Diese Adresse wird nicht gelesen') . ' :addresses [' . implode(', ', array_map($q, array_merge([$noreply], $aliases))) . "]\r\n"
        . '  ' . $q("Hallo,\n\ndiese Adresse (" . $noreply . ") wird nicht gelesen. Bitte schreibe an " . $contact . ".\n\nThis mailbox is not monitored. Please write to " . $contact . ".\n\nGhostNode") . ";\r\n"
        . "discard;\r\nstop;\r\n";
}

/**
 * Zusatzdomain (z. B. eine alte Projekt-Domain) in Mailcow anlegen – idempotent. Postfächer dort verwaltet man in Mailcow selbst;
 * der Abgleich (mcow_sync) fasst fremde Domains und Postfächer nie an. → ['domain', 'created', 'dkim_created', 'selector', 'dkim_txt']
 */
function mcow_extra_domain(string $dom, ?callable $transport = null): array {
    $dom = strtolower(trim($dom));
    if (!preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $dom) || strlen($dom) > 200) throw new McowError('Ungültige Domain.');
    if (in_array($dom, array_filter([mail_domain(), inbox_domain()]), true)) throw new McowError('Das ist schon die Domain von GhostNode – die legt der Abgleich an.');
    $api = fn(string $m, string $p, ?array $b = null) => mcow_api($m, $p, $b, $transport);
    $have = array_map(fn($x) => strtolower((string)($x['domain_name'] ?? '')), mcow_list('get/domain/all', $transport));
    $r = ['domain' => $dom, 'created' => false, 'dkim_created' => false, 'selector' => 'dkim', 'dkim_txt' => ''];
    if (!in_array($dom, $have, true)) {
        $q = mcow_quota_mb();
        $api('POST', 'add/domain', ['domain' => $dom, 'description' => 'Zusatzdomain (ghostnode mailcow domain)', 'aliases' => 400, 'mailboxes' => 100,
            'defquota' => $q, 'maxquota' => max($q, 10240), 'quota' => 1024000, 'active' => 1, 'restart_sogo' => 1]);
        $r['created'] = true;
    }
    $k = mcow_api('GET', 'get/dkim/' . $dom, null, $transport);
    if (trim((string)($k['dkim_txt'] ?? '')) === '') {
        $api('POST', 'add/dkim', ['domains' => $dom, 'dkim_selector' => 'dkim', 'key_size' => 2048]);
        $k = mcow_api('GET', 'get/dkim/' . $dom, null, $transport);
        $r['dkim_created'] = true;
    }
    $r['dkim_txt'] = preg_replace('/[^A-Za-z0-9=;+\/ ._-]/', '', (string)($k['dkim_txt'] ?? ''));
    if (preg_match('/^[a-z0-9_-]{1,40}$/i', (string)($k['dkim_selector'] ?? ''))) $r['selector'] = (string)$k['dkim_selector'];
    return $r;
}
/** Domains in Mailcow: [domain => ['ghostnode' => bool, 'active' => bool, 'mailboxes' => n]] */
function mcow_domains(?callable $transport = null): array {
    $own = array_filter([mail_domain(), inbox_domain()]);
    $out = [];
    foreach (mcow_list('get/domain/all', $transport) as $x) {
        $d = strtolower((string)($x['domain_name'] ?? ''));
        if ($d !== '') $out[$d] = ['ghostnode' => in_array($d, $own, true), 'active' => (int)($x['active'] ?? 1) === 1, 'mailboxes' => (int)($x['mboxes_in_domain'] ?? 0)];
    }
    return $out;
}

/**
 * Abgleich Webseite → Mailcow (idempotent). → ['ok' => bool, 'created' => n, 'updated' => n, 'locked' => n, 'renamed' => n,
 * 'aliases' => n, 'errors' => [kurze Meldungen], 'skipped' => Grund]. Ein Fehler bei einem Postfach hält die übrigen nicht auf.
 */
function mcow_sync(?callable $transport = null, ?int $now = null): array {
    $now = $now ?? time();
    $rep = ['ok' => true, 'created' => 0, 'updated' => 0, 'locked' => 0, 'renamed' => 0, 'aliases' => 0, 'errors' => [], 'skipped' => ''];
    if (!mcow_installed()) { $rep['skipped'] = 'Mailcow ist nicht eingerichtet.'; return $rep; }
    $d = mcow_desired($now);
    if (!$d['domains']) { $rep['skipped'] = 'Der Mailserver hat noch keine Domain (ghostnode mailcow install).'; return $rep; }
    $api = fn(string $m, string $p, ?array $b = null) => mcow_api($m, $p, $b, $transport);
    $letzter = '';   // Meldung des letzten Fehlers (die Liste im Bericht ist begrenzt)
    $try = function (callable $f) use (&$rep, &$letzter): bool {
        try { $f(); return true; } catch (McowError $e) { $letzter = $e->getMessage(); if (count($rep['errors']) < 20) $rep['errors'][] = $e->getMessage(); $rep['ok'] = false; return false; }
    };
    $quota = mcow_quota_mb();
    $oidc = setting('mailcow_oidc_client', '') !== '' && setting('mailcow_oidc_on', '0') === '1';
    $main = $d['domains'][0];

    // 1. Domains
    try { $rows = []; foreach (mcow_list('get/domain/all', $transport) as $x) $rows[strtolower((string)($x['domain_name'] ?? ''))] = $x; }
    catch (McowError $e) { $rep['ok'] = false; $rep['errors'][] = $e->getMessage(); return $rep; }
    $have = array_keys($rows);
    $konflikte = $d['konflikte'];
    $extra = mcow_all_domains();
    foreach ($extra as $ex) {
        if (in_array($ex, $have, true)) continue;
        $rep['ok'] = false; $rep['errors'][] = 'Zusatzdomain ' . $ex . ' gibt es nicht in Mailcow (ghostnode mailcow domain add ' . $ex . ').';
        foreach (array_keys($d['aliases']) as $al) if (str_ends_with($al, '@' . $ex)) unset($d['aliases'][$al], $d['zweit'][$al]);
    }
    foreach ($d['domains'] as $dom) {
        if (in_array($dom, $have, true)) continue;
        $try(fn() => $api('POST', 'add/domain', ['domain' => $dom, 'description' => 'GhostNode', 'aliases' => 20000, 'mailboxes' => 20000, 'defquota' => $quota,
            'maxquota' => max($quota, 10240), 'quota' => 10485760, 'active' => 1, 'restart_sogo' => 1]));
    }

    // 2. Postfächer
    $cur = [];
    try { foreach (mcow_list('get/mailbox/all', $transport) as $m) if (isset($m['username'])) $cur[strtolower((string)$m['username'])] = $m; }
    catch (McowError $e) { $rep['ok'] = false; $rep['errors'][] = $e->getMessage(); return $rep; }
    $db = site_db();
    $confirm = function (int $uid, string $addr, int $state) use ($db, $now): void {
        $st = $db->prepare('UPDATE mailcow_box SET address = ?, state = ?, updated = ? WHERE user_id = ?'); $st->execute([$addr, $state, $now, $uid]);
        $ex = $db->prepare('SELECT COUNT(*) FROM mailcow_box WHERE user_id = ?'); $ex->execute([$uid]);
        $n = (int)$ex->fetchColumn(); $ex->closeCursor();
        if ($n === 0) $db->prepare('INSERT INTO mailcow_box (user_id, address, state, created, updated) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $addr, $state, $now, $now]);
    };
    // Weiterleitungen: eigene (Kennzeichen) und die, die Mailcow beim Umbenennen selbst anlegt (Kommentar nennt beide Adressen, je nach Sprache
    // des Servers anders formuliert). Letztere übernehmen wir, sonst liefen sie nie ab und der alte Name ginge für immer an die frühere Person.
    $liesAliasse = function () use ($transport): array {
        $al = []; foreach (mcow_list('get/alias/all', $transport) as $a) if (isset($a['address'])) $al[strtolower((string)$a['address'])] = $a;
        return $al;
    };
    $eigen = function (array $a, string $ziel): bool {
        $k = (string)($a['private_comment'] ?? '');
        if ($k === MCOW_MARK) return true;
        if (strtolower((string)($a['goto'] ?? '')) !== $ziel || !preg_match_all('/[a-z0-9._-]+@[a-z0-9.-]+[a-z0-9]/i', $k, $m)) return false;
        return count($m[0]) === 2 && strtolower($m[0][0]) === strtolower((string)$a['address']);
    };
    $bekannt = mcow_boxes();
    $anlage = json_decode(setting('mailcow_anlage', ''), true); if (!is_array($anlage)) $anlage = [];
    // Vor dem Anlegen/Umbenennen merken, wem die Adresse gehört: bricht es danach ab, ist das Postfach trotzdem als unseres erkennbar
    $merk = function (string $addr, int $uid) use (&$anlage): void {
        if (($anlage[$addr] ?? 0) === $uid) return;
        if ($uid > 0) $anlage[$addr] = $uid; else unset($anlage[$addr]);
        set_setting('mailcow_anlage', $anlage ? json_encode($anlage) : '');
    };
    $alt = [];
    $altOk = $try(function () use (&$alt, $liesAliasse) { $alt = $liesAliasse(); });
    // Adresse wird (wieder) ein Postfach: Mailcow lehnt das ab, solange es dafür eine Weiterleitung gibt, auch eine abgeschaltete. Nur eigene
    // werden entfernt; von Hand angelegte bleiben, der Abgleich meldet sie dann als Fehler.
    $platz = function (string $addr, string $ziel) use (&$alt, $eigen, $try, $api, &$rep): bool {
        $a = $alt[$addr] ?? null;
        if (!$a || (int)($a['id'] ?? 0) <= 0 || !$eigen($a, $ziel)) return true;
        if (!$try(fn() => $api('POST', MCOW_ALIAS_WEG, [(int)$a['id']]))) return false;
        unset($alt[$addr]); $rep['aliases']++;
        return true;
    };
    foreach ($d['boxes'] as $addr => $b) {
        [$local, $dom] = explode('@', $addr, 2);
        $is = $cur[$addr] ?? null;
        if (!$is && $b['prev'] !== '' && isset($cur[$b['prev']]) && substr(strrchr($b['prev'], '@'), 1) === $dom) {   // umbenannt: Postfach mitnehmen, alte Adresse bleibt Alias
            $old = explode('@', $b['prev'], 2)[0];
            if (!$altOk || !$platz($addr, $b['prev'])) continue;
            if ((int)($cur[$b['prev']]['active'] ?? 1) === 0) {   // Mailcow benennt kein ausgeschaltetes Postfach um
                if ($b['state'] <= 0 || !$try(fn() => $api('POST', 'edit/mailbox', ['items' => [$b['prev']], 'attr' => ['active' => $b['state']]]))) continue;
                $cur[$b['prev']]['active'] = $b['state'];
            }
            $merk($addr, $b['uid']);
            if ($try(fn() => $api('POST', 'edit/rename-mbox', ['items' => [$b['prev']], 'attr' => ['domain' => $dom, 'old_local_part' => $old, 'new_local_part' => $local, 'create_alias' => 1]]))) {
                $is = $cur[$b['prev']]; $is['username'] = $addr; $cur[$addr] = $is; unset($cur[$b['prev']]); $rep['renamed']++;
            } else { if (str_contains($letzter, 'lehnt ab')) $merk($addr, 0); continue; }
        }
        if (!$is) {
            if ($b['state'] === 0) continue;   // gesperrte Konten bekommen kein neues Postfach
            if (!$altOk || !$platz($addr, $b['prev'])) continue;
            $pw = mcow_random_pw();            // kennt niemand – Anmeldung nur über GhostID (OIDC) bzw. App-Passwörter aus Mailcow
            $new = ['local_part' => $local, 'domain' => $dom, 'name' => $b['name'] !== '' ? $b['name'] : $local, 'quota' => $quota, 'password' => $pw, 'password2' => $pw,
                'active' => $b['state'], 'force_pw_update' => 0, 'tls_enforce_in' => 0, 'tls_enforce_out' => 0, 'authsource' => $oidc ? 'generic-oidc' : 'mailcow'];
            $merk($addr, $b['uid']);
            if ($try(fn() => $api('POST', 'add/mailbox', $new))) { $rep['created']++; $confirm($b['uid'], $addr, $b['state']); $merk($addr, 0); $cur[$addr] = ['username' => $addr, 'active' => $b['state']]; }
            elseif (str_contains($letzter, 'lehnt ab')) $merk($addr, 0);
            continue;
        }
        if (strtolower((string)($bekannt[$b['uid']]['address'] ?? '')) !== $addr && ($anlage[$addr] ?? 0) !== $b['uid']) {   // gibt es schon, aber nicht von uns: nie samt Mails übernehmen
            unset($cur[$addr]);   // auch kein Ziel für Weiterleitungen und kein Mitglied der Gruppe „Admin-Postfach“
            $rep['ok'] = false; if (count($rep['errors']) < 20) $rep['errors'][] = 'Postfach ' . $addr . ' gibt es in Mailcow schon, ohne dass es diesem Konto zugeordnet ist (von Hand angelegt?) – es wird nicht übernommen. Bitte Zuordnung prüfen oder das Postfach umbenennen.';
            continue;
        }
        $attr = [];
        if ((int)($is['active'] ?? -1) !== $b['state']) $attr['active'] = $b['state'];
        if ($b['name'] !== '' && $b['state'] > 0 && (string)($is['name'] ?? '') !== $b['name']) $attr['name'] = $b['name'];
        if ($oidc && $b['state'] > 0 && (string)($is['authsource'] ?? 'mailcow') === 'mailcow') $attr['authsource'] = 'generic-oidc';
        if ($attr) {
            if (!$try(fn() => $api('POST', 'edit/mailbox', ['items' => [$addr], 'attr' => $attr]))) continue;
            if (($attr['active'] ?? 1) === 0) $rep['locked']++; else $rep['updated']++;
        }
        $confirm($b['uid'], $addr, $b['state']);
        if (isset($anlage[$addr])) $merk($addr, 0);
    }

    // 3. Admin-Postfach (geteilt, ohne eigene Anmeldung) + no-reply (Anmeldung nur für den Versand der System-Mails)
    if (!isset($cur[$d['shared']])) {
        $ok = $try(fn() => $api('POST', 'add/mailbox', ['local_part' => MCOW_ADMIN_BOX, 'domain' => $main, 'name' => MCOW_GROUP_NAME, 'quota' => max($quota, 5120), 'shared' => 1,
            'active' => 1, 'authsource' => 'mailcow', 'force_pw_update' => 0]));
        if ($ok) { $rep['created']++; $cur[$d['shared']] = ['username' => $d['shared']]; }
    }
    $npw = (string)(mcow_env()['MCOW_NOREPLY_PASS'] ?? '');
    if ($npw !== '') {
        $nh = hash('sha256', $npw);
        if (!isset($cur[$d['noreply']])) {
            $ok = $try(fn() => $api('POST', 'add/mailbox', ['local_part' => MCOW_NOREPLY, 'domain' => $main, 'name' => 'GhostNode', 'quota' => 100, 'password' => $npw, 'password2' => $npw,
                'active' => 1, 'authsource' => 'mailcow', 'force_pw_update' => 0, 'sogo_access' => 0]));
            if ($ok) { $rep['created']++; $cur[$d['noreply']] = ['username' => $d['noreply']]; set_setting('mailcow_noreply_pw', $nh); }
        } elseif (setting('mailcow_noreply_pw', '') !== $nh) {   // Passwort auf dem Server neu erzeugt → im Postfach nachziehen
            if ($try(fn() => $api('POST', 'edit/mailbox', ['items' => [$d['noreply']], 'attr' => ['password' => $npw, 'password2' => $npw]]))) set_setting('mailcow_noreply_pw', $nh);
        }
        if (isset($cur[$d['noreply']]) && setting('mailcow_noreply_filter', '') !== hash('sha256', $d['noreply'] . '|' . $d['shared'])) {
            $has = false;
            $try(function () use (&$has, $d, $transport) { foreach (mcow_list('get/filters/' . $d['noreply'], $transport) as $f) if ((string)($f['script_desc'] ?? '') === MCOW_FILTER_DESC) $has = true; });
            $ok = $has || $try(fn() => $api('POST', 'add/filter', ['username' => $d['noreply'], 'filter_type' => 'prefilter', 'script_desc' => MCOW_FILTER_DESC, 'active' => 1,
                'script_data' => mcow_noreply_sieve($d['noreply'], $d['shared'], array_map(fn($l) => $l . '@' . $main, MCOW_NOREPLY_ALIASES))]));
            if ($ok) set_setting('mailcow_noreply_filter', hash('sha256', $d['noreply'] . '|' . $d['shared']));
        }
    }

    // 4. Aliasse: fehlende anlegen; eigene (Kennzeichen) nachführen bzw. abschalten – fremde bleiben, wie sie sind
    $al = [];
    $alOk = $try(function () use (&$al, $liesAliasse) { $al = $liesAliasse(); });
    // Alias-Grenze der Zusatz-Domains (Mailcow-Vorgabe 400) rechtzeitig anheben – sonst scheiterte das Anlegen ab da
    foreach ($extra as $ex) {
        $x = $rows[$ex] ?? null;
        if (!$alOk || !isset($x['max_num_aliases_for_domain'])) continue;
        $neu = 0;
        foreach ($d['aliases'] as $a => $g) if (str_ends_with($a, '@' . $ex) && !isset($al[$a]) && !isset($cur[$a])) $neu++;
        $need = (int)($x['aliases_in_domain'] ?? 0) + $neu;
        if ((int)$x['max_num_aliases_for_domain'] < $need + 20)
            $try(fn() => $api('POST', 'edit/domain', ['items' => [$ex], 'attr' => ['aliases' => max(20000, $need + 1000)]]));
    }
    if ($rep['ok'] || $al) {
        foreach ($d['aliases'] as $addr => $goto) {
            $z = $d['zweit'][$addr] ?? null;
            if (isset($cur[$addr])) { if ($z) $konflikte[] = ['a' => $addr, 'uid' => $z['uid'], 'g' => 'in Mailcow gibt es dafür ein eigenes Postfach']; continue; }   // Adresse ist (noch) ein Postfach
            if (!isset($cur[$goto])) {   // das Ziel fehlt (noch): zeigt unsere Weiterleitung auf ein anderes Postfach, liefe die Post solange zur falschen Person
                $is = $al[$addr] ?? null; $vor = (string)($d['boxes'][$goto]['prev'] ?? ''); $ziel = strtolower((string)($is['goto'] ?? ''));
                if ($is && (string)($is['private_comment'] ?? '') === MCOW_MARK && (int)($is['active'] ?? 1) === 1 && $ziel !== $goto && ($vor === '' || $ziel !== $vor)   // Umbenennung hängt: dieselbe Person
                    && $try(fn() => $api('POST', 'edit/alias', ['items' => [(int)$is['id']], 'attr' => ['active' => 0]]))) { $rep['aliases']++; $al[$addr]['active'] = 0; }
                continue;
            }
            $soll = ['goto' => $goto, 'active' => 1];
            if ($z) $soll += ['sender_allowed' => $z['send'] ? 1 : 0, 'sogo_visible' => $z['send'] ? 1 : 0];   // Mailcow: ohne beides weder Senden noch Absender-Auswahl in SOGo
            elseif (isset($d['senden'][$addr])) $soll += ['sender_allowed' => 1, 'sogo_visible' => 1];
            $is = $al[$addr] ?? null;
            if (!$is) {
                $neu = ['address' => $addr] + $soll + ['private_comment' => MCOW_MARK];
                if ($try(fn() => $api('POST', 'add/alias', $neu))) { $rep['aliases']++; $al[$addr] = ['id' => 0] + $neu; }
                continue;
            }
            if ((string)($is['private_comment'] ?? '') !== MCOW_MARK && $eigen($is, $goto)) $soll['private_comment'] = MCOW_MARK;   // von Mailcow beim Umbenennen angelegt
            elseif ((string)($is['private_comment'] ?? '') !== MCOW_MARK) {   // von Hand angelegt: bleibt, wie er ist
                if ($z && strtolower((string)($is['goto'] ?? '')) !== $goto) $konflikte[] = ['a' => $addr, 'uid' => $z['uid'], 'g' => 'in Mailcow von Hand als Alias vergeben'];
                continue;
            }
            $anders = false;
            foreach ($soll as $k => $v) if ($k === 'private_comment') $anders = true; elseif ($k === 'goto' ? strtolower((string)($is['goto'] ?? '')) !== $v : (int)($is[$k] ?? ($k === 'active' ? 1 : 0)) !== $v) $anders = true;
            if ($anders && $try(fn() => $api('POST', 'edit/alias', ['items' => [(int)$is['id']], 'attr' => $soll]))) { $rep['aliases']++; $al[$addr] = $soll + $is; }
        }
        foreach ($al as $addr => $is) {   // nicht mehr gewollte eigene Aliasse (z. B. abgelaufene alte Namen): abschalten, nie löschen
            $g = strtolower((string)($is['goto'] ?? ''));   // auch die von Mailcow beim Umbenennen angelegten, wenn die Frist schon vorbei ist
            if (((string)($is['private_comment'] ?? '') === MCOW_MARK || (isset($d['boxes'][$g]) && $eigen($is, $g))) && !isset($d['aliases'][$addr]) && (int)($is['active'] ?? 0) === 1 && (int)($is['id'] ?? 0) > 0) {
                if ($try(fn() => $api('POST', 'edit/alias', ['items' => [(int)$is['id']], 'attr' => ['active' => 0, 'private_comment' => MCOW_MARK]]))) $rep['aliases']++;
            }
        }
    }
    // Bestätigte zweite Adressen festhalten (Absender, Anzeige, Sperrfrist beim Löschen) – nur mit gelesener Alias-Liste
    if ($alOk) {
        $db->beginTransaction();   // nie ein Zwischenstand „niemand darf senden“
        $db->exec('UPDATE mailcow_zweit SET senden = 0');
        $up = $db->prepare('UPDATE mailcow_zweit SET user_id = ?, senden = ?, updated = ? WHERE address = ?');
        $ins = $db->prepare('INSERT OR IGNORE INTO mailcow_zweit (address, user_id, senden, updated) VALUES (?, ?, ?, ?)');
        foreach ($d['zweit'] as $a => $z) {
            $is = $al[$a] ?? null;
            if (!$is || isset($cur[$a]) || strtolower((string)($is['goto'] ?? '')) !== $z['goto'] || (int)($is['active'] ?? 0) !== 1) continue;
            $send = $z['send'] && (int)($is['sender_allowed'] ?? 0) === 1 ? 1 : 0;
            $ins->execute([$a, $z['uid'], $send, $now]);
            $up->execute([$z['uid'], $send, $now, $a]);
        }
        $db->exec('DELETE FROM mailcow_zweit WHERE user_id NOT IN (SELECT id FROM users)');   // Konto wurde während des Abgleichs gelöscht
        $db->commit();
    }
    $kj = $konflikte ? json_encode(array_slice($konflikte, 0, 200)) : '';
    if (setting('mailcow_zweit_konflikte', '') !== $kj) {
        set_setting('mailcow_zweit_konflikte', $kj);
        if ($konflikte) audit('Mailcow: zweite Adresse belegt', count($konflikte) . ' Konflikt(e) – Zentrale → GhostMail-Anträge', 'warn', ['id' => null, 'username' => 'Aufgabenplaner']);
    }

    // 5. Gruppe „Admin-Postfach“: Mitglieder = alle mit Recht mail.admin; IMAP-Freigabe + Senden als contact@/admin@/…
    if (isset($cur[$d['shared']])) {
        $members = array_values(array_filter($d['members'], fn($m) => isset($cur[$m])));
        $sendAs = array_values(array_filter(array_merge([$d['shared']], $d['shared_aliases']), fn($a) => $a === $d['shared'] || (isset($al[$a]) && (int)($al[$a]['active'] ?? 0) === 1 && strtolower((string)($al[$a]['goto'] ?? '')) === $d['shared'])));
        $grp = null;
        $try(function () use (&$grp, $main, $transport) { foreach (mcow_list('get/mailbox-group/all/' . $main, $transport) as $g) if ((string)($g['name'] ?? '') === MCOW_GROUP_NAME) $grp = $g; });
        $want = ['name' => MCOW_GROUP_NAME, 'description' => 'Zugriff über das Recht mail.admin der Webseite (automatisch abgeglichen)', 'members' => $members, 'send_as' => $sendAs,
            'imap_grants' => [['owner' => $d['shared'], 'rights' => 'write', 'subscribe' => 1]], 'active' => 1];
        if (!$grp) { if ($try(fn() => $api('POST', 'add/mailbox-group', ['domain' => $main] + $want))) $rep['updated']++; }
        else {
            $isM = array_map(fn($m) => strtolower((string)($m['username'] ?? '')), (array)($grp['members'] ?? [])); sort($isM);
            $isS = array_map('strtolower', array_map('strval', (array)($grp['send_as'] ?? []))); sort($isS); $wS = $sendAs; sort($wS);
            $isG = array_map(fn($g) => strtolower((string)($g['owner'] ?? '')) . ':' . (string)($g['rights'] ?? ''), (array)($grp['imap_grants'] ?? []));
            if ($isM !== $members || $isS !== $wS || $isG !== [$d['shared'] . ':write'] || (int)($grp['active'] ?? 0) !== 1) {
                if ($try(fn() => $api('POST', 'edit/mailbox-group', ['items' => [(int)$grp['id']], 'attr' => $want]))) $rep['updated']++;
            }
        }
    }
    $sum = $rep['created'] + $rep['updated'] + $rep['locked'] + $rep['renamed'] + $rep['aliases'];
    set_setting('mailcow_last_sync', json_encode(['t' => $now, 'ok' => $rep['ok'], 'boxes' => count($d['boxes']), 'changes' => $sum, 'errors' => count($rep['errors']), 'msgs' => array_slice($rep['errors'], 0, 5)]));
    if ($sum > 0 || !$rep['ok']) audit('Mailcow-Abgleich', $rep['created'] . ' angelegt, ' . $rep['updated'] . ' geändert, ' . $rep['locked'] . ' gesperrt, ' . $rep['renamed'] . ' umbenannt, ' . $rep['aliases'] . ' Aliasse'
        . ($rep['errors'] ? ' · Fehler: ' . implode('; ', array_slice($rep['errors'], 0, 3)) : ''), $rep['ok'] ? 'info' : 'warn', ['id' => null, 'username' => 'Aufgabenplaner']);
    return $rep;
}
/** letzter Abgleich (für die Karte) → ['t', 'ok', 'boxes', 'changes', 'errors'] oder [] */
function mcow_last_sync(): array { $j = json_decode(setting('mailcow_last_sync', ''), true); return is_array($j) ? $j : []; }

// ------------------------------------------------------------------ Verbindung (IMAP/SMTP) – austauschbar für Tests
interface McowIo {
    public function write(string $s): void;
    public function line(): string;            // eine Zeile ohne CRLF; wirft McowError bei Verbindungsende
    public function read(int $n): string;      // genau $n Bytes
    public function tls(string $peer): void;   // STARTTLS
    public function close(): void;
}
final class McowSock implements McowIo {
    /** @var resource */ private $fp;
    public function __construct(string $target, string $peer, bool $tlsNow) {
        $ctx = stream_context_create(['ssl' => ['peer_name' => $peer, 'verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true]]);
        $fp = @stream_socket_client(($tlsNow ? 'tls://' : 'tcp://') . $target, $en, $es, MCOW_TIMEOUT, STREAM_CLIENT_CONNECT, $ctx);
        if (!$fp) throw new McowError('Mailcow nicht erreichbar (' . ($tlsNow ? 'IMAP' : 'SMTP') . ').');
        stream_set_timeout($fp, MCOW_TIMEOUT);
        $this->fp = $fp;
    }
    public function write(string $s): void { if (@fwrite($this->fp, $s) === false) throw new McowError('Verbindung zu Mailcow abgebrochen.'); }
    public function line(): string {
        $l = @fgets($this->fp, 65536);
        if ($l === false) throw new McowError('Verbindung zu Mailcow abgebrochen.');
        return rtrim($l, "\r\n");
    }
    public function read(int $n): string {
        $b = '';
        while (strlen($b) < $n) { $c = @fread($this->fp, min(65536, $n - strlen($b))); if ($c === false || $c === '') throw new McowError('Verbindung zu Mailcow abgebrochen.'); $b .= $c; }
        return $b;
    }
    public function tls(string $peer): void {
        if (!@stream_socket_enable_crypto($this->fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new McowError('TLS zu Mailcow fehlgeschlagen.');
    }
    public function close(): void { @fclose($this->fp); }
}

/** Kleiner IMAP-Client (nur was die Übersicht braucht). Eigene Umsetzung nach RFC 3501. */
final class McowImap {
    private int $n = 0;
    public int $uidvalidity = 0;
    public int $uidnext = 0;
    public function __construct(private McowIo $io) {
        $g = $io->line();
        if (strpos($g, '* OK') !== 0) throw new McowError('IMAP: unerwartete Begrüßung.');
    }
    public static function q(string $s): string {
        if (preg_match('/[\r\n\0]/', $s)) throw new McowError('IMAP: ungültiges Zeichen.');
        return '"' . addcslashes($s, '"\\') . '"';
    }
    /** Befehl senden → [ok, [unmarkierte Zeilen …], Text der Abschlusszeile]; Literale ({n}) hängen als eigener Eintrag hinter ihrer Zeile */
    public function cmd(string $cmd, ?string $literal = null): array {
        $tag = 'g' . (++$this->n);
        $this->io->write($tag . ' ' . $cmd . "\r\n");
        $out = [];
        while (true) {
            $l = $this->io->line();
            if ($literal !== null && strpos($l, '+') === 0) { $this->io->write($literal . "\r\n"); $literal = null; continue; }
            if (strpos($l, $tag . ' ') === 0) { $rest = substr($l, strlen($tag) + 1); return [stripos($rest, 'OK') === 0, $out, $rest]; }
            $out[] = $l;
            while (preg_match('/\{(\d+)\}$/', $l, $m)) {   // Literal folgt, danach der Rest der Zeile
                if ((int)$m[1] > INBOX_MAX_BYTES + 65536) throw new McowError('IMAP: Antwort zu groß.');
                $out[] = $this->io->read((int)$m[1]);
                $l = $this->io->line(); $out[] = $l;
            }
        }
    }
    public function login(string $user, string $pass): void {
        [$ok] = $this->cmd('LOGIN ' . self::q($user) . ' ' . self::q($pass));
        if (!$ok) throw new McowError('IMAP: Anmeldung abgelehnt.');
    }
    public function select(string $box): bool {
        [$ok, $un] = $this->cmd('SELECT ' . self::q($box));
        $this->uidvalidity = 0; $this->uidnext = 0;
        foreach ($un as $l) {
            if (preg_match('/\[UIDVALIDITY (\d+)\]/i', $l, $m)) $this->uidvalidity = (int)$m[1];
            if (preg_match('/\[UIDNEXT (\d+)\]/i', $l, $m)) $this->uidnext = (int)$m[1];
        }
        return $ok;
    }
    /** @return int[] aufsteigend */
    public function uidSearch(string $criteria): array {
        [$ok, $un] = $this->cmd('UID SEARCH ' . $criteria);
        if (!$ok) throw new McowError('IMAP: Suche fehlgeschlagen.');
        $ids = [];
        foreach ($un as $l) if (preg_match('/^\* SEARCH(.*)$/i', $l, $m)) foreach (preg_split('/\s+/', trim($m[1]), -1, PREG_SPLIT_NO_EMPTY) as $x) if (ctype_digit($x)) $ids[] = (int)$x;
        sort($ids);
        return array_values(array_unique($ids));
    }
    public function uidSize(int $uid): int {
        [$ok, $un] = $this->cmd('UID FETCH ' . $uid . ' (RFC822.SIZE)');
        foreach ($un as $l) if (preg_match('/RFC822\.SIZE (\d+)/i', $l, $m)) return (int)$m[1];
        return $ok ? 0 : -1;
    }
    /** rohe Mail (ohne sie als gelesen zu markieren) oder null */
    public function uidFetchRaw(int $uid): ?string {
        [$ok, $un] = $this->cmd('UID FETCH ' . $uid . ' (BODY.PEEK[])');
        if (!$ok) return null;
        foreach ($un as $i => $l) if (preg_match('/^\* \d+ FETCH .*\{(\d+)\}$/i', $l) && isset($un[$i + 1])) return $un[$i + 1];
        return null;
    }
    public function uidStore(int $uid, string $op, string $flags): bool { return $this->cmd('UID STORE ' . $uid . ' ' . $op . ' (' . $flags . ')')[0]; }
    public function uidCopy(int $uid, string $box): bool { return $this->cmd('UID COPY ' . $uid . ' ' . self::q($box))[0]; }
    public function expunge(): bool { return $this->cmd('EXPUNGE')[0]; }
    public function append(string $box, string $raw, string $flags = '\\Seen'): bool {
        $raw = preg_replace("/\r?\n/", "\r\n", $raw);
        return $this->cmd('APPEND ' . self::q($box) . ' (' . $flags . ') {' . strlen($raw) . '}', $raw)[0];
    }
    public function logout(): void { try { $this->cmd('LOGOUT'); } catch (Throwable $e) { /* egal */ } $this->io->close(); }
}

/** angemeldete IMAP-Verbindung für das Postfach eines Kontos (Master-Benutzer: <adresse>*<master>@mailcow.local) */
function mcow_imap_open(string $address, ?McowIo $io = null): McowImap {
    $e = mcow_env();
    if (!mcow_active()) throw new McowError('Mailcow ist nicht aktiv.');
    $imap = new McowImap($io ?? new McowSock($e['MCOW_IMAP'], $e['MCOW_HOST'], true));
    $imap->login($address . '*' . $e['MCOW_MASTER_USER'] . '@mailcow.local', $e['MCOW_MASTER_PASS']);
    return $imap;
}

// ------------------------------------------------------------------ Übersicht im Postfach der Webseite: neue Mails holen
function mcow_imap_state(int $uid): array {
    $st = site_db()->prepare('SELECT uidvalidity, last_uid, checked, fails, err FROM mailcow_imap WHERE user_id = ?'); $st->execute([$uid]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ? ['uidvalidity' => (int)$r['uidvalidity'], 'last_uid' => (int)$r['last_uid'], 'checked' => (int)$r['checked'], 'fails' => (int)$r['fails'], 'err' => (string)$r['err'], 'new' => false]
        : ['uidvalidity' => 0, 'last_uid' => 0, 'checked' => 0, 'fails' => 0, 'err' => '', 'new' => true];
}
function mcow_imap_state_save(int $uid, int $validity, int $last, int $now, int $fails = 0, string $err = ''): void {
    $db = site_db();
    $ex = $db->prepare('SELECT COUNT(*) FROM mailcow_imap WHERE user_id = ?'); $ex->execute([$uid]);
    $n = (int)$ex->fetchColumn(); $ex->closeCursor();
    if ($n) $db->prepare('UPDATE mailcow_imap SET uidvalidity = ?, last_uid = ?, checked = ?, fails = ?, err = ? WHERE user_id = ?')->execute([$validity, $last, $now, $fails, mb_substr($err, 0, 150), $uid]);
    else $db->prepare('INSERT INTO mailcow_imap (user_id, uidvalidity, last_uid, checked, fails, err) VALUES (?, ?, ?, ?, ?, ?)')->execute([$uid, $validity, $last, $now, $fails, mb_substr($err, 0, 150)]);
}
/**
 * Neue Mails des Kontos aus Mailcow (INBOX) in die Übersicht der Webseite holen → Anzahl. Erster Lauf (oder neue UIDVALIDITY): nur die
 * letzten 3 Tage – ältere Mails stehen schon in der Webseite (sie wurden beim Umstieg von dort nach Mailcow übernommen); doppelte
 * erkennt inbox_deliver an der Message-ID. Die Mails bleiben in Mailcow ungelesen (BODY.PEEK), bis sie hier geöffnet werden.
 */
function mcow_pull(int $uid, ?int $now = null, ?McowIo $io = null, int $max = MCOW_PULL_MAX): int {
    $now = $now ?? time();
    $box = mcow_pull_box($uid);   // 📮 auch das Team-Postfach contact (Nummer < 0, Stand in mailcow_imap unter derselben Nummer)
    if (!$box || (int)$box['state'] < 1 || !mcow_active()) return 0;
    $s = mcow_imap_state($uid);
    try {
        $imap = mcow_imap_open((string)$box['address'], $io);
        try {
            if (!$imap->select('INBOX')) throw new McowError('IMAP: INBOX nicht lesbar.');
            $fresh = $s['new'] || $s['uidvalidity'] !== $imap->uidvalidity;
            $last = $fresh ? 0 : $s['last_uid'];
            $ids = $fresh ? $imap->uidSearch('SINCE ' . date('j-M-Y', $now - 3 * 86400)) : array_values(array_filter($imap->uidSearch('UID ' . ($last + 1) . ':*'), fn($x) => $x > $last));
            if ($fresh && !$ids) $last = max(0, $imap->uidnext - 1);
            $rcpt = $uid < 0 ? (string)$box['address'] : inbox_address($uid);
            [$T, $C, $V] = inbox_store($uid);
            $maxId = function () use ($T, $C, $V): int { $q = site_db()->prepare("SELECT COALESCE(MAX(id), 0) FROM $T WHERE $C = ?"); $q->execute([$V]); $v = (int)$q->fetchColumn(); $q->closeCursor(); return $v; };
            $before = $maxId();
            foreach (array_slice($ids, 0, max(1, $max)) as $id) {
                $size = $imap->uidSize($id);
                if ($size > INBOX_MAX_BYTES) { $last = $id; continue; }   // zu groß für die Übersicht – bleibt in Mailcow (SOGo, Mail-Programm)
                $raw = $imap->uidFetchRaw($id);
                if ($raw === null) { $last = $id; continue; }              // inzwischen gelöscht/verschoben
                $rc = inbox_deliver($raw, $rcpt, $now);
                if ($rc === INBOX_EX_TEMPFAIL) break;                     // später nochmal ab dieser Mail
                $last = $id;
            }
            mcow_imap_state_save($uid, $imap->uidvalidity, $last, $now);
            $q = site_db()->prepare("SELECT COUNT(*) FROM $T WHERE $C = ? AND id > ?"); $q->execute([$V, $before]);   // doppelte (gleiche Message-ID) zählen nicht
            $n = (int)$q->fetchColumn(); $q->closeCursor();
            if ($uid > 0) mcow_unseen_note($uid, $imap, $now);
            return $n;
        } finally { $imap->logout(); }
    } catch (McowError $e) {
        mcow_imap_state_save($uid, $s['uidvalidity'], $s['last_uid'], $now, $s['fails'] + 1, $e->getMessage());
        return 0;
    }
}
const MCOW_SEEN_SYNC = 15;   // höchstens so viele Mails der Übersicht je Durchgang auf „in Mailcow gelesen“ prüfen
/**
 * Ungelesene im Posteingang von Mailcow zählen und merken (user_pref „mcow_unseen“ = Anzahl:Zeit) und in Mailcow Gelesenes auch in der Übersicht
 * der Webseite als gelesen markieren (sonst bliebe der Zähler stehen). INBOX ist schon gewählt. Fehler stören das Holen nie.
 */
function mcow_unseen_note(int $uid, McowImap $imap, int $now): void {
    try {
        $n = count($imap->uidSearch('UNSEEN'));
        user_pref_set($uid, 'mcow_unseen', $n . ':' . $now);
        $st = site_db()->prepare("SELECT id, message_id FROM inbox_mail WHERE user_id = ? AND read_at IS NULL AND deleted_at IS NULL AND trashed_at IS NULL AND message_id <> '' ORDER BY id DESC LIMIT 500");
        $st->execute([$uid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC); shuffle($rows);   // bei vielen Ungelesenen kommt jede irgendwann dran
        foreach (array_slice($rows, 0, MCOW_SEEN_SYNC) as $r) {
            $mid = (string)$r['message_id'];
            if (!preg_match('/^[\x21-\x3b\x3d\x3f-\x7e]{3,250}$/', $mid) || strpbrk($mid, '"\\') !== false) continue;
            if ($imap->uidSearch('SEEN HEADER Message-ID ' . McowImap::q('<' . $mid . '>'))) inbox_mark($uid, (int)$r['id'], true, $now);
        }
    } catch (Throwable $e) { error_log('mailcow: Zähler – ' . $e->getMessage()); }
}
/** zuletzt in Mailcow gezählte ungelesene Mails des eigenen Posteingangs; null = nie gezählt oder älter als ein Tag */
function mcow_unseen(int $uid, ?int $now = null): ?int {
    if (!preg_match('/^(\d{1,9}):(\d{1,12})$/', user_pref($uid, 'mcow_unseen', ''), $m)) return null;
    return ($now ?? time()) - (int)$m[2] > 86400 ? null : (int)$m[1];
}
/** beim Öffnen des Postfachs: holen, wenn der letzte Blick älter als 30 s ist (nie ein Fehler nach außen) */
function mcow_pull_maybe(int $uid, ?int $now = null): int {
    $now = $now ?? time();
    try {
        if (!mcow_active()) return 0;
        $s = mcow_imap_state($uid);
        if ($now - $s['checked'] < MCOW_PULL_EVERY * (1 + min(10, $s['fails']))) return 0;
        return mcow_pull($uid, $now);
    } catch (Throwable $e) { error_log('mailcow: ' . $e->getMessage()); return 0; }
}
/** Aufgabe (alle 5 min): Abgleich + die am längsten nicht geprüften Postfächer holen (Zeitgrenze) */
function mcow_task(?int $now = null): string {
    $now = $now ?? time();
    if (!mcow_installed()) return 'Mailcow ist nicht eingerichtet – nichts zu tun.';
    $r = mcow_sync(null, $now);
    $txt = $r['skipped'] !== '' ? $r['skipped'] : ($r['created'] . ' angelegt, ' . ($r['updated'] + $r['renamed']) . ' geändert, ' . $r['locked'] . ' gesperrt' . ($r['errors'] ? ', ' . count($r['errors']) . ' Fehler (' . $r['errors'][0] . ')' : ''));
    if (mcow_active()) {
        $t0 = microtime(true); $n = 0; $boxes = 0;
        $q = site_db()->query('SELECT b.user_id FROM mailcow_box b LEFT JOIN mailcow_imap i ON i.user_id = b.user_id WHERE b.state > 0 ORDER BY COALESCE(i.checked, 0), b.user_id LIMIT 200');
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            if (microtime(true) - $t0 > 25) break;
            $n += mcow_pull((int)$uid, $now); $boxes++;
        }
        if (microtime(true) - $t0 <= 25) { $n += mcow_pull(TEAM_BOXES[MCOW_ADMIN_BOX], $now); $boxes++; }   // 📮 Team-Postfach contact@
        $txt .= ' · ' . $n . ' neue Mail(s) aus ' . $boxes . ' Postfächern geholt';
    }
    try { require_once __DIR__ . '/mailreg.php'; $txt .= ' · GhostMail-Anträge: ' . mrg_task($now); } catch (Throwable $e) { error_log('mailreg: ' . $e->getMessage()); }   // ✉️ eigene Postfächer (Konto-Stand nachziehen, Fehler wiederholen)
    if (!$r['ok']) throw new RuntimeException($txt);
    return $txt;
}

// ------------------------------------------------------------------ Senden (SMTP-Submission) + Zurückspiegeln
/** SMTP-Antwort lesen → [Code, letzter Text] */
function mcow_smtp_reply(McowIo $io): array {
    $code = 0; $txt = '';
    do { $l = $io->line(); $code = (int)substr($l, 0, 3); $txt = substr($l, 4); } while (isset($l[3]) && $l[3] === '-');
    return [$code, $txt];
}
/**
 * Eine Mail über die Submission von Mailcow senden (STARTTLS, AUTH PLAIN). $login/$pass: Anmeldung (Master-Benutzer für ein Konto).
 * → [ok, Meldung]. Eigene Umsetzung nach RFC 5321/4954/3207.
 */
function mcow_smtp_send(string $login, string $pass, string $from, array $rcpts, string $raw, ?McowIo $io = null): array {
    $e = mcow_env();
    foreach (array_merge([$from], $rcpts) as $a) if (preg_match('/[\s<>\0]/', (string)$a)) return [false, 'ungültige Adresse'];
    try {
        $io = $io ?? new McowSock($e['MCOW_SMTP'], $e['MCOW_HOST'], false);
        $say = function (string $cmd, array $okCodes) use ($io): array {
            if ($cmd !== '') $io->write($cmd . "\r\n");
            $r = mcow_smtp_reply($io);
            if (!in_array($r[0], $okCodes, true)) throw new McowError('SMTP ' . $r[0] . ' ' . mb_substr(preg_replace('/[^\x20-\x7e]/', '', $r[1]), 0, 120));
            return $r;
        };
        $say('', [220]);
        $say('EHLO ' . ($e['MCOW_HOST'] ?? 'localhost'), [250]);
        $say('STARTTLS', [220]);
        $io->tls((string)$e['MCOW_HOST']);
        $say('EHLO ' . ($e['MCOW_HOST'] ?? 'localhost'), [250]);
        $say('AUTH PLAIN ' . base64_encode("\0" . $login . "\0" . $pass), [235]);
        $say('MAIL FROM:<' . $from . '>', [250]);
        foreach ($rcpts as $r) $say('RCPT TO:<' . $r . '>', [250, 251]);
        $say('DATA', [354]);
        $body = preg_replace("/\r?\n/", "\r\n", $raw);
        $body = preg_replace('/^\./m', '..', $body);   // Punkt am Zeilenanfang verdoppeln (RFC 5321 4.5.2)
        $io->write(rtrim($body, "\r\n") . "\r\n.\r\n");
        $r = $say('', [250]);
        try { $io->write("QUIT\r\n"); } catch (Throwable $x) { /* egal */ }
        $io->close();
        return [true, mb_substr($r[1], 0, 120)];
    } catch (McowError $x) {
        if ($io) $io->close();
        return [false, $x->getMessage()];
    }
}
/** Übertragung für mail_send()/Abwesenheitsnotiz, wenn Mailcow aktiv ist: als das Konto senden, Kopie nach „Sent“ */
function mail_transport_mailcow(string $from, array $rcpts, string $raw): array {
    $e = mcow_env();
    if (!mcow_active()) return [false, 'Mailcow ist nicht aktiv'];
    $box = mcow_login_for($from);   // zweite Adresse: Anmeldung und „Gesendet“ im Postfach des Kontos, Absender bleibt $from
    $r = mcow_smtp_send($box . '*' . $e['MCOW_MASTER_USER'] . '@mailcow.local', $e['MCOW_MASTER_PASS'], $from, $rcpts, $raw);
    if ($r[0]) {
        try { $imap = mcow_imap_open($box); try { $imap->append('Sent', $raw); } finally { $imap->logout(); } }
        catch (Throwable $x) { error_log('mailcow: Kopie nach „Sent“ fehlgeschlagen'); }
    }
    return $r;
}
/**
 * Gelesen/ungelesen/Papierkorb einer Mail der Übersicht nach Mailcow spiegeln (über die Message-ID) → true, wenn dort gefunden.
 * Nie ein Fehler nach außen – die Übersicht funktioniert auch, wenn Mailcow gerade nicht antwortet.
 */
function mcow_mirror(int $uid, string $messageId, string $what, ?McowIo $io = null): bool {
    try {
        if (!mcow_active() || !in_array($what, ['seen', 'unseen', 'trash'], true)) return false;
        if (!preg_match('/^[\x21-\x3b\x3d\x3f-\x7e]{3,250}$/', $messageId) || strpbrk($messageId, '"\\') !== false) return false;
        $box = mcow_pull_box($uid);
        if (!$box || (int)$box['state'] < 1) return false;
        $imap = mcow_imap_open((string)$box['address'], $io);
        try {
            if (!$imap->select('INBOX')) return false;
            $ids = $imap->uidSearch('HEADER Message-ID ' . McowImap::q('<' . $messageId . '>'));
            if (!$ids) return false;
            foreach ($ids as $id) {
                if ($what === 'seen') $imap->uidStore($id, '+FLAGS', '\\Seen');
                elseif ($what === 'unseen') $imap->uidStore($id, '-FLAGS', '\\Seen');
                elseif ($imap->uidCopy($id, 'Trash')) $imap->uidStore($id, '+FLAGS', '\\Deleted');
            }
            if ($what === 'trash') $imap->expunge();
            return true;
        } finally { $imap->logout(); }
    } catch (Throwable $e) { return false; }
}
/** wie mcow_mirror, aber für eine Mail der Übersicht (ID in inbox_mail) */
function mcow_mirror_mail(int $uid, int $mailId, string $what): bool {
    if (!mcow_active()) return false;
    [$T, $C, $V] = inbox_store($uid);
    $st = site_db()->prepare("SELECT message_id FROM $T WHERE id = ? AND $C = ?"); $st->execute([$mailId, $V]);
    $mid = (string)$st->fetchColumn(); $st->closeCursor();
    return $mid !== '' && mcow_mirror($uid, $mid, $what);
}

// ------------------------------------------------------------------ Umstieg: Mails der Webseite als Maildir (für „doveadm import“)
/**
 * Mails eines Kontos aus der Datenbank der Webseite als Maildir nach $dir/<adresse>/Maildir/cur schreiben (Text + bereinigtes HTML;
 * Anhänge hatte die Webseite nie gespeichert) → Anzahl. Dateien heißen nach der Zeilen-ID – ein zweiter Lauf überschreibt nur dieselben.
 */
function mcow_export_maildir(int $uid, string $address, string $dir): int {
    if (!mcow_addr_ok($address)) throw new McowError('Ungültige Adresse.');
    $base = rtrim($dir, '/') . '/' . $address . '/Maildir';
    foreach (['', '/cur', '/new', '/tmp'] as $s) if (!is_dir($base . $s) && !@mkdir($base . $s, 0700, true)) throw new McowError('Ordner nicht beschreibbar: ' . $dir);
    $st = site_db()->prepare("SELECT id, from_addr, from_name, subject, body_text, body_html_sanitized, received, read_at, message_id, rcpt FROM inbox_mail WHERE user_id = ? AND deleted_at IS NULL AND trashed_at IS NULL AND spam = 0 ORDER BY id");
    $st->execute([$uid]);
    $n = 0;
    while ($m = $st->fetch(PDO::FETCH_ASSOC)) {
        $from = filter_var((string)$m['from_addr'], FILTER_VALIDATE_EMAIL) ? (string)$m['from_addr'] : 'unbekannt@invalid';
        $mid = preg_match('/^[\x21-\x3b\x3d\x3f-\x7e]{3,250}$/', (string)$m['message_id']) ? (string)$m['message_id'] : 'gn-' . (int)$m['id'] . '.' . (int)$m['received'] . '@' . substr(strrchr($address, '@'), 1);
        $h = ['Date: ' . date('r', (int)$m['received']), 'From: ' . mail_hdr_addr((string)$m['from_name'], $from), 'To: ' . (mcow_addr_ok((string)$m['rcpt']) ? (string)$m['rcpt'] : $address),
            'Subject: ' . mail_hdr_text((string)$m['subject']), 'Message-ID: <' . $mid . '>', 'MIME-Version: 1.0', 'X-GhostNode-Import: postfach'];
        $text = quoted_printable_encode(str_replace("\n", "\r\n", str_replace(["\r\n", "\r"], "\n", (string)$m['body_text'])));
        if ((string)$m['body_html_sanitized'] !== '') {
            $b = 'gn' . bin2hex(random_bytes(12));
            $h[] = 'Content-Type: multipart/alternative; boundary="' . $b . '"';
            $body = '--' . $b . "\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . $text . "\r\n--" . $b
                . "\r\nContent-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode((string)$m['body_html_sanitized'])) . '--' . $b . "--\r\n";
        } else { $h[] = 'Content-Type: text/plain; charset=utf-8'; $h[] = 'Content-Transfer-Encoding: quoted-printable'; $body = $text . "\r\n"; }
        $raw = str_replace("\r\n", "\n", implode("\r\n", $h) . "\r\n\r\n" . $body);
        $file = $base . '/cur/' . (int)$m['received'] . '.gn' . (int)$m['id'] . '.ghostnode:2,' . ($m['read_at'] !== null ? 'S' : '');
        if (@file_put_contents($file, $raw) === false) throw new McowError('Datei nicht schreibbar.');
        @touch($file, (int)$m['received']);
        $n++;
    }
    return $n;
}

// ------------------------------------------------------------------ Anmeldung (OIDC) für Mailcow/SOGo
/** Gehört dieses Zugriffs-Token zur Dienst-App „mailcow“? */
function mcow_is_oidc_key(array $key): bool {
    $cid = setting('mailcow_oidc_client', '');
    if ($cid === '' || empty($key['id'])) return false;
    $st = site_db()->prepare('SELECT a.client_id, a.user_id FROM oauth_grants g JOIN oauth_apps a ON a.id = g.app_id WHERE g.key_id = ?');
    $st->execute([(int)$key['id']]);
    $a = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $a && (int)$a['user_id'] === 0 && hash_equals($cid, (string)$a['client_id']);
}
/** Profilbild (absolute https-Adresse) oder '' – 9.6: das Profilbild der Webseite (oidc_picture, GhostNode ist die einzige Quelle) */
function mcow_picture_url(int $uid): string {
    try {
        require_once __DIR__ . '/oidc.php';
        $p = oidc_picture(['id' => $uid]);
        return preg_match('#^https://[a-z0-9.-]+/[\x21-\x7e]{1,300}$#i', $p) ? $p : '';
    } catch (Throwable $e) { return ''; }
}
/** E-Mail für die App „mailcow“ (id_token und userinfo): Adresse des bestätigten, eingeschalteten Postfachs – sonst nichts */
function mcow_email_claims(int $uid): array {
    $box = mcow_box($uid);
    if (!$box || (int)$box['state'] !== 1 || mcow_box_state(user_load($uid)) !== 1) return [];
    return ['email' => (string)$box['address'], 'email_verified' => true];
}
/**
 * Zusatz für /oauth/userinfo – nur für die Dienst-App „mailcow“: „email“ = Adresse des Postfachs (Mailcow sucht das Postfach darüber;
 * nie die private Adresse des Kontos), „picture“ falls vorhanden. Nur mit bestätigtem, eingeschaltetem Postfach – sonst leer.
 */
function mcow_userinfo_extra(array $key, array $user): array {
    try {
        if (!mcow_is_oidc_key($key)) return [];
        $out = mcow_email_claims((int)$user['id']);
        if (!$out) return [];
        $pic = mcow_picture_url((int)$user['id']);
        if ($pic !== '') $out['picture'] = $pic;
        return $out;
    } catch (Throwable $e) { return []; }
}
