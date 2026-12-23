<?php
/**
 * Discord – Einstieg (10.x „ein Bot“): Es gibt nur noch den GhostNode-Bot (node_discord ≥ 2.8). Der frühere eigene Website-Bot
 * (eigener Token, Interactions-Endpunkt, Cron) ist in ihn zusammengelegt; die Webseite hält keinen Bot-Token mehr.
 *  - discord.php                 → Discord-Dashboard des Bots (Anmeldung über botdash.php, signiertes Ticket)
 *  - discord.php?view=website    → Zusammenlegung: Übernahme der alten Einstellungen, Checkliste für den Betreiber, 18+-Not-Aus (Recht „discord.manage“)
 *  - discord.php?interactions    → bleibt harmlos erreichbar: PONG auf Pings, sonst „Dieser Bot wurde zusammengelegt“ (nur für die Person sichtbar)
 *  - discord.php?cron=…          → bleibt harmlos erreichbar: tut nichts mehr
 * <title>Discord</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/modules/botlink.php';

const DC_MERGED_MSG = 'Dieser Bot wurde mit dem GhostNode-Bot zusammengelegt. Bitte nutze die Befehle des GhostNode-Bots (z. B. /hilfe).';

// Discord ruft den alten Interactions-Endpunkt evtl. noch auf → harmlos antworten (Signatur weiter prüfen, wenn der alte Schlüssel bekannt ist)
if (isset($_GET['interactions'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Content-Type: text/plain; charset=utf-8'); exit("Zusammengelegt: Slash-Befehle laufen jetzt über den GhostNode-Bot (Gateway). Bitte die „Interactions Endpoint URL“ im Discord-Developer-Portal leeren.\n"); }
    $body = (string)file_get_contents('php://input', false, null, 0, 65536);
    $pub = setting('discord_pubkey', ''); $sig = (string)($_SERVER['HTTP_X_SIGNATURE_ED25519'] ?? ''); $ts = (string)($_SERVER['HTTP_X_SIGNATURE_TIMESTAMP'] ?? '');
    $ok = false;
    if ($pub !== '' && ctype_xdigit($pub) && strlen($pub) === 64 && ctype_xdigit($sig) && strlen($sig) === 128 && function_exists('sodium_crypto_sign_verify_detached') && abs(time() - (int)$ts) <= 600) {
        try { $ok = sodium_crypto_sign_verify_detached(hex2bin($sig), $ts . $body, hex2bin($pub)); } catch (Throwable $e) { $ok = false; }
    }
    if (!$ok) { http_response_code(401); exit('invalid request signature'); }
    $it = json_decode($body, true);
    $type = is_array($it) ? (int)($it['type'] ?? 0) : 0;
    header('Content-Type: application/json');
    if ($type === 1) exit(json_encode(['type' => 1]));
    if ($type === 4) exit(json_encode(['type' => 8, 'data' => ['choices' => []]]));
    exit(json_encode(['type' => 4, 'data' => ['content' => DC_MERGED_MSG, 'flags' => 64, 'allowed_mentions' => ['parse' => []]]], JSON_UNESCAPED_UNICODE));
}
// alte Cron-Adresse: nichts mehr zu tun (Begrüßung, Auto-Posts und geplante Nachrichten macht der Bot selbst)
if (isset($_GET['cron'])) {
    header('Content-Type: text/plain; charset=utf-8');
    exit("ok – zusammengelegt: Begrüßung, Auto-Posts und geplante Nachrichten macht jetzt der GhostNode-Bot. Diesen Cron-Aufruf bitte entfernen.\n");
}

auth_require_setup();
$view = (string)($_GET['view'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' && $view !== 'website') {
    header('Cache-Control: no-store');
    header('Location: botdash.php?go=1');
    exit;
}
// „Ansicht als Rolle“: der 18+-Not-Aus zählt nach dem echten Recht (Schutz geht immer)
$voOff = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['act'] ?? '') === 'nsfw_off' && vo_active()
    && in_array('discord.manage', user_load((int)current_user()['id'])['permissions'] ?? [], true);
if (!$voOff) require_permission('discord.manage');
$me = current_user();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    guard_post($voOff ? null : 'discord.manage');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $act = (string)($_POST['act'] ?? '');
    try {
        switch ($act) {
            case 'migrate':
                $r = botlink_migrate($me);
                $out = ['msg' => 'Übernommen: ' . $r['panels'] . ' Rollen-Knöpfe, ' . $r['autoposts'] . ' Auto-Posts, ' . $r['commands'] . ' eigene Befehle, ' . $r['scheduled'] . ' geplante Nachrichten' . ($r['welcome'] ? ', Begrüßung' : '') . '.'
                        . ($r['skipped'] ? ' Nicht übernommen: ' . implode('; ', array_slice($r['skipped'], 0, 5)) . '.' : '')];
                break;
            case 'status':
                $s = botlink_call('status', preg_match('/^\d{15,22}$/', setting('discord_guild', '')) ? ['guild' => setting('discord_guild', '')] : []);
                $out = ['msg' => 'Bot erreichbar (Version ' . mb_substr((string)($s['version'] ?? '?'), 0, 20) . ')' . (!empty($s['name']) ? ' – Server „' . mb_substr((string)$s['name'], 0, 80) . '“' : ' – noch kein Server für die Webseite gewählt') . '.'];
                break;
            case 'token_forget':
                discord_old_token_forget();
                audit('Discord: alter Website-Bot-Token gelöscht', '', 'security');
                $out = ['msg' => 'Der alte Token ist gelöscht.'];
                break;
            case 'nsfw_off':
                $r = botlink_nsfw_set(false, $me);
                $out = ['msg' => '18+ im Bot ist aus.' . ($r['pushed'] ? ' Der Bot hat es sofort übernommen.' : ' Der Bot übernimmt es spätestens in 2 Minuten.')];
                break;
            case 'nsfw_on':   // wieder erlauben nur mit Verified 18+ und NSFW-Recht (abschalten darf jede Person mit discord.manage)
                if (!botsso_nsfw18($me, true)) throw new RuntimeException('Wieder einschalten geht nur mit Verified 18+ und dem NSFW-Recht.');
                botlink_nsfw_set(true, $me);
                $out = ['msg' => '18+ im Bot ist wieder erlaubt (auf jedem Server bleibt es aus, bis es dort eingeschaltet wird).'];
                break;
            default:
                throw new RuntimeException('Unbekannte Aktion.');
        }
    } catch (Throwable $e) {
        http_response_code(400);
        $out = ['error' => $e->getMessage()];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$merged = botlink_merged();
$ready = botlink_ready();
$tokenLeft = discord_old_token_present();
$hadEndpoint = setting('discord_endpoint_ok', '') !== '' || setting('discord_pubkey', '') !== '';
$oldApp = setting('discord_app_id', '');
$pending = count(discord_scheduled());
$nsfwOn = botlink_nsfw_on();
$n18 = botsso_nsfw18($me);
$exp = botlink_export();
$cnt = ['panels' => count($exp['panels']), 'autoposts' => count($exp['autoposts']), 'cmds' => count((array)($exp['cmds']['custom'] ?? [])), 'scheduled' => $pending];
$step = function (bool $done, string $title, string $body): string { return '<li class="ob-step' . ($done ? ' ob-done' : '') . '"><b>' . ($done ? '✔ ' : '☐ ') . e($title) . '</b><div class="muted">' . $body . '</div></li>'; };
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Discord · ein Bot</title>
    <?php echo emoji_favicon('ghostchat'); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <style>
    .ob-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:16px;align-items:start}
    .ob-grid>.panel{grid-column:span 2;min-width:0}.ob-grid>.sz-xl{grid-column:1/-1}.ob-grid>.sz-s{grid-column:span 1}
    @media(max-width:1100px){.ob-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.ob-grid>.sz-s{grid-column:span 1}}
    @media(max-width:700px){.ob-grid{grid-template-columns:minmax(0,1fr)}.ob-grid>.panel,.ob-grid>.sz-s{grid-column:1/-1}}
    .ob-steps{list-style:none;margin:0;padding:0;display:flex;flex-direction:column;gap:10px}.ob-step{padding:10px 12px;border:1px solid var(--border-color);border-left-width:3px}
    .ob-step.ob-done{border-left-color:var(--accent-green,#51e57e)}.ob-step>b{display:block;margin-bottom:4px}.ob-msg{padding:10px 14px;border-left:3px solid var(--accent-gold)}
    .ob-row{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-top:10px}.ob-kv{display:grid;grid-template-columns:auto 1fr;gap:4px 14px}.ob-kv dt{color:var(--text-muted,#8696ab)}.ob-kv dd{margin:0;overflow-wrap:anywhere}
    code{overflow-wrap:anywhere}
    </style>
</head>
<body>
<?php auth_corner(); ?>
<div class="wrapper">
    <div class="nav-bar"><a href="botdash.php?go=1" class="nav-back">&larr; ZUM DISCORD-DASHBOARD</a></div>
    <header>
        <div class="hud-tag">Discord // ein Bot</div>
        <h1>Website-Bot zusammengelegt</h1>
        <p class="muted">Der frühere eigene Bot der Webseite (Slash-Befehle über den Interactions-Endpunkt, Rollen-Knöpfe, Begrüßung, Auto-Posts, Standard-Kanal) läuft jetzt im <a href="botdash.php?go=1">GhostNode-Bot</a>. Die Webseite hält keinen Bot-Token mehr; „In Discord teilen“, die Galerie und das Discord-Widget fragen den Bot über eine signierte Schnittstelle.</p>
    </header>
    <p class="ob-msg" id="obMsg" role="status" aria-live="polite" hidden></p>

    <div class="ob-grid">
        <section class="panel sz-xl">
            <div class="panel-title">Checkliste für den Betreiber</div>
            <ol class="ob-steps">
                <?php echo $step($ready, '1 · Bot mit der Webseite verbinden', 'Bot-Adresse und gemeinsamer Schlüssel unter <a href="botdash.php">Discord-Anmeldung</a> (Admin). ' . ($ready ? 'Erledigt.' : 'Noch offen – ohne das gehen Teilen, Widget und Übernahme nicht.')); ?>
                <?php echo $step($merged !== null, '2 · Einstellungen des Website-Bots übernehmen', 'Unten „Jetzt übernehmen“. Wiederholbar, ohne Doppelte; eine Sicherung bleibt in den Einstellungen (<code>discord_websitebot_backup</code>). 18+-Auto-Posts kommen pausiert an.'); ?>
                <?php echo $step(false, '3 · Interactions Endpoint URL leeren', 'Im <a href="https://discord.com/developers/applications" target="_blank" rel="noopener noreferrer">Discord-Developer-Portal</a> bei der Anwendung des alten Website-Bots' . ($oldApp !== '' ? ' (Anwendungs-ID <code>' . e($oldApp) . '</code>)' : '') . ' unter „General Information“ das Feld <b>Interactions Endpoint URL</b> leeren und speichern. War es dieselbe Anwendung wie der GhostNode-Bot, ist das Pflicht – sonst kommen Slash-Befehle nie beim Bot an.' . ($hadEndpoint ? ' <b>Der Endpunkt war eingetragen.</b>' : '')); ?>
                <?php echo $step(!$tokenLeft, '4 · Alten Token entfernen', $tokenLeft ? 'Auf der Webseite ist noch ein (verschlüsselter) Token des alten Website-Bots gespeichert. Unten löschen und danach im Developer-Portal unter „Bot → Reset Token“ einen neuen erzeugen, damit der alte nirgends mehr gilt (gilt nicht, wenn es dieselbe Anwendung wie der GhostNode-Bot war – dann den neuen Token nur dort in DISCORD_TOKEN eintragen).' : 'Kein alter Token mehr auf der Webseite. Falls der alte Bot eine eigene Anwendung war: dort „Reset Token“, damit der alte Wert ungültig wird.'); ?>
                <?php echo $step(false, '5 · GhostNode-Bot einladen, wo der alte war', 'Den GhostNode-Bot auf jeden Server holen, auf dem der alte Website-Bot war (Einladung im <a href="botdash.php?go=1">Discord-Dashboard</a>), seine Rolle über die verteilten Rollen schieben, dann den alten Bot vom Server entfernen. Rollen-Knöpfe, die der alte Bot gepostet hat, im Dashboard unter „Rollen &amp; Tickets“ neu posten.'); ?>
                <?php echo $step(false, '6 · Alten Cron-Aufruf entfernen', 'Der Aufruf <code>discord.php?cron=…</code> tut nichts mehr und kann aus dem Cron/Hoster entfernt werden.'); ?>
            </ol>
        </section>

        <section class="panel">
            <div class="panel-title">Übernahme</div>
            <dl class="ob-kv">
                <dt>Server</dt><dd><?php echo $exp['guild'] !== '' ? '<code>' . e($exp['guild']) . '</code>' : '–'; ?></dd>
                <dt>Rollen-Knöpfe</dt><dd><?php echo $cnt['panels']; ?></dd>
                <dt>Auto-Posts</dt><dd><?php echo $cnt['autoposts']; ?></dd>
                <dt>Eigene Befehle</dt><dd><?php echo $cnt['cmds']; ?></dd>
                <dt>Geplante Nachrichten</dt><dd><?php echo $cnt['scheduled']; ?></dd>
                <dt>Zuletzt übernommen</dt><dd><?php echo $merged ? e(date('d.m.Y H:i', (int)$merged['at'])) : 'noch nie'; ?></dd>
            </dl>
            <?php if ($merged && $merged['skipped']): ?><p class="muted">Nicht übernommen: <?php echo e(implode('; ', array_slice($merged['skipped'], 0, 8))); ?></p><?php endif; ?>
            <div class="ob-row"><button type="button" class="btn btn-gold" data-ob="migrate" <?php echo $ready ? '' : 'disabled'; ?>>Jetzt übernehmen</button><button type="button" class="btn btn-sm" data-ob="status" <?php echo $ready ? '' : 'disabled'; ?>>⟳ Bot prüfen</button></div>
        </section>

        <section class="panel sz-s">
            <div class="panel-title">Alter Token</div>
            <p class="muted"><?php echo $tokenLeft ? 'Noch gespeichert (verschlüsselt, wird nie angezeigt).' : 'Nicht mehr gespeichert.'; ?></p>
            <?php if ($tokenLeft): ?><button type="button" class="btn btn-danger" data-ob="token_forget" data-confirm="Alten Website-Bot-Token endgültig löschen?">Token löschen</button><?php endif; ?>
        </section>

        <section class="panel sz-s">
            <div class="panel-title">18+ im Bot</div>
            <p class="muted"><?php echo $nsfwOn ? 'Erlaubt – auf jedem Server trotzdem aus, bis es dort jemand mit Verified 18+ einschaltet.' : '<b>' . gn_ui('stopp') . ' Panik aktiv – 18+ ist überall aus:</b> Webseite (18+-Bereich), Nexus-Apps, Fernsteuerung, Voice und Bot (keine 18+-Bilder, keine 18+-Rollen, 18+-Auto-Posts pausiert).'; ?></p>
            <?php if ($nsfwOn): ?><button type="button" class="btn btn-danger" data-ob="nsfw_off" data-confirm="18+ im GhostNode-Bot überall sofort abschalten?"><?= gn_ui('stopp') ?> 18+ überall aus</button>
            <?php elseif ($n18): ?><button type="button" class="btn btn-sm" data-ob="nsfw_on" data-confirm="18+ im Bot wieder erlauben?">Wieder erlauben</button>
            <?php else: ?><p class="muted">Wieder erlauben kann nur ein Konto mit Verified 18+ und NSFW-Recht.</p><?php endif; ?>
        </section>
    </div>
</div>
<script>
(function () {
    var msg = document.getElementById('obMsg');
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-ob]'); if (!b) return;
        if (b.dataset.confirm && !confirm(b.dataset.confirm)) return;
        b.disabled = true;
        var fd = new FormData(); fd.append('act', b.dataset.ob);
        var t = document.querySelector('meta[name=csrf-token]'); if (t) fd.append('csrf', t.content);
        fetch('discord.php', { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } }).then(function (r) { return r.json().catch(function () { return { error: 'Fehler ' + r.status }; }); })
            .then(function (j) { msg.hidden = false; msg.textContent = j.error ? '⚠ ' + j.error : '✔ ' + j.msg; if (!j.error && b.dataset.ob !== 'status') setTimeout(function () { location.reload(); }, 1500); })
            .catch(function () { msg.hidden = false; msg.textContent = '⚠ Keine Verbindung.'; })
            .then(function () { b.disabled = false; });
    });
})();
</script>
</body>
</html>
