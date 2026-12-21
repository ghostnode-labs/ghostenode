<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Erzeugt tools/tests/fixtures/sozapi/vectors.json – feste Testvektoren (Schlüssel, Körper, erwartete Signaturen) für die Server-Schnittstelle
 * GhostSocials ↔ Webseite (inc/modules/sozapi.php). Beide Seiten (Webseite: tools/tests/sozapi_test.php, GhostSocials/Rails: Etappe R1b) prüfen dieselbe Datei.
 *   php tools/sozapi-vectors.php > tools/tests/fixtures/sozapi/vectors.json
 * Die Schlüssel darin sind NUR Testwerte (nie ein echtes Geheimnis verwenden).
 * Regel (Kurzfassung für die Gegenseite): key = HKDF-SHA256(IKM = Geheimnis als Zeichenkette, Salz leer, info = Kontext, Länge 32);
 * sig = base64url ohne Auffüllung (HMAC-SHA256(key, ROHER Körper-Text)); Kontext „ghostsozials-to-site-v1“ signiert, was GhostSocials sendet,
 * „site-to-ghostsozials-v1“ signiert, was die Webseite sendet (Anfragen UND Antworten je nach Absender).
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../inc/modules/sozapi.php';

const V_NOW = 1800000000;
const V_SECRET = 'TEST-ONLY-vector-secret-ghostsozials-0123456789ABCDEFGHIJ';
const V_SECRET_PREV = 'TEST-ONLY-previous-secret-ghostsozials-0123456789ABCDEFG';
$kToSite = sozapi_key(V_SECRET, SOZAPI_CTX_TO_SITE);   // GhostSocials → Webseite
$kToSoz = sozapi_key(V_SECRET, SOZAPI_CTX_TO_SOZ);     // Webseite → GhostSocials
$pToSite = sozapi_key(V_SECRET_PREV, SOZAPI_CTX_TO_SITE);
$n = fn(int $i) => str_pad(dechex($i), 32, '0', STR_PAD_LEFT);
$j = 'sozapi_json';
$cases = [];
$req = function (string $name, array $body, string $key, string $kid, string $expect, array $extra = []) use (&$cases, $j) {
    $raw = $j($body);
    $cases[] = ['name' => $name, 'kind' => 'request', 'kid' => $kid, 'raw' => $raw, 'sig' => sozapi_sign($raw, $key), 'now' => V_NOW, 'expect' => $expect] + $extra;
};
$res = function (string $name, array $body, string $key, string $kid, string $reqN, string $reqAct, string $expect, int $code = 200) use (&$cases, $j) {
    $raw = $j($body);
    $cases[] = ['name' => $name, 'kind' => 'response', 'kid' => $kid, 'raw' => $raw, 'sig' => sozapi_sign($raw, $key), 'now' => V_NOW, 'expect' => $expect, 'request_n' => $reqN, 'request_act' => $reqAct, 'http' => $code];
};
// GhostSocials → Webseite (Anfragen, signiert mit „ghostsozials-to-site-v1“)
$req('request user.get', ['t' => 'q', 'act' => 'user.get', 'ts' => V_NOW, 'n' => $n(1), 'sub' => '42'], $kToSite, 'k1', 'ok');
$req('request gate.check adult', ['t' => 'q', 'act' => 'gate.check', 'ts' => V_NOW, 'n' => $n(2), 'sub' => '42', 'area' => 'adult'], $kToSite, 'k1', 'ok');
$req('request audit.write (Unicode + Schrägstriche im Körper)', ['t' => 'q', 'act' => 'audit.write', 'ts' => V_NOW, 'n' => $n(3), 'sub' => '42', 'action' => 'mod.suspend', 'target' => 'Konto https://ex.example/@müller', 'meta' => ['reason' => 'Spam ✓']], $kToSite, 'k1', 'ok');
$req('request club.list (R7)', ['t' => 'q', 'act' => 'club.list', 'ts' => V_NOW, 'n' => $n(30), 'after' => 0, 'limit' => 100], $kToSite, 'k1', 'ok');
$req('request club.events (R7)', ['t' => 'q', 'act' => 'club.events', 'ts' => V_NOW, 'n' => $n(31), 'club' => 7], $kToSite, 'k1', 'ok');
$req('request report.adult (R5d, only two integers)', ['t' => 'q', 'act' => 'report.adult', 'ts' => V_NOW, 'n' => $n(40), 'rid' => 900001, 'cnt' => 2], $kToSite, 'k1', 'ok');
$req('request signed with previous key (kid k0)', ['t' => 'q', 'act' => 'state.get', 'ts' => V_NOW, 'n' => $n(4)], $pToSite, 'k0', 'ok_prev');
$req('NEG wrong direction (signed with site-to-ghostsozials key)', ['t' => 'q', 'act' => 'user.get', 'ts' => V_NOW, 'n' => $n(5), 'sub' => '42'], $kToSoz, 'k1', 'bad_auth');
$req('NEG previous key under current kid', ['t' => 'q', 'act' => 'user.get', 'ts' => V_NOW, 'n' => $n(6), 'sub' => '42'], $pToSite, 'k1', 'bad_auth');
$req('NEG unknown kid', ['t' => 'q', 'act' => 'user.get', 'ts' => V_NOW, 'n' => $n(7), 'sub' => '42'], $kToSite, 'k9', 'bad_auth');
$req('NEG stale timestamp (now - 121)', ['t' => 'q', 'act' => 'user.get', 'ts' => V_NOW - 121, 'n' => $n(8), 'sub' => '42'], $kToSite, 'k1', 'stale');
$req('NEG future timestamp (now + 121)', ['t' => 'q', 'act' => 'user.get', 'ts' => V_NOW + 121, 'n' => $n(9), 'sub' => '42'], $kToSite, 'k1', 'stale');
$req('NEG type r instead of q', ['t' => 'r', 'act' => 'user.get', 'ts' => V_NOW, 'n' => $n(10), 'sub' => '42'], $kToSite, 'k1', 'bad_request');
$bad = $cases[0]; $bad['name'] = 'NEG body changed after signing'; $bad['raw'] .= ' '; $bad['expect'] = 'bad_auth'; $cases[] = $bad;
$rep = $cases[1]; $rep['name'] = 'NEG replay (send the case “request gate.check adult” a second time)'; $rep['expect'] = 'replay'; $rep['replay_of'] = 'request gate.check adult'; $cases[] = $rep;
// Webseite → GhostSocials: Anfragen der Webseite (signiert mit „site-to-ghostsozials-v1“) und die Antworten von GhostSocials (signiert mit „ghostsozials-to-site-v1“)
$req('site request user.changed (verify with site-to-ghostsozials key)', ['t' => 'q', 'act' => 'user.changed', 'ts' => V_NOW, 'n' => $n(20), 'sub' => '42', 'field' => 'ban'], $kToSoz, 'k1', 'site_request');
$res('GhostSocials response to user.changed', ['t' => 'r', 'n' => $n(20), 'ts' => V_NOW + 1, 'act' => 'user.changed', 'ok' => true], $kToSite, 'k1', $n(20), 'user.changed', 'ok');
$res('NEG response with other nonce', ['t' => 'r', 'n' => $n(21), 'ts' => V_NOW + 1, 'act' => 'user.changed', 'ok' => true], $kToSite, 'k1', $n(20), 'user.changed', 'bad_response');
$res('NEG response for other act', ['t' => 'r', 'n' => $n(20), 'ts' => V_NOW + 1, 'act' => 'ping', 'ok' => true], $kToSite, 'k1', $n(20), 'user.changed', 'bad_response');
$res('NEG response signed with wrong direction key', ['t' => 'r', 'n' => $n(20), 'ts' => V_NOW + 1, 'act' => 'user.changed', 'ok' => true], $kToSoz, 'k1', $n(20), 'user.changed', 'bad_response');
$res('NEG response too old', ['t' => 'r', 'n' => $n(20), 'ts' => V_NOW - 500, 'act' => 'user.changed', 'ok' => true], $kToSite, 'k1', $n(20), 'user.changed', 'bad_response');
$res('NEG response ok=false', ['t' => 'r', 'n' => $n(20), 'ts' => V_NOW, 'act' => 'user.changed', 'ok' => false, 'error' => 'denied'], $kToSite, 'k1', $n(20), 'user.changed', 'bad_response');
$res('NEG response with other kid header', ['t' => 'r', 'n' => $n(20), 'ts' => V_NOW, 'act' => 'user.changed', 'ok' => true], $kToSite, 'k0', $n(20), 'user.changed', 'bad_response');
$req('site request club.sync (R7, verify with site-to-ghostsozials key)', ['t' => 'q', 'act' => 'club.sync', 'ts' => V_NOW, 'n' => $n(22), 'club' => 7, 'op' => 'upsert'], $kToSoz, 'k1', 'site_request');
$res('GhostSocials response to club.sync (R7)', ['t' => 'r', 'n' => $n(22), 'ts' => V_NOW + 1, 'act' => 'club.sync', 'ok' => true], $kToSite, 'k1', $n(22), 'club.sync', 'ok');
// R6b: account.alias (Webseite → GhostSocials, nur aus der Zentrale beim Umzug der Föderation) und die Antworten von GhostSocials
$req('site request account.alias (verify with site-to-ghostsozials key)', ['t' => 'q', 'act' => 'account.alias', 'ts' => V_NOW, 'n' => $n(24), 'sub' => '42', 'alias' => 'https://site.example/ap/u/natsuki', 'op' => 'set'], $kToSoz, 'k1', 'site_request');
$res('GhostSocials response to account.alias (linked)', ['t' => 'r', 'n' => $n(24), 'ts' => V_NOW + 1, 'act' => 'account.alias', 'ok' => true, 'linked' => true, 'actor' => 'https://social.example/users/natsuki', 'acct' => 'natsuki@social.example'], $kToSite, 'k1', $n(24), 'account.alias', 'ok');
$res('GhostSocials response to account.alias (not linked)', ['t' => 'r', 'n' => $n(25), 'ts' => V_NOW + 1, 'act' => 'account.alias', 'ok' => true, 'linked' => false], $kToSite, 'k1', $n(25), 'account.alias', 'ok');
// Antworten der Webseite auf GhostSocials-Anfragen (signiert mit „site-to-ghostsozials-v1“): so prüft GhostSocials sie
$res('site response to request user.get (verify with site-to-ghostsozials key)', ['t' => 'r', 'n' => $n(1), 'ts' => V_NOW, 'act' => 'user.get', 'ok' => true, 'found' => true, 'active' => true], $kToSoz, 'k1', $n(1), 'user.get', 'site_response');
$res('site response to club.list (R7, no members/rules in the answer)', ['t' => 'r', 'n' => $n(30), 'ts' => V_NOW, 'act' => 'club.list', 'ok' => true, 'clubs' => [['club' => 7, 'slug' => 'beispiel', 'name' => 'Beispiel', 'descr' => 'Ein Club', 'lang' => 'de', 'topic' => 'allgemein', 'url' => 'https://site.example/nexus.php?club=beispiel', 'avatar' => '', 'banner' => '', 'created' => 1799990000]], 'next' => null], $kToSoz, 'k1', $n(30), 'club.list', 'site_response');
$res('site response to club.events (R7)', ['t' => 'r', 'n' => $n(31), 'ts' => V_NOW, 'act' => 'club.events', 'ok' => true, 'eligible' => true, 'events' => [['event' => 3, 'title' => 'Treffen', 'descr' => '', 'starts' => 1800003600, 'ends' => 1800007200, 'place' => 'Welt A', 'status' => 'active', 'url' => 'https://site.example/nexus.php?club=beispiel&event=3']]], $kToSoz, 'k1', $n(31), 'club.events', 'site_response');
echo json_encode([
    'description' => 'GhostSocials <-> website server API test vectors. Keys are TEST ONLY. See tools/sozapi-vectors.php for the rules.',
    'version' => SOZAPI_VERSION,
    'now' => V_NOW,
    'window' => SOZAPI_WINDOW,
    'secret' => V_SECRET, 'kid' => 'k1', 'secret_prev' => V_SECRET_PREV, 'kid_prev' => 'k0',
    'hkdf' => ['hash' => 'sha256', 'salt' => '', 'length' => 32, 'ikm' => 'the secret string as is (UTF-8 bytes, NOT base64-decoded)',
               'info_ghostsozials_to_site' => SOZAPI_CTX_TO_SITE, 'info_site_to_ghostsozials' => SOZAPI_CTX_TO_SOZ,
               'key_ghostsozials_to_site_hex' => bin2hex($kToSite), 'key_site_to_ghostsozials_hex' => bin2hex($kToSoz), 'key_prev_ghostsozials_to_site_hex' => bin2hex($pToSite)],
    'signature' => 'base64url (no padding) of HMAC-SHA256(key, raw body text) in header X-GN-Sig; key id in header X-GN-Kid',
    'cases' => $cases,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
