<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests: „Konto löschen“ entfernt alle personenbezogenen Daten (inc/modules/konto_loeschen.php) – Art. 17 DSGVO.
 *  1. Wächter: jede Tabelle mit Konto-Spalte steht in KL_REGELN oder (begründet) in KL_BLEIBT; jede Tabelle im Quelltext wird dabei gesehen.
 *  2. Drei Löschwege (me_delete, Zentrale einzeln, Zentrale gebündelt), je MIT und OHNE VRChat-Verknüpfung (Kennung gn_<Nummer>): danach 0 Zeilen
 *     für das Konto (auch Chatraum-Nachrichten, Alben samt Dateien, Sprach-Tabellen), die Daten des anderen Kontos unverändert.
 *  3. Platzhalter, Club-Übergabe, Sanktionen, Protokolle (Audit-Kette), Dateien, Nachholen nach einem Fehler, Besitzerin.
 * Nur Attrappen: Wegwerf-Ordner bzw. -Datenbank, erfundene Konten und VRChat-IDs, kein Netz (außer eingebautem PHP-Server für admin.php).
 *   php tools/tests/konto_loeschen_test.php        (SQLite)      php tools/ci/my.php tools/tests/konto_loeschen_test.php   (MySQL/MariaDB)
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start();   // Sitzungen für die Zentrale müssen vor der ersten Ausgabe starten können
$root = dirname(__DIR__, 2);
$tmp = sys_get_temp_dir() . '/gnkl-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '127.0.0.' . random_int(2, 250);
require $root . '/inc/core/pages.php';
require_once $root . '/inc/core/security.php';
foreach (glob($root . '/inc/{core,modules}/*.php', GLOB_BRACE) as $f) {
    if (preg_match('/_view\.php$/', $f) || !preg_match('/^(function|const|require)/m', (string)file_get_contents($f)) || basename($f) === 'wiki_view.php') continue;
    require_once $f;
}
require_once $root . '/inc/modules/konto_loeschen.php';

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();

// ---------- alle Schemata anlegen ----------
foreach (array_keys(DB_MODULES) as $m) db_get($m);
foreach (get_defined_functions()['user'] as $fn) if (preg_match('/_schema$/', $fn) && !(new ReflectionFunction($fn))->getNumberOfRequiredParameters()) $fn();
plan_schema(nc_db()); webpush_db(); tx_db(); sb_db();
$schema = [];
foreach (array_keys(DB_MODULES) as $m) foreach (db_tables(db_get($m)) as $tb) $schema[$m . '.' . $tb] = db_columns(db_get($m), $tb);

// ---------- 1. Wächter ----------
const KONTO_SPALTE = '/^(user_id|uid|gn_uid|owner|owner_id|author|author_id|creator_id|created_by|updated_by|decided_by|handled_by|reviewed_by|resolver|resolved_by|by_uid|by_id|by_user|set_by|added_by|granted_by|ended_by|revoked_by|removed_by|lifted_name|created_name|mod_by|linked_by|connected_by|opened_by|optin_by|done_by|requester_id|submitted_by|reviewer_id|actor|actor_id|target|target_id|vrc_id|vrc_user|from_uid|to_uid|from_id|to_id|from_vrc|to_vrc|reporter|voter|sona_user|liker|peer|partner|assignee|a|b|a_id|b_id|konto_id|channel_id|sender_id|player_id|uname|mxid|email|username|user_name|display_name|link_uid|blocked|owner_ref|[a-z0-9_]+_(by|uid|user))$/';
$open = [];
foreach ($schema as $key => $cols) {
    if (isset(KL_BLEIBT[$key])) continue;
    $ruled = array_column(KL_REGELN[$key] ?? [], 1);
    foreach ($cols as $c) {
        if (!preg_match(KONTO_SPALTE, $c) || in_array($c, $ruled, true) || isset(KL_BLEIBT[$key . '.' . $c])) continue;
        if ($c === 'blocked' && $key !== 'vrchat.chat_blocks') continue;   // sonst ein Ja/Nein-Feld
        $open[] = $key . '.' . $c;
    }
}
t($open === [], 'Wächter: jede Konto-Spalte ist geregelt oder begründet ausgenommen' . ($open ? ' – offen: ' . implode(', ', $open) : ''));
$known = []; foreach (array_keys($schema) as $k) $known[substr($k, strpos($k, '.') + 1)] = true;
$unseen = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $file) {
    $rel = substr($file->getPathname(), strlen($root) + 1);
    if ($file->getExtension() !== 'php' || preg_match('#^(tools|data|\.claude|server)/#', $rel)) continue;
    preg_match_all('/CREATE TABLE (?:IF NOT EXISTS )?([a-z0-9_]+)\s*\(/', (string)file_get_contents($file->getPathname()), $mm);
    foreach ($mm[1] as $tb) if (!isset($known[$tb]) && $tb !== 'schema_versions') $unseen[$tb] = $rel;
}
t($unseen === [], 'Wächter: jede im Quelltext angelegte Tabelle wird geprüft' . ($unseen ? ' – nicht gesehen: ' . json_encode($unseen) : ''));
$stale = [];
foreach (array_merge(array_keys(KL_REGELN), array_keys(KL_BLEIBT)) as $k) { $p = explode('.', $k); if (!isset($schema[$p[0] . '.' . $p[1]])) $stale[] = $k; elseif (isset($p[2]) && !in_array($p[2], $schema[$p[0] . '.' . $p[1]], true)) $stale[] = $k; }
foreach (KL_REGELN as $k => $rules) foreach ($rules as $r) if (isset($schema[$k]) && !in_array($r[1], $schema[$k], true)) $stale[] = $k . '.' . $r[1];
t($stale === [], 'Regeln und Ausnahmen nennen nur vorhandene Tabellen/Spalten' . ($stale ? ': ' . implode(', ', $stale) : ''));

// persönliche Einstellungen: jeder Schlüssel „Vorsilbe + Konto-Nummer“ im Quelltext muss in KL_EINSTELLUNGEN stehen
$keys = [];
foreach (array_merge(glob($root . '/*.php'), glob($root . '/inc/*/*.php')) as $f)
    if (basename($f) !== 'konto_loeschen.php' && preg_match_all("/(?:setting|_key)\(['\"]?([a-z0-9_]+_u?)' \. (?:\(int\))?(?:\\\$uid|\\\$this->uid|\\\$u\['id'\]|\\\$id\b|\\\$me\['id'\]|current_user\(\)\['id'\])/", (string)file_get_contents($f), $mm)) foreach ($mm[1] as $k) $keys[$k] = basename($f);
if (preg_match("/return '(az18_)' \. \\\$uid/", (string)file_get_contents($root . '/inc/modules/auszeit18.php'), $mm)) $keys[$mm[1]] = 'auszeit18.php';
$offen = array_diff(array_keys($keys), KL_EINSTELLUNGEN, ['vrc_last_']);
t(count($keys) >= 15 && $offen === [], 'Wächter: jede Einstellung je Konto steht in KL_EINSTELLUNGEN (' . count($keys) . ' gefunden)' . ($offen ? ' – offen: ' . implode(', ', $offen) : ''));

// ---------- Konten ----------
$PW = 'Test-Passwort-123!';
$tag = bin2hex(random_bytes(3));
$owner = auth_create('chefin' . $tag, $PW, 1, 'Chefin');
$db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['KL' . $tag]); $role = (int)$db->lastInsertId();
$db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$role, 'community.use']);
$mk = function (string $k, bool $link = true) use ($PW, $tag, $role): array {
    $name = 'kl' . $k . $tag;
    $uid = auth_create($name, $PW, $role, 'Name ' . $k);
    $vid = 'usr_' . substr(md5($name), 0, 8) . '-1111-2222-3333-' . substr(md5($name), 8, 12);
    if ($link) vrc_save_account($uid, ['id' => $vid, 'displayName' => 'VR ' . $k], ['auth' => 'x']);
    else $vid = 'gn_' . $uid;
    site_db()->prepare('UPDATE users SET email = ?, email_verified = 1 WHERE id = ?')->execute([$name . '@example.org', $uid]);
    return ['uid' => $uid, 'name' => $name, 'vid' => $vid, 'email' => $name . '@example.org', 'anzeige' => 'Name ' . $k];
};

/** Eine Zeile mit Platzhalterwerten für alle Spalten einfügen */
function kl_seed(string $key, array $set): void {
    static $seq = 1000;
    [$m, $tb] = explode('.', $key);
    $d = db_get($m);
    if ($d->mysql) {
        $st = $d->rawPrepare('SELECT COLUMN_NAME AS name, DATA_TYPE AS type, CHARACTER_MAXIMUM_LENGTH AS len, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION');
        $st->execute([$d->prefix . $tb]); $cols = $st->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $info = $d->query('PRAGMA table_info(' . $tb . ')')->fetchAll();
        $single = count(array_filter($info, fn($r) => $r['pk'])) === 1;   // nur ein alleiniger INTEGER-Schlüssel zählt von selbst hoch
        $cols = array_map(fn($r) => ['name' => $r['name'], 'type' => strtolower($r['type']), 'len' => null, 'extra' => ($single && $r['pk'] && strtoupper($r['type']) === 'INTEGER') ? 'auto' : ''], $info);
    }
    $row = [];
    foreach ($cols as $c) {
        $name = $c['name']; $seq++;
        if (array_key_exists($name, $set)) { $row[$name] = $set[$name]; continue; }
        if (str_contains((string)$c['extra'], 'auto')) { if (preg_match(KONTO_SPALTE, $name)) $row[$name] = 500000 + $seq; continue; }   // nie die Nummer eines späteren Kontos
        // Konto-Spalten anderer Art auf 0 (1 wäre die Besitzerin)
        if (preg_match('/int|real|double|float|decimal/', (string)$c['type'])) $row[$name] = preg_match(KONTO_SPALTE, $name) && !preg_match('/^(a|b)$/', $name) ? 0 : (preg_match('/^(id|.*_id|job|list|chan)$/', $name) ? $seq : 1);
        elseif (preg_match('/date|time/', (string)$c['type'])) $row[$name] = '2026-01-01 00:00:00';
        else $row[$name] = substr('z' . $seq . 'zzzzzzzzzzzzzzzzzzzzz', 0, min(8, (int)($c['len'] ?: 8)));
    }
    $d->foreignKeys(false);
    $d->prepare('INSERT INTO ' . $tb . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
    $d->foreignKeys(true);
}
/** Chatraum-Nachrichten (offen + verschlüsselt), ein Album mit Bilddatei und die Sprach-Einträge – unter jeder Kennung der Person */
function kl_echt(array $p): array {
    $nc = nc_db(); al_db(); $files = [];
    foreach (array_unique([$p['vid'], 'gn_' . $p['uid']]) as $c) {
        foreach (['sfw', 'nsfw'] as $rating) $nc->prepare('INSERT INTO comm_posts (author, rating, text, created, room_id) VALUES (?, ?, ?, ?, 5)')->execute([$c, $rating, 'Raumnachricht ' . $p['name'], time()]);
        $nc->prepare("INSERT INTO comm_room_enc (room_id, author, device, mid, env, size, created, status) VALUES (5, ?, 'd', ?, 'geheim', 6, 1, 'visible')")->execute([$c, bin2hex(random_bytes(6))]);
        $nc->prepare("INSERT INTO album_albums (name, kind, owner, created, status) VALUES ('Album', 'friends', ?, 1, 'active')")->execute([$c]); $al = (int)$nc->lastInsertId();
        $nc->prepare("INSERT INTO album_photos (album_id, pid, kid, author, device, meta, size, created, status) VALUES (?, ?, 'k', ?, 'd', 'm', 1, 1, 'active')")->execute([$al, bin2hex(random_bytes(6)), $c]);
        $files[] = $f = al_file((int)$nc->lastInsertId()); file_put_contents($f, 'x');
    }
    $db = site_db(); $u = $p['uid'];
    $db->prepare('INSERT INTO voice_tokens (jti_hash, user_id, host, created, expires) VALUES (?, ?, \'h\', 1, 2)')->execute([bin2hex(random_bytes(8)), $u]);
    $db->prepare('INSERT INTO voice_audit (at, user_id, action, detail) VALUES (?, ?, \'beitritt\', ?)')->execute([time(), $u, $p['name']]);
    $db->prepare('INSERT INTO voice_vrcgroups (user_id, grp_id, name, updated) VALUES (?, ?, \'g\', 1)')->execute([$u, 'grp_' . bin2hex(random_bytes(4))]);
    $db->prepare('INSERT INTO voiceweb_tokens (jti_hash, user_id, channel_id, created, expires) VALUES (?, ?, 1, 1, 2)')->execute([bin2hex(random_bytes(8)), $u]);
    return $files;
}
function kl_value(string $kind, array $p) {
    return match ($kind) { 'u' => $p['uid'], 'c' => $p['vid'], 'n' => $p['name'], 'v' => 'u:' . $p['uid'], 'e' => $p['email'], 'w' => 'web:' . $p['anzeige'] };
}
/** Für jede Regel eine Zeile dieses Kontos anlegen */
function kl_fill(array $p): array {
    $bad = [];
    foreach (KL_REGELN as $key => $rules) foreach ($rules as $r) {
        [$kind, $col] = $r;
        // eigene Vorbereitung: Konto/Geräte stehen schon; Clubs, Beiträge und Räume prüft Abschnitt 3 mit echten Zusammenhängen
        if (in_array($key, ['vrchat.accounts', 'vrchat.clubs', 'site.cs_spaces', 'site.cs_posts', 'site.user_roles', 'site.gm_images'], true)) continue;
        $set = [$col => kl_value($kind, $p)];
        if ($key === 'vrchat.nexus_accounts') $set['banned'] = 0;
        if ($key === 'vrchat.club_members') $set['status'] = 'active';
        if ($key === 'site.pages') $set += ['kind' => 'file', 'access' => 'users'];
        try { kl_seed($key, $set); } catch (Throwable $e) { $bad[] = $key . '.' . $col . ': ' . $e->getMessage(); }
    }
    return $bad;
}
/** Alles, was noch nach diesem Konto aussieht: Regel-Treffer und Text-Suche über alle Tabellen (ohne die begründeten Ausnahmen) */
function kl_rest(array $p, array $schema): array {
    $left = [];
    foreach (KL_REGELN as $key => $rules) {
        [$m, $tb] = explode('.', $key);
        foreach ($rules as $r) {
            [$kind, $col] = $r;
            if (is_array($r[2]) && !array_key_exists($col, $r[2])) continue;   // die Kennung bleibt absichtlich, nur Namen werden geleert
            $st = db_get($m)->prepare('SELECT COUNT(*) FROM ' . $tb . ' WHERE ' . $col . ' = ?' . (isset($r[3]) ? ' AND ' . $r[3] : ''));
            $st->execute([kl_value($kind, $p)]); $c = (int)$st->fetchColumn(); $st->closeCursor();
            if ($c) $left[] = $key . '.' . $col . ' (' . $c . ')';
        }
    }
    foreach ($schema as $key => $cols) {
        if (isset(KL_BLEIBT[$key]) && !in_array($key, ['site.users', 'site.audit_log', 'site.event_log', 'site.admin_audit'], true)) continue;
        [$m, $tb] = explode('.', $key);
        foreach (db_get($m)->query('SELECT * FROM ' . $tb)->fetchAll(PDO::FETCH_ASSOC) as $row) foreach ($row as $c => $v) {
            if ($v === null || isset(KL_BLEIBT[$key . '.' . $c]) || ($key === 'site.settings' && $c === 'key' && str_starts_with((string)$v, 'vrc_last_'))) continue;
            if ((string)$v === 'gn_' . $p['uid']) { $left[] = $key . '.' . $c . ' = gn_<Konto>'; continue; }
            foreach (array_filter([$p['name'], str_starts_with($p['vid'], 'usr_') ? $p['vid'] : '', $p['email']]) as $needle) if (stripos((string)$v, $needle) !== false) { $left[] = $key . '.' . $c . ' = ' . mb_substr((string)$v, 0, 60); break; }
        }
    }
    return array_values(array_unique($left));
}
/** Stand aller Zeilen, die das Konto betreffen (zum Vergleich vorher/nachher) */
function kl_bild(array $p): array {
    $out = [];
    foreach (KL_REGELN as $key => $rules) {
        [$m, $tb] = explode('.', $key);
        foreach ($rules as $r) {
            $st = db_get($m)->prepare('SELECT * FROM ' . $tb . ' WHERE ' . $r[1] . ' = ?'); $st->execute([kl_value($r[0], $p)]);
            $rows = array_map(function ($x) { unset($x['last_seen'], $x['updated'], $x['v_yes'], $x['v_no'], $x['reports']); return json_encode($x); }, $st->fetchAll(PDO::FETCH_ASSOC)); sort($rows);
            $out[$key . '.' . $r[1]] = $rows;
        }
    }
    return $out;
}

// ---------- 2. Drei Löschwege ----------
$bleibt = $mk('b');
$bad = kl_fill($bleibt);
t($bad === [], 'Vorbereitung: jede Regel lässt sich befüllen' . ($bad ? ': ' . implode(' | ', array_slice($bad, 0, 8)) : ''));
foreach (KL_EINSTELLUNGEN as $pre) set_setting($pre . $bleibt['uid'], 'x');
$bleibtDateien = kl_echt($bleibt);
$before = kl_bild($bleibt);

// HTTP-Server für die Zentrale
$router = $tmp . '/router.php';
$cfg = db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '';
file_put_contents($router, "<?php define('DATA_DIR', " . var_export(DATA_DIR, true) . "); $cfg return false;");
file_put_contents($tmp . '/prepend.php', "<?php if (!defined('DATA_DIR')) define('DATA_DIR', " . var_export(DATA_DIR, true) . "); $cfg");
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);   // freier Port (ein Zufallsport kann belegt sein)
$srv = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . $tmp . '/prepend.php', '-S', '127.0.0.1:' . $port, '-t', $root], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
function http(int $port, string $path, ?array $post, string &$cookie): string {
    $ctx = stream_context_create(['http' => ['method' => $post === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 120,
        'header' => "Cookie: $cookie\r\n" . ($post === null ? '' : "Content-Type: application/x-www-form-urlencoded\r\nOrigin: http://127.0.0.1:$port\r\n"), 'content' => $post === null ? '' : http_build_query($post)]]);
    $body = (string)file_get_contents("http://127.0.0.1:$port$path", false, $ctx);
    $GLOBALS['kl_http'] = implode(' | ', preg_grep('/^(HTTP|Location)/i', $http_response_header ?? []));
    foreach ($http_response_header ?? [] as $h) if (preg_match('/^Set-Cookie:\s*([^=]+=[^;]*)/i', $h, $m)) { [$k] = explode('=', $m[1], 2); $cookie = preg_replace('/(^|; )' . preg_quote($k, '/') . '=[^;]*/', '', $cookie); $cookie = trim($cookie . '; ' . $m[1], '; '); }
    return $body;
}
// Zentrale nur mit 2FA-Anmeldung: Test-Faktor an der Test-Besitzerin
$db->prepare("UPDATE users SET totp_secret = 'JBSWY3DPEHPK3PXP' WHERE id = ?")->execute([$owner]);

$wege = [
    'Selbst-Löschung' => fn(array $p) => me_delete(user_load($p['uid']), $p['name'], $PW),
    'Zentrale einzeln' => null,
    'Zentrale gebündelt' => null,
];
foreach ([true, false] as $link) foreach (array_keys($wege) as $i => $art) {
    $p = $mk('w' . $i . ($link ? 'v' : 'o'), $link);
    $weg = $art . ($link ? ' · mit VRChat' : ' · ohne VRChat (gn_)');
    $dateien = kl_echt($p);
    kl_fill($p);
    foreach (KL_EINSTELLUNGEN as $pre) set_setting($pre . $p['uid'], 'x');
    set_setting('nx_priv_' . $p['vid'], 'x');
    audit('Test-Aktion', 'Konto @' . $p['name'] . ' · ' . $p['vid'], 'info', user_load($p['uid']));
    log_admin('system', 'Konto geprüft', ['actor' => $p['name'], 'actor_id' => $p['uid'], 'target' => '@' . $p['name'], 'detail' => $p['vid']]);
    log_admin('system', 'Zeile danach', ['actor' => 'System', 'target' => 'x']);
    if ($i === 0) $wege[$art]($p);
    else {
        auth_start_session(user_load($owner), false);
        $_SESSION['auth']['factors'] = ['totp']; $_SESSION['auth']['mfa_at'] = time(); unset($_SESSION['auth']['no2fa']);
        $cookie = session_name() . '=' . session_id(); $token = csrf_token(); session_write_close();
        $post = $i === 1 ? ['tab' => 'users', 'action' => 'user_delete', 'id' => $p['uid']] : ['tab' => 'users', 'action' => 'user_bulk', 'op' => 'delete', 'ids' => [$p['uid']]];
        $html = http($port, '/admin.php', $post + ['_csrf' => $token], $cookie);
        if (user_load($p['uid'])) echo '     Antwort: ' . $GLOBALS['kl_http'] . ' ' . mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('#<(style|script)\b.*?</\1>#s', '', $html)))), 0, 600) . "\n     " . mb_substr((string)@file_get_contents($tmp . '/srv.log'), -600) . "\n";
    }
    $c = &setting_cache(); $c = null; unset($c);
    t(!user_load($p['uid']), "$weg: Konto ist weg");
    $left = kl_rest($p, $schema);
    t($left === [], "$weg: 0 Zeilen für das Konto" . ($left ? ': ' . implode(' | ', array_slice($left, 0, 12)) : ''));
    t(array_filter($dateien, 'is_file') === [], "$weg: Album-Bilddateien gelöscht");
    t(count(array_filter($bleibtDateien, 'is_file')) === count($bleibtDateien), "$weg: Album-Dateien des anderen Kontos bleiben");
    $keys = [];
    foreach (array_merge(KL_EINSTELLUNGEN, ['konto_loeschung_']) as $pre) { $q = $db->prepare('SELECT COUNT(*) FROM settings WHERE key = ?'); $q->execute([$pre . $p['uid']]); if ($q->fetchColumn()) $keys[] = $pre; $q->closeCursor(); }
    t($keys === [], "$weg: persönliche Einstellungen und Auftrag weg" . ($keys ? ': ' . implode(', ', $keys) : ''));
    $v = log_audit_verify();
    t($v['ok'], "$weg: Kette des Audit-Logs gültig" . ($v['ok'] ? '' : ' (Zeile ' . $v['bad'] . ')'));
    $st = $db->prepare('SELECT COUNT(*) FROM admin_audit WHERE actor = ?'); $st->execute([kl_pseudonym($p['uid'])]);
    $cnt = (int)$st->fetchColumn(); $st->closeCursor();
    t($cnt >= 1, "$weg: Audit-Eintrag bleibt als " . kl_pseudonym($p['uid']));
    $after = kl_bild($bleibt);
    $diff = array_keys(array_filter($before, fn($rows, $k) => $after[$k] !== $rows && !preg_match('/^site\.(user_sessions|settings)/', $k), ARRAY_FILTER_USE_BOTH));
    t($diff === [], "$weg: Daten des anderen Kontos unverändert" . ($diff ? ': ' . implode(', ', $diff) : ''));
    foreach (array_slice($diff, 0, 2) as $k) echo '     ' . $k . ' vorher ' . mb_substr(implode(' ', $before[$k]), 0, 200) . "\n     nachher " . mb_substr(implode(' ', $after[$k]), 0, 200) . "\n";
}
proc_terminate($srv);

// ---------- 3. Zusammenhänge ----------
$a = $mk('x'); $o = $mk('y'); $m = $mk('m'); $nc = nc_db(); cl_db();
$A = $a['vid']; $O = $o['vid']; $M = $m['vid'];
// Beiträge: eigener Beitrag mit fremder Antwort → Platzhalter; ohne Antwort → weg
$post = function (string $author, int $parent, string $text) use ($nc): int { $nc->prepare('INSERT INTO comm_posts (author, text, parent, created) VALUES (?, ?, ?, ?)')->execute([$author, $text, $parent, time()]); return (int)$nc->lastInsertId(); };
$p1 = $post($A, 0, 'geheim eins'); $r1 = $post($A, $p1, 'eigene Antwort'); $r2 = $post($O, $r1, 'fremde Antwort'); $p2 = $post($A, 0, 'allein'); $r3 = $post($A, $p2, 'auch allein');
$row = function (int $id) use ($nc) { $st = $nc->prepare('SELECT * FROM comm_posts WHERE id = ?'); $st->execute([$id]); return $st->fetch(PDO::FETCH_ASSOC) ?: null; };
$q1 = $post($A, 0, 'oben mit Antwort'); $q2 = $post($O, $q1, 'noch eine fremde Antwort'); $q3 = $post($A, 0, 'verborgen'); $post($O, $q3, 'Antwort darunter');
$nc->prepare("UPDATE comm_posts SET status = 'hidden' WHERE id = ?")->execute([$q3]);
file_put_contents(nc_dir() . '/' . str_repeat('a', 24) . '.bin', 'x');
// Chat: Gerät der Person ohne gn_uid (alte App), Dateianhang samt Datei; Gegenstück der anderen Person
@mkdir(DATA_DIR . '/chatblobs', 0700, true);
foreach ([[$A, 'd1' . $tag, str_repeat('b', 32)], [$O, 'd2' . $tag, str_repeat('c', 32)]] as [$v, $dv, $bl]) {
    $nc->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_id, spk_pub, spk_sig, created, last_seen, gn_uid) VALUES (?, ?, 'a', 'b', 1, 'c', 'd', 1, 1, 0)")->execute([$dv, $v]);
    $nc->prepare("INSERT INTO chat_opks (device_id, opk_id, pub) VALUES (?, 1, 'p')")->execute([$dv]);
    $nc->prepare("INSERT INTO chat_blobs (id, owner, allow, size, created) VALUES (?, ?, '', 1, 1)")->execute([$bl, $v]);
    file_put_contents(DATA_DIR . '/chatblobs/' . $bl . '.bin', 'x');
}
// Community-Räume: Nachfolge nach Rang bzw. Dauer; ohne weitere Mitglieder wird gelöscht
cs_db();
$raum = function (string $slug, array $m) use ($db, $a): int {
    $db->prepare("INSERT INTO cs_spaces (slug, name, owner_id, status, created, updated) VALUES (?, ?, ?, 'active', 1, 1)")->execute([$slug, $slug, $a['uid']]); $id = (int)$db->lastInsertId();
    foreach (array_merge([[$a['uid'], 'owner', 1]], $m) as [$u, $r, $j]) $db->prepare("INSERT INTO cs_members (space_id, user_id, role, status, joined) VALUES (?, ?, ?, 'active', ?)")->execute([$id, $u, $r, $j]);
    return $id;
};
$z = $mk('z'); $db->prepare('UPDATE users SET active = 0 WHERE id = ?')->execute([$z['uid']]);
$s1 = $raum('r1' . $tag, [[$o['uid'], 'member', 5], [$m['uid'], 'mod', 9]]); $s2 = $raum('r2' . $tag, [[$m['uid'], 'member', 7], [$o['uid'], 'member', 6], [$z['uid'], 'admin', 2]]);
$s3 = $raum('r3' . $tag, []); $s4 = $raum('r4' . $tag, [[$z['uid'], 'member', 2]]);
$nc->prepare('INSERT INTO comm_media (id, owner, mime, size, created) VALUES (?, ?, ?, 1, 1)')->execute([str_repeat('a', 24), $A, 'image/png']);
// Clubs: einer mit Mitgliedern, einer allein
$club = function (string $slug, string $owner) use ($nc): int {
    $nc->prepare('INSERT INTO clubs (slug, name, owner, created) VALUES (?, ?, ?, 1)')->execute([$slug, $slug, $owner]); $id = (int)$nc->lastInsertId();
    $nc->prepare("INSERT INTO club_members (club_id, vrc_id, role, status, joined) VALUES (?, ?, 'owner', 'active', 1)")->execute([$id, $owner]);
    return $id;
};
$c1 = $club('mit' . $tag, $A); $c2 = $club('solo' . $tag, $A);
$nc->prepare("INSERT INTO club_members (club_id, vrc_id, role, status, joined) VALUES (?, ?, 'member', 'active', 2)")->execute([$c1, $O]);
$nc->prepare("INSERT INTO club_members (club_id, vrc_id, role, status, joined) VALUES (?, ?, 'mod', 'active', 9)")->execute([$c1, $M]);
$nc->prepare('INSERT INTO club_posts (club_id, author, text, created) VALUES (?, ?, ?, 1)')->execute([$c2, $O, 'x']);
foreach ([$c1, $c2] as $c) {   // Sprachräume des Clubs
    $nc->prepare('INSERT INTO club_voice (club_id, enabled) VALUES (?, 1)')->execute([$c]);
    $nc->prepare("INSERT INTO club_voice_rooms (club_id, name, created_by) VALUES (?, 'Ecke', ?)")->execute([$c, $M]);
}
// Community-Raum: eigener Beitrag mit fremdem Kommentar
cs_db();
$db->prepare("INSERT INTO cs_posts (space_id, user_id, parent_id, body, state, created, updated) VALUES (1, ?, 0, 'Raumtext', 'visible', 1, 1)")->execute([$a['uid']]); $sp = (int)$db->lastInsertId();
$db->prepare("INSERT INTO cs_posts (space_id, user_id, parent_id, body, state, created, updated) VALUES (1, ?, ?, 'bleibt', 'visible', 1, 1)")->execute([$o['uid'], $sp]); $sk = (int)$db->lastInsertId();
// Sanktion: bleibt samt Zuordnung
$nc->prepare('INSERT INTO comm_sanctions (vrc_id, banned, note, at) VALUES (?, 1, ?, 1)')->execute([$A, 'Test']);
me_delete(user_load($a['uid']), $a['name'], $PW);
t($row($p1) && $row($p1)['author'] === '' && $row($p1)['text'] === '' && $row($p1)['status'] === 'deleted' && $row($r1) && $row($r1)['author'] === '', 'Beiträge mit fremden Antworten: leere Platzhalter ohne Personenbezug');
t($row($r2) && $row($r2)['text'] === 'fremde Antwort', 'fremde Antwort bleibt erhalten');
t($row($p2) === null && $row($r3) === null, 'eigene Beiträge ohne fremde Antworten sind gelöscht');
t(!is_file(nc_dir() . '/' . str_repeat('a', 24) . '.bin'), 'eigene Bilddatei gelöscht');
$st = $nc->prepare('SELECT owner FROM clubs WHERE id = ?'); $st->execute([$c1]); $neu = (string)$st->fetchColumn(); $st->closeCursor();
t($neu === $M, 'Club geht an das ranghöchste Mitglied (Moderation vor längerem Mitglied)');
$st = $nc->prepare('SELECT (SELECT COUNT(*) FROM clubs WHERE id = ?) + (SELECT COUNT(*) FROM club_posts WHERE club_id = ?) + (SELECT COUNT(*) FROM club_members WHERE club_id = ?)'); $st->execute([$c2, $c2, $c2]);
t((int)$st->fetchColumn() === 0, 'Club ohne weitere Mitglieder ist samt Inhalt gelöscht');
$vr = function (int $c) use ($nc): int { $st = $nc->prepare('SELECT (SELECT COUNT(*) FROM club_voice WHERE club_id = ?) + (SELECT COUNT(*) FROM club_voice_rooms WHERE club_id = ?)'); $st->execute([$c, $c]); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n; };
t($vr($c2) === 0 && $vr($c1) === 2, 'mit dem Club verschwinden seine Sprachräume; beim weitergegebenen Club bleiben sie');
$st = $db->prepare('SELECT * FROM cs_posts WHERE id = ?'); $st->execute([$sp]); $s = $st->fetch(PDO::FETCH_ASSOC);
$st->execute([$sk]); $k = $st->fetch(PDO::FETCH_ASSOC);
$L = fn(array $p) => ['vrc_id' => $p['vid'], 'uid' => $p['vid'], '_mod' => false, '_nsfw' => false];
$nc->exec("DELETE FROM comm_rooms WHERE slug LIKE 'z%' AND archived = 1");   // Füllzeilen aus Abschnitt 2
$th = nc_thread($L($o), $r1); $feed = array_column(nc_feed($L($o), 'sfw'), null, 'id');
t(count($th['replies']) === 1 && $th['replies'][0]['text'] === 'fremde Antwort' && $th['post']['text'] === 'Beitrag gelöscht' && $th['post']['author'] === '' && $th['post']['name'] === 'Gelöschtes Konto', 'Verlauf unter dem Platzhalter ist lesbar: „Beitrag gelöscht“ ohne Personenbezug, Antwort anderer da');
$thrown = 0; foreach ([fn() => nc_create($L($o), ['text' => 'x', 'parent' => $r1]), fn() => nc_react($L($o), $r1, NC_REACTIONS[0])] as $fn) { try { $fn(); } catch (NcError $e) { $thrown++; } }
t($thrown === 2, 'Platzhalter: weder Antworten noch Reaktionen möglich');
t(isset($feed[$q1]) && $feed[$q1]['replies'] === 1 && !isset($feed[$p2]) && !isset($feed[$q3]), 'Feed: Platzhalter nur, wenn sichtbare Antworten anderer darunter hängen; von der Moderation Verborgenes bleibt verborgen');
t($row($q3) && $row($q3)['status'] === 'hidden' && $row($q3)['author'] === '' && $row($q3)['text'] === '', 'verborgener Beitrag mit Antwort: leer, ohne Autor, weiter verborgen');
$own = function (int $id) use ($db) { $q = $db->prepare('SELECT owner_id FROM cs_spaces WHERE id = ?'); $q->execute([$id]); $r = $q->fetchColumn(); $q->closeCursor(); return $r === false ? null : (int)$r; };
t($own($s1) === $m['uid'] && $own($s2) === $o['uid'] && $own($s4) === $z['uid'] && $own($s3) === null, 'Community-Räume: Moderation vor Mitglied, sonst am längsten dabei, abgeschaltete Konten zuletzt; nur der leere Raum ist weg');
$cnt = function (string $t, string $c, $v) use ($nc) { $q = $nc->prepare('SELECT COUNT(*) FROM ' . $t . ' WHERE ' . $c . ' = ?'); $q->execute([$v]); $n = (int)$q->fetchColumn(); $q->closeCursor(); return $n; };
t($cnt('chat_devices', 'device_id', 'd1' . $tag) + $cnt('chat_opks', 'device_id', 'd1' . $tag) + $cnt('chat_blobs', 'owner', $A) === 0 && !is_file(DATA_DIR . '/chatblobs/' . str_repeat('b', 32) . '.bin'), 'Chat: Gerät ohne gn_uid samt Schlüsseln, Anhang samt Datei gelöscht');
t($cnt('chat_devices', 'device_id', 'd2' . $tag) === 1 && $cnt('chat_opks', 'device_id', 'd2' . $tag) === 1 && is_file(DATA_DIR . '/chatblobs/' . str_repeat('c', 32) . '.bin'), 'Chat: Gerät und Anhang der anderen Person bleiben');
t($s && (int)$s['user_id'] === 0 && $s['body'] === '' && $k && $k['body'] === 'bleibt', 'Community-Raum: Platzhalter, fremder Kommentar bleibt');
$st = $nc->prepare('SELECT COUNT(*) FROM comm_sanctions WHERE vrc_id = ? AND banned = 1'); $st->execute([$A]);
t((int)$st->fetchColumn() === 1 && in_array('gn_' . $a['uid'], nc_person_ids($A), true), 'Sanktion und Zuordnung bleiben wirksam');

// ---------- 4. Nie zu viel ----------
// fremde VRChat-ID: ein anderes Konto hatte sie zuletzt verbunden (nur noch vrc_last_) bzw. nutzt sie über ein Chat-Gerät → ihre Daten bleiben
$g = $mk('g'); $h = $mk('h', false); $k2 = $mk('k'); $j = $mk('j', false);
set_setting('vrc_last_' . $h['uid'], $g['vid']);
$nc->prepare("INSERT INTO comm_profiles (vrc_id, bio, updated) VALUES (?, 'bleibt', 1)")->execute([$g['vid']]);
konto_loeschen(user_load($g['uid']));
t($cnt('comm_profiles', 'vrc_id', $g['vid']) === 1, 'VRChat-ID, die zuletzt auch an einem anderen Konto hing: deren Community-Daten bleiben');
$nc->prepare("INSERT INTO comm_profiles (vrc_id, bio, updated) VALUES (?, 'bleibt', 1)")->execute([$k2['vid']]);
$nc->prepare("INSERT INTO chat_devices (device_id, vrc_id, ik_dh, ik_sig, spk_id, spk_pub, spk_sig, created, last_seen, gn_uid) VALUES (?, ?, 'a', 'b', 1, 'c', 'd', 1, 1, ?)")->execute(['d3' . $tag, $k2['vid'], $j['uid']]);
konto_loeschen(user_load($k2['uid']));
t($cnt('comm_profiles', 'vrc_id', $k2['vid']) === 1 && $cnt('chat_devices', 'device_id', 'd3' . $tag) === 1, 'VRChat-ID mit Chat-Gerät eines anderen Kontos: Daten bleiben');
// leere/ungültige Kennungen
set_setting('vrc_last_' . $j['uid'], '0'); $nc->prepare('INSERT INTO gid_merges (user_id, gn_id, vrc_id, at, snapshot) VALUES (?, ?, ?, 1, ?)')->execute([$j['uid'], 'gn_' . $j['uid'], '', '{}']);
t(kl_vids($j['uid']) === [], 'leere oder ungültige VRChat-Kennungen zählen nie');
// Bild der Startseite, das ein gelöschtes Team-Konto hochgeladen hat, bleibt; ein nirgends verwendetes verschwindet
$bi = $mk('bi', false); require_once $root . '/inc/modules/landing.php'; $img = ['e' . bin2hex(random_bytes(12)), 'f' . bin2hex(random_bytes(12))];
foreach ($img as $i) { $db->prepare('INSERT INTO gm_images (id, user_id, created) VALUES (?, ?, 1)')->execute([$i, $bi['uid']]); file_put_contents(gm_img_dir() . '/' . $i, 'x'); }
set_setting(landing_shot_key('social'), $img[0]);
konto_loeschen(user_load($bi['uid']));
t(is_file(gm_img_dir() . '/' . $img[0]) && !is_file(gm_img_dir() . '/' . $img[1]), 'Startseiten-Bild eines gelöschten Team-Kontos bleibt, unbenutztes Bild ist weg');
// unbestätigte E-Mail-Adresse einer anderen Person: deren Newsletter-Eintrag bleibt
news_db(); $db->prepare("INSERT INTO news_subs (email, status, salt, created) VALUES (?, 'active', 's', 1)")->execute(['opfer' . $tag . '@example.org']);
$db->prepare('UPDATE users SET email = ?, email_verified = 0 WHERE id = ?')->execute(['opfer' . $tag . '@example.org', $j['uid']]);

// Protokolle: ähnlich beginnende Namen und Nummern, alte Einträge, Allerweltswort als Name
$kurz = 'Än' . $tag; $q = $db->prepare('UPDATE users SET username = ?, created_at = ? WHERE id = ?'); $q->execute([$kurz, date('Y-m-d H:i:s', time() - 5 * 86400), $j['uid']]);
$ev = function (string $action, string $detail, int $ts) use ($db): int { $db->prepare("INSERT INTO event_log (ts, area, action, detail) VALUES (?, 'system', ?, ?)")->execute([$ts, $action, $detail]); return (int)$db->lastInsertId(); };
$e1 = $ev('x', $kurz . ' und ' . $kurz . '.muster, ' . $kurz . '-2, @' . $kurz . ' gn_' . $j['uid'] . ' gn_' . $j['uid'] . '7', time());
$e2 = $ev('x', 'alt: ' . mb_strtoupper($kurz) . '9 ' . 'vor dem Konto', time() - 20 * 86400);
$db->prepare("INSERT INTO audit_log (user_id, username, action, detail, ip, agent) VALUES (?, ?, 'x', 'y', '203.0.113.9', 'Browser/1')")->execute([$j['uid'], $kurz]); $al = (int)$db->lastInsertId();
log_admin('system', 'Probe', ['actor' => $kurz, 'actor_id' => $j['uid'], 'target' => '@' . $kurz, 'detail' => 'x']); log_admin('system', 'Probe danach', ['actor' => 'System']);
$kette = $db->query('SELECT id, prev_hash, row_hash FROM admin_audit ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$jp = kl_pseudonym($j['uid']);
konto_loeschen(user_load($j['uid']));
$txt = function (string $t, int $id) use ($db): array { $q = $db->prepare('SELECT * FROM ' . $t . ' WHERE id = ?'); $q->execute([$id]); return $q->fetch(PDO::FETCH_ASSOC) ?: []; };
t($txt('event_log', $e1)['detail'] === $jp . ' und ' . $kurz . '.muster, ' . $kurz . '-2, @' . $jp . ' ' . $jp . ' gn_' . $j['uid'] . '7', 'Protokoll: genau der Name und die Nummer, nie ähnliche (…muster, …-2, gn_…7), auch mit Umlaut');
t(str_contains($txt('event_log', $e2)['detail'], 'vor dem Konto') && $txt('audit_log', $al)['ip'] === '' && $txt('audit_log', $al)['agent'] === '' && $txt('audit_log', $al)['username'] === $jp, 'audit_log: IP und Browser-Kennung geleert, Name pseudonym');
t((int)$db->query("SELECT COUNT(*) FROM news_subs WHERE email = 'opfer" . $tag . "@example.org'")->fetchColumn() === 1, 'unbestätigte E-Mail-Adresse: Newsletter-Eintrag einer anderen Person bleibt');
$nach = array_slice($db->query('SELECT id, prev_hash, row_hash FROM admin_audit ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 0, count($kette));
$v = log_audit_verify();
t($nach === $kette && $v['ok'] && $v['red'] > 0, 'Audit-Kette: alle ursprünglichen Prüfsummen unverändert, Pseudonymisierung belegt (' . $v['red'] . ' Zeilen)');
$w = $mk('wort', false); $wort = 'Gesperrt' . $tag; $db->prepare('UPDATE users SET username = ? WHERE id = ?')->execute([$wort, $w['uid']]);
$e3 = $ev($wort, 'Rolle · ' . $wort, time() - 20 * 86400); $e4 = $ev($wort, 'Rolle · ' . $wort . ' · @' . $wort, time());
konto_loeschen(user_load($w['uid']));
t($txt('event_log', $e3)['detail'] === 'Rolle · ' . $wort && $txt('event_log', $e4)['action'] === $wort && $txt('event_log', $e4)['detail'] === 'Rolle · ' . $wort . ' · @' . kl_pseudonym($w['uid']), 'Name, der schon vor dem Konto als Wort vorkam: nur eindeutige Schreibweisen (@…), alte Einträge und Aktionstexte unverändert');
// Manipulation bleibt erkennbar – auch an pseudonymisierten Zeilen und an den Nachweisen
$rid = (int)$db->query('SELECT MAX(audit_id) FROM admin_audit_red')->fetchColumn(); $alt = $txt('admin_audit', $rid);
$db->prepare('UPDATE admin_audit SET detail = ? WHERE id = ?')->execute(['gefälscht', $rid]); $x1 = log_audit_verify();
$fake = log_audit_hash((string)$alt['prev_hash'], log_audit_fields(['detail' => 'gefälscht'] + $alt));
$hold = $db->query('SELECT id, hash FROM admin_audit_red WHERE audit_id = ' . $rid . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$db->prepare('UPDATE admin_audit_red SET hash = ? WHERE id = ?')->execute([$fake, $hold['id']]); $x2 = log_audit_verify();
$db->prepare('UPDATE admin_audit_red SET hash = ? WHERE id = ?')->execute([$hold['hash'], $hold['id']]); $db->prepare('UPDATE admin_audit SET detail = ? WHERE id = ?')->execute([$alt['detail'], $rid]);
t(!$x1['ok'] && $x1['bad'] === $rid && !$x2['ok'] && log_audit_verify()['ok'], 'Audit-Kette: gefälschte Zeile fällt auf, auch mit gefälschtem Nachweis');

// ---------- Nachholen nach Fehler ----------
// Abbruch mitten drin: ein frischer Lauf wird nicht doppelt gestartet, ein alter übernommen; anderes Konto unter der Nummer wird nie angefasst
$ab = $mk('ab'); $abu = user_load($ab['uid']);
$auftrag = ['uid' => $ab['uid'], 'name' => $ab['name'], 'namen' => [$ab['name']], 'email' => '', 'seit' => $abu['created_at'], 'vids' => [$ab['vid']], 'pub' => '', 'offen' => [], 'versuche' => 0, 'zeit' => time()];
kl_merken($auftrag);
t(kl_nachholen() === 0 && konto_loeschen($abu) === ['läuft schon'] && user_load($ab['uid']) !== null, 'laufende Löschung wird weder von der Aufgabe noch von einem zweiten Klick doppelt gestartet');
kl_merken(['seit' => '2001-01-01 00:00:00', 'zeit' => 1] + $auftrag);
t(kl_nachholen() === 0 && user_load($ab['uid']) !== null && (int)user_load($ab['uid'])['active'] === 1, 'Nummer gehört inzwischen einem anderen Konto: nichts wird angefasst');
kl_merken(['zeit' => time() - 3600] + $auftrag); $nc->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$ab['uid']]);   // Quelle der VRChat-ID schon weg
$nc->prepare("INSERT INTO comm_profiles (vrc_id, bio, updated) VALUES (?, 'weg', 1)")->execute([$ab['vid']]);
t(kl_nachholen() === 1 && !user_load($ab['uid']) && $cnt('comm_profiles', 'vrc_id', $ab['vid']) === 0 && kl_auftrag($ab['uid']) === null, 'abgebrochener Lauf wird vollständig übernommen, auch mit den vorgemerkten Kennungen');
// scheitert der Schritt mit den Dateien, bleiben seine Tabellen (Wegweiser) bis zum Nachholen stehen
$aw = $mk('aw'); idc_db(); kl_seed('site.idcheck_requests', ['user_id' => $aw['uid'], 'vrc_id' => $aw['vid']]);
$job = ['uid' => $aw['uid'], 'name' => $aw['name'], 'email' => '', 'cids' => ['gn_' . $aw['uid']], 'schonen' => ['site.idcheck_']];
$thrown = false; try { kl_tabellen('site', $job); } catch (RuntimeException $e) { $thrown = str_contains($e->getMessage(), 'zurückgestellt'); }
$q = $db->prepare('SELECT COUNT(*) FROM idcheck_requests WHERE user_id = ?'); $q->execute([$aw['uid']]); $n1 = (int)$q->fetchColumn(); $q->closeCursor();
t($thrown && $n1 === 1 && konto_loeschen(user_load($aw['uid'])) === [], 'Tabellen eines gescheiterten Datei-Schritts werden zurückgestellt, nicht geleert');
$f = $mk('f');
$db->prepare('INSERT INTO api_keys (user_id, name, prefix, key_hash, scopes, created) VALUES (?, ?, ?, ?, ?, 1)')->execute([$f['uid'], 'k', 'p', 'h' . $tag, '']);
$db->rawExec(db_is_mysql() ? "CREATE TRIGGER kl_stopp BEFORE DELETE ON api_keys FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Teststopp'"
    : "CREATE TRIGGER kl_stopp BEFORE DELETE ON api_keys BEGIN SELECT RAISE(ABORT, 'Teststopp'); END");
$res = konto_loeschen(user_load($f['uid']));
t(in_array('tabellen.site', $res, true) && setting('konto_loeschung_' . $f['uid']) !== '' && !user_load($f['uid']), 'Fehler in einem Schritt: gemeldet, Auftrag vorgemerkt, Konto trotzdem weg (' . implode(', ', $res) . ')');
$st = $db->prepare("SELECT COUNT(*) FROM event_log WHERE action = 'Kontolöschung unvollständig' AND target = ?"); $st->execute([kl_pseudonym($f['uid'])]);
t((int)$st->fetchColumn() === 1, 'Fehler steht im Ereignis-Log'); $st->closeCursor();
t(kl_nachholen() === 0 && setting('konto_loeschung_' . $f['uid']) !== '', 'solange der Fehler besteht, bleibt der Auftrag');
$db->rawExec('DROP TRIGGER kl_stopp');
t(kl_nachholen() === 1 && setting('konto_loeschung_' . $f['uid']) === '' && kl_rest($f, $schema) === [], 'Aufgabe holt die Löschung vollständig nach');
t(str_contains((string)file_get_contents($root . '/inc/core/tasks.php'), 'kl_nachholen()'), 'Aufgabe „cleanup“ ruft das Nachholen auf');

// ---------- Besitzerin ----------
$thrown = false; try { konto_loeschen(user_load($owner)); } catch (RuntimeException $e) { $thrown = true; }
$thrown2 = false; try { me_delete(user_load($owner), 'chefin' . $tag, $PW); } catch (RuntimeException $e) { $thrown2 = true; }
$v3 = $mk('v3'); $thrown3 = false; try { me_delete(user_load($v3['uid']) + ['preview' => ['role' => 'x']], $v3['name'], $PW); } catch (RuntimeException $e) { $thrown3 = true; }
t($thrown3 && user_load($v3['uid']) !== null, '„Ansicht als Rolle“ löscht kein Konto');
t($thrown && $thrown2 && user_load($owner) !== null, 'Besitzerin ist auf keinem Weg löschbar');

echo "\n$n Prüfungen, $fails fehlgeschlagen ($engine)\n";
exit($fails ? 1 : 0);
