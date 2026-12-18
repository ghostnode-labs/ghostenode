# Übergabe 18.12.2026 (gespeichert ca. 22:00, Befehl „Speichern und Stoppen“)

## Live auf main (Webseite, bis daf913f)
GhostChat-Admin + Fixes, Composer/Pelican, GhostID-Namen, Gast-Rolle/Zugang/chat.create, DMs max. 2 Personen, Bot-Gate,
GhostCloud-Hauptspeicher Storage Box, `ghostnode update <dienst>|dienste|server`, GhostBot-Seite, GhostProfile/Ghost18Profil,
18++ + antrag.php + Verified 18+ am Konto + Dienst-Konto, Regel-Zentrale (Mig. 16/17), **GhostVPN (Mig. 18)**,
CLAUDE.md: Helfer-Grenze ab 23 Uhr + Befehle (bereithalten/Speichern/Stopp/Weiter/Status). Bot 2.16.0 released.

## Fertig + geprüft, noch NICHT auf main (Reihenfolge!)
1. **work/ghostid-zugang** (Mig. 19, enthält community-e1): Opus-Prüfung durch (4 Befunde behoben, 145/145 beide DBs).
   Nächster Schritt: `git merge origin/main` (enthält jetzt VPN/Mig. 18) → volle Suite → main.
   Offen: nw_is_owner erkennt Besitzerin nur per VRChat-ID.
2. **work/edge-api** (keine Migration): Opus-Prüfung durch (Dienst-Konto/2FA/Ablauf je Aufruf). main schon zusammengeführt (e356fd6), Suite war bei SQLite grün und wurde beim Speichern gestoppt → Suite neu → main.
3. **GhostMovie**: work/movie-p1a..p1d fertig; **work/movie-p1e** = Zusammenführung + P1e, beim Speichern als WIP gesichert (Sonnet gestoppt) → fortsetzen (Merge-Konflikte mv_migrate v2/v3/v4, site-movie.tsv, Cron), dann Suite → main.
4. **Codex (Besitzerin meldet fertig)**: node_discord `codex/regeln` (c31ddcf, /regeln), ghostenode `codex/anleitungen` (01c40dd, docs/hilfe/de, MySQL bei Codex nicht gelaufen), vrc_nexus `backup/codex-ghostid` (c5b0e6c, mit nächstem App-Release). Prüfen, selbst testen, mergen.

## Als Nächstes (ab 23 Uhr: 4 Opus / 4 Sonnet / Haiku frei)
- #115 VPN ersetzt 2FA im Admin (Ausnahmen: 2FA-Einstellungen, VPN-Wand senken; 🔞-Räume nach Not-Aus = nur Besitzerin + eigenes VPN ohne Abfrage). Worktree vpn2fa leer.
- #117 rules.get mit `dienst` (für /regeln).
- #114 GhostCommunity föderiert (Plan work/plan-community), Ghost18-Etappen (Plan work/plan-ghost18, Opus).
- AdminTools work/edge-widgets (Widgets + Runner-Installer) nach edge-api live: Not-Aus-Knopf aktivieren testen.
- Regeln-Befehle in Bot/D2/App liegen auf backup/regeln-befehle (mit nächstem Release mergen).

## Besitzerin
ghostnode update; GhostCloud-Umzug (sub6, --budget=10T); VPN einrichten + notfallcode; TMDB-Schlüssel `ghostnode movie zugang`;
18+-Regel-JSON in Zentrale einfügen (strip_inhalte-Vorschlag) + verteilen; Dienst-Konto am Bot setzen; Buffer neu verbinden.
