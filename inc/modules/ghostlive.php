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
 * Fester Schlüssel (nur echtes Konto der Besitzerin): Ihn erzeugt und speichert allein der root-Wächter. Die Webseite legt nur einen Wunsch ab,
 * zeigt den neuen Schlüssel genau einmal aus der Übergabe-Datei <Laufordner>/web/fest-neu und löscht sie.
 * Test-Haken: GN_LIVE_ENV, GN_LIVE_AUS, GN_LIVE_RUN, GN_LIVE_BIN (Pfade), $GLOBALS['__glive_http'] (Owncast-Attrappe), $GLOBALS['__glive_now'].
 */
require_once __DIR__ . '/../core/auth.php';
require_once __DIR__ . '/../core/roles.php';

const GLIVE_ENV_FILE = '/etc/ghostnode/ghostlive.env';
const GLIVE_AUS_FILE = '/etc/ghostnode/ghostlive.aus';
const GLIVE_RUN_DIR = '/run/ghostnode-ghostlive';
const GLIVE_BIN_FILE = '/opt/ghostnode/ghostlive/owncast';
const GLIVE_RTMPS_PORT = 1936;
/** wählbare Dauer eines Fensters in Stunden (der Server begrenzt zusätzlich auf 12) */
const GLIVE_HOURS = [2, 4, 8, 12];
const GLIVE_HOURS_DEFAULT = 2;
/** „Unbegrenzt“ (nur die echte Besitzerin) als Stundenwert; im Wunsch und in der Merkdatei des Servers steht das Wort */
const GLIVE_UNLIMITED_HOURS = 0;
const GLIVE_UNLIMITED_WORD = 'unbegrenzt';
/** Ende eines unbegrenzten Fensters, wie glive_server_window() es meldet */
const GLIVE_UNLIMITED = PHP_INT_MAX;
/** so lange darf der Server brauchen, bis er ein Fenster öffnet (Wächter alle 30 s + Neustart) */
const GLIVE_WAIT_MAX = 150;
const GLIVE_TITLE_MAX = 80;
/** so viel freier Text je Meldung kommt in die Sammelliste */
const GLIVE_NOTE_IN_LIST = 80;
const GLIVE_STATE_KEY = 'ghostlive_fenster';
const GLIVE_STOP_KEY = 'ghostlive_stopp';
const GLIVE_FEST_REQ_KEY = 'ghostlive_fest_wunsch';
/** so lange gilt ein Wunsch bzw. liegt ein neuer fester Schlüssel zum Abholen bereit */
const GLIVE_FEST_TTL = 300;
/** Stand des Server-Teils, den diese Seite braucht (der root-Teil schreibt ihn nach <Laufordner>/modul) */
const GLIVE_MODULE = 2;
/** ab diesem Stand kennt der Server-Teil die Qualitätswahl */
const GLIVE_MODULE_MODES = 3;
/** Bildqualität je Fenster; „obs“ reicht unverändert durch. Die feste Liste prüft der root-Teil noch einmal. */
const GLIVE_MODES = ['obs' => 'Wie in OBS', 'leistung' => 'Leistung', 'ausgeglichen' => 'Ausgeglichen', 'qualitaet' => 'Qualität'];
/** nur im Wunsch: „Wie in OBS“ mit zusätzlicher kleiner Stufe */
const GLIVE_MODE_OBS_SMALL = 'obs-klein';
/** so viel Video nimmt der Server an (kbit/s; der Wächter trennt darüber) */
const GLIVE_MAX_KBIT = 8000;
/** Auslegung: so viele Zuschauende (VRChat-Instanz). Keine harte Grenze, ab hier ein Hinweis an die Sendenden. */
const GLIVE_VIEWERS_WARN = 80;
/** je Qualität: [Kurzbeschreibung der Ausgabe, OBS-Auflösung und Bilder, OBS-Video-Bitrate] */
const GLIVE_MODE_INFO = [
    'obs' => ['So wie OBS es sendet, ohne Umrechnen.', 'höchstens 1920×1080, 30 oder 60 Bilder je Sekunde', '4000–6000 kbit/s'],
    'leistung' => ['720p mit 30 Bildern, dazu 480p.', '1280×720, 30 Bilder je Sekunde', '3500–6000 kbit/s'],
    'ausgeglichen' => ['1080p mit 30 Bildern, dazu 480p.', '1920×1080, 30 Bilder je Sekunde', '6000 kbit/s'],
    'qualitaet' => ['1080p mit 60 Bildern, dazu 480p.', '1920×1080, 60 Bilder je Sekunde', '7000–7500 kbit/s'],
];
/** so lange konnte ein Fenster beim alten Server-Teil höchstens dauern */
const GLIVE_OLD_MAX_HOURS = 6;
const GLIVE_OLD_TEXT = 'Der Server-Teil von GhostLive ist noch alt. Bitte auf dem Server „ghostnode update“ ausführen.';
const GLIVE_TZ = 'Europe/Berlin';
/** so lange gilt die letzte Antwort auf „wird gerade gesendet?“ (viele Zuschauer fragen alle 15 s) */
const GLIVE_STATUS_TTL = 5;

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
function glive_http(string $method, string $path, ?array $json = null, bool $auth = true, int $timeout = 3): array {
    $c = glive_conf();
    if (!$c) return [0, ''];
    $headers = [];
    if ($auth) $headers[] = 'Authorization: Basic ' . base64_encode('admin:' . $c['pw']);
    $body = null;
    if ($json !== null) { $body = json_encode($json, JSON_UNESCAPED_SLASHES); $headers[] = 'Content-Type: application/json'; }
    if (isset($GLOBALS['__glive_http'])) return $GLOBALS['__glive_http']($method, $c['local'] . $path, $headers, (string)$body, $timeout);
    $ch = curl_init($c['local'] . $path);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 1,
        CURLOPT_TIMEOUT => $timeout, CURLOPT_PROTOCOLS => CURLPROTO_HTTP, CURLOPT_FOLLOWLOCATION => false, CURLOPT_PROXY => '']);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $res = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, $res];
}
/** Wird gerade gesendet? (Fehler → nein) – Antwort $fresh = false bis zu GLIVE_STATUS_TTL Sekunden aus einer Datei */
function glive_online(bool $fresh = false): bool {
    $f = DATA_DIR . '/ghostlive-online';
    if (!$fresh && preg_match('/^(\d{1,12}) ([01])$/D', (string)@file_get_contents($f), $m) && glive_now() - (int)$m[1] >= 0 && glive_now() - (int)$m[1] < GLIVE_STATUS_TTL) return $m[2] === '1';
    [$code, $res] = glive_http('GET', '/api/status', null, false, 1);
    $j = $code === 200 ? json_decode($res, true) : null;
    $on = is_array($j) && !empty($j['online']);
    @file_put_contents($f, glive_now() . ' ' . ($on ? '1' : '0'), LOCK_EX);
    return $on;
}
/** Ende des Fensters, das der SERVER gerade offen hat (auch eines aus dem Terminal): Zeit, GLIVE_UNLIMITED oder 0 (zu) */
function glive_server_window(): int {
    $m = glive_mark('offen');
    if ($m === GLIVE_UNLIMITED_WORD) return GLIVE_UNLIMITED;
    $t = (int)$m;
    return $t > glive_now() ? $t : 0;
}
/** Läuft auf dem Server noch etwas? Erst wenn nein, darf „beendet“ gemeldet werden. */
function glive_running(): bool { return glive_installed() && (glive_server_window() > 0 || glive_online(true)); }

/** Läuft noch der alte root-Teil? (Er hat seine Ablage angelegt, meldet aber seinen Stand nicht) */
function glive_module_old(): bool { clearstatcache(); return @is_dir(glive_run_dir() . '/web') && (int)glive_mark('modul') < GLIVE_MODULE; }
/** Kennt der Server-Teil die Qualitätswahl? */
function glive_module_modes(): bool { clearstatcache(); return (int)glive_mark('modul') >= GLIVE_MODULE_MODES; }

// ---------------------------------------------------------------- Zustand

/** Rohwert aus der Datenbank (am Zwischenspeicher von setting() vorbei: Webseite und Server-Lauf sehen sich sofort) */
function glive_raw(string $key): string {
    $st = site_db()->prepare('SELECT value FROM settings WHERE key = ?'); $st->execute([$key]); $v = $st->fetchColumn(); $st->closeCursor();
    return $v === false ? '' : (string)$v;
}
/** Fenster der Webseite oder null: ['id','uid','ver','titel','name','auf','bis','ub','einmal','zu','grund'] – ub = unbegrenzt (dann bis = 0), einmal = Einmal-Schlüssel geholt */
function glive_state(?string $raw = null): ?array {
    $j = json_decode($raw ?? glive_raw(GLIVE_STATE_KEY), true);
    if (!is_array($j)) return null;
    $text = fn(string $k): string => is_string($j[$k] ?? null) ? $j[$k] : '';   // nie ein Feld, das keine Zeichenkette ist
    if (!preg_match('/^[0-9a-f]{16}$/D', $text('id'))) return null;
    return ['id' => $text('id'), 'uid' => (int)($j['uid'] ?? 0), 'ver' => (int)($j['ver'] ?? -1), 'titel' => $text('titel'), 'name' => $text('name'),
        'auf' => (int)($j['auf'] ?? 0), 'bis' => empty($j['ub']) ? (int)($j['bis'] ?? 0) : 0, 'ub' => empty($j['ub']) ? 0 : 1, 'einmal' => empty($j['einmal']) ? 0 : 1,
        'modus' => isset(GLIVE_MODES[$text('modus')]) ? $text('modus') : 'obs', 'klein' => empty($j['klein']) ? 0 : 1, 'zu' => (int)($j['zu'] ?? 0), 'grund' => $text('grund')];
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
/** Zeit des Fensters um? (ein unbegrenztes läuft nie ab) */
function glive_expired(array $s): bool { return !$s['ub'] && glive_now() >= $s['bis']; }
/** 'zu' | 'wartet' (Wunsch abgegeben) | 'offen' (vom Server bestätigt) */
function glive_phase(?array $s): string {
    if (!$s || $s['zu'] || glive_expired($s)) return 'zu';
    $res = explode(' ', glive_mark('web-ergebnis'));
    $mine = ($res[0] ?? '') === $s['id'] ? (string)($res[1] ?? '') : '';
    if ($mine !== '' && $mine !== 'offen') return 'zu';   // abgelehnt, geschlossen, Fehler
    if (glive_mark('web-id') === $s['id'] && glive_server_window() > 0) return 'offen';
    if ($mine === 'offen') return 'zu';                   // war offen, der Server hat es inzwischen geschlossen
    return glive_now() - $s['auf'] > GLIVE_WAIT_MAX ? 'zu' : 'wartet';
}
/** Grund, warum der Server ein Fenster nicht (mehr) offen hat – für die Anzeige, ohne Einzelheiten */
function glive_end_text(array $s): string {
    $res = explode(' ', glive_mark('web-ergebnis'));
    if (($res[0] ?? '') === $s['id'] && ($res[1] ?? '') === 'abgelehnt') return 'Der Server hat das Fenster abgelehnt (Lockdown, Not-Stopp oder ein Fenster aus dem Terminal).';
    if (($res[0] ?? '') === $s['id'] && ($res[1] ?? '') === 'fehler') return 'Der Server-Dienst hat nicht geantwortet.';
    if (($res[0] ?? '') === $s['id'] && ($res[1] ?? '') === 'leer') return 'Nach 60 Minuten ohne Sender hat der Server das Fenster geschlossen.';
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
/**
 * Nur das echte Konto der Besitzerin – kein RootAdmin, nie „Ansicht als Rolle“.
 * „Unbegrenzt und fester Schlüssel nur für die Besitzerin – ihre Vorgabe vom 25.12.2026, bewusste Ausnahme von der RootAdmin-Regel.“
 */
function glive_is_real_owner(?array $u): bool { return $u !== null && !empty($u['id']) && empty($u['preview']) && roles_is_real_owner($u); }
/** „Unbegrenzt“ und fester Schlüssel: nur sie */
function glive_may_unlimited(?array $u): bool { return glive_is_real_owner($u); }
/** Restzeit eines Fensters, z. B. „3 h 12 min“ */
function glive_rest(int $bis): string {
    $m = max(0, (int)ceil(($bis - glive_now()) / 60));
    return ($m >= 60 ? intdiv($m, 60) . ' h ' : '') . ($m % 60) . ' min';
}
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
    if (glive_expired($s)) return 'Fenster abgelaufen.';
    $u = user_load($s['uid']);
    if (!$u) return 'Das Konto gibt es nicht mehr.';
    if ($s['ub'] && !glive_may_unlimited($u)) return 'Unbegrenzt senden darf nur die Besitzerin.';
    if ((int)$u['session_version'] !== $s['ver']) return 'Alle Sitzungen wurden beendet.';
    return glive_block_why($u);
}

// ---------------------------------------------------------------- Aktionen

/** Wunsch an den root-Wächter: „auf <id> <bis|unbegrenzt> [Modus]“ oder „zu <id> 0“ */
function glive_request(string $what, string $id, int|string $bis, string $mode = ''): bool {
    $dir = glive_run_dir() . '/web';
    if (!@is_dir($dir)) return false;
    $tmp = $dir . '/.neu-' . bin2hex(random_bytes(6));
    if (@file_put_contents($tmp, $what . ' ' . $id . ' ' . $bis . ($mode !== '' ? ' ' . $mode : '') . "\n") === false) return false;
    if (!@rename($tmp, $dir . '/soll')) { @unlink($tmp); return false; }
    return true;
}
function glive_who(array $u): string { return '#' . (int)$u['id'] . ' ' . (string)($u['username'] ?? ''); }
function glive_title(string $t): string {
    $t = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', mb_convert_encoding($t, 'UTF-8', 'UTF-8'));
    return mb_substr(trim($t), 0, GLIVE_TITLE_MAX);
}

/** Sendefenster wünschen */
function glive_open(array $u, int $hours, string $title, string $mode = 'obs', bool $small = false): void {
    if ($w = glive_stream_why($u)) { audit('GhostLive: Sendefenster abgelehnt', $w, 'warn', $u); throw new GliveError($w); }
    $ub = $hours === GLIVE_UNLIMITED_HOURS && glive_may_unlimited($u);
    if (!$ub && !in_array($hours, GLIVE_HOURS, true)) {
        audit('GhostLive: Sendefenster abgelehnt', 'unerlaubte Dauer', 'warn', $u);
        throw new GliveError('Bitte eine Dauer wählen (2, 4, 8 oder 12 Stunden).');
    }
    if (($ub || $hours > GLIVE_OLD_MAX_HOURS) && glive_module_old()) throw new GliveError(GLIVE_OLD_TEXT);
    if (!isset(GLIVE_MODES[$mode])) throw new GliveError('Bitte eine Bildqualität wählen.');
    $small = $small && $mode === 'obs';
    $modes = glive_module_modes();
    if (!$modes && ($small || $mode !== 'obs')) throw new GliveError(GLIVE_OLD_TEXT);
    $raw = glive_raw(GLIVE_STATE_KEY);
    $cur = glive_state($raw);
    if (glive_phase($cur) !== 'zu') throw new GliveError($cur['uid'] === (int)$u['id'] ? 'Du hast schon ein Sendefenster.' : 'Gerade ist ein anderes Sendefenster offen – GhostLive hat nur einen Kanal.');
    $new = ['id' => bin2hex(random_bytes(8)), 'uid' => (int)$u['id'], 'ver' => (int)$u['session_version'], 'titel' => glive_title($title),
        'name' => (string)($u['display_name'] ?: $u['username']), 'auf' => glive_now(), 'bis' => $ub ? 0 : glive_now() + $hours * 3600, 'ub' => $ub ? 1 : 0, 'modus' => $mode, 'klein' => $small ? 1 : 0, 'zu' => 0, 'grund' => ''];
    if (!glive_state_swap($raw, $new)) throw new GliveError('Gerade hat jemand anderes ein Fenster geöffnet – bitte die Seite neu laden.');
    if (!glive_request('auf', $new['id'], $ub ? GLIVE_UNLIMITED_WORD : $new['bis'], $modes ? ($small ? GLIVE_MODE_OBS_SMALL : $mode) : '')) {
        glive_mark_closed($new['id'], 'Server-Dienst nicht bereit');
        throw new GliveError('Der Server-Dienst ist nicht bereit. Er muss auf dem Server laufen (ghostnode ghostlive status).');
    }
    audit('GhostLive: Sendefenster angefordert', glive_who($u) . ' · ' . ($ub ? GLIVE_UNLIMITED_WORD : $hours . ' h') . ' · ' . GLIVE_MODES[$mode] . ($small ? ' + 480p' : ''), 'security', $u);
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
    if (!$s['einmal']) { $raw = glive_raw(GLIVE_STATE_KEY); $c = glive_state($raw); if ($c && $c['id'] === $s['id']) { $c['einmal'] = 1; glive_state_swap($raw, $c); } }
    audit('GhostLive: Stream-Schlüssel erzeugt', glive_who($u), 'security', $u);
    return $key;
}

// ---------------------------------------------------------------- Eingang und Zuschauende (für die sendende Person)

/** so lange gilt die letzte Antwort von Owncast für die Hinweise (Sekunden); Anfragen dafür höchstens 1 s */
const GLIVE_INFO_TTL = 5;
/**
 * Angaben von Owncast für die Hinweise: ['status' => …, 'master' => …, 'liste' => …]. Kurz zwischengespeichert, und höchstens eine
 * Anfrage gleichzeitig: wer währenddessen kommt, bekommt den letzten Stand (ein hängendes Owncast bindet so nur einen PHP-Prozess).
 */
function glive_input_raw(): array {
    $f = DATA_DIR . '/ghostlive-info.json';
    $old = json_decode((string)@file_get_contents($f), true);
    $old = is_array($old) && is_int($old['at'] ?? null) ? $old : null;
    if ($old && glive_now() - $old['at'] >= 0 && glive_now() - $old['at'] < GLIVE_INFO_TTL) return $old;
    $lock = @fopen($f . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { if ($lock) fclose($lock); return $old ?? []; }
    $new = ['at' => glive_now(), 'status' => null, 'master' => '', 'liste' => ''];
    [$code, $res] = glive_http('GET', '/api/admin/status', null, true, 1);
    $new['status'] = $code === 200 ? json_decode($res, true) : null;
    if (is_array($new['status']) && !empty($new['status']['online'])) {
        [$mc, $master] = glive_http('GET', '/hls/stream.m3u8', null, false, 1);
        [$pc, $list] = glive_http('GET', '/hls/0/stream.m3u8', null, false, 1);
        $new['master'] = $mc === 200 ? substr($master, 0, 4000) : '';
        $new['liste'] = $pc === 200 ? substr($list, -4000) : '';
    }
    @file_put_contents($f, (string)json_encode($new), LOCK_EX);
    flock($lock, LOCK_UN); fclose($lock);
    return $new;
}

/**
 * Was passt an dem, was gerade aus OBS ankommt, nicht, und wie viele schauen ungefähr zu? ['h' => Hinweise, 'z' => Zahl oder null]
 * Quellen: Angaben von Owncast (/api/admin/status: broadcaster.streamDetails aus den RTMP-Metadaten, viewerCount), die CODECS-Angabe der
 * Hauptliste (Profil aus dem Bildstrom) und die Längen der Videostücke (beim Durchreichen bestimmt sie der Keyframe-Abstand von OBS).
 * Die Zahl ist ungefähr: Owncast zählt Abrufe der Listen je Adresse und Programm. Der Codec-Hinweis ist mit HEVC/AV1 ungeprüft.
 */
function glive_input_info(string $mode): array {
    $raw = glive_input_raw();
    $j = $raw['status'] ?? null;
    if (!is_array($j) || empty($j['online'])) return ['h' => [], 'z' => null];
    $d = (array)($j['broadcaster']['streamDetails'] ?? []);
    // die eigenen Abrufe der Listen zählt Owncast als eine zuschauende Person mit
    $viewers = isset($j['viewerCount']) ? max(0, (int)$j['viewerCount'] - 1) : null;
    $h = [];
    $video = (string)($d['videoCodec'] ?? '');
    $audio = (string)($d['audioCodec'] ?? '');
    $height = (int)($d['height'] ?? 0);
    $fps = (float)($d['framerate'] ?? 0);
    if ($viewers !== null && $viewers >= GLIVE_VIEWERS_WARN) $h[] = 'Es schauen ungefähr 80 oder mehr Personen zu. Dafür ist GhostLive ausgelegt, darüber kann es ruckeln.';
    if ($video !== '' && $video !== 'H.264') $h[] = 'Das Video ist nicht H.264. Stelle in OBS H.264 ein, sonst spielt VRChat es nicht ab.';
    if ($audio !== '' && $audio !== 'AAC') $h[] = 'Der Ton ist nicht AAC. Stelle in OBS den Audio-Encoder auf AAC.';
    if ((int)($d['videoBitrate'] ?? 0) > GLIVE_MAX_KBIT - 500) $h[] = 'Die Video-Bitrate ist zu nah an der Grenze von 8000 kbit/s. Darüber wird die Sendung getrennt.';
    if (preg_match('/avc1\.([0-9a-f]{2})/i', (string)($raw['master'] ?? ''), $m) && !in_array(strtolower($m[1]), ['42', '4d', '58', '64'], true))
        $h[] = 'Das Bild ist 10 Bit oder 4:4:4. Quest und viele Player zeigen das nicht: in OBS Farbformat NV12 (8 Bit, 4:2:0) wählen.';
    if ($height > 1080) $h[] = 'OBS sendet mehr als 1080p. Stelle in OBS die Ausgabe auf höchstens 1920×1080.';
    if ($mode === 'obs') {
        // alle drei letzten Stücke zu lang (die ersten nach dem Öffnen sind der Offline-Clip)
        if (preg_match_all('/^#EXTINF:([0-9.]+)/m', (string)($raw['liste'] ?? ''), $m) && count($m[1]) >= 3 && min(array_map('floatval', array_slice($m[1], -3))) > 4.5)
            $h[] = 'Der Keyframe-Abstand ist zu groß: Die Verzögerung steigt stark. Stelle in OBS das Keyframe-Intervall auf 2 Sekunden.';
    } else {
        [$wantH, $wantF] = ['leistung' => [720, 30], 'ausgeglichen' => [1080, 30], 'qualitaet' => [1080, 60]][$mode] ?? [0, 0];
        if ($height > 0 && $height < $wantH) $h[] = 'OBS sendet kleiner als die gewählte Stufe. Es sieht dadurch nicht besser aus als das, was OBS sendet.';
        if ($fps > 0 && $fps < $wantF - 1) $h[] = 'OBS sendet weniger Bilder je Sekunde als die gewählte Stufe. Mehr werden es nicht.';
    }
    return ['h' => $h, 'z' => $viewers];
}

// ---------------------------------------------------------------- Fester Schlüssel (nur echtes Konto der Besitzerin)

/** seit wann ein fester Schlüssel eingerichtet ist (Meldung des Servers), sonst 0 */
function glive_fest_since(): int { return (int)glive_mark('fest-stand'); }
/** Nutzt das laufende Fenster den festen Schlüssel? (Der Server hat ihn gesetzt – ein Einmal-Schlüssel ersetzt ihn) */
function glive_fest_in_window(): bool { clearstatcache(); return @is_file(glive_run_dir() . '/fest-aktiv'); }
function glive_fest_request_raw(): ?array {
    $j = json_decode(glive_raw(GLIVE_FEST_REQ_KEY), true);
    return is_array($j) && preg_match('/^[0-9a-f]{16}$/D', (string)($j['id'] ?? '')) && in_array($j['was'] ?? '', ['neu', 'weg'], true)
        ? ['id' => (string)$j['id'], 'was' => (string)$j['was'], 'uid' => (int)($j['uid'] ?? 0), 'ver' => (int)($j['ver'] ?? -1), 'at' => (int)($j['at'] ?? 0)] : null;
}
/** Wer darf den festen Schlüssel verwalten? '' = ja. Löschen geht auch bei Not-Stopp oder Lockdown. */
function glive_fest_why(?array $u, string $was): string {
    if (!glive_is_real_owner($u)) return 'Das ist nicht möglich.';
    if (!twofa_session_2fa($u)) return 'Bitte mit Zwei-Faktor anmelden – diese Anmeldung ist ohne zweiten Faktor.';
    if (!glive_installed()) return 'GhostLive ist auf diesem Server noch nicht eingerichtet.';
    return $was === 'weg' ? '' : glive_block_why($u);
}
/** Wunsch an den Server: Schlüssel erzeugen bzw. erneuern ('neu') oder löschen ('weg') */
function glive_fest_request(array $u, string $was, bool $disconnectOk): void {
    require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over
    if (!in_array($was, ['neu', 'weg'], true)) throw new GliveError('Unbekannte Aktion.');
    if ($w = glive_fest_why($u, $was)) { audit('GhostLive: fester Schlüssel abgelehnt', $w, 'warn', $u); throw new GliveError($w); }
    if (glive_module_old()) throw new GliveError(GLIVE_OLD_TEXT);
    if (glive_fest_in_window() && !$disconnectOk) throw new GliveError('Bitte bestätige, dass die laufende Sendung getrennt wird.');
    if (nw_rate_over('live-fest|' . (int)$u['id'], 3)) throw new GliveError('Zu schnell hintereinander – bitte eine Minute warten.');
    $dir = glive_run_dir() . '/web';
    $req = ['id' => bin2hex(random_bytes(8)), 'was' => $was, 'uid' => (int)$u['id'], 'ver' => (int)$u['session_version'], 'at' => glive_now()];
    set_setting(GLIVE_FEST_REQ_KEY, (string)json_encode($req));
    $tmp = $dir . '/.neu-' . bin2hex(random_bytes(6));
    if (!@is_dir($dir) || @file_put_contents($tmp, $was . ' ' . $req['id'] . "\n") === false || !@rename($tmp, $dir . '/fest-soll')) {
        @unlink($tmp); set_setting(GLIVE_FEST_REQ_KEY, '');
        throw new GliveError('Der Server-Dienst ist nicht bereit. Er muss auf dem Server laufen (ghostnode ghostlive status).');
    }
    audit('GhostLive: fester Schlüssel – ' . ($was === 'neu' ? 'erzeugen/erneuern angefordert' : 'Löschen angefordert'), glive_who($u), 'security', $u);
}
/** Stand des letzten Wunsches: '' (keiner) | 'wartet' | 'bereit' (abholbar) | 'weg' | 'abgelehnt' | 'fehler' | 'speicher' | 'zuschnell' | 'stumm' */
function glive_fest_phase(array $u): string {
    $r = glive_fest_request_raw();
    if (!$r || $r['uid'] !== (int)$u['id'] || glive_now() - $r['at'] > GLIVE_FEST_TTL) return '';
    $res = explode(' ', glive_mark('fest-ergebnis'));
    if (($res[0] ?? '') !== $r['id']) return glive_now() - $r['at'] > GLIVE_WAIT_MAX ? 'stumm' : 'wartet';
    $x = (string)($res[1] ?? '');
    if ($x === 'neu') { clearstatcache(); return @is_file(glive_run_dir() . '/web/fest-neu') ? 'bereit' : ''; }
    return in_array($x, ['weg', 'abgelehnt', 'fehler', 'speicher', 'zuschnell'], true) ? $x : 'fehler';
}
/** Den neuen Schlüssel genau einmal abholen: lesen, Datei löschen, nirgends speichern */
function glive_fest_take(array $u): string {
    if ($w = glive_fest_why($u, 'neu')) throw new GliveError($w);
    $r = glive_fest_request_raw();
    $f = glive_run_dir() . '/web/fest-neu';
    clearstatcache(true, $f);
    if (!$r || $r['uid'] !== (int)$u['id'] || $r['ver'] !== (int)$u['session_version'] || !@is_file($f) || @is_link($f)) throw new GliveError('Kein neuer Schlüssel zum Anzeigen – bitte erneuern.');
    $raw = trim((string)@file_get_contents($f, false, null, 0, 200));
    @unlink($f);
    if (glive_now() - $r['at'] > GLIVE_FEST_TTL || !preg_match('/^' . $r['id'] . ' ([A-Za-z0-9]{32,128})$/D', $raw, $m)) throw new GliveError('Kein neuer Schlüssel zum Anzeigen – bitte erneuern.');
    audit('GhostLive: fester Schlüssel einmal angezeigt', glive_who($u), 'security', $u);
    return $m[1];
}
/** Server-Lauf (fest <Wunsch-ID>): Konto-ID der Besitzerin, wenn dieser Wunsch wirklich von ihr stammt, sonst 0 */
function glive_server_fest(string $rid): int {
    $r = glive_fest_request_raw();
    if (!$r || $r['id'] !== $rid || glive_now() - $r['at'] > GLIVE_FEST_TTL) return 0;
    $u = user_load($r['uid']);
    if (!$u || empty($u['active']) || !glive_is_real_owner($u) || (int)$u['session_version'] !== $r['ver']) return 0;
    return $r['was'] === 'neu' && glive_block_why($u) !== '' ? 0 : (int)$u['id'];
}
/** Server-Lauf: Konto-ID, wenn das Fenster $id der Besitzerin gehört, sonst 0 */
function glive_server_owner(string $id): int {
    $s = glive_state();
    if (!$s || $s['id'] !== $id || $s['zu']) return 0;
    $u = user_load($s['uid']);
    return $u !== null && !empty($u['active']) && glive_is_real_owner($u) ? (int)$u['id'] : 0;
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
    if (!$own && !twofa_session_2fa($u)) throw new GliveError('Eine fremde Sendung beendest du nur mit einer Anmeldung mit Zwei-Faktor.');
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
    // der Server schaut nur alle 30 s nach: vorher aufgehoben, liefe eine Sendung aus dem Terminal einfach weiter
    if (glive_web_stop() && glive_running()) throw new GliveError('Die Sendung wird noch beendet – bitte in einer Minute noch einmal. Hilft das nicht: auf dem Server „ghostnode ghostlive stop“.');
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

/** Darf das (laufende bzw. gewünschte) Fenster $id ohne Zeitbegrenzung sein? Für den Server-Lauf, zusätzlich zu glive_server_check(). */
function glive_server_unlimited(string $id): bool {
    $s = glive_state();
    if (!$s || $s['id'] !== $id || !$s['ub'] || $s['zu']) return false;
    $u = user_load($s['uid']);
    return $u !== null && !empty($u['active']) && glive_may_unlimited($u);
}

/** Kontolöschung: ein eigenes Fenster schließen, Name und Titel entfernen */
function glive_delete_user(int $uid): void {
    $raw = glive_raw(GLIVE_STATE_KEY);
    $s = glive_state($raw);
    if (!$s || $s['uid'] !== $uid) return;
    if (!$s['zu']) { glive_request('zu', $s['id'], 0); glive_cut(); }
    glive_state_swap($raw, ['id' => $s['id'], 'uid' => 0, 'ver' => -1, 'titel' => '', 'name' => '', 'auf' => $s['auf'], 'bis' => $s['bis'], 'ub' => $s['ub'], 'einmal' => $s['einmal'], 'modus' => $s['modus'], 'klein' => $s['klein'], 'zu' => glive_now(), 'grund' => 'Konto gelöscht']);
}

/** Konto-Export: das letzte Sendefenster, falls es von dieser Person ist – nur Zeiten */
function glive_export_user(int $uid): array {
    $s = glive_state();
    if (!$s || $uid <= 0 || $s['uid'] !== $uid) return [];
    $at = fn(int $t) => $t > 0 ? (new DateTimeImmutable('@' . $t))->setTimezone(new DateTimeZone(GLIVE_TZ))->format(DateTimeInterface::ATOM) : null;
    return ['letztes_sendefenster' => ['geoeffnet' => $at($s['auf']), 'vorgesehen_bis' => $s['ub'] ? GLIVE_UNLIMITED_WORD : $at($s['bis']), 'beendet' => $at($s['zu'])]];
}

// ---------------------------------------------------------------- Melden

/**
 * Eine Prüf-Aufgabe je Sendung. Text der Aufgabe: „Spam / Werbung ×2 · Sonstiges ×1 | kurze Texte“ – die Zähler stehen vorn und bleiben
 * auch dann vollständig, wenn die Sammelliste (600 Zeichen) voll ist.
 */
function glive_report_store(array $s, string $reason, string $note): void {
    $db = am_db();
    for ($try = 0; $try < 5; $try++) {
        $st = $db->prepare("SELECT id, detail FROM am_queue WHERE scope_id = 0 AND kind = 'live' AND ref = ? AND status = 'open' ORDER BY id DESC LIMIT 1");
        $st->execute([$s['auf']]); $old = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
        [$head, $texts] = array_pad(explode(' | ', (string)($old['detail'] ?? ''), 2), 2, '');
        $counts = [];
        foreach (AM_REPORT_REASONS as $k => $label) {
            $n = (preg_match('/(?:^| · )' . preg_quote($label, '/') . ' ×(\d+)/u', $head, $m) ? (int)$m[1] : 0) + ($k === $reason ? 1 : 0);
            if ($n > 0) $counts[] = $label . ' ×' . $n;
        }
        if ($note !== '') $texts = $texts === '' ? $note : $texts . ' · ' . $note;
        $detail = mb_substr(implode(' · ', $counts) . ($texts !== '' ? ' | ' . $texts : ''), 0, 600);
        if (!$old) {
            am_enqueue(0, 'live', $s['auf'], $s['uid'], ['action' => 'flag', 'reasons' => ['reports'], 'detail' => $detail],
                'Livestream vom ' . (new DateTimeImmutable('@' . $s['auf']))->setTimezone(new DateTimeZone(GLIVE_TZ))->format('d.m.Y H:i') . ($s['titel'] !== '' ? ' – ' . $s['titel'] : ''));
            return;
        }
        $up = $db->prepare('UPDATE am_queue SET detail = ?, seen = 0 WHERE id = ? AND detail = ?');
        $up->execute([$detail, (int)$old['id'], (string)$old['detail']]);
        if ($up->rowCount() === 1) return;
    }
}

/** Meldung (auch von Gästen, gedrosselt) in die Prüf-Warteschlange der Seite (automod, Bereich Webseite) + neutrale Warnung an die Leitung */
function glive_report(?array $u, string $reason, string $note, string $ip): string {
    require_once __DIR__ . '/automod.php';
    require_once __DIR__ . '/nexuswarn.php';   // nw_rate_over
    if (!isset(AM_REPORT_REASONS[$reason])) throw new GliveError('Bitte einen Grund wählen.');
    if ($u && !empty($u['preview'])) throw new GliveError('In „Ansicht als Rolle“ wird nur angesehen.');
    if (nw_rate_over('live-rep|' . $ip, 3)) throw new GliveError('Zu viele Meldungen in kurzer Zeit – bitte kurz warten.');
    $full = nw_rate_over('live-rep-all', 30);   // Gesamtgrenze: die Meldung zählt trotzdem, nur der freie Text entfällt
    $s = glive_state();
    if (!$s || glive_phase($s) !== 'offen') throw new GliveError('Gerade läuft keine Sendung.');
    $note = $full ? '' : mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F|·]+/u', ' ', mb_convert_encoding($note, 'UTF-8', 'UTF-8'))), 0, GLIVE_NOTE_IN_LIST);
    glive_report_store($s, $reason, $note);
    try { require_once __DIR__ . '/ghostpush.php'; gpush_melden('live_meldung'); } catch (Throwable $e) { /* Meldung steht in der Warteschlange */ }
    return 'Danke – die Meldung ist bei der Moderation.';
}
