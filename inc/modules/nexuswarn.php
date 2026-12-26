<?php
/**
 * Nexus-Warnliste (Crasher / Ripper / Troller) – gemeinsamer Speicher für freigeschaltete VRC-Nexus-Nutzer.
 *
 * Wer darf was:
 *  - Lesen & melden: nur mit gültigem NXK1-Freischalt-Schlüssel (Ed25519, vom Besitzer unterschrieben, an EINE VRChat-User-ID gebunden).
 *    Die Webseite prüft die Unterschrift selbst – ein Schlüssel lässt sich nicht fälschen oder auf eine andere ID umschreiben.
 *  - Sichtbar wird eine Warnung erst ab N unabhängigen Meldern (Standard 2, im Admin einstellbar).
 *  - Beweis ist Pflicht, Meldungen verfallen (Standard 6 Monate, höchstens 1 Jahr).
 *  - Betroffene können Einspruch einlegen (mit eigenem Schlüssel). Admin (Besitzerin + von ihr ernannte Moderatoren
 *    mit dem Recht „mod“ im Schlüssel, außerdem Webseiten-Admins): alles sehen, bearbeiten, löschen, Einsprüche bearbeiten,
 *    Schlüssel sperren. Jede Änderung landet im Protokoll.
 * Datensparsam: gespeichert werden nur User-IDs, Anzeigenamen, Grund, Notiz, Beweis-Text und Zeiten.
 * Tabellen liegen im Modul „vrchat“ (Migration 9 in inc/modules/vrchat.php).
 */

/** öffentliche Schlüssel des Besitzers (Ed25519, SPKI/DER base64) – dieselben wie in der App (backend/nsfw.js, TRUSTED) */
const NW_TRUSTED = [
    'MCowBQYDK2VwAyEAg3Ejm0ec/StudDQryGwNGNr55UKQT3EQYvdPhL3dvo4=',
];
/** öffentliche Server-Schlüssel (Ed25519, SPKI/DER base64), mit denen die Webseite Schlüssel ausstellt – dieselben wie in der App (backend/nsfw.js, SERVER_TRUSTED).
 *  Der aktuelle Server-Schlüssel (GN_NEXUS_LIC_KEY bzw. /etc/ghostnode/nexus-lic.key) gilt hier immer. Apps vertrauen ihm über das Zertifikat der Besitzerin
 *  (NXS1, inc/modules/nexuslic.php) – diese feste Liste ist nur eine zusätzliche Möglichkeit (z. B. frühere Schlüssel nach einem Wechsel). Schlüssel vom Server dürfen nie das Besitzer-Konto und nie „mod“ (Moderator) tragen. */
const NW_SERVER_TRUSTED = [];
/** SHA-256 der VRChat-User-ID des Besitzers (wie in der App) */
const NW_OWNER_HASH = '23e799d90cf62600203499e3f4d2712bb1a016e71dac64718b2c7d8267b2789e';
const NW_REASONS = ['crasher' => ['💥', 'Crasher'], 'ripper' => ['🏴‍☠️', 'Ripper'], 'troll' => ['🧌', 'Troll'], 'other' => ['⚠', 'Sonstiges']];
/** VRChat-User-ID: usr_<UUID> oder die kurze ID älterer Konten (10 Zeichen, z. B. 8JoV9XEdpo) */
const NW_UID = '/^(usr_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[0-9a-z]{10})$/i';

class NwError extends RuntimeException {}

function nw_db(): PDO { return db_get('vrchat'); }
/** einfache Bremse pro IP (Datei im gesperrten data/-Ordner, keine Datenbank-Schreiblast) */
function nw_rate_over(string $ip, int $max): bool {
    $dir = DATA_DIR . '/nexuswarn';
    if (!is_dir($dir)) { @mkdir($dir, 0700, true); @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n"); }
    $f = $dir . '/rate_' . substr(hash('sha256', 'nw|' . $ip), 0, 16) . '.php';
    $h = @fopen($f, 'c+');
    if (!$h) return false;
    flock($h, LOCK_EX);
    $raw = (string)stream_get_contents($h);
    $d = json_decode((string)preg_replace('/^<\?php[^\n]*\n/', '', $raw), true) ?: [];
    $m = (int)floor(time() / 60);
    if (($d['m'] ?? 0) !== $m) $d = ['m' => $m, 'n' => 0];
    $over = ++$d['n'] > $max;
    ftruncate($h, 0); rewind($h); fwrite($h, "<?php http_response_code(404); exit; ?>\n" . json_encode($d)); flock($h, LOCK_UN); fclose($h);
    if (mt_rand(1, 300) === 1) foreach (glob($dir . '/rate_*.php') ?: [] as $x) if (time() - (int)@filemtime($x) > 86400) @unlink($x);
    return $over;
}
/** vertrauenswürdige Schlüssel – zum Testen kann der Server per Umgebungsvariable einen zusätzlichen bekommen (nie über das Netz) */
function nw_trusted(): array { $t = NW_TRUSTED; $x = (string)getenv('NEXUS_WARN_TEST_PUBKEY'); if ($x !== '') $t[] = $x; return $t; }
/** SPKI-Kopf für Ed25519 (wie Node/Electron „spki“/„der“) */
const NW_SPKI_ED25519 = '302a300506032b6570032100';
/**
 * Geheimer Server-Schlüssel (32-Byte-Seed, base64) – nur aus der Server-Umgebung: GN_NEXUS_LIC_KEY oder Datei (GN_NEXUS_LIC_KEY_FILE,
 * Standard /etc/ghostnode/nexus-lic.key, angelegt von „ghostnode update“). Nie im Git, nie in der Datenbank, nie in einer Antwort.
 */
function nw_server_seed(): string {
    $raw = trim((string)getenv('GN_NEXUS_LIC_KEY'));
    if ($raw === '') {
        $f = (string)getenv('GN_NEXUS_LIC_KEY_FILE');
        if ($f === '') $f = '/etc/ghostnode/nexus-lic.key';
        $raw = @is_readable($f) ? trim((string)@file_get_contents($f, false, null, 0, 512)) : '';
    }
    if ($raw === '' || !function_exists('sodium_crypto_sign_seed_keypair')) return '';
    $bin = base64_decode($raw, true);
    if ($bin === false) return '';
    if (strlen($bin) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) $bin = substr($bin, 0, SODIUM_CRYPTO_SIGN_SEEDBYTES);   // auch ein kompletter geheimer Schlüssel geht
    return strlen($bin) === SODIUM_CRYPTO_SIGN_SEEDBYTES ? $bin : '';
}
/** öffentlicher Teil des aktuellen Server-Schlüssels (SPKI base64) oder '' */
function nw_server_pub(): string {
    $seed = nw_server_seed();
    if ($seed === '') return '';
    return base64_encode(hex2bin(NW_SPKI_ED25519) . sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));
}
/** vertrauenswürdige Server-Schlüssel: angeheftete Liste + aktueller Schlüssel */
function nw_server_keys(): array { $l = NW_SERVER_TRUSTED; $p = nw_server_pub(); if ($p !== '') $l[] = $p; return array_values(array_unique($l)); }
function nw_b64u(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true); }
function nw_cut(string $s, int $n): string { return mb_substr(trim(str_replace("\r", '', $s)), 0, $n); }
function nw_min(): int { return max(1, min(10, (int)setting('nexuswarn_min', '2'))); }
function nw_revoked(): array { return array_values(array_filter(explode(',', setting('nexuswarn_revoked', '')))); }
function nw_is_owner(string $uid): bool {
    if (function_exists('nx_cid_norm') && function_exists('gid_pub_ok') && gid_pub_ok(strtolower(trim($uid)))) $uid = nx_cid_norm($uid);   // öffentliche GhostID-Kennung → gn_<Konto> (Schutz unabhängig vom Aufrufer)
    if (hash_equals(NW_OWNER_HASH, hash('sha256', $uid))) return true;
    // GhostID der Besitzerin (gn_<Webseiten-Konto>): nur das Konto der Besitzerin (auth_owner_id), nie Superuser/RootAdmin/andere Admins.
    // $uid kommt von den Aufrufern aus verifizierten Quellen (Token/Sitzung) bzw. wird zum Schutz geprüft; hier wird nichts vom Client geglaubt.
    if (preg_match('/^gn_([1-9][0-9]{0,9})$/', $uid, $m) && function_exists('auth_owner_id')) {
        if (!isset($GLOBALS['__nw_owner_uid'])) { try { $GLOBALS['__nw_owner_uid'] = auth_owner_id(); } catch (Throwable $e) { return false; } }
        return (int)$GLOBALS['__nw_owner_uid'] > 0 && (int)$m[1] === (int)$GLOBALS['__nw_owner_uid'];
    }
    return false;
}

/**
 * NXK1-Schlüssel prüfen → ['uid' => …, 'admin' => bool, 'kid' => …]
 * Der Besitzer schickt einen kurzlebigen, selbst unterschriebenen Schlüssel für die eigene ID (nur er hat den privaten Schlüssel).
 */
function nw_auth(string $token): array {
    if (!function_exists('sodium_crypto_sign_verify_detached')) throw new NwError('Auf dem Server fehlt die PHP-Erweiterung „sodium“.');
    if (!preg_match('/^NXK1\.([\w-]+)\.([\w-]+)$/', trim($token), $m)) throw new NwError('Kein gültiger VRC-Nexus-Freischalt-Schlüssel.');
    $sig = nw_b64u($m[2]);
    $by = '';   // owner = Schlüssel der Besitzerin (App), server = Server-Schlüssel der Webseite
    if (strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES) foreach (['owner' => nw_trusted(), 'server' => nw_server_keys()] as $kind => $list) {
        foreach ($list as $spki) {
            $pk = substr((string)base64_decode($spki), -SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
            if (strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) continue;
            try { $ok = sodium_crypto_sign_verify_detached($sig, $m[1], $pk); } catch (Throwable $e) { $ok = false; }
            if ($ok) { $by = $kind; break 2; }
        }
    }
    if ($by === '') throw new NwError('Unterschrift des Schlüssels ungültig.');
    $p = json_decode(nw_b64u($m[1]), true);
    if (!is_array($p) || !preg_match(NW_UID, (string)($p['uid'] ?? ''))) throw new NwError('Schlüssel beschädigt.');
    if (!empty($p['exp']) && (int)$p['exp'] < time()) throw new NwError('Der Schlüssel ist abgelaufen.');
    $kid = (string)($p['id'] ?? '');
    if ($kid !== '' && in_array($kid, nw_revoked(), true)) throw new NwError('Der Schlüssel wurde gesperrt.');
    $uid = strtolower((string)$p['uid']);
    $uids = [$uid];   // 3.4.2: je Schlüssel genau ein Konto (kein Multiaccount-Schlüssel)
    $f = is_array($p['f'] ?? null) ? $p['f'] : [];
    // Server-Schlüssel: nie für das Besitzer-Konto, nie mit Moderator-Rechten (die vergibt nur die Besitzerin in der App)
    if ($by === 'server' && (nw_is_owner($uid) || in_array('mod', $f, true))) throw new NwError('Unterschrift des Schlüssels ungültig.');
    // Admin = Besitzerin oder Schlüssel mit dem Recht „mod“ (Moderator) (vergibt nur die Besitzerin im Admin-Bereich der App)
    return ['uid' => $uid, 'uids' => $uids, 'admin' => nw_is_owner($uid) || in_array('mod', $f, true), 'owner' => nw_is_owner($uid), 'kid' => $kid, 'by' => $by];
}

function nw_log(string $actor, string $action, string $target = '', string $detail = ''): void {
    nw_db()->prepare('INSERT INTO warn_log (ts, actor, action, target, detail) VALUES (?, ?, ?, ?, ?)')->execute([time(), $actor, $action, $target, nw_cut($detail, 300)]);
}
/**
 * 9.9: Mod-Meldung in den Protokoll-Bereich „🚩 Warnliste & Mod-Meldungen“ (Zentrale → Protokoll → Discord: Kanal je Bereich, z. B. der
 * Mod-Kanal). Datensparsam: nie Melder, nie Beweis, nie Einspruchs-Text – nur Ziel (ID + Anzeigename), Grund und Anzahl.
 * Einzelne Meldungen unter der Sichtbarkeits-Grenze werden nie gesendet (sie sind ja auch in der App noch unsichtbar).
 */
function nw_notify(string $action, string $target, string $detail = '', string $level = 'info', bool $audit = false): void {
    try {
        require_once APP_ROOT . '/inc/core/logs.php';
        $o = ['actor' => 'Nexus-Warnliste', 'target' => $target, 'detail' => $detail, 'level' => $level];
        if ($audit) log_record('warnliste', $action, $o); else log_event('warnliste', $action, $o);
    } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
}
/** Anzeigename aus einer Meldung für Discord entschärfen: keine Links, kein Markdown, keine Erwähnungen, kurz */
function nw_safe_name(string $n): string {
    $n = preg_replace('~(https?://|www\.)\S*~iu', '', $n) ?? '';
    $n = preg_replace('/[\x00-\x1F\x7F*_~`|\[\]()<>#@!\\\\]+/u', ' ', $n) ?? '';
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $n) ?? ''), 0, 40);
}
function nw_target_label(string $target): string {
    $st = nw_db()->prepare("SELECT target_name FROM warn_reports WHERE target = ? AND target_name <> '' ORDER BY updated DESC LIMIT 1"); $st->execute([$target]);
    $n = nw_safe_name((string)$st->fetchColumn()); $st->closeCursor();
    return ($n !== '' ? $n . ' · ' : '') . $target;
}
function nw_reporters(string $target): int {
    $st = nw_db()->prepare('SELECT COUNT(*) FROM warn_reports WHERE target = ? AND expires >= ?'); $st->execute([$target, time()]);
    $n = (int)$st->fetchColumn(); $st->closeCursor();
    return $n;
}
function nw_cleanup(): void {
    $db = nw_db();
    $db->prepare('DELETE FROM warn_reports WHERE expires < ?')->execute([time()]);
    $db->prepare('DELETE FROM warn_log WHERE ts < ?')->execute([time() - 400 * 86400]);
}

/** sichtbare Warnungen (ab N Meldern) – ohne Melder und ohne Beweise */
function nw_list(string $me = ''): array {
    $rows = nw_db()->query('SELECT target, target_name, reporter, reason, created, updated FROM warn_reports WHERE expires >= ' . time() . ' ORDER BY updated DESC')->fetchAll(PDO::FETCH_ASSOC);
    $by = [];
    foreach ($rows as $r) {
        $t = $r['target'];
        $e = $by[$t] ?? ['id' => $t, 'name' => '', 'count' => 0, 'reasons' => [], 'first' => PHP_INT_MAX, 'last' => 0, 'mine' => false];
        if ($e['name'] === '' && $r['target_name'] !== '') $e['name'] = $r['target_name'];
        $e['count']++;
        $e['reasons'][$r['reason']] = ($e['reasons'][$r['reason']] ?? 0) + 1;
        $e['first'] = min($e['first'], (int)$r['created']);
        $e['last'] = max($e['last'], (int)$r['updated']);
        if ($me !== '' && $r['reporter'] === $me) $e['mine'] = true;
        $by[$t] = $e;
    }
    $min = nw_min();
    $out = [];
    foreach ($by as $e) {
        if ($e['count'] < $min) continue;
        arsort($e['reasons']);
        $e['reason'] = (string)array_key_first($e['reasons']);
        $out[] = $e;
    }
    return $out;
}
function nw_mine(string $me): array {
    $st = nw_db()->prepare('SELECT target, target_name, reason, note, evidence, created, expires FROM warn_reports WHERE reporter = ? AND expires >= ? ORDER BY updated DESC');
    $st->execute([$me, time()]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function nw_report(array $who, array $in): array {
    $target = strtolower(trim((string)($in['target'] ?? '')));
    if (!preg_match(NW_UID, $target)) throw new NwError('Ungültige VRChat-User-ID.');
    if ($target === $who['uid']) throw new NwError('Dich selbst kannst du nicht melden.');
    $reason = (string)($in['reason'] ?? '');
    if (!isset(NW_REASONS[$reason])) throw new NwError('Unbekannter Grund.');
    $evidence = nw_cut((string)($in['evidence'] ?? ''), 1000);
    if ($evidence === '') throw new NwError('Ein Beweis ist Pflicht (Screenshot-Pfad oder Spiel-Log-Zeile).');
    $days = max(1, min(365, (int)($in['days'] ?? 182)));
    $db = nw_db();
    $n = $db->prepare('SELECT COUNT(*) FROM warn_reports WHERE reporter = ? AND created > ?');
    $n->execute([$who['uid'], time() - 86400]);
    if ((int)$n->fetchColumn() >= 30 && !$who['admin']) throw new NwError('Zu viele Meldungen heute – bitte morgen weiter.');
    $vals = [nw_cut((string)($in['name'] ?? ''), 60), nw_cut((string)($in['reporter_name'] ?? ''), 60), $reason, nw_cut((string)($in['note'] ?? ''), 500), $evidence, time(), time() + $days * 86400];
    $ex = $db->prepare('SELECT id FROM warn_reports WHERE target = ? AND reporter = ?');
    $ex->execute([$target, $who['uid']]);
    if ($id = $ex->fetchColumn()) {
        $db->prepare('UPDATE warn_reports SET target_name = ?, reporter_name = ?, reason = ?, note = ?, evidence = ?, updated = ?, expires = ? WHERE id = ?')->execute(array_merge($vals, [(int)$id]));
        nw_log($who['uid'], 'Meldung geändert', $target, $reason);
    } else {
        $db->prepare('INSERT INTO warn_reports (target_name, reporter_name, reason, note, evidence, updated, expires, target, reporter, created) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(array_merge($vals, [$target, $who['uid'], time()]));
        nw_log($who['uid'], 'Gemeldet', $target, $reason);
        $cnt = nw_reporters($target); $min = nw_min();
        if ($cnt === $min) nw_notify('Warnliste: Warnung ist jetzt sichtbar', nw_target_label($target), (NW_REASONS[$reason][0] ?? '') . ' ' . (NW_REASONS[$reason][1] ?? $reason) . ' · ' . $cnt . ' unabhängige Melder', 'warn');
        elseif ($cnt > $min) nw_notify('Warnliste: weitere Meldung', nw_target_label($target), (NW_REASONS[$reason][1] ?? $reason) . ' · jetzt ' . $cnt . ' Melder');
    }
    return ['ok' => true, 'msg' => 'Meldung gespeichert.'];
}
function nw_withdraw(array $who, string $target): array {
    $st = nw_db()->prepare('DELETE FROM warn_reports WHERE target = ? AND reporter = ?');
    $st->execute([strtolower($target), $who['uid']]);
    if ($st->rowCount()) nw_log($who['uid'], 'Meldung zurückgezogen', strtolower($target));
    return ['ok' => true, 'msg' => 'Meldung zurückgezogen.'];
}
function nw_appeal(array $who, string $text): array {
    $text = nw_cut($text, 1000);
    if (mb_strlen($text) < 10) throw new NwError('Bitte kurz begründen (mindestens 10 Zeichen).');
    $db = nw_db();
    $st = $db->prepare("SELECT COUNT(*) FROM warn_appeals WHERE target = ? AND status = 'open'");
    $st->execute([$who['uid']]);
    if ((int)$st->fetchColumn() > 0) throw new NwError('Es gibt schon einen offenen Einspruch von dir.');
    $db->prepare("INSERT INTO warn_appeals (target, text, created, status, answer, closed) VALUES (?, ?, ?, 'open', '', 0)")->execute([$who['uid'], $text, time()]);
    nw_log($who['uid'], 'Einspruch eingelegt', $who['uid']);
    nw_notify('Warnliste: neuer Einspruch', nw_target_label($who['uid']), 'bitte in der Zentrale prüfen', 'warn');
    return ['ok' => true, 'msg' => 'Einspruch eingereicht – der Admin sieht ihn sich an.'];
}
/** Status für die eigene ID (bin ich gelistet? offener Einspruch?) */
function nw_me(array $who): array {
    $db = nw_db();
    $st = $db->prepare('SELECT COUNT(*) FROM warn_reports WHERE target = ? AND expires >= ?');
    $st->execute([$who['uid'], time()]);
    $n = (int)$st->fetchColumn();
    $a = $db->prepare('SELECT status, answer, created FROM warn_appeals WHERE target = ? ORDER BY id DESC LIMIT 1');
    $a->execute([$who['uid']]);
    return ['listed' => $n >= nw_min(), 'appeal' => $a->fetch(PDO::FETCH_ASSOC) ?: null];
}

// ---------- Admin ----------
/** $m18 = wirksamer 18+-Moderator (nur die Webseite kann das feststellen); sonst fehlen Protokollzeilen mit 18+-Bezug */
function nw_admin_data(bool $m18 = false): array {
    require_once __DIR__ . '/nexuscomm.php';
    $db = nw_db();
    $log = $db->query('SELECT * FROM warn_log ORDER BY id DESC LIMIT ' . ($m18 ? 300 : 900))->fetchAll(PDO::FETCH_ASSOC);
    require_once __DIR__ . '/nexuscomm.php';
    if (!$m18) $log = array_slice(nc_log_sfw($log), 0, 300);
    $log = nc_log_own($log, ['vrc_id' => '']);
    return [
        'min' => nw_min(), 'revoked' => nw_revoked(), 'reasons' => NW_REASONS,
        'reports' => $db->query('SELECT * FROM warn_reports ORDER BY target, updated DESC')->fetchAll(PDO::FETCH_ASSOC),
        'appeals' => $db->query('SELECT * FROM warn_appeals ORDER BY (status = \'open\') DESC, id DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC),
        'log' => nc_log_foreign(['vrc_id' => ''], $log),   // ohne Zeilen zu eigenen gemeldeten Beiträgen
    ];
}
function nw_admin(string $actor, string $a, array $in): array {
    $db = nw_db();
    switch ($a) {
        case 'admin_list': $d = nw_admin_data(); $d['log'] = nc_log_foreign(['vrc_id' => $actor], $d['log']); return $d;
        case 'admin_update': {
            $id = (int)($in['id'] ?? 0);
            $reason = (string)($in['reason'] ?? '');
            if (!isset(NW_REASONS[$reason])) throw new NwError('Unbekannter Grund.');
            $days = (int)($in['days'] ?? 0);
            $db->prepare('UPDATE warn_reports SET reason = ?, note = ?, evidence = ?, target_name = ?, updated = ?' . ($days > 0 ? ', expires = ' . (time() + min(365, $days) * 86400) : '') . ' WHERE id = ?')
                ->execute([$reason, nw_cut((string)($in['note'] ?? ''), 500), nw_cut((string)($in['evidence'] ?? ''), 1000), nw_cut((string)($in['name'] ?? ''), 60), time(), $id]);
            nw_log($actor, 'Admin: Meldung bearbeitet', '', '#' . $id);
            return ['ok' => true, 'msg' => 'Gespeichert.'];
        }
        case 'admin_delete': {
            $id = (int)($in['id'] ?? 0);
            $t = $db->prepare('SELECT target FROM warn_reports WHERE id = ?'); $t->execute([$id]);
            $db->prepare('DELETE FROM warn_reports WHERE id = ?')->execute([$id]);
            $tg = (string)$t->fetchColumn();
            nw_log($actor, 'Admin: Meldung gelöscht', $tg, '#' . $id);
            nw_notify('Warnliste: Meldung gelöscht (Admin)', $tg, 'von ' . nw_cut($actor, 60), 'info', true);
            return ['ok' => true, 'msg' => 'Meldung gelöscht.'];
        }
        case 'admin_clear': {
            $target = strtolower((string)($in['target'] ?? ''));
            if (!preg_match(NW_UID, $target)) throw new NwError('Ungültige VRChat-User-ID.');
            $db->prepare('DELETE FROM warn_reports WHERE target = ?')->execute([$target]);
            nw_log($actor, 'Admin: alle Meldungen gelöscht', $target);
            nw_notify('Warnliste: alle Meldungen gelöscht (Admin)', $target, 'von ' . nw_cut($actor, 60), 'info', true);
            return ['ok' => true, 'msg' => 'Alle Meldungen zu dieser Person gelöscht.'];
        }
        case 'admin_appeal': {
            $id = (int)($in['id'] ?? 0);
            $accept = !empty($in['accept']);
            $t = $db->prepare('SELECT target FROM warn_appeals WHERE id = ?'); $t->execute([$id]);
            $target = (string)$t->fetchColumn();
            if ($target === '') throw new NwError('Einspruch nicht gefunden.');
            $db->prepare('UPDATE warn_appeals SET status = ?, answer = ?, closed = ? WHERE id = ?')->execute([$accept ? 'accepted' : 'rejected', nw_cut((string)($in['answer'] ?? ''), 500), time(), $id]);
            if ($accept) $db->prepare('DELETE FROM warn_reports WHERE target = ?')->execute([$target]);
            nw_log($actor, $accept ? 'Admin: Einspruch angenommen (Meldungen gelöscht)' : 'Admin: Einspruch abgelehnt', $target, '#' . $id);
            nw_notify($accept ? 'Warnliste: Einspruch angenommen' : 'Warnliste: Einspruch abgelehnt', $target, 'von ' . nw_cut($actor, 60), 'info', true);
            return ['ok' => true, 'msg' => $accept ? 'Einspruch angenommen – Meldungen gelöscht.' : 'Einspruch abgelehnt.'];
        }
        case 'admin_settings': {
            if (isset($in['min'])) set_setting('nexuswarn_min', (string)max(1, min(10, (int)$in['min'])));
            if (isset($in['revoked'])) {
                $ids = array_map(fn($x) => preg_replace('/[^0-9a-f]/', '', strtolower(trim($x))), explode(',', (string)$in['revoked']));
                set_setting('nexuswarn_revoked', implode(',', array_slice(array_values(array_unique(array_filter($ids))), 0, 500)));
            }
            nw_log($actor, 'Admin: Einstellungen', '', 'min=' . nw_min());
            return ['ok' => true, 'msg' => 'Gespeichert.', 'min' => nw_min(), 'revoked' => nw_revoked()];
        }
    }
    throw new NwError('Unbekannte Aktion.');
}
