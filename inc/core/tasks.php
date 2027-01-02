<?php
/**
 * Aufgabenplaner: regelmäßige Arbeiten im Hintergrund (Feeds, Kalender-Abos, Aufräumen, Backup, Link-Check).
 *
 * Auslöser (Admin → System → Aufgaben):
 *  - „Beim Seitenaufruf“ (Standard): nach dem Ausliefern einer Seite wird höchstens einmal pro Minute geprüft, ob etwas fällig ist.
 *  - „Echter Cron“: der Server ruft  php cron.php  (oder  cron.php?key=…) z. B. alle 5 Minuten auf.
 *  - „Aus“.
 * Einstellungen liegen in der Tabelle settings (task_<id>_on, task_<id>_every, task_<id>_last, task_<id>_result).
 */
require_once __DIR__ . '/auth.php';

/** id => [Icon, Name, Beschreibung, Standard-Abstand in Minuten, standardmäßig an] */
const TASKS = [
    'feed'      => ['📡', 'Feeds abrufen', 'Alle RSS-/Atom-Quellen neu laden.', 30, true],
    'calendar'  => ['📅', 'Kalender-Abos', 'Abonnierte Kalender (ICS) abgleichen.', 60, true],
    'cleanup'   => ['🧹', 'Aufräumen', 'Alte Sitzungen, Login-Sperren, OSC-Befehle, Zähler & Protokolleinträge entfernen.', 1440, true],
    'backup'    => ['💾', 'Automatisches Backup', 'Datenbank & JSON-Daten nach data/backups sichern (ohne Bilder).', 1440, false],
    'linkcheck' => ['🔗', 'Link-Check', 'Alle Links der Link-Hubs prüfen.', 10080, false],
    'vrcpush'   => ['🔔', 'VRC-Nexus-Push', 'VRChat abgleichen und Push-Benachrichtigungen schicken (beobachtete Freunde, Einladungen, Gruppen-Events) – für Handy-Meldungen am besten mit echtem Cron.', 15, true],
    'glfavicon' => ['🔗', 'GhostLinks-Symbole', 'Symbole (Favicons) der verlinkten Webseiten holen und aufräumen (abschaltbar in der Zentrale → GhostLinks).', 5, true],
    'glcache'   => ['🧹', 'GhostLinks-Zwischenspeicher', 'Abgelaufene Artikelangaben, Symbole und Zähler von GhostLinks löschen.', 60, true],
    'ghostpush' => ['🔔', 'GhostPush-Zustellung', 'Wartende Benachrichtigungen zustellen (Browser und ntfy-App), z. B. nach der Ruhezeit oder wenn ein Dienst kurz nicht erreichbar war.', 5, true],
    'nexuslic'  => ['🔑', 'Nexus: Lizenz-Erinnerungen', 'Ablauf-Erinnerungen für Lizenz-Schlüssel ins interne Postfach schicken (je Konto einstellbar, je Schlüssel einmal) und offene Übertragungen nach 7 Tagen verfallen lassen.', 360, true],
    'nexusage'  => ['🔞', 'Nexus: 18+-Freigaben', 'Abgelaufene Freigaben „Verified 18+“ aufräumen (NSFW aus). Neu geprüft wird in der App.', 60, true],
    'nexuschat' => ['💬', 'Nexus-Chat aufräumen', 'Im Briefkasten des Privat-Chats abgelaufene Warte-Einträge, verschlüsselte Bilder/Sprach-Nachrichten und Nachrichten nach 30 Tagen löschen. Dazu nicht mehr verwendete Bilder der Community: sofort gesperrt, Dateien nach 14 Tagen gelöscht.', 60, true],
    'posters'   => ['🖼️', 'VRChat-Poster', 'Bilder aus den FTP-Eingangsordnern übernehmen und „live“ Bildlinks neu laden.', 15, true],
    'webhooks'  => ['🪝', 'Webhooks der Mitglieder', 'Neue VRC-Nexus-Versionen und bald beginnende Termine an die Webhooks aus „Mein Bereich“ schicken.', 15, true],
    'status'    => ['🩺', 'Status-Seite', 'Alle öffentlichen Dienste prüfen (Website, Datenbank, Nexus, Live, Mastodon, Mail, Panel, Mumble … – nur, was eingerichtet ist), Tagesverlauf (90 Tage) für status.php führen, Störungen an Status-Webhook und E-Mail melden.', 15, true],
    'federation' => ['🛰', 'Föderation', 'Öffentliche Clubs und Profile der Partner-Server abgleichen (Admin → System → Föderation).', 60, true],
    'activitypub' => ['🐘', 'Fediverse (ActivityPub)', 'Beiträge, Profil-Änderungen, Annahmen und Löschungen an Follower im Fediverse zustellen (Wiederholung mit Wartezeit, nach 3 Tagen aufgeben) und abgemeldete Profile/zurückgezogene Beiträge abgleichen.', 1, true],
    'vipgist'   => ['⭐', 'VIP-Listen → Gist', 'VIP-Listen ins GitHub-Gist spiegeln, wenn sich etwas geändert hat (auch abgelaufene Einträge). Nur mit Gist-Token.', 15, true],
    'gccare'    => ['🫂', 'GhostCommunity aufräumen', 'Abgelaufene Einträge von GhostCommunity löschen (Einwilligungs-Nachweise nach 1 Jahr).', 1440, true],
    'voice'     => ['🎙', 'Sprachräume', 'Abgelaufene Sprach-Tokens löschen, VRChat-Gruppen zwischenspeichern und die automatischen Kanäle (je Club, Gruppe, Rolle) abgleichen.', 15, true],
    'newsletter' => ['📰', 'Newsletter-Versand', 'Gestartete Newsletter-Ausgaben in Teilen verschicken (Obergrenze je Lauf und Stunde, Admin → Newsletter) und unbestätigte Anmeldungen nach 48 Std. löschen.', 5, true],
    'collab'    => ['🤝', 'Kollab-Suche', 'Gesuche nach 60 Tagen ablaufen lassen, alte geschlossene Gesuche (90 Tage) und abgelehnte Anfragen (30 Tage) löschen.', 60, true],
    'avatarbasen' => ['🧩', 'Avatar-Basen & Favoriten', 'Preise gespeicherter Favoriten und freigegebener Avatar-Basen von den öffentlichen Shop-Seiten neu holen (höchstens 1× am Tag je Produkt, 40 je Lauf; pausiert bei Not-Aus/Wartung).', 60, true],
    'upload'    => ['📤', 'GhostDrop', 'Abgelaufene Uploads löschen (danach 410), Upload-IP-Prüfsummen nach 30 Tagen leeren, alte Lösch-Marken und erledigte Meldungen entfernen.', 60, true],
    'idcheck'   => ['🪪', 'Ausweis-Prüfung', 'Ausweis-Kopien ohne Entscheidung nach 7 Tagen löschen (mit Hinweis an das Konto), alte Einträge nach 90 Tagen und verwaiste Dateien entfernen.', 60, true],
    'feedback'  => ['💡', 'Rückmelde-Center', 'Screenshots erledigter, abgelehnter und zusammengeführter Meldungen nach 90 Tagen löschen.', 1440, true],
    'stats'     => ['📈', 'Statistik-Tageszähler', 'Tageszahlen festhalten (registrierte und aktive Konten, nur Zahlen) – für das Statistik-Center im Admin.', 60, true],
    'postfach'  => ['📬', 'Postfach aufräumen', 'Mails im internen Postfach nach 90 Tagen und gelöschte Mails nach einem Tag endgültig entfernen.', 1440, true],
    'vrcstats'  => ['🌍', 'VRChat-Spielerzahl', 'Spieler online bei VRChat messen (öffentlich, ohne Anmeldung) – für die Kurve im Nexus.', 15, true],
    'ext'       => ['🧩', 'Zusatzmodule', 'Aufgaben optionaler Module, z. B. Instagram: neue Releases (Auto-Post) einreihen und fällige Beiträge senden (Grenzen, Wiederholung mit Wartezeit, Pause/Not-Aus). Ohne Modul passiert nichts.', 5, true],
    'bans'      => ['🚫', 'Banne & Sperren', 'Abgelaufene zeitliche Sperren aufheben (Konto, Nexus, Discord, Mastodon wieder frei) und Bann-Aufträge an den Discord-Bot senden (Wiederholung mit Wartezeit).', 1, true],
    'teamhinweis' => ['🔔', 'Hinweise ans Team', 'Wartet eine dringende Meldung und der Hinweis kam noch nicht an, wird er nachgeholt. Für andere Meldungen höchstens ein Hinweis am Tag (bei Belästigung oder Drohung innerhalb einer Stunde). Immer ohne Inhalt.', 5, true],
    'logs'      => ['📣', 'Logs → Discord', 'Audit-Log und Ereignis-Log über den GhostNode-Bot in die eingestellten Discord-Kanäle senden (sofort oder gesammelt; Wiederholung, wenn der Bot nicht erreichbar ist). Ohne Einstellung passiert nichts.', 1, true],
    'bkwatch'   => ['💾', 'Backup-Wächter', 'Server-Backups, Prüfung, Verschlüsselung, Speicherplatz und Cloud-Kopie beobachten (wie Admin → Backup) und jedes neue Problem einmal ins Ereignis-Log schreiben (Bereich Backups – mit „Logs → Discord“ auch nach Discord), dazu „wieder in Ordnung“.', 15, true],
    'kofirole'  => ['💖', 'Ko-fi-Supporter', 'Ko-fi-Mitgliedschaften: Supporter-Rolle 35 Tage nach der letzten Zahlung entziehen (nur die von Ko-fi vergebene), während des Not-Aus vorgemerkte Zahlungen anwenden, alte Codes/Einträge aufräumen.', 1440, true],
    'roles'     => ['🛡️', 'Verwaltete Rollen', 'Automatische Rollen abgleichen: Verified 18+, VRChat verknüpft, Supporter, Creator (vergeben und entziehen – zusätzlich bei jedem Login).', 60, true],
    'vrcgruppe' => ['👥', 'VRChat-Gruppenkonto', 'Mit dem GhostNode-Gruppenkonto (zweites VRChat-Konto) Beitrittsanfragen prüfen, freigegebene Events in den Gruppenkalender spiegeln und Ankündigungen senden – sparsam (Mindestabstände, Budget je Stunde, Pause bei 429), pausiert bei Not-Aus, Wartung und abgelaufener Sitzung. Ohne Anmeldung passiert nichts.', 5, true],
    'chatann'   => ['📣', 'GhostChat-Ankündigungen', 'Neue Releases, öffentliche Club-Events, öffentliche Poster und Störungen der Status-Seite als kurze Mitteilung in den gewählten GhostChat-Raum legen (der Server sendet sie; je Art höchstens N je Lauf, nie 18+, pausiert bei Not-Aus und Wartung). Ohne Einstellung passiert nichts.', 5, true],
    'sozapi'    => ['🛰', 'GhostSocials-Abgleich', 'Änderungen an Konten (Bann, Rollen, Rechte, Name, Löschung) und am Zustand (Not-Aus, Wartung, 18+-Sperre) an GhostSocials melden (Warteschlange mit Wiederholung, signiert), alle 5 Minuten ping. Ohne Einrichtung (/etc/ghostnode/ghostsozials-web.env) passiert nichts.', 1, true],
    'medienversand' => ['📤', 'GhostMedia-Warteschlange', 'Wartende Aufträge aus GhostMedia abarbeiten.', 1, true],
    'mailcow'   => ['✉️', 'Mailcow-Abgleich', 'Postfächer in Mailcow aus den Webseiten-Konten abgleichen (Rechte mail.webmail/mail.send, Admin-Postfach für mail.admin; sperren statt löschen) und neue Mails in die Übersicht des Postfachs holen. Ohne Mailcow passiert nichts.', 5, true],
];
const TASK_INTERVALS = [1 => '1 min', 5 => '5 min', 15 => '15 min', 30 => '30 min', 60 => '1 Std.', 180 => '3 Std.', 360 => '6 Std.', 720 => '12 Std.', 1440 => 'täglich', 10080 => 'wöchentlich'];

function tasks_mode(): string { $m = setting('tasks_mode', 'pseudo'); return in_array($m, ['pseudo', 'cron', 'off'], true) ? $m : 'pseudo'; }

function task_conf(string $id): array {
    $d = TASKS[$id];
    return ['on' => setting("task_{$id}_on", $d[4] ? '1' : '0') === '1', 'every' => max(in_array($id, ['activitypub', 'bans', 'logs', 'sozapi', 'medienversand'], true) ? 1 : 5, (int)setting("task_{$id}_every", (string)$d[3])),   // 9.2: Zustellung jede Minute
            'last' => (int)setting("task_{$id}_last", '0'), 'result' => setting("task_{$id}_result", ''), 'ok' => setting("task_{$id}_ok", '1') === '1'];
}

function tasks_due(): array {
    $due = [];
    foreach (array_keys(TASKS) as $id) { $c = task_conf($id); if ($c['on'] && $c['last'] + $c['every'] * 60 <= time()) $due[] = $id; }
    return $due;
}

/** Schlüssel für cron.php?key=… (wird bei Bedarf erzeugt) */
function tasks_key(): string {
    $k = setting('tasks_key', '');
    if (strlen($k) !== 32) { $k = bin2hex(random_bytes(16)); set_setting('tasks_key', $k); }
    return $k;
}

/** Eine Aufgabe ausführen → Ergebnistext (wirft bei Fehlern) */
function task_run(string $id): string {
    @set_time_limit(300);
    switch ($id) {
        case 'medienversand':
            require_once APP_ROOT . '/inc/modules/medien_webhook.php';
            $n = mwh_run(null, 50);
            return $n ? $n . ' Schritt(e) bearbeitet.' : 'Nichts zu tun.';
        case 'glcache':
            require_once APP_ROOT . '/inc/modules/gl_article.php';
            require_once APP_ROOT . '/inc/modules/gl_favicon.php';
            gl_art_cache_trim(time());
            gl_art_img_trim(time());
            gl_fav_trim();
            // Zähler je Minute (Prüfsummen von Konto bzw. IP): spätestens nach einem Tag weg
            foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) if (time() - (int)@filemtime($f) >= 86400) @unlink($f);
            return 'Aufgeräumt.';
        case 'glfavicon':
            require_once APP_ROOT . '/inc/modules/gl_favicon.php';
            $n = gl_fav_task();
            return $n ? $n . ' Symbol(e) abgefragt.' : 'Nichts zu tun.';
        case 'feed':
            require_once APP_ROOT . '/inc/modules/feed.php';
            $r = feed_refresh(null, false);
            return (int)($r['new'] ?? 0) . ' neue Einträge';
        case 'calendar':
            require_once APP_ROOT . '/inc/modules/calendar.php';
            require_once APP_ROOT . '/inc/modules/calendar_ics.php';
            return cal_sync_due(20) . ' Abos abgeglichen';
        case 'cleanup':
            $out = tasks_cleanup();
            try {   // Art. 17: unfertige Kontolöschungen nachholen (inc/modules/konto_loeschen.php)
                require_once APP_ROOT . '/inc/modules/konto_loeschen.php'; $n = kl_nachholen(); if ($n) $out .= ' · ' . $n . ' Kontolöschung(en) nachgeholt';
            } catch (Throwable $e) { error_log('kl_nachholen: ' . $e->getMessage()); }
            try {   // Namen gelöschter Konten: abgelaufene Sperren weg; frühere Löschungen für die Zentrale erfassen
                require_once APP_ROOT . '/inc/modules/namenssperre.php'; ns_aufraeumen(); require_once APP_ROOT . '/inc/modules/konto_dienste.php'; kdl_frueher_erfassen();
            } catch (Throwable $e) { error_log('namenssperre: ' . $e->getMessage()); }
            try {   // Art. 17: nach einer Rückspielung wieder aufgetauchte Konten erneut löschen (Lösch-Protokoll)
                require_once APP_ROOT . '/inc/modules/konto_loeschen.php'; kl_protokoll_aufraeumen(max(KL_PROTOKOLL_TAGE, kl_protokoll_frist(0))); $r = kl_nachloeschen(); if ($r['gefunden']) $out .= ' · ' . count($r['geloescht']) . ' zurückgespielte(s) Konto(en) erneut gelöscht';
            } catch (Throwable $e) { error_log('kl_nachloeschen: ' . $e->getMessage()); }
            try {   // 9.9: weich gelöschte Vorlagen der 18+-Bibliothek nach 90 Tagen endgültig löschen (nur wenn das Modul eingerichtet ist)
                if (setting('adult99_schema', '0') !== '0') { require_once APP_ROOT . '/inc/modules/clubs.php'; $n = ad99_cleanup(); if ($n) $out .= ' · ' . $n . ' gelöschte Vorlage(n) endgültig entfernt'; }
            } catch (Throwable $e) { error_log('ad99_cleanup: ' . $e->getMessage()); }
            try {   // 🔞 Darkroom: abgelaufene Einlass-Tickets und Tor-Sitzungen (nur wenn eingerichtet; inc/modules/darkroom.php)
                if (setting('darkroom_schema', '0') === '1') { require_once APP_ROOT . '/inc/modules/darkroom.php'; $n = dr_cleanup(); if ($n) $out .= ' · ' . $n . ' abgelaufene Darkroom-Einträge entfernt'; }
            } catch (Throwable $e) { error_log('dr_cleanup: ' . $e->getMessage()); }
            try {   // 💬 Browser-Chat: abgelaufene Einlass-Tickets und Sitzungen der Chat-Adresse (inc/modules/gchat_tor.php)
                if (setting('gchat_schema', '0') === '1') { require_once APP_ROOT . '/inc/modules/gchat_tor.php'; $n = gct_cleanup(); if ($n) $out .= ' · ' . $n . ' abgelaufene Chat-Einträge entfernt'; }
            } catch (Throwable $e) { error_log('gct_cleanup: ' . $e->getMessage()); }
            try {   // GhostSearch: abgelaufene Einlass-Tickets, Tor-Sitzungen und alte Zähler (nur wenn benutzt)
                if (setting('ghostsearch_schema', '0') === '1') { require_once APP_ROOT . '/inc/modules/ghostsearch.php'; gs_cleanup(); }
            } catch (Throwable $e) { error_log('gs_cleanup: ' . get_class($e)); }
            try {   // 🛠 GhostChat-Admin: abgelaufene Einlass-Tickets und Tor-Sitzungen (inc/modules/chatadmin.php)
                if (setting('chatadmin_schema', '0') === '1') { require_once APP_ROOT . '/inc/modules/chatadmin.php'; $n = mxa_cleanup(); if ($n) $out .= ' · ' . $n . ' abgelaufene GhostChat-Admin-Einträge entfernt'; }
            } catch (Throwable $e) { error_log('mxa_cleanup: ' . $e->getMessage()); }
            try {   // Fristen der internen Ansicht (inc/modules/gwfeed.php)
                if (setting('gwf_schema', '0') !== '0') { require_once APP_ROOT . '/inc/modules/gwfeed.php'; $n = gwf_cleanup(); if ($n) $out .= ' · ' . $n . ' abgelaufene Einträge entfernt'; }
            } catch (Throwable $e) { error_log('gwf_cleanup: ' . $e->getMessage()); }
            try {   // Fristen der Meldungen aus verschlüsselten Räumen und Alben (inc/modules/encreport.php)
                if (setting('er_used', '0') === '1') { require_once APP_ROOT . '/inc/modules/albums.php'; er_cleanup(); al_cleanup(); er_team_sweep(); }
            } catch (Throwable $e) { error_log('er_cleanup: ' . $e->getMessage()); }
            return $out;
        case 'mailcow':   // 9.6: Mailcow statt eigenem Mail-Stack (inc/modules/mailcow.php) – ohne /etc/ghostnode/mailcow.env nichts zu tun
            require_once APP_ROOT . '/inc/modules/mailcow.php';
            return mcow_task();
        case 'vrcgruppe':   // 👥 GhostNode-Gruppenkonto (inc/modules/vrcgruppe.php) – eigene Sperre, Mindestabstände je Funktion
            require_once APP_ROOT . '/inc/modules/vrcgruppe.php';
            return vg_task();
        case 'sozapi':   // 🛰 GhostSocials (inc/modules/sozapi.php): Abgleich + Warteschlange + ping
            require_once APP_ROOT . '/inc/modules/sozapi.php';
            return sozapi_task();
        case 'bans':   // 9.6: GhostNode-Bann (inc/modules/bans.php)
            require_once APP_ROOT . '/inc/modules/bans.php';
            return ban_task();
        case 'bkwatch':   // 💾 Backup-Wächter (inc/admin/backup_tab.php → Ereignis-Log → Logs → Discord)
            require_once APP_ROOT . '/inc/admin/backup_tab.php';
            return bk_watch_task();
        case 'teamhinweis':   // 🔔 inc/modules/gwfmod.php (nur wenn eingerichtet)
            try {   // einmalig: ältere offene Meldungen aus Räumen und Alben mit Verdacht auf Minderjährige übernehmen
                if (setting('er_adopt', '0') !== '1') { require_once APP_ROOT . '/inc/modules/albums.php'; er_adopt(); }
            } catch (Throwable $e) { error_log('er_adopt: ' . $e->getMessage()); }
            if (setting('gwf_schema', '0') === '0' && setting('sozapi_schema', '0') === '0' && setting('er_team', '0') === '0') return 'nichts zu tun';   // oder dringend aus GhostSocials bzw. Räumen/Alben
            require_once APP_ROOT . '/inc/modules/gwfmod.php';
            if (setting('gwf_schema', '0') !== '0') { gwf_minor_expire(time()); gwf_jobs_run(time()); gwf_authority_remind(time()); gwf_authority_sync(time()); }   // Fristen „minderjährig“, offene Aufträge, Erinnerung
            return gwf_urgent_retry() . ' nachgeholt · ' . (gwf_normal_send() + (setting('gwf_schema', '0') !== '0' ? gwf_blocked_send() : 0)) . ' weitere Hinweise';
        case 'logs':   // 9.6: Logs → Discord (inc/core/logs.php)
            require_once __DIR__ . '/logs.php';
            return log_send_due();
        case 'chatann':   // 📣 GhostChat-Ankündigungen (inc/modules/chatann.php)
            require_once APP_ROOT . '/inc/modules/chatann.php';
            return ca_run();
        case 'ext':   // 9.6: optionale Zusatzmodule (inc/modules/ext.php)
            require_once APP_ROOT . '/inc/modules/ext.php';
            return ext_tasks_run();
        case 'gccare':   // GhostCommunity (inc/modules/gchooks.php)
            require_once APP_ROOT . '/inc/modules/gchooks.php';
            return gch_care();
        case 'voice':
            require_once APP_ROOT . '/inc/modules/voice.php';
            return vo_task();
        case 'newsletter':
            require_once APP_ROOT . '/inc/modules/newsletter.php';
            return news_task();
        case 'idcheck':   // 🪪 Ausweis-Prüfung (inc/modules/idcheck.php)
            require_once APP_ROOT . '/inc/modules/idcheck.php';
            return idc_task();
        case 'upload':   // 📤 GhostDrop (inc/modules/upload.php)
            require_once APP_ROOT . '/inc/modules/upload.php';
            return upl_cleanup();
        case 'avatarbasen':
            require_once APP_ROOT . '/inc/modules/avatarbasen.php';
            return ab_task();
        case 'collab':
            require_once APP_ROOT . '/inc/modules/collab.php';
            return cb_task();
        case 'feedback':
            require_once APP_ROOT . '/inc/modules/feedback.php';
            return fb_task();
        case 'vipgist':
            require_once APP_ROOT . '/inc/modules/vip.php';
            return vip_task();
        case 'posters':
            require_once APP_ROOT . '/inc/modules/posters.php';
            return ps_task();
        case 'backup':
            require_once __DIR__ . '/backup.php';
            $r = backup_auto(max(1, (int)setting('backup_keep', '7')));
            if (!$r['ok']) throw new RuntimeException('Backup fehlgeschlagen (ZIP-Erweiterung vorhanden?)');
            return $r['name'] . ' · ' . round($r['size'] / 1024) . ' KB' . ($r['removed'] ? ' · ' . $r['removed'] . ' alte entfernt' : '');
        case 'vrcpush':
            require_once APP_ROOT . '/inc/modules/nexus_push.php';
            return nx_push_run();
        case 'ghostpush':
            try {   // GhostSky: abgelaufene Abholscheine (E-Mail-Adresse eines neuen Kontos) alle 5 Minuten löschen
                require_once APP_ROOT . '/inc/modules/ghostsky.php'; gsky_mail_purge();
            } catch (Throwable $e) { error_log('gsky_mail_purge: ' . get_class($e)); }
            try {   // Zwischenspeicher der AT-Protokoll-Verbindungen (inc/modules/atproto_client.php) nach spätestens 15 Minuten weg
                require_once APP_ROOT . '/inc/modules/atproto_client.php'; atpc_purge();
            } catch (Throwable $e) { error_log('atpc_purge: ' . get_class($e)); }
            require_once APP_ROOT . '/inc/modules/ghostpush.php';
            gpush_cleanup();
            $sent = gpush_flush(100);   // erst Wartendes zustellen – der Abruf bei Bluesky darf es nicht aufhalten
            try {   // GhostSky: Mitteilungen der Verbindungen mit eingeschaltetem GhostPush holen (höchstens alle 5 Minuten, kurzer Zeitrahmen)
                require_once APP_ROOT . '/inc/modules/ghostsky_notify.php';
                if (gsn_push_run()) $sent += gpush_flush(100, null, 5);
            } catch (Throwable $e) { error_log('gsn_push_run: ' . get_class($e)); }
            return $sent . ' Benachrichtigungen zugestellt';
        case 'nexuslic':
            require_once APP_ROOT . '/inc/modules/nexuslic.php';
            return nl_remind_cron(50) . ' Ablauf-Erinnerung(en) verschickt';
        case 'nexusage':
            require_once APP_ROOT . '/inc/modules/nexusacct.php';
            $n = nx_cron(20);
            try { require_once APP_ROOT . '/inc/modules/age18acc.php'; $n += acc18_cron(); } catch (Throwable $e) { /* Konto-Freigaben prüft auch jeder Zugriff selbst */ }
            $pp = 0; try { require_once APP_ROOT . '/inc/modules/adultpp.php'; $pp = pp_cron(); } catch (Throwable $e) { /* 🔞 18++: prüft auch jeder Zugriff selbst */ }
            $gm = 0; try { require_once APP_ROOT . '/inc/modules/ghostid.php'; $gm = gid_orphans_cron(); } catch (Throwable $e) { /* Zuordnungen gelöschter, nicht mehr gesperrter Konten */ }
            $n += $gm;
            return $n . ' abgelaufene Freigaben aufgeräumt' . ($pp ? ' · ' . $pp . ' weitere Stufe(n) beendet' : '');
        case 'nexuschat':   // 9.9: Chat-Briefkasten – abgelaufene Warte-Einträge, Chiffretexte (30 Tage) und alte Nachrichten
            require_once APP_ROOT . '/inc/modules/chatwait.php';
            require_once APP_ROOT . '/inc/modules/nexuschat_core.php';
            $n = cw_cron() + ch_web_cleanup();
            require_once APP_ROOT . '/inc/modules/nexuscomm.php';
            [$gesperrt, $weg] = nc_media_cleanup();   // Bilder gelöschter Community-Beiträge
            return $n . ' Einträge entfernt · Bilder: ' . $gesperrt . ' gesperrt, ' . $weg . ' gelöscht';
        case 'federation':
            require_once APP_ROOT . '/inc/modules/federation.php';
            return fed_task();
        case 'activitypub':
            require_once APP_ROOT . '/inc/modules/activitypub.php';
            return ap_task();
        case 'status':
            require_once APP_ROOT . '/inc/modules/status.php';
            return st_task();
        case 'webhooks':
            require_once APP_ROOT . '/inc/modules/me.php';
            return me_hooks_run();
        case 'kofirole':   // 💖 Ko-fi-Mitgliedschaft → Rolle „Supporter“ (inc/modules/kofirole.php)
            require_once APP_ROOT . '/inc/modules/kofirole.php';
            return kr_task();
        case 'roles':   // Rollen wie bei Discord: verwaltete Rollen (inc/core/roles.php)
            require_once APP_ROOT . '/inc/core/roles.php';
            $x = uperm_cleanup();
            return roles_sync_managed_all() . ($x ? ' ' . $x . ' abgelaufene Einzelrechte entfernt.' : '');
        case 'stats':
            require_once APP_ROOT . '/inc/modules/stats.php';
            return stc_task();
        case 'postfach':
            require_once APP_ROOT . '/inc/modules/inbox.php';
            return inbox_cleanup();
        case 'vrcstats':
            require_once APP_ROOT . '/inc/modules/vrchat_extra.php';
            $n = vrc_visits_sample(true);
            if ($n === null) throw new RuntimeException('VRChat nicht erreichbar');
            return number_format($n, 0, ',', '.') . ' Spieler online';
        case 'linkcheck':
            require_once APP_ROOT . '/inc/modules/linkcheck.php';
            $s = linkcheck_start();
            $until = time() + 240;
            while (empty($s['finished']) && time() < $until) $s = linkcheck_step();
            return empty($s['finished']) ? 'Zeit abgelaufen – läuft beim nächsten Mal weiter' : (int)$s['total'] . ' Links geprüft, ' . (int)$s['bad'] . ' kaputt';
    }
    throw new RuntimeException('Unbekannte Aufgabe');
}

/** Aufräumen in allen Modulen */
function tasks_cleanup(): string {
    $n = [];
    $db = site_db();
    $st = $db->prepare("DELETE FROM user_sessions WHERE last_seen < datetime('now','localtime','-31 days')"); $st->execute(); $n['Sitzungen'] = $st->rowCount();
    $st = $db->prepare('DELETE FROM login_attempts WHERE last < ?'); $st->execute([time() - 86400]); $n['Sperren'] = $st->rowCount();
    try { require_once __DIR__ . '/logs.php'; $n['Protokoll'] = log_prune_audit(); } catch (Throwable $e) { /* IP und Browser-Kennung nach 90 Tagen leeren, Einträge nach der Frist */ }
    try {
        require_once APP_ROOT . '/inc/modules/vrchat.php';
        $st = vrc_db()->prepare('DELETE FROM osc_queue WHERE created < ?'); $st->execute([time() - 7 * 86400]); $n['OSC'] = $st->rowCount();
        // Fristen auch für getrennte Verbindungen (vrc_sync räumt nur bei verbundenen Konten auf)
        $st = vrc_db()->prepare('DELETE FROM feed WHERE ts < ?'); $st->execute([time() - VRC_FEED_KEEP_DAYS * 86400]); $n['Verlauf'] = $st->rowCount();
        $st = vrc_db()->prepare('DELETE FROM stats WHERE ts < ?'); $st->execute([time() - 90 * 86400]); $n['Statistik'] = $st->rowCount();
    } catch (Throwable $e) { /* Nexus nie benutzt */ }
    // Fristen aus der Datenschutzerklärung, die sonst nur zufällig bei Benutzung aufgeräumt werden
    try { $st = $db->prepare('DELETE FROM tg_replay WHERE seen < ?'); $st->execute([time() - 86400]); $n['Telegram-Prüfsummen'] = $st->rowCount(); } catch (Throwable $e) { /* Tabelle fehlt */ }
    try { $st = $db->prepare('DELETE FROM vpn_versuche WHERE ts < ?'); $st->execute([time() - LOG_IP_KEEP_DAYS * 86400]); $n['VPN-Versuche'] = $st->rowCount(); } catch (Throwable $e) { /* Tabelle fehlt */ }
    try { require_once APP_ROOT . '/inc/modules/ghosttranslate.php'; $n['Übersetzer'] = gt_purge(); } catch (Throwable $e) { /* GhostTranslate: Ergebnis 7 Tage, Zähler 40 Tage */ }
    try { require_once APP_ROOT . '/inc/modules/atproto_client.php'; $n['Verbindungs-Zwischenspeicher'] = atpc_purge(); } catch (Throwable $e) { error_log('cleanup (atproto): ' . get_class($e)); }
    try { require_once APP_ROOT . '/inc/modules/bahn.php'; $n['Fahrplan'] = bahn_purge(); } catch (Throwable $e) { /* GhostPlaner Bahn: Ergebnisse wenige Minuten, Zähler 2 Tage */ }
    try { require_once APP_ROOT . '/inc/modules/conplan.php'; $n['Planer-Papierkorb'] = con_purge_trash(); } catch (Throwable $e) { /* GhostPlaner: Frist 30 Tage */ }
    $n['Bremsen'] = 0;
    foreach (glob(DATA_DIR . '/nexuswarn/rate_*.php') ?: [] as $f) if ((int)@filemtime($f) < time() - 86400 && @unlink($f)) $n['Bremsen']++;
    try {
        require_once APP_ROOT . '/inc/modules/d2chat.php';
        if (db_is_mysql() || glob(DATA_DIR . '/db/d2*.sqlite')) { $st = d2c_db()->prepare('DELETE FROM msgs WHERE ts < ?'); $st->execute([time() - D2C_KEEP_DAYS * 86400]); $n['D2-Chat'] = $st->rowCount(); }
    } catch (Throwable $e) { /* D2-Chat nie benutzt */ }
    try {
        require_once APP_ROOT . '/inc/modules/furhub.php';
        if (fh_db_present()) { $st = fh_db()->prepare('DELETE FROM rate WHERE minute < ?'); $st->execute([(int)floor(time() / 60) - 60]); $n['Zähler'] = $st->rowCount(); }
    } catch (Throwable $e) { /* egal */ }
    try { require_once APP_ROOT . '/inc/modules/medien_yt.php'; $n['YouTube-Kanallisten'] = yt_sweep(); } catch (Throwable $e) { error_log('cleanup (yt): ' . get_class($e)); }   // auch bei abgeschalteter Quelle
    try { require_once APP_ROOT . '/inc/modules/ghostlabels.php'; $n['GhostLabels'] = lbl_cleanup() + lbl_nachtragen(null, 20); } catch (Throwable $e) { error_log('cleanup (ghostlabels): ' . get_class($e)); }   // Einladungen, state, Nonces, Protokoll 12 Monate
    try { require_once APP_ROOT . '/inc/modules/roadmapvote.php'; $n['Roadmap-Stimmen'] = rv_cleanup(); } catch (Throwable $e) { /* 9.4 */ }
    try { require_once __DIR__ . '/logs.php'; $n['Ereignis-Log'] = log_cleanup(); } catch (Throwable $e) { /* 9.6 – das Audit-Log wird nie gekürzt */ }
    foreach (glob(DATA_DIR . '/cache/*.tmp') ?: [] as $f) if (filemtime($f) < time() - 3600) @unlink($f);
    $parts = [];
    foreach ($n as $k => $v) if ($v) $parts[] = $v . ' ' . $k;
    return $parts ? implode(', ', $parts) . ' entfernt' : 'nichts zu tun';
}

/**
 * Fällige (oder bestimmte) Aufgaben ausführen. Nur ein Lauf gleichzeitig (Dateisperre).
 * Gibt [id => [ok, text, sekunden]] zurück.
 */
function tasks_run(?array $only = null, bool $force = false): array {
    $lock = fopen(data_path('cache/tasks.lock'), 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return [];
    $out = [];
    try {
        $ids = $only ?? tasks_due();
        foreach ($ids as $id) {
            if (!isset(TASKS[$id])) continue;
            if (!$force && !task_conf($id)['on']) continue;
            $t0 = microtime(true);
            try { $text = task_run($id); $ok = true; }
            catch (Throwable $e) { $text = mb_substr($e->getMessage(), 0, 200); $ok = false; }
            set_setting("task_{$id}_last", (string)time());
            set_setting("task_{$id}_result", $text);
            set_setting("task_{$id}_ok", $ok ? '1' : '0');
            $out[$id] = ['ok' => $ok, 'text' => $text, 'seconds' => round(microtime(true) - $t0, 1)];
            if (!$ok) audit('Aufgabe fehlgeschlagen', TASKS[$id][1] . ': ' . $text, 'warn', ['id' => null, 'username' => 'Aufgabenplaner']);
        }
        set_setting('tasks_last_run', (string)time());
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $out;
}

/** „Beim Seitenaufruf“: nach dem Ausliefern prüfen (höchstens einmal pro Minute) */
function tasks_pseudo_cron(): void {
    if (PHP_SAPI === 'cli' || tasks_mode() !== 'pseudo') return;
    $tick = DATA_DIR . '/cache/tasks.tick';
    if (is_file($tick) && filemtime($tick) > time() - 60) return;
    @touch(data_path('cache/tasks.tick'));
    register_shutdown_function(function () {
        try {
            if (!tasks_due()) return;
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            ignore_user_abort(true);
            tasks_run();
        } catch (Throwable $e) { /* nie die Seite stören */ }
    });
}
