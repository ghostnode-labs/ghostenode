# Datenschutz-Folgenabschätzung (Kurzfassung): Video-Hilfe zur 18+-Prüfung

Stand 2026-12-11 · gilt für `inc/modules/videocheck.php`, `alter18.php`, `inc/admin/idcheck_tab.php`, `server/libexec/ghostnode-videocheck.py`,
`server/module/63-videocheck.sh`. Kurzfassung nach Art. 35 DSGVO – ersetzt keine Rechtsberatung. Verantwortlich: die Besitzerin von GhostNode.

## 1. Beschreibung
- **Zweck:** die persönliche Altersprüfung der Besitzerin (Ausweis-Kopie, Rückfall-Weg zu VRChat) schneller und sicherer machen. Das
  Ergebnis ist **nur eine Hilfe**; Verified 18+ vergibt weiter ausschließlich die Besitzerin von Hand (Passwort + 2FA, höchstens 90 Tage,
  Panik gilt, Protokoll). Keine automatische Entscheidung im Sinne von Art. 22 DSGVO.
- **Daten:** 10–15 JPEG-Einzelbilder des Gesichts (≤ 640 px, Zeitstempel), die vorhandene Ausweis-Kopie, daraus abgeleitet: Ähnlichkeitswert
  (Kosinus), Ampel, Flags zur Kopfbewegung, Alter in Jahren, Quelle des Datums. **Nicht gespeichert:** Geburtsdatum, Gesichtsmerkmale
  (Vektoren), erkannter Text, Videodatei, Ton.
- **Betroffene:** angemeldete Konten mit verbundenem VRChat-Konto, die freiwillig die Ausweis-Prüfung mit Video wählen.
- **Rechtsgrundlage:** ausdrückliche Einwilligung, Art. 9 Abs. 2 lit. a DSGVO (biometrische Daten zur Identifizierung/Verifikation),
  getrennt von der Einwilligung zur Kopie (Art. 6 Abs. 1 lit. a, § 20 PAuswG). Freiwillig: ohne Video gleicher Weg, nur von Hand.
- **Ablauf:** Server vergibt eine Zufallsaufgabe (2 aus 4 Bewegungen, 10 Minuten gültig, einmalig, an Sitzung + Konto gebunden) → Browser
  nimmt 5 s auf (getUserMedia, ohne Ton), Bilder nur im Arbeitsspeicher → Upload zusammen mit der Kopie → GD kodiert neu (ohne Metadaten)
  → sofort AES-256-GCM (Schlüssel je Anfrage, verschlüsselt mit dem Server-Schlüssel „idcheck“) → lokale Auswertung über einen Unix-Socket
  → Ergebnis (nur bekannte Felder, `vc_clean_result`) → Besitzerin entscheidet → alles gelöscht.
- **Empfänger:** niemand. Verarbeitung nur auf dem eigenen Server (Deutschland), kein Cloud-Dienst, kein US-Anbieter.

## 2. Notwendigkeit und Verhältnismäßigkeit
- Datenminimierung: Einzelbilder statt Video, kleine Auflösung, kein Ton; Ergebnis ohne Datum/Merkmale; Angebot nur, wenn der Dienst läuft.
- Speicherbegrenzung: Löschung mit der Kopie – nach der Entscheidung sofort, sonst nach 7 Tagen, beim Zurückziehen, bei Kontolöschung;
  Reste ohne offene Anfrage räumt die Aufgabe „idcheck“ (alle 60 Minuten) weg. Nicht im Server-Backup (`data/idcheck` ausgeschlossen).
- Transparenz: Erklärung auf `alter18.php`, Abschnitt `datenschutz.php#ausweis-video`, Datenexport nennt die Nutzung.
- Betroffenenrechte: Widerruf = Anfrage zurückziehen (sofortige Löschung); Auskunft/Export über „Mein Profil → Datenschutz“.

## 3. Risiken und Maßnahmen
| Risiko | Bewertung | Maßnahmen |
|---|---|---|
| Unbefugter Zugriff auf Gesichtsbilder | hoch (Art. 9) | Verschlüsselung im Ruhezustand je Anfrage, Ansehen nur Besitzerin + Step-up (Passwort + 2FA, 5 min) + Einmal-Link, no-store/CSP sandbox, Protokoll jedes Abrufs (18+-markiert), keine API/Bot/Admin-App |
| Abfluss über den Auswerte-Dienst | mittel | eigener Benutzer, kein Netz (PrivateNetwork, IPAddressDeny, nur AF_UNIX), nichts beschreibbar (ProtectSystem=strict, LimitFSIZE=0), keine Core-Dumps, MemoryMax/Zeitlimit, Socket nur für den Web-Benutzer (0660), Modelle per SHA-256 geprüft, Pakete mit Hash gepinnt |
| Fehlentscheidung durch falschen Abgleich (Bias, altes Passbild) | mittel | nur Hinweis mit Ampel + Klartext, Besitzerin prüft selbst und bestätigt mit eigenem Häkchen; „Lebendigkeit“ ausdrücklich nur Hinweis; Datum „unsicher“ statt raten |
| Täuschung (Foto/Video einer anderen Person) | mittel | Zufallsaufgabe kurz gültig und einmalig, Reihenfolge geprüft, ein Gesicht in allen Bildern, dieselbe Person über die Bilder; Restrisiko (z. B. Deepfake in Echtzeit) bleibt – deshalb keine automatische Freigabe |
| Zweckentfremdung (Profiling, Training) | gering | kein Speichern von Merkmalen, kein Abgleich mit anderen Personen, kein Training; Löschung nach Entscheidung |
| Klartext auf der Platte beim Hochladen | gering | wie bei der Kopie: nur kurz im Puffer von nginx/PHP; gespeicherte Daten nur verschlüsselt, Schlüssel wird mit gelöscht |
| Dienst fällt aus | gering | ohne Dienst kein Video-Angebot; vorhandene Anfragen bleiben von Hand prüfbar (Hinweis in der Zentrale) |

## 4. Schwellen (Programm `ghostnode-videocheck.py`)
- Gesicht erkannt: YuNet-Sicherheit ≥ 0,80.
- Abgleich (SFace, Kosinus): **grün ≥ 0,45**, **gelb 0,363–0,45** (0,363 = Schwelle der OpenCV-Dokumentation), **rot < 0,363**.
  Anzeige in Prozent = Kosinus / 0,60 (≥ 0,60 = 100 %).
- Kopfhaltung relativ zur Grundhaltung der ersten Sekunde: links/rechts ab 22 % des Augenabstands (Nase aus der Mitte), oben/unten ab 0,12
  (Lage der Nase zwischen Augen- und Mundlinie); eine Bewegung zählt ab 2 aufeinanderfolgenden Bildern; höchstens eine Extra-Bewegung.
- Dieselbe Person über die Bilder: alle Kosinus-Werte zum besten Bild ≥ 0,363.
- Dauer der Aufnahme 3,5–9 s. Geburtsdatum: MRZ nur mit stimmenden Prüfziffern (ICAO 9303), sonst Datum neben „Geburtstag/Date of birth“,
  sonst frühestes Datum (nur Hinweis); mehrere beschriftete Daten oder unplausibles Alter → „unsicher“.

## 5. Ergebnis
Mit den Maßnahmen ist das Restrisiko vertretbar: freiwillig, lokal, kurzlebig, verschlüsselt, nur eine Hilfe für eine menschliche
Entscheidung. Überprüfen bei Änderungen an Modellen, Schwellen, Speicherdauer oder wenn ein externer Dienst hinzukäme (dann neu bewerten).
