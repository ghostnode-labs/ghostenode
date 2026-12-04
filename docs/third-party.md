# Drittanbieter-Daten und -Bibliotheken (Webseite)

Hier steht, was die Webseite von außen übernimmt: Quelle, Lizenz, Stand. Eigener Code wird selbst geschrieben; öffentliche Projekte dienen nur der Orientierung.

| Was | Wo | Quelle | Lizenz | Stand |
|---|---|---|---|---|
| Liste von Wegwerf-E-Mail-Domains | `inc/data/disposable-domains.txt` (Nutzung: `inc/modules/disposable.php`) | [disposable-email-domains/disposable-email-domains](https://github.com/disposable-email-domains/disposable-email-domains), Datei `disposable_email_blocklist.conf` | CC0 1.0 Universal (Public Domain Dedication) – frei nutzbar, keine Namensnennung nötig | 2026-12-04 |

## Pflege der Wegwerf-Domain-Liste
- Nur die Datei ersetzen (eine Domain pro Zeile, klein geschrieben, sortiert; Kopfzeilen mit `#` anpassen: Quelle, Datum, Lizenz).
- Eigene Ergänzungen und Ausnahmen gehören nicht in die Datei, sondern in die Zentrale (Benutzer & Rechte → Wegwerf-Mails); sie bleiben bei Updates erhalten.
- Die Liste wirkt nur bei Registrierung und beim Ändern der E-Mail-Adresse; bestehende Konten bleiben unberührt.
