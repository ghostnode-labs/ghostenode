<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/auth.php';
require_once __DIR__ . '/inc/modules/landing.php';
require_once __DIR__ . '/inc/modules/ghostlabels.php';
auth_require_setup();

// Projekte wie auf der Startseite und in docs/third-party.md. Bei GhostGames ist Wikidata die Datenquelle.
$services = [
    ['GhostID', 'Ein Konto für die Ghost-Dienste', 'Eigene Software'],
    ['GhostSocials', 'Beiträge im Fediverse', LANDING_SERVICES['social'][4]],
    ['GhostPictures', 'Fotos und Kunst teilen', LANDING_SERVICES['pixel'][4]],
    ['GhostChat', 'Direktnachrichten und Gruppen', 'Matrix (Synapse) · Element Web'],
    ['GhostCloud', 'Dateien, Kalender und Kontakte', LANDING_SERVICES['cloud'][4]],
    ['GhostPad', 'Gemeinsam Dokumente bearbeiten', LANDING_SERVICES['docs'][4]],
    ['GhostMail', 'E-Mails senden und empfangen', 'mailcow'],
    ['GhostDrop', 'Dateien per Link teilen', 'Eigene Software'],
    ['GhostVoice', 'Sprachkanäle für Gruppen', 'Mumble'],
    ['GhostServers', 'Gameserver verwalten', 'Pelican Panel · Wings'],
    ['GhostGames', 'Spiele entdecken', 'Eigene Software mit Daten aus Wikidata'],
    ['GhostBot', 'Bot für Matrix, Discord und Telegram', 'Eigene Software'],
];
$labels = lbl_conf() !== null;   // nur wenn eingerichtet
if ($labels) $services[] = ['GhostLabels', 'Freiwillige Abzeichen für Bluesky', 'Eigene Software'];
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Transparenz · GhostNode</title>
<?= emoji_favicon('suche') ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
.tr-page { padding-block: 24px 60px; line-height: 1.55; overflow-wrap: anywhere; }
.tr-page h1 { font-size: clamp(1.6rem, 3vw, 2.25rem); }
.tr-page h2 { font-size: 1.2rem; margin: 0; }
.tr-page p { margin: .5rem 0 0; max-width: 76ch; }
.tr-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; margin-top: 20px; }
.tr-grid > section { background: var(--panel-bg); border: 1px solid var(--border-color); border-radius: 10px; padding: 18px; }
.tr-grid .sz-m { grid-column: span 2; }
.tr-grid .sz-xl { grid-column: 1 / -1; }
.tr-grid h3 { font-size: 1.05rem; margin: 0; color: var(--accent-cyan); }
.tr-links { display: flex; flex-wrap: wrap; gap: 0 24px; margin-top: 12px; }
.tr-links a { display: inline-flex; align-items: center; min-height: 44px; color: var(--accent-cyan); text-decoration: underline; text-underline-offset: 3px; }
@media (max-width: 1100px) { .tr-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 600px) { .tr-grid { grid-template-columns: minmax(0, 1fr); } .tr-grid .sz-m { grid-column: 1 / -1; } }
</style>
</head>
<body>
<main id="main" class="wrapper tr-page">
    <h1>Transparenz · Selfhost first</h1>
    <p>Wir betreiben unsere Ghost-Dienste auf unserem eigenen Server in der EU. Auf dieser Seite verwenden wir keine Tracker.</p>
    <div class="tr-grid nx-masonry">
        <section class="sz-xl">
            <h2>Unsere Dienste und die Software dahinter</h2>
            <p>Wir setzen auf Open Source. Wenn du dich mit anderen Servern austauschst, können deine Beiträge oder Nachrichten auch dort gespeichert werden.</p>
        </section>
        <?php foreach ($services as [$name, $purpose, $software]): ?>
        <section class="sz-s">
            <h3 translate="no"><?= e($name) ?></h3>
            <p><?= e($purpose) ?></p>
            <p><strong><?= e($software) ?></strong></p>
        </section>
        <?php endforeach; ?>
        <section class="sz-m">
            <h2>Optionale US-Anbieter</h2>
            <p>Für GhostChat brauchst du kein Discord-Konto. Wenn du GhostBot auf Discord nutzt, verarbeitet Discord deine Eingaben.</p>
            <p>GitHub gehört zu Microsoft. Dort veröffentlichen wir Quellcode und App-Downloads. Beim Besuch oder Download erhält GitHub Verbindungsdaten.</p>
            <?php if ($labels): ?><p>Wählst du bei GhostLabels ein Abzeichen, ist es weltweit öffentlich und geht an Bluesky. Beim Anmelden fragt unser Server das Namensverzeichnis plc.directory nach deinem Konto. Betreiber ist jeweils die Bluesky Social, PBC (USA).</p><?php endif; ?>
            <p>Nach dem US CLOUD Act können US-Behörden diese Anbieter unter bestimmten Voraussetzungen zur Herausgabe von Daten verpflichten, auch wenn die Daten in der EU liegen.</p>
        </section>
        <section class="sz-m">
            <h2><?= e(GN_MEANING_TITLE) ?></h2>
            <?php foreach (GN_MEANING as [, , $meaning]): ?>
            <p><?= e($meaning) ?></p>
            <?php endforeach; ?>
            <div class="tr-links">
                <a href="infrastruktur.php">Unsere Infrastruktur</a>
                <a href="lizenzen.php">Quellen &amp; Lizenzen</a>
                <a href="datenschutz.php">Datenschutzerklärung</a>
            </div>
        </section>
    </div>
</main>
<?= site_i18n_tags() ?>
</body>
</html>
