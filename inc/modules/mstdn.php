<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🐘 Mastodon (social.<domain>) – Webseiten-Teil: Rollen-Abgleich, Altersfrage mit IP-Sperre, Sperrliste (IFTAS), Hinweise fürs Root-Script.
 *
 * Eigene Umsetzung. Gelesen (nur zur Orientierung): docs.joinmastodon.org (admin/roles, admin/moderation, tootctl domains) und
 * github.com/mastodon/mastodon v4.7.6 (app/models/user_role.rb: Positionen Moderator 10 / Admin 100 / Owner 1000).
 *
 * 1. Rollen: ein Konto mit Recht social.access bekommt in Mastodon (nur über die Anmeldung mit GhostID verknüpfte Konten) die Rolle
 *    Moderator (Recht social.moderate), Admin (Administrator-Systemrolle der Webseite) oder Owner (Besitzerin, page_is_site_owner).
 *    Die Namen stehen in der Einstellung „mstdn_role_map“. Abgleich: ghostnode-root.sh (Block gn-mastodon, jede Minute, Hash) über
 *    tools/mastodon-roles.php export.
 * 2. Altersfrage (NICHT Verified 18+, schaltet nirgends 18+ frei): vor der ersten Anmeldung bei Mastodon „Bist du mindestens 18 Jahre
 *    alt?“. Ja → je Konto gemerkt. Nein → Konto dauerhaft „unter 18 – kein Mastodon“ (Admin kann zurücksetzen) + IP nur als HMAC
 *    (Schlüssel crypto_key('mstdn')) für mstdn_ip_days Tage (Vorgabe 90) für die Anmeldung gesperrt. Die IP-Sperre gilt nur für Konten,
 *    die noch nicht mit „Ja“ bestätigt wurden (gemeinsame Anschlüsse treffen so nicht auch bestätigte Erwachsene).
 * 3. Sperrliste: Einstellungen mstdn_iftas_on (Vorgabe an) und mstdn_iftas_url; der Abgleich selbst läuft im Root-Script.
 */

require_once __DIR__ . '/../core/crypto.php';

const MSTDN_ROLE_LEVELS = ['moderator' => 'Moderator', 'admin' => 'Admin', 'owner' => 'Owner'];   // Stufe → Vorgabe-Name in Mastodon
const MSTDN_IFTAS_URL = 'https://about.iftas.org/wp-content/uploads/2025/10/iftas-dni-latest.csv';
const MSTDN_IP_DAYS_DEFAULT = 90;
const MSTDN_ROOT = ['id' => null, 'username' => 'ghostnode-root'];

function mstdn_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('mstdn_schema', '0') === '1') return;
    $db->exec('CREATE TABLE IF NOT EXISTS mstdn_age (user_id INTEGER PRIMARY KEY, status TEXT NOT NULL, ts INTEGER NOT NULL)');
    $db->exec('CREATE TABLE IF NOT EXISTS mstdn_ipblock (h TEXT PRIMARY KEY, until_ts INTEGER NOT NULL, created INTEGER NOT NULL)');
    set_setting('mstdn_schema', '1');
}

// ---------------------------------------------------------------- Rollen
function mstdn_role_map(): array {
    $m = json_decode(setting('mstdn_role_map', ''), true);
    $out = [];
    foreach (MSTDN_ROLE_LEVELS as $k => $def) {
        $v = is_array($m) && isset($m[$k]) && is_string($m[$k]) ? trim($m[$k]) : $def;
        $out[$k] = preg_match('/^[A-Za-z0-9 _-]{1,40}$/', $v) ? $v : $def;
    }
    return $out;
}
/** Namen der Mastodon-Rollen speichern (nur RootAdmins, protokolliert) → Meldung */
function mstdn_role_map_save(array $in, array $u): string {
    $map = [];
    foreach (MSTDN_ROLE_LEVELS as $k => $def) {
        $v = trim((string)($in[$k] ?? $def));
        if (!preg_match('/^[A-Za-z0-9 _-]{1,40}$/', $v)) throw new InvalidArgumentException('Rollenname ungültig (Buchstaben, Ziffern, Leerzeichen, - und _, höchstens 40 Zeichen): ' . MSTDN_ROLE_LEVELS[$k]);
        $map[$k] = $v;
    }
    if (count(array_unique(array_map('strtolower', $map))) !== 3) throw new InvalidArgumentException('Die drei Rollennamen müssen verschieden sein.');
    set_setting('mstdn_role_map', json_encode($map, JSON_UNESCAPED_UNICODE));
    audit('Mastodon: Rollen-Zuordnung', implode(' / ', $map), 'security', $u);
    return 'Rollen-Zuordnung gespeichert – der Abgleich übernimmt sie innerhalb einer Minute.';
}
/** Stufe eines Kontos: owner | admin | moderator | '' (nur aktive Konten MIT social.access, nie „unter 18“) */
function mstdn_level(array $u, ?int $ownerId): string {
    if (isset($u['active']) && !(int)$u['active']) return '';
    $perms = $u['permissions'] ?? wa_permissions($u);
    if (!in_array('social.access', $perms, true) || mstdn_age_status((int)$u['id']) === 'minor') return '';
    if ($ownerId !== null && (int)$u['id'] === $ownerId) return 'owner';
    if (!empty($u['role_is_system'])) return 'admin';
    return in_array('social.moderate', $perms, true) ? 'moderator' : '';
}
/** Soll-Stand für das Root-Script: {"v":1,"map":{…},"roles":{"<sub>":"<Mastodon-Rollenname>"}} – nur Konten mit einer Stufe */
function mstdn_roles_export(): array {
    mstdn_schema();
    $map = mstdn_role_map();
    try { $o = auth_account(); $ownerId = $o ? (int)$o['id'] : null; } catch (Throwable $e) { $ownerId = null; }
    $roles = [];
    foreach (site_db()->query('SELECT id FROM users WHERE active = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $u = user_load((int)$id);
        if (!$u) continue;
        $lv = mstdn_level($u, $ownerId);
        if ($lv !== '') $roles[(string)$u['id']] = $map[$lv];
    }
    return ['v' => 1, 'map' => $map, 'roles' => $roles];
}

// ---------------------------------------------------------------- Altersfrage + IP-Sperre
function mstdn_ip_days(): int { $d = (int)setting('mstdn_ip_days', (string)MSTDN_IP_DAYS_DEFAULT); return $d >= 1 && $d <= 3650 ? $d : MSTDN_IP_DAYS_DEFAULT; }
/** HMAC der IP (IPv6: nur die ersten 64 Bit) – die IP selbst wird nie gespeichert */
function mstdn_ip_hash(?string $ip = null): string {
    $ip = trim($ip ?? client_ip());
    $bin = @inet_pton($ip);
    if ($bin === false) return '';
    // IPv4 in IPv6-Schreibweise (::ffff:a.b.c.d, z. B. bei Dual-Stack-Sockets) wie IPv4 behandeln – sonst landen ALLE IPv4-Anschlüsse im
    // selben /64 (lauter Nullen) und ein einziges „Nein“ sperrte alle noch unbestätigten Konten.
    if (strlen($bin) === 16 && strncmp($bin, str_repeat("\0", 10) . "\xff\xff", 12) === 0) $bin = substr($bin, 12);
    if (strlen($bin) === 16) $bin = substr($bin, 0, 8);
    return hash_hmac('sha256', 'mstdn-ip-v1|' . bin2hex($bin), crypto_key('mstdn'));
}
function mstdn_age_status(int $uid): string {
    mstdn_schema();
    $st = site_db()->prepare('SELECT status FROM mstdn_age WHERE user_id = ?'); $st->execute([$uid]);
    $s = (string)$st->fetchColumn();
    return in_array($s, ['ok', 'minor'], true) ? $s : '';
}
function mstdn_ip_blocked(?string $ip = null): bool {
    mstdn_schema();
    $h = mstdn_ip_hash($ip);
    if ($h === '') return false;
    $st = site_db()->prepare('SELECT until_ts FROM mstdn_ipblock WHERE h = ?'); $st->execute([$h]);
    $u = $st->fetchColumn();
    return $u !== false && (int)$u > time();
}
/** ist das die Mastodon-App? (feste Dienst-App, Kennung aus der Einstellung) */
function mstdn_is_app(array $app): bool {
    foreach (['mastodon_oidc_client', 'ghostsozials_oidc_client'] as $k) { $c = setting($k, ''); if ($c !== '' && (string)($app['client_id'] ?? '') === $c) return true; }   // GhostSocials ersetzt Mastodon: gleiche Altersfrage
    return false;
}
/** ok = darf weiter · ask = Altersfrage zeigen · deny = kein Mastodon */
function mstdn_gate(array $u): string {
    $s = mstdn_age_status((int)$u['id']);
    if ($s === 'minor') return 'deny';
    if ($s === 'ok') return 'ok';
    return mstdn_ip_blocked() ? 'deny' : 'ask';
}
/** Antwort auf die Altersfrage → 'ok' | 'deny'. Eine einmal gesetzte Antwort „unter 18“ lässt sich hier nicht mehr ändern. */
function mstdn_age_answer(array $u, bool $adult): string {
    $uid = (int)$u['id'];
    $cur = mstdn_age_status($uid);
    if ($cur === 'minor') return 'deny';
    if ($cur === 'ok') return 'ok';
    if (mstdn_ip_blocked()) return 'deny';
    $db = site_db(); $now = time();
    $who = '@' . $u['username'];
    if ($adult) {
        // nur anlegen, nie überschreiben: kommt gleichzeitig (zweite Sitzung) ein „Nein“, gewinnt das „Nein“ (Primärschlüssel verhindert ein
        // zweites INSERT; ein „Nein“ ersetzt ein „Ja“ dagegen immer)
        try { $db->prepare('INSERT INTO mstdn_age (user_id, status, ts) VALUES (?, ?, ?)')->execute([$uid, 'ok', $now]); }
        catch (PDOException $e) { return mstdn_age_status($uid) === 'ok' ? 'ok' : 'deny'; }
        audit('Mastodon: Altersfrage bestätigt', $who . ' (ab 18, nur für Mastodon – kein Verified 18+)', 'info', $u);
        return 'ok';
    }
    $db->prepare('DELETE FROM mstdn_age WHERE user_id = ?')->execute([$uid]);
    $db->prepare('INSERT INTO mstdn_age (user_id, status, ts) VALUES (?, ?, ?)')->execute([$uid, 'minor', $now]);
    $h = mstdn_ip_hash();
    if ($h !== '') {
        $db->prepare('DELETE FROM mstdn_ipblock WHERE h = ?')->execute([$h]);
        $db->prepare('INSERT INTO mstdn_ipblock (h, until_ts, created) VALUES (?, ?, ?)')->execute([$h, $now + mstdn_ip_days() * 86400, $now]);
    }
    audit('Mastodon: Altersfrage – unter 18', $who . ' – kein Mastodon, IP-Sperre (nur als Hash) ' . mstdn_ip_days() . ' Tage', 'security', $u);
    return 'deny';
}
/** abgelaufene IP-Sperren löschen → Anzahl */
function mstdn_ip_purge(): int {
    mstdn_schema();
    $st = site_db()->prepare('DELETE FROM mstdn_ipblock WHERE until_ts <= ?'); $st->execute([time()]);
    return $st->rowCount();
}
/** Admin: „unter 18“-Markierung eines Kontos zurücksetzen (Konto wird wieder gefragt) */
function mstdn_age_reset(int $uid, array $admin): string {
    mstdn_schema();
    $u = user_load($uid);
    if (!$u) throw new InvalidArgumentException('Konto nicht gefunden.');
    $st = site_db()->prepare('DELETE FROM mstdn_age WHERE user_id = ?'); $st->execute([$uid]);
    audit('Mastodon: Altersmarkierung zurückgesetzt', '@' . $u['username'] . ($st->rowCount() ? '' : ' (hatte keine)'), 'security', $admin);
    return '@' . $u['username'] . ' wird bei der nächsten Mastodon-Anmeldung wieder nach dem Alter gefragt (eine IP-Sperre bleibt, bis sie abläuft oder entfernt wird).';
}
/** Admin: eine IP-Sperre (Hash-Anfang aus der Liste) oder alle ('') entfernen → Anzahl */
function mstdn_ip_remove(string $prefix, array $admin): int {
    mstdn_schema();
    $db = site_db();
    if ($prefix === '') { $n = (int)$db->query('SELECT COUNT(*) FROM mstdn_ipblock')->fetchColumn(); $db->exec('DELETE FROM mstdn_ipblock'); }
    else {
        if (!preg_match('/^[0-9a-f]{8,64}$/', $prefix)) throw new InvalidArgumentException('Ungültige Kennung.');
        $st = $db->prepare('SELECT h FROM mstdn_ipblock WHERE h LIKE ?'); $st->execute([$prefix . '%']);
        $hs = $st->fetchAll(PDO::FETCH_COLUMN);
        if (count($hs) !== 1) throw new InvalidArgumentException('Kennung nicht eindeutig oder nicht gefunden.');
        $db->prepare('DELETE FROM mstdn_ipblock WHERE h = ?')->execute([$hs[0]]); $n = 1;
    }
    audit('Mastodon: IP-Sperre entfernt', $prefix === '' ? 'alle (' . $n . ')' : 'eine (Kennung ' . $prefix . ')', 'security', $admin);
    return $n;
}
/** Zahlen + Liste für die Verwaltung (ohne IP-Adressen – nur Hash-Anfang und Ablauf) */
function mstdn_gate_overview(): array {
    mstdn_ip_purge();
    $db = site_db();
    $ips = [];
    foreach ($db->query('SELECT h, until_ts FROM mstdn_ipblock ORDER BY until_ts DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC) as $r) $ips[] = ['id' => substr($r['h'], 0, 12), 'until' => (int)$r['until_ts']];
    $minors = [];
    foreach ($db->query("SELECT a.user_id, a.ts, u.username FROM mstdn_age a LEFT JOIN users u ON u.id = a.user_id WHERE a.status = 'minor' ORDER BY a.ts DESC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC) as $r)
        $minors[] = ['id' => (int)$r['user_id'], 'name' => (string)($r['username'] ?? '?'), 'ts' => (int)$r['ts']];
    return ['ips' => $ips, 'minors' => $minors, 'adults' => (int)$db->query("SELECT COUNT(*) FROM mstdn_age WHERE status = 'ok'")->fetchColumn()];
}

// ---------------------------------------------------------------- Sperrliste (IFTAS)
function mstdn_iftas_on(): bool { return setting('mstdn_iftas_on', '1') !== '0'; }
function mstdn_iftas_url(): string {
    $u = trim(setting('mstdn_iftas_url', ''));
    return mstdn_iftas_url_ok($u) ? $u : MSTDN_IFTAS_URL;
}
function mstdn_iftas_url_ok(string $u): bool {
    $p = parse_url($u);
    return strlen($u) <= 300 && $p && strtolower((string)($p['scheme'] ?? '')) === 'https' && !empty($p['host']) && preg_match('/^[a-z0-9.-]+$/i', $p['host'])
        && !isset($p['user']) && !isset($p['pass']) && !isset($p['port']) && !isset($p['fragment']) && preg_match('/^[\x21-\x7e]+$/', $u);
}
/** Einstellungen aus dem Formular (RootAdmin) */
function mstdn_settings_save(array $in, array $u): string {
    $days = (int)($in['mstdn_ip_days'] ?? MSTDN_IP_DAYS_DEFAULT);
    if ($days < 1 || $days > 3650) throw new InvalidArgumentException('Dauer der IP-Sperre: 1 bis 3650 Tage.');
    $url = trim((string)($in['mstdn_iftas_url'] ?? ''));
    if ($url === '') $url = MSTDN_IFTAS_URL;
    if (!mstdn_iftas_url_ok($url)) throw new InvalidArgumentException('Quelle der Sperrliste: nur eine https-Adresse ohne Zugangsdaten und Port.');
    set_setting('mstdn_ip_days', (string)$days);
    set_setting('mstdn_iftas_on', !empty($in['mstdn_iftas_on']) ? '1' : '0');
    set_setting('mstdn_iftas_url', $url);
    if (!empty($in['mstdn_autoup_form'])) mstdn_autoup_set(!empty($in['mstdn_autoup_on']), $u);   // R8: Marke im Formular, damit andere Aufrufer den Schalter nie versehentlich ausschalten
    audit('Mastodon: Einstellungen', 'IP-Sperre ' . $days . ' Tage · Sperrliste ' . (!empty($in['mstdn_iftas_on']) ? 'an' : 'aus') . ' · Quelle ' . preg_replace('#^https://([^/]+).*#', '$1', $url), 'security', $u);
    return 'Mastodon-Einstellungen gespeichert.';
}
/** Konfiguration für das Root-Script */
function mstdn_iftas_config(): array { return ['on' => mstdn_iftas_on(), 'url' => mstdn_iftas_url()]; }

// ---------------------------------------------------------------- Automatische Updates des GhostNode-Forks (R8)
/** Schalter „Automatische Updates“ (Vorgabe an). Das Root-Script (cron 03:30, ghostnode mastodon autoupdate) fragt ihn vor jedem Lauf; aus = nichts wird ausgerollt. */
function mstdn_autoup_on(): bool { return setting('mstdn_autoup_on', '1') !== '0'; }
function mstdn_autoup_config(): array { return ['on' => mstdn_autoup_on()]; }
/** Ein-/Ausschalten – nur RootAdmin/Besitzerin ($u = Konto aus der Zentrale) oder das Root-Script selbst (MSTDN_ROOT, Befehl ghostnode mastodon autoupdate an|aus); jede Änderung im Protokoll */
function mstdn_autoup_set(bool $on, $u, string $via = 'Zentrale'): bool {
    if ($u !== MSTDN_ROOT && (!is_array($u) || !function_exists('roles_is_superuser') || !roles_is_superuser($u)))
        throw new InvalidArgumentException('Nur RootAdmins können die automatischen Updates ein- oder ausschalten.');
    $was = mstdn_autoup_on();
    set_setting('mstdn_autoup_on', $on ? '1' : '0');
    if ($was !== $on) audit('Mastodon: Automatische Updates', ($on ? 'an' : 'aus') . ' (' . $via . ')', 'security', $u);
    return $was !== $on;
}
/** Letzter Lauf aus dem Stand des Root-Scripts (status.json → mastodon): Kurzwerte → deutscher Text */
function mstdn_autoup_last_text(array $m): string {
    $names = ['ok' => 'aktualisiert', 'zurueckgerollt' => 'fehlgeschlagen, zurückgenommen', 'abgebrochen' => 'abgebrochen, nichts verändert', 'konflikt' => 'Konflikt – Lead muss nachziehen (alter Stand läuft)', 'kritisch' => 'EINGRIFF NÖTIG'];
    $r = (string)($m['autoup_last'] ?? '');
    if (!isset($names[$r])) return 'noch kein Update ausgeführt';
    $at = (int)($m['autoup_last_at'] ?? 0);
    return $names[$r] . ($at > 0 ? ' (' . date('d.m.Y H:i', $at) . ')' : '');
}

// ---------------------------------------------------------------- Protokoll vom Root-Script
/** {"events":[{"a":"roles|iftas|suspend|unsuspend","d":"Text"}]} → Audit-Log (nur kurze, harmlose Texte) */
function mstdn_log(array $r): int {
    $names = ['autoup' => 'Mastodon: Automatisches Update', 'roles' => 'Mastodon: Rollen-Abgleich', 'iftas' => 'Mastodon: Sperrliste (IFTAS)', 'suspend' => 'Mastodon: Konto gesperrt', 'unsuspend' => 'Mastodon: Konto freigegeben'];
    $n = 0;
    foreach (array_slice((array)($r['events'] ?? []), 0, 50) as $e) {
        if (!is_array($e) || !isset($names[$e['a'] ?? ''])) continue;
        $d = preg_replace('/[^\x20-\x7e\x{00c0}-\x{017f}]/u', '', (string)($e['d'] ?? ''));
        audit($names[$e['a']], mb_substr($d, 0, 300), 'security', MSTDN_ROOT);
        $n++;
    }
    return $n;
}
