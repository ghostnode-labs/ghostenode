<?php
/**
 * Admin Core – Nexus-Bereiche (eingebunden in admin.php, Recht „admin.access“):
 *   nx_accounts  🪪 Nexus-Konten (Konten, Verified 18+, Geräte, Sperren, VRChat-Konto für die 18+-Prüfung, doppelte VRChat-Verbindungen)
 *   nx_warn      ⚠ Warnliste (Meldungen bearbeiten/löschen, Einsprüche, Einstellungen, Protokoll)
 *   nx_comm      🛡 Community-Moderation (Meldungen, wartende Beiträge, NSFW-Bilder, Sanktionen)
 *   nx_chat      💬 Chat-Geräte (nur öffentliche Schlüssel/Zähler – Nachrichten sind Ende-zu-Ende-verschlüsselt)
 *   (9.0: 🔑 Lizenzen & Tags liegt jetzt in inc/admin/lic_tab.php, Recht licenses.manage)
 */
require_once __DIR__ . '/../modules/nexuscomm.php';   // lädt auch nexusacct + nexuswarn
require_once __DIR__ . '/nexus_cadm.php';   // 5.1: Community-Verwaltung
require_once __DIR__ . '/../modules/nexuslic.php';
require_once __DIR__ . '/../modules/nexuspulse.php';
require_once __DIR__ . '/../modules/age18acc.php';   // 🔞 Verified 18+ manuell am Webseiten-Konto ohne Nexus   // 9.6: Subreddit-Liste   // 5.6: Lizenzen 2.0

const NX_ADMIN_TABS = [
    'nx_accounts' => ['🪪', 'Nexus-Konten', 'admin.access'],
    'nx_warn'     => ['⚠️', 'Nexus-Warnliste', 'admin.access'],
    'nx_comm'     => ['🫂', 'Community-Moderation', 'admin.access'],
    'nx_cadm'     => ['🗂️', 'Community-Verwaltung', 'nexus.community'],
    'nx_chat'     => ['💬', 'Nexus-Chat', 'admin.access'],
];

/** POST-Aktionen „nx_…“ → Meldung (Fehler als InvalidArgumentException, wie in admin.php üblich) */
function admin_nexus_post(string $act, array $in): string {
    $actor = 'web:' . user_label();
    $id = nx_cid_norm((string)($in['vrc_id'] ?? ''));
    try {
        switch ($act) {
            // --- Konten ---
            case 'nx_service': set_setting('nexus_service_uid', (string)(int)($in['uid'] ?? 0)); audit('Nexus: VRChat-Konto für die 18+-Prüfung', (string)(int)($in['uid'] ?? 0)); return 'Gespeichert.';
            case 'nx_vrc_unlink': return admin_nexus_vrc_unlink(current_user(), $in);
            case 'nx_ban': case 'nx_unban':
                require_once __DIR__ . '/../modules/nexuscomm.php';
                $via = '';
                try { [$id, $via] = nc_resolve_target((string)($in['vrc_id'] ?? '')); } catch (NcError $e) { throw new InvalidArgumentException($e->getMessage()); }   // Kennung oder @Benutzername
                if (!nx_cid_ok($id)) throw new InvalidArgumentException('Ungültige VRChat-User-ID.');
                // Review 2026-12-19: immer alle Kennungen der Person (nx_auth prüft ohnehin über alle – sonst hebt „entsperren“ über eine Kennung nichts auf).
                // Schutz über jede Kennung: nie die Besitzerin, nie man selbst, Webseiten-Konten nur mit niedrigerer Rolle (roles_user_why).
                try { $ids = nc_person_ids($id); } catch (NcError $e) { throw new InvalidArgumentException($e->getMessage()); }
                $me = current_user();
                if (!$me || empty($me['id'])) throw new InvalidArgumentException('Bitte anmelden.');
                try { $mine = nc_person_ids('gn_' . (int)$me['id']); } catch (NcError $e) { throw new InvalidArgumentException($e->getMessage()); }
                foreach ($ids as $al) {
                    if ($act === 'nx_ban' && nw_is_owner($al)) throw new InvalidArgumentException('Die Besitzerin kann nicht gesperrt werden.');
                    if ($act === 'nx_ban' && in_array($al, $mine, true)) throw new InvalidArgumentException('Dich selbst kannst du nicht sperren.');
                    if (preg_match('/^gn_([1-9][0-9]{0,9})$/', $al, $m) && ($tu = user_load((int)$m[1])) && ($why = roles_user_why($me, $tu)) !== '') throw new InvalidArgumentException($why);
                }
                $in_ = implode(',', array_fill(0, count($ids), '?'));
                $cnt = nx_db()->prepare('SELECT COUNT(*) FROM nexus_accounts WHERE vrc_id IN (' . $in_ . ')'); $cnt->execute($ids); $have = (int)$cnt->fetchColumn(); $cnt->closeCursor();
                if ($have === 0) throw new InvalidArgumentException('Für diese Person gibt es kein Nexus-Konto – nichts geändert. Für die Community bitte die Community-Sperre nutzen.');
                nx_db()->prepare('UPDATE nexus_accounts SET banned = ?, nsfw_on = 0 WHERE vrc_id IN (' . $in_ . ')')->execute(array_merge([$act === 'nx_ban' ? 1 : 0], $ids));
                if ($act === 'nx_ban') { require_once __DIR__ . '/../modules/bans.php'; ban_end_remote($id); }   // Partner-Verbindungen beenden + Stopp
                if ($act === 'nx_ban') {   // Verbindung GhostID ↔ VRChat-ID vorher festhalten – die Geräte sind eine Quelle von nc_person_ids
                    $gq = nx_db()->prepare('SELECT DISTINCT gn_uid, vrc_id FROM nexus_devices WHERE gn_uid > 0 AND vrc_id IN (' . $in_ . ')'); $gq->execute($ids);
                    foreach ($gq->fetchAll(PDO::FETCH_ASSOC) as $g) { require_once __DIR__ . '/../modules/vrchat.php'; vrc_link_history_note((int)$g['gn_uid'], (string)$g['vrc_id']); }
                    nx_db()->prepare('DELETE FROM nexus_devices WHERE vrc_id IN (' . $in_ . ')')->execute($ids);
                }
                $det = ($via !== '' ? $via . ' · ' : '') . 'Kennungen: ' . implode(', ', $ids);
                nw_log($actor, $act === 'nx_ban' ? 'Admin: Konto gesperrt' : 'Admin: Konto entsperrt', $id, $det);
                audit('Nexus-Konto ' . ($act === 'nx_ban' ? 'gesperrt' : 'entsperrt'), $id . ' · ' . $det, 'security');
                return $act === 'nx_ban' ? 'Konto gesperrt (' . $id . '), alle Geräte abgemeldet.' : 'Konto entsperrt (' . $id . ').';
            case 'nx_age_revoke':
                if (!nx_uid_ok($id)) throw new InvalidArgumentException('Ungültige VRChat-User-ID.');
                nx_pp_end($id, 'Verified 18+ entzogen (Admin)');   // 🔞 18++ endet mit Verified 18+
                nx_db()->prepare("UPDATE nexus_accounts SET age_status = 'entzogen (Admin)', age_until = 0, nsfw_on = 0, age_src = '', age_manual_until = 0, age_manual_by = '', age_manual_note = '' WHERE vrc_id = ?")->execute([$id]);
                nw_log($actor, 'Admin: Verified 18+ entzogen', $id, mb_substr(trim((string)($in['note'] ?? '')), 0, 200));
                require_once __DIR__ . '/../core/logs.php';
                log_record_nsfw('Nexus: 18+ entzogen', ['actor_id' => isset(current_user()['id']) ? (int)current_user()['id'] : null, 'actor' => (string)(current_user()['username'] ?? ''), 'target' => $id, 'level' => 'warn']);   // altes Protokoll nur „🔞 ***“
                return 'Freigabe entzogen – die Person kann sie nur selbst auf ihrem Profil neu bestätigen.';
            case 'nx_age_grant_acc':   // Besitzerin 2026-12-18: am Webseiten-Konto ohne Nexus (inc/modules/age18acc.php) – gleiche Regeln
                try { return acc18_grant(current_user(), $in); } catch (Acc18Error $e) { throw new InvalidArgumentException($e->getMessage()); }
            case 'nx_acc_service':   // 🤖 Dienst-/Bot-Konto kennzeichnen (nur Besitzerin; gekennzeichnete Konten bekommen nie Verified 18+/18++)
                try { return acc18_set_service(current_user(), (int)($in['uid'] ?? 0), ($in['on'] ?? '') === '1'); } catch (Acc18Error $e) { throw new InvalidArgumentException($e->getMessage()); }
            case 'nx_age_revoke_acc':
                try { return acc18_revoke(current_user(), (int)($in['uid'] ?? 0), (string)($in['note'] ?? '')); } catch (Acc18Error $e) { throw new InvalidArgumentException($e->getMessage()); }
            case 'nx_age_grant':   // Besitzerin 2026-12-05: Besitzerin und RootAdmins (Login mit 2FA, ggf. Geräte-Freigabe) – alle anderen bestätigen selbst über VRChat
                return admin_nexus_age_grant(current_user(), $in);
            case 'nx_cadm': return admin_nexus_cadm($actor, $in);
            case 'nx_cron': return nx_cron(50) . ' abgelaufene Freigaben aufgeräumt.';
            // --- Warnliste ---
            case 'nx_warn_settings': case 'nx_warn_update': case 'nx_warn_delete': case 'nx_warn_clear': case 'nx_warn_appeal':
                $map = ['nx_warn_settings' => 'admin_settings', 'nx_warn_update' => 'admin_update', 'nx_warn_delete' => 'admin_delete', 'nx_warn_clear' => 'admin_clear', 'nx_warn_appeal' => 'admin_appeal'];
                $r = nw_admin($actor, $map[$act], $in);
                audit('Nexus-Warnliste', $map[$act]);
                return (string)($r['msg'] ?? 'Gespeichert.');
            // --- Community ---
            case 'nx_comm':
                $m18 = nc_mod18_session();
                $who = ['vrc_id' => $actor, '_mod' => true, '_nsfw' => $m18, '_mod18' => $m18, '_rank' => 2, '_uid' => (int)(current_user()['id'] ?? 0)];   // Admins der Webseite moderieren alles – Rang der Rollen gilt
                $do = (string)($in['do'] ?? '');
                if (in_array($do, ['mute', 'ban', 'unban'], true) && !nx_cid_ok($id) && empty($in['id'])) throw new InvalidArgumentException('Ungültige VRChat-User-ID.');
                $is18 = nc_mod_target18($in);
                $r = nc_mod($who, $do, $in);
                nc_mod_audit($is18, $do . ' ' . ($in['id'] ?? $id));
                return (string)($r['msg'] ?? 'Erledigt.');
            // --- Nexus Pulse (9.6): Subreddit-Liste ---
            case 'nx_pulse_subs': {
                $rows = [];
                foreach ((array)($in['pn'] ?? []) as $i => $n) $rows[] = ['name' => (string)$n, 'adult' => !empty($in['pa'][$i]), 'enabled' => !empty($in['pe'][$i])];
                $l = np_subs_save($rows);
                audit('Nexus Pulse: Subreddits', implode(', ', array_map(fn($s) => $s['name'] . ($s['adult'] ? ' (18+)' : '') . ($s['enabled'] ? '' : ' (aus)'), $l)) ?: 'leer');
                return 'Gespeichert (' . count($l) . ' Subreddits).';
            }
            // --- Chat ---
            case 'nx_chat_remove':
                $dev = preg_replace('/[^0-9a-f]/', '', (string)($in['device'] ?? ''));
                foreach (['chat_opks WHERE device_id', 'chat_sig_opks WHERE device_id', 'chat_kyber_keys WHERE device_id', 'chat_inbox WHERE to_device', 'chat_eph WHERE to_device', 'chat_devices WHERE device_id'] as $t) nx_db()->prepare('DELETE FROM ' . $t . ' = ?')->execute([$dev]);
                nw_log($actor, 'Admin: Chat-Gerät entfernt', '', $dev);
                return 'Gerät entfernt (wartende verschlüsselte Nachrichten gelöscht).';
        }
    } catch (NxError | NwError | NcError $e) { throw new InvalidArgumentException($e->getMessage()); }
    throw new InvalidArgumentException('Unbekannte Aktion.');
}

const NX_AGE_OWNER_ONLY = 'Nur die Besitzerin und RootAdmins können 18+ manuell vergeben (Login mit 2FA); alle anderen bestätigen selbst über VRChat.';
/** Ist $me die Besitzerin (auth_account(): ältestes Administrator-Konto) – echt angemeldet, nicht „Ansicht als Rolle“? */
function nx_age_is_owner(?array $me): bool {
    if (!$me || !empty($me['preview']) || empty($me['id']) || empty($me['active'])) return false;
    $o = auth_account();
    return $o !== null && (int)$o['id'] > 0 && (int)$o['id'] === (int)$me['id'] || (function_exists('roles_root_session') && roles_root_session($me));   // 👑 Hauptregel 2026-12-19: RootAdmin in eigener 2FA-Sitzung zählt wie die Besitzerin
}
/** abgelehnter Versuch → Sicherheits-Audit + Ereignis-/Audit-Log + Nexus-Protokoll, danach Fehler */
function nx_age_refuse(?array $me, string $target, string $why): void {
    require_once __DIR__ . '/../core/logs.php';
    log_record_nsfw('Nexus: 18+ manuell vergeben abgelehnt', ['actor_id' => isset($me['id']) ? (int)$me['id'] : null, 'actor' => (string)($me['username'] ?? 'unbekannt'),
        'target' => $target, 'detail' => $why, 'level' => 'warn', 'result' => 'abgelehnt']);
    try { nw_log('web:' . ($me ? user_label($me) : '?'), 'Admin: Verified 18+ manuell vergeben abgelehnt', $target); } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
}
/**
 * 🔞 Besitzerin, 2026-12-05: manuelle „Verified 18+“-Freigabe. Prüfkette (alles muss passen, sonst nichts eingetragen):
 *  1. gültige VRChat-ID   2. $me ist die Besitzerin (auth_account()) oder RootAdmin, echt angemeldet, nicht „Ansicht als Rolle“ – sonst abgelehnt + protokolliert
 *  3. Pflichtfelder (nx_age_manual_input)   4. Ziel hat ein Nexus-Konto, ist nicht gesperrt, nicht schon über VRChat bestätigt
 *  5. Konto mit 2FA und diese Anmeldung mit 2FA (sv_stepup_ok) – keine erneute Passwort-Abfrage
 *  6. Freigabe-Geräte auf dem Server eingetragen → Anfrage „age_grant“, eingetragen wird erst nach gültiger Signatur ihres Geräts (fg_decide);
 *     Liste kaputt → gesperrt; keine Geräte → sofort eintragen.
 * Erreichbar nur über admin.php (guard_post: CSRF + Recht nexus.age) – keine Route in adminapi.php, Bot oder API.
 */
function admin_nexus_age_grant(?array $me, array $in): string {
    $id = strtolower(trim((string)($in['vrc_id'] ?? '')));
    if (!nx_uid_ok($id)) throw new InvalidArgumentException('Ungültige VRChat-User-ID.');
    if (!nx_age_is_owner($me)) {
        nx_age_refuse($me, $id, !$me ? 'nicht angemeldet' : (!empty($me['preview']) ? 'während „Ansicht als Rolle“' : 'nicht die Besitzerin'));
        throw new InvalidArgumentException(NX_AGE_OWNER_ONLY);
    }
    try {
        [$note, $days] = nx_age_manual_input($in);
        $acc = nx_account($id);
        if (!$acc) throw new NxError('Zu dieser VRChat-ID gibt es noch kein Nexus-Konto – die Person muss VRC Nexus einmal mit ihrem Konto verbinden.');
        if (!empty($acc['banned'])) throw new NxError('Das Konto ist gesperrt.');
        if ($me && !roles_is_real_owner($me) && in_array((int)$me['id'], vrc_users_for($id), true)) { nx_age_refuse($me, $id, 'eigenes Konto'); throw new NxError('Verified 18+ vergibt man nie sich selbst.'); }   // nie für das eigene Konto (Review 2026-12-19: RootAdmin vergibt Alter nie sich selbst – Vier-Augen, harte Grenze)
        if (($acc['age_src'] ?? '') === 'web' && nx_verified18($acc)) throw new NxError('Diese Person ist schon über VRChat bestätigt – eine manuelle Freigabe ist nicht nötig.');
    } catch (NxError $e) { throw new InvalidArgumentException($e->getMessage()); }
    try { adult_stepup_require($me, $in, 'eine manuelle 18+-Freigabe'); } catch (Acc18Error $e) { throw new InvalidArgumentException($e->getMessage()); }   // EINE Step-up-Prüfung (age18acc.php)
    $by = (roles_is_real_owner($me) ? 'Besitzerin' : 'RootAdmin') . ' (' . user_label($me) . ')';
    $ap = fg_approvers_for($me);   // 👑 RootAdmin-Sitzung: ohne Geräte-Freigabe (Hauptregel 2026-12-19)
    if ($ap['state'] === 'fehler') {
        nx_age_refuse($me, $id, 'Liste der Freigabe-Geräte auf dem Server fehlerhaft');
        throw new InvalidArgumentException('Die Liste der Freigabe-Geräte auf dem Server ist fehlerhaft (' . ($ap['error'] ?: 'unbekannt') . ') – manuelle 18+-Freigaben sind gesperrt, bis root sie repariert.');
    }
    if ($ap['state'] === 'an') {
        $r = fg_create($me, FG_AGE_ACTION, fg_age_arg($id, $days, $note), true, ['age' => ['vrc_id' => $id, 'days' => $days, 'note' => $note, 'by' => $by]]);
        nw_log('web:' . user_label($me), 'Besitzerin: Verified 18+ manuell angefragt (wartet auf Geräte-Freigabe)', $id, $days . ' Tage');   // Nachweis-Notiz nur im 18+-markierten Protokoll
        require_once __DIR__ . '/../core/logs.php';
        log_record_nsfw('Nexus: 18+ manuell angefragt (Geräte-Freigabe)', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => $id, 'detail' => $days . ' Tage · ' . $note, 'level' => 'warn']);
        return 'Bestätige in der Admin-App auf deinem Gerät („Freigaben“, gültig bis ' . date('H:i', (int)$r['expires']) . '). Erst dann wird Verified 18+ eingetragen.';
    }
    try { $until = nx_age_grant_apply($id, $days, $note, $by); } catch (NxError $e) { throw new InvalidArgumentException($e->getMessage()); }
    nw_log('web:' . user_label($me), 'Besitzerin: Verified 18+ manuell vergeben', $id, $days . ' Tage');   // Nachweis-Notiz nur im 18+-markierten Protokoll
    require_once __DIR__ . '/../core/logs.php';
    log_record_nsfw('Nexus: 18+ manuell vergeben (Besitzerin)', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => $id,
        'detail' => $days . ' Tage · bis ' . date('d.m.Y', $until) . ' · ' . $note, 'level' => 'warn']);
    return 'Verified 18+ für ' . ($acc['display_name'] ?: $id) . ' manuell freigegeben bis ' . date('d.m.Y', $until) . '. NSFW schaltet die Person selbst ein.';
}

/**
 * Besitzerin 2026-12-11: eine GhostID je VRChat-Konto. Altbestand mit doppelten Verbindungen löst NUR die Besitzerin oder ein
 * RootAdmin (echt angemeldet, nicht „Ansicht als Rolle“), mit 2FA-Anmeldung (sv_stepup_ok wie bei der manuellen 18+-Freigabe),
 * CSRF über guard_post in admin.php. Nur für IDs, die wirklich doppelt sind; gelöscht wird nur die Verbindung (Zeile in accounts),
 * keine Freunde/Verläufe/Nexus-Daten. Alles im Sicherheits-Audit.
 */
function admin_nexus_vrc_unlink(?array $me, array $in): string {
    $vid = strtolower(trim((string)($in['vrc_id'] ?? '')));
    $uid = (int)($in['user_id'] ?? 0);
    if (!nx_uid_ok($vid) || $uid <= 0) throw new InvalidArgumentException('Ungültige Angabe.');
    if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/server_tab.php';
    if (!$me || !empty($me['preview']) || !(nx_age_is_owner($me) || sv_is_superuser($me))) {
        audit('Nexus: VRChat-Verbindung lösen abgelehnt', $vid . ' · Konto #' . $uid . ' (nicht Besitzerin/RootAdmin)', 'security', $me);
        throw new InvalidArgumentException('Doppelte VRChat-Verbindungen lösen nur die Besitzerin oder RootAdmin.');
    }
    $users = vrc_users_for($vid);
    $single = $users === [$uid];   // genau eine Zuordnung: nur, wenn ihre Sitzung abgelaufen ist
    $row = $single ? vrc_account($uid) : null;
    if (!in_array($uid, $users, true) || ($single && vrc_session_ok($row)))
        throw new InvalidArgumentException('Diese VRChat-ID ist (nicht mehr) doppelt verbunden – eine einzelne Verbindung lässt sich nur lösen, wenn ihre Sitzung abgelaufen ist.');
    if ($single && empty($in['confirm'])) throw new InvalidArgumentException('Bitte das Lösen bestätigen.');
    if (!sv_stepup_ok($me)) throw new InvalidArgumentException(twofa_admin_reason($me));   // 🔐 2026-12-19: 2FA-Anmeldung statt erneuter Abfrage
    $u = user_load($uid);
    if ($single) return admin_nexus_vrc_release($me, $u, $uid, $vid, $row);
    // nur genau diese Verbindung (Konto + VRChat-ID); die VRChat-Sitzung selbst bleibt bei VRChat unberührt
    $del = vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ? AND LOWER(vrc_id) = ?');
    $del->execute([$uid, $vid]);
    if ($del->rowCount() !== 1) throw new InvalidArgumentException('Die Verbindung hat sich inzwischen geändert – bitte die Seite neu laden.');
    msl_forget((int)$uid);
    vrc_nexus_revoke_gn($uid, $vid);   // über dieses Konto verbundene Nexus-Geräte dieser VRChat-ID widerrufen
    require_once __DIR__ . '/../modules/gcprivacy.php';
    foreach ($users as $x) gp_identity_changed((int)$x);   // GhostCommunity: Einwilligungen der betroffenen Konten sofort beenden, deren Kennung sich ändert
    try { nw_log('web:' . user_label($me), 'Admin: doppelte VRChat-Verbindung gelöst', $vid, 'Konto #' . $uid); } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
    audit('Nexus: doppelte VRChat-Verbindung gelöst', $vid . ' · Konto #' . $uid . ' (' . (string)($u['username'] ?? '?') . ')', 'security', $me);
    return 'Verbindung von „' . (string)($u['username'] ?? ('#' . $uid)) . '“ zu ' . $vid . ' gelöst.';
}

/**
 * Die einzige Verbindung einer VRChat-ID mit abgelaufener Sitzung lösen (Aufrufer hat Recht, Bestätigung und 2FA geprüft). Folgen wie beim
 * Trennen durch die Person, dazu: Partner-Links/Freigaben mit Stopp beenden, 18+ der VRChat-ID entziehen, Nachricht an das bisherige Konto.
 */
function admin_nexus_vrc_release(array $me, ?array $u, int $uid, string $vid, array $row): string {
    vrc_link_history_note($uid, $vid);
    $del = vrc_db()->prepare('DELETE FROM accounts WHERE user_id = ? AND LOWER(vrc_id) = ? AND cookies = ?');   // inzwischen neu angemeldet → nichts
    $del->execute([$uid, $vid, (string)$row['cookies']]);
    if ($del->rowCount() !== 1) throw new InvalidArgumentException('Die Verbindung hat sich inzwischen geändert – bitte die Seite neu laden.');
    require_once __DIR__ . '/../modules/bans.php';
    audit('Nexus: abgelaufene VRChat-Verbindung gelöst', $vid . ' · Konto #' . $uid . ' (' . (string)($u['username'] ?? '?') . ')', 'security', $me);   // gleich nach dem Lösen – die Folgen dürfen es nie verhindern
    try { ban_stop_remember([$vid, 'gn_' . $uid]); } catch (Throwable $e) { error_log('nexus: Stopp-Vormerkung – ' . $e->getMessage()); }   // gleich abgemeldete Geräte bekommen beim Abholen noch „Stopp“
    ban_end_remote($vid, [$vid, 'gn_' . $uid]);
    vrc_unlinked($uid, $vid);
    try { require_once __DIR__ . '/../modules/adultpp.php'; pp_end($uid, 'beendet', 'System', 'VRChat-Verbindung gelöst'); } catch (Throwable $e) { error_log('nexus: 18++ beenden – ' . $e->getMessage()); }
    nx_age_revoke($vid, 'gelöst');   // auch eine manuelle Freigabe: neu bestätigen muss, wer das VRChat-Konto danach verbindet
    admin_nexus_inbox($uid, 'VRChat-Verbindung gelöst', "Das Team hat die Verbindung deines Kontos zu einem VRChat-Konto gelöst, dessen Sitzung abgelaufen war.\n\n"
        . "Unter VRC Nexus kannst du jederzeit wieder ein VRChat-Konto verbinden. Bei Fragen wende dich an das Team.");
    try { nw_log('web:' . user_label($me), 'Admin: abgelaufene VRChat-Verbindung gelöst', $vid, 'Konto #' . $uid); } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
    return 'Verbindung von „' . (string)($u['username'] ?? ('#' . $uid)) . '“ zu ' . $vid . ' gelöst.';
}
/** neutrale Nachricht ins interne Postfach (Test-Haken: $GLOBALS['__nx_inbox']) */
function admin_nexus_inbox(int $uid, string $subject, string $text): void {
    if (isset($GLOBALS['__nx_inbox']) && is_callable($GLOBALS['__nx_inbox'])) { ($GLOBALS['__nx_inbox'])($uid, $subject, $text); return; }
    try {
        require_once __DIR__ . '/../modules/inbox.php';
        $enc = fn(string $s) => '=?UTF-8?B?' . base64_encode($s) . '?=';
        $raw = 'From: ' . $enc('GhostNode') . ' <noreply@' . inbox_domain() . ">\r\nTo: <" . inbox_address($uid) . ">\r\nSubject: " . $enc($subject)
            . "\r\nMessage-ID: <vrc-" . bin2hex(random_bytes(8)) . '@' . inbox_domain() . ">\r\nDate: " . date('r')
            . "\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text));
        inbox_deliver($raw, inbox_address($uid), time());
    } catch (Throwable $e) { error_log('nexus: Nachricht nicht zugestellt – ' . $e->getMessage()); }
}
/** Verbindungen suchen (VRChat-ID, Benutzername oder #Nummer) und abgelaufene lösen – nur Besitzerin/RootAdmin */
function admin_nexus_link_panel(?array $me, string $q = ''): string {
    if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/server_tab.php';
    if (!$me || !empty($me['preview']) || !(nx_age_is_owner($me) || sv_is_superuser($me))) return '';
    $q = trim(mb_substr($q, 0, 80));
    $h = '<div class="panel"><div class="panel-title"><span>// VRChat-Verbindung suchen</span></div>'
        . '<p class="muted small">Lösen lässt sich nur eine Verbindung, deren VRChat-Sitzung abgelaufen ist – zum Beispiel wenn die Person nicht mehr in ihr altes Konto kommt.</p>'
        . '<form method="GET" action="admin.php" class="inline"><input type="hidden" name="tab" value="nx_accounts"><label class="small">VRChat-ID, Benutzername oder #Kontonummer <input type="text" name="nx_link" maxlength="80" value="' . e($q) . '"></label> <button class="btn">Suchen</button></form>';
    if ($q === '') return $h . '</div>';
    $uids = vrc_users_for($q);
    $st = site_db()->prepare('SELECT id FROM users WHERE id = ? OR LOWER(username) = ?');
    $st->execute([preg_match('/^#?([1-9][0-9]{0,9})$/', $q, $m) ? (int)$m[1] : 0, mb_strtolower(ltrim($q, '@'))]);
    $uids = array_unique(array_merge($uids, array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN))));
    require_once __DIR__ . '/../modules/bans.php';   // vor dem Lösen sehen, ob das alte Konto gesperrt ist
    $rows = '';
    foreach ($uids as $uid) {
        $acc = vrc_account($uid);
        if (!$acc) continue;
        $u = user_load($uid); $vid = strtolower((string)$acc['vrc_id']);
        $rows .= '<tr><td><code>' . e($vid) . '</code> ' . e((string)$acc['display_name']) . '</td><td>' . e((string)($u['username'] ?? ('#' . $uid))) . ' <span class="muted">#' . (int)$uid . '</span>' . (ban_user_banned($uid) ? ' <b class="red">gebannt</b>' : (empty($u['active']) ? ' <b class="red">inaktiv</b>' : '')) . '</td><td class="tools">'
            . (vrc_session_ok($acc) ? '<span class="muted small">Sitzung gültig</span>'
                : nx_adm_form('nx_accounts', 'nx_vrc_unlink', '<input type="hidden" name="vrc_id" value="' . e($vid) . '"><input type="hidden" name="user_id" value="' . (int)$uid . '">'
                    . '<label class="check small"><input type="checkbox" name="confirm" value="1" required> Verbindung wirklich lösen</label> '
                    . (sv_stepup_ok($me) ? '' : sv_stepup_fields($me) . ' ') . '<button class="btn btn-sm btn-danger">Lösen</button>')) . '</td></tr>';
    }
    return $h . ($rows === '' ? '<p class="muted small">Keine Verbindung gefunden.</p>'
        : '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>VRChat-ID</th><th>GhostID</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table></div>') . '</div>';
}

/** 🔞 Formular: Verified 18+ manuell am Webseiten-Konto (ohne Nexus-Konto) – Besitzerin und RootAdmins */
function admin_nexus_acc18_form(?array $me, int $uid, bool $fresh, string $gstate): string {
    $u = $uid > 0 ? user_load($uid) : null;
    if (!$u || !nx_age_is_owner($me)) return '';
    $h = '<div class="panel" id="nx-grant-pre"><div class="panel-title"><span>// Verified 18+ manuell – Konto ohne Nexus</span><span class="muted small">Besitzerin und RootAdmins</span></div>'
        . '<p class="small">Konto <b>' . e('@' . $u['username']) . '</b> ' . (($l = v18_admin_label($uid)) !== '' ? '· jetzt: ' . e($l) : '· noch kein Verified 18+') . '</p>'
        . '<p class="muted small">Für Personen ohne VRChat-/Nexus-Verbindung, deren Volljährigkeit du persönlich sicher kennst. Gleiche Regeln: Login mit 2FA, Nachweis-Notiz, höchstens ' . NX_MANUAL_MAX_DAYS . ' Tage, Panik gilt, alles im 18+-Protokoll. NSFW schaltet die Person selbst ein (Mein Bereich → Altersfreigabe).</p>';
    if ($gstate === 'fehler') return $h . '<p class="red">Die Liste der Freigabe-Geräte ist fehlerhaft – manuelle Freigaben sind gesperrt.</p></div>';
    return $h . nx_adm_form('nx_accounts', 'nx_age_grant_acc', '<input type="hidden" name="uid" value="' . (int)$uid . '"><label class="small">Wie geprüft? <input type="text" name="note" required minlength="10" maxlength="300" placeholder="z. B. persönlich bekannt seit … (nichts speichern)"></label><small class="muted" style="display:block">Bitte keine Daten aus Ausweisen eintragen (Name, Geburtsdatum, Ausweisnummer).</small> '
        . '<label class="small"><input type="number" name="days" min="1" max="' . NX_MANUAL_MAX_DAYS . '" step="1" value="30" required style="width:70px" aria-label="Gültigkeit in Tagen"> Tage (max. ' . NX_MANUAL_MAX_DAYS . ')</label> '
        . '<label class="check small"><input type="checkbox" name="confirm" value="1" required> nachweislich volljährig</label> '
        . ($fresh ? '' : sv_stepup_fields($me) . ' ') . '<button class="btn btn-sm btn-gold">Freigeben</button>' . ($gstate === 'an' ? ' <span class="muted small">danach in der Admin-App bestätigen</span>' : ''), '') . '</div>';
}
/** 🔞 aktive manuelle Freigaben an Webseiten-Konten (Anzeige „Verified 18+ (* bis …)“ nur hier in der Zentrale) */
function admin_nexus_acc18_panel(?array $me): string {
    $list = acc18_list_active();
    if (!$list) return '';
    $rev = $me && empty($me['preview']) && (nx_age_is_owner($me) || can('nexus.age'));
    $h = '<div class="panel"><div class="panel-title"><span>// Verified 18+ am Webseiten-Konto (ohne Nexus)</span><span class="muted small">' . count($list) . '</span></div><div class="tbl-wrap"><table class="tbl"><thead><tr><th>Konto</th><th>Verified 18+</th><th>NSFW</th><th></th></tr></thead><tbody>';
    foreach ($list as $r) {
        $u = user_load((int)$r['user_id']);
        $h .= '<tr><td>' . e($u ? '@' . $u['username'] : '#' . (int)$r['user_id']) . '</td><td><span class="badge gold" title="' . e('* = manuell vergeben · von ' . $r['granted_by'] . ' · Wie geprüft: ' . $r['note']) . '">Verified 18+ (* bis ' . e(date('d.m.Y', (int)$r['valid_until'])) . ')</span></td>'
            . '<td>' . ((int)$r['nsfw_on'] ? 'an' : 'aus') . '</td><td class="tools">'
            . ($rev ? nx_adm_form('nx_accounts', 'nx_age_revoke_acc', '<input type="hidden" name="uid" value="' . (int)$r['user_id'] . '"><button class="btn btn-sm">18+ entziehen</button>') : '') . '</td></tr>';
    }
    return $h . '</tbody></table></div></div>';
}

function nx_adm_when($t): string { return $t ? date('d.m.Y H:i', (int)$t) : '–'; }
function nx_adm_form(string $tab, string $action, string $inner, string $cls = 'inline'): string {
    return '<form method="POST" class="' . $cls . '"><input type="hidden" name="tab" value="' . e($tab) . '"><input type="hidden" name="action" value="' . e($action) . '">' . $inner . '</form>';
}

/** Liste der VRChat-IDs, die an mehreren GhostIDs hängen (Altbestand) – „Verbindung lösen“ nur für Besitzerin/RootAdmin */
function admin_nexus_dup_panel(?array $me): string {
    $dups = vrc_duplicates();
    if (!$dups) return '';
    if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/server_tab.php';
    $may = $me && empty($me['preview']) && (nx_age_is_owner($me) || sv_is_superuser($me));
    $fresh = $may && sv_stepup_ok($me);
    $h = '<div class="panel"><div class="panel-title"><span>// Doppelte VRChat-Verbindungen (' . count($dups) . ')</span></div>'
        . '<p class="muted small">Pro VRChat-Konto ist nur eine GhostID erlaubt. Diese VRChat-IDs hängen noch aus der Zeit davor an mehreren Konten – „Mit GhostID verbinden“ wird für sie abgelehnt, bis nur noch eine Verbindung übrig ist. '
        . ($may ? 'Lösen geht mit dem Login mit 2FA und wird protokolliert; gelöscht wird nur die Verbindung, keine Daten.' : 'Lösen können nur die Besitzerin und RootAdmin.') . '</p><div class="tbl-wrap"><table class="tbl"><thead><tr><th>VRChat-ID</th><th>GhostID</th><th>verbunden seit</th><th></th></tr></thead><tbody>';
    foreach ($dups as $vid => $uids) foreach ($uids as $uid) {
        $u = user_load($uid); $acc = vrc_account($uid);
        $h .= '<tr><td><code>' . e($vid) . '</code>' . ($acc && ($acc['display_name'] ?? '') !== '' ? ' ' . e((string)$acc['display_name']) : '') . '</td><td>' . e((string)($u['username'] ?? ('#' . $uid))) . ' <span class="muted">#' . (int)$uid . '</span></td>'
            . '<td>' . e(nx_adm_when($acc['connected_at'] ?? 0)) . '</td><td class="tools">'
            . ($may ? nx_adm_form('nx_accounts', 'nx_vrc_unlink', '<input type="hidden" name="vrc_id" value="' . e($vid) . '"><input type="hidden" name="user_id" value="' . (int)$uid . '">'
                . ($fresh ? '' : sv_stepup_fields($me) . ' ') . '<button class="btn btn-sm btn-danger">Verbindung lösen</button>') : '') . '</td></tr>';
    }
    return $h . '</tbody></table></div></div>';
}

/** Ansicht eines Nexus-Tabs (im Panel-Design von admin.php) */
function admin_nexus_view(string $tab): void {
    $db = nx_db();
    echo '<style>.nx-item{border-top:1px solid var(--border-color);padding:10px 0}.nx-item:first-of-type{border-top:0}.nx-item summary{cursor:pointer}.nx-sub{margin:8px 0 8px 14px;padding-left:10px;border-left:2px solid var(--border-color)}.nx-sub form{display:flex;flex-wrap:wrap;gap:6px;margin:4px 0}'
        . '.nx-log{max-height:420px;overflow:auto;font-size:.8rem}.nx-log div{padding:3px 0;border-bottom:1px solid rgba(56,213,230,.08)}.nx-media{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px}.nx-media img{width:100%;height:150px;object-fit:cover;border:1px solid var(--border-color)}.nx-media figure{margin:0}.nx-media figcaption{display:flex;gap:6px;margin-top:4px}'
        . '.badge{display:inline-block;padding:1px 7px;border:1px solid var(--border-color);font-size:.75rem;letter-spacing:1px}.badge.red{border-color:var(--accent-red);color:var(--accent-red)}.badge.gold{border-color:var(--accent-gold);color:var(--accent-gold)}.tbl-wrap{overflow-x:auto}</style>';
    if ($tab === 'nx_accounts') {
        $svc = nx_service_uid();
        $users = site_db()->query('SELECT id, username FROM users ORDER BY username')->fetchAll(PDO::FETCH_ASSOC);
        $vacc = []; foreach ($users as $u) { $x = vrc_account((int)$u['id']); if (vrc_session_ok($x)) $vacc[(int)$u['id']] = $x['display_name'] ?? ''; }
        $list = $db->query('SELECT a.*, (SELECT COUNT(*) FROM nexus_devices d WHERE d.vrc_id = a.vrc_id) AS devs FROM nexus_accounts a ORDER BY last_seen DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
        $v18 = count(array_filter($list, fn($a) => nx_verified18($a)));
        $auto = ''; try { $auto = nx_service()['display_name'] ?? ''; } catch (Throwable $e) { $auto = ''; }
        echo '<div class="kpis"><div class="kpi"><span class="k">Konten</span><span class="v">' . count($list) . '</span></div><div class="kpi"><span class="k">Verified 18+</span><span class="v">' . $v18 . '</span></div>'
            . '<div class="kpi"><span class="k">NSFW an</span><span class="v">' . count(array_filter($list, fn($a) => $a['nsfw_on'] && nx_verified18($a))) . '</span></div><div class="kpi"><span class="k">Gesperrt</span><span class="v">' . count(array_filter($list, fn($a) => $a['banned'])) . '</span></div></div>';
        echo '<div class="grid2"><div class="panel"><div class="panel-title"><span>// VRChat-Konto für die 18+-Prüfung</span></div>'
            . '<p class="muted small">VRC Nexus verbindet das Nexus-Konto nur noch über die GhostID-Anmeldung („Mit GhostID verbinden“, eine GhostID je VRChat-Konto) – die frühere Prüfung per Code in der VRChat-Bio ist abgeschaltet. Dieses VRChat-Konto liest nur noch den Altersstatus, wenn jemand auf seinem Profil „18+ über VRChat bestätigen“ klickt. Ohne Auswahl wird automatisch das erste verbundene Konto eines Administrators genommen' . ($auto !== '' ? ' (jetzt: <b>' . e($auto) . '</b>)' : ' – <b class="red">keins verbunden</b>') . '.</p>'
            . nx_adm_form('nx_accounts', 'nx_service', '<select name="uid"><option value="0">automatisch</option>' . implode('', array_map(fn($u) => '<option value="' . (int)$u['id'] . '"' . ($svc === (int)$u['id'] ? ' selected' : '') . (isset($vacc[(int)$u['id']]) ? '' : ' disabled') . '>' . e($u['username']) . (isset($vacc[(int)$u['id']]) ? ' → VRChat: ' . e($vacc[(int)$u['id']]) : ' (kein VRChat)') . '</option>', $users)) . '</select> <button class="btn btn-gold">Speichern</button>', '')
            . '</div><div class="panel"><div class="panel-title"><span>// Aufräumen</span></div><p class="muted small">Abgelaufene Freigaben schalten NSFW automatisch aus (Aufgabe „Nexus: 18+-Freigaben“).</p>'
            . nx_adm_form('nx_accounts', 'nx_cron', '<button class="btn">⟳ Jetzt aufräumen</button>', '') . '</div></div>';
        echo admin_nexus_dup_panel(current_user());
        echo admin_nexus_link_panel(current_user(), is_string($_GET['nx_link'] ?? null) ? $_GET['nx_link'] : '');
        $owner = nx_age_is_owner(current_user());
        if ($owner && !function_exists('sv_stepup_ok')) require_once __DIR__ . '/server_tab.php';
        $fresh = $owner && sv_stepup_ok(current_user());
        $gstate = $owner ? fg_approvers_for(current_user())['state'] : 'aus';
        // Rollen-Editor („🔞 Verified 18+“ → „＋ 18+ manuell freigeben…“) springt mit ?age_grant_user=<Konto-ID> hierher: Formular dieses Kontos aufklappen
        $preVrc = '';
        if ($owner && ($gu = (int)($_GET['age_grant_user'] ?? 0)) > 0) { $acc = vrc_account($gu); $preVrc = strtolower((string)($acc['vrc_id'] ?? '')); }
        if ($owner && isset($_GET['age_grant_user']) && ($preVrc === '' || !nx_account($preVrc))) echo admin_nexus_acc18_form(current_user(), (int)$_GET['age_grant_user'], $fresh, $gstate);
        echo admin_nexus_acc18_panel(current_user());
        echo '<div class="panel"><div class="panel-title"><span>// Konten</span></div>'
            . '<p class="muted small">18+ ' . ($owner ? 'Nur die Besitzerin und RootAdmins können „Verified 18+“ manuell vergeben (Login mit 2FA, Nachweis-Notiz, höchstens ' . NX_MANUAL_MAX_DAYS . ' Tage, Panik gilt, alles protokolliert). NSFW schaltet die Person selbst ein.'
                . ($gstate === 'an' ? ' Freigabe-Geräte sind eingetragen: ohne RootAdmin-Sitzung bestätigst du zusätzlich in der Admin-App auf deinem Gerät.' : ($gstate === 'fehler' ? ' <b class="red">Die Liste der Freigabe-Geräte ist fehlerhaft – manuelle Freigaben sind gesperrt.</b>' : ''))
                : e(NX_AGE_OWNER_ONLY)) . '</p><div class="tbl-wrap"><table class="tbl"><thead><tr><th>Name</th><th>VRChat-ID</th><th>Verified 18+</th><th>NSFW</th><th>Geräte</th><th>Zuletzt</th><th></th></tr></thead><tbody>';
        foreach ($list as $a) {
            $v = nx_verified18($a);
            echo '<tr><td>' . e($a['display_name']) . ($a['banned'] ? ' <span class="badge red">gesperrt</span>' : '') . (nw_is_owner($a['vrc_id']) ? ' <span class="badge gold">Besitzerin</span>' : '') . '</td><td><code>' . e($a['vrc_id']) . '</code></td>'
                . '<td>' . ($v ? '<span class="green">bis ' . e(nx_adm_when($a['age_until'])) . '</span>' : '<span class="muted">' . gn_ui('kreuz') . ' ' . e($a['age_status'] ?: '–') . '</span>')
                . ($v && nx_manual_active($a) ? ' <span class="badge gold" title="' . e('* = manuell vergeben · von ' . ($a['age_manual_by'] ?? '') . ' · Wie geprüft: ' . ($a['age_manual_note'] ?? '')) . '">Verified 18+ (* bis ' . e(date('d.m.Y', nx_manual_until($a))) . ')</span>' : '') . '</td><td>' . ($v && $a['nsfw_on'] ? 'an' : 'aus') . '</td><td>' . (int)$a['devs'] . '</td><td>' . e(nx_adm_when($a['last_seen'])) . '</td><td class="tools">'
                . ($owner && !$v && !$a['banned'] && $gstate !== 'fehler' ? '<details class="nx-grant"' . ($preVrc !== '' && strtolower((string)$a['vrc_id']) === $preVrc ? ' open id="nx-grant-pre"' : '') . '><summary class="btn btn-sm">18+ manuell</summary>' . nx_adm_form('nx_accounts', 'nx_age_grant',
                    '<input type="hidden" name="vrc_id" value="' . e($a['vrc_id']) . '"><p class="muted small">Nur für Personen, deren Volljährigkeit du persönlich sicher kennst, oder wenn die VRChat-Prüfung gerade nicht geht.</p><label class="small">Wie geprüft? <input type="text" name="note" required minlength="10" maxlength="300" placeholder="z. B. Ausweis per Video-Call am … gesehen (nichts speichern)"></label><small class="muted" style="display:block">Bitte keine Daten aus Ausweisen eintragen (Name, Geburtsdatum, Ausweisnummer).</small> '
                    . '<label class="small"><input type="number" name="days" min="1" max="' . NX_MANUAL_MAX_DAYS . '" step="1" value="30" required style="width:70px" aria-label="Gültigkeit in Tagen"> Tage (max. ' . NX_MANUAL_MAX_DAYS . ')</label> '
                    . '<label class="check small"><input type="checkbox" name="confirm" value="1" required> nachweislich volljährig</label> '
                    . ($fresh ? '' : sv_stepup_fields(current_user()) . ' ') . '<button class="btn btn-sm btn-gold">Freigeben</button>', '') . '</details>' : '')
                . ($v && can('nexus.age') ? nx_adm_form('nx_accounts', 'nx_age_revoke', '<input type="hidden" name="vrc_id" value="' . e($a['vrc_id']) . '"><button class="btn btn-sm" onclick="return confirm(\'18+-Freigabe entziehen?\')">18+ entziehen</button>') : '')
                . nx_adm_form('nx_accounts', $a['banned'] ? 'nx_unban' : 'nx_ban', '<input type="hidden" name="vrc_id" value="' . e($a['vrc_id']) . '"><button class="btn btn-sm ' . ($a['banned'] ? '' : 'btn-danger') . '"' . ($a['banned'] ? '' : ' onclick="return confirm(\'Konto sperren und alle Geräte abmelden?\')"') . '>' . ($a['banned'] ? 'Entsperren' : 'Sperren') . '</button>') . '</td></tr>';
        }
        if (!$list) echo '<tr><td colspan="7" class="muted">Noch keine Nexus-Konten.</td></tr>';
        echo '</tbody></table></div></div>';
        return;
    }
    if ($tab === 'nx_warn') {
        $d = nw_admin_data(nc_mod18_session());
        $by = []; foreach ($d['reports'] as $r) $by[$r['target']][] = $r;
        $open = array_filter($d['appeals'], fn($a) => $a['status'] === 'open');
        $reasons = function (string $cur) { $h = '<select name="reason">'; foreach (NW_REASONS as $k => $v) $h .= '<option value="' . e($k) . '"' . ($k === $cur ? ' selected' : '') . '>' . e($v[0] . ' ' . $v[1]) . '</option>'; return $h . '</select>'; };
        echo '<div class="kpis"><div class="kpi"><span class="k">Gemeldete Personen</span><span class="v">' . count($by) . '</span></div><div class="kpi"><span class="k">Meldungen</span><span class="v">' . count($d['reports']) . '</span></div>'
            . '<div class="kpi"><span class="k">Offene Einsprüche</span><span class="v">' . count($open) . '</span></div><div class="kpi"><span class="k">Sichtbar ab</span><span class="v">' . (int)$d['min'] . '</span></div></div>';
        echo '<div class="panel"><div class="panel-title"><span>// Einstellungen</span></div>' . nx_adm_form('nx_warn', 'nx_warn_settings', '<label>Sichtbar ab <input type="number" name="min" min="1" max="10" value="' . (int)$d['min'] . '" style="width:70px"> Meldungen</label> '
            . '<label>Gesperrte Schlüssel-IDs <input type="text" name="revoked" value="' . e(implode(', ', $d['revoked'])) . '" style="min-width:260px"></label> <button class="btn btn-gold">Speichern</button>', '')
            . '<p class="muted small">Moderatoren ernennst du in der App (Admin → Freischalt-Schlüssel mit „Moderator“).</p></div>';
        echo '<div class="panel"><div class="panel-title"><span>// Einsprüche</span></div>';
        if (!$d['appeals']) echo '<p class="muted">Keine Einsprüche.</p>';
        foreach ($d['appeals'] as $ap) {
            echo '<div class="nx-item"><div><code>' . e($ap['target']) . '</code> · ' . e(nx_adm_when($ap['created'])) . ' · <span class="badge">' . e($ap['status']) . '</span></div><p>' . nl2br(e($ap['text'])) . '</p>';
            if ($ap['status'] === 'open') echo nx_adm_form('nx_warn', 'nx_warn_appeal', '<input type="hidden" name="id" value="' . (int)$ap['id'] . '"><input type="text" name="answer" placeholder="Antwort (optional)"> <button class="btn btn-gold" name="accept" value="1" onclick="return confirm(\'Einspruch annehmen und ALLE Meldungen löschen?\')">Annehmen</button> <button class="btn">Ablehnen</button>', '');
            elseif ($ap['answer'] !== '') echo '<p class="muted small">Antwort: ' . e($ap['answer']) . '</p>';
            echo '</div>';
        }
        echo '</div><div class="panel"><div class="panel-title"><span>// Gemeldete Personen</span></div>';
        if (!$by) echo '<p class="muted">Noch keine Meldungen.</p>';
        foreach ($by as $target => $list) {
            echo '<details class="nx-item"><summary><b>' . e($list[0]['target_name'] ?: $target) . '</b> <code>' . e($target) . '</code> <span class="badge' . (count($list) >= $d['min'] ? ' red' : '') . '">' . count($list) . (count($list) >= $d['min'] ? ' · sichtbar' : '') . '</span> <a href="https://vrchat.com/home/user/' . e($target) . '" target="_blank" rel="noopener noreferrer">↗ VRChat</a></summary>';
            foreach ($list as $r) echo '<div class="nx-sub"><div class="muted small">#' . (int)$r['id'] . ' · von ' . e($r['reporter_name'] ?: $r['reporter']) . ' · ' . e(nx_adm_when($r['created'])) . ' · läuft ab ' . e(nx_adm_when($r['expires'])) . '</div>'
                . nx_adm_form('nx_warn', 'nx_warn_update', '<input type="hidden" name="id" value="' . (int)$r['id'] . '">' . $reasons($r['reason']) . ' <input type="text" name="name" value="' . e($r['target_name']) . '" placeholder="Anzeigename"> <input type="text" name="note" value="' . e($r['note']) . '" placeholder="Notiz"> <label>neu gültig <input type="number" name="days" min="0" max="365" value="0" style="width:70px"> Tage</label><textarea name="evidence" rows="2" style="width:100%">' . e($r['evidence']) . '</textarea><button class="btn btn-gold">Speichern</button>', '')
                . nx_adm_form('nx_warn', 'nx_warn_delete', '<input type="hidden" name="id" value="' . (int)$r['id'] . '"><button class="btn btn-sm btn-danger" onclick="return confirm(\'Meldung löschen?\')">Meldung löschen</button>') . '</div>';
            echo nx_adm_form('nx_warn', 'nx_warn_clear', '<input type="hidden" name="target" value="' . e($target) . '"><button class="btn btn-sm btn-danger" onclick="return confirm(\'Alle Meldungen zu dieser Person löschen?\')">Alle Meldungen löschen</button>') . '</details>';
        }
        echo '</div><div class="panel"><div class="panel-title"><span>// Protokoll</span></div><div class="nx-log">';
        foreach ($d['log'] as $l) echo '<div>' . e(nx_adm_when($l['ts'])) . ' · <b>' . e($l['action']) . '</b> ' . ($l['target'] ? '<code>' . e($l['target']) . '</code> ' : '') . '<span class="muted">' . e($l['actor']) . ' ' . e($l['detail']) . '</span></div>';
        echo '</div></div>';
        return;
    }
    if ($tab === 'nx_comm') {
        $m18 = nc_mod18_session();
        $q = nc_mod_queue(['vrc_id' => 'web', '_mod' => true, '_nsfw' => $m18, '_mod18' => $m18]);
        $posts = (int)$db->query("SELECT COUNT(*) FROM comm_posts WHERE status = 'visible'" . ($m18 ? '' : " AND rating = 'sfw'"))->fetchColumn();
        echo '<div class="kpis"><div class="kpi"><span class="k">Beiträge</span><span class="v">' . $posts . '</span></div><div class="kpi"><span class="k">Offene Meldungen</span><span class="v">' . count($q['reports']) . '</span></div>'
            . '<div class="kpi"><span class="k">Bilder zur Freigabe</span><span class="v">' . count($q['media']) . '</span></div><div class="kpi"><span class="k">Sanktionen</span><span class="v">' . count($q['sanctions']) . '</span></div></div>';
        $mod = function (string $do, string $label, array $f, string $cls = '', string $confirm = '') {
            $h = '<input type="hidden" name="do" value="' . e($do) . '">'; foreach ($f as $k => $v) $h .= '<input type="hidden" name="' . e($k) . '" value="' . e((string)$v) . '">';
            return nx_adm_form('nx_comm', 'nx_comm', $h . '<button class="btn btn-sm ' . $cls . '"' . ($confirm ? ' onclick="return confirm(\'' . e($confirm) . '\')"' : '') . '>' . $label . '</button>');
        };
        echo '<div class="panel"><div class="panel-title"><span>// Meldungen</span></div>' . nc_mod18_hint($m18);
        if (!$q['reports']) echo '<p class="muted">Keine offenen Meldungen.</p>';
        foreach ($q['reports'] as $r) {
            echo '<div class="nx-item"><div class="muted small">Beitrag #' . (int)$r['post_id'] . ' · ' . e(nx_adm_when($r['created'])) . ' · Grund: ' . e($r['reason']) . ($r['rating'] === 'nsfw' ? ' · 18+' : '') . ' · von <code>' . e($r['author']) . '</code></div>'
                . '<p>' . nl2br(e(mb_substr((string)$r['text'], 0, 500))) . '</p><div class="tools">'
                . $mod('hide', 'Ausblenden', ['id' => $r['post_id']]) . ($r['rating'] !== 'nsfw' ? $mod('nsfw', 'Als NSFW umstufen', ['id' => $r['post_id']]) : '')
                . $mod('delete', 'Löschen', ['id' => $r['post_id']], 'btn-danger', 'Beitrag löschen?') . $mod('mute', '24 h', ['vrc_id' => $r['author'], 'hours' => 24])
                . $mod('ban', 'Sperren', ['vrc_id' => $r['author']], 'btn-danger', 'Konto in der Community sperren?') . $mod('resolve', 'Erledigt', ['report' => $r['id']]) . '</div></div>';
        }
        echo '</div><div class="panel"><div class="panel-title"><span>// ' . ($m18 ? 'NSFW-Bilder' : 'Bilder') . ' zur Freigabe</span></div>';
        if (!$q['media']) echo '<p class="muted">Nichts zu prüfen.</p>';
        echo '<div class="nx-media">';
        foreach ($q['media'] as $m) echo '<figure><img loading="lazy" src="admin.php?tab=nx_comm&nx_img=' . e($m['id']) . '" alt=""><figcaption>' . $mod('media_ok', '✔', ['media' => $m['id']], 'btn-gold') . $mod('media_reject', '✖', ['media' => $m['id']], 'btn-danger') . '</figcaption></figure>';
        echo '</div></div><div class="panel"><div class="panel-title"><span>// Wartende Beiträge</span></div>';
        if (!$q['pending']) echo '<p class="muted">–</p>';
        foreach ($q['pending'] as $p) echo '<div class="nx-item"><div class="muted small">#' . (int)$p['id'] . ' · ' . e($p['name'] ?: $p['author']) . ' · ' . e($p['rating']) . '</div><p>' . nl2br(e(mb_substr($p['text'], 0, 500))) . '</p><div class="tools">' . $mod('approve', 'Freigeben', ['id' => $p['id']], 'btn-gold') . $mod('delete', '🗑', ['id' => $p['id']], 'btn-danger', 'Beitrag löschen?') . '</div></div>';
        echo '</div><div class="panel"><div class="panel-title"><span>// Sanktionen</span></div>';
        foreach ($q['sanctions'] as $s) echo '<div class="nx-item"><code>' . e($s['vrc_id']) . '</code> ' . ($s['banned'] ? 'gesperrt' : 'bis ' . e(nx_adm_when($s['mute_until']))) . ($s['note'] ? ' · ' . e($s['note']) : '') . ' ' . $mod('unban', 'Aufheben', ['vrc_id' => $s['vrc_id']]) . '</div>';
        echo nx_adm_form('nx_comm', 'nx_comm', '<input type="hidden" name="do" value="mute"><input type="text" name="vrc_id" placeholder="usr_…"> <input type="number" name="hours" min="1" max="2160" value="24" style="width:80px"> Std. <input type="text" name="note" placeholder="Notiz"> <button class="btn">Stummschalten</button>', '');
        echo '</div>';
        // 9.6: Nexus Pulse – Subreddits frei wählbar
        if (!function_exists('mk_base_url')) require_once __DIR__ . '/../modules/market.php';
        $subs = np_subs_all(); for ($i = 0; $i < 3; $i++) $subs[] = ['key' => '', 'name' => '', 'adult' => false, 'enabled' => true];
        $rows = ''; foreach ($subs as $i => $s) $rows .= '<tr><td>r/ <input type="text" name="pn[' . $i . ']" value="' . e($s['name']) . '" maxlength="21" pattern="[A-Za-z0-9_]{2,21}" placeholder="Name" style="width:170px"></td>'
            . '<td><label><input type="checkbox" name="pa[' . $i . ']" value="1"' . ($s['adult'] ? ' checked' : '') . '> 18+</label></td><td><label><input type="checkbox" name="pe[' . $i . ']" value="1"' . ($s['enabled'] ? ' checked' : '') . '> an</label></td></tr>';
        echo '<div class="panel"><div class="panel-title"><span>// Nexus Pulse: Subreddits</span></div><p class="muted small">Diese Liste nutzen App, Nexus Web, Widget und Web-API. 18+-Einträge erscheinen nur mit Nexus-Konto + Verified 18+ + NSFW an – nie öffentlich und nie im RSS. Name leer = Eintrag entfernen. Quelle: Reddit-API (mit Schlüssel) oder Open RSS.</p>'
            . nx_adm_form('nx_comm', 'nx_pulse_subs', '<table class="tbl"><tbody>' . $rows . '</tbody></table> <button class="btn btn-gold">Speichern</button>', '');
        $pub = array_filter(np_subs(false));
        echo '<p class="muted small" style="margin-top:10px">Für Discord: Bot-Dashboard → Auto-Posts → RSS → Adresse …</p>';
        foreach ($pub as $s) echo '<div class="small"><b>r/' . e($s['name']) . '</b> <code>' . e(rtrim(mk_base_url(), '/') . '/nexuspulse.php?rss=' . $s['key']) . '</code></div>';
        if (!$pub) echo '<p class="muted small">Kein jugendfreier Subreddit eingeschaltet.</p>';
        echo '</div><div class="panel"><div class="panel-title"><span>// Protokoll</span></div><div class="nx-log">';
        foreach ($q['log'] as $l) echo '<div>' . e(nx_adm_when($l['ts'])) . ' · <b>' . e($l['action']) . '</b> ' . ($l['target'] ? '<code>' . e($l['target']) . '</code> ' : '') . '<span class="muted">' . e($l['actor']) . ' ' . e($l['detail']) . '</span></div>';
        echo '</div></div>';
        return;
    }
    if ($tab === 'nx_cadm') { admin_nexus_cadm_view(); return; }
    if ($tab === 'nx_chat') {
        $devs = $db->query('SELECT d.*, a.display_name, (SELECT COUNT(*) FROM chat_opks o WHERE o.device_id = d.device_id) AS opks, (SELECT COUNT(*) FROM chat_inbox i WHERE i.to_device = d.device_id) AS waiting FROM chat_devices d LEFT JOIN nexus_accounts a ON a.vrc_id = d.vrc_id ORDER BY d.last_seen DESC LIMIT 500')->fetchAll(PDO::FETCH_ASSOC);
        $wait = (int)$db->query('SELECT COUNT(*) FROM chat_inbox')->fetchColumn();
        echo '<div class="kpis"><div class="kpi"><span class="k">Chat-Geräte</span><span class="v">' . count($devs) . '</span></div><div class="kpi"><span class="k">Wartende Nachrichten</span><span class="v">' . $wait . '</span></div></div>';
        echo '<div class="panel"><div class="panel-title"><span>// Geräte</span></div><p class="muted small">Ende-zu-Ende-verschlüsselt: Hier stehen nur öffentliche Schlüssel und Zähler – Inhalte kann auch die Webseite nicht lesen. Nachrichten werden nach dem Abholen bzw. spätestens nach 30 Tagen gelöscht.</p>'
            . '<div class="tbl-wrap"><table class="tbl"><thead><tr><th>Konto</th><th>Gerät</th><th>Einmal-Schlüssel</th><th>Wartend</th><th>Angemeldet</th><th>Zuletzt</th><th></th></tr></thead><tbody>';
        foreach ($devs as $d) echo '<tr><td>' . e($d['display_name'] ?: $d['vrc_id']) . '</td><td><code>' . e($d['device_id']) . '</code></td><td>' . (int)$d['opks'] . '</td><td>' . (int)$d['waiting'] . '</td><td>' . e(nx_adm_when($d['created'])) . '</td><td>' . e(nx_adm_when($d['last_seen'])) . '</td><td>'
            . nx_adm_form('nx_chat', 'nx_chat_remove', '<input type="hidden" name="device" value="' . e($d['device_id']) . '"><button class="btn btn-sm btn-danger" onclick="return confirm(\'Gerät entfernen? Wartende Nachrichten gehen verloren.\')">Entfernen</button>') . '</td></tr>';
        if (!$devs) echo '<tr><td colspan="7" class="muted">Noch keine Chat-Geräte.</td></tr>';
        echo '</tbody></table></div></div>';
    }
}
