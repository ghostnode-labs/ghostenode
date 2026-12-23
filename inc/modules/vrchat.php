<?php
/**
 * VRC Nexus – VRChat-Anbindung: Anmeldung (Benutzer/Passwort + 2FA), Freundesliste mit Verlauf (Feed),
 * Statistik (Online-Zeiten, Welten, Aktivität), Welten & Instanzen, Avatare, Moderation,
 * Weltnamen-Zwischenspeicher, eigene Notizen zu Freunden und Gruppenverwaltung.
 *
 * Wichtig:
 *  - Das VRChat-Passwort wird NIE gespeichert. Es wird nur einmal an VRChat geschickt; gespeichert wird danach
 *    nur das Sitzungs-Cookie, verschlüsselt (AES-256-GCM, Schlüssel in data/, Ordner per .htaccess gesperrt).
 *  - Jeder Benutzer des Dashboards verbindet sein eigenes VRChat-Konto.
 *  - Die VRChat-API ist inoffiziell: sparsam abfragen (Freunde höchstens alle 45 s), sonst drohen Sperren.
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/format.php';
require_once __DIR__ . '/../core/crypto.php';

const VRC_API_DEFAULT = 'https://api.vrchat.cloud/api/1';
const VRC_SYNC_MIN = 45;           // Sekunden zwischen zwei Freundes-Abgleichen
const VRC_OFFLINE_SYNC = 900;      // Offline-Freunde nur alle 15 min komplett abrufen
const VRC_FEED_KEEP_DAYS = 180;

const VRC_STATUS = ['join me' => ['Komm vorbei', '#42caff'], 'active' => ['Online', '#51e57e'], 'ask me' => ['Frag mich', '#e88134'], 'busy' => ['Beschäftigt', '#ff4f4f'], 'offline' => ['Offline', '#808a9b']];
const VRC_PLATFORM = ['standalonewindows' => 'PC', 'android' => 'Quest / Android', 'ios' => 'iOS', 'web' => 'Website / App'];

final class VrcAuthError extends RuntimeException {}

// ---------- Datenbank ----------

/** Alle VRChat-Favoriten einer Art – VRChat erlaubt höchstens 100 je Abfrage, darum seitenweise */
function vrc_favorites_all(array $acc, string $type): array {
    $all = [];
    for ($off = 0; $off < 1000; $off += 100) {
        $page = (array)vrc_call($acc, 'GET', '/favorites', ['type' => $type, 'n' => 100, 'offset' => $off]);
        $all = array_merge($all, array_values($page));
        if (count($page) < 100) break;
    }
    return $all;
}

function vrc_db(): PDO { return db_get('vrchat'); }

function vrc_migrate(PDO $db): void {
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 1) {
        $db->exec("
            CREATE TABLE accounts (
                user_id      INTEGER PRIMARY KEY,              -- Benutzer des Dashboards
                vrc_id       TEXT NOT NULL,
                display_name TEXT NOT NULL DEFAULT '',
                avatar       TEXT NOT NULL DEFAULT '',
                cookies      TEXT NOT NULL,                    -- verschlüsselt
                me_json      TEXT NOT NULL DEFAULT '{}',
                connected_at INTEGER NOT NULL,
                last_sync    INTEGER NOT NULL DEFAULT 0,
                last_offline INTEGER NOT NULL DEFAULT 0,
                last_error   TEXT NOT NULL DEFAULT ''
            );
            CREATE TABLE friends (
                user_id      INTEGER NOT NULL,
                vrc_id       TEXT NOT NULL,
                display_name TEXT NOT NULL DEFAULT '',
                state        TEXT NOT NULL DEFAULT 'offline',   -- online (im Spiel) | active (Website/App) | offline
                status       TEXT NOT NULL DEFAULT '',
                status_desc  TEXT NOT NULL DEFAULT '',
                location     TEXT NOT NULL DEFAULT '',
                platform     TEXT NOT NULL DEFAULT '',
                image        TEXT NOT NULL DEFAULT '',
                avatar_thumb TEXT NOT NULL DEFAULT '',
                tags         TEXT NOT NULL DEFAULT '',
                bio          TEXT NOT NULL DEFAULT '',
                last_login   TEXT NOT NULL DEFAULT '',
                since        INTEGER NOT NULL DEFAULT 0,        -- seit wann im aktuellen Zustand/Ort
                updated      INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, vrc_id)
            );
            CREATE TABLE feed (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id      INTEGER NOT NULL,
                ts           INTEGER NOT NULL,
                type         TEXT NOT NULL,                     -- online | offline | active | gps | status | avatar | name | bio | friend_add | friend_remove
                vrc_id       TEXT NOT NULL,
                display_name TEXT NOT NULL DEFAULT '',
                old          TEXT NOT NULL DEFAULT '',
                new          TEXT NOT NULL DEFAULT ''
            );
            CREATE INDEX idx_feed ON feed(user_id, ts);
            CREATE TABLE notes (
                user_id  INTEGER NOT NULL,
                vrc_id   TEXT NOT NULL,
                note     TEXT NOT NULL DEFAULT '',
                favorite INTEGER NOT NULL DEFAULT 0,
                updated  INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, vrc_id)
            );
            CREATE TABLE worlds (
                world_id TEXT PRIMARY KEY,
                name     TEXT NOT NULL DEFAULT '',
                thumb    TEXT NOT NULL DEFAULT '',
                author   TEXT NOT NULL DEFAULT '',
                capacity INTEGER NOT NULL DEFAULT 0,
                fetched  INTEGER NOT NULL DEFAULT 0
            );
            PRAGMA user_version = 1;
        ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 2) {
        $db->exec("
            ALTER TABLE friends ADD COLUMN fav_group TEXT NOT NULL DEFAULT '';        -- VRChat-Favoritengruppe (group_0 …)
            ALTER TABLE friends ADD COLUMN friend_since INTEGER NOT NULL DEFAULT 0;   -- seit wann in der Liste (0 = vor der Aufzeichnung)
            ALTER TABLE accounts ADD COLUMN my_location TEXT NOT NULL DEFAULT '';
            ALTER TABLE accounts ADD COLUMN fav_groups TEXT NOT NULL DEFAULT '{}';
            CREATE TABLE stats (user_id INTEGER NOT NULL, ts INTEGER NOT NULL, online INTEGER NOT NULL, active INTEGER NOT NULL, total INTEGER NOT NULL);
            CREATE INDEX idx_stats ON stats(user_id, ts);
            CREATE INDEX idx_feed_friend ON feed(user_id, vrc_id, ts);
            PRAGMA user_version = 2;
        ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 3) {
        $db->exec("
            ALTER TABLE notes ADD COLUMN tags TEXT NOT NULL DEFAULT '';      -- eigene Listen, kommagetrennt
            ALTER TABLE notes ADD COLUMN watch INTEGER NOT NULL DEFAULT 0;   -- benachrichtigen, wenn online
            PRAGMA user_version = 3;
        ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 4) {
        $db->exec("
            ALTER TABLE friends ADD COLUMN pronouns TEXT NOT NULL DEFAULT '';
            CREATE TABLE vrc_events (
                user_id     INTEGER NOT NULL,
                id          TEXT NOT NULL,
                group_id    TEXT NOT NULL DEFAULT '',
                group_name  TEXT NOT NULL DEFAULT '',
                title       TEXT NOT NULL DEFAULT '',
                description TEXT NOT NULL DEFAULT '',
                starts      INTEGER NOT NULL,
                ends        INTEGER NOT NULL,
                category    TEXT NOT NULL DEFAULT '',
                access      TEXT NOT NULL DEFAULT '',
                image       TEXT NOT NULL DEFAULT '',
                interested  INTEGER NOT NULL DEFAULT 0,
                following   INTEGER NOT NULL DEFAULT 0,
                platforms   TEXT NOT NULL DEFAULT '',
                languages   TEXT NOT NULL DEFAULT '',
                tags        TEXT NOT NULL DEFAULT '',
                updated     INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, id)
            );
            PRAGMA user_version = 4;
        ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 5) {
        $db->exec("
            CREATE TABLE local_fav_groups (user_id INTEGER NOT NULL, kind TEXT NOT NULL, name TEXT NOT NULL, sort INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (user_id, kind, name));
            CREATE TABLE local_favs (user_id INTEGER NOT NULL, kind TEXT NOT NULL, grp TEXT NOT NULL, vrc_id TEXT NOT NULL, name TEXT NOT NULL DEFAULT '',
                                     image TEXT NOT NULL DEFAULT '', sub TEXT NOT NULL DEFAULT '', added INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (user_id, kind, grp, vrc_id));
            CREATE TABLE vrc_history (user_id INTEGER NOT NULL, kind TEXT NOT NULL, vrc_id TEXT NOT NULL, name TEXT NOT NULL DEFAULT '', image TEXT NOT NULL DEFAULT '',
                                      sub TEXT NOT NULL DEFAULT '', ts INTEGER NOT NULL, PRIMARY KEY (user_id, kind, vrc_id));
            PRAGMA user_version = 5;
        ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 6) {
        // Desktop-Client: Geräte, Spiel-Log aus den VRChat-Logdateien, Live-Zustand, OSC-Warteschlange & Schnellknöpfe
        $db->exec("
            CREATE TABLE IF NOT EXISTS client_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT '', token_hash TEXT NOT NULL UNIQUE,
                                        created INTEGER NOT NULL, last_seen INTEGER NOT NULL DEFAULT 0, last_ip TEXT NOT NULL DEFAULT '', version TEXT NOT NULL DEFAULT '', platform TEXT NOT NULL DEFAULT '');
            CREATE INDEX IF NOT EXISTS idx_ct_user ON client_tokens(user_id);
            CREATE TABLE IF NOT EXISTS game_log (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, ts INTEGER NOT NULL, kind TEXT NOT NULL,
                                   world_id TEXT NOT NULL DEFAULT '', instance TEXT NOT NULL DEFAULT '', world_name TEXT NOT NULL DEFAULT '',
                                   player_id TEXT NOT NULL DEFAULT '', player_name TEXT NOT NULL DEFAULT '', detail TEXT NOT NULL DEFAULT '',
                                   hash TEXT NOT NULL, client_id INTEGER NOT NULL DEFAULT 0, UNIQUE (user_id, hash));
            CREATE INDEX IF NOT EXISTS idx_gl_user_ts ON game_log(user_id, ts);
            CREATE INDEX IF NOT EXISTS idx_gl_kind ON game_log(user_id, kind, ts);
            CREATE TABLE IF NOT EXISTS client_state (user_id INTEGER PRIMARY KEY, client_id INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL, state TEXT NOT NULL DEFAULT '{}');
            CREATE TABLE IF NOT EXISTS osc_queue (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, created INTEGER NOT NULL, kind TEXT NOT NULL, payload TEXT NOT NULL,
                                    status TEXT NOT NULL DEFAULT 'pending', client_id INTEGER NOT NULL DEFAULT 0, done INTEGER NOT NULL DEFAULT 0, result TEXT NOT NULL DEFAULT '');
            CREATE INDEX IF NOT EXISTS idx_osc_user ON osc_queue(user_id, status);
            CREATE TABLE IF NOT EXISTS osc_presets (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, label TEXT NOT NULL, kind TEXT NOT NULL, payload TEXT NOT NULL, sort INTEGER NOT NULL DEFAULT 0);
            PRAGMA user_version = 6;
        ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 7) {
        // Benachrichtigungs-Verlauf (alte API + V2) und weltweite Spielerzahlen
        $db->exec("
        CREATE TABLE IF NOT EXISTS notif_log (user_id INTEGER NOT NULL, id TEXT NOT NULL, src TEXT NOT NULL DEFAULT 'v1', type TEXT NOT NULL, created INTEGER NOT NULL,
                                sender_id TEXT NOT NULL DEFAULT '', sender_name TEXT NOT NULL DEFAULT '', group_id TEXT NOT NULL DEFAULT '', group_name TEXT NOT NULL DEFAULT '',
                                image TEXT NOT NULL DEFAULT '', title TEXT NOT NULL DEFAULT '', message TEXT NOT NULL DEFAULT '', link TEXT NOT NULL DEFAULT '',
                                responses TEXT NOT NULL DEFAULT '[]', seen INTEGER NOT NULL DEFAULT 0, active INTEGER NOT NULL DEFAULT 1, can_delete INTEGER NOT NULL DEFAULT 1,
                                PRIMARY KEY (user_id, id));
        CREATE INDEX IF NOT EXISTS idx_notif_created ON notif_log(user_id, created);
        CREATE TABLE IF NOT EXISTS global_stats (ts INTEGER PRIMARY KEY, online INTEGER NOT NULL);
        PRAGMA user_version = 7;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 8) {
        // Einstellungen je Benutzer (z. B. Übersetzungs-Schlüssel, verschlüsselt)
        $db->exec("
        CREATE TABLE IF NOT EXISTS user_prefs (user_id INTEGER NOT NULL, k TEXT NOT NULL, v TEXT NOT NULL, PRIMARY KEY (user_id, k));
        PRAGMA user_version = 8;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 9) {
        // Nexus-Warnliste (nexuswarn.php): Meldungen, Einsprüche, Protokoll – gemeinsam für alle freigeschalteten Nexus-Nutzer
        $db->exec("
        CREATE TABLE IF NOT EXISTS warn_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, target TEXT NOT NULL, target_name TEXT NOT NULL DEFAULT '', reporter TEXT NOT NULL,
                                reporter_name TEXT NOT NULL DEFAULT '', reason TEXT NOT NULL, note TEXT NOT NULL DEFAULT '', evidence TEXT NOT NULL DEFAULT '',
                                created INTEGER NOT NULL, updated INTEGER NOT NULL, expires INTEGER NOT NULL);
        CREATE UNIQUE INDEX IF NOT EXISTS idx_warn_pair ON warn_reports(target, reporter);
        CREATE INDEX IF NOT EXISTS idx_warn_exp ON warn_reports(expires);
        CREATE TABLE IF NOT EXISTS warn_appeals (id INTEGER PRIMARY KEY AUTOINCREMENT, target TEXT NOT NULL, text TEXT NOT NULL, created INTEGER NOT NULL,
                                status TEXT NOT NULL DEFAULT 'open', answer TEXT NOT NULL DEFAULT '', closed INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE IF NOT EXISTS warn_log (id INTEGER PRIMARY KEY AUTOINCREMENT, ts INTEGER NOT NULL, actor TEXT NOT NULL, action TEXT NOT NULL,
                                target TEXT NOT NULL DEFAULT '', detail TEXT NOT NULL DEFAULT '');
        PRAGMA user_version = 9;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 10) {
        // Nexus-Konto (nexusacct.php): Konten an der VRChat-User-ID, Geräte-Tokens (nur Hash), Codes des früheren Bio-Wegs (nur noch Altbestand), Altersfreigabe
        $db->exec("
        CREATE TABLE IF NOT EXISTS nexus_accounts (vrc_id TEXT PRIMARY KEY, display_name TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL, last_seen INTEGER NOT NULL DEFAULT 0,
                                age_status TEXT NOT NULL DEFAULT '', age_checked INTEGER NOT NULL DEFAULT 0, age_until INTEGER NOT NULL DEFAULT 0,
                                nsfw_on INTEGER NOT NULL DEFAULT 0, banned INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE IF NOT EXISTS nexus_devices (token_hash TEXT PRIMARY KEY, vrc_id TEXT NOT NULL, name TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL, last_seen INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_nexus_dev_user ON nexus_devices(vrc_id);
        CREATE TABLE IF NOT EXISTS nexus_codes (vrc_id TEXT PRIMARY KEY, code TEXT NOT NULL, expires INTEGER NOT NULL);
        PRAGMA user_version = 10;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 11) {
        // Nexus Community (nexuscomm.php): Profile, Beiträge (sfw/nsfw), Reaktionen, Bilder, Meldungen, Sanktionen
        $db->exec("
        CREATE TABLE IF NOT EXISTS comm_profiles (vrc_id TEXT PRIMARY KEY, bio TEXT NOT NULL DEFAULT '', pronouns TEXT NOT NULL DEFAULT '', languages TEXT NOT NULL DEFAULT '',
                                interests TEXT NOT NULL DEFAULT '', links TEXT NOT NULL DEFAULT '[]', theme TEXT NOT NULL DEFAULT '', avatar TEXT NOT NULL DEFAULT '', banner TEXT NOT NULL DEFAULT '',
                                nsfw_bio TEXT NOT NULL DEFAULT '', updated INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE IF NOT EXISTS comm_posts (id INTEGER PRIMARY KEY AUTOINCREMENT, author TEXT NOT NULL, rating TEXT NOT NULL DEFAULT 'sfw', text TEXT NOT NULL DEFAULT '',
                                media TEXT NOT NULL DEFAULT '[]', parent INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, edited INTEGER NOT NULL DEFAULT 0,
                                status TEXT NOT NULL DEFAULT 'visible', mod_note TEXT NOT NULL DEFAULT '');
        CREATE INDEX IF NOT EXISTS idx_comm_feed ON comm_posts(rating, parent, status, id);
        CREATE INDEX IF NOT EXISTS idx_comm_author ON comm_posts(author, created);
        CREATE TABLE IF NOT EXISTS comm_reactions (post_id INTEGER NOT NULL, vrc_id TEXT NOT NULL, emoji TEXT NOT NULL, created INTEGER NOT NULL, PRIMARY KEY (post_id, vrc_id, emoji));
        CREATE TABLE IF NOT EXISTS comm_media (id TEXT PRIMARY KEY, owner TEXT NOT NULL, mime TEXT NOT NULL, size INTEGER NOT NULL, rating TEXT NOT NULL DEFAULT 'sfw',
                                status TEXT NOT NULL DEFAULT 'ok', created INTEGER NOT NULL);
        CREATE TABLE IF NOT EXISTS comm_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, reporter TEXT NOT NULL, reason TEXT NOT NULL, created INTEGER NOT NULL,
                                status TEXT NOT NULL DEFAULT 'open', resolver TEXT NOT NULL DEFAULT '', result TEXT NOT NULL DEFAULT '');
        CREATE TABLE IF NOT EXISTS comm_sanctions (vrc_id TEXT PRIMARY KEY, mute_until INTEGER NOT NULL DEFAULT 0, banned INTEGER NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT '',
                                by_id TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL DEFAULT 0);
        PRAGMA user_version = 11;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 12) {
        // Nexus-Privat-Chat (nexuschat.php): nur öffentliche Geräte-Schlüssel, Einmal-Pre-Keys und Chiffretexte
        $db->exec("
        CREATE TABLE IF NOT EXISTS chat_devices (device_id TEXT PRIMARY KEY, vrc_id TEXT NOT NULL, ik_dh TEXT NOT NULL, ik_sig TEXT NOT NULL, spk_id INTEGER NOT NULL DEFAULT 0,
                                spk_pub TEXT NOT NULL, spk_sig TEXT NOT NULL, created INTEGER NOT NULL, last_seen INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_chat_dev_user ON chat_devices(vrc_id);
        CREATE TABLE IF NOT EXISTS chat_opks (device_id TEXT NOT NULL, opk_id INTEGER NOT NULL, pub TEXT NOT NULL, PRIMARY KEY (device_id, opk_id));
        CREATE TABLE IF NOT EXISTS chat_inbox (id INTEGER PRIMARY KEY AUTOINCREMENT, to_device TEXT NOT NULL, to_uid TEXT NOT NULL, from_uid TEXT NOT NULL, from_device TEXT NOT NULL,
                                body TEXT NOT NULL, created INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS idx_chat_inbox ON chat_inbox(to_device, id);
        PRAGMA user_version = 12;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 13) {
        // Community-Profil (3.1.1): Steckbrief für alle (Geschlecht, Orientierung, Beziehung) + 18+-Steckbrief (nur Verified 18+ mit NSFW an)
        $db->exec("
        ALTER TABLE comm_profiles ADD COLUMN facts TEXT NOT NULL DEFAULT '{}';
        ALTER TABLE comm_profiles ADD COLUMN nsfw_facts TEXT NOT NULL DEFAULT '{}';
        PRAGMA user_version = 13;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 14) {
        // Community (3.2): NSFW-Beschreibungen zu Welten – eine je Person und Welt, nur Verified 18+ mit NSFW an
        $db->exec("
        CREATE TABLE IF NOT EXISTS comm_world_notes (world_id TEXT NOT NULL, author TEXT NOT NULL, text TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL, updated INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (world_id, author));
        CREATE INDEX IF NOT EXISTS idx_comm_wnotes ON comm_world_notes(world_id, updated);
        PRAGMA user_version = 14;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 15) {
        // Nexus-Chat 3.4: verschlüsselte Bilder (Chiffretext als Datei, Schlüssel nur in der E2E-Nachricht) – nur Absender + Empfänger dürfen laden
        $db->exec("
        CREATE TABLE IF NOT EXISTS chat_blobs (id TEXT PRIMARY KEY, owner TEXT NOT NULL, allow TEXT NOT NULL, size INTEGER NOT NULL, created INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS idx_chat_blobs_created ON chat_blobs(created);
        PRAGMA user_version = 15;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 16) {
        // 5.1: 18+ manuell durch einen Admin (z. B. nach eigener Prüfung) – mit Ablauf, Grund und wer es war
        $db->exec("
        ALTER TABLE nexus_accounts ADD COLUMN age_manual_until INTEGER NOT NULL DEFAULT 0;
        ALTER TABLE nexus_accounts ADD COLUMN age_manual_by TEXT NOT NULL DEFAULT '';
        ALTER TABLE nexus_accounts ADD COLUMN age_manual_note TEXT NOT NULL DEFAULT '';
        PRAGMA user_version = 16;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 17) {
        // 5.3: Community – Merken, Folgen, gelesen-Stand für „Antworten an mich“
        $db->exec("
        CREATE TABLE IF NOT EXISTS comm_saves (vrc_id TEXT NOT NULL, post_id INTEGER NOT NULL, created INTEGER NOT NULL, PRIMARY KEY (vrc_id, post_id));
        CREATE TABLE IF NOT EXISTS comm_follows (vrc_id TEXT NOT NULL, target TEXT NOT NULL, created INTEGER NOT NULL, PRIMARY KEY (vrc_id, target));
        CREATE INDEX IF NOT EXISTS idx_comm_follow_target ON comm_follows(target);
        CREATE TABLE IF NOT EXISTS comm_seen (vrc_id TEXT PRIMARY KEY, replies_seen INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_comm_parent ON comm_posts(parent, id);
        PRAGMA user_version = 17;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 18) {
        // 6.0 (18+): Profil-Anfragen (beidseitig) und Consent-Checks vor gemeinsamen Sessions
        $db->exec("
        CREATE TABLE IF NOT EXISTS comm_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, from_id TEXT NOT NULL, to_id TEXT NOT NULL, message TEXT NOT NULL DEFAULT '',
                                status TEXT NOT NULL DEFAULT 'pending', created INTEGER NOT NULL, expires INTEGER NOT NULL, answered INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_comm_req_to ON comm_requests(to_id, status);
        CREATE INDEX IF NOT EXISTS idx_comm_req_from ON comm_requests(from_id, status);
        CREATE TABLE IF NOT EXISTS comm_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, a_id TEXT NOT NULL, b_id TEXT NOT NULL, a_terms TEXT NOT NULL DEFAULT '{}', b_terms TEXT NOT NULL DEFAULT '{}',
                                status TEXT NOT NULL DEFAULT 'proposed', created INTEGER NOT NULL, ready INTEGER NOT NULL DEFAULT 0, ends INTEGER NOT NULL DEFAULT 0, ended INTEGER NOT NULL DEFAULT 0,
                                ended_by TEXT NOT NULL DEFAULT '', end_reason TEXT NOT NULL DEFAULT '');
        CREATE INDEX IF NOT EXISTS idx_comm_sess ON comm_sessions(a_id, b_id, status);
        PRAGMA user_version = 18;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 19) {   // 6.3: Profilbanner der Freunde (großes VRChat-Profilbild)
        $db->exec("CREATE TABLE IF NOT EXISTS friend_banners (user_id INTEGER NOT NULL, vrc_id TEXT NOT NULL, banner TEXT NOT NULL DEFAULT '', PRIMARY KEY (user_id, vrc_id));
                   PRAGMA user_version = 19;");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 20) {
        // 8.2 Web-Nexus (inc/modules/nexusplus.php): Puls-Verlauf vom Desktop-Client, Welt-Wunschliste,
        // 🔞 Spielzeug-Partner-Links (Ablauf, Obergrenze, Muster, Consent) mit Protokoll nur für die Beteiligten, Befehlsbremse
        $db->exec("
        CREATE TABLE IF NOT EXISTS web_heart (user_id INTEGER NOT NULL, ts INTEGER NOT NULL, bpm INTEGER NOT NULL, PRIMARY KEY (user_id, ts));
        CREATE TABLE IF NOT EXISTS web_wish (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, world_id TEXT NOT NULL, name TEXT NOT NULL DEFAULT '', image TEXT NOT NULL DEFAULT '',
                                author TEXT NOT NULL DEFAULT '', note TEXT NOT NULL DEFAULT '', prio INTEGER NOT NULL DEFAULT 1, tag TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL,
                                visited INTEGER NOT NULL DEFAULT 0, UNIQUE (user_id, world_id));
        CREATE TABLE IF NOT EXISTS toy_links (id TEXT PRIMARY KEY, owner TEXT NOT NULL, partner TEXT NOT NULL, cap INTEGER NOT NULL DEFAULT 50, patterns TEXT NOT NULL DEFAULT '[]',
                                surprise INTEGER NOT NULL DEFAULT 0, limits TEXT NOT NULL DEFAULT '', safeword TEXT NOT NULL DEFAULT '', status TEXT NOT NULL DEFAULT 'active',
                                accepted INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, expires INTEGER NOT NULL, ended INTEGER NOT NULL DEFAULT 0, last_used INTEGER NOT NULL DEFAULT 0, last_lv INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_toy_links_owner ON toy_links(owner, status);
        CREATE INDEX IF NOT EXISTS idx_toy_links_partner ON toy_links(partner, status);
        CREATE TABLE IF NOT EXISTS toy_log (id INTEGER PRIMARY KEY AUTOINCREMENT, link_id TEXT NOT NULL, owner TEXT NOT NULL, actor TEXT NOT NULL, ts INTEGER NOT NULL, cmd TEXT NOT NULL, detail TEXT NOT NULL DEFAULT '');
        CREATE INDEX IF NOT EXISTS idx_toy_log_link ON toy_log(link_id, id);
        CREATE INDEX IF NOT EXISTS idx_toy_log_ts ON toy_log(ts);
        CREATE TABLE IF NOT EXISTS toy_rate (vrc_id TEXT PRIMARY KEY, minute INTEGER NOT NULL, n INTEGER NOT NULL DEFAULT 0);
        PRAGMA user_version = 20;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 21) {
        // Nexus-Chat 8.3: Protokoll-Aushandlung + signal-v1 (libsignal, PQXDH) – nur öffentliche Schlüssel.
        // protos: Komma-Liste (leer = nur nexus-v1, alte Clients); sig_*: libsignal-Identität (an ik_sig gebunden), signierter Pre-Key und
        // Kyber-„Last-Resort“-Schlüssel als JSON; Einmal-Schlüssel in eigenen Tabellen (werden beim Ausliefern verbraucht)
        $db->exec("
        ALTER TABLE chat_devices ADD COLUMN protos TEXT NOT NULL DEFAULT '';
        ALTER TABLE chat_devices ADD COLUMN reg_id INTEGER NOT NULL DEFAULT 0;
        ALTER TABLE chat_devices ADD COLUMN sig_ik TEXT NOT NULL DEFAULT '';
        ALTER TABLE chat_devices ADD COLUMN sig_bind TEXT NOT NULL DEFAULT '';
        ALTER TABLE chat_devices ADD COLUMN sig_spk TEXT NOT NULL DEFAULT '';
        ALTER TABLE chat_devices ADD COLUMN sig_kyber TEXT NOT NULL DEFAULT '';
        CREATE TABLE IF NOT EXISTS chat_sig_opks (device_id TEXT NOT NULL, opk_id INTEGER NOT NULL, pub TEXT NOT NULL, PRIMARY KEY (device_id, opk_id));
        CREATE TABLE IF NOT EXISTS chat_kyber_keys (device_id TEXT NOT NULL, key_id INTEGER NOT NULL, pub TEXT NOT NULL, sig TEXT NOT NULL, PRIMARY KEY (device_id, key_id));
        PRAGMA user_version = 21;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 22) {
        // 9.4 Sicherheit: Altersfreigabe nur noch über das eigene Webseiten-Profil (age_src = 'web'), Fehlversuche beim
        // Verknüpfungs-Code, Kontakte für die peer-Abfrage (nur Personen mit echtem Bezug). Alte Freigaben (Selbstauskunft der App
        // bzw. manuell) gelten nicht mehr: sie werden auf „neu bestätigen“ gesetzt, der alte Stand bleibt in age_old lesbar.
        $db->exec("
        ALTER TABLE nexus_accounts ADD COLUMN age_src TEXT NOT NULL DEFAULT '';
        ALTER TABLE nexus_accounts ADD COLUMN age_old TEXT NOT NULL DEFAULT '';
        ALTER TABLE nexus_codes ADD COLUMN tries INTEGER NOT NULL DEFAULT 0;
        CREATE TABLE IF NOT EXISTS nexus_contacts (a TEXT NOT NULL, b TEXT NOT NULL, kind TEXT NOT NULL, ts INTEGER NOT NULL, PRIMARY KEY (a, b, kind));
        CREATE INDEX IF NOT EXISTS idx_nexus_contacts_b ON nexus_contacts(b, a);
        UPDATE nexus_accounts SET age_old = age_status WHERE age_until > 0;
        UPDATE nexus_accounts SET age_until = 0, nsfw_on = 0, age_manual_until = 0, age_status = 'neu bestätigen' WHERE age_src <> 'web';
        PRAGMA user_version = 22;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 23) {
        // 9.5 Chaträume (inc/modules/rooms.php): Server (GhostNode = 0 oder Community-Raum aus spaces.php) → Kategorien → Kanäle,
        // Rollen mit Rechte-Bits, Kanal-Ausnahmen, Sanktionen, Anheftungen, Protokoll, 🔒 verschlüsselte Kanäle (nur Chiffretext).
        // Der bisherige Feed wird Kanal „#allgemein“ im GhostNode-Server (room_id 0 = alle alten Beiträge, nichts wird umgeschrieben). Nur Zusätze.
        $db->exec("
        ALTER TABLE comm_posts ADD COLUMN room_id INTEGER NOT NULL DEFAULT 0;
        ALTER TABLE comm_posts ADD COLUMN mentions TEXT NOT NULL DEFAULT '';
        CREATE INDEX IF NOT EXISTS idx_comm_room ON comm_posts(room_id, parent, status, id);
        CREATE TABLE IF NOT EXISTS comm_rooms (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL, topic TEXT NOT NULL DEFAULT '',
                                kind TEXT NOT NULL DEFAULT 'public', space_id INTEGER NOT NULL DEFAULT 0, category_id INTEGER NOT NULL DEFAULT 0, ctype TEXT NOT NULL DEFAULT 'text',
                                enc INTEGER NOT NULL DEFAULT 0, legacy INTEGER NOT NULL DEFAULT 0, slow INTEGER NOT NULL DEFAULT 0, pinned INTEGER NOT NULL DEFAULT 0,
                                sort INTEGER NOT NULL DEFAULT 0, archived INTEGER NOT NULL DEFAULT 0, by_id TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_comm_rooms_space ON comm_rooms(space_id);
        CREATE TABLE IF NOT EXISTS comm_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, server_id INTEGER NOT NULL, name TEXT NOT NULL, position INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_comm_categories ON comm_categories(server_id);
        CREATE TABLE IF NOT EXISTS comm_roles (id INTEGER PRIMARY KEY AUTOINCREMENT, server_id INTEGER NOT NULL, name TEXT NOT NULL, color TEXT NOT NULL DEFAULT '',
                                position INTEGER NOT NULL DEFAULT 0, perms INTEGER NOT NULL DEFAULT 0, everyone INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_comm_roles ON comm_roles(server_id);
        CREATE TABLE IF NOT EXISTS comm_role_members (server_id INTEGER NOT NULL, role_id INTEGER NOT NULL, vrc_id TEXT NOT NULL, PRIMARY KEY (role_id, vrc_id));
        CREATE INDEX IF NOT EXISTS idx_comm_role_members ON comm_role_members(server_id, vrc_id);
        CREATE TABLE IF NOT EXISTS comm_overwrites (room_id INTEGER NOT NULL, ttype TEXT NOT NULL, target TEXT NOT NULL, allow_bits INTEGER NOT NULL DEFAULT 0, deny_bits INTEGER NOT NULL DEFAULT 0,
                                PRIMARY KEY (room_id, ttype, target));
        CREATE TABLE IF NOT EXISTS comm_srv_sanctions (server_id INTEGER NOT NULL, vrc_id TEXT NOT NULL, mute_until INTEGER NOT NULL DEFAULT 0, banned INTEGER NOT NULL DEFAULT 0,
                                note TEXT NOT NULL DEFAULT '', by_id TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (server_id, vrc_id));
        CREATE TABLE IF NOT EXISTS comm_room_seen (room_id INTEGER NOT NULL, vrc_id TEXT NOT NULL, at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (room_id, vrc_id));
        CREATE INDEX IF NOT EXISTS idx_comm_room_seen ON comm_room_seen(room_id, at);
        CREATE TABLE IF NOT EXISTS comm_pins (room_id INTEGER NOT NULL, ref TEXT NOT NULL, by_id TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (room_id, ref));
        CREATE TABLE IF NOT EXISTS comm_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, server_id INTEGER NOT NULL, actor TEXT NOT NULL, action TEXT NOT NULL, target TEXT NOT NULL DEFAULT '',
                                detail TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_comm_audit ON comm_audit(server_id, id);
        CREATE TABLE IF NOT EXISTS comm_room_enc (id INTEGER PRIMARY KEY AUTOINCREMENT, room_id INTEGER NOT NULL, author TEXT NOT NULL, device TEXT NOT NULL, mid TEXT NOT NULL,
                                env TEXT NOT NULL, size INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'visible');
        CREATE INDEX IF NOT EXISTS idx_comm_room_enc ON comm_room_enc(room_id, id);
        CREATE INDEX IF NOT EXISTS idx_comm_room_enc_author ON comm_room_enc(author);
        CREATE TABLE IF NOT EXISTS comm_room_enc_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, room_id INTEGER NOT NULL, enc_id INTEGER NOT NULL, reporter TEXT NOT NULL, author TEXT NOT NULL,
                                reason TEXT NOT NULL DEFAULT '', plaintext TEXT NOT NULL DEFAULT '', verdict TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'open', resolver TEXT NOT NULL DEFAULT '');
        PRAGMA user_version = 23;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 24) {
        // Besitzerin 2026-12-11 „Mit GhostID verbinden“: Geräte-Tokens merken, über welche GhostID sie entstanden sind (gn_uid),
        // damit Trennen/Sperren/Lösen sie widerruft. Alte Geräte behalten 0 (bleiben gültig). Nur Zusatz, idempotent.
        if (!in_array('gn_uid', db_columns($db, 'nexus_devices'), true)) $db->exec('ALTER TABLE nexus_devices ADD COLUMN gn_uid INTEGER NOT NULL DEFAULT 0');
        $db->exec("
        CREATE INDEX IF NOT EXISTS idx_nexus_dev_gn ON nexus_devices(gn_uid);
        PRAGMA user_version = 24;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 25) {
        // 9.9 📸 Foto-Alben, Ende-zu-Ende verschlüsselt (inc/modules/albums.php): die Webseite speichert nur Chiffretext + Größe, Zeit, Album.
        // Nur neue Tabellen, idempotent (IF NOT EXISTS) – nichts Bestehendes wird angefasst. (Noch unveröffentlicht: Spalten mhash/accepted/size/resolved
        // nach der Krypto-Prüfung direkt in Migration 25 ergänzt – es gibt keine Live-Daten.)
        $db->exec("
        CREATE TABLE IF NOT EXISTS album_albums (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, kind TEXT NOT NULL DEFAULT 'friends', owner TEXT NOT NULL,
                                club_id INTEGER NOT NULL DEFAULT 0, event_id INTEGER NOT NULL DEFAULT 0, gen INTEGER NOT NULL DEFAULT 0, mhash TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'active');
        CREATE INDEX IF NOT EXISTS idx_album_owner ON album_albums(owner);
        CREATE INDEX IF NOT EXISTS idx_album_event ON album_albums(event_id);
        CREATE TABLE IF NOT EXISTS album_members (album_id INTEGER NOT NULL, vrc_id TEXT NOT NULL, added INTEGER NOT NULL DEFAULT 0, accepted INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (album_id, vrc_id));
        CREATE INDEX IF NOT EXISTS idx_album_members_vrc ON album_members(vrc_id);
        CREATE TABLE IF NOT EXISTS album_photos (id INTEGER PRIMARY KEY AUTOINCREMENT, album_id INTEGER NOT NULL, pid TEXT NOT NULL, kid TEXT NOT NULL, author TEXT NOT NULL, device TEXT NOT NULL,
                                meta TEXT NOT NULL DEFAULT '', size INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'active');
        CREATE INDEX IF NOT EXISTS idx_album_photos ON album_photos(album_id, id);
        CREATE INDEX IF NOT EXISTS idx_album_photos_author ON album_photos(author, status);
        CREATE TABLE IF NOT EXISTS album_reports (id INTEGER PRIMARY KEY AUTOINCREMENT, album_id INTEGER NOT NULL, photo_id INTEGER NOT NULL, reporter TEXT NOT NULL, author TEXT NOT NULL,
                                reason TEXT NOT NULL DEFAULT '', sha TEXT NOT NULL DEFAULT '', mime TEXT NOT NULL DEFAULT '', size INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, status TEXT NOT NULL DEFAULT 'open', resolver TEXT NOT NULL DEFAULT '', resolved INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_album_reports ON album_reports(album_id, status);
        PRAGMA user_version = 25;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 26) {
        // (Nummer 26: Migration 25 gehört zu Paket B „Foto-Alben“ – beim Zusammenführen muss der Block „< 25“ in dieser Datei VOR diesem stehen.)
        // 9.9 Nachrichten an VRChat-Nutzer ohne Nexus (nexuschat.php a=wait_*): der Server merkt sich NUR „A wartet auf B“ – nie Inhalt.
        // Die Nachricht bleibt verschlüsselt auf dem Gerät des Absenders und geht erst E2E raus, wenn B über GhostID verbunden ist und annimmt.
        // state: wait (offen) · ok (angenommen, acc_gn = GhostID, das angenommen hat) · no (abgelehnt/blockiert – Absender sieht weiter „wartet“).
        // chat_blocks: wer wen blockiert (gilt auch für normale Chat-Nachrichten). Nur Zusätze, idempotent.
        $db->exec("
        CREATE TABLE IF NOT EXISTS chat_wait (id INTEGER PRIMARY KEY AUTOINCREMENT, from_uid TEXT NOT NULL, to_uid TEXT NOT NULL, state TEXT NOT NULL DEFAULT 'wait',
                                acc_gn INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, expires INTEGER NOT NULL, decided INTEGER NOT NULL DEFAULT 0,
                                sender_dropped INTEGER NOT NULL DEFAULT 0);
        CREATE UNIQUE INDEX IF NOT EXISTS idx_chat_wait_pair ON chat_wait(from_uid, to_uid);
        CREATE INDEX IF NOT EXISTS idx_chat_wait_to ON chat_wait(to_uid, state);
        CREATE INDEX IF NOT EXISTS idx_chat_wait_exp ON chat_wait(expires);
        CREATE TABLE IF NOT EXISTS chat_blocks (owner TEXT NOT NULL, blocked TEXT NOT NULL, reported INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL, PRIMARY KEY (owner, blocked));
        CREATE TABLE IF NOT EXISTS chat_wait_rate (k TEXT PRIMARY KEY, day INTEGER NOT NULL, n INTEGER NOT NULL DEFAULT 0);
    ");
        // sender_dropped = 1: Absender hat einen Grabstein (abgelehnt/blockiert) zurückgezogen – für ihn sieht es aus wie gelöscht
        if (!in_array('sender_dropped', db_columns($db, 'chat_wait'), true)) $db->exec('ALTER TABLE chat_wait ADD COLUMN sender_dropped INTEGER NOT NULL DEFAULT 0');
        // Chat-Geräte merken, über welche GhostID (Geräte-Token) sie angemeldet wurden – Warte-Zustellung nur an Geräte des annehmenden Kontos.
        // Alte Geräte behalten 0 (normaler Chat unverändert). Nur Zusatz, idempotent.
        if (!in_array('gn_uid', db_columns($db, 'chat_devices'), true)) $db->exec('ALTER TABLE chat_devices ADD COLUMN gn_uid INTEGER NOT NULL DEFAULT 0');
        $db->exec("
        CREATE INDEX IF NOT EXISTS idx_chat_dev_gn ON chat_devices(gn_uid);
        PRAGMA user_version = 26;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 27) {
        // Chat-Paket 1 (docs/chat-events.md): chat_eph = flüchtige Ereignisse („schreibt gerade …“) – nur Chiffretext, höchstens 20 s, nur an
        // gerade aktive Geräte, einmal ausgeliefert und dann gelöscht (nie im 30-Tage-Briefkasten). chat_mentions = „A hat B erwähnt“ ohne Inhalt,
        // ohne Gruppe, nur für die Benachrichtigung (Aufgabe vrcpush), höchstens 7 Tage. Nur neue Tabellen, idempotent.
        $db->exec("
        CREATE TABLE IF NOT EXISTS chat_eph (id INTEGER PRIMARY KEY AUTOINCREMENT, to_device TEXT NOT NULL, from_uid TEXT NOT NULL, from_device TEXT NOT NULL,
                                body TEXT NOT NULL, created INTEGER NOT NULL, expires INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS idx_chat_eph_dev ON chat_eph(to_device, id);
        CREATE INDEX IF NOT EXISTS idx_chat_eph_exp ON chat_eph(expires);
        CREATE TABLE IF NOT EXISTS chat_mentions (id INTEGER PRIMARY KEY AUTOINCREMENT, to_uid TEXT NOT NULL, from_uid TEXT NOT NULL, created INTEGER NOT NULL, sent INTEGER NOT NULL DEFAULT 0);
        CREATE INDEX IF NOT EXISTS idx_chat_mentions_to ON chat_mentions(to_uid, created);
        PRAGMA user_version = 27;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 28) {
        // 🔞 comm_posts.rated_by_mod: die Einstufung „nsfw“ stammt nicht von der Person selbst (1 = von der Moderation umgestuft, 2 = Altbestand,
        // bei dem das nicht mehr feststellbar ist). Solche Beiträge erscheinen nie in der gemeinsamen 18+-Ansicht (inc/modules/gwfeed.php).
        // Bestand: aus den Protokollzeilen der Umstufung (Beitrag und Antworten); Beiträge, die älter sind als die Protokoll-Frist (400 Tage,
        // nw_cleanup), könnten ihre Zeile schon verloren haben → unklar. Nur Zusatz, idempotent.
        if (!in_array('rated_by_mod', db_columns($db, 'comm_posts'), true)) {
            try { $db->exec('ALTER TABLE comm_posts ADD COLUMN rated_by_mod INTEGER NOT NULL DEFAULT 0'); }
            catch (Throwable $e) { if (!in_array('rated_by_mod', db_columns($db, 'comm_posts'), true)) throw $e; }   // zwei Aufrufe gleichzeitig: der andere war schneller
        }
        $ids = [];
        $st = $db->query("SELECT detail FROM warn_log WHERE action = 'Mod: als NSFW umgestuft'");
        while (($d = $st->fetchColumn()) !== false) if (preg_match('/^#([1-9]\d{0,17})/', (string)$d, $m)) $ids[(int)$m[1]] = true;
        $st->closeCursor();
        foreach (array_chunk(array_keys($ids), 400) as $c) foreach (['id', 'parent'] as $col)   // getrennt, damit beide Indizes greifen (große Tabellen)
            $db->prepare("UPDATE comm_posts SET rated_by_mod = 1 WHERE $col IN (" . implode(',', array_fill(0, count($c), '?')) . ')')->execute($c);
        $db->prepare("UPDATE comm_posts SET rated_by_mod = 2 WHERE rating = 'nsfw' AND rated_by_mod = 0 AND created < ?")->execute([time() - 400 * 86400]);
        $db->exec('PRAGMA user_version = 28');
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 29) {
        // GhostCommunity E5: verschlüsselter Chat im Browser (inc/modules/gcchat.php). Nur Zusätze, idempotent; bestehende App-Geräte: kind ''.
        // chat_devices: kind 'web' = Browser · inst = Prüfsumme der Instanz-Kennung · seq = höchster Sendezähler · shared = geteiltes Gerät (24 h)
        //   · cert_* = Geräte-Zertifikat · sent = Prüfsumme + Zahl der letzten Sendung (Wiederholung nach verlorener Antwort) · opk_top = höchste je
        //   gespeicherte Einmal-Schlüssel-Nummer (Browser) · gone = App versteht „entfernt“ (410). chat_dev_gone = entfernte Geräte (melden sich nie selbst neu an). gcc_backup / gcc_pair: nur versiegelt.
        $have = db_columns($db, 'chat_devices');
        foreach (['kind' => "TEXT NOT NULL DEFAULT ''", 'inst' => "TEXT NOT NULL DEFAULT ''", 'seq' => 'INTEGER NOT NULL DEFAULT 0', 'shared' => 'INTEGER NOT NULL DEFAULT 0',
                  'cert_by' => "TEXT NOT NULL DEFAULT ''", 'cert_sig' => "TEXT NOT NULL DEFAULT ''", 'cert_at' => 'INTEGER NOT NULL DEFAULT 0',
                  'sent' => "TEXT NOT NULL DEFAULT ''", 'opk_top' => 'INTEGER NOT NULL DEFAULT 0', 'gone' => 'INTEGER NOT NULL DEFAULT 0'] as $col => $def) {
            if (in_array($col, $have, true)) continue;
            try { $db->exec("ALTER TABLE chat_devices ADD COLUMN $col $def"); }
            catch (Throwable $e) { if (!in_array($col, db_columns($db, 'chat_devices'), true)) throw $e; }   // zwei Aufrufe gleichzeitig: der andere war schneller
        }
        $db->exec("
        CREATE TABLE IF NOT EXISTS chat_dev_gone (device_id TEXT NOT NULL, vrc_id TEXT NOT NULL, at INTEGER NOT NULL, kind TEXT NOT NULL DEFAULT '', PRIMARY KEY (device_id, vrc_id));
        CREATE TABLE IF NOT EXISTS gcc_backup (user_id INTEGER NOT NULL, device_id TEXT NOT NULL, vrc_id TEXT NOT NULL, ver INTEGER NOT NULL, data TEXT NOT NULL,
                                created INTEGER NOT NULL, updated INTEGER NOT NULL, PRIMARY KEY (user_id, device_id));
        CREATE INDEX IF NOT EXISTS idx_gcc_backup_vrc ON gcc_backup(vrc_id);
        CREATE TABLE IF NOT EXISTS gcc_pair (pid TEXT PRIMARY KEY, vrc_id TEXT NOT NULL, app_device TEXT NOT NULL, state INTEGER NOT NULL DEFAULT 0,
                                m1 TEXT NOT NULL DEFAULT '', m2 TEXT NOT NULL DEFAULT '', m3 TEXT NOT NULL DEFAULT '', m4 TEXT NOT NULL DEFAULT '', m5 TEXT NOT NULL DEFAULT '',
                                created INTEGER NOT NULL, expires INTEGER NOT NULL);
        CREATE INDEX IF NOT EXISTS idx_gcc_pair_vrc ON gcc_pair(vrc_id);
        CREATE INDEX IF NOT EXISTS idx_gcc_pair_exp ON gcc_pair(expires);
        PRAGMA user_version = 29;
    ");
    }
    if ((int)$db->query('PRAGMA user_version')->fetchColumn() < 30) {
        // Browser-Chat: Größe der Sicherung als eigene Spalte (Listen lesen den bis 2 MB großen Block nie). Altbestand: 0, beim ersten Gebrauch nachgetragen.
        if (!in_array('size', db_columns($db, 'gcc_backup'), true)) {
            try { $db->exec('ALTER TABLE gcc_backup ADD COLUMN size INTEGER NOT NULL DEFAULT 0'); }
            catch (Throwable $e) { if (!in_array('size', db_columns($db, 'gcc_backup'), true)) throw $e; }
        }
        $db->exec('PRAGMA user_version = 30');
    }
}

// ---------- Verschlüsselung der Sitzungs-Cookies ----------

function vrc_encrypt(array $data): string {
    return crypto_encrypt('vrc', $data);
}

function vrc_decrypt(string $s): array {
    $d = crypto_decrypt('vrc', $s);
    return is_array($d) ? $d : [];
}

// ---------- HTTP ----------

function vrc_api_base(): string {
    return rtrim(setting('vrc_api_base', VRC_API_DEFAULT), '/');
}

function vrc_user_agent(): string {
    $ua = trim(setting('vrc_user_agent', ''));
    return $ua !== '' ? $ua : 'GhostNode-VRCNexus/3.0';
}

/**
 * Anfrage an die VRChat-API. $cookies wird um neue Set-Cookie-Werte ergänzt.
 * Rückgabe: [HTTP-Code, JSON (Array) oder null]
 */
function vrc_http(array &$cookies, string $method, string $path, array $query = [], $body = null, array $headers = []): array {
    if (!function_exists('curl_init')) throw new RuntimeException('Auf dem Server fehlt die PHP-Erweiterung cURL.');
    $url = vrc_api_base() . $path . ($query ? '?' . http_build_query($query) : '');
    $headers[] = 'Accept: application/json';
    $jar = [];
    foreach ($cookies as $k => $v) if ($v !== '') $jar[] = $k . '=' . $v;
    if ($jar) $headers[] = 'Cookie: ' . implode('; ', $jar);
    if ($body !== null) $headers[] = 'Content-Type: application/json';
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_USERAGENT => vrc_user_agent(),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_ENCODING => '',
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$cookies) {
            if (preg_match('/^set-cookie:\s*(auth|twoFactorAuth)=([^;]*)/i', $line, $m)) $cookies[$m[1]] = $m[2];
            return strlen($line);
        },
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) throw new RuntimeException('VRChat ist nicht erreichbar (' . $err . '). Blockiert der Hoster ausgehende Verbindungen?');
    $json = json_decode((string)$raw, true);
    return [$code, is_array($json) ? $json : null];
}

function vrc_error_text(int $code, ?array $json): string {
    $msg = $json['error']['message'] ?? ($json['message'] ?? '');
    $msg = trim(is_string($msg) ? $msg : json_encode($msg), "\" ");
    $hints = [401 => 'Nicht (mehr) angemeldet.', 403 => 'Keine Berechtigung dafür.', 404 => 'Nicht gefunden.', 429 => 'Zu viele Anfragen – VRChat bremst gerade. Bitte kurz warten.',
              500 => 'Fehler bei VRChat.', 502 => 'VRChat ist gerade überlastet.', 503 => 'VRChat ist gerade nicht verfügbar.'];
    return ($hints[$code] ?? 'Fehler ' . $code . '.') . ($msg !== '' ? ' (' . $msg . ')' : '');
}

// ---------- Anmeldung ----------

/** Schritt 1: Benutzername + Passwort. Liefert ['user' => …] oder ['need2fa' => [...], 'cookies' => …] */
function vrc_login(string $username, string $password): array {
    $cookies = [];
    [$code, $json] = vrc_http($cookies, 'GET', '/auth/user', [], null, ['Authorization: Basic ' . base64_encode(rawurlencode($username) . ':' . rawurlencode($password))]);
    if ($code === 401) throw new RuntimeException('VRChat: Benutzername/E-Mail oder Passwort falsch.');
    if ($code === 429) throw new RuntimeException('VRChat: Zu viele Anmeldeversuche – bitte einige Minuten warten.');
    if ($code !== 200 || !$json) throw new RuntimeException('VRChat-Anmeldung fehlgeschlagen: ' . vrc_error_text($code, $json));
    if (empty($cookies['auth'])) throw new RuntimeException('VRChat hat kein Sitzungs-Cookie geschickt – bitte später erneut versuchen.');
    if (!empty($json['requiresTwoFactorAuth'])) return ['need2fa' => array_values((array)$json['requiresTwoFactorAuth']), 'cookies' => $cookies];
    return ['user' => $json, 'cookies' => $cookies];
}

/** Schritt 2: 2FA-Code prüfen (totp = Authenticator-App, otp = Wiederherstellungscode, emailOtp = Code aus der E-Mail) */
function vrc_verify_2fa(array &$cookies, string $type, string $code): array {
    $paths = ['totp' => '/auth/twofactorauth/totp/verify', 'otp' => '/auth/twofactorauth/otp/verify', 'emailOtp' => '/auth/twofactorauth/emailotp/verify'];
    if (!isset($paths[$type])) throw new RuntimeException('Unbekannte 2FA-Art.');
    $code = preg_replace('/\s+/', '', $code);
    [$st, $json] = vrc_http($cookies, 'POST', $paths[$type], [], ['code' => $code]);
    if ($st === 429) throw new RuntimeException('Zu viele Versuche – bitte kurz warten.');
    if ($st !== 200 || empty($json['verified'])) throw new RuntimeException('Der Code stimmt nicht (oder ist abgelaufen). Bitte erneut versuchen.');
    [$st, $user] = vrc_http($cookies, 'GET', '/auth/user');
    if ($st !== 200 || empty($user['id'])) throw new RuntimeException('Anmeldung nach 2FA fehlgeschlagen: ' . vrc_error_text($st, $user));
    return $user;
}

/** Meldung, wenn ein VRChat-Konto schon an einer anderen GhostID hängt (Besitzerin 2026-12-11: pro VRChat-Konto eine Verbindung) */
const VRC_TAKEN_MSG = 'Dieses VRChat-Konto ist schon mit einer anderen GhostID verbunden. Pro VRChat-Konto ist nur eine GhostID möglich – melde dich mit jenem Konto an und trenne dort die Verbindung, oder wende dich an das Team.';
/** Dashboard-Benutzer, die mit dieser VRChat-ID verbunden sind (Groß/Kleinschreibung egal; Altbestand kann mehrere haben) */
function vrc_users_for(string $vrc_id): array {
    $vrc_id = strtolower(trim($vrc_id));
    if ($vrc_id === '') return [];
    $st = vrc_db()->prepare('SELECT user_id FROM accounts WHERE LOWER(vrc_id) = ? ORDER BY user_id');
    $st->execute([$vrc_id]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}
/** Altbestand: VRChat-IDs, die an mehr als einer GhostID hängen → [vrc_id => [user_id, …]] (für die Verwaltung) */
function vrc_duplicates(): array {
    $out = [];
    foreach (vrc_db()->query('SELECT LOWER(vrc_id) AS v, user_id FROM accounts WHERE LOWER(vrc_id) IN (SELECT LOWER(vrc_id) FROM accounts GROUP BY LOWER(vrc_id) HAVING COUNT(*) > 1) ORDER BY LOWER(vrc_id), user_id')->fetchAll(PDO::FETCH_ASSOC) as $r)
        $out[(string)$r['v']][] = (int)$r['user_id'];
    return $out;
}

function vrc_save_account(int $uid, array $user, array $cookies): void {
    // Besitzerin 2026-12-11: eine GhostID je VRChat-Konto – hängt die ID schon an einem ANDEREN Konto, nichts überschreiben
    $vid = (string)($user['id'] ?? '');
    if (array_diff(vrc_users_for($vid), [$uid])) throw new RuntimeException(VRC_TAKEN_MSG);
    $st = vrc_db()->prepare('SELECT * FROM accounts WHERE user_id = ?');
    $st->execute([$uid]);
    $prevRow = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $st->closeCursor();
    $prev = $prevRow ? (string)$prevRow['vrc_id'] : '';
    vrc_db()->prepare('INSERT INTO accounts (user_id, vrc_id, display_name, avatar, cookies, me_json, connected_at) VALUES (?, ?, ?, ?, ?, ?, ?)
                       ON CONFLICT(user_id) DO UPDATE SET vrc_id = excluded.vrc_id, display_name = excluded.display_name, avatar = excluded.avatar,
                       cookies = excluded.cookies, me_json = excluded.me_json, connected_at = excluded.connected_at, last_error = \'\'')
            ->execute([$uid, $vid, $user['displayName'] ?? '', vrc_user_image($user), vrc_encrypt($cookies), json_encode(vrc_me_slim($user), JSON_UNESCAPED_UNICODE), time()]);
    if (($GLOBALS['__vrc_save_race'] ?? null) instanceof Closure) ($GLOBALS['__vrc_save_race'])($vid);   // Test-Haken (nur Tests, nie auf dem Server gesetzt): gleichzeitiges Speichern nachstellen
    // Rennen schließen: hat ein anderes Konto dieselbe ID gleichzeitig gespeichert, die eigene Zeile zurücknehmen (alten Stand wiederherstellen).
    // Im ungünstigsten Fall nehmen beide zurück und versuchen es neu – nie bleiben zwei Konten an einer ID.
    if (array_diff(vrc_users_for($vid), [$uid])) {
        if ($prevRow) {
            $cols = array_keys($prevRow);
            vrc_db()->prepare('UPDATE accounts SET ' . implode(', ', array_map(fn($c) => $c . ' = ?', $cols)) . ' WHERE user_id = ?')->execute(array_merge(array_values($prevRow), [$uid]));
        } else vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
        throw new RuntimeException(VRC_TAKEN_MSG);
    }
    // Anderes VRChat-Konto: auch Abgleich-Zeiten, eigener Ort und Favoritengruppen gehören zum alten
    if ($prev !== '' && strtolower($prev) !== strtolower($vid)) vrc_db()->prepare("UPDATE accounts SET last_sync = 0, last_offline = 0, my_location = '', fav_groups = '{}' WHERE user_id = ?")->execute([$uid]);
    // Anderes VRChat-Konto als vorher? Dann alte Freunde/Verlauf nicht vermischen – und über GhostID verbundene Nexus-Geräte des alten widerrufen
    $known = vrc_db()->prepare('SELECT COUNT(*) FROM friends WHERE user_id = ?');
    $known->execute([$uid]);
    if (($prev && $prev !== $vid) || (!$prev && (int)$known->fetchColumn() > 0 && setting('vrc_last_' . $uid) !== $vid)) {
        foreach (['friends', 'feed', 'notes'] as $t) vrc_db()->prepare("DELETE FROM $t WHERE user_id = ?")->execute([$uid]);
    }
    if ($prev !== '' && strtolower($prev) !== strtolower($vid)) vrc_nexus_revoke_gn($uid, $prev);
    // Verbindungs-Geschichte (für Sperren über alle Kennungen, nc_person_ids): die bisherige bzw. zuletzt verbundene VRChat-ID bleibt dem Konto
    // zugeordnet, bevor vrc_last_<Konto> überschrieben wird – sonst wäre „VRChat-Konto wechseln, dann trennen“ eine Bann-Umgehung
    foreach (array_unique([strtolower($prev), strtolower(setting('vrc_last_' . $uid))]) as $old) if ($old !== '' && $old !== strtolower($vid)) vrc_link_history_note($uid, $old);
    set_setting('vrc_last_' . $uid, $vid);
    if (strtolower($prev) !== strtolower($vid)) vrc_consent_changed($uid);
    // Verkaufsrecht (marktverkauf.php): die Anmelde-Antwort ist /auth/user – Abzeichen gleich mitnehmen, kein zusätzlicher Aufruf
    if (is_array($user['badges'] ?? null)) { try { require_once __DIR__ . '/marktverkauf.php'; msl_record($uid, $vid, $user); } catch (Throwable $e) { error_log('msl_record: ' . $e->getMessage()); } }
}

/** gid_merges (ghostid.php: Sicherung beim Zusammenführen gn_<Konto> → VRChat-ID; zugleich Verbindungs-Geschichte) – bei Bedarf angelegt */
function vrc_gid_merges_schema(): void {
    static $done = [];
    $db = vrc_db(); $k = spl_object_id($db);
    if (isset($done[$k])) return;
    $db->exec('CREATE TABLE IF NOT EXISTS gid_merges (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, gn_id TEXT NOT NULL, vrc_id TEXT NOT NULL, at INTEGER NOT NULL, snapshot TEXT NOT NULL)');
    $done[$k] = true;
}
/** Frühere Verbindung Konto ↔ VRChat-ID festhalten (Zeile in gid_merges ohne Daten, snapshot {"verbindung":"frueher"}); nur einmal je Paar */
function vrc_link_history_note(int $uid, string $vid): void {
    $vid = strtolower(trim($vid));
    if ($uid <= 0 || $vid === '') return;
    vrc_gid_merges_schema();
    $st = vrc_db()->prepare('SELECT COUNT(*) FROM gid_merges WHERE user_id = ? AND LOWER(vrc_id) = ?'); $st->execute([$uid, $vid]); $n = (int)$st->fetchColumn(); $st->closeCursor();
    if ($n === 0) vrc_db()->prepare('INSERT INTO gid_merges (user_id, gn_id, vrc_id, at, snapshot) VALUES (?, ?, ?, ?, ?)')->execute([$uid, 'gn_' . $uid, $vid, time(), '{"verbindung":"frueher"}']);
}

/**
 * Nexus-Geräte widerrufen, die über „Mit GhostID verbinden“ mit dieser GhostID entstanden sind (gn_uid) – bei Trennen
 * von VRChat, Lösen einer doppelten Verbindung, Sperren/Löschen des Kontos. $vid leer = alle VRChat-IDs dieses Kontos.
 * Alte Geräte (gn_uid = 0, früher über die Bio verbunden) bleiben. → Anzahl widerrufen
 */
function vrc_nexus_revoke_gn(int $uid, string $vid = ''): int {
    if ($uid <= 0) return 0;
    try {
        $st = $vid === '' ? vrc_db()->prepare('DELETE FROM nexus_devices WHERE gn_uid = ?') : vrc_db()->prepare('DELETE FROM nexus_devices WHERE gn_uid = ? AND LOWER(vrc_id) = ?');
        $st->execute($vid === '' ? [$uid] : [$uid, strtolower($vid)]);
        $n = $st->rowCount();
        // 9.9: Chat-Geräte, die über diese GhostID angemeldet wurden, verlieren ebenfalls ihre Gültigkeit (Warte-Zustellung, Briefkasten)
        try {
            $cd = $vid === '' ? vrc_db()->prepare('SELECT device_id FROM chat_devices WHERE gn_uid = ?') : vrc_db()->prepare('SELECT device_id FROM chat_devices WHERE gn_uid = ? AND LOWER(vrc_id) = ?');
            $cd->execute($vid === '' ? [$uid] : [$uid, strtolower($vid)]);
            foreach ($cd->fetchAll(PDO::FETCH_COLUMN) as $dev)
                foreach (['chat_opks WHERE device_id', 'chat_sig_opks WHERE device_id', 'chat_kyber_keys WHERE device_id', 'chat_inbox WHERE to_device', 'chat_eph WHERE to_device', 'gcc_pair WHERE app_device', 'chat_devices WHERE device_id'] as $t) vrc_db()->prepare('DELETE FROM ' . $t . ' = ?')->execute([$dev]);
        } catch (Throwable $e) { /* Chat-Tabellen fehlen */ }
    } catch (Throwable $e) { error_log('vrc_nexus_revoke_gn: ' . $e->getMessage()); return 0; }
    if ($n > 0 && function_exists('audit')) audit('Nexus: Geräte widerrufen (GhostNode-Verbindung)', 'Konto #' . $uid . ($vid !== '' ? ' · ' . strtolower($vid) : '') . ' · ' . $n . ' Gerät(e)', 'security');
    return $n;
}

function vrc_account(int $uid): ?array {
    $st = vrc_db()->prepare('SELECT * FROM accounts WHERE user_id = ?');
    $st->execute([$uid]);
    $a = $st->fetch();
    if (!$a) return null;
    $a['cookie_jar'] = vrc_decrypt($a['cookies']);
    $a['me'] = json_decode($a['me_json'], true) ?: [];
    return $a;
}

/** Meldung bei abgelaufener VRChat-Sitzung (die Zuordnung GhostID ↔ VRChat-ID bleibt) */
const VRC_RELOGIN_MSG = 'Die VRChat-Sitzung ist abgelaufen – bitte bei VRChat neu anmelden.';
/**
 * Darf mit diesem Konto (vrc_account) bei VRChat abgefragt werden? „Zeile vorhanden“ heißt nur: GhostID und VRChat-ID sind verbunden.
 * Eine abgelaufene Sitzung hat keine Cookies mehr (accounts.cookies = '').
 */
function vrc_session_ok(?array $acc): bool { return $acc !== null && !empty($acc['cookie_jar']); }
/**
 * Abgelaufene Sitzung verwerfen: nur die Cookies löschen, die Zuordnung bleibt. Ausnahme: hängt die VRChat-ID an mehreren GhostIDs, fällt die
 * ganze Zeile weg (nur die Verbindungs-Geschichte bleibt). $used = die Cookies, die VRChat abgelehnt hat – steht inzwischen eine andere Sitzung
 * in der Zeile (neu angemeldet), bleibt diese. Das Verkaufsrecht ruht bis zur Neuanmeldung.
 */
function vrc_session_expire(array &$acc, ?array $used = null): void {
    $uid = (int)$acc['user_id'];
    $used = $used ?? (array)$acc['cookie_jar'];
    $acc['cookie_jar'] = [];   // weitere Aufrufe in dieser Anfrage fragen VRChat nicht mehr
    $now = vrc_account($uid);
    if (!$now || !vrc_session_ok($now) || $now['cookie_jar'] != $used) return;
    if (count(vrc_users_for((string)$now['vrc_id'])) > 1) {
        vrc_link_history_note($uid, (string)$now['vrc_id']);
        vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ? AND cookies = ?')->execute([$uid, $now['cookies']]);
    } else vrc_db()->prepare("UPDATE accounts SET cookies = '', last_error = '' WHERE user_id = ? AND cookies = ?")->execute([$uid, $now['cookies']]);
    msl_forget($uid);
}

/** Antwort von /auth/user prüfen: verlangt VRChat die 2FA, ist die Sitzung zu Ende; jede andere Antwort ohne Benutzer ist nur ein Fehler. */
function vrc_require_me(array &$acc, array $me): void {
    if (!empty($me['requiresTwoFactorAuth'])) { vrc_session_expire($acc); throw new VrcAuthError(VRC_RELOGIN_MSG); }
    if (empty($me['id'])) throw new RuntimeException('VRChat hat unerwartet geantwortet – bitte später noch einmal versuchen.');
}

function vrc_disconnect(int $uid, bool $remote = true): void {
    $a = vrc_account($uid);
    if ($a && $remote && $a['cookie_jar']) { try { vrc_http($a['cookie_jar'], 'PUT', '/logout'); } catch (Throwable $e) {} }
    vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ?')->execute([$uid]);
    vrc_unlinked($uid, $a ? (string)$a['vrc_id'] : '');
}
/** Folgen nach dem Entfernen einer Verbindung (Trennen durch die Person oder das Team). $vid = die bisherige VRChat-ID ('' = gab keine) */
function vrc_unlinked(int $uid, string $vid): void {
    if ($vid !== '') { try { require_once __DIR__ . '/dcsync.php'; dcs_forget_vrc($vid); } catch (Throwable $e) { /* 9.9 Discord × VRChat: Stand/Vermerke dieser VRChat-ID */ } }
    msl_forget($uid);   // Verkaufsrecht hängt am verbundenen Konto
    if ($vid !== '') vrc_nexus_revoke_gn($uid, $vid);   // über GhostID verbundene Nexus-Geräte dieses VRChat-Kontos sind damit ungültig
    vrc_consent_changed($uid);
}
/** GhostCommunity-Einwilligungen gelten nur für die Kennung, unter der sie gegeben wurden (gcprivacy.php) – nach Verbinden/Trennen/Wechseln beenden. Darf nie stoppen. */
function vrc_consent_changed(int $uid): void {
    try { require_once __DIR__ . '/gcprivacy.php'; gp_identity_changed($uid); } catch (Throwable $e) { error_log('vrc_consent_changed: ' . $e->getMessage()); }
}

/** Verkaufsrecht (inc/modules/marktverkauf.php) nach jedem Trennen/Löschen der VRChat-Verbindung: Abzeichen-Zeile weg, Rolle + Angebote angleichen. Darf nie stoppen. */
function msl_forget(int $uid): void {
    try { require_once __DIR__ . '/marktverkauf.php'; msl_forget_user($uid); } catch (Throwable $e) { error_log('msl_forget: ' . $e->getMessage()); }
}
/** API-Aufruf im Namen des verbundenen Kontos; bei abgelaufener Sitzung VrcAuthError (dann ohne Abfrage bei VRChat) */
function vrc_call(array &$acc, string $method, string $path, array $query = [], $body = null) {
    if (!vrc_session_ok($acc)) throw new VrcAuthError(VRC_RELOGIN_MSG);
    $before = $acc['cookie_jar'];
    [$code, $json] = vrc_http($acc['cookie_jar'], $method, $path, $query, $body);
    // Abgelaufene Sitzung → Cookies verwerfen (bei 401 anderer Pfade erst über /auth/user nachprüfen)
    $expired = false;
    if ($code === 401) {
        $expired = strpos($path, '/auth/user') === 0;
        if (!$expired) { try { $jar = $acc['cookie_jar']; $expired = vrc_http($jar, 'GET', '/auth/user')[0] === 401; } catch (Throwable $e) { $expired = false; } }
        if ($expired && vo_active() && (int)$acc['user_id'] === (int)(current_user()['id'] ?? 0)) throw new VrcAuthError(VRC_RELOGIN_MSG . ' ' . VO_MSG);   // nur ansehen: nichts ändern
        if ($expired) {
            vrc_session_expire($acc, $before);
            throw new VrcAuthError(VRC_RELOGIN_MSG);
        }
    }
    if ($acc['cookie_jar'] !== $before) {   // nur über den beim Laden gelesenen Stand schreiben – nie über eine inzwischen neue Anmeldung
        $enc = vrc_encrypt($acc['cookie_jar']);
        $up = vrc_db()->prepare('UPDATE accounts SET cookies = ? WHERE user_id = ? AND cookies = ?'); $up->execute([$enc, $acc['user_id'], (string)($acc['cookies'] ?? '')]);
        if ($up->rowCount() === 1) $acc['cookies'] = $enc;
    }
    if ($code < 200 || $code >= 300) throw new RuntimeException(vrc_error_text($code, $json));
    return $json ?? [];
}

// ---------- Hilfen ----------

function vrc_user_image(array $u): string {
    foreach (['userIcon', 'profilePicOverrideThumbnail', 'profilePicOverride', 'currentAvatarThumbnailImageUrl', 'thumbnailUrl', 'currentAvatarImageUrl', 'imageUrl'] as $k) {
        if (!empty($u[$k]) && preg_match('#^https://#', $u[$k])) return $u[$k];
    }
    return '';
}

function vrc_me_slim(array $u): array {
    return array_intersect_key($u, array_flip(['id', 'displayName', 'status', 'statusDescription', 'bio', 'tags', 'last_platform', 'pronouns', 'date_joined',
        'currentAvatarThumbnailImageUrl', 'userIcon', 'profilePicOverride', 'friends', 'onlineFriends', 'activeFriends', 'offlineFriends', 'presence', 'statusHistory',
        'currentAvatar', 'location', 'bioLinks', 'last_login']));
}

/** Vertrauensstufe aus den Tags */
function vrc_trust(array $tags): array {
    if (array_filter($tags, function ($t) { return strpos($t, 'admin_') === 0; })) return ['VRChat-Team', '#ff2626'];
    if (in_array('system_troll', $tags, true)) return ['Nuisance', '#782f2f'];
    foreach ([['system_trust_veteran', 'Trusted User', '#8143e6'], ['system_trust_trusted', 'Known User', '#ff7b42'],
              ['system_trust_known', 'User', '#2bcf5c'], ['system_trust_basic', 'New User', '#1778ff']] as [$t, $n, $c]) {
        if (in_array($t, $tags, true)) return [$n, $c];
    }
    return ['Visitor', '#cccccc'];
}

/** Ort zerlegen: wrld_x:12345~friends(usr_y)~region(eu) */
function vrc_location(string $loc): array {
    $loc = trim($loc);
    if ($loc === '' || $loc === 'offline') return ['kind' => 'offline', 'label' => 'Offline'];
    if ($loc === 'private') return ['kind' => 'private', 'label' => 'Private Welt'];
    if (strpos($loc, 'traveling') === 0) return ['kind' => 'traveling', 'label' => 'Unterwegs …', 'world' => explode(':', substr($loc, 10))[0] ?? ''];
    $parts = explode(':', $loc, 2);
    $world = $parts[0];
    $inst = $parts[1] ?? '';
    $access = 'Public';
    if (strpos($inst, '~hidden(') !== false) $access = 'Friends+';
    elseif (strpos($inst, '~friends(') !== false) $access = 'Friends';
    elseif (strpos($inst, '~private(') !== false) $access = strpos($inst, '~canRequestInvite') !== false ? 'Invite+' : 'Invite';
    if (preg_match('/~groupAccessType\((\w+)\)/', $inst, $m)) $access = ['public' => 'Gruppe öffentlich', 'plus' => 'Group+', 'members' => 'Gruppe'][$m[1]] ?? 'Gruppe';
    elseif (strpos($inst, '~group(') !== false) $access = 'Gruppe';
    $region = preg_match('/~region\((\w+)\)/', $inst, $m) ? strtoupper($m[1]) : 'US';
    $name = explode('~', $inst)[0];
    return ['kind' => 'world', 'world' => $world, 'instance' => $inst, 'name' => $name, 'access' => $access, 'region' => $region,
            'group' => preg_match('/~group\((grp_[\w-]+)\)/', $inst, $m) ? $m[1] : '', 'location' => $loc,
            'label' => $access . ' · #' . $name . ' · ' . $region];
}

function vrc_worlds(array $ids): array {
    $ids = array_values(array_unique(array_filter($ids)));
    if (!$ids) return [];
    $st = vrc_db()->prepare('SELECT * FROM worlds WHERE world_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $st->execute($ids);
    $out = [];
    foreach ($st as $w) $out[$w['world_id']] = ['name' => $w['name'], 'thumb' => $w['thumb'], 'author' => $w['author'], 'capacity' => (int)$w['capacity']];
    return $out;
}

/** Unbekannte Weltnamen nachladen (höchstens $max pro Aufruf, damit VRChat nicht gebremst wird) */
function vrc_fetch_worlds(array &$acc, array $ids, int $max = 12): void {
    $known = vrc_worlds($ids);
    $ins = vrc_db()->prepare('INSERT OR REPLACE INTO worlds (world_id, name, thumb, author, capacity, fetched) VALUES (?, ?, ?, ?, ?, ?)');
    foreach (array_unique($ids) as $id) {
        if ($max <= 0) break;
        if (!preg_match('/^wrld_[\w-]+$/', $id) || isset($known[$id])) continue;
        $max--;
        try {
            $w = vrc_call($acc, 'GET', '/worlds/' . rawurlencode($id));
            $ins->execute([$id, $w['name'] ?? '?', $w['thumbnailImageUrl'] ?? '', $w['authorName'] ?? '', (int)($w['capacity'] ?? 0), time()]);
        } catch (VrcAuthError $e) {
            throw $e;
        } catch (Throwable $e) {
            $ins->execute([$id, '(unbekannte Welt)', '', '', 0, time()]);
        }
    }
}

// ---------- Abgleich der Freundesliste + Verlauf ----------

/** Alle Seiten einer Freundesliste holen */
function vrc_fetch_friends(array &$acc, bool $offline, int $max_pages): array {
    $all = [];
    for ($p = 0; $p < $max_pages; $p++) {
        $page = vrc_call($acc, 'GET', '/auth/user/friends', ['offline' => $offline ? 'true' : 'false', 'n' => 100, 'offset' => $p * 100]);
        if (!is_array($page) || !$page) break;
        foreach ($page as $f) if (!empty($f['id'])) $all[$f['id']] = $f;
        if (count($page) < 100) break;
    }
    return $all;
}

/**
 * Freunde abgleichen und Änderungen in den Verlauf schreiben.
 * Liefert ['synced' => bool, 'wait' => Sekunden bis zum nächsten erlaubten Abgleich]
 */
function vrc_sync(int $uid, bool $force = false): array {
    $acc = vrc_account($uid);
    if (!$acc) throw new VrcAuthError('Kein VRChat-Konto verbunden.');
    if (!vrc_session_ok($acc)) throw new VrcAuthError(VRC_RELOGIN_MSG);
    $age = time() - (int)$acc['last_sync'];
    if ($age < ($force ? 15 : VRC_SYNC_MIN)) return ['synced' => false, 'wait' => ($force ? 15 : VRC_SYNC_MIN) - $age];
    $db = vrc_db();
    $db->prepare('UPDATE accounts SET last_sync = ? WHERE user_id = ?')->execute([time(), $uid]);   // auch bei Fehlern nicht sofort erneut

    $me = vrc_call($acc, 'GET', '/auth/user');
    vrc_require_me($acc, $me);
    $online_ids = array_flip((array)($me['onlineFriends'] ?? []));
    $active_ids = array_flip((array)($me['activeFriends'] ?? []));
    $offline_ids = array_flip((array)($me['offlineFriends'] ?? []));
    $all_ids = array_flip((array)($me['friends'] ?? []));

    $st = $db->prepare('SELECT * FROM friends WHERE user_id = ?');
    $st->execute([$uid]);
    $old = [];
    foreach ($st as $r) $old[$r['vrc_id']] = $r;
    $first = !$old;

    $fetched = vrc_fetch_friends($acc, false, 10);
    $unknown = array_diff_key($all_ids, $old, $fetched);
    $need_offline = $first || $unknown || time() - (int)$acc['last_offline'] > VRC_OFFLINE_SYNC;
    if ($need_offline) {
        $fetched += vrc_fetch_friends($acc, true, 30);
        $db->prepare('UPDATE accounts SET last_offline = ? WHERE user_id = ?')->execute([time(), $uid]);
    }

    $now = time();
    $feed = $db->prepare('INSERT INTO feed (user_id, ts, type, vrc_id, display_name, old, new) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $up = $db->prepare('INSERT OR REPLACE INTO friends (user_id, vrc_id, display_name, state, status, status_desc, location, platform, image, avatar_thumb, tags, bio, last_login, since, updated, fav_group, friend_since, pronouns)
                        VALUES (:u, :id, :name, :state, :status, :sd, :loc, :pf, :img, :av, :tags, :bio, :ll, :since, :upd, :fg, :fs, :pr)');
    $banUp = $db->prepare('INSERT OR REPLACE INTO friend_banners (user_id, vrc_id, banner) VALUES (?, ?, ?)');   // 6.3
    $log = function ($type, $id, $name, $o = '', $n = '') use ($feed, $uid, $now, $first) { if (!$first) $feed->execute([$uid, $now, $type, $id, $name, (string)$o, (string)$n]); };
    $worlds = [];
    $db->beginTransaction();
    foreach ($fetched as $id => $f) {
        $loc = (string)($f['location'] ?? '');
        if (isset($online_ids[$id])) $state = 'online';
        elseif (isset($active_ids[$id])) $state = 'active';
        elseif (isset($offline_ids[$id])) $state = 'offline';
        else $state = ($loc !== '' && $loc !== 'offline') ? 'online' : (($f['status'] ?? 'offline') === 'offline' ? 'offline' : 'active');
        if ($state === 'online' && ($loc === '' || $loc === 'offline')) $loc = 'private';
        if ($state !== 'online') $loc = 'offline';
        $row = ['name' => (string)($f['displayName'] ?? ''), 'state' => $state, 'status' => (string)($f['status'] ?? ''), 'sd' => (string)($f['statusDescription'] ?? ''),
                'loc' => $loc, 'pf' => (string)($f['last_platform'] ?? ($f['platform'] ?? '')), 'img' => vrc_user_image($f), 'av' => (string)($f['currentAvatarThumbnailImageUrl'] ?? ''),
                'tags' => implode(' ', (array)($f['tags'] ?? [])), 'bio' => mb_substr((string)($f['bio'] ?? ''), 0, 2000), 'll' => (string)($f['last_login'] ?? '')];
        $o = $old[$id] ?? null;
        if ($o && strpos($loc, 'traveling') === 0 && $o['state'] === 'online') $row['loc'] = $loc = $o['location'];   // unterwegs: alten Ort behalten
        $since = $o ? (int)$o['since'] : $now;
        if ($o) {
            if ($o['state'] !== $state) {
                $log($state === 'online' ? 'online' : ($state === 'offline' ? 'offline' : 'active'), $id, $row['name'], $o['state'] === 'online' ? $o['location'] : $o['state'], $state === 'online' ? $loc : $state);
                $since = $now;
            } elseif ($state === 'online' && $o['location'] !== $loc && strpos($loc, 'traveling') !== 0) {
                $log('gps', $id, $row['name'], $o['location'], $loc);
                $since = $now;
            }
            $both_on = $o['state'] !== 'offline' && $state !== 'offline';   // beim Ein-/Ausloggen keinen extra Status-Eintrag
            if ($o['status'] !== $row['status'] && $row['status'] !== 'offline' && $o['status'] !== '' && $both_on) $log('status', $id, $row['name'], $o['status'] . '|' . $o['status_desc'], $row['status'] . '|' . $row['sd']);
            elseif ($o['status_desc'] !== $row['sd'] && $both_on) $log('status', $id, $row['name'], $o['status'] . '|' . $o['status_desc'], $row['status'] . '|' . $row['sd']);
            if ($o['avatar_thumb'] !== '' && $row['av'] !== '' && $o['avatar_thumb'] !== $row['av']) $log('avatar', $id, $row['name'], $o['avatar_thumb'], $row['av']);
            if ($o['display_name'] !== $row['name'] && $o['display_name'] !== '') $log('name', $id, $row['name'], $o['display_name'], $row['name']);
            if ($o['bio'] !== $row['bio'] && $o['bio'] !== '' && $row['bio'] !== '') $log('bio', $id, $row['name'], $o['bio'], $row['bio']);
            $ot = vrc_trust($o['tags'] !== '' ? explode(' ', $o['tags']) : [])[0];
            $nt = vrc_trust((array)($f['tags'] ?? []))[0];
            if ($o['tags'] !== '' && $ot !== $nt) $log('trust', $id, $row['name'], $ot, $nt);
        } elseif (!$first) {
            $log('friend_add', $id, $row['name']);
        }
        if ($state === 'online') { $l = vrc_location($loc); if (!empty($l['world'])) $worlds[] = $l['world']; }
        $up->execute(['u' => $uid, 'id' => $id, 'since' => $since, 'upd' => $now, 'fg' => $o['fav_group'] ?? '', 'fs' => $o ? (int)$o['friend_since'] : ($first ? 0 : $now),
                      'pr' => mb_substr((string)($f['pronouns'] ?? ($o['pronouns'] ?? '')), 0, 32)] + $row);
        $pp = (string)($f['profilePicOverride'] ?? '');
        $banUp->execute([$uid, $id, preg_match('#^https://#', $pp) ? $pp : '']);
    }
    // Freunde, die nicht mitgeladen wurden, aber laut /auth/user offline sind
    foreach ($old as $id => $o) {
        if (isset($fetched[$id])) continue;
        if ($all_ids && !isset($all_ids[$id])) {
            $log('friend_remove', $id, $o['display_name']);
            $db->prepare('DELETE FROM friends WHERE user_id = ? AND vrc_id = ?')->execute([$uid, $id]);
            continue;
        }
        if ($o['state'] !== 'offline' && isset($offline_ids[$id])) {
            $log('offline', $id, $o['display_name'], $o['state'] === 'online' ? $o['location'] : $o['state'], 'offline');
            $db->prepare("UPDATE friends SET state = 'offline', location = 'offline', since = ?, updated = ? WHERE user_id = ? AND vrc_id = ?")->execute([$now, $now, $uid, $id]);
        }
    }
    // Eigener Ort (wenn man selbst im Spiel ist)
    $myloc = (string)($me['location'] ?? '');
    if (strpos($myloc, 'traveling') !== 0 && $myloc !== (string)$acc['my_location']) {
        if ($acc['my_location'] !== '' && !$first && ($myloc !== '' || $acc['my_location'] !== 'offline')) {
            $feed->execute([$uid, $now, 'self', $me['id'], $me['displayName'] ?? '', (string)$acc['my_location'], $myloc ?: 'offline']);
        }
        $db->prepare('UPDATE accounts SET my_location = ? WHERE user_id = ?')->execute([$myloc ?: 'offline', $uid]);
    }
    $cnt = ['online' => 0, 'active' => 0];
    foreach ($fetched as $id => $f) { if (isset($online_ids[$id])) $cnt['online']++; elseif (isset($active_ids[$id])) $cnt['active']++; }
    $db->prepare('INSERT INTO stats (user_id, ts, online, active, total) VALUES (?, ?, ?, ?, ?)')->execute([$uid, $now, count($online_ids) ?: $cnt['online'], count($active_ids) ?: $cnt['active'], count($all_ids) ?: count($fetched)]);
    $db->prepare('DELETE FROM stats WHERE user_id = ? AND ts < ?')->execute([$uid, $now - 90 * 86400]);
    $db->prepare("DELETE FROM feed WHERE user_id = ? AND ts < ?")->execute([$uid, $now - VRC_FEED_KEEP_DAYS * 86400]);
    $db->prepare("UPDATE accounts SET me_json = ?, display_name = ?, avatar = ?, last_error = '' WHERE user_id = ?")
       ->execute([json_encode(vrc_me_slim($me), JSON_UNESCAPED_UNICODE), $me['displayName'] ?? '', vrc_user_image($me), $uid]);
    $db->commit();
    // Verkaufsrecht (inc/modules/marktverkauf.php): Abzeichen „Verkäufer in der Creator-Economy“ aus derselben Antwort – kein zusätzlicher Aufruf
    if (is_array($me['badges'] ?? null)) { try { require_once __DIR__ . '/marktverkauf.php'; msl_record($uid, (string)$me['id'], $me); } catch (Throwable $e) { error_log('msl_record: ' . $e->getMessage()); } }

    $l = vrc_location((string)($me['location'] ?? ''));
    if (!empty($l['world'])) $worlds[] = $l['world'];
    if ($need_offline) {
        vrc_sync_favorites($acc);
        try { vrc_calendar_refresh($acc); } catch (VrcAuthError $e) { throw $e; } catch (Throwable $e) { /* Kalender ist optional */ }
    }
    vrc_fetch_worlds($acc, $worlds);
    return ['synced' => true, 'wait' => VRC_SYNC_MIN];
}

/** VRChat-Favoriten (Freunde) und Namen der Favoritengruppen übernehmen – nicht schlimm, wenn es scheitert */
function vrc_sync_favorites(array &$acc): void {
    try {
        $favs = vrc_favorites_all($acc, 'friend');
        $groups = vrc_call($acc, 'GET', '/favorite/groups', ['type' => 'friend', 'n' => 50]);
    } catch (VrcAuthError $e) {
        throw $e;
    } catch (Throwable $e) {
        return;
    }
    $names = [];
    foreach ((array)$groups as $g) if (!empty($g['name'])) $names[$g['name']] = (string)($g['displayName'] ?? $g['name']);
    $db = vrc_db();
    $db->beginTransaction();
    $db->prepare("UPDATE friends SET fav_group = '' WHERE user_id = ?")->execute([$acc['user_id']]);
    $up = $db->prepare('UPDATE friends SET fav_group = ? WHERE user_id = ? AND vrc_id = ?');
    foreach ((array)$favs as $f) if (!empty($f['favoriteId'])) $up->execute([(string)(((array)($f['tags'] ?? []))[0] ?? 'group_0'), $acc['user_id'], $f['favoriteId']]);
    $db->prepare('UPDATE accounts SET fav_groups = ? WHERE user_id = ?')->execute([json_encode($names, JSON_UNESCAPED_UNICODE), $acc['user_id']]);
    $db->commit();
}

/** Freundesliste für die Anzeige */
function vrc_friend_list(int $uid): array {
    $st = vrc_db()->prepare('SELECT f.*, n.note, n.favorite, n.tags AS ltags, n.watch, b.banner FROM friends f LEFT JOIN notes n ON n.user_id = f.user_id AND n.vrc_id = f.vrc_id LEFT JOIN friend_banners b ON b.user_id = f.user_id AND b.vrc_id = f.vrc_id WHERE f.user_id = ? ORDER BY f.display_name COLLATE NOCASE');
    $st->execute([$uid]);
    $rows = $st->fetchAll();
    $worlds = vrc_worlds(array_map(function ($r) { return vrc_location($r['location'])['world'] ?? ''; }, $rows));
    return array_map(function ($r) use ($worlds) {
        $loc = vrc_location($r['location']);
        if (!empty($loc['world'])) $loc['world_name'] = $worlds[$loc['world']]['name'] ?? '';
        if (!empty($loc['world'])) $loc['world_thumb'] = $worlds[$loc['world']]['thumb'] ?? '';
        $tags = $r['tags'] !== '' ? explode(' ', $r['tags']) : [];
        return ['id' => $r['vrc_id'], 'name' => $r['display_name'], 'state' => $r['state'], 'status' => $r['status'], 'status_desc' => $r['status_desc'],
                'loc' => $loc, 'platform' => VRC_PLATFORM[$r['platform']] ?? $r['platform'], 'image' => $r['image'], 'banner' => (string)($r['banner'] ?? ''), 'trust' => vrc_trust($tags),
                'since' => (int)$r['since'], 'note' => (string)$r['note'], 'favorite' => (bool)$r['favorite'], 'last_login' => $r['last_login'],
                'pf' => $r['platform'], 'fav_group' => $r['fav_group'], 'friend_since' => (int)$r['friend_since'], 'status_key' => $r['status'],
                'lists' => array_values(array_filter(array_map('trim', explode(',', (string)$r['ltags'])), 'strlen')), 'watch' => (bool)$r['watch'], 'pronouns' => (string)($r['pronouns'] ?? '')];
    }, $rows);
}

/** Verlauf, neueste zuerst */
function vrc_feed(int $uid, array $f = []): array {
    $sql = 'SELECT * FROM feed WHERE user_id = :u';
    $p = ['u' => $uid];
    if (!empty($f['type'])) { $sql .= ' AND type IN (' . implode(',', array_map(function ($i) { return ':t' . $i; }, array_keys((array)$f['type']))) . ')'; foreach ((array)$f['type'] as $i => $t) $p['t' . $i] = $t; }
    if (!empty($f['friend'])) { $sql .= ' AND vrc_id = :fr'; $p['fr'] = $f['friend']; }
    if (!empty($f['q'])) { $sql .= ' AND (display_name LIKE :q OR new LIKE :q OR old LIKE :q)'; $p['q'] = '%' . $f['q'] . '%'; }
    if (!empty($f['before'])) { $sql .= ' AND id < :b'; $p['b'] = (int)$f['before']; }
    if (!empty($f['favorites'])) $sql .= ' AND vrc_id IN (SELECT vrc_id FROM notes WHERE user_id = :u AND favorite = 1)';
    $sql .= ' ORDER BY id DESC LIMIT ' . max(1, min(200, (int)($f['limit'] ?? 80)));
    $st = vrc_db()->prepare($sql);
    $st->execute($p);
    $rows = $st->fetchAll();
    $wids = [];
    foreach ($rows as $r) foreach (['old', 'new'] as $k) { $l = vrc_location($r[$k]); if (!empty($l['world'])) $wids[] = $l['world']; }
    $worlds = vrc_worlds($wids);
    return array_map(function ($r) use ($worlds) {
        $out = ['id' => (int)$r['id'], 'ts' => (int)$r['ts'], 'type' => $r['type'], 'vrc_id' => $r['vrc_id'], 'name' => $r['display_name'], 'old' => $r['old'], 'new' => $r['new']];
        foreach (['old', 'new'] as $k) {
            if (strpos($r[$k], 'wrld_') === 0 || $r[$k] === 'private') {
                $l = vrc_location($r[$k]);
                $l['world_name'] = $worlds[$l['world'] ?? '']['name'] ?? '';
                $out[$k . '_loc'] = $l;
            }
        }
        return $out;
    }, $rows);
}

function vrc_note(int $uid, string $id): array {
    $st = vrc_db()->prepare('SELECT note, favorite, tags, watch FROM notes WHERE user_id = ? AND vrc_id = ?');
    $st->execute([$uid, $id]);
    return $st->fetch() ?: ['note' => '', 'favorite' => 0, 'tags' => '', 'watch' => 0];
}

function vrc_note_save(int $uid, string $id, string $note, bool $fav, ?string $tags = null, ?bool $watch = null): void {
    $old = vrc_note($uid, $id);
    $tags = $tags === null ? (string)$old['tags'] : implode(', ', array_slice(array_unique(array_filter(array_map(function ($t) { return mb_substr(trim($t), 0, 30); }, explode(',', $tags)), 'strlen')), 0, 10));
    vrc_db()->prepare('INSERT OR REPLACE INTO notes (user_id, vrc_id, note, favorite, updated, tags, watch) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$uid, $id, mb_substr($note, 0, 4000), $fav ? 1 : 0, time(), $tags, $watch === null ? (int)$old['watch'] : ($watch ? 1 : 0)]);
}

/** Zuletzt besuchte eigene Instanzen (aus dem Verlauf „Meine Orte“) */
function vrc_recent_instances(int $uid, int $limit = 30): array {
    $st = vrc_db()->prepare("SELECT ts, new FROM feed WHERE user_id = ? AND type = 'self' AND new LIKE 'wrld_%' ORDER BY id DESC LIMIT 300");
    $st->execute([$uid]);
    $seen = [];
    foreach ($st as $r) {
        if (isset($seen[$r['new']])) { $seen[$r['new']]['visits']++; continue; }
        if (count($seen) >= $limit) continue;
        $seen[$r['new']] = ['location' => $r['new'], 'ts' => (int)$r['ts'], 'visits' => 1];
    }
    $worlds = vrc_worlds(array_map(function ($x) { return explode(':', $x['location'])[0]; }, $seen));
    return array_values(array_map(function ($x) use ($worlds) {
        $l = vrc_location($x['location']);
        return $x + ['loc' => $l, 'world_name' => $worlds[$l['world']]['name'] ?? 'Welt', 'thumb' => $worlds[$l['world']]['thumb'] ?? ''];
    }, $seen));
}

/** Kurzinfo für die Kachel im Index */
function vrc_live_info(int $uid): string {
    try {
        $st = vrc_db()->prepare("SELECT SUM(state = 'online'), SUM(state = 'active'), COUNT(*) FROM friends WHERE user_id = ?");
        $st->execute([$uid]);
        [$on, $act, $all] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
        $acc = vrc_account($uid);
        if (!$acc) return 'Nicht verbunden';
        if (!vrc_session_ok($acc)) return 'Bitte bei VRChat neu anmelden';
        return $all ? "$on im Spiel · $act online · $all Freunde" : 'Verbunden';
    } catch (Throwable $e) {
        return '';
    }
}

// ---------- Statistik ----------

/** Spiel-Sitzungen aus dem Verlauf: [vrc_id => [[start, ende], …]] im Zeitraum */
function vrc_sessions(int $uid, int $from, ?string $friend = null): array {
    $sql = "SELECT vrc_id, ts, type FROM feed WHERE user_id = ? AND ts >= ? AND type IN ('online', 'offline', 'active', 'gps')" . ($friend ? ' AND vrc_id = ?' : '') . ' ORDER BY vrc_id, ts';
    $st = vrc_db()->prepare($sql);
    $st->execute($friend ? [$uid, $from - 86400, $friend] : [$uid, $from - 86400]);
    $open = [];
    $out = [];
    foreach ($st as $r) {
        $id = $r['vrc_id'];
        $ts = (int)$r['ts'];
        if ($r['type'] === 'online' || ($r['type'] === 'gps' && !isset($open[$id]))) {
            if (!isset($open[$id])) $open[$id] = $ts;
        } elseif (isset($open[$id])) {
            if ($ts > $from) $out[$id][] = [max($from, $open[$id]), $ts];
            unset($open[$id]);
        }
    }
    // Wer gerade im Spiel ist, zählt bis jetzt
    $st = vrc_db()->prepare("SELECT vrc_id, since FROM friends WHERE user_id = ? AND state = 'online'" . ($friend ? ' AND vrc_id = ?' : ''));
    $st->execute($friend ? [$uid, $friend] : [$uid]);
    foreach ($st as $r) {
        $start = $open[$r['vrc_id']] ?? (int)$r['since'];
        if ($start && $start < time()) $out[$r['vrc_id']][] = [max($from, $start), time()];
    }
    return $out;
}

function vrc_friend_stats(int $uid, string $id): array {
    $sum = function (array $list, int $from) { $t = 0; foreach ($list as [$a, $b]) if ($b > $from) $t += $b - max($a, $from); return $t; };
    $s = vrc_sessions($uid, time() - 30 * 86400, $id)[$id] ?? [];
    $q = vrc_db()->prepare("SELECT ts, new FROM feed WHERE user_id = ? AND vrc_id = ? AND type IN ('gps', 'online') AND new LIKE 'wrld_%' ORDER BY id DESC LIMIT 1");
    $q->execute([$uid, $id]);
    $last_world = $q->fetch() ?: null;
    $q = vrc_db()->prepare("SELECT MAX(ts) FROM feed WHERE user_id = ? AND vrc_id = ? AND type IN ('online', 'offline')");
    $q->execute([$uid, $id]);
    $last_seen = (int)$q->fetchColumn();
    $q = vrc_db()->prepare('SELECT friend_since FROM friends WHERE user_id = ? AND vrc_id = ?');
    $q->execute([$uid, $id]);
    $out = ['week' => $sum($s, time() - 7 * 86400), 'month' => $sum($s, time() - 30 * 86400), 'sessions' => count($s), 'last_seen' => $last_seen, 'friend_since' => (int)$q->fetchColumn()];
    // Wann ist die Person online? Minuten je Wochentag & Stunde (30 Tage)
    $heat = array_fill(0, 7, array_fill(0, 24, 0));
    foreach ($s as [$a, $b]) {
        for ($t = $a; $t < $b; ) {
            $end = min($b, (intdiv($t, 3600) + 1) * 3600);
            $heat[(int)date('N', $t) - 1][(int)date('G', $t)] += ($end - $t) / 60;
            $t = $end;
        }
    }
    $out['heat'] = array_map(function ($row) { return array_map('intval', $row); }, $heat);
    $hours = array_fill(0, 24, 0);
    foreach ($heat as $row) foreach ($row as $h => $m) $hours[$h] += $m;
    arsort($hours);
    $out['best_hours'] = array_values(array_slice(array_keys(array_filter($hours)), 0, 3));
    $days = array_map('array_sum', $heat);
    arsort($days);
    $out['best_days'] = array_values(array_slice(array_keys(array_filter($days)), 0, 2));
    // Mit wem ist die Person oft gleichzeitig online?
    $all = vrc_sessions($uid, time() - 30 * 86400);
    $ov = [];
    foreach ($all as $other => $list) {
        if ($other === $id) continue;
        $t = 0;
        foreach ($s as [$a1, $b1]) foreach ($list as [$a2, $b2]) { $o = min($b1, $b2) - max($a1, $a2); if ($o > 0) $t += $o; }
        if ($t >= 600) $ov[$other] = $t;
    }
    arsort($ov);
    $names = vrc_db()->prepare('SELECT vrc_id, display_name, image FROM friends WHERE user_id = ? AND vrc_id = ?');
    $out['together'] = vrc_encounters($uid, 30, $id)[0] ?? null;
    $out['buddies'] = [];
    foreach (array_slice($ov, 0, 6, true) as $other => $t) {
        $names->execute([$uid, $other]);
        if ($r = $names->fetch()) $out['buddies'][] = ['id' => $other, 'name' => $r['display_name'], 'image' => $r['image'], 'seconds' => $t];
    }
    if ($last_world) {
        $l = vrc_location($last_world['new']);
        $l['world_name'] = vrc_worlds([$l['world'] ?? ''])[$l['world'] ?? '']['name'] ?? '';
        $out['last_world'] = $l + ['ts' => (int)$last_world['ts']];
    }
    return $out;
}

/**
 * Begegnungen: Wann warst du mit Freunden in derselben Instanz? (aus deinen eigenen Orten + den Orten deiner Freunde)
 * Liefert je Freund: gemeinsame Zeit, Anzahl Instanzen, zuletzt zusammen (Zeit & Welt).
 */
function vrc_encounters(int $uid, int $days = 30, ?string $friend = null): array {
    $db = vrc_db();
    $from = time() - $days * 86400;
    $cap = 6 * 3600;
    $now = time();
    // eigene Aufenthalte
    $st = $db->prepare("SELECT ts, type, new FROM feed WHERE user_id = ? AND ts >= ? AND type = 'self' ORDER BY ts");
    $st->execute([$uid, $from]);
    $mine = [];
    $prev = null;
    foreach ($st as $r) {
        if ($prev && strpos($prev['new'], 'wrld_') === 0) $mine[$prev['new']][] = [(int)$prev['ts'], min((int)$r['ts'], (int)$prev['ts'] + $cap)];
        $prev = $r;
    }
    if ($prev && strpos($prev['new'], 'wrld_') === 0) $mine[$prev['new']][] = [(int)$prev['ts'], min($now, (int)$prev['ts'] + $cap)];
    if (!$mine) return [];
    // Aufenthalte der Freunde
    $sql = "SELECT vrc_id, ts, type, new FROM feed WHERE user_id = ? AND ts >= ? AND type IN ('gps', 'online', 'offline', 'active')" . ($friend ? ' AND vrc_id = ?' : '') . ' ORDER BY vrc_id, ts';
    $st = $db->prepare($sql);
    $st->execute($friend ? [$uid, $from, $friend] : [$uid, $from]);
    $res = [];
    $add = function (string $id, string $loc, int $a, int $b) use (&$res, $mine) {
        if (!isset($mine[$loc]) || $b <= $a) return;
        foreach ($mine[$loc] as [$ma, $mb]) {
            $o = min($b, $mb) - max($a, $ma);
            if ($o < 120) continue;   // weniger als 2 Minuten zählt nicht
            $r = &$res[$id];
            $r['seconds'] = ($r['seconds'] ?? 0) + $o;
            $r['instances'][$loc] = true;
            if (($r['last'] ?? 0) < min($b, $mb)) { $r['last'] = min($b, $mb); $r['loc'] = $loc; }
            unset($r);
        }
    };
    $cur = [];
    foreach ($st as $r) {
        $id = $r['vrc_id'];
        if (isset($cur[$id])) { $add($id, $cur[$id][1], $cur[$id][0], min((int)$r['ts'], $cur[$id][0] + $cap)); unset($cur[$id]); }
        if (in_array($r['type'], ['gps', 'online'], true) && strpos($r['new'], 'wrld_') === 0) $cur[$id] = [(int)$r['ts'], $r['new']];
    }
    foreach ($cur as $id => [$a, $loc]) $add($id, $loc, $a, min($now, $a + $cap));
    if (!$res) return [];
    $names = [];
    $st = $db->prepare('SELECT vrc_id, display_name, image FROM friends WHERE user_id = ?');
    $st->execute([$uid]);
    foreach ($st as $r) $names[$r['vrc_id']] = $r;
    $worlds = vrc_worlds(array_map(function ($x) { return explode(':', $x['loc'])[0]; }, $res));
    $out = [];
    foreach ($res as $id => $r) {
        if (!isset($names[$id])) continue;
        $l = vrc_location($r['loc']);
        $out[] = ['id' => $id, 'name' => $names[$id]['display_name'], 'image' => $names[$id]['image'], 'seconds' => $r['seconds'], 'instances' => count($r['instances']),
                  'last' => $r['last'], 'world' => $l['world'] ?? '', 'world_name' => $worlds[$l['world'] ?? '']['name'] ?? 'Welt', 'access' => $l['access'] ?? ''];
    }
    usort($out, function ($a, $b) { return $b['last'] <=> $a['last']; });
    return $out;
}

/** Zeitleiste: wer war an einem Tag wann online (0 = heute, 1 = gestern …) */
function vrc_timeline(int $uid, int $offset = 0): array {
    $start = strtotime('today') - max(0, min(6, $offset)) * 86400;
    $end = min(time(), $start + 86400);
    $rows = [];
    $names = [];
    $st = vrc_db()->prepare('SELECT vrc_id, display_name, image FROM friends WHERE user_id = ?');
    $st->execute([$uid]);
    foreach ($st as $r) $names[$r['vrc_id']] = $r;
    foreach (vrc_sessions($uid, $start) as $id => $list) {
        if (!isset($names[$id])) continue;
        $seg = [];
        $total = 0;
        foreach ($list as [$a, $b]) {
            $a = max($a, $start); $b = min($b, $end);
            if ($b - $a < 60) continue;
            $seg[] = [$a, $b]; $total += $b - $a;
        }
        if ($seg) $rows[] = ['id' => $id, 'name' => $names[$id]['display_name'], 'image' => $names[$id]['image'], 'seg' => $seg, 'total' => $total, 'first' => $seg[0][0]];
    }
    usort($rows, function ($x, $y) { return $x['first'] <=> $y['first']; });
    return ['start' => $start, 'end' => $start + 86400, 'now' => time(), 'rows' => array_slice($rows, 0, 120)];
}

function vrc_stats(int $uid): array {
    $db = vrc_db();
    $now = time();
    $from = $now - 30 * 86400;

    // Online-Verlauf (7 Tage, stündlich gemittelt)
    $st = $db->prepare('SELECT ts, online, active, total FROM stats WHERE user_id = ? AND ts > ? ORDER BY ts');
    $st->execute([$uid, $now - 7 * 86400]);
    $rows = $st->fetchAll();
    $span = $rows ? (int)end($rows)['ts'] - (int)$rows[0]['ts'] : 0;
    $bucket = $span > 2 * 86400 ? 3600 : ($span > 6 * 3600 ? 900 : 300);   // wenig Daten: feinere Punkte
    $hours = [];
    foreach ($rows as $r) {
        $h = intdiv((int)$r['ts'], $bucket) * $bucket;
        $hours[$h][] = $r;
    }
    $history = [];
    foreach ($hours as $h => $rows) {
        $history[] = ['ts' => $h, 'online' => round(array_sum(array_column($rows, 'online')) / count($rows), 1), 'active' => round(array_sum(array_column($rows, 'active')) / count($rows), 1)];
    }
    $peak = $history ? max(array_column($history, 'online')) : 0;

    // Spielzeit pro Freund
    $names = [];
    $st = $db->prepare('SELECT vrc_id, display_name, image FROM friends WHERE user_id = ?');
    $st->execute([$uid]);
    foreach ($st as $r) $names[$r['vrc_id']] = $r;
    $play = [];
    foreach (vrc_sessions($uid, $from) as $id => $list) {
        $t = 0;
        foreach ($list as [$a, $b]) $t += $b - $a;
        if ($t > 0 && isset($names[$id])) $play[] = ['id' => $id, 'name' => $names[$id]['display_name'], 'image' => $names[$id]['image'], 'seconds' => $t, 'sessions' => count($list)];
    }
    usort($play, function ($a, $b) { return $b['seconds'] <=> $a['seconds']; });

    // Beliebteste Welten (Freunde) und eigene Welten
    $top = function (string $types) use ($db, $uid, $from) {
        $st = $db->prepare("SELECT new FROM feed WHERE user_id = ? AND ts >= ? AND type IN ($types) AND new LIKE 'wrld_%'");
        $st->execute([$uid, $from]);
        $c = [];
        foreach ($st as $r) { $w = explode(':', $r['new'])[0]; $c[$w] = ($c[$w] ?? 0) + 1; }
        arsort($c);
        $c = array_slice($c, 0, 10, true);
        $info = vrc_worlds(array_keys($c));
        $out = [];
        foreach ($c as $w => $n) $out[] = ['id' => $w, 'name' => $info[$w]['name'] ?? $w, 'thumb' => $info[$w]['thumb'] ?? '', 'count' => $n];
        return $out;
    };

    // Aktivität nach Wochentag/Stunde (wann kommen Freunde online?)
    $heat = array_fill(0, 7, array_fill(0, 24, 0));
    $st = $db->prepare("SELECT ts FROM feed WHERE user_id = ? AND ts >= ? AND type = 'online'");
    $st->execute([$uid, $from]);
    foreach ($st as $r) $heat[(int)date('N', (int)$r['ts']) - 1][(int)date('G', (int)$r['ts'])]++;

    // Verteilung
    $trust = [];
    $platform = [];
    $state = ['online' => 0, 'active' => 0, 'offline' => 0];
    $st = $db->prepare('SELECT tags, platform, state FROM friends WHERE user_id = ?');
    $st->execute([$uid]);
    foreach ($st as $r) {
        [$t, $col] = vrc_trust($r['tags'] !== '' ? explode(' ', $r['tags']) : []);
        $trust[$t] = ['name' => $t, 'color' => $col, 'count' => ($trust[$t]['count'] ?? 0) + 1];
        $p = VRC_PLATFORM[$r['platform']] ?? ($r['platform'] ?: 'unbekannt');
        $platform[$p] = ($platform[$p] ?? 0) + 1;
        $state[$r['state']] = ($state[$r['state']] ?? 0) + 1;
    }
    usort($trust, function ($a, $b) { return $b['count'] <=> $a['count']; });
    arsort($platform);
    $st = $db->prepare('SELECT type, COUNT(*) AS n FROM feed WHERE user_id = ? AND ts >= ? GROUP BY type');
    $st->execute([$uid, $from]);
    $types = [];
    foreach ($st as $r) $types[$r['type']] = (int)$r['n'];
    $st = $db->prepare('SELECT MIN(ts) FROM feed WHERE user_id = ?');
    $st->execute([$uid]);

    return ['history' => $history, 'peak' => $peak, 'play' => array_slice($play, 0, 15), 'worlds' => $top("'gps', 'online'"), 'my_worlds' => $top("'self'"),
            'heat' => $heat, 'trust' => array_values($trust), 'platform' => $platform, 'state' => $state, 'types' => $types,
            'recording_since' => (int)$st->fetchColumn(), 'total_play' => array_sum(array_column($play, 'seconds'))];
}

/** Daten als CSV ausgeben (Freunde oder Verlauf) */
function vrc_export(int $uid, string $what): void {
    $name = 'vrc-nexus_' . ($what === 'feed' ? 'verlauf' : 'freunde') . '_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    if ($what === 'feed') {
        fputcsv($out, ['Zeit', 'Ereignis', 'Name', 'VRChat-ID', 'Vorher', 'Nachher'], ';', '"', '\\');
        $st = vrc_db()->prepare('SELECT * FROM feed WHERE user_id = ? ORDER BY id DESC LIMIT 20000');
        $st->execute([$uid]);
        foreach ($st as $r) fputcsv($out, [date('d.m.Y H:i', (int)$r['ts']), $r['type'], $r['display_name'], $r['vrc_id'], $r['old'], $r['new']], ';', '"', '\\');
    } else {
        fputcsv($out, ['Name', 'VRChat-ID', 'Status', 'Statustext', 'Ort', 'Plattform', 'Vertrauen', 'Favorit', 'Notiz', 'Letzter Login'], ';', '"', '\\');
        foreach (vrc_friend_list($uid) as $f) {
            fputcsv($out, [$f['name'], $f['id'], $f['state'], $f['status_desc'], $f['loc']['kind'] === 'world' ? ($f['loc']['world_name'] ?? '') . ' (' . $f['loc']['access'] . ')' : $f['loc']['label'],
                           $f['platform'], $f['trust'][0], $f['favorite'] ? 'ja' : '', $f['note'], $f['last_login']], ';', '"', '\\');
        }
    }
    fclose($out);
}

// ---------- Gruppenrechte ----------

const VRC_MOD_PERMS = ['*', 'group-members-manage', 'group-members-remove', 'group-bans-manage', 'group-invites-manage', 'group-roles-assign', 'group-audit-view',
                       'group-announcement-manage', 'group-calendar-manage', 'group-instance-moderate', 'group-members-viewall'];

/** Meine Rechte je Gruppe: [grp_id => [rechte…]] */
function vrc_group_perms(array &$acc, array $groups): array {
    $out = [];
    try {
        $res = vrc_call($acc, 'GET', '/users/' . rawurlencode($acc['vrc_id']) . '/groups/permissions');
        foreach ((array)$res as $k => $v) {
            if (is_string($k) && strpos($k, 'grp_') === 0) $out[$k] = array_values((array)$v);
            elseif (is_array($v) && !empty($v['groupId'])) $out[$v['groupId']] = array_values((array)($v['permissions'] ?? []));
        }
    } catch (VrcAuthError $e) {
        throw $e;
    } catch (Throwable $e) {
        // Ausweichweg: Rechte einzeln abfragen (höchstens 25 Gruppen)
        foreach (array_slice($groups, 0, 25) as $g) {
            try { $d = vrc_call($acc, 'GET', '/groups/' . rawurlencode($g['groupId'] ?? $g['id'])); $out[$d['id']] = (array)($d['myMember']['permissions'] ?? []); }
            catch (VrcAuthError $e2) { throw $e2; } catch (Throwable $e2) {}
        }
    }
    return $out;
}

function vrc_can_moderate(array $perms): bool {
    return (bool)array_intersect($perms, VRC_MOD_PERMS);
}

/** Mindestens Kick-Rechte (Mitglieder entfernen) – Voraussetzung für die Moderation im Profil */
function vrc_can_kick(array $perms): bool {
    return (bool)array_intersect($perms, ['*', 'group-members-remove', 'group-members-manage']);
}

// ---------- VRChat-Kalender (Gruppen-Events) ----------

function vrc_event_row(array $e, array $gnames): ?array {
    $id = (string)($e['id'] ?? '');
    $start = strtotime((string)($e['startsAt'] ?? ''));
    if ($id === '' || !$start) return null;
    $gid = (string)($e['ownerId'] ?? ($e['groupId'] ?? ''));
    $img = (string)($e['imageUrl'] ?? '');
    return ['id' => $id, 'group_id' => $gid, 'group_name' => $gnames[$gid] ?? (string)($e['groupName'] ?? ''), 'title' => mb_substr((string)($e['title'] ?? ''), 0, 200),
            'description' => mb_substr((string)($e['description'] ?? ''), 0, 4000), 'starts' => $start, 'ends' => strtotime((string)($e['endsAt'] ?? '')) ?: $start + 3600,
            'category' => (string)($e['category'] ?? ''), 'access' => (string)($e['accessType'] ?? ''), 'image' => preg_match('#^https://#', $img) ? $img : '',
            'interested' => (int)($e['interestedUserCount'] ?? 0), 'following' => !empty($e['userInterest']['isFollowing']) ? 1 : 0,
            'platforms' => implode(',', (array)($e['platforms'] ?? [])), 'languages' => implode(',', (array)($e['languages'] ?? [])), 'tags' => implode(',', (array)($e['tags'] ?? []))];
}

/** Events der eigenen Gruppen + gefolgte Events abrufen und zwischenspeichern; danach den Dashboard-Kalender abgleichen */
function vrc_calendar_refresh(array &$acc): int {
    $groups = vrc_call($acc, 'GET', '/users/' . rawurlencode($acc['vrc_id']) . '/groups');
    $gnames = [];
    foreach ((array)$groups as $g) if (!empty($g['groupId'])) $gnames[$g['groupId']] = (string)($g['name'] ?? '');
    $events = [];
    $list = function ($r) { return isset($r['results']) ? (array)$r['results'] : (array)$r; };
    foreach ([0, 1, 2] as $m) {   // dieser und die nächsten zwei Monate
        $date = gmdate('Y-m-01\T00:00:00\Z', strtotime("first day of +$m month"));
        foreach ($list(vrc_call($acc, 'GET', '/calendar', ['date' => $date, 'n' => 100])) as $e) if (is_array($e) && !empty($e['id'])) $events[$e['id']] = $e;
    }
    try { foreach ($list(vrc_call($acc, 'GET', '/calendar/following', ['n' => 100])) as $e) if (is_array($e) && !empty($e['id'])) $events[$e['id']] = ($events[$e['id']] ?? []) + $e + ['userInterest' => ['isFollowing' => true]]; }
    catch (VrcAuthError $e) { throw $e; } catch (Throwable $e) {}
    $db = vrc_db();
    $uid = (int)$acc['user_id'];
    $db->beginTransaction();
    $db->prepare('DELETE FROM vrc_events WHERE user_id = ? AND (ends < ? OR starts >= ?)')->execute([$uid, time() - 30 * 86400, strtotime('first day of this month 00:00')]);
    $ins = $db->prepare('INSERT OR REPLACE INTO vrc_events (user_id, id, group_id, group_name, title, description, starts, ends, category, access, image, interested, following, platforms, languages, tags, updated)
                         VALUES (:u, :id, :group_id, :group_name, :title, :description, :starts, :ends, :category, :access, :image, :interested, :following, :platforms, :languages, :tags, :upd)');
    $n = 0;
    foreach ($events as $e) {
        if (!empty($e['deletedAt']) || !empty($e['isDraft'])) continue;
        $row = vrc_event_row($e, $gnames);
        if (!$row) continue;
        $ins->execute(['u' => $uid, 'upd' => time()] + $row);
        $n++;
    }
    $db->commit();
    set_setting('vrc_cal_refresh_' . $uid, (string)time());
    vrc_calendar_push($uid);
    return $n;
}

function vrc_calendar_list(int $uid): array {
    $st = vrc_db()->prepare('SELECT * FROM vrc_events WHERE user_id = ? AND ends >= ? ORDER BY starts');
    $st->execute([$uid, time() - 6 * 3600]);
    return $st->fetchAll();
}

/** Events als iCalendar (für den Dashboard-Kalender und Handy-Kalender) */
function vrc_calendar_ics(int $uid): string {
    $esc = function ($s) { return str_replace(["\\", ";", ",", "\r\n", "\n"], ["\\\\", "\\;", "\\,", "\\n", "\\n"], (string)$s); };
    $out = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//GhostNode//VRC Nexus//DE', 'CALSCALE:GREGORIAN', 'X-WR-CALNAME:VRChat-Gruppen-Events'];
    foreach (vrc_calendar_list($uid) as $e) {
        $out = array_merge($out, ['BEGIN:VEVENT', 'UID:' . $e['id'] . '@vrchat', 'DTSTAMP:' . gmdate('Ymd\THis\Z'), 'DTSTART:' . gmdate('Ymd\THis\Z', (int)$e['starts']), 'DTEND:' . gmdate('Ymd\THis\Z', (int)$e['ends']),
            'SUMMARY:' . $esc(($e['following'] ? '★ ' : '') . $e['title']), 'LOCATION:' . $esc('VRChat' . ($e['group_name'] ? ' – ' . $e['group_name'] : '')),
            'CATEGORIES:' . $esc($e['group_name'] ?: 'VRChat'), 'URL:https://vrchat.com/home/group/' . rawurlencode($e['group_id']) . '/calendar/' . rawurlencode($e['id']),
            'DESCRIPTION:' . $esc(trim($e['description'] . "\n\n" . ($e['interested'] ? $e['interested'] . ' Interessierte · ' : '') . 'aus VRC Nexus')), 'END:VEVENT']);
    }
    $out[] = 'END:VCALENDAR';
    return implode("\r\n", $out) . "\r\n";
}

/** Abo im Dashboard-Kalender (intern, „nexus:<benutzer>“) anlegen/finden */
function vrc_calendar_sub(int $uid, bool $create): ?int {
    require_once __DIR__ . '/calendar.php';
    $st = cal_db()->prepare('SELECT id FROM subscriptions WHERE url = ?');
    $st->execute(['nexus:' . $uid]);
    $id = $st->fetchColumn();
    if ($id || !$create) return $id ? (int)$id : null;
    $u = user_load($uid);
    cal_db()->prepare('INSERT INTO subscriptions (name, url, color, enabled, private, refresh_minutes) VALUES (?, ?, ?, 1, 1, 30)')
            ->execute(['VRChat-Events' . ($u ? ' (' . user_label($u) . ')' : ''), 'nexus:' . $uid, '#38d5e6']);
    return (int)cal_db()->lastInsertId();
}

/** Zwischengespeicherte Events in den Dashboard-Kalender schreiben (falls verbunden) */
function vrc_calendar_push(int $uid): ?array {
    $sub = vrc_calendar_sub($uid, false);
    if (!$sub) return null;
    require_once __DIR__ . '/calendar_ics.php';
    return cal_sync_subscription($sub, true);
}

function vrc_ics_token(int $uid, bool $new = false): string {
    $t = setting('vrc_ics_' . $uid, '');
    if (($t === '' || $new) && !vo_active()) { $t = bin2hex(random_bytes(16)); set_setting('vrc_ics_' . $uid, $t); }
    return $t;
}

// ---------- Dateien: Hochladen & Bilder durchreichen ----------

/** Multipart-Upload an VRChat (Galerie, Icon, Emoji, Sticker) */
function vrc_upload(array &$acc, string $path, array $fields, string $file, string $mime, string $name): array {
    $ch = curl_init(vrc_api_base() . $path);
    $jar = [];
    foreach ($acc['cookie_jar'] as $k => $v) if ($v !== '') $jar[] = $k . '=' . $v;
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_USERAGENT => vrc_user_agent(), CURLOPT_TIMEOUT => 60,
                            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Cookie: ' . implode('; ', $jar)],
                            CURLOPT_POSTFIELDS => $fields + ['file' => new CURLFile($file, $mime, $name)]]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $json = json_decode((string)$raw, true);
    if ($code < 200 || $code >= 300) throw new RuntimeException('Upload abgelehnt: ' . vrc_error_text($code, is_array($json) ? $json : null) . ($code === 403 ? ' (für viele Uploads ist VRC+ nötig)' : ''));
    return is_array($json) ? $json : [];
}

/** Bild einer VRChat-Datei (braucht die Anmeldung) an den Browser durchreichen */
function vrc_proxy_file(array &$acc, string $file_id, int $version): void {
    $jar = [];
    foreach ($acc['cookie_jar'] as $k => $v) if ($v !== '') $jar[] = $k . '=' . $v;
    $ch = curl_init(vrc_api_base() . '/file/' . rawurlencode($file_id) . '/' . $version . '/file');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => vrc_user_agent(),
                            CURLOPT_HTTPHEADER => ['Cookie: ' . implode('; ', $jar)]]);
    $body = curl_exec($ch);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($code !== 200 || !preg_match('#^image/(png|jpe?g|gif|webp)#i', $type)) { http_response_code(404); exit; }
    header('Content-Type: ' . $type);
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');
    echo $body;
}

/** Datei-Eintrag der API -> [id, neueste fertige Version] */
function vrc_file_version(array $f): int {
    $v = 0;
    foreach ((array)($f['versions'] ?? []) as $ver) if (($ver['status'] ?? 'complete') === 'complete' && (int)($ver['version'] ?? 0) > $v && !empty($ver['file'])) $v = (int)$ver['version'];
    return $v ?: max(1, count((array)($f['versions'] ?? [])) - 1);
}

/** Bildadresse für den Browser: VRChat-Dateien laufen über nexus.php?img=…, alles andere direkt */
function vrc_img_url(string $url): string {
    if (preg_match('#/file/(file_[0-9a-f\-]{36})/(\d+)#i', $url, $m)) return 'nexus.php?img=' . $m[1] . '&v=' . $m[2];
    return preg_match('#^https://#', $url) ? $url : '';
}
