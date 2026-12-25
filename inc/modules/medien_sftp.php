<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * SFTP zur Storage Box (Medien-Ablage) – über den OpenSSH-Client „sftp“, nie über eine Shell (proc_open mit Argument-Liste).
 * Warum nicht libcurl: SFTP ist dort nicht überall eingebaut und das Festnageln des Hostschlüssels per SHA-256 kann nur das
 * libssh2-Backend. Der Hostschlüssel ist fest in einer eigenen known_hosts (StrictHostKeyChecking=yes), das Passwort kommt nur über
 * SSH_ASKPASS aus der Umgebung des Kindprozesses (nie in argv, nie in Datei oder Protokoll). Befehle: docs sftp(1) („-b“, „rename -l“
 * = altes SSH-Umbenennen, das eine vorhandene Datei nie überschreibt).
 * Test-Haken: $GLOBALS['__ma_sftp'] = fn(array $cmds, array $cfg, int $timeout): array{rc,out,err}; $GLOBALS['__ma_keyscan'] = fn(string $host): string;
 * $GLOBALS['__ma_sftp_direct'] = Pfad eines lokalen sftp-server (nur lokal, kein Netz), $GLOBALS['__ma_sftp_cwd'] = sein Ordner,
 * $GLOBALS['__ma_sftp_bin'] = Attrappe statt „sftp“.
 */

const MA_SFTP_PORT = 23;
/** von Hetzner veröffentlichter ED25519-Fingerabdruck aller Storage-Box-Server (docs.hetzner.com/storage/storage-box/general/, „SSH host keys“, gelesen 2026-12-23) */
const MA_HOSTKEYS = ['SHA256:XqONwb1S0zuj5A1CDxpOSuD2hnAArV1A3wKY7Z3sdgM'];

/** Prozess mit Zeitgrenze → ['rc', 'out', 'err']; rc 124 = Zeit abgelaufen, 127 = nicht startbar. $tick(PID) läuft währenddessen etwa zweimal je Sekunde. */
function ma_proc(array $argv, string $stdin, array $env, int $timeout, ?string $cwd = null, int $cap = 4194304, ?callable $tick = null): array {
    if (!function_exists('proc_open')) return ['rc' => 127, 'out' => '', 'err' => 'proc_open ist abgeschaltet'];
    $p = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
    if (!is_resource($p)) return ['rc' => 127, 'out' => '', 'err' => 'Start fehlgeschlagen'];
    @fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = ''; $err = ''; $end = microtime(true) + max(1, $timeout); $rc = 124; $due = 0.0;
    while (true) {
        $st = proc_get_status($p);
        foreach ([1 => 'out', 2 => 'err'] as $i => $v) { $d = stream_get_contents($pipes[$i]); if ($d !== false && strlen($$v) < $cap) $$v .= $d; }
        if (!$st['running']) { $rc = (int)$st['exitcode']; break; }
        if ($tick && microtime(true) >= $due) { $tick((int)$st['pid']); $due = microtime(true) + 0.5; }
        if (microtime(true) > $end) {   // erst freundlich: sftp beendet dann auch sein ssh-Kind; nach 2 s hart
            proc_terminate($p, 15);
            for ($i = 0; $i < 100 && proc_get_status($p)['running']; $i++) usleep(20000);
            proc_terminate($p, 9);
            break;
        }
        usleep(20000);
    }
    fclose($pipes[1]); fclose($pipes[2]);
    proc_close($p);
    return ['rc' => $rc, 'out' => $out, 'err' => $err];
}

/** Arbeitsordner (0700, nur der Webseiten-Benutzer) */
function ma_workdir(): string {
    $d = DATA_DIR . '/medien-ablage';
    if (!is_dir($d)) @mkdir($d, 0700, true);
    @chmod($d, 0700);
    return $d;
}

/** Fingerabdruck wie „ssh-keygen -lf“ (SHA256:…) aus dem Base64-Teil eines öffentlichen Schlüssels */
function ma_fingerprint(string $b64): string {
    $raw = base64_decode($b64, true);
    return $raw === false ? '' : 'SHA256:' . rtrim(base64_encode(hash('sha256', $raw, true)), '=');
}

/** Hostschlüssel abfragen → ['line' => known_hosts-Zeile, 'fp' => Fingerabdruck] oder null */
function ma_keyscan(string $host, int $timeout = 8): ?array {
    if (isset($GLOBALS['__ma_keyscan'])) $out = (string)($GLOBALS['__ma_keyscan'])($host);
    else $out = ma_proc(['ssh-keyscan', '-T', (string)$timeout, '-p', (string)MA_SFTP_PORT, '-t', 'ed25519', $host], '', ['PATH' => '/usr/bin:/bin', 'LANG' => 'C'], $timeout + 1)['out'];
    $want = '[' . $host . ']:' . MA_SFTP_PORT;
    foreach (preg_split('/\r?\n/', $out) ?: [] as $l) {
        $p = preg_split('/\s+/', trim($l)) ?: [];
        if (count($p) === 3 && $p[0] === $want && $p[1] === 'ssh-ed25519' && preg_match('#^[A-Za-z0-9+/]+=*$#', $p[2])) return ['line' => implode(' ', $p), 'fp' => ma_fingerprint($p[2])];
    }
    return null;
}

/** Pfad für eine Zeile im sftp-Stapel (in Anführungszeichen, Sonderzeichen maskiert). [ und ] sind erlaubt: sftp nimmt Platzhalter-Zeichen
 * innerhalb von Anführungszeichen wörtlich (Video-Downloader: „Titel [ID].mp3“). */
function ma_q(string $s): string {
    if (preg_match('/[\x00-\x1f\x7f*?]/', $s)) throw new RuntimeException('Unzulässiger Pfad.');
    return '"' . addcslashes($s, '"\\') . '"';
}

/** Stapel ausführen. $cfg: host, user, pass (Klartext), known (known_hosts-Zeile). → ['rc','out','err'] */
function ma_sftp(array $cmds, array $cfg, int $timeout = 60, array $opt = []): array {
    if (isset($GLOBALS['__ma_sftp'])) return ($GLOBALS['__ma_sftp'])($cmds, $cfg, $timeout);
    $work = ma_workdir();
    $batch = implode("\n", array_map(fn($c) => '@' . $c, $cmds)) . "\n";
    $env = ($opt['env'] ?? []) + ['PATH' => '/usr/bin:/bin', 'LANG' => 'C', 'HOME' => $work];
    $cap = (int)($opt['cap'] ?? 4194304);
    if (isset($GLOBALS['__ma_sftp_direct'])) return ma_proc(['sftp', '-D', (string)$GLOBALS['__ma_sftp_direct'], '-b', '-'], $batch, $env, $timeout, (string)($GLOBALS['__ma_sftp_cwd'] ?? $work), $cap, $opt['tick'] ?? null);
    $tag = bin2hex(random_bytes(6));
    $kh = $work . '/kh-' . $tag;
    $ask = $work . '/ask-' . $tag;
    file_put_contents($kh, $cfg['known'] . "\n");
    file_put_contents($ask, "#!/bin/sh\nprintf '%s\\n' \"\$GN_MA_PW\"\n");
    chmod($kh, 0600); chmod($ask, 0700);
    $env += ['SSH_ASKPASS' => $ask, 'SSH_ASKPASS_REQUIRE' => 'force', 'DISPLAY' => ':0', 'GN_MA_PW' => (string)$cfg['pass']];
    $o = [];
    foreach (['BatchMode=no', 'StrictHostKeyChecking=yes', 'UserKnownHostsFile=' . $kh, 'GlobalKnownHostsFile=/dev/null', 'UpdateHostKeys=no', 'HostKeyAlgorithms=ssh-ed25519',
        'PreferredAuthentications=password,keyboard-interactive', 'PubkeyAuthentication=no', 'NumberOfPasswordPrompts=1', 'ConnectTimeout=10', 'ServerAliveInterval=15', 'ServerAliveCountMax=3'] as $x) { $o[] = '-o'; $o[] = $x; }
    if (!empty($cfg['mux'])) {   // Hintergrundlauf: alle Befehle über EINE Anmeldung (sonst mehrere je Datei); der Name hängt am Zugang, endet nach 60 s Ruhe
        $sock = $work . '/' . ($cfg['mux'] === 'video' ? 'v' : 'm') . '-' . substr(hash('sha256', implode("\0", [$cfg['host'], $cfg['user'], $cfg['pass'], $cfg['known']])), 0, 12);
        if (strlen($sock) < 80) foreach (['ControlMaster=auto', 'ControlPersist=60', 'ControlPath=' . $sock] as $x) { $o[] = '-o'; $o[] = $x; }
    }
    try {
        return ma_proc(array_merge([(string)($GLOBALS['__ma_sftp_bin'] ?? 'sftp'), '-F', '/dev/null'], $o, ['-P', (string)MA_SFTP_PORT, '-b', '-', $cfg['user'] . '@' . $cfg['host']]), $batch, $env, $timeout, null, $cap, $opt['tick'] ?? null);
    } finally {
        @unlink($kh); @unlink($ask);
    }
}

/** Wie weit hat Prozess $pid die Datei $path schon gelesen? Leseposition laut /proc (proc_pid_fdinfo(5)) → Bytes oder null (kein Linux, noch nicht offen).
 * Von uns geerbte Dateinummern (tmpfile() ist im Kindprozess mit offen) zählen nicht: sie haben dieselbe Nummer und denselben Pfad wie hier. */
function ma_read_pos(int $pid, string $path): ?int {
    foreach (@scandir("/proc/$pid/fd") ?: [] as $fd) {
        if (!ctype_digit((string)$fd) || @readlink("/proc/$pid/fd/$fd") !== $path || @readlink("/proc/self/fd/$fd") === $path) continue;
        if (preg_match('/^pos:\s+(\d+)/m', (string)@file_get_contents("/proc/$pid/fdinfo/$fd"), $m)) return (int)$m[1];
    }
    return null;
}

/** Fehler einordnen – nie die Ausgabe von ssh weiterreichen → '' (ok) | hostkey | auth | netz | zeit | fehler */
function ma_sftp_error(array $r): string {
    if ($r['rc'] === 0) return '';
    $e = (string)$r['err'];
    if (preg_match('/REMOTE HOST IDENTIFICATION HAS CHANGED|Host key verification failed|host key .* has changed/i', $e)) return 'hostkey';
    if (preg_match('/Permission denied|Authentication failed|Too many authentication/i', $e)) return 'auth';
    if (preg_match('/Could not resolve|Connection (timed out|refused|closed|reset)|No route to host|Network is unreachable/i', $e)) return 'netz';
    return $r['rc'] === 124 ? 'zeit' : 'fehler';
}
const MA_SFTP_MSG = [
    'hostkey' => 'Der Hostschlüssel der Storage Box hat sich geändert – aus Sicherheit gestoppt. Bitte in den Einstellungen neu verbinden und den Fingerabdruck prüfen.',
    'auth' => 'Anmeldung abgelehnt – Benutzer/Passwort prüfen und „SSH-Unterstützung“ für den Sub-Account einschalten.',
    'netz' => 'Die Storage Box ist nicht erreichbar – „Externe Erreichbarkeit“ und Rechnername prüfen.',
    'zeit' => 'Zeitüberschreitung bei der Storage Box.',
    'fehler' => 'Die Storage Box hat einen Fehler gemeldet.',
];

/** Dateinamen im Basisordner (auch versteckte), ohne . und .. – oder null bei Fehler (Grund in $why) */
function ma_box_list(array $cfg, ?string &$why = null): ?array {
    $r = ma_sftp(['ls -1a'], $cfg, 60);
    if (($why = ma_sftp_error($r)) !== '') return null;
    $out = [];
    foreach (preg_split('/\r?\n/', (string)$r['out']) ?: [] as $l) {
        $l = trim($l);
        if ($l !== '' && $l !== '.' && $l !== '..' && strncmp($l, 'sftp>', 5) !== 0) $out[] = $l;
    }
    return $out;
}
/** Unterordner im Basisordner (ohne versteckte) oder null bei Fehler (Grund in $why) */
function ma_box_dirs(array $cfg, ?string &$why = null, int $timeout = 60): ?array {
    $r = ma_sftp(['ls -la'], $cfg, $timeout, ['env' => ['LANG' => 'C.UTF-8', 'LC_ALL' => 'C.UTF-8']]);   // sonst kämen Umlaute maskiert zurück
    if (($why = ma_sftp_error($r)) !== '') return null;
    $out = [];
    foreach (preg_split('/\r?\n/', (string)$r['out']) ?: [] as $l) {
        $p = preg_split('/\s+/', ltrim($l), 9) ?: [];
        if (count($p) === 9 && $p[0][0] === 'd' && $p[8][0] !== '.') $out[] = $p[8];
    }
    return $out;
}
/** Dateinamen in einem Unterordner oder null, wenn es ihn nicht (als Ordner) gibt */
function ma_box_list_in(array $cfg, string $dir, ?string &$why = null): ?array {
    $r = ma_sftp(['cd ' . ma_q($dir), 'ls -1a'], $cfg, 60);
    return ($why = ma_sftp_error($r)) !== '' ? null : array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)$r['out']) ?: []), fn($l) => $l !== '' && $l !== '.' && $l !== '..'));
}
/** Größe einer Datei im Basisordner oder null */
function ma_box_size(array $cfg, string $name): ?int {
    $r = ma_sftp(['ls -ln ' . ma_q($name)], $cfg, 30);
    if ($r['rc'] !== 0) return null;
    foreach (preg_split('/\r?\n/', (string)$r['out']) ?: [] as $l) {
        $p = preg_split('/\s+/', trim($l), 9) ?: [];
        if (count($p) >= 9 && $p[0][0] === '-' && ctype_digit($p[4])) return (int)$p[4];
    }
    return null;
}
/** freier Platz in Byte (df über SFTP) oder null, wenn unbekannt */
function ma_box_free(array $cfg): ?int {
    $r = ma_sftp(['df'], $cfg, 30);
    if ($r['rc'] !== 0) return null;
    foreach (preg_split('/\r?\n/', (string)$r['out']) ?: [] as $l) {
        if (preg_match('/^\s*(\d+)\s+(\d+)\s+(\d+)(\s+\d+)?\s+\d+%/', $l, $m)) return (int)$m[3] * 1024;
    }
    return null;
}
