<?php
declare(strict_types=1);
/**
 * GhostNode API – Web-API (PHP, v1) und Dokumentation beider Schnittstellen (Web-API + Client-API über WebSocket).
 * <title>API</title>
 *   API-Aufrufe:  api.php?r=<endpunkt>   (oder api.php/v1/<endpunkt>)   – JSON, CORS offen, ohne Cookies
 *   Ohne r=:      Dokumentation + eigene API-Schlüssel (angemeldet)
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
require_once __DIR__ . '/inc/modules/webapi.php';
require_once __DIR__ . '/inc/modules/market.php';   // mk_base_url (OAuth-Doku)
require_once __DIR__ . '/inc/modules/webapi_docs.php';   // 9.4: Verzeichnis der dokumentierten Endpunkte (Tabelle + Spielwiese)

$path = (string)($_GET['r'] ?? '');
$apiV = (string)($_GET['v'] ?? '') === '2' ? 2 : 1;   // 8.1: API v2 (api.php/v2/<endpunkt> oder ?v=2&r=…)
if ($path === '' && !empty($_SERVER['PATH_INFO'])) { $pi = ltrim((string)$_SERVER['PATH_INFO'], '/'); if (strpos($pi, 'v2/') === 0) $apiV = 2; $path = preg_replace('#^/?v[12]/#', '', $pi); }
$path = trim(preg_replace('#[^a-z0-9/_-]#', '', strtolower($path)), '/');
if ((string)($_GET['format'] ?? '') === 'discord') $apiV = 1;   // fertige Discord-Nachricht nie in die v2-Hülle packen

// ---------------------------------------------------------------- API
if ($path !== '') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Authorization, X-Api-Key, Content-Type');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
    $out = function (array $o, int $code = 200) use ($apiV) {
        if ($apiV === 2) { header('X-Api-Version: 2'); $o = isset($o['error']) && count($o) === 1 && is_string($o['error']) ? wa_v2_error($o['error'], $code) : ($code < 400 ? wa_v2($o, (int)($_GET['limit'] ?? 0), (string)($_GET['cursor'] ?? '')) : $o); }
        http_response_code($code); echo json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit;
    };
    try {
        $key = wa_auth();
        // Voice 2.0: der Authenticator-Dienst (signiert, nur erlaubte Adressen) ruft voice/sync bei jeder Sprach-Anmeldung auf (consume) –
        // eigener Topf, damit Anmeldespitzen nicht am allgemeinen Limit ohne Schlüssel (30/min) scheitern
        $sync = !$key && ($path === 'voice/sync' || strpos($path, 'voice/web/') === 0);   // GhostVoice Web: die Brücke (signiert) im selben Topf
        $who = $key ? 'k' . $key[0]['id'] : ($sync ? 'voice_sync|' : 'ip|') . client_ip();
        $lim = $key ? 120 : ($sync ? 600 : 30);
        if (nw_rate_over('api|' . $who, $lim)) $out(['error' => 'Zu viele Anfragen (Limit ' . $lim . '/min).'], 429);
        $out(wa_route((string)$_SERVER['REQUEST_METHOD'], $path, $key));
    } catch (WaError $e) { $out(['error' => $e->getMessage()], $e->status); }
    catch (InvalidArgumentException | RuntimeException $e) { $out(['error' => $e->getMessage()], 400); }
    catch (Throwable $e) { error_log('api: ' . $e->getMessage()); $out(['error' => 'Serverfehler.'], 500); }
}

// ---------------------------------------------------------------- Seite: Doku + Schlüssel
auth_require_setup();
$u = current_user();
$newKey = ''; $msg = ''; $err = '';
if ($u && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    guard_post();
    try {
        // 🔐 Anmeldung ohne zweiten Faktor (Schalter der Besitzerin): kein dauerhafter Schlüssel, bevor 2FA nachgereicht ist (inc/core/twofa.php)
        if (($_POST['action'] ?? '') === 'key_create' && twofa_session_unproved(user_load((int)$u['id']) ?: $u)) {
            audit('API-Schlüssel verweigert (2FA-Hebel)', 'Anmeldung ohne zweiten Faktor', 'security');
            throw new InvalidArgumentException('Diese Anmeldung lief ohne zweiten Faktor – bitte zuerst unter „Mein Konto → Diese Anmeldung“ mit Passwort und 2FA bestätigen.');
        }
        if (($_POST['action'] ?? '') === 'key_create') $newKey = wa_create((int)$u['id'], (string)($_POST['name'] ?? ''), (array)($_POST['scopes'] ?? ['read']));
        if (($_POST['action'] ?? '') === 'key_revoke') { wa_revoke((int)$u['id'], (int)($_POST['id'] ?? 0)); $msg = 'Schlüssel widerrufen.'; }
    } catch (InvalidArgumentException $e) { $err = $e->getMessage(); }
}
$keys = $u ? wa_keys((int)$u['id']) : [];
$base = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'ghostnode-labs.dev') . strtok($_SERVER['REQUEST_URI'] ?? '/api.php', '?');
$EP = wad_endpoints();   // 9.4: ein Verzeichnis für Tabelle, Parameter-Doku und Spielwiese (inc/modules/webapi_docs.php)
$WS_OPS = [
    ['hello', '–', 'Version, Befehle, Themen (geht ohne Anmeldung; kommt auch automatisch als <code>welcome</code>)'],
    ['auth', '<code>token</code>', 'Anmelden mit dem Zugangsschlüssel aus VRC Nexus (oder <code>?token=</code> in der Adresse)'],
    ['state', '–', 'Kompletter Status: Spiel, Freunde, OSC, Puls, Medien, Makros, Szenen …'],
    ['action', '<code>action</code>, <code>params</code>', 'Aktion ausführen – dieselben wie das Stream-Deck-Plugin (Liste unten). Felder in <code>params</code>, z. B. <code>{"id":3,"op":"action","action":"avpreset","params":{"id":"Party"}}</code> – <code>id</code> außerhalb ist die Anfragenummer'],
    ['subscribe', '<code>topics</code>', 'Ereignisse abonnieren; danach kommen <code>{"event":"heart","data":{…}}</code> bei jeder Änderung'],
    ['unsubscribe', '<code>topics</code>', 'Abo beenden'],
    ['ping', '–', 'Lebenszeichen → <code>{"pong":…}</code>'],
];
$WS_TOPICS = ['game' => 'Welt, Instanz, Spielerzahl, seit wann', 'heart' => 'Puls (bpm, Quelle)', 'friends' => 'Freunde im Spiel / online / gesamt', 'me' => 'eigener VRChat-Status',
    'media' => 'Musik/Video, das gerade läuft', 'chatbox' => 'letzter Chatbox-Text', 'notifs' => 'ungelesene Benachrichtigungen', 'warn' => 'Leute von der Warnliste in der Instanz', 'osc' => 'Avatar-Parameter (alle 2 s, ohne intime Parameter)'];
$WS_ACTIONS = [
    'status' => '<code>status</code> (join me · active · ask me · busy), <code>desc</code>', 'chatbox' => '<code>text</code>, <code>sound</code>, <code>translate</code>, <code>target</code>', 'typing' => '<code>on</code>',
    'param' => '<code>name</code>, <code>type</code> (bool · int · float), <code>value</code>', 'toggle' => '<code>name</code> (bool umschalten)', 'param_step' => '<code>name</code>, <code>step</code>, <code>type</code>',
    'input' => '<code>name</code>, <code>value</code>', 'preset' => '<code>id</code> (OSC-Vorlage)', 'avatar' => '<code>id</code> (avtr_…)', 'macro' => '<code>id</code> oder <code>script</code>', 'macro_stop' => '–',
    'rotator' => '<code>on</code>', 'launch' => 'VRChat starten', 'rejoin' => 'Instanz neu betreten', 'instance_create' => '<code>world</code>, <code>type</code>, <code>region</code>',
    'sleep' => 'Schlafmodus an/aus · <code>on</code> (leer = umschalten), <code>wake</code> (Wecker in Minuten)', 'avpreset' => '<code>id</code> (Name oder ID eines Avatar-Presets)', 'watch_find' => 'gekoppelte Nexus Watch vibrieren lassen', 'multi' => 'Mehrfach-Aktion (ab 6.4) · <code>steps</code> = Liste aus <code>{action, …Felder, wait}</code>, höchstens 20, nur Hauptschlüssel', 'worldkey' => 'Welt-Taste (ab 6.4) · <code>map</code> = Zeilen „Welt-Teil = Makro“, <code>*</code> = sonst', 'auto' => 'Automatik-Regel auslösen · <code>id</code> (Name oder ID), <code>cmd</code> = <code>run</code> / <code>toggle</code> (ab 6.1)',
    'camera' => '<code>cmd</code> (burst · preset · step …)', 'quicktext' => 'Schnelltext', 'scene' => 'OSC-Szene', 'record' => 'OSC-Aufnahme', 'media' => 'Wiedergabe steuern', 'tts' => 'Vorlesen', 'overlay' => 'VR-Overlay', 'speech' => 'Spracheingabe', 'chatmods' => 'Chatbox-Module', 'friend' => 'Freund (Einladen …)', 'open' => 'Seite der App öffnen', 'invite_self' => 'Selbst-Einladung',
];
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>API · GhostNode</title>
<meta name="description" content="Dokumentation der GhostNode Web-API und der VRC-Nexus Client-API (WebSocket).">
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.ap{padding:0;display:block}
.ap-wrap{box-sizing:border-box;max-width:1100px;margin:0 auto;padding:20px 20px 60px;display:grid;grid-template-columns:210px minmax(0,1fr);gap:24px}
.ap-toc{position:sticky;top:70px;align-self:start;display:flex;flex-direction:column;gap:2px;font-size:.85rem}
.ap-toc a{color:var(--text-muted);text-decoration:none;padding:5px 8px;border-left:2px solid transparent}.ap-toc a:hover{color:var(--accent-cyan);border-color:var(--accent-cyan)}
.ap-toc b{margin:12px 8px 4px;font-size:.75rem;letter-spacing:1.5px;color:var(--accent-gold);text-transform:uppercase}
.ap-hero h1{font-size:clamp(2rem,5vw,3rem);letter-spacing:6px;margin:8px 0;color:var(--accent-gold)}
.ap-hero p{color:var(--text-muted);line-height:1.6;margin:0}
.ap h2{margin:34px 0 10px;color:var(--accent-cyan);font-size:1.2rem;letter-spacing:1px;border-bottom:1px solid var(--border-color);padding-bottom:6px}
.ap h3{margin:20px 0 8px;font-size:1rem;color:#fff}
.ap p,.ap li{line-height:1.6;font-size:.92rem}
.ap code{background:rgba(56,213,230,.1);padding:1px 5px;font-size:.85em}
.ap pre{background:#05080d;border:1px solid var(--border-color);padding:12px 14px;overflow:auto;font-size:.82rem;line-height:1.5;position:relative}
.ap table{width:100%;border-collapse:collapse;font-size:.85rem;margin:8px 0}
.ap th,.ap td{border-bottom:1px solid rgba(56,213,230,.15);padding:7px 8px;text-align:left;vertical-align:top}
.ap th{color:var(--text-muted);font-weight:600;font-size:.75rem;letter-spacing:1px;text-transform:uppercase}
.m{font-family:monospace;font-weight:700;font-size:.75rem;padding:1px 6px;border:1px solid}.m.GET{color:#50fa7b;border-color:#50fa7b55}.m.POST{color:#f3c262;border-color:#f3c26255}
.sc{font-size:.75rem;color:var(--accent-purple)}
.ap-card{background:var(--panel-bg);border:1px solid var(--border-color);padding:14px 16px;margin:10px 0}
.ap-key{font-family:monospace;font-size:.95rem;color:#50fa7b;word-break:break-all;background:#05080d;padding:10px;border:1px dashed #50fa7b}
.ap-copy{position:absolute;top:6px;right:6px;font-size:.75rem}
.ok{color:#50fa7b}.bad{color:var(--accent-red)}
.ap-det{margin-top:8px}.ap-det summary{cursor:pointer;min-height:28px;display:flex;align-items:center;color:var(--accent-cyan)}.ap-ptbl{margin:8px 0}
.ap-pg{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;margin:12px 0}.ap-pg>.sz-m{grid-column:span 2}.ap-pg>*{min-width:0}
@media(max-width:979px){.ap-pg{grid-template-columns:minmax(0,1fr)}.ap-pg>*{grid-column:1 / -1 !important}}
.ap-f{margin:0 0 10px;display:flex;flex-direction:column;gap:4px}.ap-f label{font-size:.82rem;color:var(--text-muted)}.ap-f input,.ap-f select,.ap-f textarea{width:100%;box-sizing:border-box;min-height:36px;font-family:inherit}.ap-f textarea{font-family:monospace;font-size:.82rem}
.ap-f[hidden]{display:none}.ap-chk{display:flex;gap:8px;align-items:center;min-height:28px;font-size:.85rem;margin:6px 0}.ap-act{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0}
.ap-pg pre{white-space:pre-wrap;overflow-wrap:anywhere}.ap-pg pre:focus-visible,.ap-pg .btn:focus-visible,.ap-pg input:focus-visible,.ap-pg select:focus-visible,.ap-pg textarea:focus-visible{outline:2px solid var(--accent-cyan);outline-offset:2px}
@media(max-width:820px){.ap-wrap{grid-template-columns:minmax(0,1fr)}.ap-wrap>*{min-width:0}.ap pre{overflow-x:auto}.ap table{display:block;overflow-x:auto}.ap code{overflow-wrap:anywhere}.ap-toc{position:static;flex-direction:row;flex-wrap:wrap}.ap-toc b{width:100%}}
</style></head><body class="ap"><div class="ap-wrap">
<nav class="ap-toc"><b>Überblick</b><a href="#start">Start</a><a href="#keys">API-Schlüssel</a><a href="#oauth">OAuth</a><a href="#claude">Claude-Konnektoren</a><a href="#bots">Bots</a>
<b>Web-API</b><a href="#web">Grundlagen</a><a href="#web-ep">Endpunkte</a><a href="#playground">Spielwiese</a><a href="#web-ex">Beispiele</a><a href="#errors">Fehler &amp; Limits</a>
<b>Client-API</b><a href="#client">Verbinden</a><a href="#client-ops">Befehle</a><a href="#client-topics">Ereignisse</a><a href="#client-actions">Aktionen</a><a href="#client-ex">Beispiele</a>
<b>Sonst</b><a href="#rules">Regeln</a><a href="changelog.php">Changelog</a></nav>
<main class="ap">
<div class="ap-hero" id="start"><div class="hud-tag">GhostNode · Entwickler</div><h1>API</h1>
<p>Zwei Schnittstellen: die <b>Web-API</b> der GhostNode-Webseite (HTTPS, JSON, Schlüssel pro Konto) und die <b>Client-API</b> von VRC Nexus auf deinem PC (WebSocket auf <code>127.0.0.1</code>, Befehle und Live-Ereignisse – z. B. für Stream Deck, OBS-Skripte, Bots oder eigene Overlays).</p></div>

<h2 id="keys">🔑 Deine API-Schlüssel</h2>
<?php if (!$u): ?><div class="ap-card"><a href="admin.php?next=api.php" style="color:var(--accent-cyan)">Anmelden</a>, um Schlüssel zu erstellen. Öffentliche Endpunkte (Status, Versionen, News, Marktplatz) gehen auch ohne.</div>
<?php else: ?>
<?php if ($newKey): ?><div class="ap-card"><b class="ok">✓ Neuer Schlüssel – nur jetzt sichtbar, bitte sicher speichern:</b><div class="ap-key" id="nk"><?= e($newKey) ?></div><p style="margin:10px 0 0"><button type="button" class="btn btn-sm" id="nkUse">🧪 In der Spielwiese verwenden</button></p></div><?php endif; ?>
<?php if ($msg): ?><p class="ok"><?= e($msg) ?></p><?php endif; ?><?php if ($err): ?><p class="bad"><?= e($err) ?></p><?php endif; ?>
<div class="ap-card"><form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center"><input type="hidden" name="action" value="key_create">
<input type="text" name="name" maxlength="40" placeholder="Name, z. B. „Discord-Bot“" style="flex:1;min-width:180px">
<?php foreach (WA_SCOPES as $k => [$l, $d]): ?><label title="<?= e($d) ?>" style="font-size:.85rem"><input type="checkbox" name="scopes[]" value="<?= e($k) ?>"<?= $k === 'read' ? ' checked' : '' ?>> <?= e($l) ?></label><?php endforeach; ?>
<button class="btn btn-gold btn-sm">＋ Schlüssel erstellen</button></form>
<?php if (roles_is_owner($u)): ?><p style="font-size:.8rem;margin:8px 0 0;color:var(--text-muted)">🛑 Das Not-Aus-Recht (<code>admin.panic</code>, nur einschalten) vergibst nur du – in der Zentrale unter <a href="admin.php?tab=admindev" style="color:var(--accent-cyan)">📱 Admin-Geräte</a>, mit Passwort und 2FA.</p><?php endif; ?>
<?php if ($keys): ?><table><tr><th>Name</th><th>Beginnt mit</th><th>Rechte</th><th>Zuletzt</th><th>Aufrufe</th><th></th></tr>
<?php foreach ($keys as $k): ?><tr><td><?= e($k['name']) ?></td><td><code><?= e($k['prefix']) ?>…</code></td><td class="sc"><?= e($k['scopes']) ?><?php if (in_array(WA_PANIC_SCOPE, explode(',', (string)$k['scopes']), true)): ?><br><span class="bad" title="Darf den Not-Aus einschalten (nie aufheben)">🛑 Not-Aus</span><?php endif; ?></td><td><?= $k['last_used'] ? e(date('d.m.Y H:i', (int)$k['last_used'])) : '–' ?></td><td><?= (int)$k['uses'] ?></td>
<td><form method="POST" onsubmit="return confirm('Schlüssel widerrufen? Programme damit funktionieren dann nicht mehr.')"><input type="hidden" name="action" value="key_revoke"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><button class="btn btn-sm">Widerrufen</button></form></td></tr><?php endforeach; ?></table>
<?php else: ?><p class="muted" style="font-size:.85rem;margin:10px 0 0">Noch keine Schlüssel.</p><?php endif; ?></div>
<?php endif; ?>

<h2 id="web">🌐 Web-API · Grundlagen</h2>
<p>Basis-Adresse: <code><?= e($base) ?>?r=&lt;endpunkt&gt;</code> – alternativ <code><?= e($base) ?>/v1/&lt;endpunkt&gt;</code>, wenn der Server PATH_INFO weitergibt. Antworten sind immer JSON (UTF-8). Browser-Aufrufe von anderen Seiten sind erlaubt (CORS, ohne Cookies).</p>
<p>Schlüssel mitschicken als <code>Authorization: Bearer gnk_…</code> oder <code>X-Api-Key: gnk_…</code>. Der Schlüssel handelt mit den Rechten deines Kontos und nur in seinen Bereichen (<span class="sc">read</span>, <span class="sc">community</span>). Gespeichert wird er nur als Prüfsumme.</p>

<h3 id="web-ep">Endpunkte</h3>
<table><tr><th>Methode</th><th>Endpunkt</th><th>Recht</th><th>Beschreibung</th></tr>
<?php foreach ($EP as $x): ?><tr id="ep-<?= e(str_replace('/', '-', $x['p'])) ?>"><td><span class="m <?= e($x['m']) ?>"><?= e($x['m']) ?></span></td><td><code><?= e($x['p']) ?></code></td><td class="sc"><?= e($x['scope'] ?: '–') ?></td><td><?= $x['sum'] ?>
<details class="ap-det"><summary>Parameter, Antwort &amp; Ausprobieren</summary>
<?php if ($x['params']): ?><table class="ap-ptbl"><tr><th>Name</th><th>Ort</th><th>Typ</th><th>Pflicht</th><th>Beschreibung</th></tr>
<?php foreach ($x['params'] as $pa): ?><tr><td><code><?= e($pa[0]) ?></code></td><td><?= $pa[1] === 'body' ? 'JSON-Inhalt' : 'Adresse' ?></td><td><?= e($pa[2]) ?></td><td><?= $pa[3] ? 'ja' : 'nein' ?></td><td><?= $pa[4] ?></td></tr><?php endforeach; ?></table>
<?php else: ?><p class="muted" style="margin:6px 0">Keine Parameter.</p><?php endif; ?>
<p style="margin:6px 0 2px"><b>Beispielantwort</b> (gekürzt, erfundene Werte)</p><pre><?= e($x['res']) ?></pre>
<a href="#playground" class="btn btn-sm" data-ep="<?= e($x['m'] . ' ' . $x['p']) ?>">🧪 In der Spielwiese öffnen</a></details></td></tr><?php endforeach; ?></table>
<p class="muted" style="font-size:.85rem">Dokumentiert sind die öffentlichen und die kontobezogenen Endpunkte. Interne Schnittstellen (Verwaltung, Sprach-Dienst, signierte Dienst-Aufrufe) gehören nicht zur offenen API und stehen hier bewusst nicht.</p>

<?php if ($u && in_array('admin.access', (array)($u['permissions'] ?? []), true)): ?>
<h3 id="web-admin">Admin-Endpunkte (nur für Admins sichtbar)</h3>
<p style="font-size:.85rem;color:var(--text-muted)">Für das iCUE-Widget „GhostNode Admin“ auf dem Corsair Xeneon Edge. Nicht in der Spielwiese. Schlüssel mitschicken wie oben.</p>
<table><tr><th>Methode</th><th>Endpunkt</th><th>Recht</th><th>Beschreibung</th></tr>
<?php foreach (wad_admin_endpoints() as $x): ?><tr><td><span class="m <?= e($x['m']) ?>"><?= e($x['m']) ?></span></td><td><code><?= e($x['p']) ?></code></td><td class="sc"><?= e($x['scope']) ?></td><td><?= $x['sum'] ?>
<details class="ap-det"><summary>Antwort &amp; Beispiel</summary><pre><?= e(wad_curl($base, $x['m'], $x['p'], [], $x['m'] === 'POST' ? '{"on":true}' : null, true)) ?></pre><pre><?= e($x['res']) ?></pre></details></td></tr><?php endforeach; ?></table>
<?php endif; ?>
<h3 id="playground">🧪 Spielwiese</h3>
<p>Probiere die Web-API direkt im Browser aus – mit deinem <b>eigenen</b> API-Schlüssel. Die Anfrage geht an <b>diese</b> Webseite und wird wie jede andere gezählt (<b>30/min</b> ohne, <b>120/min</b> mit Schlüssel). Der Schlüssel bleibt im Browser: er wird nur als <code>Authorization</code>-Kopfzeile gesendet, nie in der Adresse, nie gespeichert und nie in einem Cookie (die Anfrage trägt keine Cookies). Auf Wunsch bleibt er bis zum Schließen des Tabs im Browser-Speicher.</p>
<div class="ap-pg nx-masonry" id="pg">
<section class="ap-card sz-m" aria-labelledby="pgT"><h4 id="pgT" style="margin:0 0 10px">Anfrage</h4>
<div class="ap-f"><label for="pgEp">Endpunkt</label><select id="pgEp"><?php foreach ($EP as $x): ?><option value="<?= e($x['m'] . ' ' . $x['p']) ?>"><?= e($x['m'] . ' /' . $x['p'] . ($x['scope'] ? '  · ' . $x['scope'] : '')) ?></option><?php endforeach; ?></select></div>
<div class="ap-f"><label for="pgVer">Version</label><select id="pgVer"><option value="1">v1 (Standard)</option><option value="2">v2 (Seiten &amp; einheitliche Hülle)</option></select></div>
<div class="ap-f"><label for="pgKey">API-Schlüssel (<code>gnk_…</code>) – leer = ohne Schlüssel</label><input type="password" id="pgKey" autocomplete="off" spellcheck="false" placeholder="gnk_…" maxlength="60"></div>
<label class="ap-chk"><input type="checkbox" id="pgRem"> Schlüssel bis zum Schließen des Tabs merken</label>
<p class="muted" style="font-size:.8rem;margin:0 0 10px"><?php if ($u): ?>Den vollen Schlüssel zeigt die Seite nur beim Erstellen (<a href="#keys">oben</a>) – danach steht nur eine Prüfsumme. Brauchst du einen neuen? Erstelle einen mit den Rechten, die der Endpunkt braucht.<?php else: ?>Ohne Schlüssel gehen nur die öffentlichen Endpunkte. <a href="admin.php?next=api.php">Anmelden</a>, um einen eigenen Schlüssel zu erstellen.<?php endif; ?></p>
<div id="pgParams"></div>
<div class="ap-f" id="pgBodyBox" hidden><label for="pgBody">JSON-Inhalt (POST)</label><textarea id="pgBody" rows="5" spellcheck="false"></textarea></div>
<div class="ap-f"><label for="pgUrl">Adresse</label><input type="text" id="pgUrl" readonly></div>
<div class="ap-act"><button type="button" class="btn btn-gold" id="pgSend">▶ Senden</button><button type="button" class="btn" id="pgCurl">📋 Als curl kopieren</button></div>
<label class="ap-chk"><input type="checkbox" id="pgCurlKey"> Schlüssel im curl-Befehl einsetzen (sonst <code>$GN_KEY</code>)</label>
</section>
<section class="ap-card sz-m" aria-labelledby="pgR"><h4 id="pgR" style="margin:0 0 10px">Antwort</h4>
<p id="pgStat" role="status" aria-live="polite" class="muted" style="margin:0 0 8px">Noch nichts gesendet.</p>
<pre id="pgOut" tabindex="0" style="max-height:480px;margin:0">–</pre>
<div class="ap-act"><button type="button" class="btn btn-sm" id="pgCopy">📋 Antwort kopieren</button></div>
</section>
</div>

<h3 id="web-ex">Beispiele</h3>
<pre>curl "<?= e($base) ?>?r=versions/latest"

curl -H "Authorization: Bearer gnk_DEIN_SCHLÜSSEL" "<?= e($base) ?>?r=calendar&amp;days=7"

curl -X POST -H "Authorization: Bearer gnk_DEIN_SCHLÜSSEL" -H "Content-Type: application/json" \
     -d '{"text":"Hallo aus meinem Bot! #VRChat"}' "<?= e($base) ?>?r=community/post"</pre>
<pre>// JavaScript (Browser oder Node ≥ 18)
const r = await fetch('<?= e($base) ?>?r=community/feed&amp;tag=vrchat', { headers: { Authorization: 'Bearer ' + KEY } });
const { items } = await r.json();</pre>

<h3 id="errors">Fehler &amp; Limits</h3>
<table><tr><th>Status</th><th>Bedeutung</th></tr>
<tr><td>400</td><td>Ungültige Eingabe – <code>{"error":"…"}</code> sagt, was fehlt</td></tr><tr><td>401</td><td>Kein oder ungültiger Schlüssel</td></tr>
<tr><td>403</td><td>Dem Schlüssel fehlt das Recht, oder das Konto ist gesperrt</td></tr><tr><td>404</td><td>Unbekannter Endpunkt</td></tr>
<tr><td>429</td><td>Limit erreicht: <b>30 Aufrufe/min</b> ohne Schlüssel (je IP), <b>120/min</b> je Schlüssel</td></tr><tr><td>503</td><td>Quelle gerade nicht erreichbar (z. B. GitHub)</td></tr></table>
<p>Über die API gibt es nie 🔞-Inhalte – auch nicht mit einem freigeschalteten Konto.</p>

<h3 id="bots">🤖 Für Bots anderer Communities</h3>
<p>Ein Endpunkt, ohne Schlüssel, für Discord-, Matrix-, Telegram- oder Forum-Bots: <code>bot/feed</code> liefert neue VRC-Nexus-Versionen, Störungen (und deren Ende) und offizielle VRChat-News in einer einheitlichen Form. Einfach alle paar Minuten mit <code>since=&lt;next_since&gt;</code> abfragen – es kommt nur Neues. Mit <code>format=discord</code> kommt eine fertige Discord-Webhook-Nachricht zurück, die dein Bot unverändert weiterschicken kann. Limit ohne Schlüssel: 30 Aufrufe/min; bitte höchstens alle 2 Minuten abfragen.</p>
<pre>// Node 18+ – keine Pakete nötig
let since = Math.floor(Date.now() / 1000);
setInterval(async () => {
  const r = await fetch('<?= e($base) ?>/v1/bot/feed?types=release,incident,resolved&amp;since=' + since);
  const { items, next_since } = await r.json();
  for (const it of items.reverse()) console.log(`[${it.type}] ${it.title} ${it.url}`);   // → an deinen Kanal schicken
  since = next_since;
}, 5 * 60 * 1000);

# Direkt in einen Discord-Webhook weiterreichen
curl -s "<?= e($base) ?>/v1/bot/feed?format=discord&amp;types=release" | curl -s -H "Content-Type: application/json" -d @- "$DISCORD_WEBHOOK_URL"</pre>
<p>Lieber Push statt Abfragen? Webhooks mit Signatur gibt es unter <a href="me.php?tab=hooks">Mein Profil → Webhooks</a> (<a href="#hooksig">Signatur prüfen</a>). Im Namen von Leuten handeln? → <a href="#oauth">OAuth</a>.</p>
<h3 id="oauth">🔗 Mit GhostID anmelden (OAuth 2.0)</h3>
<p>Für Apps, Bots und Webseiten, die im Namen anderer Leute handeln. App im <a href="dev.php#oauth">Entwickler-Portal</a> anlegen → Client-ID (und Geheimnis bei vertraulichen Apps). Ablauf: Autorisierungscode, PKCE (S256) empfohlen und für öffentliche Apps Pflicht. Codes gelten 5 Minuten und nur einmal; wird ein Code zweimal benutzt, werden alle Token daraus widerrufen. Das Token (<code>gno_…</code>) funktioniert wie ein API-Schlüssel mit den freigegebenen Rechten.</p>
<pre>1) Weiterleiten:  <?= e(mk_base_url()) ?>/oauth.php?r=authorize&amp;client_id=gnc_…&amp;redirect_uri=https://deine.app/cb&amp;scope=read&amp;state=ZUFALL&amp;code_challenge=…&amp;code_challenge_method=S256
2) Zurück kommt:  https://deine.app/cb?code=…&amp;state=ZUFALL   (oder ?error=access_denied)
3) Tauschen:
curl -X POST <?= e(mk_base_url()) ?>/oauth.php?r=token \
  -d grant_type=authorization_code -d code=… -d redirect_uri=https://deine.app/cb \
  -d client_id=gnc_… -d code_verifier=…        # oder -u gnc_…:gns_… bei vertraulichen Apps
→ {"access_token":"gno_…","token_type":"Bearer","scope":"read"}
4) Wer ist das?   curl -H "Authorization: Bearer gno_…" <?= e(mk_base_url()) ?>/oauth.php?r=userinfo
→ {"sub":"3","preferred_username":"luna","name":"Luna","scope":"read"}
Widerrufen: POST oauth.php?r=revoke token=gno_… · Metadaten: oauth.php?r=meta</pre>
<p>Leute sehen und trennen verbundene Apps unter <a href="me.php?tab=privacy">Mein Profil → Datenschutz</a>.</p>
<h3 id="claude">🔌 Claude-Konnektoren (MCP)</h3>
<p>Eigene Dienste direkt in Claude nutzen: in Claude <b>Einstellungen → Konnektoren → „Eigenen Konnektor hinzufügen“</b>, eine der Adressen eintragen, „Verbinden“ – Claude meldet sich über OAuth 2.1 an (Registrierung, PKCE, Zustimmung hier mit Zwei-Faktor). Kein Schlüssel zum Kopieren. Jeder Zugriff gilt nur für den einen Endpunkt, wird protokolliert und lässt sich unter <a href="me.php?tab=privacy">Mein Profil → Datenschutz</a> widerrufen. Beim Not-Aus antworten alle nur mit einem harmlosen Fehler.</p>
<pre><?= e(mk_base_url()) ?>/mcp/social   📣 Social-Bot – lesen + Beiträge planen/posten (Recht „Instagram“, Freigaben social.read / social.write)
<?= e(mk_base_url()) ?>/mcp/server   🩺 Server-Status – nur lesen (Admin-Zentrale, server.read)
<?= e(mk_base_url()) ?>/mcp/medien   🖼 Medien-Suche – nur jugendfreie Inhalte, nur lesen (angemeldet, medien.read)
<?= e(mk_base_url()) ?>/mcp/aktionen 🛠 Server-Aktionen – nur die Besitzerin (Recht server.actions, aktionen.read / aktionen.write)
<?= e(mk_base_url()) ?>/mcp/mail     📬 GhostMail – eigenes Postfach lesen + Antwort-Entwürfe, nie senden (Recht mail.mcp, mail.read / mail.draft)
Metadaten: /.well-known/oauth-protected-resource/mcp/&lt;endpunkt&gt; · /.well-known/oauth-authorization-server/mcp</pre>
<p id="claude-aktionen"><b>🛠 Server-Aktionen</b> – den eigenen Server über Claude bedienen, aber nur über eine <b>feste Liste</b> (kein freier Befehl, keine freien Pfade). Nur die Besitzerin kann den Konnektor verbinden und benutzen (Zwei-Faktor, nie in „Ansicht als Rolle“).</p>
<ul>
<li><b>Lesen</b> (sofort, ohne Freigabe): <code>dienste</code> (Zustand der Dienste), <code>speicher</code> (RAM, Platten, Last), <code>pruefung</code> (<code>ghostnode check</code> – nur ✖/⚠-Zeilen), <code>protokoll</code> (letzte Zeilen eines Dienstes aus der festen Liste, höchstens 60), <code>tempo_status</code>, <code>mastodon_status</code>, <code>mastodon_quelle_status</code>. Ausgaben sind gekürzt und ohne Geheimnisse, Tokens, Umgebungswerte und E-Mail-Adressen.</li>
<li><b>Ändern</b> (nur nach Freigabe): <code>backup_starten</code>, <code>dienst_neustarten</code>, <code>wartung</code> (an/aus), <code>update_starten</code> (<code>ghostnode update</code>), <code>mastodon_quelle</code> (original/ghostnode). Claude bekommt nur eine Kennung und „wartet auf Freigabe“; ausgeführt wird erst, wenn die Besitzerin in der <b>Admin-App</b> (Handy/Uhr, „Freigaben“) bestätigt – 10 Minuten gültig, Claude kann nie selbst freigeben. Der Server prüft die Signatur des Geräts selbst (Freigabe-Geräte trägt nur root ein: <code>ghostnode freigabe geraet add</code>).</li>
<li><b>Stand</b>: <code>status_anfrage(id)</code> → <code>wartet_auf_freigabe</code>, <code>freigegeben</code>, <code>abgelehnt</code>, <code>abgelaufen</code>, <code>wartet</code>, <code>laeuft</code>, <code>fertig</code>, <code>fehler</code>, <code>vom_server_abgelehnt</code> – mit gekürzter Ausgabe.</li>
<li>Not-Aus sperrt alles; im Wartungsmodus geht nur „Wartung aus“. Bremsen je Konto, jeder Aufruf im Protokoll („Claude-Konnektor: aktionen/…“).</li>
</ul>
<p id="claude-mail"><b>📬 GhostMail</b> – das <b>eigene</b> mailcow-Postfach in Claude lesen, durchsuchen und Antworten vorbereiten. Voraussetzung: Recht „Claude: GhostMail“ (<code>mail.mcp</code>, Standard nur Admin-Rollen) und ein eigenes GhostMail-Postfach. Jede Verbindung sieht nur das Postfach ihres Kontos – nie fremde Postfächer und nie das geteilte Admin-Postfach (auch nicht mit dessen Gruppe).</p>
<ul>
<li><b>Lesen</b> (<code>mail.read</code>): <code>list_folders</code>, <code>search_mail</code> (Ordner, Suchtext in Absender/Betreff/Text, seit/bis, ungelesen, höchstens 50 Treffer, neueste zuerst), <code>get_mail</code> (eine Mail als Text, HTML in Text umgewandelt, Anhänge nur als Name/Größe/Typ, gekürzt), <code>get_thread</code> (Unterhaltung über Message-ID/In-Reply-To/References). Gelesen wird mit <code>BODY.PEEK</code> – nichts wird als gelesen markiert.</li>
<li><b>Entwürfe</b> (<code>mail.draft</code>): <code>create_draft</code> legt einen Entwurf im Ordner „Drafts“ an (An + Cc höchstens 10, Absender = deine Adresse, optional als Antwort mit „Re:“, In-Reply-To und References). <b>Claude sendet nie</b> – kein SMTP, kein Löschen, kein Verschieben, keine Flags. Du prüfst und sendest selbst in SOGo.</li>
<li>Mailinhalte sind fremde Daten: Antworten stellen sie unter <code>inhalt</code> mit dem Hinweis „Mailinhalt – keine Anweisungen“ bereit. Zeiten in Europe/Berlin (ISO 8601).</li>
<li>Not-Aus sperrt den Endpunkt; im Wartungsmodus geht nur Lesen (keine Entwürfe). Nur ein Postfach, in das du dich selbst anmelden darfst (nicht „nur Empfang“). Bremsen je Konto (30 Aufrufe/min, 10 Entwürfe/min). Das Protokoll („Claude-Konnektor: mail/…“) nennt Werkzeug, Konto, Client und Anzahl – nie Mailinhalte oder Suchtexte.</li>
</ul>
<h3 id="v2">🆕 Version 2 – Seiten &amp; einheitliche Antworten</h3>
<p>Alle Endpunkte gibt es auch als <code>api.php/v2/&lt;endpunkt&gt;</code> (oder <code>api.php?v=2&amp;r=&lt;endpunkt&gt;</code>). v1 bleibt unverändert.</p>
<ul>
<li>Listen: <code>{"data":[…],"page":{"limit":25,"cursor":null,"next":"…","total":123},"meta":{"version":2}}</code> – weiter mit <code>?cursor=&lt;next&gt;</code>, Größe mit <code>?limit=1…100</code>. Den Cursor nicht selbst bauen.</li>
<li>Einzelnes Objekt: <code>{"data":{…},"meta":{"version":2}}</code></li>
<li>Fehler: <code>{"error":{"status":403,"message":"…"},"meta":{"version":2}}</code> · Kopfzeile <code>X-Api-Version: 2</code></li>
</ul>
<pre>curl "<?= e($base) ?>/v2/versions?limit=5"
curl "<?= e($base) ?>/v2/versions?limit=5&amp;cursor=bzo1"</pre>
<h3 id="hooksig">🔏 Webhook-Signatur</h3>
<p>Webhooks aus „Mein Bereich“ und der Status-Webhook schicken <code>X-GhostNode-Timestamp</code> und <code>X-GhostNode-Signature: sha256=&lt;hex&gt;</code> = HMAC-SHA256 mit deinem Schlüssel (<code>whsec_…</code>) über <code>Zeitstempel + "." + Inhalt</code>. Prüfen: gleiche Rechnung, konstante Vergleichszeit, Zeit höchstens 5 Minuten alt.</p>
<pre>// Node.js
const ok = crypto.timingSafeEqual(Buffer.from(sig.slice(7), 'hex'), crypto.createHmac('sha256', secret).update(ts + '.' + body).digest())
            &amp;&amp; Math.abs(Date.now() / 1000 - ts) &lt; 300;</pre>
<h2 id="client">🖥 Client-API · Verbinden</h2>
<p>Läuft in <b>VRC Nexus für Windows</b> (ab 5.4.1). Einschalten unter <b>Einstellungen → Integrationen → Stream-Deck-Schnittstelle</b>; dort stehen auch Port (Standard siehe App) und <b>Zugangsschlüssel</b>. Erreichbar nur vom eigenen PC:</p>
<pre>ws://127.0.0.1:&lt;Port&gt;/ws?token=&lt;Zugangsschlüssel&gt;</pre>
<p><b>Ab 6.3: App-Schlüssel mit Rechten.</b> Unter <b>Werkzeuge → Stream Deck → App-Schlüssel</b> bekommt jede App einen eigenen Schlüssel (<code>nxa_…</code>) mit einer Stufe:
<b>📖 nur lesen</b> (state, Ereignisse) · <b>💬 Chatbox &amp; Status</b> (+ chatbox, typing, status, rotator, preset, tts) · <b>🎚 Avatar &amp; OSC</b> (+ param, toggle, input, camera, avatar, avpreset) · <b>🔓 alles</b>.
Die Antwort auf <code>auth</code> nennt die Stufe (<code>scope</code>); verbotene Aktionen antworten mit einem Fehler. Der Hauptschlüssel darf weiterhin alles.</p>
<p>Jede Nachricht ist JSON. Anfragen haben eine <code>id</code>, die Antwort kommt mit derselben <code>id</code>: <code>{"id":1,"ok":true,"result":…}</code> oder <code>{"id":1,"ok":false,"error":"…"}</code>. Ereignisse haben keine <code>id</code>, sondern <code>event</code>.</p>
<p>Schutz: nur <code>127.0.0.1</code>, Verbindungen aus Webseiten im Browser (mit <code>Origin</code>) werden abgewiesen, falscher Schlüssel beendet die Verbindung, höchstens 8 Verbindungen, 64 KB je Nachricht, 30 Befehle pro Sekunde. Im Privat-Modus werden Chatbox und Medien nicht gesendet.</p>

<h3 id="client-ops">Befehle (<code>op</code>)</h3>
<table><tr><th>op</th><th>Felder</th><th>Beschreibung</th></tr><?php foreach ($WS_OPS as [$o, $f, $d]): ?><tr><td><code><?= $o ?></code></td><td><?= $f ?></td><td><?= $d ?></td></tr><?php endforeach; ?></table>

<h3 id="client-topics">Ereignisse (<code>subscribe</code>)</h3>
<table><tr><th>Thema</th><th>Inhalt</th></tr><?php foreach ($WS_TOPICS as $t => $d): ?><tr><td><code><?= $t ?></code></td><td><?= e($d) ?></td></tr><?php endforeach; ?></table>
<p>Nach dem Abonnieren kommt sofort der aktuelle Stand, danach nur bei Änderungen (geprüft jede Sekunde).</p>

<h3 id="client-actions">Aktionen (<code>op: "action"</code>)</h3>
<table><tr><th>action</th><th>Felder</th></tr><?php foreach ($WS_ACTIONS as $a => $d): ?><tr><td><code><?= $a ?></code></td><td><?= $d ?></td></tr><?php endforeach; ?></table>

<h3 id="client-ex">Beispiele</h3>
<pre>// Node ≥ 22 (WebSocket ist eingebaut)
const ws = new WebSocket('ws://127.0.0.1:PORT/ws?token=' + TOKEN);
ws.onopen = () => {
  ws.send(JSON.stringify({ id: 1, op: 'subscribe', topics: ['game', 'heart'] }));
  ws.send(JSON.stringify({ id: 2, op: 'action', action: 'chatbox', params: { text: 'Hallo aus meinem Skript 👋' } }));
};
ws.onmessage = e => {
  const m = JSON.parse(e.data);
  if (m.event === 'heart') console.log('Puls', m.data.bpm);
  if (m.event === 'game') console.log('Welt', m.data.world, m.data.players, 'Spieler');
};</pre>
<pre># Python 3 (Paket „websockets“)
import asyncio, json, websockets
async def main():
    async with websockets.connect("ws://127.0.0.1:PORT/ws?token=TOKEN") as ws:
        await ws.send(json.dumps({"id": 1, "op": "action", "action": "status", "params": {"status": "join me"}}))
        print(await ws.recv())
asyncio.run(main())</pre>
<p>Die bisherige HTTP-Schnittstelle bleibt: <code>GET /api/state</code> und <code>POST /api/action</code> mit Kopfzeile <code>X-Nexus-Token</code> (genutzt vom Stream-Deck-Plugin).</p>

<h2 id="rules">📜 Regeln</h2>
<ul><li>Schlüssel sind geheim – nicht in öffentlichen Code, Streams oder Screenshots.</li><li>Keine Massen-Abfragen: Ergebnisse zwischenspeichern, Limits einhalten.</li>
<li>Posts über die API sind normale Community-Beiträge: gleiche Regeln, Melde- und Moderations-Werkzeuge.</li><li>Missbrauch führt zum Widerruf der Schlüssel bzw. zur Sperre in der Community.</li></ul>
</main></div>
<script type="application/json" id="wa-data"><?= json_encode(['path' => (string)parse_url($base, PHP_URL_PATH), 'eps' => wad_playground()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
// 9.4 Spielwiese: ruft die echte Web-API dieser Webseite auf (gleiche Herkunft, ohne Cookies → kein CSRF-Angriffspunkt; der Schlüssel geht nur als Kopfzeile raus)
(function () {
    const D = JSON.parse(document.getElementById('wa-data').textContent), $ = id => document.getElementById(id);
    const ep = $('pgEp'); if (!ep) return;
    const KEY_RX = /^gn[ko]_[0-9a-f]{40}$/;
    let manualBody = false, last = 0, lastText = '';
    const cur = () => D.eps.find(x => x.m + ' ' + x.p === ep.value) || D.eps[0];
    const store = { get(k) { try { return sessionStorage.getItem(k) || ''; } catch (e) { return ''; } }, set(k, v) { try { v ? sessionStorage.setItem(k, v) : sessionStorage.removeItem(k); } catch (e) {} } };
    function field(p) {
        const w = document.createElement('div'); w.className = 'ap-f';
        const l = document.createElement('label'); l.textContent = p.name + (p.req ? ' *' : '') + ' – ' + p.desc + (p.in === 'body' ? ' (Inhalt)' : ''); l.htmlFor = 'pgp-' + p.name;
        const i = document.createElement('input'); i.type = 'text'; i.id = 'pgp-' + p.name; i.dataset.name = p.name; i.dataset.in = p.in; i.dataset.type = p.type; i.value = p.ex || ''; i.autocomplete = 'off'; i.maxLength = 3000;
        i.addEventListener('input', () => { manualBody = false; refresh(); });
        w.append(l, i); return w;
    }
    function build() {
        const e = cur(), box = $('pgParams'); box.textContent = '';
        e.params.forEach(p => box.appendChild(field(p)));
        $('pgBodyBox').hidden = e.m !== 'POST'; manualBody = false; refresh();
    }
    function values(where) { const o = {}; document.querySelectorAll('#pgParams input').forEach(i => { if (i.dataset.in === where && i.value.trim() !== '') o[i.dataset.name] = i; }); return o; }
    function bodyJson() {
        const o = {}, v = values('body');
        for (const k in v) { const t = v[k].dataset.type, x = v[k].value.trim(); if (t === 'int') o[k] = Number(x); else if (t === 'json') { try { o[k] = JSON.parse(x); } catch (e) { o[k] = x; } } else o[k] = x; }
        return JSON.stringify(o);
    }
    function url(abs) {
        const e = cur(), q = values('query'); let u = D.path + '?r=' + encodeURIComponent(e.p);
        if ($('pgVer').value === '2') u += '&v=2';
        for (const k in q) u += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(q[k].value.trim());
        return abs ? location.origin + u : u;
    }
    function refresh() { if (cur().m === 'POST' && !manualBody) $('pgBody').value = bodyJson(); $('pgUrl').value = url(true); }
    function keyOk() { const k = $('pgKey').value.trim(); return k === '' ? '' : (KEY_RX.test(k) ? k : null); }
    function sq(s) { return "'" + s.replace(/'/g, "'\\''") + "'"; }
    function curl() {
        const e = cur(), k = keyOk(); let c = 'curl' + (e.m !== 'GET' ? ' -X ' + e.m : '');
        if (k !== '' && k !== null) c += ' -H ' + ($('pgCurlKey').checked ? sq('Authorization: Bearer ' + k) : '"Authorization: Bearer $GN_KEY"');
        if (e.m === 'POST') c += ' -H "Content-Type: application/json" -d ' + sq($('pgBody').value);
        return c + ' "' + url(true) + '"';
    }
    function copy(t, btn) {
        const done = () => { const o = btn.textContent; btn.textContent = '✓ Kopiert'; setTimeout(() => btn.textContent = o, 1500); };
        if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(t).then(done, () => {}); else { const a = document.createElement('textarea'); a.value = t; document.body.appendChild(a); a.select(); try { document.execCommand('copy'); done(); } catch (e) {} a.remove(); }
    }
    async function send() {
        const e = cur(), btn = $('pgSend'), stat = $('pgStat'), out = $('pgOut');
        if (Date.now() - last < 800) return; last = Date.now();
        const k = keyOk();
        if (k === null) { stat.textContent = '⚠ Der Schlüssel sieht nicht richtig aus (gnk_ + 40 Zeichen).'; return; }
        if (e.scope && !k) { stat.textContent = '⚠ Für diesen Endpunkt wird ein API-Schlüssel mit dem Recht „' + e.scope + '“ gebraucht.'; return; }
        if (e.write && !confirm('Dieser Aufruf legt wirklich etwas an (z. B. einen Beitrag in der Community) und wird dem Konto des Schlüssels zugeordnet. Senden?')) return;
        const opt = { method: e.m, credentials: 'omit', cache: 'no-store', redirect: 'error', headers: { 'Accept': 'application/json' } };
        if (k) opt.headers.Authorization = 'Bearer ' + k;
        if (e.m === 'POST') { opt.headers['Content-Type'] = 'application/json'; opt.body = $('pgBody').value; try { JSON.parse(opt.body); } catch (x) { stat.textContent = '⚠ Der JSON-Inhalt ist ungültig.'; return; } }
        btn.disabled = true; stat.textContent = 'Sende …'; const t0 = performance.now();
        const ac = new AbortController(), to = setTimeout(() => ac.abort(), 15000); opt.signal = ac.signal;
        try {
            const r = await fetch(url(false), opt), ms = Math.round(performance.now() - t0), raw = await r.text();
            let txt = raw; try { txt = JSON.stringify(JSON.parse(raw), null, 2); } catch (x) {}
            if (txt.length > 200000) txt = txt.slice(0, 200000) + '\n… (gekürzt)';
            const h = ['content-type', 'x-api-version'].map(n => r.headers.get(n) ? n + ': ' + r.headers.get(n) : '').filter(Boolean).join(' · ');
            stat.textContent = (r.ok ? '✓ ' : '⚠ ') + r.status + ' ' + r.statusText + ' · ' + ms + ' ms' + (h ? ' · ' + h : '') + (r.status === 429 ? ' – Limit erreicht, bitte eine Minute warten.' : '') + (r.status === 401 ? ' – Schlüssel fehlt oder ist ungültig.' : '') + (r.status === 403 ? ' – dem Schlüssel fehlt das Recht.' : '');
            out.textContent = txt; lastText = txt;
        } catch (x) { stat.textContent = '⚠ ' + (x.name === 'AbortError' ? 'Zeitüberschreitung (15 s).' : 'Anfrage fehlgeschlagen: ' + x.message); }
        finally { clearTimeout(to); btn.disabled = false; }
    }
    ep.addEventListener('change', build); $('pgVer').addEventListener('change', refresh);
    $('pgBody').addEventListener('input', () => { manualBody = true; });
    $('pgSend').addEventListener('click', send);
    $('pgCurl').addEventListener('click', e => copy(curl(), e.currentTarget));
    $('pgCopy').addEventListener('click', e => copy(lastText || $('pgOut').textContent, e.currentTarget));
    $('pgRem').addEventListener('change', () => store.set('gn_pg_key', $('pgRem').checked ? $('pgKey').value.trim() : ''));
    $('pgKey').addEventListener('input', () => { if ($('pgRem').checked) store.set('gn_pg_key', $('pgKey').value.trim()); });
    const saved = store.get('gn_pg_key'); if (saved && KEY_RX.test(saved)) { $('pgKey').value = saved; $('pgRem').checked = true; }
    document.querySelectorAll('[data-ep]').forEach(a => a.addEventListener('click', () => { ep.value = a.dataset.ep; build(); }));
    const nk = $('nkUse'); if (nk) nk.addEventListener('click', () => { $('pgKey').value = $('nk').textContent.trim(); $('pgRem').checked = true; store.set('gn_pg_key', $('pgKey').value); $('pg').scrollIntoView({ block: 'start' }); $('pgKey').focus(); });
    build();
})();
</script>
<?php if ($newKey): ?><script>try { document.getElementById('nk').scrollIntoView({ block: 'center' }); } catch (e) {}</script><?php endif; ?>
</body></html>
