# GhostNode website – 18+ changelog

This file holds the details of the 18+ areas of the website and the root script. Public texts (README, changelog page, docs) only say "🔞 ***".
Minors are never involved: every 18+ path requires website "Verified 18+" (never a self-claim) and stops on the panic switch.

### Unreleased – 🔞 GhostStrip closed API (owner, 2026-12-13: "nur Bot und NSFW-Seite")

GhostStrip (the 18+ Pixelfed instance "Darkroom" on `darkroom.<domain>`) gets a **closed** read path for posts whose authors opted in. It is **not** part of the GhostSocial API (`server/socialapi`), the Web API (`api.php`), the Claude connector (`mcpconn`) or `botapi.php` – tests check that none of them reference it.

**Review fixes (2026-12-13)**
- Switching GhostStrip **on** and allowing the Discord **preview** lowers protection: with a registered approval device it now needs the owner's device approval (request `strip_an`, argument fixed `strip` or `vorschau`, signature-checked, owner-only, shown only to her in the admin app). Without a device: password + 2FA as before; broken device list → refused. Switching off is immediate and cancels open requests.
- Export filter also requires `local = 1`, processed media (`processed_at`, so no originals with EXIF/GPS), media owned by the post's profile, and excludes moderator-hidden/banned profiles; missing columns → nothing exported. Only accounts on the website's list are taken from the Darkroom answer.
- Opt-in is bound to account id **and** username (no inheritance after id reuse); opt-ins of deleted accounts are removed; renaming needs a new opt-in.
- Opt-out works from a session without second factor; viewing never does. Captions: obfuscated Darkroom links and @mentions of other accounts are removed.
- Bot: requests without channel are refused; ephemeral answers are deleted while the interaction token lives (~14 min) on red light, safeword, panic or 18+ switched off on the server.

**Consent (opt-in)**
- Per website account, **default off**, table `strip_optin` (additive, created on first use, SQLite + MySQL). Text shown verbatim next to the switch: „Meine Beiträge dürfen im 🔞-Bereich der GhostNode-Webseite und im 🔞-Discord gezeigt werden.“
- The switch lives in the GhostStrip section of the NSFW media page (`medien.php` in NSFW mode) and on `strip.php`. Switching **on** needs the full Darkroom gate of this login (`dr_issue_reason`: Verified 18+ with own NSFW switch, right `darkroom.access` with lock "hart", 2FA of this login, no ban/expiry/panic/maintenance) and GhostStrip on. Switching **off** always works for the account itself (even without the gate) and takes effect on the next fetch of both consumers. Both are audit-logged (`security`).
- The website maps the Darkroom account through the OIDC `sub` (= website user id, `user_oidc_mappings`), so Pixelfed needs no extra field.

**Data path (server only, fail closed)**
- Root (`server/module/68-darkroom.sh`, inside the Darkroom panic watch, runs every minute, exports at most every 110 s): asks the website for the opted-in accounts (`tools/darkroom-oidc.php strip-liste` = opted in **and** `dr_deny_reason($u, true)` passes; GhostStrip off/panic/maintenance → none), then reads in Pixelfed (as user `darkroom`) **only** statuses with `visibility = public` **and** `scope = public`, type photo/album, no replies, no reblogs, not deleted, profile not private/suspended, user not suspended; only images (jpeg/png/gif/webp). Never followers-only, private or direct messages. If a required column is missing, nothing is exported.
- Root copies the images itself: every path component opened without following symlinks, only regular files owned by the darkroom user with one link, ≤ 15 MB, file signature must match the type, only below `storage/app/public/`. Copies go to `/var/lib/ghostnode-strip/m/<opaque name>` (0640 root:web user, not in backups), the index `index.json` is written atomically. Names and post ids are HMACs with a root-only salt – no Darkroom paths, ids or URLs reach the website. The index carries only display name, username, caption, time and alt text – no e-mail, no IP.
- Panic marker of the watch, GhostStrip off, website/list/Darkroom unreadable or broken → empty index and all copies deleted.
- The website filters **live** on every request: GhostStrip on, no panic, no maintenance, Darkroom configured, keys valid, index ≤ 10 min old (an exporter outage closes everything), author opted in and allowed into the Darkroom right now. Darkroom links typed into captions are removed.
- **Bounds:** opt-out, panic, maintenance, ban, loss of Verified 18+ → immediately on the next request (both consumers). A post deleted (or made non-public) in the Darkroom → gone after the next export, normally ≤ 2 min, at most 10 min (then the whole index is refused). Images are served with `Cache-Control: no-store` (browser cache cannot keep them). Discord previews (optional, see below) are copies at Discord and are not recalled.

**Consumers and keys** – exactly two, each with its own key, scope `strip`
- `/etc/ghostnode/strip.env` (0640 root:web user): `STRIP_WEB_KEY`, `STRIP_BOT_KEY` (different, ≥ 64 characters, created by `ghostnode darkroom install|update`, kept while valid). `/etc/ghostnode/strip-bot.env` (0640 root:gn-bot, or 0600 without the bot user): only `GN_STRIP_KEY` – loaded by the bot unit as an optional second environment file; a new key restarts the bot. In Pterodactyl mode the owner enters `GN_STRIP_KEY` in the panel. Keys never appear in Git, the database, logs, argv or output.
- `web` – the NSFW page (in-process). `bot` – `stripapi.php`, HMAC-SHA256 over the raw body with context `gn-strip-v1|` (header `X-GN-Strip`), timestamp ± 120 s, one-time nonce, rate limit. Every other caller (apps, Web API keys, Claude connector tokens, GhostSocial API, botapi/SSO-derived keys, public) is refused – also with a valid key of the other consumer.
- Access counts per day and consumer (`strip_stats`, no per-viewer data) are shown on the admin card.

**Viewers**
- Website (`medien.php` NSFW mode section, `strip.php`): the existing NSFW gate (right `nsfw.browse`, Verified 18+, age confirmed, NSFW mode) **and** the Darkroom gate of this login including 2FA. Otherwise nothing 18+ is in the HTML. Images only through `strip.php?m=…` (same gate per request, only files of currently visible posts, `nosniff`, sandbox CSP, no referrer).
- Discord: the bot asks per member; the website requires a linked active account with `nsfw.browse` + Verified 18+, the Darkroom gate (`dr_deny_reason`) and 2FA on the account.

**Owner switches** (admin → Server → card „🔞 Darkroom“): GhostStrip on/off (default **off**) and „Vorschau in Discord“ (default **off**: links only). Switching on only by the owner with password + 2FA; switching off by anyone who sees the card. All attempts are audit-logged. Root: `ghostnode darkroom strip [status|export]`.

**Tests:** `tools/tests/strip_test.php` (SQLite + MySQL), `tools/tests/strip_root_test.sh` (in `server_root_test.sh`).
