# Marketplace 2.0 – package formats and endpoints (website 9.3)

The website marketplace (`market.php`) shows plugins, widgets, themes, automations and OSC scenes in one place.
Plugins (`.nxp`) and themes keep their existing formats and endpoints unchanged. This page documents the two
data-only package types and the endpoints the apps use. Server code: `inc/modules/market2.php`.

## OSC scenes – `NXSCENE1` (format of VRC Nexus 9.3, `apps/vrc-nexus/backend/oscshare.js`)

One line of text, file extension `.nxscene`:

```
NXSCENE1.<payload base64url>.<Ed25519 signature base64url, empty = unsigned>
```

Payload (JSON, UTF-8), only these keys at every level:

```json
{ "format": "nexus-osc-scene", "v": 1, "kind": "scene", "name": "Ears up", "note": "optional",
  "created": 1764417600000, "adult": false,
  "params": [ { "n": "Ears/Up", "t": "bool" }, { "n": "Tail", "t": "float" } ],
  "steps":  [ [0, 0, true], [0, 1, 0.5] ],
  "signer": { "name": "Fox", "key": "<32-byte Ed25519 public key, standard base64>" } }
```

Rules (the website checks exactly like the app):

- text ≤ 256 KB; `v` = 1; `kind` = `scene` (all steps at 0 ms, each parameter once) or `motion`
- `name` 1–40, `note` ≤ 200 characters; no control, bidi or zero-width characters
- `created` = integer milliseconds (1.5e12 … 4e12); `adult` = boolean
- `params`: 1–128, names `[A-Za-z0-9_\-./ ]{1,64}`, no `__proto__` / `constructor` / `prototype` (also not as a path segment),
  no VRChat built-in parameters, no duplicates; `t` = `bool` | `int` | `float`
- `steps`: 1–2000 entries `[ms, paramIndex, value]`, ms integer 0 … 300000, sorted by time;
  bool = `true`/`false`, int = 0 … 255, float = −1 … 1; every declared parameter must be used
- `signer` optional; signature = Ed25519 over the bytes `"NXSCENE1\n" + payload`; a signature needs a signer and vice versa

Marketplace additions:

- **Only signed scenes** are accepted. The signer key is pinned to the uploading account on the first upload;
  later uploads must use the same key (an admin can reset it in Admin → 🧩 Marktplatz).
- **No 18+ scenes** for now: `adult: true` or 🔞 parameters (`OGB/`, `VFH/`, `SPS/`, `TPS/`, `DPS/`, `pcs/`, `Nsfw/`, `NX/Lust|Toy|Consent`) → HTTP 400.
- Same name from the same account = new revision of that scene.
- The text is stored and delivered **unchanged**; `sha256` in the catalogue is over that text.

## Automations – `nexus-automation` v1

```json
{ "format": "nexus-automation", "v": 1, "name": "Greeting", "description": "", "author": "",
  "rules": [ { "name": "Hi", "trigger": "player_join", "arg": "friends", "script": "chatbox Hello {spieler_name}!",
               "cooldown": 60, "window": "", "only_game": true } ] }
```

1–50 rules; `trigger` = a trigger of `backend/automation.js`; `script` = macro lines (`backend/macros.js`) with only
`chatbox, param, toggle, wait, input, cam, status, avatar, rotator, typing, speak, notify, preset` – **no `webhook`**;
no HTML/JavaScript; ≤ 4000 characters per script. The app export `{"app":"VRC Nexus","kind":"automation","rules":[…]}`
is accepted and converted. Packages are stored as canonical JSON (SHA-256 over the stored bytes). The app imports rules switched off.

## Endpoints

| Endpoint | What |
| --- | --- |
| `GET market.php?api=index` | signed plugin catalogue (unchanged) |
| `GET market.php?dl=<id>&v=<version>` | `.nxp` package (unchanged) |
| `GET themes.php?api=index` / `?api=got&id=` | theme catalogue / install counter (unchanged) |
| `GET market.php?api=scenes` | signed scene catalogue `{index, sig, key}` – `index` = `{format:1, kind:"scenes", generated, scenes:[{id, name, note, kind, category, tags, sender:{name,key,fp}, params, steps, dur, size, sha256, rev, updated, downloads, rating, votes, url}]}` |
| `GET market.php?scene=<id>` | scene text, unchanged (`text/plain`, `.nxscene`) |
| `GET market.php?api=packages[&kind=automation\|scene]` | signed catalogue of all packages |
| `GET market.php?api=pkg&kind=…&id=…` | package content (automation JSON / scene text) |
| `GET market.php?api=theme&id=…` | approved theme as JSON file |
| `POST client.php?a=scene_submit` (also `?act=`) | app upload with the device token (`Authorization: Bearer gnx_…`), body `{text, category, tags:[]}` → `{ok, id, status, sha256, url}` |

All catalogues are signed with the marketplace key (Ed25519, same key as the plugin catalogue).
Scene categories: `emote`, `motion`, `outfit`, `fx`, `tool`, `other`.

## Discord-Layouts („discord-layout“)

Aufbau eines Discord-Servers (Rollen, Kategorien, Kanäle, Rechte) als JSON-Paket für den Layout-Import des GhostNode-Bots.
Format: [discord-layout-v1.md](discord-layout-v1.md) (`ghostnode-discord-layout` v1, gemeinsame Vorgabe für Bot und Webseite). Code: `inc/modules/mklayout.php`.

- Einreichen wie andere Pakete (`pkg_check` / `pkg_submit`, Tageslimit, Prüfung durch `market.manage`); gespeichert wird die normalisierte Fassung (SHA-256).
- Abzeichen „⚠ Verwaltungsrechte“ bei gefährlichen Rechten (Rollenrechte und `allow`), „🔞“ bei `adult`, „✔ Offiziell“ (Prüfer-Markierung, Tabelle `mkt_start`, kind `official`).
- 🔞-Layouts: nur Konten mit Verified 18+ (`botsso_nsfw18`) und ohne Not-Aus (`botlink_nsfw_on`) sehen, laden und reichen sie ein; nie im signierten App-Katalog.
- Download: `market.php?api=pkg&kind=discord-layout&id=<Kurzname>&dl=1`.
- Bot-API (`botapi.php`, signiert wie die anderen Dienste, ohne Konto): `layouts.get {id, adult_ok}` → `{ok, layout, adult, dangerous, name, version}` oder `{ok:false, error:"adult"|"not_found"}`; `layouts.list {adult_ok, sort:"new"|"top", limit≤50}` → `{ok, items[]}`. Nur freigegebene Pakete; 🔞 nur mit `adult_ok: true` (und ohne Not-Aus).
