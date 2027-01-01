<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Rollen wie bei Discord (Besitzerin, 2026-12-05) – eigene Umsetzung für GhostNode; Discords Rollen-Editor diente nur als Vorbild für
 * Bedienung und Regeln (Rangfolge, „nur unterhalb der eigenen höchsten Rolle“), kein fremder Code.
 *
 * - Mehrere Rollen je Konto (Tabelle user_roles). users.role_id bleibt = höchste Rolle (für ältere Stellen, die nur eine Rolle lesen).
 * - Rechte = Vereinigung der Rechte aller Rollen der Art „normal“ und „verwaltet“; Trenner und Farbrollen geben nie Rechte.
 * - Rang = höchste Position einer Rolle der Art „normal“. Die Besitzerin (auth_account()) steht über allem.
 * - Regeln (bei JEDER Änderung serverseitig geprüft): Rollen anlegen/ändern/löschen/vergeben/entziehen nur strikt UNTER dem eigenen Rang;
 *   nur Rechte vergeben, die man selbst hat; Konten mit gleichem oder höherem Rang nicht bearbeiten; Besitzerin unantastbar;
 *   Standardrolle nicht entziehbar; verwaltete Rollen nie von Hand; SuperAdmin nur durch die Besitzerin mit frischer Bestätigung
 *   (Passwort + 2FA) in der Zentrale – nie über Admin-App, API oder Bot.
 * - Verweigerte Versuche landen als „security“ im Protokoll.
 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../modules/ghostvpn.php';   // 🛡 GhostVPN-Wand: ohne eigenes VPN-Gerät sind RootAdmin/SuperAdmin bei „Pflicht“ normale Admins
require_once __DIR__ . '/userperms.php';   // Einzelne Rechte je Konto (eingerechnet in roles_perms_of)

const ROLE_KINDS = ['normal' => 'Normal', 'trenner' => 'Trenner', 'farbe' => 'Farbrolle', 'verwaltet' => 'Verwaltet', 'gast' => 'Gast (ohne Konto)'];
/**
 * 👤 Rolle „Gast“ (Besitzerin, 2026-12-13/14): Besucherinnen und Besucher OHNE Konto (nicht angemeldet). Genau eine Rolle (Kennung „gast“,
 * Art „gast“, Migration 15), ganz unten, fest: nie vergebbar, nie löschbar, keine Mitglieder, keine 2FA. Rechte nur aus ROLE_GUEST_SAFE_PERMS
 * (ansehen/lesen) – nie schreiben/erstellen, nie Admin, nie 18+. Gast-Zugang ist NICHT Registrierung (die bleibt ein eigener Schalter je Dienst).
 * Wirkt über can() (inc/core/auth.php) für nicht angemeldete Aufrufe.
 */
const ROLE_GUEST_SLUG = 'gast';
/** sichere Erlaubt-Liste für Gäste: nur Rechte, die NUR anzeigen und deren Stellen ohne Konto sicher laufen (can(), kein current_user()['id']) */
const ROLE_GUEST_SAFE_PERMS = ['calendar.private'];
/**
 * 🔑 Reiter „Zugang“ (Besitzerin, 2026-12-14): Dienst-Rechte je Rolle – Reihenfolge = Anzeige. Nie 18+ (ROLE_NSFW_PERMS werden in
 * roles_access_perms() zusätzlich herausgefiltert). Für Gast und Mitglied ist der Standard „aus“ (neue Rechte bekommt niemand automatisch);
 * was eine Rolle schon hatte, bleibt an (die Rechte liegen weiter in role_permissions – der Reiter ist nur eine eigene Ansicht).
 */
const ROLE_ACCESS_PERMS = [
    'chat.access'     => ['GhostChat', 'Matrix-Chat chat.<domain>: anmelden, Räumen beitreten, schreiben'],
    'chat.create'     => ['GhostChat: Räume erstellen', 'Räume und Spaces in GhostChat anlegen (Direktnachrichten gehen auch ohne) – schaltet nur die Besitzerin je Rolle an'],
    'pixelfed.access' => ['GhostPictures', 'Pixelfed pixel.<domain>: mit der GhostID anmelden (jugendfrei)'],
    'social.access'   => ['GhostSocials', 'Mastodon social.<domain>: mit der GhostID anmelden'],
    'cloud.access'    => ['GhostCloud', 'Nextcloud cloud.<domain>: Dateien, Kalender, Kontakte (mit Office: GhostDocs)'],
    'docs.access'     => ['GhostPad', 'Dokumente (CryptPad) cdocs.<domain>: Ende-zu-Ende-verschlüsselt'],
    'panel.access'    => ['GhostServers', 'Gameserver-Panel (Pelican) panel.<domain> + Widget „Gameserver“'],
    'mail.webmail'    => ['GhostMail (Webmail)', 'Postfach unter mail.<domain> mit „Mit GhostNode anmelden“'],
    'mail.send'       => ['Mails senden', 'aus dem Postfach nach außen schreiben (Grenzen je Tag)'],
    'vrcx.access'     => ['VRC Nexus Web', 'eigenes VRChat-Konto im Web verbinden'],
    'push.use'        => ['GhostPush', 'Benachrichtigungen auf den eigenen Geräten (Browser, ntfy-App) – nur neutrale Texte'],
    'community.use'   => ['GhostCommunity', 'GhostProfile, Folgen, Gemerkt, Blockieren, Clubs & Events mit der GhostID – ohne VRChat, nie 18+'],
    'media.browse'    => ['Medien', 'Favoriten, gespeicherte Suchen und Listen in medien.php'],
    'ghosttranslate.use' => ['GhostTranslate', 'Texte übersetzen (uebersetzer.php) – gemeinsames Zeichenkontingent'],
    'planer.use'         => ['GhostPlaner', 'GhostPlaner nutzen: eigene Pläne, Kosten, Aufgaben und Bahn-Suche'],
];
/**
 * Rechte, die NIE automatisch kommen – weder über Systemrollen (Admin, SuperAdmin) noch über den RootAdmin-Status (bewusste Ausnahme von
 * „RootAdmins haben alle Rechte“, Besitzerin 2026-12-14). Nur die Besitzerin hat sie immer; sie schaltet sie je Rolle an (auch an Systemrollen).
 */
const ROLE_OWNER_TOGGLE_PERMS = ['chat.create'];
/**
 * Rechte, die es nur EINZELN je Konto gibt (user_permissions) – keine Rolle kann sie tragen, auch keine Systemrolle. Sagt NICHTS darüber,
 * wer sie vergibt oder sieht: „live.stream“ vergeben Besitzerin und RootAdmin (ROLE_ROOT_GRANT_PERMS), „search.use“ und die Video-Downloader-Rechte „media.dl_*“, „media.webhook“, „medien.telegram“ und „medien.ghostsky18“ nur die Besitzerin (ROLE_GREY_PERMS).
 */
const ROLE_SINGLE_ONLY_PERMS = ['live.stream', 'grauzone.gruppe', 'search.use', 'media.dl_twitch', 'media.dl_youtube', 'media.webhook', 'downloads.admin', 'downloads.extra', 'medien.telegram', 'medien.ghostsky18', 'labels.flausch'];
/**
 * Grauzone (GhostSearch, Besitzerin 2026-12-23; Video-Downloader 2026-12-24): RootAdmin hat es nicht automatisch, für alle außer der Besitzerin unsichtbar, nur sie
 * vergibt und entzieht es, und Passwort/2FA eines freigeschalteten Kontos setzt nur sie zurück.
 * Dazu (Besitzerin 2027-01-01): für andere wirkt jedes dieser Werkzeuge NUR zusammen mit der Grauzonen-Gruppe (ROLE_GREY_GROUP, selbst ein
 * Einzelrecht derselben Art, schaltet allein nichts frei) – durchgesetzt zentral in uperm_live()/uperm_effective() (inc/core/userperms.php).
 */
const ROLE_GREY_GROUP = 'grauzone.gruppe';
const ROLE_GREY_PERMS = [ROLE_GREY_GROUP, 'search.use', 'media.dl_twitch', 'media.dl_youtube', 'media.webhook', 'downloads.extra', 'medien.telegram', 'medien.ghostsky18'];
/** Unsichtbar für alle ohne das Recht, anders als die Grauzone aber automatisch für RootAdmins (Admin-Werkzeuge im Marktplatz) */
const ROLE_HIDDEN_PERMS = ['downloads.admin'];
/** alles, was in Listen, Zählern und allgemeinen Protokollen nicht auftauchen darf */
function roles_secret_perms(): array { return array_merge(ROLE_GREY_PERMS, ROLE_HIDDEN_PERMS); }
/** alles, was nie aus einer Rolle kommt. GN_TEST_SINGLE_ONLY: gedachtes Recht nur für die Tests (Kommandozeile) */
function roles_single_only(): array {
    $t = PHP_SAPI === 'cli' && defined('GN_TEST_SINGLE_ONLY') ? (array)constant('GN_TEST_SINGLE_ONLY') : [];
    return array_values(array_unique(array_merge(ROLE_SINGLE_ONLY_PERMS, $t)));
}
/** verwaltete Rollen: Kennung => [Quelle (Anzeige), öffentlich sichtbar?] */
const ROLE_MANAGED = [
    'verified18' => ['Altersverifizierung (Verified 18+: Nexus oder manuell durch die Besitzerin)', false],
    'vrchat'     => ['VRChat-Verknüpfung (Nexus)', true],
    'supporter'  => ['Nexus-Lizenz-Tag „Supporter“ / „Early Supporter“ oder Ko-fi-Mitgliedschaft – nur ein Dank-Abzeichen, ohne Vorteile', true],
    'gameserver_nutzer' => ['genehmigter Gameserver-Antrag (inc/modules/gsantrag.php) – gibt nur die Anmeldung im Gameserver-Panel', false],
    'creator'    => ['Creator-Seite (freigeschaltet) oder Nexus-Tag „creator“', true],
    'markt_verkaeufer' => ['VRChat-Abzeichen „Verkäufer in der Creator-Economy“ auf dem verbundenen, geprüften VRChat-Konto (inc/modules/marktverkauf.php) – gibt nur das Recht „Im Marktplatz verkaufen“, nie VIP', false],
];
/** Rechte, die die Rolle „Verified 18+“ nie geben kann (18+ prüft immer die Verifizierung selbst) */
const ROLE_NSFW_PERMS = ['nsfw.view', 'nsfw.browse', 'settings.nsfw', 'nexus.age', 'darkroom.access', 'chat18.moderate', 'ghost18.use', 'ghost18.vault_dauerauf', 'adult.moderate', 'medien.storagebox', 'medien.ghostsky18'];
/** Rechte, die nur die Besitzerin einer Rolle HINZUFÜGEN darf (Entziehen darf, wer die Rolle verwalten darf) – 🔞 Darkroom */
const ROLE_OWNER_GRANT_PERMS = ['darkroom.access', 'chat18.moderate', 'ghost18.use', 'ghost18.vault_dauerauf', 'grauzone.gruppe', 'search.use', 'media.dl_twitch', 'media.dl_youtube', 'media.webhook', 'downloads.admin', 'downloads.extra', 'medien.telegram', 'medien.ghostsky18'];   // 🔞 GhostStrip Chat moderieren und 🔞 Ghost18: ebenso nur die Besitzerin; 🔎 GhostSearch
/**
 * 🔞 18+-Moderator (Besitzerin 2026-12-19: „18+ bekommt eine Permission, die nur RootAdmin vergeben kann“): Rechte, die NUR RootAdmin (und die
 * Besitzerin, die über RootAdmin steht) einer Rolle hinzufügen ODER entziehen und Rollen mit diesem Recht vergeben/entziehen darf – serverseitig
 * in roles_set_perms/roles_assign_why/roles_remove/roles_duplicate/roles_copy_perms, protokolliert. Nie automatisch über Systemrollen; RootAdmin hat
 * es über seinen Status (alle Rechte), die Besitzerin immer. Wirkt nur mit eigenem Verified 18+ (adult_mod_ok, inc/modules/age18acc.php).
 */
const ROLE_ROOT_GRANT_PERMS = ['adult.moderate', 'medien.storagebox', 'debug.panel', 'debug.perm_explain', 'debug.preview_any', 'debug.log_view', 'debug.mail_preview', 'debug.cache_clear', 'debug.flags', 'ghostlinks.create', 'live.stream'];   // 🔗 GhostLinks: nie von selbst (Besitzerin 2026-12-23); 🐞 debug.*: nie für Gäste, nie automatisch über Systemrollen
/** 🛡 GhostVPN-Pflicht an einer Rolle (eine Pflicht, kein Recht): setzt, wer Rollen verwalten darf; entfernt nur die Besitzerin (2026-12-20) */
const ROLE_VPN_PFLICHT = 'zentrale.vpn_pflicht';
/** Hintergrund, gegen den Rollenfarben ≥ 4.5:1 haben müssen (hellste dunkle Fläche: --gn-surface-2) */
const ROLE_BG = '#121c2a';
const ROLE_MIN_CONTRAST = 4.5;

/** Kurztitel je Recht für die Schalter (Erklärung = Text aus PERMISSIONS) */
const ROLE_PERM_TITLES = [
    'downloads.admin' => 'Admin-Werkzeuge', 'downloads.extra' => 'Weitere Werkzeuge',
    'search.use' => 'GhostSearch', 'media.dl_twitch' => 'Video-Downloader Twitch', 'media.dl_youtube' => 'Video-Downloader YouTube', 'media.webhook' => 'GhostMedia-Webhooks',
    'admin.access' => 'Zentrale öffnen', 'users.view' => 'Benutzer ansehen', 'users.manage' => 'Benutzer verwalten', 'roles.manage' => 'Rollen verwalten',
    'invites.manage' => 'Einladungen', 'pages.manage' => 'Seiten verwalten', 'system.manage' => 'System', 'panel.access' => 'Gameserver-Panel',
    'social.access' => 'Mastodon', 'social.moderate' => 'Mastodon moderieren', 'federation.moderate' => 'Föderation moderieren', 'audit.view' => 'Protokoll ansehen', 'audit.export' => 'Protokoll exportieren',
    'announce.manage' => 'Ankündigungen', 'backup.download' => 'Backups', 'database.manage' => 'Datenbank', 'database.admin' => 'phpMyAdmin', 'server.actions' => 'Claude: Server-Aktionen', 'mail.mcp' => 'Claude: GhostMail',
    'security.manage' => 'Sicherheit', 'sessions.manage' => 'Sitzungen', 'settings.nsfw' => 'NSFW-Schalter', 'nsfw.view' => 'NSFW-Links sehen',
    'links.edit' => 'Links bearbeiten', 'ghostlinks.create' => 'GhostLinks', 'ghostlinks.manage' => 'GhostLinks moderieren', 'labels.manage' => 'GhostLabels moderieren', 'labels.flausch' => 'GhostLabels: Flauschbande vergeben', 'live.stream' => 'GhostLive: senden', 'planer.use' => 'GhostPlaner', 'live.moderate' => 'GhostLive moderieren', 'ghosttranslate.use' => 'GhostTranslate', 'ghosttranslate.manage' => 'GhostTranslate verwalten', 'pages.edit' => 'Seiteninhalte', 'feed.edit' => 'Feeds', 'linkcheck.run' => 'Link-Check', 'widgets.manage' => 'Startseiten-Widgets',
    'nsfw.browse' => '18+-Galerie', 'media.browse' => 'Medien', 'countdown.edit' => 'Countdowns', 'calendar.edit' => 'Termine bearbeiten', 'calendar.private' => 'Private Termine',
    'calendar.subscriptions' => 'Kalender-Abos', 'budget.access' => 'Budget', 'con.access' => 'Con-Rechner', 'vrcx.access' => 'VRC Nexus Web', 'community.use' => 'GhostCommunity', 'push.use' => 'GhostPush',
    'discord.manage' => 'Discord', 'furhub.moderate' => 'Furry Hub moderieren', 'posters.view' => 'Poster ansehen', 'posters.upload' => 'Poster hochladen',
    'posters.edit' => 'Poster bearbeiten', 'posters.manage' => 'Poster verwalten', 'roadmap.edit' => 'Roadmap', 'vip.manage' => 'VIP-Listen',
    'market.submit' => 'Plugins einreichen', 'market.manage' => 'Marktplatz verwalten', 'market.sell' => 'Im Marktplatz verkaufen', 'nexus.age' => '18+ entziehen', 'nexus.community' => 'Nexus-Community',
    'licenses.manage' => 'Lizenzen & Tags', 'voice.admin' => 'Sprachräume verwalten', 'collab.moderate' => 'Kollab-Suche moderieren',
    'newsletter.manage' => 'Newsletter', 'voice.moderate' => 'Sprachräume moderieren', 'creator.page' => 'Creator-Seite', 'creator.moderate' => 'Creator moderieren', 'creator.verify' => 'Creator verifizieren',
    'contests.create' => 'Wettbewerbe anlegen', 'contests.manage' => 'Wettbewerbe verwalten', 'showcase.edit' => 'Showcase', 'tutorials.write' => 'Tutorials schreiben',
    'archive.manage' => 'Archiv', 'feedback.manage' => 'Rückmeldungen', 'stats.view' => 'Statistik', 'help.edit' => 'Hilfe-Wiki',
    'tutorials.review' => 'Tutorials prüfen', 'spaces.manage' => 'Community-Räume', 'automod.review' => 'Auto-Moderation prüfen',
    'avatars.moderate' => 'Profilbilder moderieren', 'upload.moderate' => 'Uploads moderieren', 'automod.manage' => 'Auto-Moderation einstellen', 'mail.send' => 'Mails senden',
    'mail.webmail' => 'Webmail', 'mail.admin' => 'Admin-Postfach', 'bans.manage' => 'Banne & Sperren', 'status.manage' => 'Status-Hinweise',
    'instagram.manage' => 'Instagram', 'rules.manage' => 'Regeln', 'gameserver.approve' => 'Gameserver-Anträge', 'docs.access' => 'Dokumente', 'cloud.access' => 'Nextcloud', 'pixelfed.access' => 'GhostPictures (Pixelfed)', 'chat.access' => 'GhostChat', 'chat.create' => 'GhostChat: Räume erstellen', 'gamehub.moderate' => 'GhostGames moderieren', 'movie.manage' => 'GhostMovie verwalten',
    'darkroom.access' => '18+ Darkroom',
    'chat18.moderate' => '18+ GhostStrip Chat moderieren',
    'ghost18.use' => 'Ghost18',
    'ghost18.vault_dauerauf' => 'Ghost18: Tresor dauerhaft offen',
    'adult.moderate' => '18+-Moderator',
    'medien.storagebox' => 'Storagebox-Galerie', 'medien.telegram' => 'Telegram-Medien', 'medien.ghostsky18' => 'GhostMedia: Bluesky', 'grauzone.gruppe' => 'Grauzonen-Gruppe',
    'debug.panel' => 'Debug-Leiste', 'debug.perm_explain' => 'Warum erlaubt/verboten?', 'debug.preview_any' => 'Ansicht als jede Rolle', 'debug.log_view' => 'Fehlerprotokoll lesen',
    'debug.mail_preview' => 'Mail-Vorschau', 'debug.cache_clear' => 'Zwischenspeicher leeren', 'debug.flags' => 'Schalter ansehen',
    'zentrale.vpn_pflicht' => 'GhostVPN-Pflicht (Zentrale)',
];

class RoleDenied extends InvalidArgumentException {}

// ---------------------------------------------------------------- Lesen

function role_row(int $id): ?array {
    $st = site_db()->prepare('SELECT * FROM roles WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
function role_by_slug(string $slug): ?array {
    $st = site_db()->prepare('SELECT * FROM roles WHERE slug = ? ORDER BY id LIMIT 1'); $st->execute([$slug]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/** alle Rollen, höchste zuerst */
function roles_all(): array { return site_db()->query('SELECT * FROM roles ORDER BY position DESC, id')->fetchAll(PDO::FETCH_ASSOC); }
/** Mitgliederzahl je Rolle */
function roles_member_counts(): array {
    $o = []; foreach (site_db()->query('SELECT role_id, COUNT(*) AS n FROM user_roles GROUP BY role_id')->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['role_id']] = (int)$r['n'];
    return $o;
}
function role_is_super(array $r): bool { return (string)($r['slug'] ?? '') === 'superadmin'; }
function role_kind(array $r): string { $k = (string)($r['kind'] ?? 'normal'); return isset(ROLE_KINDS[$k]) ? $k : 'normal'; }
/** 👤 die Rolle „Gast“ (Besucher ohne Konto)? – Kennung UND Art müssen stimmen */
function role_is_guest(array $r): bool { return (string)($r['slug'] ?? '') === ROLE_GUEST_SLUG && (string)($r['kind'] ?? '') === 'gast'; }
/** die Gast-Rolle (oder null, solange Migration 15 noch nicht lief) */
function roles_guest_row(): ?array {
    try { $st = site_db()->prepare("SELECT * FROM roles WHERE slug = ? AND kind = 'gast' ORDER BY id LIMIT 1"); $st->execute([ROLE_GUEST_SLUG]); $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); return $r ?: null; }
    catch (Throwable $e) { return null; }
}
/**
 * Rechte für Besucher ohne Konto: Rechte der Gast-Rolle ∩ sichere Erlaubt-Liste, nie 18+, nie Rechte, die nur die Besitzerin vergibt.
 * Jeder Fehler → keine Rechte (fail closed). Gemerkt je Anfrage ($reset für Tests).
 */
function roles_guest_permissions(bool $reset = false): array {
    static $memo = null;
    if ($reset) $memo = null;
    if ($memo !== null) return $memo;
    $g = roles_guest_row();
    if (!$g) return $memo = [];
    try { $st = site_db()->prepare('SELECT permission FROM role_permissions WHERE role_id = ?'); $st->execute([(int)$g['id']]); $p = $st->fetchAll(PDO::FETCH_COLUMN); }
    catch (Throwable $e) { return $memo = []; }
    return $memo = array_values(array_diff(array_intersect(ROLE_GUEST_SAFE_PERMS, $p, array_keys(PERMISSIONS)), ROLE_NSFW_PERMS, ROLE_OWNER_GRANT_PERMS, ROLE_OWNER_TOGGLE_PERMS));
}
/**
 * 🔞 harte Grenze für die Rolle „Gast“ (Besitzerin 2026-12-20): 18+-Rechte (ROLE_NSFW_PERMS, nur-Besitzerin-Darkroom/Ghost18, nur-RootAdmin-18+-Moderator,
 * alles mit „nsfw“/„18“/„darkroom“ im Namen) bekommt die Gast-Rolle NIE – Gäste haben keine Altersprüfung. Gilt auch für RootAdmin und Besitzerin.
 */
function roles_guest_hard_stop(string $perm): bool {
    return in_array($perm, ROLE_NSFW_PERMS, true) || in_array($perm, ROLE_OWNER_GRANT_PERMS, true) || in_array($perm, ROLE_ROOT_GRANT_PERMS, true)
        || strpos($perm, 'debug.') === 0 || strpos($perm, 'nsfw') !== false || strpos($perm, '18') !== false || strpos($perm, 'darkroom') !== false;
}
/**
 * Darf $actor dieses Recht der Gast-Rolle geben? Ansehen-Liste (ROLE_GUEST_SAFE_PERMS): wie bisher. Alles andere (Konto nötig, wirkt für Besucher
 * ohne Konto nicht – roles_guest_permissions bleibt auf die sichere Liste begrenzt): nur Besitzerin/RootAdmin in eigener 2FA-Web-Sitzung
 * (roles_is_owner → nie „Ansicht als Rolle“, nie API/Bot) und nie ein 18+-Recht.
 */
function roles_guest_perm_ok(array $actor, string $perm): bool {
    if (roles_guest_hard_stop($perm)) return false;
    return in_array($perm, ROLE_GUEST_SAFE_PERMS, true) || roles_is_owner($actor);
}
// ---------------------------------------------------------------- Pseudo-Rollen „Besitzerin“ und „RootAdmin“ (nur Optik)
/**
 * 👑 Besitzerin und 🗝️ RootAdmin stehen im Rollen-Editor als feste Ränge ganz oben (Besitzerin 2026-12-20). Sie sind KEINE Zeilen der Tabelle roles:
 * Mitglieder kommen aus dem Server (Besitzerin: das echte Konto, RootAdmin: Liste `ghostnode rootadmin`), nie über Editor/Bot/API vergebbar,
 * Rechte immer „alles“ und nicht änderbar. Änderbar ist nur die Optik (Name, Farbe, Symbol) – gespeichert additiv als Einstellungen
 * rank_<key>_name|color|icon. Quelle für Rang-Anzeigen (user_rank() u. a.); Standardwerte = bisherige feste Texte.
 */
const ROLE_PSEUDO = ['owner' => ['Besitzerin', '#f3c262', '👑'], 'root' => ['RootAdmin', '#5ec8ff', '🗝️']];
/** Optik eines Rangs → [name, color, icon] (Standardwerte, wenn nichts gespeichert/ungültig) */
function roles_pseudo_style(string $key): array {
    $d = ROLE_PSEUDO[$key] ?? null;
    if (!$d) return ['', '#8fb8ff', ''];
    $name = trim(setting('rank_' . $key . '_name', '')); $col = trim(setting('rank_' . $key . '_color', '')); $ic = trim(setting('rank_' . $key . '_icon', ''));
    return [$name !== '' && mb_strlen($name) <= 40 ? $name : $d[0], preg_match('/^#[0-9a-fA-F]{6}$/', $col) ? strtolower($col) : $d[1], $ic !== '' && mb_strlen($ic) <= 8 ? $ic : $d[2]];
}
/** darf $actor die Optik ändern? Besitzerin: nur die echte Besitzerin; RootAdmin: Besitzerin + RootAdmin (eigene 2FA-Web-Sitzung); nie „Ansicht als Rolle“ */
function roles_pseudo_edit_why(array $actor, string $key): string {
    if (!isset(ROLE_PSEUDO[$key])) return 'Rang nicht gefunden.';
    if (!empty($actor['preview']) || empty($actor['id'])) return 'In „Ansicht als Rolle“ gesperrt.';
    if ($key === 'owner') return roles_is_real_owner($actor) ? '' : 'Die Optik der Besitzerin ändert nur sie selbst.';
    return roles_is_owner($actor) ? '' : 'Die Optik von RootAdmin ändern nur die Besitzerin und RootAdmin.';
}
/** nur Optik speichern (Name, Farbe, Symbol); Rechte/Mitglieder gibt es hier nicht */
function roles_pseudo_save(array $actor, string $key, array $in): string {
    if ($w = roles_pseudo_edit_why($actor, $key)) roles_deny($actor, 'Rang „' . ROLE_PSEUDO[$key][0] . '“', $w);
    $name = trim((string)($in['name'] ?? '')); $col = trim((string)($in['color'] ?? '')); $ic = trim((string)($in['icon'] ?? ''));
    if ($name === '' || mb_strlen($name) > 40) throw new InvalidArgumentException('Name: 1–40 Zeichen.');
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $col)) throw new InvalidArgumentException('Farbe: Hex-Wert wie #f3c262.');
    if (mb_strlen($ic) > 8 || preg_match('/[<>"\'&]/', $ic)) throw new InvalidArgumentException('Symbol: höchstens ein kurzes Emoji.');
    [$col] = roles_color_fix(strtolower($col));   // lesbar auf dunkel (≥ 4.5:1) wie normale Rollenfarben
    set_setting('rank_' . $key . '_name', $name); set_setting('rank_' . $key . '_color', $col); set_setting('rank_' . $key . '_icon', $ic);
    audit('Rang-Optik geändert', ROLE_PSEUDO[$key][0] . ' → ' . $name . ' ' . $col, 'info', $actor);
    return 'Rang „' . $name . '“ gespeichert (nur Optik).';
}
/** Rechte/Mitglieder der festen Ränge: immer abgelehnt (Besitzerin: „alles“; RootAdmin: Server-Liste) */
function roles_pseudo_set_perms(array $actor, string $key, array $wanted): int {
    roles_deny($actor, 'Rang „' . (ROLE_PSEUDO[$key][0] ?? $key) . '“', 'Alle Rechte – fest, nicht änderbar. Mitglieder kommen vom Server, nie aus dem Editor.');
    return 0;
}
/** Mitglieder: Besitzerin = das echte Konto, RootAdmin = Server-Liste (nur Anzeige) → [Namen] */
function roles_pseudo_members(string $key): array {
    if ($key === 'owner') { $o = function_exists('auth_account') ? auth_account() : null; return $o ? [(string)($o['username'] ?? '')] : []; }
    try { return array_values(array_filter(array_map('strval', sv_superusers()))); } catch (Throwable $e) { return []; }
}

/**
 * „Ansicht als Rolle“ für $r erlaubt? '' = ja, sonst der Grund. Wie bisher: eigene Rollen oder Rollen unter dem Rang (roles.manage). Zusätzlich mit
 * debug.preview_any (ohne roles.manage): jede normale Rolle – nie Gast/Trenner/Farbrolle, nie Systemrollen oder Rollen mit nur-RootAdmin/Besitzerin-Rechten;
 * die Vorschau zählt nie als RootAdmin/Besitzerin.
 */
function roles_preview_why(array $me, array $r): string {
    $k = role_kind($r);
    if ($k === 'gast') return '„Ansicht als Gast“ gibt es nicht – zum Prüfen bitte abmelden oder ein privates Fenster öffnen.';
    if ($k === 'trenner' || $k === 'farbe') return 'Diese Rolle gibt keine Rechte.';
    if (!empty($me['preview'])) return 'Schon in einer Vorschau.';
    if (in_array((int)$r['id'], $me['role_ids'] ?? [], true) || roles_manage_why($me, $r) === '') return '';
    // 🔞 nie 18+-Rollen (18+-Recht oder 18+-Name) – sonst stünden ihre Namen auf der Debug-Seite für Personen ohne 18+-Tor; nie SuperAdmin
    if (dbg_preview_any_ok($me) && !(int)$r['is_system'] && !role_is_super($r) && !preg_match('/18|nsfw|🔞|darkroom|adult/iu', (string)$r['name'] . ' ' . (string)($r['slug'] ?? ''))
        && !array_intersect(role_permissions((int)$r['id']), array_merge(roles_restricted_grant_perms(), ROLE_NSFW_PERMS))) return '';
    return 'Ansicht nur für eigene Rollen oder Rollen unter deinem Rang.';
}
/** Dienst-Rechte des Reiters „🔑 Zugang“ (nur existierende, nie 18+) → [Recht => [Titel, Erklärung]] */
function roles_access_perms(): array {
    $o = [];
    foreach (ROLE_ACCESS_PERMS as $k => $v) if (isset(PERMISSIONS[$k]) && !in_array($k, ROLE_NSFW_PERMS, true) && strpos($k, 'nsfw') === false && strpos($k, '18') === false) $o[$k] = $v;
    return $o;
}
/** Rechte, die nur die Besitzerin einer Rolle HINZUFÜGEN darf (🔞 Darkroom/GhostStrip + chat.create) */
function roles_owner_add_perms(): array { return array_values(array_unique(array_merge(ROLE_OWNER_GRANT_PERMS, ROLE_OWNER_TOGGLE_PERMS))); }

/** Standardrolle („Mitglied“): Registrierungs-Rolle, sonst „Mitglied“, sonst die unterste normale Rolle */
function roles_default_id(): int {
    static $memo = null;
    if ($memo !== null && $memo[0] === setting('reg_role', '0')) return $memo[1];
    $db = site_db(); $id = (int)setting('reg_role', '0');
    $ok = function (int $id) use ($db): bool { if ($id <= 0) return false; $s = $db->prepare("SELECT id FROM roles WHERE id = ? AND is_system = 0 AND kind = 'normal'"); $s->execute([$id]); $v = $s->fetchColumn(); $s->closeCursor(); return (bool)$v; };
    if (!$ok($id)) $id = (int)$db->query("SELECT id FROM roles WHERE name = 'Mitglied' AND is_system = 0 AND kind = 'normal' ORDER BY id LIMIT 1")->fetchColumn();
    if (!$ok($id)) $id = (int)$db->query("SELECT id FROM roles WHERE is_system = 0 AND kind = 'normal' ORDER BY position, id LIMIT 1")->fetchColumn();
    $memo = [setting('reg_role', '0'), $id];
    return $id;
}

/** Rollen eines Kontos (höchste zuerst) */
function roles_user_rows(int $uid): array {
    $st = site_db()->prepare('SELECT r.*, ur.added_at, ur.added_by FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id = ? ORDER BY r.position DESC, r.id');
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/** höchste Rolle (für users.role_id): Systemrollen zuerst, dann Rang; ohne normale Rolle die höchste überhaupt */
function roles_top(array $rows): ?array {
    $best = null; $bestAny = null;
    foreach ($rows as $r) {
        $key = [(int)$r['is_system'], (int)$r['position'], -(int)$r['id']];
        if ($bestAny === null || $key > $bestAny[0]) $bestAny = [$key, $r];
        if (role_kind($r) !== 'normal') continue;
        if ($best === null || $key > $best[0]) $best = [$key, $r];
    }
    return $best[1] ?? $bestAny[1] ?? null;
}

/**
 * Abgleich mit users.role_id (Kompatibilität): fehlt user_roles noch, wird die Rolle übernommen; hat eine ältere Stelle role_id direkt
 * geändert (≠ höchste Rolle), gilt das als „genau diese Rolle“ – andere normale Rollen fallen weg (nie mehr Rechte als gewollt),
 * verwaltete und Farbrollen bleiben.
 */
function roles_user_reconcile(int $uid, int $role_id): array {
    $rows = roles_user_rows($uid);
    $top = roles_top($rows);
    if ($top && (int)$top['id'] === $role_id) return $rows;
    if (!role_row($role_id)) return $rows;
    $db = site_db();
    $db->prepare("DELETE FROM user_roles WHERE user_id = ? AND role_id <> ? AND role_id IN (SELECT id FROM roles WHERE kind NOT IN ('verwaltet', 'farbe'))")->execute([$uid, $role_id]);
    $db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$uid, $role_id]);
    return roles_user_rows($uid);
}

/** users.role_id = höchste Rolle setzen (nach jeder Änderung der Mitgliedschaft) */
function roles_sync_compat(int $uid): void {
    $top = roles_top(roles_user_rows($uid));
    if ($top) site_db()->prepare('UPDATE users SET role_id = ? WHERE id = ? AND role_id <> ?')->execute([(int)$top['id'], $uid, (int)$top['id']]);
}

// ---------------------------------------------------------------- 👑 RootAdmin (Server-Liste)

if (!defined('SV_SUPERUSERS_FILE')) define('SV_SUPERUSERS_FILE', '/etc/ghostnode/superusers');   // Tests lenken auf einen Wegwerf-Ordner um
/**
 * 9.5.3 (Besitzerin): RootAdmin-Liste vom Server (nur root schreibt: „ghostnode rootadmin @name“, Zentrale → 👑 RootAdmin über den Agent).
 * Fehlt die Datei, ist sie nicht lesbar oder leer → [] = niemand ist RootAdmin (fail closed). Eine Stelle für Webseite, Server-Aufträge,
 * Admin-Geräte und die Rechte-Auflösung (roles_perms_of).
 */
function sv_superusers(): array {
    $f = SV_SUPERUSERS_FILE;
    $l = @is_readable($f) ? @file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    if (!is_array($l)) return [];
    return array_values(array_filter(array_map(fn($x) => strtolower(trim((string)$x)), $l), fn($x) => $x !== '' && $x[0] !== '#'));
}
/**
 * 👑 Besitzerin auf dem Server (owner > superuser, Lead 2026-12-13): root trägt ihren Webseiten-Namen einmal ein („ghostnode rootadmin besitzerin NAME“,
 * /etc/ghostnode/besitzerin, genau ein Name) – der Root-Agent kennt sie sonst nicht. Fehlt/unlesbar/mehr als ein Name → '' (fail closed).
 */
if (!defined('SV_OWNER_FILE')) define('SV_OWNER_FILE', dirname(SV_SUPERUSERS_FILE) . '/besitzerin');   // Tests: liegt neben der Wegwerf-Liste
function sv_owner_anchor(): string {
    $l = @is_readable(SV_OWNER_FILE) ? @file(SV_OWNER_FILE, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
    if (!is_array($l)) return '';
    $n = array_values(array_filter(array_map(fn($x) => roles_su_norm((string)$x), $l), fn($x) => $x !== '' && $x[0] !== '#'));
    return count($n) === 1 ? $n[0] : '';
}
/** Name so, wie die RootAdmin-Liste vergleicht: ohne „@“, ohne Leerzeichen außen, ohne Groß/Klein (auch Umlaute) */
function roles_su_norm(string $n): string { return mb_strtolower(ltrim(trim($n), '@')); }
/** IDs aller Konten, deren Name normalisiert $norm ist (SQLite-NOCASE kennt nur A–Z → in PHP vergleichen) */
function roles_su_holders(string $norm): array {
    $ids = [];
    foreach (site_db()->query('SELECT id, username FROM users')->fetchAll(PDO::FETCH_ASSOC) as $r) if (roles_su_norm((string)$r['username']) === $norm) $ids[] = (int)$r['id'];
    return $ids;
}
/**
 * Steht dieses Konto auf der RootAdmin-Liste? Nie während „Ansicht als Rolle“; ohne lesbare Liste nie (fail closed).
 * Die Liste kennt nur Namen: gibt es mehr als ein Konto mit diesem Namen (z. B. „Ärger“/„ärger“ – SQLite-NOCASE trennt Umlaute)
 * oder ist dieses Konto nicht das eine, ist niemand RootAdmin (fail closed – nie die falsche Person).
 */
function roles_is_superuser(?array $u, bool $raw = false): bool {
    if (!$u || !empty($u['preview'])) return false;
    // 👑 Hauptregel der Besitzerin (2026-12-19): „RootAdmin = keine Limits … nur Login-Schutz“ – die GhostVPN-Wand (#89) stuft RootAdmin nicht
    // mehr herunter ($raw bleibt als Parameter für ältere Aufrufer, wirkt gleich).
    $name = roles_su_norm((string)($u['username'] ?? ''));
    if ($name === '') return false;
    try {
        $listed = in_array($name, array_map('roles_su_norm', sv_superusers()), true);
        $owner = !$listed && $name === sv_owner_anchor();   // 👑 Besitzerin (Server-Eintrag) – zählt nur, wenn dieses Konto wirklich die Besitzerin ist
        if (!$listed && !$owner) return false;
        $h = roles_su_holders($name);
        if ($owner && (count($h) !== 1 || $h[0] !== auth_owner_id())) return false;
    } catch (Throwable $e) { return false; }
    return count($h) === 1 && (empty($u['id']) || $h[0] === (int)$u['id']);
}
/**
 * Name gesperrt, weil er auf der RootAdmin-Liste steht und nicht schon der eigene des Kontos $uid ist (0 = neues Konto)?
 * Sonst würde, wer ein gelöschtes/umbenanntes RootAdmin-Konto „beerbt“ (Registrierung, Discord, Einladung, Umbenennen), RootAdmin
 * mit allen Rechten. Ausnahme: allererstes Konto (Einrichtung, noch niemand da). Liste nicht lesbar → niemand ist RootAdmin → frei.
 */
function roles_su_name_blocked(string $name, int $uid = 0): bool {
    $n = roles_su_norm($name);
    if ($n === '') return false;
    try { if (!in_array($n, array_map('roles_su_norm', sv_superusers()), true) && $n !== sv_owner_anchor()) return false; } catch (Throwable $e) { return false; }   // 👑 auch der Name der Besitzerin
    if ($uid > 0) {
        $st = site_db()->prepare('SELECT username FROM users WHERE id = ?'); $st->execute([$uid]); $cur = $st->fetchColumn(); $st->closeCursor();
        if ($cur !== false && roles_su_norm((string)$cur) === $n) return false;   // eigener Name (auch andere Schreibweise)
        return true;
    }
    return (int)site_db()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0;
}

/**
 * Rechte aus Rollen-Zeilen (Vereinigung; Trenner/Farbrollen nie; „Verified 18+“ nie 18+-Rechte) → [Rechte, Systemrolle?]
 * $who = das Konto (mit „username“): Besitzerin, 2026-12-13 – jeder RootAdmin (sv_superusers) hat IMMER ALLE Rechte, auch die, die nur die
 * Besitzerin vergibt (ROLE_OWNER_GRANT_PERMS, z. B. 🔞 Darkroom), unabhängig von seinen Rollen. Nur durch den Status – vergeben kann er sie
 * trotzdem nicht (roles_set_perms/roles_assign_why prüfen roles_is_owner). Liste weg/unlesbar → nur die Rechte der Rollen.
 * Ausnahme ROLE_GREY_PERMS (🔎 GhostSearch): auch der RootAdmin-Status gibt sie nicht.
 * Das Recht allein öffnet nie den Darkroom: dr_deny_reason prüft weiter Verified 18+, 2FA, Bann, Not-Aus je Person.
 * Hier – und nur hier – kommen auch die Einzelrechte des Kontos dazu (inc/core/userperms.php): nur mit $who['id'] und nie in „Ansicht als Rolle“.
 * $single = nur diese Einzelrechte zählen (null = alle wirksamen des Kontos).
 */
function roles_perms_of(array $rows, ?array $who = null, ?array $single = null): array {
    $ids = []; $sys = false; $v18 = [];
    foreach ($rows as $r) {
        $k = role_kind($r);
        if ($k === 'trenner' || $k === 'farbe' || $k === 'gast') continue;   // 👤 Gast gibt Konten nie Rechte (nur Besuchern ohne Konto, roles_guest_permissions)
        if ($k === 'normal' && (int)$r['is_system']) $sys = true;
        $ids[] = (int)$r['id'];
        if ((string)($r['slug'] ?? '') === 'verified18') $v18[(int)$r['id']] = true;
    }
    $p = [];
    if ($ids) {
        $st = site_db()->prepare('SELECT role_id, permission FROM role_permissions WHERE role_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (isset($v18[(int)$r['role_id']]) && in_array($r['permission'], ROLE_NSFW_PERMS, true)) continue;
            if (isset(PERMISSIONS[$r['permission']]) && !in_array($r['permission'], roles_single_only(), true)) $p[$r['permission']] = true;
        }
    }
    // Einzelrechte (nur Geben): gültige, bekannte – gelten auch ohne Rolle; der Rang ändert sich dadurch nicht
    if ($who !== null && empty($who['preview'])) foreach ($single ?? uperm_effective((int)($who['id'] ?? 0)) as $k) $p[$k] = true;
    // 💬 chat.create (ROLE_OWNER_TOGGLE_PERMS): die Besitzerin hat es immer; sonst NUR aus einer Rolle, der sie es gegeben hat – nie über RootAdmin/Systemrolle
    $own = false;
    try { $own = $who !== null && empty($who['preview']) && !empty($who['id']) && (int)$who['id'] === auth_owner_id(); } catch (Throwable $e) { $own = false; }   // ohne user_load (sonst Rekursion)
    $toggle = fn(string $k) => (!in_array($k, ROLE_OWNER_TOGGLE_PERMS, true) || isset($p[$k]) || $own) && (!in_array($k, ROLE_GREY_PERMS, true) || isset($p[$k]) || $own);
    if ($who !== null && roles_is_superuser($who)) return [array_values(array_filter(array_keys(PERMISSIONS), $toggle)), $sys];
    if (!$ids && !$own && !$p) return [[], false];
    // Systemrollen: alle Rechte – außer denen, die nur die Besitzerin vergibt (🔞 Darkroom); die kommen nur aus einer Rolle, der sie sie gegeben hat
    // 🔞 18+-Moderator (ROLE_ROOT_GRANT_PERMS): nie automatisch über eine Systemrolle; die Besitzerin hat es immer (kein Aussperren)
    if ($sys) return [array_values(array_filter(array_keys(PERMISSIONS), fn($k) => (!in_array($k, ROLE_OWNER_GRANT_PERMS, true) || isset($p[$k]) || ($own && in_array($k, ROLE_GREY_PERMS, true))) && (!in_array($k, ROLE_ROOT_GRANT_PERMS, true) || isset($p[$k]) || $own) && (!in_array($k, roles_single_only(), true) || isset($p[$k]) || $own) && $toggle($k))), true];
    if (isset($p['system.manage'])) $p['status.manage'] = true;   // 9.6: Status-Hinweise erbt von „System“
    if ($own) foreach (array_merge(ROLE_OWNER_TOGGLE_PERMS, ROLE_ROOT_GRANT_PERMS, roles_single_only()) as $k) if (isset(PERMISSIONS[$k])) $p[$k] = true;
    return [array_keys($p), false];
}

/** Rechte eines Kontos ohne Sitzung (API, Abgleiche) */
function roles_user_permissions(int $uid): array {
    $st = site_db()->prepare('SELECT id, username, role_id FROM users WHERE id = ?'); $st->execute([$uid]); $row = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$row) return [];
    return roles_perms_of(roles_user_reconcile($uid, (int)$row['role_id']), $row)[0];   // 👑 RootAdmin: alle Rechte
}

/** Anzeigefarbe: gewählte Farbrolle, sonst Farbe der höchsten Rolle */
function roles_display_color(array $rows, string $fallback = '#38d5e6'): string {
    foreach ($rows as $r) if (role_kind($r) === 'farbe') return (string)$r['color'];
    $t = roles_top($rows);
    return $t ? (string)$t['color'] : $fallback;
}

/** öffentlich gezeigte Abzeichen (höchste zuerst): ohne Trenner, Farbrollen, Standardrolle und ohne „Verified 18+“ */
function roles_public_badges(array $rows): array {
    $def = roles_default_id(); $out = [];
    foreach ($rows as $r) {
        $k = role_kind($r);
        if ($k === 'trenner' || $k === 'farbe' || (int)$r['id'] === $def) continue;
        if ($k === 'verwaltet' && !(ROLE_MANAGED[(string)$r['slug']][1] ?? false)) continue;
        $out[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'color' => (string)$r['color'], 'icon' => (string)$r['icon'], 'hoist' => (int)$r['hoist']];
    }
    return $out;
}
/**
 * Abzeichen-Leiste: für die Besitzerin zuerst „👑 Besitzerin“ (keine Rolle, nur aus auth_account() abgeleitet), dann die Rollen
 * (höchste zuerst, höchstens $max, Rest als „+n“). $uid = Konto (für die Besitzerin-Marke).
 */
function roles_badges_html(array $rows, int $max = 4, int $uid = 0): string {
    $h = '';
    if ($uid > 0 && $uid === roles_owner_id()) $h .= '<span class="rl-badge rl-owner" title="Besitzerin der Webseite (keine Rolle)"><span aria-hidden="true">' . gn_ui('krone') . '</span> Besitzerin</span>';
    $all = roles_public_badges($rows);
    foreach (array_slice($all, 0, $max) as $b)
        $h .= '<span class="rl-badge" data-no-i18n style="--rc: ' . e(roles_color_fix($b['color'])[0]) . ';">' . ($b['icon'] !== '' ? '<span aria-hidden="true">' . gn_sym((string)$b['icon']) . '</span> ' : '') . e($b['name']) . '</span>';
    if (count($all) > $max) $h .= '<span class="rl-badge rl-more" title="' . e(implode(', ', array_map(fn($b) => $b['name'], array_slice($all, $max)))) . '">+' . (count($all) - $max) . '</span>';
    return $h === '' ? '' : '<span class="rl-badges">' . $h . '</span>';
}
/** CSS der Abzeichen (für Seiten ohne admin.css) – als <link>, keine Inline-Skripte */
function roles_badges_css(): string { return '<link rel="stylesheet" href="assets/css/roles.css?v=' . (int)@filemtime(APP_ROOT . '/assets/css/roles.css') . '">'; }
/** Abzeichen für viele Konten auf einmal: user_id => Rollen-Zeilen */
function roles_rows_for(array $uids): array {
    $uids = array_values(array_unique(array_filter(array_map('intval', $uids))));
    if (!$uids) return [];
    $st = site_db()->prepare('SELECT ur.user_id, r.* FROM user_roles ur JOIN roles r ON r.id = ur.role_id WHERE ur.user_id IN (' . implode(',', array_fill(0, count($uids), '?')) . ') ORDER BY r.position DESC, r.id');
    $st->execute($uids);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['user_id']][] = $r;
    return $o;
}
/**
 * 🏅 Höchster Rang einer Person – NUR zur Anzeige neben dem Namen (Zentrale/angemeldete Ansichten), nie für Zugriffsprüfungen.
 * Reihenfolge: 👑 Besitzerin (echtes Konto) > RootAdmin (Server-Liste) > SuperAdmin (Rolle) > höchste Rolle (roles_top) > role_name.
 * „Ansicht als Rolle“ ($u['preview']): zeigt die simulierte Rolle (Besitzerin/RootAdmin greifen dort nie). Je Anfrage zwischengespeichert.
 * $u: Konto-Zeile mit id (+ optional username, roles, role_name, role_color, preview). Rückgabe: label, color, kind (owner|root|super|role).
 */
function user_rank(array $u): array {
    static $memo = [];
    $uid = (int)($u['id'] ?? 0);
    $key = $uid . '|' . (string)($u['preview']['role'] ?? '') . '|' . (string)($u['role_name'] ?? '');
    if ($uid > 0 && isset($memo[$key])) return $memo[$key];
    $r = ['label' => (string)($u['role_name'] ?? ''), 'color' => (string)($u['role_color'] ?? ''), 'kind' => 'role'];
    try {
        $rows = isset($u['roles']) && is_array($u['roles']) ? $u['roles'] : ($uid > 0 ? roles_user_rows($uid) : []);
        if ($uid > 0 && roles_is_real_owner($u)) { [$pn, $pc, $pi] = roles_pseudo_style('owner'); $r = ['label' => $pn, 'icon' => $pi, 'color' => $pc, 'kind' => 'owner']; }
        elseif ($uid > 0 && roles_is_superuser($u)) { [$pn, $pc, $pi] = roles_pseudo_style('root'); $r = ['label' => $pn, 'icon' => $pi, 'color' => $pc, 'kind' => 'root']; }
        else {
            $sup = null; foreach ($rows as $row) if (role_is_super($row)) { $sup = $row; break; }
            if ($sup) $r = ['label' => (string)$sup['name'], 'color' => (string)$sup['color'], 'kind' => 'super'];
            elseif (($t = roles_top($rows))) { $r['label'] = (string)$t['name']; if ($r['color'] === '') $r['color'] = roles_display_color($rows, (string)$t['color']); }
        }
    } catch (Throwable $e) { /* Anzeige: bei Fehler bleibt role_name */ }
    if ($r['color'] === '') $r['color'] = '#38d5e6';
    if ($uid > 0) $memo[$key] = $r;
    return $r;
}

/** Gruppe für Mitgliederlisten: höchste Rolle mit „getrennt anzeigen“ (sonst null = „Online“) */
function roles_hoist_group(array $rows): ?array {
    foreach ($rows as $r) if ((int)$r['hoist'] && role_kind($r) !== 'trenner' && role_kind($r) !== 'farbe' && !((string)$r['slug'] === 'verified18')) return $r;
    return null;
}

// ---------------------------------------------------------------- Rang & Regeln

function roles_owner_id(): int { try { $o = auth_account(); return $o ? (int)$o['id'] : 0; } catch (Throwable $e) { return 0; } }
function roles_is_owner(array $u): bool { $o = roles_owner_id(); return ($o > 0 && (int)($u['id'] ?? 0) === $o && empty($u['preview'])) || roles_root_session($u); }
/** nur die echte Besitzerin (Konto), ohne RootAdmin – für Anzeigen („👑 Besitzerin“) und den Schutz IHRES Kontos */
function roles_is_real_owner(array $u): bool { $o = roles_owner_id(); return $o > 0 && (int)($u['id'] ?? 0) === $o && empty($u['preview']); }
/**
 * 👑 Hauptregel der Besitzerin (2026-12-19, wörtlich): „RootAdmin = keine Limits in allem, was auf GhostNode passiert. Keine Sicherung
 * innerhalb, nur Login-Schutz.“ → Ein RootAdmin (Server-Liste, roles_is_superuser) in SEINER EIGENEN Web-Sitzung, die mit 2FA angemeldet wurde,
 * zählt überall wie die Besitzerin (roles_is_owner und die *_is_owner-Prüfungen der Module), ohne Step-up, ohne GhostVPN, ohne Geräte-Freigabe.
 * Bleibt: Login mit 2FA, Protokoll, Panik/Not-Aus für Nutzer, CSRF, harte Inhaltsgrenzen. Nie in „Ansicht als Rolle“, nie ohne Sitzung dieses
 * Kontos (Admin-App, API, Bot, MCP, Cron, Konsole – die vergeben z. B. nie Verified 18+).
 */
function roles_root_session(?array $u): bool {
    if (!$u || empty($u['id']) || !empty($u['preview'])) return false;
    if (isset($u['active']) && !(int)$u['active']) return false;
    if (!empty($GLOBALS['__log_admin_ctx']) || !empty($GLOBALS['__vg_via_api'])) return false;   // Admin-App/API (adminapi.php)
    if (session_status() !== PHP_SESSION_ACTIVE || (int)($_SESSION['auth']['uid'] ?? 0) !== (int)$u['id']) return false;
    if (!function_exists('twofa_session_2fa') || !twofa_session_2fa($u)) return false;
    if (function_exists('vpn_wall_blocks') && vpn_wall_blocks($u)) return false;   // 🛡 GhostVPN-Pflicht (Lockdown/Rolle), falls an
    return roles_is_superuser($u);
}

/** Rang eines Kontos: Besitzerin = unendlich, sonst höchste Position einer normalen Rolle */
function roles_rank(array $u): int {
    if (roles_is_owner($u)) return PHP_INT_MAX;
    $rows = isset($u['roles']) && empty($u['preview']) ? $u['roles'] : roles_user_rows((int)($u['id'] ?? 0));
    $wall = function_exists('vpn_wall_demotes') && vpn_wall_demotes($u);   // 🛡 GhostVPN „Pflicht“ ohne eigenes Gerät: SuperAdmin zählt wie Admin
    $m = 0;
    foreach ($rows as $r) if (role_kind($r) === 'normal') $m = max($m, $wall && role_is_super($r) ? roles_admin_position() : (int)$r['position']);
    return $m;
}
/** Rang der Admin-Systemrolle (höchste Systemrolle außer SuperAdmin) – so hoch steht ein SuperAdmin ohne GhostVPN bei „Pflicht“ */
function roles_admin_position(): int {
    try { return (int)site_db()->query("SELECT MAX(position) FROM roles WHERE is_system = 1 AND slug <> 'superadmin'")->fetchColumn(); } catch (Throwable $e) { return 0; }
}
function roles_rank_of_uid(int $uid): int { $u = user_load($uid); return $u ? roles_rank($u) : 0; }

/** feste Rollen (nicht verschiebbar): Systemrollen und Standardrolle */
function role_is_fixed(array $r): bool { return (int)$r['is_system'] === 1 || (int)$r['id'] === roles_default_id() || role_is_guest($r) || role_kind($r) === 'gast'; }

/** Darf $actor alle Rechte vergeben? (Besitzerin, Systemrolle) */
function roles_actor_all(array $actor): bool { return roles_is_owner($actor) || (!empty($actor['role_is_system']) && empty($actor['preview'])); }
function roles_can_grant(array $actor, string $perm): bool {
    if (in_array($perm, ROLE_GREY_PERMS, true)) return roles_is_real_owner($actor);   // nur die Besitzerin selbst, nie RootAdmin
    if ($perm === 'labels.flausch') return roles_is_real_owner($actor);   // GhostLabels: nur einzeln von der Besitzerin
    if (in_array($perm, ROLE_ROOT_GRANT_PERMS, true)) return roles_root_grant_ok($actor);   // 🔞 18+-Moderator: nur RootAdmin (und die Besitzerin)
    if ($perm === 'zentrale.vpn_pflicht') return roles_is_owner($actor) || in_array('roles.manage', (array)($actor['permissions'] ?? []), true);   // 🛡 Pflicht, kein Recht: wer Rollen verwalten darf
    if (in_array($perm, roles_owner_add_perms(), true)) return roles_is_owner($actor);   // 🔞 Darkroom und 💬 chat.create vergibt nur die Besitzerin (seit 2026-12-19 auch RootAdmin in eigener 2FA-Sitzung)
    return roles_actor_all($actor) || in_array($perm, (array)($actor['permissions'] ?? []), true);
}

/**
 * 🔞 18+-Moderator (ROLE_ROOT_GRANT_PERMS) vergeben/entziehen: nur die Besitzerin oder ein RootAdmin in SEINER EIGENEN Web-Sitzung mit
 * 2FA-Anmeldung (roles_root_session) – nie Admin-App, API, Bot, MCP oder Konsole mit RootAdmin-Namen, nie in „Ansicht als Rolle“ (Review 2026-12-19).
 */
function roles_root_grant_ok(array $actor): bool {
    if (!empty($actor['preview']) || empty($actor['id'])) return false;
    return roles_is_real_owner($actor) || roles_root_session($actor);
}
/** Rechte einer Rolle, die nur RootAdmin vergibt */
function roles_root_perms_of(int $rid, bool $sys = false): array { return array_values(array_intersect(role_permissions($rid, $sys), ROLE_ROOT_GRANT_PERMS)); }
/** Rechte, die eine Rolle nie über Einladung/Registrierung verteilen darf (Besitzerin bzw. RootAdmin vergeben sie) */
function roles_restricted_grant_perms(): array { return array_values(array_unique(array_merge(ROLE_OWNER_GRANT_PERMS, ROLE_ROOT_GRANT_PERMS))); }

/** Verweigern + protokollieren */
function roles_deny(array $actor, string $what, string $msg): void {
    audit('Rolle: Aktion verweigert', $what . ' – ' . $msg, 'security', $actor);
    throw new RoleDenied($msg);
}

/** Grundbedingungen für jede Rollen-Änderung */
function roles_assert_actor(array $actor, string $what): void {
    if (empty($actor['id'])) throw new RoleDenied('Bitte anmelden.');
    if (!empty($actor['preview'])) roles_deny($actor, $what, 'Nicht während „Ansicht als Rolle“.');
    if (!roles_is_owner($actor) && !in_array('roles.manage', (array)($actor['permissions'] ?? []), true)) roles_deny($actor, $what, 'Dafür fehlt das Recht „Rollen verwalten“.');
}

/** Darf $actor diese Rolle bearbeiten/löschen/vergeben? → '' oder Grund */
function roles_manage_why(array $actor, array $role): string {
    if (!empty($actor['preview'])) return 'Nicht während „Ansicht als Rolle“.';
    if (role_is_super($role)) return roles_is_owner($actor) ? '' : 'Die Rolle „SuperAdmin“ verwaltet nur die Besitzerin.';
    if (roles_is_owner($actor)) return '';
    if (!in_array('roles.manage', (array)($actor['permissions'] ?? []), true)) return 'Dafür fehlt das Recht „Rollen verwalten“.';
    if ((int)$role['position'] >= roles_rank($actor)) return 'Diese Rolle steht gleich hoch oder über deiner höchsten Rolle.';
    return '';
}

/** Darf $actor dieses Konto (Rollen, Daten, Sperren) bearbeiten? → '' oder Grund */
function roles_user_why(array $actor, array $target): string {
    if (!empty($actor['preview'])) return 'Nicht während „Ansicht als Rolle“.';
    $owner = roles_owner_id();
    if ((int)$target['id'] === $owner && $owner > 0) return roles_is_real_owner($actor) ? '' : 'Das Konto der Besitzerin kann niemand sonst bearbeiten.';   // Schutz ihres Kontos – auch vor RootAdmin
    if (roles_is_owner($actor)) return '';
    if (roles_rank($target) >= roles_rank($actor)) return 'Dieses Konto hat eine gleich hohe oder höhere Rolle als du.';
    return '';
}

/** Rollen, die $actor an $target vergeben dürfte (für das ＋-Menü) */
function roles_assignable_for(array $actor, array $target, array $ctx = []): array {
    $have = array_flip(array_map(fn($r) => (int)$r['id'], roles_user_rows((int)$target['id'])));
    $out = [];
    foreach (roles_all() as $r) if (!isset($have[(int)$r['id']]) && roles_assign_why($actor, $target, $r, $ctx) === '') $out[] = $r;
    return $out;
}

/** Prüfung fürs Vergeben → '' oder Grund */
function roles_assign_why(array $actor, array $target, array $role, array $ctx = []): string {
    $k = role_kind($role);
    if ($k === 'trenner') return 'Trenner haben keine Mitglieder.';
    if ($k === 'gast') return 'Die Rolle „Gast“ gilt nur für Besucher ohne Konto – sie lässt sich keinem Konto geben.';
    if ($k === 'verwaltet') return 'Diese Rolle wird automatisch verwaltet (' . (ROLE_MANAGED[(string)$role['slug']][0] ?? 'Integration') . ') und kann nicht von Hand vergeben werden.';
    if ($w = roles_manage_why($actor, $role)) return $w;
    $self = (int)$target['id'] === (int)$actor['id'];
    if (!$self && ($w = roles_user_why($actor, $target))) return $w;
    $owner = roles_owner_id();
    if (role_is_super($role)) {
        if ((int)$target['id'] === $owner) return 'Die Besitzerin steht über SuperAdmin – die Rolle braucht sie nicht.';
        if (!roles_ctx_terminal($ctx)) {
            if (($ctx['via'] ?? 'web') !== 'web') return 'SuperAdmin vergibt die Besitzerin nur in der Zentrale (oder root im Terminal: ghostnode superadmin) – nie über App, API oder Bot.';
            if (empty($ctx['stepup'])) return 'SuperAdmin nur aus einer Anmeldung mit 2FA (Zentrale).';
        }
    }
    if (((int)$role['is_system'] === 1) && $owner > 0 && (int)$target['id'] < $owner) return 'Das würde die Besitzerin der Webseite ändern – nicht erlaubt.';
    // 🔞 Darkroom: eine Rolle mit einem Recht, das nur die Besitzerin vergibt, vergibt auch nur sie (sonst könnte jede/r mit „Rollen verwalten“ es verteilen)
    if (!roles_is_owner($actor) && ($own = array_values(array_intersect(role_permissions((int)$role['id'], (bool)(int)$role['is_system']), ROLE_OWNER_GRANT_PERMS))))
        return 'Diese Rolle gibt das Recht „' . (ROLE_PERM_TITLES[$own[0]] ?? $own[0]) . '“ – sie vergibt nur die Besitzerin.';
    if (!roles_root_grant_ok($actor) && ($rp = roles_root_perms_of((int)$role['id'], (bool)(int)$role['is_system'])))
        return 'Diese Rolle gibt das Recht „' . (ROLE_PERM_TITLES[$rp[0]] ?? $rp[0]) . '“ – sie vergibt und entzieht nur RootAdmin.';
    if (!roles_actor_all($actor) && (int)$role['is_system'] === 0) {
        $lack = array_diff(role_permissions((int)$role['id']), uperm_role_perms($actor));   // nur dauerhafte eigene Rechte – eine Rolle kennt keinen Ablauf
        if ($lack && !array_diff($lack, (array)$actor['permissions'])) return 'Diese Rolle hat Rechte, die du selbst nur befristet hast (' . implode(', ', array_slice($lack, 0, 3)) . ').';
        if ($lack) return 'Diese Rolle hat Rechte, die du selbst nicht hast (' . implode(', ', array_slice($lack, 0, 3)) . ').';
    }
    if (!roles_actor_all($actor) && (int)$role['is_system'] === 1) return 'Systemrollen vergeben nur Höhergestellte mit allen Rechten.';
    return '';
}

// ---------------------------------------------------------------- Hilfen

function roles_hex_ok(string $c): bool { return (bool)preg_match('/^#[0-9a-f]{6}$/i', $c); }
function roles_lum(string $hex): float {
    $c = array_map(fn($x) => hexdec($x) / 255, str_split(ltrim($hex, '#'), 2));
    $c = array_map(fn($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
}
function roles_contrast(string $a, string $b = ROLE_BG): float {
    $x = roles_lum($a); $y = roles_lum($b);
    return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}
/** Farbe für dunklen Hintergrund lesbar machen: aufhellen, bis ≥ 4.5:1 → [Farbe, geändert?] */
function roles_color_fix(string $hex): array {
    $hex = strtolower(roles_hex_ok($hex) ? $hex : '#38d5e6');
    if (roles_contrast($hex) >= ROLE_MIN_CONTRAST) return [$hex, false];
    $rgb = array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    for ($i = 1; $i <= 40; $i++) {
        $f = $i / 40;
        $c = '#' . implode('', array_map(fn($v) => str_pad(dechex((int)round($v + (255 - $v) * $f)), 2, '0', STR_PAD_LEFT), $rgb));
        if (roles_contrast($c) >= ROLE_MIN_CONTRAST) return [$c, true];
    }
    return ['#ffffff', true];
}
function roles_clean_icon(string $s): string {
    $s = trim(preg_replace('/[\x00-\x1f<>"\'&`\\\\]/u', '', $s) ?? '');
    return mb_substr($s, 0, 8);
}
function roles_name_free(string $name, int $except = 0): bool {
    $st = site_db()->prepare('SELECT id FROM roles WHERE name = ? COLLATE NOCASE AND id <> ?'); $st->execute([$name, $except]);
    $v = $st->fetchColumn(); $st->closeCursor();
    return !$v;
}
/** Konten, für die diese Rolle die einzige normale Rolle ist */
function roles_sole_holders(int $rid): array {
    $st = site_db()->prepare("SELECT ur.user_id FROM user_roles ur WHERE ur.role_id = ? AND NOT EXISTS (
        SELECT 1 FROM user_roles o JOIN roles r ON r.id = o.role_id WHERE o.user_id = ur.user_id AND o.role_id <> ? AND r.kind = 'normal')");
    $st->execute([$rid, $rid]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}
function roles_admins_left(int $exceptUid = 0): int {
    $st = site_db()->prepare("SELECT COUNT(DISTINCT u.id) FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id
                              WHERE r.is_system = 1 AND r.kind = 'normal' AND u.active = 1 AND u.id <> ?");
    $st->execute([$exceptUid]);
    return (int)$st->fetchColumn();
}
function roles_audit_level(array $role): string {
    return (int)$role['is_system'] || role_is_super($role) || role_permissions((int)$role['id']) ? 'security' : 'info';
}
/** Platz schaffen: alle Rollen ab $pos eins höher */
function roles_shift_from(int $pos): void { site_db()->prepare('UPDATE roles SET position = position + 1 WHERE position >= ?')->execute([$pos]); }

// ---------------------------------------------------------------- Rollen ändern

/**
 * 🔐 Neue Rollen bekommen standardmäßig „2FA beim Anmelden“ (Besitzerin, 2026-12-14; 2FA-Hebel inc/core/twofa.php). Nur ERHÖHEN – das darf
 * sofort gelten (Senken bleibt allein der Besitzerin mit Bestätigung). Eine Kopie bekommt mindestens die Stufe des Originals.
 */
function roles_new_twofa(int $rid, string $min, ?array $actor = null): void {
    if (!function_exists('twofa_role_map') || !isset(TWOFA_RANK[$min])) return;
    try {
        $r = role_row($rid);
        if (!$r || role_kind($r) !== 'normal') return;
        $map = twofa_role_map();
        $cur = $map[$rid] ?? twofa_role_default($r);
        if (TWOFA_RANK[$cur] >= TWOFA_RANK[$min] && isset($map[$rid])) return;
        $map[$rid] = TWOFA_RANK[$cur] > TWOFA_RANK[$min] ? $cur : $min;
        set_setting('twofa_roles', json_encode($map, JSON_UNESCAPED_UNICODE));
        audit('2FA-Hebel: neue Rolle', '„' . $r['name'] . '“: ' . TWOFA_MODES[$map[$rid]][0] . ' (Standard für neue Rollen)', 'security', $actor);
    } catch (Throwable $e) { error_log('roles_new_twofa: ' . $e->getMessage()); }
}

/** Rolle anlegen (direkt über der Standardrolle) → ID */
function roles_create(array $actor, array $in): int {
    roles_assert_actor($actor, 'Rolle anlegen');
    $name = mb_substr(trim((string)($in['name'] ?? '')), 0, 40);
    if ($name === '') throw new RoleDenied('Bitte einen Rollennamen eingeben.');
    if (!roles_name_free($name)) throw new RoleDenied('Diese Rolle gibt es schon.');
    $kind = (string)($in['kind'] ?? 'normal'); if (!in_array($kind, ['normal', 'trenner', 'farbe'], true)) $kind = 'normal';
    [$color] = roles_color_fix((string)($in['color'] ?? '#bd93f9'));
    $def = role_row(roles_default_id());
    $pos = ($def ? (int)$def['position'] : 0) + 1;
    if (!roles_is_owner($actor) && $pos >= roles_rank($actor)) roles_deny($actor, 'Rolle anlegen', 'Neue Rollen entstehen über der Standardrolle – das liegt nicht unter deiner höchsten Rolle.');
    $db = site_db();
    $db->beginTransaction();
    try {
        roles_shift_from($pos);
        $db->prepare('INSERT INTO roles (name, description, color, icon, hoist, mentionable, kind, position) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute([$name, mb_substr(trim((string)($in['description'] ?? '')), 0, 200), $color, roles_clean_icon((string)($in['icon'] ?? '')), !empty($in['hoist']) ? 1 : 0, !empty($in['mentionable']) ? 1 : 0, $kind, $pos]);
        $id = (int)$db->lastInsertId();
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    audit('Rolle angelegt', $name . ' · ' . ROLE_KINDS[$kind], 'security', $actor);
    if ($kind === 'normal') roles_new_twofa($id, 'login', $actor);
    return $id;
}

/** Anzeige-Eigenschaften ändern (Name, Farbe, Symbol, getrennt, erwähnbar, Art, Beschreibung) → Hinweis-Text */
function roles_update(array $actor, int $rid, array $in): string {
    roles_assert_actor($actor, 'Rolle ändern');
    $r = role_row($rid);
    if (!$r) throw new RoleDenied('Rolle nicht gefunden.');
    if ($w = roles_manage_why($actor, $r)) roles_deny($actor, 'Rolle „' . $r['name'] . '“ ändern', $w);
    $note = '';
    $name = array_key_exists('name', $in) ? mb_substr(trim((string)$in['name']), 0, 40) : (string)$r['name'];
    if ($name === '') throw new RoleDenied('Bitte einen Rollennamen eingeben.');
    if ($name !== $r['name']) {
        if ((int)$r['is_system'] && !role_is_super($r)) throw new RoleDenied('Der Name der Systemrolle bleibt fest.');
        if (role_kind($r) === 'gast') throw new RoleDenied('Der Name der Rolle „Gast“ bleibt fest.');
        if (!roles_name_free($name, $rid)) throw new RoleDenied('Diese Rolle gibt es schon.');
    }
    $color = (string)$r['color'];
    if (isset($in['color']) && roles_hex_ok((string)$in['color'])) { [$color, $fixed] = roles_color_fix((string)$in['color']); if ($fixed) $note = ' Farbe für Lesbarkeit aufgehellt (' . $color . ').'; }
    $kind = role_kind($r);
    if (isset($in['kind']) && $in['kind'] !== $kind) {
        $nk = (string)$in['kind'];
        if ($kind === 'gast' || $nk === 'gast') throw new RoleDenied('Die Art „Gast“ hat nur die eine Rolle für Besucher ohne Konto – sie bleibt fest.');
        if (!in_array($nk, ['normal', 'trenner', 'farbe'], true) || $kind === 'verwaltet') throw new RoleDenied('Verwaltete Rollen behalten ihre Art; „verwaltet“ setzt nur eine Integration.');
        if (role_is_fixed($r)) throw new RoleDenied('Die Art von System- und Standardrolle bleibt fest.');
        if ($nk === 'trenner' && (int)site_db()->query('SELECT COUNT(*) FROM user_roles WHERE role_id = ' . $rid)->fetchColumn()) throw new RoleDenied('Ein Trenner hat keine Mitglieder – bitte erst alle Mitglieder entfernen.');
        if ($nk !== 'normal' && ($sole = roles_sole_holders($rid))) throw new RoleDenied(count($sole) . ' Konto/Konten hätten sonst keine normale Rolle mehr – bitte erst eine andere Rolle geben.');
        $kind = $nk;
    }
    $db = site_db();
    $db->beginTransaction();
    try {
        $db->prepare('UPDATE roles SET name = ?, color = ?, icon = ?, hoist = ?, mentionable = ?, kind = ?, description = ? WHERE id = ?')->execute([
            $name, $color, array_key_exists('icon', $in) ? roles_clean_icon((string)$in['icon']) : (string)$r['icon'],
            array_key_exists('hoist', $in) ? (!empty($in['hoist']) ? 1 : 0) : (int)$r['hoist'], array_key_exists('mentionable', $in) ? (!empty($in['mentionable']) ? 1 : 0) : (int)$r['mentionable'],
            $kind, array_key_exists('description', $in) ? mb_substr(trim((string)$in['description']), 0, 200) : (string)$r['description'], $rid]);
        if ($kind === 'trenner' || $kind === 'farbe') $db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$rid]);   // geben nie Rechte
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    audit('Rolle geändert', $r['name'] . ($name !== $r['name'] ? ' → ' . $name : '') . ' · ' . ROLE_KINDS[$kind], (int)$r['is_system'] || role_is_super($r) ? 'security' : 'info', $actor);
    // 🔐 Trenner/Farbrolle → normale Rolle zählt wie eine neue Rolle (sonst ließe sich der 2FA-Standard über den Umweg umgehen)
    if ($kind === 'normal' && role_kind($r) !== 'normal') roles_new_twofa($rid, 'login', $actor);
    return 'Rolle „' . $name . '“ gespeichert.' . $note;
}

/**
 * Rechte einer Rolle setzen. Rechte, die $actor nicht hat, bleiben wie sie sind (Abwahl wirkungslos); wer ein fehlendes Recht HINZUFÜGEN
 * will, wird abgewiesen und protokolliert. → Anzahl Rechte
 */
function roles_set_perms(array $actor, int $rid, array $wanted): int {
    roles_assert_actor($actor, 'Rechte ändern');
    $r = role_row($rid);
    if (!$r) throw new RoleDenied('Rolle nicht gefunden.');
    if ($w = roles_manage_why($actor, $r)) roles_deny($actor, 'Rechte von „' . $r['name'] . '“', $w);
    if ((int)$r['is_system']) throw new RoleDenied('Systemrollen haben immer alle Rechte.');
    $k = role_kind($r);
    if ($k === 'trenner' || $k === 'farbe') throw new RoleDenied(ROLE_KINDS[$k] . ' geben nie Rechte.');
    if ($k === 'verwaltet' && !roles_is_owner($actor)) roles_deny($actor, 'Rechte von „' . $r['name'] . '“', 'Rechte verwalteter Rollen setzt nur die Besitzerin.');
    $wanted = array_values(array_diff(array_intersect(array_keys(PERMISSIONS), array_map('strval', $wanted)), roles_secret_perms()));   // Grauzone/verdeckt: still weglassen, sie ist für andere unsichtbar
    // 👤 Gast: nur die sichere Erlaubt-Liste (ansehen) – nie schreiben/erstellen, nie Admin, nie 18+
    if ($k === 'gast') {
        if ($hs = array_values(array_filter($wanted, 'roles_guest_hard_stop')))
            roles_deny($actor, 'Rechte von „' . $r['name'] . '“', '18+-Rechte bekommen Gäste nie – sie haben keine Altersprüfung (' . $hs[0] . ').');
        $prevG = role_permissions($rid);
        if ($bad = array_values(array_filter(array_diff($wanted, $prevG), fn($p) => !roles_guest_perm_ok($actor, $p))))
            roles_deny($actor, 'Rechte von „' . $r['name'] . '“', 'Gäste ohne Konto bekommen nur Rechte zum Ansehen (' . implode(', ', array_slice($bad, 0, 3)) . ' geht nur für Besitzerin/RootAdmin).');
    }
    if ((string)$r['slug'] === 'verified18' && array_intersect($wanted, ROLE_NSFW_PERMS)) roles_deny($actor, 'Rechte von „' . $r['name'] . '“', '„Verified 18+“ gibt nie 18+-Rechte – der Zugang prüft immer die Verifizierung selbst.');
    $prev = role_permissions($rid);
    if ($one = array_values(array_intersect($wanted, roles_single_only())))
        roles_deny($actor, 'Rechte von „' . $r['name'] . '“', 'Das Recht „' . (ROLE_PERM_TITLES[$one[0]] ?? $one[0]) . '“ gibt es nur einzeln je Konto (Benutzer → Einzelne Rechte).');
    if (!roles_is_owner($actor) && ($own = array_values(array_intersect(array_diff($wanted, $prev), roles_owner_add_perms()))))
        roles_deny($actor, 'Rechte von „' . $r['name'] . '“', 'Das Recht „' . (ROLE_PERM_TITLES[$own[0]] ?? $own[0]) . '“ vergibt nur die Besitzerin.');
    if (!roles_root_grant_ok($actor)) {   // 🔞 18+-Moderator: hinzufügen → abgelehnt (protokolliert); Abwahl ohne RootAdmin bleibt wirkungslos (wie fehlende Rechte)
        if ($rp = array_values(array_intersect(array_diff($wanted, $prev), ROLE_ROOT_GRANT_PERMS)))
            roles_deny($actor, 'Rechte von „' . $r['name'] . '“', 'Das Recht „' . (ROLE_PERM_TITLES[$rp[0]] ?? $rp[0]) . '“ vergibt und entzieht nur RootAdmin.');
        $wanted = array_values(array_unique(array_merge(array_diff($wanted, ROLE_ROOT_GRANT_PERMS), array_intersect($prev, ROLE_ROOT_GRANT_PERMS))));
    }
    // 🛡 GhostVPN-Pflicht (Besitzerin 2026-12-20): setzen darf, wer Rollen verwalten darf – ENTFERNEN nur die Besitzerin selbst (nicht RootAdmin)
    if (in_array(ROLE_VPN_PFLICHT, $prev, true) && !in_array(ROLE_VPN_PFLICHT, $wanted, true) && !roles_is_real_owner($actor))
        roles_deny($actor, 'Rechte von „' . $r['name'] . '“', 'Die GhostVPN-Pflicht einer Rolle entfernt nur die Besitzerin.');
    if (!roles_actor_all($actor)) {
        $mine = array_merge(uperm_role_perms($actor), ['zentrale.vpn_pflicht']);   // befristete Einzelrechte kommen nie in eine Rolle; 🛡 GhostVPN-Pflicht ist eine Pflicht, kein Recht – setzt, wer Rollen verwalten darf
        $add = array_diff($wanted, $prev, $mine);
        if ($add && !array_diff($add, (array)$actor['permissions'])) roles_deny($actor, 'Rechte von „' . $r['name'] . '“', 'Rechte, die du selbst nur befristet hast, kannst du keiner Rolle geben (' . implode(', ', array_slice($add, 0, 3)) . ').');
        if ($add) roles_deny($actor, 'Rechte von „' . $r['name'] . '“', 'Du kannst nur Rechte vergeben, die du selbst hast (' . implode(', ', array_slice($add, 0, 3)) . ').');
        $wanted = array_values(array_unique(array_merge(array_intersect($wanted, $mine), array_diff($prev, $mine))));
    }
    $db = site_db();
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$rid]);
        $ins = $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)');
        foreach ($wanted as $p) $ins->execute([$rid, $p]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    $plus = array_diff($wanted, $prev); $minus = array_diff($prev, $wanted);
    if ($plus || $minus) audit('Rollenrechte geändert', $r['name'] . ($plus ? ' · +' . implode(' +', $plus) : '') . ($minus ? ' · −' . implode(' −', $minus) : ''), 'security', $actor);
    if ($k === 'gast') roles_guest_permissions(true);
    if (in_array('market.sell', $plus, true) || in_array('market.sell', $minus, true)) { $hs = site_db()->prepare('SELECT user_id FROM user_roles WHERE role_id = ?'); $hs->execute([$rid]); roles_market_recheck($hs->fetchAll(PDO::FETCH_COLUMN)); }   // alle Inhaber, gebündelt
    try { require_once APP_ROOT . '/inc/modules/sozapi.php'; sozapi_reconcile_soon(); } catch (Throwable $e) { /* GhostSocials-Meldung ist optional – der Abgleich holt es nach */ }
    return count($wanted);
}

/** gespeicherte Rechte einer Rolle (ohne geerbte/abgeleitete wie status.manage) */
function roles_raw_perms(int $rid): array {
    $st = site_db()->prepare('SELECT permission FROM role_permissions WHERE role_id = ?'); $st->execute([$rid]);
    return array_values(array_intersect(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), array_keys(PERMISSIONS)));
}

/**
 * 🔑 Reiter „Zugang“: nur die Dienst-Rechte (roles_access_perms) einer Rolle setzen – alle anderen Rechte bleiben, wie sie sind. Es gelten
 * dieselben Regeln wie bei roles_set_perms (Rang, nur eigene Rechte vergeben, Gast nur Ansehen, chat.create nur die Besitzerin). Systemrollen
 * haben alle Dienst-Rechte; dort schaltet die Besitzerin nur chat.create (ROLE_OWNER_TOGGLE_PERMS). 18+-Rechte gibt es hier nie. → Anzahl Dienst-Rechte
 */
function roles_set_access(array $actor, int $rid, array $wanted): int {
    roles_assert_actor($actor, 'Zugang ändern');
    $r = role_row($rid);
    if (!$r) throw new RoleDenied('Rolle nicht gefunden.');
    if ($w = roles_manage_why($actor, $r)) roles_deny($actor, 'Zugang von „' . $r['name'] . '“', $w);
    $acc = array_keys(roles_access_perms());
    $raw = array_values(array_diff(array_map('strval', $wanted), roles_secret_perms()));   // Grauzone/verdeckt: wie ein unbekanntes Recht
    if ($nsfw = array_values(array_intersect($raw, ROLE_NSFW_PERMS))) roles_deny($actor, 'Zugang von „' . $r['name'] . '“', '18+-Rechte gibt es im Reiter „Zugang“ nie (' . $nsfw[0] . ').');
    $wanted = array_values(array_intersect($acc, $raw));
    $k = role_kind($r);
    if ($k === 'trenner' || $k === 'farbe') throw new RoleDenied(ROLE_KINDS[$k] . ' geben nie Rechte.');
    if ((int)$r['is_system']) {
        if (!roles_is_owner($actor)) roles_deny($actor, 'Zugang von „' . $r['name'] . '“', 'Systemrollen haben alle Dienst-Rechte – „Räume erstellen“ schaltet dort nur die Besitzerin.');
        $prev = array_values(array_intersect(roles_raw_perms($rid), ROLE_OWNER_TOGGLE_PERMS));
        $new = array_values(array_intersect($wanted, ROLE_OWNER_TOGGLE_PERMS));
        $db = site_db();
        $db->beginTransaction();
        try {
            foreach (array_diff($prev, $new) as $p) $db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?')->execute([$rid, $p]);
            foreach (array_diff($new, $prev) as $p) $db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, $p]);
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        $plus = array_diff($new, $prev); $minus = array_diff($prev, $new);
        if ($plus || $minus) audit('Rollenrechte geändert', $r['name'] . ' (Zugang)' . ($plus ? ' · +' . implode(' +', $plus) : '') . ($minus ? ' · −' . implode(' −', $minus) : ''), 'security', $actor);
        return count($acc) - count(ROLE_OWNER_TOGGLE_PERMS) + count($new);
    }
    $keep = array_values(array_diff(roles_raw_perms($rid), $acc));
    roles_set_perms($actor, $rid, array_merge($keep, $wanted));
    return count(array_intersect(roles_raw_perms($rid), $acc));
}

/** Rolle löschen */
function roles_delete(array $actor, int $rid): string {
    roles_assert_actor($actor, 'Rolle löschen');
    $r = role_row($rid);
    if (!$r) throw new RoleDenied('Rolle nicht gefunden.');
    if ($w = roles_manage_why($actor, $r)) roles_deny($actor, 'Rolle „' . $r['name'] . '“ löschen', $w);
    // 🛡 GhostVPN-Pflicht: eine Rolle mit der Pflicht löschen = Pflicht entfernen → nur die Besitzerin (2026-12-20)
    if (!roles_is_real_owner($actor) && in_array(ROLE_VPN_PFLICHT, role_permissions($rid), true))
        roles_deny($actor, 'Rolle „' . $r['name'] . '“ löschen', 'Diese Rolle hat die GhostVPN-Pflicht – löschen (= Pflicht entfernen) nur die Besitzerin.');
    // 🔞 18+-Moderator: eine Rolle mit diesem Recht löschen = das Recht allen Mitgliedern entziehen → nur RootAdmin/Besitzerin (Review 2026-12-19)
    if (!roles_root_grant_ok($actor) && ($rp = roles_root_perms_of($rid)))
        roles_deny($actor, 'Rolle „' . $r['name'] . '“ löschen', 'Diese Rolle gibt das Recht „' . (ROLE_PERM_TITLES[$rp[0]] ?? $rp[0]) . '“ – löschen (= entziehen) nur RootAdmin.');
    if ((int)$r['is_system']) throw new RoleDenied('System-Rollen (Admin, SuperAdmin) können nicht gelöscht werden.');
    if (role_kind($r) === 'gast') throw new RoleDenied('Die Rolle „Gast“ (Besucher ohne Konto) bleibt bestehen.');
    if ($rid === roles_default_id()) throw new RoleDenied('Die Standardrolle kann nicht gelöscht werden.');
    if (role_kind($r) === 'verwaltet') throw new RoleDenied('Verwaltete Rollen gehören zu einer Integration und bleiben bestehen.');
    if ($sole = roles_sole_holders($rid)) throw new RoleDenied(count($sole) . ' Konto/Konten haben nur diese Rolle – bitte erst eine andere Rolle geben.');
    $db = site_db();
    $uids = array_map('intval', $db->query('SELECT user_id FROM user_roles WHERE role_id = ' . $rid)->fetchAll(PDO::FETCH_COLUMN));
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM user_roles WHERE role_id = ?')->execute([$rid]);
        $db->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$rid]);
        $db->prepare('DELETE FROM invites WHERE role_id = ?')->execute([$rid]);
        $db->prepare('DELETE FROM roles WHERE id = ?')->execute([$rid]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    foreach ($uids as $u) roles_sync_compat($u);
    roles_market_recheck($uids);
    audit('Rolle gelöscht', $r['name'] . ' · ' . count($uids) . ' Mitglieder', 'security', $actor);
    return 'Rolle „' . $r['name'] . '“ gelöscht.';
}

/** Rolle kopieren (direkt darunter); nur Rechte, die $actor hat → neue ID */
function roles_duplicate(array $actor, int $rid): int {
    roles_assert_actor($actor, 'Rolle kopieren');
    $r = role_row($rid);
    if (!$r) throw new RoleDenied('Rolle nicht gefunden.');
    if ((int)$r['is_system'] || role_kind($r) === 'verwaltet' || role_kind($r) === 'gast') throw new RoleDenied('System-, verwaltete und die Gast-Rolle lassen sich nicht kopieren – „Rechte kopieren von …“ geht.');
    if ($w = roles_manage_why($actor, $r)) roles_deny($actor, 'Rolle „' . $r['name'] . '“ kopieren', $w);
    $name = mb_substr($r['name'] . ' (Kopie)', 0, 40);
    for ($n = 2; !roles_name_free($name); $n++) $name = mb_substr($r['name'] . ' (Kopie ' . $n . ')', 0, 40);
    $perms = array_values(array_diff(role_permissions($rid), roles_single_only()));
    if (!roles_actor_all($actor)) $perms = array_values(array_intersect($perms, uperm_role_perms($actor)));
    if (!roles_is_owner($actor)) $perms = array_values(array_diff($perms, roles_owner_add_perms()));   // nur die Besitzerin vergibt sie
    if (!roles_root_grant_ok($actor)) $perms = array_values(array_diff($perms, ROLE_ROOT_GRANT_PERMS));   // 🔞 18+-Moderator: nur RootAdmin
    $db = site_db();
    $db->beginTransaction();
    try {
        roles_shift_from((int)$r['position']);   // Original rutscht eins hoch, die Kopie nimmt seinen Platz (= direkt darunter)
        $db->prepare('INSERT INTO roles (name, description, color, icon, hoist, mentionable, kind, position) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
           ->execute([$name, $r['description'], $r['color'], $r['icon'], (int)$r['hoist'], (int)$r['mentionable'], role_kind($r), (int)$r['position']]);
        $nid = (int)$db->lastInsertId();
        $ins = $db->prepare('INSERT INTO role_permissions (role_id, permission) VALUES (?, ?)');
        foreach ($perms as $p) $ins->execute([$nid, $p]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    audit('Rolle kopiert', $r['name'] . ' → ' . $name . ' · ' . count($perms) . ' Rechte', $perms ? 'security' : 'info', $actor);
    if (role_kind($r) === 'normal') roles_new_twofa($nid, function_exists('twofa_role_level') && TWOFA_RANK[twofa_role_level($r)] > TWOFA_RANK['login'] ? twofa_role_level($r) : 'login', $actor);
    return $nid;
}

/** „Rechte kopieren von …“: übernimmt die Rechte von $src, soweit $actor sie selbst hat → [übernommen, übersprungen] */
function roles_copy_perms(array $actor, int $rid, int $src): array {
    $s = role_row($src);
    if (!$s) throw new RoleDenied('Quell-Rolle nicht gefunden.');
    $want = array_values(array_diff(role_permissions($src, (bool)$s['is_system']), roles_single_only()));
    $skip = roles_actor_all($actor) ? [] : array_values(array_diff($want, uperm_role_perms($actor)));
    $t = role_row($rid);
    if ($t && (string)$t['slug'] === 'verified18') { $skip = array_values(array_unique(array_merge($skip, array_intersect($want, ROLE_NSFW_PERMS)))); }
    if (!roles_is_owner($actor) && $t) $skip = array_values(array_unique(array_merge($skip, array_diff(array_intersect($want, roles_owner_add_perms()), role_permissions($rid)))));
    if (!roles_root_grant_ok($actor) && $t) $skip = array_values(array_unique(array_merge($skip, array_diff(array_intersect($want, ROLE_ROOT_GRANT_PERMS), role_permissions($rid)))));
    if ($t && !roles_is_real_owner($actor) && in_array(ROLE_VPN_PFLICHT, role_permissions($rid), true)) $want[] = ROLE_VPN_PFLICHT;   // 🛡 Pflicht bleibt (nur die Besitzerin entfernt sie)
    if ($t && role_kind($t) === 'gast') $skip = array_values(array_unique(array_merge($skip, array_filter($want, fn($p) => !roles_guest_perm_ok($actor, $p)))));   // 👤 Gast: nur Ansehen (Besitzerin/RootAdmin mehr, nie 18+)
    $n = roles_set_perms($actor, $rid, array_values(array_diff($want, $skip)));
    return [$n, count($skip)];
}

/**
 * Neue Reihenfolge (IDs von oben nach unten). Bewegt werden nur Rollen, die $actor verwalten darf und die nicht fest sind; sie tauschen
 * untereinander ihre bisherigen Plätze – so kann keine Rolle über den eigenen Rang oder über Admin rutschen.
 */
function roles_reorder(array $actor, array $ids): int {
    roles_assert_actor($actor, 'Rollen sortieren');
    $all = roles_all();
    $movable = []; $posList = [];
    foreach ($all as $r) if (!role_is_fixed($r) && !role_is_super($r) && roles_manage_why($actor, $r) === '') { $movable[(int)$r['id']] = $r; $posList[] = (int)$r['position']; }
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $bad = array_filter($ids, fn($i) => !isset($movable[$i]) && role_row($i) !== null);
    $wantOrder = array_values(array_filter($ids, fn($i) => isset($movable[$i])));
    foreach ($movable as $id => $_) if (!in_array($id, $wantOrder, true)) $wantOrder[] = $id;   // nicht genannte behalten ihre relative Lage am Ende
    // Prüfen, ob unbewegliche Rollen in der Anfrage woanders stehen sollen → protokollierter Versuch
    $curFixed = array_values(array_filter(array_map(fn($r) => (int)$r['id'], $all), fn($i) => !isset($movable[$i])));
    $reqFixed = array_values(array_filter($ids, fn($i) => !isset($movable[$i])));
    if ($bad && $reqFixed !== array_values(array_intersect($curFixed, $reqFixed))) roles_deny($actor, 'Rollen sortieren', 'Rollen über deinem Rang und feste Rollen (Admin, SuperAdmin, Standardrolle) bleiben an ihrem Platz.');
    rsort($posList);
    $db = site_db(); $n = 0;
    $db->beginTransaction();
    try {
        $up = $db->prepare('UPDATE roles SET position = ? WHERE id = ?');
        foreach ($wantOrder as $i => $id) if ((int)$movable[$id]['position'] !== $posList[$i]) { $up->execute([$posList[$i], $id]); $n++; }
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    if ($n) {
        audit('Rollen neu sortiert', $n . ' Rollen verschoben', 'security', $actor);
        foreach (array_map('intval', $db->query('SELECT DISTINCT user_id FROM user_roles')->fetchAll(PDO::FETCH_COLUMN)) as $u) roles_sync_compat($u);
    }
    return $n;
}
/** eine Rolle eins hoch (-1) oder runter (+1) – für Tastatur/Knöpfe */
function roles_move(array $actor, int $rid, int $dir): int {
    $ids = array_map(fn($r) => (int)$r['id'], roles_all());
    $movable = array_values(array_filter($ids, function ($i) use ($actor) { $r = role_row($i); return $r && !role_is_fixed($r) && !role_is_super($r) && roles_manage_why($actor, $r) === ''; }));
    $k = array_search($rid, $movable, true);
    if ($k === false) { $r = role_row($rid); roles_assert_actor($actor, 'Rollen sortieren'); roles_deny($actor, 'Rolle „' . ($r['name'] ?? '#' . $rid) . '“ verschieben', 'Diese Rolle kannst du nicht verschieben.'); }
    $j = $k + ($dir < 0 ? -1 : 1);
    if ($j < 0 || $j >= count($movable)) return 0;
    [$movable[$k], $movable[$j]] = [$movable[$j], $movable[$k]];
    return roles_reorder($actor, $movable);
}

// ---------------------------------------------------------------- Mitglieder

/**
 * Terminal (root, „ghostnode superadmin …“ → tools/superadmin.php): Besitzerin 2026-12-19 „SuperAdmin vergeben/entziehen: 2FA bleibt Pflicht –
 * via Terminal frei“ – Konsolenzugang = Besitz. Gilt NUR im PHP-CLI (nie über eine Web-Anfrage, auch wenn ein Aufruf 'terminal' übergäbe).
 * Alle übrigen Regeln (nur die Besitzerin verwaltet SuperAdmin, nie an die Besitzerin, letzter aktiver Admin …) bleiben.
 */
function roles_ctx_terminal(array $ctx): bool { return ($ctx['via'] ?? '') === 'terminal' && PHP_SAPI === 'cli'; }

/** Verkaufsrecht (market.sell): nach jeder Rollen-Änderung Verkaufs-Angebote der betroffenen Konten angleichen (ausblenden/einblenden, protokolliert). Darf nie stoppen. */
function roles_market_recheck(array $uids): void {
    try {
        require_once APP_ROOT . '/inc/modules/marktverkauf.php';
        $uids = array_values(array_filter(array_unique(array_map('intval', $uids)), fn($u) => $u > 0));
        if (!$uids) return;
        mkt_schema();
        // nur Konten mit Verkaufs-Angeboten – sonst gibt es nichts anzugleichen (bei Rollen mit vielen Inhabern, z. B. der Standardrolle, sonst sehr viele Abfragen)
        $sellers = array_flip(array_map('intval', mkt_db()->query('SELECT DISTINCT owner FROM mkt_assets WHERE for_sale = 1')->fetchAll(PDO::FETCH_COLUMN)));
        foreach ($uids as $u) if (isset($sellers[$u])) { try { msl_enforce($u); } catch (Throwable $e) { error_log('roles_market_recheck #' . $u . ': ' . $e->getMessage()); } }
    }
    catch (Throwable $e) { error_log('roles_market_recheck: ' . $e->getMessage()); }
}
/** Rolle vergeben. $ctx = ['via' => 'web'|'api'|'app'|'bot'|'terminal' (nur CLI), 'stepup' => bool (frische Bestätigung, nur Zentrale)] */
function roles_assign(array $actor, int $uid, int $rid, array $ctx = []): string {
    $r = role_row($rid); $t = user_load($uid);
    if (!$r || !$t) throw new RoleDenied('Konto oder Rolle nicht gefunden.');
    if (empty($actor['id'])) throw new RoleDenied('Bitte anmelden.');
    if ($w = roles_assign_why($actor, $t, $r, $ctx)) roles_deny($actor, 'Rolle „' . $r['name'] . '“ an @' . $t['username'], $w);
    $db = site_db();
    $db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id, added_by) VALUES (?, ?, ?)')->execute([$uid, $rid, (int)$actor['id']]);
    roles_sync_compat($uid);
    roles_market_recheck([$uid]);
    try { require_once APP_ROOT . '/inc/modules/sozapi.php'; sozapi_user_changed($uid, 'roles'); } catch (Throwable $e) { /* GhostSocials-Meldung ist optional – der Abgleich holt es nach */ }
    audit('Rolle vergeben', $r['name'] . ' → @' . $t['username'] . (roles_ctx_terminal($ctx) ? ' · über Terminal (root)' : ''), role_is_super($r) ? 'security' : roles_audit_level($r), $actor);
    return 'Rolle „' . $r['name'] . '“ an ' . user_label($t) . ' vergeben.';
}

/** Rolle entziehen */
function roles_remove(array $actor, int $uid, int $rid, array $ctx = []): string {
    $r = role_row($rid); $t = user_load($uid);
    if (!$r || !$t) throw new RoleDenied('Konto oder Rolle nicht gefunden.');
    if (empty($actor['id'])) throw new RoleDenied('Bitte anmelden.');
    $what = 'Rolle „' . $r['name'] . '“ von @' . $t['username'] . ' entziehen';
    if (role_kind($r) === 'verwaltet') roles_deny($actor, $what, 'Diese Rolle wird automatisch verwaltet und kann nicht von Hand entzogen werden.');
    if ($w = roles_manage_why($actor, $r)) roles_deny($actor, $what, $w);
    $self = (int)$t['id'] === (int)$actor['id'];
    $owner = roles_owner_id();
    if ((int)$t['id'] === $owner && (int)$r['is_system']) roles_deny($actor, $what, 'Die Besitzerin behält immer ihre Admin-Rolle.');
    if (!$self && ($w = roles_user_why($actor, $t))) roles_deny($actor, $what, $w);
    if (!roles_root_grant_ok($actor) && ($rp = roles_root_perms_of($rid, (bool)(int)$r['is_system'])))
        roles_deny($actor, $what, 'Diese Rolle gibt das Recht „' . (ROLE_PERM_TITLES[$rp[0]] ?? $rp[0]) . '“ – sie entzieht nur RootAdmin.');
    if (role_is_super($r) && !roles_ctx_terminal($ctx)) {
        if (($ctx['via'] ?? 'web') !== 'web') roles_deny($actor, $what, 'SuperAdmin entzieht die Besitzerin nur in der Zentrale (oder root im Terminal: ghostnode superadmin) – nie über App, API oder Bot.');
        if (empty($ctx['stepup'])) roles_deny($actor, $what, 'SuperAdmin nur aus einer Anmeldung mit 2FA (Zentrale).');
    }
    if ($rid === roles_default_id()) throw new RoleDenied('Die Standardrolle kann man niemandem entziehen.');
    if (role_kind($r) === 'normal' && in_array((int)$t['id'], roles_sole_holders($rid), true)) throw new RoleDenied('Das ist die einzige Rolle dieses Kontos – bitte erst eine andere geben.');
    if ((int)$r['is_system'] && role_kind($r) === 'normal' && !empty($t['active'])) {
        $others = array_filter(roles_user_rows($uid), fn($x) => (int)$x['is_system'] && role_kind($x) === 'normal' && (int)$x['id'] !== $rid);
        if (!$others && roles_admins_left($uid) === 0) throw new RoleDenied('Es muss mindestens ein aktiver Administrator bleiben.');
    }
    site_db()->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')->execute([$uid, $rid]);
    roles_sync_compat($uid);
    roles_market_recheck([$uid]);
    try { require_once APP_ROOT . '/inc/modules/sozapi.php'; sozapi_user_changed($uid, 'roles'); } catch (Throwable $e) { /* GhostSocials-Meldung ist optional – der Abgleich holt es nach */ }
    if (!$self && role_permissions($rid, (bool)$r['is_system'])) user_bump_sessions($uid, true);   // Rechte weg → neu anmelden
    audit('Rolle entzogen', $r['name'] . ' ← @' . $t['username'] . (roles_ctx_terminal($ctx) ? ' · über Terminal (root)' : ''), role_is_super($r) ? 'security' : roles_audit_level($r), $actor);
    return 'Rolle „' . $r['name'] . '“ von ' . user_label($t) . ' entfernt.';
}

/** Mitglied-Liste einer Rolle */
function roles_members(int $rid, string $q = '', int $limit = 200): array {
    $sql = 'SELECT u.id, u.username, u.display_name, u.active, ur.added_at FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE ur.role_id = ?';
    $args = [$rid];
    if ($q !== '') { $sql .= ' AND (u.username LIKE ? OR u.display_name LIKE ?)'; $args[] = '%' . $q . '%'; $args[] = '%' . $q . '%'; }
    $st = site_db()->prepare($sql . ' ORDER BY u.username LIMIT ' . max(1, min(1000, $limit)));
    $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

// ---------------------------------------------------------------- Farbrolle selbst wählen (Profil)

function roles_self_color_on(): bool { return setting('roles_self_color', '0') === '1'; }
/** Konto wählt seine Farbrolle selbst (0 = keine) – nur Farbrollen, nur mit Einstellung */
function roles_self_color(int $uid, int $rid): string {
    if (!roles_self_color_on()) throw new RoleDenied('Farbrollen wählen ist auf dieser Webseite ausgeschaltet.');
    $r = $rid ? role_row($rid) : null;
    if ($rid && (!$r || role_kind($r) !== 'farbe')) throw new RoleDenied('Das ist keine Farbrolle.');
    $db = site_db();
    $db->prepare("DELETE FROM user_roles WHERE user_id = ? AND role_id IN (SELECT id FROM roles WHERE kind = 'farbe')")->execute([$uid]);
    if ($r) $db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id, added_by) VALUES (?, ?, ?)')->execute([$uid, $rid, $uid]);
    audit('Farbrolle gewählt', $r ? $r['name'] : 'keine', 'info', user_load($uid));
    return $r ? 'Farbe „' . $r['name'] . '“ gewählt.' : 'Farbrolle entfernt.';
}
function roles_color_choices(): array { return site_db()->query("SELECT id, name, color FROM roles WHERE kind = 'farbe' ORDER BY position DESC, id")->fetchAll(PDO::FETCH_ASSOC); }

// ---------------------------------------------------------------- Verwaltete Rollen (Integrationen)

/** Soll-Stand je verwalteter Rolle: true/false, null = Quelle nicht lesbar (dann nichts ändern) */
function roles_managed_state(int $uid): array {
    $out = [];
    $vrc = null;
    try { require_once APP_ROOT . '/inc/modules/me.php'; $vrc = me_vrc($uid); } catch (Throwable $e) { $vrc = null; }
    $out['vrchat'] = $vrc === null ? null : $vrc !== [];
    try { require_once APP_ROOT . '/inc/modules/botsso.php'; $out['verified18'] = botsso_verified18(['id' => $uid], true); } catch (Throwable $e) { $out['verified18'] = null; }
    $tags = null;
    if ($vrc) { try { require_once APP_ROOT . '/inc/modules/nexuslic.php'; $tags = nl_tags_for((string)$vrc['id']); } catch (Throwable $e) { $tags = null; } }
    elseif ($vrc === []) $tags = [];
    $out['supporter'] = $tags === null ? null : (bool)array_intersect(['supporter', 'og'], $tags);
    // Ko-fi-Mitgliedschaft (inc/modules/kofirole.php): aktive Stufe „Supporter“ hält die Rolle zusätzlich zur Nexus-Lizenz
    try { require_once APP_ROOT . '/inc/modules/kofirole.php'; if (kr_active($uid)) $out['supporter'] = true; } catch (Throwable $e) { /* ohne Ko-fi-Tabellen: nur Nexus */ }
    // Gameserver-Antrag (inc/modules/gsantrag.php): genehmigt → Rolle mit panel.access; zurückgezogen → weg (der Panel-Abgleich sperrt die Server)
    try { require_once APP_ROOT . '/inc/modules/gsantrag.php'; $out['gameserver_nutzer'] = gsa_role_state($uid); } catch (Throwable $e) { $out['gameserver_nutzer'] = null; }
    $cr = null;
    try {
        $st = site_db()->prepare('SELECT enabled FROM creator_pages WHERE user_id = ?'); $st->execute([$uid]); $cr = (int)$st->fetchColumn() === 1; $st->closeCursor();
        if ($cr && user_pref($uid, 'creator_ban') === '1') $cr = false;
    } catch (Throwable $e) { $cr = false; }   // ohne Creator-Tabelle: keine Creator-Seite
    try { require_once APP_ROOT . '/inc/modules/marktverkauf.php'; $out['markt_verkaeufer'] = msl_role_state($uid); } catch (Throwable $e) { $out['markt_verkaeufer'] = null; }
    $out['creator'] = $tags === null ? ($cr ?: null) : ($cr || in_array('creator', $tags, true));
    return $out;
}

/** verwaltete Rollen eines Kontos abgleichen (beim Login und in der Aufgabe „roles“) → Anzahl Änderungen */
function roles_sync_managed(int $uid, ?array $state = null): int {
    $state = $state ?? roles_managed_state($uid);
    $db = site_db(); $n = 0; $sys = ['id' => null, 'username' => 'system'];
    $have = array_flip(array_map(fn($r) => (int)$r['id'], roles_user_rows($uid)));
    foreach (ROLE_MANAGED as $slug => [$src]) {
        $r = role_by_slug($slug);
        if (!$r || role_kind($r) !== 'verwaltet' || !array_key_exists($slug, $state) || $state[$slug] === null) continue;
        $on = (bool)$state[$slug]; $is = isset($have[(int)$r['id']]);
        if ($on && !$is) { $db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$uid, (int)$r['id']]); $n++; audit('Verwaltete Rolle vergeben', $r['name'] . ' → #' . $uid . ' (' . $src . ')', 'info', $sys); }
        if (!$on && $is) { $db->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')->execute([$uid, (int)$r['id']]); $n++; if (role_permissions((int)$r['id'])) user_bump_sessions($uid, true);   // Rechte weg → neu anmelden (beim Login läuft das vor dem Sitzungsstart)
 audit('Verwaltete Rolle entzogen', $r['name'] . ' ← #' . $uid . ' (' . $src . ')', 'info', $sys); }
    }
    if ($n) roles_sync_compat($uid);
    if ($n && function_exists('msl_enforce')) { try { msl_enforce($uid); } catch (Throwable $e) { error_log('msl_enforce: ' . $e->getMessage()); } }   // Verkaufs-Angebote an das Verkaufsrecht anpassen
    return $n;
}
/** alle aktiven Konten abgleichen (Aufgabe „roles“) */
function roles_sync_managed_all(): string {
    $n = 0; $c = 0; $t0 = microtime(true);
    foreach (site_db()->query('SELECT id FROM users WHERE active = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) as $uid) {
        try { $n += roles_sync_managed((int)$uid); $c++; } catch (Throwable $e) { error_log('roles_sync_managed: ' . $e->getMessage()); }
        if (microtime(true) - $t0 > 50) break;
    }
    return $c . ' Konten geprüft, ' . $n . ' Änderungen.';
}

require_once __DIR__ . '/../modules/debugtools.php';
