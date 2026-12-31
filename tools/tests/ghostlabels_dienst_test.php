<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Gegentest GhostLabels: der echte Code des Signier-Dienstes (server/labels) liest labelsync.php über HTTP und signiert daraus.
 * Nur Attrappen (Beispiel-DIDs, Wegwerf-Schlüssel). Ohne Node oder ohne server/labels/sync.js übersprungen;
 * GN_LABELS_DIENST=<Ordner> zeigt auf eine andere Fassung des Dienstes.
 *   php tools/tests/ghostlabels_dienst_test.php     php tools/ci/my.php tools/tests/ghostlabels_dienst_test.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__, 2);
$svc = getenv('GN_LABELS_DIENST') ?: $root . '/server/labels';
$node = trim((string)@shell_exec('command -v node 2>/dev/null'));
if ($node === '' || !is_file($svc . '/sync.js')) { echo "--   Node oder Dienst-Code fehlt – übersprungen\n"; exit(0); }
$tmp = sys_get_temp_dir() . '/gnlbd-' . bin2hex(random_bytes(4));
mkdir($tmp . '/data', 0700, true);
define('DATA_DIR', $tmp . '/data');
$_SERVER['REMOTE_ADDR'] = '203.0.113.93';
$secret = bin2hex(random_bytes(32));
$ENV = ['GN_LABELS_SYNC_SECRET' => $secret, 'GN_LABELS_HOST' => 'labels.beispiel.de', 'GN_LABELS_DID' => 'did:plc:llllllllllllllllllllllll'];
foreach ($ENV as $k => $v) $_SERVER[$k] = $v;
require_once $root . '/inc/modules/ghostlabels.php';
$db = site_db();
foreach (['lbl_badge', 'lbl_badge_def', 'lbl_nonce'] as $tb) lbl_q('DELETE FROM ' . $tb);
lbl_q('INSERT INTO lbl_badge_def (val, art, zustand, angelegt, name_de, name_en, text_de, text_en) VALUES (?, ?, ?, ?, ?, ?, ?, ?)', ['code-fuchs', 'selbst', 'aktiv', time(), 'Code-Fuchs – „Füchsin“', 'Code fox', 'Selbst gewählt, nicht geprüft.', 'Self-selected, not verified.']);
set_setting('lbl_fassung', (string)time());
$abc = 'abcdefghijklmnopqrstuvwxyz234567';
$db->beginTransaction();
for ($i = 0; $i < 601; $i++) {
    $did = 'did:plc:' . str_repeat('a', 22) . $abc[intdiv($i, 32)] . $abc[$i % 32];
    lbl_q("INSERT INTO lbl_badge (did, val, state, seit) VALUES (?, 'code-fuchs', 'on', 2000)", [$did]);
    lbl_q("INSERT INTO lbl_badge (did, val, state, sent_at, seit) VALUES (?, 'furry', 'off', 1, 2000)", [$did]);
}
lbl_q("INSERT INTO lbl_badge (did, val, state, seit) VALUES ('did:web:beispiel.de', 'dj', 'on', 2000)");
$db->commit();

$router = $tmp . '/router.php';
file_put_contents($router, '<?php define("DATA_DIR", ' . var_export(DATA_DIR, true) . '); '
    . (db_is_mysql() ? '$GLOBALS["__db_cfg"] = ' . var_export(db_config(), true) . ';' : '')
    . 'foreach (' . var_export($ENV, true) . ' as $k => $v) $_SERVER[$k] = $v; chdir(' . var_export($root, true) . ');'
    . 'if (parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH) !== "/labelsync.php") { http_response_code(404); exit; } $_SERVER["SCRIPT_NAME"] = "/labelsync.php"; require "labelsync.php";');
$sock = stream_socket_server('tcp://127.0.0.1:0'); $port = (int)explode(':', stream_socket_get_name($sock, false))[1]; fclose($sock);
$proc = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router], [1 => ['file', $tmp . '/srv.log', 'a'], 2 => ['file', $tmp . '/srv.log', 'a']], $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) usleep(100000);

file_put_contents($tmp . '/dienst.js', <<<'JS'
'use strict';
const path = require('node:path');
const crypto = require('node:crypto');
const [svc, url, secret, dir] = process.argv.slice(2);
const load = (f) => require(path.join(svc, f));
const sync = load('sync'), { LabelStore, SeitMemory } = load('store'), { Definitions } = load('defs'), { makeSigner } = load('labeler'), { loadKey } = load('sign'), { cycle } = load('app');
(async () => {
  const want = await sync.fetchDesired(url, secret);
  const store = new LabelStore(path.join(dir, 'labels.jsonl'), 'did:plc:llllllllllllllllllllllll');
  const defs = new Definitions(path.join(dir, 'definitionen.json'));
  const memory = new SeitMemory(path.join(dir, 'ruecknahmen.json'), store);
  const signer = makeSigner(store, loadKey(crypto.randomBytes(32).toString('hex')));
  const published = async () => new Set(['furry', 'dj', 'code-fuchs']);
  let r, signed = 0, rounds = 0, clock = Date.now();
  do {
    r = await cycle({ fetchDesired: async () => want, published, store, defs, memory, signer, sleep: async () => {}, now: () => clock });
    signed += r.signed; rounds++;
  } while (r.signed && rounds < 100);
  // zurückgespielte Webseite: alle „an“-Zeilen älter als ein Widerruf
  const before = signed;
  const gone = { ...want, liste: want.liste.map((x) => ({ ...x, soll: 'aus', seit: 3000 })) };
  const drain = async (w) => { let c, i = 0; do { c = await cycle({ fetchDesired: async () => w, published, store, defs, memory, signer, sleep: async () => {}, now: () => clock }); clock += 3600000; } while (c.signed && ++i < 100); return c; };
  await drain(gone);
  const old = await drain(want);
  const alt = { stale: old.stale, on: [...store.latest.values()].filter((x) => !x.neg && x.val === 'dj').length, before };
  let badSecret = '';
  try { await sync.fetchDesired(url, '00'.repeat(32)); } catch (e) { badSecret = e.message; }
  console.log(JSON.stringify({ rows: want.liste.length, fassung: want.fassung, defs: want.abzeichen.length, rejected: r.rejected, unknown: r.unknown, held: r.held, signed,
    neg: store.list.slice(0, signed).filter((x) => x.neg).length, dj: !!store.get('at://did:web:beispiel.de/app.bsky.actor.profile/self', 'dj'), badSecret, alt }));
})().catch((e) => { console.log(JSON.stringify({ fehler: String(e.message || e) })); process.exit(1); });
JS);
$out = (string)shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($tmp . '/dienst.js') . ' ' . escapeshellarg(realpath($svc)) . ' http://127.0.0.1:' . $port . '/labelsync.php ' . escapeshellarg($secret) . ' ' . escapeshellarg($tmp) . ' 2>&1');
proc_terminate($proc);
$r = json_decode((string)strrchr("\n" . trim($out), "\n"), true) ?: [];
$fails = 0; $n = 0;
function t(bool $ok, string $name): void { global $fails, $n; $n++; echo ($ok ? "ok   " : "FAIL ") . $name . "\n"; if (!$ok) $fails++; }
t(($r['rows'] ?? 0) === 1203, 'Dienst liest alle Seiten (1203 Zeilen)' . (isset($r['rows']) ? '' : ': ' . trim($out)));
t(($r['defs'] ?? 0) === 1 && ($r['fassung'] ?? 0) === lbl_fassung() && ($r['rejected'] ?? -1) === 0, 'Definition mit Umlauten angenommen, Fassung gleich');
t(($r['signed'] ?? 0) === 1203 && ($r['neg'] ?? 0) === 601 && ($r['dj'] ?? false) && ($r['unknown'] ?? -1) === 0 && ($r['held'] ?? -1) === 0, 'Dienst signiert: 602 an, 601 Rücknahmen');
t(($r['alt']['stale'] ?? 0) === 602 && ($r['alt']['on'] ?? -1) === 0, 'alter Stand der Webseite: 602 „an“ abgelehnt, nichts kommt wieder');
t(($r['badSecret'] ?? '') === 'HTTP 403', 'falsches Geheimnis: 403');
// zurückgespielte Webseite ganz ohne Zeilen: öffentliche Labels des Dienstes werden nachgetragen (echter queryLabels-Endpunkt, mehrere Seiten)
file_put_contents($tmp . '/abfrage.js', <<<'JS'
'use strict';
const path = require('node:path');
const [svc, dir] = process.argv.slice(2);
const load = (f) => require(path.join(svc, f));
const { LabelStore } = load('store'), { makeSigner } = load('labeler'), { loadKey } = load('sign'), { createServer } = load('app');
const store = new LabelStore(path.join(dir, 'abfrage.jsonl'), 'did:plc:llllllllllllllllllllllll');
const signer = makeSigner(store, loadKey('22'.repeat(32)));
const abc = 'abcdefghijklmnopqrstuvwxyz234567';
for (let i = 0; i < 230; i++) {
  const uri = `at://did:plc:${'q'.repeat(22)}${abc[i >> 5]}${abc[i % 32]}/app.bsky.actor.profile/self`;
  signer.sign({ uri, val: 'furry', neg: false, seit: 5 });
  if (i < 10) signer.sign({ uri, val: 'furry', neg: true, seit: 6 });
}
const { server } = createServer(store);
server.listen(0, '127.0.0.1', () => console.log(server.address().port));
JS);
$p2 = proc_open([$node, $tmp . '/abfrage.js', realpath($svc), $tmp], [1 => ['pipe', 'w'], 2 => ['file', $tmp . '/srv.log', 'a']], $pp);
$qport = (int)fgets($pp[1]);
$GLOBALS['__net_resolve'] = fn(string $h) => ['93.184.216.34'];
$GLOBALS['__net_http'] = function (string $m, string $url) use ($qport): array {
    $ch = curl_init(str_replace('https://labels.beispiel.de', 'http://127.0.0.1:' . $qport, $url));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_PROXY => '']);
    $b = (string)curl_exec($ch);
    return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'headers' => [], 'body' => $b];
};
lbl_q('DELETE FROM lbl_badge');
$k = lbl_nachtragen(null, 20);
t($k === 220 && (int)$db->query("SELECT COUNT(*) FROM lbl_badge WHERE state = 'on' AND sent_at > 0 AND seit > 0")->fetchColumn() === 220, "Nachtragen für alle Konten: $k von 220 gültigen, 10 widerrufene nicht");
proc_terminate($p2);
echo $fails ? "$fails von $n fehlgeschlagen\n" : "Alle $n Tests bestanden\n";
exit($fails ? 1 : 0);
