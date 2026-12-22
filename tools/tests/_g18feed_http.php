<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Test-Hilfe für ghost18feed_test.php (nur Tests): echter PHP-Webserver mit den Wegwerf-Daten; /_login?u=<Konto> meldet mit 2FA an.
 * Braucht die Variablen des Tests ($tmp, $root, $A, $owner, $m1, t()).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$router = $tmp . '/router.php';
$cfg = var_export($GLOBALS['__db_cfg'] ?? null, true);
file_put_contents($router, '<?php
$c = ' . $cfg . '; if ($c) $GLOBALS["__db_cfg"] = $c;
define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); define("SV_DIR", ' . var_export(SV_DIR, true) . '); define("SV_SUPERUSERS_FILE", ' . var_export(SV_SUPERUSERS_FILE, true) . ');
chdir(' . var_export($root, true) . ');
$p = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if (strpos($p, "/assets/") === 0 && strpos($p, "..") === false && is_file("." . $p)) { header("Content-Type: " . (substr($p, -4) === ".css" ? "text/css" : "application/javascript")); readfile("." . $p); exit; }
if ($p === "/_login") {
    require_once ' . var_export($root . '/inc/core/pages.php', true) . '; require_once ' . var_export($root . '/tools/tests/_2fa.php', true) . ';
    auth_session(); test_2fa_login((int)$_GET["u"]); echo "ok"; exit;
}
if ($p === "/_lock") {   // 18+-Auszeit dieser Sitzung
    require_once ' . var_export($root . '/inc/core/pages.php', true) . '; require_once ' . var_export($root . '/inc/modules/auszeit18.php', true) . ';
    auth_session(); $u = current_user(); if (empty($_GET["auf"])) az18_lock($u, "Test"); else unset($_SESSION["az18"]); echo "ok"; exit;
}
$f = ltrim($p, "/"); if (!in_array($f, ["g18.php", "strip.php", "daten18.php", "auszeit18.php"], true)) { http_response_code(404); exit; }
$_SERVER["SCRIPT_NAME"] = "/" . $f; require ' . var_export($root . '/', true) . ' . $f;');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
session_write_close();
$proc = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $tmp, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes, null, getenv());
for ($i = 0; $i < 100 && !($s = @fsockopen('127.0.0.1', $port)); $i++) usleep(100000);
$req = function (string $path, string $jar, $post = null, bool $origin = true) use ($port): array {
    $ch = curl_init('http://127.0.0.1:' . $port . $path);
    $hdr = ['User-Agent: Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'];
    if ($post !== null && $origin) $hdr[] = 'Origin: http://127.0.0.1:' . $port;
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => $hdr, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    $r = (string)curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);   // schreibt die Cookie-Datei
    unset($ch);
    return ['code' => $code, 'head' => substr($r, 0, $hs), 'body' => substr($r, $hs)];
};
$jar = $tmp . '/jar-a'; $guest = $tmp . '/jar-g';
$req('/_login?u=' . $A, $jar);
$p = $req('/g18.php?s=beitraege', $jar);
t($p['code'] === 200 && str_contains($p['body'], 'g18f-bar') && !preg_match('/<img(?! class="gn-pi)/', $p['body']), 'HTTP: Ansicht mit Tor, ohne Bilder');
$hd = strtolower($p['head']);
t(str_contains($hd, 'cache-control: no-store, private') && str_contains($hd, 'x-robots-tag: noindex') && str_contains($hd, 'referrer-policy: same-origin')
    && preg_match("/content-security-policy: default-src 'self'; script-src 'self';/", $hd) === 1 && !str_contains($hd, 'content-security-policy-report-only'), 'HTTP: no-store, private, noindex, strenge CSP');
t(preg_match('~site-dict\.js.*g18\.php\?dict=1.*site-i18n\.js~s', $p['body']) === 1, 'HTTP: eigenes Wörterbuch wird vor dem Übersetzen geladen');
$i = $req('/g18.php?gwm=' . $m1, $jar);
t($i['code'] === 200 && str_contains(strtolower($i['head']), 'content-type: image/gif') && str_contains(strtolower($i['head']), 'cache-control: no-store, private'), 'HTTP: Community-Bild mit Tor');
$g1 = $req('/g18.php?gwm=' . $m1, $guest); $g2 = $req('/g18.php?gwm=' . str_repeat('0', 24), $guest); $g3 = $req('/g18.php?gwm[]=x', $guest);
t($g1['code'] === 404 && $g1['body'] === '' && $g2['code'] === 404 && $g2['body'] === '' && $g3['code'] === 404, 'HTTP: Bild ohne Sitzung → leere 404');
$g1 = $req('/g18.php?s=beitraege', $guest); $g2 = $req('/g18.php?s=gibtsnicht', $guest);
t($g1['code'] === $g2['code'] && !str_contains($g1['body'], 'g18f') && !str_contains($g1['body'], 'Beiträge'), 'HTTP: Gast – Antwort wie bei jedem anderen Wert, ohne Hinweis');
preg_match('/name="_csrf" value="([^"]+)"/', $p['body'], $mc); $csrf = $mc[1] ?? '';
$r = $req('/g18.php', $jar, ['act' => 'g18f_images', 'on' => '1', 'c' => '', '_csrf' => $csrf]);
t($r['code'] === 303 && str_contains($r['head'], 'Location: g18.php?s=beitraege') && str_contains($req('/g18.php?s=beitraege', $jar)['body'], '<img class="g18f-img"'), 'HTTP: „Bilder zeigen“ per Formular, für die Sitzung gemerkt');
$r = $req('/g18.php', $jar, ['act' => 'g18f_switch', 'on' => '0', '_csrf' => $csrf]);
t($r['code'] === 403 && g18f_on(), 'HTTP: Mitglied kann den Schalter nicht bedienen');
$r = $req('/g18.php', $jar, ['act' => 'g18f_images', 'on' => '0'], false);
t($r['code'] === 403, 'HTTP: ohne Herkunft/CSRF abgelehnt');
// Melden: nur mit CSRF-Token der Sitzung und von der eigenen Seite
$K7 = $post($vC, 'Testbeitrag HTTP-Meldung', $now - 2);
$rep = ['act' => 'g18f_report', 's' => 'beitraege', 'src' => 'comm', 'ref' => $K7, 'reason' => 'other', 'note' => ''];
$count = function () use ($db, $K7): int { $st = $db->prepare("SELECT COUNT(*) FROM gwf_reports WHERE src = 'comm' AND ref = ?"); $st->execute([$K7]); $n = (int)$st->fetchColumn(); $st->closeCursor(); return $n; };
$r1 = $req('/g18.php', $jar, $rep); $r2 = $req('/g18.php', $jar, $rep + ['_csrf' => str_repeat('x', 43)]);
t($r1['code'] === 403 && $r2['code'] === 403 && $count() === 0, 'HTTP: Melden ohne bzw. mit falschem Token abgelehnt, nichts gespeichert');
$ch = curl_init('http://127.0.0.1:' . $port . '/g18.php');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Origin: https://fremd.test'], CURLOPT_COOKIEFILE => $jar, CURLOPT_POSTFIELDS => http_build_query($rep + ['_csrf' => $csrf])]);
curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); unset($ch);
t($code === 403 && $count() === 0, 'HTTP: Melden von fremder Herkunft trotz Token abgelehnt');
$r = $req('/g18.php', $jar, $rep + ['_csrf' => $csrf]);
t($r['code'] === 303 && $count() === 1, 'HTTP: Melden mit Token von der eigenen Seite angenommen');

// ---------- jeder Formular-Weg einzeln: zu = Antwort wie bei einer unbekannten Aktion ----------
$cs = function (string $jar) use ($req): string { preg_match('/name="_csrf" value="([^"]+)"/', $req('/daten18.php', $jar)['body'] . $req('/g18.php', $jar)['body'] . $req('/auszeit18.php', $jar)['body'], $m); return $m[1] ?? ''; };
$sig = function (array $r): string { preg_match('/^Location: .*$/mi', $r['head'], $l); return $r['code'] . '|' . trim($l[0] ?? '') . '|' . preg_replace(['/name="_csrf" value="[^"]*"/', '/data-csrf="[^"]*"/', '/data-left="\d+"/', '/\?v=\d+/'], '', $r['body']); };
$jng = $tmp . '/jar-ng'; $req('/_login?u=' . $NG, $jng);
$full = ['s' => 'beitraege', 'src' => 'comm', 'ref' => $K1, 'on' => '1', 'ok' => '1', 'reason' => 'minor', 'note' => 'x', 'c' => ''];
$ways = function (string $name, string $jar) use ($req, $sig, $full, $csrf, $cs, $m1, $NG): void {
    $tok = str_ends_with($jar, 'jar-ng') ? $cs($jar) : $csrf;
    $ref = $sig($req('/g18.php', $jar, ['act' => 'g18_gibtsnicht', '_csrf' => $tok] + $full)); $bad = [];
    foreach (G18F_ACTS as $a) if ($sig($req('/g18.php', $jar, ['act' => $a, '_csrf' => $tok] + $full)) !== $ref) $bad[] = $a;
    $page = $req('/g18.php?s=beitraege', $jar); $other = $req('/g18.php?s=gibtsnicht', $jar); $i = $req('/g18.php?gwm=' . $m1, $jar);
    if (str_contains($ref, 'fremde Herkunft')) $bad[] = 'Formular';
    if ($sig($page) !== $sig($other) || preg_match('/g18f-|Testbeitrag|gwm=|>Beiträge</u', $page['body'])) $bad[] = 'Seite';
    if ($i['code'] === 200 || $i['body'] !== '') $bad[] = 'Bild';
    t(!$bad && !str_contains(substr($ref, 0, 200), 'beitraege'), "HTTP: $name – jede Aktion, Seite und Bild ohne Hinweis" . ($bad ? ': ' . implode(', ', $bad) : ''));
};
$nx = fn(string $set) => nx_db()->prepare('UPDATE nexus_accounts SET ' . $set . ' WHERE vrc_id = ?')->execute([$vidOf($A)]);
$ways('ohne Recht', $jng);
set_setting(GWF_ON_SETTING, '0'); $ways('Schalter aus', $jar); set_setting(GWF_ON_SETTING, '1');
set_setting('discord_nsfw_off', '1'); $ways('Not-Aus', $jar); set_setting('discord_nsfw_off', '');
$nx('nsfw_on = 0'); $ways('NSFW aus', $jar); $nx('nsfw_on = 1');
$nx('age_until = 1000, age_checked = 900'); $ways('Verifizierung abgelaufen', $jar); $nx('age_until = ' . (time() + 86400) . ', age_checked = ' . time());
set_setting('nx_priv_' . strtolower($vidOf($A)), json_encode(['on' => true])); $ways('Ein-Klick-Privat', $jar); set_setting('nx_priv_' . strtolower($vidOf($A)), '');
$db->prepare('DELETE FROM g18_optin WHERE user_id = ?')->execute([$A]); $ways('nicht eingeschaltet', $jar);
$db->prepare('INSERT INTO g18_optin (user_id, adult_ok, on_at) VALUES (?, 1, ?)')->execute([$A, time()]);
$req('/_lock', $jar); $ways('18+-Auszeit', $jar); $req('/_lock?auf=1', $jar);
t(str_contains($req('/g18.php?s=beitraege', $jar)['body'], 'g18f-bar'), 'HTTP: danach wieder offen');

// ---------- GhostStrip-Bild: Blockierung gilt auch bei bekannter Adresse ----------
strip_optin_set($as($B), true); session_write_close(); $ix($SP);
$img = '/strip.php?m=' . $f1 . '&p=' . $sid(1);
$i1 = $req($img, $jar); $nob = $req('/strip.php?m=' . str_repeat('b', 32) . '.jpg&p=' . $sid(1), $jar);
$blk('gn_' . $B, 'gn_' . $A); $i2 = $req($img, $jar); nx_db()->exec('DELETE FROM chat_blocks');
t($i1['code'] === 200 && $i2['code'] === 404 && $i2['body'] === '' && $sig($i2) === $sig($nob), 'HTTP: Bild nach Blockierung → dieselbe leere 404 wie unbekannt');

// ---------- Zurücknehmen während der 18+-Auszeit ----------
$jb = $tmp . '/jar-b'; $req('/_login?u=' . $B, $jb); $tb = $cs($jb);
$has = fn(): array => [(int)$db->query('SELECT COUNT(*) FROM gwf_share WHERE user_id = ' . $B)->fetchColumn(), (int)$db->query('SELECT COUNT(*) FROM strip_optin WHERE user_id = ' . $B)->fetchColumn()];
$t0 = $has(); $req('/_lock', $jb);
$r = $req('/strip.php', $jb, ['act' => 'strip_optout', '_csrf' => $tb]); $t1 = $has();
$r2 = $req('/g18.php', $jb, ['act' => 'g18f_share', 'src' => 'comm', 'ok' => '1', '_csrf' => $tb]);
$page = $req('/auszeit18.php', $jb)['body'];
$r3 = $req('/g18.php', $jb, ['act' => 'g18f_revoke', 'src' => 'comm', '_csrf' => $tb]); $t2 = $has();
t($t0 === [1, 1] && $t1 === [1, 0] && $r['body'] === '' && $r2['code'] === 303 && str_contains($r2['head'], 'Location: index.php') && $t2 === [0, 0] && str_contains($r3['head'], "Location: g18.php\r"), 'HTTP: Auszeit – Zurücknehmen geht auf beiden Seiten, Erteilen nicht, kein Inhalt');
$db->prepare('INSERT INTO gwf_share (user_id, src, uname, ver, created) VALUES (?, ?, ?, ?, ?)')->execute([$B, 'comm', (string)user_load($B)['username'], GWF_SHARE_VER, time()]);
$r = $req('/auszeit18.php', $jb, ['action' => 'g18f_revoke', '_csrf' => $tb]);
t(str_contains($page, 'value="g18f_revoke"') && !preg_match('/18\+|Beiträge/u', strip_tags(explode('<main', $page)[1] ?? '18+')) && $r['code'] === 303 && $has() === [0, 0] && !str_contains($req('/auszeit18.php', $jb)['body'], 'g18f_revoke'), 'HTTP: Sperrseite – neutraler Knopf nur mit bestehender Freigabe');
proc_terminate($proc); proc_close($proc);
