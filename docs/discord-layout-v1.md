# GhostNode Discord-Layout – Format v1 (gemeinsame Vorgabe für Bot und Webseite)

Datei: JSON, UTF-8, höchstens 256 KB. Unbekannte Felder → ablehnen (nicht still ignorieren).

```json
{
  "format": "ghostnode-discord-layout",
  "version": 1,
  "name": "GhostNode Standard",            // 1–60 Zeichen
  "description": "…",                       // 0–300 Zeichen
  "author": "…",                            // 0–60 Zeichen (Anzeigename, keine E-Mail)
  "adult": false,                           // true, sobald irgendein Kanal "nsfw": true hat (Pflicht, muss stimmen)
  "roles": [                                // optional, höchstens 50
    { "key": "mod", "name": "Moderator", "color": "#3ad8ff", "hoist": true, "mentionable": false,
      "permissions": ["ManageMessages", "MuteMembers"] }
  ],
  "categories": [                           // höchstens 50, Reihenfolge = Position
    { "name": "📢 Info",
      "aliases": ["Info", "Nexus Development"],            // optional: bisherige Namen → wird umbenannt statt neu angelegt
      "overwrites": [ { "role": "@everyone", "allow": ["ViewChannel"], "deny": ["SendMessages"] } ],
      "channels": [
        { "name": "📜・regeln", "type": "text", "aliases": ["regeln", "rules"],
          "topic": "…", "slowmode": 0, "nsfw": false, "sync": true, "overwrites": [] }
      ] }
  ],
  "channels": [ ]                           // Kanäle ohne Kategorie (gleiches Format), höchstens 50
}
```

- Kanal-`type`: `text` | `voice` | `announcement` | `forum` | `stage`. Gesamt höchstens 500 Kanäle. Name 1–100 Zeichen (Discord-Regeln), `topic` ≤ 1024, `slowmode` 0–21600, Sprachkanäle: `user_limit` 0–99, `bitrate` optional.
- `sync: true` = Rechte von der Kategorie übernehmen (dann keine eigenen `overwrites`).
- `overwrites[].role`: `"@everyone"`, ein `key` aus `roles`, oder ein Rollenname. Nie Benutzer-IDs (Layouts sind teilbar).
- Rechte: Namen wie in der Discord-API-Doku (PermissionFlags, z. B. `ViewChannel`, `SendMessages`, `Connect`, `Speak`, `ManageMessages` …), Whitelist im Code. Unbekannter Name → ablehnen.
- **Gefährliche Rechte** (Administrator, ManageGuild, ManageRoles, ManageChannels, ManageWebhooks, BanMembers, KickMembers, ModerateMembers, MentionEveryone, ManageGuildExpressions, ManageEvents, ViewAuditLog, ManageThreads, MuteMembers, DeafenMembers, MoveMembers): in `roles[].permissions` und in `allow` erlaubt, aber beim Anwenden **nur** durch den Server-Inhaber und nur nach ausdrücklicher Bestätigung; der Marktplatz kennzeichnet solche Layouts.
- `nsfw: true` / `adult: true`: nur, wenn der 18+-Bereich des Servers über das bestehende Gate (`adult.js`) freigeschaltet ist; sonst wird das Layout abgelehnt (nicht „ohne 18+ angelegt“). Der Marktplatz zeigt 18+-Layouts nur Verified-18+-Konten (bestehende Regeln der Webseite).
- Keine Geheimnisse, Webhook-URLs, Einladungen, Benutzer-IDs, Server-IDs im Layout.
