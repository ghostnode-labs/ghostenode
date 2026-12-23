<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🎮💾 Anträge für Gameserver und mehr Speicher (Besitzerin, 2026-12-12) – eigene Umsetzung für GhostNode.
 *
 * Grundsatz: Vorteile gibt es nur auf Antrag und Genehmigung – nie für Geld. Ko-fi ist ein freiwilliger Beitrag zu den Serverkosten,
 * ohne Gegenleistung (inc/modules/kofirole.php vergibt nur noch das Dank-Abzeichen „Supporter“, ohne Rechte und ohne Vorteile).
 *
 * Zwei Arten von Anträgen (Spalte kind), gleicher Weg:
 *   gameserver  Eigener Server im GhostServers (Pelican). Wer panel.access hat, darf sich im Panel anmelden und Server bedienen, zu
 *               denen er eingeladen ist – ANLEGEN darf er nur mit genehmigtem Antrag (Stufe „genehmigt“ in PLIM_TIERS, genau 1 Server,
 *               verringerte Leistung; alle anderen Konten bekommen „kein Anlegen“, inc/modules/pellimits.php).
 *   speicher    Mehr Speicher: CryptPad (docs_supporter_mb, inc/modules/docs.php) und größeres Upload-Kontingent (gsa_upload_mb).
 *
 * Datenmodell – Tabelle gsa_requests (eine Zeile je Antrag, additiv und idempotent beim ersten Gebrauch; die Webseite führt die
 * Migrationsnummern, wie bei kofirole.php):
 *   status  offen | warteliste (Plätze voll) | genehmigt | abgelehnt | zurueckgezogen (Genehmigung von der Verwaltung entzogen) | storniert (Person zog den Antrag zurück)
 *   slot    „<art>|<konto>“ NUR solange der Antrag offen/Warteliste/genehmigt ist (UNIQUE, sonst NULL) → höchstens ein offener oder
 *           genehmigter Antrag je Person und Art – portabel auf SQLite und MySQL (kein Teil-Index nötig)
 *   tier    nur Gameserver: „genehmigt“ (neu) | „supporter“ (Bestand: schon vor der Entkopplung Supporter mit Panel-Recht – keine
 *           automatische Herabstufung, die Verwaltung setzt je Konto auf „genehmigt“)
 *   origin  antrag | bestand (Übernahme der bisherigen Supporter, einmalig beim ersten Gebrauch)
 *
 * Wirkung einer Genehmigung (Gameserver): verwaltete Rolle „Gameserver (genehmigt)“ (Kennung gameserver_nutzer, einziges Recht
 * panel.access) → Anmeldung im Panel; die Stufe holt der Root-Agent über tools/pel-limits.php (plim_export) und trägt die Grenzen ein.
 * Zurückziehen/Bann/Konto gesperrt → Rolle weg bzw. Konto aus dem Export → der Abgleich SPERRT die Server (nie löschen) – der Agent
 * prüft jede Minute (Hash), also nach höchstens etwa einer Minute, nicht erst stündlich. Bann endet → Konto ist wieder im Export →
 * Freigabe, solange die Genehmigung gilt. Von Hand gesperrte Server („manuell“) gibt der Abgleich nie frei.
 *
 * Rechte: Anträge stellen = jedes angemeldete, aktive, nicht gebannte Konto (nicht in „Ansicht als Rolle“). Entscheiden (genehmigen,
 * ablehnen, zurückziehen, Warteliste, Stufe setzen, Höchstzahl) = die Besitzerin ODER das Recht „gameserver.approve“ (Standard nur die
 * Admin-Systemrolle, die alle Rechte hat). Niemand entscheidet über den eigenen Antrag – außer der Besitzerin. Alles im Audit-Log.
 * Die Person wird über das interne Postfach benachrichtigt (wie idcheck.php/nexuslic.php).
 */
require_once __DIR__ . '/../core/roles.php';

const GSA_SCHEMA = '1';
const GSA_KINDS = ['gameserver' => ['🎮', 'Gameserver'], 'speicher' => ['💾', 'Mehr Speicher']];
const GSA_OPEN = ['offen', 'warteliste'];
const GSA_REASON_MIN = 10;
const GSA_REASON_MAX = 500;
const GSA_GAME_MAX = 60;
const GSA_NOTE_MAX = 300;
const GSA_DEFAULT_MAX = 20;           // Höchstzahl genehmigter Gameserver (Stufe „genehmigt“)
const GSA_MAX_LIMIT = 100000;
const GSA_COOLDOWN_DAYS = 7;          // nach einer Ablehnung frühestens nach 7 Tagen wieder fragen (je Art)
const GSA_RULES_VERSION = 1;
const GSA_UPLOAD_DEFAULT_MB = 2048;   // bisheriger Supporter-Wert (UPL_QUOTA_SUPPORTER_MB)
const GSA_UPLOAD_MAX_MB = 1048576;
const GSA_SETTING_MAX = 'gsa_max_servers';
const GSA_SETTING_UPLOAD = 'gsa_upload_mb';
const GSA_ROLE_SLUG = 'gameserver_nutzer';
const GSA_ROLE_PERMS = ['panel.access'];   // das einzige Recht der Rolle – mehr würde die Genehmigung nie vergeben
const GSA_SYS = ['id' => null, 'username' => 'gameserver-antrag'];
const GSA_RULES = [
    'gameserver' => [
        'Der Server dient nur dem angegebenen Spiel bzw. Zweck – kein Weiterverkauf, kein Mining, keine Proxys/Bots/Angriffswerkzeuge.',
        'Keine rechtswidrigen Inhalte, keine 18+-Inhalte; die Regeln der Webseite gelten auch auf dem Server.',
        'Bei Missbrauch, Regelverstößen oder Inaktivität kann der Server gesperrt (nie ohne Hinweis gelöscht) und die Genehmigung zurückgezogen werden.',
        'Plätze sind begrenzt, es gibt keinen Anspruch auf Genehmigung. Sicherungen meiner Spielstände sind meine Sache.',
    ],
    'speicher' => [
        'Ich speichere nur eigene oder erlaubte Inhalte – nichts Rechtswidriges, keine 18+-Inhalte.',
        'Die Genehmigung kann zurückgezogen werden; danach gilt wieder der normale Speicher. Wichtige Daten sichere ich selbst.',
        'Es gibt keinen Anspruch auf Genehmigung.',
    ],
];

function gsa_db(): PDO { gsa_schema(); return site_db(); }

/** Tabelle (additiv, idempotent; SQLite und MySQL über die Db-Übersetzung) + einmalige Übernahme des Bestands */
function gsa_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $db = site_db();
    if (setting('gsa_schema', '0') === GSA_SCHEMA && in_array('gsa_requests', db_tables($db), true)) { gsa_seed(); return; }   // Übernahme nachholen, falls ein früherer Lauf abbrach (gsa_seed prüft gsa_seeded selbst)
    // erst Tabelle, dann Indizes (die MySQL-Übersetzung liest die Spaltentypen beim ersten Index)
    $db->exec("CREATE TABLE IF NOT EXISTS gsa_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, kind TEXT NOT NULL DEFAULT 'gameserver',
        status TEXT NOT NULL DEFAULT 'offen', slot TEXT, game TEXT NOT NULL DEFAULT '', reason TEXT NOT NULL DEFAULT '', rules_ok INTEGER NOT NULL DEFAULT 0,
        tier TEXT NOT NULL DEFAULT '', origin TEXT NOT NULL DEFAULT 'antrag', note TEXT NOT NULL DEFAULT '', decided_by INTEGER NOT NULL DEFAULT 0,
        decided_at INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_gsa_slot ON gsa_requests (slot)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_gsa_user ON gsa_requests (user_id, kind)');
    $db->exec('CREATE INDEX IF NOT EXISTS idx_gsa_status ON gsa_requests (kind, status)');
    set_setting('gsa_schema', GSA_SCHEMA);
    gsa_seed();
}

/**
 * Bestand (Besitzerin 2026-12-12 „niemand verliert etwas“) – einmalig beim ersten Gebrauch (Einstellung gsa_seeded = GSA_SEED_VERSION),
 * idempotent (UNIQUE slot), nachholbar (bricht ein Lauf ab, läuft er beim nächsten Gebrauch erneut; Version 1 → 2 holt Version 2 nach):
 *  • Rolle „Supporter“ → „Mehr Speicher“ genehmigt (origin bestand).
 *  • Wer (ohne Systemrolle) das Panel-Recht hat, durfte bisher selbst anlegen (alte Stufen nach Rollen-Namen) → „Gameserver“ genehmigt mit
 *    der bisherigen Stufe: Rollen-Name der alten Stufe „redakteure“ (oder ein nicht-System-Name der alten Stufe „admin“ – „admin“ vergibt ein
 *    Antrag nie, daher die höchste erlaubte) → „redakteure“; Supporter bzw. alte Stufe „supporter“ → „supporter“; sonst (z. B. Gameserver-Team,
 *    alte Stufe „mitglied“ mit 1 Server) → „genehmigt“. Systemrollen/RootAdmin brauchen keinen Bestand (Stufe „admin“ im Abgleich).
 *  • Danach verliert die Rolle „Supporter“ das Recht panel.access (nur noch Dank-Abzeichen).
 */
const GSA_SEED_VERSION = '2';
const GSA_LEGACY_NAMES = ['admin' => ['GhostNode Admin', 'Administrator'], 'redakteure' => ['Redakteure', 'Redakteur'], 'supporter' => ['Supporter']];
/** Rollen-Namen der alten Stufen (aus der gespeicherten Einstellung pel_limits, roh gelesen – sonst die alte Vorgabe), klein geschrieben */
function gsa_legacy_names(): array {
    $j = json_decode(setting('pel_limits', ''), true);
    $o = [];
    foreach (GSA_LEGACY_NAMES as $k => $def) {
        $names = is_array($j['tiers'][$k]['roles'] ?? null) ? $j['tiers'][$k]['roles'] : $def;
        if (is_string($names)) $names = explode(',', $names);
        $o[$k] = array_values(array_filter(array_map(fn($x) => is_string($x) ? mb_strtolower(trim($x)) : '', $names)));
    }
    return $o;
}
function gsa_seed(): void {
    if (setting('gsa_seeded', '0') === GSA_SEED_VERSION) return;
    $db = site_db(); $now = time();
    $sup = role_by_slug('supporter');
    $perm = function_exists('plim_perm') ? plim_perm() : 'panel.access';
    $legacy = gsa_legacy_names();
    $supIds = [];
    if ($sup) {
        $st = $db->prepare('SELECT user_id FROM user_roles WHERE role_id = ? UNION SELECT id FROM users WHERE role_id = ?');
        $st->execute([(int)$sup['id'], (int)$sup['id']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) $supIds[(int)$x] = true;
    }
    $n = 0; $nGs = ['redakteure' => 0, 'supporter' => 0, 'genehmigt' => 0]; $stripped = false;
    foreach ($db->query('SELECT id, role_id FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $uid = (int)$u['id'];
        if ($uid <= 0) continue;
        $isSup = isset($supIds[$uid]);
        $had = gsa_db()->prepare('SELECT kind FROM gsa_requests WHERE user_id = ?'); $had->execute([$uid]);
        $had = array_flip(array_map('strval', $had->fetchAll(PDO::FETCH_COLUMN)));   // schon eine Zeile (auch abgelehnt/zurückgezogen) → nie neu übernehmen
        if ($isSup && !isset($had['speicher']) && gsa_insert($uid, 'speicher', 'genehmigt', '', '', 'bestand', $now)) $n++;
        if (isset($had['gameserver'])) continue;
        try { $rr = roles_user_reconcile($uid, (int)$u['role_id']); [$have, $sys] = roles_perms_of($rr); } catch (Throwable $e) { continue; }
        if ($sys || !in_array($perm, $have, true)) continue;
        $names = array_map(fn($x) => mb_strtolower(trim((string)$x['name'])), $rr);
        $tier = array_intersect($names, array_merge($legacy['redakteure'], $legacy['admin'])) ? 'redakteure'
            : ($isSup || array_intersect($names, $legacy['supporter']) ? 'supporter' : 'genehmigt');
        if (gsa_insert($uid, 'gameserver', 'genehmigt', $tier, '', 'bestand', $now)) { $nGs[$tier]++; gsa_sync_role($uid); }
    }
    if ($sup) {   // erst NACH der Übernahme: die Rolle „Supporter“ gibt kein Panel-Recht mehr (Ko-fi ist ohne Gegenleistung)
        $q = $db->prepare('DELETE FROM role_permissions WHERE role_id = ? AND permission = ?'); $q->execute([(int)$sup['id'], 'panel.access']);
        $stripped = $q->rowCount() > 0;
    }
    set_setting('gsa_seeded', GSA_SEED_VERSION);
    audit('Anträge: Bestand übernommen', $n . ' Supporter mit „Mehr Speicher“; Gameserver: ' . $nGs['redakteure'] . ' Redakteure, ' . $nGs['supporter'] . ' Supporter, ' . $nGs['genehmigt'] . ' genehmigt (bisherige Stufe bleibt)'
        . ($stripped ? '; Recht panel.access von der Rolle „Supporter“ entfernt' : ''), 'security', GSA_SYS);
}

/** Zeile einfügen (genehmigt, Bestand) – false, wenn der Slot schon belegt ist (idempotent) */
function gsa_insert(int $uid, string $kind, string $status, string $tier, string $game, string $origin, int $now, string $reason = '', int $rules = 0): bool {
    $slot = in_array($status, ['offen', 'warteliste', 'genehmigt'], true) ? $kind . '|' . $uid : null;
    try {
        gsa_db()->prepare('INSERT INTO gsa_requests (user_id, kind, status, slot, game, reason, rules_ok, tier, origin, decided_by, decided_at, created, updated) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?)')
            ->execute([$uid, $kind, $status, $slot, $game, $reason, $rules, $tier, $origin, $origin === 'bestand' ? $now : 0, $now, $now]);
        return true;
    } catch (PDOException $e) {
        if (in_array($e->getCode(), ['23000', '23505', 19], true) || stripos($e->getMessage(), 'unique') !== false || stripos($e->getMessage(), 'duplicate') !== false) return false;
        throw $e;
    }
}

// ---------------------------------------------------------------- Einstellungen

function gsa_max(): int { $v = (int)setting(GSA_SETTING_MAX, (string)GSA_DEFAULT_MAX); return $v >= 0 && $v <= GSA_MAX_LIMIT ? $v : GSA_DEFAULT_MAX; }
function gsa_upload_mb(): int { $v = (int)setting(GSA_SETTING_UPLOAD, (string)GSA_UPLOAD_DEFAULT_MB); return $v >= 1 && $v <= GSA_UPLOAD_MAX_MB ? $v : GSA_UPLOAD_DEFAULT_MB; }
/** Stufen, die eine Genehmigung haben kann (Besitzerin 2026-12-12: Antrag = immer „genehmigt“; höher nur ausdrücklich per „Stufe setzen“; nie „admin“) */
const GSA_TIERS = ['genehmigt' => '1 Server, verringerte Leistung', 'supporter' => 'Stufe „Supporter“ (Bestand)', 'redakteure' => 'Stufe „Redakteure“'];
/** belegt diese Genehmigung einen Platz? Jede aus einem Antrag (egal welche Stufe) und jeder Bestand auf der Stufe „genehmigt“ */
function gsa_takes_slot(array $r): bool { return (string)$r['tier'] === 'genehmigt' || (string)$r['origin'] === 'antrag'; }
/**
 * belegte Plätze (Besitzerin 2026-12-12): genehmigte Gameserver, die einen Platz belegen, von Konten, die es noch gibt und die aktiv und
 * nicht abgelaufen sind. Gebannte Konten (auch vorübergehend) behalten ihren Platz.
 */
function gsa_used(): int {
    $st = gsa_db()->prepare("SELECT g.user_id, g.tier, g.origin, u.active, u.expires_at FROM gsa_requests g JOIN users u ON u.id = g.user_id WHERE g.kind = 'gameserver' AND g.status = 'genehmigt'"); $st->execute();
    $n = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!gsa_takes_slot($r) || (function_exists('user_expired') && user_expired($r))) continue;
        // ein Bann setzt das Konto inaktiv – gebannte (auch vorübergehend) behalten ihren Platz; sonst inaktiv = kein Platz (Bann-Liste unlesbar → Platz zählt)
        if ((int)$r['active'] || gsa_ban_state((int)$r['user_id']) !== false) $n++;
    }
    return $n;
}
function gsa_free(): int { return max(0, gsa_max() - gsa_used()); }

/** Wer darf entscheiden? Besitzerin oder Recht „gameserver.approve“ – nie in „Ansicht als Rolle“ */
function gsa_can_decide(?array $actor): bool {
    if (!$actor || empty($actor['id']) || !empty($actor['preview'])) return false;
    if (roles_is_owner($actor)) return true;
    return in_array('gameserver.approve', (array)($actor['permissions'] ?? []), true);
}
function gsa_need_decide(?array $actor, string $what): void {
    if (gsa_can_decide($actor)) return;
    audit('Antrag: Aktion verweigert', $what . ' – nur Besitzerin oder Recht „gameserver.approve“', 'security', $actor);
    throw new InvalidArgumentException('Dafür brauchst du das Recht „gameserver.approve“ (oder bist die Besitzerin).');
}

/** Höchstzahl speichern (Entscheidungsrecht) */
function gsa_settings_save(array $actor, array $in): string {
    gsa_need_decide($actor, 'Höchstzahl ändern');
    $max = trim((string)($in['max'] ?? ''));
    if (!preg_match('/^\d{1,6}$/', $max) || (int)$max > GSA_MAX_LIMIT) throw new InvalidArgumentException('Höchstzahl: eine ganze Zahl von 0 bis ' . GSA_MAX_LIMIT . '.');
    $old = gsa_max();
    set_setting(GSA_SETTING_MAX, (string)(int)$max);
    if ($old !== (int)$max) audit('Gameserver: Höchstzahl geändert', $old . ' → ' . (int)$max . ' Server', 'security', $actor);
    return 'Höchstzahl gespeichert: ' . (int)$max . ' Server (belegt: ' . gsa_used() . ').';
}
/** Upload-Kontingent für „Mehr Speicher“ (Recht „System“ wie die anderen Speicher-Werte) */
function gsa_upload_save(array $actor, string $mb): string {
    if (!in_array('system.manage', (array)($actor['permissions'] ?? []), true) || !empty($actor['preview'])) throw new InvalidArgumentException('Dafür fehlt das Recht „system.manage“.');
    $mb = trim($mb);
    if (!preg_match('/^[1-9][0-9]{0,6}$/', $mb) || (int)$mb > GSA_UPLOAD_MAX_MB) throw new InvalidArgumentException('Upload-Kontingent: 1 bis ' . GSA_UPLOAD_MAX_MB . ' MB.');
    $old = gsa_upload_mb();
    set_setting(GSA_SETTING_UPLOAD, (string)(int)$mb);
    if ($old !== (int)$mb) audit('Mehr Speicher: Upload-Kontingent geändert', $old . ' → ' . (int)$mb . ' MB', 'info', $actor);
    return 'Upload-Kontingent für „Mehr Speicher“: ' . (int)$mb . ' MB.';
}

// ---------------------------------------------------------------- Lesen

function gsa_get(int $id): ?array {
    $st = gsa_db()->prepare('SELECT * FROM gsa_requests WHERE id = ?'); $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/** genehmigter Antrag des Kontos (oder null) */
function gsa_grant(int $uid, string $kind): ?array {
    if ($uid <= 0) return null;
    $st = gsa_db()->prepare("SELECT * FROM gsa_requests WHERE user_id = ? AND kind = ? AND status = 'genehmigt' ORDER BY id DESC LIMIT 1"); $st->execute([$uid, $kind]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
function gsa_active(int $uid, string $kind): bool { return gsa_grant($uid, $kind) !== null; }
/** offener Antrag (offen/Warteliste) des Kontos */
function gsa_open(int $uid, string $kind): ?array {
    $st = gsa_db()->prepare("SELECT * FROM gsa_requests WHERE user_id = ? AND kind = ? AND status IN ('offen', 'warteliste') ORDER BY id DESC LIMIT 1"); $st->execute([$uid, $kind]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/** alle genehmigten Konten einer Art: Konto-Nr. → Zeile (für Export und Abgleiche) */
function gsa_grants(string $kind): array {
    $st = gsa_db()->prepare("SELECT * FROM gsa_requests WHERE kind = ? AND status = 'genehmigt' ORDER BY id"); $st->execute([$kind]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[(int)$r['user_id']] = $r;
    return $o;
}
/** Stufe je Konto für den Panel-Abgleich: Konto-Nr. → „genehmigt“ | „supporter“ | „redakteure“ (Unbekanntes → „genehmigt“, nie „admin“) */
function gsa_panel_tiers(): array {
    $o = [];
    foreach (gsa_grants('gameserver') as $uid => $r) $o[$uid] = isset(GSA_TIERS[(string)$r['tier']]) ? (string)$r['tier'] : 'genehmigt';
    return $o;
}
/** Konten, deren Gameserver-Genehmigung zurückgezogen wurde und die keine neue haben → ihre eigenen Server sperrt der Abgleich (Panel nutzen dürfen sie weiter) */
function gsa_locked(): array {
    $st = gsa_db()->prepare("SELECT DISTINCT user_id FROM gsa_requests WHERE kind = 'gameserver' AND status = 'zurueckgezogen'"); $st->execute();
    $grants = gsa_grants('gameserver');
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $uid) if (!isset($grants[(int)$uid])) $o[(int)$uid] = true;
    return $o;
}
/** Warteliste-Platz (1 = nächste/r) */
function gsa_wait_pos(array $r): int {
    $st = gsa_db()->prepare("SELECT COUNT(*) FROM gsa_requests WHERE kind = ? AND status = 'warteliste' AND id <= ?"); $st->execute([(string)$r['kind'], (int)$r['id']]);
    $v = (int)$st->fetchColumn(); $st->closeCursor();
    return max(1, $v);
}
/** Liste für die Zentrale: $group offen (offen + Warteliste) | genehmigt | abgelehnt (abgelehnt, zurückgezogen, storniert) */
function gsa_list(string $group, string $kind = '', int $limit = 300): array {
    $set = ['offen' => ["'offen'", "'warteliste'"], 'genehmigt' => ["'genehmigt'"], 'abgelehnt' => ["'abgelehnt'", "'zurueckgezogen'", "'storniert'"]][$group] ?? ["'offen'"];
    $sql = 'SELECT g.*, u.username, u.display_name, u.active FROM gsa_requests g LEFT JOIN users u ON u.id = g.user_id WHERE g.status IN (' . implode(',', $set) . ')';
    $args = [];
    if ($kind !== '' && isset(GSA_KINDS[$kind])) { $sql .= ' AND g.kind = ?'; $args[] = $kind; }
    $sql .= ' ORDER BY ' . ($group === 'offen' ? 'g.id ASC' : 'g.updated DESC, g.id DESC') . ' LIMIT ' . max(1, min(1000, $limit));
    $st = gsa_db()->prepare($sql); $st->execute($args);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function gsa_counts(): array {
    $o = ['offen' => 0, 'warteliste' => 0, 'genehmigt' => 0, 'abgelehnt' => 0];
    foreach (gsa_db()->query('SELECT status, COUNT(*) AS n FROM gsa_requests GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $s = (string)$r['status'];
        if (isset($o[$s])) $o[$s] += (int)$r['n']; elseif (in_array($s, ['zurueckgezogen', 'storniert'], true)) $o['abgelehnt'] += (int)$r['n'];
    }
    return $o;
}

// ---------------------------------------------------------------- Antrag stellen

function gsa_clean(string $s, bool $multiline = false): string {
    $s = str_replace("\r\n", "\n", $s);
    $s = preg_replace($multiline ? '/[\x00-\x09\x0B-\x1F\x7F]+/u' : '/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
    return trim($s);
}
/** Bann-Stand: true/false, null = nicht lesbar */
function gsa_ban_state(int $uid): ?bool {
    try { require_once __DIR__ . '/bans.php'; return ban_user_banned($uid); } catch (Throwable $e) { error_log('gsantrag: Bann-Liste nicht lesbar: ' . $e->getMessage()); return null; }
}
/** gebannt? Nicht lesbar → als gebannt behandeln (fail-closed: kein Antrag, keine Genehmigung) */
function gsa_banned(int $uid): bool { return gsa_ban_state($uid) !== false; }
/** Darf dieses Konto Anträge stellen bzw. etwas bekommen? → '' oder Grund */
function gsa_user_block(?array $u): string {
    if (!$u || empty($u['id'])) return 'Bitte anmelden.';
    if (isset($u['active']) && !(int)$u['active']) return 'Dein Konto ist nicht aktiv.';
    if (function_exists('user_expired') && user_expired($u)) return 'Dein Konto ist abgelaufen.';
    if (gsa_banned((int)$u['id'])) return 'Dein Konto ist gesperrt.';
    return '';
}

/**
 * Antrag stellen. $in: game (nur Gameserver), reason, rules (Häkchen). → Antrag (Zeile). Wirft InvalidArgumentException mit deutscher Meldung.
 * Ist bei „Gameserver“ kein Platz frei, kommt der Antrag direkt auf die Warteliste.
 */
function gsa_request(array $u, string $kind, array $in, ?int $now = null): array {
    $now = $now ?? time();
    if (!isset(GSA_KINDS[$kind])) throw new InvalidArgumentException('Unbekannte Art von Antrag.');
    if (!empty($u['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    if ($w = gsa_user_block($u)) throw new InvalidArgumentException($w);
    $uid = (int)$u['id'];
    if (gsa_active($uid, $kind)) throw new InvalidArgumentException('Das ist für dein Konto schon genehmigt.');
    if (gsa_open($uid, $kind)) throw new InvalidArgumentException('Du hast schon einen offenen Antrag – bitte warte auf die Entscheidung (oder ziehe ihn zurück).');
    $st = gsa_db()->prepare("SELECT MAX(decided_at) FROM gsa_requests WHERE user_id = ? AND kind = ? AND status = 'abgelehnt'"); $st->execute([$uid, $kind]);
    $lastNo = (int)$st->fetchColumn(); $st->closeCursor();
    if ($lastNo > 0 && $now < $lastNo + GSA_COOLDOWN_DAYS * 86400) throw new InvalidArgumentException('Dein letzter Antrag wurde abgelehnt – du kannst am ' . date('d.m.Y', $lastNo + GSA_COOLDOWN_DAYS * 86400) . ' einen neuen stellen.');
    $game = '';
    if ($kind === 'gameserver') {
        $game = gsa_clean((string)($in['game'] ?? ''));
        if ($game === '' || mb_strlen($game) > GSA_GAME_MAX) throw new InvalidArgumentException('Bitte das Spiel angeben (höchstens ' . GSA_GAME_MAX . ' Zeichen).');
    }
    $reason = gsa_clean((string)($in['reason'] ?? ''), true);
    $len = mb_strlen($reason);
    if ($len < GSA_REASON_MIN) throw new InvalidArgumentException('Bitte kurz begründen (mindestens ' . GSA_REASON_MIN . ' Zeichen).');
    if ($len > GSA_REASON_MAX) throw new InvalidArgumentException('Die Begründung ist zu lang (höchstens ' . GSA_REASON_MAX . ' Zeichen, jetzt ' . $len . ').');
    if (empty($in['rules']) || $in['rules'] === '0') throw new InvalidArgumentException('Bitte bestätige die Regeln.');
    $status = $kind === 'gameserver' && gsa_free() <= 0 ? 'warteliste' : 'offen';
    if (!gsa_insert($uid, $kind, $status, '', $game, 'antrag', $now, $reason, GSA_RULES_VERSION)) throw new InvalidArgumentException('Du hast schon einen offenen Antrag.');
    $r = gsa_open($uid, $kind);
    audit(($status === 'warteliste' ? 'Antrag auf der Warteliste: ' : 'Antrag gestellt: ') . GSA_KINDS[$kind][1], 'Antrag #' . (int)$r['id'] . ($game !== '' ? ' · ' . $game : ''), 'info', $u);
    if ($status === 'warteliste') gsa_notify($uid, 'Dein Gameserver-Antrag steht auf der Warteliste', "Alle Plätze sind gerade vergeben – dein Antrag steht auf der Warteliste (Platz " . gsa_wait_pos($r) . "). Sobald ein Platz frei ist, wird er geprüft; du bekommst eine Nachricht.", $now);
    return $r;
}
/** Eigenen offenen Antrag zurückziehen */
function gsa_cancel(array $u, int $id, ?int $now = null): string {
    $now = $now ?? time();
    if (!empty($u['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    $r = gsa_get($id);
    if (!$r || (int)$r['user_id'] !== (int)$u['id'] || !in_array($r['status'], GSA_OPEN, true)) throw new InvalidArgumentException('Antrag nicht (mehr) offen.');
    gsa_db()->prepare("UPDATE gsa_requests SET status = 'storniert', slot = NULL, updated = ? WHERE id = ? AND status IN ('offen', 'warteliste')")->execute([$now, $id]);
    audit('Antrag zurückgezogen: ' . GSA_KINDS[(string)$r['kind']][1], 'Antrag #' . $id, 'info', $u);
    return 'Antrag zurückgezogen.';
}

// ---------------------------------------------------------------- Entscheiden (Besitzerin / Recht gameserver.approve)

function gsa_pending_row(array $actor, int $id, string $what, array $states): array {
    gsa_need_decide($actor, $what . ' #' . $id);
    $r = gsa_get($id);
    if (!$r || !in_array($r['status'], $states, true)) throw new InvalidArgumentException('Antrag nicht (mehr) in diesem Zustand – bitte neu laden.');
    return $r;
}
function gsa_label(array $r): string { $u = user_load((int)$r['user_id']); return ($u ? '@' . $u['username'] : '#' . (int)$r['user_id']) . ' (Antrag #' . (int)$r['id'] . ', ' . GSA_KINDS[(string)$r['kind']][1] . ')'; }
function gsa_note(string $note, bool $required): string {
    $note = gsa_clean($note, true);
    if ($required && mb_strlen($note) < 3) throw new InvalidArgumentException('Bitte einen Grund angeben (sieht die Person).');
    if (mb_strlen($note) > GSA_NOTE_MAX) throw new InvalidArgumentException('Der Grund ist zu lang (höchstens ' . GSA_NOTE_MAX . ' Zeichen).');
    return $note;
}

/** Genehmigen. Gameserver: nur mit freiem Platz (sonst Hinweis); nie für gesperrte/gebannte/inaktive Konten; nie den eigenen Antrag (außer Besitzerin). */
function gsa_approve(array $actor, int $id, string $note = '', ?int $now = null): string {
    $now = $now ?? time();
    $r = gsa_pending_row($actor, $id, 'Genehmigen', GSA_OPEN);
    $uid = (int)$r['user_id'];
    if ($uid === (int)$actor['id'] && !roles_is_owner($actor)) {
        audit('Antrag: Selbst-Genehmigung verweigert', gsa_label($r), 'security', $actor);
        throw new InvalidArgumentException('Den eigenen Antrag entscheidet jemand anderes.');
    }
    $u = user_load($uid);
    if ($w = gsa_user_block($u)) throw new InvalidArgumentException('Nicht genehmigt – ' . str_replace('Dein Konto', 'das Konto', $w));
    $note = gsa_note($note, false);
    $kind = (string)$r['kind'];
    if ($kind === 'gameserver' && gsa_free() <= 0) {
        throw new InvalidArgumentException('Alle ' . gsa_max() . ' Plätze sind vergeben (belegt: ' . gsa_used() . ') – erst einen Platz freigeben (Genehmigung zurückziehen) oder die Höchstzahl erhöhen. Der Antrag kann solange auf die Warteliste.');
    }
    $q = gsa_db()->prepare("UPDATE gsa_requests SET status = 'genehmigt', tier = ?, note = ?, decided_by = ?, decided_at = ?, updated = ? WHERE id = ? AND status IN ('offen', 'warteliste')");
    $q->execute([$kind === 'gameserver' ? 'genehmigt' : '', $note, (int)$actor['id'], $now, $now, $id]);
    if ($q->rowCount() !== 1) throw new InvalidArgumentException('Antrag nicht (mehr) offen – bitte neu laden.');
    // Sicherheitsprüfung 2026-12-12: Prüfung „Platz frei“ und UPDATE sind nicht atomar (zwei Genehmigungen gleichzeitig). Danach nachzählen –
    // ist die Höchstzahl überschritten, diese Genehmigung zurücknehmen (portabel auf SQLite und MySQL, ohne Sperren über Tabellen).
    if ($kind === 'gameserver') gsa_cap_guard(['id' => $id, 'kind' => $kind], $r, $now);
    if ($kind === 'gameserver') gsa_sync_role($uid);
    audit('Antrag genehmigt: ' . GSA_KINDS[$kind][1], gsa_label($r), 'security', $actor);
    gsa_notify($uid, GSA_KINDS[$kind][1] . ': dein Antrag wurde genehmigt', $kind === 'gameserver'
        ? "Dein Gameserver-Antrag wurde genehmigt. Du kannst dich jetzt im Gameserver-Panel anmelden (Widget „Gameserver“) und einen Server anlegen – mit den Grenzen deiner Stufe. Du findest sie unter „Mein Bereich → Gameserver“." . ($note !== '' ? "\n\nHinweis: " . $note : '')
        : "Dein Antrag auf mehr Speicher wurde genehmigt. Du bekommst das größere Upload-Kontingent sofort; für CryptPad trägst du unter „Mein Bereich → Dokumente“ deinen öffentlichen Schlüssel ein." . ($note !== '' ? "\n\nHinweis: " . $note : ''), $now);
    return 'Genehmigt: ' . gsa_label($r) . '.';
}
/** Höchstzahl nach einer Genehmigung überschritten (gleichzeitige Genehmigung) → diese Genehmigung zurücknehmen ($prev = Zeile vorher) und Hinweis werfen */
function gsa_cap_guard(array $row, array $prev, int $now): void {
    if ((string)($row['kind'] ?? '') !== 'gameserver' || gsa_used() <= gsa_max()) return;
    gsa_db()->prepare("UPDATE gsa_requests SET status = ?, tier = '', note = ?, decided_by = 0, decided_at = 0, updated = ? WHERE id = ? AND status = 'genehmigt'")
        ->execute([in_array((string)($prev['status'] ?? ''), GSA_OPEN, true) ? (string)$prev['status'] : 'offen', (string)($prev['note'] ?? ''), $now, (int)$row['id']]);
    throw new InvalidArgumentException('Gerade eben wurde der letzte Platz vergeben – nicht genehmigt. Bitte neu laden.');
}
function gsa_reject(array $actor, int $id, string $reason, ?int $now = null): string {
    $now = $now ?? time();
    $r = gsa_pending_row($actor, $id, 'Ablehnen', GSA_OPEN);
    $note = gsa_note($reason, true);
    gsa_db()->prepare("UPDATE gsa_requests SET status = 'abgelehnt', slot = NULL, note = ?, decided_by = ?, decided_at = ?, updated = ? WHERE id = ? AND status IN ('offen', 'warteliste')")
        ->execute([$note, (int)$actor['id'], $now, $now, $id]);
    audit('Antrag abgelehnt: ' . GSA_KINDS[(string)$r['kind']][1], gsa_label($r) . ' – ' . $note, 'security', $actor);
    gsa_notify((int)$r['user_id'], GSA_KINDS[(string)$r['kind']][1] . ': dein Antrag wurde abgelehnt', "Dein Antrag wurde leider abgelehnt.\n\nGrund: " . $note . "\n\nDu kannst nach " . GSA_COOLDOWN_DAYS . " Tagen einen neuen Antrag stellen.", $now);
    return 'Abgelehnt: ' . gsa_label($r) . '.';
}
/** Genehmigung zurückziehen: Rolle/Stufe weg → der Abgleich SPERRT die Server im Panel (nie löschen) */
function gsa_revoke(array $actor, int $id, string $reason, ?int $now = null): string {
    $now = $now ?? time();
    $r = gsa_pending_row($actor, $id, 'Zurückziehen', ['genehmigt']);
    $note = gsa_note($reason, true);
    $kind = (string)$r['kind'];
    gsa_db()->prepare("UPDATE gsa_requests SET status = 'zurueckgezogen', slot = NULL, note = ?, decided_by = ?, decided_at = ?, updated = ? WHERE id = ? AND status = 'genehmigt'")
        ->execute([$note, (int)$actor['id'], $now, $now, $id]);
    if ($kind === 'gameserver') gsa_sync_role((int)$r['user_id']);
    audit('Genehmigung zurückgezogen: ' . GSA_KINDS[$kind][1], gsa_label($r) . ' – ' . $note, 'security', $actor);
    gsa_notify((int)$r['user_id'], GSA_KINDS[$kind][1] . ': Genehmigung zurückgezogen', $kind === 'gameserver'
        ? "Deine Gameserver-Genehmigung wurde zurückgezogen.\n\nGrund: " . $note . "\n\nDeine eigenen Server im Panel werden gesperrt, aber nicht gelöscht, und du kannst keine eigenen Server mehr anlegen. Server anderer, zu denen du eingeladen bist, kannst du weiter bedienen, solange du Zugang zum Panel hast."
        : "Deine Genehmigung für mehr Speicher wurde zurückgezogen.\n\nGrund: " . $note . "\n\nEs gilt wieder der normale Speicher.", $now);
    return 'Genehmigung zurückgezogen: ' . gsa_label($r) . '.' . ($kind === 'gameserver' ? ' Die eigenen Server der Person werden beim nächsten Abgleich (etwa eine Minute) gesperrt – auch wenn sie das Panel über eine andere Rolle weiter nutzen darf; nie gelöscht.' : '');
}
function gsa_waitlist(array $actor, int $id, ?int $now = null): string {
    $r = gsa_pending_row($actor, $id, 'Warteliste', ['offen']);
    gsa_db()->prepare("UPDATE gsa_requests SET status = 'warteliste', updated = ? WHERE id = ? AND status = 'offen'")->execute([$now ?? time(), $id]);
    audit('Antrag auf die Warteliste', gsa_label($r), 'info', $actor);
    return 'Auf die Warteliste gesetzt: ' . gsa_label($r) . '.';
}
/**
 * Stufe einer Gameserver-Genehmigung ausdrücklich setzen (Besitzerin/gameserver.approve): genehmigt | supporter | redakteure – nie „admin“.
 * Nie die eigene (außer Besitzerin). Belegt die neue Stufe einen Platz, die alte aber nicht (Bestand → „genehmigt“), braucht es einen freien Platz.
 * Vorhandene Server werden nie gelöscht (zu viele → nur gemeldet).
 */
function gsa_set_tier(array $actor, int $id, string $tier = 'genehmigt', ?int $now = null): string {
    $now = $now ?? time();
    $r = gsa_pending_row($actor, $id, 'Stufe setzen', ['genehmigt']);
    if ((string)$r['kind'] !== 'gameserver') throw new InvalidArgumentException('Stufen gibt es nur für Gameserver.');
    if (!isset(GSA_TIERS[$tier])) { audit('Antrag: Aktion verweigert', 'Stufe „' . mb_substr($tier, 0, 20) . '“ für ' . gsa_label($r), 'security', $actor); throw new InvalidArgumentException('Diese Stufe gibt es nicht (erlaubt: ' . implode(', ', array_keys(GSA_TIERS)) . ').'); }
    if ((int)$r['user_id'] === (int)$actor['id'] && !roles_is_owner($actor)) {
        audit('Antrag: eigene Stufe verweigert', gsa_label($r), 'security', $actor);
        throw new InvalidArgumentException('Die eigene Stufe setzt jemand anderes.');
    }
    if ((string)$r['tier'] === $tier) throw new InvalidArgumentException('Das Konto hat diese Stufe schon.');
    $new = ['tier' => $tier, 'origin' => (string)$r['origin']];
    if (gsa_takes_slot($new) && !gsa_takes_slot($r) && gsa_free() <= 0)
        throw new InvalidArgumentException('Alle ' . gsa_max() . ' Plätze sind vergeben (belegt: ' . gsa_used() . ') – nichts geändert. Erst einen Platz freigeben oder die Höchstzahl erhöhen.');
    $q = gsa_db()->prepare("UPDATE gsa_requests SET tier = ?, updated = ? WHERE id = ? AND status = 'genehmigt' AND tier = ?");
    $q->execute([$tier, $now, $id, (string)$r['tier']]);
    if ($q->rowCount() !== 1) throw new InvalidArgumentException('Genehmigung hat sich geändert – bitte neu laden.');
    if (gsa_takes_slot($new) && !gsa_takes_slot($r) && gsa_used() > gsa_max()) {   // gleichzeitig vergeben → zurück
        gsa_db()->prepare("UPDATE gsa_requests SET tier = ?, updated = ? WHERE id = ? AND tier = ?")->execute([(string)$r['tier'], $now, $id, $tier]);
        throw new InvalidArgumentException('Gerade eben wurde der letzte Platz vergeben – nichts geändert. Bitte neu laden.');
    }
    audit('Gameserver: Stufe gesetzt', gsa_label($r) . ' – ' . (string)$r['tier'] . ' → ' . $tier . ' (vorhandene Server bleiben; zu viele werden nur gemeldet, nie gelöscht)', 'security', $actor);
    gsa_notify((int)$r['user_id'], 'Gameserver: deine Stufe wurde angepasst', 'Deine Gameserver-Stufe ist jetzt: ' . GSA_TIERS[$tier] . '. Vorhandene Server werden nicht gelöscht.', $now);
    return 'Stufe gesetzt: ' . gsa_label($r) . ' → ' . GSA_TIERS[$tier] . '.';
}

// ---------------------------------------------------------------- Rolle (Panel-Recht) und Benachrichtigung

/** Die verwaltete Rolle „Gameserver (genehmigt)“ (Recht panel.access) – wird beim ersten Bedarf angelegt (additiv) */
function gsa_role(bool $create = true): ?array {
    $r = role_by_slug(GSA_ROLE_SLUG);
    if ($r || !$create) return $r ?: null;
    $db = site_db();
    $name = 'Gameserver (genehmigt)';
    $st = $db->prepare('SELECT id FROM roles WHERE name = ?'); $st->execute([$name]);
    if ($st->fetchColumn()) $name .= ' ' . substr(bin2hex(random_bytes(2)), 0, 4);
    $st->closeCursor();
    $db->prepare('INSERT INTO roles (name, description, color, is_system, icon, kind, slug, hoist) VALUES (?, ?, ?, 0, ?, ?, ?, 0)')
        ->execute([$name, 'Wird automatisch vergeben: genehmigter Gameserver-Antrag. Gibt nur die Anmeldung im Gameserver-Panel.', '#a3d977', '🎮', 'verwaltet', GSA_ROLE_SLUG]);
    $rid = (int)$db->lastInsertId();
    foreach (GSA_ROLE_PERMS as $p) $db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, $p]);
    audit('Rolle angelegt', $name . ' (verwaltet, Recht panel.access) für genehmigte Gameserver-Anträge', 'info', GSA_SYS);
    return role_by_slug(GSA_ROLE_SLUG);
}
/** Hat die Rolle nur das erlaubte Recht? (sonst vergibt die Genehmigung sie nie – ein Zahlender/Antragsteller bekäme sonst mehr) */
function gsa_role_ok(?array $r = null): bool {
    $r = $r ?? gsa_role(false);
    if (!$r) return true;
    return !array_diff(role_permissions((int)$r['id']), GSA_ROLE_PERMS);
}
/** Soll-Stand der verwalteten Rolle für roles_managed_state: true/false, null = nicht lesbar/nicht erlaubt (dann nichts ändern) */
function gsa_role_state(int $uid): ?bool {
    try {
        if (!gsa_role_ok()) return null;
        return gsa_active($uid, 'gameserver');
    } catch (Throwable $e) { return null; }
}
/** Rolle des Kontos sofort an die Genehmigung angleichen (zusätzlich zum Abgleich beim Login und in der Aufgabe „roles“) */
function gsa_sync_role(int $uid): void {
    $on = gsa_active($uid, 'gameserver');
    $r = gsa_role($on);
    if (!$r || !gsa_role_ok($r)) return;
    $db = site_db();
    $st = $db->prepare('SELECT 1 FROM user_roles WHERE user_id = ? AND role_id = ?'); $st->execute([$uid, (int)$r['id']]);
    $has = (bool)$st->fetchColumn(); $st->closeCursor();
    if ($on && !$has) { $db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$uid, (int)$r['id']]); roles_sync_compat($uid); }
    elseif (!$on && $has) { $db->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')->execute([$uid, (int)$r['id']]); roles_sync_compat($uid); user_bump_sessions($uid, true); }
}
/** Nachricht ins interne Postfach der Person (wie idcheck.php) – schlägt das fehl, bleibt der Stand trotzdem gültig */
function gsa_notify(int $uid, string $subject, string $text, ?int $now = null): bool {
    if ($uid <= 0) return false;
    try {
        require_once __DIR__ . '/inbox.php';
        $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $raw = 'From: ' . $enc('GhostNode Anträge') . ' <noreply@' . inbox_domain() . ">\r\n"
            . 'To: <' . inbox_address($uid) . ">\r\nSubject: " . $enc($subject) . "\r\nMessage-ID: <gsa-" . bin2hex(random_bytes(8)) . '@' . inbox_domain() . ">\r\n"
            . 'Date: ' . date('r', $now ?? time()) . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($text));
        return inbox_deliver($raw, inbox_address($uid), $now ?? time()) === INBOX_EX_OK;
    } catch (Throwable $e) { return false; }
}

// ---------------------------------------------------------------- Konto: Stand, Export, Löschen

/** Stand fürs Profil: je Art ['grant' => Zeile|null, 'open' => Zeile|null, 'last' => letzte Entscheidung|null, 'block' => Grund] */
function gsa_profile(array $u, ?int $now = null): array {
    $now = $now ?? time();
    $uid = (int)$u['id'];
    $out = [];
    foreach (array_keys(GSA_KINDS) as $k) {
        $st = gsa_db()->prepare("SELECT * FROM gsa_requests WHERE user_id = ? AND kind = ? AND status IN ('abgelehnt', 'zurueckgezogen') ORDER BY decided_at DESC, id DESC LIMIT 1"); $st->execute([$uid, $k]);
        $last = $st->fetch(PDO::FETCH_ASSOC) ?: null; $st->closeCursor();
        $block = gsa_user_block($u);
        $wait = '';
        if (!$block && $last && (string)$last['status'] === 'abgelehnt' && $now < (int)$last['decided_at'] + GSA_COOLDOWN_DAYS * 86400) $wait = 'Du kannst am ' . date('d.m.Y', (int)$last['decided_at'] + GSA_COOLDOWN_DAYS * 86400) . ' einen neuen Antrag stellen.';
        $out[$k] = ['grant' => gsa_grant($uid, $k), 'open' => gsa_open($uid, $k), 'last' => $last, 'block' => $block, 'wait' => $wait];
    }
    return $out;
}
/** Datenexport (Mein Bereich → Datenschutz): eigene Anträge */
function gsa_export(int $uid): array {
    $st = gsa_db()->prepare('SELECT kind, status, game, reason, tier, origin, note, decided_at, created FROM gsa_requests WHERE user_id = ? ORDER BY id'); $st->execute([$uid]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $o[] = ['kind' => $r['kind'], 'status' => $r['status'], 'game' => $r['game'], 'reason' => $r['reason'], 'tier' => $r['tier'], 'origin' => $r['origin'],
        'note' => $r['note'], 'created' => (int)$r['created'] ? date('c', (int)$r['created']) : '', 'decided' => (int)$r['decided_at'] ? date('c', (int)$r['decided_at']) : ''];
    return $o;
}
/** Konto gelöscht: Anträge löschen (Rolle verschwindet mit dem Konto; das Panel sperrt die Server, weil das Konto nicht mehr im Export steht) */
function gsa_delete_user(int $uid): void {
    gsa_db()->prepare('DELETE FROM gsa_requests WHERE user_id = ?')->execute([$uid]);
}
