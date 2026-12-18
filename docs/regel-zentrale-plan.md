# Regel-Zentrale – Plan (Stand 2026-12-18, noch nicht gebaut)

Ziel (Besitzerin, 2026-12-18): Regeln für Webseite, GhostSocials (Mastodon), GhostPictures (Pixelfed),
GhostStrip (Darkroom), GhostChat (Matrix) und GhostBot (Discord) an **einer** Stelle in der Zentrale pflegen
und von dort an die Dienste verteilen. Wird zusammen mit #87 (18+-Regeln + 18++) gebaut.

## Geprüfte Schreibwege (Quelltext gelesen am 18.12.2026)

| Dienst | Speicher | Schreibweg | Lese-API | Quelle |
|---|---|---|---|---|
| Mastodon 4.7.10 | Tabelle `rules` (text ≤ 300 Zeichen, hint, priority, deleted_at = Soft-Delete) + `rule_translations` (Sprache, text, hint) | **keine Admin-REST-API** (nur Web-Admin `Admin::RulesController`) → Server-Agent per `rails runner` (Rule/RuleTranslation, ActiveRecord) | `GET /api/v1/instance/rules` (id, text, hint, translations) | mastodon v4.7.10: `app/models/rule.rb`, `config/routes/admin.rb`, `config/routes/api.rb` |
| Pixelfed 0.15.2 (GhostPictures + GhostStrip) | `config_cache` Schlüssel `app.rules` = JSON-Liste von Strings (max. 30, je 5–1000 Zeichen) | keine öffentliche API; Server-Agent per Artisan: `ConfigCacheService::put('app.rules', …)`, danach Cache `api:v1:instance-data:rules` leeren | `GET /api/v1/instance` → `rules` (nur id + text, keine Übersetzungen) | pixelfed v0.15.2: `AdminSettingsController.php`, `ConfigCacheService.php`, `ApiV1Controller.php` |
| GhostChat (Synapse 1.167.1) | kein Regel-Konzept | Regel-Raum im Standard-Space (Nachricht + angeheftet, Raumthema mit Link); optional `user_consent` (Zustimmung beim ersten Login, HTML-Vorlage) und Server-Notice bei Änderungen (`POST /_synapse/admin/v1/send_server_notice`) | – | synapse v1.167.1: `synapse/config/consent.py`, `docs/admin_api/server_notices.md` |
| GhostBot (Discord) | – | Bot per siteapi (Website → Bot) postet/aktualisiert die Regel-Nachricht im Regel-Kanal | – | eigener Code |
| Webseite | eigene Tabelle | direkt | Regelseiten | eigener Code |

Unsicher (vor dem Bau prüfen): `rails runner`/Artisan-Weg im echten Container testen; Mastodon-Fork (#38)
auf eigene Änderungen an `rules` prüfen; Pixelfed-Admin-Middleware.

## Aufbau

- **Datenmodell (Webseite, Migration additiv, SQLite + MySQL):** `rules_sets` (dienst, bereich sfw|18|18pp,
  version, status entwurf|aktiv, geändert_von, zeit) und `rules_items` (set, position, text, hinweis, sprache).
  Allgemeiner Teil + Ergänzungen je Dienst; Ausgabe je Dienst = allgemein + Ergänzung.
- **Grenzen je Ziel beachten:** Mastodon ≤ 300 Zeichen je Regel (Rest in „hint“); Pixelfed ≤ 30 Regeln, 5–1000 Zeichen,
  keine Übersetzungen (DE, EN in Klammern oder nur DE – entscheiden). Die Karte zeigt Verstöße vor dem Verteilen.
- **18+ getrennt:** Bereiche `18` (GhostStrip, 🔞-Räume) und `18pp` nur durch die Besitzerin bearbeitbar
  (Passwort + 2FA wie bei Verified 18+), Texte über Grok-Textfelder (feste Schlüssel, „✎ Texte bearbeiten → JSON einfügen“,
  Grok-Prompt DE + EN), fester Schutzsatz per Code. 18+-Regeln gehen **nur** an GhostStrip und die 🔞-Räume, nie an
  GhostPictures/GhostSocials/Discord-Kanäle ohne Altersgrenze.
- **Verteilen:** Knopf „Regeln verteilen“ → Aufträge an den Server-Agent (`ghostnode mastodon regeln`,
  `ghostnode pixelfed regeln`, `ghostnode darkroom regeln`, `ghostnode matrix regeln`) + siteapi an den Bot.
  Jeder Auftrag meldet Erfolg/Fehler zurück; Stand je Dienst sichtbar („aktuell“ / „veraltet seit …“).
- **Versionen + Audit:** jede Änderung als neue Version, Vergleich und Zurücksetzen; Audit-Log.
  Optional Hinweis „Regeln geändert am …“ auf den Seiten / Server-Notice in GhostChat.
- **Rechte:** neues Recht `rules.manage` (SFW-Regeln); 18+-Bereiche nur Besitzerin.
- **Tests:** Attrappen für rails runner/Artisan/Synapse/siteapi, Grenzprüfungen, 18+-Trennung (nie an SFW-Ziele).

## Routing
Bau: Opus (Admin-Rechte, 18+-Trennung, Server-Agent). Grok-Prompt + Texte: Besitzerin. Prüfung: Opus.
Aufwand grob: 4–6 Arbeitstage.
