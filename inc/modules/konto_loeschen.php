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
 * Angeschlossene Dienste (GhostCloud, GhostChat, GhostMail …): Schritt „dienste“ legt je Dienst einen eigenen, dauerhaften Auftrag an
 * (konto_dienste.php) – die Löschung hier wartet nie auf einen Dienst.
 *
 * Bewusst erhalten (Gründe in KL_BLEIBT): Sanktionen samt GhostID↔VRChat-Zuordnung (ghostid.php gid_forget_user), Daten anderer Personen,
 * die die Person nur nennen (Freundeslisten, Blockierungen).
 *
 * Neue Tabelle mit Konto-Spalte? → in KL_REGELN oder KL_BLEIBT eintragen, sonst schlägt tools/tests/konto_loeschen_test.php fehl.
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/logs.php';

/**
 * Tabellen-Durchlauf. Schlüssel „<Datenbank-Modul>.<Tabelle>“, je Regel [Art, Spalte, Wirkung, Zusatzbedingung?].
 * Art: u = Konto-Nummer · c = Community-Kennungen (VRChat-IDs der Person + gn_<Nummer>) · n = Benutzername · v = „u:<Nummer>“ · e = bestätigte E-Mail ·
 *      w = Herkunft im Protokoll („web:<Anzeigename>“, „app:<VRChat-ID>“)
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
    'site.gct_sessions' => [['u', 'user_id', null]], 'site.gct_tickets' => [['u', 'user_id', null]],
    'site.gs_sessions' => [['u', 'user_id', null]], 'site.gs_tickets' => [['u', 'user_id', null]], 'site.gs_usage' => [['u', 'user_id', null]],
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
    // interne Ansicht (gwfeed.php gwf_delete_user löscht zuerst; hier als Netz darunter)
    'site.gwf_share' => [['u', 'user_id', null]], 'site.gwf_share_log' => [['u', 'user_id', null]], 'site.gwf_notify' => [['u', 'user_id', null]],
    'site.gwf_hidden' => [['u', 'author_uid', null, "reason = 'selbst'"], ['u', 'author_uid', ['author_uid' => 0]], ['u', 'by_id', ['by_id' => 0]]],
    'site.gwf_reports' => [['u', 'reporter_uid', ['reporter_uid' => 0]], ['u', 'author_uid', ['author_uid' => 0]], ['u', 'resolver', ['resolver' => 0]]],
    'site.gwf_report_block' => [['u', 'user_id', null], ['u', 'by_id', ['by_id' => 0]]],
    'site.gwf_evidence' => [['u', 'author_uid', ['author_uid' => 0]], ['u', 'authority_by', ['authority_by' => 0]]],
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
    'site.mwh_hooks' => [['u', 'user_id', null]], 'site.mwh_jobs' => [['u', 'user_id', null]], 'site.mwh_items' => [['u', 'user_id', null]], 'site.mwh_log' => [['u', 'user_id', null]],
    'site.mwh_audit' => [['u', 'user_id', ['user_id' => 0, 'wer' => '@', 'detail' => '']]],
    'site.mail_app_pw' => [['u', 'user_id', null]], 'site.medien_ablage' => [['u', 'user_id', null]], 'site.medien_box_hidden' => [['u', 'by_id', ['by_id' => 0]]], 'site.video_dl' => [['u', 'user_id', null]], 'site.yt_subs' => [['u', 'user_id', null]], 'site.yt_blocks' => [['u', 'user_id', null]], 'site.mail_submit_log' => [['u', 'user_id', null]], 'site.mailcow_imap' => [['u', 'user_id', null]], 'site.mailcow_zweit' => [['u', 'user_id', null]],
    'site.pcbau_setups' => [['u', 'user_id', null]], 'site.pcbau_bremse' => [['u', 'user_id', null]],
    'site.planer_accounts' => [['u', 'user_id', null]], 'site.planer_plans' => [['u', 'user_id', null]], 'site.planer_feeds' => [['u', 'user_id', null]],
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
    'site.gp_devices' => [['u', 'user_id', null]], 'site.gp_throttle' => [['u', 'user_id', null]], 'site.gp_web' => [['u', 'user_id', null]],
    'site.roadmap_vote_log' => [['u', 'user_id', null]], 'site.roadmap_votes' => [['u', 'user_id', null]],
    'site.roadmap_locks' => [['u', 'locked_by', ['locked_by' => 0]]],
    'site.rules_sets' => [['u', 'user_id', ['user_id' => 0, 'user_name' => '@']]], 'site.rules_tr' => [['u', 'user_id', ['user_id' => 0, 'user_name' => '@']]],
    'site.sc_items' => [['u', 'created_by', ['created_by' => 0]]],
    'site.status_notes' => [['n', 'author', ['author' => '@']]],
    'site.strip_optin' => [['u', 'user_id', null]], 'site.t18_unlock' => [['u', 'user_id', null]],
    'site.team_tickets' => [['u', 'user_id', null], ['u', 'decided_by', ['decided_by' => 0]]],
    'site.tg_links' => [['u', 'user_id', null]],
    'site.gt_words' => [['u', 'user_id', null]],   // GhostTranslate: eigene Wortliste (user_id 0 = gemeinsam)
    'site.tu_feedback' => [['v', 'voter', null]], 'site.tu_seen' => [['v', 'voter', null]],
    'site.tu_tutorials' => [['u', 'author_id', null], ['u', 'reviewer_id', ['reviewer_id' => 0]]],
    'site.upload_bans' => [['u', 'user_id', null], ['u', 'by_id', ['by_id' => 0]]],
    'site.upload_files' => [['u', 'user_id', ['user_id' => 0, 'orig_name' => '', 'ip_hash' => '']], ['u', 'mod_by', ['mod_by' => 0]]],
    'site.upload_reports' => [['u', 'user_id', ['user_id' => 0, 'contact' => '', 'ip_hash' => '']], ['u', 'handled_by', ['handled_by' => 0]]],
    'site.user_avatar' => [['u', 'user_id', null], ['u', 'removed_by', ['removed_by' => 0]]],
    'site.user_kv' => [['u', 'user_id', null]], 'site.user_prefs' => [['u', 'user_id', null]],
    'site.user_roles' => [['u', 'user_id', null], ['u', 'added_by', ['added_by' => 0]]],
    'site.user_permissions' => [['u', 'user_id', null], ['u', 'granted_by', ['granted_by' => 0]]],
    // GhostLabels: verknüpfte Bluesky-Konten räumt lbl_delete_user (Abzeichen aus); hier nur das Netz darunter
    'site.atpc_session' => [['u', 'user_id', null]], 'site.atpc_flow' => [['u', 'user_id', null]],
    'site.atpc_draft' => [['u', 'user_id', null]], 'site.atpc_pub' => [['u', 'user_id', null]], 'site.atpc_notify' => [['u', 'user_id', null]],
    'site.lbl_person' => [['u', 'user_id', ['user_id' => null]]], 'site.lbl_badge' => [['u', 'granted_by', ['granted_by' => 0]]],
    'site.lbl_block' => [['u', 'by_user', ['by_user' => 0]]], 'site.lbl_log' => [['v', 'actor', ['actor' => '@']]],
    'site.gl_links' => [['u', 'user_id', null]], 'site.gl_quota' => [['u', 'user_id', null]], 'site.gl_reports' => [['u', 'handled_by', ['handled_by' => 0]]],
    'site.user_sessions' => [['u', 'user_id', null]],
    'site.voice_audit' => [['u', 'user_id', null]], 'site.voice_tokens' => [['u', 'user_id', null]], 'site.voice_vrcgroups' => [['u', 'user_id', null]],
    'site.voiceweb_tokens' => [['u', 'user_id', null]],
    'site.voice_presence' => [['u', 'user_id', null]],
    'site.voice_commands' => [['u', 'user_id', null], ['u', 'by_id', ['by_id' => 0]]],
    'site.vpn_entzug' => [['u', 'konto_id', ['konto_id' => 0, 'name' => '@']], ['u', 'by_uid', ['by_uid' => 0]]],   // der gesperrte Schlüssel bleibt gesperrt
    'site.vpn_versuche' => [['u', 'user_id', null]],
    'site.vrcg_account' => [['u', 'connected_by', ['connected_by' => 0]]],
    'site.vrcg_events' => [['u', 'optin_by', ['optin_by' => 0]]],
    'site.vrcg_requests' => [['c', 'vrc_user', null], ['n', 'decided_by', ['decided_by' => '@']]],
    'site.webauthn_credentials' => [['u', 'user_id', null]],
    'site.acc_cases' => [['u', 'user_id', null]], 'site.acc_changes' => [['u', 'user_id', null]],
    // ---------- Live-Feed ----------
    'feed.item_state' => [['u', 'user_id', null]],
    // ---------- VRC Nexus: Konto, Community, Clubs, Chat ----------
    'vrchat.accounts' => [['u', 'user_id', null]],
    'vrchat.adult_couples' => [['c', 'a', null], ['c', 'b', null]],
    'vrchat.adult_templates' => [['c', 'author', null]], 'vrchat.adult_tpl_votes' => [['c', 'vrc_id', null]],
    'vrchat.adult_tpl_reports' => [['c', 'vrc_id', ['vrc_id' => '']]],
    'vrchat.album_albums' => [['c', 'owner', ['owner' => '']]], 'vrchat.album_members' => [['c', 'vrc_id', null]],
    'vrchat.album_photos' => [['c', 'author', ['author' => '']]],
    'vrchat.album_reports' => [['c', 'author', ['author' => '', 'reason' => '', 'status' => 'done']], ['c', 'reporter', ['reporter' => '']], ['c', 'resolver', ['resolver' => '']]],
    'vrchat.chat_blobs' => [['c', 'owner', null]], 'vrchat.chat_blocks' => [['c', 'owner', null]],
    'vrchat.chat_devices' => [['c', 'vrc_id', null], ['u', 'gn_uid', null]],
    'vrchat.chat_dev_gone' => [['c', 'vrc_id', null]], 'vrchat.gcc_backup' => [['c', 'vrc_id', null], ['u', 'user_id', null]], 'vrchat.gcc_pair' => [['c', 'vrc_id', null]],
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
    'vrchat.club_voice_rooms' => [['c', 'created_by', ['created_by' => '']]],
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
    'vrchat.comm_room_enc_reports' => [['c', 'author', ['author' => '', 'plaintext' => '', 'reason' => '', 'status' => 'done']], ['c', 'reporter', ['reporter' => '']], ['c', 'resolver', ['resolver' => '']]],
    'vrchat.comm_room_seen' => [['c', 'vrc_id', null]], 'vrchat.comm_rooms' => [['c', 'by_id', ['by_id' => '']]],
    'vrchat.comm_sanctions' => [['c', 'by_id', ['by_id' => '']]],
    // dringende Meldungen an das Team der Webseite: offene behalten Inhalt und Grund bis zur Entscheidung (höchstens 90 Tage), ohne Kontobezug
    'vrchat.comm_team_reports' => [['c', 'author', ['author' => '']], ['c', 'reporter', ['reporter' => '']], ['u', 'resolver_uid', ['resolver_uid' => 0]]],
    'vrchat.comm_saves' => [['c', 'vrc_id', null]], 'vrchat.comm_seen' => [['c', 'vrc_id', null]],
    'vrchat.comm_sessions' => [['c', 'a_id', null], ['c', 'b_id', null], ['c', 'ended_by', ['ended_by' => '']]],
    'vrchat.comm_srv_sanctions' => [['c', 'by_id', ['by_id' => '']]],
    'vrchat.comm_world_notes' => [['c', 'author', null]],
    'vrchat.feed' => [['u', 'user_id', null]], 'vrchat.friend_banners' => [['u', 'user_id', null]], 'vrchat.friends' => [['u', 'user_id', null]],
    'vrchat.game_log' => [['u', 'user_id', null]],
    'vrchat.gc_privacy' => [['u', 'uid', null], ['c', 'vrc_id', null]], 'vrchat.gc_privacy_log' => [['u', 'uid', null], ['c', 'vrc_id', null]],
    'vrchat.gc_friendlog' => [['c', 'vrc_id', null], ['c', 'other', null]],
    'vrchat.gc_queer' => [['c', 'vrc_id', null]], 'vrchat.gc_queer_log' => [['c', 'vrc_id', null]],
    'vrchat.lic_devices' => [['c', 'removed_by', ['removed_by' => '']], ['w', 'removed_by', ['removed_by' => '@']]],
    'vrchat.lic_keys' => [['c', 'uid', ['name' => '@', 'note' => '']], ['n', 'issued_by', ['issued_by' => '@']], ['w', 'issued_by', ['issued_by' => '@']]],
    'vrchat.lic_log' => [['n', 'actor', ['actor' => '@']], ['c', 'actor', ['actor' => '@']], ['w', 'actor', ['actor' => '@']], ['c', 'uid', ['uid' => '', 'detail' => '']]],
    'vrchat.lic_remind' => [['u', 'user_id', null]],
    'vrchat.lic_transfers' => [['u', 'from_uid', ['from_uid' => 0, 'from_vrc' => '']], ['u', 'to_uid', ['to_uid' => 0, 'to_vrc' => '']],
                               ['c', 'from_vrc', ['from_uid' => 0, 'from_vrc' => '']], ['c', 'to_vrc', ['to_uid' => 0, 'to_vrc' => '']]],
    'vrchat.local_fav_groups' => [['u', 'user_id', null]], 'vrchat.local_favs' => [['u', 'user_id', null]],
    'vrchat.nexus_accounts' => [['c', 'vrc_id', null, 'banned = 0'], ['n', 'age_manual_by', ['age_manual_by' => '@']], ['w', 'age_manual_by', ['age_manual_by' => '@']]], 'vrchat.nexus_codes' => [['c', 'vrc_id', null]],
    'vrchat.nexus_contacts' => [['c', 'a', null], ['c', 'b', null]],
    'vrchat.nexus_devices' => [['c', 'vrc_id', null], ['u', 'gn_uid', null]],
    'vrchat.nexus_ban_stops' => [['c', 'vrc_id', null]],
    'vrchat.notes' => [['u', 'user_id', null]], 'vrchat.notif_log' => [['u', 'user_id', null]],
    'vrchat.osc_presets' => [['u', 'user_id', null]], 'vrchat.osc_queue' => [['u', 'user_id', null]], 'vrchat.stats' => [['u', 'user_id', null]],
    'vrchat.sb_creators' => [['c', 'vrc_id', null]], 'vrchat.sb_reviews' => [['c', 'vrc_id', null]], 'vrchat.sb_tags' => [['c', 'vrc_id', null]],
    'vrchat.sb_items' => [['c', 'created_by', ['created_by' => '']], ['c', 'creator_id', ['creator_id' => '', 'creator_name' => '']]],
    'vrchat.toy_links' => [['c', 'owner', null], ['c', 'partner', null]], 'vrchat.toy_log' => [['c', 'owner', null], ['c', 'actor', null]],
    'vrchat.toy_rate' => [['c', 'vrc_id', null]],
    'vrchat.user_prefs' => [['u', 'user_id', null]], 'vrchat.vrc_events' => [['u', 'user_id', null]], 'vrchat.vrc_history' => [['u', 'user_id', null]],
    'vrchat.warn_log' => [['c', 'actor', ['actor' => '']], ['w', 'actor', ['actor' => '@']]],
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
    'site.admin_audit' => 'Eintrag bleibt, pseudonymisiert; die Prüfsummen-Kette bleibt die ursprüngliche (Schritt „protokolle“, log_audit_pseudonym)',
    'site.gp_devices.ntfy_user' => 'Geräte-Konto im Meldedienst (kein Webseiten-Konto); dort löscht es der Schritt „ghostpush“, die Zeile geht über user_id',
    'site.ban_links' => 'Sanktion: Kennungen eines Banns (bans.php)',
    'site.gn_page_blocks' => 'owner_ref: Schritt „baukasten“ (pb_user_deleted)',
    'site.ap_keys' => 'ap_actor_off: Schlüssel bleibt nur, bis Delete(Actor) an die Follower zugestellt ist',
    'site.ap_queue' => 'ap_actor_off: enthält danach nur noch die Delete(Actor)-Zustellung',
    'site.ap_followers.actor' => 'Adresse eines fremden Fediverse-Kontos',
    'site.ap_move.target' => 'Zeile wird über user_id gelöscht',
    'site.gwf_share.uname' => 'Zeile wird über user_id gelöscht',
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
    'site.mailcow_imap.last_uid' => 'IMAP-Zähler, kein Konto', 'calendar.events.source_uid' => 'Kennung eines Termins aus einem Kalender-Abo',
    'vrchat.adult_couples.draft_by' => 'Zeile wird über a/b gelöscht', 'vrchat.lic_keys.replaced_by' => 'Nummer des Nachfolge-Schlüssels',
    'site.ghostext_tokens.mxid' => 'kurzlebiger Zugang, läuft von selbst ab (Matrix-ID hier nicht zuordenbar)',
    'site.konto_dienste' => 'Lösch-Aufträge an die Dienste (nur Nummer, Dienst, ggf. Postfach-Adresse) – jede Zeile verschwindet, sobald der Dienst fertig ist (konto_dienste.php)',
    'site.konto_dienste_frei' => 'diese Löschung darf auch die Dienste von selbst löschen (nur Nummer und Zeit); so lange wie das Lösch-Protokoll (konto_dienste.php)',
    'site.konto_dienste_sozial' => 'wie die Löschung an GhostSocials gemeldet wurde (nur Nummer, Art, Zeit); weg, sobald sie dort erledigt bzw. die 30 Tage um sind (konto_dienste.php)',
    'site.mailcow_box' => 'Zuordnung Konto → Postfach: nötig, bis das Postfach in Mailcow gelöscht ist (konto_dienste.php kdl_mail_loeschen entfernt sie dann)',
    'site.mailreg_requests' => 'wie mailcow_box; Anträge ohne Postfach löscht der Schritt „dienste“ sofort',
    'site.user_prefs.public' => 'kein Konto-Bezug',
    'site.vrcg_account.vrc_id' => 'Dienstkonto der VRChat-Gruppe, keine Mitglieds-Daten',
    'site.vrcg_account.display_name' => 'Dienstkonto der VRChat-Gruppe',
    'site.vrcg_requests.display_name' => 'Zeile wird über vrc_user gelöscht',
    'site.voiceweb_tokens.channel_id' => 'Sprachkanal, keine Person',
    'site.mwh_hooks.channel_id' => 'Discord-Kanal des Webhooks, kein Konto – die Zeile geht über user_id',
    'site.yt_subs.channel_id' => 'YouTube-Kanal (öffentlich), kein Konto – die Zeile geht über user_id',
    'site.yt_channels.channel_id' => 'gemeinsamer Zwischenspeicher öffentlicher Kanal-Listen, kein Konto-Bezug (Aufräumen nach 7 Tagen ohne Abo)',
    'site.gwf_strike' => 'Sanktion (Freigabe-Sperre): bleibt nur mit behaltener VRChat-Zuordnung, sonst löscht sie gwf_delete_user',
    'site.voice_locks' => 'Sanktion (Sprach-Sperre): aktive bleiben, abgelaufene und „von wem“ räumt der Schritt „sprachsperren“',
    'site.voice_presence.channel_id' => 'Sprachkanal, keine Person', 'site.voice_commands.channel_id' => 'Sprachkanal, keine Person',
    'site.tg_links.username' => 'Zeile wird über user_id gelöscht',
    'site.strip_optin.uname' => 'Zeile wird über user_id gelöscht',
    'feed.items.author' => 'Autor eines RSS-Beitrags von außen',
    'vrchat.accounts.vrc_id' => 'Zeile wird über user_id gelöscht', 'vrchat.accounts.display_name' => 'Zeile wird über user_id gelöscht',
    'vrchat.chat_blocks.blocked' => 'Blockliste ANDERER Personen (ihr Schutz)',
    'vrchat.chat_devices.cert_by' => 'Geräte-Kennung des Ausstellers, kein Konto',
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
    'site.gl_links.target' => 'Ziel-Adresse eines Kurzlinks (URL), keine Konto-Angabe – die Zeile geht mit user_id',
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
    'nsfw_saved_', 'nsfw_sfav_', 'nsfw_reddit_', 'nsfw_bsky_', 'gsw_acc_', 'gsw_adult_', 'gsw_day_', 'nsfw_age_', 'media_mode_', 'media_owner_filter_', 'yt_prefs_', 'inbox_push_', 'gp_prefs_', 'totp_last_', 'rec_unsaved_', 'widget_state_', 'widgets_layout_u', 'widgets_mine_u', 'az18_'];

/** Schritte, die ihre Dateien/Nebenwirkungen über Tabellen finden: scheitert einer, lässt der Durchlauf diese Tabellen bis zum Nachholen stehen */
const KL_WEGWEISER = ['alben' => 'vrchat.album_', 'discord' => 'site.dcs_', 'creator' => 'site.creator_', 'avatarbasen' => 'site.ab_', 'rueckmeldungen' => 'site.feedback_',
    'community_raeume' => 'site.cs_', 'profilbild' => 'site.user_avatar', 'ghostdrop' => 'site.upload_', 'ghostlinks' => 'site.gl_', 'ghostlabels' => 'site.lbl_', 'atproto' => 'site.atpc_', 'ghostgames' => 'gamehub.', 'ausweis' => 'site.idcheck_', 'ghost18' => 'site.g18_'];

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
    @ignore_user_abort(true); @set_time_limit(900);   // große Konten: Abbruch durch Browser/Zeitgrenze vermeiden (sonst holt die Aufgabe es nach)
    require_once __DIR__ . '/sozapi.php';
    $alt = kl_auftrag($uid);
    if ($alt && !$alt['offen'] && (int)($alt['zeit'] ?? 0) > time() - KL_LAEUFT) return ['läuft schon'];   // Doppelklick/zweiter Weg: der erste Lauf arbeitet noch
    $name = (string)($u['username'] ?? ''); $mail = strtolower(trim((string)($u['email'] ?? '')));
    try { $soz = sozapi_enabled() && sozapi_relevant($uid); } catch (Throwable $e) { $soz = false; }
    $job = ['uid' => $uid, 'name' => $name, 'namen' => kl_namen($uid, $name), 'anzeige' => trim((string)($u['display_name'] ?? '')), 'email' => $mail, 'email_ok' => (int)($u['email_verified'] ?? 0) === 1,
        'seit' => (string)($u['created_at'] ?? ''), 'vids' => kl_vids($uid), 'pub' => kl_pub($uid), 'sozial' => $soz, 'offen' => [], 'versuche' => 0, 'zeit' => time(), 'beginn' => time()];
    require_once __DIR__ . '/konto_dienste.php'; $job['kdl_an'] = kdl_an();   // Schalter „Dienste mitlöschen“ in diesem Moment – er entscheidet, auch wenn der Schritt „dienste“ später nachgeholt wird
    if ($alt) {   // früherer, unfertiger Auftrag: dessen Kennungen behalten – ihre Quellen können schon gelöscht sein
        $job['vids'] = array_values(array_unique(array_merge($job['vids'], (array)$alt['vids'])));
        $job['namen'] = array_values(array_unique(array_merge($job['namen'], (array)($alt['namen'] ?? []))));
        $job['pub'] = $job['pub'] !== '' ? $job['pub'] : (string)($alt['pub'] ?? ''); $job['sozial'] = $soz || !empty($alt['sozial']); $job['versuche'] = (int)($alt['versuche'] ?? 0);
        if (isset($alt['beginn'], $alt['kdl_an'])) { $job['beginn'] = (int)$alt['beginn']; $job['kdl_an'] = $alt['kdl_an'] === true; }
    }
    kl_merken($job);   // vor der ersten Änderung: bricht der Aufruf ab, holt die Aufgabe alles nach
    kl_protokoll_schreiben($uid, (string)$job['seit']);
    return kl_lauf($job, array_keys(kl_schritte()));
}

// ---------- Lösch-Protokoll: eine Rückspielung aus dem Backup darf gelöschte Konten nicht unbemerkt zurückbringen (Art. 17) ----------
// Je Löschung eine Angabe außerhalb der Datenbank: data/loeschprotokoll/<Konto-Nummer>-<Zeitpunkt> mit dem Anlage-Zeitpunkt des Kontos.
// Nur Nummer und Zeitpunkte – keine Namen, keine Adressen. Der Anlage-Zeitpunkt unterscheidet das gelöschte Konto von einem neuen mit derselben
// Nummer (nach einer Rückspielung möglich). Aufbewahrt, solange Backups leben (kl_protokoll_frist), ohne Server-Angaben 400 Tage.
const KL_PROTOKOLL_TAGE = 400;
const KL_PROTOKOLL_MIN = 100;
function kl_protokoll_dir(): string { return DATA_DIR . '/loeschprotokoll'; }
/** plausibel? Nummer im 32-Bit-Bereich, Anlage lesbar, Lösch-Zeitpunkt nicht vor der Anlage (1 Tag Spielraum) und nicht in der Zukunft */
function kl_protokoll_ok(string $uid, string $zeit, string $seit): bool {
    if (!preg_match('/^[1-9][0-9]{0,9}$/', $uid) || (int)$uid > 2147483647 || !preg_match('/^[1-9][0-9]{8,11}$/', $zeit)) return false;
    if (!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$/', $seit) || ($an = strtotime($seit)) === false) return false;
    return (int)$zeit >= $an - 86400 && (int)$zeit <= time() + 86400;
}
/**
 * Aufbewahrungsfrist in Tagen. $server = längste Aufbewahrung der Server- bzw. Cloud-Backups (vom Root-Skript), dazu so lange, wie die
 * eigenen Backups der Webseite leben (Anzahl × Abstand, mindestens das Alter des ältesten vorhandenen – z. B. nach pausierten Aufgaben
 * oder bei einem von Hand abgelegten ZIP), plus 7 Tage; mindestens 100 Tage.
 */
function kl_protokoll_frist(int $server): int {
    $web = (int)ceil(max(1, (int)setting('backup_keep', '7')) * max(5, (int)setting('task_backup_every', '1440')) / 1440);
    foreach (glob(DATA_DIR . '/backups/*.zip') ?: [] as $f) {
        $alt = (int)@filemtime($f);   // kopierte Dateien wirken frisch: ein älteres Datum im Namen zählt
        if (preg_match('/_(20\d\d-\d\d-\d\d)_/', basename($f), $m) && ($n = strtotime($m[1])) !== false) $alt = min($alt, $n);
        $web = max($web, (int)ceil((time() - $alt) / 86400));
    }
    return max(KL_PROTOKOLL_MIN, $server + $web + 7);
}
/** Eintrag anlegen (atomar, nur für den Web-Benutzer lesbar); ein Fehler hält die Löschung nie auf, steht aber im Fehlerprotokoll */
function kl_protokoll_schreiben(int $uid, string $seit, ?int $zeit = null): bool {
    $zeit = $zeit ?? time();
    if (!kl_protokoll_ok((string)$uid, (string)$zeit, $seit)) { error_log('konto_loeschen: Lösch-Protokoll ohne Eintrag (#' . $uid . ') – Angaben unplausibel (Anlage-Zeitpunkt des Kontos prüfen)'); return false; }
    $dir = kl_protokoll_dir(); $f = $dir . '/' . $uid . '-' . $zeit;
    if (is_file($f)) return true;
    if (!is_dir($dir) && @mkdir($dir, 0700, true)) @chmod($dir, 0700);
    $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.neu';
    if (@file_put_contents($tmp, $seit) === false || !@chmod($tmp, 0600) || !@rename($tmp, $f)) { @unlink($tmp); error_log('konto_loeschen: Lösch-Protokoll nicht beschreibbar (#' . $uid . ')'); return false; }
    return true;
}
/** alle Einträge → [['uid', 'zeit', 'seit'], …] */
function kl_protokoll_lesen(): array {
    $out = [];
    foreach (glob(kl_protokoll_dir() . '/*-*') ?: [] as $f) {
        if (!preg_match('/^([0-9]+)-([0-9]+)$/', basename($f), $m) || is_link($f) || !is_file($f)) continue;
        $seit = trim((string)@file_get_contents($f, false, null, 0, 40));
        if (kl_protokoll_ok($m[1], $m[2], $seit)) $out[] = ['uid' => (int)$m[1], 'zeit' => (int)$m[2], 'seit' => $seit];
    }
    return $out;
}
/** abgelaufene Einträge entfernen → Anzahl */
function kl_protokoll_aufraeumen(int $tage, ?int $jetzt = null): int {
    $grenze = ($jetzt ?? time()) - max(KL_PROTOKOLL_MIN, $tage) * 86400; $n = 0;
    foreach (kl_protokoll_lesen() as $e) if ($e['zeit'] < $grenze && @unlink(kl_protokoll_dir() . '/' . $e['uid'] . '-' . $e['zeit'])) $n++;
    return $n;
}
/**
 * Nachlöschlauf: steht ein protokolliertes Konto wieder in der Datenbank (Rückspielung), wird es erneut gelöscht.
 * $mehr: weitere Einträge (Kopie außerhalb der Webseite), falls data/ sie nicht (mehr) hat.
 * → ['eintraege' => n, 'gefunden' => [Nummern], 'geloescht' => [Nummern], 'offen' => [Nummern]]; $nurPruefen ändert nichts
 */
function kl_nachloeschen(bool $nurPruefen = false, array $mehr = []): array {
    $out = ['eintraege' => 0, 'gefunden' => [], 'geloescht' => [], 'offen' => []];
    $q = site_db()->prepare('SELECT created_at FROM users WHERE id = ?'); $max = 0; $alle = [];
    foreach (array_merge(kl_protokoll_lesen(), $mehr) as $e) $alle[$e['uid'] . '-' . $e['zeit']] = $e;
    foreach ($alle as $e) {
        $out['eintraege']++; $max = max($max, $e['uid']);
        $q->execute([$e['uid']]); $da = $q->fetchColumn(); $q->closeCursor();
        if ($da === false || (string)$da !== $e['seit'] || in_array($e['uid'], $out['gefunden'], true)) continue;
        $out['gefunden'][] = $e['uid'];
        if ($nurPruefen) continue;
        if (kl_verboten($e['uid'])) { $out['offen'][] = $e['uid']; continue; }
        // auch Einträge nur aus der Kopie: der Schritt „dienste“ sieht daran, ob es eine frühere Löschung war. Nicht schreibbar → nicht löschen, bleibt offen
        if (!kl_protokoll_schreiben($e['uid'], $e['seit'], $e['zeit'])) {
            $out['offen'][] = $e['uid'];
            log_event('system', 'Konto nach Rückspielung noch nicht erneut gelöscht', ['actor' => 'System', 'target' => kl_pseudonym($e['uid']), 'level' => 'warn', 'result' => 'fehler', 'detail' => 'Das Lösch-Protokoll (data/loeschprotokoll) ist nicht beschreibbar']);
            continue;
        }
        try { $u = user_load($e['uid']); $rest = $u ? konto_loeschen($u) : []; }
        catch (Throwable $x) { error_log('kl_nachloeschen #' . $e['uid'] . ': ' . $x->getMessage()); $rest = ['fehler']; }
        $out[$rest ? 'offen' : 'geloescht'][] = $e['uid'];
        log_event('system', 'Konto nach Rückspielung erneut gelöscht', ['actor' => 'System', 'target' => kl_pseudonym($e['uid']), 'level' => $rest ? 'warn' : 'info', 'result' => $rest ? 'fehler' : 'ok']);
    }
    // gelöschte Nummern nie neu vergeben, auch wenn die eingespielte Datenbank sie noch nicht kannte
    if (!$nurPruefen && $max > 0) { auth_users_hwm(); auth_users_hwm_raise($max); }
    return $out;
}

/** So lange gilt ein begonnener Lauf (offen = []) als noch arbeitend; danach übernimmt ihn die Aufgabe „cleanup“ */
const KL_LAEUFT = 1800;
/** gespeicherter Auftrag direkt aus der Datenbank (setting() ist je Anfrage zwischengespeichert) */
function kl_auftrag(int $uid): ?array {
    $st = site_db()->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute(['konto_loeschung_' . $uid]);
    $j = json_decode((string)($st->fetchColumn() ?: ''), true); $st->closeCursor();
    return is_array($j) && !empty($j['uid']) ? $j + ['vids' => [], 'offen' => []] : null;
}
/** Benutzername und frühere Namen des Kontos (aus dem eigenen Protokoll) – nie einer, den heute ein anderes Konto trägt */
function kl_namen(int $uid, string $name): array {
    $db = site_db(); $out = $name !== '' ? [$name] : [];
    $st = $db->prepare("SELECT DISTINCT username FROM audit_log WHERE user_id = ? AND username <> ''"); $st->execute([$uid]);
    $q = $db->prepare('SELECT COUNT(*) FROM users WHERE id <> ? AND username = ?');
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $x) {
        if (in_array($x, $out, true)) continue;
        $q->execute([$uid, $x]); $n = (int)$q->fetchColumn(); $q->closeCursor();
        if ($n === 0) $out[] = (string)$x;
    }
    return $out;
}

/** Unfertige Löschungen erneut versuchen (Aufgabe „cleanup“) → Zahl der jetzt fertigen */
function kl_nachholen(): int {
    $done = 0;
    $st = site_db()->query("SELECT key, value FROM settings WHERE key LIKE 'konto_loeschung_%'");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $job = json_decode((string)$r['value'], true);
        if (!is_array($job) || empty($job['uid'])) continue;
        if (kl_verboten((int)$job['uid'])) continue;
        if (empty($job['offen']) && (int)($job['zeit'] ?? 0) > time() - KL_LAEUFT) continue;   // der erste Lauf arbeitet noch
        // Konto-Nummern werden nie neu vergeben (auth_users_hwm). Trotzdem absichern (z. B. eingespieltes Backup): steht unter der Nummer ein ANDERES Konto, nichts anfassen
        $q = site_db()->prepare('SELECT created_at FROM users WHERE id = ?'); $q->execute([(int)$job['uid']]); $da = $q->fetchColumn(); $q->closeCursor();
        if ($da !== false && (string)$da !== (string)($job['seit'] ?? '')) {
            log_event('system', 'Kontolöschung angehalten', ['actor' => 'System', 'target' => kl_pseudonym((int)$job['uid']), 'level' => 'warn', 'result' => 'fehler', 'detail' => 'Unter dieser Konto-Nummer gibt es ein anderes Konto – bitte von Hand prüfen']);
            continue;
        }
        // leere Liste = der erste Lauf ist mitten drin abgebrochen → alles (jeder Schritt ist wiederholbar)
        $steps = $job['offen'] ?: array_keys(kl_schritte());
        if (!$job['offen']) { $job['zeit'] = time(); kl_merken($job); }   // Lauf übernommen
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
        if ($name === 'sozial' && in_array('konto', $fail, true)) { $fail[] = $name; continue; }   // erst melden, wenn das Konto wirklich weg ist
        $x['schonen'] = array_values(array_intersect_key(KL_WEGWEISER, array_flip($fail)));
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
/** Gehört diese VRChat-ID allein zu diesem Konto (nicht jetzt oder früher auch zu einem anderen bestehenden)? Sonst bleiben ihre Daten stehen. */
function kl_vid_frei(int $uid, string $v): bool {
    $db = vrc_db(); vrc_gid_merges_schema(); $v = strtolower($v); $other = [];
    $alive = site_db()->prepare('SELECT COUNT(*) FROM users WHERE id = ?');
    foreach (['SELECT user_id FROM accounts WHERE LOWER(vrc_id) = ?', 'SELECT gn_uid FROM nexus_devices WHERE LOWER(vrc_id) = ?', 'SELECT user_id FROM gid_merges WHERE LOWER(vrc_id) = ?', 'SELECT gn_uid FROM chat_devices WHERE LOWER(vrc_id) = ?'] as $sql) {
        $st = $db->prepare($sql); $st->execute([$v]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $o) $other[(int)$o] = true;
    }
    // zuletzt verbundene ID eines anderen Kontos (bleibt nach dem Trennen stehen, ohne Zeile in gid_merges)
    $st = site_db()->prepare("SELECT key FROM settings WHERE key LIKE 'vrc_last_%' AND LOWER(value) = ?"); $st->execute([$v]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $k) $other[(int)substr((string)$k, 9)] = true;
    foreach (array_keys($other) as $o) {
        if ($o <= 0 || $o === $uid) continue;
        $alive->execute([$o]); $n = (int)$alive->fetchColumn(); $alive->closeCursor();
        if ($n > 0) return false;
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
        'sperren' => function ($x) {   // sofort: keine Anmeldung, Sitzung, API/App mehr – auch wenn ein späterer Schritt scheitert oder der Lauf abbricht
            site_db()->prepare('UPDATE users SET active = 0, session_version = session_version + 1 WHERE id = ?')->execute([$x['uid']]);
            site_db()->prepare('DELETE FROM user_sessions WHERE user_id = ?')->execute([$x['uid']]);
        },
        'namenssperre' => function ($x) { require_once __DIR__ . '/namenssperre.php'; ns_konto_sperren((int)$x['uid']); },   // Name und Adressen 12 Monate nicht neu vergeben (nur Prüfsummen)
        'dienste' => function ($x) { require_once __DIR__ . '/konto_dienste.php'; kdl_anlegen((int)$x['uid']); },   // früh: Postfach-Adresse und Zuordnungen stehen noch; ausgeführt wird erst, wenn das Konto weg ist
        'fediverse' => function ($x) { require_once __DIR__ . '/me.php'; me_ap_sync($x['uid'], true); },
        'alben' => function ($x) { require_once __DIR__ . '/albums.php'; foreach ($x['cids'] as $c) al_delete_vrc($c); },
        'warteliste' => function ($x) { require_once __DIR__ . '/chatwait.php'; foreach ($x['cids'] as $c) cw_delete_vrc($c); },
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
        'ghostlinks' => $mod('ghostlinks.php', 'gl_delete_user'),
        'ghostlabels' => $mod('ghostlabels.php', 'lbl_delete_user'),
        'atproto' => $mod('atproto_client.php', 'atpc_delete_user'),
        'ghosttranslate' => $mod('ghosttranslate.php', 'gt_delete_user'),
        'bahn' => $mod('bahn.php', 'bahn_delete_user'),
        'ghostlive' => $mod('ghostlive.php', 'glive_delete_user'),
        'ghostgames' => $mod('gamehub.php', 'gh_delete_user'),
        'ghostmovie' => $mod('ghostmovie_lib.php', 'mv_delete_user'),
        'ghostpush' => $mod('ghostpush.php', 'gpush_delete_user'),
        'ghostplaner' => $mod('conplan.php', 'con_delete_user'),
        'ghostbuild' => $mod('pcbau.php', 'pb_delete_user'),
        'ausweis' => $mod('idcheck.php', 'idc_delete_user'),
        'uhr' => $mod('watchpet.php', 'wp_delete_user'),
        'chat18' => $mod('chat18.php', 'ch18_delete_user'),
        'ghost18' => $mod('ghost18.php', 'g18_delete_user'),
        'stufe18' => $mod('adultpp.php', 'pp_delete_user'),
        'alter18' => $mod('age18acc.php', 'acc18_delete_user'),
        'community' => 'kl_community',
        'raeume_chat' => function ($x) { require_once __DIR__ . '/rooms.php'; foreach ($x['cids'] as $c) rm_delete_vrc($c); },   // nach „community“: dort zählt noch, welche Beiträge die Moderation verborgen hatte
        'clubs' => 'kl_clubs',
        'inhalte' => 'kl_inhalte',
    ];
    $s['sprachsperren'] = $mod('gcvoice.php', 'gv_forget_locks');   // nach „ghostid“: dort zählt die Sperre noch als Sanktion
    foreach (array_keys(DB_MODULES) as $m) $s['tabellen.' . $m] = fn($x) => kl_tabellen($m, $x);
    $s += [
        'bilder' => 'kl_bilder',
        'einstellungen' => function ($x) {
            $st = site_db()->prepare('DELETE FROM settings WHERE key = ?'); $c = &setting_cache();
            foreach (KL_EINSTELLUNGEN as $p) { $st->execute([$p . $x['uid']]); unset($c[$p . $x['uid']]); }
            require_once __DIR__ . '/../core/userperms.php';
            uperm_grey_forget((int)$x['uid'], array_merge((array)($x['namen'] ?? []), [(string)$x['name']]), kl_pseudonym((int)$x['uid']));
            require_once __DIR__ . '/admindl.php';
            adl_forget((int)$x['uid']);
            foreach ($x['cids'] as $v) { $st->execute(['nx_priv_' . $v]); unset($c['nx_priv_' . $v]); }
            if ($x['name'] !== '') auth_account_clear($x['name']);
            auth_2fa_clear((int)$x['uid']);
            site_db()->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute(['f2n:' . (int)$x['uid']]);
            if ((int)setting('nexus_service_uid', '0') === $x['uid']) set_setting('nexus_service_uid', '0');
            if ((int)(json_decode(setting('discord_nexus', ''), true)['uid'] ?? 0) === $x['uid']) set_setting('discord_nexus', '');
        },
        'vrchat' => function ($x) { require_once __DIR__ . '/vrchat.php'; msl_forget($x['uid']); },   // Verkäufer-Rolle/Angebote angleichen
        'protokolle' => 'kl_protokolle',
        'konto' => function ($x) { site_db()->prepare('DELETE FROM users WHERE id = ?')->execute([$x['uid']]); },
        // GhostSocials fragt nach der Meldung zurück (user.get) – erst melden, wenn das Konto weg ist, sonst gilt es dort weiter als aktiv.
        // Schalter aus: „gelöscht“ (GhostSocials löscht selbst nach 30 Tagen). An: nur gesperrt, gelöscht wird allein über den Auftrag (kdl_sozial_feld).
        'sozial' => function ($x) { require_once __DIR__ . '/sozapi.php'; require_once __DIR__ . '/konto_dienste.php'; if (!empty($x['sozial']) && sozapi_enabled()) sozapi_user_changed((int)$x['uid'], kdl_sozial_feld((int)$x['uid'], true), true); },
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
    $err = []; $namen = $x['namen'] ?? array_filter([$x['name']], 'strlen');
    $web = array_merge(kl_anzeige_frei($x) ? ['web:' . $x['anzeige']] : [], array_map(fn($n) => 'web:' . $n, $namen), array_map(fn($c) => 'app:' . $c, $x['cids']));
    foreach ($rules as $key => $list) {
        $t = substr($key, strlen($mod) + 1);
        if (!isset($have[$t]) || !$list) continue;
        foreach ($x['schonen'] ?? [] as $pre) if (str_starts_with($key, $pre)) { $err['schonen'] = 'zurückgestellt: ' . $pre . '…'; continue 2; }
        $cols = array_flip(db_columns($db, $t));
        foreach ($list as $rule) {
            [$kind, $col, $set] = $rule;
            $extra = $rule[3] ?? '';
            if (!isset($cols[$col])) continue;
            $vals = match ($kind) { 'u' => [$x['uid']], 'c' => $x['cids'], 'n' => $namen, 'w' => $web, 'v' => ['u:' . $x['uid']], 'e' => $x['email'] !== '' && !empty($x['email_ok']) ? [$x['email']] : [] };
            if (!$vals) continue;
            $in = implode(', ', array_fill(0, count($vals), '?'));
            $where = ($kind === 'u' || $kind === 'v' ? $col . ' IN (' . $in . ')' : 'LOWER(' . $col . ') IN (' . $in . ')') . ($extra !== '' ? ' AND ' . $extra : '');
            $vals = in_array($kind, ['c', 'n', 'w', 'e'], true) ? array_map('strtolower', $vals) : $vals;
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

/** Anzeigename nur verwenden, wenn ihn kein anderes Konto (als Anzeige- oder Benutzername) trägt – er ist nicht eindeutig */
function kl_anzeige_frei(array $x): bool {
    $a = (string)($x['anzeige'] ?? ''); if ($a === '') return false;
    $st = site_db()->prepare('SELECT COUNT(*) FROM users WHERE id <> ? AND (LOWER(display_name) = ? OR LOWER(username) = ?)'); $st->execute([$x['uid'], strtolower($a), strtolower($a)]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n === 0;
}

/** IDs einer Abfrage (leer, wenn die Tabelle fehlt) */
function kl_ids(PDO $db, string $table, string $col, array $vals, string $select = 'id'): array {
    if (!$vals || !in_array($table, db_tables($db), true)) return [];
    $st = $db->prepare('SELECT ' . $select . ' FROM ' . $table . ' WHERE ' . $col . ' IN (' . implode(', ', array_fill(0, count($vals), '?')) . ')');
    $st->execute(array_values($vals));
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
    $heldMedia = [];
    if (isset($have['comm_posts'])) {
        $cols = array_flip(db_columns($db, 'comm_posts'));
        $mine = array_map('intval', kl_ids($db, 'comm_posts', 'author', $cids));
        // von der Moderation Verborgenes bleibt verborgen, auch als Platzhalter
        // Verdacht „minderjährig“ offen: gelöscht wie alles, aber Text und Bilder bleiben ohne Autor bis zum Ende der Frist (niemand sieht sie)
        require_once __DIR__ . '/gwfmod.php';
        $hold = array_values(array_intersect(gwf_comm_suspect_ids(), $mine));
        foreach ($hold as $id) {
            gwf_comm_before_delete($id, true, true);
            foreach ((array)json_decode((string)(nc_post_row($id)['media'] ?? '') ?: '[]', true) as $m) $heldMedia[(string)$m] = true;
            $db->prepare("UPDATE comm_posts SET status = 'deleted', author = '' WHERE id = ?")->execute([$id]);
        }
        $mine = array_values(array_diff($mine, $hold));
        $blank = "status = CASE WHEN status IN ('hidden', 'pending') THEN 'hidden' ELSE 'deleted' END, text = '', media = '[]'" . (isset($cols['mentions']) ? ", mentions = ''" : '') . (isset($cols['mod_note']) ? ", mod_note = ''" : '');
        foreach (array_chunk($mine, 500) as $part) $db->prepare('UPDATE comm_posts SET ' . $blank . ' WHERE id IN (' . implode(', ', array_fill(0, count($part), '?')) . ')')->execute($part);
        require_once __DIR__ . '/automod.php';
        // Prüf-Einträge und Meldungen dazu schließen (Fediverse: ap_actor_off hat schon das ganze Konto abgemeldet)
        foreach (array_chunk($mine, 500) as $part)
            foreach (array_unique(array_merge(kl_ids(site_db(), 'am_queue', 'ref', $part, 'ref'), kl_ids(site_db(), 'am_reports', 'ref', $part, 'ref'))) as $id) am_content_gone('room_msg', (int)$id);
        // behalten (als Platzhalter) wird, worunter eine Antwort anderer hängt – auch mittelbar über eigene Antworten
        $set = array_flip($mine); $up = []; $keep = [];
        foreach (array_chunk($mine, 500) as $part) {
            $st = $db->prepare('SELECT id, parent FROM comm_posts WHERE parent IN (' . implode(', ', array_fill(0, count($part), '?')) . ')'); $st->execute($part);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $k) if (isset($set[(int)$k['id']])) $up[(int)$k['id']] = (int)$k['parent']; else $keep[(int)$k['parent']] = true;
        }
        foreach (array_keys($keep) as $id) for ($p = $up[$id] ?? 0; $p > 0 && !isset($keep[$p]); $p = $up[$p] ?? 0) $keep[$p] = true;
        kl_kinder($db, ['comm_reactions' => 'post_id', 'comm_saves' => 'post_id'], $mine);
        kl_kinder($db, ['comm_posts' => 'id'], array_values(array_diff($mine, array_keys($keep))));
        // 'deleted' + leerer Autor = sichtbarer Platzhalter (nc_placeholder)
        foreach (array_chunk(array_keys($keep), 500) as $part) $db->prepare("UPDATE comm_posts SET author = '' WHERE id IN (" . implode(', ', array_fill(0, count($part), '?')) . ')')->execute($part);
    }
    foreach (kl_ids($db, 'comm_media', 'owner', $cids) as $id) if (preg_match('/^[0-9a-f]{24}$/', (string)$id) && !isset($heldMedia[(string)$id])) @unlink(nc_dir() . '/' . $id . '.bin');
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
        $next = ''; $ersatz = '';
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $v) {
            if (in_array(strtolower((string)$v), $cids, true) || (!empty($c['adult']) && $adult && !nx_uid_ok((string)$v))) continue;
            if (!empty(nc_sanction((string)$v)['banned'])) { $ersatz = $ersatz !== '' ? $ersatz : (string)$v; continue; }   // Community-weit Gesperrte nur, wenn sonst niemand da ist
            $next = (string)$v; break;
        }
        $next = $next !== '' ? $next : $ersatz;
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
              'club_chat_link', 'club_partners', 'club_bans', 'club_voice', 'club_voice_rooms'] as $t) $map[$t] = 'club_id';
    kl_kinder($db, $map + ['clubs' => 'id'], [$cid]);
    if (isset($have['club_partners'])) $db->prepare('DELETE FROM club_partners WHERE partner_id = ?')->execute([$cid]);
    try { require_once __DIR__ . '/clubfedi.php'; cfd_notify($cid); } catch (Throwable $e) { /* Fediverse: der Abgleich holt es nach */ }
}

/** Eigene Inhalte mit Dateien bzw. Kind-Zeilen: Marktplatz, Wettbewerbe, Tutorials, OAuth-Apps, Furry-Hub-Bilder, Poster */
function kl_inhalte(array $x): void {
    $uid = $x['uid']; $db = site_db(); $u = [$uid];
    if (kl_ids($db, 'video_dl', 'user_id', $u)) { require_once __DIR__ . '/video_dl.php'; vd_purge_user((int)$uid); }   // Video-Downloads samt Dateien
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
        $st = $db->prepare('SELECT COUNT(*) FROM settings WHERE value LIKE ?'); $st->execute(['%' . $id . '%']); $used += (int)$st->fetchColumn(); $st->closeCursor();   // z. B. Bilder der Startseite (landing.php)
        if ($used || !preg_match('/^[A-Za-z0-9_.-]{1,80}$/D', (string)$id)) continue;
        @unlink(gm_img_dir() . '/' . $id);
        $db->prepare('DELETE FROM gm_images WHERE id = ?')->execute([$id]);
    }
}

/** Viele kleine Änderungen in Stapeln zu 500 je Transaktion (einzeln bestätigt dauert es auf MySQL ein Vielfaches; am Stück wäre die Tabelle zu lange gesperrt) */
function kl_stapel(PDO $db, array $rows, callable $fn): void {
    foreach (array_chunk($rows, 500) as $part) {
        $own = !$db->inTransaction() && $db->beginTransaction();
        try { foreach ($part as $r) $fn($r); if ($own) $db->commit(); }
        catch (Throwable $e) { if ($own && $db->inTransaction()) $db->rollBack(); throw $e; }
    }
}

/**
 * Protokolle: Einträge bleiben, Name und VRChat-IDs werden „geloeschte-<Nummer>“, IP und Browser-Kennung werden geleert.
 * Der Name wird nur in Zeilen seit dem Anlegen des Kontos ersetzt (vorher kann er nur jemand anderen oder ein normales Wort meinen) und nie im Aktionstext,
 * außer als @Name. Ist er eine Zahl oder kam er vorher schon als Wort im Protokoll vor („gesperrt“, „Rolle“ …), zählen nur eindeutige Schreibweisen – sonst könnte
 * jemand mit einem passend gewählten Namen und der Kontolöschung fremde Protokoll-Einträge unlesbar machen.
 */
function kl_protokolle(array $x): void {
    $uid = $x['uid']; $p = kl_pseudonym($uid); $db = site_db();
    $namen = array_values(array_filter($x['namen'] ?? [$x['name']], fn($n) => mb_strlen((string)$n) >= 3));
    $seit = max(0, (int)strtotime((string)($x['seit'] ?? '')) - 86400);   // 1 Tag Spielraum (Zeitzonen)
    $ids = array_values(array_filter(array_merge($x['cids'], [(string)($x['pub'] ?? ''), !empty($x['email_ok']) ? (string)$x['email'] : '']), 'strlen'));   // unbestätigte Adresse kann jemand anderem gehören
    // Wortgrenze: „max“ trifft nicht „max.muster“, „max-2“ oder „max_x“ (Benutzernamen dürfen . - _ enthalten), gn_1 nicht gn_12
    $vor = '(?<![\p{L}\p{N}_])(?<![\p{L}\p{N}_][.\-])'; $nach = '(?![\p{L}\p{N}_@]|[.\-]+[\p{L}\p{N}_])';
    $alt = fn(array $w) => '(?:' . implode('|', array_map(fn($v) => preg_quote($v, '/'), $w)) . ')';
    $reId = '/' . $vor . $alt($ids) . $nach . '/iu';
    // Vorauswahl in der Datenbank; Zeichen außerhalb von ASCII als „_“ (LOWER/LIKE von SQLite kennt keine Umlaute) – genau prüft der reguläre Ausdruck
    $like = function (array $words, array $cols): array {
        $w = []; $a = [];
        foreach ($cols as $c) foreach ($words as $v) { $w[] = 'LOWER(' . $c . ') LIKE ?'; $a[] = '%' . strtolower((string)preg_replace('/[^\x20-\x7e]/u', '_', $v)) . '%'; }
        return ['(' . implode(' OR ', $w) . ')', $a];
    };
    $reFrei = []; $reFest = [];
    foreach ($namen as $n) {
        $wort = (bool)preg_match('/^\p{N}+$/u', $n); $r = '/' . $vor . preg_quote($n, '/') . $nach . '/iu';
        foreach (['audit_log' => [['action', 'detail'], 'ts < ?', date('Y-m-d H:i:s', $seit)], 'event_log' => [['action', 'target', 'detail'], 'ts < ?', $seit]] as $t => [$cols, $cond, $arg]) {
            if ($wort) break;
            [$w, $a] = $like([$n], $cols);
            $st = $db->prepare('SELECT ' . implode(', ', $cols) . ' FROM ' . $t . ' WHERE ' . $cond . ' AND ' . $w . ' LIMIT 200'); $st->execute(array_merge([$arg], $a));
            foreach ($st->fetchAll(PDO::FETCH_NUM) as $row) if (preg_match($r, implode(' | ', $row))) { $wort = true; break; }
        }
        $q = preg_quote($n, '/');
        $reFest[] = '/(?:(?<=[@„"])|(?<=→ )|(?<=Benutzername: ))' . $q . $nach . '/iu';
        $reFrei[] = $wort ? '/^' . $q . '(?=$| ·| →| \()/iu' : $r;
    }
    $sub = function (string $s, int $ts, bool $aktion = false) use ($reId, $ids, $reFest, $reFrei, $seit, $p): string {
        $re = $ids ? [$reId] : [];
        if ($ts >= $seit) $re = array_merge($re, $reFest, $aktion ? [] : $reFrei);
        foreach ($re as $r) $s = preg_replace($r, $p, $s) ?? $s;
        return $s;
    };
    $words = array_merge($ids, $namen);
    $klein = array_map('strtolower', $namen); $in = implode(', ', array_fill(0, count($klein), '?'));

    // audit_log – IP und Browser-Kennung weg
    $db->prepare("UPDATE audit_log SET username = ?, ip = '', agent = '', user_id = NULL WHERE user_id = ?" . ($klein ? ' OR (user_id IS NULL AND ts >= ? AND LOWER(username) IN (' . $in . '))' : ''))
       ->execute($klein ? array_merge([$p, $uid, date('Y-m-d H:i:s', $seit)], $klein) : [$p, $uid]);
    if ($words) {
        [$w, $a] = $like($words, ['action', 'detail']);
        $st = $db->prepare('SELECT id, ts, action, detail FROM audit_log WHERE ' . $w); $st->execute($a);
        $up = $db->prepare('UPDATE audit_log SET action = ?, detail = ? WHERE id = ?');
        kl_stapel($db, $st->fetchAll(PDO::FETCH_ASSOC), function (array $r) use ($sub, $up): void {
            $n = [$sub($r['action'], (int)strtotime((string)$r['ts']), true), $sub($r['detail'], (int)strtotime((string)$r['ts']))];
            if ($n !== [$r['action'], $r['detail']]) $up->execute([$n[0], $n[1], $r['id']]);
        });
    }

    // event_log
    $db->prepare("UPDATE event_log SET actor = ?, actor_id = NULL, ip_part = '' WHERE actor_id = ?" . ($klein ? ' OR (actor_id IS NULL AND ts >= ? AND LOWER(actor) IN (' . $in . '))' : ''))
       ->execute($klein ? array_merge([$p, $uid, $seit], $klein) : [$p, $uid]);
    if ($words) {
        [$w, $a] = $like($words, ['action', 'target', 'detail']);
        $st = $db->prepare('SELECT id, ts, action, target, detail FROM event_log WHERE ' . $w); $st->execute($a);
        $up = $db->prepare('UPDATE event_log SET action = ?, target = ?, detail = ? WHERE id = ?');
        kl_stapel($db, $st->fetchAll(PDO::FETCH_ASSOC), function (array $r) use ($sub, $up): void {
            $n = [$sub($r['action'], (int)$r['ts'], true), $sub($r['target'], (int)$r['ts']), $sub($r['detail'], (int)$r['ts'])];
            if ($n !== [$r['action'], $r['target'], $r['detail']]) $up->execute([$n[0], $n[1], $n[2], $r['id']]);
        });
    }

    // admin_audit (Prüfsummen-Kette bleibt, siehe log_audit_pseudonym)
    [$w, $a] = $words ? $like($words, ['actor', 'action', 'target', 'detail']) : ['1 = 0', []];
    log_audit_pseudonym(function (array $r) use ($uid, $klein, $seit, $p, $sub): array {
        if ($r['actor_id'] === $uid || ($r['actor_id'] === null && $r['ts'] >= $seit && in_array(strtolower($r['actor']), $klein, true))) { $r['actor_id'] = null; $r['actor'] = $p; }
        $r['action'] = $sub($r['action'], $r['ts'], true);
        foreach (['target', 'detail'] as $k) $r[$k] = $sub($r[$k], $r['ts']);
        return $r;
    }, $p, 'actor_id = ? OR ' . $w, array_merge([$uid], $a));
}
