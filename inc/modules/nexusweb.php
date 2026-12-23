<?php
/**
 * Nexus Web – Community, Pulse und 18+-Bereich im Browser.
 * Die Webseite ist schon über VRChat angemeldet (nexus.php), daher steht die VRChat-ID fest: daraus wird das Nexus-Konto
 * (gleiches Konto wie in der App). Moderator = Recht „nexus.community“ auf der Webseite. NSFW wird bei JEDER Anfrage
 * serverseitig geprüft (Verified 18+ und NSFW-Schalter), genau wie in nexuscomm.php.
 */
require_once __DIR__ . '/nexusacct.php';
require_once __DIR__ . '/nexuscomm.php';
require_once __DIR__ . '/nexuspulse.php';

/**
 * 🔞 Reiter „18+ / ERP“ überhaupt ins HTML von nexus.php? Nur mit offenem Tor: Verified 18+, keine Vorschau, kein Not-Aus, 18+-Sperre, Auszeit
 * oder Ein-Klick-Privat. Der eigene NSFW-Schalter zählt hier bewusst nicht – er sitzt in diesem Reiter. Bei Fehlern: zu.
 */
function nxweb_erp_open(array $me): bool {
    try {
        require_once __DIR__ . '/age18acc.php'; require_once __DIR__ . '/hebel18.php'; require_once __DIR__ . '/auszeit18.php';
        $uid = (int)($me['id'] ?? 0);
        return $uid > 0 && empty($me['preview']) && !nx_panic_on() && hb18_user_ok($uid, $me) && !az18_blocked($uid) && !acc18_private($uid) && v18_valid_uid($uid);
    } catch (Throwable $e) { return false; }
}
/** Nexus-Konto zur VRChat-Anmeldung dieses Webseiten-Benutzers (legt es bei Bedarf an) */
function nxweb_who(int $uid): array {
    $acc = vrc_account($uid);
    if (!$acc) throw new NcError('Bitte zuerst mit VRChat verbinden.');
    $vid = strtolower((string)($acc['vrc_id'] ?? ''));
    if (!nx_uid_ok($vid)) throw new NcError('VRChat-Konto unbekannt.');
    $name = (string)($acc['me']['displayName'] ?? $acc['display_name'] ?? '');
    $ro = !empty((current_user() ?? [])['preview']);   // „Ansicht als Rolle“: nur lesen – kein Konto anlegen, nicht zusammenführen, kein last_seen
    if (!$ro && !nx_account($vid)) {
        nx_db()->prepare('INSERT INTO nexus_accounts (vrc_id, display_name, created, last_seen, age_status, age_checked, age_until, nsfw_on, banned) VALUES (?, ?, ?, ?, \'\', 0, 0, 0, 0)')
            ->execute([$vid, mb_substr(trim($name), 0, 60), nx_now(), nx_now()]);
        nw_log($vid, 'Nexus-Konto angelegt', $vid, 'Webseite');
    }
    if (!$ro && vrc_users_for($vid) === [$uid]) gid_merge_soft($uid, $vid);   // GhostCommunity: bisheriges GhostID-Konto (gn_<uid>) übernehmen
    $a = nx_account($vid);
    if (!$a && $ro) $a = ['vrc_id' => $vid, 'display_name' => mb_substr(trim($name), 0, 60), 'created' => 0, 'last_seen' => 0, 'age_status' => '', 'age_checked' => 0, 'age_until' => 0, 'nsfw_on' => 0, 'banned' => 0];
    if (!empty($a['banned'])) throw new NcError('Dieses Konto ist gesperrt.');
    // 9.4: Altersstatus wird hier nicht mehr übernommen – nur über „18+ über VRChat bestätigen“ auf dem eigenen Profil (me.php#age)
    if (!$ro) nx_db()->prepare('UPDATE nexus_accounts SET last_seen = ? WHERE vrc_id = ?')->execute([nx_now(), $vid]);
    $a['_mod'] = function_exists('can') && can('nexus.community');
    $a['_mod18'] = $a['_mod'] && nc_mod18_session($uid);   // 🔞 18+-Einträge der Moderation: nur wirksame 18+-Moderatoren
    require_once __DIR__ . '/auszeit18.php';
    require_once __DIR__ . '/age18acc.php';
    $a['_nsfw'] = nx_nsfw_allowed($a) && !az18_blocked($uid);   // 🔞 18+-Auszeit dieser Sitzung
    if (acc18_private($uid)) $a['_nsfw'] = false;   // Ein-Klick-Privat an irgendeiner Kennung des Kontos
    if ($ro) { $a['_nsfw'] = false; $a['_mod18'] = false; }   // „Ansicht als Rolle“: nie 18+-Inhalt (Stopp/Pause/Beenden gehen immer, nexusplus.php)
    $a['_docs'] = function_exists('can') && can('docs.access');   // Planungs-Boards der Clubs (CryptPad-Links) sehen nur Mitglieder mit diesem Recht
    return $a;
}

/** Alle nw_*-Aktionen aus nexus.php */
function nxweb_action(int $uid, string $act, array $in): array { return nx_out_public(nxweb_action_raw($uid, $act, $in)); }
function nxweb_action_raw(int $uid, string $act, array $in): array {
    $who = nxweb_who($uid);
    $J = function (string $k) use ($in) { $v = json_decode((string)($in[$k] ?? ''), true); return is_array($v) ? $v : []; };
    // 7.0 Clubs & Events: gleiche Aktionen wie nexusclubs.php (App), Daten als JSON im Feld „data“
    if (strpos($act, 'nw_club_') === 0) {
        require_once __DIR__ . '/clubs.php';
        $sub = substr($act, 8); $data = $J('data');
        if (clv_writes($sub, $data) && !empty((current_user() ?? [])['preview'])) throw new NcError('Nicht während „Ansicht als Rolle“.');   // Sprachräume ändern: wie in GhostCommunity
        return cl_action($who, $sub, $data);
    }
    if (strpos($act, 'nw_sb_') === 0) { require_once __DIR__ . '/wiki.php'; return sb_action($who, substr($act, 6), $J('data')); }   // 7.2 Steckbriefe & Creator
    switch ($act) {
        case 'nw_me': {
            $a = nx_public($who);
            require_once __DIR__ . '/auszeit18.php';
            $az = empty($who['_nsfw']) && az18_reopen_due(current_user()) ? ['az18' => true] : [];   // nur für Berechtigte: Hinweis statt „NSFW ist aus“
            return $az + ['account' => $a, 'mod' => $who['_mod'], 'nsfw' => $who['_nsfw'], 'reactions' => NC_REACTIONS, 'sanction' => nc_sanction($who['vrc_id']),
                    'pulse' => np_cfg()['id'] !== '',
                    'subs' => array_map(fn($s) => ['key' => $s['key'], 'name' => $s['name'], 'adult' => $s['adult']], np_subs(!empty($who['_nsfw'])))];   // 9.6: Liste aus der Zentrale (18+ nur freigeschaltet)
        }
        case 'nw_nsfw': return ['account' => nx_set_nsfw($who, !empty($in['on']) && $in['on'] !== '0'), 'msg' => !empty($in['on']) && $in['on'] !== '0' ? 'NSFW eingeschaltet.' : 'NSFW ausgeschaltet.'];
        // ---------- Community ----------
        case 'nw_feed': return ['items' => nc_feed($who, (string)($in['rating'] ?? 'sfw'), (int)($in['before'] ?? 0), (string)($in['author'] ?? ''), ['q' => (string)($in['q'] ?? ''), 'tag' => (string)($in['tag'] ?? ''), 'mode' => (string)($in['mode'] ?? '')])];
        case 'nw_save': return nc_save($who, (int)($in['id'] ?? 0), ($in['on'] ?? '') === '1');
        case 'nw_follow': return nc_follow($who, (string)($in['id'] ?? ''), ($in['on'] ?? '') === '1');
        case 'nw_follows': return nc_follows($who);
        case 'nw_trends': return nc_trends($who, (string)($in['rating'] ?? 'sfw'));
        case 'nw_inbox': return nc_inbox($who, ($in['seen'] ?? '') === '1');
        case 'nw_req_list': return nc_req_list($who);
        case 'nw_req_send': return nc_req_send($who, (string)($in['id'] ?? ''), (string)($in['message'] ?? ''), (string)($in['limits'] ?? ''));
        case 'nw_req_answer': return nc_req_answer($who, (int)($in['id'] ?? 0), ($in['accept'] ?? '') === '1');
        case 'nw_req_withdraw': return nc_req_withdraw($who, (int)($in['id'] ?? 0));
        case 'nw_compat': return nc_compat($who, (string)($in['id'] ?? ''));
        case 'nw_sess_start': return nc_sess_start($who, (string)($in['id'] ?? ''), $J('terms'));
        case 'nw_sess_answer': return nc_sess_answer($who, (int)($in['id'] ?? 0), ($in['agree'] ?? '') === '1', $J('terms'));
        case 'nw_sess_end': return nc_sess_end($who, (int)($in['id'] ?? 0), (string)($in['reason'] ?? 'done'));
        case 'nw_thread': return nc_thread($who, (int)($in['id'] ?? 0));
        case 'nw_post': return nc_create($who, ['text' => (string)($in['text'] ?? ''), 'rating' => (string)($in['rating'] ?? 'sfw'), 'parent' => (int)($in['parent'] ?? 0), 'media' => $J('media')]);
        case 'nw_edit': return nc_edit($who, (int)($in['id'] ?? 0), (string)($in['text'] ?? ''));
        case 'nw_delete': return nc_delete($who, (int)($in['id'] ?? 0));
        case 'nw_react': return nc_react($who, (int)($in['id'] ?? 0), (string)($in['emoji'] ?? ''));
        case 'nw_report': return nc_report($who, (int)($in['id'] ?? 0), (string)($in['reason'] ?? ''), (string)($in['category'] ?? ''));
        case 'nw_upload': return nc_upload($who, ['data' => (string)($in['data'] ?? ''), 'rating' => (string)($in['rating'] ?? 'sfw')]);
        case 'nw_profile': return ['profile' => nc_profile($who, trim((string)($in['id'] ?? '')) !== '' ? (string)$in['id'] : (string)$who['vrc_id'])];
        case 'nw_profile_save': return ['profile' => nc_profile_save($who, $J('profile')), 'msg' => 'Profil gespeichert.'];
        case 'nw_mod_queue': return nc_mod_queue($who);
        case 'nw_mod': return nc_mod($who, (string)($in['do'] ?? ''), $J('data'));
        // ---------- Pulse ----------
        case 'nw_pulse': {
            $src = (string)($in['src'] ?? 'vrchat');
            if ($src === 'vrchat') return ['items' => np_steam()];
            // 9.6: „sub:<schluessel>“ aus der Liste; „reddit“/„erp“ bleiben für ältere Seiten (r/VRChat bzw. r/VRchatERP)
            $key = strncmp($src, 'sub:', 4) === 0 ? substr($src, 4) : ($src === 'erp' ? 'vrchaterp' : 'vrchat');
            $e = np_sub($key);
            if (!$e) throw new NcError('Unbekannter Subreddit.');
            if ($e['adult']) nc_need_nsfw($who);
            return ['items' => np_feed($e['key'], (string)($in['sort'] ?? 'new'), np_owner_uid($uid))];
        }
        case 'nw_pulse_comments': {
            if (!preg_match('#^https://(?:www\.|old\.)?reddit\.com/r/([A-Za-z0-9_]{2,21})/comments/([a-z0-9]{2,12})/#i', (string)($in['url'] ?? ''), $m)) throw new NcError('Kein Reddit-Beitrag.');
            $e = np_sub($m[1]);
            if (!$e) throw new NcError('Unbekannter Subreddit.');
            if ($e['adult']) nc_need_nsfw($who);
            return ['items' => np_comments($e['key'], $m[2])];
        }
    }
    throw new NcError('Unbekannte Aktion.');
}
