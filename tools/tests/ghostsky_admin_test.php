<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Tests für Zentrale → „GhostSky“ (inc/admin/ghostsky_tab.php, Auftrag „ghostsky“, Agent-Block gn-ghostsky-agent, tools/ghostsky.php).
 * Nur Attrappen: Agent-Ordner, Status und RootAdmin-Liste in einem Wegwerf-Ordner, nur example-Domains – kein Server, kein PDS, keine Mail.
 * Prüft: feste Liste (PHP = Agent), ungültige Werte, Rechte (Gast, Mitglied, Admin, Vorschau, RootAdmin, Besitzerin), CSRF, Abholschein für die
 * E-Mail-Adresse, nie Passwort/Adresse in Auftrag, Audit, Ergebnis oder HTML, Darstellung.
 *   php tools/tests/ghostsky_admin_test.php            (SQLite in einem Wegwerf-Ordner)
 *   php tools/ci/my.php tools/tests/ghostsky_admin_test.php   (Test-MySQL/MariaDB)
 * NIE gegen die echte Datenbank laufen lassen.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_2fa.php';
$tmp = sys_get_temp_dir() . '/gnsky-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true); mkdir($tmp . '/agent/requests', 0770, true); mkdir($tmp . '/agent/results', 0770, true);
define('DATA_DIR', $tmp . '/data');
define('SV_DIR', $tmp . '/agent');
define('SV_SUPERUSERS_FILE', $tmp . '/superusers');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$root = realpath(__DIR__ . '/../..');
require $root . '/inc/core/pages.php';
require $root . '/inc/admin/server_tab.php';
require_once $root . '/inc/admin/nav.php';
session_save_path($tmp); ini_set('session.use_cookies', '0'); ini_set('session.cache_limiter', ''); session_start();

$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
function throws(callable $f, string $rx = ''): bool { try { $f(); } catch (Throwable $e) { return $rx === '' || (bool)preg_match($rx, $e->getMessage()); } return false; }
$engine = db_is_mysql() ? 'MySQL' : 'SQLite';
echo "Datenbank: $engine\n";
$db = site_db();
foreach (['server_stepup' => '0', 'discord_nsfw_off' => '', 'maintenance' => '0'] as $k => $v) set_setting($k, $v);
$db->exec("DELETE FROM settings WHERE key LIKE 'gsky_mail_%'");
$reqs = function () { $o = []; foreach (glob(SV_DIR . '/requests/*.json') as $f) $o[] = json_decode((string)file_get_contents($f), true); return $o; };
$clear = function () { foreach (glob(SV_DIR . '/requests/*.json') as $f) unlink($f); };
$tickets = function () use ($db) { $o = []; foreach ($db->query("SELECT key, value FROM settings WHERE key LIKE 'gsky_mail_%'")->fetchAll(PDO::FETCH_NUM) as [$k, $v]) $o[substr($k, 10)] = json_decode($v, true); return $o; };
$did = fn(string $c) => 'did:plc:' . str_repeat($c, 24);
$MAIL = 'Anna.Geheim+sky@mail.example.net';
$skyState = ['installed' => true, 'state' => 'an', 'version' => '0.4.7001', 'host' => 'sky.example.org', 'mail' => true, 'anzahl' => 2,
    'konten' => [['name' => 'anna', 'handle' => 'anna.sky.example.org', 'did' => $did('a'), 'status' => 'ok'],
        ['name' => 'bert.example.com', 'handle' => 'bert.example.com', 'did' => $did('b'), 'status' => 'gesperrt']]];
$writeStatus = fn(?array $sky) => file_put_contents(SV_DIR . '/status.json', json_encode(($sky ? ['sky' => $sky] : []) + ['time' => time(), 'otp' => true]));
$mkrole = function (array $perms) use ($db) { $db->prepare('INSERT INTO roles (name) VALUES (?)')->execute(['SkyT' . bin2hex(random_bytes(3))]); $id = (int)$db->lastInsertId(); foreach ($perms as $p) $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$id, $p]); return $id; };
$login = function (int $uid) { $x = user_load($uid); $_SESSION['auth'] = ['uid' => $uid, 'version' => (int)$x['session_version'], 'last' => time(), 'since' => time(), 'remember' => false, 'sid' => session_row_create($uid, false)]; test_2fa_off(); return current_user(true); };
$stepup = function () { $u = current_user(); test_2fa_session((int)$u['id']); };
$audits = fn(string $a) => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = " . $db->quote($a))->fetchColumn();
$maxAudit = fn() => (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM audit_log')->fetchColumn();
$audit0 = $maxAudit();
$post = fn(array $in) => admin_gsky_post('gsky_do', $in);
$T = str_repeat('0123abcd', 4);

// ---------- feste Liste + Werte
$good = ['liste', "anlegen anna $T", "anlegen team $T reserviert", 'sperren anna', 'sperren bert.example.com', 'entsperren anna ja', 'abmelden anna ja', 'passwort anna',
    'name anna berta ja', 'name anna anna.example.org ja', 'name bert.example.com team ja reserviert'];
$ok = true; foreach ($good as $a) if (!gsky_arg_ok($a)) { $ok = false; echo "  nicht erkannt: $a\n"; }
t($ok, 'gültige GhostSky-Aufträge erkannt (' . count($good) . ')');
$bad = ['', 'liste x', ' liste', 'liste ', 'loeschen anna', 'loeschen anna ja', 'remove', 'install', 'anlegen anna', "anlegen anna $T ja", "anlegen ab $T", "anlegen a--b $T", "anlegen -anna $T",
    "anlegen Anna $T", 'anlegen anna ' . substr($T, 1), "anlegen anna $T@x", 'anlegen anna a@example.net', 'entsperren anna', 'abmelden anna', 'abmelden anna nein', 'passwort anna geheim',
    'passwort --nur-passwort', 'abmelden anna ja --email=a@example.net', 'sperren', 'sperren a;id', 'sperren $(id)', 'sperren ../x', 'sperren -h', 'sperren an_na', "sperren a\nid", 'sperren Ä',
    'name anna berta', 'name anna berta --ja', 'name anna -x ja', 'name anna a..b ja', 'name anna berta ja x', 'konto liste', 'sperren ' . str_repeat('a', 19), 'sperren  anna'];
$ok = true; foreach ($bad as $a) if (gsky_arg_ok($a)) { $ok = false; echo '  fälschlich erlaubt: ' . json_encode($a) . "\n"; }
t($ok, 'ungültige Werte, Löschen und fremde Befehle abgelehnt (' . count($bad) . ')');
t(!gsky_su_only('liste') && !gsky_su_only('sperren anna') && !gsky_su_only('abmelden anna ja') && !gsky_su_only('passwort anna') && gsky_su_only("anlegen anna $T") && gsky_su_only('entsperren anna ja')
    && gsky_su_only('name anna berta ja') && gsky_su_only('kaputt'), 'Art je Befehl (anlegen, entsperren, Handle = streng; unbekannt → streng)');

// ---------- Agent: gleiche Liste, gleiche Art, Befehlszeilen, wer darf
$py = <<<'PY'
import importlib.machinery, importlib.util, json, sys, os
ld = importlib.machinery.SourceFileLoader('agent', sys.argv[1]); m = importlib.util.module_from_spec(importlib.util.spec_from_loader('agent', ld)); ld.exec_module(m)
inp = json.load(sys.stdin); d = inp['dir']
m.ROOT_SCRIPT = '/x/root.sh'; m.SKY_ENV_FILE = d + '/sky.env'; m.SKY_PUBLIC_FILE = d + '/sky.public'; m.SKY_KONTEN_FILE = d + '/sky.konten'; m.SKY_DIR_PATH = d
m.sky_health = lambda: True
out = {'parse': {}, 'cmd': {}, 'su': {}}
for a in inp['args']:
    p = m.sky_parse(a); out['parse'][a] = None if p is None else [p[0], p[1], p[2]]
    out['cmd'][a] = m.special_action('ghostsky', a)[0]; out['su'][a] = m.su_only('ghostsky', a)
m.superuser_ok = lambda by: (by == 'root', 'nein'); m.approvers = lambda: ('aus', {})
m.admin_ok = lambda *a: (True, ''); m.approval_check = lambda *a: (True, 'ok')   # alles andere ließe durch: es prüft allein die ghostsky-Sperre
out['job'] = {'root': m.job_allowed('ghostsky', 'liste', 'root', '', None, '1')[0], 'admin_code': m.job_allowed('ghostsky', 'liste', 'admin', '123456', None, '1')[0],
    'admin_freigabe': m.job_allowed('ghostsky', 'sperren anna', 'admin', '', {'rid': 'x'}, '1')[0], 'claude': m.claude_kind('ghostsky', 'liste')}
out['info'] = m.sky_info()
m.SKY_ENV_FILE = d + '/fehlt'; out['info_none'] = m.sky_info()
print(json.dumps(out))
PY;
file_put_contents("$tmp/agent.py", $py);
mkdir("$tmp/sky");
file_put_contents("$tmp/sky/docker-compose.yml", "services:\n  pds:\n    image: ghcr.io/bluesky-social/pds:0.4.7001@sha256:" . str_repeat('a', 64) . "\n");
file_put_contents("$tmp/sky/sky.env", "PDS_ADMIN_PASSWORD='ADMINGEHEIM'\nPDS_EMAIL_SMTP_URL='smtp://u:MAILGEHEIM@mail.example.org:587/'\n");
file_put_contents("$tmp/sky/sky.public", "SKY_URL='https://sky.example.org'\n");
file_put_contents("$tmp/sky/sky.konten", "anna {$did('a')} ok\nbert.example.com {$did('b')} gesperrt\nalt {$did('a')} alt\nweg {$did('c')} geloescht\nfrueher.example.com {$did('a')} war\nkaputt x ok\n");
$all = array_merge($good, $bad);
$pr = proc_open(['python3', '-I', '-B', "$tmp/agent.py", "$root/server/libexec/ghostnode-agent.py"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pp);
fwrite($pp[0], json_encode(['dir' => "$tmp/sky", 'args' => $all])); fclose($pp[0]);
$raw = stream_get_contents($pp[1]); $err = stream_get_contents($pp[2]); proc_close($pr);
$A = json_decode((string)$raw, true);
if (!$A) echo $err;
$same = (bool)$A; foreach ($all as $a) if ($A && ($A['parse'][$a] ?? null) !== gsky_parse($a)) { $same = false; echo '  Agent ≠ Webseite: ' . json_encode($a) . "\n"; }
t($same, 'Agent (sky_parse) und Webseite (gsky_parse) entscheiden gleich');
$ok = (bool)$A; foreach ($all as $a) if ($A && $A['su'][$a] !== gsky_su_only($a)) $ok = false;
t($ok, 'gleiche „nur streng“-Regel im Agent');
$c = fn(string $a) => implode(' ', $A['cmd'][$a] ?? []);
t($c("anlegen anna $T") === "bash /x/root.sh sky konto anlegen anna --per-mail --email-auftrag=$T" && $c("anlegen team $T reserviert") === "bash /x/root.sh sky konto anlegen team --per-mail --email-auftrag=$T --reserviert"
    && $c('abmelden anna ja') === 'bash /x/root.sh sky konto abmelden anna --per-mail' && $c('passwort anna') === 'bash /x/root.sh sky konto passwort anna --per-mail'
    && $c('entsperren anna ja') === 'bash /x/root.sh sky konto entsperren anna' && $c('name anna berta ja') === 'bash /x/root.sh sky konto name anna berta --ja' && $c('liste') === 'bash /x/root.sh sky konto liste'
    && str_starts_with($c('loeschen anna'), 'sh -c echo'), 'Agent: Befehlszeilen einzeln als Argumente; ungültig führt nie das Root-Script aus');
t(($A['job'] ?? null) === ['root' => true, 'admin_code' => false, 'admin_freigabe' => false, 'claude' => null], 'Agent: nur RootAdmin/Besitzerin; nie Server-Code, Fremd-Freigabe oder Claude');
$i = $A['info'] ?? [];
t(($i['state'] ?? '') === 'an' && ($i['version'] ?? '') === '0.4.7001' && ($i['mail'] ?? false) === true && ($i['host'] ?? '') === 'sky.example.org' && ($i['konten'] ?? null) === $skyState['konten']
    && !str_contains((string)$raw, 'GEHEIM') && array_key_exists('info_none', $A ?? []) && $A['info_none'] === null, 'Agent-Stand: nur Konten ok/gesperrt (Name, Handle, DID, Status), keine Geheimnisse; ohne Einrichtung nichts');

// ---------- Konten
$first = auth_create('skyown' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', 1, 'Besitzerin');
$OWN = (int)(auth_account()['id'] ?? $first);
$SU = auth_create('skysu' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'RootAdmin');
$ADM = auth_create('skyadm' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['system.manage', 'admin.access']), 'Admin ohne RootAdmin');
$MEM = auth_create('skymem' . bin2hex(random_bytes(3)), 'Test-Passwort-123!', $mkrole(['admin.access']), 'Mitglied');
$suName = (string)user_load($SU)['username'];
file_put_contents(SV_SUPERUSERS_FILE, '@' . $suName . "\n");
$writeStatus($skyState);
$anlegen = ['befehl' => 'anlegen', 'name' => 'Neu-Eins', 'email' => $MAIL];

unset($_SESSION['auth']); current_user(true);
t(!gsky_tab_visible(null) && throws(fn() => $post($anlegen), '/RootAdmin/') && !$reqs() && !$tickets(), 'Gast: kein Bereich, kein Auftrag, keine Adresse gespeichert');
foreach (['Mitglied' => $MEM, 'Admin (system.manage, mit 2FA)' => $ADM] as $who => $uid) {
    $login($uid); $stepup();
    $before = $audits('GhostSky: abgelehnt');
    ob_start(); admin_gsky_view(); $h = ob_get_clean();
    t(!gsky_tab_visible(current_user()) && throws(fn() => $post($anlegen), '/RootAdmin/') && !$reqs() && !$tickets() && $audits('GhostSky: abgelehnt') === $before + 1
        && !str_contains($h, 'anna') && !str_contains($h, 'gsky_do'), "$who: nichts sichtbar, Aktion abgelehnt + protokolliert");
    t(throws(fn() => sv_request('ghostsky', 'sperren anna', '123456')) && throws(fn() => admin_server_post('sv_do', ['do' => 'ghostsky', 'arg' => 'sperren anna', 'otp' => '123456']), '/GhostSky/')
        && throws(fn() => fg_request(current_user(), 'ghostsky', 'sperren anna'), $uid === $ADM ? '/RootAdmin und die Besitzerin/' : '/system\.manage/') && !$reqs(), "$who: auch nicht über sv_request, sv_do oder Freigabe-Anfrage");
}
$login($SU);
t(gsky_tab_visible(current_user()) && throws(fn() => $post(['befehl' => 'liste']), '/zweiten Faktor|Zwei-Faktor/') && !$reqs(), 'RootAdmin ohne 2FA-Anmeldung: sieht den Bereich, jeder Auftrag abgelehnt');
$stepup();
t(!gsky_allowed(['preview' => 2] + current_user()), '„Ansicht als Rolle“: kein Zugang');
t(throws(fn() => sv_request('ghostsky', 'liste', '', user_load($SU)), '/Admin-App/') && !$reqs(), 'nie aus der Admin-App ($as)');

// ---------- Anlegen: Abholschein statt Adresse
$a0 = $maxAudit();
$msg = $post($anlegen);
$r = $reqs(); $tk = $tickets();
t(count($r) === 1 && $r[0]['action'] === 'ghostsky' && preg_match('/^anlegen neu-eins ([0-9a-f]{32})$/', $r[0]['arg'], $m) === 1 && $r[0]['by'] === $suName && !isset($r[0]['otp']), 'RootAdmin: Auftrag „anlegen“ mit Abholschein, ohne Server-Code');
$tick = $m[1] ?? '';
t(count($tk) === 1 && ($tk[$tick]['m'] ?? '') === $MAIL && ($tk[$tick]['n'] ?? '') === 'neu-eins' && ($tk[$tick]['e'] ?? 0) > time(), 'Adresse liegt nur befristet beim Abholschein');
$aud = json_encode($db->query("SELECT action, detail, level FROM audit_log WHERE id > $a0")->fetchAll(PDO::FETCH_ASSOC));
t(str_contains($aud, 'ghostsky anlegen neu-eins') && str_contains($aud, 'security') && !str_contains($aud, $tick) && stripos($aud, 'geheim') === false, 'Audit: Aktion ohne Adresse und ohne Abholschein');
t(!str_contains((string)json_encode($r), 'mail.example.net') && !str_contains($msg, '@') && !str_contains((string)json_encode($r), 'passw'), 'Auftrag/Meldung: keine Adresse, kein Passwort');

// tools/ghostsky.php holt die Adresse genau einmal
file_put_contents("$tmp/pre.php", '<?php ' . (isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '') . 'define("DATA_DIR", ' . var_export(DATA_DIR, true) . ');');
$tool = function (string ...$args) use ($tmp, $root): array {
    $p = proc_open(array_merge([PHP_BINARY, '-d', "auto_prepend_file=$tmp/pre.php", "$root/tools/ghostsky.php"], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $o = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); return [proc_close($p), $o];
};
t($tool('mail', $tick, 'neu-eins') === [0, "$MAIL\n"] && !$tickets() && $tool('mail', $tick, 'neu-eins') === [1, ''], 'Werkzeug: Adresse genau einmal, Eintrag danach weg');
$t2 = gsky_mail_put('neu-zwei', $MAIL);
t($tool('mail', $t2, 'anders') === [1, ''] && !$tickets(), 'falscher Name: nichts, Eintrag trotzdem gelöscht');
set_setting('gsky_mail_' . $T, json_encode(['n' => 'alt', 'm' => $MAIL, 'e' => time() - 1]));
t($tool('mail', $T, 'alt') === [1, ''] && !$tickets(), 'abgelaufen: nichts, gelöscht');
set_setting('gsky_mail_' . $T, json_encode(['n' => 'alt', 'm' => $MAIL, 'e' => time() - 1])); gsky_mail_put('frisch', $MAIL);
t(count($tickets()) === 1, 'Aufräumen: abgelaufene weg, gültige bleiben'); $db->exec("DELETE FROM settings WHERE key LIKE 'gsky_mail_%'");
$clear();

// ---------- ungültige Eingaben
foreach (['Name zu kurz' => ['name' => 'ab'], 'Name mit Punkt' => ['name' => 'a.b'], 'Doppelstrich' => ['name' => 'a--b'], 'keine Adresse' => ['email' => ''], 'Adresse mit Anführung' => ['email' => 'x"y@example.net'],
    'Adresse mit Zeilenumbruch' => ['email' => "a@example.net\nb"], 'eigene Platzhalter-Domain' => ['email' => 'x@sky.example.org'], 'Name vergeben' => ['name' => 'anna']] as $was => $x)
    t(throws(fn() => $post(array_merge($anlegen, $x))) && !$reqs() && !$tickets(), "anlegen abgelehnt: $was");
t(throws(fn() => $post(['befehl' => 'loeschen', 'konto' => 'anna'])) && throws(fn() => $post(['befehl' => 'sperren', 'konto' => 'a;id'])) && throws(fn() => $post(['befehl' => ['x']])) && !$reqs(), 'Löschen gibt es nicht; Einschleusung abgelehnt');
t(throws(fn() => $post(['befehl' => 'entsperren', 'konto' => 'bert.example.com']), '/ALLE/') && throws(fn() => $post(['befehl' => 'abmelden', 'konto' => 'anna']), '/ALLE/')
    && throws(fn() => $post(['befehl' => 'name', 'konto' => 'anna', 'handle' => 'berta']), '/Häkchen/') && !$reqs(), 'ohne Häkchen: entsperren, abmelden und Handle abgelehnt (serverseitig)');
$post(['befehl' => 'abmelden', 'konto' => '@Anna', 'alle' => '1']);
$post(['befehl' => 'name', 'konto' => 'anna', 'handle' => '@Anna.Example.org.', 'ja' => '1']);
$post(['befehl' => 'entsperren', 'konto' => 'bert.example.com', 'alle' => '1']);
$post(['befehl' => 'sperren', 'konto' => 'anna']); $post(['befehl' => 'passwort', 'konto' => 'anna']); $post(['befehl' => 'liste']);
$args = array_column($reqs(), 'arg'); sort($args);
t($args === ['abmelden anna ja', 'entsperren bert.example.com ja', 'liste', 'name anna anna.example.org ja', 'passwort anna', 'sperren anna'], 'übrige Aktionen: feste Formen');
$clear();

// ---------- ohne Mailversand
$writeStatus(['mail' => false] + $skyState);
t(throws(fn() => $post($anlegen), '/Mailversand/') && throws(fn() => $post(['befehl' => 'passwort', 'konto' => 'anna']), '/Mailversand/') && throws(fn() => $post(['befehl' => 'abmelden', 'konto' => 'anna', 'alle' => '1']), '/Mailversand/')
    && !$reqs() && !$tickets(), 'ohne Mailversand: anlegen/Passwort/abmelden abgelehnt');
$h = gsky_view(current_user(), json_decode((string)file_get_contents(SV_DIR . '/status.json'), true), []);
t(str_contains($h, 'kein Mailversand') && preg_match('/name="email"[^>]* disabled/', $h) === 1, 'ohne Mailversand: Knopf aus, Grund steht dabei');
$post(['befehl' => 'sperren', 'konto' => 'anna']); t(count($reqs()) === 1, 'sperren geht auch ohne Mailversand'); $clear();

// ---------- Not-Aus
$writeStatus($skyState); set_setting('discord_nsfw_off', '1');
t(throws(fn() => $post($anlegen), '/Not-Aus/') && throws(fn() => $post(['befehl' => 'entsperren', 'konto' => 'anna', 'alle' => '1']), '/Not-Aus/') && !$reqs() && !$tickets(), 'Not-Aus: anlegen/entsperren abgelehnt, keine Adresse bleibt');
$post(['befehl' => 'sperren', 'konto' => 'anna']); t(count($reqs()) === 1, 'Not-Aus: sperren geht weiter'); $clear(); set_setting('discord_nsfw_off', '');

// ---------- Warnungen und Hinweise in der Oberfläche
$h = gsky_view(current_user(), json_decode((string)file_get_contents(SV_DIR . '/status.json'), true), []);
t(substr_count($h, 'Die Mail geht an die Adresse, die jetzt beim Konto hinterlegt ist') === 2 && str_contains($h, 'ghostnode sky konto abmelden anna --email=ADRESSE'), 'Übernahme-Warnung bei „Passwort per Mail“ und „Alle Sitzungen beenden“');
t(strpos($h, 'Beim Entsperren wird') < strpos($h, '>Entsperren</button>') && str_contains($h, 'gilt 15 Minuten') && str_contains($h, '<code data-no-i18n>sky.example.org</code>') && str_contains($h, '.gsky-res summary{display:list-item'),
  'Warnung über dem Entsperr-Knopf; Angaben für die neue Person; Aufklapper mit sichtbarem Pfeil');

// ---------- nicht eingerichtet
$writeStatus(null);
$h = gsky_view(current_user(), ['time' => time()], []);
t(str_contains($h, 'ghostnode sky install') && !str_contains($h, '<button') && !str_contains($h, '<form') && throws(fn() => $post($anlegen), '/nicht eingerichtet/') && !$reqs(), 'nicht eingerichtet: Befehl, keine Knöpfe, kein Auftrag');

// ---------- Darstellung + Ergebnisse
$writeStatus($skyState);
$res = [['action' => 'ghostsky', 'arg' => "anlegen neu-eins $T", 'state' => 'ok', 'out' => 'OK Konto <b>', 'started' => time()], ['action' => 'backup', 'arg' => '', 'state' => 'ok', 'out' => 'x', 'started' => 1]];
$h = gsky_view(current_user(), json_decode((string)file_get_contents(SV_DIR . '/status.json'), true), $res);
t(str_contains($h, 'class="grid2"') && str_contains($h, 'panel sz-s') && str_contains($h, 'panel sz-xl') && substr_count($h, 'panel sz-m') === 3, 'Raster: Stand S, Konten XL, Anlegen/Konsole/Ergebnis M');
t(str_contains($h, '@anna.sky.example.org') && str_contains($h, $did('a')) && str_contains($h, 'gesperrt') && str_contains($h, 'ghostnode sky konto loeschen anna') && !str_contains($h, 'value="loeschen"')
    && !str_contains($h, '<script') && !str_contains($h, 'onsubmit=') && !str_contains($h, 'type="password"') && !str_contains($h, $T) && str_contains($h, 'OK Konto &lt;b&gt;') && str_contains($h, 'ALLE Konten'),
    'Konten, Status, Löschen nur als Befehl; kein Passwortfeld, kein Abholschein, keine Inline-Skripte, Ausgabe escaped, Warnung vor dem Knopf');
t(count(dst_results_visible($res, current_user())) === 2 && count(dst_results_visible($res, user_load($ADM))) === 1, 'Ergebnisse im Server-Bereich: nur RootAdmin/Besitzerin');
t(fg_arg_logged('ghostsky', "anlegen neu-eins $T reserviert") === 'anlegen neu-eins reserviert' && fg_arg_logged('ghostsky', 'sperren anna') === 'sperren anna', 'Protokoll ohne Abholschein');

// ---------- Geräte-Freigabe: Adresse weg bei Ablehnung/Ablauf, Not-Aus auch beim Erteilen, Anzeige ohne Abholschein
require_once $root . '/inc/modules/admindev.php';
$login($SU); $stepup();
$dev = ['id' => 1, 'kind' => 'phone', 'name' => 'Test', 'user_id' => $SU, 'pubkey' => '', 'key_fp' => str_repeat('0', 64)];
$ask = function () use ($MAIL) { $t = gsky_mail_put('freigabe', $MAIL); return [fg_create(current_user(), 'ghostsky', "anlegen freigabe $t", true), $t]; };
[$row, $t1] = $ask();
set_setting('discord_nsfw_off', '1');
t(throws(fn() => fg_decide(current_user(), $dev, $row['rid'], true, 'x'), '/Not-Aus/') && fg_row($row['rid'])['status'] === 'offen' && !$reqs(), 'Not-Aus: Geräte-Freigabe zum Anlegen wird nicht erteilt');
$h = sv_fg_card();
t(str_contains($h, 'anlegen freigabe') && !str_contains($h, $t1), 'Freigaben-Karte: Anfrage ohne Abholschein');
$login($ADM); $stepup(); $h = sv_fg_card(); $login($SU); $stepup();
t(!str_contains($h, 'anlegen freigabe') && !str_contains($h, 'GhostSky'), 'Freigaben-Karte ohne Zugang: GhostSky-Anfragen fehlen');
fg_decide(current_user(), $dev, $row['rid'], false);
t(!isset($tickets()[$t1]), 'Freigabe abgelehnt (auch bei Not-Aus möglich): Adresse sofort gelöscht');
set_setting('discord_nsfw_off', '');
[$row, $t2] = $ask();
$db->prepare('UPDATE admin_approvals SET expires = ? WHERE rid = ?')->execute([fg_now() - 1, $row['rid']]); fg_expire();
t(fg_row($row['rid'])['status'] === 'abgelaufen' && !isset($tickets()[$t2]), 'Freigabe abgelaufen: Adresse sofort gelöscht');
require_once $root . '/inc/core/tasks.php';
set_setting('gsky_mail_' . $T, json_encode(['n' => 'alt', 'm' => $MAIL, 'e' => time() - 1]));
task_run('ghostpush');
t(!$tickets() && task_conf('ghostpush')['every'] <= 15 && TASKS['ghostpush'][4] === true, 'Aufgabenplaner: abgelaufene Adressen alle paar Minuten weg');
$clear();

// ---------- Besitzerin
$login($OWN); $stepup();
t(gsky_tab_visible(current_user()) && throws(fn() => $post(['befehl' => 'liste']), '/rootadmin besitzerin/') && !$reqs(), 'Besitzerin ohne Server-Eintrag: sieht den Bereich + Befehl, Agent-Auftrag noch nicht');
file_put_contents(SV_OWNER_FILE, (string)user_load($OWN)['username'] . "\n");
$post(['befehl' => 'liste']); t(count($reqs()) === 1, 'eingetragene Besitzerin: Aufträge gehen'); $clear(); unlink(SV_OWNER_FILE);

// ---------- über admin.php (echter Aufruf, CSRF)
pages_sync();
$router = "$tmp/router.php";
file_put_contents($router, '<?php ' . (isset($GLOBALS['__db_cfg']) ? '$GLOBALS["__db_cfg"] = ' . var_export($GLOBALS['__db_cfg'], true) . '; ' : '') . 'define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . '); chdir(' . var_export($root, true) . ');
$f = ltrim(parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH), "/");
if ($f === "__login") { require ' . var_export("$root/inc/core/pages.php", true) . '; require ' . var_export("$root/tools/tests/_2fa.php", true) . '; auth_session(); test_2fa_login((int)$_GET["u"]); echo "ok"; exit; }
if (!preg_match("/^[A-Za-z0-9_-]+\.php$/", $f) || !is_file($f)) return false;
$_SERVER["SCRIPT_NAME"] = "/" . $f; require $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$env = array_merge(getenv(), array_fill_keys(['http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY'], 'http://127.0.0.1:9'), ['no_proxy' => '127.0.0.1,localhost']);
$proc = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'allow_url_fopen=0', '-S', '127.0.0.1:' . $port, '-t', $root, $router], [1 => ['file', "$tmp/srv.log", 'a'], 2 => ['file', "$tmp/srv.log", 'a']], $pipes, null, $env);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);
register_shutdown_function(static function () use (&$proc) { if (is_resource($proc)) proc_terminate($proc); });
$http = static function (string $path, string $jar, ?array $data = null) use ($port): string {
    $ch = curl_init("http://127.0.0.1:$port/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 40, CURLOPT_FOLLOWLOCATION => true, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar, CURLOPT_HTTPHEADER => ['User-Agent: Mozilla/5.0 Firefox/140.0', 'Accept-Language: de']]
        + ($data !== null ? [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($data)] : []));
    $b = (string)curl_exec($ch); unset($ch); return $b;
};
foreach (['Gast' => 0, 'Mitglied' => $MEM, 'Admin' => $ADM] as $who => $uid) {
    $jar = "$tmp/$uid.jar"; if ($uid) $http("__login?u=$uid", $jar);
    $h = $http('admin.php?tab=ghostsky', $jar);
    t(!str_contains($h, 'anna.sky.example.org') && !str_contains($h, 'tab=ghostsky"') && !str_contains($h, 'gsky_do'), "admin.php als $who: weder Menüpunkt noch Inhalt");
}
$jar = "$tmp/su.jar"; $http("__login?u=$SU", $jar);
$h = $http('admin.php?tab=ghostsky', $jar);
preg_match('/name="_csrf" value="([^"]+)"/', $h, $cm); $csrf = html_entity_decode($cm[1] ?? '');
t(str_contains($h, 'tab=ghostsky') && str_contains($h, '@anna.sky.example.org') && $csrf !== '' && !preg_match('/<b>(Fatal error|Warning)<\/b>/', $h), 'admin.php als RootAdmin: Menüpunkt und Konten');
$send = ['tab' => 'ghostsky', 'action' => 'gsky_do', 'befehl' => 'anlegen', 'name' => 'neu-drei', 'email' => $MAIL];
$http('admin.php?tab=ghostsky', $jar, $send);
t(!$reqs() && !$tickets(), 'POST ohne CSRF-Kennung: nichts');
$h = $http('admin.php?tab=ghostsky', $jar, $send + ['_csrf' => $csrf]);
t(count($reqs()) === 1 && count($tickets()) === 1 && stripos($h, 'Anna.Geheim') === false && !str_contains($h, 'mail.example.net'), 'POST mit CSRF-Kennung: Auftrag; die Seite danach nennt die Adresse nicht');
$clear(); $db->exec("DELETE FROM settings WHERE key LIKE 'gsky_mail_%'");
proc_terminate($proc);

$aud = json_encode($db->query("SELECT detail FROM audit_log WHERE id > $audit0")->fetchAll(PDO::FETCH_ASSOC));
t(stripos($aud, 'geheim') === false && !str_contains($aud, 'mail.example.net'), 'Audit über den ganzen Lauf: nie eine Adresse');
t(isset(ADMIN_NAV_GROUPS['community']) && in_array('ghostsky', ADMIN_NAV_GROUPS['community'][2], true) && gn_img_key('tab:ghostsky') === 'ghostsky', 'Navigation neben GhostLabels, eigenes Seitenbild');
$dict = (string)file_get_contents($root . '/assets/js/site-dict.js');
t(str_contains($dict, '"Ja, alle Konten abmelden"') && str_contains($dict, '"Konto anlegen"') && str_contains($dict, '"Nur in der Konsole"'), 'Texte im Wörterbuch (i18n-build gelaufen)');

echo "\n$n Tests, $fails Fehler ($engine)\n";
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails ? 1 : 0);
