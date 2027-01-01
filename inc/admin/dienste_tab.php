<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Zentrale → 🖥 Server & Dienste → „🧩 Dienste“: Verwaltung von GhostSocials (Mastodon), GhostPictures (Pixelfed) und 🔞 GhostStrip (Darkroom).
 * Zugang NUR für RootAdmin (roles_is_superuser) und die Besitzerin (roles_is_owner) – nicht für normale Admins, nie in „Ansicht als Rolle“, nie aus
 * der Admin-App. JEDER Auftrag (auch Suchen/Zählen: Kontonamen) nur nach frischem Passwort + 2FA (sv_stepup, 5 Minuten).
 * Weg: Formular (CSRF über guard_post, Recht system.manage) → admin_dst_post baut „DIENST BEFEHL [WERT …]“ → sv_request('dienst', …) (RootAdmin-
 * Liste bzw. Server-Code, Freigabe-Geräte, Audit) → Root-Agent prüft dieselbe Liste noch einmal (Block „gn-dienste-agent“: dst_parse) →
 * „ghostnode mastodon|pixelfed|darkroom …“ (Block „gn-dienste“: prüft ein drittes Mal, Werte einzeln an tootctl/rails/php, nie durch eine Shell).
 * Nur RootAdmins (auch mit Server-Code nie andere): Rollen, entsperren, E-Mail bestätigen, Anträge freigeben, Domains freigeben, Registrierung
 * prüfen/offen, Föderation an, Instagram-Import an (= alles, was Schutz senkt); bei Not-Aus der Webseite gar nicht.
 * Aufträge geben nur RootAdmins – Webseite (dst_request_check) UND Agent (job_allowed: „dienst“ nie mit Server-Code oder Fremd-Freigabe eines normalen
 * Admins). Besitzerin > RootAdmin: root trägt sie einmal ein („ghostnode rootadmin besitzerin NAME“, /etc/ghostnode/besitzerin) – dann ist sie für
 * Webseite und Agent RootAdmin (roles_is_superuser prüft zusätzlich, dass das Konto wirklich die Besitzerin ist); vorher sieht sie den Bereich und den Befehl.
 * 🔞 Darkroom: Föderation nie (kein Feld, Agent + Root-Script lehnen ab); jede Darkroom-Aufgabe außer „zahlen“ nur, wenn die handelnde Person selbst
 * gerade durchs Tor dürfte (dr_deny_reason – Verified 18+, kein Not-Aus/Wartung); Registrierung nur die Besitzerin; die Sperre hart/weich bleibt
 * allein in der Karte „🔞 Darkroom – Sperre“ (Bereich Server, Geräte-Freigabe). Admin im Darkroom vergibt das Root-Script nur einem Konto, das über
 * GhostNode verknüpft ist (OIDC-Zuordnung) UND laut Webseite gerade durchs Tor darf (tools/darkroom-oidc.php liste = dr_deny_reason inkl. Verified 18+).
 * Keine Passwörter über das Web. Mastodon: Grenzen für Beiträge/Profiltext sind fest eingebaut (eigener Fork – eigene Aufgabe), Föderation hier nicht.
 */
require_once __DIR__ . '/../modules/darkroom.php';

const DST_ADMIN_TABS = ['dienste' => ['🧩', 'Dienste', 'system.manage']];
const SV_DST_ACTIONS = ['dienst'];
/** Aktion des Bereichs → Recht (admin.php: $perm_for + guard_post); RootAdmin/Besitzerin + Step-up prüft admin_dst_post / dst_request_check */
const DST_ADMIN_ACTIONS = ['dst_do' => 'system.manage'];
const DST_SVCS = ['mastodon' => ['🐘', 'GhostSocials', 'Mastodon'], 'pixelfed' => ['📸', 'GhostPictures', 'Pixelfed'], 'darkroom' => ['🔞', 'GhostStrip', 'Darkroom']];
/** Einstellungen: Schlüssel → [Bezeichnung, min, max] (Zahlen) bzw. [Bezeichnung, Liste] – gleiche Liste: DST_SET im Agent, pxf_einstellen im Root-Script */
const DST_SET = ['reg' => ['Registrierung', ['aus', 'pruefung', 'offen']], 'fed' => ['Föderation', ['an', 'aus']], 'bild' => ['Bilder (MB)', 1, 500],
    'video' => ['Videos (MB, 0 = keine)', 0, 500], 'bio' => ['Profiltext (Zeichen)', 1, 2000], 'name' => ['Anzeigename (Zeichen)', 1, 100],
    'text' => ['Bildbeschreibung (Zeichen)', 1, 5000], 'album' => ['Bilder je Beitrag', 1, 20], 'import' => ['Instagram-Import', ['an', 'aus']]];
/** Zustand im Stand-JSON des Root-Scripts → Schlüssel der Einstellung (nur Änderungen werden gesendet) */
const DST_STATE_KEYS = ['reg' => 'reg', 'fed' => 'federation', 'bild' => 'bild_mb', 'video' => 'video_mb', 'bio' => 'bio_len', 'name' => 'name_len', 'text' => 'caption_len', 'album' => 'album_len', 'import' => 'import'];
const DST_USER_CMDS = ['sperren', 'entsperren', 'bestaetigen', 'freigeben'];
const DST_LABELS = ['zahlen' => 'Zahlen & Warteschlange', 'suche' => 'Konto suchen', 'antraege' => 'Offene Anträge', 'rolle' => 'Rolle setzen', 'sperren' => 'Konto sperren',
    'entsperren' => 'Konto entsperren', 'bestaetigen' => 'E-Mail bestätigen', 'freigeben' => 'Antrag freigeben', 'domliste' => 'Domain-Sperren anzeigen',
    'domsperren' => 'Domain sperren', 'domfreigeben' => 'Domain freigeben', 'cache' => 'Zwischenspeicher neu', 'medien' => 'Medien aufräumen', 'abgleich' => 'Abgleich mit der Webseite',
    'einstellen' => 'Einstellungen'];

/** Bereich sichtbar? Nur RootAdmins und die Besitzerin (nie in der Vorschau) */
function dst_allowed(?array $me): bool {
    if (!$me || !empty($me['preview'])) return false;
    if (!function_exists('sv_is_superuser')) require_once __DIR__ . '/server_tab.php';
    return sv_is_superuser($me) || roles_is_owner($me);
}
function dst_tab_visible(?array $me = null): bool { return dst_allowed($me ?? current_user()); }

function dst_name_ok(string $svc, string $v): bool {
    return $svc === 'mastodon' ? (bool)preg_match('/^[A-Za-z0-9_]{1,30}$/D', $v) : (bool)preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,29}$/D', $v);
}
function dst_int_ok(string $v, int $lo, int $hi): bool { return (bool)preg_match('/^(0|[1-9][0-9]{0,3})$/D', $v) && (int)$v >= $lo && (int)$v <= $hi; }
function dst_set_ok(string $k, string $v): bool {
    $d = DST_SET[$k] ?? null;
    if (!$d) return false;
    return is_array($d[1]) ? in_array($v, $d[1], true) : dst_int_ok($v, $d[1], $d[2]);
}
/** „DIENST BEFEHL [WERT …]“ → [Dienst, Befehl, Werte, Art] oder null. Art: lesen | aendern | su (nur RootAdmins). Gleiche Regeln: dst_parse im Agent. */
function dst_parse(string $arg): ?array {
    if ($arg === '' || strlen($arg) > 300 || $arg !== trim($arg) || str_contains($arg, '  ') || !preg_match('/^[\x21-\x7e ]+$/D', $arg)) return null;
    $p = explode(' ', $arg);
    if (count($p) < 2 || !isset(DST_SVCS[$p[0]])) return null;
    [$svc, $cmd] = $p; $v = array_slice($p, 2); $n = count($v);
    if (in_array($cmd, ['zahlen', 'antraege', 'domliste'], true) && !$n) return $cmd === 'domliste' && $svc === 'darkroom' ? null : [$svc, $cmd, $v, 'lesen'];
    if ($cmd === 'suche' && $n === 1 && preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,29}$/D', $v[0])) return [$svc, $cmd, $v, 'lesen'];
    if ($cmd === 'rolle' && $n === 2 && dst_name_ok($svc, $v[0]) && in_array($v[1], $svc === 'mastodon' ? ['admin', 'moderator', 'keine'] : ['admin', 'keine'], true)) return [$svc, $cmd, $v, 'su'];
    if (in_array($cmd, DST_USER_CMDS, true) && $n === 1 && dst_name_ok($svc, $v[0])) return [$svc, $cmd, $v, $cmd === 'sperren' ? 'aendern' : 'su'];
    if (in_array($cmd, ['domsperren', 'domfreigeben'], true) && $svc !== 'darkroom' && $n === 1 && strlen($v[0]) <= 253
        && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $v[0])) return [$svc, $cmd, $v, $cmd === 'domsperren' ? 'aendern' : 'su'];
    if (in_array($cmd, ['cache', 'abgleich'], true) && !$n) return [$svc, $cmd, $v, 'aendern'];
    if ($cmd === 'medien' && (($svc === 'mastodon' && $n === 1 && preg_match('/^[1-9][0-9]?$/D', $v[0]) && (int)$v[0] >= 7 && (int)$v[0] <= 90) || ($svc !== 'mastodon' && !$n))) return [$svc, $cmd, $v, 'aendern'];
    if ($cmd === 'einstellen' && $n >= 1 && $n <= count(DST_SET)) {
        $seen = [];
        foreach ($v as $t) {
            $q = explode('=', $t, 2);
            if (count($q) !== 2 || isset($seen[$q[0]]) || !dst_set_ok($q[0], $q[1])) return null;
            if ($svc === 'mastodon' && $q[0] !== 'reg') return null;   // Mastodon: Grenzen fest eingebaut, Föderation nicht hier
            if ($svc === 'darkroom' && $q[0] === 'fed') return null;    // 🔞 Föderation immer aus
            $seen[$q[0]] = $q[1];
        }
        $su = in_array($seen['reg'] ?? '', ['pruefung', 'offen'], true) || ($seen['fed'] ?? '') === 'an' || ($seen['import'] ?? '') === 'an';
        return [$svc, $cmd, $v, $su ? 'su' : 'aendern'];
    }
    return null;
}
function dst_arg_ok(string $arg): bool { return dst_parse($arg) !== null; }
function dst_kind(string $arg): string { $p = dst_parse($arg); return $p ? $p[3] : 'su'; }
/** nur RootAdmins (gleich: dst_su_only im Agent) – unbekannt → ja */
function dst_su_only(string $arg): bool { return dst_kind($arg) === 'su'; }

/** Darkroom: darf $me gerade selbst durchs Tor? '' = ja, sonst Grund (Text) */
function dst_dr_block(?array $me): string {
    $why = dr_deny_reason($me);
    return $why === '' ? '' : dr_reason_text($why);
}
/**
 * Zusatzregeln für „dienst“ in sv_request (nach Recht, RootAdmin-Liste und Argument): nur RootAdmins/Besitzerin, nie Admin-App, immer Step-up;
 * Darkroom: handelnde Person muss durchs Tor dürfen (außer „zahlen“), Registrierung nur die Besitzerin. Fehler: InvalidArgumentException.
 */
function dst_request_check(string $arg, ?array $as = null, ?array $me = null): void {
    $me = $me ?? $as ?? current_user();
    if ($as !== null) throw new InvalidArgumentException('Dienste-Aufträge gehen nur in der Zentrale (mit Passwort + 2FA), nie aus der Admin-App.');
    if (!dst_allowed($me)) throw new InvalidArgumentException('Die Dienste-Verwaltung ist nur für RootAdmin und die Besitzerin.');
    if (!sv_is_superuser($me)) throw new InvalidArgumentException('Der Server kennt dich noch nicht als Besitzerin – einmal als root: ghostnode rootadmin besitzerin ' . (string)($me['username'] ?? 'NAME') . ' (dann darfst du hier alles, was RootAdmins dürfen).');
    if (!sv_stepup_ok($me, 'dienste')) throw new InvalidArgumentException(twofa_admin_reason($me));   // 🛡 #115: eigenes GhostVPN-Gerät ersetzt den Code
    $p = dst_parse($arg);
    if (!$p) throw new InvalidArgumentException('Ungültige Angabe.');
    require_once __DIR__ . '/../modules/nexusacct.php';
    if ($p[3] === 'su' && nx_panic_on()) throw new InvalidArgumentException('Not-Aus ist an – Aufgaben, die Schutz senken (Rollen, entsperren, freigeben, Registrierung/Föderation/Import an), gehen erst danach wieder.');
    if ($p[0] === 'darkroom') {
        if (!dr_conf()) throw new InvalidArgumentException('Der Darkroom ist auf diesem Server nicht eingerichtet.');
        if ($p[1] !== 'zahlen' && ($why = dst_dr_block($me)) !== '') throw new InvalidArgumentException('18+ Darkroom: ' . $why);
        if ($p[1] === 'einstellen' && !roles_is_owner($me)) foreach ($p[2] as $t) if (str_starts_with($t, 'reg=')) throw new InvalidArgumentException('18+ Die Registrierung des Darkrooms ändert nur die Besitzerin.');
    }
}

/** Stand je Dienst (vom Root-Script, ohne Geheimnisse) oder null */
function dst_state(string $svc, ?array $status): ?array {
    if ($svc === 'darkroom') { $d = dr_card_state(); return is_array($d) && !empty($d['installed']) ? $d : null; }
    $d = $status[$svc] ?? null;
    if (!is_array($d) || empty($d['installed'])) return null;
    if ($svc === 'mastodon') $d['reg'] = ['zu' => 'aus', 'antrag' => 'pruefung', 'offen' => 'offen'][(string)($d['registrations'] ?? '')] ?? '';   // Wörter von „ghostnode mastodon register“
    return $d;
}
/** Wert einer Einstellung aus dem Stand als Text (für Vergleich und Anzeige) oder '' (unbekannt) */
function dst_cur(?array $st, string $k): string {
    if (!$st) return '';
    $v = $st[DST_STATE_KEYS[$k]] ?? null;
    if (is_bool($v)) return $v ? 'an' : 'aus';
    if (is_int($v)) return (string)$v;
    return is_string($v) && dst_set_ok($k, $v) ? $v : '';
}

/** Formular → „DIENST BEFEHL [WERT …]“ (alle Werte geprüft); $st = Stand des Dienstes (Einstellungen: nur Änderungen) */
function dst_form_arg(array $in, ?array $st = null): string {
    $svc = (string)($in['dienst'] ?? ''); $cmd = (string)($in['befehl'] ?? '');
    if (!isset(DST_SVCS[$svc])) throw new InvalidArgumentException('Unbekannter Dienst.');
    $v = [];
    $name = trim((string)($in['name'] ?? ''));
    switch ($cmd) {
        case 'zahlen': case 'antraege': case 'domliste': case 'cache': case 'abgleich': break;
        case 'suche': $v[] = $name; break;
        case 'rolle': $v[] = $name; $v[] = (string)($in['rolle'] ?? ''); break;
        case 'sperren': case 'entsperren': case 'bestaetigen': case 'freigeben': $v[] = $name; break;
        case 'domsperren': case 'domfreigeben': $v[] = strtolower(trim((string)($in['domain'] ?? ''))); break;
        case 'medien': if ($svc === 'mastodon') $v[] = trim((string)($in['tage'] ?? '')) ?: '30'; break;
        case 'einstellen':
            foreach (array_keys(DST_SET) as $k) {
                if (!isset($in['set_' . $k])) continue;
                $x = trim((string)$in['set_' . $k]);
                if ($x === '' || ($st && dst_cur($st, $k) === $x)) continue;   // nur Änderungen
                if (!dst_set_ok($k, $x)) throw new InvalidArgumentException(DST_SET[$k][0] . ': ungültiger Wert.');
                $v[] = $k . '=' . $x;
            }
            if (!$v) throw new InvalidArgumentException('Keine Änderung.');
            break;
        default: throw new InvalidArgumentException('Unbekannte Aufgabe.');
    }
    $arg = implode(' ', array_merge([$svc, $cmd], $v));
    if (!dst_arg_ok($arg)) throw new InvalidArgumentException(in_array($cmd, ['suche', 'rolle', 'sperren', 'entsperren', 'bestaetigen', 'freigeben'], true)
        ? 'Ungültiger Kontoname bzw. ungültige Rolle (nur lokale Namen: Buchstaben, Ziffern, _' . ($svc === 'mastodon' ? '' : ' . -') . '; Moderator nur bei Mastodon).'
        : ($cmd === 'medien' ? 'Tage: 7–90.' : (str_starts_with($cmd, 'dom') ? 'Ungültige Domain (z. B. beispiel.org).' : 'Ungültige Angabe.')));
    return $arg;
}
/** POST dst_do: Formular → sv_request('dienst', …). Recht + CSRF prüft admin.php (guard_post), RootAdmin/Besitzerin/Step-up dst_request_check. */
function admin_dst_post(string $act, array $in): string {
    if ($act !== 'dst_do') throw new InvalidArgumentException('Unbekannte Aktion.');
    $me = current_user();
    if (!dst_allowed($me)) {
        audit('Dienste: abgelehnt', 'kein RootAdmin/keine Besitzerin' . (!empty($me['preview']) ? ' (Ansicht als Rolle)' : ''), 'security', $me);
        throw new InvalidArgumentException('Die Dienste-Verwaltung ist nur für RootAdmin und die Besitzerin.');
    }
    $svc = (string)($in['dienst'] ?? '');
    try { $arg = dst_form_arg($in, isset(DST_SVCS[$svc]) ? dst_state($svc, function_exists('sv_status') ? sv_status() : null) : null); dst_request_check($arg, null, $me); }
    catch (InvalidArgumentException $e) { audit('Dienste: abgelehnt', mb_substr($svc . ' ' . (string)($in['befehl'] ?? ''), 0, 60) . ': ' . mb_substr($e->getMessage(), 0, 160), 'security', $me); throw $e; }
    return sv_request('dienst', $arg, (string)($in['otp'] ?? ''));
}

/**
 * Ergebnisse für die Anzeige: „dienst“-Aufträge (Kontonamen, Rollen) sehen nur RootAdmins/Besitzerin – auch nicht in der Liste des Server-Bereichs;
 * Ausgaben von 🔞 Darkroom-Aufträgen nur, wer selbst gerade durchs Tor dürfte (sonst nur Zustand ohne Ausgabe).
 */
function dst_results_visible(array $results, ?array $me): array {
    $ok = dst_allowed($me); $dr = null; $out = [];
    foreach ($results as $r) {
        if (($r['action'] ?? '') === 'ghostsky' && !$ok) continue;   // GhostSky-Ergebnisse (Konten) ebenso
        if (($r['action'] ?? '') !== 'dienst') { $out[] = $r; continue; }
        if (!$ok) continue;
        if (str_starts_with((string)($r['arg'] ?? ''), 'darkroom ')) {
            $dr = $dr ?? (dst_dr_block($me) === '');
            if (!$dr) { $r['out'] = ''; $r['arg'] = 'darkroom …'; }
        }
        $out[] = $r;
    }
    return $out;
}
// ---------------------------------------------------------------- Darstellung
function dst_row(string $k, string $v, string $cls = ''): string {
    return '<div class="sv-k"><span>' . e($k) . '</span><b' . ($cls ? ' class="' . $cls . '"' : '') . '>' . $v . '</b></div>';
}
function dst_reg_text(string $svc, string $r): string {
    if ($svc === 'mastodon') return ['zu' => 'aus', 'antrag' => 'mit Prüfung', 'offen' => 'offen'][$r] ?? ($r === '' ? 'unbekannt' : $r);
    return ['aus' => 'aus', 'pruefung' => 'mit Prüfung', 'offen' => 'offen'][$r] ?? 'unbekannt';
}
/** Übersicht (XL): je Dienst eingerichtet?, Version, Registrierung, Föderation, Warteschlange, letzter Auftrag */
function dst_overview(?array $status, array $results): string {
    $h = '<div class="panel sz-xl dst-over"><div class="panel-title"><span>// ' . gn_img('marktplatz', 22) . ' Dienste – Übersicht</span></div><div class="dst-scroll"><table class="sv-t"><thead><tr><th scope="col">Dienst</th><th scope="col">Stand</th>'
        . '<th scope="col">Registrierung</th><th scope="col">Föderation</th><th scope="col">Warteschlange</th><th scope="col">Letzter Auftrag</th></tr></thead><tbody>';
    foreach (DST_SVCS as $svc => [$ic, $name, $sw]) {
        $st = dst_state($svc, $status);
        $last = null; foreach ($results as $r) if (($r['action'] ?? '') === 'dienst' && str_starts_with((string)($r['arg'] ?? ''), $svc . ' ')) { $last = $r; break; }
        $h .= '<tr><th scope="row">' . gn_icon_html($ic, $name, 18) . ' ' . e($name) . ' <span class="muted small">(' . e($sw) . ')</span></th>';
        if (!$st) { $h .= '<td colspan="5" class="muted">nicht eingerichtet</td></tr>'; continue; }
        $ver = is_string($st['version'] ?? null) && preg_match('/^v?[0-9.]{1,20}$/', $st['version']) ? $st['version'] : '?';
        if ($svc === 'mastodon') {
            $c = is_array($st['containers'] ?? null) ? $st['containers'] : [];
            $q = $c ? (!empty($c['sidekiq']) ? '<span class="sv-ok">Sidekiq läuft</span>' : '<span class="sv-bad">Sidekiq steht</span>') : '<span class="muted">unbekannt</span>';
            $reg = dst_reg_text($svc, (string)($st['registrations'] ?? '')); $fed = 'an (Mastodon)';
        } else {
            $sv = is_array($st['services'] ?? null) ? $st['services'] : [];
            $q = $svc === 'darkroom' ? '<span class="muted">„Zahlen“ abfragen</span>' : (!empty($sv['horizon']) ? '<span class="sv-ok">Horizon läuft</span>' : '<span class="sv-bad">Horizon steht</span>');
            $reg = dst_reg_text($svc, (string)($st['reg'] ?? ''));
            if ($svc === 'darkroom') $reg = e(dst_reg_text($svc, dr_reg_effective((string)($st['reg'] ?? 'aus'), dr_sperre(), !empty($st['reg_mail'])))) . ' <span class="muted small">(Sperre ' . e(dr_sperre()) . ')</span>';
            $fed = $svc === 'darkroom' ? 'immer aus' : (!empty($st['federation']) ? 'an' : 'aus');
        }
        $h .= '<td>' . e($ver) . (!empty($st['panik']) ? ' <span class="sv-bad">· Not-Aus</span>' : '') . '</td><td>' . ($svc === 'darkroom' ? $reg : e($reg)) . '</td><td>' . e($fed) . '</td><td>' . $q . '</td><td>'
            . ($last ? '<span class="' . (($last['state'] ?? '') === 'ok' ? 'sv-ok' : (($last['state'] ?? '') === 'läuft' ? 'sv-warn' : 'sv-bad')) . '">' . e((string)($last['state'] ?? '')) . '</span> '
                . e(mb_substr((string)($last['arg'] ?? ''), mb_strlen($svc) + 1, 60)) . ' · ' . e(date('d.m. H:i', (int)($last['started'] ?? 0))) : '<span class="muted">–</span>') . '</td></tr>';
    }
    return $h . '</tbody></table></div><p class="muted small">Konten, Anträge und Warteschlangen zeigt die Aufgabe „Zahlen &amp; Warteschlange“ je Dienst (Ergebnis rechts unten).</p></div>';
}
function dst_hidden(string $svc, string $cmd = ''): string {
    return csrf_field() . '<input type="hidden" name="tab" value="dienste"><input type="hidden" name="action" value="dst_do"><input type="hidden" name="dienst" value="' . e($svc) . '">'
        . ($cmd !== '' ? '<input type="hidden" name="befehl" value="' . e($cmd) . '">' : '');
}
/** Optionen einer Auswahl; nur-RootAdmin-Aufgaben für andere ausgegraut */
function dst_opts(array $cmds, bool $su, array $suonly): string {
    $o = '';
    foreach ($cmds as $c) $o .= '<option value="' . e($c) . '"' . (!$su && in_array($c, $suonly, true) ? ' disabled' : '') . '>' . e(DST_LABELS[$c]) . (in_array($c, $suonly, true) ? ' (nur RootAdmins)' : '') . '</option>';
    return $o;
}
/** Karte eines Dienstes (M): Stand, Einstellungen, Konten, Pflege – jede Form mit einer Aktion */
function dst_card(string $svc, ?array $st, array $ctx): string {
    [$ic, $name, $sw] = DST_SVCS[$svc];
    $h = '<div class="panel sz-m dst-card dst-' . $svc . '"><div class="panel-title"><span>// ' . gn_icon_html($ic, $name, 18) . ' ' . e($name) . ' (' . e($sw) . ')</span></div>';
    if (!$st) return $h . '<p class="muted small">Auf diesem Server nicht eingerichtet (<code>ghostnode ' . e($svc) . ' install</code>).</p></div>';
    $off = $ctx['off'];
    $why = '';
    if ($svc === 'darkroom' && ($why = dst_dr_block($ctx['me'])) !== '') $off = true;
    $dis = $off ? ' disabled' : '';
    $su = $ctx['su'];
    if ($svc === 'darkroom') {
        $h .= dst_row('Sperre', e(dr_sperre()) . ' – umschalten nur in <a href="admin.php?tab=dienste&amp;d=darkroom">Dienste → 18+ GhostStrip → Darkroom – Sperre</a>', dr_sperre() === 'weich' ? 'sv-warn' : 'sv-ok')
            . dst_row('Föderation', 'immer aus (18+, nichts verlässt den Server)');
        if ($why !== '') $h .= '<p class="sv-warn small" role="status">18+ Nur Ansicht: ' . e($why) . '</p>';
    }
    // Einstellungen
    $h .= '<details class="dst-sec"><summary>' . gn_img('einstellungen', 22) . ' Einstellungen</summary><form method="POST" class="dst-form" data-confirm="' . e('Einstellungen von ' . $name . ' übernehmen? Der Dienst lädt danach neu.') . '">' . dst_hidden($svc, 'einstellen');
    if ($svc === 'mastodon') {
        $h .= '<label class="dst-f"><span>Registrierung</span><select name="set_reg">' . dst_sel(['aus' => 'aus', 'pruefung' => 'mit Prüfung (Antrag, nur RootAdmins)', 'offen' => 'offen (nur RootAdmins)'], dst_cur($st, 'reg')) . '</select></label>'
            . '<p class="muted small">Zeichengrenzen für Beiträge und Profiltext sind in Mastodon fest eingebaut – ändern geht nur im eigenen GhostNode-Fork (eigene Aufgabe). Föderation bleibt wie eingerichtet.</p>';
    } else {
        $sel = function (string $k, array $o) use ($st) { return '<label class="dst-f"><span>' . e(DST_SET[$k][0]) . '</span><select name="set_' . $k . '">' . dst_sel($o, dst_cur($st, $k)) . '</select></label>'; };
        $num = function (string $k) use ($st) { [$l, $lo, $hi] = DST_SET[$k]; return '<label class="dst-f"><span>' . e($l) . ' <span class="muted small">' . $lo . '–' . $hi . '</span></span><input type="number" name="set_' . $k . '" min="' . $lo . '" max="' . $hi . '" value="' . e(dst_cur($st, $k)) . '"></label>'; };
        $reg = ['aus' => 'aus', 'pruefung' => 'mit Prüfung (Antrag)', 'offen' => 'offen'];
        if ($svc === 'darkroom' && !$ctx['owner']) $h .= dst_row('Registrierung', e(dst_reg_text($svc, (string)($st['reg'] ?? ''))) . ' <span class="muted small">(ändert nur die Besitzerin)</span>');
        else $h .= $sel('reg', $reg);
        if ($svc === 'darkroom') $h .= '<p class="muted small">„offen“ wirkt nur bei Sperre weich, sonst als „mit Prüfung“. Ohne Mailversand bleibt die Registrierung aus.</p>';
        if ($svc === 'pixelfed') $h .= $sel('fed', ['aus' => 'aus', 'an' => 'an (nur RootAdmins)']);
        $h .= $num('bild') . $num('video') . $num('bio') . $num('name') . $num('text') . $num('album') . $sel('import', ['aus' => 'aus', 'an' => 'an (nur RootAdmins)']);
    }
    $h .= '<div class="dst-go"><button class="btn btn-sm btn-gold"' . $dis . '>Übernehmen</button></div></form></details>';
    // Konten
    $roles = $svc === 'mastodon' ? ['admin' => 'Admin', 'moderator' => 'Moderator', 'keine' => 'keine Rolle'] : ['admin' => 'Admin', 'keine' => 'keine Rolle'];
    $h .= '<details class="dst-sec"><summary>' . gn_img('profilkarte', 22) . ' Konten</summary><form method="POST" class="dst-form" data-confirm="' . e('Konto-Aufgabe in ' . $name . ' ausführen?') . '">' . dst_hidden($svc)
        . '<label class="dst-f"><span>Aufgabe</span><select name="befehl">' . dst_opts(['suche', 'antraege', 'rolle', 'sperren', 'entsperren', 'bestaetigen', 'freigeben'], $su, ['rolle', 'entsperren', 'bestaetigen', 'freigeben']) . '</select></label>'
        . '<label class="dst-f"><span>Kontoname bzw. Suchtext</span><input name="name" maxlength="30" pattern="[A-Za-z0-9_][A-Za-z0-9_.\-]{0,29}" autocomplete="off" spellcheck="false" placeholder="z. B. anna_b"></label>'
        . '<label class="dst-f"><span>Rolle (nur „Rolle setzen“)</span><select name="rolle">' . dst_sel($roles, 'keine') . '</select></label>'
        . '<p class="muted small">' . ($svc === 'mastodon' ? 'Owner bleibt unberührt. ' : 'Das Notfall-Konto bleibt Admin. ')
        . 'Rollen, die der Abgleich der Webseite vergibt (RootAdmin → Admin), entzieht der Server nicht – dann erscheint ein Hinweis. Vom Bann-Abgleich gesperrte Konten bleiben gesperrt.'
        . ($svc === 'darkroom' ? ' Admin nur für Konten, die über GhostID verknüpft sind und gerade durchs Tor dürfen (Verified 18+) – das prüft der Server selbst; sonst keine Rolle.' : '')
        . ' Passwörter nie hier.</p>' . '<div class="dst-go"><button class="btn btn-sm btn-gold"' . $dis . '>Auftrag senden</button></div></form></details>';
    // Pflege
    $pf = ['zahlen', 'cache', 'medien', 'abgleich'];
    if ($svc !== 'darkroom') $pf = array_merge($pf, ['domliste', 'domsperren', 'domfreigeben']);
    $h .= '<details class="dst-sec"><summary>' . gn_img('wartung', 22) . ' Pflege</summary><form method="POST" class="dst-form" data-confirm="' . e('Pflege-Aufgabe in ' . $name . ' ausführen?') . '">' . dst_hidden($svc)
        . '<label class="dst-f"><span>Aufgabe</span><select name="befehl">' . dst_opts($pf, $su, ['domfreigeben']) . '</select></label>'
        . ($svc !== 'darkroom' ? '<label class="dst-f"><span>Domain (nur Domain-Aufgaben)</span><input name="domain" maxlength="253" autocomplete="off" spellcheck="false" placeholder="beispiel.org"></label>' : '')
        . ($svc === 'mastodon' ? '<label class="dst-f"><span>Tage (Medien: fremde, zwischengespeicherte Medien älter als …)</span><input type="number" name="tage" min="7" max="90" value="30"></label>' : '')
        . '<p class="muted small">' . ($svc === 'mastodon' ? 'Zwischenspeicher: tootctl cache clear · Medien: tootctl media remove (eigene Medien bleiben) · Abgleich: Rollen + RootAdmin-Admins.'
            : 'Zwischenspeicher: config:cache' . ($svc === 'pixelfed' ? ', danach Instanz-Akteur neu und /i/actor abrufen (bei Föderation an)' : '') . ' · Medien: nicht verwendete Uploads (media:gc) · Abgleich: Zugang + RootAdmin-Admins.')
        . ($svc === 'pixelfed' ? ' Domains der IFTAS-Liste gibt der Server nicht frei.' : '') . '</p>'
        . '<div class="dst-go"><button class="btn btn-sm btn-gold"' . $dis . '>Ausführen</button></div></form></details>';
    return $h . '</div>';
}
function dst_sel(array $opts, string $cur): string {
    $o = '';
    foreach ($opts as $v => $l) $o .= '<option value="' . e((string)$v) . '"' . ((string)$v === $cur ? ' selected' : '') . '>' . e($l) . '</option>';
    return $o;
}
/** Karte „Ergebnis“: Bestätigung (Step-up) + letzte Dienste-Aufträge */
function dst_results_card(?array $me, array $results, bool $can): string {
    $step = sv_stepup_ok($me, 'dienste');
    $h = '<div class="panel sz-m dst-out"><div class="panel-title"><span>// ' . gn_img('seite', 22) . ' Ergebnis</span><span class="' . ($step ? 'sv-ok' : 'sv-warn') . ' small">'
        . ($step ? '● 2FA-Anmeldung' : '● gesperrt – mit 2FA anmelden') . '</span></div>';
    if (!$step && $can) $h .= '<form method="POST" class="dst-step">' . csrf_field() . '<input type="hidden" name="tab" value="dienste"><input type="hidden" name="action" value="sv_reauth">'
        . '<p class="muted small">Jede Dienste-Aufgabe (auch Suchen) geht nur aus einer Anmeldung mit 2FA.</p>'
        . sv_stepup_fields($me ?? [], 'dienste') . '</form>';
    $mine = array_slice(array_values(array_filter($results, fn($r) => ($r['action'] ?? '') === 'dienst')), 0, 5);
    if (!$mine) $h .= '<p class="muted small">Noch keine Dienste-Aufträge.</p>';
    foreach ($mine as $i => $r) {
        $st = (string)($r['state'] ?? '');
        $out = (string)($r['out'] ?? '');
        $h .= '<details class="dst-res"' . ($i === 0 ? ' open' : '') . '><summary><b class="' . ($st === 'ok' ? 'sv-ok' : ($st === 'läuft' ? 'sv-warn' : 'sv-bad')) . '">' . ($st === 'ok' ? '✔' : ($st === 'läuft' ? '⏳' : '✖')) . '</b> '
            . e(mb_substr((string)($r['arg'] ?? ''), 0, 100)) . ' · ' . e(date('d.m. H:i', (int)($r['started'] ?? 0))) . ' · ' . e(mb_substr((string)($r['by'] ?? ''), 0, 60)) . '</summary>'
            . ($out !== '' ? '<pre class="sv-log" tabindex="0">' . e(mb_strlen($out) > 4000 ? '… ' . mb_substr($out, -4000) : $out) . '</pre>' : '') . '</details>';
    }
    return $h . '</div>';
}
/** Bereich „🧩 Dienste“ (4-Spalten-Raster: Übersicht XL, je Dienst M, Ergebnis M) */
function admin_dienste_view(?array $me = null): void {
    $me = $me ?? current_user();
    if (!dst_allowed($me)) { echo '<div class="panel"><p class="muted">Die Dienste-Verwaltung ist nur für RootAdmin und die Besitzerin.</p></div>'; return; }
    echo dst_view($me, sv_status(), dst_results_visible(sv_results(30), $me));
}
function dst_view(array $me, ?array $status, array $results): string {
    $su = sv_is_superuser($me);   // 👑 auch die vom Server eingetragene Besitzerin
    $can = $su;   // Dienste-Aufträge nur RootAdmins (Agent: nie mit Server-Code)
    $ctx = ['me' => $me, 'su' => $su, 'owner' => roles_is_owner($me), 'off' => !$can || !sv_stepup_ok($me, 'dienste')];
    $h = '<style>.dst-scroll{overflow-x:auto}.dst-card .dst-sec{margin-top:10px;border-top:1px solid rgba(56,213,230,.12);padding-top:6px}.dst-sec>summary{cursor:pointer;min-height:28px;display:flex;align-items:center;font-weight:600}'
        . '.dst-form{display:grid;gap:8px;margin-top:6px}.dst-f{display:grid;gap:4px;font-size:.85rem}.dst-f>span{color:var(--text-muted)}.dst-f input,.dst-f select{min-height:32px}'
        . '.dst-go{display:flex;justify-content:flex-end}.dst-res summary{cursor:pointer;min-height:28px;overflow-wrap:anywhere}@media (max-width:900px){.dst-grid>.sz-m{grid-column:1/-1}}</style>'
        . '<section aria-labelledby="dst-h"><h2 id="dst-h" class="nct-h">' . gn_img('marktplatz', 22) . ' Dienste</h2><p class="muted small">GhostSocials, GhostPictures und 18+ GhostStrip verwalten – nur RootAdmins und die Besitzerin, '
        . 'jede Aufgabe mit Passwort + 2FA. Der Server prüft jede Angabe noch einmal und führt sie innerhalb einer Minute aus. Alles steht im Protokoll.</p>'
        . (!$su ? '<p class="sv-warn small" role="status">Als Besitzerin darfst du alles, was RootAdmins dürfen – der Server kennt dich dafür aber erst nach einem Eintrag. Bis dahin nur Ansicht. Einmal als root: <code>ghostnode rootadmin besitzerin ' . e((string)($me['username'] ?? '')) . '</code></p>' : '')
        . '<div class="gna-grid dst-grid">' . dst_overview($status, $results);
    foreach (array_keys(DST_SVCS) as $svc) $h .= dst_card($svc, dst_state($svc, $status), $ctx);
    return $h . dst_results_card($me, $results, $can) . '</div></section>';
}
