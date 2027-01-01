<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin-Zentrale – Aufbau wie die VRC-Nexus-App: links das gruppierte Menü, in der Mitte die Karten im 4er-Raster,
 * rechts die Schnellinfo (gerade online, Offenes, Server-Status, letzte Protokoll-Einträge, Schnellaktionen).
 * Eigene Umsetzung; Vorbild ist nur die Anordnung der App (apps/vrc-nexus/renderer: Seitenleiste mit Abschnitten, rechte Leiste).
 * Alles hier ist reine Darstellung – Rechte prüft admin.php ($TABS, $perm_for, guard_post) unverändert.
 */

/**
 * EINE Stelle für die Gruppen des linken Menüs: Gruppe => [Symbol, Name, Bereiche].
 * „Mein Bereich“ (für alle Mitglieder) steht zuerst; alle übrigen Gruppen erscheinen unter der Überschrift „Verwaltung“ –
 * jeweils nur mit den Bereichen, für die die Person das Recht hat ($TABS ist in admin.php schon nach Rechten gefiltert).
 * Bereiche, die hier fehlen (z. B. neue Module), landen automatisch unter „Weitere“ (am Ende der Verwaltung).
 */
const ADMIN_NAV_GROUPS = [
    'account'   => ['👤', 'Mein Bereich', ['account']],
    'start'     => ['📊', 'Übersicht', ['overview', 'stats']],
    'people'    => ['👥', 'Benutzer & Rechte', ['users', 'roles', 'rootadmin', 'invites', 'sessions', 'disposable', 'bans', 'mailreg']],
    'content'   => ['🗂️', 'Inhalte & Seiten', ['pages', 'regeln', 'posters', 'vip', 'help', 'newsletter', 'market', 'instagram', 'archive', 'ghosttranslate', 'bahn', 'ghostlive', 'ghostsearch']],
    'community' => ['🫂', 'Community & Moderation', ['community', 'voicemod', 'gamehub', 'creator', 'collab', 'feedback', 'tickets', 'automod', 'avatars', 'uploads', 'ghostlinks', 'ghostlabels', 'ghostsky', 'spaces']],
    'nexus'     => ['🥽', 'Nexus & Apps', ['nx_accounts', 'nx_warn', 'nx_comm', 'nx_cadm', 'nx_chat', 'nx_lic', 'idcheck', 'pp18', 'meld18', 'vrcgruppe', 'vrcg_mod']],
    'server'    => ['🖥️', 'System', ['server', 'backup', 'speicher', 'dienste', 'vpn', 'debug']],
    'system'    => ['🛡️', 'Sicherheit & Protokolle', ['system', 'status_notes', 'security', 'audit', 'events', 'adminaudit', 'logsend', 'admindev', 'mcp']],
];
/**
 * Reiter, die nur noch im Untermenü von „🧩 Dienste“ stehen (system_pages.php: ZS_DIENST_TABS): Reiter => Eltern-Reiter im Menü.
 * Die alten Adressen (admin.php?tab=dns …) gelten weiter; das Menü markiert dann „Dienste“.
 */
const ADMIN_NAV_PARENT = ['ghostchat' => 'dienste', 'ghostbot' => 'dienste', 'voice' => 'dienste', 'movie' => 'dienste', 'dns' => 'dienste', 'database' => 'dienste', 'pma' => 'dienste'];
/** Gruppen, die zu „Mein Bereich“ gehören (alles andere = „Verwaltung“) */
const ADMIN_NAV_MINE = ['account'];

/** Gruppen mit den Bereichen, die die Person sehen darf (leere Gruppen fallen weg) */
function admin_nav_groups(array $tabs): array {
    $out = []; $placed = array_keys(ADMIN_NAV_PARENT);
    foreach (ADMIN_NAV_GROUPS as $id => [$ic, $name, $keys]) {
        $placed = array_merge($placed, $keys);
        $out[$id] = [$ic, $name, array_values(array_filter($keys, fn($k) => isset($tabs[$k])))];
    }
    $rest = array_values(array_diff(array_keys($tabs), $placed));
    if ($rest) $out['more'] = ['➕', 'Weitere', $rest];
    return array_filter($out, fn($g) => $g[2] !== []);
}

/**
 * Links in „Mein Bereich“ (Menü links + Schnellzugriff in „Mein Konto“): nur Seiten, die die Person öffnen darf.
 * 🐘 Sozial / 🎮 Panel / 📝 Dokumente nur mit Recht (social.access / panel.access / docs.access) und eingerichtetem Dienst (sitenav_service_urls()).
 * → [[Symbol, Name, Ziel, kurze Beschreibung]]
 */
function admin_member_links(?array $u, bool $tiles = false): array {
    if (!$u) return [];
    $l = [['🪪', 'Mein Profil', 'me.php', 'Profil, Darstellung, Sichtbarkeit'], ['📬', 'Postfach', 'postfach.php', 'Mails von Panel, Mastodon und Co.']];
    if (function_exists('sitenav_target')) {
        if (($s = sitenav_target('@chat', 'chat.access', $u)) !== '') $l[] = ['💬', 'GhostChat', $s, 'Gruppenchats und Direktnachrichten (Matrix)'];
        if (($s = sitenav_target('@social', 'social.access', $u)) !== '') $l[] = [gn_wolf_img(20), 'Sozial', $s, 'Unser Mastodon'];
        if (($s = sitenav_target('@panel', 'panel.access', $u)) !== '') $l[] = ['🎮', 'Panel', $s, 'Gameserver verwalten'];
        if (($s = sitenav_target('@docs', 'docs.access', $u)) !== '') $l[] = ['📝', 'Dokumente', $s, 'Verschlüsselte Texte und Tabellen'];
        if (($s = sitenav_target('@pixel', 'pixelfed.access', $u)) !== '') $l[] = ['📸', 'Bilder', $s, 'Fotos teilen (Pixelfed)'];
    }
    if ($tiles) { $l[] = ['🧭', 'Dashboard', 'dashboard.php', 'Deine Startseite mit Widgets']; $l[] = ['⬇', 'Downloads', 'downloads.php', 'Alle Apps und Tools']; }
    return $l;
}

/** Bild eines Eintrags in „Mein Bereich“: nach Ziel (Seite oder Dienst), sonst wie übergeben (Wolfskopf ist schon HTML) */
function gn_member_icon(string $icon, string $href, int $px): string {
    if ($icon !== '' && $icon[0] === '<') return $icon;
    $byIcon = ['💬' => '@chat', '🎮' => '@panel', '📝' => '@docs', '📸' => '@pixel'];
    $key = $href === 'me.php' ? 'GhostProfile' : (gn_img_key($href) !== null ? $href : ($byIcon[$icon] ?? $href));
    return gn_icon_html($icon, $key, $px);
}

/** Name der Gruppe eines Bereichs (für die Brotkrume über der Überschrift) */
function admin_nav_group_of(array $groups, string $tab): string {
    $tab = ADMIN_NAV_PARENT[$tab] ?? $tab;
    foreach ($groups as [, $name, $keys]) if (in_array($tab, $keys, true)) return $name;
    return '';
}

/** Schnellaktionen (Übersicht und rechte Leiste) – nur, was die Person darf */
function admin_quick_actions(): array {
    $q = [];
    if (can('users.manage')) $q[] = ['➕', 'Benutzer anlegen', 'admin.php?tab=users#new'];
    if (can('invites.manage')) $q[] = ['🎟️', 'Einladung', 'admin.php?tab=invites'];
    if (can('security.manage')) $q[] = ['🔐', 'Sicherheit', 'admin.php?tab=security'];
    if (can('pages.manage')) { $q[] = ['✨', 'Neue Seite', 'dashboard.php?edit=1#new']; $q[] = ['✎', 'Index sortieren', 'dashboard.php?edit=1']; }
    if (can('linkcheck.run')) $q[] = ['🩺', 'Link-Check', 'linkcheck.php'];
    if (can('backup.download')) $q[] = ['💾', 'Backup', 'backup.php'];
    $q[] = ['📅', 'Kalender', 'calendar.php'];
    if (can('admin.access')) { $q[] = ['⚠️', 'Nexus-Warnliste', 'nexuswarn.php']; $q[] = ['🪪', 'Nexus-Konten', 'nexusacct.php']; }
    if (can('budget.access') && function_exists('page_is_site_owner') && page_is_site_owner()) $q[] = ['💶', 'Budget', 'budget.php'];   // private Seite der Besitzerin (PAGE_OWNER_ONLY)
    return $q;
}

/**
 * Offene Aufgaben (Meldungen, Prüfungen) je Bereich: [Bereich => [Symbol, Text, Anzahl]] – nur mit dem Recht des Bereichs.
 * Jede Quelle für sich abgesichert: fehlt ein Modul oder klemmt seine Tabelle, fehlt nur diese Zeile.
 */
function admin_open_items(array $tabs): array {
    $src = [
        'feedback' => ['💡', 'neue Rückmeldungen', fn() => function_exists('fb_counts') ? (int)fb_counts()['new'] : 0],
        'automod'  => ['🤖', 'zur Prüfung (Auto-Moderation)', function () { if (!function_exists('am_counts')) return 0; $c = am_counts(0, current_user()); return (int)$c['open'] + (int)$c['appeals']; }],
        'market'   => ['🧩', 'Marktplatz: Meldungen & Prüfungen', fn() => function_exists('mkt_report_count') ? mkt_report_count() + count(mkt_pkgs('pending')) : 0],
        'vip'      => ['⭐', 'VIP-Einträge warten', fn() => function_exists('vip_lists') ? array_sum(array_map(fn($l) => (int)$l['pending'], vip_lists())) : 0],
        'creator'  => ['🎨', 'Creator-Meldungen', fn() => function_exists('cr_reports') ? count(cr_reports('open')) : 0],
        'avatars'  => ['🖼', 'gemeldete Profilbilder', fn() => function_exists('av_open_count') ? av_open_count() : 0],
        'idcheck'  => ['🪪', 'Ausweis-Prüfungen warten', fn() => function_exists('idc_open_count') ? idc_open_count() : 0],   // Tab nur für die Besitzerin sichtbar
        'pp18'     => ['🔞', '18++-Anträge warten', fn() => function_exists('tt_open_count') ? tt_open_count('pp') : 0],   // Tab nur für die Besitzerin sichtbar
        'meld18'   => ['🔞', 'Meldungen warten', fn() => function_exists('gwf_open_count') ? gwf_open_count(current_user()) : 0],   // Tab nur mit wirksamem 18+-Moderator
        'tickets'  => ['📨', 'Team-Tickets offen', fn() => function_exists('tt_open_count') ? tt_open_count('allgemein') : 0],
        'uploads'  => ['📤', 'gemeldete Uploads', fn() => function_exists('upl_open_count') && can('upload.moderate') ? upl_open_count() : 0],
        'ghostlinks' => ['🔗', 'GhostLinks: Meldungen', fn() => function_exists('gl_open_count') && can('ghostlinks.manage') ? gl_open_count() : 0],
        'users'    => ['🗑', 'Löschungen in den Diensten: von Hand prüfen oder überfällig', fn() => function_exists('kdl_pruef_zahl') ? kdl_pruef_zahl(current_user()) : 0],
        'mailreg'  => ['✉️', 'GhostMail-Anträge', fn() => function_exists('mrg_open_count') ? mrg_open_count() : 0],
        'bans'     => ['🚫', 'Einsprüche & Bann-Aufträge mit Handarbeit', fn() => function_exists('ban_get') ? (int)site_db()->query("SELECT COUNT(*) FROM bans WHERE appeal_state = 'open'")->fetchColumn() + (int)site_db()->query('SELECT COUNT(*) FROM ban_jobs WHERE done = -2')->fetchColumn() : 0],
    ];
    $out = [];
    foreach ($src as $tab => [$ic, $label, $fn]) {
        if (!isset($tabs[$tab])) continue;   // Bereich unsichtbar = kein Recht
        try { $n = (int)$fn(); } catch (Throwable $e) { continue; }
        if ($n > 0) $out[$tab] = [$ic, $label, $n];
    }
    return $out;
}

/** Daten der rechten Leiste (Schnellinfo) */
function admin_info_data(array $tabs): array {
    $db = site_db();
    $d = ['online' => [], 'open' => admin_open_items($tabs), 'recent' => [], 'server' => null, 'fails' => 0];
    try {
        $d['online'] = $db->query("SELECT u.id, u.username, u.display_name, r.name AS role_name, r.color AS role_color, MAX(s.last_seen) AS seen
            FROM user_sessions s JOIN users u ON u.id = s.user_id JOIN roles r ON r.id = u.role_id
            WHERE s.last_seen > datetime('now','localtime','-15 minutes') GROUP BY u.id, u.username, u.display_name, r.name, r.color ORDER BY seen DESC LIMIT 8")->fetchAll();
    } catch (Throwable $e) { /* Sitzungstabelle fehlt */ }
    if (can('audit.view')) {
        try { $d['recent'] = $db->query('SELECT action, username, level, ts FROM audit_log ORDER BY id DESC LIMIT 5')->fetchAll(); } catch (Throwable $e) { /* leer */ }
    }
    if (can('security.manage') || can('audit.view')) {
        try { $d['fails'] = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE level = 'security' AND action LIKE 'Login fehl%' AND ts > datetime('now','localtime','-1 day')")->fetchColumn(); } catch (Throwable $e) { /* leer */ }
    }
    if (can('system.manage') && function_exists('sv_status')) {
        $s = sv_status();
        if ($s) {
            $svc = (array)($s['services'] ?? []);
            $d['server'] = ['age' => time() - (int)($s['time'] ?? 0), 'up' => count(array_filter($svc, fn($x) => !empty($x['active']))), 'all' => count($svc),
                'load' => (float)(($s['load'] ?? [0])[0] ?? 0), 'cpus' => max(1, (int)($s['cpus'] ?? 1)), 'reboot' => !empty($s['reboot_required'])];
        } else $d['server'] = false;   // kein Server-Agent (Webhosting)
    }
    return $d;
}

/** Rechte Leiste ausgeben. $settings = site_settings() */
function admin_info_view(array $info, array $settings): void {
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $ago = function (?string $ts): string {
        if (!$ts) return '';
        $d = time() - strtotime($ts);
        return $d < 60 ? 'gerade eben' : ($d < 3600 ? 'vor ' . floor($d / 60) . ' Min.' : ($d < 86400 ? 'vor ' . floor($d / 3600) . ' Std.' : date('d.m.', strtotime($ts))));
    };
    echo '<div class="ai-head"><b>Schnellinfo</b><button type="button" class="gna-ibtn" data-gna-act="info-close" aria-label="Schnellinfo schließen" title="Schließen">✕</button></div><div class="ai-body">';

    // Status der Webseite (immer)
    $maint = !empty($settings['maintenance']);
    echo '<section class="ai-sec" aria-labelledby="aiSt"><h2 id="aiSt">Status</h2><ul class="ai-kv">'
        . '<li><span>Webseite</span><b class="' . ($maint ? 'gold' : 'green') . '">' . ($maint ? 'Wartung' : '● Online') . '</b></li>'
        . '<li><span>Datenbank</span><b>' . (db_is_mysql() ? 'MySQL/MariaDB' : 'SQLite') . '</b></li>'
        . '<li><span>PHP</span><b>' . $h(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION) . '</b></li>';
    if ($info['fails']) echo '<li><span>Fehlversuche 24 Std.</span><b class="red">' . (int)$info['fails'] . '</b></li>';
    if ($info['server']) {
        $s = $info['server'];
        echo '<li><span>Server-Agent</span><b class="' . ($s['age'] > 180 ? 'red' : 'green') . '">' . ($s['age'] > 180 ? 'veraltet' : '● aktuell') . '</b></li>'
            . '<li><span>Dienste</span><b class="' . ($s['up'] < $s['all'] ? 'red' : 'green') . '">' . $s['up'] . ' / ' . $s['all'] . ' aktiv</b></li>'
            . '<li><span>CPU-Last</span><b>' . $h(number_format($s['load'], 2, ',', '')) . ' · ' . $s['cpus'] . ' Kerne</b></li>'
            . ($s['reboot'] ? '<li><span>Neustart</span><b class="gold">nötig</b></li>' : '');
    } elseif ($info['server'] === false) {
        echo '<li><span>Server-Agent</span><b class="muted">keiner (Webhosting)</b></li>';
    }
    echo '</ul>' . ($info['server'] !== null ? '<a class="ai-more" href="admin.php?tab=server">Server öffnen →</a>' : '') . '</section>';

    // Offene Aufgaben
    echo '<section class="ai-sec" aria-labelledby="aiOpen"><h2 id="aiOpen">Offen</h2>';
    if ($info['open']) {
        echo '<ul class="ai-list">';
        foreach ($info['open'] as $tab => [$ic, $label, $n]) echo '<li><a href="admin.php?tab=' . $h($tab) . '"><span class="ai-ic" aria-hidden="true">' . gn_icon_html($ic, 'tab:' . $tab, 20) . '</span><span class="ai-t">' . $h($label) . '</span><span class="gna-badge">' . (int)$n . '</span></a></li>';
        echo '</ul>';
    } else echo '<p class="ai-empty">✓ Nichts offen</p>';
    echo '</section>';

    // Gerade online
    echo '<section class="ai-sec" aria-labelledby="aiOn"><h2 id="aiOn">Gerade online <small>' . count($info['online']) . '</small></h2>';
    if ($info['online']) {
        echo '<ul class="ai-list ai-people">';
        foreach ($info['online'] as $u) echo '<li><span class="ai-p">' . avatar($u, 'online') . '<span class="ai-t"><b>' . $h($u['display_name'] ?: $u['username']) . '</b><small>' . $h(user_rank($u)['label']) . ' · ' . $h($ago($u['seen'])) . '</small></span></span></li>';
        echo '</ul>';
    } else echo '<p class="ai-empty">Niemand außer dir</p>';
    echo '</section>';

    // Letzte Protokoll-Einträge
    if (can('audit.view')) {
        echo '<section class="ai-sec" aria-labelledby="aiLog"><h2 id="aiLog">Zuletzt im Protokoll</h2>';
        if ($info['recent']) {
            echo '<ul class="ai-log">';
            foreach ($info['recent'] as $r) echo '<li class="lv-' . $h($r['level']) . '"><span class="fl-dot" aria-hidden="true"></span><span class="ai-t"><b>' . $h(gn_klar((string)$r['action'])) . '</b><small>' . $h($r['username'] ?: 'System') . ' · ' . $h($ago($r['ts'])) . '</small></span></li>';
            echo '</ul><a class="ai-more" href="admin.php?tab=audit">Ganzes Protokoll →</a>';
        } else echo '<p class="ai-empty">Noch keine Einträge</p>';
        echo '</section>';
    }

    // Schnellaktionen
    $qa = admin_quick_actions();
    if ($qa) {
        echo '<section class="ai-sec" aria-labelledby="aiQa"><h2 id="aiQa">Schnellaktionen</h2><ul class="ai-qa">';
        foreach ($qa as [$ic, $label, $href]) echo '<li><a href="' . $h($href) . '"><span aria-hidden="true">' . gn_emoji_img($ic, 20) . '</span>' . $h($label) . '</a></li>';
        echo '</ul></section>';
    }
    echo '</div>';
}
