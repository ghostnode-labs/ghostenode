<?php
/**
 * GhostNode Web-API (v1) – Schlüssel, Rechte, Limits und Endpunkte. Ausgeliefert über api.php.
 * Schlüssel: „gnk_“ + 40 Zeichen, gespeichert nur als SHA-256; je Benutzer höchstens 10, jederzeit widerrufbar.
 */
require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over

const WA_SCOPES = [
    'read'      => ['Lesen', 'Profil, Seiten, Kalender, Changelog, News'],
    'community' => ['Community', 'Nexus-Community lesen und posten (braucht ein verbundenes VRChat-Konto in VRC Nexus Web)'],
    'presence'  => ['Foren-Kopplung', 'Nur Name und die Profil-Felder, die du freigegeben hast (Online-Status, VRChat-Name/-Profil, Profilseite) – z. B. für ein WoltLab-Forum'],
    'admin'     => ['Admin', 'Nur für Konten mit Admin-Rechten: Server-Übersicht, Plugins prüfen, Benutzer, Protokoll, D2-Chat moderieren (Admin-Plugin in VRC Nexus und D2 Nexus)'],
];

/** Rechte eines Benutzers (für API-Aufrufe ohne Browser-Sitzung) */
function wa_permissions(array $user): array {
    if (isset($user['permissions']) && is_array($user['permissions']) && empty($user['preview'])) return $user['permissions'];
    return roles_user_permissions((int)$user['id']);   // alle Rollen des Kontos (inc/core/roles.php)
}

function wa_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('webapi_schema', '0') === '1') return;
    site_db()->exec('CREATE TABLE IF NOT EXISTS api_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, name TEXT NOT NULL DEFAULT \'\', prefix TEXT NOT NULL,
        key_hash TEXT NOT NULL UNIQUE, scopes TEXT NOT NULL DEFAULT \'read\', created INTEGER NOT NULL, last_used INTEGER NOT NULL DEFAULT 0, uses INTEGER NOT NULL DEFAULT 0)');
    set_setting('webapi_schema', '1');
}
function wa_keys(int $uid): array {
    wa_schema();
    $st = site_db()->prepare('SELECT id, name, prefix, scopes, created, last_used, uses FROM api_keys WHERE user_id = ? ORDER BY id DESC');
    $st->execute([$uid]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function wa_create(int $uid, string $name, array $scopes): string {
    wa_schema();
    if (count(array_filter(wa_keys($uid), fn($k) => strpos((string)$k['prefix'], 'gnk_') === 0)) >= 10) throw new InvalidArgumentException('Höchstens 10 Schlüssel – bitte erst einen widerrufen.');
    $scopes = array_values(array_intersect(array_keys(WA_SCOPES), $scopes)) ?: ['read'];
    $key = 'gnk_' . bin2hex(random_bytes(20));
    site_db()->prepare('INSERT INTO api_keys (user_id, name, prefix, key_hash, scopes, created) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$uid, mb_substr(trim($name) ?: 'Schlüssel', 0, 40), substr($key, 0, 10), hash('sha256', $key), implode(',', $scopes), time()]);
    audit('API-Schlüssel erstellt', substr($key, 0, 10) . '… (' . implode(', ', $scopes) . ')');
    ks_access($uid, 'access_api');
    return $key;
}
function wa_revoke(int $uid, int $id): void {
    wa_schema();
    site_db()->prepare('DELETE FROM api_keys WHERE id = ? AND user_id = ?')->execute([$id, $uid]);
    audit('API-Schlüssel widerrufen', '#' . $id);
}
/** Schlüssel aus Authorization: Bearer … oder X-Api-Key → [Schlüssel-Zeile, Benutzer] oder null */
function wa_auth(): ?array {
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $key = preg_match('/^Bearer\s+(gn[ko]_[0-9a-f]{40})$/', $h, $m) ? $m[1] : (string)($_SERVER['HTTP_X_API_KEY'] ?? '');
    if ($key === '') return null;
    if (!preg_match('/^gn[ko]_[0-9a-f]{40}$/', $key)) throw new WaError('Ungültiger API-Schlüssel.', 401);
    wa_schema();
    $st = site_db()->prepare('SELECT * FROM api_keys WHERE key_hash = ?');
    $st->execute([hash('sha256', $key)]);
    $k = $st->fetch(PDO::FETCH_ASSOC);
    if (!$k) throw new WaError('Ungültiger API-Schlüssel.', 401);
    $u = site_db()->prepare('SELECT * FROM users WHERE id = ?'); $u->execute([(int)$k['user_id']]);
    $user = $u->fetch(PDO::FETCH_ASSOC);
    if (!$user || (isset($user['active']) && !(int)$user['active'])) throw new WaError('Konto gesperrt.', 403);
    site_db()->prepare('UPDATE api_keys SET last_used = ?, uses = uses + 1 WHERE id = ?')->execute([time(), (int)$k['id']]);
    $k['scopes'] = explode(',', (string)$k['scopes']);
    return [$k, $user];
}
const WA_PRESENCE_MAX = 100;
/** 9.2: ein Token aus presence/batch → Freigaben des Kontos oder null (ungültig, widerrufen, ohne Scope „presence“, Konto gesperrt) */
function wa_presence_one($tok): ?array {
    if (!is_string($tok) || !preg_match('/^gno_[0-9a-f]{40}$/', $tok)) return null;   // nur Token aus „Mit GhostID anmelden“, keine eigenen API-Schlüssel
    wa_schema();
    $st = site_db()->prepare('SELECT * FROM api_keys WHERE key_hash = ?');
    $st->execute([hash('sha256', $tok)]);
    $k = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    if (!$k || !in_array('presence', explode(',', (string)$k['scopes']), true)) return null;
    $u = site_db()->prepare('SELECT * FROM users WHERE id = ?'); $u->execute([(int)$k['user_id']]);
    $user = $u->fetch(PDO::FETCH_ASSOC);
    $u->closeCursor();
    if (!$user || (isset($user['active']) && !(int)$user['active'])) return null;
    site_db()->prepare('UPDATE api_keys SET last_used = ?, uses = uses + 1 WHERE id = ?')->execute([time(), (int)$k['id']]);
    return me_presence($user);
}
class WaError extends RuntimeException { public int $status; public function __construct(string $m, int $s = 400) { parent::__construct($m); $this->status = $s; } }

/** Endpunkte – $key = [Schlüssel, Benutzer] oder null (öffentlich) */
function wa_route(string $method, string $path, ?array $key): array {
    $need = function (string $scope) use ($key): array {
        if (!$key) throw new WaError('Für diesen Endpunkt wird ein API-Schlüssel gebraucht.', 401);
        if (!in_array($scope, $key[0]['scopes'], true)) throw new WaError('Dem Schlüssel fehlt das Recht „' . $scope . '“.', 403);
        return $key[1];
    };
    $q = fn(string $k, $d = '') => $_GET[$k] ?? $d;
    // Admin-Endpunkte: Recht „admin“ am Schlüssel UND Admin-Rechte des Kontos (jedes Mal neu geprüft – entzogene Rechte wirken sofort)
    $admin = function (string $perm = 'admin.access') use ($need): array {
        $u = $need('admin');
        $u['permissions'] = wa_permissions($u);
        if (!in_array('admin.access', $u['permissions'], true) || !in_array($perm, $u['permissions'], true)) throw new WaError('Dein Konto hat dafür keine Rechte (' . $perm . ').', 403);
        return $u;
    };
    $body = function (): array { static $b = null; if ($b === null) { $b = json_decode(PHP_SAPI === 'cli' && isset($GLOBALS['__wa_test_body']) ? (string)$GLOBALS['__wa_test_body'] : (string)file_get_contents('php://input', false, null, 0, 20000), true); $b = is_array($b) ? $b : []; } return $b; };   // Tests: $GLOBALS['__wa_test_body'] (nur CLI)
    switch ("$method $path") {
        case 'GET status':
            return ['ok' => true, 'service' => 'ghostnode-web-api', 'version' => 1, 'time' => time(), 'authed' => (bool)$key, 'docs' => 'api.php'];
        case 'GET versions': {
            require_once __DIR__ . '/changelog.php';
            $n = max(1, min(100, (int)$q('limit', 20)));
            return ['items' => array_map(fn($r) => ['version' => $r['v'], 'date' => $r['date'], 'url' => $r['url'], 'downloads' => array_map(fn($a) => ['name' => $a['name'], 'url' => $a['url'], 'size' => $a['size']], $r['assets'])], array_slice(cl_fetch(), 0, $n))];
        }
        case 'GET versions/latest': {
            require_once __DIR__ . '/changelog.php';
            $r = cl_fetch()[0] ?? null;
            if (!$r) throw new WaError('Gerade keine Versionsliste verfügbar.', 503);
            return ['version' => $r['v'], 'date' => $r['date'], 'url' => $r['url'], 'downloads' => $r['assets']];
        }
        case 'GET news': {
            require_once __DIR__ . '/nexuspulse.php';
            $items = np_steam();
            $kind = (string)$q('kind');
            if ($kind !== '') $items = array_values(array_filter($items, fn($x) => $x['kind'] === $kind));
            return ['items' => array_slice($items, 0, max(1, min(30, (int)$q('limit', 10))))];
        }
        case 'GET market': {
            require_once __DIR__ . '/market.php';
            return mk_index();
        }
        case 'GET me': {
            $u = $need('read');
            $perms = wa_permissions($u);
            $out = ['id' => (int)$u['id'], 'name' => user_label($u), 'username' => $u['username'], 'role_id' => (int)$u['role_id'], 'scopes' => $key[0]['scopes'], 'admin' => in_array('admin.access', $perms, true)];
            try { require_once __DIR__ . '/avatar.php'; $out['avatar_url'] = user_avatar_url((int)$u['id'], 512, true); } catch (Throwable $e) { /* 9.6: ohne Profilbild */ }
            if (in_array('admin', $key[0]['scopes'], true)) $out['permissions'] = array_values(array_diff($perms, roles_secret_perms()));   // Grauzone/verdeckt nie über die API
            return $out;
        }
        /* ---------- 9.2: Foren-Kopplung (WoltLab-Paket com.ghostnode.vrcnexus) – nur freigegebene Felder ---------- */
        case 'GET presence': {
            $u = $need('presence');
            require_once __DIR__ . '/me.php';
            return me_presence($u);
        }
        case 'POST presence/batch': {   // ein Abruf für die Online-Box eines Forums: jedes Token meldet nur sein eigenes Konto
            require_once __DIR__ . '/me.php';
            $toks = (array)($body()['tokens'] ?? []);
            if (count($toks) > WA_PRESENCE_MAX) throw new WaError('Höchstens ' . WA_PRESENCE_MAX . ' Token je Abruf.', 400);
            return ['items' => array_map('wa_presence_one', array_values($toks))];
        }
        /* ---------- Admin (Plugin „Admin-Panel“ in VRC Nexus und D2 Nexus) ---------- */
        case 'GET admin/overview': {
            $u = $admin();
            $db = site_db();
            $n = fn(string $sql) => (int)$db->query($sql)->fetchColumn();
            $out = ['user' => user_label($u), 'permissions' => array_values(array_diff($u['permissions'], roles_secret_perms())),
                'users' => ['total' => $n('SELECT COUNT(*) FROM users'), 'active' => $n('SELECT COUNT(*) FROM users WHERE active = 1'), 'locked' => $n('SELECT COUNT(*) FROM users WHERE active = 0')]];
            require_once __DIR__ . '/market.php';
            $out['market'] = ['pending' => count(mk_pending()), 'published' => count(json_decode(mk_index()['index'], true)['plugins'] ?? [])];
            $f = '/var/lib/ghostnode/status.json';
            if (is_readable($f) && ($st = json_decode((string)file_get_contents($f), true))) {
                $svc = array_map(fn($x) => ['name' => (string)($x['name'] ?? ''), 'active' => !empty($x['active'])], (array)($st['services'] ?? []));
                $out['server'] = ['time' => (int)($st['time'] ?? 0), 'load' => $st['load'] ?? null, 'uptime' => $st['uptime'] ?? null, 'disk' => $st['disk'] ?? null, 'mem' => $st['mem'] ?? null,
                    'services' => $svc, 'down' => array_values(array_map(fn($x) => $x['name'], array_filter($svc, fn($x) => !$x['active'])))];
            } else $out['server'] = null;
            try { require_once __DIR__ . '/d2chat.php'; $out['d2'] = d2c_admin(['id' => 'gn' . $u['id'], 'name' => $u['username']], 'stats', [], true); } catch (Throwable $e) { $out['d2'] = null; }
            $out['audit'] = $db->query("SELECT ts, username, action, detail, level FROM audit_log ORDER BY id DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
            return $out;
        }
        /* ---------- Corsair Xeneon Edge (iCUE-Widget „GhostNode Admin“, AdminTools-Repo edge/): Schutzschalter + Not-Aus NUR einschalten ---------- */
        case 'GET admin/safety': {   // dieselben Quellen wie die Claude-Konnektoren (get_safety/get_backup in mcpconn_tools.php)
            $admin();
            return wa_safety(in_array(WA_PANIC_SCOPE, $key[0]['scopes'], true));
        }
        case 'POST admin/panic': {
            $u = $need(WA_PANIC_SCOPE);   // eigener Scope – „admin“ allein reicht nie
            $u['permissions'] = wa_permissions($u);
            $kid = (int)$key[0]['id'];
            if (!in_array('admin.access', $u['permissions'], true)) {
                audit('Web-API: Not-Aus abgelehnt', 'Schlüssel #' . $kid . ' · Konto ohne admin.access', 'security', $u);
                throw new WaError('Dein Konto hat dafür keine Rechte (admin.access).', 403);
            }
            // dieselben Hürden wie bei der Vergabe, bei jedem Aufruf neu (fail closed): kein Dienst-/Bot-Konto, nicht abgelaufen, 2FA noch da
            $why = wa_panic_account_block($u);
            if ($why !== '') {
                audit('Web-API: Not-Aus abgelehnt', 'Schlüssel #' . $kid . ' · ' . $why, 'security', $u);
                throw new WaError('Dieses Konto darf den Not-Aus nicht über die API auslösen (' . $why . ').', 403);
            }
            if (nw_rate_over('apipanic|k' . $kid, WA_PANIC_RATE)) throw new WaError('Zu viele Not-Aus-Anfragen (Limit ' . WA_PANIC_RATE . '/min).', 429);
            $b = $body();
            if (array_key_exists('on', $b) && $b['on'] === false) {
                audit('Web-API: Not-Aus aufheben abgelehnt', 'Schlüssel #' . $kid . ' · aufheben nur in der Zentrale', 'security', $u);
                throw new WaError('Aufheben geht nie über die API – nur in der Zentrale mit 2FA.', 403);
            }
            if (count($b) !== 1 || ($b['on'] ?? null) !== true) throw new WaError('Erwartet genau {"on":true}.', 400);
            return wa_panic_on($u, $kid);
        }
        case 'GET admin/market': {
            $admin('market.manage');
            require_once __DIR__ . '/market.php';
            return ['pending' => mk_pending()];
        }
        case 'POST admin/market/review': {
            $u = $admin('market.manage');
            require_once __DIR__ . '/market.php';
            $b = $body();
            mk_review((string)($b['id'] ?? ''), (string)($b['version'] ?? ''), (string)($b['decision'] ?? ''), (string)($b['note'] ?? ''), $u);
            audit('Plugin geprüft (App)', ($b['id'] ?? '') . ' ' . ($b['version'] ?? '') . ' → ' . ($b['decision'] ?? ''), 'info', $u);
            return ['ok' => true];
        }
        case 'GET admin/users': {
            $admin('users.view');
            $s = '%' . str_replace(['%', '_'], '', mb_substr((string)$q('q'), 0, 40)) . '%';
            $st = site_db()->prepare('SELECT u.id, u.username, u.display_name, u.active, u.last_login, r.name AS role FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.username LIKE ? OR u.display_name LIKE ? ORDER BY u.last_login DESC LIMIT 100');
            $st->execute([$s, $s]);
            return ['users' => array_map(fn($r) => ['id' => (int)$r['id'], 'username' => $r['username'], 'name' => $r['display_name'], 'role' => (string)$r['role'], 'active' => (bool)$r['active'], 'lastLogin' => $r['last_login']], $st->fetchAll(PDO::FETCH_ASSOC))];
        }
        case 'POST admin/users/active': {
            $u = $admin('users.manage');
            $b = $body(); $id = (int)($b['id'] ?? 0); $on = !empty($b['active']);
            if ($id === (int)$u['id']) throw new WaError('Dein eigenes Konto sperrst du besser nicht.');
            $tu = user_load($id);
            if (!$tu) throw new WaError('Benutzer nicht gefunden.', 404);
            if (!empty($tu['role_is_system'])) throw new WaError('Der Besitzer kann nicht gesperrt werden.', 403);
            $actor = user_load((int)$u['id']) ?: $u;
            if (($w = roles_user_why($actor, $tu)) !== '') { audit('Rolle: Aktion verweigert', 'App: Konto @' . $tu['username'] . ' sperren – ' . $w, 'security', $u); throw new WaError($w, 403); }   // Rangfolge
            site_db()->prepare('UPDATE users SET active = ?, session_version = session_version + 1 WHERE id = ?')->execute([$on ? 1 : 0, $id]);
            if (!$on) { try { require_once __DIR__ . '/ghostpush.php'; gpush_revoke_user((int)$id); } catch (Throwable $e) { /* der Abgleich holt es nach */ } }
            if (!$on) { try { require_once __DIR__ . '/vrchat.php'; vrc_nexus_revoke_gn($id); } catch (Throwable $e) { /* ohne VRChat-Modul */ } try { require_once __DIR__ . '/watchpet.php'; wp_revoke_user($id); } catch (Throwable $e) { /* Furry Hub nie benutzt */ } }   // über GhostID verbundene Nexus-Geräte widerrufen
            audit($on ? 'Benutzer entsperrt (App)' : 'Benutzer gesperrt (App)', '#' . $id, 'security', $u);
            return ['ok' => true];
        }
        case 'GET admin/audit': {
            $admin('audit.view');
            $n = max(1, min(200, (int)$q('limit', 50)));
            return ['items' => site_db()->query("SELECT ts, username, action, detail, level, ip FROM audit_log ORDER BY id DESC LIMIT $n")->fetchAll(PDO::FETCH_ASSOC)];
        }
        case 'GET admin/d2':
        case 'POST admin/d2': {
            $u = $admin();
            require_once __DIR__ . '/d2chat.php';
            $in = $method === 'POST' ? $body() : $_GET;
            $op = (string)($in['op'] ?? '');
            if (in_array($op, ['delete', 'block', 'announce'], true) && $method !== 'POST') throw new WaError('Nur POST.', 405);
            try { $r = d2c_admin(['id' => 'gn' . $u['id'], 'name' => user_label($u), 'code' => 0, 'clan' => '', 'clanName' => ''], $op, $in, true); }
            catch (D2cError $e) { throw new WaError($e->getMessage(), $e->status); }
            if (in_array($op, ['delete', 'block', 'announce'], true)) audit('D2-Chat-Admin (App): ' . $op, json_encode(array_intersect_key($in, array_flip(['id', 'blocked'])), JSON_UNESCAPED_UNICODE), 'security', $u);
            return $r;
        }
        case 'GET pages': {
            $u = $need('read');
            $GLOBALS['__wa_user'] = $u;
            $rows = site_db()->query('SELECT p.*, c.name AS cat FROM pages p LEFT JOIN page_categories c ON c.id = p.category_id WHERE p.hidden = 0 ORDER BY p.sort, p.title')->fetchAll(PDO::FETCH_ASSOC);
            $out = [];
            foreach ($rows as $p) if (page_visible_in_index($p, false) && wa_page_ok($p, $u)) $out[] = ['title' => $p['title'], 'icon' => $p['icon'], 'description' => $p['description'], 'category' => (string)$p['cat'], 'url' => page_href($p)];
            return ['items' => $out];
        }
        case 'GET calendar': {
            $u = $need('read');
            require_once __DIR__ . '/calendar.php';
            $days = max(1, min(90, (int)$q('days', 30)));
            $now = new DateTimeImmutable();
            // public=1: nur öffentliche Termine, auch wenn der Schlüssel mehr dürfte (z. B. Foren-Box, Fremdseiten); „private“ steht in jeder Zeile
            $priv = (string)$q('public', '') !== '1' && (wa_can($u, 'calendar.private') || wa_can($u, 'calendar.edit'));
            $items = cal_items($now, $now->modify('+' . $days . ' days'), $priv, ['events', 'countdowns']);
            return ['items' => array_map(fn($it) => ['title' => (string)($it['title'] ?? ''), 'start' => $it['start'] instanceof DateTimeInterface ? $it['start']->format(DATE_ATOM) : '', 'end' => isset($it['end']) && $it['end'] instanceof DateTimeInterface ? $it['end']->format(DATE_ATOM) : '',
                'all_day' => !empty($it['all_day']), 'kind' => (string)($it['layer'] ?? $it['kind'] ?? ''), 'location' => (string)($it['location'] ?? ''), 'private' => !empty($it['private'])], array_slice($items, 0, 200))];
        }
        // 9.6: Subreddit-Liste der Zentrale – nur jugendfreie, eingeschaltete Einträge (18+ gibt es hier nie)
        case 'GET reddit/subs': {
            require_once __DIR__ . '/nexuspulse.php';
            return ['subs' => array_map(fn($s) => ['key' => $s['key'], 'name' => $s['name']], np_subs(false))];
        }
        case 'GET reddit': {
            require_once __DIR__ . '/nexuspulse.php';
            $pub = np_subs(false);
            $e = (string)$q('sub') === '' ? ($pub[0] ?? null) : np_sub((string)$q('sub'));
            if (!$e || $e['adult']) throw new WaError('Unbekannter Subreddit.', 404);
            try { $items = np_feed($e['key'], 'new'); } catch (Throwable $ex) { throw new WaError('Reddit gerade nicht erreichbar.', 502); }
            $items = array_values(array_filter($items, fn($x) => empty($x['nsfw'])));
            return ['sub' => $e['key'], 'items' => array_map(fn($x) => array_intersect_key($x, array_flip(['id', 'title', 'url', 'author', 'ts', 'text', 'img'])), array_slice($items, 0, max(1, min(30, (int)$q('limit', 10)))))];
        }
        case 'GET bot/feed': {   // 8.1: offene Schnittstelle für Bots anderer Communities – ohne Schlüssel, ein Aufruf für alles
            require_once __DIR__ . '/changelog.php'; require_once __DIR__ . '/status.php'; require_once __DIR__ . '/nexuspulse.php';
            $rel = []; $inc = []; $news = [];
            try { $rel = cl_fetch(); } catch (Throwable $e) { /* Quelle fällt aus → Rest liefern */ }
            try { $inc = st_summary()['incidents'] ?? []; } catch (Throwable $e) { }
            try { $news = np_steam(); } catch (Throwable $e) { }
            $types = array_filter(explode(',', (string)$q('types', '')));
            $items = wa_bot_items($rel, $inc, $news, (int)$q('since', 0), $types, max(1, min(50, (int)$q('limit', 20))));
            return (string)$q('format') === 'discord' ? wa_bot_discord($items) : ['items' => $items, 'next_since' => $items ? max(array_column($items, 'time')) : (int)$q('since', 0)];
        }
        case 'GET community/feed':
        case 'POST community/post':
        case 'GET community/trends': {
            $u = $need('community');
            require_once __DIR__ . '/vrchat.php';
            require_once __DIR__ . '/nexusweb.php';
            $who = nxweb_who((int)$u['id']);
            $who['_nsfw'] = false;   // über die API nie NSFW
            if ($path === 'community/trends') return nc_trends($who, 'sfw');
            if ($method === 'GET') return ['items' => nc_feed($who, 'sfw', (int)$q('before', 0), (string)$q('author'), ['q' => (string)$q('q'), 'tag' => (string)$q('tag')])];
            $in = json_decode((string)file_get_contents('php://input', false, null, 0, 20000), true) ?: [];
            return nc_create($who, ['text' => (string)($in['text'] ?? ''), 'rating' => 'sfw', 'parent' => (int)($in['parent'] ?? 0), 'media' => []]);
        }
        /* ---------- Voice 2.0: Sprachräume (nur VRC-Nexus-App bzw. Authenticator-Dienst, siehe inc/modules/voice.php) ---------- */
        case 'POST voice/token':
        case 'GET voice/channels':
        case 'GET voice/sync':
        case 'POST voice/sync': {
            require_once __DIR__ . '/voice.php';
            return vo_api($method, $path, $key, (string)file_get_contents('php://input', false, null, 0, VO_SYNC_MAX_BODY + 1));   // ein Byte mehr: zu große Anfragen erkennen
        }
        /* ---------- GhostVoice Web: nur die Brücke server/voiceweb (signiert, siehe inc/modules/voiceweb.php) ---------- */
        case 'POST voice/web/redeem':
        case 'POST voice/web/check': {
            require_once __DIR__ . '/voiceweb.php';
            return vw_api($method, $path, (string)file_get_contents('php://input', false, null, 0, 100000));
        }
    }
    throw new WaError('Unbekannter Endpunkt: ' . $method . ' /' . $path, 404);
}
// ======================================================================= 🛑 Not-Aus über die Web-API (Xeneon-Edge-Widget)
/**
 * Scope „admin.panic“: darf NUR den Not-Aus EINschalten (Aufheben nie über die API). Er steht absichtlich NICHT in WA_SCOPES – so kann ihn
 * weder das Formular auf api.php noch OAuth/„Mit GhostID anmelden“ (inc/modules/oauth.php) noch irgendein anderer Weg vergeben. Einziger
 * Weg: wa_panic_grant() – nur die Besitzerin, in ihrer Web-Sitzung, mit Passwort + 2FA (sv_stepup), nur für persönliche Schlüssel (gnk_)
 * mit Scope „admin“ eines aktiven Kontos mit admin.access und 2FA. Bei jedem Aufruf wird das Konto-Recht admin.access neu geprüft
 * (dieselbe Hürde wie der Panik-Knopf der Admin-App, inc/modules/admindev.php).
 */
const WA_PANIC_SCOPE = 'admin.panic';
const WA_PANIC_RATE = 5;   // Not-Aus-Aufrufe je Schlüssel und Minute

/** Schutzschalter + letztes Backup – Werte aus mccs_safety()/mccs_backup() (eine Quelle für Konnektoren und Widget) */
function wa_safety(bool $panicScope): array {
    require_once __DIR__ . '/mcpconn_tools.php';
    $s = mccs_safety()['data'];
    $backup = ['time' => null, 'ok' => false];
    try {
        $b = mccs_backup()['data'];
        $t = (string)($b['latest']['time'] ?? ($b['latest_web']['time'] ?? ''));
        $backup = ['time' => $t !== '' ? $t : null, 'ok' => $t !== '' && ($b['level'] ?? 'bad') !== 'bad'];
    } catch (Throwable $e) { /* Backup-Daten fehlen → time null, ok false */ }
    return ['panic' => (bool)$s['panic'], 'maintenance' => (bool)$s['maintenance'], 'backup' => $backup, 'can_panic' => $panicScope];
}

/** Not-Aus EIN – exakt dieselbe Funktion wie Zentrale (discord.php nsfw_off) und Admin-App: botlink_nsfw_set(false, …) */
function wa_panic_on(array $u, int $keyId): array {
    require_once __DIR__ . '/botlink.php';
    $who = 'Schlüssel #' . $keyId . ' · Konto @' . (string)($u['username'] ?? '?') . ' · IP ' . client_ip();
    if (setting('discord_nsfw_off', '') === '1') {   // idempotent: nichts erneut auslösen
        audit('Web-API: Not-Aus war schon an', $who, 'info', $u);
        return ['ok' => true, 'panic' => true, 'already' => true, 'message' => 'Der Not-Aus war schon an.'];
    }
    $r = botlink_nsfw_set(false, $u);   // 18+ überall aus, GhostSocial API, GhostStrip-Chat-Sperre, Bot sofort benachrichtigen
    audit('Web-API: Not-Aus eingeschaltet', $who, 'security', $u);
    return ['ok' => true, 'panic' => true, 'already' => false, 'pushed' => !empty($r['pushed']), 'message' => 'Not-Aus: 18+ ist überall aus.'];
}

/** Dienst-/Bot-Konto (users.service_account, Migration 17 auf main)? Nutzt acc18_service_flag, wenn vorhanden; ohne Spalte gibt es kein Kennzeichen. Fehler → true (fail closed) */
function wa_service_account(array $u): bool {
    try {
        if (array_key_exists('service_account', $u)) return (int)$u['service_account'] === 1;
        if (function_exists('acc18_service_flag')) return acc18_service_flag((int)$u['id']);
        if (!in_array('service_account', db_columns(site_db(), 'users'), true)) return false;
        $st = site_db()->prepare('SELECT service_account FROM users WHERE id = ?'); $st->execute([(int)$u['id']]);
        $v = $st->fetchColumn(); $st->closeCursor();
        return $v === false || (int)$v === 1;
    } catch (Throwable $e) { return true; }
}
/** Warum dieses Konto keinen Not-Aus-Schlüssel haben/benutzen darf ('' = darf): gesperrt, abgelaufen, Dienst-/Bot-Konto, ohne 2FA */
function wa_panic_account_block(?array $u): string {
    if (!$u || empty($u['id'])) return 'Konto fehlt';
    $full = user_load((int)$u['id']);   // frisch aus der Datenbank (nicht aus einem zwischengespeicherten Array)
    if (!$full || (isset($full['active']) && !(int)$full['active'])) return 'Konto gesperrt';
    if (user_expired($full)) return 'Konto abgelaufen';
    if (wa_service_account($full)) return 'Dienst-/Bot-Konto';
    if (!user_has_2fa($full)) return 'Konto ohne Zwei-Faktor-Anmeldung';
    return '';
}

function wa_key_row(int $id): ?array {
    wa_schema();
    $st = site_db()->prepare('SELECT * FROM api_keys WHERE id = ?');
    $st->execute([$id]);
    $k = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $k ?: null;
}
function wa_key_scopes(array $k): array { return array_values(array_filter(explode(',', (string)$k['scopes']))); }

/** echte Web-Sitzung der Besitzerin (nicht „Ansicht als Rolle“, nicht über Bot/API/MCP/Admin-App – die haben keine Sitzung dieses Kontos) */
function wa_is_owner_session(?array $me): bool {
    if (!$me || empty($me['id']) || !empty($me['preview']) || (isset($me['active']) && !(int)$me['active'])) return false;
    if (session_status() !== PHP_SESSION_ACTIVE) return false;
    $cu = function_exists('current_user') ? current_user() : null;
    if (!$cu || (int)$cu['id'] !== (int)$me['id'] || !empty($cu['preview'])) return false;
    return roles_is_owner($me);
}

/** Schlüssel, die ein Not-Aus-Recht bekommen KÖNNTEN (für die Auswahl der Besitzerin) */
function wa_panic_candidates(): array {
    wa_schema();
    $rows = site_db()->query("SELECT k.id, k.name, k.prefix, k.scopes, k.user_id, u.username FROM api_keys k JOIN users u ON u.id = k.user_id WHERE u.active = 1 ORDER BY k.id DESC")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $k) {
        $sc = wa_key_scopes($k);
        if (strpos((string)$k['prefix'], 'gnk_') !== 0 || !in_array('admin', $sc, true) || in_array(WA_PANIC_SCOPE, $sc, true)) continue;
        if (wa_panic_account_block(['id' => (int)$k['user_id']]) !== '') continue;   // keine Dienst-/Bot-Konten, keine abgelaufenen, nur mit 2FA
        $out[] = $k;
    }
    return $out;
}
/** alle Schlüssel mit Not-Aus-Recht (markiert in der Zentrale) */
function wa_panic_keys(): array {
    wa_schema();
    $rows = site_db()->query("SELECT k.id, k.name, k.prefix, k.scopes, k.user_id, k.created, k.last_used, k.uses, u.username FROM api_keys k LEFT JOIN users u ON u.id = k.user_id ORDER BY k.id DESC")->fetchAll(PDO::FETCH_ASSOC);
    return array_values(array_filter($rows, fn($k) => in_array(WA_PANIC_SCOPE, wa_key_scopes($k), true)));
}

/**
 * 🛑 Not-Aus-Recht an einen Schlüssel geben – NUR die Besitzerin, mit Passwort + 2FA (sv_stepup, wie andere Besitzerin-Aktionen).
 * $in: password, code, wa_ok (Passkey). Verweigerungen landen als „security“ im Audit-Log.
 */
function wa_panic_grant(?array $me, int $keyId, array $in): string {
    $deny = function (string $why) use ($me, $keyId) {
        audit('Web-API: Not-Aus-Recht vergeben abgelehnt', 'Schlüssel #' . $keyId . ' – ' . $why, 'security', $me);
        throw new InvalidArgumentException('Das Not-Aus-Recht für API-Schlüssel vergibt nur die Besitzerin (' . $why . ').');
    };
    if (!wa_is_owner_session($me)) $deny(!$me ? 'nicht angemeldet' : (!empty($me['preview']) ? 'während „Ansicht als Rolle“' : 'nicht die Besitzerin'));
    $k = wa_key_row($keyId);
    if (!$k) throw new InvalidArgumentException('Schlüssel nicht gefunden.');
    $sc = wa_key_scopes($k);
    if (in_array(WA_PANIC_SCOPE, $sc, true)) return 'Dieser Schlüssel hat das Not-Aus-Recht schon.';
    if (strpos((string)$k['prefix'], 'gnk_') !== 0) throw new InvalidArgumentException('Nur persönliche API-Schlüssel (gnk_…) – keine Anmelde-Token anderer Apps.');
    if (!in_array('admin', $sc, true)) throw new InvalidArgumentException('Der Schlüssel braucht zuerst das Recht „Admin“.');
    $tu = user_load((int)$k['user_id']);
    if (!$tu || (isset($tu['active']) && !(int)$tu['active']) || user_expired($tu)) throw new InvalidArgumentException('Das Konto des Schlüssels ist gesperrt, abgelaufen oder fehlt.');
    if (wa_service_account($tu)) {
        audit('Web-API: Not-Aus-Recht vergeben abgelehnt', 'Schlüssel #' . $keyId . ' – Dienst-/Bot-Konto', 'security', $me);
        throw new InvalidArgumentException('Dienst-/Bot-Konten bekommen nie das Not-Aus-Recht.');
    }
    if (!in_array('admin.access', wa_permissions($tu), true)) throw new InvalidArgumentException('Das Konto des Schlüssels hat kein Admin-Recht (admin.access).');
    if (!user_has_2fa($tu)) throw new InvalidArgumentException('Das Konto des Schlüssels braucht eine Zwei-Faktor-Anmeldung.');
    if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/../admin/server_tab.php';
    if (!sv_stepup_ok($me)) throw new InvalidArgumentException(twofa_admin_reason($me));   // 🔐 2026-12-19: 2FA-Anmeldung statt erneuter Abfrage
    $sc[] = WA_PANIC_SCOPE;
    site_db()->prepare('UPDATE api_keys SET scopes = ? WHERE id = ?')->execute([implode(',', array_values(array_unique($sc))), $keyId]);
    audit('Web-API: Not-Aus-Recht vergeben', 'Schlüssel #' . $keyId . ' („' . mb_substr((string)$k['name'], 0, 40) . '“) von @' . $tu['username'], 'security', $me);
    return 'Not-Aus-Recht vergeben – der Schlüssel darf den Not-Aus jetzt einschalten (nie aufheben).';
}

/** Not-Aus-Recht entziehen ($delete = ganzen Schlüssel widerrufen) – Besitzerin oder die Person, der der Schlüssel gehört */
function wa_panic_drop(?array $me, int $keyId, bool $delete): string {
    if (!$me || empty($me['id']) || !empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    $k = wa_key_row($keyId);
    if (!$k || !in_array(WA_PANIC_SCOPE, wa_key_scopes($k), true)) throw new InvalidArgumentException('Kein Schlüssel mit Not-Aus-Recht gefunden.');
    if ((int)$k['user_id'] !== (int)$me['id'] && !wa_is_owner_session($me)) {
        audit('Web-API: Not-Aus-Schlüssel widerrufen abgelehnt', 'Schlüssel #' . $keyId, 'security', $me);
        throw new InvalidArgumentException('Fremde Schlüssel widerruft nur die Besitzerin.');
    }
    if ($delete) site_db()->prepare('DELETE FROM api_keys WHERE id = ?')->execute([$keyId]);
    else site_db()->prepare('UPDATE api_keys SET scopes = ? WHERE id = ?')->execute([implode(',', array_values(array_diff(wa_key_scopes($k), [WA_PANIC_SCOPE]))) ?: 'read', $keyId]);
    audit($delete ? 'Web-API: Not-Aus-Schlüssel widerrufen' : 'Web-API: Not-Aus-Recht entzogen', 'Schlüssel #' . $keyId, 'security', $me);
    return $delete ? 'Schlüssel widerrufen.' : 'Not-Aus-Recht entzogen.';
}

/** Recht/Seite für den Schlüssel-Besitzer prüfen (nicht für die Sitzung des Aufrufers) */
function wa_can(array $u, string $perm): bool {
    $rows = roles_user_reconcile((int)$u['id'], (int)$u['role_id']);   // alle Rollen des Kontos
    [$perms, $sys] = roles_perms_of($rows, $u);   // 👑 RootAdmin: alle Rechte
    return in_array($perm, $perms, true) || ($sys && !in_array($perm, roles_owner_add_perms(), true));   // 🔞 Darkroom/💬 chat.create nie allein durch eine Systemrolle
}
function wa_page_ok(array $p, array $u): bool {
    if (in_array($p['access'], ['public', 'users', 'members'], true)) return true;
    if (wa_can($u, '__system__')) return true;   // Systemrolle hat alles
    $allowed = array_filter(explode(',', (string)$p['allowed_roles']));
    foreach (roles_user_rows((int)$u['id']) as $r) if (in_array((string)$r['id'], $allowed, true)) return true;   // irgendeine Rolle
    return in_array((string)$u['role_id'], $allowed, true);
}

/**
 * 8.1: API v2 – gleiche Endpunkte wie v1, aber einheitliche Hülle und Seiten:
 *   Liste:   {"data": [...], "page": {"limit": 25, "cursor": "…", "next": "…"|null, "total": 123}, "meta": {"version": 2}}
 *   Objekt:  {"data": {...}, "meta": {"version": 2}}
 *   Fehler:  {"error": {"status": 403, "message": "…"}, "meta": {"version": 2}}
 * Seiten: ?limit=1–100 (Standard 25) & ?cursor=<next aus der vorigen Antwort>. Der Cursor ist undurchsichtig (Base64), nicht selbst bauen.
 */
function wa_v2_cursor(int $off): string { return rtrim(strtr(base64_encode('o:' . $off), '+/', '-_'), '='); }
function wa_v2_offset(string $cursor): int {
    if ($cursor === '') return 0;
    $raw = base64_decode(strtr($cursor, '-_', '+/') . str_repeat('=', (4 - strlen($cursor) % 4) % 4), true);
    if ($raw === false || !preg_match('/^o:(\d{1,7})$/', $raw, $m)) throw new WaError('Ungültiger Cursor.', 400);
    return (int)$m[1];
}
function wa_v2(array $res, int $limit, string $cursor): array {
    $meta = ['version' => 2];
    if (isset($res['items']) && is_array($res['items']) && ($res['items'] === [] || array_keys($res['items']) === range(0, count($res['items']) - 1))) {
        $limit = max(1, min(100, $limit ?: 25));
        $off = wa_v2_offset($cursor);
        $all = $res['items']; $total = count($all);
        $page = array_slice($all, $off, $limit);
        $rest = $res; unset($rest['items']);
        if ($rest) $meta['extra'] = $rest;
        return ['data' => $page, 'page' => ['limit' => $limit, 'cursor' => $cursor !== '' ? $cursor : null, 'next' => $off + $limit < $total ? wa_v2_cursor($off + $limit) : null, 'total' => $total], 'meta' => $meta];
    }
    if (isset($res['version']) && ($res['service'] ?? '') === 'ghostnode-web-api') $res['version'] = 2;
    return ['data' => $res, 'meta' => $meta];
}
function wa_v2_error(string $msg, int $status): array { return ['error' => ['status' => $status, 'message' => $msg], 'meta' => ['version' => 2]]; }

/** 8.1 Bot-Feed: Versionen, Störungen und VRChat-News in einer einheitlichen Form, neueste zuerst. $since = nur Neueres (Unix-Zeit). */
function wa_bot_items(array $releases, array $incidents, array $news, int $since = 0, array $types = [], int $limit = 20): array {
    $base = function_exists('mk_base_url') ? mk_base_url() : '';
    $out = [];
    foreach ($releases as $r) {
        if (!empty($r['pre'])) continue;
        $t = strtotime((string)($r['date'] ?? '')) ?: 0;
        $out[] = ['type' => 'release', 'id' => 'release:' . $r['v'], 'time' => $t, 'title' => 'VRC Nexus ' . $r['v'], 'text' => 'Neue Version von VRC Nexus.', 'url' => (string)($r['url'] ?? '')];
    }
    foreach ($incidents as $i) {
        $out[] = ['type' => 'incident', 'id' => 'incident:' . $i['id'] . ':' . (int)$i['start'], 'time' => (int)$i['start'], 'title' => 'Störung: ' . $i['name'], 'text' => (string)($i['msg'] ?? ''), 'url' => $base . '/status.php'];
        if (!empty($i['end'])) $out[] = ['type' => 'resolved', 'id' => 'resolved:' . $i['id'] . ':' . (int)$i['start'], 'time' => (int)$i['end'], 'title' => 'Wieder in Ordnung: ' . $i['name'], 'text' => '', 'url' => $base . '/status.php'];
    }
    foreach ($news as $n) $out[] = ['type' => 'news', 'id' => (string)$n['id'], 'time' => (int)($n['ts'] ?? 0), 'title' => (string)$n['title'], 'text' => (string)($n['text'] ?? ''), 'url' => (string)($n['url'] ?? ''), 'kind' => (string)($n['kind'] ?? '')];
    $out = array_values(array_filter($out, fn($x) => $x['time'] > $since && (!$types || in_array($x['type'], $types, true))));
    usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
    return array_slice($out, 0, $limit);
}
/** Dieselben Einträge als fertige Discord-Webhook-Nachricht (höchstens 10 Embeds) – Bots müssen nur weiterreichen. */
function wa_bot_discord(array $items): array {
    $col = ['release' => 0x38d5e6, 'incident' => 0xff5d73, 'resolved' => 0x4ade80, 'news' => 0xf3c262];
    return ['username' => 'GhostNode', 'embeds' => array_map(fn($x) => array_filter(['title' => mb_substr($x['title'], 0, 250), 'description' => mb_substr($x['text'], 0, 400),
        'url' => preg_match('#^https?://#', $x['url']) ? $x['url'] : null, 'color' => $col[$x['type']] ?? 0x888888, 'timestamp' => $x['time'] ? gmdate('c', $x['time']) : null], fn($v) => $v !== null && $v !== ''), array_slice(array_reverse($items), -10))];
}
