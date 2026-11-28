<?php
/**
 * Discord – Einstieg (9.x): Die Server-Verwaltung (Übersicht, Nachrichten mit Embed-Baukasten, geplante Nachrichten, Mitglieder &
 * Moderation, Rollen, Kanäle & Einladungen, Events mit Kalender, Emojis, AutoMod-Regeln) ist ins Discord-Dashboard des
 * GhostNode-Bots (node_discord) umgezogen. Diese Seite schickt dorthin – angemeldet über botdash.php (signiertes Ticket).
 *
 * Hier bleibt nur, was zum Website-Bot gehört (eigener Token, ohne Dauerbetrieb):
 *  - discord.php?interactions – Interactions-Endpunkt (Slash-Befehle und Knöpfe des Website-Bots, Ed25519-Signatur)
 *  - discord.php?cron=<schlüssel> – Begrüßung, Auto-Posts und noch nicht übernommene geplante Nachrichten
 *  - discord.php?view=website – Einstellungen des Website-Bots (Befehle, Rollen-Knöpfe, Automatik, Token), Recht „discord.manage“
 * Kalender und Countdowns erreicht der Bot über botapi.php.
 */
require_once __DIR__ . '/inc/modules/discord_bot.php';

// Slash-Befehle & Knöpfe: Discord ruft discord.php?interactions auf (signiert mit Ed25519, ohne Anmeldung)
if (isset($_GET['interactions'])) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Content-Type: text/plain; charset=utf-8'); exit("Interactions-Endpunkt der Discord-Zentrale – bereit.\n"); }
    dbot_endpoint();
}

// Cron-Aufruf (ohne Anmeldung, nur mit geheimem Schlüssel): discord.php?cron=<schlüssel>
if (isset($_GET['cron'])) {
    header('Content-Type: text/plain; charset=utf-8');
    if (!hash_equals(discord_cron_key(), (string)$_GET['cron'])) { http_response_code(403); exit("falscher Schlüssel\n"); }
    $r = dbot_run_all();
    echo "ok – {$r['scheduled']} geplant, {$r['welcome']} Begrüßung/Auto-Rolle, {$r['autoposts']} Auto-Post(s)\n" . ($r['errors'] ? implode("\n", $r['errors']) . "\n" : '');
    exit;
}

/** Eigene Adresse (für Endpunkt- und Cron-URL) */
function dc_self_url(string $query): string {
    return (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . strtok($_SERVER['REQUEST_URI'] ?? '/discord.php', '?') . '?' . $query;
}

auth_require_setup();
// Ohne „?view=website“ (und ohne Formular-Aufruf) geht es ins Discord-Dashboard des Bots – eine Stelle für alles
$view = (string)($_GET['view'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' && $view !== 'website') {
    header('Cache-Control: no-store');
    header('Location: botdash.php?go=1');
    exit;
}
require_permission('discord.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    guard_post('discord.manage');
    session_write_close();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $in = $_POST;
    $act = (string)($in['act'] ?? '');
    $gid = (string)($in['guild'] ?? setting('discord_guild', ''));
    $id = function (string $k) use ($in) { return discord_valid_id((string)($in[$k] ?? '')); };
    $out = ['ok' => true];
    try {
        switch ($act) {
            // ----- Einrichtung -----
            case 'setup_save':
                $token = trim((string)($in['token'] ?? ''));
                if (!preg_match('/^[\w\-.]{50,120}$/', $token)) throw new DiscordError('Das sieht nicht wie ein Bot-Token aus (Developer-Portal → Bot → „Reset Token“).');
                try { $me = discord_api('GET', '/users/@me', [], null, '', $token); }
                catch (DiscordError $e) { throw new DiscordError(strpos($e->getMessage(), 'ungültig') !== false ? 'Discord kennt diesen Token nicht – bitte im Developer-Portal unter Bot → „Reset Token“ einen neuen erzeugen und komplett kopieren.' : $e->getMessage()); }
                if (empty($me['bot'])) throw new DiscordError('Das ist kein Bot-Token.');
                discord_set_token($token);
                audit('Discord-Bot eingerichtet', discord_name($me), 'security');
                $out = ['msg' => 'Bot „' . discord_name($me) . '“ verbunden.'];
                break;
            case 'setup_remove':
                discord_set_token(null);
                audit('Discord-Bot entfernt', '', 'security');
                break;
            case 'settings_save':
                if (isset($in['guild'])) set_setting('discord_guild', preg_match('/^\d{15,22}$/', $in['guild']) ? $in['guild'] : '');
                if (isset($in['channel'])) set_setting('discord_channel', preg_match('/^\d{15,22}$/', $in['channel']) ? $in['channel'] : '');
                $out = ['msg' => 'Gespeichert.'];
                break;
            case 'cron_reset':
                set_setting('discord_cron', bin2hex(random_bytes(16)));
                $out = ['msg' => 'Neuer Cron-Schlüssel erstellt – alte Adresse funktioniert nicht mehr.'];
                break;

            // ----- Start -----
            case 'init':
                $me = discord_api('GET', '/users/@me');
                if (setting('discord_bot_id', '') !== $me['id']) set_setting('discord_bot_id', $me['id']);
                $guilds = discord_api('GET', '/users/@me/guilds');
                $auto = dbot_run_all();
                $sent = $auto['scheduled'] + $auto['autoposts'];
                $cur = setting('discord_guild', '');
                if (!array_filter($guilds, function ($g) use ($cur) { return $g['id'] === $cur; }) && $guilds) { $cur = $guilds[0]['id']; set_setting('discord_guild', $cur); }
                $out = ['bot' => ['id' => $me['id'], 'name' => discord_name($me), 'avatar' => discord_user_avatar($me), 'invite' => discord_invite_url($me['id'])],
                        'guilds' => array_map(function ($g) { return ['id' => $g['id'], 'name' => $g['name'], 'icon' => discord_guild_icon($g)]; }, $guilds),
                        'guild' => $cur, 'channel' => setting('discord_channel', ''), 'sent' => $sent];
                break;
            // ----- Kanäle (für Auswahlfelder) -----
            case 'channels':
                $channels = discord_api('GET', '/guilds/' . discord_valid_id($gid) . '/channels');
                usort($channels, function ($a, $b) { return [$a['type'] === 4 ? 0 : 1, $a['position']] <=> [$b['type'] === 4 ? 0 : 1, $b['position']]; });
                $out = ['channels' => array_map(function ($c) {
                    return ['id' => $c['id'], 'name' => $c['name'], 'type' => (int)$c['type'], 'icon' => DISCORD_CHANNEL_TYPES[$c['type']][0] ?? '•', 'type_name' => DISCORD_CHANNEL_TYPES[$c['type']][1] ?? '',
                            'parent' => $c['parent_id'] ?? '', 'topic' => $c['topic'] ?? '', 'nsfw' => !empty($c['nsfw']), 'position' => (int)$c['position'], 'slowmode' => (int)($c['rate_limit_per_user'] ?? 0)];
                }, $channels)];
                break;
            // ----- Rollen (für Auswahlfelder) -----
            case 'roles':
                $roles = discord_api('GET', '/guilds/' . discord_valid_id($gid) . '/roles');
                usort($roles, function ($a, $b) { return $b['position'] <=> $a['position']; });
                $out = ['roles' => array_map(function ($r) {
                    $p = (int)$r['permissions'];
                    return ['id' => $r['id'], 'name' => $r['name'], 'color' => discord_color((int)$r['color']), 'position' => (int)$r['position'], 'hoist' => !empty($r['hoist']), 'mentionable' => !empty($r['mentionable']),
                            'managed' => !empty($r['managed']), 'admin' => (bool)($p & 8), 'mod' => (bool)($p & (2 | 4 | (1 << 40))), 'everyone' => $r['name'] === '@everyone'];
                }, $roles)];
                break;
            // ----- Slash-Befehle -----
            case 'cmds':
                $cfg = dbot_cmd_cfg();
                $st = dbot_get('istats', []);
                $out = ['builtins' => array_map(function ($n, $b) use ($cfg, $st) { return ['name' => $n, 'desc' => $b[0], 'nsfw' => $b[2], 'on' => !in_array($n, $cfg['disabled'], true), 'uses' => (int)($st[$n] ?? 0),
                                                                                   'options' => array_map(function ($o) { return $o['name']; }, $b[1])]; }, array_keys(dbot_builtins()), dbot_builtins()),
                        'custom' => $cfg['custom'], 'nsfw_default' => $cfg['nsfw_default'], 'sfw_default' => $cfg['sfw_default'],
                        'app_id' => setting('discord_app_id', ''), 'pubkey' => setting('discord_pubkey', '') !== '', 'endpoint' => dc_self_url('interactions'), 'endpoint_set' => setting('discord_endpoint_ok', ''),
                        'registered' => (int)setting('discord_cmds_registered_' . $gid, '0'), 'log' => array_slice(dbot_get('ilog', []), 0, 40), 'stats' => $st, 'sodium' => function_exists('sodium_crypto_sign_verify_detached'),
                        'https' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'sources_nsfw' => DBOT_NSFW_SOURCES, 'sources_sfw' => DBOT_SFW_SOURCES,
                        'providers' => array_map(function ($p) { return $p[1] . ' ' . $p[0]; }, NSFW_PROVIDERS)];
                break;
            case 'bot_setup':
                $app = dbot_app();
                $msg = 'Anwendung „' . ($app['name'] ?? '') . '“ erkannt.';
                if (!empty($in['set_endpoint'])) {
                    $url = dc_self_url('interactions');
                    if (strpos($url, 'https://') !== 0) throw new DiscordError('Discord verlangt eine HTTPS-Adresse. Die Seite läuft gerade über http – bitte über https:// aufrufen (SSL beim Hoster aktivieren).');
                    try { discord_api('PATCH', '/applications/@me', [], ['interactions_endpoint_url' => $url]); }
                    catch (DiscordError $e) { throw new DiscordError('Discord konnte den Endpunkt nicht bestätigen: ' . $e->getMessage() . ' – trage die Adresse sonst im Developer-Portal unter „General Information → Interactions Endpoint URL“ ein.'); }
                    set_setting('discord_endpoint_ok', $url);
                    $msg .= ' Endpunkt eingetragen.';
                }
                $n = dbot_register(discord_valid_id($gid));
                audit('Discord: Slash-Befehle registriert', $n . ' Befehle');
                $out = ['msg' => $msg . ' ' . $n . ' Befehle auf dem Server registriert.'];
                break;
            case 'endpoint_confirm':
                set_setting('discord_endpoint_ok', dc_self_url('interactions'));
                $out = ['msg' => 'Gemerkt.'];
                break;
            case 'cmds_register':
                $n = dbot_register(discord_valid_id($gid));
                $out = ['msg' => $n . ' Befehle bei Discord registriert – sie sind sofort verfügbar.'];
                break;
            case 'cmd_toggle':
                $cfg = dbot_cmd_cfg();
                $name = (string)($in['name'] ?? '');
                if (!isset(dbot_builtins()[$name])) throw new DiscordError('Unbekannter Befehl.');
                $cfg['disabled'] = array_values(array_diff($cfg['disabled'], [$name]));
                if (empty($in['on'])) $cfg['disabled'][] = $name;
                dbot_set('cmds', $cfg);
                $out = ['msg' => '/' . $name . (empty($in['on']) ? ' aus' : ' an') . ' – zum Übernehmen „Bei Discord registrieren“ klicken.'];
                break;
            case 'cmd_defaults':
                $cfg = dbot_cmd_cfg();
                if (in_array($in['nsfw_default'] ?? '', DBOT_NSFW_SOURCES, true)) $cfg['nsfw_default'] = $in['nsfw_default'];
                if (in_array($in['sfw_default'] ?? '', DBOT_SFW_SOURCES, true)) $cfg['sfw_default'] = $in['sfw_default'];
                dbot_set('cmds', $cfg);
                $out = ['msg' => 'Gespeichert.'];
                break;
            case 'cmd_save':
                $cfg = dbot_cmd_cfg();
                $name = mb_strtolower(trim((string)($in['name'] ?? '')));
                if (!preg_match(DBOT_NAME_RE, $name)) throw new DiscordError('Befehlsname: 1–32 Kleinbuchstaben, Zahlen, - oder _ (keine Leerzeichen).');
                if (isset(dbot_builtins()[$name])) throw new DiscordError('/' . $name . ' ist schon eingebaut.');
                $resp = mb_substr(trim((string)($in['response'] ?? '')), 0, 2000);
                if ($resp === '') throw new DiscordError('Bitte eine Antwort eingeben.');
                $c = ['name' => $name, 'desc' => mb_substr(trim((string)($in['desc'] ?? '')), 0, 100), 'response' => $resp, 'title' => mb_substr(trim((string)($in['title'] ?? '')), 0, 256),
                      'embed' => !empty($in['embed']), 'color' => preg_match('/^#?([0-9a-f]{6})$/i', (string)($in['color'] ?? ''), $m) ? hexdec($m[1]) : 0x5865f2,
                      'image' => preg_match('#^https://\S+$#', trim((string)($in['image'] ?? ''))) ? trim($in['image']) : '', 'ephemeral' => !empty($in['ephemeral']), 'nsfw' => !empty($in['nsfw']), 'uses' => 0];
                $old = (string)($in['old'] ?? '');
                $found = false;
                foreach ($cfg['custom'] as &$x) if ($x['name'] === ($old ?: $name)) { $c['uses'] = (int)($x['uses'] ?? 0); $x = $c; $found = true; }
                unset($x);
                if (!$found) {
                    if (array_filter($cfg['custom'], function ($x) use ($name) { return $x['name'] === $name; })) throw new DiscordError('/' . $name . ' gibt es schon.');
                    if (count($cfg['custom']) >= 80) throw new DiscordError('Maximal 80 eigene Befehle.');
                    $cfg['custom'][] = $c;
                }
                dbot_set('cmds', $cfg);
                $out = ['msg' => '/' . $name . ' gespeichert – „Bei Discord registrieren“ klicken, damit er erscheint.'];
                break;
            case 'cmd_delete':
                $cfg = dbot_cmd_cfg();
                $cfg['custom'] = array_values(array_filter($cfg['custom'], function ($x) use ($in) { return $x['name'] !== ($in['name'] ?? ''); }));
                dbot_set('cmds', $cfg);
                $out = ['msg' => 'Gelöscht – „Bei Discord registrieren“ klicken, damit er verschwindet.'];
                break;
            case 'cmd_test':
                // Befehl im Dashboard ausprobieren – ohne Discord, ohne Seiteneffekte
                $me = ['id' => '100000000000000001', 'username' => user_label() ?: 'du', 'global_name' => user_label() ?: 'Du'];
                $opts = [];
                foreach ((array)json_decode((string)($in['options'] ?? '{}'), true) as $k => $v) if ($v !== '' && $v !== null) $opts[] = ['name' => (string)$k, 'value' => $v];
                $it = ['type' => 2, 'guild_id' => $gid, 'channel_id' => setting('discord_channel', '') ?: '0', 'application_id' => '0', 'token' => '', 'member' => ['user' => $me, 'roles' => [], 'joined_at' => date('c')],
                       'data' => ['name' => (string)($in['name'] ?? ''), 'options' => $opts]];
                $GLOBALS['dbot_test'] = true;   // nichts protokollieren
                $r = dbot_handle($it, true);
                if (!empty($r['_later'])) { $r = ['type' => 4, 'data' => $r['_later']()]; }
                $out = ['response' => $r['data'] ?? $r];
                break;

            // ----- Rollen-Knöpfe -----
            case 'panels':
                $out = ['panels' => dbot_get('panels', [])];
                break;
            case 'panel_save':
                $btns = [];
                foreach ((array)($in['b_role'] ?? []) as $i => $role) {
                    if (!preg_match('/^\d{15,22}$/', (string)$role)) continue;
                    $label = mb_substr(trim((string)(($in['b_label'] ?? [])[$i] ?? '')), 0, 80);
                    $btns[] = ['role' => $role, 'label' => $label !== '' ? $label : 'Rolle', 'emoji' => mb_substr(trim((string)(($in['b_emoji'] ?? [])[$i] ?? '')), 0, 64), 'style' => (int)(($in['b_style'] ?? [])[$i] ?? 2)];
                }
                if (!$btns) throw new DiscordError('Bitte mindestens eine Rolle hinzufügen.');
                if (count($btns) > 25) throw new DiscordError('Höchstens 25 Knöpfe pro Nachricht.');
                $panels = dbot_get('panels', []);
                $pid = (string)($in['id'] ?? '');
                $p = ['id' => $pid !== '' ? preg_replace('/\W/', '', $pid) : bin2hex(random_bytes(4)), 'channel' => $id('channel'), 'title' => mb_substr(trim((string)($in['title'] ?? '')) ?: 'Rollen auswählen', 0, 256),
                      'desc' => mb_substr(trim((string)($in['desc'] ?? '')), 0, 2000), 'color' => preg_match('/^#?([0-9a-f]{6})$/i', (string)($in['color'] ?? ''), $m) ? hexdec($m[1]) : 0x5865f2,
                      'mode' => in_array($in['mode'] ?? '', ['toggle', 'unique', 'add'], true) ? $in['mode'] : 'toggle', 'buttons' => $btns, 'message' => '', 'guild' => $gid];
                $old = null;
                foreach ($panels as $k => $x) if ($x['id'] === $p['id']) { $old = $x; unset($panels[$k]); }
                if ($old && $old['message'] !== '' && $old['channel'] === $p['channel']) {
                    try { discord_api('PATCH', '/channels/' . $p['channel'] . '/messages/' . $old['message'], [], dbot_panel_message($p)); $p['message'] = $old['message']; } catch (DiscordError $e) {}
                }
                if ($p['message'] === '') {
                    if ($old && $old['message'] !== '') { try { discord_api('DELETE', '/channels/' . $old['channel'] . '/messages/' . $old['message']); } catch (DiscordError $e) {} }
                    $r = discord_send($p['channel'], dbot_panel_message($p));
                    $p['message'] = (string)($r['id'] ?? '');
                }
                $panels[] = $p;
                dbot_set('panels', array_values($panels));
                audit('Discord: Rollen-Knöpfe ' . ($old ? 'aktualisiert' : 'gepostet'), $p['title']);
                $out = ['msg' => $old ? 'Rollen-Knöpfe aktualisiert.' : 'Rollen-Knöpfe gepostet.'];
                break;
            case 'panel_delete':
                $panels = dbot_get('panels', []);
                foreach ($panels as $k => $x) if ($x['id'] === ($in['id'] ?? '')) {
                    if (!empty($in['message']) && $x['message'] !== '') { try { discord_api('DELETE', '/channels/' . $x['channel'] . '/messages/' . $x['message']); } catch (DiscordError $e) {} }
                    unset($panels[$k]);
                }
                dbot_set('panels', array_values($panels));
                $out = ['msg' => 'Entfernt.'];
                break;

            // ----- Automatik -----
            case 'auto':
                $w = dbot_welcome_cfg();
                unset($w['known']);
                $out = ['welcome' => $w, 'autoposts' => array_map(function ($a) { unset($a['seen']); return $a; }, dbot_autoposts()), 'cron' => dc_self_url('cron=' . discord_cron_key()), 'cron_last' => (int)setting('discord_cron_last', '0'),
                        'providers' => array_map(function ($p) { return ['name' => $p[1] . ' ' . $p[0], 'nsfw' => $p[4], 'sfw' => $p[5]]; }, NSFW_PROVIDERS), 'ratings' => NSFW_RATINGS,
                        'saved' => nsfw_saved((int)(current_user()['id'] ?? 0))];
                break;
            case 'welcome_save':
                $w = dbot_welcome_cfg();
                foreach (['on', 'embed', 'bye_on'] as $k) $w[$k] = !empty($in[$k]);
                foreach (['channel', 'bye_channel', 'autorole'] as $k) $w[$k] = preg_match('/^\d{15,22}$/', (string)($in[$k] ?? '')) ? $in[$k] : '';
                $w['text'] = mb_substr(trim((string)($in['text'] ?? '')), 0, 1500) ?: $w['text'];
                $w['bye_text'] = mb_substr(trim((string)($in['bye_text'] ?? '')), 0, 1000) ?: $w['bye_text'];
                $w['color'] = preg_match('/^#[0-9a-f]{6}$/i', (string)($in['color'] ?? '')) ? $in['color'] : '#38d5e6';
                if ($w['on'] && $w['channel'] === '') throw new DiscordError('Bitte einen Kanal für die Begrüßung wählen.');
                dbot_set('welcome', $w);
                $out = ['msg' => 'Gespeichert.'];
                break;
            case 'welcome_test':
                $w = dbot_welcome_cfg();
                if ($w['channel'] === '') throw new DiscordError('Erst einen Kanal wählen und speichern.');
                $me = discord_api('GET', '/users/@me');
                $g = discord_api('GET', '/guilds/' . discord_valid_id($gid), ['with_counts' => 'true']);
                $txt = strtr($w['text'], ['{user}' => '**' . discord_name($me) . '**', '{name}' => discord_name($me), '{server}' => $g['name'] ?? '', '{count}' => (string)(int)($g['approximate_member_count'] ?? 0)]);
                discord_send($w['channel'], $w['embed'] ? ['content' => '🧪 Test der Begrüßung:', 'embeds' => [['description' => $txt, 'color' => hexdec(ltrim($w['color'], '#')), 'thumbnail' => ['url' => discord_user_avatar($me)]]]] : ['content' => '🧪 ' . $txt]);
                $out = ['msg' => 'Test-Begrüßung gesendet.'];
                break;
            case 'welcome_run':
                $n = dbot_run_welcome(true);
                $out = ['msg' => 'Geprüft – ' . $n . ' Aktion(en).'];
                break;
            case 'autopost_save':
                $list = dbot_autoposts();
                $kind = ($in['kind'] ?? '') === 'rss' ? 'rss' : 'images';
                $a = ['id' => preg_replace('/\W/', '', (string)($in['id'] ?? '')) ?: bin2hex(random_bytes(4)), 'name' => mb_substr(trim((string)($in['name'] ?? '')), 0, 80), 'kind' => $kind, 'channel' => $id('channel'),
                      'interval' => max(30, min(10080, (int)($in['interval'] ?? 240))), 'paused' => false, 'last_error' => '', 'last_post' => 0, 'count' => 0, 'seen' => [], 'note' => mb_substr(trim((string)($in['note'] ?? '')), 0, 300)];
                if ($kind === 'rss') {
                    $a['url'] = trim((string)($in['url'] ?? ''));
                    $items = dbot_rss($a['url']);
                    if ($a['name'] === '') $a['name'] = parse_url($a['url'], PHP_URL_HOST) ?: 'Feed';
                    $a['seen'] = array_slice(array_column($items, 'id'), 1);   // nur der neueste kommt beim ersten Lauf
                } else {
                    $a['provider'] = isset(NSFW_PROVIDERS[$in['provider'] ?? '']) ? $in['provider'] : 'e926';
                    $a['rating'] = isset(NSFW_RATINGS[$in['rating'] ?? '']) ? $in['rating'] : 'safe';
                    $a['q'] = implode(' ', nsfw_parse_tags((string)($in['q'] ?? '')));
                    if (!NSFW_PROVIDERS[$a['provider']][4]) $a['rating'] = 'safe';
                    if ($a['rating'] !== 'safe') {
                        $ch = discord_api('GET', '/channels/' . $a['channel']);
                        if (empty($ch['nsfw'])) throw new DiscordError('NSFW-Auto-Posts gehen nur in altersbeschränkte Kanäle (Kanal bearbeiten → „Altersbeschränkter Kanal“).');
                    }
                    if ($a['name'] === '') $a['name'] = NSFW_PROVIDERS[$a['provider']][0] . ($a['q'] !== '' ? ': ' . $a['q'] : '');
                }
                $a['next_at'] = !empty($in['now']) ? time() : time() + $a['interval'] * 60;
                $found = false;
                foreach ($list as &$x) if ($x['id'] === $a['id']) { $a['count'] = (int)($x['count'] ?? 0); $a['seen'] = $kind === $x['kind'] && $kind === 'images' ? (array)($x['seen'] ?? []) : $a['seen']; $x = $a; $found = true; }
                unset($x);
                if (!$found) { if (count($list) >= 30) throw new DiscordError('Maximal 30 Auto-Posts.'); $list[] = $a; }
                dbot_set('autoposts', $list);
                $sent = !empty($in['now']) ? dbot_run_autoposts() : 0;
                $after = array_values(array_filter(dbot_autoposts(), function ($x) use ($a) { return $x['id'] === $a['id']; }));
                if ($sent === 0 && $after && $after[0]['last_error'] !== '') throw new DiscordError('Gespeichert, aber der erste Post klappte nicht: ' . $after[0]['last_error']);
                $out = ['msg' => 'Auto-Post gespeichert' . ($sent ? ' und ersten Beitrag gesendet.' : '.')];
                break;
            case 'autopost_toggle':
            case 'autopost_delete':
            case 'autopost_now':
                $list = dbot_autoposts();
                foreach ($list as $k => &$x) {
                    if ($x['id'] !== ($in['id'] ?? '')) continue;
                    if ($act === 'autopost_delete') unset($list[$k]);
                    if ($act === 'autopost_toggle') { $x['paused'] = empty($x['paused']); $x['last_error'] = ''; }
                    if ($act === 'autopost_now') { $x['next_at'] = 0; $x['paused'] = false; }
                }
                unset($x);
                dbot_set('autoposts', array_values($list));
                $n = $act === 'autopost_now' ? dbot_run_autoposts() : 0;
                if ($act === 'autopost_now') {
                    $after = array_values(array_filter(dbot_autoposts(), function ($x) use ($in) { return $x['id'] === $in['id']; }));
                    if (!$n && $after && $after[0]['last_error'] !== '') throw new DiscordError($after[0]['last_error']);
                }
                $out = ['msg' => ['autopost_toggle' => 'Geändert.', 'autopost_delete' => 'Gelöscht.', 'autopost_now' => $n . ' Beitrag/Beiträge gesendet.'][$act]];
                break;
            default:
                throw new DiscordError('Unbekannte Aktion.');
        }
    } catch (Throwable $e) {
        http_response_code(400);
        $out = ['error' => $e->getMessage()];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$configured = discord_configured();
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Website-Bot · Discord</title>
    <?php echo emoji_favicon('🤖'); ?>
    <link rel="stylesheet" href="assets/css/hud.css">
    <link rel="stylesheet" href="assets/css/discord.css">
</head>
<body>
<?php auth_corner(); ?>
<div class="wrapper" style="max-width: 1320px;">
    <div class="nav-bar">
        <a href="botdash.php?go=1" class="nav-back">&larr; ZUM DISCORD-DASHBOARD</a>
        <?php if ($configured): ?><span class="dc-guildpick"><span id="botInfo"></span><select id="guildSel" aria-label="Server"></select></span><?php endif; ?>
    </div>
    <header class="dc-head">
        <div>
            <div class="hud-tag">Discord // Website-Bot</div>
            <h1>Website-Bot</h1>
            <p class="dc-small">Server-Verwaltung (Nachrichten, geplante Nachrichten, Mitglieder, Rollen, Kanäle, Events, Emojis, AutoMod) läuft jetzt im
               <a href="botdash.php?go=1">Discord-Dashboard</a>. Hier stellst du nur den Website-Bot ein: seine Slash-Befehle, Rollen-Knöpfe, Begrüßung und Auto-Posts.</p>
        </div>
    </header>

<?php if (!$configured): ?>
    <div class="dc-setup">
        <div class="panel">
            <div class="panel-title">🤖 Bot verbinden</div>
            <form id="setupForm">
                <label class="field" for="dcToken">Bot-Token</label>
                <input type="password" id="dcToken" name="token" autocomplete="off" required placeholder="MTEy…">
                <button class="btn btn-gold" style="margin-top: 12px; width: 100%;">Verbinden</button>
            </form>
            <div class="dc-error" id="setupErr" hidden></div>
            <p class="dc-small">🔒 Der Token wird verschlüsselt gespeichert (AES-256-GCM) und nie wieder angezeigt. Wer ihn hat, kann den Bot steuern – nicht weitergeben!</p>
        </div>
        <div class="panel">
            <div class="panel-title">So bekommst du einen Bot (5 Minuten)</div>
            <ol class="dc-steps">
                <li>Auf <a href="https://discord.com/developers/applications" target="_blank" rel="noopener noreferrer">discord.com/developers/applications</a> → <b>New Application</b>, Namen vergeben.</li>
                <li>Links <b>Bot</b> → <b>Reset Token</b> → Token kopieren und hier einfügen.</li>
                <li>Unter <b>Privileged Gateway Intents</b> einschalten: <b>Server Members Intent</b> (für Mitgliederlisten) und <b>Message Content Intent</b> (um Nachrichten-Texte zu lesen).</li>
                <li>Nach dem Verbinden zeigt dir die Zentrale einen <b>Einladungslink</b>, mit dem du den Bot auf deinen Server holst.</li>
                <li>Auf dem Server die Bot-Rolle in der Rollenliste <b>über</b> die Rollen schieben, die er verwalten soll.</li>
            </ol>
        </div>
    </div>
<?php else: ?>
    <nav class="dc-tabs" id="tabs" role="tablist">
        <?php foreach (['commands' => ['⚡', 'Befehle'], 'panels' => ['🎛', 'Rollen-Knöpfe'], 'auto' => ['🤖', 'Automatik'], 'settings' => ['⚙', 'Einstellungen']] as $k => [$ic, $l]): ?>
            <button type="button" class="dc-tab" data-tab="<?php echo $k; ?>" role="tab"><span><?php echo $ic; ?></span><?php echo $l; ?></button>
        <?php endforeach; ?>
    </nav>
    <div class="dc-error" id="globalErr" hidden></div>

    <section class="dc-pane" data-pane="commands" hidden>
        <div id="cmdSetup"><div class="dc-loading">Lade …</div></div>
        <div class="dc-cols">
            <div class="panel"><div class="panel-title">⚡ Eingebaute Befehle</div><div id="cmdBuiltins"></div></div>
            <div>
                <div class="panel"><div class="panel-title">✨ Eigene Befehle <button type="button" class="btn btn-sm btn-gold" id="cmdNew">＋ Neu</button></div><div id="cmdCustom"></div>
                    <p class="dc-small">Platzhalter: <code>{user}</code> erwähnt die Person, <code>{name}</code> ihr Name, <code>{text}</code> der Zusatz-Text, <code>{channel}</code>, <code>{date}</code>, <code>{time}</code>, <code>{random:A|B|C}</code> zufällige Auswahl.</p></div>
                <div class="panel"><div class="panel-title">🧪 Ausprobieren</div>
                    <form id="cmdTest" class="dc-inline" style="max-width: none;"><select name="name" id="cmdTestSel"></select><input type="text" name="opts" placeholder="Optionen, z. B. seiten=20 anzahl=3"><button class="btn btn-sm btn-gold">Testen</button></form>
                    <div id="cmdTestOut" class="dc-preview" style="margin-top: 10px;"></div></div>
                <div class="panel"><div class="panel-title">📜 Letzte Benutzungen</div><div id="cmdLog"></div></div>
            </div>
        </div>
    </section>

    <section class="dc-pane" data-pane="panels" hidden>
        <div class="dc-cols">
            <form class="panel" id="panelForm">
                <div class="panel-title" id="panelFormTitle">🎛 Rollen-Knöpfe erstellen</div>
                <input type="hidden" name="id" value="">
                <p class="dc-small">Mitglieder holen sich Rollen per Klick selbst – z. B. Spezies, Pronomen, Interessen, Ping-Rollen oder „Regeln akzeptiert“. Braucht die eingerichteten Slash-Befehle (Reiter „Befehle“), weil Discord die Klicks an deinen Server schickt.</p>
                <label class="field">Kanal</label><select name="channel" class="dc-chsel" required></select>
                <div class="dc-row"><div><label class="field">Überschrift</label><input type="text" name="title" maxlength="256" placeholder="🐾 Wähle deine Spezies"></div><div style="max-width: 110px;"><label class="field">Farbe</label><input type="color" name="color" value="#5865f2"></div></div>
                <label class="field">Text</label><textarea name="desc" rows="2" maxlength="2000" placeholder="Klick auf einen Knopf, um die Rolle zu bekommen."></textarea>
                <label class="field">Verhalten</label>
                <select name="mode"><option value="toggle">Mehrere Rollen – erneuter Klick nimmt die Rolle wieder weg</option><option value="unique">Nur eine Rolle aus dieser Gruppe (z. B. Pronomen)</option><option value="add">Nur hinzufügen (z. B. „Regeln akzeptiert“)</option></select>
                <label class="field">Knöpfe</label>
                <div id="panelRows"></div>
                <button type="button" class="btn btn-sm" id="panelAdd">＋ Knopf</button>
                <div class="dc-actions"><button class="btn btn-gold">📨 Posten / aktualisieren</button><button type="button" class="btn" id="panelReset" hidden>Abbrechen</button></div>
            </form>
            <div class="panel"><div class="panel-title">📋 Vorhandene Rollen-Knöpfe</div><div id="panelList"><div class="dc-loading">Lade …</div></div></div>
        </div>
    </section>

    <section class="dc-pane" data-pane="auto" hidden>
        <div class="dc-cols">
            <form class="panel" id="welcomeForm">
                <div class="panel-title">👋 Begrüßung, Auto-Rolle &amp; Abschied</div>
                <label class="dc-check"><input type="checkbox" name="on" value="1"> Neue Mitglieder begrüßen</label>
                <div class="dc-row"><div><label class="field">Kanal</label><select name="channel" class="dc-chsel"><option value="">– wählen –</option></select></div><div style="max-width: 110px;"><label class="field">Farbe</label><input type="color" name="color" value="#38d5e6"></div></div>
                <label class="field">Text <small>({user}, {name}, {server}, {count} = Mitgliederzahl)</small></label><textarea name="text" rows="3" maxlength="1500"></textarea>
                <label class="dc-check"><input type="checkbox" name="embed" value="1"> als Infobox mit Profilbild</label>
                <label class="field">Auto-Rolle für neue Mitglieder</label><select name="autorole" class="dc-rolesel"><option value="">– keine –</option></select>
                <label class="dc-check"><input type="checkbox" name="bye_on" value="1"> Melden, wenn jemand den Server verlässt</label>
                <div class="dc-row"><div><label class="field">Abschieds-Kanal</label><select name="bye_channel" class="dc-chsel"><option value="">– wählen –</option></select></div></div>
                <label class="field">Abschieds-Text</label><input type="text" name="bye_text" maxlength="1000">
                <div class="dc-actions"><button class="btn btn-gold">Speichern</button><button type="button" class="btn btn-sm" id="welcomeTest">🧪 Test senden</button><button type="button" class="btn btn-sm" id="welcomeRun">⟳ Jetzt prüfen</button></div>
                <p class="dc-small">Ohne Dauerbetrieb erkennt der Bot neue Mitglieder beim Cron-Aufruf (alle 5 Minuten, siehe unten) oder wenn du die Zentrale öffnest.</p>
            </form>
            <div>
                <div class="panel"><div class="panel-title">📡 Auto-Posts <button type="button" class="btn btn-sm btn-gold" id="apNew">＋ Neu</button></div><div id="apList"><div class="dc-loading">Lade …</div></div>
                    <p class="dc-small">Postet regelmäßig Bilder aus den Bilder-APIs (e926/e621, Danbooru, Rule34 …) oder neue Einträge eines RSS-Feeds. NSFW nur in altersbeschränkte Kanäle.
                       Die <a href="nsfw.php">🔞 NSFW-Galerie</a> zum Stöbern ist eine eigene Seite.</p></div>
                <div class="panel"><div class="panel-title">⏲ Cron</div><div id="autoCron" class="dc-small"></div></div>
            </div>
        </div>
    </section>

    <section class="dc-pane" data-pane="settings" hidden>
        <div class="dc-cols">
            <div class="panel">
                <div class="panel-title">🤖 Bot</div>
                <div id="botBox"></div>
                <p class="dc-small">Bot auf einen weiteren Server holen: Einladungslink öffnen und Server auswählen. Die Rechte sind so gewählt, dass alle Funktionen der Zentrale gehen.</p>
            </div>
            <form class="panel" id="settingsForm">
                <div class="panel-title">⚙ Standard</div>
                <label class="field">Standard-Kanal (für „In Discord teilen“ aus VRC Nexus usw.)</label>
                <select name="channel" class="dc-chsel"><option value="">– keiner –</option></select>
                <button class="btn btn-gold" style="margin-top: 10px;">Speichern</button>
            </form>
            <div class="panel">
                <div class="panel-title">🔑 Token</div>
                <form id="tokenForm"><label class="field">Neuen Token eintragen (ersetzt den alten)</label><input type="password" name="token" autocomplete="off" required><button class="btn btn-sm btn-gold" style="margin-top: 8px;">Ersetzen</button></form>
                <button type="button" class="btn btn-danger" id="removeBot" style="margin-top: 14px;">Bot-Verbindung entfernen</button>
            </div>
            <div class="panel">
                <div class="panel-title">⏲ Cron &amp; geplante Nachrichten</div>
                <p class="dc-small">Begrüßung und Auto-Posts des Website-Bots laufen über diese Adresse – alle 5 Minuten aufrufen lassen:</p>
                <div class="dc-cron"><code id="cronUrl"><?php echo e(dc_self_url('cron=' . discord_cron_key())); ?></code><button type="button" class="btn btn-sm" data-copy="<?php echo e(dc_self_url('cron=' . discord_cron_key())); ?>">⧉ Kopieren</button><button type="button" class="btn btn-sm btn-danger" id="cronReset">Neuer Schlüssel</button></div>
                <?php $pending = count(discord_scheduled()); if ($pending): ?>
                <p class="dc-small">⏰ <?php echo $pending; ?> geplante Nachricht(en) aus der alten Discord-Zentrale laufen noch hier. Sie werden ins Discord-Dashboard übernommen, sobald jemand mit diesem Recht dort den Reiter „Geplant“ öffnet.</p>
                <?php endif; ?>
            </div>
        </div>
    </section>

    <div class="pm" id="dcModal" hidden role="dialog" aria-modal="true"><div class="pm-box"><button type="button" class="pm-x" data-close aria-label="Schließen">&times;</button><div id="dcModalBody"></div></div></div>
<?php endif; ?>
</div>
<script>window.DC = { configured: <?php echo $configured ? 'true' : 'false'; ?> };</script>
<script src="assets/js/discord.js"></script>
</body>
</html>
