<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔌 Claude-Konnektoren – Eingang für alle Adressen (Rewrite in .htaccess, Regeln in inc/modules/mcpconn.php):
 *   POST /mcp/social | /mcp/server | /mcp/medien | /mcp/aktionen | /mcp/mail   MCP (Streamable HTTP, JSON-RPC)          → ?r=mcp&e=…
 *   GET  /.well-known/oauth-protected-resource/mcp/{social|server|medien|aktionen|mail}  RFC 9728                    → ?r=prm&e=…
 *   GET  /.well-known/oauth-authorization-server/mcp                     RFC 8414 (Aussteller https://<domain>/mcp) → ?r=as
 *   POST /mcp/oauth/register (JSON) · GET /mcp/oauth/authorize (Zustimmung) · POST /mcp/oauth/token · POST /mcp/oauth/revoke
 * Die Seite ist eine Schnittstelle (nicht im Menü).
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/modules/mcpconn.php';

const MCC_BODY_MAX = ['social' => 15728640, 'server' => 65536, 'medien' => 65536, 'aktionen' => 16384, 'mail' => 131072];   // social: Bild als Base64 (≤ 10 MB) möglich; mail: Entwurf ≤ 20 000 Zeichen

$r = (string)($_GET['r'] ?? '');
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$send = function (int $status, $body, array $headers = []): void {
    http_response_code($status);
    header('Cache-Control: no-store'); header('Pragma: no-cache'); header('X-Content-Type-Options: nosniff');
    foreach ($headers as $k => $v) header($k . ': ' . $v);
    if (is_array($body)) { header('Content-Type: application/json; charset=utf-8'); echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
    elseif (is_string($body)) echo $body;
    exit;
};
$cors = function (): array {   // Metadaten/Token/Registrierung: öffentlich lesbar (keine Cookies, keine Geheimnisse)
    return ['Access-Control-Allow-Origin' => '*', 'Access-Control-Allow-Headers' => 'Authorization, Content-Type, MCP-Protocol-Version', 'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS'];
};
$oerr = fn(MccError $e) => ['error' => $e->err !== '' ? $e->err : 'invalid_request', 'error_description' => $e->getMessage()];

// ---------------------------------------------------------------- Metadaten
if ($r === 'as' || $r === 'prm') {
    if ($method === 'OPTIONS') $send(204, null, $cors());
    if ($r === 'as') $send(200, mcc_as_meta(), $cors());
    $ep = (string)($_GET['e'] ?? '');
    if (!mcc_ep_ok($ep)) $send(404, ['error' => 'not_found'], $cors());
    $send(200, mcc_prm($ep), $cors());
}

// ---------------------------------------------------------------- Registrierung (RFC 7591)
if ($r === 'register') {
    if ($method === 'OPTIONS') $send(204, null, $cors());
    if ($method !== 'POST') $send(405, ['error' => 'invalid_request', 'error_description' => 'POST erwartet.'], $cors() + ['Allow' => 'POST']);
    if (mcc_panic()) $send(503, ['error' => 'temporarily_unavailable', 'error_description' => 'Vorübergehend nicht verfügbar.'], $cors());
    $raw = (string)file_get_contents('php://input', false, null, 0, 16385);
    $j = strlen($raw) <= 16384 ? json_decode($raw, true) : null;
    if (!is_array($j)) $send(400, ['error' => 'invalid_client_metadata', 'error_description' => 'JSON-Objekt erwartet (höchstens 16 KB).'], $cors());
    try { $send(201, mcc_register($j), $cors()); }
    catch (MccError $e) { $send($e->status, $oerr($e), $cors()); }
    catch (Throwable $e) { error_log('mcpconn register: ' . $e->getMessage()); $send(500, ['error' => 'server_error'], $cors()); }
}

// ---------------------------------------------------------------- Token (form-urlencoded)
if ($r === 'token' || $r === 'revoke') {
    if ($method === 'OPTIONS') $send(204, null, $cors());
    if ($method !== 'POST') $send(405, ['error' => 'invalid_request', 'error_description' => 'POST erwartet.'], $cors() + ['Allow' => 'POST']);
    if (mcc_rate_over('tok|' . client_ip(), 60)) $send(429, ['error' => 'slow_down', 'error_description' => 'Zu viele Anfragen.'], $cors());
    if ($r === 'revoke') { try { mcc_revoke_token((string)($_POST['token'] ?? ''), (string)($_POST['client_id'] ?? '')); } catch (Throwable $e) { error_log('mcpconn revoke: ' . $e->getMessage()); } $send(200, [], $cors()); }
    try { $send(200, mcc_token($_POST), $cors()); }
    catch (MccError $e) { $send($e->status, $oerr($e), $cors() + ($e->status === 401 ? ['WWW-Authenticate' => 'Basic realm="mcp"'] : [])); }
    catch (Throwable $e) { error_log('mcpconn token: ' . $e->getMessage()); $send(500, ['error' => 'server_error'], $cors()); }
}

// ---------------------------------------------------------------- MCP-Endpunkte
if ($r === 'mcp') {
    $ep = (string)($_GET['e'] ?? '');
    if (!mcc_ep_ok($ep)) $send(404, ['error' => 'not_found']);
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if (!mcc_origin_ok($origin)) { audit('Claude-Konnektor: Herkunft abgelehnt', $ep . ' · ' . mb_substr($origin, 0, 100), 'security', ['id' => null, 'username' => '']); $send(403, ['error' => 'forbidden_origin']); }
    $ch = $origin !== '' ? ['Access-Control-Allow-Origin' => $origin, 'Vary' => 'Origin', 'Access-Control-Expose-Headers' => 'WWW-Authenticate, MCP-Protocol-Version'] : [];
    if ($method === 'OPTIONS') $send(204, null, $ch + ['Access-Control-Allow-Methods' => 'POST, OPTIONS', 'Access-Control-Allow-Headers' => 'Authorization, Content-Type, Accept, MCP-Protocol-Version, Mcp-Method, Mcp-Name', 'Access-Control-Max-Age' => '600']);
    // Not-Aus: nur ein harmloser Fehler – kein Hinweis auf Anmeldung, Werkzeuge oder Inhalte
    if (mcc_panic()) $send(503, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32000, 'message' => 'Vorübergehend nicht verfügbar.']], $ch + ['Retry-After' => '600']);
    // Anmeldung (vor allem anderen – Claude startet die Anmeldung nur über 401 + WWW-Authenticate)
    try { $ctx = mcc_auth($ep, (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '')); }
    catch (MccError $e) {
        if ($e->status === 401) $send(401, ['error' => $e->err !== '' ? $e->err : 'unauthorized', 'error_description' => $e->getMessage()], $ch + ['WWW-Authenticate' => mcc_www_auth($ep, $e->err, $e->err !== '' ? 'Token ungültig oder abgelaufen' : '')]);
        $send(403, ['error' => 'access_denied', 'error_description' => $e->getMessage()], $ch);
    }
    if (mcc_rate_over('use|' . $ctx['family'], 120)) $send(429, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32000, 'message' => 'Zu viele Anfragen – bitte kurz warten.']], $ch + ['Retry-After' => '60']);
    $len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($len > MCC_BODY_MAX[$ep]) $send(413, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Anfrage zu groß.']], $ch);
    $body = $method === 'POST' ? (string)file_get_contents('php://input', false, null, 0, MCC_BODY_MAX[$ep] + 1) : '';
    if (strlen($body) > MCC_BODY_MAX[$ep]) $send(413, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Anfrage zu groß.']], $ch);
    require_once __DIR__ . '/inc/modules/mcpconn_tools.php';
    $res = mcc_dispatch($ep, $ctx, ['method' => $method, 'body' => $body, 'headers' => [
        'content-type' => (string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''), 'accept' => (string)($_SERVER['HTTP_ACCEPT'] ?? ''),
        'mcp-protocol-version' => (string)($_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '')]]);
    http_response_code($res['status']);
    header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
    foreach ($ch + $res['headers'] as $k => $v) header($k . ': ' . $v);
    echo $res['body'];
    exit;
}

// ---------------------------------------------------------------- Zustimmungs-Seite
if ($r !== 'authorize') $send(404, ['error' => 'not_found']);
if (preg_match('#/mcp/oauth/authorize(\?|$)#', (string)($_SERVER['REQUEST_URI'] ?? ''))) {   // über die schöne Adresse gekommen → normale Adresse (relative Pfade für CSS & Formular)
    $q = $_GET; unset($q['r']);
    header('Location: ' . mcc_base() . '/mcpconn.php?' . http_build_query(['r' => 'authorize'] + $q), true, 302); exit;
}
require_once __DIR__ . '/inc/core/pages.php';
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");
header('Cache-Control: no-store');
header('Referrer-Policy: same-origin');   // nicht no-referrer: Chromium schickt sonst bei Formularen/POST „Origin: null“ → Herkunftsprüfung lehnt ab; nach außen geht weiterhin nichts
auth_require_setup();
$err = ''; $req = null;
$self = 'mcpconn.php?' . http_build_query(['r' => 'authorize'] + array_diff_key($_GET, ['r' => 1]));
$back = function (array $p) use (&$req): void { header('Location: ' . mcc_redirect_url($req['redirect'], $p, $req['state']), true, 302); exit; };
if (mcc_panic()) $err = 'Claude-Konnektoren sind gerade nicht verfügbar. Bitte später noch einmal versuchen.';
else {
    try { $req = mcc_check_authorize($_GET); }
    catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
    catch (MccError $e) {   // Rückleitung ist geprüft → Fehler an Claude
        $c = mcc_client((string)($_GET['client_id'] ?? ''));
        $req = ['redirect' => (string)$_GET['redirect_uri'], 'state' => mb_substr((string)($_GET['state'] ?? ''), 0, 500)];
        audit('Claude-Konnektor: Anfrage abgelehnt', ($c['name'] ?? '?') . ' – ' . $e->getMessage(), 'warn');
        $back(['error' => $e->err, 'error_description' => $e->getMessage()]);
    }
}
$u = current_user();
if ($req && !$u) { header('Location: admin.php?next=' . urlencode($self)); exit; }
if ($req && ($why = mcc_user_block($u, $req['endpoint'])) !== '') {
    audit('Claude-Konnektor: Zustimmung verweigert', $req['client']['name'] . ' → ' . MCC_ENDPOINTS[$req['endpoint']][1] . ' – ' . $why, 'warn');
    $err = $why; $req = null;
}
if ($req && $method === 'POST') {
    guard_post();   // angemeldet, eigene Herkunft, CSRF
    $nonce = (string)($_POST['nonce'] ?? '');
    $ok = $nonce !== '' && hash_equals((string)($_SESSION['mcc_nonce'] ?? ''), $nonce);
    unset($_SESSION['mcc_nonce']);
    if (!$ok) $err = 'Die Anfrage ist abgelaufen – bitte in Claude noch einmal „Verbinden“ wählen.';
    elseif (($_POST['do'] ?? '') === 'allow') $back(['code' => mcc_issue_code($req, $u)]);
    else { audit('Claude-Konnektor: Zustimmung abgelehnt', $req['client']['name'] . ' → ' . MCC_ENDPOINTS[$req['endpoint']][1], 'info'); $back(['error' => 'access_denied', 'error_description' => 'Abgelehnt.']); }
    $req = null;
}
$_SESSION['mcc_nonce'] = bin2hex(random_bytes(16));
?>
<!DOCTYPE html>
<html lang="de">
<head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>CLAUDE-KONNEKTOR · GHOST NODE</title>
<?php echo emoji_favicon('konnektor'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
.mcc-box{max-width:520px;margin:40px auto;background:var(--panel-bg);border:1px solid var(--border-color);padding:22px}
.mcc-box h1{font-size:1.2rem;margin:0 0 8px}.mcc-app{color:var(--accent-gold,#f3c262)}
.mcc-sc{list-style:none;padding:0;margin:14px 0}.mcc-sc li{padding:8px 0;border-bottom:1px solid var(--border-color)}.mcc-sc small{display:block;color:var(--text-muted);font-size:.8rem}
.mcc-btns{display:flex;gap:10px;margin-top:16px}.mcc-btns .btn{flex:1;text-align:center;min-height:44px}
.mcc-note{color:var(--text-muted);font-size:.8rem;margin-top:12px;line-height:1.5}.mcc-note a{color:var(--accent-cyan)}.mcc-err{color:#ff5d73}
.mcc-warn{border:1px solid #f3c262;padding:8px 10px;margin:10px 0;font-size:.85rem}.mcc-box code{font-size:.8rem;overflow-wrap:anywhere}
</style>
</head>
<body>
<div class="wrapper">
<div class="mcc-box">
<?php if ($err !== '' || !$req): ?>
    <h1>Claude-Konnektor</h1>
    <p class="mcc-err" role="alert"><?= gn_ui('warnung') ?> <?= e($err !== '' ? $err : 'Ungültige Anfrage.') ?></p>
    <p class="mcc-note">Wenn du aus Claude hierher geschickt wurdest: dort den Konnektor neu verbinden. <a href="index.php">Zur Startseite</a></p>
<?php else: $host = (string)parse_url($req['redirect'], PHP_URL_HOST); $loop = mcc_loopback($req['redirect']) !== null; $ep = $req['endpoint']; ?>
    <h1>Claude-Konnektor verbinden</h1>
    <p><span class="mcc-app" data-no-i18n><?= e($req['client']['name']) ?></span> <span class="muted small">(Name vom Client selbst angegeben)</span> möchte im Namen deines Kontos
        <b data-no-i18n><?= e($u['display_name'] ?: $u['username']) ?></b> auf <b><?= e(MCC_ENDPOINTS[$ep][0] . ' ' . MCC_ENDPOINTS[$ep][1]) ?></b> zugreifen.</p>
    <p class="mcc-note">Adresse: <code data-no-i18n><?= e($req['resource']) ?></code></p>
    <ul class="mcc-sc">
        <?php foreach ($req['scopes'] as $s): ?><li><?= str_ends_with($s, '.write') ? '✍️' : '👁' ?> <?= e(MCC_SCOPES[$s][1]) ?><small><?= e(MCC_SCOPES[$s][2]) ?></small></li><?php endforeach; ?>
    </ul>
    <?php if ($loop): ?><p class="mcc-warn"><?= gn_ui('warnung') ?> Rückleitung an ein Programm auf <b>diesem Rechner</b> (<code data-no-i18n><?= e($host) ?></code>, z. B. Claude Code). Erlaube das nur, wenn du die Verbindung gerade selbst gestartet hast.</p>
    <?php else: ?><p class="mcc-note">Rückleitung an <b data-no-i18n><?= e($host) ?></b>.</p><?php endif; ?>
    <?php if ($ep === 'mail'): ?><p class="mcc-warn">Claude kann damit <b>nur dein eigenes Postfach</b> lesen und durchsuchen (nie das Admin-Postfach) und – falls oben erlaubt – <b>Antwort-Entwürfe</b> im Ordner „Drafts“ anlegen. Claude <b>sendet nie</b>, löscht und verschiebt nichts und markiert nichts als gelesen; Entwürfe prüfst und sendest du selbst in SOGo.</p><?php endif; ?>
    <?php if ($ep === 'aktionen'): ?><p class="mcc-warn">Claude kann damit deinen Server lesen und <b>Änderungen anfragen</b> (feste Liste, kein freier Befehl). Jede Änderung wartet auf <b>deine</b> Freigabe in der Admin-App (Handy/Uhr) – Claude kann nie selbst freigeben.</p><?php endif; ?>
    <p class="mcc-note">Kein Zugriff auf Passwort, Einstellungen oder 18+-Bereiche. Zugriff gilt nur für diesen einen Endpunkt, läuft ohne Nutzung nach 30 Tagen ab und
        lässt sich jederzeit widerrufen: <a href="me.php?tab=privacy">Mein Profil → Datenschutz</a>. Jeder Aufruf wird protokolliert.</p>
    <form method="post" action="<?= e($self) ?>" class="mcc-btns">
        <?= csrf_field() ?>
        <input type="hidden" name="nonce" value="<?= e($_SESSION['mcc_nonce']) ?>">
        <button class="btn" name="do" value="deny">Ablehnen</button>
        <button class="btn btn-gold" name="do" value="allow">Erlauben</button>
    </form>
<?php endif; ?>
</div>
</div>
<?php echo site_i18n_tags(); ?>
</body>
</html>
