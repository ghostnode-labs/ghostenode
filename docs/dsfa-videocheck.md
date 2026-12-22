# Datenschutz-Folgenabschätzung (Kurzfassung): Video-Hilfe zur 18+-Prüfung

Stand 2026-12-11 (überarbeitet nach der Sicherheitsprüfung) · gilt für `inc/modules/videocheck.php`, `alter18.php`, `inc/admin/idcheck_tab.php`, `server/libexec/ghostnode-videocheck.py`,
`server/module/63-videocheck.sh`. Kurzfassung nach Art. 35 DSGVO – ersetzt keine Rechtsberatung. Verantwortlich: die Besitzerin von GhostNode.

## 1. Beschreibung
- **Zweck:** die persönliche Altersprüfung durch die Besitzerin oder einen RootAdmin (Ausweis-Kopie, Rückfall-Weg zu VRChat) schneller und sicherer machen. Das
  Ergebnis ist **nur eine Hilfe**; Verified 18+ vergibt weiter nur ein Mensch (Besitzerin oder RootAdmin) von Hand (2FA-Anmeldung, höchstens 183 Tage – Besitzerin 2026-12-19,
  Panik gilt, Protokoll). Keine automatische Entscheidung im Sinne von Art. 22 DSGVO.
- **Daten:** 10–20 JPEG-Einzelbilder des Gesichts (≤ 640 px, Zeitstempel), die vorhandene Ausweis-Kopie, daraus abgeleitet: Ähnlichkeitswert
  (Kosinus), Ampel, Flags zur Kopfbewegung („Aufgabe erfüllt“), Alter in Jahren, Quelle des Datums; Zeitpunkte geholter Aufgaben (24 h). **Nicht gespeichert:** Geburtsdatum, Gesichtsmerkmale
  (Vektoren), erkannter Text, Videodatei, Ton.
- **Betroffene:** angemeldete Konten mit verbundenem VRChat-Konto, die freiwillig die Ausweis-Prüfung wählen (seit 2026-12-13 immer mit Video).
- **Rechtsgrundlage:** ausdrückliche Einwilligung, Art. 9 Abs. 2 lit. a DSGVO (biometrische Daten zur Identifizierung/Verifikation),
  getrennt von der Einwilligung zur Kopie (Art. 6 Abs. 1 lit. a, § 20 PAuswG). Seit 2026-12-13 (Besitzerin) ist das Video beim Ausweis-Weg
  Pflicht (serverseitig in `idc_submit` erzwungen; ohne Auswerte-Dienst ist der Ausweis-Weg geschlossen). Die Einwilligung bleibt freiwillig
  im Sinne von Art. 7 Abs. 4: Der Ausweis-Weg ist selbst nur ein Rückfall-Weg – die gleichwertige Bestätigung über VRChat (ohne Ausweis,
  ohne Video) steht jederzeit offen, niemand muss biometrische Daten abgeben, um „Verified 18+“ zu bekommen.
- **Ablauf:** Server vergibt eine Zufallsaufgabe (3 aus 4 Bewegungen mit zufälligen Einsatzfenstern, 10 Minuten gültig, einmalig, an Sitzung
  + Konto gebunden, höchstens 3 je Konto in 24 h, dauerhaft gezählt; die Zahl steht in der Zentrale) → Browser nimmt ca. 7 s auf
  (getUserMedia, ohne Ton), Bilder nur im Arbeitsspeicher → Upload zusammen mit der Kopie → GD kodiert neu (ohne Metadaten)
  → sofort AES-256-GCM (Schlüssel je Anfrage, verschlüsselt mit dem Server-Schlüssel „idcheck“) → lokale Auswertung über einen Unix-Socket
  → Ergebnis (nur bekannte Felder, `vc_clean_result`), verschlüsselt mit einem eigenen Schlüssel, der nur als Datei neben den Bildern liegt
  (nie im Backup) → Besitzerin oder RootAdmin entscheidet → alles gelöscht. Bei Not-Aus wird nichts ausgewertet (Stand bleibt „wartet“).
- **Empfänger:** niemand. Verarbeitung nur auf dem eigenen Server (Deutschland), kein Cloud-Dienst, kein US-Anbieter.

## 2. Notwendigkeit und Verhältnismäßigkeit
- Datenminimierung: Einzelbilder statt Video, kleine Auflösung, kein Ton; Ergebnis ohne Datum/Merkmale; Angebot nur, wenn der Dienst läuft.
- Speicherbegrenzung: Löschung mit der Kopie – nach der Entscheidung sofort, sonst nach 7 Tagen, beim Zurückziehen, bei Kontolöschung;
  Reste ohne offene Anfrage räumt die Aufgabe „idcheck“ (alle 60 Minuten) weg. Nicht im Server-Backup (`data/idcheck` ausgeschlossen).
- Transparenz: Erklärung auf `alter18.php`, Abschnitt `datenschutz.php#ausweis-video`, Datenexport nennt die Nutzung. Die Werte selbst
  stehen bewusst nicht im Export (kein „Prüf-Orakel“ zum gezielten Überlisten) – Begründung im Datenschutztext.
- Betroffenenrechte: Widerruf = Anfrage zurückziehen (sofortige Löschung); Auskunft/Export über „Mein Profil → Datenschutz“.

## 3. Risiken und Maßnahmen
| Risiko | Bewertung | Maßnahmen |
|---|---|---|
| Unbefugter Zugriff auf Gesichtsbilder | hoch (Art. 9) | Verschlüsselung im Ruhezustand je Anfrage, Ansehen nur Besitzerin und RootAdmins (Anmeldung mit 2FA, RootAdmins nur mit eigenem gültigem Verified 18+) + Einmal-Link; Anfragen unter der früheren Einwilligung nur Besitzerin, no-store/CSP sandbox, Protokoll jedes Abrufs (18+-markiert, ohne Werte), keine API/Bot/Admin-App; Liste vor dem Step-up zeigt nur „🎥 ja/wartet“ |
| Ergebnis in Datenbank-Backups | mittel | Ergebnis nur verschlüsselt in der Datenbank; Schlüssel als Datei in `data/idcheck` (nie im Backup) → Backups (14 Tage) enthalten nur Chiffretext |
| Abfluss über den Auswerte-Dienst | mittel | eigener Benutzer, kein Netz (PrivateNetwork, IPAddressDeny, RestrictAddressFamilies=none ab systemd 249, sonst AF_UNIX), kein Zugriff auf /run/mysqld, /run/php, /etc/ghostnode, Webseite; nichts beschreibbar (ProtectSystem=strict, LimitFSIZE=0), nicht „dumpable“ (prctl) und keine Core-Dumps (auch nicht für Tesseract), MemoryMax/Zeitlimit, Socket nur für den Web-Benutzer (0660), Modelle per SHA-256 geprüft, Pakete mit Hash gepinnt; Selbsttest prüft Merkmale und Texterkennung |
| Fehlentscheidung durch falschen Abgleich (Bias, altes Passbild) | mittel | nur Hinweis mit Ampel + Klartext, die prüfende Person prüft selbst und bestätigt mit eigenem Häkchen; „Aufgabe erfüllt“ ausdrücklich nur Hinweis; Datum „unsicher“ statt raten; MRZ nie grün („Lesefehler unwahrscheinlich – Echtheit nicht geprüft“) |
| Täuschung (Foto/Video einer anderen Person) | mittel | Zufallsaufgabe (3 Bewegungen, zufällige Einsatzfenster), kurz gültig und einmalig, Neu-Würfeln auf 3 in 24 h begrenzt und für die prüfende Person sichtbar, Reihenfolge und Fenster geprüft, ein Gesicht in allen Bildern, dieselbe Person über die Bilder. Grenze: die Zeitstempel kommen vom Browser und sind fälschbar – die Fensterprüfung ist daher nur ein Hinweis. Restrisiko (z. B. Deepfake in Echtzeit, vorbereitete Bildserien) bleibt – deshalb keine automatische Freigabe |
| Zweckentfremdung (Profiling, Training) | gering | kein Speichern von Merkmalen, kein Abgleich mit anderen Personen, kein Training; Löschung nach Entscheidung |
| Klartext auf der Platte beim Hochladen | gering | wie bei der Kopie: nur kurz im Puffer von nginx/PHP; gespeicherte Daten nur verschlüsselt, Schlüssel wird mit gelöscht |
| Dienst fällt aus | gering | ohne Dienst kein Video-Angebot; vorhandene Anfragen bleiben von Hand prüfbar (Hinweis in der Zentrale) |

## 4. Schwellen (Programm `ghostnode-videocheck.py`)
- Gesicht erkannt: YuNet-Sicherheit ≥ 0,80.
- Abgleich (SFace, Kosinus): **grün ≥ 0,45**, **gelb 0,363–0,45** (0,363 = Schwelle der OpenCV-Dokumentation), **rot < 0,363**.
  Anzeige in Prozent = Kosinus / 0,60 (≥ 0,60 = 100 %).
- Kopfhaltung relativ zur Grundhaltung der ersten Sekunde: links/rechts ab 22 % des Augenabstands (Nase aus der Mitte), oben/unten ab 0,12
  (Lage der Nase zwischen Augen- und Mundlinie); eine Bewegung zählt ab 2 aufeinanderfolgenden Bildern; höchstens eine Extra-Bewegung.
- Einsatzfenster: je Bewegung 1,2 s, Beginn zufällig (erste ab 1,0–1,6 s, danach 0,4–0,9 s Abstand); die Bilder der Bewegung müssen zwischen
  0,3 s vor Fensterbeginn und 0,9 s nach Fensterende liegen (Reaktionszeit). Bilder alle 0,4 s, höchstens 20.
- Dieselbe Person über die Bilder: alle Kosinus-Werte zum besten Bild ≥ 0,363.
- Dauer der Aufnahme 3,5–9,5 s. Geburtsdatum: MRZ nur mit stimmenden Prüfziffern (ICAO 9303) – Anzeige neutral, nie grün (Prüfziffern
  schließen Lesefehler aus, nicht Fälschungen), sonst Datum neben „Geburtstag/Date of birth“, sonst frühestes Datum (nur Hinweis); mehrere
  beschriftete Daten oder unplausibles Alter → „unsicher“.

## 5. Ergebnis
Mit den Maßnahmen ist das Restrisiko vertretbar: freiwillig (Alternative VRChat ohne Video), lokal, kurzlebig, verschlüsselt, nur eine Hilfe für eine menschliche
Entscheidung. Überprüfen bei Änderungen an Modellen, Schwellen, Speicherdauer oder wenn ein externer Dienst hinzukäme (dann neu bewerten).
