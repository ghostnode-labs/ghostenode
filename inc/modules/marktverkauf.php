<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Verkaufsrecht im Marktplatz (Besitzerin 2026-12-20): das VRChat-Abzeichen „Verkäufer in der Creator-Economy“ (Creator Economy Seller)
 * auf dem verbundenen, geprüften VRChat-Konto gibt AUTOMATISCH NUR das Recht „market.sell“ (Im Marktplatz verkaufen) – nie die VIP-Rolle.
 *
 *  - Recht: market.sell (inc/core/site.php), vergeben über die verwaltete Rolle „markt_verkaeufer“ (wie gsantrag.php: wird beim ersten Bedarf
 *    additiv angelegt, trägt NUR market.sell). Abgleich beim Login und in der stündlichen Aufgabe „roles“ (roles_managed_state/roles_sync_managed,
 *    inc/core/roles.php) + sofort nach jedem VRChat-Abgleich (msl_apply). Ein MANUELLES Recht (jede andere Rolle mit market.sell, vom Team
 *    vergeben) ist unabhängig: die automatische Rolle entzieht nur sich selbst, nie ein manuelles Recht.
 *  - Erkennung: NUR aus VRChat-Daten, die die Webseite ohnehin abruft (vrc_sync → /auth/user des Kontos selbst; nx_vrc_user → Profil über das
 *    Dienst-Konto). Keine neuen Aufrufe, kein Passwort. Gespeichert wird nur „Abzeichen ja/nein“ + Zeit + VRChat-ID (Tabelle mkt_seller_badge).
 *    Zählt nur, wenn die VRChat-ID des Datensatzes zur verbundenen ID dieses Kontos passt (Anmeldung mit VRChat = Nachweis, dass es seins ist).
 *    Ohne verbundenes Konto, nach dem Trennen oder bei anderer ID → kein Recht. Fehlt „badges“ in der Antwort, ändert sich nichts (kein Raten).
 *  - Abzeichen-Format (Quelle: VRChat-API-Dokumentation der Community, https://vrchat.community – Objekt „Badge“: badgeId, badgeName,
 *    badgeDescription, badgeImageUrl, showcased, hidden; Name laut VRChat-Wiki https://wiki.vrchat.com/wiki/Badges „Creator Economy Seller“):
 *    UNSICHER – die genaue badgeId ist nicht belegt. Darum: Einstellung „mkt_seller_badges“ (Komma-Liste aus badgeId, Tag oder Namen, genau, ohne
 *    Groß/Klein) und als Standard ein Namens-Muster (Abzeichen-NAME enthält „Creator Economy“ und „Seller“/„Verkäufer“; Tags zählen nur als system_… bzw. admin_…). Die echte ID bitte in der Admin-Karte eintragen.
 *  - Entzug: verschwindet das Abzeichen (oder wird das Konto getrennt), fällt die Rolle weg; die Verkaufs-Angebote (mkt_assets.for_sale) des Kontos
 *    werden ausgeblendet (sell_hidden = 1), NICHT gelöscht, und kommen mit dem Recht zurück. Alles im Prüfprotokoll (audit).
 *  - Nicht angetastet: Besitzerin/RootAdmin (alle Rechte über ihren Status), VIP (vip.manage), Verified 18+.
 */
require_once __DIR__ . '/market2.php';

const MSL_ROLE_SLUG = 'markt_verkaeufer';
const MSL_ROLE_PERMS = ['market.sell'];
/** Verfall: ist die letzte Prüfung des Abzeichens (mkt_seller_badge.checked) älter, ruht das automatische Recht – der nächste erfolgreiche vrc_sync bringt es zurück */
const MSL_MAX_AGE_DAYS = 30;
const MSL_SYS = ['id' => null, 'username' => 'system'];

function msl_badge_setting(): array {
    return array_values(array_filter(array_map(fn($x) => mb_strtolower(trim($x)), explode(',', (string)setting('mkt_seller_badges', ''))), fn($x) => $x !== ''));
}
/** Kennungen, die als VRChat-Tag zählen dürfen: nur die, die VRChat selbst vergibt (system_*, admin_*) – nie z. B. language_*, die man selbst setzt */
function msl_badge_tag_ids(): array {
    return array_values(array_filter(msl_badge_setting(), fn($x) => str_starts_with($x, 'system_') || str_starts_with($x, 'admin_')));
}
/** Steht das Verkäufer-Abzeichen in diesen VRChat-Daten? $u = Antwort von VRChat (mit „badges“ und/oder „tags“). null = Antwort enthält keine Abzeichen-Angabe */
function msl_badge_present(array $u): ?bool {
    if (!array_key_exists('badges', $u) || !is_array($u['badges'])) {
        // ohne Abzeichen-Liste nur Tags prüfen, und nur, wenn welche konfiguriert sind
        $ids = msl_badge_tag_ids();
        if (!$ids || !is_array($u['tags'] ?? null)) return null;
        foreach ($u['tags'] as $t) if (in_array(mb_strtolower((string)$t), $ids, true)) return true;
        return null;
    }
    $ids = msl_badge_setting();
    foreach ($u['badges'] as $b) {
        if (!is_array($b)) continue;
        $id = mb_strtolower((string)($b['badgeId'] ?? '')); $name = (string)($b['badgeName'] ?? ''); $desc = (string)($b['badgeDescription'] ?? '');
        if ($ids && (in_array($id, $ids, true) || in_array(mb_strtolower($name), $ids, true))) return true;
        // Standard-Muster nur über den NAMEN (von VRChat vergeben); die Beschreibung zählt nicht – sie könnte bei anderen Abzeichen beide Wörter enthalten
        if (!$ids && preg_match('/creator[\s_-]*economy/iu', $name) && preg_match('/seller|verk(?:ä|ae)ufer/iu', $name)) return true;
    }
    if (($tids = msl_badge_tag_ids()) && is_array($u['tags'] ?? null)) foreach ($u['tags'] as $t) if (in_array(mb_strtolower((string)$t), $tids, true)) return true;
    return false;
}
/** Ergebnis festhalten (nur wenn die Antwort wirklich eine Abzeichen-Angabe enthielt) und die Rolle sofort angleichen */
function msl_record(int $uid, string $vrcId, array $u, bool $positiveOnly = false): void {
    $has = msl_badge_present($u);
    if ($has === null || $uid <= 0) return;
    if ($positiveOnly && !$has) return;   // öffentliches Profil (/users/{id}) zeigt Abzeichen evtl. nicht (verborgen): nie „nein“ daraus – ein „nein“ kommt nur aus /auth/user (vrc_sync) oder durch Trennen
    mkt_schema();
    $db = mkt_db(); $vrcId = strtolower($vrcId);
    $st = $db->prepare('SELECT has_badge FROM mkt_seller_badge WHERE user_id = ?'); $st->execute([$uid]); $prev = $st->fetchColumn(); $st->closeCursor();
    if ($prev === false) $db->prepare('INSERT INTO mkt_seller_badge (user_id, vrc_id, has_badge, checked) VALUES (?, ?, ?, ?)')->execute([$uid, $vrcId, $has ? 1 : 0, time()]);
    else $db->prepare('UPDATE mkt_seller_badge SET vrc_id = ?, has_badge = ?, checked = ? WHERE user_id = ?')->execute([$vrcId, $has ? 1 : 0, time(), $uid]);
    msl_apply($uid);
}
/** Aus einem Profil über die VRChat-ID (nx_vrc_user): alle Konten, die genau diese ID verbunden haben */
function msl_record_for_vrc(string $vrcId, array $u): void {
    try {
        require_once __DIR__ . '/vrchat.php';
        // nur Konten mit gültiger VRChat-Sitzung: bei abgelaufener ruht das Verkaufsrecht bis zur Neuanmeldung
        foreach (vrc_users_for($vrcId) as $uid) if (vrc_session_ok(vrc_account((int)$uid))) msl_record((int)$uid, $vrcId, $u, true);   // nur „vorhanden“, nie „nein“
    } catch (Throwable $e) { error_log('msl_record_for_vrc: ' . $e->getMessage()); }
}
/** Soll-Stand für roles_managed_state: true/false, null = nicht lesbar (dann nichts ändern) */
function msl_role_state(int $uid): ?bool {
    try {
        if (!msl_role_ok()) return null;
        require_once __DIR__ . '/me.php';
        $vrc = me_vrc($uid);
        if (!$vrc) return false;   // nicht verbunden (oder getrennt) → kein automatisches Recht
        mkt_schema();
        $st = mkt_db()->prepare('SELECT vrc_id, has_badge, checked FROM mkt_seller_badge WHERE user_id = ?'); $st->execute([$uid]); $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        return $r && (int)$r['has_badge'] === 1 && strtolower((string)$r['vrc_id']) === strtolower((string)$vrc['id']) && !msl_expired((int)$r['checked']);
    } catch (Throwable $e) { return null; }
}
function msl_expired(int $checked): bool { return time() - $checked > MSL_MAX_AGE_DAYS * 86400; }
/** Ruht das automatische Recht nur wegen veralteter Prüfung? (Abzeichen war da, ID passt, Prüfung zu alt) – für den Hinweis */
function msl_stale(int $uid): bool {
    try {
        require_once __DIR__ . '/me.php';
        $vrc = me_vrc($uid); if (!$vrc) return false;
        mkt_schema();
        $st = mkt_db()->prepare('SELECT vrc_id, has_badge, checked FROM mkt_seller_badge WHERE user_id = ?'); $st->execute([$uid]); $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        return $r && (int)$r['has_badge'] === 1 && strtolower((string)$r['vrc_id']) === strtolower((string)$vrc['id']) && msl_expired((int)$r['checked']);
    } catch (Throwable $e) { return false; }
}
/** Nach jedem Trennen/Löschen der VRChat-Verbindung: Abzeichen-Zeile weg, Rolle entziehen, Angebote angleichen */
function msl_forget_user(int $uid): void {
    mkt_schema();
    mkt_db()->prepare('DELETE FROM mkt_seller_badge WHERE user_id = ?')->execute([$uid]);
    msl_apply($uid);
    msl_enforce($uid);   // auch wenn die Rolle nie existierte
}
function msl_role(bool $create = true): ?array {
    $r = role_by_slug(MSL_ROLE_SLUG);
    if ($r || !$create) return $r ?: null;
    $db = site_db();
    $name = 'Verkäufer';
    $st = $db->prepare('SELECT id FROM roles WHERE name = ?'); $st->execute([$name]);
    if ($st->fetchColumn()) $name .= ' ' . substr(bin2hex(random_bytes(2)), 0, 4);
    $st->closeCursor();
    $db->prepare('INSERT INTO roles (name, description, color, is_system, icon, kind, slug, hoist) VALUES (?, ?, ?, 0, ?, ?, ?, 0)')
        ->execute([$name, 'Wird automatisch vergeben: VRChat-Abzeichen „Verkäufer in der Creator-Economy“ auf dem verbundenen VRChat-Konto. Gibt nur das Recht, im Marktplatz zu verkaufen.', '#f3c262', '🛒', 'verwaltet', MSL_ROLE_SLUG]);
    $rid = (int)$db->lastInsertId();
    foreach (MSL_ROLE_PERMS as $p) $db->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, $p]);
    audit('Rolle angelegt', $name . ' (verwaltet, Recht market.sell) für das VRChat-Abzeichen Verkäufer in der Creator-Economy', 'info', MSL_SYS);
    return role_by_slug(MSL_ROLE_SLUG);
}
/** Trägt die Rolle nur das erlaubte Recht? (sonst vergibt das Abzeichen sie nie – kein Aufweiten, z. B. um VIP) */
function msl_role_ok(?array $r = null): bool {
    $r = $r ?? msl_role(false);
    return !$r || !array_diff(role_permissions((int)$r['id']), MSL_ROLE_PERMS);
}
/** Rolle des Kontos jetzt angleichen (zusätzlich zu Login + Aufgabe „roles“) und die Angebote anpassen */
function msl_apply(int $uid): void {
    $on = msl_role_state($uid);
    if ($on === null) return;
    $r = msl_role($on);
    if (!$r || !msl_role_ok($r)) return;
    $db = site_db();
    $st = $db->prepare('SELECT 1 FROM user_roles WHERE user_id = ? AND role_id = ?'); $st->execute([$uid, (int)$r['id']]);
    $has = (bool)$st->fetchColumn(); $st->closeCursor();
    if ($on && !$has) {
        $db->prepare('INSERT OR IGNORE INTO user_roles (user_id, role_id) VALUES (?, ?)')->execute([$uid, (int)$r['id']]);
        roles_sync_compat($uid); user_bump_sessions($uid, true);
        audit('Verkaufsrecht automatisch vergeben', 'Konto #' . $uid . ' – VRChat-Abzeichen „Verkäufer in der Creator-Economy“ erkannt', 'info', MSL_SYS);
    } elseif (!$on && $has) {
        $db->prepare('DELETE FROM user_roles WHERE user_id = ? AND role_id = ?')->execute([$uid, (int)$r['id']]);
        roles_sync_compat($uid); user_bump_sessions($uid, true);
        audit('Verkaufsrecht automatisch entzogen', 'Konto #' . $uid . ' – VRChat-Abzeichen nicht mehr vorhanden oder Konto nicht mehr verbunden (manuelles Recht bleibt)', 'info', MSL_SYS);
    }
    msl_enforce($uid);
}
/** Verkaufs-Angebote an das tatsächliche Recht (egal ob automatisch oder manuell) anpassen: ohne Recht ausblenden, mit Recht wieder zeigen. Nichts wird gelöscht. */
function msl_enforce(int $uid): int {
    mkt_schema();
    $db = mkt_db();
    $pm = roles_user_permissions($uid);
    $can = in_array('market.sell', $pm, true) || in_array('market.manage', $pm, true);
    if ($can) {
        $q = $db->prepare('UPDATE mkt_assets SET sell_hidden = 0 WHERE owner = ? AND sell_hidden = 1'); $q->execute([$uid]);
        if ($q->rowCount() > 0) audit('Angebote wieder sichtbar', 'Konto #' . $uid . ' – ' . $q->rowCount() . ' Angebot(e), Verkaufsrecht wieder da', 'info', MSL_SYS);
        return 0;
    }
    $q = $db->prepare('UPDATE mkt_assets SET sell_hidden = 1 WHERE owner = ? AND for_sale = 1 AND sell_hidden = 0'); $q->execute([$uid]);
    $n = $q->rowCount();
    if ($n > 0) audit('Verkaufs-Angebote ausgeblendet', 'Konto #' . $uid . ' – ' . $n . ' Angebot(e), Verkaufsrecht fehlt (nicht gelöscht)', 'info', MSL_SYS);
    return $n;
}
/** Quelle des Rechts: 'auto' (VRChat-Abzeichen), 'manuell' (andere Rolle) oder 'beides' / '' */
function msl_source(int $uid): string {
    $auto = false; $manual = false;
    foreach (roles_user_rows($uid) as $r) {
        $has = in_array('market.sell', role_permissions((int)$r['id']), true);
        if ((string)($r['slug'] ?? '') === MSL_ROLE_SLUG) $auto = true;
        elseif ($has) $manual = true;
    }
    if (in_array('market.sell', uperm_active($uid), true)) $manual = true;
    return $auto && $manual ? 'beides' : ($auto ? 'auto' : ($manual ? 'manuell' : ''));
}
const MSL_SOURCE_LABEL = ['auto' => 'automatisch (VRChat-Abzeichen)', 'manuell' => 'manuell', 'beides' => 'automatisch (VRChat-Abzeichen) + manuell'];
/** Alle Konten mit Verkaufsrecht über Rollen oder einzeln (ohne RootAdmin-Status) → [user_id, name, Quelle] für die Admin-Karte */
function msl_list(): array {
    $db = site_db();
    $rows = $db->query("SELECT DISTINCT u.id, u.username FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN role_permissions rp ON rp.role_id = ur.role_id WHERE rp.permission = 'market.sell' ORDER BY u.username")->fetchAll(PDO::FETCH_ASSOC);
    $have = array_flip(array_map(fn($r) => (int)$r['id'], $rows));
    foreach (uperm_holders('market.sell') as $id) if (!isset($have[$id]) && ($a = user_load($id))) $rows[] = ['id' => $id, 'username' => $a['username']];
    usort($rows, fn($a, $b) => strcasecmp((string)$a['username'], (string)$b['username']));
    $out = [];
    $ck = [];
    foreach ($db->query('SELECT user_id, checked FROM mkt_seller_badge')->fetchAll(PDO::FETCH_ASSOC) as $c) $ck[(int)$c['user_id']] = (int)$c['checked'];
    foreach ($rows as $r) $out[] = ['id' => (int)$r['id'], 'name' => (string)$r['username'], 'source' => msl_source((int)$r['id']), 'checked' => $ck[(int)$r['id']] ?? 0];
    return $out;
}
/** Kurzer Hinweis für „Mein Bereich“/Asset-Sammlung (deutsch) */
function msl_hint(int $uid, bool $canSell): string {
    if ($canSell) {
        $s = msl_source($uid);
        return 'Du darfst im Marktplatz verkaufen' . ($s !== '' ? ' – ' . MSL_SOURCE_LABEL[$s] : '') . '. Verkaufs-Angebote haben beim Eintragen den Haken „Verkaufs-Angebot“.';
    }
    if (msl_stale($uid)) return 'Verkaufsrecht ruht – bitte VRChat in Nexus Web einmal neu abgleichen (die letzte Prüfung deines Abzeichens ist älter als ' . MSL_MAX_AGE_DAYS . ' Tage). Deine Verkaufs-Angebote sind solange ausgeblendet, nichts ist gelöscht.';
    return 'Verkaufen im Marktplatz: Das Recht bekommst du automatisch, wenn dein verbundenes VRChat-Konto das Abzeichen „Verkäufer in der Creator-Economy“ trägt (nach dem nächsten VRChat-Abgleich), oder vom Team. Es hat nichts mit VIP zu tun.';
}
