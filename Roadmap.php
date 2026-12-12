<?php
declare(strict_types=1);

/**
 * VRC Nexus Roadmap – 5.x-Plan, Rückblick 3.x/4.x, Ideen-Pool.
 * Öffentlich lesbar. Status (erledigt / in Arbeit / geplant) wird serverseitig gespeichert und ist für alle sichtbar;
 * ändern dürfen nur angemeldete Konten mit dem Recht „roadmap.edit“ (Admin → Rollen & Rechte; Administratoren immer).
 * 9.4: Abstimmung (inc/modules/roadmapvote.php): angemeldete Konten stimmen für geplante Punkte ab (eine Stimme je Konto, zurücknehmbar),
 *      Sortierung nach Stimmen (?sort=votes), Sperre je Punkt für die Besitzerin (roadmap.edit); 18+-Punkte nur als „🔞 ***“, nicht abstimmbar.
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/core/pages.php'; // Lädt auch das bestehende Auth-System der Website.
auth_require_setup();

const RM_STATES = ['planned' => 'Geplant', 'wip' => 'In Arbeit', 'done' => 'Erledigt'];

// 9.4: erst die Anmelde-Sitzung des Kontos laden (nur mit Cookie), keine zweite Sitzung für Gäste
if (function_exists('current_user') && current_user() && empty($_SESSION['roadmap_csrf'])) $_SESSION['roadmap_csrf'] = bin2hex(random_bytes(32));

// ---------- Bearbeiten: normale GhostNode-Anmeldung + Recht „roadmap.edit“ (Rollen & Rechte im Admin) ----------
$edit_requested = isset($_GET['edit']) && $_GET['edit'] === '1';
$rm_user = function_exists('current_user') ? current_user() : null;
$can_edit = function_exists('can') && can('roadmap.edit');
$edit_mode = $can_edit && $edit_requested;
$show_edit_login = $edit_requested && !$can_edit;

// ---------- Status-Speicher (für alle sichtbar) ----------
function rm_status_file(): string { return DATA_DIR . '/roadmap_status.json'; }
function rm_status_load(): array {
    $f = rm_status_file();
    if (!is_file($f)) return [];
    $j = json_decode((string)file_get_contents($f), true);
    return is_array($j) ? $j : [];
}
function rm_key(string $group, string $item): string { return substr(sha1($group . '|' . $item), 0, 16); }

if (isset($_GET['api']) && $_GET['api'] === 'status') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !$can_edit || !hash_equals((string)($_SESSION['roadmap_csrf'] ?? ''), (string)($_POST['csrf'] ?? ''))) { http_response_code(403); echo json_encode(['error' => 'Nicht erlaubt.']); exit; }
    $key = (string)($_POST['key'] ?? ''); $st = (string)($_POST['status'] ?? '');
    if (!preg_match('/^[0-9a-f]{16}$/', $key) || !isset(RM_STATES[$st])) { http_response_code(400); echo json_encode(['error' => 'Ungültig.']); exit; }
    if (!is_dir(DATA_DIR)) @mkdir(DATA_DIR, 0775, true);
    $fp = fopen(rm_status_file(), 'c+');
    if (!$fp) { http_response_code(500); echo json_encode(['error' => 'Speichern fehlgeschlagen.']); exit; }
    flock($fp, LOCK_EX);
    $all = json_decode((string)stream_get_contents($fp), true);
    if (!is_array($all)) $all = [];
    $all[$key] = $st;
    ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($all, JSON_PRETTY_PRINT));
    fflush($fp); flock($fp, LOCK_UN); fclose($fp);
    echo json_encode(['ok' => true, 'key' => $key, 'status' => $st]);
    exit;
}

// =====================================================================================================
// 5.x – Plan nach Themen (Stand je Punkt: $rm_default, im Bearbeitungsmodus änderbar)
// =====================================================================================================
$plan5 = [
    'Bereits erschienen: 5.0 – 5.2' => ['✅', 'Was in der 5.x-Reihe schon in der App steckt (Windows, Android, Wear OS).', [
        'Avatar-Presets: Outfits und Zustände speichern, laden, als Makro-Schritt',
        'Komfort: Schlafmodus, Pausen-Hinweise, Puls-Warnungen',
        'OBS-Anbindung (obs-websocket 5): Szene je Welt, Panik-Szene, Textquelle',
        'Unity-Werkzeuge für Avatar- und Welt-Bastler',
        'Stabilität: Absturz-Protokoll, schnellere Datenbank, Schutz vor Endlosfehlern',
        'Nexus Watch für Wear OS: Puls vom Handgelenk, Hauptmenü, Themen, Hintergrund aus der Uhr-Galerie, Auto-Updater',
        'Handy ↔ PC direkt im Heimnetz (Kopplung per Code, feste Aktionsliste)',
        'Nexus Pulse: Reddit wieder verfügbar über die offizielle API (Weg über die GhostNode-Webseite)',
        '🔞 NSFW-Ausbau (Details im NSFW-Changelog)',
    ]],
    '5.0 – Plattform & Plugin-Marktplatz' => ['🧩', 'Plugins finden, prüfen und mit einem Klick installieren – sicher und abgeschottet.', [
        'Plugin-Marktplatz in der App (Suchen, Kategorien, Bewertungen, Screenshots)',
        'Nur signierte, geprüfte Pakete; Rechte werden vor der Installation angezeigt',
        'Automatische Plugin-Updates mit Änderungsprotokoll',
        'Plugin-SDK mit Vorlagen, Dokumentation und lokalem Test-Modus',
        'Einreichen von Plugins über die Website mit Prüf-Workflow',
        'Einstellungen und Daten je Plugin sichern und wiederherstellen',
    ]],
    '5.1 – Discord-Bot & Konto-Verknüpfung' => ['🤖', 'Ein eigener Bot auf Node.js, verbunden mit Nexus-Konto und Website.', [
        'Discord-Bot auf dem eigenen Server (dauerhafte Gateway-Verbindung)',
        'Slash-Befehle: /status, /welt, /puls, /poster, /release',
        'Discord- und Nexus-Konto koppeln; Supporter- und 18+-Rollen automatisch',
        'Neue Releases, Events und Poster automatisch posten',
        'Warnliste und Mod-Meldungen in einen Mod-Kanal',
        '„Wer ist gerade in VRChat online“ (nur mit Freigabe)',
    ]],
    '5.2 – Web & Foren' => ['🌐', 'Nexus außerhalb der App: Browser, Website und Foren.', [
        'WoltLab-Core-Plugin: BBCodes [vrcworld] und [vrcavatar] mit Info-Karten',
        'WoltLab: VRChat-Profilfeld, Online-Box und Kopplung mit dem Nexus-Konto',
        'Nexus-Web-Dashboard im Browser (Freunde, Welten, Kalender – nur lesen)',
        'Öffentliche Profilseiten mit eigener Adresse (freiwillig)',
        'Einbettbare Widgets für Streams und Websites (Puls, Welt, Status)',
    ]],
    '5.3 – Android 2.0' => ['📱', 'Das Handy wird vollwertig – auch ohne laufenden PC.', [
        'Push-Benachrichtigungen ohne Google-Zwang (eigener Dienst)',
        'Homescreen-Widgets: Freunde online, Puls, nächstes Event',
        'Sprachanrufe auf dem Handy',
        'Nexus-Knöpfe als Schnellzugriff und Kachel in den Schnelleinstellungen',
        'Offline-Modus mit Abgleich beim nächsten Start',
    ]],
    '5.4 – Voice 2.0' => ['🎙', 'Gruppen-Sprachchats über den eigenen Server.', [
        'Gruppen-Sprachräume (SFU auf dem eigenen Server, eigener TURN)',
        'Sprachräume für VRChat-Gruppen mit Rollen',
        'Push-to-Talk, Geräuschunterdrückung, Lautstärke je Person',
        'Verschlüsselte Übertragung auch in Gruppen',
        'Sprach-Nachrichten im Messenger',
    ]],
    '5.5 – Events & Social' => ['📅', 'Gemeinsam planen, treffen und erinnern.', [
        'Event-Planer mit VRChat-Gruppen-Events, Zusagen und Erinnerungen',
        'Gemeinsame Instanz-Einladungen für Freundesgruppen',
        'Geteilte Foto-Alben (Ende-zu-Ende verschlüsselt)',
        'Treffen-Rückblick: wer, wo, wie lange – als Karte und Zeitachse',
        'Nachrichten an VRChat-Nutzer ohne Nexus (Abruf nach Registrierung)',
    ]],
    '5.6 – Creator & OSC' => ['🛠', 'Werkzeuge für Avatar- und Welt-Bastler.', [
        'Avatar-Parameter-Presets: Outfits und Zustände speichern und laden',
        'OSC-Szenen: mehrere Parameter, Chatbox und Licht in einem Knopf',
        'Welt-Statistiken für eigene Welten (Besuche, Favoriten, Trends)',
        'Poster-Verwaltung direkt in der App (Anbindung an die Website)',
        'OBS-Anbindung: Szenen je Welt, Panik-Szene, Puls-Overlay',
    ]],
    '5.7 – Komfort & Wohlbefinden' => ['🌙', 'Gesund spielen, ohne erhobenen Zeigefinger.', [
        'Schlafmodus: Status, Stummschalten, gedimmtes Overlay, Wecker',
        'Spielzeit-Ziele und sanfte Pausen-Hinweise',
        'Puls-Warnungen (zu hoch / zu niedrig) mit eigenen Grenzen',
        'Smart-Home: Licht reagiert auf Welt, Puls oder Panik (z. B. Hue)',
        'Barrierefreiheit: Schriftgröße, Kontrast, Bildschirmleser',
    ]],
    '5.8 – 🔞 NSFW 2.0' => ['🔞', 'Nur mit 18+-Freigabe sichtbar – Details stehen im NSFW-Changelog der App.', [
        'Erweiterungen für Spielzeug, Szenen und Avatar-Systeme',
        'Mehr Privatsphäre- und Sicherheitsfunktionen',
        'Weitere Integrationen (nur nach 18+-Freigabe)',
    ]],
    '5.9 – Öffnung & Föderation' => ['🛰', 'Nexus spricht mit dem Rest des Internets.', [
        'Fediverse/ActivityPub: föderierte Profile und Beiträge',
        'Öffentliche, dokumentierte Nexus-API (mit Schlüsseln und Limits)',
        'Geräteübergreifender, verschlüsselter Einstellungs-Abgleich',
        'Mehrsprachigkeit ausbauen (weitere Sprachen über die Community)',
    ]],
];
// Stand der Umsetzung (Vorgabe für alle, die der Bearbeitungsmodus nicht ausdrücklich anders gesetzt hat)
$rm_default = [
    // 9.0 (umgesetzt)
    '4er-Raster für alle Seiten (Kacheln S / M / L / XL, keine Lücken, keine Überlappungen)' => 'done',
    'Fenster und Popups immer zwischen den Seitenleisten' => 'done',
    'Chatbox-Editor: Chatbox und Studio in einer Karte mit Live-Vorschau' => 'done',
    'Profil-Fenster mit fester linker Spalte, Gruppen-Moderation zum Aufklappen' => 'done',
    'SteamVR-Werkzeuge: Geräte & Akkus, Controller wiederfinden, Render-Auflösung, Spielbereich' => 'done',
    'Stoppuhr & Timer mit Countdown in der Chatbox' => 'done',
    'Schrift-Generator für Chatbox, Status und Bio' => 'done',
    'VIP-Listen: ein Reiter je Liste, Sortierung, Ko-fi-Protokoll, Selbsttest und CSV-Import' => 'done',
    'Poster-Platzhalter für leere und ausgeschaltete Poster' => 'done',
    'Grafischer Muster-Editor mit Generatoren und Live-Test' => 'done',
    'Verlaufs-Editor mit Stufen, Grenzen und Vorschau-Kurve' => 'done',
    'SteamVR: Spielbereich-Profile speichern und wechseln' => 'done',
    'SteamVR: Render-Auflösung automatisch je Welt' => 'done',
    'SteamVR: Tracker-Übersicht mit Zuordnung (Hüfte, Füße …) und Kalibrier-Hilfe' => 'done',
    'Controller- und Tracker-Akkus auf der Uhr und im HUD' => 'done',
    'Instanz-Warteschlange: automatisch beitreten, sobald ein Platz frei wird' => 'done',
    'Avatar automatisch je Welt wechseln' => 'done',
    'Merkliste für Welten mit Hinweis bei Updates' => 'done',
    'Kachel-Größe auf jeder Seite selbst festlegen und merken' => 'done',

    // Ausblick 6.x (schon begonnen)
    'Dashboard-Baukasten: Widgets per Drag & Drop, Sichtbarkeit je Gast / angemeldet / Rolle' => 'done',
    'Nexus Client-API über WebSocket (lokal, mit Schlüssel und Rechten je App)' => 'done',
    'Stream Deck 2.0: Ordner, Mehrfach-Aktionen, Live-Anzeigen (Puls, Spieler, Welt) direkt auf den Tasten' => 'done',
    'Dashboard-Baukasten im Client: Widgets frei anordnen, eigene Kacheln aus Aktionen bauen' => 'done',
    'Web-API (PHP) mit API-Schlüsseln, Limits und Dokumentations-Seite' => 'done',
    'Öffentliche, dokumentierte Nexus-API (mit Schlüsseln und Limits)' => 'done',
    'Entwickler-Bereich: API-Doku und Plugin-Einreichung für den Marktplatz' => 'done',
    // schon erschienen
    'Avatar-Presets: Outfits und Zustände speichern, laden, als Makro-Schritt' => 'done', 'Komfort: Schlafmodus, Pausen-Hinweise, Puls-Warnungen' => 'done',
    'OBS-Anbindung (obs-websocket 5): Szene je Welt, Panik-Szene, Textquelle' => 'done', 'Unity-Werkzeuge für Avatar- und Welt-Bastler' => 'done',
    'Stabilität: Absturz-Protokoll, schnellere Datenbank, Schutz vor Endlosfehlern' => 'done',
    'Nexus Watch für Wear OS: Puls vom Handgelenk, Hauptmenü, Themen, Hintergrund aus der Uhr-Galerie, Auto-Updater' => 'done',
    'Handy ↔ PC direkt im Heimnetz (Kopplung per Code, feste Aktionsliste)' => 'done',
    'Nexus Pulse: Reddit wieder verfügbar über die offizielle API (Weg über die GhostNode-Webseite)' => 'done', '🔞 NSFW-Ausbau (Details im NSFW-Changelog)' => 'done',
    // Plattform & Marktplatz (seit 4.4)
    'Plugin-Marktplatz in der App (Suchen, Kategorien, Bewertungen, Screenshots)' => 'wip', 'Nur signierte, geprüfte Pakete; Rechte werden vor der Installation angezeigt' => 'done',
    'Automatische Plugin-Updates mit Änderungsprotokoll' => 'done', 'Plugin-SDK mit Vorlagen, Dokumentation und lokalem Test-Modus' => 'done',
    'Einreichen von Plugins über die Website mit Prüf-Workflow' => 'done',
    // Discord-Bot
    'Discord-Bot auf dem eigenen Server (dauerhafte Gateway-Verbindung)' => 'done', 'Slash-Befehle: /status, /welt, /puls, /poster, /release' => 'done',
    'Neue Releases, Events und Poster automatisch posten' => 'done',
    // Web & Foren
    'WoltLab-Core-Plugin: BBCodes [vrcworld] und [vrcavatar] mit Info-Karten' => 'done', 'Nexus-Web-Dashboard im Browser (Freunde, Welten, Kalender – nur lesen)' => 'done',
    // Android
    'Homescreen-Widgets: Freunde online, Puls, nächstes Event' => 'done', 'Nexus-Knöpfe als Schnellzugriff und Kachel in den Schnelleinstellungen' => 'done',
    // Events & Social
    'Event-Planer mit VRChat-Gruppen-Events, Zusagen und Erinnerungen' => 'done', 'Gemeinsame Instanz-Einladungen für Freundesgruppen' => 'done',
    'Treffen-Rückblick: wer, wo, wie lange – als Karte und Zeitachse' => 'done',
    // Creator & OSC
    'Avatar-Parameter-Presets: Outfits und Zustände speichern und laden' => 'done', 'OSC-Szenen: mehrere Parameter, Chatbox und Licht in einem Knopf' => 'done',
    'Welt-Statistiken für eigene Welten (Besuche, Favoriten, Trends)' => 'done', 'OBS-Anbindung: Szenen je Welt, Panik-Szene, Puls-Overlay' => 'done',
    // Komfort
    'Schlafmodus: Status, Stummschalten, gedimmtes Overlay, Wecker' => 'done', 'Spielzeit-Ziele und sanfte Pausen-Hinweise' => 'done', 'Puls-Warnungen (zu hoch / zu niedrig) mit eigenen Grenzen' => 'done',
    // NSFW
    'Erweiterungen für Spielzeug, Szenen und Avatar-Systeme' => 'done', 'Mehr Privatsphäre- und Sicherheitsfunktionen' => 'done', 'Weitere Integrationen (nur nach 18+-Freigabe)' => 'done',
    // Föderation
    'Mehrsprachigkeit ausbauen (weitere Sprachen über die Community)' => 'done',
    // Webseite 2.0
    'Website auf ghostnode-labs.dev umziehen (SSL, E-Mail, DNS)' => 'done', 'Alte Adressen dauerhaft weiterleiten (301), Suchmaschinen informieren' => 'wip',
    'VRChat-Poster: alte Bild-Adressen bleiben gültig (Welten nutzen sie fest)' => 'done', 'VRC Nexus: neue Server-Adressen per Update, alte als Rückfall' => 'done',
    'HypeRate-Weiterleitung und Nexus-Dienste auf Subdomains der neuen Domain' => 'done', 'Discord, GitHub, Patreon und Downloads auf die neue Adresse umstellen' => 'wip',
    'Einheitlicher Kopfbereich mit Menü auf allen Seiten (statt einzelner Zurück-Links)' => 'done', 'Mobiles Menü und durchgehend handytaugliche Seiten' => 'done',
    'Anmelden mit Discord oder dem Nexus-Konto (VRChat-ID)' => 'wip', 'Passkeys und Zwei-Faktor-Anmeldung' => 'done',
    'Persönliches Dashboard: Widgets per Drag & Drop anordnen' => 'done', 'Benachrichtigungen auf der Website (neue Poster, Events, Releases)' => 'wip',
    'Download-Center: alle Versionen, Changelog, Prüfsummen, Android und Windows' => 'wip', 'Nexus-Web-Dashboard: Freunde, Welten, Kalender im Browser' => 'done',
    'Poster 2.0: Zeitplan-Kalender, Statistiken, Freigaben für Gruppen' => 'done', 'Öffentlicher Event-Kalender mit VRChat-Gruppen-Events' => 'done',
    'Rollen- und Rechte-Editor mit Änderungsprotokoll' => 'done', 'Automatische Backups mit Wiederherstellung aus dem Admin-Bereich' => 'wip',
    'Sicherheits-Header (CSP), Anfrage-Limits, Schutz vor Spam' => 'wip',
    // 6.x – bereits umgesetzt (5.4 – 6.0)
    'Oberfläche 2.0: neue Schriftarten, eigene Schrift-Datei, Schriftgröße, Dichte und Ecken' => 'done', 'Akzentfarbe frei wählbar, Kontrast-Modus und Farbschwäche-Modi' => 'done',
    'Lizenzen 2.0: Übersicht aller Schlüssel, Ablauf-Erinnerung, Geräte und Übertragung' => 'done', 'Admin: Schlüssel ausstellen, verlängern, sperren – mit Protokoll' => 'done',
    'Web-API (PHP) mit API-Schlüsseln, Limits und Dokumentations-Seite' => 'done', 'Dashboard-Baukasten: Widgets per Drag & Drop, Sichtbarkeit je Gast / angemeldet / Rolle' => 'done',
    'Profil-Anfragen: 18+-Profile können sich gegenseitig anfragen – nur mit beidseitiger Zustimmung sichtbar' => 'done', 'Privater Vorlieben-Abgleich zwischen freigegebenen Profilen' => 'done',
    'Einverständnis-Check vor jeder gemeinsamen Session' => 'done', 'Kompatibilitäts-Anzeige nur bei gegenseitiger Freigabe' => 'done',
    '18+-Bereich auf der Webseite: Anfragen, Grenzen und Vorlagen auch im Browser' => 'done', 'Anfragen mit Nachricht, Ablauf und Erinnerung – ablehnen ohne Begründung' => 'done',
    'Grenzen-Profil zum Teilen (Ja / Vielleicht / Nein) – beim Anfragen automatisch verglichen' => 'done',
    'Szenen-Vorlagen mit Zeitplan und Steigerung, jederzeit per Safeword beendet' => 'done', 'Szenen-Editor mit Zeitleiste, Stufen und Pausen' => 'done',
    'Fantasie- & Szenen-Baukasten: Ablauf, Rollen und Grenzen gemeinsam festlegen' => 'done',
    // 6.3.0
    'Rechte je verbundener App (nur lesen / Chatbox / Avatar / alles) mit Freigabe-Dialog' => 'done',
    'Automationen 2.0: Wenn-Dann-Regeln (Welt, Uhrzeit, Puls, Freunde) mit Vorschau' => 'done',
    'Automationen teilen und importieren (als Datei oder über den Marktplatz)' => 'done',
    'Globale Suche im Client über Freunde, Welten, Avatare, Einstellungen und Aktionen' => 'done',
    'Befehlspalette 2.0: alle Aktionen, Einstellungen und Seiten per Tastatur' => 'done',
    'Tastenkürzel frei belegbar (auch global, z. B. Panik oder Chatbox)' => 'done',
    'Profil-Sicherung: Einstellungen als Datei exportieren und importieren' => 'done',
    'Benachrichtigungs-Regeln: wer, wann, wie (leise Zeiten, nur Favoriten)' => 'done',
    'Leistungs-Anzeige: Speicher, CPU und Netzwerk von VRC Nexus im Blick' => 'done',
    // 6.4.0
    'Mini-Modus: kleines, immer sichtbares Fenster mit Puls, Welt und Schnellaktionen' => 'done',
    'Chatbox-Studio: Vorschau wie in VRChat, Vorlagen, Platzhalter-Hilfe' => 'done',
    'Makro-Editor mit Bausteinen statt Text (Ziehen & Ablegen, Testlauf)' => 'done',
    'Stream Deck: Seiten je Welt automatisch umschalten, Drehregler für Parameter und Lautstärke' => 'wip',
    // 6.5.0
    'Nexus Watch: Zifferblatt-Anzeigen (Puls, Freunde online) und Schnellaktionen' => 'done',
    'Nexus Watch: Benachrichtigungen (Freund kommt online, Einladung) mit Antwort-Knöpfen' => 'done',
    'Handy als Fernbedienung 2.0: Stream-Deck-Seiten auch auf dem Handy' => 'done',
    'Offline-Modus für Android mit Abgleich beim nächsten Start' => 'done',
    // -
    'Webhooks: Webseite meldet Ereignisse (neuer Beitrag, Event, Release) an eigene Adressen' => 'done',
    'Öffentliche Profilseiten (freiwillig) mit eigener Adresse' => 'done',
    'Benachrichtigungs-Center auf der Webseite (Antworten, Events, Releases)' => 'done',
    'Download-Center mit Prüfsummen und Installationshilfe' => 'done',
    'Nexus Web als installierbare App (PWA) für das Handy' => 'done',
    'Lizenz-Verwaltung im Konto: Schlüssel ansehen, Geräte entfernen, übertragen' => 'done',
    'Themen für die Webseite (Cyber, Neon, Ozean, Wald, Sonnenuntergang, AMOLED)' => 'done',
    'Schriftart und Schriftgröße der Webseite pro Konto' => 'done',
    'Startseite des Kontos frei wählbar (Dashboard, Nexus, Community …)' => 'done',
    'Globale Suche über Seiten, Community, Events und Changelog' => 'done',
    'Zwei-Faktor-Anmeldung auch für Discord-Konten' => 'done',
    'Sitzungen verwalten: alle angemeldeten Geräte sehen und abmelden' => 'done',
    'Kontolöschung und Datenexport (DSGVO) mit einem Klick' => 'done',
    'Installierbare Web-App (PWA) mit Offline-Ansicht' => 'done',
    'Datenschutz-Center mit allen Einstellungen an einem Ort' => 'done',
    // 6.7.0
    'Grenzen-Profil mit Kategorien und Notizen, jederzeit änderbar' => 'done',
    'Safeword-Varianten (Wort, Geste, Knopf, Uhr) überall gleich' => 'done',
    'Privat-Modus 2.0: alles 18+ mit einem Schalter unsichtbar' => 'done',
    'Protokoll nur lokal und verschlüsselt, auf Wunsch automatisch gelöscht' => 'done',
    'Neue Geräte- und Spielzeug-Profile' => 'done',
    'Bessere Hilfe & Erklärungen direkt im 18+-Bereich' => 'done',
    // 7.0.0
    'Clubs im Client: eigener Feed, Chat, Mitgliederliste und Rollen' => 'done',
    'Club-Kalender im Client mit Erinnerung auf Handy und Uhr' => 'done',
    'Clubs & Gruppen mit eigenem Feed, Regeln und Moderatoren' => 'done',
    'Event-Seiten mit Anmeldung, Warteliste und Kalender-Abo' => 'done',
    'Öffentlicher Event-Kalender aller Clubs mit Filter (Sprache, Uhrzeit, Thema)' => 'done',
    'Club-Seiten mit eigenem Design und Banner' => 'done',
    'Bewerbungen & Einlass-Fragen für Clubs' => 'done',
    'Galerie je Club mit Freigabe-Rechten' => 'done',
    'Kalender-Abo je Club (iCal)' => 'done',
    'Club-Archiv: frühere Events mit Fotos und Teilnehmerzahl' => 'done',
    // 7.0.1
    'Handy-Widgets 2.0 (Puls, Freunde, Schnellaktionen)' => 'done',
    // 7.1.0
    'Event-Planer mit Zusagen, Erinnerungen und gemeinsamer Instanz' => 'done',
    'Freundes-Gruppen: gemeinsam einer Instanz beitreten, Sammel-Einladung mit einem Klick' => 'done',
    'Gruppen-Umfragen direkt in der Chatbox' => 'done',
    'Freundschafts-Jubiläen und Geburtstage mit Erinnerung' => 'done',
    'Spiele & Mini-Games für Treffen (Quiz, Würfel, Bingo)' => 'done',
    'Event-Modus: Status, Chatbox und Overlay automatisch fürs Event' => 'done',
    // 7.1.1
    'Einbettbare Widgets für Streams und Websites (Puls, Welt, Status)' => 'done',
    // 7.2.0
    'Moderation 2.0: Wortfilter, Warteschlange, Sperren mit Ablauf, Einspruch' => 'done',
    'Club-Statistiken für Moderatoren' => 'done',
    'Ticket-System für Club-Anfragen' => 'done',
    'Partnerschaften zwischen Clubs' => 'done',
    // 7.2.2
    'Creator-Profile mit Welten, Avataren und Shop-Links' => 'done',
    'Welt- und Avatar-Steckbriefe mit Bewertungen und Tags der Community' => 'done',
    'Discord-Bot 2.0: Clubs, Events und Rollen mit der Webseite abgeglichen' => 'done',
    // 7.3.0
    'Aftercare: sanfter Check-in nach einer Session' => 'done',
    'Vertrauensliste für Partner mit eigenen Rechten' => 'done',
    'Gemeinsames Safeword für Gruppen' => 'done',
    'Event-Ampel für Teilnehmende' => 'done',
    'Gruppen-Szenen mit Rollen und gemeinsamer Steuerung' => 'wip',
    // 7.3.2
    'Private 18+-Clubs mit eigenen Einlassregeln' => 'done',
    'Vorlagen-Bibliothek für Szenen: teilen, bewerten, anpassen' => 'done',
    '18+-Events mit Altersprüfung und Einlass-Liste' => 'done',
    'Club-Moderation für den 18+-Bereich mit eigenem Team' => 'done',
    'Club-Regeln und Grenzen, die Mitglieder vor dem Beitritt bestätigen' => 'done',
    'Paar-Profile (gemeinsames 18+-Profil, beide bestätigen)' => 'done',
    'Einladungen mit Grenzen-Vorschau' => 'done',
    // 8.0.0
    'Automatische Fehlerdiagnose mit Bericht zum Mitschicken' => 'done',
    'Gesundheit: Bewegungs- und Pausenstatistik aus Uhr und Spielzeit' => 'done',
    // 8.0.1
    'Smart-Home: Licht reagiert auf Welt, Puls oder Panik' => 'done',
    'Energie-Modus für Laptops und Steam Deck' => 'done',
    // 8.0.2
    'Verschlüsselter Einstellungs-Abgleich zwischen allen Geräten' => 'done',
    'Portable Version mit allen Daten auf einem Stick' => 'done',
    'Plugin-Rechte 2.0 mit Laufzeit-Kontrolle' => 'done',
    'Mehrere Bildschirme: Fenster und Overlays je Monitor merken' => 'done',
    // 8.0.3
    'Sprachsteuerung lokal (Befehle per Stimme)' => 'done',
    'Barrierefreie Tastatur-Bedienung überall' => 'done',
    'Barrierefreiheit: Schriftgröße, Kontrast, Bildschirmleser' => 'done',
    'Themes-Marktplatz und Barrierefreiheit (Schriftgröße, Kontrast, Bildschirmleser)' => 'done',
    // 8.0.4
    'Linux- und macOS-Version des Clients' => 'done',
    'Cloud-freier Abgleich zwischen PC und Laptop im Heimnetz' => 'done',
    'Begleiter für Steam Deck und Standalone-Headsets' => 'wip',
    // 8.0.5
    'VR-Overlay 2.0 mit Handmenü' => 'done',
    'Uhr-App 2.0 mit eigener Zifferblatt-Auswahl' => 'done',
    // -
    'Status-Seite für alle Dienste' => 'done',
    'Status-Seite für alle Dienste (nexus.php, HypeRate-Weiterleitung, Discord-Bot)' => 'done',
    'Status-Benachrichtigungen bei Störungen (Discord, E-Mail)' => 'done',
    'API-Version 2 mit Paginierung und Webhooks-Signatur' => 'done',
    // -
    'Automatische Backups mit Wiederherstellung' => 'done',
    // -
    'Entwickler-Portal: API-Schlüssel, Plugin-SDK und Einreichung an einem Ort' => 'done',
    // -
    'Leistung: Bilder als WebP, Zwischenspeicher, schnelle Ladezeiten' => 'done',
    // -
    'Selbst hosten: Paket für eigene Server' => 'done',
    // -
    'Mehrsprachig (Deutsch, Englisch, Französisch, Japanisch)' => 'wip',
    // -
    'OAuth für Fremd-Apps („Mit GhostNode anmelden“)' => 'done',
    // -
    'Übersetzungs-Werkzeug für die Community' => 'done',
    // -
    'Offene Schnittstelle für Bots anderer Communities' => 'done',
    // -
    'Mehrere Domains und Weiterleitungen verwalten' => 'done',
    // -
    'Barrierefreiheit nach WCAG für alle Seiten' => 'wip',
    // -
    'Föderation: mehrere Nexus-Server tauschen Profile und Clubs aus' => 'done',
    // 8.0.9
    'Notfall-Stopp auf allen Geräten gleichzeitig' => 'done',
    // 8.0.10
    'Automatische Pausen nach Zeit oder Puls' => 'done',
    // 8.0.11
    'Geräte-Hub: alle Geräte an einem Ort, mit Akkustand' => 'done',
    // 8.0.12
    'Lokale Muster-Bibliothek mit Vorschau' => 'done',
    // 8.0.13
    'Teilen von Mustern nur Ende-zu-Ende verschlüsselt' => 'done',
    'Sichtbarkeit je Gerät und Person einstellbar' => 'done',
    'Synchronisation mit Audio und Musik' => 'done',
    'Haptik-Muster aus Musik und Video' => 'done',
    'Fernsteuerung über das Internet ohne offene Ports' => 'done',
    // 8.0.14
    'Latenz-Ausgleich für synchrone Szenen' => 'done',
    'Gesten-Steuerung über Uhr und Controller' => 'done',
    // 8.0.15
    'Sicherheits-Center: Notfall-Kontakte und gemeinsame Sperrlisten' => 'done',
    // 8.0.16
    'Unterstützung für Wearables und weitere Haptik' => 'done',
    // 8.0.17
    'Lokaler Szenen-Begleiter ohne Cloud' => 'done',
    // -
    'Sichere Verbindungen zwischen Servern (Föderation) für Fernsteuerung' => 'done',
    // 9.9 (12.12.2026): 🔞-Punkte abgeglichen – umgesetzt in 9.0 – 9.4, neu in 9.9 (Grenzen-Vergleich, Zeitleiste, Nachbesprechung, Lizenz & Melden)
    'Neue Schnittstellen für weitere Geräte und Inhalte' => 'done',
    'Großes 18+-Update für alle Bereiche: einheitliche Oberfläche und Einstellungen' => 'done',
    'Vertrauens-Stufen für Partner' => 'done',
    'Nachbesprechung (Feedback) nach Gruppen-Szenen' => 'done',
    'Werkzeuge für 18+-Creator (Avatar-Systeme prüfen und testen)' => 'done',
    'Eigene 18+-Szenen und Vorlagen im Marktplatz – nur freigeschaltet sichtbar' => 'done',
    'Kompatibilitäts-Liste für Avatar-Systeme und Geräte' => 'done',
    'Kompatibilitäts-Tests für 18+-Avatar-Systeme' => 'done',
    'Vorlagen für 18+-Avatar-Menüs' => 'done',
    'Creator-Bereich nur für 18+-Inhalte mit Altersprüfung' => 'done',
    'Bewertungen für 18+-Assets (nur freigeschaltet)' => 'done',
    'Muster- und Szenen-Packs von Creators' => 'done',
    'Hinweise zu Plattform-Regeln für Creator' => 'done',
    'Vorschau ohne Inhalte für nicht Freigeschaltete' => 'done',
    'Melde-Werkzeuge für Creator' => 'done',
    'Lizenz-Hinweise für 18+-Assets' => 'done',
    'Test-Modus ohne echte Geräte' => 'done',
    'Muster am Musik-Takt ausrichten' => 'done',
    'Profile je Partner für Verlauf und Grenzen' => 'done',
    'Muster aus einer Aufnahme erzeugen und nachbearbeiten' => 'done',
    'Ein durchgehendes 18+-Erlebnis über alle Geräte mit denselben Grenzen und Einstellungen' => 'done',
    'Privatsphäre zuerst: alles Intime bleibt verschlüsselt und auf Wunsch nur lokal' => 'done',
    'Einheitliche 18+-Einstellungen für App, Uhr, Handy und Webseite' => 'done',
    'Alles Intime auf Wunsch nur lokal' => 'done',
    'Ein-Klick-Privat für alle Geräte' => 'done',
    'Gemeinsame Grenzen über alle Funktionen' => 'done',
    'Neue Schnittstellen über Plugins (geprüft)' => 'done',
    'Sicherheits-Prüfung für alle 18+-Funktionen' => 'done',
    'Klare Erklärungen und Einverständnis überall' => 'done',
    'Export und Löschung aller 18+-Daten' => 'done',
    'Langzeit-Pflege: Geräte-Updates und Kompatibilität' => 'done',
    'Community-Regeln für 18+ an einem Ort' => 'done',
    // 9.8 (12.12.2026): Abgleich mit den App-Releases 8.1 – 9.8
    'Sprachanrufe auf dem Handy' => 'done',
    'Offline-Modus mit Abgleich beim nächsten Start' => 'done',
    'Gruppen-Sprachräume (SFU auf dem eigenen Server, eigener TURN)' => 'done',
    'Sprachräume für VRChat-Gruppen mit Rollen' => 'done',
    'Push-to-Talk, Geräuschunterdrückung, Lautstärke je Person' => 'done',
    'Verschlüsselte Übertragung auch in Gruppen' => 'done',
    'Fediverse/ActivityPub: föderierte Profile und Beiträge' => 'done',
    'Geräteübergreifender, verschlüsselter Einstellungs-Abgleich' => 'done',
    'WoltLab: VRChat-Profilfeld, Online-Box und Kopplung mit dem Nexus-Konto' => 'done',
    'Öffentliche Profilseiten mit eigener Adresse (freiwillig)' => 'done',
    'Passkeys als Anmeldung' => 'done',
    'Gruppen-Sprachräume (eigener Server, Rollen, Push-to-Talk)' => 'done',
    'Fediverse-Anbindung für öffentliche Beiträge (Opt-in)' => 'done',
    'Creator-Studio: Avatar-Parameter, Menüs und OSC-Funktionen visuell planen und testen' => 'done',
    'Welt-Statistiken für eigene Welten (Besuche, Favoriten, Trends, Spitzenzeiten)' => 'done',
    'Avatar-Test-Bank: Presets, Ausdrücke und Parameter automatisch durchspielen' => 'done',
    'Unity-Werkzeuge 2.0: Nexus-Funktionen per Klick in Avatar und Welt einbauen' => 'done',
    'Foto-Studio: Kamera-Fahrten, Serienbilder und Bearbeitung im Client' => 'done',
    'Welt-Planer: Treffen in eigenen Welten mit Statistik' => 'done',
    'Avatar-Galerie mit Vorschau, Tags und Notizen' => 'done',
    'Shader- und Leistungs-Check für Avatare' => 'done',
    'Ausdrucks-Rekorder: Gesichtsausdrücke als Preset' => 'done',
    'OSC-Szenen teilen mit Vorschau' => 'done',
    'Stream-Werkzeuge: Szenen, Overlays und Alerts aus einer Hand' => 'done',
    'Video-Clips der letzten Minuten auf Knopfdruck' => 'done',
    'Musik-Visualisierung für Avatare über OSC' => 'done',
    'Marktplatz 2.0: Plugins, Widgets, Themes, Automationen und Szenen an einem Ort' => 'done',
    'Creator-Seiten mit Portfolio, Aufträgen und Warteliste' => 'done',
    'Wettbewerbe und Game-Jams mit Abstimmung' => 'done',
    'Unterstützer-Modell für Creator (Links zu eigenen Shops, keine Provision)' => 'done',
    'Auftrags-Board für Avatare, Welten und Kunst' => 'done',
    'Tutorial-Bereich mit Videos und Schritten' => 'done',
    'Asset-Sammlung mit Lizenz-Hinweisen' => 'done',
    'Kollaborations-Suche (Leute für Projekte finden)' => 'done',
    'Showcase-Seite mit wöchentlichen Highlights' => 'done',
    'Statistiken für Creator-Seiten' => 'done',
    'Newsletter für Creator-Neuigkeiten (Opt-in)' => 'done',
    'Gruppen-Dashboard für Moderatoren im Web (Bans, Rollen, Protokoll)' => 'done',
    'VIP-Tafel 2.0: Abzeichen-Farben je Gruppe und Animationen' => 'done',
    'Profil-Widgets im 4er-Raster frei anordnen' => 'done',
    'Plugins 2.0: abgeschottet, mit eigener Oberfläche im Client und auf der Webseite' => 'done',
    'Lokaler Assistent (ohne Cloud) für Fragen, Einstellungen und Automationen' => 'done',
    'Komplett anpassbare Oberfläche (Layouts teilen)' => 'done',
    'Arbeitsbereiche: Spielen, Streamen, Bauen, Moderieren' => 'done',
    'Zeitleiste über alles: Treffen, Fotos, Chats, Events' => 'done',
    'Plugins mit eigener Einstellungs-Seite' => 'done',
    'Smarte Vorschläge (lokal) für Status, Welten und Freunde' => 'done',
    'Komplette Offline-Hilfe mit Suche' => 'done',
    'Gesamt-Statistik „Mein VRChat-Jahr“' => 'done',
    'Familien-/Gruppen-Freigaben für geteilte PCs' => 'done',
    'Nexus-Begleiter in VR (Handmenü mit allen Funktionen)' => 'done',
    'Webseite und Client teilen dieselben Bausteine und dasselbe Design-System' => 'done',
    'Community-Verwaltung für fremde Gruppen und Clubs (als Dienst)' => 'done',
    'Offene Dokumentation aller Schnittstellen mit Spielwiese zum Ausprobieren' => 'done',
    'Alles im selben Design wie der Client' => 'done',
    'Webseite und App teilen Widgets und Layouts' => 'done',
    'Komplette API-Spielwiese im Browser' => 'done',
    'Statistik-Center für die Besitzerin' => 'done',
    'Automatisierte Moderation mit Mensch-Kontrolle' => 'done',
    'Archiv aller Versionen und Ankündigungen' => 'done',
    'Mehrsprachige Hilfe und Wiki' => 'done',
    'Öffentliche Roadmap mit Abstimmung' => 'done',
    'Rückmelde-Center für Ideen und Fehler' => 'done',
    'SteamVR: Controller-Belegung in der App anzeigen und ändern' => 'done',
    'VR-Bewegung: Sofortdrehung, Boden heben/senken, Flug-Turbo, Pause und Positions-Marken' => 'done',
    'DNS-Ausweichweg: App bleibt verbunden, wenn die Domain ausfällt' => 'done',
    'Nexus-Konto mit GhostNode verbinden (ohne Bio-Code)' => 'done',
    'Push-Benachrichtigungen ohne Google-Zwang (eigener Dienst)' => 'wip',
// 9.9 (12.12.2026): 32 Punkte aus den Paketen A–H auf erledigt gesetzt (Rest in Arbeit: Bühnen-Modus, Bewertungen, Seiten-Baukasten)
    'Sprach-Nachrichten im Messenger' => 'done',
    'Geteilte Foto-Alben (Ende-zu-Ende verschlüsselt)' => 'done',
    'Geteilte Foto-Alben, Ende-zu-Ende verschlüsselt' => 'done',
    'Nachrichten an VRChat-Nutzer ohne Nexus (Abruf nach Registrierung)' => 'done',
    'Poster-Verwaltung direkt in der App (Anbindung an die Website)' => 'done',
    'Discord- und Nexus-Konto koppeln; Supporter- und 18+-Rollen automatisch' => 'done',
    'Warnliste und Mod-Meldungen in einen Mod-Kanal' => 'done',
    '„Wer ist gerade in VRChat online“ (nur mit Freigabe)' => 'done',
    'Einstellungen und Daten je Plugin sichern und wiederherstellen' => 'done',
    'Gemeinsame Foto-Wand nach einem Event' => 'done',
    'Erinnerungen: „Heute vor einem Jahr“ mit Fotos und Welten' => 'done',
    'Treffen-Karte: wer, wo, wie lange – als Zeitachse' => 'done',
    'Treffpunkt-Vorschläge: Welten, in denen deine Freunde gern sind' => 'done',
    'Anwesenheit & Punkte für Club-Mitglieder (freiwillig)' => 'done',
    'Rollen-Abzeichen im Client (Mod, Creator, Supporter)' => 'done',
    'Gemeinsame Event-Planung mit Aufgabenliste' => 'done',
    'Spenden- und Unterstützer-Ziele für Clubs (Links, keine Provision)' => 'done',
    'Event-Seiten mit Anmeldung, Erinnerung und Kalender-Export' => 'done',
    'Creator-Verifizierung mit Abzeichen' => 'done',
    'Portfolio-Galerie mit Kategorien' => 'done',
    'Vorlagen-Sammlung für Chatbox, Overlays und Tasten' => 'done',
    'Offline-Modus mit Zwischenspeicher für Freunde, Welten und Avatare' => 'done',
    'Live-Untertitel als Overlay für Streams' => 'done',
    'Live-Untertitel und Übersetzung lokal, ohne Cloud' => 'done',
    'Bühnen-Modus für Events: Sprecher, Zuhörer, Hand heben' => 'wip',
    'Bewertungen und Erfahrungsberichte' => 'wip',
    'Seiten-Baukasten: eigene Seiten aus Blöcken zusammenstellen' => 'wip',
];
$released5 = ['5.0.0', '5.1.0', '5.1.1', '5.2.0', '5.2.1', '5.2.2', '5.2.3', '5.2.4', '5.2.5', '5.3.0', '5.4.0', '5.4.1', '5.5.0', '5.6.0', '6.0.0', '6.1.0', '6.2.0', '6.3.0', '6.3.1', '6.3.2', '6.4.0', '6.5.0', '6.7.0', '7.0.0', '7.0.1', '7.1.0', '7.1.1', '7.2.0', '7.2.2', '7.3.0', '7.3.2', '8.0.0', '8.0.1', '8.0.2', '8.0.3', '8.0.4', '8.0.5', '8.0.9', '8.0.10', '8.0.11', '8.0.12', '8.0.13', '8.0.14', '8.0.15', '8.0.16', '8.0.17', '8.0.18', '8.0.19', '8.0.20', '8.0.21', '8.1.0', '8.1.1', '8.1.2', '8.2.0', '8.3.0', '8.3.1', '8.3.2', '8.3.3', '8.4.0', '8.5.0', '8.5.1', '8.5.2', '8.5.3', '8.5.4', '9.0.0', '9.1.0', '9.2.0', '9.3.0', '9.4.0', '9.5.1', '9.5.2', '9.5.3', '9.6.0', '9.7.0', '9.7.1', '9.8.0'];   // bei jedem Release ergänzen
$ideas_done = ['Wallpaper Engine: Wallpaper je Welt oder Uhrzeit', 'Twitch/YouTube-Chat in die VRChat-Chatbox', 'Spotify/Musik-Steuerung aus dem VR-Overlay', 'Avatar-Galerie mit Tags und Suche', 'Gruppen-Statistiken für Moderatoren', 'Themes-Marktplatz für die Oberfläche', 'Steam Deck als zweiter Bildschirm'];

// =====================================================================================================
// Ausblick: fünf Major-Versionen (6.x – 10.x) – je Webseite, Client und 🔞 (öffentlich bewusst zurückhaltend formuliert)
// =====================================================================================================
$planFuture = [
    '6.0 – „Verbunden“: Plattform, Baukasten & Anfragen' => ['🔌', 'Nexus wird zur Plattform: alles per API steuerbar, Dashboard, Stream Deck und Automationen frei zusammenstellbar. Geplant in Schritten 6.0 – 6.5.', [
        '🖥 Client' => [
            'Nexus Client-API über WebSocket (lokal, mit Schlüssel und Rechten je App)',
            'Rechte je verbundener App (nur lesen / Chatbox / Avatar / alles) mit Freigabe-Dialog',
            'Stream Deck 2.0: Ordner, Mehrfach-Aktionen, Live-Anzeigen (Puls, Spieler, Welt) direkt auf den Tasten',
            'Stream Deck: Seiten je Welt automatisch umschalten, Drehregler für Parameter und Lautstärke',
            'Dashboard-Baukasten im Client: Widgets frei anordnen, eigene Kacheln aus Aktionen bauen',
            'Automationen 2.0: Wenn-Dann-Regeln (Welt, Uhrzeit, Puls, Freunde) mit Vorschau',
            'Automationen teilen und importieren (als Datei oder über den Marktplatz)',
            'Makro-Editor mit Bausteinen statt Text (Ziehen & Ablegen, Testlauf)',
            'Nexus Watch: Zifferblatt-Anzeigen (Puls, Freunde online) und Schnellaktionen',
            'Nexus Watch: Benachrichtigungen (Freund kommt online, Einladung) mit Antwort-Knöpfen',
            'Handy als Fernbedienung 2.0: Stream-Deck-Seiten auch auf dem Handy',
            'Offline-Modus für Android mit Abgleich beim nächsten Start',
            'Globale Suche im Client über Freunde, Welten, Avatare, Einstellungen und Aktionen',
            'Oberfläche 2.0: neue Schriftarten, eigene Schrift-Datei, Schriftgröße, Dichte und Ecken',
            'Akzentfarbe frei wählbar, Kontrast-Modus und Farbschwäche-Modi',
            'Befehlspalette 2.0: alle Aktionen, Einstellungen und Seiten per Tastatur',
            'Tastenkürzel frei belegbar (auch global, z. B. Panik oder Chatbox)',
            'Lizenzen 2.0: Übersicht aller Schlüssel, Ablauf-Erinnerung, Geräte und Übertragung',
            'Profil-Sicherung: Einstellungen als Datei exportieren und importieren',
            'Mini-Modus: kleines, immer sichtbares Fenster mit Puls, Welt und Schnellaktionen',
            'Benachrichtigungs-Regeln: wer, wann, wie (leise Zeiten, nur Favoriten)',
            'Chatbox-Studio: Vorschau wie in VRChat, Vorlagen, Platzhalter-Hilfe',
            'Leistungs-Anzeige: Speicher, CPU und Netzwerk von VRC Nexus im Blick',
        ],
        '🌐 Webseite' => [
            'Web-API (PHP) mit API-Schlüsseln, Limits und Dokumentations-Seite',
            'Webhooks: Webseite meldet Ereignisse (neuer Beitrag, Event, Release) an eigene Adressen',
            'Dashboard-Baukasten: Widgets per Drag & Drop, Sichtbarkeit je Gast / angemeldet / Rolle',
            'Widget-Marktplatz: eigene Widgets einreichen, prüfen lassen, installieren',
            'Öffentliche Profilseiten (freiwillig) mit eigener Adresse',
            'Benachrichtigungs-Center auf der Webseite (Antworten, Events, Releases)',
            'Passkeys als Anmeldung',
            'Download-Center mit Prüfsummen und Installationshilfe',
            'Nexus Web: Freunde-Orte, Spielerliste und Instanz-Verlauf wie im Client',
            'Nexus Web als installierbare App (PWA) für das Handy',
            'Lizenz-Verwaltung im Konto: Schlüssel ansehen, Geräte entfernen, übertragen',
            'Admin: Schlüssel ausstellen, verlängern, sperren – mit Protokoll',
            'Themen für die Webseite (Cyber, Neon, Ozean, Wald, Sonnenuntergang, AMOLED)',
            'Schriftart und Schriftgröße der Webseite pro Konto',
            'Startseite des Kontos frei wählbar (Dashboard, Nexus, Community …)',
            'Globale Suche über Seiten, Community, Events und Changelog',
            'Zwei-Faktor-Anmeldung auch für Discord-Konten',
            'Sitzungen verwalten: alle angemeldeten Geräte sehen und abmelden',
            'Kontolöschung und Datenexport (DSGVO) mit einem Klick',
            'Seiten-Baukasten: eigene Seiten aus Blöcken zusammenstellen',
        ],
        '🔞 NSFW-Major' => [
            'Profil-Anfragen: 18+-Profile können sich gegenseitig anfragen – nur mit beidseitiger Zustimmung sichtbar',
            'Privater Vorlieben-Abgleich zwischen freigegebenen Profilen',
            'Fantasie- & Szenen-Baukasten: Ablauf, Rollen und Grenzen gemeinsam festlegen',
            'Neue Schnittstellen für weitere Geräte und Inhalte',
            'Einverständnis-Check vor jeder gemeinsamen Session',
            'Grenzen-Profil zum Teilen (Ja / Vielleicht / Nein) – beim Anfragen automatisch verglichen',
            'Szenen-Vorlagen mit Zeitplan und Steigerung, jederzeit per Safeword beendet',
            '18+-Bereich auf der Webseite: Anfragen, Grenzen und Vorlagen auch im Browser',
            'Großes 18+-Update für alle Bereiche: einheitliche Oberfläche und Einstellungen',
            'Grenzen-Profil mit Kategorien und Notizen, jederzeit änderbar',
            'Anfragen mit Nachricht, Ablauf und Erinnerung – ablehnen ohne Begründung',
            'Kompatibilitäts-Anzeige nur bei gegenseitiger Freigabe',
            'Szenen-Editor mit Zeitleiste, Stufen und Pausen',
            'Safeword-Varianten (Wort, Geste, Knopf, Uhr) überall gleich',
            'Privat-Modus 2.0: alles 18+ mit einem Schalter unsichtbar',
            'Protokoll nur lokal und verschlüsselt, auf Wunsch automatisch gelöscht',
            'Neue Geräte- und Spielzeug-Profile',
            'Bessere Hilfe & Erklärungen direkt im 18+-Bereich',
        ],
    ]],
    '7.0 – „Gemeinsam“: Clubs, Events & Erlebnisse' => ['🫂', 'Aus der Community werden Clubs und Treffen – planen, erleben, erinnern. Geplant in Schritten 7.0 – 7.5.', [
        '🖥 Client' => [
            'Event-Planer mit Zusagen, Erinnerungen und gemeinsamer Instanz',
            'Clubs im Client: eigener Feed, Chat, Mitgliederliste und Rollen',
            'Gruppen-Sprachräume (eigener Server, Rollen, Push-to-Talk)',
            'Bühnen-Modus für Events: Sprecher, Zuhörer, Hand heben',
            'Geteilte Foto-Alben, Ende-zu-Ende verschlüsselt',
            'Treffen-Karte: wer, wo, wie lange – als Zeitachse',
            'Freundes-Gruppen: gemeinsam einer Instanz beitreten, Sammel-Einladung mit einem Klick',
            'Live-Untertitel und Übersetzung lokal, ohne Cloud',
            'Erinnerungen: „Heute vor einem Jahr“ mit Fotos und Welten',
            'Club-Kalender im Client mit Erinnerung auf Handy und Uhr',
            'Gemeinsame Playlists für Treffen (Musik-Sync über die Instanz)',
            'Rollen-Abzeichen im Client (Mod, Creator, Supporter)',
            'Treffpunkt-Vorschläge: Welten, in denen deine Freunde gern sind',
            'Gruppen-Umfragen direkt in der Chatbox',
            'Freundschafts-Jubiläen und Geburtstage mit Erinnerung',
            'Spiele & Mini-Games für Treffen (Quiz, Würfel, Bingo)',
            'Gemeinsame Foto-Wand nach einem Event',
            'Anwesenheit & Punkte für Club-Mitglieder (freiwillig)',
            'Event-Modus: Status, Chatbox und Overlay automatisch fürs Event',
        ],
        '🌐 Webseite' => [
            'Clubs & Gruppen mit eigenem Feed, Regeln und Moderatoren',
            'Event-Seiten mit Anmeldung, Warteliste und Kalender-Abo',
            'Öffentlicher Event-Kalender aller Clubs mit Filter (Sprache, Uhrzeit, Thema)',
            'Creator-Profile mit Welten, Avataren und Shop-Links',
            'Welt- und Avatar-Steckbriefe mit Bewertungen und Tags der Community',
            'Moderation 2.0: Wortfilter, Warteschlange, Sperren mit Ablauf, Einspruch',
            'Fediverse-Anbindung für öffentliche Beiträge (Opt-in)',
            'Discord-Bot 2.0: Clubs, Events und Rollen mit der Webseite abgeglichen',
            'Club-Seiten mit eigenem Design und Banner',
            'Bewerbungen & Einlass-Fragen für Clubs',
            'Club-Statistiken für Moderatoren',
            'Gemeinsame Event-Planung mit Aufgabenliste',
            'Ticket-System für Club-Anfragen',
            'Galerie je Club mit Freigabe-Rechten',
            'Kalender-Abo je Club (iCal)',
            'Partnerschaften zwischen Clubs',
            'Spenden- und Unterstützer-Ziele für Clubs (Links, keine Provision)',
            'Club-Archiv: frühere Events mit Fotos und Teilnehmerzahl',
        ],
        '🔞 NSFW-Major' => [
            'Private 18+-Clubs mit eigenen Einlassregeln',
            'Gemeinsame Szenen für Paare und Gruppen, synchron über mehrere Geräte',
            'Vorlagen-Bibliothek für Szenen: teilen, bewerten, anpassen',
            'Aftercare: sanfter Check-in nach einer Session',
            'Vertrauensliste für Partner mit eigenen Rechten',
            '18+-Events mit Altersprüfung und Einlass-Liste',
            'Club-Moderation für den 18+-Bereich mit eigenem Team',
            'Club-Regeln und Grenzen, die Mitglieder vor dem Beitritt bestätigen',
            'Paar-Profile (gemeinsames 18+-Profil, beide bestätigen)',
            'Gruppen-Szenen mit Rollen und gemeinsamer Steuerung',
            'Einladungen mit Grenzen-Vorschau',
            'Vertrauens-Stufen für Partner',
            'Gemeinsames Safeword für Gruppen',
            'Private Medien-Ordner je Club, verschlüsselt',
            'Moderations-Werkzeuge speziell für 18+-Clubs',
            'Event-Ampel für Teilnehmende',
            'Nachbesprechung (Feedback) nach Gruppen-Szenen',
        ],
    ]],
    '8.0 – „Überall“: Geräte, Föderation & Komfort' => ['🛰', 'Nexus läuft auf allen Geräten und spricht mit anderen Diensten – ohne Kontrolle abzugeben.', [
        '🖥 Client' => [
            'VR-Overlay 2.0 mit Handmenü',
            'Begleiter für Steam Deck und Standalone-Headsets',
            'Linux- und macOS-Version des Clients',
            'Smart-Home: Licht reagiert auf Welt, Puls oder Panik',
            'Verschlüsselter Einstellungs-Abgleich zwischen allen Geräten',
            'Themes-Marktplatz und Barrierefreiheit (Schriftgröße, Kontrast, Bildschirmleser)',
            'Gesundheit: Bewegungs- und Pausenstatistik aus Uhr und Spielzeit',
            'Mehrere Bildschirme: Fenster und Overlays je Monitor merken',
            'Cloud-freier Abgleich zwischen PC und Laptop im Heimnetz',
            'Uhr-App 2.0 mit eigener Zifferblatt-Auswahl',
            'Handy-Widgets 2.0 (Puls, Freunde, Schnellaktionen)',
            'Sprachsteuerung lokal (Befehle per Stimme)',
            'Energie-Modus für Laptops und Steam Deck',
            'Automatische Fehlerdiagnose mit Bericht zum Mitschicken',
            'Plugin-Rechte 2.0 mit Laufzeit-Kontrolle',
            'Barrierefreie Tastatur-Bedienung überall',
            'Portable Version mit allen Daten auf einem Stick',
        ],
        '🌐 Webseite' => [
            'Installierbare Web-App (PWA) mit Offline-Ansicht',
            'Status-Seite für alle Dienste',
            'Mehrsprachig (Deutsch, Englisch, Französisch, Japanisch)',
            'Entwickler-Portal: API-Schlüssel, Plugin-SDK und Einreichung an einem Ort',
            'Selbst hosten: Paket für eigene Server',
            'Föderation: mehrere Nexus-Server tauschen Profile und Clubs aus',
            'Leistung: Bilder als WebP, Zwischenspeicher, schnelle Ladezeiten',
            'Barrierefreiheit nach WCAG für alle Seiten',
            'Mehrere Domains und Weiterleitungen verwalten',
            'Automatische Backups mit Wiederherstellung',
            'Status-Benachrichtigungen bei Störungen (Discord, E-Mail)',
            'API-Version 2 mit Paginierung und Webhooks-Signatur',
            'OAuth für Fremd-Apps („Mit GhostNode anmelden“)',
            'Offene Schnittstelle für Bots anderer Communities',
            'Übersetzungs-Werkzeug für die Community',
            'Datenschutz-Center mit allen Einstellungen an einem Ort',
        ],
        '🔞 NSFW-Major' => [
            'Unterstützung für Wearables und weitere Haptik',
            'Synchronisation mit Audio und Musik',
            'Lokaler Szenen-Begleiter ohne Cloud',
            'Sichere Verbindungen zwischen Servern (Föderation) für Fernsteuerung',
            'Sicherheits-Center: Notfall-Kontakte und gemeinsame Sperrlisten',
            'Geräte-Hub: alle Geräte an einem Ort, mit Akkustand',
            'Fernsteuerung über das Internet ohne offene Ports',
            'Latenz-Ausgleich für synchrone Szenen',
            'Haptik-Muster aus Musik und Video',
            'Notfall-Stopp auf allen Geräten gleichzeitig',
            'Gesten-Steuerung über Uhr und Controller',
            'Lokale Muster-Bibliothek mit Vorschau',
            'Teilen von Mustern nur Ende-zu-Ende verschlüsselt',
            'Automatische Pausen nach Zeit oder Puls',
            'Sichtbarkeit je Gerät und Person einstellbar',
        ],
    ]],
    '9.0 – „Kreativ“: Creator-Studio & Marktplatz 2.0' => ['🎨', 'Werkzeuge für Leute, die Welten, Avatare und Events bauen – vom ersten Entwurf bis zum Verkauf.', [
        '🖥 Client' => [
            'Creator-Studio: Avatar-Parameter, Menüs und OSC-Funktionen visuell planen und testen',
            'Welt-Statistiken für eigene Welten (Besuche, Favoriten, Trends, Spitzenzeiten)',
            'Avatar-Test-Bank: Presets, Ausdrücke und Parameter automatisch durchspielen',
            'Unity-Werkzeuge 2.0: Nexus-Funktionen per Klick in Avatar und Welt einbauen',
            'Foto-Studio: Kamera-Fahrten, Serienbilder und Bearbeitung im Client',
            'Welt-Planer: Treffen in eigenen Welten mit Statistik',
            'Avatar-Galerie mit Vorschau, Tags und Notizen',
            'Shader- und Leistungs-Check für Avatare',
            'Ausdrucks-Rekorder: Gesichtsausdrücke als Preset',
            'OSC-Szenen teilen mit Vorschau',
            'Stream-Werkzeuge: Szenen, Overlays und Alerts aus einer Hand',
            'Video-Clips der letzten Minuten auf Knopfdruck',
            'Musik-Visualisierung für Avatare über OSC',
            'Live-Untertitel als Overlay für Streams',
            'Vorlagen-Sammlung für Chatbox, Overlays und Tasten',
            '4er-Raster für alle Seiten (Kacheln S / M / L / XL, keine Lücken, keine Überlappungen)',
            'Fenster und Popups immer zwischen den Seitenleisten',
            'Chatbox-Editor: Chatbox und Studio in einer Karte mit Live-Vorschau',
            'Profil-Fenster mit fester linker Spalte, Gruppen-Moderation zum Aufklappen',
            'SteamVR-Werkzeuge: Geräte & Akkus, Controller wiederfinden, Render-Auflösung, Spielbereich',
            'Stoppuhr & Timer mit Countdown in der Chatbox',
            'Schrift-Generator für Chatbox, Status und Bio',
            'SteamVR: Spielbereich-Profile speichern und wechseln',
            'SteamVR: Render-Auflösung automatisch je Welt',
            'SteamVR: Tracker-Übersicht mit Zuordnung (Hüfte, Füße …) und Kalibrier-Hilfe',
            'Controller- und Tracker-Akkus auf der Uhr und im HUD',
            'Instanz-Warteschlange: automatisch beitreten, sobald ein Platz frei wird',
            'Avatar automatisch je Welt wechseln',
            'Merkliste für Welten mit Hinweis bei Updates',
            'Offline-Modus mit Zwischenspeicher für Freunde, Welten und Avatare',
            'Kachel-Größe auf jeder Seite selbst festlegen und merken',
            'SteamVR: Controller-Belegung in der App anzeigen und ändern',
            'VR-Bewegung: Sofortdrehung, Boden heben/senken, Flug-Turbo, Pause und Positions-Marken',
            'DNS-Ausweichweg: App bleibt verbunden, wenn die Domain ausfällt',
            'Nexus-Konto mit GhostNode verbinden (ohne Bio-Code)',
        ],
        '🌐 Webseite' => [
            'Marktplatz 2.0: Plugins, Widgets, Themes, Automationen und Szenen an einem Ort',
            'Creator-Seiten mit Portfolio, Aufträgen und Warteliste',
            'Poster 2.0: Zeitplan-Kalender, Statistiken, Freigaben für Gruppen',
            'Wettbewerbe und Game-Jams mit Abstimmung',
            'Unterstützer-Modell für Creator (Links zu eigenen Shops, keine Provision)',
            'Creator-Verifizierung mit Abzeichen',
            'Portfolio-Galerie mit Kategorien',
            'Auftrags-Board für Avatare, Welten und Kunst',
            'Bewertungen und Erfahrungsberichte',
            'Tutorial-Bereich mit Videos und Schritten',
            'Asset-Sammlung mit Lizenz-Hinweisen',
            'Kollaborations-Suche (Leute für Projekte finden)',
            'Showcase-Seite mit wöchentlichen Highlights',
            'Statistiken für Creator-Seiten',
            'Newsletter für Creator-Neuigkeiten (Opt-in)',
            'VIP-Listen: ein Reiter je Liste, Sortierung, Ko-fi-Protokoll, Selbsttest und CSV-Import',
            'Poster-Platzhalter für leere und ausgeschaltete Poster',
            'Event-Seiten mit Anmeldung, Erinnerung und Kalender-Export',
            'Gruppen-Dashboard für Moderatoren im Web (Bans, Rollen, Protokoll)',
            'VIP-Tafel 2.0: Abzeichen-Farben je Gruppe und Animationen',
            'Profil-Widgets im 4er-Raster frei anordnen',
        ],
        '🔞 NSFW-Major' => [
            'Werkzeuge für 18+-Creator (Avatar-Systeme prüfen und testen)',
            'Eigene 18+-Szenen und Vorlagen im Marktplatz – nur freigeschaltet sichtbar',
            'Kompatibilitäts-Liste für Avatar-Systeme und Geräte',
            'Kompatibilitäts-Tests für 18+-Avatar-Systeme',
            'Vorlagen für 18+-Avatar-Menüs',
            'Creator-Bereich nur für 18+-Inhalte mit Altersprüfung',
            'Bewertungen für 18+-Assets (nur freigeschaltet)',
            'Muster- und Szenen-Packs von Creators',
            'Hinweise zu Plattform-Regeln für Creator',
            'Vorschau ohne Inhalte für nicht Freigeschaltete',
            'Melde-Werkzeuge für Creator',
            'Lizenz-Hinweise für 18+-Assets',
            'Test-Modus ohne echte Geräte',
            'Grafischer Muster-Editor mit Generatoren und Live-Test',
            'Verlaufs-Editor mit Stufen, Grenzen und Vorschau-Kurve',
            'Muster am Musik-Takt ausrichten',
            'Profile je Partner für Verlauf und Grenzen',
            'Muster aus einer Aufnahme erzeugen und nachbearbeiten',
        ],
    ]],
    '10.0 – „Nexus OS“: alles aus einem Guss' => ['🌌', 'Langfristiges Ziel: ein zusammenhängendes System aus Client, Webseite, Uhr, Handy und Bot.', [
        '🖥 Client' => [
            'Neue Oberfläche aus einem Guss für PC, Handy, Uhr und VR',
            'Plugins 2.0: abgeschottet, mit eigener Oberfläche im Client und auf der Webseite',
            'Lokaler Assistent (ohne Cloud) für Fragen, Einstellungen und Automationen',
            'Vollständige Datensicherung und Umzug auf ein neues Gerät mit einem Klick',
            'Komplett anpassbare Oberfläche (Layouts teilen)',
            'Arbeitsbereiche: Spielen, Streamen, Bauen, Moderieren',
            'Zeitleiste über alles: Treffen, Fotos, Chats, Events',
            'Plugins mit eigener Einstellungs-Seite',
            'Smarte Vorschläge (lokal) für Status, Welten und Freunde',
            'Komplette Offline-Hilfe mit Suche',
            'Automatische Updates im Hintergrund ohne Neustart',
            'Gesamt-Statistik „Mein VRChat-Jahr“',
            'Familien-/Gruppen-Freigaben für geteilte PCs',
            'Nexus-Begleiter in VR (Handmenü mit allen Funktionen)',
        ],
        '🌐 Webseite' => [
            'Webseite und Client teilen dieselben Bausteine und dasselbe Design-System',
            'Community-Verwaltung für fremde Gruppen und Clubs (als Dienst)',
            'Offene Dokumentation aller Schnittstellen mit Spielwiese zum Ausprobieren',
            'Alles im selben Design wie der Client',
            'Webseite und App teilen Widgets und Layouts',
            'Mandanten: eigene Instanz für andere Communities',
            'Komplette API-Spielwiese im Browser',
            'Statistik-Center für die Besitzerin',
            'Automatisierte Moderation mit Mensch-Kontrolle',
            'Archiv aller Versionen und Ankündigungen',
            'Mehrsprachige Hilfe und Wiki',
            'Öffentliche Roadmap mit Abstimmung',
            'Rückmelde-Center für Ideen und Fehler',
        ],
        '🔞 NSFW-Major' => [
            'Ein durchgehendes 18+-Erlebnis über alle Geräte mit denselben Grenzen und Einstellungen',
            'Privatsphäre zuerst: alles Intime bleibt verschlüsselt und auf Wunsch nur lokal',
            'Einheitliche 18+-Einstellungen für App, Uhr, Handy und Webseite',
            'Alles Intime auf Wunsch nur lokal',
            'Ein-Klick-Privat für alle Geräte',
            'Gemeinsame Grenzen über alle Funktionen',
            'Neue Schnittstellen über Plugins (geprüft)',
            'Sicherheits-Prüfung für alle 18+-Funktionen',
            'Klare Erklärungen und Einverständnis überall',
            'Export und Löschung aller 18+-Daten',
            'Langzeit-Pflege: Geräte-Updates und Kompatibilität',
            'Community-Regeln für 18+ an einem Ort',
        ],
    ]],
];
$plan5_always = ['Stabilität und Fehlerbehebungen in jedem Release', 'Automatische Tests für jede neue Funktion', 'Keine Geheimnisse in Git – Schlüssel bleiben auf dem Server', 'Alle Texte in Deutsch, Englisch, Französisch und Japanisch', 'Lokale Funktionen bleiben kostenlos, Online-Dienste nur mit Opt-in'];
// =====================================================================================================
// Webseite 2.0 (ghostnode) – Phasen
// =====================================================================================================
$planWeb = [
    'Phase 0 – Umzug auf ghostnode-labs.dev' => ['🚚', 'Neue Heimat für Website und Dienste – ohne dass alte Links kaputtgehen.', [
        'Website auf ghostnode-labs.dev umziehen (SSL, E-Mail, DNS)',
        'Alte Adressen dauerhaft weiterleiten (301), Suchmaschinen informieren',
        'VRChat-Poster: alte Bild-Adressen bleiben gültig (Welten nutzen sie fest)',
        'VRC Nexus: neue Server-Adressen per Update, alte als Rückfall',
        'HypeRate-Weiterleitung und Nexus-Dienste auf Subdomains der neuen Domain',
        'Discord, GitHub, Patreon und Downloads auf die neue Adresse umstellen',
    ]],
    'Phase 1 – Design & Navigation' => ['🎨', 'Ein Gesicht für alle Seiten – am PC und auf dem Handy.', [
        'Einheitlicher Kopfbereich mit Menü auf allen Seiten (statt einzelner Zurück-Links)',
        'Mobiles Menü und durchgehend handytaugliche Seiten',
        'Helles und dunkles Design, gleiche Bausteine überall (Karten, Knöpfe, Formulare)',
        'Globale Suche über Seiten, Poster, News und Hilfe',
        'Deutsch und Englisch für alle öffentlichen Seiten',
    ]],
    'Phase 2 – Konto & Profile' => ['👤', 'Ein Konto für Website, App und Discord.', [
        'Anmelden mit Discord oder dem Nexus-Konto (VRChat-ID)',
        'Passkeys und Zwei-Faktor-Anmeldung',
        'Öffentliche Mitgliederprofile (freiwillig) mit VRChat-Status',
        'Persönliches Dashboard: Widgets per Drag & Drop anordnen',
        'Benachrichtigungen auf der Website (neue Poster, Events, Releases)',
    ]],
    'Phase 3 – Nexus & Community' => ['🥽', 'Die Website wird zum zweiten Zuhause der App.', [
        'Download-Center: alle Versionen, Changelog, Prüfsummen, Android und Windows',
        'Hilfe & Wiki mit FAQ, Anleitungen und Suche',
        'Nexus-Web-Dashboard: Freunde, Welten, Kalender im Browser',
        'Poster 2.0: Zeitplan-Kalender, Statistiken, Freigaben für Gruppen',
        'Öffentlicher Event-Kalender mit VRChat-Gruppen-Events',
        'Entwickler-Bereich: API-Doku und Plugin-Einreichung für den Marktplatz',
    ]],
    'Phase 4 – Admin, Betrieb & Sicherheit' => ['🛡', 'Sicher, schnell und gut zu verwalten.', [
        'Status-Seite für alle Dienste (nexus.php, HypeRate-Weiterleitung, Discord-Bot)',
        'Rollen- und Rechte-Editor mit Änderungsprotokoll',
        'Automatische Backups mit Wiederherstellung aus dem Admin-Bereich',
        'Sicherheits-Header (CSP), Anfrage-Limits, Schutz vor Spam',
        'Schneller: Zwischenspeicher, Bilder als WebP, gute Lighthouse-Werte',
        'Barrierefreiheit, Impressum und Datenschutz auf allen Seiten, ohne Tracking-Cookies',
    ]],
];
// Fest für die Zukunft geplant (noch ohne Version)
$planned = ['Ubuntu Touch Version (Android-Ableger)'];
$ideas = ['Wallpaper Engine: Wallpaper je Welt oder Uhrzeit', 'Twitch/YouTube-Chat in die VRChat-Chatbox', 'Spotify/Musik-Steuerung aus dem VR-Overlay', 'Steam Deck als zweiter Bildschirm', 'Avatar-Galerie mit Tags und Suche', 'KI-Übersetzung für Sprachchat (lokal)', 'Gruppen-Statistiken für Moderatoren', 'Themes-Marktplatz für die Oberfläche'];

// =====================================================================================================
// 3.x / 4.x – Rückblick (Vorgabe: erledigt; noch offene Punkte unten)
// =====================================================================================================
$modules = [
'Nexus Core & Stabilität'=>['Fehler seit Version 2.5.0 beheben','Codebasis überarbeiten','Performance-Optimierungen','Fehlerbehandlung verbessern','Zentrale Konfiguration und Einstellungen','Protokollierung verbessern','Logout mit vollständiger Session-Bereinigung','Automatisierte UI-Tests mit Playwright','CI- und Regressionstests','Englische Dokumentation','Changelog'],
'Heartbeat & Tracking'=>['Pulsoid-Integration','HypeRate-Integration (über eigene Weiterleitung)','OSC-Heartbeat','SteamVR-HUD','Heartbeat auf der Startseite','Heartbeat-Verlaufsdiagramm','Stream-Deck-Heartbeat','Chatbox-Integration','Gemeinsame Heartbeat-Datenquelle','NSFW-Toy-Heartbeat-Integration'],
'VRChat Companion'=>['Friends Bar verbessern','Navigations-Shortcuts','Home-Shortcuts','Spielerinformationen erweitern','VRChat-Status anzeigen','Weltinformationen anzeigen','Crasher-, Ripper- und Troll-Warnliste','Lokale Nutzernotizen','Community-bestätigte Meldungen','„Wer war hier“ – Instanz-Verlauf','Info-Karten für Links und IDs'],
'OSC & Avatar'=>['OSCQuery (eigene Umsetzung)','Typrichtiges Senden und Bündeln','SPS/OGB/PCS-Erkennung','Avatar-Debugger','Parameter-Seite nur für den getragenen Avatar','„Nur live“-Filter','Chatbox-Module','OSC-Werkzeuge und Aufzeichnung'],
'GhostNode Community'=>['Community-Profile','Zuordnung über VRChat User ID','Profilbilder und Banner','Interessen, Pronomen, Sprachen, Links','Pride-Profilthemen','Optionaler 18+-Profilbereich','Privatsphäre-Einstellungen','Online-/Offline-Status','Benachrichtigungen','Nutzer blockieren und melden'],
'Nexus Messenger'=>['Private Direktnachrichten (Ende-zu-Ende)','Gruppennachrichten (Sender-Schlüssel)','Bilder und Medien','Reaktionen, Antworten, Anheften','Sicherheitsnummern','Geräte-Schlüsselverwaltung','Nachrichten an VRChat-Nutzer ohne Nexus','Boob-Funktion im Chat'],
'Nexus Voice'=>['Private Sprachgespräche (1:1)','Aktiven Sprecher anzeigen','Eigener TURN-Server','Gruppen-Sprachchats (SFU)'],
'Rechte & Schlüssel (NXK1)'=>['Signierte Lizenz-Keys','Bindung an VRChat User ID','Multiaccount','Supporter-, Toys- und Remote-Rechte','Rechte-Protokoll','Admin-PC-Registrierung'],
'Website & Dienste'=>['Landing-Page','VRChat-Poster mit festen Adressen','HypeRate-Weiterleitung','Nexus Pulse (News & Reddit, Opt-in)','Discord-Bot','Fediverse'],
'Android & Mobile'=>['Gemeinsame Codebasis','Nexus-Knöpfe (lokale Stream-Deck-Alternative, Idee von Natsu)','Handy-OSC','Push-Benachrichtigungen','Homescreen-Widget','Voice Chat'],
'Design & Sprachen'=>['Startseite mit Tabs','Modernisierte Kacheln und Widgets','VR-Overlay im Theme','Deutsch, Englisch, Französisch, Japanisch','Alle sichtbaren Texte übersetzt'],
'🔞 NSFW (nur mit 18+-Freigabe)'=>['18+-Freigabe über den VRChat-Altersstatus','Spielzeug (Buttplug/Intiface)','Panik-Knopf mit Wallpaper Engine und Entwarnung'],
];
// noch nicht umgesetzt → werden nach 5.x übernommen bzw. sind dort eingeplant
$open34 = ['Gruppen-Sprachchats (SFU)', 'Admin-PC-Registrierung', 'Fediverse', 'Push-Benachrichtigungen', 'Voice Chat'];   // erledigt seitdem: Discord-Bot, Homescreen-Widget, Boob-Funktion
$principles = ['Lokale VRChat-Funktionen bleiben kostenlos.', 'Online-Dienste sind standardmäßig aus und brauchen Opt-in.', 'Die VRChat User ID ist die Grundlage der Identität.', 'Desktop und Android bleiben eine Anwendung.', 'Lokale Funktionen laufen auch ohne GhostNode Online.', 'Schlüssel und Geheimnisse bleiben auf dem Server, nie im Client oder in Git.', 'Privatsphäre zuerst: Ende-zu-Ende-Verschlüsselung, wo es geht.', 'Jede Funktion bekommt Tests und Übersetzungen.'];

// ---------- Status zusammenführen ----------
$saved = rm_status_load();
$st = function (string $group, string $item, string $def) use ($saved): string { $k = rm_key($group, $item); return isset($saved[$k], RM_STATES[$saved[$k]]) ? $saved[$k] : $def; };
$count = ['planned' => 0, 'wip' => 0, 'done' => 0];
$rows5 = [];
foreach ($plan5 as $rel => [$ic, $desc, $items]) {
    foreach ($items as $it) { $s = $st('5x|' . $rel, $it, $rm_default[$it] ?? 'planned'); $count[$s]++; $rows5[$rel][] = [$it, $s, rm_key('5x|' . $rel, $it)]; }
}
$rowsWeb = []; $countWeb = ['planned' => 0, 'wip' => 0, 'done' => 0];
foreach ($planWeb as $rel => [$ic, $desc, $items]) {
    foreach ($items as $it) { $s = $st('web|' . $rel, $it, $rm_default[$it] ?? 'planned'); $countWeb[$s]++; $rowsWeb[$rel][] = [$it, $s, rm_key('web|' . $rel, $it)]; }
}
$rowsFuture = []; $countFuture = ['planned' => 0, 'wip' => 0, 'done' => 0];
foreach ($planFuture as $rel => [$ic, $desc, $cols]) foreach ($cols as $col => $items) foreach ($items as $it) {
    $s = $st('fx|' . $rel . '|' . $col, $it, $rm_default[$it] ?? 'planned'); $countFuture[$s]++; $rowsFuture[$rel][$col][] = [$it, $s, rm_key('fx|' . $rel . '|' . $col, $it)];
}
$rows34 = [];
foreach ($modules as $mod => $items) {
    foreach ($items as $it) { $s = $st('34|' . $mod, $it, in_array($it, $open34, true) ? 'planned' : 'done'); $rows34[$mod][] = [$it, $s, rm_key('34|' . $mod, $it)]; }
}
$done34 = 0; $all34 = 0; foreach ($rows34 as $r) foreach ($r as $x) { $all34++; if ($x[1] === 'done') $done34++; }
$all5 = array_sum($count);
$pct = fn(int $a, int $b) => $b ? (int)round($a / $b * 100) : 0;
$chip = fn(string $s) => '<span class="rm-st rm-st-' . $s . '">' . e(RM_STATES[$s]) . '</span>';

// ---------- 9.4 Abstimmung ----------
require_once __DIR__ . '/inc/modules/roadmapvote.php';
$rm_votable = []; $rm_adult = []; $rm_names = [];
$rm_scan = function (array $groups) use (&$rm_votable, &$rm_adult, &$rm_names) {
    foreach ($groups as $g => $rows) foreach ($rows as [$it, $s, $k]) {
        if (rm_adult((string)$g, (string)$it)) { $rm_adult[$k] = true; continue; }
        $rm_names[$k] = $it;
        if ($s !== 'done') $rm_votable[$k] = true;
    }
};
$rm_scan($rows5); $rm_scan($rowsWeb); $rm_scan($rows34);
foreach ($rowsFuture as $rel => $cols) foreach ($cols as $col => $r) $rm_scan([$rel . ' · ' . $col => $r]);   // Spaltenname mitgeben: „🔞 NSFW-Major“ wird so immer maskiert
$rm_sort = ($_GET['sort'] ?? '') === 'votes';
$rm_flash = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array((string)($_POST['rm_act'] ?? ''), ['vote', 'lock'], true)) {
    $a = (string)$_POST['rm_act'];
    guard_post($a === 'lock' ? 'roadmap.edit' : null);   // angemeldet + gleiche Herkunft (CSRF) + Recht
    $key = (string)($_POST['key'] ?? '');
    try {
        if ($a === 'vote') { [$on, $n] = rv_toggle((int)$rm_user['id'], $key, $rm_votable, $rm_adult); $rm_flash = ['ok', $on ? 'Deine Stimme zählt – danke! (' . $n . ' insgesamt)' : 'Stimme zurückgenommen.']; }
        else { if (isset($rm_adult[$key])) throw new RvError('Ungültig.'); $on = rv_set_lock($key, !empty($_POST['lock']), (int)$rm_user['id']); audit('Roadmap-Abstimmung ' . ($on ? 'gesperrt' : 'geöffnet'), $key); $rm_flash = ['ok', $on ? 'Abstimmung gesperrt.' : 'Abstimmung geöffnet.']; }
    } catch (RvError $e) { $rm_flash = ['err', $e->getMessage()]; }
    $_SESSION['rm_flash'] = $rm_flash;
    header('Location: Roadmap.php' . ($rm_sort || ($_POST['sort'] ?? '') === 'votes' ? '?sort=votes' : '') . (!empty($_POST['edit']) && $can_edit ? ($rm_sort || ($_POST['sort'] ?? '') === 'votes' ? '&' : '?') . 'edit=1' : '') . '#v' . preg_replace('/[^0-9a-f]/', '', $key));
    exit;
}
if (!empty($_SESSION['rm_flash'])) { $rm_flash = $_SESSION['rm_flash']; unset($_SESSION['rm_flash']); }
$rm_counts = rv_counts(); $rm_mine = rv_mine((int)($rm_user['id'] ?? 0)); $rm_locks = rv_locks();
if ($rm_sort) {
    foreach ($rows5 as $g => $r) $rows5[$g] = rv_sort($r, $rm_counts);
    foreach ($rowsWeb as $g => $r) $rowsWeb[$g] = rv_sort($r, $rm_counts);
    foreach ($rowsFuture as $g => $cols) foreach ($cols as $c => $r) $rowsFuture[$g][$c] = rv_sort($r, $rm_counts);
    foreach ($rows34 as $g => $r) $rows34[$g] = rv_sort($r, $rm_counts);
}
$rm_top = [];
foreach ($rm_counts as $k => $n) if ($n > 0 && isset($rm_votable[$k])) $rm_top[$k] = $n;
arsort($rm_top); $rm_top = array_slice($rm_top, 0, 10, true);
/** Text eines Punkts: 18+ nur als „🔞 ***“ */
// 12.12.: angemeldet + Verified 18+ (dieselbe Prüfung wie regeln18.php: nx_nsfw_allowed – Panik, Sperre, NSFW-Schalter) sieht den Klartext,
// alle anderen nur „🔞 ***“. Abstimmen bleibt für 18+-Punkte aus. Seite dann nie zwischenspeichern.
$rm_v18 = false;
if ($rm_user) { try { require_once __DIR__ . '/inc/modules/botsso.php'; $rm_v18 = botsso_verified18($rm_user); } catch (Throwable $e) { $rm_v18 = false; } }
if ($rm_v18 && !headers_sent()) header('Cache-Control: private, no-store');
$txt = fn(string $it, string $k) => isset($rm_adult[$k]) ? ($rm_v18 ? '🔞 ' . e($it) : '🔞 ***') : e($it);
/** Stimmen-Knopf bzw. -Anzeige je Punkt (nicht für 18+) */
$voteUi = function (string $k, string $s) use ($rm_adult, $rm_votable, $rm_counts, $rm_mine, $rm_locks, $rm_user, $rm_sort, $edit_mode): string {
    if (isset($rm_adult[$k])) return '';
    $n = $rm_counts[$k] ?? 0; $mine = isset($rm_mine[$k]); $locked = isset($rm_locks[$k]); $can = isset($rm_votable[$k]);
    $lbl = '▲ ' . $n;
    $h = '<span class="rm-vote" id="v' . $k . '">';
    if ($rm_user && ($can && !$locked || $mine)) {
        $h .= '<form method="POST" action="Roadmap.php" class="rm-vf"><input type="hidden" name="rm_act" value="vote"><input type="hidden" name="key" value="' . $k . '">' . ($rm_sort ? '<input type="hidden" name="sort" value="votes">' : '') . ($edit_mode ? '<input type="hidden" name="edit" value="1">' : '')
            . '<button class="rm-vb' . ($mine ? ' on' : '') . '" aria-pressed="' . ($mine ? 'true' : 'false') . '" title="' . ($mine ? 'Stimme zurücknehmen' : 'Dafür stimmen') . '">' . $lbl . '<span class="sr"> Stimmen' . ($mine ? ', du hast abgestimmt – zurücknehmen' : ' – dafür stimmen') . '</span></button></form>';
    } elseif (!$rm_user && $can && !$locked) {
        $h .= '<a class="rm-vb" href="admin.php?next=' . e(rawurlencode('Roadmap.php#v' . $k)) . '" title="Zum Abstimmen anmelden">' . $lbl . '<span class="sr"> Stimmen – zum Abstimmen anmelden</span></a>';
    } elseif ($n > 0 || $locked) {
        $h .= '<span class="rm-vb off" title="' . ($locked ? 'Abstimmung gesperrt' : 'Abstimmung beendet') . '">' . ($locked ? '🔒 ' : '') . $lbl . '<span class="sr"> Stimmen</span></span>';
    }
    if ($edit_mode && $s !== 'done') $h .= '<form method="POST" action="Roadmap.php" class="rm-vf"><input type="hidden" name="rm_act" value="lock"><input type="hidden" name="key" value="' . $k . '"><input type="hidden" name="lock" value="' . ($locked ? '0' : '1') . '"><input type="hidden" name="edit" value="1">' . ($rm_sort ? '<input type="hidden" name="sort" value="votes">' : '') . '<button class="rm-vb lock" title="' . ($locked ? 'Abstimmung wieder öffnen' : 'Abstimmung sperren') . '" aria-label="' . ($locked ? 'Abstimmung wieder öffnen' : 'Abstimmung sperren') . '">' . ($locked ? '🔓' : '🔒') . '</button></form>';
    return $h . '</span>';
};
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Roadmap · VRC Nexus</title>
<meta name="description" content="VRC Nexus Roadmap: Plan für 5.x, Rückblick auf 3.x/4.x und Ideen.">
<link rel="stylesheet" href="assets/css/hud.css">
<style>
body.rm{padding:0;display:block}
.rm-wrap{box-sizing:border-box;width:100%;max-width:1100px;margin:0 auto;padding:20px 24px 60px}
.rm-top{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:6px}
.rm-top .sp{flex:1}
.rm-hero{padding:30px 0 22px;border-bottom:1px solid var(--border-color)}
.rm-eyebrow{color:var(--accent-cyan);font-size:.75rem;letter-spacing:3px;font-weight:700}
.rm-hero h1{font-size:clamp(2rem,5vw,3.2rem);letter-spacing:6px;margin:10px 0;color:var(--accent-gold);text-shadow:0 0 24px rgba(243,194,98,.3)}
.rm-hero p{color:var(--text-muted);line-height:1.6;max-width:760px;margin:0}
.rm-stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin:22px 0}
.rm-card{background:var(--panel-bg);border:1px solid var(--border-color);padding:14px 16px}
.rm-card b{display:block;font-size:1.6rem;color:var(--accent-gold)}
.rm-card span{font-size:.75rem;color:var(--text-muted);letter-spacing:1px;text-transform:uppercase}
.rm-bar{height:6px;background:rgba(255,255,255,.06);margin-top:8px;overflow:hidden}.rm-bar i{display:block;height:100%;background:linear-gradient(90deg,var(--accent-cyan),var(--accent-gold))}
.rm-tabs{display:flex;gap:6px;flex-wrap:wrap;margin:8px 0 18px;border-bottom:1px solid var(--border-color)}
.rm-tabs button{background:none;border:1px solid transparent;border-bottom:none;color:var(--text-muted);padding:10px 14px;cursor:pointer;font:inherit;letter-spacing:1px}
.rm-tabs button.on{color:var(--accent-cyan);border-color:var(--border-color);background:var(--panel-bg)}
.rm-pane[hidden],.rm-items li[hidden],.rm-rel[hidden]{display:none}
.rm-tools{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px}.rm-tools input{flex:1 1 220px}.rm-tools select{flex:0 1 180px}
.rm-tl{position:relative;padding-left:26px}
.rm-tl:before{content:"";position:absolute;left:9px;top:6px;bottom:6px;width:2px;background:linear-gradient(var(--accent-cyan),var(--accent-gold))}
.rm-rel{position:relative;background:var(--panel-bg);border:1px solid var(--border-color);padding:16px 18px;margin-bottom:14px}
.rm-rel:before{content:"";position:absolute;left:-22px;top:20px;width:12px;height:12px;border-radius:50%;background:var(--accent-cyan);box-shadow:0 0 10px var(--accent-cyan)}
.rm-rel.done:before{background:#4ade80;box-shadow:0 0 10px #4ade80}
.rm-rel header{display:flex;gap:12px;align-items:center;flex-wrap:wrap}
.rm-rel h3{margin:0;font-size:1.05rem;letter-spacing:.5px}
.rm-rel .ic{font-size:1.5rem}
.rm-rel header small{margin-left:auto;color:var(--text-muted);font-size:.75rem}
.rm-rel p{color:var(--text-muted);margin:6px 0 10px;font-size:.86rem}
.rm-items{list-style:none;margin:0;padding:0;display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:6px}
.rm-items li{display:flex;gap:8px;align-items:flex-start;justify-content:space-between;padding:8px 10px;border:1px solid rgba(56,213,230,.12);background:rgba(4,6,9,.35);font-size:.84rem;line-height:1.4}
.rm-items li.s-done span.t{color:var(--text-muted);text-decoration:line-through;text-decoration-thickness:1px}
.rm-st{flex:none;font-size:.75rem;letter-spacing:1px;text-transform:uppercase;padding:2px 7px;border:1px solid;white-space:nowrap}
.rm-st-planned{color:var(--text-muted);border-color:var(--border-color)}
.rm-st-wip{color:var(--accent-gold);border-color:var(--accent-gold)}
.rm-st-done{color:#4ade80;border-color:#4ade80}
button.rm-st{background:none;cursor:pointer;font:inherit;font-size:.75rem}
.rm-grid2{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:12px}
.rm-mod{background:var(--panel-bg);border:1px solid var(--border-color)}
.rm-mod summary{display:flex;gap:10px;align-items:center;padding:12px 14px;cursor:pointer;list-style:none}
.rm-mod summary::-webkit-details-marker{display:none}
.rm-mod summary b{flex:1}
.rm-mod summary small{color:var(--text-muted);font-size:.75rem}
.rm-mod .rm-items{padding:0 12px 12px;grid-template-columns:1fr}
.rm-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:8px}
.rm-list div{padding:10px 12px;border:1px solid rgba(56,213,230,.14);background:rgba(56,213,230,.035);font-size:.86rem}
.rm-note{color:var(--text-muted);font-size:.82rem;margin:4px 0 14px}
.rm-login{margin:12px 0;padding:16px;border:1px solid var(--accent-gold);background:rgba(243,194,98,.06)}
.rm-login input[type=password]{max-width:360px}
.rm-err{color:var(--accent-red)}
.rm-toast{position:fixed;bottom:18px;left:50%;transform:translateX(-50%);background:var(--panel-bg);border:1px solid var(--accent-cyan);padding:8px 14px;font-size:.85rem;z-index:9}
@media(max-width:640px){.rm-wrap{padding:14px 16px 40px}.rm-items{grid-template-columns:1fr}.rm-tl{padding-left:20px}.rm-rel:before{left:-17px}}
.rm-fcols{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}.rm-fcols h4{margin:4px 0 6px;color:var(--accent-cyan);font-size:.85rem;letter-spacing:1px}.rm-fcols .rm-items{grid-template-columns:1fr}@media(max-width:900px){.rm-fcols{grid-template-columns:1fr}}
.rm-sub{font-size:.85rem;letter-spacing:2px;color:var(--accent-cyan);margin:18px 0 8px}
.rm-items li{align-items:center}.rm-items li .t{flex:1;min-width:0;overflow-wrap:anywhere}
.rm-wrap .btn-sm{min-height:28px;display:inline-flex;align-items:center;box-sizing:border-box}.rm-rel header small,.rm-mod summary small{font-size:.85rem}
.rm-list small{font-size:.85rem}
.rm-vote{display:inline-flex;gap:4px;align-items:center;flex:none}.rm-vf{margin:0;display:inline}
.rm-vb{display:inline-flex;align-items:center;justify-content:center;min-width:44px;min-height:28px;padding:0 8px;border:1px solid var(--border-color);background:none;color:var(--text-muted);font:inherit;font-size:.85rem;border-radius:6px;cursor:pointer;text-decoration:none;box-sizing:border-box}
a.rm-vb:hover,button.rm-vb:hover,button.rm-vb:focus-visible,a.rm-vb:focus-visible{border-color:var(--accent-cyan);color:var(--accent-cyan)}button.rm-vb.on{border-color:var(--accent-gold);color:var(--accent-gold)}.rm-vb.off{cursor:default}
.rm-vb.lock{min-width:28px;padding:0 4px}.sr{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
.rm-flash{margin:12px 0;padding:10px 14px;border:1px solid var(--accent-green,#4ade80)}.rm-flash.err{border-color:var(--accent-red)}
.rm-top10{margin:0 0 14px;padding:10px 14px;border:1px solid var(--border-color);background:var(--panel-bg)}.rm-top10 ol{margin:6px 0 0;padding-left:20px;display:grid;gap:4px;font-size:.86rem}.rm-top10 a{color:var(--accent-cyan)}
</style></head><body class="rm">
<div class="rm-wrap">
<div class="rm-top">
    <a href="index.php" class="nav-back">&larr; STARTSEITE</a><a href="dashboard.php" class="nav-back">DASHBOARD</a><span class="sp"></span>
    <?php if ($edit_mode): ?><span class="rm-st rm-st-wip">Bearbeitungsmodus</span><a class="btn btn-sm" href="Roadmap.php">Bearbeiten beenden</a>
    <?php elseif ($can_edit): ?><a class="btn btn-sm" href="?edit=1">✎ Bearbeiten</a><?php endif; ?>
</div>
<?php if ($show_edit_login): ?><div class="rm-login"><b>Bearbeiten</b><p class="rm-note"><?php if ($rm_user): ?>Deinem Konto fehlt das Recht „Roadmap bearbeiten“ (Admin → Rollen &amp; Rechte).<?php else: ?>Die Roadmap ist öffentlich lesbar. Zum Ändern des Status mit deinem GhostNode-Konto anmelden.<?php endif; ?></p><?php if (!$rm_user): ?><a class="btn btn-sm btn-gold" href="admin.php?next=<?= e(rawurlencode('Roadmap.php?edit=1')) ?>">Anmelden</a><?php endif; ?></div><?php endif; ?>

<?php if ($rm_flash): ?><div class="rm-flash<?= $rm_flash[0] === 'err' ? ' err' : '' ?>" role="<?= $rm_flash[0] === 'err' ? 'alert' : 'status' ?>"><?= $rm_flash[0] === 'err' ? '⚠ ' : '✓ ' ?><?= e($rm_flash[1]) ?></div><?php endif; ?>

<header class="rm-hero">
    <div class="rm-eyebrow">GHOSTNODE · VRC NEXUS · ROADMAP</div>
    <h1>NEXUS 5</h1>
    <p>Wohin sich VRC Nexus entwickelt: Plugin-Marktplatz, eigener Discord-Bot, Web &amp; Foren, Android 2.0, Gruppen-Voice, Events, Creator-Werkzeuge und mehr. Die Reihenfolge ist eine Orientierung – Releases erscheinen, sobald sie fertig und getestet sind.</p>
</header>

<div class="rm-stats">
    <div class="rm-card"><b><?= count($released5) ?></b><span>Releases seit 5.0 erschienen</span></div>
    <div class="rm-card"><b><?= $all5 ?></b><span>geplante Punkte</span></div>
    <div class="rm-card"><b><?= $count['wip'] ?></b><span>in Arbeit</span></div>
    <div class="rm-card"><b><?= $pct($count['done'], $all5) ?> %</b><span>5.x erledigt</span><div class="rm-bar"><i style="width:<?= $pct($count['done'], $all5) ?>%"></i></div></div>
    <div class="rm-card"><b><?= $pct($countWeb['done'], array_sum($countWeb)) ?> %</b><span>Webseite 2.0</span><div class="rm-bar"><i style="width:<?= $pct($countWeb['done'], array_sum($countWeb)) ?>%"></i></div></div>
    <div class="rm-card"><b><?= $pct($done34, $all34) ?> %</b><span>3.x / 4.x erledigt</span><div class="rm-bar"><i style="width:<?= $pct($done34, $all34) ?>%"></i></div></div>
</div>

<nav class="rm-tabs" role="tablist">
    <button type="button" class="on" data-tab="plan">🚀 5.x-Plan</button>
    <button type="button" data-tab="web">🌐 Webseite 2.0</button>
    <button type="button" data-tab="future">🔭 6.x – 10.x</button>
    <button type="button" data-tab="past">✅ 3.x &amp; 4.x</button>
    <button type="button" data-tab="ideas">💡 Ideen</button>
    <button type="button" data-tab="rules">🧭 Grundsätze</button>
</nav>

<section class="rm-pane" data-pane="plan">
    <div class="rm-tools"><input type="search" id="rmQ" placeholder="Im Plan suchen …" aria-label="Im Plan suchen"><select id="rmF" aria-label="Status filtern"><option value="">Alle Status</option><?php foreach (RM_STATES as $k => $l): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?></select>
        <a class="btn btn-sm" href="Roadmap.php<?= $rm_sort ? '' : '?sort=votes' ?>"<?= $rm_sort ? ' aria-current="true"' : '' ?>><?= $rm_sort ? '▲ nach Stimmen sortiert – zur Plan-Reihenfolge' : '▲ nach Stimmen sortieren' ?></a></div>
    <p class="rm-note">Mit deinem GhostNode-Konto kannst du für <b>geplante</b> und <b>laufende</b> Punkte abstimmen (eine Stimme je Punkt, jederzeit zurücknehmbar). Abstimmen ist ein Wunsch, kein Versprechen – die Reihenfolge entscheidet das Team.<?= $rm_user ? '' : ' <a href="admin.php?next=Roadmap.php">Anmelden</a>' ?></p>
    <?php if ($rm_top): ?><div class="rm-top10"><b>Beliebteste Wünsche</b><ol><?php foreach ($rm_top as $k => $n): ?><li><a href="#v<?= e($k) ?>"><?= e($rm_names[$k] ?? '') ?></a> <span class="rm-vb off">▲ <?= (int)$n ?></span></li><?php endforeach; ?></ol></div><?php endif; ?>
    <?php if ($edit_mode): ?><p class="rm-note">Klick auf einen Status schaltet ihn weiter: Geplant → In Arbeit → Erledigt. Änderungen sind sofort für alle sichtbar.</p><?php endif; ?>
    <div class="rm-tl">
    <?php foreach ($plan5 as $rel => [$ic, $desc, $items]): $r = $rows5[$rel]; $d = count(array_filter($r, fn($x) => $x[1] === 'done')); ?>
        <article class="rm-rel<?= $d === count($r) ? ' done' : '' ?>">
            <header><span class="ic"><?= $ic ?></span><h3><?= e(preg_replace('/^5\.\d – /u', '', $rel)) ?></h3><small><?= $d ?>/<?= count($r) ?> erledigt</small></header>
            <p><?= e($desc) ?></p>
            <ul class="rm-items"><?php foreach ($r as [$it, $s, $k]): ?><li class="s-<?= $s ?>" data-s="<?= $s ?>"><span class="t"><?= $txt($it, $k) ?></span><?= $voteUi($k, $s) ?><?= $edit_mode ? '<button type="button" class="rm-st rm-st-' . $s . '" data-k="' . $k . '" data-s="' . $s . '">' . e(RM_STATES[$s]) . '</button>' : $chip($s) ?></li><?php endforeach; ?></ul>
        </article>
    <?php endforeach; ?>
    </div>
    <h3>In jedem 5.x-Release</h3>
    <div class="rm-list"><?php foreach ($plan5_always as $p): ?><div>✓ <?= e($p) ?></div><?php endforeach; ?></div>
</section>

<section class="rm-pane" data-pane="web" hidden>
    <p class="rm-note">Die GhostNode-Website in Version 2.0 – parallel zu Nexus 5.x, in vier Phasen.</p>
    <div class="rm-tl">
    <?php foreach ($planWeb as $rel => [$ic, $desc, $items]): $r = $rowsWeb[$rel]; $d = count(array_filter($r, fn($x) => $x[1] === 'done')); ?>
        <article class="rm-rel<?= $d === count($r) ? ' done' : '' ?>">
            <header><span class="ic"><?= $ic ?></span><h3><?= e($rel) ?></h3><small><?= $d ?>/<?= count($r) ?> erledigt</small></header>
            <p><?= e($desc) ?></p>
            <ul class="rm-items"><?php foreach ($r as [$it, $s, $k]): ?><li class="s-<?= $s ?>" data-s="<?= $s ?>"><span class="t"><?= $txt($it, $k) ?></span><?= $voteUi($k, $s) ?><?= $edit_mode ? '<button type="button" class="rm-st rm-st-' . $s . '" data-k="' . $k . '" data-s="' . $s . '">' . e(RM_STATES[$s]) . '</button>' : $chip($s) ?></li><?php endforeach; ?></ul>
        </article>
    <?php endforeach; ?>
    </div>
</section>

<section class="rm-pane" data-pane="future" hidden>
    <p class="rm-note">Ausblick auf die nächsten fünf Major-Versionen – je für Client, Webseite und den 🔞-Bereich (Details dazu nur freigeschaltet in der App). Reihenfolge und Umfang können sich ändern.</p>
    <div class="rm-tl">
    <?php foreach ($planFuture as $rel => [$ic, $desc, $cols]): $all = array_merge(...array_values($rowsFuture[$rel])); $d = count(array_filter($all, fn($x) => $x[1] === 'done')); ?>
        <article class="rm-rel<?= $d === count($all) ? ' done' : '' ?>">
            <header><span class="ic"><?= $ic ?></span><h3><?= e($rel) ?></h3><small><?= $d ?>/<?= count($all) ?> erledigt</small></header>
            <p><?= e($desc) ?></p>
            <div class="rm-fcols"><?php foreach ($rowsFuture[$rel] as $col => $r): ?><div><h4><?= e($col) ?></h4>
            <ul class="rm-items"><?php foreach ($r as [$it, $s, $k]): ?><li class="s-<?= $s ?>" data-s="<?= $s ?>"><span class="t"><?= $txt($it, $k) ?></span><?= $voteUi($k, $s) ?><?= $edit_mode ? '<button type="button" class="rm-st rm-st-' . $s . '" data-k="' . $k . '" data-s="' . $s . '">' . e(RM_STATES[$s]) . '</button>' : $chip($s) ?></li><?php endforeach; ?></ul></div><?php endforeach; ?></div>
        </article>
    <?php endforeach; ?>
    </div>
</section>

<section class="rm-pane" data-pane="past" hidden>
    <p class="rm-note">Was in den Generationen 3.x und 4.x entstanden ist. Offene Punkte wandern in den 5.x-Plan.</p>
    <div class="rm-grid2">
    <?php foreach ($rows34 as $mod => $r): $d = count(array_filter($r, fn($x) => $x[1] === 'done')); ?>
        <details class="rm-mod"><summary><b><?= e($mod) ?></b><small><?= $d ?>/<?= count($r) ?></small></summary>
            <ul class="rm-items"><?php foreach ($r as [$it, $s, $k]): ?><li class="s-<?= $s ?>" data-s="<?= $s ?>"><span class="t"><?= $txt($it, $k) ?></span><?= $voteUi($k, $s) ?><?= $edit_mode ? '<button type="button" class="rm-st rm-st-' . $s . '" data-k="' . $k . '" data-s="' . $s . '">' . e(RM_STATES[$s]) . '</button>' : $chip($s) ?></li><?php endforeach; ?></ul>
        </details>
    <?php endforeach; ?>
    </div>
</section>

<section class="rm-pane" data-pane="ideas" hidden>
    <h3 class="rm-sub">🗓 Für die Zukunft geplant</h3>
    <div class="rm-list"><?php foreach ($planned as $p): ?><div>📌 <?= e($p) ?></div><?php endforeach; ?></div>
    <h3 class="rm-sub">💡 Ideen</h3>
    <p class="rm-note">Ideen ohne festen Termin – Wünsche gern im Discord melden.</p>
    <div class="rm-list"><?php foreach ($ideas as $p): ?><div><?= in_array($p, $ideas_done, true) ? '✅ <s>' . e($p) . '</s> <small>schon drin</small>' : '💡 ' . e($p) ?></div><?php endforeach; ?></div>
</section>

<section class="rm-pane" data-pane="rules" hidden>
    <div class="rm-list"><?php foreach ($principles as $p): ?><div>✓ <?= e($p) ?></div><?php endforeach; ?></div>
</section>
</div>
<script>
(() => {
    const tabs = document.querySelectorAll('.rm-tabs button'), panes = document.querySelectorAll('.rm-pane');
    const show = t => { tabs.forEach(b => b.classList.toggle('on', b.dataset.tab === t)); panes.forEach(p => p.hidden = p.dataset.pane !== t); try { localStorage.setItem('rmTab', t); } catch (e) {} };
    tabs.forEach(b => b.addEventListener('click', () => show(b.dataset.tab)));
    try { const t = location.hash.slice(1) || localStorage.getItem('rmTab'); if (t && document.querySelector('[data-pane="' + t + '"]')) show(t); } catch (e) {}
    const q = document.getElementById('rmQ'), f = document.getElementById('rmF');
    const filter = () => { const s = q.value.toLocaleLowerCase('de'), v = f.value;
        document.querySelectorAll('[data-pane=plan] .rm-rel').forEach(r => { let any = false;
            r.querySelectorAll('li').forEach(li => { const ok = (!v || li.dataset.s === v) && (!s || li.textContent.toLocaleLowerCase('de').includes(s) || r.querySelector('h3').textContent.toLocaleLowerCase('de').includes(s)); li.hidden = !ok; any = any || ok; });
            r.hidden = !any; }); };
    q.addEventListener('input', filter); f.addEventListener('change', filter);
<?php if ($edit_mode): ?>
    const NEXT = { planned: 'wip', wip: 'done', done: 'planned' }, LABEL = <?= json_encode(RM_STATES, JSON_UNESCAPED_UNICODE) ?>, CSRF = <?= json_encode($_SESSION['roadmap_csrf'] ?? '') ?>;
    const toast = m => { const t = document.createElement('div'); t.className = 'rm-toast'; t.textContent = m; document.body.appendChild(t); setTimeout(() => t.remove(), 1800); };
    document.addEventListener('click', e => {
        const b = e.target.closest('button.rm-st[data-k]'); if (!b) return;
        const to = NEXT[b.dataset.s], fd = new FormData(); fd.append('key', b.dataset.k); fd.append('status', to); fd.append('csrf', CSRF);
        b.disabled = true;
        fetch('Roadmap.php?api=status', { method: 'POST', body: fd, credentials: 'same-origin' }).then(r => r.json()).then(d => {
            if (!d.ok) throw new Error(d.error || 'Fehler');
            b.dataset.s = to; b.className = 'rm-st rm-st-' + to; b.textContent = LABEL[to];
            const li = b.closest('li'); li.dataset.s = to; li.className = 's-' + to;
        }).catch(er => toast('⚠ ' + er.message)).finally(() => { b.disabled = false; });
    });
<?php endif; ?>
})();
</script>
</body></html>
