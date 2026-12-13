# GhostNode website – NSFW changelog

Details of 18+ features live only here. Public notes (README, changelog, roadmap, help) write only "🔞 ***".
The web server never serves this file (`.htaccess`).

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
