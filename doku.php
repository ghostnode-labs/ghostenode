<?php
declare(strict_types=1);
/**
 * Dokumentation: Anleitung für die Nutzer von VRC Nexus und D2 Nexus (Deutsch).
 * Inhalte sind aus den öffentlichen READMEs der Apps zusammengefasst.
 * Keine 18+-Inhalte: der 18+-Bereich wird nur in einem Satz erwähnt.
 * <title>Dokumentation</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php';
auth_require_setup();
?><!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Dokumentation</title>
<meta name="description" content="Anleitung zu VRC Nexus und D2 Nexus: Installation, erste Schritte, Funktionen, Einstellungen, Datenschutz und Hilfe.">
<link rel="stylesheet" href="assets/css/hud.css">
<link rel="stylesheet" href="assets/css/doku.css">
</head><body class="dk"><div class="dk-wrap">

<header class="dk-hero">
    <div class="hud-tag">GhostNode · Dokumentation</div>
    <h1>DOKUMENTATION</h1>
    <p>Hier findest du eine Anleitung zu <b>VRC Nexus</b> (dem Begleiter für VRChat auf Windows, Android und Wear OS) und zu <b>D2 Nexus</b> (dem Begleiter für Destiny 2 auf Windows und Linux). Beide Apps arbeiten auf deinem eigenen Gerät. Wähle unten die App aus.</p>
    <nav class="dk-tabs" aria-label="App wählen">
        <a class="dk-tab" href="#vrc">🥽 VRC Nexus</a>
        <a class="dk-tab" href="#d2">💠 D2 Nexus</a>
    </nav>
</header>

<section class="dk-toc panel dk-card sz-xl" aria-labelledby="dk-toc-h">
    <h2 class="dk-toc-h" id="dk-toc-h">Inhalt</h2>
    <div class="dk-toc-cols">
        <div>
            <h3><a href="#vrc">🥽 VRC Nexus</a></h3>
            <ul>
                <li><a href="#vrc-ueberblick">Überblick</a></li>
                <li><a href="#vrc-installation">Installation</a></li>
                <li><a href="#vrc-start">Erste Schritte</a></li>
                <li><a href="#vrc-funktionen">Funktionen</a></li>
                <li><a href="#vrc-einstellungen">Einstellungen &amp; Themes</a></li>
                <li><a href="#vrc-datenschutz">Datenschutz</a></li>
                <li><a href="#vrc-faq">Häufige Fragen</a></li>
                <li><a href="#vrc-hilfe">Hilfe</a></li>
            </ul>
        </div>
        <div>
            <h3><a href="#d2">💠 D2 Nexus</a></h3>
            <ul>
                <li><a href="#d2-ueberblick">Überblick</a></li>
                <li><a href="#d2-installation">Installation</a></li>
                <li><a href="#d2-start">Erste Schritte</a></li>
                <li><a href="#d2-funktionen">Funktionen</a></li>
                <li><a href="#d2-einstellungen">Einstellungen &amp; Themes</a></li>
                <li><a href="#d2-datenschutz">Datenschutz</a></li>
                <li><a href="#d2-faq">Häufige Fragen</a></li>
                <li><a href="#d2-hilfe">Hilfe</a></li>
            </ul>
        </div>
    </div>
</section>

<!-- ===================================================== VRC NEXUS ===================================================== -->
<section class="dk-app" id="vrc" aria-labelledby="vrc-h">
<h2 id="vrc-h">🥽 VRC Nexus</h2>
<div class="dk-grid">

<article class="panel dk-card sz-m" id="vrc-ueberblick">
    <h3>Überblick</h3>
    <p>VRC Nexus ist der Begleiter für VRChat: Freunde und Orte, Verlauf und Statistik, Chatbox, Stimme und Untertitel, Stream Deck und mehr.</p>
    <p>Es gibt keinen Server und kein GhostNode-Konto. Alle Daten bleiben auf deinem Gerät. Die Windows-App hat den vollen Funktionsumfang; die Android-App und die Wear-OS-Uhr ergänzen sie.</p>
    <p class="dk-note">VRC Nexus ist nicht mit VRChat Inc. verbunden und nutzt die inoffizielle VRChat-API nur sparsam.</p>
</article>

<article class="panel dk-card sz-m" id="vrc-installation">
    <h3>Installation</h3>
    <h4>Windows</h4>
    <ul>
        <li><b>Installer</b> (<code>VRC-Nexus-x.y.z-Setup.exe</code>): herunterladen, starten, fertig.</li>
        <li><b>Portable</b> (<code>VRC-Nexus-x.y.z-portable.exe</code>): ohne Installation, zum Beispiel vom USB-Stick. Die Daten liegen neben der Datei.</li>
        <li>Zeigt Windows SmartScreen eine Warnung, wähle „Weitere Informationen“ und dann „Trotzdem ausführen“.</li>
    </ul>
    <h4>Android</h4>
    <p>Die APK-Datei (<code>…-android.apk</code>) aus den Releases aufs Handy kopieren und öffnen. Android fragt einmal nach „Installation aus unbekannten Quellen“. Die App gibt es nicht im Play Store.</p>
    <h4>Wear OS (Nexus Watch)</h4>
    <p>Für Wear OS 3 oder neuer. Die Uhr-APK installierst du per <code>adb install</code> (Uhr im Entwicklermodus mit WLAN-Debugging) oder mit einem Sideload-Tool. Für Wear OS 4 oder neuer gibt es zusätzlich ein Watch-Face.</p>
    <h4>Stream Deck</h4>
    <p>Die Datei <code>VRC-Nexus.streamDeckPlugin</code> per Doppelklick öffnen. Die Stream-Deck-App installiert das Plugin.</p>
    <p><a href="https://ghostnode-labs.dev/downloads.php">Alle Downloads auf ghostnode-labs.dev</a></p>
</article>

<article class="panel dk-card sz-m" id="vrc-start">
    <h3>Erste Schritte</h3>
    <ol>
        <li><b>Starten und anmelden:</b> Melde dich mit deinem VRChat-Konto an. Dein Passwort wird nicht gespeichert, nur das verschlüsselte Sitzungs-Cookie.</li>
        <li><b>Im Hintergrund bleiben:</b> Wenn du das Fenster schließt, läuft die App im Infobereich (Tray) weiter. Optional startet sie zusammen mit Windows.</li>
        <li><b>Spiel verbinden:</b> VRC Nexus liest die VRChat-Logs automatisch. Für Chatbox und Avatar-Parameter nutzt es OSC; die Einstellungen dafür findest du im Bereich zu Spiel und OSC.</li>
        <li><b>Android:</b> Nach der Anmeldung nutzt du die App wie am PC. Für die PC-Fernbedienung trägst du Adresse und Geräte-Token unter „Einstellungen → 🔗 Dashboard“ ein.</li>
        <li><b>Uhr koppeln:</b> Öffne in VRC Nexus den Bereich „Puls“, aktiviere „VRC Nexus Watch“ und notiere den 6-stelligen Code. Auf der Uhr tippst du auf „Koppeln“ und gibst den Code ein. PC und Uhr müssen im selben Netzwerk sein. Findet die Uhr den PC nicht, gibst du die Adresse aus VRC Nexus im Format <code>IP:17874</code> ein.</li>
    </ol>
</article>

<article class="panel dk-card sz-xl" id="vrc-funktionen">
    <h3>Funktionen</h3>
    <h4>Windows-App</h4>
    <ul>
        <li><b>Freunde &amp; Orte:</b> Status, Welt, Notizen und Favoriten; mit einem Klick beitreten oder einladen; Freundesleiste; Hinweis, wenn jemand online geht.</li>
        <li><b>Verlauf &amp; Statistik:</b> Online- und Offline-Zeiten, Weltwechsel, Spielzeit, Zeitleiste, Heatmaps, Begegnungen und Rückblick.</li>
        <li><b>Welten, Avatare &amp; Gruppen:</b> Instanzen erstellen und einladen; Warteschlange für volle Instanzen; Welten beobachten (Updates alle 6 Stunden); Avatar-Suche; Gruppen mit Moderation, Beiträgen, Rollen und Kalender (Export als .ics); Galerie und Inventar.</li>
        <li><b>Spiel &amp; OSC:</b> VRChat-Logs lesen (Welten, Beitritte und Austritte, Avatare, Videos, Screenshots, Einladungen); Chatbox, Tipp-Anzeige, Avatar-Parameter und Schnellknöpfe per OSC; Avatar-Debugger mit allen Parametern live.</li>
        <li><b>Chatbox:</b> Module (Status, Musik, Zeit, Puls, Rotator), Editor mit Vorschau, geplante Nachrichten, Stoppuhr und Timer, Schriftgenerator.</li>
        <li><b>Stimme:</b> Spracheingabe offline (whisper.cpp), Sprachbefehle, Vorlesen, Live-Untertitel und Übersetzer.</li>
        <li><b>VR:</b> Overlay bzw. HUD mit Infos und Untertiteln; SteamVR-Werkzeuge mit Geräten, Akkus und Akkuwarnungen, Render-Auflösung und Spielbereich-Profilen.</li>
        <li><b>Streaming:</b> Stream-Deck-Plugin (Tasten für Avatar, Instanz und Freunde, Chatbox, Makros) und Stream-Bot für Twitch- und YouTube-Chat.</li>
        <li><b>Weiteres:</b> Shop, „VRChat weltweit“ mit Spielerzahlen, Suche, Profil und Status bearbeiten.</li>
        <li>🔞 Ein optionaler 18+-Bereich (nur mit VRChat-Altersverifikation „Verified 18+“, standardmäßig aus).</li>
    </ul>
    <h4>Android-App</h4>
    <ul>
        <li>Freunde, Favoriten, Verlauf, Suche, Welten, Avatare, Gruppen mit Moderation und Kalender, Galerie und Inventar.</li>
        <li>Benachrichtigungen als Android-Benachrichtigung; Exporte (CSV, ICS, JSON) über „Teilen“.</li>
        <li>Übersetzen mit DeepL oder Google (Text markieren, dann 🌐).</li>
        <li>PC-Fernbedienung: Chatbox, Eingaben und Avatar-Parameter am PC über das Dashboard steuern.</li>
        <li>Nicht dabei, weil sie den PC mit VRChat brauchen: Spiel-Log, OSC und Chatbox, Stream Deck, VR-Overlay und weitere PC-Funktionen.</li>
    </ul>
    <h4>Nexus Watch (Wear OS)</h4>
    <ul>
        <li><b>Puls:</b> Herzfrequenz vom Sensor der Uhr an VRC Nexus senden (als Quelle „VRC Nexus Watch“, zum Beispiel für Avatar-Parameter, den Chatbox-Platzhalter <code>{puls}</code> oder das HUD). Puls-Alarm inklusive.</li>
        <li><b>Schlafmodus</b>, Schnelltexte für die Chatbox und PC-Makros, Avatar-Voreinstellungen.</li>
        <li><b>Kacheln</b> (Puls und Status, Schnellaktionen) und <b>Komplikationen</b> für jedes Zifferblatt (Puls, VRChat-Status).</li>
        <li><b>Batterien:</b> Akkustand von Controllern und Trackern, mit Warnung unter deinem Schwellwert.</li>
        <li><b>Watch-Face:</b> Uhrzeit, Sekunden, Datum, Puls, Akkuanzeige und zwei Komplikationen; Hintergründe und Farben wählbar.</li>
    </ul>
</article>

<article class="panel dk-card sz-m" id="vrc-einstellungen">
    <h3>Einstellungen &amp; Themes</h3>
    <ul>
        <li><b>Themes:</b> mehrere Designs und eigene Hintergründe. Das helle Theme „Warm“ findest du unter „Einstellungen → 🎨 Oberfläche“ (oder über 🎨 unten rechts).</li>
        <li><b>Sprache:</b> Deutsch, Englisch, Französisch und Japanisch.</li>
        <li><b>Layout:</b> Mit dem Knopf „🧩 Layout“ in der Kopfzeile legst du jede Karte als S, M, L oder XL fest. Die Auswahl merkt sich jede Seite. „Zurücksetzen“ stellt die Standardgrößen wieder her.</li>
        <li><b>Barrierefreiheit:</b> Die App folgt den Windows-Einstellungen für weniger Bewegung, weniger Transparenz und höheren Kontrast.</li>
        <li><b>Start:</b> Autostart mit Windows; VR-Einstellungen unter „Einstellungen → VR“.</li>
    </ul>
</article>

<article class="panel dk-card sz-m" id="vrc-datenschutz">
    <h3>Datenschutz</h3>
    <p>Alle Daten bleiben auf deinem Gerät, und dein VRChat-Passwort wird nicht gespeichert. Mehr dazu auf der Seite <a href="datenschutz.php">Datenschutz</a>.</p>
</article>

<article class="panel dk-card sz-l" id="vrc-faq">
    <h3>Häufige Fragen</h3>
    <h4>Windows zeigt eine SmartScreen-Warnung. Was tue ich?</h4>
    <p>Wähle „Weitere Informationen“ und dann „Trotzdem ausführen“.</p>
    <h4>Wie bekomme ich Updates?</h4>
    <p>VRC Nexus aktualisiert sich automatisch. Unter „Einstellungen → ℹ️ Über“ siehst du die Version und kannst selbst nach Updates suchen.</p>
    <h4>Brauche ich ein Konto bei GhostNode?</h4>
    <p>Nein. Du meldest dich nur mit deinem VRChat-Konto an, deine Daten bleiben auf deinem PC. Ein GhostNode-Konto ist optional (z. B. für Community, Cloud-Sicherung oder Lizenzen).</p>
    <h4>Wird mein VRChat-Passwort gespeichert?</h4>
    <p>Nein. Gespeichert wird nur das verschlüsselte Sitzungs-Cookie.</p>
    <h4>Läuft VRC Nexus weiter, wenn ich das Fenster schließe?</h4>
    <p>Ja. Die App wird in den Infobereich (Tray) minimiert.</p>
    <h4>Warum aktualisiert sich die Android-App nicht im Hintergrund?</h4>
    <p>Android beendet Apps im Hintergrund. Die Aktualisierung läuft, solange die App geöffnet ist.</p>
    <h4>Die Uhr findet den PC nicht. Was tun?</h4>
    <p>Prüfe, ob PC und Uhr im selben Netzwerk sind. Gib dann die Adresse aus VRC Nexus im Format <code>IP:17874</code> ein.</p>
</article>

<article class="panel dk-card sz-m" id="vrc-hilfe">
    <h3>Hilfe</h3>
    <ul>
        <li><b>Discord:</b> Neuigkeiten zu jedem Update, Hilfe und Ideen auf <a href="https://discord.gg/YaktdxVr2C" rel="noopener">discord.gg/YaktdxVr2C</a></li>
        <li><b>Changelog:</b> alle Neuerungen auf der <a href="changelog.php">Changelog-Seite</a></li>
        <li><b>Unterstützung:</b> VRC Nexus ist kostenlos. Wer möchte, unterstützt die Entwicklung auf <a href="https://www.patreon.com/cw/VRCNexusTools" rel="noopener">Patreon</a>.</li>
    </ul>
</article>

</div>
</section>

<!-- ===================================================== D2 NEXUS ===================================================== -->
<section class="dk-app" id="d2" aria-labelledby="d2-h">
<h2 id="d2-h">💠 D2 Nexus</h2>
<div class="dk-grid">

<article class="panel dk-card sz-m" id="d2-ueberblick">
    <h3>Überblick</h3>
    <p>D2 Nexus ist der Begleiter für Destiny 2 auf Windows und Linux, im gleichen Stil wie VRC Nexus. Die Daten kommen direkt von der offiziellen Bungie-API.</p>
    <p>Der GhostNode-Server hilft nur bei der Anmeldung. Deine Schlüssel und Tokens bleiben auf deinem PC.</p>
    <p class="dk-note">D2 Nexus ist nicht mit Bungie verbunden und wird von Bungie nicht unterstützt. Destiny ist eine Marke von Bungie, Inc.</p>
</article>

<article class="panel dk-card sz-m" id="d2-installation">
    <h3>Installation</h3>
    <ul>
        <li><b>Windows:</b> Installer (<code>…-Setup.exe</code>) oder portable <code>.exe</code>.</li>
        <li><b>Linux:</b> AppImage oder <code>tar.gz</code>.</li>
        <li><b>Portable auf dem USB-Stick:</b> Lege einen Ordner namens <code>D2-Nexus-Daten</code> neben die portable <code>.exe</code>. Alle Daten werden dann dort gespeichert.</li>
        <li><b>Updates:</b> D2 Nexus prüft beim Start und danach alle 4 Stunden. Du wählst, ob du nur informiert werden oder automatisch installieren willst.</li>
    </ul>
    <p><a href="https://ghostnode-labs.dev/downloads.php#more">Downloads auf ghostnode-labs.dev</a></p>
</article>

<article class="panel dk-card sz-m" id="d2-start">
    <h3>Erste Schritte</h3>
    <ol>
        <li><b>Anmelden:</b> Klicke auf „Mit Bungie anmelden“. Das Anmeldefenster öffnet sich in einem eigenen Fenster. Plattform und Cross-Save werden unterstützt.</li>
        <li><b>Bleibt angemeldet:</b> Die Anmeldung bleibt etwa 90 Tage bestehen. Die Tokens werden verschlüsselt im Schlüsselbund des Betriebssystems gespeichert.</li>
        <li><b>Loslegen:</b> Danach stehen dir Inventar, Wochen-Reset und Xûr zur Verfügung. Die Startseite wählst du in den Einstellungen.</li>
        <li><b>Optional:</b> Unter „Einstellungen → Erweitert“ kannst du eine eigene Bungie-App hinterlegen. Das ist nur nötig, wenn du die eingebaute App nicht nutzen willst.</li>
    </ol>
</article>

<article class="panel dk-card sz-xl" id="d2-funktionen">
    <h3>Funktionen</h3>
    <h4>Inventar &amp; Loadouts</h4>
    <ul>
        <li>Charaktere und Tresor nebeneinander; Gegenstände per Drag &amp; Drop verschieben (mit Umschalt zusätzlich ausrüsten).</li>
        <li>Ausrüsten, sperren, Sockel tauschen; Tags und Notizen.</li>
        <li>Suche mit Filtern, zum Beispiel <code>is:exotic</code>, <code>power:&gt;2000</code> oder <code>tag:…</code>; CSV-Export.</li>
        <li>Loadouts speichern, auf jeden Charakter anwenden und als Code teilen; Ingame-Loadouts ausrüsten, speichern oder leeren.</li>
        <li>Zufalls-Loadout 🎲 aus deiner ganzen Sammlung (höchstens ein Exot).</li>
    </ul>
    <h4>Tresor-Aufräumen</h4>
    <ul>
        <li>Vorschläge für doppelte und schwache Rüstung; sie lassen sich zum Zerlegen markieren.</li>
        <li>Gegenstände aus deinen Loadouts werden nie vorgeschlagen. D2 Nexus löscht selbst nichts.</li>
    </ul>
    <h4>Rüstung &amp; Waffen</h4>
    <ul>
        <li><b>Rüstungs-Optimierer:</b> beste Kombinationen aus Helm, Armschienen, Brust, Beinen und Klassenteil; Mindestwerte und Gewichtung einstellbar.</li>
        <li><b>Godrolls und gute Rolls:</b> ⭐ für Waffen mit einem empfohlenen Roll aus der offenen Community-Wunschliste, ◆ für gute Rolls. Suche mit <code>is:godroll</code> oder <code>is:gut</code>.</li>
        <li>Großansicht jeder Waffe mit allen möglichen Perks und deinen Kopien; Waffen-Datenbank zum Suchen ohne Anmeldung.</li>
        <li>Bis zu vier Waffen nebeneinander vergleichen; Perk-Suche in deinem Bestand.</li>
    </ul>
    <h4>Fortschritt</h4>
    <ul>
        <li>Countdown zum Wochen-Reset, rotierende Aktivitäten und eine Wochen-Checkliste.</li>
        <li>Saisonrang, Triumphe und Siegel, Sammlungen mit fehlenden Gegenständen, Exoten je Klasse.</li>
        <li>Kopfgelder und Quests je Charakter, Fraktionsränge, höchste Macht je Slot.</li>
    </ul>
    <h4>Aktivitäten &amp; Statistik</h4>
    <ul>
        <li>Aktivitätsverlauf mit Filtern (Raid, Dungeon, Crucible, Gambit, Strikes, Nightfall) und Post-Game-Bericht.</li>
        <li>Raid- und Dungeon-Zähler, Statistik für PvE und PvP, Auswertung der letzten Aktivitäten mit CSV-Export.</li>
    </ul>
    <h4>Händler &amp; Xûr</h4>
    <ul>
        <li>Alle Händler je Charakter mit Preisen und Erneuerungszeiten; Angebote sind als „neu“ oder „besessen“ markiert.</li>
        <li>Warnung, wenn ein Postmaster 15 oder mehr Gegenstände hat.</li>
    </ul>
    <h4>Gemeinschaft</h4>
    <ul>
        <li>Freunde und Clan mit Online-Status und dem, was gerade gespielt wird.</li>
        <li>Gardisten-Profil mit Emblem, Charakteren und Statistiken; Spielersuche nach Name (<code>Name#1234</code>).</li>
        <li>Chat mit anderen D2-Nexus-Nutzern im Clan oder als Direktnachricht; Nachrichten werden 30 Tage gespeichert.</li>
        <li>Gardisten-Karte als Bild zum Teilen.</li>
    </ul>
    <h4>Hinweise &amp; Benachrichtigungen</h4>
    <ul>
        <li>Bungie-News und Hinweise zu Wartungen.</li>
        <li>Benachrichtigung, wenn Xûr ankommt und zum Wochen-Reset; optional Hinweis, wenn Freunde online gehen.</li>
    </ul>
    <h4>Plugins &amp; Marktplatz</h4>
    <ul>
        <li>Plugins im gemeinsamen Format <code>.nxp</code> mit VRC Nexus. Jedes Plugin läuft für sich und bekommt nur die Rechte, die du bestätigst.</li>
        <li>Der Marktplatz auf ghostnode-labs.dev zeigt geprüfte Plugins. Ein GhostNode-Konto ist optional.</li>
    </ul>
    <h4>Bedienung</h4>
    <ul>
        <li>Tastenkürzel: <code>Alt+1</code> bis <code>Alt+9</code> springen zu einer Seite, <code>?</code> öffnet die Hilfe, <code>Strg+F</code> sucht, <code>Strg+K</code> sucht Seiten, <code>/</code> sucht im Inventar, <code>F5</code> lädt neu, <code>Esc</code> schließt die Detailansicht.</li>
        <li>Beim Überfahren erscheinen Infokarten für Gegenstände; Fenstergröße und Position werden gemerkt.</li>
    </ul>
</article>

<article class="panel dk-card sz-m" id="d2-einstellungen">
    <h3>Einstellungen &amp; Themes</h3>
    <ul>
        <li><b>Reiter:</b> Bungie-Konto, Allgemein, Benachrichtigungen, System &amp; Updates und Info.</li>
        <li><b>Themes:</b> Nexus (Standard), Solar, Arc, Void, Stasis, Strand, Prismatic und das helle Theme „Warm“.</li>
        <li><b>System:</b> Autostart mit dem System, Start minimiert, automatische Aktualisierung des Inventars (alle 1 bis 10 Minuten), Startseite wählen.</li>
        <li><b>Hinweise:</b> Infokarten beim Überfahren ein- und ausschalten sowie die Verzögerung einstellen.</li>
    </ul>
</article>

<article class="panel dk-card sz-m" id="d2-datenschutz">
    <h3>Datenschutz</h3>
    <p>Deine Schlüssel bleiben auf deinem PC. Chat-Nachrichten mit anderen Nutzern werden auf dem GhostNode-Server 30 Tage gespeichert. Mehr dazu auf der Seite <a href="datenschutz.php">Datenschutz</a>.</p>
</article>

<article class="panel dk-card sz-l" id="d2-faq">
    <h3>Häufige Fragen</h3>
    <h4>Ist D2 Nexus von Bungie?</h4>
    <p>Nein. D2 Nexus ist nicht mit Bungie verbunden und wird von Bungie nicht unterstützt.</p>
    <h4>Brauche ich eine eigene Bungie-App?</h4>
    <p>Nein. Die App ist eingebaut, du meldest dich einfach an. Eine eigene App ist optional.</p>
    <h4>Löscht D2 Nexus etwas aus meinem Tresor?</h4>
    <p>Nein. Das Tresor-Aufräumen schlägt nur vor und markiert, es löscht nichts.</p>
    <h4>Warum fehlen manche Profildaten?</h4>
    <p>Teile, die du auf bungie.net privat gestellt hast, werden nicht angezeigt. Die Seite weist darauf hin.</p>
    <h4>Läuft D2 Nexus weiter, wenn ich das Fenster schließe?</h4>
    <p>Ja. Die App läuft im Infobereich weiter, damit Xûr- und Reset-Benachrichtigungen ankommen.</p>
    <h4>Das Inventar ist nicht aktuell. Was tun?</h4>
    <p>Stelle in den Einstellungen die automatische Aktualisierung ein.</p>
</article>

<article class="panel dk-card sz-m" id="d2-hilfe">
    <h3>Hilfe</h3>
    <ul>
        <li><b>Discord:</b> Fragen, Fehler und Ideen im GhostNode-Discord auf <a href="https://discord.gg/YaktdxVr2C" rel="noopener">discord.gg/YaktdxVr2C</a></li>
        <li><b>Downloads &amp; Projekte:</b> <a href="https://ghostnode-labs.dev/downloads.php#more">Weitere Projekte auf der Downloads-Seite</a></li>
    </ul>
</article>

</div>
</section>

</div></body></html>
