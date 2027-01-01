<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Einzelne Rechte je Konto (Besitzerin): neben Rollen kann ein Konto ein einzelnes Recht direkt bekommen – nur GEBEN, nie verbieten.
 * Tabelle user_permissions (Migration 31). Eingerechnet wird an genau EINER Stelle: roles_perms_of() (inc/core/roles.php) – damit sehen
 * Sitzung (user_load), API (roles_user_permissions) und alle Module dasselbe. Ablauf wird beim Rechnen geprüft (abgelaufen wirkt sofort nicht
 * mehr, das Aufräumen ist nur Kosmetik + Protokoll). Unbekannte/entfernte Rechte werden ignoriert. „Ansicht als Rolle“ rechnet nie mit.
 *
 * Regeln (serverseitig, bei jeder Änderung): wie beim Vergeben von Rollenrechten (roles_can_grant: nur eigene Rechte, Besitzerinnen-/RootAdmin-
 * Rechte nur durch sie), nur an Konten unter dem eigenen Rang (roles_user_why), nie an sich selbst (außer Besitzerin/RootAdmin), nie in „Ansicht
 * als Rolle“, nur aus der Zentrale (nie API, Bot, App). Einzelrechte ändern den Rang nicht. Pflichten (GhostVPN-Pflicht) gibt es nur an Rollen.
 */

/** Höchstlänge der Notiz */
const UPERM_NOTE_MAX = 200;
/** Ablauf-Auswahl: Schlüssel => Beschriftung */
const UPERM_UNTIL = ['' => 'unbefristet', '1' => '1 Tag', '7' => '7 Tage', '30' => '30 Tage', 'date' => 'bis zum Datum'];
/**
 * Rechte, die KEINE Verwaltung sind (eigenes Konto, Dienste, Community). Alles, was NICHT hier steht, zählt als Verwaltungs-Recht und verlangt
 * bei einem Einzelrecht 2FA (Konto UND Anmeldung) – neue Rechte sind damit von selbst auf der strengen Seite (fail closed).
 */
const UPERM_PLAIN = ['vrcx.access', 'calendar.private', 'budget.access', 'con.access', 'community.use', 'push.use', 'contests.create', 'tutorials.write', 'market.submit', 'market.sell',
    'creator.page', 'posters.view', 'posters.upload', 'media.browse', 'ghostlinks.create', 'ghosttranslate.use', 'planer.use', 'search.use', 'media.dl_twitch', 'media.dl_youtube', 'media.webhook', 'panel.access', 'social.access', 'docs.access', 'cloud.access', 'pixelfed.access', 'chat.access', 'chat.create',
    'grauzone.gruppe',   // gibt allein nichts – die 2FA-Pflicht richtet sich nach dem jeweiligen Werkzeug
    'mail.send', 'mail.webmail', 'nsfw.view', 'nsfw.browse'];   // bewusst NICHT dabei: settings.nsfw (Schalter für alle Besucher), Darkroom/Ghost18 (verlangen ohnehin 2FA)

/** Darf dieses Recht überhaupt einzeln vergeben werden? (bekannt und ein Recht, keine Pflicht) */
function uperm_grantable(string $perm): bool { return isset(PERMISSIONS[$perm]) && $perm !== ROLE_VPN_PFLICHT; }

/** gültige (nicht abgelaufene, bekannte) Einzelrechte eines Kontos → [Recht, …]. Jeder Fehler → keine (fail closed). */
function uperm_active(int $uid): array {
    if ($uid <= 0) return [];
    try {
        $st = site_db()->prepare('SELECT permission FROM user_permissions WHERE user_id = ? AND (expires IS NULL OR expires > ?)');
        $st->execute([$uid, time()]);
        return array_values(array_filter(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN)), 'uperm_grantable'));
    } catch (Throwable $e) { error_log('uperm_active: ' . $e->getMessage()); return []; }
}

/** Grauzone (Besitzerin 2027-01-01): ohne Grauzonen-Gruppe fällt jedes Grauzonen-Werkzeug weg – die Zeilen bleiben gespeichert */
function uperm_gruppe_filter(array $perms): array {
    return in_array(ROLE_GREY_GROUP, $perms, true) ? $perms : array_values(array_diff($perms, ROLE_GREY_PERMS));
}
/**
 * Vergebene Einzelrechte, die für eine Zugangsentscheidung zählen (gültig + Grauzonen-Gruppe), ohne 2FA-Filter. JEDE Zugangsprüfung nimmt diese
 * oder uperm_effective(); uperm_active()/uperm_rows()/uperm_holders() nur für Anzeige, Verwaltung und Schutzregeln.
 */
function uperm_live(int $uid): array { return uperm_gruppe_filter(uperm_active($uid)); }

/** Für die Besitzerin: Konten mit vergebenen Grauzonen-Werkzeugen, aber ohne Gruppe → [user_id => [Recht, …]] */
function uperm_grey_waiting(): array {
    $in = array_flip(uperm_holders(ROLE_GREY_GROUP));
    $o = [];
    foreach (ROLE_GREY_PERMS as $p) if ($p !== ROLE_GREY_GROUP) foreach (uperm_holders($p) as $id) if (!isset($in[$id]) && $id !== roles_owner_id()) $o[$id][] = $p;
    ksort($o);
    return $o;
}

/**
 * Einzelrechte, die JETZT wirken: Verwaltungs-Rechte (uperm_needs_2fa) erst, wenn das Konto Zwei-Faktor eingerichtet hat – überall (Sitzung, API,
 * Abgleiche der Dienste). Die laufende Anmeldung prüft zusätzlich uperm_session_filter().
 */
function uperm_effective(int $uid): array {
    $all = uperm_live($uid);
    if (!array_filter($all, 'uperm_needs_2fa') || uperm_has_2fa($uid)) return $all;
    return array_values(array_filter($all, fn($p) => !uperm_needs_2fa($p)));
}
/** Hat das Konto einen zweiten Faktor? (frisch aus der Datenbank; Fehler → nein) */
function uperm_has_2fa(int $uid): bool {
    try {
        $st = site_db()->prepare('SELECT id, totp_secret FROM users WHERE id = ?'); $st->execute([$uid]); $u = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        return $u && function_exists('user_has_2fa') && user_has_2fa($u);
    } catch (Throwable $e) { return false; }
}
/**
 * Laufende Anmeldung (current_user): Verwaltungs-Einzelrechte zählen erst, wenn DIESE Anmeldung mit Zwei-Faktor bewiesen ist – auch wenn das Recht
 * erst während der Anmeldung vergeben wurde. Rechte aus Rollen, Besitzerin und RootAdmin bleiben unberührt.
 */
function uperm_session_filter(array $u): array {
    $all = uperm_effective((int)($u['id'] ?? 0));
    if (!array_filter($all, 'uperm_needs_2fa') || twofa_session_2fa($u)) return $u;
    $u['permissions'] = roles_perms_of((array)$u['roles'], $u, array_values(array_filter($all, fn($p) => !uperm_needs_2fa($p))))[0];
    return $u;
}

/** Zeilen eines Kontos für die Anzeige (nur gültige, bekannte Rechte), mit Name der vergebenden Person */
function uperm_rows(int $uid): array {
    $st = site_db()->prepare('SELECT p.*, g.username AS granter, g.display_name AS granter_name FROM user_permissions p LEFT JOIN users g ON g.id = p.granted_by
                              WHERE p.user_id = ? AND (p.expires IS NULL OR p.expires > ?) ORDER BY p.created, p.permission');
    $st->execute([$uid, time()]);
    return array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC), fn($r) => uperm_grantable((string)$r['permission'])));
}

/** eine gültige Zeile (oder null) */
function uperm_row(int $uid, string $perm): ?array {
    foreach (uperm_rows($uid) as $r) if ((string)$r['permission'] === $perm) return $r;
    return null;
}

/** Zahl gültiger Einzelrechte je Konto: user_id => n. Grauzonen-Rechte zählen nur für die Besitzerin mit ($viewer) – sonst verriete die Zahl sie */
function uperm_counts(?array $viewer = null): array {
    $grey = $viewer !== null && roles_is_real_owner($viewer);
    $st = site_db()->prepare('SELECT user_id, permission FROM user_permissions WHERE expires IS NULL OR expires > ?');
    $st->execute([time()]);
    $o = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (uperm_grantable((string)$r['permission']) && ($grey || !in_array((string)$r['permission'], ROLE_GREY_PERMS, true)) && ($viewer === null ? !in_array((string)$r['permission'], ROLE_HIDDEN_PERMS, true) : uperm_visible($viewer, (string)$r['permission']) || !in_array((string)$r['permission'], ROLE_HIDDEN_PERMS, true))) $o[(int)$r['user_id']] = ($o[(int)$r['user_id']] ?? 0) + 1;
    return $o;
}

/** Konten, die dieses Recht einzeln haben (gültig) → [user_id, …] */
function uperm_holders(string $perm): array {
    if (!uperm_grantable($perm)) return [];
    try {
        $st = site_db()->prepare('SELECT user_id FROM user_permissions WHERE permission = ? AND (expires IS NULL OR expires > ?) ORDER BY user_id');
        $st->execute([$perm, time()]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    } catch (Throwable $e) { return []; }
}

/** Zusatz für Zugangs-Karten („+ 2 einzeln“), '' ohne */
function uperm_extra_label(string $perm): string {
    $n = count(uperm_holders($perm));
    return $n ? '+ ' . $n . ' einzeln (Benutzer → Einzelne Rechte)' : '';
}

// ---------------------------------------------------------------- 2FA

/** Verlangt dieses Einzelrecht 2FA beim Anmelden? */
function uperm_needs_2fa(string $perm): bool { return !in_array($perm, UPERM_PLAIN, true) || in_array($perm, twofa_perms(), true); }

/**
 * 2FA-Stufe, die sich aus Einzelrechten ergibt: Verwaltungs-Recht → mindestens „login“ (wie eine neue Rolle, roles_new_twofa); hat eine normale
 * Rolle mit demselben Recht eine strengere Stufe, gilt die (sonst ließe sich die Stufe der Rolle über das Einzelrecht umgehen).
 */
function uperm_twofa_level(int $uid): string {
    $perms = array_values(array_filter(uperm_active($uid), 'uperm_needs_2fa'));
    if (!$perms) return 'aus';
    $best = 'login';
    $st = site_db()->prepare('SELECT DISTINCT r.* FROM roles r JOIN role_permissions p ON p.role_id = r.id WHERE r.is_system = 0 AND p.permission IN (' . implode(',', array_fill(0, count($perms), '?')) . ')');
    $st->execute($perms);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $l = twofa_role_level($r); if (TWOFA_RANK[$l] > TWOFA_RANK[$best]) $best = $l; }
    return $best;
}

// ---------------------------------------------------------------- Regeln

/** nur eigene Web-Anfragen der Zentrale: nie API/Admin-App/Bot */
function uperm_web(array $ctx): bool {
    return ($ctx['via'] ?? '') === 'web' && empty($GLOBALS['__log_admin_ctx']) && empty($GLOBALS['__vg_via_api']);
}

/**
 * Hat $actor das Recht selbst nur befristet (nur einzeln, mit Ablauf)? → Zeitpunkt, bis zu dem er es höchstens weitergeben darf; null = keine Grenze.
 * So lässt sich ein befristetes Recht nicht als unbefristetes weiterreichen.
 */
function uperm_actor_limit(array $actor, string $perm): ?int {
    $uid = (int)($actor['id'] ?? 0);
    if (roles_actor_all($actor) && !in_array($perm, array_merge(roles_owner_add_perms(), ROLE_ROOT_GRANT_PERMS), true)) return null;
    if (roles_is_owner($actor)) return null;
    $own = uperm_row($uid, $perm);
    if (!$own || $own['expires'] === null) return null;
    return in_array($perm, roles_perms_of(roles_user_rows($uid))[0], true) ? null : (int)$own['expires'];   // ohne $who = nur Rollen
}

/**
 * Rechte, die $actor in ROLLEN weitergeben darf (Rollenrechte setzen/kopieren, Rolle vergeben, Einladung, Registrierungs-Rolle): seine Rechte
 * ohne die, die er nur befristet einzeln hat – eine Rolle kennt keinen Ablauf. Besitzerin/RootAdmin/Systemrollen: unverändert.
 */
function uperm_role_perms(array $actor): array {
    $p = array_values((array)($actor['permissions'] ?? []));
    $uid = (int)($actor['id'] ?? 0);
    if ($uid <= 0 || !empty($actor['preview']) || roles_actor_all($actor)) return $p;
    $rows = uperm_rows($uid);
    if (!array_filter($rows, fn($r) => $r['expires'] !== null)) return $p;
    $keep = array_column(array_filter($rows, fn($r) => $r['expires'] === null), 'permission');
    return array_values(array_intersect($p, roles_perms_of(roles_user_rows($uid), ['id' => $uid, 'username' => (string)($actor['username'] ?? '')], $keep)[0]));
}

/** Grund-Prüfung für jede Änderung an den Einzelrechten von $target ('' = erlaubt) */
function uperm_base_why(array $actor, array $target, string $perm, array $ctx): string {
    if (empty($actor['id'])) return 'Bitte anmelden.';
    if (!empty($actor['preview'])) return 'Nicht während „Ansicht als Rolle“.';
    if (!uperm_web($ctx)) return 'Einzelne Rechte gibt es nur in der Zentrale – nie über App, API oder Bot.';
    if (!roles_is_owner($actor) && !in_array('roles.manage', (array)($actor['permissions'] ?? []), true)) return 'Dafür fehlt das Recht „Rollen verwalten“.';
    if ((int)$target['id'] === (int)$actor['id']) { if (!roles_is_owner($actor)) return 'Die eigenen Rechte ändert man nicht selbst.'; }
    elseif ($w = roles_user_why($actor, $target)) return $w;
    if ($perm === ROLE_VPN_PFLICHT) return 'Die GhostVPN-Pflicht ist eine Pflicht, kein Recht – sie gibt es nur an Rollen.';
    // unbekannte und unsichtbare Grauzonen-Rechte beantworten sich gleich – sonst ließe sich erfragen, dass es sie gibt
    if (!isset(PERMISSIONS[$perm]) || (in_array($perm, roles_secret_perms(), true) && !uperm_visible($actor, $perm))) return 'Dieses Recht gibt es nicht.';
    if (in_array($perm, ROLE_ROOT_GRANT_PERMS, true) && !roles_root_grant_ok($actor)) return 'Dieses Recht vergibt und entzieht nur RootAdmin.';
    if ($perm === 'labels.flausch' && !roles_is_real_owner($actor)) return 'Dieses Recht vergibt nur die Besitzerin.';
    if (!roles_can_grant($actor, $perm)) return in_array($perm, roles_owner_add_perms(), true) ? 'Dieses Recht vergibt nur die Besitzerin.' : 'Dieses Recht hast du selbst nicht – du kannst es nicht vergeben.';
    return '';
}

/**
 * Zugangsdaten eines fremden Kontos setzen (neues Passwort, Zwei-Faktor zurücksetzen): '' = erlaubt. Einzelrechte ändern den Rang nicht – darum hier
 * eigens: hat das Konto einzeln Verwaltungs-Rechte, die $actor nicht hat, geht das nur für Besitzerin/RootAdmin.
 */
function uperm_takeover_why(array $actor, array $target): string {
    if ((int)($target['id'] ?? 0) === (int)($actor['id'] ?? -1)) return '';
    $active = uperm_active((int)$target['id']);
    // nur einzeln vergebbare Rechte (GhostSearch): per neuem Passwort übernähme sonst jemand die Freigabe – nur die Besitzerin selbst
    if (array_intersect($active, ROLE_GREY_PERMS) && !roles_is_real_owner($actor)) return 'Zugangsdaten dieses Kontos ändert nur die Besitzerin („Neues Passwort senden“ geht).';
    if (roles_is_owner($actor)) return '';
    $xs = array_filter($active, 'uperm_needs_2fa');
    return array_diff($xs, (array)($actor['permissions'] ?? [])) ? 'Zugangsdaten dieses Kontos ändern nur Besitzerin und RootAdmin („Neues Passwort senden“ geht).' : '';
}

/** Ablauf aus dem Formular → Zeitstempel oder null (unbefristet) */
function uperm_until(string $kind, string $date = ''): ?int {
    if ($kind === '') return null;
    if (in_array($kind, ['1', '7', '30'], true)) return time() + (int)$kind * 86400;
    if ($kind === 'date' && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        $ts = mktime(23, 59, 59, (int)$m[2], (int)$m[3], (int)$m[1]);
        if ($ts > time()) return $ts;
        throw new RoleDenied('Das Ablaufdatum liegt in der Vergangenheit.');
    }
    throw new RoleDenied('Bitte einen gültigen Ablauf wählen.');
}

/** 18+-Recht? (Name und Vergabe nur für Personen sichtbar, die es vergeben können oder selbst haben) */
function uperm_is_adult(string $perm): bool { return in_array($perm, ROLE_NSFW_PERMS, true) || perm_meta($perm)[0] === 'adult'; }
function uperm_visible(array $actor, string $perm): bool {
    if (in_array($perm, ROLE_GREY_PERMS, true)) return roles_is_real_owner($actor);   // GhostSearch: für alle anderen unsichtbar
    if (in_array($perm, ROLE_HIDDEN_PERMS, true)) return roles_is_owner($actor) || in_array($perm, (array)($actor['permissions'] ?? []), true);
    return !uperm_is_adult($perm) || roles_can_grant($actor, $perm) || in_array($perm, (array)($actor['permissions'] ?? []), true);
}
/** Protokoll. 18+-Rechte mit Personenbezug wie alle 18+-Vorgänge: Einzelheiten nur im maskierten 18+-Bereich (log_record_nsfw), sonst „🔞 ***“. */
function uperm_audit(string $action, string $who, string $perm, string $detail, ?array $actor, string $result = 'ok'): void {
    // Grauzonen-Rechte (ROLE_GREY_PERMS) sind für andere unsichtbar: in den allgemeinen Protokollen steht nur „Einzelrecht geändert“
    // (ohne Konto und Recht), die Einzelheiten nur in der eigenen Liste der Besitzerin.
    if (in_array($perm, roles_secret_perms(), true)) {
        uperm_grey_logged($action, $who, $detail, (string)($actor['username'] ?? ''), $result);
        audit('Einzelrecht geändert', '', 'security', $actor);
        return;
    }
    if (!uperm_is_adult($perm)) { audit($action, $who . ' · ' . $detail, 'security', $actor); return; }
    try {
        require_once __DIR__ . '/logs.php';
        log_record_nsfw($action, ['actor_id' => isset($actor['id']) ? (int)$actor['id'] : null, 'actor' => (string)($actor['username'] ?? ''), 'target' => $who, 'detail' => $detail, 'level' => 'security', 'result' => $result]);
    } catch (Throwable $e) { error_log('uperm_audit: ' . get_class($e)); }
}
/** Einzelheiten zu Grauzonen-Rechten – nur die Besitzerin sieht sie (Zentrale → Benutzer) */
function uperm_grey_log(): array {
    $j = json_decode(setting('uperm_grau_log', '[]'), true);
    return is_array($j) ? $j : [];
}
function uperm_grey_logged(string $action, string $who, string $detail, string $actor, string $result): void {
    try {
        $l = uperm_grey_log();
        $id = function (string $name): int {
            if ($name === '') return 0;
            $st = site_db()->prepare('SELECT id FROM users WHERE username = ?'); $st->execute([$name]); $v = (int)$st->fetchColumn(); $st->closeCursor();
            return $v;
        };
        array_unshift($l, ['at' => time(), 'was' => $action, 'wen' => $who, 'wen_id' => $id(ltrim($who, '@')), 'detail' => mb_substr($detail, 0, 200), 'von' => $actor, 'von_id' => $id($actor), 'ergebnis' => $result]);
        set_setting('uperm_grau_log', (string)json_encode(array_slice($l, 0, 200), JSON_UNESCAPED_UNICODE));
    } catch (Throwable $e) { error_log('uperm_grey_logged: ' . get_class($e)); }
}
/** Konto wird gelöscht: seine Einträge in dieser Liste entfernen, seinen Namen als Auslöser ersetzen */
function uperm_grey_forget(int $uid, array $names, string $pseudonym): void {
    $all = uperm_grey_log();
    if (!$all) return;
    $names = array_map('mb_strtolower', array_filter(array_map('strval', $names), 'strlen'));
    $same = fn(int $id, string $name) => $id > 0 ? $id === $uid : in_array(mb_strtolower(ltrim($name, '@')), $names, true);
    $out = [];
    foreach ($all as $x) {
        if ($same((int)($x['wen_id'] ?? 0), (string)($x['wen'] ?? ''))) continue;
        if ($same((int)($x['von_id'] ?? 0), (string)($x['von'] ?? ''))) { $x['von'] = $pseudonym; $x['von_id'] = 0; }
        $out[] = $x;
    }
    if ($out !== $all) set_setting('uperm_grau_log', (string)json_encode($out, JSON_UNESCAPED_UNICODE));
}
/** Ablehnen + protokollieren (18+-Rechte maskiert) */
function uperm_deny(array $actor, string $who, string $perm, string $what, string $msg): void {
    uperm_audit('Einzelrecht verweigert', $who, $perm, $what . ' ' . mb_substr($perm, 0, 60) . ' – ' . $msg, $actor, 'abgelehnt');
    throw new RoleDenied($msg);
}

/** nach jeder Änderung: dieselben Folgen wie bei Rollen (Marktplatz, GhostSocials) */
function uperm_followup(int $uid, string $perm): void {
    if (in_array($perm, ['market.sell', 'market.manage'], true)) roles_market_recheck([$uid]);
    // GhostSearch: offene Such-Sitzungen sofort beenden
    if ($perm === 'search.use' && !in_array($perm, uperm_live($uid), true)) {
        try { require_once APP_ROOT . '/inc/modules/ghostsearch.php'; gs_revoke_user($uid); } catch (Throwable $e) { error_log('uperm_followup: ' . get_class($e)); }
    }
    // Austritt/Ablauf der Grauzonen-Gruppe: dieselben Folgen wie beim Entzug jedes betroffenen Werkzeugs
    if ($perm === ROLE_GREY_GROUP) foreach (array_diff(array_intersect(uperm_active($uid), ROLE_GREY_PERMS), [ROLE_GREY_GROUP]) as $p) uperm_followup($uid, $p);
    // Entzug/Ablauf: Wartendes sofort beenden (die Aufgabe prüft das Recht zusätzlich vor jeder Nachricht)
    if ($perm === 'media.webhook' && !in_array($perm, uperm_live($uid), true)) {
        try { require_once APP_ROOT . '/inc/modules/medien_webhook.php'; if (!mwh_may(user_load($uid))) mwh_stop_user($uid); } catch (Throwable $e) { error_log('uperm_followup: ' . get_class($e)); }
    }
    try { require_once APP_ROOT . '/inc/modules/sozapi.php'; sozapi_user_changed($uid, 'roles'); } catch (Throwable $e) { /* optional – der Abgleich holt es nach */ }
}

/** Recht geben (oder Ablauf/Notiz eines vorhandenen ändern). $until: Zeitstempel oder null = unbefristet */
function uperm_grant(array $actor, int $uid, string $perm, ?int $until, string $note, array $ctx): string {
    $t = user_load($uid);
    if (!$t) throw new RoleDenied('Konto nicht gefunden.');
    $who = '@' . $t['username'];
    if ($w = uperm_base_why($actor, $t, $perm, $ctx)) uperm_deny($actor, $who, $perm, 'geben:', $w);
    if ($until !== null && $until <= time()) throw new RoleDenied('Das Ablaufdatum liegt in der Vergangenheit.');
    $limit = uperm_actor_limit($actor, $perm);
    if ($limit !== null && ($until === null || $until > $limit)) uperm_deny($actor, $who, $perm, 'geben:', 'Du hast dieses Recht selbst nur bis ' . date('d.m.Y H:i', $limit) . ' – länger kannst du es nicht vergeben.');
    $note = mb_substr(trim(preg_replace('/[\x00-\x1f]+/u', ' ', $note) ?? ''), 0, UPERM_NOTE_MAX);
    $old = uperm_row($uid, $perm);
    $till = fn(?int $x) => $x !== null ? 'bis ' . date('d.m.Y H:i', $x) : 'unbefristet';
    $db = site_db();
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM user_permissions WHERE user_id = ? AND permission = ?')->execute([$uid, $perm]);
        $db->prepare('INSERT INTO user_permissions (user_id, permission, granted_by, note, created, expires) VALUES (?, ?, ?, ?, ?, ?)')
           ->execute([$uid, $perm, (int)$actor['id'], $note, time(), $until]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    uperm_followup($uid, $perm);
    // Die Notiz selbst steht nur beim Recht (roles.manage) – das Protokoll sehen mehr Personen und es wird nicht gelöscht
    uperm_audit($old ? 'Einzelrecht geändert' : 'Einzelrecht vergeben', $who, $perm, '+' . $perm . ' · ' . $till($until) . ($old ? ' (vorher ' . $till($old['expires'] === null ? null : (int)$old['expires']) . ')' : '') . ($note !== '' ? ' · mit Notiz' : ''), $actor);
    $wartet = $perm !== ROLE_GREY_GROUP && in_array($perm, ROLE_GREY_PERMS, true) && $uid !== roles_owner_id() && !in_array(ROLE_GREY_GROUP, uperm_active($uid), true);
    return 'Recht „' . (ROLE_PERM_TITLES[$perm] ?? $perm) . '“ an ' . user_label($t) . ' vergeben.' . ($wartet ? ' Es wirkt erst mit der Grauzonen-Gruppe.' : '');
}

/** Recht entfernen. Wie beim Entziehen einer Rolle mit Rechten: fremde Sitzungen enden sofort. */
function uperm_revoke(array $actor, int $uid, string $perm, array $ctx): string {
    $t = user_load($uid);
    if (!$t) throw new RoleDenied('Konto nicht gefunden.');
    $who = '@' . $t['username'];
    if ($w = uperm_base_why($actor, $t, $perm, $ctx)) uperm_deny($actor, $who, $perm, 'entfernen:', $w);
    $st = site_db()->prepare('DELETE FROM user_permissions WHERE user_id = ? AND permission = ?'); $st->execute([$uid, $perm]);
    if (!$st->rowCount()) throw new RoleDenied('Dieses Konto hat das Recht nicht einzeln.');
    if ((int)$t['id'] !== (int)$actor['id']) user_bump_sessions($uid, true);
    uperm_followup($uid, $perm);
    uperm_audit('Einzelrecht entfernt', $who, $perm, '−' . $perm, $actor);
    return 'Recht „' . (ROLE_PERM_TITLES[$perm] ?? $perm) . '“ von ' . user_label($t) . ' entfernt.';
}

/** Abgelaufene Zeilen wegräumen und protokollieren (Aufgabe „roles“) → Anzahl. Wirkung hatten sie schon nicht mehr. */
function uperm_cleanup(): int {
    $db = site_db(); $now = time(); $n = 0;
    $st = $db->prepare('SELECT p.user_id, p.permission, p.expires, u.username FROM user_permissions p LEFT JOIN users u ON u.id = p.user_id WHERE p.expires IS NOT NULL AND p.expires <= ?');
    $st->execute([$now]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $del = $db->prepare('DELETE FROM user_permissions WHERE user_id = ? AND permission = ? AND expires <= ?');
        $del->execute([(int)$r['user_id'], (string)$r['permission'], $now]);
        if (!$del->rowCount()) continue;
        $n++;
        uperm_followup((int)$r['user_id'], (string)$r['permission']);
        uperm_audit('Einzelrecht abgelaufen', '@' . (string)($r['username'] ?? '#' . $r['user_id']), (string)$r['permission'], '−' . $r['permission'], ['id' => null, 'username' => 'system']);
    }
    if ($n) { try { require_once APP_ROOT . '/inc/modules/admindev.php'; adm_sweep('Einzelrecht abgelaufen'); } catch (Throwable $e) { /* ohne Admin-Geräte */ } }
    return $n;
}
