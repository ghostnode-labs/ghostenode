<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 💬 GhostChat in der Zentrale (admin.php?tab=ghostchat) – Synapse-Verwaltung serverseitig, ohne fremde Oberfläche. Eigene Umsetzung nach
 * Synapse docs/admin_api und Matrix Client-Server API (gelesen, nichts übernommen). Die zusätzlichen Routen (LOCAL) sind ausschließlich intern,
 * niemals Teil des Browser-Proxys (chatadmin.php MXA_ROUTES bleibt unverändert).
 *
 * Zugang (Regel „A“, gleiche Bedingung wie das Tor und der Abgleich): RootAdmin bzw. Besitzerin (mxa_is_rootadmin), käme selbst durchs
 * 🔞-Tor + 2FA (mxa_synapse_reason), Anmeldung mit zweitem Faktor (nie no2fa), nie während „Ansicht als Rolle“, Not-Aus sperrt
 * (mxa_deny_reason). Ansehen: gc_read_reason() === ''. Ändern: zusätzlich frische Bestätigung (sv_stepup, 5 min) → mxa_issue_reason() === ''.
 *
 * Synapse-Zugang: persönliches, kurzlebiges Token des EIGENEN Matrix-Kontos aus <matrix-admin.env>.<GhostID>.token. Nur das Root-Script
 * schreibt es (mx_adm_tokens im Abgleich alle 5 min: nur für Synapse-Admins aus dem Abgleich, ≤ 1 h gültig, entzogen = abgemeldet + Datei
 * weg); die Webseite liest es nur, gibt es nie aus (kein HTML, Log, Audit, DB) und prüft es bei jedem Aufbau (whoami, OIDC-Kennung =
 * GhostID, Synapse-Admin). Das Token von gnsystem verlässt den Server nie. 🔞-Räume: nie angezeigt, nie Ziel – auch nicht für die Besitzerin.
 */
require_once __DIR__ . '/chatadmin.php';
require_once __DIR__ . '/matrix.php';

/** Darf $u den Reiter ansehen? '' = ja, sonst Grund (mxa_reason_text). Wie mxa_issue_reason, nur ohne frische Bestätigung. */
function gc_read_reason(?array $u): string {
    $r = mxa_issue_reason($u);
    if ($r === 'stepup') {
        try { return current_session_id() === '' ? 'login' : ''; } catch (Throwable $e) { return 'fehler'; }
    }
    return $r;
}

final class GhostChatAdmin {
    private const LOCAL = [
        ['PUT', '_synapse/admin/v1/rooms/{room}/block', 'room'],
        ['POST', '_synapse/admin/v1/rooms/{room}/make_room_admin', 'room'],
        ['GET', '_matrix/client/v1/rooms/{room}/hierarchy', 'room'],
        ['POST', '_matrix/client/v3/createRoom', 'create'],
        ['GET', '_synapse/admin/v1/media/{server}/{media}', 'media'],
    ];
    private const API = '/_synapse/admin/';
    private array $checked = [];
    private ?array $excluded;
    private string $actor;
    private string $token;
    private array $c;

    public function __construct(private array $me) {
        if (gc_read_reason($me) !== '' || !($c = mxa_conf(true))) throw new RuntimeException();
        $this->c = $c;
        // Persönlicher Zugang (Root-Script, mx_adm_tokens): root gehört, nur root schreibt, Gruppe darf lesen, Andere nichts.
        $file = mxa_conf_file() . '.' . (int)$me['id'] . '.token';
        clearstatcache(true, $file);
        if ((int)$me['id'] < 1 || !is_file($file) || is_link($file) || @fileowner($file) !== @fileowner(mxa_conf_file())
            || !($mode = @fileperms($file)) || ($mode & 0037) || @filesize($file) > 513) throw new RuntimeException();
        $this->token = trim((string)@file_get_contents($file, false, null, 0, 514));
        if (!preg_match('~^[A-Za-z0-9._\~+/=-]{8,512}$~D', $this->token)) throw new RuntimeException();
        $this->actor = mxa_token_owner($c, $this->token, (int)$me['id']);
        if (!$this->actor || !str_ends_with($this->actor, ':' . $c['sn']) || empty($this->account($this->actor)['admin'])) throw new RuntimeException();
        $this->excluded = mxa_excluded($c);
    }

    private function visible(string $id): bool {
        if (!isset($this->checked[$id])) {
            $this->checked[$id] = $this->excluded !== null && mx_bridge_allowed($id)
                && mxa_room_adult($this->c, $id, $this->excluded, $this->token, true) === false;
        }
        return $this->checked[$id];
    }

    private function call(string $method, string $path, array $query = [], ?array $body = null): array {
        $parts = array_map('rawurldecode', explode('/', substr($path, 1)));
        foreach ($parts as $part) {
            if ($part === '' || in_array($part, ['.', '..'], true) || preg_match('~[\x00-\x20\x7f/\\\\?#]~', $part)) throw new RuntimeException();
        }
        $route = mxa_route($method, $parts) ?? mxa_route($method, $parts, self::LOCAL);
        if (!$route) throw new RuntimeException();
        [, $params] = $route;
        if (isset($params['room']) && !$this->visible($params['room'])) throw new RuntimeException();
        $url = $path . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
        $payload = $body === null ? null : json_encode((object)$body, JSON_THROW_ON_ERROR);
        [$status, $raw] = mxa_http($this->c, $method, $url, $this->token, $payload);
        mxa_audit($this->me, $method, $path, '', $status ?: 502, []);
        if ($status < 200 || $status >= 300) throw new RuntimeException();
        return $raw === '' ? [] : json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    }

    private function read(string $path, array $query = []): array {
        return $this->call('GET', self::API . $path, $query);
    }

    private function account(string $id, bool $write = false): array {
        $row = $this->read('v2/users/' . rawurlencode($id));
        if (($row['name'] ?? null) !== $id || !isset($row['admin'])) throw new RuntimeException();
        if ($write && ($id === $this->c['bot'] || mxa_target_guard($this->c, $this->me, $row, $id, $this->actor) !== '')) {
            throw new RuntimeException();
        }
        return $row;
    }

    public function health(): array {
        $version = $this->read('v1/server_version');
        $users = $this->read('v2/users', ['limit'=>1, 'locked'=>'true', 'deactivated'=>'true']);
        $media = $this->read('v1/statistics/users/media', ['limit'=>1]);
        if (!isset($version['server_version'], $users['total'], $media['total'])) throw new RuntimeException();
        return ['version'=>$version['server_version'], 'filter'=>$this->excluded !== null,
            'users'=>$users['total'], 'uploaders'=>$media['total'], 'actor'=>$this->actor];
    }

    public function listing(string $area, string $from, string $q, string $id): array {
        $query = ['limit'=>20, 'from'=>max(0, (int)$from)];
        if ($area === 'users') $query += ['locked'=>'true', 'deactivated'=>'true'];
        if ($q !== '' && in_array($area, ['users','rooms'], true)) $query[$area === 'users' ? 'name' : 'search_term'] = mb_substr($q, 0, 100);
        [$path, $key] = match ($area) {
            'users'=>['v2/users','users'], 'rooms'=>['v1/rooms','rooms'],
            'reports'=>['v1/event_reports','event_reports'], 'media'=>['v1/statistics/users/media','users'],
            'uploads'=>['v1/users/' . rawurlencode($id) . '/media','media'],
            'servers'=>['v1/federation/destinations','destinations'],
        };
        $result = $this->read($path, $query);
        $rows = $result[$key] ?? null;
        if (!is_array($rows)) throw new RuntimeException();
        if (in_array($area, ['rooms','reports'], true)) {
            if ($this->excluded === null) throw new RuntimeException();
            $rows = array_filter($rows, fn($r) => $this->visible($r['room_id'] ?? ''));
        }
        return [$rows, $result['next_token'] ?? $result['next_batch'] ?? null];
    }

    public function profile(string $id, int $page = 0): array {
        $row = $this->account($id);
        $uid = mxa_target_sub($this->c, $row);
        $user = $uid ? user_load($uid) : null;
        $key = rawurlencode($id);
        $devices = $this->read("v2/users/$key/devices");
        $rooms = $this->read("v1/users/$key/joined_rooms");
        $history = $this->read("v1/whois/$key");
        $sessions = [];
        foreach ($history['devices'] ?? [] as $device) {
            foreach ($device['sessions'] ?? [] as $session) {
                $last = array_column($session['connections'] ?? [], 'last_seen');
                if ($last) $sessions[] = (int)max($last);
            }
        }
        if (!is_array($rooms['joined_rooms'] ?? null) || !is_array($devices['devices'] ?? null)) throw new RuntimeException();
        $slice = array_slice($rooms['joined_rooms'], $page, 20);
        return ['sessions'=>$sessions, 'more'=>count($rooms['joined_rooms']) > $page + 20,
            'uid'=>$uid, 'roles'=>$user ? array_column($user['roles'], 'name') : [],
            'devices'=>$devices['devices'], 'rooms'=>array_filter($slice, fn($r) => $this->visible($r)),
            'locked'=>!empty($row['locked']), 'inactive'=>!empty($row['deactivated']),
            'editable'=>$id !== $this->c['bot'] && mxa_target_guard($this->c, $this->me, $row, $id, $this->actor) === ''];
    }

    public function report(string $id): array {
        $r = $this->read('v1/event_reports/' . rawurlencode($id));
        if ((string)($r['id'] ?? '') !== $id || !$this->visible($r['room_id'] ?? '')) throw new RuntimeException();
        return ['room'=>$r['room_id'], 'by'=>$r['user_id'] ?? '', 'reason'=>$r['reason'] ?? '',
            'body'=>$r['event_json']['content']['body'] ?? ''];
    }

    public function room(string $id): array {
        $path = 'v1/rooms/' . rawurlencode($id);
        $room = $this->read($path);
        if (($room['room_id'] ?? '') !== $id) throw new RuntimeException();
        return [$room, $this->read("$path/members")['members']];
    }

    // Eine Ebene pro Aufruf. Nur geprüfte Knoten, nie rohes children_state ausgeben.
    public function children(string $id, string $from): array {
        $q = ['limit'=>20, 'max_depth'=>1];
        if ($from !== '') $q['from'] = substr($from, 0, 512);
        $result = $this->call('GET', '/_matrix/client/v1/rooms/' . rawurlencode($id) . '/hierarchy', $q);
        $rows = [];
        if (!is_array($result['rooms'] ?? null)) throw new RuntimeException();
        foreach ($result['rooms'] as $r) {
            $child = $r['room_id'] ?? '';
            if ($child !== $id && $this->visible($child)) $rows[$child] = $r['name'] ?? $child;
        }
        return [$rows, $result['next_batch'] ?? null];
    }

    public function change(string $op, string $id, string $value): void {
        if (mxa_issue_reason($this->me) !== '') throw new RuntimeException();
        // Entscheidungen einer früheren Ansicht niemals für eine Änderung übernehmen.
        $this->checked = [];
        $this->excluded = mxa_excluded($this->c);
        $key = rawurlencode($id);
        $api = self::API;
        $body = [];
        $method = 'POST';
        switch ($op) {
            case 'lock': case 'unlock': case 'disable': case 'device': case 'notice':
                $cur = $this->account($id, true);
                if ($op === 'unlock' && mxa_unlock_reason($this->c, $cur) !== '') throw new RuntimeException();
                if ($op === 'device') {
                    $method = 'DELETE';
                    $path = $api . "v2/users/$key/devices/" . rawurlencode($value);
                } elseif ($op === 'notice') {
                    if (trim($value) === '' || mb_strlen($value) > 2000) throw new RuntimeException();
                    $path = $api . 'v1/send_server_notice';
                    $body = ['user_id'=>$id,'content'=>['msgtype'=>'m.text','body'=>$value]];
                } elseif ($op === 'disable') {
                    $path = $api . "v1/deactivate/$key";
                    $body = ['erase'=>false];
                } else {
                    $method = 'PUT';
                    $path = $api . "v2/users/$key";
                    $body = ['locked'=>$op === 'lock'];
                }
                break;
            case 'create': case 'space':
                if (trim($value) === '' || mb_strlen($value) > 100 || preg_match('/🔞|18\s*\+|nsfw|ghoststrip/iu', $value)) throw new RuntimeException();
                $path = '/_matrix/client/v3/createRoom';
                $body = ['name'=>trim($value), 'preset'=>'private_chat', 'visibility'=>'private'];
                if ($op === 'space') $body['creation_content'] = ['type'=>'m.space'];
                break;
            case 'promote':
                $path = $api . "v1/rooms/$key/make_room_admin";
                $body = ['user_id'=>$this->actor];
                break;
            case 'block':
                $method = 'PUT';
                $path = $api . "v1/rooms/$key/block";
                $body = ['block'=>true];
                break;
            case 'delete':
                $method = 'DELETE';
                $path = $api . "v2/rooms/$key";
                $body = ['block'=>true, 'purge'=>true];
                break;
            case 'publish':
                $method = 'PUT';
                $path = "/_matrix/client/v3/directory/list/room/$key";
                $body = ['visibility'=>'public'];
                break;
            case 'resolve':
                $this->report($id);
                $method = 'DELETE';
                $path = $api . "v1/event_reports/$key";
                break;
            case 'quarantine': case 'remove':
                $media = $this->c['sn'] . '/' . rawurlencode($value);
                $info = $this->read("v1/media/$media")['media_info'] ?? [];
                if (($info['user_id'] ?? '') !== $id || ($info['media_id'] ?? '') !== $value) throw new RuntimeException();
                $this->account($id, true);
                $method = $op === 'remove' ? 'DELETE' : 'POST';
                $path = $api . ($op === 'remove' ? 'v1/media/' : 'v1/media/quarantine/') . $media;
                break;
            case 'reset':
                $path = $api . "v1/federation/destinations/$key/reset_connection";
                break;
            default: throw new RuntimeException();
        }
        if (mxa_issue_reason($this->me) !== '') throw new RuntimeException();
        $this->call($method, $path, [], $body);
    }
}
