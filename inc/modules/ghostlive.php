<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔴 GhostLive (live.php): Sendefenster, Rechte, Not-Stopp, Melden. Ein Kanal, Zuschauen ohne Konto, nur jugendfrei, keine Aufzeichnung.
 * Eigene Umsetzung; gelesen, nichts übernommen: owncast.online/docs und der Quelltext von Owncast 0.3.0 (webserver/router: /api/status,
 * /api/admin/config/streamkeys, /api/admin/disconnect). Owncast läuft als eigener Dienst (server/module/83-live.sh), nur auf 127.0.0.1.
 *
 * Zwei Seiten, eine Entscheidung: Die Webseite legt nur einen WUNSCH ab („auf“/„zu“ in <Laufordner>/web/soll). Der root-Wächter (alle 30 s)
 * prüft ihn selbst noch einmal über tools/ghostlive.php, öffnet bzw. schließt das Fenster und schreibt den Stand (offen, web-id,
 * web-ergebnis). Während ein Fenster offen ist, fragt der Wächter bei jedem Lauf nach, ob es noch erlaubt ist – Sperre, Löschung, „alle
 * Sitzungen beenden“, Rechteentzug, Wartung, Lockdown und Not-Stopp schließen es so in höchstens einer Minute.
 *
 * Stream-Schlüssel: entsteht erst, wenn das Fenster offen ist, wird genau in dieser Antwort angezeigt und nirgends gespeichert (nicht in der
 * Datenbank, der Sitzung oder einem Protokoll). Ein neuer Schlüssel ersetzt den alten.
 * Test-Haken: GN_LIVE_ENV, GN_LIVE_AUS, GN_LIVE_RUN, GN_LIVE_BIN (Pfade), $GLOBALS['__glive_http'] (Owncast-Attrappe), $GLOBALS['__glive_now'].
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/roles.php';

const GLIVE_ENV_FILE = '/etc/ghostnode/ghostlive.env';
const GLIVE_AUS_FILE = '/etc/ghostnode/ghostlive.aus';
const GLIVE_RUN_DIR = '/run/ghostnode-ghostlive';
const GLIVE_BIN_FILE = '/opt/ghostnode/ghostlive/owncast';
const GLIVE_RTMPS_PORT = 1936;
/** wählbare Dauer eines Fensters in Stunden (der Server begrenzt zusätzlich auf 6) */
const GLIVE_HOURS = [1, 2, 3, 4, 6];
/** so lange darf der Server brauchen, bis er ein Fenster öffnet (Wächter alle 30 s + Neustart) */
const GLIVE_WAIT_MAX = 150;
const GLIVE_TITLE_MAX = 80;
const GLIVE_STATE_KEY = 'ghostlive_fenster';
const GLIVE_STOP_KEY = 'ghostlive_stopp';
const GLIVE_TZ = 'Europe/Berlin';

class GliveError extends RuntimeException {}

function glive_now(): int { return (int)($GLOBALS['__glive_now'] ?? time()); }
function glive_path(string $env, string $default): string { $v = getenv($env); return is_string($v) && $v !== '' ? $v : $default; }
function glive_run_dir(): string { return glive_path('GN_LIVE_RUN', GLIVE_RUN_DIR); }

/** ['url' => https://live.<domain>, 'host' => live.<domain>, 'local' => http://127.0.0.1:Port, 'pw' => Verwaltungs-Passwort] oder null */
function glive_conf(): ?array {
    $f = glive_path('GN_LIVE_ENV', GLIVE_ENV_FILE);
    if (!@is_file($f) || !@is_readable($f)) return null;
    $c = [];
    foreach (preg_split('/\R/', (string)@file_get_contents($f)) as $line)   // Format NAME='wert' – gelesen, nie ausgeführt
        if (preg_match("/^(GLIVE_URL|GLIVE_LOCAL|GLIVE_ADMIN_PASSWORD)='([^']*)'$/", $line, $m)) $c[$m[1]] = $m[2];
    if (!preg_match('~^https://([a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+)$~D', $c['GLIVE_URL'] ?? '', $u)
        || !preg_match('~^http://127\.0\.0\.1:[0-9]{2,5}$~D', $c['GLIVE_LOCAL'] ?? '') || !preg_match('/^[\x21-\x7e]{8,200}$/D', $c['GLIVE_ADMIN_PASSWORD'] ?? '')) return null;
    return ['url' => $c['GLIVE_URL'], 'host' => $u[1], 'local' => $c['GLIVE_LOCAL'], 'pw' => $c['GLIVE_ADMIN_PASSWORD']];
}
/** Dienst eingerichtet? („remove“ lässt die Einstellungen stehen – darum zählt auch das Programm) */
function glive_installed(): bool { return glive_conf() !== null && @file_exists(glive_path('GN_LIVE_BIN', GLIVE_BIN_FILE)); }
/** per „ghostnode ghostlive stop“ auf dem Server ausgeschaltet */
function glive_server_off(): bool { return @file_exists(glive_path('GN_LIVE_AUS', GLIVE_AUS_FILE)); }

/** Adresse für Player und VRChat */
function glive_hls_url(): string { $c = glive_conf(); return $c ? $c['url'] . '/hls/stream.m3u8' : ''; }
function glive_thumb_url(): string { $c = glive_conf(); return $c ? $c['url'] . '/thumbnail.jpg' : ''; }
/** Server-Adresse für OBS */
function glive_obs_server(): string { $c = glive_conf(); return $c ? 'rtmps://' . $c['host'] . ':' . GLIVE_RTMPS_PORT . '/live' : ''; }

/** Anfrage an Owncast, nur 127.0.0.1 → [HTTP-Status (0 = nicht erreichbar), Antwort]; $auth = mit Verwaltungs-Zugang */
function glive_http(string $method, string $path, ?array $json = null, bool $auth = true): array {
    $c = glive_conf();
    if (!$c) return [0, ''];
    $headers = [];
    if ($auth) $headers[] = 'Authorization: Basic ' . base64_encode('admin:' . $c['pw']);
    $body = null;
    if ($json !== null) { $body = json_encode($json, JSON_UNESCAPED_SLASHES); $headers[] = 'Content-Type: application/json'; }
    if (isset($GLOBALS['__glive_http'])) return $GLOBALS['__glive_http']($method, $c['local'] . $path, $headers, (string)$body);
    $ch = curl_init($c['local'] . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 1,
        CURLOPT_TIMEOUT => 3, CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '']);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $res = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $res];
}
/** Wird gerade gesendet? (Fehler → nein) */
function glive_online(): bool {
    [$code, $res] = glive_http('GET', '/api/status', null, false);
    $j = $code === 200 ? json_decode($res, true) : null;
    return is_array($j) && !empty($j['online']);
}

// ---------------------------------------------------------------- Zustand

/** Rohwert aus der Datenbank (am Zwischenspeicher von setting() vorbei: Webseite und Server-Lauf sehen sich sofort) */
function glive_raw(string $key): string {
    $st = site_db()->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute([$key]); $v = $st->fetchColumn(); $st->closeCursor();
    return $v === false ? '' : (string)$v;
}
/** Fenster der Webseite oder null: ['id','uid','ver','titel','name','auf','bis','zu','grund'] */
function glive_state(?string $raw = null): ?array {
    $j = json_decode($raw ?? glive_raw(GLIVE_STATE_KEY), true);
    if (!is_array($j) || !preg_match('/^[0-9a-f]{16}$/D', (string)($j['id'] ?? ''))) return null;
    return ['id' => (string)$j['id'], 'uid' => (int)($j['uid'] ?? 0), 'ver' => (int)($j['ver'] ?? -1), 'titel' => (string)($j['titel'] ?? ''), 'name' => (string)($j['name'] ?? ''),
        'auf' => (int)($j['auf'] ?? 0), 'bis' => (int)($j['bis'] ?? 0), 'zu' => (int)($j['zu'] ?? 0), 'grund' => (string)($j['grund'] ?? '')];
}
/** Nur schreiben, wenn sich inzwischen nichts geändert hat (zwei gleichzeitige Anfragen: nur eine gewinnt) */
function glive_state_swap(string $old, array $new): bool {
    $db = site_db();
    $db->prepare('INSERT OR IGNORE INTO settings (key, value) VALUES (?, ?)')->execute([GLIVE_STATE_KEY, '']);
    $st = $db->prepare('UPDATE settings SET value = ? WHERE key = ? AND value = ?');
    $st->execute([json_encode($new, JSON_UNESCAPED_UNICODE), GLIVE_STATE_KEY, $old]);
    return $st->rowCount() === 1;
}
/** Datei des Servers im Laufordner (kurz, ohne Zeilenende); fehlt/unlesbar → '' */
function glive_mark(string $name): string {
    $f = glive_run_dir() . '/' . $name;
    clearstatcache(true, $f);
    return @is_file($f) && !@is_link($f) ? trim((string)@file_get_contents($f, false, null, 0, 80)) : '';
}
/** 'zu' | 'wartet' (Wunsch abgegeben) | 'offen' (vom Server bestätigt) */
function glive_phase(?array $s): string {
    if (!$s || $s['zu'] || glive_now() >= $s['bis']) return 'zu';
    $res = explode(' ', glive_mark('web-ergebnis'));
    $mine = ($res[0] ?? '') === $s['id'] ? (string)($res[1] ?? '') : '';
    if ($mine !== '' && $mine !== 'offen') return 'zu';   // abgelehnt, geschlossen, Fehler
    if (glive_mark('web-id') === $s['id'] && (int)glive_mark('offen') > glive_now()) return 'offen';
    if ($mine === 'offen') return 'zu';                   // war offen, der Server hat es inzwischen geschlossen
    return glive_now() - $s['auf'] > GLIVE_WAIT_MAX ? 'zu' : 'wartet';
}
/** Grund, warum der Server ein Fenster nicht (mehr) offen hat – für die Anzeige, ohne Einzelheiten */
function glive_end_text(array $s): string {
    $res = explode(' ', glive_mark('web-ergebnis'));
    if (($res[0] ?? '') === $s['id'] && ($res[1] ?? '') === 'abgelehnt') return 'Der Server hat das Fenster abgelehnt (Lockdown, Not-Stopp oder ein Fenster aus dem Terminal).';
    if (($res[0] ?? '') === $s['id'] && ($res[1] ?? '') === 'fehler') return 'Der Server-Dienst hat nicht geantwortet.';
    if (!$s['zu'] && glive_now() - $s['auf'] > GLIVE_WAIT_MAX && ($res[0] ?? '') !== $s['id']) return 'Der Server hat nicht geantwortet – läuft der Dienst?';
    return '';
}

function glive_web_stop(): bool { return glive_raw(GLIVE_STOP_KEY) !== ''; }

// ---------------------------------------------------------------- Rechte

/** Besitzerin oder RootAdmin (echtes Konto, nie „Ansicht als Rolle“) */
function glive_is_top(?array $u): bool {
    return $u !== null && !empty($u['id']) && empty($u['preview']) && ((int)$u['id'] === auth_owner_id() || roles_is_superuser($u));
}
function glive_has(?array $u, string $perm): bool { return $u !== null && !empty($u['id']) && in_array($perm, (array)($u['permissions'] ?? []), true); }
/** Not-Stopp: Besitzerin, RootAdmin oder Recht „live.moderate“ */
function glive_may_moderate(?array $u): bool { return $u !== null && !empty($u['id']) && empty($u['preview']) && (glive_has($u, 'live.moderate') || glive_is_top($u)); }

/** Sperren, die für dieses Konto JETZT gelten ('' = keine) – gemeinsam für die Webseite und den Server-Lauf */
function glive_block_why(array $u): string {
    require_once __DIR__ . '/bans.php';
    require_once __DIR__ . '/ghostvpn.php';
    require_once __DIR__ . '/../core/webauthn.php';
    if (empty($u['active']) || user_expired($u) || !empty($u['service_account'])) return 'Dieses Konto ist gesperrt.';
    if (ban_user_banned((int)$u['id'])) return 'Dieses Konto ist gesperrt.';
    if (!glive_has($u, 'live.stream')) return 'Dafür fehlt dir das Recht „GhostLive: senden“.';
    if (!user_has_2fa($u)) return 'Senden geht nur mit eingerichteter Zwei-Faktor-Anmeldung.';
    if (!glive_installed()) return 'GhostLive ist auf diesem Server noch nicht eingerichtet.';
    if (glive_server_off() || glive_web_stop()) return 'GhostLive ist per Not-Stopp aus.';
    if (vpn_lockdown_on()) return 'Der Server ist gesperrt (Lockdown) – gerade keine Sendungen.';
    if (setting('maintenance', '0') === '1' && maintenance_window_active() && !glive_is_top($u)) return 'Die Seite ist im Wartungsmodus.';
    return '';
}
/** Darf diese Anmeldung JETZT ein Fenster öffnen bzw. den Schlüssel holen? '' = ja */
function glive_stream_why(?array $u): string {
    if (!$u || empty($u['id'])) return 'Bitte anmelden.';
    if (!empty($u['preview'])) return 'In „Ansicht als Rolle“ wird nur angesehen.';
    if ($w = glive_block_why($u)) return $w;
    if (!twofa_session_2fa($u)) return 'Bitte mit Zwei-Faktor anmelden – diese Anmeldung ist ohne zweiten Faktor.';
    return '';
}
/**
 * Server-Lauf (tools/ghostlive.php pruefen <id>): Darf das Fenster $id offen sein bzw. werden? '' = ja, sonst der Grund.
 * Rechte frisch aus der Datenbank (auch Einzelrechte nur mit 2FA am Konto, RootAdmin nach der Server-Liste).
 */
function glive_allowed_why(string $id): string {
    $s = glive_state();
    if (!$s || $s['id'] !== $id) return 'Kein passendes Fenster.';
    if ($s['zu']) return 'Fenster beendet.';
    if (glive_now() >= $s['bis']) return 'Fenster abgelaufen.';
    $u = user_load($s['uid']);
    if (!$u) return 'Das Konto gibt es nicht mehr.';
    if ((int)$u['session_version'] !== $s['ver']) return 'Alle Sitzungen wurden beendet.';
    return glive_block_why($u);
}

// ---------------------------------------------------------------- Aktionen

/** Wunsch an den root-Wächter: „auf <id> <bis>“ oder „zu <id> 0“ */
function glive_request(string $what, string $id, int $bis): bool {
    $dir = glive_run_dir() . '/web';
    if (!@is_dir($dir)) return false;
    $tmp = $dir . '/.neu-' . bin2hex(random_bytes(6));
    if (@file_put_contents($tmp, $what . ' ' . $id . ' ' . $bis . "\n") === false) return false;
    if (!@rename($tmp, $dir . '/soll')) { @unlink($tmp); return false; }
    return true;
}
function glive_who(array $u): string { return '#' . (int)$u['id'] . ' ' . (string)($u['username'] ?? ''); }
function glive_title(string $t): string {
    $t = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_convert_encoding($t, 'UTF-8', 'UTF-8'));
    return mb_substr(trim($t), 0, GLIVE_TITLE_MAX);
}

/** Sendefenster wünschen */
function glive_open(array $u, int $hours, string $title): void {
    if ($w = glive_stream_why($u)) { audit('GhostLive: Sendefenster abgelehnt', $w, 'warn', $u); throw new GliveError($w); }
    if (!in_array($hours, GLIVE_HOURS, true)) throw new GliveError('Bitte eine Dauer wählen (höchstens 6 Stunden).');
    $raw = glive_raw(GLIVE_STATE_KEY);
    $cur = glive_state($raw);
    if (glive_phase($cur) !== 'zu') throw new GliveError($cur['uid'] === (int)$u['id'] ? 'Du hast schon ein Sendefenster.' : 'Gerade ist ein anderes Sendefenster offen – GhostLive hat nur einen Kanal.');
    $new = ['id' => bin2hex(random_bytes(8)), 'uid' => (int)$u['id'], 'ver' => (int)$u['session_version'], 'titel' => glive_title($title),
        'name' => (string)($u['display_name'] ?: $u['username']), 'auf' => glive_now(), 'bis' => glive_now() + $hours * 3600, 'zu' => 0, 'grund' => ''];
    if (!glive_state_swap($raw, $new)) throw new GliveError('Gerade hat jemand anderes ein Fenster geöffnet – bitte die Seite neu laden.');
    if (!glive_request('auf', $new['id'], $new['bis'])) {
        glive_mark_closed($new['id'], 'Server-Dienst nicht bereit');
        throw new GliveError('Der Server-Dienst ist nicht bereit. Er muss auf dem Server laufen (ghostnode ghostlive status).');
    }
    audit('GhostLive: Sendefenster angefordert', glive_who($u) . ' · ' . $hours . ' h', 'security', $u);
}

/** Neuen Stream-Schlüssel setzen und genau einmal zurückgeben (wird nirgends gespeichert) */
function glive_key(array $u): string {
    if ($w = glive_stream_why($u)) throw new GliveError($w);
    $s = glive_state();
    if (!$s || $s['uid'] !== (int)$u['id'] || glive_phase($s) !== 'offen') throw new GliveError('Du hast gerade kein offenes Sendefenster.');
    if ((int)$u['session_version'] !== $s['ver']) throw new GliveError('Dieses Fenster gilt nicht mehr – bitte neu öffnen.');
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $key = '';
    for ($i = 0; $i < 40; $i++) $key .= $abc[random_int(0, strlen($abc) - 1)];
    [$code] = glive_http('POST', '/api/admin/config/streamkeys', ['value' => [['key' => $key, 'comment' => 'gn']]]);
    if ($code !== 200) throw new GliveError('Der Schlüssel ließ sich nicht setzen – läuft der Dienst? Bitte gleich noch einmal versuchen.');
    audit('GhostLive: Stream-Schlüssel erzeugt', glive_who($u), 'security', $u);
    return $key;
}

/** Fenster in der Datenbank beenden (nur dieses) */
function glive_mark_closed(string $id, string $reason): bool {
    $raw = glive_raw(GLIVE_STATE_KEY);
    $s = glive_state($raw);
    if (!$s || $s['id'] !== $id || $s['zu']) return false;
    $s['zu'] = glive_now(); $s['grund'] = $reason;
    return glive_state_swap($raw, $s);
}
/** Sofort trennen, so gut es geht: unbekannter Schlüssel + Verbindung beenden (sicher schließt danach der Wächter per Neustart) */
function glive_cut(): void {
    glive_http('POST', '/api/admin/config/streamkeys', ['value' => [['key' => bin2hex(random_bytes(24)), 'comment' => 'gn']]]);
    glive_http('POST', '/api/admin/disconnect');
}
/** Fenster schließen: die sendende Person selbst oder die Moderation */
function glive_close(array $u): void {
    $s = glive_state();
    if (!$s || $s['zu']) throw new GliveError('Es ist kein Sendefenster offen.');
    $own = $s['uid'] === (int)$u['id'] && empty($u['preview']);
    if (!$own && !glive_may_moderate($u)) throw new GliveError('Dieses Fenster gehört jemand anderem.');
    glive_mark_closed($s['id'], $own ? 'beendet' : 'Moderation');
    glive_request('zu', $s['id'], 0);
    glive_cut();
    audit('GhostLive: Sendefenster geschlossen', glive_who($u) . ($own ? '' : ' · fremdes Fenster von #' . $s['uid']), 'security', $u);
}
/** Not-Stopp: Fenster zu, keine neuen, bis Besitzerin/RootAdmin freigibt */
function glive_stop(array $u): void {
    if (!glive_may_moderate($u)) throw new GliveError('Den Not-Stopp dürfen nur Besitzerin, RootAdmin und Moderation.');
    set_setting(GLIVE_STOP_KEY, glive_now() . ' ' . (int)$u['id']);
    $s = glive_state();
    if ($s && !$s['zu']) { glive_mark_closed($s['id'], 'Not-Stopp'); glive_request('zu', $s['id'], 0); }
    glive_cut();
    audit('GhostLive: Not-Stopp', glive_who($u) . ($s && !$s['zu'] ? ' · Fenster von #' . $s['uid'] : ''), 'security', $u);
}
function glive_release(array $u): void {
    if (!glive_is_top($u)) throw new GliveError('Den Not-Stopp heben nur Besitzerin und RootAdmin auf.');
    set_setting(GLIVE_STOP_KEY, '');
    audit('GhostLive: Not-Stopp aufgehoben', glive_who($u), 'security', $u);
}

/** Server-Lauf: 0 = darf offen sein, 3 = nein (Fenster dann auch in der Datenbank beendet) */
function glive_server_check(string $id): int {
    $why = glive_allowed_why($id);
    if ($why === '') return 0;
    if (glive_mark_closed($id, $why)) audit('GhostLive: Sendefenster vom Server geschlossen', $why, 'security');
    return 3;
}

/** Kontolöschung: ein eigenes Fenster schließen, Name und Titel entfernen */
function glive_delete_user(int $uid): void {
    $raw = glive_raw(GLIVE_STATE_KEY);
    $s = glive_state($raw);
    if (!$s || $s['uid'] !== $uid) return;
    if (!$s['zu']) { glive_request('zu', $s['id'], 0); glive_cut(); }
    glive_state_swap($raw, ['id' => $s['id'], 'uid' => 0, 'ver' => -1, 'titel' => '', 'name' => '', 'auf' => $s['auf'], 'bis' => $s['bis'], 'zu' => glive_now(), 'grund' => 'Konto gelöscht']);
}

// ---------------------------------------------------------------- Melden

/** Meldung (auch von Gästen, gedrosselt) in die Prüf-Warteschlange der Seite (automod, Bereich Webseite) + neutrale Warnung an die Leitung */
function glive_report(?array $u, string $reason, string $note, string $ip): string {
    require_once __DIR__ . '/automod.php';
    require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over
    if (!isset(AM_REPORT_REASONS[$reason])) throw new GliveError('Bitte einen Grund wählen.');
    if ($u && !empty($u['preview'])) throw new GliveError('In „Ansicht als Rolle“ wird nur angesehen.');
    if (nw_rate_over('live-rep|' . $ip, 3) || nw_rate_over('live-rep-all', 30)) throw new GliveError('Zu viele Meldungen in kurzer Zeit – bitte kurz warten.');
    $s = glive_state();
    if (!$s || glive_phase($s) !== 'offen') throw new GliveError('Gerade läuft keine Sendung.');
    $note = mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_convert_encoding($note, 'UTF-8', 'UTF-8'))), 0, 300);
    am_enqueue(0, 'live', $s['auf'], $s['uid'], ['action' => 'flag', 'reasons' => ['reports'], 'detail' => AM_REPORT_REASONS[$reason] . ($note !== '' ? ': ' . $note : '')],
        'Livestream vom ' . (new DateTimeImmutable('@' . $s['auf']))->setTimezone(new DateTimeZone(GLIVE_TZ))->format('d.m.Y H:i') . ($s['titel'] !== '' ? ' – ' . $s['titel'] : ''));
    try { require_once __DIR__ . '/ghostpush.php'; gpush_melden('live_meldung'); } catch (Throwable $e) { /* Meldung steht in der Warteschlange */ }
    return 'Danke – die Meldung ist bei der Moderation.';
}
