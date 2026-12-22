<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Konto löschen (Art. 17 DSGVO) – DIE EINE Stelle für alle Löschwege: „Mein Bereich“ (me_delete), Admin einzeln und gebündelt (admin.php)
 * und das Nachholen durch die Aufgabe „cleanup“.
 *
 * Aufbau:
 *  1. Kennungen der Person sammeln (Konto-Nummer, Benutzername, E-Mail, VRChat-IDs, die nur ihr gehören, gn_<Nummer>) und als Auftrag in den
 *     Einstellungen vormerken (settings „konto_loeschung_<Nummer>“).
 *  2. Schritte nacheinander, jeder einzeln abgesichert: Module mit eigenen Dateien/Nebenwirkungen, Community/Clubs/Inhalte, danach der
 *     Tabellen-Durchlauf KL_REGELN (Netz unter den Modul-Funktionen), Protokolle pseudonymisieren, zuletzt das Konto.
 *  3. Fehlgeschlagene Schritte bleiben im Auftrag stehen, werden protokolliert und von kl_nachholen() erneut versucht.
 *
 * Bewusst erhalten (Gründe in KL_BLEIBT): Sanktionen samt GhostID↔VRChat-Zuordnung (ghostid.php gid_forget_user), GhostMail-Postfächer
 * (mailreg.php legt sie nur still), Daten anderer Personen, die die Person nur nennen (Freundeslisten, Blockierungen).
 *
 * Neue Tabelle mit Konto-Spalte? → in KL_REGELN oder KL_BLEIBT eintragen, sonst schlägt tools/tests/konto_loeschen_test.php fehl.
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/logs.php';

/**
 * Tabellen-Durchlauf. Schlüssel „<Datenbank-Modul>.<Tabelle>“, je Regel [Art, Spalte, Wirkung, Zusatzbedingung?].
 * Art: u = Konto-Nummer · c = Community-Kennungen (VRChat-IDs der Person + gn_<Nummer>) · n = Benutzername · v = „u:<Nummer>“ · e = E-Mail
 * Wirkung: null = Zeile löschen, sonst Spalte => neuer Wert ('@' = „geloeschte-<Nummer>“)
 */
const KL_REGELN = [
    // ---------- Webseite ----------
    'site.ab_favs' => [['u', 'user_id', null]], 'site.ab_lists' => [['u', 'user_id', null]], 'site.ab_imports' => [['u', 'user_id', null]],
    'site.ab_pending' => [['u', 'user_id', null]], 'site.ab_rate' => [['u', 'user_id', null]], 'site.ab_reports' => [['u', 'user_id', null]],
    'site.ab_bases' => [['u', 'submitted_by', ['submitted_by' => null]]],
    'site.admin_approvals' => [['u', 'requester_id', ['requester_id' => 0, 'requester' => '@']], ['n', 'decided_by', ['decided_by' => '@']]],
    'site.admin_devices' => [['u', 'user_id', null], ['u', 'created_by', ['created_by' => 0, 'created_name' => '@']], ['n', 'revoked_by', ['revoked_by' => '@']]],
    'site.adult_pp' => [['u', 'user_id', null], ['n', 'granted_by', ['granted_by' => '@']], ['n', 'ended_by', ['ended_by' => '@']]],
    'site.age_manual_acc' => [['u', 'user_id', null], ['n', 'granted_by', ['granted_by' => '@']], ['n', 'ended_by', ['ended_by' => '@']]],
    'site.am_hits' => [['u', 'user_id', null]], 'site.am_reports' => [['u', 'user_id', null]],
    'site.am_queue' => [['u', 'user_id', null], ['u', 'decided_by', ['decided_by' => 0]], ['u', 'appeal_by', ['appeal_by' => 0]]],
    'site.am_rules' => [['u', 'updated_by', ['updated_by' => 0]]],
    'site.ap_blocks' => [['u', 'user_id', null]], 'site.ap_followers' => [['u', 'user_id', null]], 'site.ap_move' => [['u', 'user_id', null]], 'site.ap_sent' => [['u', 'user_id', null]],
    'site.api_keys' => [['u', 'user_id', null]],
    'site.archive_notes' => [['u', 'author_id', ['author_id' => 0]]],
    'site.avatar_log' => [['u', 'user_id', null]],
    'site.avatar_report' => [['u', 'user_id', null], ['u', 'reporter', null], ['u', 'handled_by', ['handled_by' => 0]]],
    'site.ban_log' => [['u', 'actor_id', ['actor_id' => 0, 'actor' => '@']]],
    'site.bans' => [['u', 'created_by', ['created_by' => 0, 'created_name' => '@']], ['n', 'lifted_name', ['lifted_name' => '@']]],
    'site.chat18_optin' => [['u', 'user_id', null]],
    'site.collab_posts' => [['u', 'user_id', null]], 'site.collab_reports' => [['u', 'user_id', null]], 'site.collab_requests' => [['u', 'user_id', null]],
    'site.creator_items' => [['u', 'user_id', null]], 'site.creator_links' => [['u', 'user_id', null]], 'site.creator_offers' => [['u', 'user_id', null]],
    'site.creator_pages' => [['u', 'user_id', null]], 'site.creator_requests' => [['u', 'user_id', null]], 'site.creator_stats' => [['u', 'creator_id', null]],
    'site.creator_wait' => [['u', 'user_id', null], ['u', 'creator_id', null]],
    'site.creator_reports' => [['u', 'reporter', null], ['n', 'handled_by', ['handled_by' => '@']]],
    'site.creator_verify' => [['u', 'user_id', null], ['n', 'decided_by', ['decided_by' => '@']]],
    'site.cs_events' => [['u', 'created_by', ['created_by' => 0]]], 'site.cs_invites' => [['u', 'created_by', ['created_by' => 0]]],
    'site.cs_log' => [['u', 'actor_id', ['actor_id' => 0]], ['u', 'target_id', ['target_id' => 0]]],
    'site.cs_members' => [['u', 'user_id', null], ['u', 'decided_by', ['decided_by' => 0]]],
    'site.cs_posts' => [['u', 'user_id', null]],   // Platzhalter mit Antworten anderer setzt cs_delete_user vorher auf user_id 0
    'site.cs_reports' => [['u', 'user_id', null]],
    'site.cs_spaces' => [['u', 'owner_id', ['owner_id' => 0]]],   // Übertragen/Löschen: cs_delete_user
    'site.ct_contests' => [['u', 'created_by', ['created_by' => 0]]],
    'site.ct_entries' => [['u', 'user_id', null]], 'site.ct_votes' => [['u', 'user_id', null]],
    'site.dcs_granted' => [['c', 'vrc_id', null]], 'site.dcs_grants' => [['c', 'vrc_id', null]], 'site.dcs_members' => [['c', 'vrc_id', null]], 'site.dcs_queue' => [['c', 'vrc_id', null]],
    'site.dcs_guilds' => [['u', 'linked_by', ['linked_by' => 0]], ['u', 'updated_by', ['updated_by' => 0]]],
    'site.dr_sessions' => [['u', 'user_id', null]], 'site.dr_tickets' => [['u', 'user_id', null]],
    'site.feedback_items' => [['u', 'user_id', null]], 'site.feedback_votes' => [['u', 'user_id', null]],
    'site.feedback_replies' => [['u', 'user_id', ['user_id' => 0]]],
    'site.g18_consent' => [['u', 'user_id', null]], 'site.g18_keys' => [['u', 'user_id', null]], 'site.g18_kink_match' => [['u', 'user_id', null]],
    'site.g18_match_optin' => [['u', 'a', null], ['u', 'b', null]], 'site.g18_optin' => [['u', 'user_id', null]], 'site.g18_profile_show' => [['u', 'user_id', null]],
    'site.g18_remote_grant' => [['u', 'owner', null], ['u', 'partner', null], ['u', 'ended_by', ['ended_by' => 0]]],
    'site.g18_remote_tok' => [['u', 'user_id', null]], 'site.g18_share' => [['u', 'owner', null], ['u', 'peer', null]], 'site.g18_vault' => [['u', 'user_id', null]],
    'site.gid_public' => [['u', 'user_id', null]],
    'site.gm_images' => [['u', 'user_id', ['user_id' => 0]]],   // unbenutzte Bilder samt Datei löscht der Schritt „inhalte“, verwendete (Team-Inhalte) bleiben ohne Bezug
    'site.gm_reports' => [['u', 'user_id', ['user_id' => 0]]],
    'site.gn_reviews' => [['u', 'user_id', null]],
    'site.gsa_requests' => [['u', 'user_id', null], ['u', 'decided_by', ['decided_by' => 0]]],
    'site.help_revs' => [['u', 'user_id', ['user_id' => 0]]], 'site.help_texts' => [['u', 'updated_by', ['updated_by' => 0]]],
    'site.i18n_suggest' => [['u', 'user_id', null], ['u', 'decided_by', ['decided_by' => 0]]],
    'site.idcheck_requests' => [['u', 'user_id', null], ['c', 'vrc_id', null], ['n', 'decided_by', ['decided_by' => '@']]],
    'site.idcheck_vctask' => [['u', 'user_id', null]], 'site.idcheck_video' => [['u', 'user_id', null]],
    'site.inbox_alias' => [['u', 'user_id', null]], 'site.inbox_folder' => [['u', 'user_id', null]], 'site.inbox_mail' => [['u', 'user_id', null]],
    'site.inbox_rule' => [['u', 'user_id', null]], 'site.inbox_sender' => [['u', 'user_id', null]], 'site.inbox_sent' => [['u', 'user_id', null]],
    'site.inbox_vacation' => [['u', 'user_id', null]], 'site.inbox_vacation_log' => [['u', 'user_id', null]],
    'site.invites' => [['n', 'created_by', ['created_by' => '@']]],
    'site.kofi_codes' => [['u', 'user_id', null]], 'site.kofi_members' => [['u', 'user_id', null]],
    'site.kofi_pending' => [['u', 'user_id', null], ['u', 'done_by', ['done_by' => 0]]],
    'site.mail_app_pw' => [['u', 'user_id', null]], 'site.mail_submit_log' => [['u', 'user_id', null]], 'site.mailcow_imap' => [['u', 'user_id', null]],
    'site.mcc_actions' => [['u', 'user_id', null]], 'site.mcc_codes' => [['u', 'user_id', null]], 'site.mcc_tokens' => [['u', 'user_id', null]],
    'site.mkt_assets' => [['u', 'owner', null]], 'site.mkt_packages' => [['u', 'owner', null]],
    'site.mkt_ratings' => [['u', 'user_id', null]], 'site.mkt_scene_keys' => [['u', 'user_id', null]], 'site.mkt_seller_badge' => [['u', 'user_id', null], ['c', 'vrc_id', null]],
    'site.mkt_reports' => [['u', 'user_id', ['user_id' => 0]], ['u', 'handled_by', ['handled_by' => 0]]],
    'site.mkt_start' => [['u', 'by_user', ['by_user' => 0]]],
    'site.mstdn_age' => [['u', 'user_id', null]],
    'site.mxa_sessions' => [['u', 'user_id', null]], 'site.mxa_tickets' => [['u', 'user_id', null]],
    'site.news_issues' => [['u', 'created_by', ['created_by' => 0]]], 'site.news_log' => [['n', 'actor', ['actor' => '@']]],
    'site.news_subs' => [['u', 'user_id', null], ['e', 'email', null], ['u', 'link_uid', ['link_uid' => 0, 'link_hash' => '']]],
    'site.oauth_apps' => [['u', 'user_id', null]], 'site.oauth_codes' => [['u', 'user_id', null]], 'site.oauth_grants' => [['u', 'user_id', null]],
    'site.pages' => [['u', 'created_by', ['created_by' => null]]],
    'site.pw_links' => [['u', 'user_id', null], ['u', 'created_by', ['created_by' => 0]]],
    'site.push_subs' => [['u', 'user_id', null]],
    'site.roadmap_vote_log' => [['u', 'user_id', null]], 'site.roadmap_votes' => [['u', 'user_id', null]],
    'site.rules_sets' => [['u', 'user_id', ['user_id' => 0, 'user_name' => '@']]], 'site.rules_tr' => [['u', 'user_id', ['user_id' => 0, 'user_name' => '@']]],
    'site.sc_items' => [['u', 'created_by', ['created_by' => 0]]],
    'site.status_notes' => [['n', 'author', ['author' => '@']]],
    'site.strip_optin' => [['u', 'user_id', null]], 'site.t18_unlock' => [['u', 'user_id', null]],
    'site.team_tickets' => [['u', 'user_id', null], ['u', 'decided_by', ['decided_by' => 0]]],
    'site.tg_links' => [['u', 'user_id', null]],
    'site.tu_feedback' => [['v', 'voter', null]], 'site.tu_seen' => [['v', 'voter', null]],
    'site.tu_tutorials' => [['u', 'author_id', null], ['u', 'reviewer_id', ['reviewer_id' => 0]]],
    'site.upload_bans' => [['u', 'user_id', null], ['u', 'by_id', ['by_id' => 0]]],
    'site.upload_files' => [['u', 'user_id', ['user_id' => 0, 'orig_name' => '', 'ip_hash' => '']], ['u', 'mod_by', ['mod_by' => 0]]],
    'site.upload_reports' => [['u', 'user_id', ['user_id' => 0, 'contact' => '', 'ip_hash' => '']], ['u', 'handled_by', ['handled_by' => 0]]],
    'site.user_avatar' => [['u', 'user_id', null], ['u', 'removed_by', ['removed_by' => 0]]],
    'site.user_kv' => [['u', 'user_id', null]], 'site.user_prefs' => [['u', 'user_id', null]],
    'site.user_roles' => [['u', 'user_id', null], ['u', 'added_by', ['added_by' => 0]]],
    'site.user_sessions' => [['u', 'user_id', null]],
    'site.voice_audit' => [['u', 'user_id', null]], 'site.voice_tokens' => [['u', 'user_id', null]], 'site.voice_vrcgroups' => [['u', 'user_id', null]],
    'site.voiceweb_tokens' => [['u', 'user_id', null]],
    'site.vpn_entzug' => [['u', 'konto_id', ['konto_id' => 0, 'name' => '@']], ['u', 'by_uid', ['by_uid' => 0]]],   // der gesperrte Schlüssel bleibt gesperrt
    'site.vpn_versuche' => [['u', 'user_id', null]],
    'site.vrcg_account' => [['u', 'connected_by', ['connected_by' => 0]]],
    'site.vrcg_events' => [['u', 'optin_by', ['optin_by' => 0]]],
    'site.vrcg_requests' => [['c', 'vrc_user', null], ['n', 'decided_by', ['decided_by' => '@']]],
    'site.webauthn_credentials' => [['u', 'user_id', null]],
    // ---------- Live-Feed ----------
    'feed.item_state' => [['u', 'user_id', null]],
    // ---------- VRC Nexus: Konto, Community, Clubs, Chat ----------
    'vrchat.accounts' => [['u', 'user_id', null]],
    'vrchat.adult_couples' => [['c', 'a', null], ['c', 'b', null]],
    'vrchat.adult_templates' => [['c', 'author', null]], 'vrchat.adult_tpl_votes' => [['c', 'vrc_id', null]],
    'vrchat.adult_tpl_reports' => [['c', 'vrc_id', ['vrc_id' => '']]],
    'vrchat.album_albums' => [['c', 'owner', ['owner' => '']]], 'vrchat.album_members' => [['c', 'vrc_id', null]],
    'vrchat.album_photos' => [['c', 'author', ['author' => '']]],
    'vrchat.album_reports' => [['c', 'author', ['author' => '']], ['c', 'reporter', ['reporter' => '']], ['c', 'resolver', ['resolver' => '']]],
    'vrchat.chat_blobs' => [['c', 'owner', null]], 'vrchat.chat_blocks' => [['c', 'owner', null]],
    'vrchat.chat_devices' => [['c', 'vrc_id', null], ['u', 'gn_uid', null]],
    'vrchat.chat_eph' => [['c', 'from_uid', null]], 'vrchat.chat_inbox' => [['c', 'from_uid', null], ['c', 'to_uid', null]],
    'vrchat.chat_mentions' => [['c', 'from_uid', null], ['c', 'to_uid', null]], 'vrchat.chat_wait' => [['c', 'from_uid', null], ['c', 'to_uid', null]],
    'vrchat.client_state' => [['u', 'user_id', null]], 'vrchat.client_tokens' => [['u', 'user_id', null]],
    'vrchat.club_attend_opt' => [['c', 'vrc_id', null]], 'vrchat.club_bans' => [['c', 'by_id', ['by_id' => '']]],
    'vrchat.club_chat_link' => [['c', 'set_by', ['set_by' => '']]],
    'vrchat.club_checkins' => [['c', 'vrc_id', null], ['c', 'by_id', ['by_id' => '']]],
    'vrchat.club_events' => [['c', 'created_by', ['created_by' => '']]],
    'vrchat.club_gallery' => [['c', 'author', null]], 'vrchat.club_invites' => [['c', 'created_by', null]],
    'vrchat.club_members' => [['c', 'vrc_id', null, "status <> 'banned'"]],
    'vrchat.club_modlog' => [['c', 'actor', ['actor' => '']], ['c', 'target', ['target' => '', 'detail' => '']]],
    'vrchat.club_points' => [['c', 'vrc_id', null]], 'vrchat.club_posts' => [['c', 'author', null]], 'vrchat.club_rsvp' => [['c', 'vrc_id', null]],
    'vrchat.club_stage' => [['c', 'vrc_id', null]], 'vrchat.club_stage_state' => [['c', 'opened_by', ['opened_by' => '']]],
    'vrchat.club_tasks' => [['c', 'assignee', ['assignee' => '']], ['c', 'done_by', ['done_by' => '']], ['c', 'created_by', ['created_by' => '']]],
    'vrchat.club_ticket_msgs' => [['c', 'author', null]], 'vrchat.club_tickets' => [['c', 'author', null]],
    'vrchat.clubs' => [['c', 'owner', ['owner' => '']]],   // Übertragen/Löschen: Schritt „clubs“
    'vrchat.comm_audit' => [['c', 'actor', ['actor' => '']], ['c', 'target', ['target' => '', 'detail' => '']]],
    'vrchat.comm_follows' => [['c', 'vrc_id', null], ['c', 'target', null]],
    'vrchat.comm_media' => [['c', 'owner', null]], 'vrchat.comm_overwrites' => [['c', 'target', null]],
    'vrchat.comm_pins' => [['c', 'by_id', ['by_id' => '']]],
    'vrchat.comm_posts' => [['c', 'author', null]],   // Platzhalter setzt der Schritt „community“ vorher auf author ''
    'vrchat.comm_profiles' => [['c', 'vrc_id', null]], 'vrchat.comm_reactions' => [['c', 'vrc_id', null]],
    'vrchat.comm_reports' => [['c', 'reporter', ['reporter' => '']], ['c', 'resolver', ['resolver' => '']]],
    'vrchat.comm_requests' => [['c', 'from_id', null], ['c', 'to_id', null]],
    'vrchat.comm_role_members' => [['c', 'vrc_id', null]], 'vrchat.comm_room_enc' => [['c', 'author', null]],
    'vrchat.comm_room_enc_reports' => [['c', 'author', ['author' => '', 'plaintext' => '']], ['c', 'reporter', ['reporter' => '']], ['c', 'resolver', ['resolver' => '']]],
    'vrchat.comm_room_seen' => [['c', 'vrc_id', null]], 'vrchat.comm_rooms' => [['c', 'by_id', ['by_id' => '']]],
    'vrchat.comm_sanctions' => [['c', 'by_id', ['by_id' => '']]],
    'vrchat.comm_saves' => [['c', 'vrc_id', null]], 'vrchat.comm_seen' => [['c', 'vrc_id', null]],
    'vrchat.comm_sessions' => [['c', 'a_id', null], ['c', 'b_id', null], ['c', 'ended_by', ['ended_by' => '']]],
    'vrchat.comm_srv_sanctions' => [['c', 'by_id', ['by_id' => '']]],
    'vrchat.comm_world_notes' => [['c', 'author', null]],
    'vrchat.feed' => [['u', 'user_id', null]], 'vrchat.friend_banners' => [['u', 'user_id', null]], 'vrchat.friends' => [['u', 'user_id', null]],
    'vrchat.game_log' => [['u', 'user_id', null]],
    'vrchat.gc_queer' => [['c', 'vrc_id', null]], 'vrchat.gc_queer_log' => [['c', 'vrc_id', null]],
    'vrchat.lic_devices' => [['c', 'removed_by', ['removed_by' => '']]],
    'vrchat.lic_keys' => [['c', 'uid', ['name' => '@', 'note' => '']]],
    'vrchat.lic_log' => [['n', 'actor', ['actor' => '@']], ['c', 'actor', ['actor' => '@']], ['c', 'uid', ['uid' => '', 'detail' => '']]],
    'vrchat.lic_remind' => [['u', 'user_id', null]],
    'vrchat.lic_transfers' => [['u', 'from_uid', ['from_uid' => 0, 'from_vrc' => '']], ['u', 'to_uid', ['to_uid' => 0, 'to_vrc' => '']],
                               ['c', 'from_vrc', ['from_uid' => 0, 'from_vrc' => '']], ['c', 'to_vrc', ['to_uid' => 0, 'to_vrc' => '']]],
    'vrchat.local_fav_groups' => [['u', 'user_id', null]], 'vrchat.local_favs' => [['u', 'user_id', null]],
    'vrchat.nexus_accounts' => [['c', 'vrc_id', null, 'banned = 0']], 'vrchat.nexus_codes' => [['c', 'vrc_id', null]],
    'vrchat.nexus_contacts' => [['c', 'a', null], ['c', 'b', null]],
    'vrchat.nexus_devices' => [['c', 'vrc_id', null], ['u', 'gn_uid', null]],
    'vrchat.notes' => [['u', 'user_id', null]], 'vrchat.notif_log' => [['u', 'user_id', null]],
    'vrchat.osc_presets' => [['u', 'user_id', null]], 'vrchat.osc_queue' => [['u', 'user_id', null]], 'vrchat.stats' => [['u', 'user_id', null]],
    'vrchat.sb_creators' => [['c', 'vrc_id', null]], 'vrchat.sb_reviews' => [['c', 'vrc_id', null]], 'vrchat.sb_tags' => [['c', 'vrc_id', null]],
    'vrchat.sb_items' => [['c', 'created_by', ['created_by' => '']], ['c', 'creator_id', ['creator_id' => '', 'creator_name' => '']]],
    'vrchat.toy_links' => [['c', 'owner', null], ['c', 'partner', null]], 'vrchat.toy_log' => [['c', 'owner', null], ['c', 'actor', null]],
    'vrchat.toy_rate' => [['c', 'vrc_id', null]],
    'vrchat.user_prefs' => [['u', 'user_id', null]], 'vrchat.vrc_events' => [['u', 'user_id', null]], 'vrchat.vrc_history' => [['u', 'user_id', null]],
    'vrchat.warn_log' => [['c', 'actor', ['actor' => '']]],
    'vrchat.warn_reports' => [['c', 'reporter', ['reporter' => '', 'reporter_name' => '']]],
    'vrchat.web_heart' => [['u', 'user_id', null]], 'vrchat.web_wish' => [['u', 'user_id', null]],
    // ---------- Furry Hub ----------
    'furhub.cards' => [['u', 'user_id', null]], 'furhub.guestbook' => [['u', 'user_id', null]], 'furhub.images' => [['u', 'user_id', null]],
    'furhub.pet_backup' => [['u', 'user_id', null]], 'furhub.pets' => [['u', 'user_id', null]], 'furhub.sona_likes' => [['u', 'sona_user', null], ['u', 'liker', null]],
    'furhub.sonas' => [['u', 'user_id', null]], 'furhub.user_counts' => [['u', 'user_id', null]], 'furhub.userdata' => [['u', 'user_id', null]],
    'furhub.watch_devices' => [['u', 'user_id', null]], 'furhub.watch_pairs' => [['u', 'user_id', null]],
    // ---------- Poster ----------
    'posters.image_acl' => [['u', 'user_id', null]], 'posters.images' => [['u', 'owner', null]], 'posters.log' => [['u', 'user_id', ['user_id' => 0]]],
    'posters.slot_acl' => [['u', 'user_id', null]], 'posters.slots' => [['u', 'owner', ['owner' => 0]]],
    // ---------- GhostGames ----------
    'gamehub.cheat_imports' => [['u', 'uid', ['uid' => 0]]], 'gamehub.cheat_reports' => [['u', 'uid', null]], 'gamehub.cheat_votes' => [['u', 'uid', null]],
    'gamehub.cheats' => [['u', 'author', ['author' => 0]], ['u', 'reviewed_by', ['reviewed_by' => 0]]],
    'gamehub.map_found' => [['u', 'uid', null]], 'gamehub.map_imports' => [['u', 'uid', ['uid' => 0]]],
    'gamehub.map_markers' => [['u', 'author', ['author' => 0]], ['u', 'reviewed_by', ['reviewed_by' => 0]]],
    'gamehub.maps' => [['u', 'author', ['author' => 0]], ['u', 'reviewed_by', ['reviewed_by' => 0]]],
    'gamehub.watch' => [['u', 'uid', null]],
    // ---------- GhostMovie ----------
    'movie.class_override' => [['u', 'by_uid', ['by_uid' => 0]]], 'movie.feed_tokens' => [['u', 'uid', null]], 'movie.progress' => [['u', 'uid', null]],
    'movie.user_prefs' => [['u', 'uid', null]], 'movie.watchlist' => [['u', 'uid', null]],
];

/** Konto-Spalten, die der Durchlauf absichtlich NICHT anfasst: „<Modul>.<Tabelle>[.<Spalte>]“ => Grund */
const KL_BLEIBT = [
    'site.users' => 'das Konto selbst – letzter Schritt „konto“',
    'site.audit_log' => 'Eintrag bleibt, pseudonymisiert (Schritt „protokolle“)',
    'site.event_log' => 'Eintrag bleibt, pseudonymisiert (Schritt „protokolle“)',
    'site.admin_audit' => 'Eintrag bleibt, pseudonymisiert, Prüfsummen-Kette neu (Schritt „protokolle“)',
    'site.ap_keys' => 'ap_actor_off: Schlüssel bleibt nur, bis Delete(Actor) an die Follower zugestellt ist',
    'site.ap_queue' => 'ap_actor_off: enthält danach nur noch die Delete(Actor)-Zustellung',
    'site.ap_followers.actor' => 'Adresse eines fremden Fediverse-Kontos',
    'site.ap_move.target' => 'Zeile wird über user_id gelöscht',
    'site.ap_reactions.actor' => 'Adresse eines fremden Fediverse-Kontos',
    'site.ban_jobs.target' => 'Sanktion (Bann-Aufträge an Dienste)',
    'site.bans.user_id' => 'Sanktion bleibt wirksam',
    'site.fed_items.peer' => 'Partner-Server, keine Person',
    'site.admin_devices.created_name' => 'wird zusammen mit created_by ersetzt',
    'site.bans.created_name' => 'wird zusammen mit created_by ersetzt',
    'site.ban_log.actor' => 'wird zusammen mit actor_id ersetzt',
    'site.rules_sets.user_name' => 'wird zusammen mit user_id ersetzt', 'site.rules_tr.user_name' => 'wird zusammen mit user_id ersetzt',
    'site.mkt_assets.author' => 'Zeile wird über owner gelöscht', 'site.mkt_packages.author' => 'Zeile wird über owner gelöscht',
    'site.mxa_sessions.mxid' => 'Zeile wird über user_id gelöscht',
    'site.sozapi_fp.uid' => 'löscht sozapi_user_changed nach dem Einreihen der Meldung; sonst holt der Abgleich die Meldung nach und löscht dann',
    'site.ghostext_tokens.mxid' => 'kurzlebiger Zugang, läuft von selbst ab (Matrix-ID hier nicht zuordenbar)',
    'site.mailcow_box' => 'nötig, damit mcow_sync das Postfach stilllegt (nie löschen)',
    'site.mailreg_requests' => 'GhostMail-Postfächer werden nur stillgelegt, nie gelöscht (mailreg.php)',
    'site.user_prefs.public' => 'kein Konto-Bezug',
    'site.vrcg_account.vrc_id' => 'Dienstkonto der VRChat-Gruppe, keine Mitglieds-Daten',
    'site.vrcg_account.display_name' => 'Dienstkonto der VRChat-Gruppe',
    'site.vrcg_requests.display_name' => 'Zeile wird über vrc_user gelöscht',
    'site.voiceweb_tokens.channel_id' => 'Sprachkanal, keine Person',
    'site.tg_links.username' => 'Zeile wird über user_id gelöscht',
    'site.strip_optin.uname' => 'Zeile wird über user_id gelöscht',
    'feed.items.author' => 'Autor eines RSS-Beitrags von außen',
    'vrchat.accounts.vrc_id' => 'Zeile wird über user_id gelöscht', 'vrchat.accounts.display_name' => 'Zeile wird über user_id gelöscht',
    'vrchat.chat_blocks.blocked' => 'Blockliste ANDERER Personen (ihr Schutz)',
    'vrchat.club_bans.vrc_id' => 'Sanktion (Club-Sperre)',
    'vrchat.comm_sanctions.vrc_id' => 'Sanktion', 'vrchat.comm_srv_sanctions.vrc_id' => 'Sanktion',
    'vrchat.warn_appeals.target' => 'Teil des Warnlisten-Verfahrens (Sanktion)',
    'vrchat.warn_log.target' => 'Protokoll der Warnliste (Sanktion)',
    'vrchat.warn_reports.target' => 'Warnlisten-Eintrag (Sanktion)',
    'vrchat.gid_merges' => 'gid_forget_user: ohne Sperre gelöscht, mit Sperre bleibt nur die Zuordnung (ohne Daten)',
    'vrchat.feed.vrc_id' => 'Zeile wird über user_id gelöscht', 'vrchat.feed.display_name' => 'Zeile wird über user_id gelöscht',
    'vrchat.friend_banners.vrc_id' => 'Daten anderer Konten (deren Freundesliste)',
    'vrchat.friends.vrc_id' => 'Freundeslisten anderer Konten (deren Daten aus VRChat)', 'vrchat.friends.display_name' => 'Freundeslisten anderer Konten',
    'vrchat.game_log.player_id' => 'Spielprotokoll anderer Konten (deren Daten)',
    'vrchat.lic_keys.uid' => 'Lizenz gehört zur VRChat-ID (Sperrliste/Prüfung); Name und Notiz werden entfernt',
    'vrchat.local_favs.vrc_id' => 'Favoriten anderer Konten',
    'vrchat.notes.vrc_id' => 'private Notizen anderer Konten',
    'vrchat.notif_log.sender_id' => 'Benachrichtigungen anderer Konten',
    'vrchat.vrc_history.vrc_id' => 'Verlauf anderer Konten',
    'vrchat.nexus_accounts.display_name' => 'Zeile wird über vrc_id gelöscht (gesperrte bleiben)',
    'vrchat.twitch_ext' => 'Twitch-Kanal-Kennung; keine Verknüpfung mit dem Webseiten-Konto',
    'vrchat.twitch_ext_votes' => 'Twitch-Zuschauer-Kennung; keine Verknüpfung mit dem Webseiten-Konto',
    'vrchat.web_wish.author' => 'Autor einer VRChat-Welt', 'vrchat.worlds.author' => 'Autor einer VRChat-Welt (Zwischenspeicher)',
    'd2.msgs.from_id' => 'D2-Chat läuft über die Bungie-Kennung; keine Verknüpfung mit dem Webseiten-Konto',
    'd2.users' => 'D2-Chat: Bungie-Konten, keine Verknüpfung mit dem Webseiten-Konto',
];

/** Persönliche Einträge in „settings“: Schlüssel = Vorsilbe + Konto-Nummer ('vrc_last_' räumt gid_forget_user auf) */
const KL_EINSTELLUNGEN = ['vrc_cal_refresh_', 'vrc_ics_', 'push_prefs_', 'push_ev_', 'push_last_', 'push_cle_', 'push_batt_', 'nsfw_x_', 'nsfw_favs_',
    'nsfw_saved_', 'nsfw_reddit_', 'nsfw_age_', 'media_mode_', 'media_owner_filter_', 'inbox_push_', 'totp_last_', 'widget_state_'];

function kl_pseudonym(int $uid): string { return 'geloeschte-' . $uid; }

/** Gründe, die eine Löschung verbieten ('' = erlaubt). Die Besitzerin ist nie löschbar, auf keinem Weg. */
function kl_verboten(int $uid): string {
    return $uid > 0 && $uid === auth_owner_id() ? 'Das Besitzer-Konto kann nicht gelöscht werden.' : '';
}

/**
 * Konto mit allen personenbezogenen Daten löschen. Die Berechtigung (eigene Bestätigung bzw. Admin-Recht) prüft der Aufrufer vorher.
 * Rückgabe: Namen der Schritte, die fehlgeschlagen sind und nachgeholt werden ([] = vollständig).
 */
function konto_loeschen(array $u): array {
    $uid = (int)($u['id'] ?? 0);
    if ($uid <= 0) throw new InvalidArgumentException('Unbekanntes Konto.');
    if ($why = kl_verboten($uid)) throw new RuntimeException($why);
    $job = ['uid' => $uid, 'name' => (string)($u['username'] ?? ''), 'email' => strtolower(trim((string)($u['email'] ?? ''))), 'vids' => kl_vids($uid), 'pub' => kl_pub($uid), 'offen' => [], 'versuche' => 0];
    kl_merken($job);   // vor der ersten Änderung: bricht der Aufruf ab, holt die Aufgabe alles nach
    return kl_lauf($job, array_keys(kl_schritte()));
}

/** Unfertige Löschungen erneut versuchen (Aufgabe „cleanup“) → Zahl der jetzt fertigen */
function kl_nachholen(): int {
    $done = 0;
    $st = site_db()->query("SELECT key, value FROM settings WHERE key LIKE 'konto_loeschung_%'");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $job = json_decode((string)$r['value'], true);
        if (!is_array($job) || empty($job['uid'])) continue;
        if (kl_verboten((int)$job['uid'])) continue;
        // leere Liste = der erste Lauf ist mitten drin abgebrochen → alles (jeder Schritt ist wiederholbar)
        $steps = $job['offen'] ?: array_keys(kl_schritte());
        if (!in_array('konto', $steps, true)) $steps[] = 'konto';
        if (!kl_lauf($job, $steps)) $done++;
    }
    return $done;
}

function kl_merken(array $job): void { set_setting('konto_loeschung_' . $job['uid'], json_encode($job, JSON_UNESCAPED_UNICODE)); }

function kl_lauf(array $job, array $steps): array {
    $alle = kl_schritte();
    // Eine VRChat-ID, die inzwischen an einem anderen Konto hängt (neu angemeldet), gehört nicht mehr in diesen Auftrag
    $job['vids'] = array_values(array_filter((array)$job['vids'], fn($v) => kl_vid_frei((int)$job['uid'], (string)$v)));
    $x = $job + ['cids' => array_merge($job['vids'], ['gn_' . $job['uid']])];
    $fail = [];
    foreach ($alle as $name => $fn) {
        if (!in_array($name, $steps, true)) continue;
        // Die Tabellen-Zeilen sind die Wegweiser zu Dateien, Clubs und Sperren-Zuordnung: erst leeren, wenn diese Schritte durch sind
        if (array_intersect($fail, ['ghostid', 'community', 'clubs', 'inhalte']) && (str_starts_with($name, 'tabellen.') || $name === 'bilder' || $name === 'vrchat')) { $fail[] = $name; continue; }
        try { $fn($x); }
        catch (Throwable $e) {
            $fail[] = $name;
            error_log('konto_loeschen #' . $job['uid'] . ' – Schritt ' . $name . ': ' . get_class($e) . ' ' . $e->getMessage());
        }
    }
    if (!$fail) {
        site_db()->prepare('DELETE FROM settings WHERE key = ?')->execute(['konto_loeschung_' . $job['uid']]);
        $c = &setting_cache(); unset($c['konto_loeschung_' . $job['uid']]);
        return [];
    }
    $job['offen'] = $fail; $job['versuche'] = (int)($job['versuche'] ?? 0) + 1;
    kl_merken($job);
    log_event('system', 'Kontolöschung unvollständig', ['actor' => 'System', 'target' => kl_pseudonym((int)$job['uid']), 'level' => 'warn', 'result' => 'fehler',
        'detail' => 'Offen: ' . implode(', ', $fail) . ' · Versuch ' . $job['versuche'] . ' – die Aufgabe „Aufräumen“ holt es nach']);
    return $fail;
}

/** Öffentliche GhostID-Kennung (gid_public) – vor dem Löschen merken, damit sie auch aus den Protokollen verschwindet */
function kl_pub(int $uid): string {
    try { $st = site_db()->prepare('SELECT pub FROM gid_public WHERE user_id = ?'); $st->execute([$uid]); $p = (string)($st->fetchColumn() ?: ''); $st->closeCursor(); return $p; }
    catch (Throwable $e) { return ''; }
}
/** Gehört diese VRChat-ID allein zu diesem Konto (nicht zugleich zu einem anderen bestehenden)? */
function kl_vid_frei(int $uid, string $v): bool {
    $db = vrc_db(); vrc_gid_merges_schema();
    $alive = site_db()->prepare('SELECT COUNT(*) FROM users WHERE id = ?');
    foreach (['SELECT user_id FROM accounts WHERE LOWER(vrc_id) = ?', 'SELECT gn_uid FROM nexus_devices WHERE LOWER(vrc_id) = ?', 'SELECT user_id FROM gid_merges WHERE LOWER(vrc_id) = ?'] as $sql) {
        $st = $db->prepare($sql); $st->execute([$v]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $o) {
            if ((int)$o <= 0 || (int)$o === $uid) continue;
            $alive->execute([(int)$o]); $n = (int)$alive->fetchColumn(); $alive->closeCursor();
            if ($n > 0) return false;
        }
    }
    return true;
}
/** VRChat-IDs der Person: verbunden, App-Geräte, frühere Verbindungen – ohne die, die auch ein anderes Konto nutzt */
function kl_vids(int $uid): array {
    require_once __DIR__ . '/vrchat.php';
    require_once __DIR__ . '/nexusacct.php';
    $db = vrc_db(); vrc_gid_merges_schema();
    $v = [setting('vrc_last_' . $uid)];
    foreach (['SELECT vrc_id FROM accounts WHERE user_id = ?', 'SELECT DISTINCT vrc_id FROM nexus_devices WHERE gn_uid = ?', 'SELECT DISTINCT vrc_id FROM gid_merges WHERE user_id = ?'] as $sql) {
        $st = $db->prepare($sql); $st->execute([$uid]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) $v[] = (string)$x;
    }
    $v = array_unique(array_map(fn($x) => strtolower(trim((string)$x)), $v));
    return array_values(array_filter($v, fn($x) => $x !== '' && nx_uid_ok($x) && kl_vid_frei($uid, $x)));
}

/** Die Schritte in fester Reihenfolge; jeder ist wiederholbar */
function kl_schritte(): array {
    $mod = fn(string $file, string $fn) => function (array $x) use ($file, $fn) { require_once __DIR__ . '/' . $file; $fn($x['uid']); };
    $s = [
        'sozial' => function ($x) { require_once __DIR__ . '/sozapi.php'; sozapi_user_changed($x['uid'], 'deleted'); },   // braucht die Rollen noch
        'fediverse' => function ($x) { require_once __DIR__ . '/me.php'; me_ap_sync($x['uid'], true); },
        'alben' => function ($x) { require_once __DIR__ . '/albums.php'; foreach ($x['cids'] as $c) al_delete_vrc($c); },
        'warteliste' => function ($x) { require_once __DIR__ . '/chatwait.php'; foreach ($x['cids'] as $c) cw_delete_vrc($c); },
        'raeume_chat' => function ($x) { require_once __DIR__ . '/rooms.php'; foreach ($x['cids'] as $c) rm_delete_vrc($c); },
        'discord' => function ($x) { require_once __DIR__ . '/dcsync.php'; foreach ($x['vids'] as $v) dcs_forget_vrc($v); },
        'ghostid' => function ($x) { require_once __DIR__ . '/ghostid.php'; gid_forget_user($x['uid']); },   // sichert die Sperren-Zuordnung
        'creator' => $mod('creator.php', 'cr_user_deleted'),
        'baukasten' => $mod('pageblocks.php', 'pb_user_deleted'),
        'kollab' => $mod('collab.php', 'cb_delete_user'),
        'avatarbasen' => $mod('avatarbasen.php', 'ab_delete_user'),
        'newsletter' => $mod('newsletter.php', 'news_delete_user'),
        'kofi' => $mod('kofirole.php', 'kr_delete_user'),
        'antraege' => $mod('gsantrag.php', 'gsa_delete_user'),
        'rueckmeldungen' => $mod('feedback.php', 'fb_delete_user'),
        'community_raeume' => function ($x) { require_once __DIR__ . '/spaces.php'; cs_delete_user($x['uid']); am_delete_user($x['uid']); },
        'profilbild' => $mod('avatar.php', 'av_delete_user'),
        'ghostdrop' => $mod('upload.php', 'upl_delete_user'),
        'ghostgames' => $mod('gamehub.php', 'gh_delete_user'),
        'ghostmovie' => $mod('ghostmovie_lib.php', 'mv_delete_user'),
        'ausweis' => $mod('idcheck.php', 'idc_delete_user'),
        'uhr' => $mod('watchpet.php', 'wp_delete_user'),
        'chat18' => $mod('chat18.php', 'ch18_delete_user'),
        'ghost18' => $mod('ghost18.php', 'g18_delete_user'),
        'stufe18' => $mod('adultpp.php', 'pp_delete_user'),
        'alter18' => $mod('age18acc.php', 'acc18_delete_user'),
        'community' => 'kl_community',
        'clubs' => 'kl_clubs',
        'inhalte' => 'kl_inhalte',
    ];
    foreach (array_keys(DB_MODULES) as $m) $s['tabellen.' . $m] = fn($x) => kl_tabellen($m, $x);
    $s += [
        'bilder' => 'kl_bilder',
        'einstellungen' => function ($x) {
            $st = site_db()->prepare('DELETE FROM settings WHERE key = ?'); $c = &setting_cache();
            foreach (KL_EINSTELLUNGEN as $p) { $st->execute([$p . $x['uid']]); unset($c[$p . $x['uid']]); }
            foreach ($x['cids'] as $v) { $st->execute(['nx_priv_' . $v]); unset($c['nx_priv_' . $v]); }
            if ($x['name'] !== '') auth_account_clear($x['name']);
        },
        'vrchat' => function ($x) { require_once __DIR__ . '/vrchat.php'; msl_forget($x['uid']); },   // Verkäufer-Rolle/Angebote angleichen
        'protokolle' => 'kl_protokolle',
        'konto' => function ($x) { site_db()->prepare('DELETE FROM users WHERE id = ?')->execute([$x['uid']]); },
    ];
    return $s;
}

/** Tabellen-Durchlauf für ein Datenbank-Modul; fehlende Tabellen/Spalten (nie benutzte Module) werden übergangen */
function kl_tabellen(string $mod, array $x): void {
    $rules = array_filter(KL_REGELN, fn($k) => str_starts_with($k, $mod . '.'), ARRAY_FILTER_USE_KEY);
    if (!$rules) return;
    if ($mod === 'furhub') { require_once __DIR__ . '/furhub.php'; if (!fh_db_present()) return; }
    $db = db_get($mod);
    $have = array_flip(db_tables($db));
    $err = [];
    foreach ($rules as $key => $list) {
        $t = substr($key, strlen($mod) + 1);
        if (!isset($have[$t]) || !$list) continue;
        $cols = array_flip(db_columns($db, $t));
        foreach ($list as $rule) {
            [$kind, $col, $set] = $rule;
            $extra = $rule[3] ?? '';
            if (!isset($cols[$col])) continue;
            $vals = match ($kind) { 'u' => [$x['uid']], 'c' => $x['cids'], 'n' => $x['name'] !== '' ? [$x['name']] : [], 'v' => ['u:' . $x['uid']], 'e' => $x['email'] !== '' ? [$x['email']] : [] };
            if (!$vals) continue;
            $in = implode(', ', array_fill(0, count($vals), '?'));
            $where = ($kind === 'u' || $kind === 'v' ? $col . ' IN (' . $in . ')' : 'LOWER(' . $col . ') IN (' . $in . ')') . ($extra !== '' ? ' AND ' . $extra : '');
            $vals = in_array($kind, ['c', 'n', 'e'], true) ? array_map('strtolower', $vals) : $vals;
            try {
                if ($set === null) $db->prepare('DELETE FROM ' . $t . ' WHERE ' . $where)->execute($vals);
                else {
                    $set = array_intersect_key($set, $cols);
                    if (!$set) continue;
                    $new = array_map(fn($v) => $v === '@' ? kl_pseudonym($x['uid']) : $v, array_values($set));
                    $db->prepare('UPDATE ' . $t . ' SET ' . implode(', ', array_map(fn($c) => $c . ' = ?', array_keys($set))) . ' WHERE ' . $where)->execute(array_merge($new, $vals));
                }
            } catch (Throwable $e) { $err[] = $t . '.' . $col . ': ' . $e->getMessage(); }   // eine Tabelle hält die übrigen nicht auf
        }
    }
    if ($err) throw new RuntimeException(implode(' | ', array_slice($err, 0, 5)));
}

/** IDs einer Abfrage (leer, wenn die Tabelle fehlt) */
function kl_ids(PDO $db, string $table, string $col, array $vals, string $select = 'id'): array {
    if (!$vals || !in_array($table, db_tables($db), true)) return [];
    $st = $db->prepare('SELECT ' . $select . ' FROM ' . $table . ' WHERE ' . $col . ' IN (' . implode(', ', array_fill(0, count($vals), '?')) . ')');
    $st->execute($vals);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}
/** Kind-Zeilen zu gelöschten Eltern entfernen */
function kl_kinder(PDO $db, array $map, array $ids): void {
    if (!$ids) return;
    $have = array_flip(db_tables($db));
    foreach ($map as $table => $col) if (isset($have[$table])) foreach (array_chunk($ids, 500) as $part)
        $db->prepare('DELETE FROM ' . $table . ' WHERE ' . $col . ' IN (' . implode(', ', array_fill(0, count($part), '?')) . ')')->execute($part);
}

/**
 * Community: eigene Beiträge löschen – hängen Antworten anderer daran, bleibt ein leerer Platzhalter ohne Personenbezug. Dazu Bild- und
 * Chat-Dateien, Chat-Schlüssel und Toy-Protokolle.
 */
function kl_community(array $x): void {
    require_once __DIR__ . '/nexuscomm.php';
    $db = vrc_db(); $cids = $x['cids'];
    $have = array_flip(db_tables($db));
    if (isset($have['comm_posts'])) {
        $cols = array_flip(db_columns($db, 'comm_posts'));
        $mine = array_map('intval', kl_ids($db, 'comm_posts', 'author', $cids));
        $blank = "status = 'deleted', text = '', media = '[]'" . (isset($cols['mentions']) ? ", mentions = ''" : '') . (isset($cols['mod_note']) ? ", mod_note = ''" : '');
        foreach (array_chunk($mine, 500) as $part) $db->prepare('UPDATE comm_posts SET ' . $blank . ' WHERE id IN (' . implode(', ', array_fill(0, count($part), '?')) . ')')->execute($part);
        foreach ($mine as $id) { try { nc_ap($id); } catch (Throwable $e) { /* Fediverse: ap_actor_off meldet ohnehin das ganze Konto ab */ } }
        // von unten nach oben: eigene Beiträge ohne verbleibende Antworten löschen (auch Ketten eigener Antworten)
        $gone = []; $kids = $db->prepare('SELECT COUNT(*) FROM comm_posts WHERE parent = ?'); $del = $db->prepare('DELETE FROM comm_posts WHERE id = ?');
        rsort($mine);
        do {
            $n = 0;
            foreach ($mine as $id) {
                if (isset($gone[$id])) continue;
                $kids->execute([$id]); $c = (int)$kids->fetchColumn(); $kids->closeCursor();
                if ($c === 0) { $del->execute([$id]); $gone[$id] = true; $n++; }
            }
        } while ($n > 0);
        kl_kinder($db, ['comm_reactions' => 'post_id', 'comm_saves' => 'post_id'], array_keys($gone));
        foreach (array_diff($mine, array_keys($gone)) as $id) {
            kl_kinder($db, ['comm_reactions' => 'post_id', 'comm_saves' => 'post_id'], [$id]);
            $db->prepare("UPDATE comm_posts SET author = '' WHERE id = ?")->execute([$id]);
        }
    }
    foreach (kl_ids($db, 'comm_media', 'owner', $cids) as $id) if (preg_match('/^[0-9a-f]{24}$/', (string)$id)) @unlink(nc_dir() . '/' . $id . '.bin');
    foreach (kl_ids($db, 'chat_blobs', 'owner', $cids) as $id) if (preg_match('/^[0-9a-f]{8,64}$/', (string)$id)) @unlink(DATA_DIR . '/chatblobs/' . $id . '.bin');
    $dev = array_merge(kl_ids($db, 'chat_devices', 'vrc_id', $cids, 'device_id'), kl_ids($db, 'chat_devices', 'gn_uid', [$x['uid']], 'device_id'));
    kl_kinder($db, ['chat_opks' => 'device_id', 'chat_sig_opks' => 'device_id', 'chat_kyber_keys' => 'device_id', 'chat_inbox' => 'to_device', 'chat_eph' => 'to_device'], $dev);
    kl_kinder($db, ['toy_log' => 'link_id'], array_merge(kl_ids($db, 'toy_links', 'owner', $cids), kl_ids($db, 'toy_links', 'partner', $cids)));
    kl_kinder($db, ['adult_tpl_votes' => 'tpl_id', 'adult_tpl_reports' => 'tpl_id'], kl_ids($db, 'adult_templates', 'author', $cids));
}

/**
 * Clubs der Person: an das ranghöchste verbleibende aktive Mitglied (Moderation vor Mitglied, sonst am längsten dabei); gibt es keins, wird der Club
 * samt allem gelöscht. 18+-Clubs gehen nur an echte VRChat-Kennungen (cl_target_ok).
 */
function kl_clubs(array $x): void {
    require_once __DIR__ . '/clubs.php';
    $db = vrc_db(); $cids = $x['cids'];
    $have = array_flip(db_tables($db));
    if (!isset($have['clubs'])) return;
    // eigene Club-Tickets samt Antworten der Leitung
    kl_kinder($db, ['club_ticket_msgs' => 'ticket_id'], kl_ids($db, 'club_tickets', 'author', $cids));
    $adult = in_array('adult', db_columns($db, 'clubs'), true);
    foreach (kl_ids($db, 'clubs', 'owner', $cids) as $cid) {
        $cid = (int)$cid;
        $st = $db->prepare('SELECT * FROM clubs WHERE id = ?'); $st->execute([$cid]); $c = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        $st = $db->prepare("SELECT vrc_id FROM club_members WHERE club_id = ? AND status = 'active' ORDER BY CASE role WHEN 'owner' THEN 0 WHEN 'mod' THEN 1 ELSE 2 END, joined, vrc_id");
        $st->execute([$cid]);
        $next = '';
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) {
            if (in_array(strtolower((string)$v), $cids, true) || (!empty($c['adult']) && $adult && !nx_uid_ok((string)$v))) continue;
            $next = (string)$v; break;
        }
        if ($next !== '') {
            $db->prepare('UPDATE clubs SET owner = ? WHERE id = ?')->execute([$next, $cid]);
            $db->prepare("UPDATE club_members SET role = 'owner' WHERE club_id = ? AND vrc_id = ?")->execute([$cid, $next]);
        } else kl_club_weg($db, $cid, $have);
    }
}
function kl_club_weg(PDO $db, int $cid, array $have): void {
    if (isset($have['album_albums'])) {
        require_once __DIR__ . '/albums.php';
        foreach (kl_ids($db, 'album_albums', 'club_id', [$cid]) as $a) al_purge((int)$a);
    }
    kl_kinder($db, ['club_rsvp' => 'event_id', 'club_checkins' => 'event_id', 'club_stage' => 'event_id', 'club_stage_state' => 'event_id'], kl_ids($db, 'club_events', 'club_id', [$cid]));
    kl_kinder($db, ['club_ticket_msgs' => 'ticket_id'], kl_ids($db, 'club_tickets', 'club_id', [$cid]));
    $map = [];
    foreach (['club_members', 'club_posts', 'club_gallery', 'club_events', 'club_tickets', 'club_invites', 'club_modlog', 'club_tasks', 'club_goals', 'club_attend_opt', 'club_points',
              'club_chat_link', 'club_partners', 'club_bans'] as $t) $map[$t] = 'club_id';
    kl_kinder($db, $map + ['clubs' => 'id'], [$cid]);
    if (isset($have['club_partners'])) $db->prepare('DELETE FROM club_partners WHERE partner_id = ?')->execute([$cid]);
    try { require_once __DIR__ . '/clubfedi.php'; cfd_notify($cid); } catch (Throwable $e) { /* Fediverse: der Abgleich holt es nach */ }
}

/** Eigene Inhalte mit Dateien bzw. Kind-Zeilen: Marktplatz, Wettbewerbe, Tutorials, OAuth-Apps, Furry-Hub-Bilder, Poster */
function kl_inhalte(array $x): void {
    $uid = $x['uid']; $db = site_db(); $u = [$uid];
    if ($ids = kl_ids($db, 'mkt_assets', 'owner', $u)) {
        require_once __DIR__ . '/market2.php';
        foreach (kl_ids($db, 'mkt_assets', 'owner', $u, 'preview') as $f) if ((string)$f !== '') @unlink(mkt_asset_dir() . '/' . basename((string)$f));
        $st = $db->prepare("DELETE FROM mkt_ratings WHERE kind = 'asset' AND ref = ?"); foreach ($ids as $id) $st->execute([(string)$id]);
    }
    foreach (in_array('mkt_packages', db_tables($db), true) ? kl_ids($db, 'mkt_packages', 'owner', $u, 'id') : [] as $id) {
        $st = $db->prepare('SELECT kind, slug FROM mkt_packages WHERE id = ?'); $st->execute([(int)$id]); $p = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        if ($p) $db->prepare('DELETE FROM mkt_ratings WHERE kind = ? AND ref = ?')->execute([$p['kind'], $p['slug']]);
    }
    kl_kinder($db, ['ct_votes' => 'entry_id'], kl_ids($db, 'ct_entries', 'user_id', $u));
    kl_kinder($db, ['tu_steps' => 'tutorial_id', 'tu_feedback' => 'tutorial_id', 'tu_seen' => 'tutorial_id'], kl_ids($db, 'tu_tutorials', 'author_id', $u));
    $apps = kl_ids($db, 'oauth_apps', 'user_id', $u);
    if ($apps) {   // Apps, die die Person entwickelt hat: auch die Freigaben anderer dafür samt deren Schlüsseln
        kl_kinder($db, ['api_keys' => 'id'], array_filter(kl_ids($db, 'oauth_grants', 'app_id', $apps, 'key_id')));
        kl_kinder($db, ['oauth_grants' => 'app_id', 'oauth_codes' => 'app_id'], $apps);
    }
    require_once __DIR__ . '/furhub.php';
    if (fh_db_present() && ($imgs = kl_ids(fh_db(), 'images', 'user_id', $u)))
        foreach ($imgs as $id) if (preg_match('/^[A-Za-z0-9_.-]{1,80}$/D', (string)$id)) @unlink(fh_img_dir() . '/' . $id);
    require_once __DIR__ . '/posters.php';
    $ps = ps_db();
    if ($ids = kl_ids($ps, 'images', 'owner', $u)) {
        $st = $ps->prepare('SELECT * FROM images WHERE id = ?');
        foreach ($ids as $id) { $st->execute([(int)$id]); $img = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor(); if ($img) { ps_image_unlink($img); ps_cache_clear((int)$img['slot_id']); } }
        kl_kinder($ps, ['image_acl' => 'image_id'], $ids);
    }
}

/** Nach dem Löschen der eigenen Einträge: hochgeladene Wettbewerbs-/Tutorial-Bilder, die nirgends mehr verwendet werden, samt Datei */
function kl_bilder(array $x): void {
    require_once __DIR__ . '/gnmedia.php';
    $db = site_db();
    if (!in_array('gm_images', db_tables($db), true)) return;
    // Die Zeilen tragen nach dem Tabellen-Durchlauf user_id 0 → alle unbenutzten herrenlosen Bilder entfernen
    foreach (kl_ids($db, 'gm_images', 'user_id', [0]) as $id) {
        $used = 0;
        foreach (['ct_entries', 'ct_contests', 'sc_items', 'tu_steps'] as $t) { $st = $db->prepare('SELECT COUNT(*) FROM ' . $t . ' WHERE image = ?'); $st->execute([$id]); $used += (int)$st->fetchColumn(); $st->closeCursor(); }
        if ($used || !preg_match('/^[A-Za-z0-9_.-]{1,80}$/D', (string)$id)) continue;
        @unlink(gm_img_dir() . '/' . $id);
        $db->prepare('DELETE FROM gm_images WHERE id = ?')->execute([$id]);
    }
}

/** Protokolle: Einträge bleiben, Name und VRChat-IDs werden „geloeschte-<Nummer>“, IP und Browser-Kennung werden geleert */
function kl_protokolle(array $x): void {
    $uid = $x['uid']; $name = $x['name']; $p = kl_pseudonym($uid);
    // Name und alle Kennungen der Person (VRChat-IDs, gn_<Nummer>, öffentliche GhostID) – auch ohne VRChat-Verknüpfung
    $words = array_values(array_filter(array_merge(mb_strlen($name) >= 3 ? [$name] : [], $x['cids'], [(string)($x['pub'] ?? '')]), 'strlen'));
    $re = $words ? '/(?<![\p{L}\p{N}_])(?:' . implode('|', array_map(fn($w) => preg_quote($w, '/'), $words)) . ')(?![\p{L}\p{N}_])/iu' : '';
    $sub = fn(string $s): string => $re === '' ? $s : (preg_replace($re, $p, $s) ?? $s);
    $db = site_db();
    $like = fn(array $cols) => [implode(' OR ', array_merge([], ...array_map(fn($c) => array_fill(0, count($words), 'LOWER(' . $c . ') LIKE ?'), $cols))),
        array_merge([], ...array_map(fn($c) => array_map(fn($w) => '%' . mb_strtolower($w) . '%', $words), $cols))];

    // audit_log
    $db->prepare("UPDATE audit_log SET username = ?, ip = '', agent = '', user_id = NULL WHERE user_id = ?" . ($name !== '' ? ' OR (user_id IS NULL AND LOWER(username) = ?)' : ''))
       ->execute($name !== '' ? [$p, $uid, mb_strtolower($name)] : [$p, $uid]);
    if ($words) {
        [$w, $a] = $like(['action', 'detail']);
        $st = $db->prepare('SELECT id, action, detail FROM audit_log WHERE ' . $w); $st->execute($a);
        $up = $db->prepare('UPDATE audit_log SET action = ?, detail = ? WHERE id = ?');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if ($sub($r['action']) !== $r['action'] || $sub($r['detail']) !== $r['detail']) $up->execute([$sub($r['action']), $sub($r['detail']), $r['id']]);
    }

    // event_log
    $db->prepare("UPDATE event_log SET actor = ?, actor_id = NULL, ip_part = '' WHERE actor_id = ?" . ($name !== '' ? ' OR (actor_id IS NULL AND LOWER(actor) = ?)' : ''))
       ->execute($name !== '' ? [$p, $uid, mb_strtolower($name)] : [$p, $uid]);
    if ($words) {
        [$w, $a] = $like(['action', 'target', 'detail']);
        $st = $db->prepare('SELECT id, action, target, detail FROM event_log WHERE ' . $w); $st->execute($a);
        $up = $db->prepare('UPDATE event_log SET action = ?, target = ?, detail = ? WHERE id = ?');
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $up->execute([$sub($r['action']), $sub($r['target']), $sub($r['detail']), $r['id']]);
    }

    // admin_audit (Prüfsummen-Kette)
    log_audit_pseudonym(function (array $r) use ($uid, $name, $p, $sub): array {
        if (($r['actor_id'] !== null && $r['actor_id'] === $uid) || ($r['actor_id'] === null && $name !== '' && mb_strtolower($r['actor']) === mb_strtolower($name))) { $r['actor_id'] = null; $r['actor'] = $p; }
        foreach (['action', 'target', 'detail'] as $k) $r[$k] = $sub($r[$k]);
        return $r;
    }, $p);
}
