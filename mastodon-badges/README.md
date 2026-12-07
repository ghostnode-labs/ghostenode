# GhostNode – Abzeichen-Emojis für Mastodon

Eigene Zeichnung (GhostNode Labs, 2026-12-07), keine fremden Vorlagen. Bewusst eigene Form (Rosette mit 12 Zacken), nicht das Abzeichen von X.

| Kürzel | Farbe | Für | Rollen-Farbe (Administration → Rollen) |
|---|---|---|---|
| `:gn_admin:` | Rot ✔ | Admins | `#dc2626` |
| `:gn_moderator:` | Grün ✔ | Moderation | `#16a34a` |
| `:gn_creator:` | Blau ✔ | Welt-/Avatar-Creator | `#2563eb` |
| `:gn_vip:` | Gelb ★ | VIP / Supporter | `#eab308` |
| `:gn_bot:` | Grau 🤖 | Bot-Konten | `#64748b` |

## Hochladen
- Einzeln: Administration → Eigene Emojis → Emoji hochladen (PNG, 128 px), Kürzel wie oben, **„In der Auswahl sichtbar“ AUS** (sonst nutzt sie jeder).
- Alle auf einmal (auf dem Server):  
  `docker compose -p ghostnode-mastodon -f /opt/ghostnode/mastodon/docker-compose.yml run --rm -v /root/gn-badges-tootctl.tar.gz:/tmp/b.tar.gz:ro web bin/tootctl emoji import --unlisted /tmp/b.tar.gz`

Hinweis: Ein Emoji im Anzeigenamen kann jede Person tippen, die das Kürzel kennt – echte Bestätigung nur über Rollen-Abzeichen (Administration → Rollen).
