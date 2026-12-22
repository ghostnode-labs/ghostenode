<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🤖 GhostBot – was der Bot kann und wie man ihn auf Discord, GhostChat (Matrix) und Telegram benutzt. Öffentlich, nur Text und Links.
 * Befehlsliste: assets/data/ghostbot-commands.json (Kopie von node_discord/docs/commands.json); 18+-Befehle werden nie gezeigt.
 * Einstellungen: ghostbot_discord_invite, ghostbot_telegram_bot, matrix_host (inc/modules/ghostbot.php). Einen Status je Plattform liefert
 * der Bot nicht an die Webseite – deshalb steht hier keiner.
 * <title>GhostBot · GhostNode</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/ghostbot.php';
auth_require_setup();
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$groups = ghostbot_command_groups();
$mx = ghostbot_matrix_info();
$tg = ghostbot_telegram_bot();
$invite = ghostbot_discord_invite();
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>GhostBot · GhostNode</title>
<meta name="description" content="GhostBot für Discord, GhostChat (Matrix) und Telegram: was er kann, wie du ihn einlädst und wo er arbeitet.">
<?php echo emoji_favicon('ghostbot'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
.gb-wrap { padding-top: 20px; padding-bottom: 60px; }
.gb-eyebrow { color: var(--accent-cyan); font-size: .75rem; letter-spacing: 3px; font-weight: 700; }
.gb-wrap h1 { font-size: clamp(1.5rem, 3vw, 2.2rem); letter-spacing: 2px; overflow-wrap: anywhere; }
.gb-lead { color: var(--text-muted); max-width: 70ch; line-height: 1.55; margin: 8px 0 18px; }
.gb-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; }
.gb-grid > .gb-card { grid-column: span 2; }
.gb-grid > .gb-card.sz-s { grid-column: span 1; } .gb-grid > .gb-card.sz-l { grid-column: span 3; } .gb-grid > .gb-card.sz-xl { grid-column: 1 / -1; }
@media (max-width: 1100px) { .gb-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .gb-grid > .gb-card.sz-l, .gb-grid > .gb-card.sz-xl { grid-column: 1 / -1; } .gb-grid > .gb-card.sz-m { grid-column: span 1; } }
@media (max-width: 640px) { .gb-grid { grid-template-columns: minmax(0, 1fr); } .gb-grid > .gb-card, .gb-grid > .gb-card[class*="sz-"] { grid-column: 1 / -1 !important; } }
.gb-card { min-width: 0; margin: 0; background: var(--panel-bg); border: 1px solid var(--border-color); border-radius: 10px; padding: 18px 20px; backdrop-filter: none; }
.gb-card h2 { font-size: 1rem; letter-spacing: 1px; color: var(--accent-cyan); margin: 0 0 10px; overflow-wrap: anywhere; }
.gb-card p, .gb-card li { line-height: 1.55; font-size: .92rem; }
.gb-card p { margin: 0 0 8px; } .gb-card ul { margin: 0 0 8px; padding-left: 20px; }
.gb-card a { color: var(--accent-cyan); text-decoration: underline; text-underline-offset: 3px; }
.gb-card a.gb-btn { display: inline-flex; align-items: center; min-height: 44px; padding: 0 16px; border: 1px solid var(--accent-cyan); border-radius: 8px; text-decoration: none; font-weight: 700; margin-top: 6px; }
.gb-card code { font-family: var(--font-mono, monospace); font-size: .85rem; overflow-wrap: anywhere; }
.gb-muted { color: var(--text-muted); font-size: .8125rem; }
.gb-tag { display: inline-block; font-size: .75rem; font-weight: 700; letter-spacing: .5px; border: 1px solid var(--accent-gold); color: var(--accent-gold); border-radius: 6px; padding: 2px 8px; margin: 0 0 8px; }
.gb-cmds { list-style: none; padding: 0 !important; margin: 0; display: grid; gap: 6px; }
.gb-cmds li { display: grid; grid-template-columns: minmax(7em, auto) 1fr; gap: 4px 12px; align-items: baseline; }
.gb-cmds code { color: var(--accent-gold); }
@media (max-width: 640px) { .gb-cmds li { grid-template-columns: 1fr; } }
</style>
</head>
<body>
<main class="wrapper gb-wrap" id="main">
    <div class="gb-eyebrow">GHOST NODE // GHOSTBOT</div>
    <h1>GhostBot</h1>
    <p class="gb-lead">Ein Bot, drei Orte: Discord, GhostChat (Matrix) und Telegram. Er bringt GhostNode, VRChat, Level, Musik und Werkzeuge in deinen Chat – ohne Tracking, auf unseren eigenen Servern.</p>

    <div class="gb-grid nx-masonry">
        <section class="gb-card sz-m" id="discord">
            <h2>Discord</h2>
            <p>Hier kann GhostBot alles: Slash-Befehle, Level, Moderation, Musik, Umfragen, Tickets und mehr (siehe Liste unten).</p>
            <ul>
                <li>Auf dem GhostNode-Server ist er schon da – tippe <code>/hilfe</code>.</li>
                <li>Server-Verwaltung erreichst du über das Bot-Dashboard mit deiner GhostID.</li>
            </ul>
            <a class="gb-btn" href="<?= $h($invite) ?>" target="_blank" rel="noopener noreferrer">Zum Discord-Server</a>
            <p class="gb-muted">Discord ist ein US-Dienst (CLOUD Act) und nur ein optionaler Weg zum Bot.</p>
        </section>

        <section class="gb-card sz-m" id="matrix">
            <h2>GhostChat (Matrix)</h2>
            <?php if ($mx['configured']): ?>
            <p>Lade <code>@ghostbot</code> in einen Raum ein (Konto: <code><?= $h($mx['bot']) ?></code>), dann hört er dort auf seine Befehle.</p>
            <?php else: ?>
            <p>Lade <code>@ghostbot</code> in einen Raum ein, dann hört er dort auf seine Befehle.</p>
            <?php endif; ?>
            <ul>
                <li><b>Nicht in 18+-Räumen:</b> dort arbeitet GhostBot nie.</li>
                <li><b>Nicht in verschlüsselten Räumen:</b> er kann sie nicht mitlesen – GhostChat-Räume mit Ende-zu-Ende-Verschlüsselung bleiben für ihn geschlossen.</li>
                <li>Räume auf der Ausschluss-Liste des Servers werden ebenfalls übersprungen.</li>
            </ul>
            <p class="gb-muted">GhostChat läuft auf unserem eigenen Server; Anmeldung mit der GhostID.</p>
        </section>

        <section class="gb-card sz-m" id="telegram">
            <h2>Telegram</h2>
            <?php if ($tg !== ''): ?>
            <p>Der Bot heißt <a href="https://t.me/<?= $h($tg) ?>" target="_blank" rel="noopener noreferrer">@<?= $h($tg) ?></a>.</p>
            <?php else: ?>
            <p>Der Telegram-Bot ist hier noch nicht eingetragen.</p>
            <?php endif; ?>
            <span class="gb-tag">nur in freigegebenen Gruppen</span>
            <p>GhostBot antwortet in Telegram nur in Gruppen, die das Team vorher freigegeben hat. In allen anderen Gruppen und in Einzelchats schweigt er. Eine Gruppe freischalten lassen kannst du über das Rückmelde-Center.</p>
            <p class="gb-muted">Telegram ist ein Dienst im Ausland – nutze es nur, wenn du das möchtest.</p>
        </section>

        <section class="gb-card sz-m" id="regeln">
            <h2>Gilt überall</h2>
            <ul>
                <li>Jugendfrei: Der Bot liefert in den öffentlichen Räumen nur Inhalte für alle.</li>
                <li>Der Not-Aus der Webseite stoppt den Bot sofort.</li>
                <li>Er speichert nur, was ein Befehl braucht (z. B. dein Level) – nichts zum Tracken.</li>
                <li>Fragen und Wünsche: <a href="feedback.php">Rückmelde-Center</a>.</li>
            </ul>
        </section>

        <section class="gb-card sz-xl" id="befehle">
            <h2>Was GhostBot kann</h2>
            <p class="gb-muted">Die Slash-Befehle gelten auf Discord; einige davon gibt es auch auf GhostChat und Telegram. <code>/hilfe</code> zeigt dir immer, was an deinem Ort geht.</p>
        </section>
        <?php foreach ($groups as $key => [$ic, $title, $items]): ?>
        <section class="gb-card sz-m" id="befehle-<?= $h($key) ?>">
            <h2><?= gn_sym((string)$ic) ?> <?= $h($title) ?></h2>
            <ul class="gb-cmds">
                <?php foreach ($items as $name => $desc): ?>
                <li><code>/<?= $h($name) ?></code><span><?= gn_klar($h($desc)) ?></span></li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php endforeach; ?>
    </div>
</main>
<?php echo site_i18n_tags(); ?>
</body>
</html>
