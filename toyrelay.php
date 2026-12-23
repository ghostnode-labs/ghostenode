<?php
/**
 * Briefkasten für die Spielzeug-Fernsteuerung der VRC-Nexus-App (Nexus ↔ Nexus über die User-ID).
 * Seit 3.1.1 (NSFW-Overhaul, Spez. 7 „jede NSFW-Anfrage serverseitig prüfen“): Senden und Abholen nur mit Nexus-Konto-Token,
 * das Konto muss Verified 18+ mit eingeschaltetem NSFW sein; abholen darf man nur den eigenen Briefkasten.
 * Zusätzlich prüft die App wie bisher (Freigabeliste, Gegenseite Verified 18+).
 *
 *   POST toyrelay.php?a=send  {"token", "to": "<64 hex>", "msg": "<Text, max. 6000 Zeichen>"}   → {"ok":true}
 *   POST toyrelay.php?a=poll  {"token", "to": "<64 hex>", "key": "<Briefkasten-Schlüssel>"}      → {"msgs":[…]}
 *   POST toyrelay.php?a=who   {"token"} + Kopf X-GhostNode-Live (nur der Live-Dienst auf dem Root-Server) → {"box":"<64 hex>","vrc_id":"usr_…"}
 *
 * 9.4: Absender legt der SERVER fest – „msg“ muss ein JSON-Objekt sein; ein mitgeschicktes „from“ wird verworfen und durch die
 * VRChat-ID des angemeldeten Nexus-Kontos ersetzt. Alle anderen Felder (z. B. ts, nonce, hmac der Partner-Signatur) gehen
 * unverändert durch – die Webseite prüft die Paar-Signatur nicht (Ende-zu-Ende zwischen den Apps). Bremse zusätzlich je Konto.
 *
 * „to“ ist ein Hash der VRChat-User-ID (die ID selbst steht nirgends). Lesen darf nur, wer beim ersten Abholen
 * den Briefkasten-Schlüssel gesetzt hat. Nachrichten verfallen nach 90 s. Keine Sitzung, keine Cookies, keine Datenbank.
 * 8.2: Web-Nexus (nexus.php, Aktionen nxp_toy_*) legt Befehle aus dem Browser über denselben Speicher (inc/modules/toybox.php)
 * in die Briefkästen – mit Webseiten-Anmeldung, Verified 18+ + NSFW bei jeder Anfrage und den Grenzen des Partner-Links.
 * <title>Nexus Toy-Relay</title>
 */
require_once __DIR__ . '/inc/core/jsonguard.php'; json_guard();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require_once __DIR__ . '/inc/modules/toybox.php';   // 8.2: gemeinsamer Briefkasten-Speicher (auch für Web-Nexus im Browser)
const TR_TTL = TB_TTL;
const TR_MAX_MSGS = TB_MAX_MSGS;
const TR_MAX_LEN = TB_MAX_LEN;
const TR_RATE = 300;          // Anfragen pro IP und Minute (Abholen 1×/s + Regler)
const TR_RATE_ACC = 240;      // 9.4: Anfragen pro Nexus-Konto und Minute

/** 9.4: Nachricht mit vom Server gesetztem Absender – null, wenn kein JSON-Objekt */
function tr_stamp(string $msg, string $from): ?string {
    $m = json_decode($msg, true);
    if (!is_array($m) || $m === [] || array_is_list($m)) return null;
    unset($m['from']);
    $m = ['from' => strtolower($from)] + $m;
    $out = json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return is_string($out) && strlen($out) <= TR_MAX_LEN + 200 ? $out : null;
}

function tr_out(array $o, int $code = 200): void { json_guard_clean(); http_response_code($code); echo json_encode($o, JSON_UNESCAPED_UNICODE); exit; }
function tr_dir(): string { return tb_dir(); }
/** Datei gesperrt öffnen, $fn darf den Inhalt ändern */
function tr_with(string $file, callable $fn) {
    $ok = false;
    $res = tb_with($file, $fn, $ok);
    if (!$ok) tr_out(['error' => 'Speicher nicht beschreibbar (Ordner data/).'], 500);
    return $res;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') tr_out(['error' => 'Nur POST.'], 405);
$dir = tr_dir();

// 8.2.1: Live-Dienst (apps/nexus-live) prüft ein Konto – nur mit dem gemeinsamen Schlüssel (GN_LIVE_SECRET), ohne IP-Bremse
$live_secret = (string)getenv('GN_LIVE_SECRET');
$is_live = ($_GET['a'] ?? '') === 'who' && strlen($live_secret) >= 32 && hash_equals(hash('sha256', $live_secret), hash('sha256', (string)($_SERVER['HTTP_X_GHOSTNODE_LIVE'] ?? '')));
if (($_GET['a'] ?? '') === 'who' && !$is_live) tr_out(['error' => 'Nur für den Live-Dienst.'], 403);

// Bremse pro IP
$ip = hash('sha256', 'tr|' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
$over = $is_live ? false : tr_with($dir . '/_rate_' . substr($ip, 0, 16) . '.php', function (array &$d) {
    $m = (int)floor(time() / 60);
    if (($d['m'] ?? 0) !== $m) $d = ['m' => $m, 'n' => 0];
    return ++$d['n'] > TR_RATE;
});
if ($over) tr_out(['error' => 'Zu viele Anfragen – kurz warten.'], 429);

$in = json_decode((string)file_get_contents('php://input', false, null, 0, 16000), true);
if (!is_array($in)) tr_out(['error' => 'JSON erwartet.'], 400);
$to = strtolower((string)($in['to'] ?? ''));
if (!preg_match('/^[0-9a-f]{64}$/', $to)) tr_out(['error' => 'Empfänger ungültig.'], 400);
$box = $dir . '/' . $to . '.php';
$a = (string)($_GET['a'] ?? '');

// Nexus-Konto: Verified 18+ und NSFW an – sonst keine Fernsteuerung über diese Webseite
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/nexusacct.php';
try { $acc = nx_auth((string)($in['token'] ?? '')); }
catch (Throwable $e) {
    // beim Bann abgemeldetes Gerät: für kurze Zeit ausschließlich „Stopp“ in den eigenen Briefkasten – nie dessen Inhalt
    if ($a === 'poll') {
        try { require_once __DIR__ . '/inc/modules/bans.php'; $v = ban_stop_vid((string)($in['token'] ?? '')); if ($v !== '' && hash_equals(tb_hash($v), $to)) tr_out(['msgs' => [ban_stop_msg($v)]]); }
        catch (Throwable $x) { error_log('toyrelay stop: ' . $x->getMessage()); }
    }
    tr_out(['error' => 'Fernsteuerung nur mit Nexus-Konto (Verified 18+, NSFW an) – bitte VRC Nexus aktualisieren und das Konto verbinden.'], 401);
}
if (!nx_nsfw_allowed($acc)) tr_out(['error' => 'Fernsteuerung nur mit „Verified 18+“ und eingeschaltetem NSFW.'], 403);
if (!$is_live && nw_rate_over('tr|' . strtolower((string)$acc['vrc_id']), TR_RATE_ACC)) tr_out(['error' => 'Zu viele Anfragen – kurz warten.'], 429);
if ($a === 'who') tr_out(['box' => hash('sha256', 'vrcnx-toy|' . strtolower((string)$acc['vrc_id'])), 'vrc_id' => strtolower((string)$acc['vrc_id'])]);   // 9.4: vrc_id für nexus-live (Absender serverseitig)
if ($a === 'poll' && !hash_equals(hash('sha256', 'vrcnx-toy|' . strtolower((string)$acc['vrc_id'])), $to)) tr_out(['error' => 'Nur der eigene Briefkasten.'], 403);

// ab und zu aufräumen (verwaiste Briefkästen nach 30 Tagen, Bremsen nach 1 Tag)
if (mt_rand(1, 200) === 1) foreach (glob($dir . '/*.php') ?: [] as $f) {
    $age = time() - (int)@filemtime($f);
    if ((strpos(basename($f), '_rate_') === 0 && $age > 86400) || $age > 30 * 86400) @unlink($f);
}

if ($a === 'send') {
    $msg = (string)($in['msg'] ?? '');
    if ($msg === '' || strlen($msg) > TR_MAX_LEN) tr_out(['error' => 'Nachricht leer oder zu lang.'], 400);
    if (!is_file($box)) tr_out(['error' => 'Empfänger hat die Fernsteuerung über diese Webseite nicht an.'], 404);
    $msg = tr_stamp($msg, (string)$acc['vrc_id']);   // 9.4: Absender = angemeldetes Konto, nie die Angabe des Clients
    if ($msg === null) tr_out(['error' => 'Nachricht muss ein JSON-Objekt sein – bitte VRC Nexus aktualisieren.'], 400);
    $tid = strtolower((string)(json_decode($msg, true)['to'] ?? ''));
    if (nx_uid_ok($tid) && hash_equals(tb_hash($tid), $to)) nx_contact_note(strtolower((string)$acc['vrc_id']), $tid, 'msg');   // Bezug für a=peer
    tr_with($box, function (array &$d) use ($msg) {
        $d['msgs'] = array_values(array_filter($d['msgs'] ?? [], fn($x) => ($x['t'] ?? 0) > time() - TR_TTL));
        $d['msgs'][] = ['t' => time(), 'm' => $msg];
        $d['msgs'] = array_slice($d['msgs'], -TR_MAX_MSGS);
    });
    tr_out(['ok' => true]);
}

if ($a === 'poll') {
    $key = (string)($in['key'] ?? '');
    if (strlen($key) < 32 || strlen($key) > 200) tr_out(['error' => 'Briefkasten-Schlüssel ungültig.'], 400);
    $res = tr_with($box, function (array &$d) use ($key) {
        $kh = hash('sha256', $key);
        if (empty($d['key'])) $d['key'] = $kh;                    // erster Abruf legt den Briefkasten an
        if (!hash_equals($d['key'], $kh)) return null;
        $out = array_values(array_map(fn($x) => $x['m'], array_filter($d['msgs'] ?? [], fn($x) => ($x['t'] ?? 0) > time() - TR_TTL)));
        $d['msgs'] = [];
        $d['seen'] = time();
        return $out;
    });
    if ($res === null) tr_out(['error' => 'Dieser Briefkasten gehört einer anderen App-Installation.'], 403);
    tr_out(['msgs' => $res]);
}

tr_out(['error' => 'Unbekannte Aktion.'], 400);
