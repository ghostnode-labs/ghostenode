<?php
declare(strict_types=1);
/**
 * Datenschutzerklärung für die GhostNode-Webseite und die Apps (VRC Nexus Desktop/Android/Watch, D2 Nexus, Discord-Bot-Dashboard).
 * Inhalte nach dem Stand des Codes (Webseite, vrc_nexus, d2_nexus, node_discord). Angaben zum Verantwortlichen kommen aus den
 * Einstellungen (Admin → System → Datenschutz, inc/modules/privacy.php) – nie aus dem Code.
 * <title>Datenschutz</title>
 */
require_once __DIR__ . '/inc/core/common.php';
require_once __DIR__ . '/inc/modules/privacy.php';   // lädt auch inc/core/auth.php
require_once __DIR__ . '/inc/modules/legal.php';     // eigene, in der Zentrale bearbeitbare Abschnitte (Reiter „📜 Rechtstexte“)
require_once __DIR__ . '/inc/modules/idcheck.php';   // Fristen als Konstanten (IDC_*, NX_MANUAL_MAX_DAYS)
require_once __DIR__ . '/inc/modules/inbox.php';     // INBOX_RETENTION_DAYS, INBOX_TRASH_DAYS
require_once __DIR__ . '/inc/core/logs.php';         // LOG_IP_KEEP_DAYS, log_keep_days()
auth_require_setup();

$pv = privacy_settings();
$complete = privacy_controller_complete($pv);
$stand = max($pv['privacy_updated'] !== '' ? (strtotime($pv['privacy_updated']) ?: 0) : 0, strtotime(setting('legal_updated', '')) ?: 0) ?: (int)(@filemtime(__FILE__) ?: time());
$own = legal_ds_sections();   // eigene Abschnitte, bearbeitbar in der Zentrale
$nl = fn(string $s) => nl2br(e($s), false);
$keep = log_keep_days();   // Protokoll-Frist, wie in der Zentrale eingestellt
$gchShow = false;   // 💬 Browser-Chat: beschreiben, solange er an ist ODER noch Daten liegen
try { require_once __DIR__ . '/inc/modules/gchat_tor.php'; require_once __DIR__ . '/inc/modules/encreport.php'; $gchShow = (gcc_enabled() && gcc_host() !== '') || gcc_data_stored(); } catch (Throwable $e) { error_log('datenschutz (chat): ' . get_class($e)); $gchShow = setting('gchat_enabled', '0') === '1'; }

/** Datenflüsse: [Funktion, Daten, Empfänger/Ort, freiwillig?, Speicherdauer & Schutz] */
$WEB = [
    ['Aufruf der Webseite', 'IP-Adresse, Zeitpunkt, aufgerufene Adresse, Statuscode, übertragene Datenmenge, Browser-Kennung (User-Agent), ggf. verweisende Seite', 'Server-Protokolle des Webservers (nginx) auf dem eigenen Server ghostnode-labs.dev; Fehlerprotokolle werden zur Abwehr von Angriffen automatisch ausgewertet (fail2ban)', 'technisch notwendig', '14 Tage, dann gelöscht (Protokollverwaltung des Servers); nicht in der täglichen Server-Sicherung enthalten'],
    ['Konto-Schutz (Meldungen und „Das war ich nicht“)', 'Art und Zeitpunkt einer Änderung an Faktoren, Codes, Benutzername, Ablaufdatum, E-Mail, Passwort, Verknüpfungen oder neuen Zugängen, grobe Geräte-Angabe (Browser und Betriebssystem), der Stand davor (verschlüsselt), die Prüfsumme des Rückgängig-Links; bei einem E-Mail-Wechsel die bisherige Adresse', 'Datenbank der Webseite; Meldung per E-Mail', 'technisch notwendig', 'Zweck: Schutz deines Kontos vor unbefugten Änderungen. Vorher-Stand, Änderungsliste und Link werden 72 Stunden nach der letzten Änderung gelöscht, spätestens nach 14 Tagen; die bisherige E-Mail-Adresse nach 72 Stunden'],
    ['Konto & Anmeldung', 'Benutzername, Anzeigename, Passwort nur als Prüfsumme (password_hash), optional E-Mail, Rolle, Zwei-Faktor-Geheimnis, Wiederherstellungscodes (nur als Prüfsumme), Zeitpunkt der Passwortänderung, Zeitpunkt und IP-Adresse der letzten Anmeldung', 'Datenbank der Webseite', 'nur wenn du ein Konto anlegst bzw. eingeladen wirst', 'bis zur Löschung des Kontos (Mein Profil → Datenschutz)'],
    ['Sitzungen je Gerät', 'Sitzungs-ID, IP-Adresse, Browser-Kennung, Anmelde- und letzter Zeitpunkt', 'Datenbank der Webseite', 'beim Anmelden', 'abgemeldet nach 12 Std. ohne Aktivität (mit „angemeldet bleiben“ 30 Tage); Einträge werden 31 Tage nach der letzten Aktivität gelöscht'],
    ['Schutz vor Passwort-Raten', 'IP-Adresse bzw. Prüfsumme des Benutzernamens und Zahl der Fehlversuche', 'Datenbank der Webseite', 'technisch notwendig', 'nach 5 Fehlversuchen je IP-Adresse 10 Minuten Sperre (je Konto ab 8 kurze, wachsende Wartezeit); Einträge werden nach 24 Std. gelöscht'],
    ['Protokoll (Audit)', 'Aktion, Benutzername, IP-Adresse, Browser-Kennung, Zeitpunkt (z. B. Anmeldung, Einstellungen geändert)', 'Datenbank der Webseite, nur für Admins mit Recht einsehbar', 'technisch notwendig (Sicherheit)', 'IP-Adresse und Browser-Kennung werden nach ' . LOG_IP_KEEP_DAYS . ' Tagen geleert, der Eintrag nach ' . $keep . ' Tagen gelöscht (einstellbar, mindestens 30 Tage); nach einer Kontolöschung ohne Namen, IP-Adresse und Browser-Kennung'],
    ['Ereignis-Protokoll', 'Aktion, Benutzername, Konto-Nummer, Ziel, Ergebnis, IP-Adresse nur gekürzt, Zeitpunkt', 'Datenbank der Webseite, nur für Admins mit Recht einsehbar; wenn der Betreiber den Versand einschaltet, zusätzlich in seine Discord-Kanäle (Discord: US-Anbieter, CLOUD Act; ohne vollständige IP-Adressen)', 'technisch notwendig (Sicherheit)', $keep . ' Tage (dieselbe Einstellung wie beim Protokoll)'],
    ['Audit-Protokoll der Verwaltung', 'wer in der Verwaltung was getan hat (Rechte, Rollen, Sperren, Einstellungen, Freigaben), mit Benutzername, Konto-Nummer und Ziel – ohne volle IP-Adresse', 'Datenbank der Webseite, nur für Admins mit Recht einsehbar; wenn der Betreiber den Versand einschaltet, zusätzlich in seine Discord-Kanäle (Discord: US-Anbieter, CLOUD Act)', 'technisch notwendig (Nachweis und Sicherheit)', 'wird derzeit nicht automatisch gelöscht: eine Prüfsummen-Kette soll nachträgliche Änderungen sichtbar machen; nach einer Kontolöschung steht statt des Namens nur noch „geloeschte-<Nr>“'],
    ['Rollen und einzelne Rechte', 'welche Rollen dein Konto hat; einzeln vergebene Rechte mit Notiz, wer sie vergeben hat, Zeitpunkt und Ablauf', 'Datenbank der Webseite, Rollen sichtbar in der Zentrale für Admins mit dem Recht, Benutzer anzusehen; einzelne Rechte mit Notiz nur für Admins, die Rollen verwalten', 'nötig für die Zugriffssteuerung', 'bis zum Entfernen, zum Ablauf (abgelaufene Einträge werden regelmäßig gelöscht) oder bis zur Kontolöschung; einzelne Rechte stehen im Datenexport'],
    ['Anmeldung mit Discord', 'Discord-ID, Name und Avatar; E-Mail nur, wenn der Betreiber das zusätzlich anfragt und Discord sie als bestätigt meldet', 'Discord (OAuth2, Bereich „identify“, optional „email“) → Datenbank der Webseite', 'freiwillig', 'bis zum Trennen bzw. zur Kontolöschung'],
    ['Anmeldung mit Telegram', 'Telegram-ID, Vor- und Nachname, Telegram-Benutzername. Telegram schickt auch die Adresse deines Profilbilds mit – sie wird geprüft, aber nie gespeichert. Zusätzlich 1 Tag eine Prüfsumme des Anmelde-Datensatzes (gegen Wiederverwendung)', 'Telegram (Anmeldung über oauth.telegram.org, Prüfung der Signatur auf unserem Server) → Datenbank der Webseite; auf unserer Seite wird kein Skript von Telegram geladen. Der GhostBot darf bei der Webseite nachfragen, zu welcher GhostID eine Telegram-ID gehört (nur für Funktionen, die du im Bot selbst aufrufst). Bei Beitrittsanfragen zu bestimmten Telegram-Gruppen fragt der GhostBot die Webseite, ob das verknüpfte Konto beitreten darf (nur ja/nein), und merkt sich die aufgenommenen Telegram-IDs, um sie später wieder entfernen zu können.', 'freiwillig (Verknüpfen in „Mein Konto“)', 'bis zum Trennen bzw. zur Kontolöschung; die Prüfsumme 1 Tag'],
    ['Web-Push-Benachrichtigungen', 'Push-Abo deines Browsers (Adresse und Schlüssel des Push-Dienstes), Browser-Kennung, wofür es gilt (VRC Nexus, GhostPush)', 'Datenbank der Webseite; Zustellung über den Push-Dienst deines Browser-Herstellers (Google, Microsoft, Mozilla, Apple – US-Anbieter, CLOUD Act)', 'freiwillig – Einwilligung (Art. 6 Abs. 1 lit. a DSGVO), der Browser fragt nach Erlaubnis', 'bis zum Abbestellen; abgelaufene Abos werden entfernt'],
    ['Web-Nexus: VRChat-Verbindung', 'VRChat-Sitzungs-Cookie (das VRChat-Passwort wird nie gespeichert), Freundesliste, Verlauf, Statistik, eigene Notizen', 'VRChat-API (inoffiziell) über den Server; Ablage in der Datenbank der Webseite', 'freiwillig', 'Sitzungs-Cookie verschlüsselt (AES-256-GCM); Verlauf 180 Tage, Statistik 90 Tage; Trennen löscht die Verbindung samt Sitzungs-Cookie, Freundesliste und Notizen erst mit der Kontolöschung (oder über den Kontakt)'],
    ['„Mit GhostID anmelden“ (OAuth)', 'Freigaben für Apps (App, Bereiche, Zeitpunkte), Zugangs-Token', 'Datenbank der Webseite', 'freiwillig', 'bis zum Widerruf (Mein Profil → Datenschutz → Verbundene Apps)'],
    ['Eingebettete Inhalte & Bilder-Dienste', 'IP-Adresse und Browser-Daten beim Laden', 'jeweiliger Anbieter (z. B. Video- oder Bilder-Dienste), wenn eine Seite Inhalte einbettet', 'nur beim Öffnen solcher Seiten', 'beim Anbieter'],
    ['GhostTranslate (Übersetzer)', 'der Text, den du abschickst, mit Ausgangs- und Zielsprache; bei uns gespeichert werden nur Zeichenzähler je Konto und Tag bzw. Monat und das verschlüsselte Ergebnis im Zwischenspeicher', 'eigener Server (LibreTranslate, falls eingerichtet) bzw. DeepL SE (Deutschland; nutzt auch Rechenzentren von Amazon Web Services)', 'freiwillig (mit Konto) – nur was du abschickst', 'Text: nicht gespeichert, nicht protokolliert; Ergebnis verschlüsselt höchstens 7 Tage; Tageszähler 40 Tage (bei Kontolöschung sofort); Zähler der Anfragen je Minute höchstens etwa einen Tag'],
    ['GhostLinks (Kurzlinks)', 'Ziel, Kürzel, Titel/Notiz, Einstellungen (Ablauf, Höchstzahl, Passwort nur als Prüfsumme), Konto-ID; je Link nur Zähler pro Tag und Geräteart (Desktop, Handy, Bot) – keine IP-Adresse, kein Cookie, keine Browser-Kennung, keine Herkunftsseite; Meldungen: Kürzel, Grund, Text', 'eigener Server: Datenbank der Webseite', 'nur wenn du Kurzlinks anlegst, aufrufst oder meldest', 'bis zum Löschen (Meine Links, Kontolöschung); gelöschte Kürzel bleiben 90 Tage gesperrt (nur das Kürzel); erledigte Meldungen etwa 180 Tage'],
    ['GhostDrop (Bilder teilen)', 'Hochgeladenes Bild (neu erzeugt, ohne EXIF/GPS-Metadaten), ursprünglicher Dateiname, Größe, Zeitpunkt, Ablaufdatum, Konto-ID, Upload-IP nur als Prüfsumme (HMAC mit Server-Schlüssel, nicht umkehrbar; IPv6 je /64)', 'eigener Server: Datenbank der Webseite und Upload-Ordner (nicht in der täglichen Server-Sicherung); ausgeliefert über up.<Domain> (ohne Zugriffsprotokoll)', 'nur wenn du etwas hochlädst', 'bis zum Ablauf bzw. Löschen (Meine Uploads, Lösch-Link, Kontolöschung); von der Moderation gesperrte Dateien noch 30 Tage nach Ablauf bzw. Kontolöschung; IP-Prüfsumme 30 Tage; Meldungen bis zu 1 Jahr nach der Erledigung'],
    ['VIP-Listen (Ko-fi-Webhook)', 'nur der Anzeigename sowie Art/Stufe/Datum der Unterstützung', 'Ko-fi → Datenbank der Webseite', 'nur bei Unterstützung über Ko-fi', 'E-Mail nie im Klartext, kein Betrag, keine Nachricht, keine Transaktions-ID im Klartext; für Fehlersuche und Zuordnung bleiben die letzten 25 Meldungen von Ko-fi (Name, Art, Zeitpunkt, Prüfsumme der E-Mail), bis neuere sie verdrängen'],
    ['Ko-fi-Spende → Dank-Rolle „Supporter“ (Spende ab dem Mindestbetrag – Standard 5 € – = 1 Monat Dank-Rolle, ohne Gegenleistung – freiwilliger Beitrag zu den Serverkosten, keine Vorteile)', 'von Ko-fi: Art der Zahlung, Betrag und Währung (nur zur Prüfung des Mindestbetrags), Zahlungszeitpunkt, Ko-fi-Name, E-Mail-Adresse und Nachricht (nur zum Zuordnen); gespeichert: am Konto Art, erste/letzte Zahlung, Ablauf und eine Prüfsumme der Ko-fi-E-Mail (HMAC mit Server-Schlüssel, nicht umkehrbar) – nie die E-Mail selbst, nie die Nachricht; dein Verknüpfungs-Code nur als Prüfsumme. Den Betrag speichern wir nicht – nur bei einer anderen Währung als Euro stehen Betrag und Währung im Hinweis des Eintrags zur Prüfung. Ohne sichere Zuordnung oder bei anderer Währung: Ko-fi-Name, Art und Zeitpunkt in der Zentrale, bis die Besitzerin zuordnet', 'Ko-fi → Datenbank der Webseite; zugeordnet über deinen Code, eine früher verknüpfte Ko-fi-E-Mail oder von Hand durch die Besitzerin – nie über den Namen und nie über Konto- oder Newsletter-E-Mails', 'nur bei einer Ko-fi-Spende ab dem Mindestbetrag (darunter: keine Rolle, nichts am Konto gespeichert)', 'Dank-Rolle läuft 31 Tage nach der letzten Spende ab (mehrere Spenden verlängern nicht darüber hinaus); Verknüpfungs-Codes 30 Tage gültig, einmalig; nicht zugeordnete Einträge nach 180 Tagen, erledigte nach 90 Tagen gelöscht; Verknüpfung jederzeit lösen (Mein Bereich → Ko-fi); bei Kontolöschung alles gelöscht; das Protokoll nennt nur das Konto, nie E-Mail oder Ko-fi-Namen'],
    ['Anträge: Gameserver und mehr Speicher', 'Art des Antrags, Spiel (nur Gameserver), deine kurze Begründung (höchstens 500 Zeichen), Bestätigung der Regeln, Status, Zeitpunkte, Entscheidung samt Grund und wer entschieden hat', 'Datenbank der Webseite; sichtbar nur für die Besitzerin und Konten mit dem Recht „gameserver.approve“; du bekommst jede Entscheidung als Nachricht in dein internes Postfach', 'nur wenn du einen Antrag stellst', 'bis zur Kontolöschung (dann alles gelöscht); eigene Daten siehe Datenexport (Mein Bereich → Datenschutz); einen offenen Antrag kannst du jederzeit zurückziehen'],
    ['Ko-fi-Shop-Bestellungen', 'Zeitpunkt, Ko-fi-Name, Artikel (Name/Variante, Anzahl), Betrag und Währung', 'Ko-fi → Datenbank der Webseite, nur in der Zentrale sichtbar', 'nur bei einer Bestellung im Ko-fi-Shop', 'keine Lieferadresse, keine E-Mail, keine Telefonnummer gespeichert; nach 180 Tagen gelöscht'],
    ['Twitch-Panel (Erweiterung)', 'Twitch-Token der Erweiterung, Stimmen in Umfragen; vom Streamer gesendeter Stand (Welt, Puls, Song, Umfrage)', 'Twitch ↔ twitchext.php', 'freiwillig (Streamer verbindet die App)', 'Verbindungscode nur als SHA-256 gespeichert; Inhalte sind für Zuschauer öffentlich'],
    ['VRChat-Poster', 'Aufrufzähler je Bild und Tag', 'Datenbank der Webseite', 'technisch notwendig', 'ohne IP-Adresse, ohne Benutzer'],
    ['Mastodon (social.<domain>, 9.6)', 'dein Mastodon-Konto, wenn du dich mit GhostID anmeldest: Konto-Nummer (OIDC-Kennung), Anzeigename, interne Postfach-Adresse (Konten aus der Zeit vor der Altersprüfung können dort noch deine E-Mail-Adresse gespeichert haben), Profilbild und Rolle (Moderator/Admin/Owner) aus der Webseite sowie alles, was du dort schreibst, folgst oder hochlädst; für die Altersfrage vor der ersten Anmeldung: deine Antwort (ab 18 ja/nein) je Konto – bei „Nein“ zusätzlich ein nicht rückrechenbarer Hash deiner Verbindung (HMAC, keine IP-Adresse)', 'eigener Server (Adresse social.<Domain> dieser Webseite) – Beiträge und Profil sind föderiert und werden an andere Mastodon-/Fediverse-Server ausgeliefert, auch außerhalb der EU', 'freiwillig – nur mit dem Recht „Mastodon“ und eigener Anmeldung; die Altersfrage ist für die Nutzung Pflicht (Mindestalter 18, ersetzt keine Altersprüfung und schaltet keine 18+-Inhalte frei)', 'Konto und Beiträge bis du es löschst; Altersantwort „ja“ bis zur Kontolöschung, „Nein“ dauerhaft (Admin kann zurücksetzen), IP-Hash standardmäßig 90 Tage; IP-Adressen und ungenutzte Sitzungen 90 Tage; föderierte Kopien kann dein Konto nicht zurückholen; nach einem Bann/einer dauerhaften Sperre wird dein Mastodon-Konto gesperrt und nach der eingestellten Frist (Vorgabe 30 Tage) samt Daten gelöscht, vorher entsperrt, wenn der Bann aufgehoben wird; Sperrliste (IFTAS) betrifft nur fremde Server, keine Personen'],
    ['Fediverse (ActivityPub, 9.2)', 'veröffentlicht: Anzeigename, Adresse, freigegebene Profilfelder (Text, Links, Rolle, Mitglied seit, auf Wunsch VRChat-Profil-Link) und Community-Beiträge, die du teilst (nur SFW, nie 18+); gespeichert von Followern: Adresse ihres Kontos, Name, Handle, Inbox; Zähler für Likes/Boosts/Antworten ohne Namen', 'ghostnode-labs.dev (ap.php) → die Server deiner Follower (z. B. Mastodon-Instanzen), auch außerhalb der EU', 'freiwillig – nur mit öffentlicher Profilseite und eigenem Schalter in „Mein Bereich → Fediverse“', 'öffentlich und dauerhaft: fremde Server können Kopien behalten, auch nach dem Ausschalten; beim Ausschalten, bei privatem Profil oder Kontolöschung wird sofort eine Löschung (Delete) an alle Follower geschickt und nichts mehr ausgeliefert; fremde Beiträge werden nicht gespeichert; privater Signatur-Schlüssel verschlüsselt auf dem Server'],
    ['Creator-Newsletter (9.3)', 'E-Mail-Adresse, bei Konten die Konto-Nummer, Status sowie Zeitpunkt der Anmeldung und der Bestätigung – keine IP-Adresse, kein Öffnungs- oder Klick-Tracking', 'Datenbank der Webseite; Versand über den Mail-Dienst des eigenen Servers', 'freiwillig, nur mit doppeltem Opt-in (Bestätigungslink)', 'bis zur Abmeldung (Link in jeder Mail, „Mein Bereich“ oder Datenschutz-Center) – dann sofort gelöscht; unbestätigte Anmeldungen nach 48 Std. gelöscht'],
    ['Kollab-Suche (9.3)', 'Gesuche (Titel, gesuchte Rollen, Beschreibung, Zeitraum, Vergütung, optional dein Kontakt), Kontaktanfragen (Nachricht, Kontakt), Meldungen, Zeitpunkte, Konto-Nummer', 'Datenbank der Webseite; Gesuche öffentlich mit Anzeigenamen; Kontakte sieht die andere Seite erst nach dem Annehmen einer Anfrage', 'freiwillig (mit Konto)', 'Gesuche laufen nach 60 Tagen ab und werden 90 Tage nach dem Schließen/Ablauf gelöscht, abgelehnte Anfragen nach 30 Tagen; Export und Löschen im Datenschutz-Center'],
    ['Club-Moderation (9.3)', 'Moderations-Protokoll je Club: wer (VRChat-ID) wann welche Aktion an wem ausgeführt hat, Grund und Dauer von Sperren', 'Datenbank der Webseite, nur für die Leitung des Clubs und Admins sichtbar', 'nötig für die Moderation der Clubs', 'Einträge werden nach etwa 400 Tagen gelöscht; VRChat-Gruppen werden nie verändert'],
    ['GhostGames (Spiele-Datenbank)', 'nur mit Konto: gemerkte Spiele (Merkliste), eingereichte Cheats/Codes und Karten-Vorschläge (Marker, Karten) mit Zeitpunkt und Konto-Nummer, dein Fortschritt auf Spielkarten („gefunden“-Haken je Marker), deine Stimmen („funktioniert / funktioniert nicht“) und Meldungen. Die Spieldaten selbst (von Wikidata, CC0), News-Überschriften und Gratis-Spiele enthalten keine Daten von Besucher:innen', 'Datenbank der Webseite; Wikidata, GamerPower und die News-Feeds ruft nur der Server ab – deine IP-Adresse geht dabei nie an diese Dienste; Titelbilder von GOG, Steam und Wikimedia Commons (nur wenn der Betreiber sie einschaltet) holt ebenfalls der Server; Titelbilder können auch von der Moderation hochgeladen werden', 'Lesen ohne Konto; Merken und Beiträge freiwillig', 'bis zum Löschen des Kontos bzw. Beitrags; Beiträge werden vor der Veröffentlichung geprüft, nur Text, keine Links; bei der Kontolöschung werden Merkliste, Stimmen, Meldungen, Fortschritt und noch nicht freigegebene Vorschläge gelöscht, bereits freigegebene Beiträge bleiben ohne Konto-Zuordnung'],
    ['GhostMovie (Filme, Serien, Anime)', 'nur mit Konto: deine Watchlist (Titel-Nummern mit Status, Favorit, private Bewertung), Fortschritt je Episode, Region/Sprache/Anbieter-Einstellungen, private Kalender-Links (nur ein Prüfwert gespeichert); ohne Konto: keine Speicherung. Suchbegriffe werden nicht gespeichert (nur ein Kurzzeit-Zwischenspeicher ohne Klartext, höchstens 24 Std.). Film-/Serien-Daten, Bilder und Streaming-Hinweise (Quelle JustWatch) stammen von TMDB und werden nur von unserem Server abgerufen – deine IP-Adresse und deine Kontodaten gehen nie an TMDB; Bilder liefert unser Server aus', 'Datenbank der Webseite (Server in Deutschland); abgerufen werden öffentliche Katalogdaten bei TMDB (themoviedb.org, externer Dienst, Sitz ggf. außerhalb der EU) – ohne Personenbezug; Trailer-Links führen zu YouTube (US-Anbieter, Cloud-Gesetze: US CLOUD Act) erst nach deinem Klick', 'Konto-Funktionen freiwillig; Katalog technisch ohne personenbezogene Speicherung', 'Watchlist/Fortschritt bis zum Löschen durch dich oder mit dem Konto; zwischengespeicherte TMDB-Daten und Bilder höchstens 6 Monate (bei uns nach 150 Tagen gelöscht); Export und Löschung im Datenschutz-Center'],
    ['GhostPictures (Pixelfed, pixel.<Domain>)', 'dein Pixelfed-Konto, wenn du dich mit GhostID anmeldest: Anzeigename, interne Postfach-Adresse (nie deine private E-Mail-Adresse), Profilbild und alles, was du dort schreibst, folgst oder hochlädst', 'eigener Server (Adresse pixel.<Domain> dieser Webseite); Beiträge können je nach Einstellung des Betreibers im Fediverse an andere Server ausgeliefert werden, auch außerhalb der EU', 'freiwillig – nur mit Zugangsrecht und eigener Anmeldung', 'bis du dein Pixelfed-Konto bzw. deine Beiträge löschst; föderierte Kopien kann dein Konto nicht zurückholen; enthalten in der täglichen Server-Sicherung (siehe unten)'],
    ['Getrennter 18+-Dienst', 'Zugang nur mit Verified 18+ und Zwei-Faktor-Anmeldung; die Webseite prüft dies bei jeder Anfrage. Die Daten liegen getrennt von der übrigen Webseite', 'eigener Server, keine Föderation; E-Mails höchstens zur Bestätigung einer dortigen Registrierung', 'freiwillig, nur mit Zugangsrecht', 'Sicherungen nur verschlüsselt; Einzelheiten stehen bewusst nicht öffentlich'],

    ['Freundes-Log (GhostCommunity): Zweck – dein Verlauf neuer Freundschaften, Folgen und gemeinsam zugesagter Events', 'nur wenn eingeschaltet: Art des Eintrags, Zeitpunkt, Kennung der anderen Person, bei Events die Event-Nummer; Nachweis deiner Einwilligung (Zeitpunkt, Einstellung)', 'eigener Server: Datenbank der Webseite; nur du siehst dein Log, die andere Person sieht nur ihren eigenen Eintrag; keine Weitergabe an Dritte', 'freiwillig – Einwilligung (Art. 6 Abs. 1 lit. a DSGVO), jederzeit widerrufbar durch Ausschalten (Log wird dann sofort gelöscht)', 'Aufbewahrung 30, 90 oder 365 Tage (Standard 90), höchstens 500 Einträge je Person; Nachweis der Einwilligung 1 Jahr'],
    ['Gemeinsames Netz (GhostCommunity): Zweck – zeigt dir, wer aus deiner Freundesliste mit wem befreundet ist', 'keine Speicherung; wird bei jedem Öffnen aus Freundesliste, Einwilligungen und gemeinsamen Club-Mitgliedschaften neu berechnet', 'eigener Server; deine Verbindungen und gemeinsamen Clubs sehen nur gemeinsame Freunde, und nur wenn du zugestimmt hast; nie in Suche, Föderation, öffentlichen Schnittstellen oder Bot; keine Weitergabe an Dritte', 'freiwillig – Einwilligung (Art. 6 Abs. 1 lit. a DSGVO), jederzeit widerrufbar durch Ausschalten', 'nichts gespeichert; Nachweis der Einwilligung 1 Jahr'],
    ['Missbrauchsschutz der Schnittstellen','gekürzte Prüfsumme der IP-Adresse und ein Zähler', 'Dateien auf dem eigenen Server', 'technisch notwendig', 'nach spätestens etwa 24 Std. gelöscht'],
];
$NEXUS = [
    ['Lokale Daten der App', 'Freunde, Verlauf, Statistik, Spiel-Log, Einstellungen, Notizen', 'nur auf deinem Gerät (SQLite im Datenordner der App)', '–', 'bis du sie löschst; Schlüssel und Tokens verschlüsselt über den Schlüsselspeicher des Systems'],
    ['VRChat-Anmeldung', 'Benutzername/E-Mail und Passwort (nur einmal zur Anmeldung), danach Sitzungs-Cookie', 'direkt an die VRChat-API (api.vrchat.cloud) – nicht über GhostNode', 'nötig für VRChat-Funktionen', 'das Passwort wird nie gespeichert; das Sitzungs-Cookie verschlüsselt (Electron safeStorage)'],
    ['Updates', 'IP-Adresse, App-Version (Anfrage)', 'GitHub (Releases, api.github.com)', 'automatische Prüfung', 'bei GitHub'],
    ['Nexus-Konto', 'VRChat-ID (aus dem VRChat-Konto, das du mit deiner GhostID verbunden hast – verbunden wird über die GhostID-Anmeldung der App, eine GhostID je VRChat-Konto), Anzeigename, Gerätename, Zeitpunkte, Ergebnis der VRChat-Altersprüfung (gilt begrenzt, danach neu bestätigen), 18+-Schalter', 'ghostnode-labs.dev (nexusacct.php)', 'freiwillig – ohne Verbinden passiert nichts', 'Geräte-Tokens nur als SHA-256-Prüfsumme; bis zum Abmelden/Löschen'],
    ['Nexus Community', 'Beiträge, Bilder, Reaktionen, Profil, Folgen, Meldungen', 'ghostnode-labs.dev (nexuscomm.php)', 'freiwillig (mit Nexus-Konto)', 'bis zur Löschung; einen gemeldeten Beitrag bewahrt die Moderation bis zur Entscheidung auf, höchstens 90 Tage, auch wenn du ihn vorher löschst; 18+-Inhalte nur mit Altersfreigabe, bei jeder Anfrage serverseitig geprüft. Meldungen aus verschlüsselten Räumen und Alben enthalten den gemeldeten Inhalt: erledigte werden nach 30 Tagen geleert, nicht bestätigte (bei Alben auch solche zu gelöschten Bildern) spätestens nach 90 Tagen, bestätigte bleiben bis zur Bearbeitung; die Kopie einer dringenden Meldung für das GhostNode-Team wird mit dessen Entscheidung gelöscht, spätestens nach 90 Tagen'],
    ['Privat-Chat', 'öffentliche Geräte-Schlüssel und verschlüsselte Nachrichten', 'ghostnode-labs.dev (nexuschat.php) als Briefkasten', 'freiwillig', 'Ende-zu-Ende-verschlüsselt (X3DH + Double Ratchet bzw. Signal-Bibliothek) – der Server sieht keinen Klartext; nicht abgeholte Nachrichten werden nach 30 Tagen gelöscht. Antworten, Reaktionen, Bearbeiten/Löschen und Lesebestätigungen (✓✓, abschaltbar) sind ebenfalls verschlüsselte Nachrichten. „Schreibt gerade …“ (abschaltbar) geht nur an gerade aktive Geräte und wird nach spätestens 20 Sekunden gelöscht – der Server sieht dabei nur, wer wem gerade schreibt. Bei einer @Erwähnung im Gruppenchat merkt sich der Server höchstens 7 Tage „wer hat wen erwähnt“ (ohne Text und ohne Gruppe) für die Benachrichtigung'],
    ['Warnliste', 'gemeldete VRChat-ID und Name, Grund, Notiz, Beweis, meldende Person', 'ghostnode-labs.dev (nexuswarn.php)', 'freiwillig (mit Freischalt-Schlüssel)', 'sichtbar erst ab mehreren unabhängigen Meldungen; Meldungen verfallen (Standard 182 Tage, höchstens 365); Protokoll 400 Tage; Einspruch möglich'],
    ['Lizenz-Abgleich', 'Freischalt-Schlüssel (enthält ID, VRChat-ID, Rollen, Ablauf, Notiz) und App-Version', 'ghostnode-labs.dev', 'nur mit eingetragenem Schlüssel', 'alle 6 Std. zum Prüfen von Sperren'],
    ['Dashboard-Verbindung', 'Spiel-Log (Welten, Instanzen, Namen/IDs anderer Spieler), Live-Status, Pulswerte, Akkustände, Notizen, OSC-Befehle; je Gerät Name, App-Version, letzter Zeitpunkt und letzte IP-Adresse', 'dein Konto auf ghostnode-labs.dev (client.php)', 'freiwillig (Geräte-Token selbst eintragen)', 'Token verschlüsselt gespeichert; Spiel-Log bis du ihn leerst; OSC-Befehle 7 Tage; Geräte-Angaben bis zum Entfernen des Geräts'],
    ['Cloud-Sicherung & Einstellungs-Abgleich', 'Datenbank der App bzw. Einstellungen – vor dem Hochladen verschlüsselt', 'dein Konto auf ghostnode-labs.dev (client.php)', 'freiwillig', 'AES-256-GCM, Schlüssel aus deinem Sicherungs-Passwort (scrypt) – der Server speichert nur unlesbare Daten und kennt das Passwort nicht; es bleiben die letzten N Sicherungen (Standard 5, höchstens 20, je bis 200 MB)'],
    ['Plugin-Marktplatz', 'Abruf des Katalogs und der Pakete', 'ghostnode-labs.dev (market.php)', 'beim Öffnen des Marktplatzes', 'Katalog mit Ed25519 signiert; Plugins mit Recht „Netz“ können eigene Server ansprechen (Rechte bestätigst du bei der Installation)'],
    ['Puls', 'Pulswerte, HypeRate-Geräte-ID bzw. Pulsoid-Token', 'HypeRate über die Weiterleitung hr.ghostnode-labs.dev (Schlüssel bleibt auf dem Server); Pulsoid direkt; OSC nur lokal', 'freiwillig', 'die Weiterleitung speichert keine Pulswerte'],
    ['Übersetzung, Spracherkennung, Sprachausgabe', 'Text bzw. Audio der jeweiligen Eingabe', 'mit eigenem Schlüssel: DeepL, Google Cloud, OpenAI, ElevenLabs, Microsoft Azure; offline: whisper.cpp, Piper, Windows-Stimmen (Modelle werden auf Wunsch heruntergeladen)', 'freiwillig', 'beim jeweiligen Anbieter; eigene Schlüssel verschlüsselt gespeichert'],
    ['Chatbox-Module & News', 'Ortsname/Koordinaten (Wetter), Twitch-Kanalname, Abruf öffentlicher Feeds', 'Open-Meteo, decapi.me, Steam-News, Reddit (Rückfall über ghostnode-labs.dev)', 'freiwillig (Module bzw. Nexus Pulse einschalten)', 'beim jeweiligen Anbieter'],
    ['Avatar-Suche', 'Suchbegriff', 'öffentliche Avatar-Datenbanken Dritter (z. B. avtrdb, vrcdb, AviSeek)', 'beim Suchen', 'beim jeweiligen Anbieter'],
    ['Stream-Bot, OBS, Discord-Status', 'Chat-Nachrichten, Token/Schlüssel der Plattform', 'Twitch-Chat, YouTube Data API (eigener Schlüssel); OBS und Discord-Status nur lokal auf dem PC', 'freiwillig', 'Passwörter/Tokens verschlüsselt gespeichert'],
    ['Funktionen im 18+-Bereich', 'je nach genutzter Funktion', 'eigener Server bzw. im Heimnetz', 'nur mit Altersfreigabe und eigenem 18+-Schalter', 'Einzelheiten stehen bewusst nicht öffentlich'],
    ['Fehlerdiagnose', 'Bericht ohne Schlüssel, Tokens, Passwörter, Namen oder IDs', 'nirgendwohin – du kopierst ihn selbst', 'freiwillig', 'wird nie automatisch verschickt'],
    ['Danke-Liste', 'Name und Stufe aktiver Patreon-Unterstützer:innen', 'wird aus Patreon gelesen und mit der App ausgeliefert', 'nur bei Unterstützung über Patreon', 'öffentlich sichtbar in der App'],
    ['Android-App & Nexus Watch', 'Pulswerte der Uhr, Status, Aktionen', 'Uhr ↔ PC nur im Heimnetz (Kopplung mit Code); die Android-App arbeitet eigenständig wie die Desktop-App', 'freiwillig', 'Kopplungs-Schlüssel nur als SHA-256 gespeichert, einzeln entfernbar'],
];
$D2 = [
    ['Bungie-Anmeldung & Daten', 'Bungie-Konto, Charaktere, Inventar, Clan', 'direkt an die Bungie-API (bungie.net); nur der Tausch des Anmelde-Codes läuft über ghostnode-labs.dev (d2auth.php)', 'nötig für die App', 'Tokens verschlüsselt (Electron safeStorage); der Vermittler speichert und protokolliert nichts'],
    ['Clan-Chat', 'Bungie-ID, Name, Clan, letzter Zeitpunkt, Nachrichten', 'ghostnode-labs.dev (d2chat.php)', 'freiwillig', 'Nachrichten 30 Tage'],
    ['Wunschlisten, Updates, Marktplatz', 'Abruf öffentlicher Dateien', 'GitHub (Wunschlisten, Releases), ghostnode-labs.dev', 'automatisch bzw. beim Öffnen', 'beim jeweiligen Anbieter'],
    ['Lokale Daten', 'Tags, Notizen, Loadouts, Einstellungen', 'nur auf deinem Gerät', '–', 'bis du sie löschst'],
];
$BOT = [
    ['Dashboard-Anmeldung', 'Discord-ID, Name, Avatar, Liste deiner verwaltbaren Server', 'Discord (OAuth2 „identify“ + „guilds“) oder ein einmaliges, 60 Sekunden gültiges Ticket der Webseite', 'freiwillig', 'Sitzungs-Cookie „gnsid“ (HttpOnly) 7 Tage, Anmelde-Cookie „gnst“ 10 Minuten; Sitzungen nur im Arbeitsspeicher'],
    ['Daten je Discord-Server', 'Einstellungen, Level/XP und Verwarnungen je Discord-ID, Geburtstage, Umfragen, Gewinnspiele, Tickets, eigene Befehle', 'Dateien je Server auf dem Bot-Server', 'durch die Admins des Discord-Servers eingeschaltet', 'enthalten in der täglichen Server-Sicherung'],
    ['Webseite ↔ Bot', 'Events, Clubs, Berechtigungen', 'signierte Aufrufe an ghostnode-labs.dev (botapi.php)', 'technisch notwendig', 'die Webseite prüft ihre eigenen Rechte'],
];

/** Weitere Dienste: [Dienst, Daten, Zweck, Empfänger, Rechtsgrundlage, Speicherdauer] – gelten nur, wenn eingerichtet und genutzt */
$DIENSTE = [
    ['GhostChat (Matrix)', 'Konto aus deiner GhostID, Nachrichten, Dateien, Räume, Geräte und IP-Adresse', 'Gruppen- und Direktnachrichten', 'eigener Server; die Teilnehmer:innen deiner Räume (andere Matrix-Server nur, wenn der Betreiber die Föderation einschaltet – Standard: aus). Private Räume und Direktnachrichten sind standardmäßig Ende-zu-Ende-verschlüsselt', 'Art. 6 Abs. 1 lit. b DSGVO', 'bis du Nachrichten löschst bzw. ihre Löschung verlangst (zurückgezogene Nachrichten werden nach 7 Tagen endgültig entfernt); IP-Adressen 7 Tage, Kopien von Medien fremder Server 90 Tage ohne Abruf; ohne Zugangsrecht wird das Konto gesperrt, nicht gelöscht'],
    ['GhostChat-Brücken (Discord, Telegram)', 'Nachrichten, Dateien, Namen und Kennungen der Mitglieder beider Seiten eines verbundenen Raums', 'ein GhostChat-Raum wird mit einem Discord-Kanal bzw. einer Telegram-Gruppe verbunden (nur wo eingeschaltet)', 'eigener Server und Discord (US-Anbieter, CLOUD Act) bzw. Telegram; solche Räume sind nicht Ende-zu-Ende-verschlüsselt', 'Art. 6 Abs. 1 lit. b DSGVO; für Mitglieder der anderen Plattform lit. f (Verbindung der Räume)', 'wie bei GhostChat; bei Discord bzw. Telegram gelten deren Fristen'],
    ['GhostMail (Postfächer und Antrag)', 'Antrag: gewünschte Adresse, Bestätigung der Regeln, Status, Zeitpunkte, Entscheidung mit Hinweis; Postfach: deine Mails; App-Passwörter nur als Prüfsumme mit Zeitpunkt, Dienst und IP-Adresse der letzten Nutzung, Fehlversuche bei der Anmeldung', 'E-Mail-Postfach, Webmail und Mail-Programme; Spam- und Virenprüfung', 'eigener Server, die Verwaltung (Anträge) und die Mail-Server deiner Empfänger (auch außerhalb der EU)', 'Art. 6 Abs. 1 lit. b DSGVO; Missbrauchsschutz lit. f', 'Mails bis du sie löschst; bei Sperre oder Löschung des Kontos wird das Postfach abgeschaltet, nicht automatisch gelöscht (Löschung über den Kontakt oben)'],
    ['Postfach der Webseite & Team-Adressen (Support)', 'Absender, Betreff, Inhalt und Zeitpunkt eingehender und gesendeter Mails (z. B. an support@ oder contact@)', 'Nachrichten der Dienste an dich und Beantwortung deiner Anfragen', 'eigener Server; Team-Postfächer lesen nur Berechtigte mit Zwei-Faktor-Anmeldung', 'Art. 6 Abs. 1 lit. b und f DSGVO', 'in der Webseite ' . INBOX_RETENTION_DAYS . ' Tage, Papierkorb ' . INBOX_TRASH_DAYS . ' Tage; Kopien in einem GhostMail-Postfach bleiben, bis sie dort gelöscht werden'],
    ['Rückmeldungen (Ideen & Fehler)', 'Art, Bereich, Titel, Beschreibung, optional App-Version und Bildschirmfoto, Konto-Nummer, Stimmen', 'Fehler beheben und Ideen planen', 'das Team; Ideen sind ohne deinen Namen öffentlich lesbar, Fehlermeldungen nicht', 'Art. 6 Abs. 1 lit. b und f DSGVO', 'bis zum Löschen (Datenschutz-Center bzw. Kontolöschung); Bildschirmfotos erledigter oder abgelehnter Einträge 90 Tage'],
    ['GhostPad (CryptPad)', 'Konto aus deiner GhostID, Dokumente nur verschlüsselt sowie technische Angaben dazu (z. B. Größe, Zeitpunkte)', 'gemeinsam schreiben', 'eigener Server; wem du ein Dokument teilst. Die Verschlüsselung passiert in deinem Browser', 'Art. 6 Abs. 1 lit. b DSGVO', 'bis du die Dokumente löschst, danach noch etwa 15 Tage im Archiv; Dokumente, die in keinem Konto abgelegt sind, verfallen nach 90 Tagen ohne Nutzung'],
    ['GhostVoice (Mumble)', 'Name, Gruppen aus deinen Rollen und Clubs, Einmal-Token (nur als Prüfsumme), IP-Adresse beim Verbinden, Protokoll der Verwaltung', 'Sprachräume', 'eigener Server; die Teilnehmer:innen des Kanals. Sprache wird live übertragen und von GhostNode nicht aufgezeichnet', 'Art. 6 Abs. 1 lit. b DSGVO', 'Einmal-Token gelten 2 Minuten, ein Code für ein eigenes Mumble-Programm 5 Minuten; Protokoll 90 Tage'],
    ['GhostVoice: Anwesenheit („Wer ist da?“)', 'nur der Jetzt-Zustand: Konto-Nummer, Sitzung, Sprachkanal, Programm (VRC Nexus, Browser oder Mumble), stumm/taub, seit wann verbunden; deine Wahl, wer dort deinen Namen sieht', 'zeigen, wer gerade in einem Sprachraum ist, und die Räume moderieren', 'Zahl der Anwesenden: alle, die den Kanal betreten dürfen. Name: nach deiner Wahl „Niemand“ (Standard), Freunde oder alle mit Zugang zum Kanal; die Wahl steht wieder auf „Niemand“, wenn du VRChat verbindest, trennst oder wechselst. Die Moderation sieht die Namen in Kanälen, die sie selbst betreten darf. Wer selbst im selben Sprachserver oder Sprachraum verbunden ist, sieht dort die Verbundenen (so ist Mumble gebaut)', 'Art. 6 Abs. 1 lit. b DSGVO; Anzeige deines Namens: Einwilligung (Art. 6 Abs. 1 lit. a)', 'kein Verlauf; eine Angabe gilt höchstens 90 Sekunden, ältere werden nicht mehr verwendet und beim Aufräumen gelöscht'],
    ['GhostVoice: Moderation und Sprach-Sperren', 'Befehl der Moderation (stumm, laut, verschieben, hinauswerfen, Nachricht), Zeitpunkt, wer ihn gab, betroffene Person, Kanal, Grund und Ergebnis; bei einer Sprach-Sperre Grund, Dauer (1 Stunde, 24 Stunden, 7 Tage oder bis zur Aufhebung), wer sie setzte und wann', 'Sprachräume schützen', 'eigener Server; das Team mit dem Recht zur Sprach-Moderation. Du siehst Grund und Dauer beim Verbindungsversuch bzw. beim Hinauswerfen', 'Art. 6 Abs. 1 lit. f DSGVO (Schutz der Sprachräume)', 'Befehle 90 Tage (nicht abgeholte verfallen nach 60 Sekunden); eine Sperre gilt für alle Konten derselben Person, eine aufgehobene wird sofort gelöscht, eine abgelaufene nach 90 Tagen; nach einer Kontolöschung bleibt eine noch laufende Sperre, solange sie gilt und die Person wiedererkennbar ist. Protokoll der Sprachräume 90 Tage (ohne Namen und Grund); im Protokoll der Webseite stehen Konto-Nummer und Grund so lange wie dort üblich'],
    ['GhostVoice: laufende Sitzungen am Sprachserver', 'Konto-Nummer (als Benutzer-Nummer am Sprachserver) und Rechtegruppen der gerade verbundenen Sitzungen, ohne Namen', 'entzogene Rechte auch nach einem Neustart des Dienstes durchsetzen', 'eigener Sprachserver (kleine Zustandsdatei des Anmeldedienstes); keine Weitergabe', 'Art. 6 Abs. 1 lit. b und f DSGVO', 'nur solange die Verbindung besteht; danach entfernt'],
    ['GhostServers (Gameserver)', 'Konto im Panel aus deiner GhostID, dein Panel-API-Schlüssel (verschlüsselt), Dateien und Protokolle deiner Spielserver', 'Gameserver verwalten', 'eigene Server (Spielserver auf Node 2); wen du zu deinem Server einlädst', 'Art. 6 Abs. 1 lit. b DSGVO', 'bis du Schlüssel, Dateien oder Server löschst; ohne Zugangsrecht werden Server gesperrt, nicht gelöscht'],
    ['Medien: Ablage auf eigener Storage Box (nur Konto der Betreiberin)', 'ausgewählte Dateien mit Quelle, Beitrags-Nummer, Adresse und Stand; Zugangsdaten der Storage Box (Passwort verschlüsselt)', 'Medien im eigenen Speicher ablegen', 'eigener Server; Storage Box bei Hetzner (Deutschland); beim Laden die jeweilige Quelle', 'Art. 6 Abs. 1 lit. f DSGVO', 'fertige Aufträge 30 Tage; Dateien, bis die Betreiberin sie löscht'],
    ['GhostCloud (Nextcloud)', 'Konto aus deiner GhostID (Name, E-Mail- bzw. interne Postfach-Adresse, Profilbild), deine Dateien, Kalender und Kontakte, Freigaben', 'Dateien ablegen und teilen', 'eigener Server; Speicher auf einer Storage Box der Hetzner Online GmbH (Falkenstein); wen du in eine Freigabe aufnimmst', 'Art. 6 Abs. 1 lit. b DSGVO', 'bis du sie löschst (gelöschte Dateien können noch im Papierkorb oder als frühere Version liegen); ohne Zugangsrecht wird das Konto deaktiviert, nicht gelöscht'],
    ['GhostPush (Benachrichtigungen auf deine Geräte)', 'Gerätename bzw. Browser-Kennung, Zeitpunkt des Anlegens und der letzten Zustellung; ntfy-App: zufällige Geräte-Kennung und zufälliges Thema (verschlüsselt gespeichert, nie das Passwort); Browser: Push-Adresse und Schlüssel des Push-Dienstes; deine Auswahl (Kategorien, Kanäle, Ruhezeit), Zähler je Tag', 'Hinweis, dass es etwas Neues gibt (z. B. im Postfach) – nur nach deinem Einschalten; ein Browser bekommt nur, wofür du ihn angemeldet hast (GhostPush bzw. VRC Nexus); die Texte sind fest und enthalten nie Absender, Betreff, Inhalt oder 18+-Angaben. Besitzerin und RootAdmins zusätzlich Warnungen zum Server', 'ntfy-App: eigener Meldedienst unter push.<Domain>, unser Server gibt nichts an ntfy.sh, Google oder Apple weiter. Browser: der Push-Dienst deines Browser-Herstellers (Google, Microsoft, Mozilla, Apple – US-Anbieter, CLOUD Act); er sieht Zeitpunkt und Gerät, nicht den Inhalt', 'Einwilligung, Art. 6 Abs. 1 lit. a DSGVO (du schaltest es ein und kannst es jederzeit abschalten); Server-Warnungen lit. f', 'Meldungen höchstens 12 Stunden in der Warteschlange (bei Ruhezeit 12 Stunden ab deren Ende) und 12 Stunden im Meldedienst, Tageszähler 30 Tage; Geräte bis du sie entfernst, bei Sperre, Löschung, Passwortänderung oder „alle Geräte abmelden“ sofort'],
    ['GhostVPN (nur Verwaltungskonten)', 'Gerätename, Konto-Nummer, feste VPN-Adressen, öffentlicher Schlüssel, Zeitpunkt der letzten Verbindung; Versuche beim Ausschalten der Zugangspflicht mit IP-Adresse', 'geschützter Zugang zur Verwaltung', 'eigener Server', 'Art. 6 Abs. 1 lit. f DSGVO', 'bis das Gerät entfernt wird; ein in der Zentrale entzogenes Gerät bleibt mit Name, Konto-Nummer und öffentlichem Schlüssel auf der Sperrliste; Versuche ' . LOG_IP_KEEP_DAYS . ' Tage'],
    ['Social-Bot (eigene Beiträge)', 'unsere Beiträge (Text, Bilder), Zeitplan, Protokoll mit Konto-Nummer des Teammitglieds und gesendeten Antworten; Kommentare auf Instagram werden nur live gelesen', 'eigene Beiträge planen, veröffentlichen und Kommentare beantworten (nur wenn eingerichtet)', 'Meta Platforms (Instagram, US-Anbieter, CLOUD Act), Telegram, GhostSocials und GhostPictures – je nach gewähltem Ziel', 'Art. 6 Abs. 1 lit. f DSGVO (Öffentlichkeitsarbeit)', 'derzeit ohne automatische Löschung; bis die Einträge gelöscht werden'],
    ['GhostBot auf Telegram', 'Telegram-ID, Name und Text deines Befehls; bei Gruppen die Gruppen-ID', 'Befehle in freigegebenen Gruppen und Direktnachrichten beantworten', 'Telegram und unser Bot-Server', 'Art. 6 Abs. 1 lit. b und f DSGVO', 'Nachrichten werden nicht gespeichert; selbst angelegte Befehle eines Chats bis zum Entfernen'],
    ['Freiwillige LGBTQIA+-Angaben', 'Pronomen, Identität bzw. Orientierung, Sichtbarkeit je Feld, Protokoll der Einwilligung (nur Zeit, Fassung, Art)', 'freiwillige Angaben im Community-Profil – besondere Daten nach Art. 9', 'je nach deiner Wahl: nur du, Freunde oder angemeldete Mitglieder; nie Suche, Feeds, Föderation, Schnittstellen oder Bots', 'ausdrückliche Einwilligung, Art. 9 Abs. 2 lit. a DSGVO', 'bis zum Widerruf (Angaben sofort gelöscht); Einwilligungs-Protokoll bis zur Kontolöschung'],
    ['Verkaufsrecht im Marktplatz', 'ob dein verbundenes VRChat-Konto das Abzeichen „Creator Economy Seller“ hat, Zeitpunkt der Prüfung, VRChat-ID', 'das Recht zum Verkaufen automatisch vergeben bzw. entziehen', 'nur unser Server; die Angabe kommt aus Abfragen bei VRChat (US-Anbieter), die ohnehin stattfinden', 'Art. 6 Abs. 1 lit. b DSGVO', 'bis zum Trennen der VRChat-Verbindung bzw. zur Kontolöschung; ohne neue Prüfung ruht das Recht nach 30 Tagen'],
];

/** Tabelle für eine Gruppe (auf schmalen Karten werden Zeilen zu Blöcken) */
$table = function (array $rows, array $head = ['Funktion', 'Welche Daten', 'Wohin', 'Freiwillig?', 'Speicherdauer & Schutz']): string {
    $o = '<table class="ds-t"><thead><tr>';
    foreach ($head as $h) $o .= '<th scope="col">' . e($h) . '</th>';
    $o .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $o .= '<tr>';
        foreach ($r as $i => $c) $o .= $i === 0 ? '<th scope="row" data-l="' . e($head[$i]) . '">' . e($c) . '</th>' : '<td data-l="' . e($head[$i]) . '">' . e($c) . '</td>';
        $o .= '</tr>';
    }
    return $o . '</tbody></table>';
};
/** eigene Abschnitte (Zentrale → 📜 Rechtstexte): Position oben/unten, Titel maskiert, Text Markdown-Light */
$ownCards = function (string $pos) use ($own, $pv): void {
    foreach ($own as $i => $sec) {
        if ($sec['pos'] !== $pos) continue;
        echo '        <section class="ds-card sz-' . (strlen($sec['text']) > 1500 ? 'xl' : 'm') . '" id="eigen-' . ($i + 1) . '" data-no-i18n><h2>' . e($sec['title']) . "</h2>\n" . legal_section_html($sec, $pv) . "        </section>\n";
    }
};
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Datenschutzerklärung · GhostNode</title>
<meta name="description" content="Datenschutzerklärung für die GhostNode-Webseite und die Apps VRC Nexus, D2 Nexus und den GhostNode-Discord-Bot.">
<?php echo emoji_favicon('moderation'); ?>
<link rel="stylesheet" href="assets/css/hud.css">
<style>
.ds-wrap { padding-top: 20px; padding-bottom: 60px; }
.ds-eyebrow { color: var(--accent-cyan); font-size: .75rem; letter-spacing: 3px; font-weight: 700; }
.ds-wrap h1 { font-size: clamp(1.5rem, 3vw, 2.2rem); letter-spacing: 2px; overflow-wrap: anywhere; }
.ds-lead { color: var(--text-muted); max-width: 70ch; line-height: 1.55; margin: 8px 0 18px; }
.ds-grid { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; }
.ds-grid > .ds-card { grid-column: span 2; }
.ds-grid > .ds-card.sz-s { grid-column: span 1; } .ds-grid > .ds-card.sz-l { grid-column: span 3; } .ds-grid > .ds-card.sz-xl { grid-column: 1 / -1; }
@media (max-width: 1100px) { .ds-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } .ds-grid > .ds-card.sz-l, .ds-grid > .ds-card.sz-xl { grid-column: 1 / -1; } .ds-grid > .ds-card.sz-m { grid-column: span 2; } }
@media (max-width: 640px) { .ds-grid { grid-template-columns: minmax(0, 1fr); } .ds-grid > .ds-card, .ds-grid > .ds-card[class*="sz-"] { grid-column: 1 / -1; } }
.ds-card { container-type: inline-size; min-width: 0; margin: 0; background: var(--panel-bg); border: 1px solid var(--border-color); border-radius: 10px; padding: 18px 20px; backdrop-filter: none; }
.ds-card h2 { font-size: 1rem; letter-spacing: 1px; color: var(--accent-cyan); margin: 0 0 10px; }
.ds-card h3 { font-size: .9rem; color: var(--accent-gold); margin: 14px 0 6px; }
.ds-card p, .ds-card li { line-height: 1.55; font-size: .92rem; }
.ds-card p { margin: 0 0 8px; }
.ds-card ul { margin: 0 0 8px; padding-left: 20px; }
.ds-card a { color: var(--accent-cyan); }
.ds-muted { color: var(--text-muted); font-size: .85rem; }
.ds-todo { border: 1px dashed var(--accent-gold); color: var(--accent-gold); padding: 10px 12px; border-radius: 8px; font-weight: 700; margin: 0 0 10px; }
.ds-addr { font-style: normal; line-height: 1.55; margin: 0 0 8px; }
.ds-t { width: 100%; border-collapse: collapse; font-size: .85rem; }
.ds-t th, .ds-t td { text-align: left; vertical-align: top; padding: 8px; border-bottom: 1px solid var(--border-color); line-height: 1.45; overflow-wrap: anywhere; }
.ds-t thead th { color: var(--text-muted); font-size: .78rem; text-transform: uppercase; letter-spacing: 1px; }
.ds-t tbody th { color: var(--text-main); font-weight: 700; width: 15%; }
@container (max-width: 760px) {
    .ds-t thead { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
    .ds-t, .ds-t tbody, .ds-t tr, .ds-t th, .ds-t td { display: block; width: auto; }
    .ds-t tr { border-bottom: 1px solid var(--border-color); padding: 8px 0; }
    .ds-t th, .ds-t td { border: 0; padding: 3px 0; }
    .ds-t tbody th { width: auto; font-size: .92rem; }
    .ds-t td::before { content: attr(data-l) ": "; color: var(--text-muted); font-weight: 700; }
}
.ds-en { border-color: var(--accent-cyan); }
</style>
</head>
<body>
<main class="wrapper ds-wrap" id="main">
    <div class="ds-eyebrow">GHOST NODE // RECHTLICHES</div>
    <h1>Datenschutzerklärung</h1>
    <p class="ds-lead" data-no-i18n>Diese Erklärung gilt für die Webseite ghostnode-labs.dev und für die Apps VRC Nexus (Windows, Android, Wear OS), D2 Nexus und das Dashboard des GhostNode-Discord-Bots. Sie beschreibt, was die Software laut ihrem Quelltext mit Daten macht. Stand: <?php echo e(date('d.m.Y', $stand)); ?>. <a href="#english">English summary below.</a> Wer wir sind und wie du uns erreichst: <a href="impressum.php">Impressum</a>.</p>

    <div class="ds-grid nx-masonry">
<?php $ownCards('top'); ?>
        <section class="ds-card sz-m" id="verantwortlicher">
            <h2>Verantwortlicher &amp; Kontakt</h2>
            <?php if (!$complete): ?><p class="ds-todo" role="status">Angaben zum Verantwortlichen werden ergänzt</p><?php endif; ?>
            <div data-no-i18n>
            <?php if ($pv['privacy_controller_name'] !== ''): ?><p><b><?php echo e($pv['privacy_controller_name']); ?></b></p><?php endif; ?>
            <?php if ($pv['privacy_controller_address'] !== ''): ?><address class="ds-addr"><?php echo $nl($pv['privacy_controller_address']); ?></address><?php endif; ?>
            <?php if ($pv['privacy_contact'] !== ''): ?><p>Kontakt für Datenschutz: <?php echo privacy_contact_html($pv['privacy_contact']); ?></p><?php endif; ?>
            <?php if ($pv['privacy_hoster'] !== ''): ?><h3>Hosting</h3><p><?php echo $nl($pv['privacy_hoster']); ?></p><?php endif; ?>
            </div>
            <p class="ds-muted" data-no-i18n>Anbieterkennzeichnung und Auftritte auf anderen Plattformen: <a href="impressum.php">Impressum</a>.</p>
            <p class="ds-muted" data-no-i18n>Fragen zu deinen Daten kannst du auch über den Discord-Server des Projekts stellen – bitte dort keine persönlichen Daten öffentlich posten.</p>
        </section>

        <section class="ds-card sz-m" id="grundsaetze" data-no-i18n>
            <h2>Grundsätze</h2>
            <ul>
                <li>Die Apps speichern ihre Daten auf deinem Gerät. Online-Funktionen über GhostNode (Nexus-Konto, Community, Chat, Dashboard-Verbindung, Cloud-Sicherung) musst du selbst einschalten.</li>
                <li>Die Apps sprechen mit VRChat und Bungie direkt – Zugangsdaten gehen nicht über unsere Server. Passwörter werden nicht gespeichert, Tokens nur verschlüsselt.</li>
                <li>Keine Werbung, keine Analyse- oder Tracking-Dienste, keine Tracking-Cookies. Die Webseite lädt Schriften und Skripte nicht von fremden Servern.</li>
                <li>Cloud-Sicherungen und der Privat-Chat sind auf deinem Gerät verschlüsselt; der Server sieht nur unlesbare Daten.</li>
                <li>Der Quelltext der Apps ist offen (AGPL-3.0) – du kannst nachprüfen, was hier steht.</li>
            </ul>
        </section>

        <section class="ds-card sz-m" id="cookies" data-no-i18n>
            <h2>Cookies &amp; Browser-Speicher</h2>
            <ul>
                <li><b>GHOSTNODE</b> – Sitzungs-Cookie der Webseite (HttpOnly, SameSite=Lax, über HTTPS „Secure“). Gilt bis zum Schließen des Browsers, mit „angemeldet bleiben“ 30 Tage.</li>
                <li><b>gnsid / gnst</b> – Sitzungs- und Anmelde-Cookie des Bot-Dashboards (7 Tage bzw. 10 Minuten).</li>
                <li><b>localStorage</b> – nur Bequemlichkeit, bleibt im Browser: gewähltes Thema („gnSiteTheme“), Sprache („gnLang“), zuletzt geöffnete Reiter und Ansichten einzelner Seiten. Angemeldet wird das Thema zusätzlich im Konto gespeichert.</li>
            </ul>
            <p class="ds-muted">Diese Speicher sind für die Funktion nötig; es gibt keine Cookies von Dritten.</p>
        </section>

        <section class="ds-card sz-m" id="sicherung" data-no-i18n>
            <h2>Server-Protokolle &amp; Sicherungen</h2>
            <p>Der Webserver schreibt Zugriffs- und Fehlerprotokolle (IP-Adresse, Zeit, Adresse, Browser-Kennung). Sie dienen dem Betrieb und der Abwehr von Angriffen.</p>
            <p>Einmal täglich wird eine Sicherung des Servers erstellt (Datenbank, Daten und Uploads der Webseite, Daten des Discord-Bots, Einstellungen – ohne die Dateien von GhostDrop). Sie bleibt <b>14 Tage</b> (Voreinstellung) auf dem Server und wird danach automatisch gelöscht; von Kopien auf unserem Sicherungsspeicher (siehe <a href="#hosting">Hosting</a>) bleiben nur die neuesten (Voreinstellung 14). Gelöschte Daten können bis dahin noch in einer Sicherung enthalten sein.</p>
        </section>

        <section class="ds-card sz-xl" id="ghostsearch" data-no-i18n>
            <h2>GhostSearch (Suche)</h2>
            <ul>
                <li><b>Suchseite für alle:</b> Dein Suchbegriff geht an unsere Seite, wird dort nur im Arbeitsspeicher gegen die feste Sperre zum Schutz von Kindern geprüft und nicht gespeichert, protokolliert oder gezählt. Danach leiten wir deinen Browser an die gewählte Suchmaschine weiter. Diese bekommt den Suchbegriff und deine IP-Adresse; es gelten ihre Bedingungen (bei US-Anbietern auch der US CLOUD Act). Deine letzte Auswahl liegt nur im Speicher deines Browsers.</li>
                <li><b>Eigene Suche (nur einzelne Konten):</b> Hier fragt unser Server die Quellen ab. Diese sehen den Suchbegriff und die Adresse unseres Servers, nicht deine IP-Adresse; welche Quellen das sind, steht in den Einstellungen der Suche (mit „(us)“ = US-Anbieter, CLOUD Act). Vorschaubilder laufen über unseren Server.</li>
                <li>Auch hier wird jede Anfrage und jeder Treffer gegen die feste Sperre zum Schutz von Kindern geprüft – ohne Protokoll und ohne Zähler.</li>
                <li>Bei uns: keine Suchbegriffe in Protokollen oder Datenbank und kein Verlauf. Gespeichert werden nur die Anmeldung an der Suche (Prüfsumme des Cookies, Konto, Zeitpunkte, höchstens 12 Stunden) und je Konto ein Zähler der Suchen (höchstens 2 Tage). Deine Einstellungen der Suche liegen als Cookie in deinem Browser.</li>
                <li>Rechtsgrundlage: Art. 6 Abs. 1 lit. b DSGVO, für die Zähler lit. f (Schutz vor Missbrauch).</li>
            </ul>
        </section>

        <section class="ds-card sz-xl" id="ghosttranslate" data-no-i18n>
            <h2>GhostTranslate (Übersetzer)</h2>
            <ul>
                <li>Übersetzt wird nur, was du selbst abschickst. Private Chats, verschlüsselte Nachrichten und geschützte Bereiche sind nicht angebunden. Es gibt keinen Verlauf; Texte stehen in keinem Protokoll.</li>
                <li>Je nach Wahl auf der Seite übersetzt unser <b>eigener Server</b> (LibreTranslate) oder die <b>DeepL SE</b>, Maarweg 165, 50825 Köln. An DeepL gehen nur Text und Sprachen von unserem Server – nicht dein Konto und nicht deine IP-Adresse. Mit deinem eigenen Schlüssel sieht DeepL, dass die Anfrage zu deinem DeepL-Konto gehört. DeepL setzt als Unterauftragnehmer auch <b>Amazon Web Services</b> ein; die Verarbeitung kann außerhalb der EU stattfinden.</li>
                <li>Kostenloser DeepL-Tarif (nur mit deinem eigenen Schlüssel möglich, der Schlüssel von GhostNode wird dort nie benutzt; wird auf der Seite angezeigt): DeepL darf die Texte dauerhaft speichern, und personenbezogene Daten dürfen dort nicht eingegeben werden. Pro-Tarif: DeepL speichert laut eigenen Bedingungen nur vorübergehend, soweit technisch nötig (in Fehlerfällen bis zu 72 Stunden verschlüsselt).</li>
                <li>Bei uns: Zeichenzähler je Konto und Tag (40 Tage) und je Monat insgesamt für das zentrale DeepL ohne Personenbezug (13 Monate), ein Zähler der Anfragen je Minute (höchstens etwa einen Tag); Ergebnis verschlüsselt höchstens 7 Tage, abgelegt nur unter einer Prüfsumme der Anfrage (abschaltbar).</li>
                <li>Rechtsgrundlage: Art. 6 Abs. 1 lit. b DSGVO (die von dir angeforderte Übersetzung), für die Zähler lit. f (Kostenschutz).</li>
            </ul>
        </section>

        <section class="ds-card sz-xl" id="ghostlive" data-no-i18n>
            <h2>GhostLive (Livestream, live.&lt;Domain&gt;)</h2>
            <ul>
                <li><b>Zuschauen</b> geht ohne Konto und ohne Cookies. Der Videodienst läuft auf unserem eigenen Server (Owncast); der Player lädt nichts von fremden Anbietern. Zum Ausliefern und Zählen der Zuschauer wird deine IP-Adresse kurzzeitig verarbeitet; der Webserver für live.&lt;Domain&gt; schreibt <b>kein Zugriffsprotokoll</b> (Art. 6 Abs. 1 lit. f DSGVO).</li>
                <li>Es gibt <b>keine Aufzeichnung</b>: Videostücke liegen nur für die laufende Sendung im Arbeitsspeicher des Servers und werden fortlaufend gelöscht.</li>
                <li><b>Senden:</b> Während einer Sendung sind dein Anzeigename und der Titel für alle sichtbar, Bild und Ton bestimmst du selbst. Gespeichert werden das letzte Sendefenster (Konto, Anzeigename, Titel, Zeiten) und im Protokoll der Webseite das Öffnen und Schließen. Der Stream-Schlüssel wird nicht gespeichert.</li>
                <li><b>Melden</b> geht ohne Konto: gespeichert werden Grund und dein Text, ohne IP-Adresse; gegen Massen-Meldungen führt ein kurzzeitiger Zähler eine Prüfsumme der IP-Adresse.</li>
                <li>Wer in VRChat oder einem anderen Programm die Adresse abspielt, verbindet sich direkt mit unserem Server.</li>
            </ul>
        </section>

        <section class="ds-card sz-xl" id="ghostlinks" data-no-i18n>
            <h2>GhostLinks (Kurzlinks und QR-Codes)</h2>
            <ul>
                <li>Der QR-Code-Generator läuft vollständig in deinem Browser. Inhalte, Bilder, Vorlagen und der Verlauf werden nicht an uns gesendet; Vorlagen und Verlauf liegen nur im Speicher deines Browsers und sind dort löschbar.</li>
                <li>Beim Aufruf eines Kurzlinks setzen wir <b>keine Cookies</b> und speichern <b>keine IP-Adresse</b> in der Datenbank. Gezählt wird nur je Tag und Geräteart. Die Kurz-Domain schreibt kein Zugriffsprotokoll; das Ziel erfährt nicht, von welcher Seite du kommst.</li>
                <li>Gegen Missbrauch: Ein kurzzeitiger Zähler mit einer Prüfsumme der IP-Adresse bremst Passwort-Versuche und Meldungen; massenhafte Aufrufe von einem Anschluss begrenzt der Server im Arbeitsspeicher (Art. 6 Abs. 1 lit. f DSGVO). Melden geht ohne Konto.</li>
                <li>GhostNode ruft Ziele nicht ab. Links, die nur nach einer Altersprüfung öffnen, leiten erst auf der GhostNode-Webseite weiter.</li>
            </ul>
        </section>

        <section class="ds-card sz-xl" id="upload" data-no-i18n>
            <h2>GhostDrop (up.&lt;Domain&gt;)</h2>
            <ul>
                <li>Hochladen geht nur mit Konto, nur Bilder (PNG, JPEG, WebP, GIF). Jedes Bild wird auf dem Server neu erzeugt – EXIF, GPS-Ort, Kommentare und andere Metadaten werden dabei entfernt (auch bei animierten GIFs).</li>
                <li>Dateien sind nur mit dem Link sichtbar (keine öffentliche Galerie) und werden von der eigenen Subdomain ausgeliefert, die keine Cookies der Webseite bekommt. Der Upload-Server schreibt <b>kein Zugriffsprotokoll</b>.</li>
                <li>Zur Missbrauchsabwehr (Art. 6 Abs. 1 lit. f DSGVO, Pflichten nach dem Digital Services Act) speichern wir zu jedem Upload die Konto-ID und die IP-Adresse <b>nur als Prüfsumme</b> (HMAC mit geheimem Server-Schlüssel, bei IPv6 für das ganze /64-Netz) für <b>30 Tage</b>. Im Protokoll der Webseite stehen Hochladen, Melden und Löschen ohne IP-Adresse.</li>
                <li><b>Melden</b> geht ohne Konto: gespeichert werden Grund, deine Angaben und die IP als Prüfsumme (30 Tage nach der Erledigung geleert, Meldung nach einem Jahr gelöscht).</li>
                <li>Löschen: jederzeit unter „Meine Uploads“, mit dem Lösch-Link oder automatisch mit dem Ablaufdatum bzw. der Kontolöschung. Danach antwortet die Adresse 90 Tage mit „410 – gelöscht“. Ausnahme: Von der Moderation gesperrte Dateien (451) kann nur die Moderation löschen; sie bleiben als Beweis nicht öffentlich in einer Quarantäne und werden 30 Tage nach Ablauf bzw. Kontolöschung gelöscht.</li>
                <li>Upload-Dateien sind <b>nicht</b> in der täglichen Server-Sicherung – gelöscht ist gelöscht.</li>
            </ul>
        </section>

        <section class="ds-card sz-xl" id="ausweis" data-no-i18n>
            <h2>18+ per Ausweis-Prüfung (alter18.php)</h2>
            <ul>
                <li><b>Freiwillig:</b> ein Rückfall-Weg für „Verified 18+“, wenn die Bestätigung über VRChat nicht klappt. Zur Ausweis-Prüfung gehört <b>immer ein kurzes Video</b> (Pflicht, siehe <a href="#ausweis-video">Video zur Ausweis-Prüfung</a>) – ohne Video wird keine Kopie angenommen; läuft der Auswerte-Dienst nicht, ist der Ausweis-Weg geschlossen (dann nur über VRChat). Andere Wege (VRChat, später die EU-Wallet) bleiben. Rechtsgrundlage ist deine Einwilligung (Art. 6 Abs. 1 lit. a DSGVO); die Kopie eines Personalausweises ist nur mit Einwilligung erlaubt, muss als Kopie erkennbar sein, und du darfst nicht benötigte Angaben schwärzen (§ 20 Abs. 2 PAuswG).</li>
                <li><b>Was:</b> nur die Vorderseite, so wie du sie in deinem Browser geschwärzt hast, mit dem Aufdruck „KOPIE – nur zur Altersprüfung GhostNode“. Das Original verlässt deinen Browser nicht. Der Server erzeugt das Bild neu (ohne Metadaten/Standort) und verschlüsselt es sofort (AES-256-GCM, eigener Schlüssel je Anfrage). Unverschlüsselt liegt es nur kurz als Zwischendatei beim Hochladen auf dem Server (Puffer des Webservers bzw. von PHP); diese wird sofort gelöscht – auf SSD-Speicher ist ein Überschreiben technisch nicht garantiert, darum bleibt die gespeicherte Kopie selbst nur verschlüsselt und ihr Schlüssel wird mit ihr gelöscht. Die Kopie ist <b>nicht</b> in den Server-Backups.</li>
                <li><b>Wer:</b> nur die prüfende Person – die Besitzerin der Webseite oder ein RootAdmin mit dem Recht „18+-Moderator“ und eigenem gültigem Verified 18+. Geschützt durch die Anmeldung mit zweitem Faktor (keine zusätzliche Abfrage je Aktion), jeder Abruf wird protokolliert. Keine anderen Admins, keine Bots, keine Schnittstelle, keine automatische Freigabe, keine Weitergabe an Dritte. Zusammen mit dem Pflicht-Video wertet unser eigener Server die Kopie zusätzlich automatisch aus (siehe unten) – nur als Hilfe; über „Verified 18+“ entscheidet immer ein Mensch. Anfragen, die noch unter der früheren Einwilligung („nur die Besitzerin“) gestellt wurden, öffnet weiterhin nur die Besitzerin.</li>
                <li><b>Wie lange:</b> gelöscht sofort nach der Entscheidung (bestätigt oder abgelehnt), spätestens nach <?php echo IDC_KEEP_DAYS; ?> Tagen ohne Entscheidung (du bekommst dann einen Hinweis im Postfach), sofort beim Zurückziehen oder bei Kontolöschung. Je Konto höchstens eine offene Anfrage und drei Anfragen in 24 Stunden.</li>
                <li><b>Was bleibt:</b> Ergebnis, Methode „Ausweis-Upload“, Datum, prüfende Person und Ablaufdatum der Freigabe (höchstens <?php echo NX_MANUAL_MAX_DAYS; ?> Tage, danach neu bestätigen); bei Ablehnung der Grund. Abgelehnte, abgelaufene und zurückgezogene Einträge werden nach <?php echo IDC_PURGE_DAYS; ?> Tagen ganz gelöscht, bestätigte <?php echo IDC_PURGE_DAYS; ?> Tage nach dem Ablauf der Freigabe. Diese Angaben sind im Datenexport (Mein Profil → Datenschutz) enthalten. Der Vorgang steht außerdem in den als 18+ gekennzeichneten Protokollen (Konto-Nummer, Anfrage-Nummer, wer geprüft und angesehen hat, Ergebnis, bei Ablehnung der Grund – nie Bild oder Ausweisdaten): Ereignis-Protokoll <?php echo (int)$keep; ?> Tage, Audit-Protokoll der Verwaltung derzeit ohne automatische Löschung.</li>
                <li><b>Ehrlicher Hinweis:</b> Die Sichtprüfung einer Ausweis-Kopie ist kein von der KJM bewertetes Altersverifikationssystem, sondern die persönliche Prüfung durch die Besitzerin bzw. einen RootAdmin.</li>
            </ul>
        </section>

        <section class="ds-card sz-xl" id="ausweis-video" data-no-i18n>
            <h2>Video zur Ausweis-Prüfung (Pflicht beim Ausweis-Weg, biometrisch)</h2>
            <ul>
                <li><b>Pflicht beim Ausweis-Weg, eigene Einwilligung:</b> Zur Ausweis-Prüfung nimmst du nach dem Ausweis-Bild ein kurzes Video (ca. 7 Sekunden) auf – <b>ohne Video wird keine Kopie angenommen</b> (der Server prüft das). Die Einwilligung dazu ist ein eigenes, ausdrückliches Häkchen, getrennt von der Einwilligung zur Ausweis-Kopie. Der Ausweis-Weg selbst bleibt freiwillig: Wer kein Video möchte, bestätigt über VRChat. Ist der Auswerte-Dienst auf unserem Server nicht eingerichtet oder abgeschaltet, ist der Ausweis-Weg geschlossen („Ausweis-Prüfung gerade nicht verfügbar – bitte später oder über VRChat“).</li>
                <li><b>Rechtsgrundlage:</b> Gesichtsbilder, die automatisch verglichen werden, sind <b>biometrische Daten</b> (Art. 4 Nr. 14 DSGVO) und damit besondere Kategorien (Art. 9 Abs. 1). Wir verarbeiten sie nur mit deiner <b>ausdrücklichen Einwilligung</b> (Art. 9 Abs. 2 lit. a DSGVO), die du mit einem eigenen Häkchen gibst. Du kannst sie jederzeit widerrufen: Anfrage zurückziehen – dann wird alles sofort gelöscht.</li>
                <li><b>Zweck:</b> der prüfenden Person die Altersprüfung zu erleichtern – sonst nichts. Kein Training, keine Profile, kein Abgleich mit anderen Personen oder Datenbanken, keine Werbung.</li>
                <li><b>Was:</b> Der Server gibt eine zufällige Aufgabe vor (drei aus: Kopf links, rechts, nach oben, nach unten – jeweils zu einem vom Server zufällig gewählten Zeitpunkt). Je Konto gibt es höchstens drei Aufgaben in 24 Stunden; wie oft eine neue Aufgabe geholt wurde, wird gezählt (nur Zeitpunkte, 24 Stunden lang) und der prüfenden Person bei der Anfrage angezeigt. Dein Browser nimmt etwa 7 Sekunden auf (ohne Ton) und schickt statt einer Videodatei 10–20 Einzelbilder (höchstens 640 Pixel) mit Zeitstempeln – nur zusammen mit der Ausweis-Kopie und nur mit Einwilligung. Im Browser wird nichts gespeichert; die Kamera geht nach der Aufnahme aus.</li>
                <li><b>Lokale Verarbeitung:</b> Ausgewertet wird ausschließlich auf unserem eigenen Server in Deutschland, von einem abgeschotteten Programm ohne Netzzugang, das nichts auf die Platte schreiben darf – <b>keine Cloud, keine US-Anbieter, keine Weitergabe</b>. Es prüft: ob sich der Kopf wie verlangt und zur vorgegebenen Zeit bewegt und in allen Bildern dieselbe Person zu sehen ist („Aufgabe erfüllt“ – nur ein Hinweis, kein Beweis für eine lebende Person; die Zeitstempel kommen von deinem Browser), wie ähnlich dein Gesicht dem Foto auf der Kopie ist, und es liest das Geburtsdatum (bevorzugt aus der maschinenlesbaren Zone mit Prüfziffern). Dafür nutzt es offene Modelle (YuNet, SFace) und die Texterkennung Tesseract.</li>
                <li><b>Ergebnis:</b> Gespeichert werden nur Zahlen und Ja/Nein-Werte, z. B. „Gesicht passt (92 %), Aufgabe erfüllt (Hinweis), Geburtsdatum ergibt 23 Jahre“ – <b>nicht</b> das Geburtsdatum selbst, keine Gesichtsmerkmale (Vektoren), kein erkannter Text. Es ist <b>nur eine Hilfe</b>: Ein Mensch prüft und entscheidet weiterhin selbst, nichts wird automatisch freigegeben oder abgelehnt (Art. 22 DSGVO).</li>
                <li><b>Ablage und Löschung:</b> Die Einzelbilder werden sofort verschlüsselt (AES-256-GCM, eigener Schlüssel je Anfrage), wie die Kopie nur von der prüfenden Person (Anmeldung mit zweitem Faktor) einsehbar (jeder Abruf protokolliert) und nicht in Backups. Einzelbilder, Schlüssel und Ergebnis werden <b>sofort nach der Entscheidung</b> gelöscht, sonst spätestens nach <?php echo IDC_KEEP_DAYS; ?> Tagen, beim Zurückziehen oder bei Kontolöschung. Das Ergebnis steht nur verschlüsselt in der Datenbank; sein Schlüssel liegt neben den Bildern und nie im Backup – Datenbank-Sicherungen (14 Tage aufbewahrt) enthalten das Ergebnis daher nur unlesbar. Übrig bleibt nur der Vermerk, dass die Video-Hilfe genutzt wurde. Im Datenexport steht, ob die Video-Hilfe genutzt wurde und ob noch Bilder gespeichert sind – <b>bewusst nicht</b> die Werte selbst (Ähnlichkeit, Aufgabe, Alter): sonst ließe sich die Prüfung durch wiederholtes Ausprobieren gezielt überlisten („Prüf-Orakel“). Die Werte dienen nur der prüfenden Person während der höchstens <?php echo IDC_KEEP_DAYS; ?> Tage und werden danach gelöscht. Wie bei der Kopie liegen die Bilder beim Hochladen kurz unverschlüsselt im Puffer des Webservers.</li>
                <li><b>Risiken und Grenzen:</b> Gesichtsabgleiche können sich irren (altes Passbild, Licht, Brille, Hautton) – deshalb entscheidet immer ein Mensch. Eine Kurzfassung der Datenschutz-Folgenabschätzung steht im Quelltext unter <code>docs/dsfa-videocheck.md</code>.</li>
            </ul>
        </section>

        <section class="ds-card sz-xl" id="alter-manuell" data-no-i18n>
            <h2>18+ per manueller Freigabe</h2>
            <ul>
                <li><b>Wann:</b> wenn jemand, dessen Volljährigkeit persönlich sicher bekannt ist, nicht über VRChat bestätigen kann, oder wenn die VRChat-Prüfung gerade nicht geht.</li>
                <li><b>Wer:</b> nur die Besitzerin und RootAdmins (RootAdmins nur mit eigenem gültigem Verified 18+ und nie für das eigene Konto) – keine anderen Admins, keine Bots, keine Schnittstelle. Geschützt durch die Anmeldung mit zweitem Faktor, ohne erneute Abfrage.</li>
                <li><b>Was:</b> eine kurze Notiz, wie das Alter geprüft wurde (keine Ausweisdaten), Ablaufdatum, wer vergeben hat, Zeitpunkt. Die Freigabe gilt höchstens <b><?php echo NX_MANUAL_MAX_DAYS; ?> Tage</b>.</li>
                <li><b>Wie lange:</b> Die Freigabe endet mit dem Ablaufdatum oder dem Entzug. Die Notiz bleibt gespeichert, bis eine neue Freigabe sie ersetzt oder sie gelöscht wird (Kontakt oben). Der Vorgang steht mit der Notiz außerdem in den als 18+ gekennzeichneten Protokollen: Ereignis-Protokoll <?php echo (int)$keep; ?> Tage, Audit-Protokoll der Verwaltung derzeit ohne automatische Löschung.</li>
                <li><b>Rechtsgrundlage:</b> berechtigtes Interesse und gesetzliche Pflicht zum Jugendschutz (Art. 6 Abs. 1 lit. c und f DSGVO).</li>
            </ul>
        </section>

        <section class="ds-card sz-xl" id="webseite">
            <h2>Webseite ghostnode-labs.dev</h2>
            <div data-no-i18n><?php echo $table($WEB); ?></div>
        </section>

        <?php if ($gchShow): // nur, wenn eingeschaltet oder noch Chat-Daten gespeichert sind; Fristen aus dem Code ?>
        <section class="ds-card sz-xl" id="browser-chat" data-no-i18n>
            <h2>Verschlüsselter Chat im Browser<?php echo gcc_host() !== '' ? ' (' . e(gcc_host()) . ')' : ''; ?></h2>
            <?php if (setting('gchat_enabled', '0') !== '1'): ?><p>Der Dienst ist gerade abgeschaltet; hier steht, was noch gespeichert ist.</p><?php endif; ?>
            <ul>
                <li><b>Freiwillig:</b> Einzelchats, 🔒-verschlüsselte Räume und verschlüsselte Alben im Browser auf einer eigenen Adresse unseres Servers, nur mit verbundenem VRChat-Konto. Rechtsgrundlage: Art. 6 Abs. 1 lit. b DSGVO (Dienst, den du nutzen möchtest), Protokolle nach lit. f.</li>
                <li><b>Verschlüsselung:</b> Nachrichten werden in deinem Browser verschlüsselt und liegen auf dem Server nur unlesbar. Im Browser kommt das Programm bei jedem Öffnen von unserem Server – du vertraust darauf, dass wir es nicht verändern. In der App ist es fest installiert. Wer wem wann schreibt und wie viel, sieht der Server technisch immer.</li>
                <li><b>Was der Server speichert:</b> je Browser ein Gerät mit öffentlichen Schlüsseln und Zeitpunkten; verschlüsselte Nachrichten bis zur Zustellung, höchstens 30 Tage; verschlüsselte Anhänge höchstens 30 Tage; Vermerke über entfernte Geräte <?php echo (int)(CH_GONE_KEEP / 86400); ?> Tage; eine Kopplung mit der App (nur versiegelte Nachrichten) höchstens <?php echo (int)(GCC_PAIR_TTL / 60); ?> Minuten.</li>
                <li><b>Namen:</b> Damit du siehst, mit wem du schreibst, zeigt der Chat dir deinen eigenen gespeicherten VRChat-Anzeigenamen und den von Personen, deren Chat-Geräte du abfragst („laut VRChat“). Es ist der Name, den der Server schon hat; es gibt keine Namenssuche und keine neue Anfrage an VRChat. Das gilt auch für Personen, die dich blockiert haben – sonst würde ein fehlender Name die Blockierung verraten. Der Browser merkt sich den letzten Namen verschlüsselt. Selbst vergebene Namen bleiben bei dir.</li>
                <li><b>Melden (freiwillig):</b> Du kannst in einem Einzelchat einzelne Nachrichten auswählen (höchstens <?php echo (int)ER_DM_MSGS; ?>, nur Text) und mit Grund und kurzem Text melden. Genau diese Nachrichten gehen <b>unverschlüsselt</b> an das Team der Webseite (18+-Moderation), nie der ganze Verlauf und keine Schlüssel. Gespeichert: gemeldete und meldende Kennung, Grund, Text, die Nachrichten, Zeitpunkt, Stand und bei der Entscheidung der Vermerk. Sie gelten als „nicht bestätigt“, lösen nichts automatisch aus, und die gemeldete Person erfährt nichts davon. Die Nachrichten werden mit der Entscheidung gelöscht, spätestens nach <?php echo (int)ER_OPEN_DAYS; ?> Tagen; die erledigte Zeile <?php echo (int)ER_DONE_DAYS; ?> Tage danach. Wird ein Konto gelöscht, bleibt eine offene Meldung ohne dessen Kennung bis dahin erhalten. Im Datenexport stehen deine eigenen Meldungen. Meldungen über dich stehen nicht im Datenexport, um die meldende Person zu schützen. Rechtsgrundlage: Art. 6 Abs. 1 lit. c und f DSGVO (Meldeweg, Schutz anderer, Jugendschutz).</li>
                <li><b>Geräte:</b> höchstens <?php echo (int)CH_WEB_DEVICES; ?> Browser; ein Browser ohne Nutzung wird nach <?php echo (int)(CH_WEB_IDLE / 86400); ?> Tagen entfernt, ein als „geteilt“ gekennzeichneter nach <?php echo (int)(CH_SHARED_TTL / 3600); ?> Stunden.</li>
                <li><b>Sicherung (freiwillig):</b> nur ein mit deinem Sicherungs-Passwort verschlüsselter Block (höchstens <?php echo (int)GCC_BACKUP_COUNT; ?> Sicherungen). Passwort und Schlüssel kennt der Server nie. Sie läuft nicht von selbst ab: du kannst sie jederzeit löschen, sonst bleibt sie bis zur Löschung deines Kontos.</li>
                <li><b>Anmeldung auf dieser Adresse:</b> ein Einlass-Ticket (einmalig, höchstens <?php echo (int)GCT_TICKET_TTL; ?> Sekunden; gespeichert: Prüfsummen von Ticket und Browser-Bindung, Konto-Nummer, Kennung der Webseiten-Sitzung, Zeit der letzten Anmeldung, Ablauf, Merker zur Zwei-Faktor-Anmeldung) und eine Sitzung (gespeichert: Prüfsumme des Cookies, Konto-Nummer, Kennung der Webseiten-Sitzung, Passwortstand, Zeiten von Anmeldung, Beginn, letztem Abruf und letzter Tätigkeit, Merker zur Zwei-Faktor-Anmeldung). Die Sitzung gilt höchstens <?php echo (int)(GCT_MAX / 3600); ?> Stunden und endet nach <?php echo (int)(GCT_IDLE / 60); ?> Minuten ohne Abruf und mit dem Abmelden auf der Webseite. Cookies: <code>__Host-gn-gchat-bind</code> (<?php echo (int)(GCT_BIND_TTL / 60); ?> Minuten) und <code>__Host-gn-gchat</code> (bis <?php echo (int)(GCT_COOKIE_AGE / 86400); ?> Tage, damit nach dem Ende der Sitzung niemand ohne Klick neu angemeldet wird). Der Verlauf liegt verschlüsselt im Speicher deines Browsers (IndexedDB), nicht in Cookies.</li>
                <li><b>Protokolle:</b> Für diese Adresse führt der Webserver kein Zugriffsprotokoll. Ohne Inhalt und ohne Gegenüber festgehalten werden: Gerät an- und abgemeldet, Kopplung, Sicherung angelegt, abgerufen, gelöscht; dazu im Protokoll der Webseite Ein- und Ausschalten des Dienstes und ein verweigerter Einlass (Konto, IP-Adresse, Grund) (Protokoll-Fristen siehe <a href="#sicherung">Protokolle</a>).</li>
                <li><b>Auskunft und Löschung:</b> Geräte, Sicherungen (verschlüsselt), Vermerke, Kopplungen und Anhänge stehen im Datenexport (Mein Profil → Datenschutz); mit dem Konto werden sie gelöscht.</li>
                <li><b>Blockierliste:</b> wen du im Chat blockiert hast (deine und die blockierte Kennung, Zeitpunkt), bis du die Blockierung aufhebst oder dein Konto gelöscht wird.</li>
                <li><b>Server-Sicherungen:</b> Gelöschte Chat-Daten sind in den Server-Sicherungen noch bis zu 14 Tage enthalten (siehe <a href="#sicherung">Sicherungen</a>).</li>
                <li><b>Selbst löschen:</b> Browser-Geräte und Sicherungen kannst du jederzeit unter <a href="me.php?tab=privacy">Mein Bereich → Datenschutz</a> löschen, auch wenn der Dienst abgeschaltet ist.</li>
            </ul>
        </section>
        <?php endif; ?>

        <section class="ds-card sz-xl" id="vrc-nexus">
            <h2>VRC Nexus (Windows, Android, Wear OS)</h2>
            <div data-no-i18n><?php echo $table($NEXUS); ?>
            <p class="ds-muted" style="margin-top:10px">Übergangsweise können die Apps frühere Adressen des Projekts (privat.sylvanclub.eu, hr.sylvanclub.eu) als Rückfall ansprechen, falls ghostnode-labs.dev nicht erreichbar ist. Eigene Server-Adressen lassen sich in den Einstellungen eintragen.</p></div>
        </section>

        <section class="ds-card sz-xl" id="dienste">
            <h2>Weitere GhostNode-Dienste</h2>
            <div data-no-i18n><?php echo $table($DIENSTE, ['Dienst', 'Welche Daten', 'Wofür', 'Wer sie bekommt', 'Rechtsgrundlage', 'Speicherdauer']); ?>
            <p class="ds-muted" style="margin-top:10px">Ein Dienst verarbeitet nur dann Daten über dich, wenn er eingerichtet ist und du ihn nutzt bzw. jemand dir darüber schreibt.</p></div>
        </section>

        <section class="ds-card sz-m" id="d2-nexus">
            <h2>D2 Nexus</h2>
            <div data-no-i18n><?php echo $table($D2); ?></div>
        </section>

        <section class="ds-card sz-m" id="discord-bot">
            <h2>GhostNode-Discord-Bot</h2>
            <div data-no-i18n><?php echo $table($BOT); ?></div>
        </section>

        <section class="ds-card sz-m" id="hosting" data-no-i18n>
            <h2>Hosting &amp; Standorte</h2>
            <ul>
                <li><b>Server (Node 1):</b> Webseite, Datenbank, Mastodon, GhostPictures, Nextcloud, Dokumente und das Gameserver-Panel laufen auf eigenen Servern bei MC-HOST24 (Anbieter mit Sitz in Deutschland; mehr unter <a href="infrastruktur.php">Infrastruktur</a>).</li>
                <li><b>Gameserver-Knoten (Node 2):</b> Ein zweiter Server dient nur als Knoten für Gameserver (Pelican Wings). Dort können die Spielserver laufen, die du beantragt hast (mit ihren Server-Dateien); die Webseite und ihre Datenbank liegen nicht dort.</li>
                <li><b>Speicher:</b> Sicherungen, Zusatzspeicher und der Speicher von Nextcloud liegen auf einer Storage Box der Hetzner Online GmbH in Falkenstein (Sachsen).</li>
            </ul>
            <p class="ds-muted">Standort und Zertifizierungen des Rechenzentrums nennt MC-HOST24 nicht; wir machen dazu nur Angaben, die der Anbieter selbst veröffentlicht.</p>
        </section>

        <section class="ds-card sz-m" id="affiliate" data-no-i18n>
            <h2>Affiliate-Link &amp; Spenden-Links</h2>
            <p>Auf der Webseite stehen ein Spendenknopf („Tip Us“, Ko-fi), ein Link zur Spende für die Serverkosten bei MC-HOST24 und ein <b>Affiliate-Link</b> zu MC-HOST24 (Hoster). Es sind nur Links: Beim Laden unserer Seiten werden keine Skripte, Bilder oder Rahmen dieser Anbieter eingebunden, es fließen keine Daten dorthin.</p>
            <p>Erst wenn du einen Link anklickst, öffnet sich die Seite des Anbieters in einem neuen Tab. Dann erhält er wie bei jedem Aufruf deine IP-Adresse und Browser-Angaben. Bei einem Affiliate-Link kann der Anbieter ein Cookie oder eine Kennung setzen, damit er eine Bestellung uns zuordnen kann; dafür erhalten wir eine Provision, für dich ändert sich am Preis nichts. Was der Anbieter speichert, steht in dessen Datenschutzerklärung (MC-HOST24, Ko-fi, PayPal, Stripe).</p>
            <p>Spenden über Ko-fi laufen über PayPal oder Stripe (US-Anbieter, CLOUD Act). Spenden für die Serverkosten werden bei MC-HOST24 als Guthaben verbucht; wir können sie dir nicht zuordnen und erhalten keine Zahlungsdaten. Beides ist freiwillig und für keine Funktion nötig. Mehr dazu: <a href="infrastruktur.php">Unsere Infrastruktur</a>.</p>
        </section>

        <section class="ds-card sz-m" id="rechtsgrundlagen" data-no-i18n>
            <h2>Rechtsgrundlagen</h2>
            <ul>
                <li>Bereitstellung der Webseite, Server-Protokolle, Schutz vor Missbrauch: berechtigtes Interesse an einem sicheren Betrieb (Art. 6 Abs. 1 lit. f DSGVO).</li>
                <li>Konto, Anmeldung und von dir genutzte Funktionen: Nutzung des Dienstes (Art. 6 Abs. 1 lit. b DSGVO).</li>
                <li>Freiwillige Funktionen (z. B. Push, Cloud-Sicherung, Community, Anbieter mit eigenem Schlüssel): deine Einwilligung (Art. 6 Abs. 1 lit. a DSGVO), jederzeit widerrufbar durch Ausschalten bzw. Trennen.</li>
                <li>Video zur Ausweis-Prüfung (Pflicht beim freiwilligen Ausweis-Weg, biometrische Daten): deine ausdrückliche Einwilligung (Art. 9 Abs. 2 lit. a DSGVO), widerrufbar durch Zurückziehen der Anfrage – <a href="#ausweis-video">Einzelheiten</a>.</li>
            </ul>
            <h3>Empfänger außerhalb der EU</h3>
            <p>Einige Anbieter, die du über die Webseite oder die Apps nutzen kannst (z. B. VRChat, Bungie, Discord, GitHub, Twitch, OpenAI, Google, Meta/Instagram), haben ihren Sitz außerhalb der EU. Für diese Übertragungen gelten zusätzlich deren Datenschutzbestimmungen.</p>
        </section>

        <section class="ds-card sz-m" id="rechte" data-no-i18n>
            <h2>Deine Rechte</h2>
            <p>Du hast das Recht auf Auskunft (Art. 15 DSGVO), Berichtigung (Art. 16), Löschung (Art. 17), Einschränkung der Verarbeitung (Art. 18), Datenübertragbarkeit (Art. 20) und Widerspruch (Art. 21). Eine Einwilligung kannst du jederzeit für die Zukunft widerrufen (Art. 7 Abs. 3).</p>
            <ul>
                <li><b>Selbst erledigen:</b> unter <a href="me.php?tab=privacy">Mein Profil → Datenschutz</a> lädst du alle Kontodaten als Datei herunter, trennst Geräte und Apps und löschst dein Konto.</li>
                <li><b>Apps:</b> lokale Daten löschst du in der App bzw. durch Entfernen des Datenordners; das Nexus-Konto trennst du in den Einstellungen.</li>
                <li><b>Alles andere:</b> über den Kontakt oben.</li>
            </ul>
            <h3>Beschwerde</h3>
            <p>Du kannst dich bei einer Datenschutz-Aufsichtsbehörde beschweren (Art. 77 DSGVO), insbesondere in dem Mitgliedstaat deines Aufenthaltsorts.<?php if ($pv['privacy_authority'] !== ''): ?> Zuständig für den Verantwortlichen:</p><p><?php echo $nl($pv['privacy_authority']); ?><?php endif; ?></p>
        </section>

        <section class="ds-card sz-xl ds-en" id="english" lang="en" data-no-i18n>
            <h2>English summary</h2>
            <ul>
                <li><b>Scope:</b> the website ghostnode-labs.dev and the apps VRC Nexus (Windows, Android, Wear OS), D2 Nexus and the GhostNode Discord bot dashboard. The German text above is the full version.</li>
                <li><b>Local first:</b> the apps keep their data on your device. VRChat and Bungie are contacted directly; passwords are never stored, tokens are stored encrypted. GhostNode online features (Nexus account, community, chat, dashboard link, cloud backup) are opt-in.</li>
                <li><b>Encryption:</b> cloud backups and settings sync are encrypted on your device (AES-256-GCM, key derived from your backup password via scrypt); private chat is end-to-end encrypted. The server only stores ciphertext.</li>
                <li><b>Website:</b> one session cookie (30 days with “stay signed in”), localStorage only for theme/language/view preferences, no tracking, no ads, no third-party cookies. Web server logs (IP, time, URL, user agent) for operation and security; failed logins kept 24 h, sessions removed 31 days after last use. Audit log: IP addresses and browser identifiers are cleared after <?php echo LOG_IP_KEEP_DAYS; ?> days, entries are deleted after <?php echo (int)$keep; ?> days; the administration audit trail (no full IP addresses) is currently not deleted automatically.</li>
                <li><b>Optional video help for the ID check:</b> with your explicit consent (GDPR Art. 9(2)(a), biometric data) 10–20 still frames of a short clip (about 7 seconds) with three random head movements at server-chosen times are compared locally on our own server (no network access, no cloud) with the photo on your ID copy, and the date of birth is read. Only numbers are kept (e.g. “face matches 92 %, task done (hint), 23 years”) – never the date of birth or face templates; it is only a help, a person (the owner or a RootAdmin) decides. Frames and result are encrypted and deleted with the ID copy (after the decision, at the latest after 7 days).</li>
                <?php if ($gchShow): ?><li><b>Encrypted browser chat:</b> optional one-to-one chats, encrypted rooms and albums on a separate address of our server; messages and backups are stored encrypted only, it shows you the VRChat display name it already has for you and for people whose chat devices you request (also for people who have blocked you, so that a missing name does not reveal the block), the server sees who writes to whom and when; if you report a one-to-one chat, only the messages you select are sent unencrypted to the website team, together with your reason (deleted with the team's decision, at the latest after <?php echo defined('ER_OPEN_DAYS') ? (int)ER_OPEN_DAYS : 90; ?> days; reports about you are not part of your data export, in order to protect the person who reported), and you can delete browser devices and backups under My area → Privacy.</li>
                <?php endif; ?><li><b>Hosting &amp; services:</b> servers at MC-HOST24 (Germany), storage at Hetzner (Falkenstein); a second server (“Node 2”) only runs game servers. GhostPictures (Pixelfed) and a separate 18+ service run on our own server (18+ service: Verified 18+ and two-factor required, data kept apart, backups encrypted). GhostGames keeps your watch list, map progress, votes and suggestions while your account exists. GhostMovie (films, series, anime) keeps, with an account only, your watch list, episode progress, language/region settings and a hash of your private calendar links; search terms are not stored; film and series data and images come from TMDB and are fetched by our server only – your IP address and account data never go to TMDB; cached TMDB data is deleted after 150 days; trailer links open YouTube (US provider, CLOUD Act) only after your click. Game-server and storage requests keep your short reason and the decision until the account is deleted. An <a href="impressum.php">imprint</a> (German) covers the site, services and our profiles on other platforms.</li>
                <li><b>Manual 18+ approval:</b> only the owner and RootAdmins (login with two-factor), valid for at most <?php echo NX_MANUAL_MAX_DAYS; ?> days.</li>
                <li><b>Further services</b> (only where set up and used): GhostChat (Matrix, optional bridges to Discord and Telegram), GhostMail, GhostPad, GhostVoice, GhostServers, GhostCloud, media storage on the operator’s own Storage Box (operator account only), GhostVPN (administration only), social bot (Instagram/Meta is a US provider, CLOUD Act), Telegram bot, voluntary LGBTQIA+ profile fields (GDPR Art. 9, consent), seller right from a VRChat badge, mailbox and feedback. Details in the German table above.</li>
                <li><b>Voice rooms (GhostVoice):</b> presence is the current state only (no history, valid for at most 90 seconds); your name is shown in “who is there” only if you choose so (default: nobody). Voice moderation commands are kept for 90 days; voice locks store reason and duration, are deleted when lifted or 90 days after they expire, and an active lock survives account deletion while it applies. The voice server keeps account numbers and permission groups of running sessions (no names) only while connected.</li>
                <li><b>Backups:</b> daily server backup, kept for 14 days. App cloud backups: the last N copies (default 5, max 20).</li>
                <li><b>GhostSearch:</b> the public search page checks your query only against a fixed child-protection block list (not stored, logged or counted) and then redirects your browser to the engine you pick, which receives the query and your IP address. A separate own search exists for individually enabled accounts only: our server queries the sources and stores no search terms or history.</li>
                <li><b>GhostTranslate:</b> only text you submit is translated, either on our own server (LibreTranslate) or by DeepL SE (Germany, which also uses Amazon Web Services); no history, the encrypted result is cached for at most 7 days. With your own key, DeepL sees that the request belongs to your DeepL account. On DeepL’s free tier (only possible with your own key) DeepL may store texts permanently and no personal data may be entered.</li>
                <li><b>Third parties</b> you may use through the apps: VRChat, Bungie, Discord, Telegram (optional sign-in: Telegram ID, name and username are stored, the profile photo is not), GitHub (updates), HypeRate (via our relay), Pulsoid, DeepL/Google/OpenAI/ElevenLabs/Azure (with your own key), Twitch, YouTube, Open-Meteo, Patreon/Ko-fi (supporter names only).</li>
                <li><b>Your rights</b> (GDPR Art. 15–21): access, rectification, erasure, restriction, portability, objection, and withdrawal of consent. Export and delete your account under “Mein Profil → Datenschutz”. You may lodge a complaint with a supervisory authority (Art. 77).</li>
            </ul>
            <p class="ds-muted">This page describes the software's behaviour as implemented; it is not legal advice and does not claim any certification.</p>
        </section>
<?php $ownCards('bottom'); ?>
    </div>
</main>
<?php echo site_i18n_tags(); ?>
</body>
</html>
