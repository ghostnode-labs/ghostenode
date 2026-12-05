<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale – Bereich „🌐 DNS“: eigene Nameserver (ns1 = GhostNode-Server, ns2 = zweiter Server) wie „ghostnode dns …“ im Terminal.
 *   • Stand: Knot läuft?, ns1/ns2 (Namen, Adressen), Serial je Zone auf ns1 und ns2 (gleich?), Kopplung, DNSSEC mit DS-Eintrag
 *   • Zonen anlegen/entfernen, Einträge je Zone (anlegen, ändern, löschen – Prüfung je Typ hier, im Agent und im Root-Script)
 *   • Übernahme der aktuell öffentlichen Einträge (Vorschau → aktivieren), Import einer Zonendatei (Upload), Prüfung mit Registrar-Schritten
 *   • Externe Sekundär-Nameserver (z. B. die des Hosters): eintragen/entfernen (Aufträge dns_ext_add/dns_ext_del, nur Superuser),
 *     Serial-Stand je Zone; der TSIG-Schlüssel für den Anbieter liegt nur auf dem Server (Datei 0600), nie hier
 * Die Webseite führt nie selbst etwas als root aus: jede Änderung ist ein Auftrag an den Server-Agent (sv_request – Superuser,
 * ggf. Passwort + 2FA und Server-Code, Protokoll), den das Root-Script mit denselben Funktionen wie im Terminal ausführt.
 * Der Stand kommt aus status.json → „dns“ (vom Root-Script ohne Schlüssel geschrieben). Der TSIG-Schlüssel erscheint hier nie.
 * Recht: system.manage (wie alle Server-Bereiche). Eigene Umsetzung für GhostNode.
 */

const DNS_ADMIN_TABS = ['dns' => ['🌐', 'DNS', 'system.manage']];
const DNS_ADMIN_ACTIONS = ['dns_do' => 'system.manage', 'dns_upload' => 'system.manage'];
/** Agent-Aufträge dieses Bereichs (Form der Argumente: sv_dns_arg_ok – gleich im Agent und im Root-Script) */
const SV_DNS_ACTIONS = ['dns_export', 'dns_sync', 'dns_zone_add', 'dns_zone_del', 'dns_check', 'dns_takeover', 'dns_takeover_on', 'dns_dnssec', 'dns_import', 'dns_rr_add', 'dns_rr_del', 'dns_rr_edit',
    'dns_ext_add', 'dns_ext_del'];
const DNS_EXT_MAX = 6;   // wie im Root-Script
const DNS_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'TXT', 'SRV', 'CAA', 'NS'];
const DNS_TYPE_HINTS = ['A' => '192.0.2.10', 'AAAA' => '2001:db8::10', 'CNAME' => '@ oder www oder ziel.example.org.', 'MX' => '10 mail.example.org.',
    'TXT' => 'v=spf1 mx -all', 'SRV' => '0 5 25565 ziel.example.org.', 'CAA' => '0 issue letsencrypt.org', 'NS' => 'ns.anderer-anbieter.example. (nur Unternamen)'];
const DNS_LABEL_RX = '[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?';
const DNS_UPLOAD_MAX = 262144;   // 256 KB – wie im Root-Script
const DNS_ARG_MAX = 1100;        // Agent nimmt höchstens 1200 Zeichen Argument

function sv_dns_dom_ok(string $d): bool { return strlen($d) <= 200 && (bool)preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $d); }
function sv_dns_name_ok(string $n): bool { return strlen($n) <= 253 && (bool)preg_match('/^(?:@|\*|(?:\*\.)?' . DNS_LABEL_RX . '(?:\.' . DNS_LABEL_RX . ')*)$/', $n); }
/** Ziel (CNAME/MX/SRV/NS): „@“, relativer Name oder voller Name mit Punkt am Ende */
function sv_dns_target_ok(string $t): bool { return $t === '@' || (strlen($t) <= 253 && (bool)preg_match('/^' . DNS_LABEL_RX . '(?:\.' . DNS_LABEL_RX . ')*\.?$/', $t)); }
function sv_dns_ttl_ok(string $t): bool { return (bool)preg_match('/^[1-9][0-9]{1,5}$/', $t) && (int)$t >= 60 && (int)$t <= 604800; }
/** Zeichen, die überall erlaubt sind (Agent-Form): druckbares ASCII ohne " \ |, nicht mit „-“ am Anfang, ohne Rand-Leerzeichen */
function sv_dns_val_chars_ok(string $v): bool { return $v !== '' && strlen($v) <= 2048 && $v[0] !== '-' && trim($v) === $v && (bool)preg_match('/^[\x20\x21\x23-\x5b\x5d-\x7b\x7d\x7e]+$/', $v); }
/** Wert je Typ prüfen → Grund oder '' */
function sv_dns_value_why(string $type, string $v): string {
    if (!sv_dns_val_chars_ok($v)) return 'Nur druckbare Zeichen ohne " \\ | (nicht mit „-“ beginnend).';
    $num = fn($x, $max = 65535) => (bool)preg_match('/^(0|[1-9][0-9]{0,4})$/', $x) && (int)$x <= $max;
    $p = explode(' ', $v);
    switch ($type) {
        case 'A': return filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && preg_match('/^(0|[1-9][0-9]{0,2})(\.(0|[1-9][0-9]{0,2})){3}$/', $v) ? '' : 'Keine IPv4-Adresse.';
        case 'AAAA': return preg_match('/^[0-9a-fA-F:]{2,39}$/', $v) && filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '' : 'Keine IPv6-Adresse.';
        case 'CNAME': case 'NS': return sv_dns_target_ok(strtolower($v)) ? '' : 'Ziel: Name (z. B. www) oder voller Name mit Punkt am Ende.';
        case 'MX': return count($p) === 2 && $num($p[0]) && sv_dns_target_ok(strtolower($p[1])) ? '' : 'MX: PRIORITÄT ZIEL (z. B. 10 mail.example.org.).';
        case 'SRV': return count($p) === 4 && $num($p[0]) && $num($p[1]) && $num($p[2]) && sv_dns_target_ok(strtolower($p[3])) ? '' : 'SRV: PRIORITÄT GEWICHT PORT ZIEL.';
        case 'TXT': return strlen($v) <= 1000 ? '' : 'TXT: höchstens 1000 Zeichen über die Zentrale (längere im Terminal).';
        case 'CAA': return count($p) === 3 && in_array($p[0], ['0', '128'], true) && in_array($p[1], ['issue', 'issuewild', 'iodef'], true) && preg_match('#^[A-Za-z0-9.:/;=_@+-]{1,200}$#', $p[2]) ? '' : 'CAA: 0 issue|issuewild|iodef WERT.';
    }
    return 'Typ nicht erlaubt.';
}
/** 1–4 IP-Adressen durch Komma (IPv4 ohne führende Nullen, IPv6 klein in Kurzform), keine Netze, nicht 0.0.0.0/::, keine Doppelten – wie dns_ips_ok im Agent */
function sv_dns_ips_ok(string $s): bool {
    $p = explode(',', $s);
    if (count($p) < 1 || count($p) > 4 || count(array_unique($p)) !== count($p)) return false;
    foreach ($p as $x) {
        if (preg_match('/^(0|[1-9][0-9]{0,2})(\.(0|[1-9][0-9]{0,2})){3}$/', $x)) { if (!filter_var($x, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || $x === '0.0.0.0') return false; continue; }
        if (!preg_match('/^[0-9a-f:]{2,39}$/', $x) || !str_contains($x, ':') || !filter_var($x, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) return false;
        $bin = @inet_pton($x);
        if ($bin === false || $bin === str_repeat("\0", 16) || inet_ntop($bin) !== $x) return false;
    }
    return true;
}
/** Adressen aus dem Formular (Komma/Leerzeichen getrennt) → „a,b“ einheitlich oder null */
function sv_dns_ips_norm(string $s): ?string {
    $o = [];
    foreach (preg_split('/[\s,;]+/', trim($s), -1, PREG_SPLIT_NO_EMPTY) as $x) {
        $x = strtolower($x);
        if (str_contains($x, ':') && filter_var($x, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && ($b = @inet_pton($x)) !== false) $x = (string)inet_ntop($b);
        $o[$x] = true;
    }
    $r = implode(',', array_keys($o));
    return $o && sv_dns_ips_ok($r) ? $r : null;
}
/** Argument eines DNS-Auftrags gültig? (gleiche Form wie dns_action im Agent) */
function sv_dns_arg_ok(string $action, string $arg): bool {
    if (strlen($arg) > DNS_ARG_MAX) return false;
    if (in_array($action, ['dns_export', 'dns_sync'], true)) return $arg === '';
    if (in_array($action, ['dns_rr_add', 'dns_rr_del', 'dns_rr_edit'], true)) {
        $p = explode('|', $arg);
        if (count($p) < 4 || !sv_dns_dom_ok($p[0]) || !sv_dns_name_ok($p[1]) || !in_array($p[2], DNS_TYPES, true)) return false;
        if ($action === 'dns_rr_add') return count($p) === 5 && sv_dns_ttl_ok($p[3]) && sv_dns_val_chars_ok($p[4]);
        if ($action === 'dns_rr_del') return count($p) === 4 && ($p[3] === '' || sv_dns_val_chars_ok($p[3]));
        return count($p) === 6 && sv_dns_val_chars_ok($p[3]) && sv_dns_ttl_ok($p[4]) && sv_dns_val_chars_ok($p[5]);
    }
    $p = explode(' ', $arg);
    if (!sv_dns_dom_ok($p[0])) return false;
    switch ($action) {
        case 'dns_zone_add': return count($p) === 1 || (count($p) === 2 && in_array($p[1], ['ghostnode', 'leer'], true));
        case 'dns_zone_del': case 'dns_check': case 'dns_takeover_on': return count($p) === 1;
        case 'dns_dnssec': return count($p) === 2 && in_array($p[1], ['an', 'aus', 'status'], true);
        case 'dns_takeover':
            if (count($p) === 1) return true;
            if (count($p) !== 2) return false;
            $n = array_filter(explode(',', $p[1]), 'strlen');
            return count($n) >= 1 && count($n) <= 40 && !in_array(false, array_map(fn($x) => sv_dns_name_ok($x) && $x !== '@' && $x !== '*', $n), true);
        case 'dns_import': return count($p) === 2 && (bool)preg_match('/^[0-9a-f]{16}$/', $p[1]);
        case 'dns_ext_add': return (count($p) === 3 || count($p) === 4) && sv_dns_ips_ok($p[1]) && in_array($p[2], ['tsig', 'ohne'], true) && (count($p) === 3 || sv_dns_ips_ok($p[3]));
        case 'dns_ext_del': return count($p) === 1;
    }
    return false;
}
/** Name aus dem Formular → relativ zur Zone („www.example.org“ → „www“, leer/Domain → „@“) oder null */
function sv_dns_name_rel(string $n, string $d): ?string {
    $n = strtolower(trim($n));
    if ($n === '' || $n === '@' || $n === $d || $n === $d . '.') return '@';
    if (str_ends_with($n, '.' . $d . '.')) $n = substr($n, 0, -strlen($d) - 2);
    elseif (str_ends_with($n, '.' . $d)) $n = substr($n, 0, -strlen($d) - 1);
    if (str_ends_with($n, '.')) return null;
    return sv_dns_name_ok($n) ? $n : null;
}
/** Wert aus dem Formular vereinheitlichen (Leerraum, Kleinschreibung bei Namen, TXT ohne Anführungszeichen) */
function sv_dns_value_norm(string $type, string $v): string {
    $v = trim(preg_replace('/[ \t]+/', ' ', $v));
    if ($type === 'TXT' && strlen($v) >= 2 && $v[0] === '"' && substr($v, -1) === '"') $v = str_replace('" "', '', substr($v, 1, -1));
    if (in_array($type, ['CNAME', 'NS', 'MX', 'SRV', 'AAAA'], true)) $v = strtolower($v);
    if ($type === 'CAA') $v = str_replace('"', '', $v);
    return $v;
}

// ---------------------------------------------------------------- Stand
/** Stand der Nameserver aus dem Agent-Status oder null */
function dns_state(?array $s = null): ?array {
    $s = $s ?? sv_status();
    $d = $s['dns'] ?? null;
    return is_array($d) && in_array($d['role'] ?? '', ['primaer', 'sekundaer'], true) ? $d : null;
}
/** externe Sekundär-Nameserver (geprüft) → [name => ['ips' => [], 'xfr' => [], 'tsig' => bool]] */
function dns_externals(?array $st): array {
    $o = [];
    foreach (array_slice((array)($st['extern'] ?? []), 0, DNS_EXT_MAX) as $x) {
        if (!is_array($x) || !sv_dns_dom_ok((string)($x['name'] ?? ''))) continue;
        $ips = array_values(array_filter(array_map('strval', (array)($x['ips'] ?? [])), fn($i) => sv_dns_ips_ok($i)));
        $xfr = array_values(array_filter(array_map('strval', (array)($x['xfr'] ?? [])), fn($i) => sv_dns_ips_ok($i)));
        $o[(string)$x['name']] = ['ips' => array_slice($ips, 0, 4), 'xfr' => array_slice($xfr, 0, 4), 'tsig' => !empty($x['tsig'])];
    }
    return $o;
}
/** NS-Satz der Zonen (vom Server) – Rückfall: ns1/ns2 */
function dns_ns_set(array $st): array {
    $o = array_values(array_filter(array_map('strval', array_slice((array)($st['ns_set'] ?? []), 0, 12)), 'sv_dns_dom_ok'));
    return $o ?: array_values(array_filter([(string)($st['ns1'] ?? ''), (string)($st['ns2'] ?? '')], 'sv_dns_dom_ok'));
}
/** Stand eines externen NS für eine Zone → [CSS-Klasse, Text] */
function dns_ext_badge(string $v, string $serial): array {
    if (preg_match('/^[0-9]{1,10}$/', $v)) return $v === $serial ? ['sv-ok', '✔ ' . $v] : ['sv-warn', '⚠ ' . $v . ' (nicht synchron)'];
    if (str_starts_with($v, 'lehnt ab')) return ['sv-bad', '✖ ' . $v];
    if ($v === 'keine Antwort') return ['sv-bad', '✖ keine Antwort'];
    return ['muted', '–'];
}
/** Zonen (geprüfte Namen) → [domain => zone] */
function dns_zones(?array $st): array {
    $o = [];
    foreach (array_slice((array)($st['zones'] ?? []), 0, 200) as $z) if (is_array($z) && sv_dns_dom_ok((string)($z['domain'] ?? ''))) $o[(string)$z['domain']] = $z;
    return $o;
}
function dns_preview_for(?array $st, string $d): ?array {
    $z = dns_zones($st)[$d] ?? null;
    if ($z && is_array($z['preview'] ?? null)) return $z['preview'];
    foreach ((array)($st['previews'] ?? []) as $p) if (is_array($p) && ($p['domain'] ?? '') === $d) return $p;
    return null;
}

// ---------------------------------------------------------------- POST
function admin_dns_post(string $act, array $in): string {
    $u = current_user();
    if (!$u || !empty($u['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    if (!sv_is_superuser($u)) throw new InvalidArgumentException('Nur Superuser dürfen Server-Aufträge geben – auf dem Server: ghostnode superuser @' . (string)$u['username']);
    $st = dns_state();
    if (!$st || ($st['role'] ?? '') !== 'primaer') throw new InvalidArgumentException('Die eigenen Nameserver sind auf diesem Server nicht eingerichtet (auf dem Server: ghostnode dns install).');
    $zones = dns_zones($st);
    $otp = (string)($in['otp'] ?? '');
    $d = strtolower(trim((string)($in['domain'] ?? '')));
    $reject = function (string $why) use ($d) { audit('DNS: Auftrag abgelehnt', mb_substr(($d !== '' ? $d . ': ' : '') . $why, 0, 200), 'security'); throw new InvalidArgumentException($why); };
    if ($act === 'dns_upload') return dns_upload($d, $otp, $reject);
    if ($act !== 'dns_do') throw new InvalidArgumentException('Unbekannte Aktion.');
    $do = (string)($in['do'] ?? '');
    if (in_array($do, ['export', 'sync'], true)) return sv_request('dns_' . $do, '', $otp);
    if ($do === 'ext_add' || $do === 'ext_del') return dns_ext_post($do, $in, $st, $otp, $reject);
    if (!sv_dns_dom_ok($d)) $reject('Ungültige Domain.');
    $needZone = !in_array($do, ['zone_add', 'takeover', 'takeover_on'], true);
    if ($needZone && !isset($zones[$d])) $reject('Diese Zone gibt es auf dem Server nicht.');
    switch ($do) {
        case 'zone_add':
            if (isset($zones[$d])) $reject('Zone ' . $d . ' gibt es schon.');
            $tpl = (string)($in['vorlage'] ?? 'ghostnode');
            if (!in_array($tpl, ['ghostnode', 'leer'], true)) $reject('Unbekannte Vorlage.');
            return sv_request('dns_zone_add', $d . ' ' . $tpl, $otp);
        case 'zone_del':
            if (strtolower(trim((string)($in['confirm'] ?? ''))) !== $d) $reject('Zum Entfernen den Domain-Namen eintippen.');
            return sv_request('dns_zone_del', $d, $otp);
        case 'check': return sv_request('dns_check', $d, $otp);
        case 'takeover':
            $names = [];
            foreach (preg_split('/[\s,;]+/', strtolower((string)($in['namen'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) as $n) {
                $r = sv_dns_name_rel($n, $d);
                if ($r === null || $r === '@' || $r === '*') $reject('Ungültiger Name in der Liste: ' . mb_substr($n, 0, 60));
                $names[$r] = true;
            }
            if (count($names) > 40) $reject('Höchstens 40 zusätzliche Namen.');
            return sv_request('dns_takeover', $d . ($names ? ' ' . implode(',', array_keys($names)) : ''), $otp);
        case 'takeover_on':
            $pv = dns_preview_for($st, $d);
            if (!$pv || !($pv['records'] ?? [])) $reject('Keine Vorschau für ' . $d . ' – zuerst „Vorschau holen“.');
            if (time() - (int)($pv['time'] ?? 0) > 86400) $reject('Vorschau ist älter als 24 Stunden – bitte neu holen.');
            return sv_request('dns_takeover_on', $d, $otp);
        case 'dnssec':
            $op = (string)($in['op'] ?? '');
            if (!in_array($op, ['an', 'aus'], true)) $reject('Unbekannte DNSSEC-Aktion.');
            if ($op === 'aus' && empty($in['ds_removed'])) $reject('Erst den DS-Eintrag beim Registrar löschen und 48 Stunden warten – dann das Häkchen setzen.');
            return sv_request('dns_dnssec', $d . ' ' . $op, $otp);
        case 'rr_add': case 'rr_edit': case 'rr_del':
            $type = strtoupper(trim((string)($in['type'] ?? '')));
            if (!in_array($type, DNS_TYPES, true)) $reject('Typ nicht erlaubt (erlaubt: ' . implode(' ', DNS_TYPES) . ').');
            $name = sv_dns_name_rel((string)($in['name'] ?? ''), $d);
            if ($name === null) $reject('Ungültiger Name (z. B. @, www, _dmarc, *.test).');
            if ($type === 'NS' && $name === '@') $reject('NS am Hauptnamen setzt GhostNode selbst (ns1/ns2).');
            if ($do === 'rr_del') {
                $old = sv_dns_value_norm($type, (string)($in['value'] ?? ''));
                if ($old !== '' && sv_dns_value_why($type, $old) !== '') $reject('Ungültiger Wert.');
                return sv_request('dns_rr_del', $d . '|' . $name . '|' . $type . '|' . $old, $otp);
            }
            $ttl = trim((string)($in['ttl'] ?? '3600'));
            if (!sv_dns_ttl_ok($ttl)) $reject('TTL: 60 bis 604800 Sekunden.');
            $v = sv_dns_value_norm($type, (string)($in['value'] ?? ''));
            if (($why = sv_dns_value_why($type, $v)) !== '') $reject($why);
            if ($do === 'rr_add') return sv_request('dns_rr_add', $d . '|' . $name . '|' . $type . '|' . $ttl . '|' . $v, $otp);
            $old = sv_dns_value_norm($type, (string)($in['old'] ?? ''));
            if (sv_dns_value_why($type, $old) !== '') $reject('Ungültiger alter Wert.');
            return sv_request('dns_rr_edit', $d . '|' . $name . '|' . $type . '|' . $old . '|' . $ttl . '|' . $v, $otp);
    }
    throw new InvalidArgumentException('Unbekannter Auftrag.');
}
/** externe Sekundär-Nameserver eintragen/entfernen → Aufträge dns_ext_add „NAME IPS tsig|ohne [TRANSFER-IPS]“ / dns_ext_del „NAME“ */
function dns_ext_post(string $do, array $in, array $st, string $otp, callable $reject): string {
    $n = strtolower(rtrim(trim((string)($in['ns'] ?? '')), '.'));
    if (!sv_dns_dom_ok($n)) $reject('Ungültiger Name des Nameservers (z. B. ns1.anbieter.example).');
    $ext = dns_externals($st);
    if ($do === 'ext_del') {
        if (!isset($ext[$n])) $reject($n . ' ist nicht als externer Nameserver eingetragen.');
        if (strtolower(rtrim(trim((string)($in['confirm'] ?? '')), '.')) !== $n) $reject('Zum Entfernen den Namen des Nameservers eintippen.');
        return sv_request('dns_ext_del', $n, $otp);
    }
    if ($n === (string)($st['ns1'] ?? '') || $n === (string)($st['ns2'] ?? '')) $reject($n . ' ist ein eigener Nameserver – extern sind nur fremde.');
    if (!isset($ext[$n]) && count($ext) >= DNS_EXT_MAX) $reject('Höchstens ' . DNS_EXT_MAX . ' externe Nameserver.');
    $ips = sv_dns_ips_norm((string)($in['ips'] ?? ''));
    if ($ips === null) $reject('Adressen: 1 bis 4 IPv4-/IPv6-Adressen, durch Komma (keine Netze).');
    $xfrIn = trim((string)($in['xfr'] ?? ''));
    $xfr = $xfrIn === '' ? $ips : sv_dns_ips_norm($xfrIn);
    if ($xfr === null) $reject('Transfer-Adressen: 1 bis 4 IPv4-/IPv6-Adressen, durch Komma (leer = wie oben).');
    $mode = (string)($in['tsig'] ?? 'tsig');
    if (!in_array($mode, ['tsig', 'ohne'], true)) $reject('TSIG: „tsig“ oder „ohne“.');
    if ($mode === 'ohne' && empty($in['ohne_ok'])) $reject('Ohne TSIG kann jeder von den Transfer-Adressen aus die Zonen abrufen – zum Bestätigen das Häkchen setzen.');
    return sv_request('dns_ext_add', $n . ' ' . $ips . ' ' . $mode . ($xfr !== $ips ? ' ' . $xfr : ''), $otp);
}
/** Zonendatei hochladen → requests/dnsimport-<id>.zone (nur Text, höchstens 256 KB) + Auftrag dns_import */
function dns_upload(string $d, string $otp, callable $reject): string {
    if (!sv_dns_dom_ok($d)) $reject('Ungültige Domain.');
    $f = $_FILES['zone'] ?? null;
    if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file_ok((string)($f['tmp_name'] ?? ''))) $reject('Keine Datei hochgeladen.');
    if ((int)($f['size'] ?? 0) <= 0 || (int)$f['size'] > DNS_UPLOAD_MAX) $reject('Datei leer oder größer als 256 KB.');
    $raw = (string)@file_get_contents((string)$f['tmp_name'], false, null, 0, DNS_UPLOAD_MAX + 1);
    if (strlen($raw) > DNS_UPLOAD_MAX || $raw === '' || strpos($raw, "\0") !== false || !mb_check_encoding($raw, 'UTF-8')) $reject('Keine Text-Zonendatei (BIND-Format, UTF-8).');
    if (!@is_dir(SV_DIR . '/requests') || !@is_writable(SV_DIR . '/requests')) throw new InvalidArgumentException('Aufträge gehen nur auf dem GhostNode-Root-Server (Agent nicht gefunden).');
    $id = bin2hex(random_bytes(8));
    $p = SV_DIR . '/requests/dnsimport-' . $id . '.zone';
    if (@file_put_contents($p . '.tmp', $raw) === false || !@rename($p . '.tmp', $p)) throw new InvalidArgumentException('Datei konnte nicht abgelegt werden.');
    @chmod($p, 0640);
    try { return sv_request('dns_import', $d . ' ' . $id, $otp); }
    catch (Throwable $e) { @unlink($p); throw $e; }
}
/** hochgeladene Datei? (CLI-Tests: Datei im Test-Ordner genügt) */
function is_uploaded_file_ok(string $tmp): bool {
    if ($tmp === '') return false;
    return is_uploaded_file($tmp) || (PHP_SAPI === 'cli' && defined('DNS_TEST_UPLOADS') && str_starts_with(realpath($tmp) ?: '', (string)DNS_TEST_UPLOADS));
}

// ---------------------------------------------------------------- Ansicht
function dns_otp(string $action): string {
    return sv_needs_code($action) ? '<input name="otp" inputmode="numeric" autocomplete="one-time-code" pattern="\d{6}" maxlength="6" size="7" required placeholder="Server-Code" aria-label="Server-Code (6 Ziffern)" class="dns-otp"> ' : '';
}
/** Formular-Anfang für einen Auftrag dieses Bereichs */
function dns_form(string $do, string $domain = '', string $extra = ''): string {
    return '<form method="POST" action="admin.php?tab=dns' . ($domain !== '' ? '&amp;zone=' . e(rawurlencode($domain)) : '') . '"' . $extra . '><input type="hidden" name="tab" value="dns"><input type="hidden" name="action" value="dns_do">'
        . '<input type="hidden" name="do" value="' . e($do) . '">' . ($domain !== '' ? '<input type="hidden" name="domain" value="' . e($domain) . '"><input type="hidden" name="back_q" value="zone=' . e($domain) . '">' : '');
}
function dns_lvl(string $l): string { return ['ok' => '<span class="sv-ok">✔</span>', 'warn' => '<span class="sv-warn">⚠</span>', 'bad' => '<span class="sv-bad">✖</span>', 'step' => '<span class="dns-step">→</span>'][$l] ?? '•'; }
function dns_when(int $t): string { return $t > 0 ? e(date('d.m.Y H:i', $t)) : '–'; }

function dns_overview_card(array $st, bool $can, string $why): string {
    $knot = !empty($st['knot']);
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// 🌐 Eigene Nameserver</span><span class="' . ($knot ? 'sv-ok' : 'sv-bad') . '">' . ($knot ? '● Knot läuft' : '● Knot läuft nicht') . '</span></div>';
    $h .= '<div class="sv-k"><span>ns1 (dieser Server, primär)</span><b>' . e((string)($st['ns1'] ?? '')) . ' · ' . e((string)($st['ip4'] ?? '')) . (($st['ip6'] ?? '') !== '' ? ' · ' . e((string)$st['ip6']) : '') . '</b></div>';
    $ext = dns_externals($st);
    if (($st['peer_ip'] ?? '') !== '' || !$ext) $h .= '<div class="sv-k"><span>ns2 (zweiter Server, sekundär)</span><b>' . e((string)($st['ns2'] ?? '')) . ' · ' . (($st['peer_ip'] ?? '') !== '' ? e((string)$st['peer_ip']) : '<span class="sv-warn">noch nicht gekoppelt</span>') . '</b></div>';
    if ($ext) $h .= '<div class="sv-k"><span>extern (sekundär beim Anbieter)</span><b>' . e(implode(', ', array_keys($ext))) . '</b></div>';
    $h .= '<div class="sv-k"><span>NS-Einträge der Zonen</span><b>' . e(implode(' · ', dns_ns_set($st))) . '</b></div>';
    $h .= '<div class="sv-k"><span>Kopplung</span><b>' . (!empty($st['peer_ssh']) ? 'automatisch (neue Zonen werden gemeldet)' : 'von Hand (Kopplungsdatei)') . '</b></div>';
    $h .= '<div class="sv-k"><span>Übertragung ns1 → ns2</span><b>' . (!empty($st['tsig']) ? '🔒 nur mit TSIG-Schlüssel' : '<span class="sv-bad">Schlüssel fehlt</span>') . '</b></div>';
    $h .= '<div class="sv-k"><span>Stand</span><b>' . dns_when((int)($st['time'] ?? 0)) . '</b></div>';
    $h .= '<p class="muted small">Der Schlüssel für die Zonenübertragung bleibt auf den Servern (nur root/knot) und wird hier nie angezeigt. Koppeln von ns2 nur im Terminal: <code>ghostnode dns sekundaer verbinden root@HOST</code>.</p>';
    if ($can) {
        $h .= '<div class="dns-row">' . dns_form('export') . dns_otp('dns_export') . '<button class="btn btn-sm">↻ Stand aktualisieren</button></form>';
        if (!empty($st['peer_ssh'])) $h .= dns_form('sync') . dns_otp('dns_sync') . '<button class="btn btn-sm">⇄ Zonenliste an ns2 melden</button></form>';
        $h .= '</div>';
    } else $h .= '<p class="muted small">' . e($why) . '</p>';
    return $h . '</div>';
}
function dns_zones_card(array $st, string $sel, bool $can): string {
    $zones = dns_zones($st);
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// Zonen</span><span class="muted small">' . count($zones) . '</span></div>';
    $ext = dns_externals($st);
    $h .= '<div class="sv-p-scroll"><table class="sv-t dns-t"><thead><tr><th scope="col">Domain</th><th scope="col">Serial ns1</th><th scope="col">ns2</th>' . ($ext ? '<th scope="col">extern</th>' : '') . '<th scope="col">DNSSEC</th></tr></thead><tbody>';
    foreach ($zones as $d => $z) {
        $s1 = (string)($z['serial'] ?? ''); $s2 = (string)($z['serial_ns2'] ?? '');
        $sync = ($st['peer_ip'] ?? '') === '' ? '<span class="muted">–</span>' : ($s2 === '' ? '<span class="sv-bad">✖ keine Antwort</span>' : ($s2 === $s1 ? '<span class="sv-ok">✔ ' . e($s2) . '</span>' : '<span class="sv-warn">⚠ ' . e($s2) . '</span>'));
        $ex = '';
        foreach ($ext as $n => $_) { [$c, $tx] = dns_ext_badge((string)(((array)($z['ext'] ?? []))[$n] ?? ''), $s1); $ex .= '<div class="small"><span class="muted">' . e($n) . '</span> <span class="' . $c . '">' . e($tx) . '</span></div>'; }
        $h .= '<tr' . ($d === $sel ? ' class="dns-sel"' : '') . '><td><a href="admin.php?tab=dns&amp;zone=' . e(rawurlencode($d)) . '"' . ($d === $sel ? ' aria-current="true"' : '') . '>' . e($d) . '</a></td><td><code>' . e($s1 !== '' ? $s1 : '–') . '</code></td><td>' . $sync . '</td>' . ($ext ? '<td>' . $ex . '</td>' : '') . '<td>' . (!empty($z['dnssec']) ? '🔏 an' : 'aus') . '</td></tr>';
    }
    if (!$zones) $h .= '<tr><td colspan="' . ($ext ? 5 : 4) . '" class="muted">Noch keine Zone.</td></tr>';
    $h .= '</tbody></table></div>';
    if ($can) $h .= '<details class="dns-more"><summary>➕ Zone anlegen</summary>' . dns_form('zone_add', '', ' class="dns-f"')
        . '<label>Domain<input name="domain" required maxlength="200" placeholder="example.org" pattern="[a-z0-9.\-]+" autocomplete="off"></label>'
        . '<label>Vorlage<select name="vorlage"><option value="ghostnode">GhostNode (Server-Adresse, www, Dienste, Mail)</option><option value="leer">leer (nur SOA/NS)</option></select></label>'
        . dns_otp('dns_zone_add') . '<button class="btn btn-sm">Anlegen</button></form>'
        . '<p class="muted small">Bestehende Domains besser übernehmen (Karte „Übernehmen“) – dann bleiben alle Einträge erhalten.</p></details>';
    return $h . '</div>';
}
function dns_preview_table(array $pv, ?array $zone): string {
    $cur = [];
    foreach ((array)($zone['records'] ?? []) as $r) $cur[$r['name'] . "\t" . $r['type']][] = (string)$r['value'];
    $h = '<div class="sv-p-scroll"><table class="sv-t dns-t"><thead><tr><th scope="col">Stand</th><th scope="col">Name</th><th scope="col">TTL</th><th scope="col">Typ</th><th scope="col">Wert</th></tr></thead><tbody>';
    foreach (array_slice((array)($pv['records'] ?? []), 0, 300) as $r) {
        if (!is_array($r)) continue;
        $k = $r['name'] . "\t" . $r['type'];
        $stt = !$zone ? 'neu' : (in_array((string)$r['value'], $cur[$k] ?? [], true) ? 'gleich' : (isset($cur[$k]) ? 'anders' : 'neu'));
        $h .= '<tr><td>' . ($stt === 'gleich' ? '<span class="muted">gleich</span>' : ($stt === 'anders' ? '<span class="sv-warn">anders</span>' : '<span class="sv-ok">neu</span>')) . '</td><td><code>' . e((string)$r['name']) . '</code></td><td>' . (int)$r['ttl'] . '</td><td>' . e((string)$r['type']) . '</td><td class="dns-v"><code>' . e((string)$r['value']) . '</code></td></tr>';
    }
    return $h . '</tbody></table></div>';
}
function dns_takeover_card(array $st, string $sel, bool $can): string {
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// ⇣ Bestehende Einträge übernehmen</span></div>';
    $h .= '<p class="small">Fragt die <b>aktuell öffentlichen</b> Einträge einer Domain beim bisherigen Anbieter ab (z. B. netcup – dort gibt es keinen Zonen-Export per AXFR). Erst eine Vorschau, aktiviert wird nur auf Knopfdruck. NS/SOA werden durch ns1/ns2 ersetzt, DKIM kommt vom Server (Mailcow) statt aus dem DNS.</p>';
    if ($can) $h .= dns_form('takeover', '', ' class="dns-f"') . '<label>Domain<input name="domain" required maxlength="200" value="' . e($sel) . '" placeholder="example.org" autocomplete="off"></label>'
        . '<label>Zusätzliche Namen (optional, durch Komma)<input name="namen" maxlength="900" placeholder="spiel1, _minecraft._tcp.spiel1" autocomplete="off"></label>'
        . dns_otp('dns_takeover') . '<button class="btn btn-sm">🔎 Vorschau holen</button></form>';
    $h .= '<p class="muted small">Gefunden wird nur, was in der Suchliste steht (übliche Namen, Namen aus der Server-Einrichtung, Platzhalter *). Fehlt in der Vorschau etwas aus der Verwaltung des Anbieters: unter „Zusätzliche Namen“ eintragen und neu holen.</p>';
    $list = [];
    foreach (dns_zones($st) as $d => $z) if (is_array($z['preview'] ?? null)) $list[$d] = $z['preview'];
    foreach ((array)($st['previews'] ?? []) as $p) if (is_array($p) && sv_dns_dom_ok((string)($p['domain'] ?? ''))) $list[(string)$p['domain']] = $p;
    foreach ($list as $d => $pv) {
        $zone = dns_zones($st)[$d] ?? null;
        $h .= '<details class="dns-more"' . ($d === $sel ? ' open' : '') . '><summary>Vorschau ' . e($d) . ' · ' . count((array)($pv['records'] ?? [])) . ' Einträge · ' . dns_when((int)($pv['time'] ?? 0)) . ' · von ' . e((string)($pv['source'] ?? '')) . '</summary>';
        if (!empty($pv['wildcard'])) $h .= '<p class="small">Platzhalter <code>*</code> erkannt.' . (($pv['covered'] ?? []) ? ' Nur von * beantwortet (nicht einzeln übernommen): ' . e(implode(', ', array_slice(array_map('strval', (array)$pv['covered']), 0, 60))) : '') . '</p>';
        foreach (array_slice((array)($pv['errors'] ?? []), 0, 10) as $er) $h .= '<p class="sv-warn small">⚠ ' . e((string)$er) . '</p>';
        $h .= dns_preview_table($pv, $zone);
        if ($can) $h .= dns_form('takeover_on', $d, ' class="dns-row"') . dns_otp('dns_takeover_on') . '<button class="btn btn-sm">✔ Als Zone ' . e($d) . ' aktivieren</button></form>'
            . '<p class="muted small">Aktivieren ändert nur die Zone auf ns1/ns2. Wirksam wird sie erst, wenn beim Registrar die Nameserver umgestellt sind (Karte „Prüfen“).</p>';
        $h .= '</details>';
    }
    return $h . '</div>';
}
function dns_import_card(bool $can, string $sel): string {
    $h = '<div class="panel sz-s"><div class="panel-title"><span>// 📄 Zonendatei importieren</span></div>';
    $h .= '<p class="small">BIND-Format (z. B. Export aus der Verwaltung des Anbieters). Wird auf dem Server geprüft (kzonecheck); NS/SOA werden ersetzt. Gibt es die Zone schon, wird sie ersetzt – die alte Fassung bleibt als Kopie.</p>';
    if ($can) $h .= '<form method="POST" action="admin.php?tab=dns" enctype="multipart/form-data" class="dns-f"><input type="hidden" name="tab" value="dns"><input type="hidden" name="action" value="dns_upload">'
        . '<label>Domain<input name="domain" required maxlength="200" value="' . e($sel) . '" placeholder="example.org" autocomplete="off"></label>'
        . '<label>Datei (höchstens 256 KB)<input type="file" name="zone" required accept=".txt,.zone,.db,text/plain"></label>'
        . dns_otp('dns_import') . '<button class="btn btn-sm">⇪ Hochladen &amp; importieren</button></form>';
    return $h . '</div>';
}
function dns_records_card(string $d, array $z, bool $can, array $nsSet = []): string {
    $recs = array_values(array_filter((array)($z['records'] ?? []), 'is_array'));
    $h = '<div class="panel sz-xl" id="eintraege"><div class="panel-title"><span>// Einträge · ' . e($d) . '</span><span class="muted small">Serial ' . e((string)($z['serial'] ?? '–')) . ' · ' . count($recs) . ' Einträge</span></div>';
    $h .= '<div class="sv-p-scroll"><table class="sv-t dns-t"><thead><tr><th scope="col">Name</th><th scope="col">TTL</th><th scope="col">Typ</th><th scope="col">Wert</th>' . ($can ? '<th scope="col">Aktionen</th>' : '') . '</tr></thead><tbody>';
    foreach ($nsSet ?: ['ns1/ns2'] as $ns) $h .= '<tr class="muted"><td><code>@</code></td><td>3600</td><td>NS</td><td class="dns-v"><code>' . e($ns) . ($ns === 'ns1/ns2' ? '' : '.') . '</code> (automatisch)</td>' . ($can ? '<td></td>' : '') . '</tr>';
    foreach (array_slice($recs, 0, 1000) as $i => $r) {
        $n = (string)($r['name'] ?? ''); $t = (string)($r['type'] ?? ''); $v = (string)($r['value'] ?? ''); $ttl = (int)($r['ttl'] ?? 3600);
        $h .= '<tr><td><code>' . e($n) . '</code></td><td>' . $ttl . '</td><td>' . e($t) . '</td><td class="dns-v"><code>' . e($v) . '</code></td>';
        if ($can) {
            $h .= '<td><details class="dns-more"><summary>Ändern</summary>' . dns_form('rr_edit', $d, ' class="dns-f"')
                . '<input type="hidden" name="name" value="' . e($n) . '"><input type="hidden" name="type" value="' . e($t) . '"><input type="hidden" name="old" value="' . e($v) . '">'
                . '<label>Wert<input name="value" required maxlength="1000" value="' . e($v) . '" aria-label="Neuer Wert für ' . e($n . ' ' . $t) . '"></label>'
                . '<label>TTL<input name="ttl" inputmode="numeric" pattern="[0-9]{2,6}" value="' . $ttl . '" size="7"></label>' . dns_otp('dns_rr_edit') . '<button class="btn btn-sm">Speichern</button></form>'
                . dns_form('rr_del', $d, ' class="dns-row"') . '<input type="hidden" name="name" value="' . e($n) . '"><input type="hidden" name="type" value="' . e($t) . '"><input type="hidden" name="value" value="' . e($v) . '">'
                . dns_otp('dns_rr_del') . '<button class="btn btn-sm btn-danger" aria-label="' . e('Eintrag ' . $n . ' ' . $t . ' löschen') . '">🗑 Löschen</button></form></details></td>';
        }
        $h .= '</tr>';
    }
    $h .= '</tbody></table></div>';
    if ($can) {
        $opts = ''; foreach (DNS_TYPES as $t) $opts .= '<option value="' . $t . '">' . $t . '</option>';
        $h .= '<h3 class="dns-h">➕ Eintrag anlegen</h3>' . dns_form('rr_add', $d, ' class="dns-f dns-add"')
            . '<label>Name<input name="name" required maxlength="253" placeholder="@, www, _dmarc, *.test" autocomplete="off"></label>'
            . '<label>Typ<select name="type">' . $opts . '</select></label>'
            . '<label>TTL<input name="ttl" inputmode="numeric" pattern="[0-9]{2,6}" value="3600" size="7"></label>'
            . '<label class="dns-wide">Wert<input name="value" required maxlength="1000" placeholder="z. B. 192.0.2.10" autocomplete="off"></label>'
            . dns_otp('dns_rr_add') . '<button class="btn btn-sm btn-gold">Eintrag anlegen</button></form>';
        $h .= '<ul class="dns-hints">'; foreach (DNS_TYPE_HINTS as $t => $x) $h .= '<li><b>' . $t . '</b> <code>' . e($x) . '</code></li>'; $h .= '</ul>';
        $h .= '<p class="muted small">Jede Änderung: Prüfung hier, im Agent und auf dem Server (kzonecheck), Serial +1, die alte Fassung bleibt als Kopie. Schlägt die Prüfung fehl, bleibt die bisherige Zone aktiv.</p>';
    }
    return $h . '</div>';
}
function dns_dnssec_card(string $d, array $z, bool $can): string {
    $on = !empty($z['dnssec']);
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// 🔏 DNSSEC · ' . e($d) . '</span><span class="' . ($on ? 'sv-ok' : 'muted') . '">' . ($on ? '● an' : '○ aus') . '</span></div>';
    if ($on) {
        $h .= '<p class="small">Knot signiert automatisch (ECDSAP256SHA256, Zonenschlüssel wechselt alle 30 Tage). DS-Eintrag für den Registrar (öffentlich – einer genügt, SHA-256 = Typ 2):</p>';
        foreach (array_slice((array)($z['ds'] ?? []), 0, 4) as $ds) $h .= '<code class="dns-code">' . e((string)$ds) . '</code>';
        if (!($z['ds'] ?? [])) $h .= '<p class="sv-warn small">⚠ Noch kein DS – „Stand aktualisieren“.</p>';
        $h .= '<p class="muted small">Erst eintragen, wenn die Nameserver beim Registrar umgestellt sind. Danach auf dem Server: <code>knotc zone-ksk-submitted ' . e($d) . '</code></p>';
        if ($can) $h .= dns_form('dnssec', $d, ' class="dns-f"') . '<input type="hidden" name="op" value="aus">'
            . '<label class="dns-cb"><input type="checkbox" name="ds_removed" value="1" required> DS-Eintrag beim Registrar gelöscht und 48 Stunden gewartet</label>'
            . dns_otp('dns_dnssec') . '<button class="btn btn-sm btn-danger">DNSSEC ausschalten</button></form>';
    } else {
        $h .= '<p class="small">Signiert die Zone automatisch. Reihenfolge: Nameserver beim Registrar umstellen → warten → DNSSEC an → DS-Eintrag beim Registrar eintragen.</p>';
        if ($can) $h .= dns_form('dnssec', $d, ' class="dns-row"') . '<input type="hidden" name="op" value="an">' . dns_otp('dns_dnssec') . '<button class="btn btn-sm">🔏 DNSSEC einschalten</button></form>';
    }
    return $h . '</div>';
}
function dns_check_card(string $d, array $z, bool $can): string {
    $c = is_array($z['check'] ?? null) ? $z['check'] : null;
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// 🩺 Prüfen · ' . e($d) . '</span><span class="muted small">' . ($c ? dns_when((int)($c['time'] ?? 0)) : 'noch nie') . '</span></div>';
    $h .= '<p class="small">Serial auf ns1/ns2 und den externen Nameservern, Delegation und Glue beim Eltern-Server, DNSSEC-Kette, Rekursion aus. Beim Registrar ändert GhostNode nie etwas – hier stehen die Schritte.</p>';
    if ($c) {
        $steps = array_filter((array)($c['items'] ?? []), fn($i) => is_array($i) && ($i['level'] ?? '') === 'step');
        $h .= '<ul class="dns-list">';
        foreach ((array)($c['items'] ?? []) as $i) if (is_array($i) && ($i['level'] ?? '') !== 'step') $h .= '<li>' . dns_lvl((string)$i['level']) . ' ' . e((string)($i['text'] ?? '')) . '</li>';
        $h .= '</ul>';
        if ($steps) { $h .= '<h3 class="dns-h">Schritte beim Registrar</h3><ul class="dns-list">'; foreach ($steps as $i) $h .= '<li>' . e((string)($i['text'] ?? '')) . '</li>'; $h .= '</ul>'; }
    }
    if ($can) $h .= dns_form('check', $d, ' class="dns-row"') . dns_otp('dns_check') . '<button class="btn btn-sm">🩺 Jetzt prüfen</button></form>';
    return $h . '</div>';
}
function dns_zone_del_card(string $d, bool $can): string {
    if (!$can) return '';
    return '<div class="panel sz-s"><div class="panel-title"><span>// Zone entfernen</span></div><p class="small">Knot beantwortet ' . e($d) . ' danach nicht mehr. Zonendatei und Einträge bleiben auf dem Server als Kopie mit Zeitstempel.</p>'
        . dns_form('zone_del', $d, ' class="dns-f"') . '<label>Zum Bestätigen „' . e($d) . '“ eintippen<input name="confirm" required autocomplete="off" maxlength="200"></label>'
        . dns_otp('dns_zone_del') . '<button class="btn btn-sm btn-danger">Zone entfernen</button></form></div>';
}
function dns_extern_card(array $st, bool $can): string {
    $ext = dns_externals($st);
    $h = '<div class="panel sz-m" id="extern"><div class="panel-title"><span>// 🛰 Externe Sekundär-Nameserver</span><span class="muted small">' . count($ext) . '</span></div>';
    $h .= '<p class="small">Fremde Nameserver (z. B. die des Hosters) holen die Zonen per Zonenübertragung (AXFR/IXFR, TCP 53) von ns1 und werden bei jeder Änderung per NOTIFY benachrichtigt. Sie stehen dann als NS in jeder Zone.</p>';
    if ($ext) {
        $h .= '<div class="sv-p-scroll"><table class="sv-t dns-t"><thead><tr><th scope="col">Name</th><th scope="col">Adressen</th><th scope="col">Übertragung von</th><th scope="col">Schutz</th></tr></thead><tbody>';
        foreach ($ext as $n => $x) $h .= '<tr><td><code>' . e($n) . '</code></td><td class="dns-v"><code>' . e(implode(' ', $x['ips'])) . '</code></td><td class="dns-v"><code>' . e(implode(' ', $x['xfr'])) . '</code></td><td>'
            . ($x['tsig'] ? (!empty($st['ext_tsig']) ? '🔒 TSIG' : '<span class="sv-bad">✖ TSIG-Schlüssel fehlt – gesperrt</span>') : '<span class="sv-warn">⚠ nur IP</span>') . '</td></tr>';
        $h .= '</tbody></table></div>';
    } else $h .= '<p class="muted small">Keine eingetragen.</p>';
    if (!empty($st['ext_keyfile'])) $h .= '<p class="sv-warn small">⚠ Die Schlüsseldatei für den Anbieter liegt noch auf dem Server (<code>/root/ghostnode-dns-extern-tsig.txt</code>, nur root). Sicher weitergeben, dann löschen.</p>';
    if ($can) {
        $h .= '<details class="dns-more"><summary>➕ Externen Nameserver eintragen</summary>' . dns_form('ext_add', '', ' class="dns-f"')
            . '<label>Name<input name="ns" required maxlength="200" placeholder="ns1.anbieter.example" pattern="[A-Za-z0-9.\-]+" autocomplete="off"></label>'
            . '<label>Adressen (NOTIFY)<input name="ips" required maxlength="200" placeholder="192.0.2.53, 2001:db8::53" autocomplete="off"></label>'
            . '<label>Übertragung von (optional)<input name="xfr" maxlength="200" placeholder="leer = wie Adressen" autocomplete="off"></label>'
            . '<label>Schutz<select name="tsig"><option value="tsig">mit TSIG-Schlüssel (empfohlen)</option><option value="ohne">ohne TSIG – nur nach IP</option></select></label>'
            . '<label class="dns-cb"><input type="checkbox" name="ohne_ok" value="1"> Ohne TSIG: mir ist klar, dass jeder von diesen Adressen aus die Zonen abrufen kann</label>'
            . dns_otp('dns_ext_add') . '<button class="btn btn-sm">Eintragen</button></form>'
            . '<p class="muted small">Alle Zonen bekommen den neuen NS-Satz (Serial +1, Prüfung mit kzonecheck). Mit TSIG legt der Server den Schlüssel für den Anbieter als Datei <code>/root/ghostnode-dns-extern-tsig.txt</code> (0600, nur root) ab – er erscheint nie hier. Danach beim Anbieter jede Domain als Sekundär eintragen lassen und „Prüfen“.</p></details>';
        foreach ($ext as $n => $_) $h .= '<details class="dns-more"><summary>Entfernen: ' . e($n) . '</summary>' . dns_form('ext_del', '', ' class="dns-f"') . '<input type="hidden" name="ns" value="' . e($n) . '">'
            . '<label>Zum Bestätigen „' . e($n) . '“ eintippen<input name="confirm" required autocomplete="off" maxlength="200"></label>'
            . dns_otp('dns_ext_del') . '<button class="btn btn-sm btn-danger">Entfernen</button></form><p class="muted small">Vorher beim Registrar ' . e($n) . ' aus den Nameservern nehmen.</p></details>';
    }
    return $h . '</div>';
}
function dns_jobs_card(): string {
    $res = array_values(array_filter(sv_results(40), fn($r) => str_starts_with((string)($r['action'] ?? ''), 'dns_')));
    $pend = array_values(array_filter(sv_pending(), fn($p) => str_starts_with((string)($p['action'] ?? ''), 'dns_')));
    $h = '<div class="panel sz-m"><div class="panel-title"><span>// Letzte DNS-Aufträge</span><a class="btn btn-sm" href="admin.php?tab=dns">↻</a></div>';
    if ($pend) $h .= '<p class="sv-warn small">⏳ Wartet: ' . e(implode(', ', array_map(fn($p) => (string)($p['action'] ?? '') . (($p['arg'] ?? '') !== '' ? ' ' . mb_substr((string)$p['arg'], 0, 80) : ''), $pend))) . '</p>';
    if (!$res) $h .= '<p class="muted small">Noch keine.</p>';
    foreach (array_slice($res, 0, 8) as $r) {
        $s = (string)($r['state'] ?? '');
        [$c, $sy] = $s === 'ok' ? ['sv-ok', '✔'] : ($s === 'läuft' ? ['sv-warn', '⏳'] : ['sv-bad', '✖']);
        $line = '<b class="' . $c . '">' . $sy . ' ' . e($s) . '</b> ' . e((string)($r['action'] ?? '')) . (!empty($r['arg']) ? ' ' . e(mb_substr((string)$r['arg'], 0, 100)) : '') . ' · ' . dns_when((int)($r['started'] ?? 0)) . ' · von ' . e((string)($r['by'] ?? ''));
        $h .= !empty($r['out']) ? '<details' . ($s === 'läuft' ? ' open' : '') . '><summary>' . $line . '</summary><div class="sv-log">' . e((string)$r['out']) . '</div></details>' : '<p class="small">' . $line . '</p>';
    }
    return $h . '</div>';
}

function admin_dns_view(): void {
    $s = sv_status(); $st = dns_state($s); $me = current_user();
    echo '<style>.sv-ok{color:var(--accent-green,#51e57e)}.sv-bad{color:#ff6b6b}.sv-warn{color:var(--accent-gold)}.dns-step{color:var(--accent-cyan,#38d5e6)}'
        . '.sv-k{display:flex;justify-content:space-between;gap:8px;font-size:.85rem;margin:3px 0}.sv-k span{color:var(--text-muted)}.sv-k b{text-align:right;overflow-wrap:anywhere}'
        . '.sv-t{width:100%;border-collapse:collapse;font-size:.84rem}.sv-t td,.sv-t th{padding:5px 4px;border-bottom:1px solid rgba(56,213,230,.12);vertical-align:top;text-align:left}.sv-t th{color:var(--text-muted);font-size:.78rem}'
        . '.sv-p-scroll{overflow-x:auto}.dns-v code{overflow-wrap:anywhere;word-break:break-all}.dns-sel td{background:rgba(56,213,230,.08)}'
        . '.sv-log{font-family:var(--font-mono,monospace);font-size:.75rem;white-space:pre-wrap;max-height:240px;overflow:auto;background:rgba(0,0,0,.25);padding:8px;margin:6px 0 0}'
        . '.dns-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:10px}.dns-row form{display:inline-flex;gap:6px;align-items:center;margin:0}'
        . '.dns-f{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin:8px 0}.dns-f label{display:flex;flex-direction:column;gap:3px;font-size:.8rem;color:var(--text-muted)}'
        . '.dns-f input:not([type=checkbox]),.dns-f select,.dns-otp{min-height:32px;box-sizing:border-box}.dns-f .dns-wide{flex:1 1 280px}.dns-f .dns-wide input{width:100%}'
        . '.dns-f label.dns-cb{flex-direction:row;align-items:center;gap:6px;color:inherit;min-height:28px}.dns-otp{width:7.5em}.btn{min-height:28px}'
        . '.dns-more{margin:6px 0}.dns-more>summary{cursor:pointer;min-height:28px;display:flex;align-items:center}.dns-h{font-size:.9rem;margin:14px 0 4px}'
        . '.dns-code{display:block;font-family:var(--font-mono,monospace);font-size:.78rem;padding:6px 8px;margin:4px 0;background:rgba(0,0,0,.25);overflow-wrap:anywhere;user-select:all}'
        . '.dns-list{margin:6px 0;padding-left:0;list-style:none;font-size:.85rem}.dns-list li{margin:3px 0}.dns-hints{display:flex;flex-wrap:wrap;gap:4px 14px;list-style:none;padding:0;font-size:.78rem;color:var(--text-muted)}'
        . '@media (pointer:coarse){.dns-f input:not([type=checkbox]),.dns-f select,.btn,.dns-more>summary,.dns-otp{min-height:44px}}</style>';
    if (!can('system.manage')) { echo '<div class="gna-grid nx-masonry"><div class="panel sz-m"><p>Nur mit dem Recht „System“ (system.manage).</p></div></div>'; return; }
    if (!$s) {
        echo '<div class="gna-grid nx-masonry"><div class="panel sz-l"><div class="panel-title"><span>// 🌐 DNS</span></div><p>Eigene Nameserver gibt es nur auf dem <b>GhostNode-Root-Server</b> (der Server-Agent meldet hier keinen Stand).</p></div></div>';
        return;
    }
    if (!$st) {
        echo '<div class="gna-grid nx-masonry"><div class="panel sz-l"><div class="panel-title"><span>// 🌐 Eigene Nameserver – nicht eingerichtet</span></div>'
            . '<p>ns1 läuft auf diesem Server, ns2 auf einem zweiten Server (z. B. bei MCHost24). Einrichten im Terminal als root:</p>'
            . '<code class="dns-code">ghostnode dns install --sekundaer-ip=IP-DES-ZWEITEN-SERVERS</code><code class="dns-code">ghostnode dns sekundaer verbinden root@ZWEITER-SERVER</code>'
            . '<p class="small">Ohne zweiten eigenen Server übernehmen die Nameserver des Hosters die Rolle von ns2:</p><code class="dns-code">ghostnode dns sekundaer extern add ns1.anbieter.example --ip=IP [--transfer-ip=IP] --tsig</code>'
            . '<p class="muted small">Danach erscheinen hier Zonen, Einträge, Übernahme, DNSSEC und die Prüfung. Anleitung: server/ROOTSERVER.md → „Eigene Nameserver“.</p></div></div>';
        return;
    }
    $can = sv_is_superuser($me) && empty($me['preview']); $why = $can ? '' : 'Nur Superuser dürfen DNS ändern (ghostnode superuser @name).';
    if ($st['role'] !== 'primaer') { echo '<div class="gna-grid nx-masonry"><div class="panel sz-m"><p>Dieser Server ist der Sekundär-Nameserver (ns2) – verwaltet wird auf ns1.</p></div></div>'; return; }
    if ($can && sv_strict()) {
        $su = sv_stepup_ok();
        echo '<div class="panel"><div class="panel-title"><span>// Bestätigung für Server-Aufträge</span><span class="' . ($su ? 'sv-ok' : 'sv-warn') . '">' . ($su ? '● bestätigt' : '● gesperrt') . '</span></div>'
            . ($su ? '' : '<form method="POST" class="dns-f"><input type="hidden" name="tab" value="dns"><input type="hidden" name="action" value="sv_reauth">' . sv_stepup_fields($me) . ' <button class="btn btn-sm">Bestätigen</button><span class="wa-status" data-wa-status role="status" aria-live="polite" hidden></span></form>') . '</div>';
    }
    $zones = dns_zones($st);
    $sel = strtolower((string)($_GET['zone'] ?? ''));
    if (!isset($zones[$sel])) $sel = (string)(array_key_first($zones) ?? '');
    if (time() - (int)($st['time'] ?? 0) > 1800) echo '<p class="sv-warn small">⚠ Der DNS-Stand ist älter als 30 Minuten – „Stand aktualisieren“ oder auf dem Server: ghostnode dns export</p>';
    echo '<div class="gna-grid nx-masonry">' . dns_overview_card($st, $can, $why) . dns_zones_card($st, $sel, $can);
    if ($sel !== '') echo dns_records_card($sel, $zones[$sel], $can, dns_ns_set($st)) . dns_check_card($sel, $zones[$sel], $can) . dns_dnssec_card($sel, $zones[$sel], $can);
    echo dns_extern_card($st, $can) . dns_takeover_card($st, $sel, $can) . dns_import_card($can, $sel) . dns_jobs_card() . ($sel !== '' ? dns_zone_del_card($sel, $can) : '') . '</div>';
}
