# Entwurf für die Zusammenarbeit mit KI-Werkzeugen

Von der Besitzerin freigegeben am 20.12.2026 (Rollen und KI-Ausnahme stehen auch in CLAUDE.md).

## Wer übernimmt was?

| Werkzeug | Aufgabe | Übergabe |
| --- | --- | --- |
| Claude | Leitet die Arbeit, prüft Änderungen und verantwortet Sicherheitsentscheidungen. | Prüft den konkreten Stand samt Tests und entscheidet, ob er auf `main` darf. |
| Codex | Übernimmt bei ausgeschöpftem Claude-Kontingent die Vertretung für Routineaufgaben und jugendfreie Inhalte. | Bereitet einen eigenen Zweig vor und dokumentiert offene Fragen für Claude. |
| Grok | Entwirft nach der Vorlage der Besitzerin Texte für Erwachsene. | Gibt die Entwürfe der Besitzerin zur inhaltlichen Prüfung zurück. |
| Gemini | Recherchiert, gibt eine Zweitmeinung und prüft Übersetzungen sowie Screenshots aus der Testumgebung. | Nennt Quellen, markiert Unsicherheiten und beschreibt Abweichungen mit Fundstelle. |

## Welche Daten dürfen wir verwenden?

Für alle vier Werkzeuge gelten dieselben Grenzen. Wir verwenden ausschließlich erfundene Testdaten und Attrappen. Nutzerdaten, Zugangsdaten, Schlüssel und andere Geheimnisse bleiben aus Eingaben, Dateien, Protokollen und Screenshots heraus. Wir verwenden nie echte Konten für Tests.

Für die interne Teamarbeit sind KI-Werkzeuge von der CLOUD-Act-Regel ausgenommen. Die Datenschutzgrenzen gelten weiterhin. Die Ausnahme ändert nichts an den Vorgaben für die Dienste, die unsere Mitglieder nutzen.

## Wie kommt eine Änderung auf die Webseite?

1. Aufgabenbereich und erwartetes Ergebnis festhalten. Änderungen in einem eigenen Arbeitszweig vorbereiten.
2. Tests mit Attrappen ausführen. Für die Übergabe Zweig, Commit, geänderte Dateien, Testergebnisse und offene Punkte nennen.
3. Claude prüft den konkreten Commit vor der Übernahme. Auch bei ausgeschöpftem Kontingent bleibt der Zweig bis zur Prüfung liegen. Ohne Prüfung durch Claude gelangt nichts auf `main`.
