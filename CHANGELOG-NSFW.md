# GhostNode website – 18+ changelog

This file holds the details of the 18+ areas of the website and the root script. Public texts (README, changelog page, docs) only say "🔞 ***".
Minors are never involved: every 18+ path requires website "Verified 18+" (never a self-claim) and stops on the panic switch.

### Unreleased – 🔞 18+ lever: one three-stage switch for the whole 18+ area (owner, 2026-12-20)

- **Setting `adult_stage`** (additive, SQLite + MySQL; missing/unknown = 2; read error = 1, fail closed). Module `inc/modules/hebel18.php`, card `inc/admin/hebel18_card.php` (Zentrale → Dienste → GhostStrip, only owner/RootAdmin with own valid Verified 18+; nothing in the HTML for anyone else).
- **Stage 1 „🔒 Nur noch Team“:** 18+ only for team (owner, RootAdmin, any account with a Zentrale/admin/moderator permission – `HB18_TEAM_PERMS` + every `*.moderate`) **and** passing the normal gate. Hooked into the ONE places: `v18_allowed()` (→ `botsso_verified18`: website, Ghost18, Darkroom/GhostStrip + chat sync, media NSFW, rules, 18++, Telegram, bot gate `verify18`/`nsfw18`, role `verified18`), `nx_nsfw_allowed()` (app endpoints; Nexus account → linked website accounts, none = no) and `g18_gate_base()` (reason `team`). Preview („Ansicht als Rolle“) never counts as team.
- **Stage 2 „🔞 18+ verifiziert“:** today's behaviour, default.
- **Stage 3 „🚪 Offen mit Warnung“:** opens **no** 18+ content (JMStV: closed user group + real age check). Guests and logged-in people without Verified 18+ who open a direct 18+ address (`g18.php`, `regeln18.php`, `daten18.php`, `nsfw.php`) get a warning page instead of redirect/notice: no title, image, preview or echo of the request, `noindex`, `no-store`, 403; buttons register + check age / sign in / back (logged in: check age in „Mein Bereich“). Panic always wins: no warning page while the panic switch is on.
- **Switching:** owner and RootAdmin (own 2FA session, own Verified 18+) only, server-side; stage 3 needs the confirmation tick; every change and every refusal in the 18+ log (`Stufe 2 → 3`), never in the general audit. Tests: `tools/tests/hebel18_test.php` (SQLite + MySQL, incl. HTTP checks against the real pages).
- **Review (Opus, 2026-12-20):** switching also needs the own 2FA login (`twofa_admin_ok`, like every 18+ admin action) and makes the `roles` task due at once (role „Verified 18+“ follows within minutes; 🔞 rooms/Darkroom/bot check live anyway); stage 1 also hides NSFW links in link hubs/search (`nsfw_visible`) for non-team; stage 3 warning page also for guests on `strip.php` and `chat18.php`.

### Unreleased – 🔞 GhostBot on Telegram: 18+ groups only by invitation through the website (owner, 2026-12-20)

- **Design:** the 18+ groups (`GN_BOT_TELEGRAM_CHATS18`, now also in the web env so the site knows them) only have invite links with *join request*. The bot sees every `chat_join_request` and asks the site (`botapi telegram.join18`, signed); it approves only when the Telegram ID is linked to a GhostID („Login mit Telegram“), the account is active, not banned, no service account, Verified 18+ with NSFW on (`botsso_verified18`), has `ghost18.use` (owner always) and Ghost18 on, panic is off, and a **per-person unlock** is active. Otherwise decline (reason only as a code + neutral text). Chosen over one-time invite links because the bot sees and checks the person at the moment of joining; a leaked link alone gets nobody in.
- **Unlock** (`inc/modules/telegram18.php`, migration 27 table `t18_unlock`, one row per account): card „Telegram 18+“ in the Ghost18 hub (behind `g18_gate`, never public): linked Telegram (name only, never the ID) or link to connect, groups (names + invite links set by the owner/RootAdmin; IDs only from the env), „Freischalten“ for 1/3/6/12/24 h (default 3 h), remaining time, „Jetzt beenden“ (always allowed, pushes `tg18_sync` to the bot). Starting needs the full gate at that request (website session, second factor, Verified 18+, opt-in), no panic (owner included), a linked Telegram and configured groups; CSRF via `guard_post`. Turning Ghost18 off ends the unlock. Everything only in the 18+ log. Privacy note inside the card.
- **Reconcile** (`botapi telegram.members18`, up to 200 IDs): who may stay. Same checks, but the owner is not removed when her unlock runs out (only the timer is exempt). Panic → nobody stays. The bot removes with ban + unban (re-request possible later). Website unreachable → no new approvals, nobody removed until the next successful answer.
- `telegram.verify18` now loads `tglogin.php` itself (was always „no“ without it).
- Texts of the card: `inc/data/ghost18.tsv`; new owner text key `zentrale_telegram` (locked in „de Sexuel“). Tests: `tools/tests/tg18_test.php` (SQLite + MySQL).

### Unreleased – 🔞 GhostBot on Telegram: allow-list + GhostID check (owner, 2026-12-19)

- **botapi `telegram.verify18`** (service action, signed like every botapi call): is the GhostID linked to this Telegram user ID Verified 18+ with NSFW on? The link comes from „Login mit Telegram“ (`ghostid_by_telegram(int)`, branch `work/tg-login`); while that function is missing the answer is always `verified: false` (fail closed). Only through `botsso_verified18` (= `v18_allowed`); panic, unknown/invalid ID, inactive/expired account, error in the lookup → no. The linked Discord ID is returned only for verified accounts (so red light / safeword of the same person on Discord also pauses Telegram). Every check goes only to the 18+ log (`log_record_nsfw`, not the admin log). No own link table.
- **Root script:** new secret `GN_BOT_TELEGRAM_CHATS18` (`ghostnode secrets`, `SECRET_VARS`) → `TELEGRAM_ADULT_CHATS` in `bot.env`. Comma list of Telegram group IDs / `@names`; empty = 18+ nowhere on Telegram (fail closed).
- Tests: `tools/tests/tg18_test.php` (SQLite + MySQL), golden root files updated.

### Unreleased – 🔞 Ghost18 E1: overview & hub (owner, 2026-12-19)

- **Overview** (`g18.php`, default view, behind `g18_gate`): status (opt-in, Verified 18+, second factor of this login, consents), private & panic card, shortcuts. The one prominent action is now a real one-click private (POST to `daten18.php`, needs a linked VRChat account; otherwise a link there).
- **Hub** (`?s=zentrale`) and sidebar group "Mehr 18+": rules, own data, media NSFW, GhostStrip posts, darkroom link, GhostStrip chat – each only while **its own gate** is open for this person (`g18_more_areas`: `medien_gate`, `strip_viewer_reason`, `dr_link_url` + `dr_issue_reason`, `ch18_deny_reason(…, true)`; rules: `botsso_verified18`). Nothing is bypassed or loosened; during panic the owner stays in Ghost18 but every other area stays closed for her too.
- **Owner texts per page**: key groups `G18_TEXT_GROUPS` (overview, hub, consent, common); editor tabs and `g18_text_prompt($group)`; JSON stays flat and merges. New safety sentences by code (one-click private, own gate per area).
- Tests extended (overview/hub only with the gate, panic, foreign gates, key groups, new words never in `site-dict.js`).
- Review: `Referrer-Policy` of the area is now `same-origin` instead of `no-referrer` – with `no-referrer` browsers send `Origin: null` on forms and `guard_post` rejected every form (one-click private, switch off, revoke); nothing leaves to other sites. One-click private has its own action name `a94_private_on` and is in `TWOFA_NO2FA_FREE` (only raises protection, only the own linked account, no data output); `private_off`, export and delete still need a proven second factor.

### Unreleased – 🔞 Ghost18 E0: groundwork (owner, 2026-12-18)

The app's 🔞 system becomes its own website feature. System name **Ghost18** (paths, rights, tables, anything outside the gate); display name **GhostSex** only in HTML produced after the gate passed (constants `G18_SYS` / `G18_DISPLAY` in `inc/modules/ghost18.php`). Plan: private repo admintools, `docs/ghost18/`. E0 has no content yet (no vault, kinks or toys).

- **One gate** `g18_gate()` for every Ghost18 request, fail closed: signed in with a real website session (never API key, bot or CLI), no role preview, active, not expired/banned, not a service/bot account (`acc18_excluded`), no maintenance, panic (everyone except the owner – owner decision 2026-12-18; she stays in and may lift it), right `ghost18.use` (owner always has it; never enough alone), Verified 18+ via `botsso_verified18` (Nexus or the owner's manual grant, own NSFW switch, one-click private), password change due, security level of this login, **second factor of this login**: real 2FA (same check as the Darkroom, `dr_2fa_reason`) **or** the request comes through the person's own, non-revoked GhostVPN device (`vpn_own_peer`, `REMOTE_ADDR` only; with an explicit 2FA/3FA/4FA level the real factors stay required). Then the deliberate **opt-in** with adult confirmation (default off).
- **Consent per feature** (`g18_consent`, per device, revoke = delete) before first use; status, rules, data, hub, limits and security need none. Turning Ghost18 off deletes the opt-in and all consents; turning off and revoking always work (also from a login without 2FA: `g18_optout`, `g18_revoke` in `TWOFA_NO2FA_FREE`).
- **Right `ghost18.use`**: 18+ right (`ROLE_NSFW_PERMS`), owner-only grant (`ROLE_OWNER_GRANT_PERMS`) – never via system roles, the "Verified 18+" role, the guest role or the access tab.
- **Migration 20** (site DB, additive, SQLite + MySQL): `g18_optin (user_id, adult_ok, on_at, updated)`, `g18_consent (user_id, feature, device, at)`. Keyed by website account, because Verified 18+ can exist without a Nexus account. Number 19 is reserved for the GhostID access branch.
- **Page `g18.php`**: left sidebar (`hubside.css`) like the app, 4-column grid, one prominent action (one-click private), no-store / noindex / no referrer, own CSP without inline scripts (`data-no-sitenav`, own head), never cached by the service workers (`sw.js` skips `g18*`), not in the page register or support overlay. Without the gate only a neutral "🔞 ***" card; the opt-in page is neutral too.
- **Owner texts** (Grok): fixed keys `G18_TEXT_KEYS` with visible placeholders, owner-only editor (paste JSON → preview → save with password + 2FA or her own GhostVPN device via `adult_stepup_require`), cleaning shared with the gallery start view (`nsfw_start_clean`), safety sentences appended by code. Prompt DE + EN: `g18_text_prompt()` (shown in the editor).
- Nexus Web 18+ tab links to Ghost18 (tab stays for now). Labels in the rules centre now say only "Ghost18".
- Tests: `tools/tests/ghost18_test.php` (gate matrix, opt-in, consent, rights, VPN factor, display name only behind the gate, headers, texts, service worker).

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

### New in GhostChat-Admin – 🔞 filter (Synapse Admin on chat.<domain>/admin/, 2026-12-13)
- **18+ rooms are invisible in the admin UI** for every RootAdmin except the owner, and the owner sees them only while she herself
  passes the Darkroom gate (`dr_deny_reason`, incl. panic/maintenance). Source of "18+ room": the server exclusion list
  (`matrix-ausschluss.json`) ∪ `chat18_rooms` ∪ the state event `dev.ghostnode-labs.adult` – the state event counts **only when sent by
  the system account** (otherwise any room owner could hide a room and its reports from moderation with it).
- **Filtered:** room list (`/rooms`), public room directory, a user's joined rooms, event reports (list), federation destination rooms –
  counts are reduced accordingly. **Refused (403) as target:** room details, members, state, forward extremities, delete/purge, single
  event report (view/delete, room checked before the call); an 18+ room is never put into the public directory, not even by the owner.
- **Fail closed:** exclusion list missing/invalid → all room functions 503; a room whose state cannot be read → 503/hidden.
- **Audit:** the normal audit log only shows "🔞***" instead of 18+ room IDs and the number of hidden rooms; full details only in the
  18+ event log (`ch18_log`).
- **Who may use it at all (owner decision "A"):** only RootAdmins whom the sync also makes Synapse admin – on the RootAdmin list,
  `chat.access`, passing the Darkroom gate check (Verified 18+) and 2FA; otherwise a clear message at the gate. A lapse ends running
  sessions at the next check (≤ 1 min).
- **Known gap (open):** a user's media list (`/users/<id>/media`) carries no room ID, so uploads made in 18+ rooms can appear there
  (file name/type) for RootAdmins (all of them Verified 18+ under "A"); bulk media deletion (`/media/<server>/delete`) also affects
  18+ rooms.

### New in GhostStrip Chat (18+ rooms in GhostChat, 2026-12-13)
- **Space "🔞 GhostStrip Chat"** in GhostChat (Matrix/Synapse) with any number of rooms (max. 20). Created only by the system account
  `gnsystem` (room version 12, so the creator has unlimited power and is never in the power-level `users` map).
- **Every room and the space:** join rule `invite`, never in the room directory (checked and reset every minute), guest access
  `forbidden`, history visibility `joined` (new members do not see older messages), end-to-end encryption on (`m.megolm.v1.aes-sha2`,
  rooms; the space itself carries no messages), **no federation** (`m.federate: false` in the create event – cannot be changed later).
  Power levels: invite = 100 (only the system account), kick/ban/redact = 50, all state events = 100. Drift is reset every minute.
- **Who gets in:** only accounts that (1) pass the Darkroom gate `dr_deny_reason` (Verified 18+ with own NSFW switch, active, not banned/
  expired, permission `darkroom.access` in lock mode "hart"), (2) have 2FA on the account, (3) have `chat.access`, and (4) clicked
  "🔞-Räume beitreten" on `chat18.php` (opt-in; this page checks the gate with the current session incl. its second factor).
  No opt-in → never invited. Revoking ("Austreten") is always possible, also without 18+.
- **Membership is managed only by the system account:** `ghostnode matrix strip sync` (timer every minute, own lock, never waits for
  the global lock) invites exactly the allowed accounts and kicks everyone else – also people who got in another way (e.g. invited by a
  Synapse admin). Users who left a room themselves are not re-invited unless they click "Einladungen erneut senden".
- **Moderators:** permission `chat18.moderate` (only the owner grants it, never via the "Verified 18+" role). Power level 50 only while
  the account itself passes the gate and has opted in; otherwise demoted on the next run.
- **Panic / Not-Aus:** website panic, the Darkroom panic marker or the agent's fallback state → everyone is kicked from the space and all
  rooms within a minute and the rooms are **blocked** in Synapse (Admin API `PUT /rooms/<id>/block` – no join, no invite). The lock
  (`chat18_lock`) stays until the **owner** releases it in Zentrale → Server (password + 2FA, only when panic is off). The root script
  keeps its own lock marker and lifts it only when the website reports a newer release number.
- **Fail closed:** website plan unreadable 5 times in a row → everyone is kicked (no lock; re-invited when the website answers again).
  A room whose create event was not sent by the system account or allows federation is treated as unsafe: everyone out, blocked.
- **Bridges and bots are excluded:** every future bridge, announcement bot or other bot must check
  - website: `mx_bridge_allowed($roomId)` (`inc/modules/matrix.php` → `ch18_bridge_allowed`, false on any error),
  - server: `mx_bridge_ok ROOM_ID` / `/var/lib/ghostnode/matrix-ausschluss.json` (missing file → everything excluded),
  - Matrix side: state event `dev.ghostnode-labs.adult` (`{"adult": true, "bridges": false, "bots": false}`) in every room.
- **Admin:** card "🔞 GhostStrip Chat" (owner only) – request space/rooms, list rooms, release after panic; root CLI
  `ghostnode matrix strip status|sync|einrichten|raum NAME`. Everything is audit-logged.
- **Hint in the UI:** messages already loaded on a device stay there after removal.

### New in GhostStrip Chat – security review (2026-12-13)
- **Release after panic needs the owner's device:** as soon as an approval device is registered on the server, "Räume wieder freigeben"
  only creates a request `chat18_frei` (argument `frei <release number>`). Only the owner decides it, on her own device, with a valid
  signature over the canonical text (same pattern as `darkroom_weich` / `twofa_senken`); the website checks signature, fingerprint list
  and owner, and only then lifts the lock. The request is bound to the current release number, so an old request never releases a later
  lock; never while panic is on; one-time. Broken device list → refused (fail closed); no device registered → password + 2FA as before.
  Only the owner sees the request in the admin app.
- **Panic switch locks immediately:** switching the website panic on (`botlink_nsfw_set`) sets the GhostStrip lock at once – it stays
  even if panic is switched off again before the next sync run.
- **Panic always blocks first:** in lock mode every known room is blocked in Synapse *before* its state is read, so a room whose state
  is temporarily unreadable is still closed; members are kicked as soon as the state is readable again.
- **Rooms known to the website are always synced:** if the root's state file is lost, rooms and space from the website plan are adopted
  (also in lock/remove-only mode), but only if `gnsystem` created them without federation **and** they carry the 18+ marker
  `dev.ghostnode-labs.adult` – nothing is created twice, and a foreign room id from the website is never adopted.
- **Foreign changes are detected and undone:** invites, power levels, join rules, history, guest access, encryption, aliases, names and
  space children/parents not sent by `gnsystem` (e.g. a Synapse admin using `make_room_admin`, which in room v12 borrows the creator's
  power and grants PL 100) are counted as "fremd", reported (owner card + 18+ log) and reset on the same run; foreign
  `m.space.child`/`m.space.parent` entries (e.g. an ungated room advertised in the 18+ space) are removed. Remaining risk: a Synapse
  server admin can still get into a room for up to one sync interval (≤ 1 min) – Synapse admins are server operators by design.
- **No 18+ details in the plain audit log:** opt-in, opt-out, refused join, room/space requests (room names) and sync reports (room ids,
  errors) go only to the 18+-marked event/audit log (`log_record_nsfw`, masked for everybody without 18+ access, "🔞 ***" to Discord);
  the old `audit_log` only gets "🔞 ***" without person or text. Lock/release entries (no person, no room) stay in the normal audit log.
- **Account deletion** (admin, bulk, self-deletion) removes the opt-in row.
