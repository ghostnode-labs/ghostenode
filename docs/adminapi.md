# GhostNode Admin API – contract v1 (phone + watch app)

Endpoint: `https://<site>/adminapi.php?v=1&a=<endpoint>` · Server code: `adminapi.php`, `inc/modules/admindev.php` ·
Tests: `tools/tests/adminapi_test.php` · Plan: admin repo `docs/plan-admin-app.md`.

- **HTTPS only** (plain HTTP → `403`). JSON in and out (`Content-Type: application/json; charset=utf-8`), UTF-8, no cookies, no session.
- `v=1` is required on every call (missing/other → `400`). Breaking changes get a new `v`.
- Times are Unix seconds (UTC). Texts are German (show them as they are).
- **No 18+ content ever leaves this API.** Log entries flagged 18+ come back as `"action": "🔞 ***"` with empty `actor`, `target`, `detail`
  and `"nsfw": true`; ban labels/reasons that mention 18+ come back as `"🔞 ***"`. The app must not try to resolve them.

## 1. Device keys and pairing

1. A **RootAdmin** issues a device in the website's control centre (Zentrale → Sicherheit & Protokolle → „📱 Admin-Geräte“, password + 2FA are
   asked again) or root runs `ghostnode admin-geraet neu @account [handy|uhr]` on the server. Only accounts with the right `admin.access`
   and 2FA (TOTP or passkey) can get devices. Devices for the owner's account are issued only by the owner herself (or root).
2. The website shows a **one-time code** (`XXXX-XXXX-XXXX`, alphabet `A–Z` without `I`/`O` plus `2–9`, case-insensitive, dashes/spaces ignored),
   valid **10 minutes**, usable **once**, and a QR code containing
   `gnadmin://pair?v=1&code=<12 chars>&site=<https://site>` (`site` may be missing – then ask the user for the site address).
3. The app creates an **ECDSA P-256** key pair in the Android Keystore (private key never leaves the device) and calls `pair`.

### `POST a=pair` (unsigned, rate limited: 10 attempts / 10 min / IP)

Request:
```json
{"code": "ABCD-EFGH-JK23", "pubkey": "<SPKI DER, standard Base64>", "device_name": "Pixel Watch 3", "kind": "watch"}
```
- `pubkey`: `X509EncodedKeySpec` bytes of the public key (`PublicKey.getEncoded()`), standard Base64 (no line breaks). Only P-256 is accepted.
- `kind`: `phone` | `watch` – must match what was issued (else `409`).
- `device_name`: used only if the issuer left the name empty (max 60 chars).

Response `200`:
```json
{"device_id": "gnd_0123456789abcdef01234567", "scopes": ["read","panic","confirm"], "expires": 1796000000,
 "kind": "watch", "name": "Pixel Watch 3", "account": "mia", "server_time": 1780000000}
```
Errors: `400` key invalid · `403` code invalid/expired/used · `409` wrong kind or key already registered · `429` too many attempts.
Store `device_id`; use `server_time` to detect clock drift.

## 2. Signed requests (every endpoint except `pair`)

Headers:

| Header | Value |
|---|---|
| `X-GN-Device` | `device_id` from pairing |
| `X-GN-Ts` | current Unix time (seconds); must be within **±120 s** of the server |
| `X-GN-Nonce` | 32 lowercase hex chars (16 random bytes), **new for every request**; a reused nonce → `401` |
| `X-GN-Sig` | standard Base64 of the **DER** ECDSA signature (`SHA256withECDSA`) over the text below |

Signed text (UTF-8, `\n` = LF, no trailing newline):
```
gn-admin-v1
<METHOD>                 GET or POST, upper case
<path_with_query>        exactly the request target as sent, e.g. /adminapi.php?v=1&a=logs&stream=audit&limit=20
<ts>                     same value as X-GN-Ts
<nonce>                  same value as X-GN-Nonce
<sha256hex(body)>        lowercase hex SHA-256 of the raw body bytes; GET/empty body = e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855
```
`path_with_query` is the path plus `?` and query string exactly as the HTTP request line carries it (no scheme, no host). If the site runs
in a sub-folder, the folder is part of the path. Sign the exact bytes you send as body (POST: the JSON object).

Any signature problem returns `401 {"error":"Nicht angemeldet oder Signatur ungültig."}` (same text for unknown/revoked/expired device, wrong key,
replay) – except clock skew, which says so (fix the clock / use `server_time`). After **20 failed checks / 10 min / IP** every call from that IP
gets `429` for the rest of the window. Per device: max 240 calls/min; per IP: 600 calls/min.

A device stops working at once (`401`) when it is revoked, expired, or when its person is banned, deactivated, deleted, expired or loses
`admin.access` – the server then revokes **all** devices of that person. Lifting a ban does **not** re-enable devices (issue new ones).

## 3. Rights: device scopes AND the person's website permission

Each call needs **all** listed scopes on the device **and** the person's current website permission (checked live on every call).
A device never gets more than its person.

| Scope | Meaning |
|---|---|
| `read` | view (overview, logs, bans, devices) – always set |
| `panic` | panic switch |
| `confirm` | simple confirmations: start a backup, revoke own devices |
| `manage` | maintenance mode, revoke other people's devices (RootAdmins) |
| `dangerous` | ban / temporary ban / unban / extend, firewall |
| `approve` | 🔐 approval requests: list, approve, deny (RootAdmins only; the key must also be registered by root on the server) |

Defaults: **watch** `read, panic, confirm, approve`; **phone** all scopes (effective rights = the person's permissions). A watch gets `dangerous`
only if the RootAdmin explicitly allowed it when issuing. The app should still ask for the watch PIN / device credential before dangerous
actions (app-side rule from the plan).

| Endpoint | Method | Scopes | Permission | Extra |
|---|---|---|---|---|
| `overview` | GET | read | `admin.access` | sections depend on permissions (see below) |
| `logs` | GET | read | `audit.view` | |
| `bans` | GET | read | `bans.manage` | |
| `devices` | GET | read | `admin.access` | own devices; `all=1` for RootAdmins |
| `panic` | POST | panic | `admin.access` | turning 18+ back **on** also needs `discord.manage` + Verified 18+ with NSFW right |
| `maintenance` | POST | manage | `system.manage` | |
| `ban`, `unban`, `ban_extend` | POST | manage, dangerous | `bans.manage` | owner, self and admins (unless by an admin) are protected |
| `backup_run` | POST | confirm | `system.manage` | RootAdmin only |
| `firewall_open`, `firewall_close` | POST | manage, dangerous | `system.manage` | RootAdmin only |
| `device_revoke` | POST | confirm | `admin.access` | own devices; others: RootAdmin + device scope `manage`; owner's devices only by the owner |
| `approvals` | GET | approve | `system.manage` | RootAdmin only – open approval requests |
| `approval_approve`, `approval_deny` | POST | approve | `system.manage` | RootAdmin only – see “Approval requests” below |

Every action is written to the event log and the append-only audit log with the suffix
`über Admin-App (Gerät „<name>“ #<n>)`; refused actions are logged as `Admin-App: Aktion abgelehnt`.

## 4. Read endpoints

### `GET a=overview`
```json
{"server_time": 1780000000, "panic": false, "maintenance": false, "superuser": true,
 "status": {"checked": 1779999900, "down": 0, "degraded": 1, "services": [{"id": "mastodon", "name": "Mastodon", "state": "up|degraded|down", "ms": 120}]},
 "open": [{"area": "feedback", "label": "neue Rückmeldungen", "count": 3}],
 "bans": {"active": 4, "appeals": 1, "manual_jobs": 0, "ending_24h": 2},
 "server": {"time": 1779999990, "age": 10, "host": "gn", "reboot_required": false,
            "cpu": {"cores": 4, "load": [2.0, 1.0, 0.5], "pct": 50.0},
            "ram": {"total": 8000000000, "used": 6000000000, "pct": 75.0},
            "disk": [{"mount": "/", "label": "System", "total": 1000, "used": 250, "pct": 25.0}],
            "net": {"rx": 100, "tx": 50, "rx_bps": 10, "tx_bps": 5},
            "services": [{"name": "nginx", "label": "nginx (Reverse Proxy)", "active": true}]},
 "backups": [{"target": "local", "name": "Server (/var/backups/ghostnode)", "enabled": true, "ok": true, "time": 1779990000, "size": 123},
             {"target": "cloud", "name": "box", "type": "SFTP (z. B. Hetzner Storage Box)", "enabled": true, "ok": true, "time": 1779990000, "ok_time": 1779990000, "stale": false}],
 "recent_audit": [ <log entry>, … ]}
```
- `open`: only areas the person may moderate. `bans`: only with `bans.manage`. `server`/`backups`: only with `system.manage`
  (`server` is `null` without the root agent, e.g. on web hosting). `net` is `null` until the agent reports it; `rx_bps`/`tx_bps` are `null` on
  the first sample. `cpu.pct` = 1-minute load ÷ cores (capped at 100). `recent_audit`: only with `audit.view`.

### `GET a=logs`
Query: `stream=event|audit` (default `event`), `since=<ts>` (only newer, for polling), `before_id=<id>` (paging back), `area=<key>`,
`level=info|warn|error` (**minimum** level), `limit=1..100` (default 50). Newest first.
```json
{"stream": "audit", "entries": [{"id": 812, "ts": 1780000000, "area": "bann", "level": "warn", "result": "ok", "nsfw": false,
  "action": "Bann gesetzt (dauerhaft)", "actor": "mia", "target": "Bann #12 (x)", "detail": "…"}], "areas": {"bann": "Bann & Sperren", …}}
```
Areas: `bann anmeldung rechte benutzer einstellung mastodon mail panel firewall backup profilbilder social nexus discord inhalte nsfw system`.
Secrets, full IPs and e-mail addresses are already masked server-side.

### `GET a=bans`
Query: `state=active|lifted|expired|appeals|all` (default `active`), `q=<text>`, `limit=1..200`.
```json
{"state": "active", "bans": [{"id": 12, "label": "x", "kind": "perm|temp", "category": "spam", "category_name": "Spam", "reason": "…",
  "start": 1780000000, "end": 0, "state": "active", "appeal_state": "", "created_by": "mia",
  "links": [{"kind": "user|alt|discord|vrc", "label": "@name | id"}]}],
 "presets": {"1h": "1 Stunde", "24h": "24 Stunden", "3d": "3 Tage", "7d": "7 Tage", "30d": "30 Tage"}, "categories": {"spam": "Spam", …}}
```
Internal notes/evidence are never returned.

### `GET a=devices` (`all=1` for RootAdmins)
```json
{"devices": [{"id": "gnd_…", "name": "Pixel Watch", "kind": "watch", "owner": "mia", "scopes": ["read","panic","confirm"],
  "state": "aktiv|wartet|abgelaufen|gesperrt", "created": 1, "created_by": "sup", "paired": 2, "expires": 3, "last_used": 4,
  "revoked": 0, "revoke_reason": "", "key": "<first 16 hex of SHA-256(SPKI)>", "current": true}], "all": false, "scopes": {…}}
```

## 5. Action endpoints (POST, JSON body)

| Endpoint | Body | Response |
|---|---|---|
| `panic` | `{"on": true}` = panic (18+ off everywhere) · `{"on": false}` = allow 18+ again | `{"ok": true, "panic": true, "pushed": false, "message": "…"}` |
| `maintenance` | `{"on": true\|false}` (on = immediately; a planned start time is cleared) | `{"ok": true, "maintenance": true, "message": "…"}` |
| `ban` | `{"who": "name\|#id", "kind": "perm\|temp", "preset": "1h\|24h\|3d\|7d\|30d", "until": "YYYY-MM-DDTHH:MM", "category": "<key>", "reason": "≥5 chars, the person sees it", "note": "", "discord": "", "vrc": "usr_…", "alts": "name, #id", "label": ""}` | `{"ok": true, "ban_id": 12, "message": "…"}` |
| `unban` | `{"ban": 12, "why": "≥3 chars"}` | `{"ok": true, "message": "…"}` |
| `ban_extend` | `{"ban": 12, "preset": "7d"}` or `{"ban": 12, "until": "…"}` or `{"ban": 12, "make_perm": true}` | `{"ok": true, "message": "…"}` |
| `backup_run` | `{}` | `{"ok": true, "message": "Auftrag angenommen …"}` (root agent runs it within a minute) |
| `firewall_open` | `{"ports": "25565, 7777/udp", "proto": "tcp\|udp\|beide", "src": "" (all) or "203.0.113.0/24", "comment": "", "otp": "123456"}` | `{"ok": true, "message": "…"}` |
| `firewall_close` | `{"port": "25565", "proto": "tcp\|udp\|beide", "src": "-", "otp": "123456"}` | `{"ok": true, "message": "…"}` |
| `device_revoke` | `{"device": "gnd_…", "why": ""}` | `{"ok": true, "device": "gnd_…", "message": "…"}` |

- Ban rules are the website's (`inc/modules/bans.php`): zero-tolerance categories and ban evasion are always permanent; the owner can never be
  banned; admins only by admins.
- Firewall: SSH, 80, 443 and the site's own service ports are protected (`400`). `otp` = the 6-digit server code
  (`ghostnode agent-2fa`), only needed when the agent asks for it. If the owner enabled the extra confirmation (`server_stepup`),
  server orders are refused from the app (`400`, “bitte in der Zentrale”).
- Panic works with just the `panic` scope (also on a watch). Offline: queue it in the app and send it as soon as there is a network.

### 🔐 Approval requests (`approvals`, `approval_approve`, `approval_deny`)

`GET a=approvals` →
```json
{"approvals": [{"id": "<16 hex request id>", "job_id": "<16 hex>", "action": "restart:nginx", "arg": "", "label": "↻ Neu starten: nginx (Reverse Proxy)",
  "requester": "mia", "self": false, "created": 1780000000, "expires": 1780000600, "age": 42, "status": "offen", "decided_by": "", "agent_state": ""}],
 "approvers": {"state": "an|aus|fehler", "count": 1}, "device_registered": true, "key": "<SHA-256 of this device's SPKI, hex>",
 "sig_prefix": "gn-approve-v1", "server_time": 1780000042}
```
`self = true`: a RootAdmin confirms their own RootAdmin-only order. `overview` additionally returns `approvals_open` (count) for RootAdmins.

`POST a=approval_approve` `{"id": "<request id>", "sig": "<Base64 DER ECDSA signature>"}` – the device signs (SHA256withECDSA, Keystore key)
```
gn-approve-v1\n<id>\n<job_id>\n<action>\n<arg>\n<requester>\n<expires>
```
built from the **displayed** fields (UTF-8, `\n` = LF, `expires` as decimal). The website verifies it, then queues the server order with the
approval; the **root agent verifies it again** against its own root-held key list (`ghostnode freigabe geraet add <fingerprint>`), once only,
until `expires` (+120 s). `POST a=approval_deny` `{"id": "…"}`. Responses: `{"ok": true, "status": "freigegeben|abgelehnt", "message": "…"}`;
`400` bad signature, `403` device not registered on the server (message contains the root command), `404` unknown, `409` already decided/expired.
Apps should show the fingerprint (SHA-256 of SPKI, groups of 4) so root can compare it.

## 6. Errors

Always `{"error": "<German text for the user>"}` – never stack traces or internals.

| Code | When |
|---|---|
| 400 | bad input, rule violation (text says why), `v` missing |
| 401 | not paired / revoked / expired / bad signature / replay / clock skew |
| 403 | HTTPS missing, device scope missing, permission missing, not a RootAdmin, owner protection, pairing code invalid |
| 404 | unknown endpoint / device |
| 405 | wrong method (`Allow` header set) |
| 409 | pairing: wrong kind or key already registered |
| 413 | body > 64 KiB |
| 429 | rate limit |
| 500 | server error (retry later) |

## 7. Server side (for operators)

- Website: Zentrale → Sicherheit & Protokolle → „📱 Admin-Geräte“ (own devices for every admin; issue + all devices for RootAdmins).
- Server: `ghostnode admin-geraet neu [@account] [handy|uhr] [--name=…] [--tage=N] [--rechte=read,panic,…] [--uhr-gefaehrlich]`,
  `ghostnode admin-geraet liste [@account]`, `ghostnode admin-geraet sperren gnd_…` (root only; QR code via `qrencode` if installed).
- Storage: only the public key (SPKI) and its SHA-256 fingerprint; pairing codes only as SHA-256; used nonces for 10 minutes.
