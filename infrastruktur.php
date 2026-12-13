<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🏗 Unsere Infrastruktur – wo GhostNode läuft, wo Backups liegen und welche US-Dienste nur freiwillig sind. Öffentlich, nur Text und Links
 * (keine fremden Skripte, Bilder oder iframes). Affiliate-/Spendenlinks aus den Einstellungen (inc/core/support.php), gekennzeichnet.
 * <title>Unsere Infrastruktur</title>
 *
 * Quellen der Angaben (abgerufen am 2026-12-11; nur das, was dort steht – Änderungen beim Anbieter bleiben vorbehalten):
 *  - MC-HOST24 „Über uns“      https://mc-host24.de/about-us   (Copyright „MC-HOST24 / Gericke KG“; Zeitleiste: „September 2013 MC-HOST24 launched“,
 *                              „Oktober 2020 Umzug in das Maincubes Rechenzentrum“ – Ort/Land des Rechenzentrums nennt die Seite nicht; keine Zertifizierungen genannt;
 *                              Produkte: Gameserver, Rootserver, Webspace/Domains, TeamSpeak-Server, Cloud-Server)
 *  - MC-HOST24 Impressum       https://mc-host24.de/imprint    („MC-HOST24.de ist ein Label der Gericke KG“, Kommanditgesellschaft, Postanschrift Berlin)
 *  - MC-HOST24 Spendenseite    https://mc-host24.de/donate/ghostnode (Zahlung „extern über einen Anbieter Ihrer Wahl“: PayPal, PSC, Amazon Pay, Kreditkarte über Stripe)
 *  - Hetzner Rechenzentren     https://www.hetzner.com/unternehmen/rechenzentrum/ (Rechenzentrumsparks Nürnberg, Falkenstein, Helsinki; außerdem Ashburn, Hillsboro,
 *                              Singapur; „Certified in accordance with DIN ISO/IEC 27001:2022 – for all of our data center parks and entire infrastructure“, Prüfstelle SOCOTEC laut Siegel)
 *  - Hetzner Storage Box       https://www.hetzner.com/storage/storage-box/ (Standort „optional Germany or Finland“; SFTP, SCP, rsync, BorgBackup, WebDAV …;
 *                              Auftragsverarbeitungsvertrag nach Art. 28 DSGVO optional)
 *  - Hetzner Impressum         https://www.hetzner.com/legal/legal-notice/ („Hetzner Online GmbH“, Gunzenhausen)
 *  - Ko-fi Datenschutz         https://more.ko-fi.com/privacy („Ko-Fi Labs Limited“, England und Wales; Zahlungsdienste PayPal und Stripe)
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/support.php';
require_once __DIR__ . '/inc/core/auth.php';
auth_require_setup();
$c = support_cfg();
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Unsere Infrastruktur · GhostNode</title>
<meta name="description" content="Wo GhostNode läuft: eigene Server bei MC-HOST24, Speicher bei Hetzner, US-Dienste nur freiwillig.">
<?php echo emoji_favicon('🏗'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
.if-wrap { padding-top: 20px; padding-bottom: 60px; }
.if-eyebrow { color: var(--accent-cyan); font-size: .75rem; letter-spacing: 3px; font-weight: 700; }
.if-wrap h1 { font-size: clamp(1.5rem, 3vw, 2.2rem); letter-spacing: 2px; overflow-wrap: anywhere; }
.if-lead { color: var(--text-muted); max-width: 70ch; line-height: 1.55; margin: 8px 0 18px; }
.if-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; }
.if-grid > .if-card { grid-column: span 2; }
.if-grid > .if-card.sz-s { grid-column: span 1; } .if-grid > .if-card.sz-l { grid-column: span 3; } .if-grid > .if-card.sz-xl { grid-column: 1 / -1; }
@media (max-width: 1100px) { .if-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .if-grid > .if-card.sz-l, .if-grid > .if-card.sz-xl { grid-column: 1 / -1; } .if-grid > .if-card.sz-m { grid-column: span 1; } }
@media (max-width: 640px) { .if-grid { grid-template-columns: minmax(0, 1fr); } .if-grid > .if-card, .if-grid > .if-card[class*="sz-"] { grid-column: 1 / -1 !important; } }
.if-card { min-width: 0; margin: 0; background: var(--panel-bg); border: 1px solid var(--border-color); border-radius: 10px; padding: 18px 20px; backdrop-filter: none; }
.if-card h2 { font-size: 1rem; letter-spacing: 1px; color: var(--accent-cyan); margin: 0 0 10px; overflow-wrap: anywhere; }
.if-card p, .if-card li { line-height: 1.55; font-size: .92rem; }
.if-card p { margin: 0 0 8px; } .if-card ul { margin: 0 0 8px; padding-left: 20px; }
.if-card a { color: var(--accent-cyan); text-decoration: underline; text-underline-offset: 3px; }
.if-tag { display: inline-block; font-size: .75rem; font-weight: 700; letter-spacing: .5px; border: 1px solid var(--accent-gold); color: var(--accent-gold); border-radius: 6px; padding: 2px 8px; margin: 0 0 8px; }
.if-muted { color: var(--text-muted); font-size: .8125rem; }
.if-links { display: flex; flex-wrap: wrap; gap: 6px 18px; margin: 10px 0 0; }
.if-links a { display: inline-flex; align-items: center; min-height: 32px; }
.if-card.if-priv { border-color: var(--accent-gold); }
</style>
</head>
<body>
<main class="wrapper if-wrap" id="main">
    <div class="if-eyebrow">GHOST NODE // INFRASTRUKTUR</div>
    <h1>🏗 Unsere Infrastruktur</h1>
    <p class="if-lead">Wo GhostNode läuft, wo unsere Sicherungen liegen und welche Dienste aus den USA nur freiwillig sind.</p>

    <div class="if-grid nx-masonry">
        <section class="if-card sz-xl" id="grundsatz">
            <h2>Unser Grundsatz</h2>
            <p>Unsere Server und unser Speicher stehen bei Anbietern mit Sitz in Deutschland, nicht bei einer US-Cloud.</p>
            <p>Der Grund: Der US CLOUD Act und FISA (Section 702) geben US-Behörden Zugriff auf Daten, die US-Unternehmen halten – auch auf Servern in der EU.</p>
            <p>Deshalb ist kein US-Dienst Pflicht: Wer einen nutzt, entscheidet das selbst und sieht es gekennzeichnet.</p>
        </section>

        <section class="if-card sz-m" id="mc-host24">
            <h2>🖥 MC-HOST24 – unsere Server</h2>
            <p>Hier laufen die Webseite, unsere Dienste, Mastodon, Nextcloud, Pixelfed (📸 Bilder) und die Gameserver.</p>
            <ul>
                <li>MC-HOST24 ist ein Label der Gericke KG (Kommanditgesellschaft) mit Postanschrift in Berlin.</li>
                <li>Nach eigener Darstellung gibt es MC-HOST24 seit September 2013; seit Oktober 2020 stehen die Server in einem Maincubes-Rechenzentrum.</li>
                <li>Angeboten werden Gameserver, Rootserver, Webspace, Domains, TeamSpeak-Server und Cloud-Server.</li>
            </ul>
            <p class="if-muted">Welche Zertifizierungen das Rechenzentrum hat und an welchem Ort es steht, nennt MC-HOST24 auf seiner Über-uns-Seite nicht – deshalb machen wir dazu keine Angaben.</p>
            <div class="if-links">
                <?php if ($c['aff']): ?><a href="<?= $h($c['aff_url']) ?>" target="_blank" rel="noopener sponsored" title="<?= $h(SUPPORT_AFF_NOTE) ?>">Affiliate-Link</a><?php endif; ?>
                <?php if ($c['tip']): ?><a href="<?= $h($c['donate']) ?>" target="_blank" rel="noopener noreferrer">Serverkosten direkt unterstützen</a><?php endif; ?>
                <a href="https://mc-host24.de/about-us" target="_blank" rel="noopener noreferrer">Über MC-HOST24</a>
            </div>
            <?php if ($c['aff']): ?><p class="if-muted"><?= $h(SUPPORT_AFF_NOTE) ?></p><?php endif; ?>
            <?php if ($c['tip']): ?><p class="if-muted"><?= $h(SUPPORT_DONATE_NOTE) ?></p><?php endif; ?>
        </section>

        <section class="if-card sz-m" id="hetzner">
            <h2>💾 Hetzner – unser Speicher</h2>
            <p>Backups, Zusatzspeicher und der Speicher von Nextcloud liegen auf einer Storage Box in Falkenstein (Sachsen).</p>
            <ul>
                <li>Anbieter ist die Hetzner Online GmbH mit Sitz in Gunzenhausen.</li>
                <li>Hetzner betreibt Rechenzentrumsparks in Nürnberg, Falkenstein und Helsinki; eine Storage Box steht wahlweise in Deutschland oder Finnland.</li>
                <li>Hetzner nennt auf seiner Webseite eine Zertifizierung nach DIN ISO/IEC 27001:2022 für alle Rechenzentrumsparks.</li>
            </ul>
            <p class="if-muted">Hetzner hat auch Standorte in den USA und in Singapur – die nutzen wir nicht.</p>
            <div class="if-links"><a href="https://www.hetzner.com/unternehmen/rechenzentrum/" target="_blank" rel="noopener noreferrer">Rechenzentren bei Hetzner</a><a href="https://www.hetzner.com/storage/storage-box/" target="_blank" rel="noopener noreferrer">Storage Box</a></div>
        </section>

        <section class="if-card sz-xl if-priv" id="us-dienste">
            <h2>🇺🇸 Optionale Dienste außerhalb der EU</h2>
            <span class="if-tag">nur freiwillig</span>
            <p>Diese Dienste brauchst du für keine Funktion von GhostNode. Sie sind nur Angebote, die du selbst aufrufst.</p>
            <ul>
                <li><b>Ko-fi, PayPal, Stripe</b> – für freiwillige Beiträge zu den Serverkosten, ohne Gegenleistung (Gameserver und mehr Speicher gibt es nur auf Antrag, nicht für Geld). Ko-fi gehört zur Ko-Fi Labs Limited (England und Wales); bezahlt wird über PayPal oder Stripe, beides US-Anbieter. Wer nichts geben will, braucht sie nie.</li>
                <li><b>GitHub</b> – hier liegt unser Code und es werden Apps veröffentlicht (ein US-Anbieter, Microsoft). Unser Ziel ist ein eigener Spiegel und eigener Speicher für Downloads, sodass GitHub nur noch ein zusätzlicher Spiegel ist.</li>
            </ul>
            <p class="if-muted"><a href="datenschutz.php#affiliate">Mehr dazu, welche Daten dabei fließen, in der Datenschutzerklärung</a></p>
        </section>
    </div>
</main>
<?php echo site_i18n_tags(); ?>
</body>
</html>
