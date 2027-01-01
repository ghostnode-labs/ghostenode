<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostMedia: favorisierte Suchen und Suchbegriffe (beide Ansichten) – eigener Speicher je Konto (settings „nsfw_sfav_<Konto>“),
 * GETRENNT von den gespeicherten Suchen (nsfw_saved_*): Automatik und Bot lesen ihn NIE, darum sind hier auch die Quellen erlaubt,
 * die man nicht als gespeicherte Suche ablegen kann. Jeder Eintrag trägt seine Ansicht (mode sfw|nsfw); ausgeliefert wird nur, was zur
 * Ansicht gehört, deren Quelle die Person JETZT benutzen darf und was die festen Sperrlisten nicht trifft. Gespeichert bleibt alles.
 * Dazu die lesbare Anzeige der gespeicherten Suchen (Name automatisch entstanden? an Begriffsgrenzen kürzen).
 */
require_once __DIR__ . '/nsfw.php';

const MSF_SEARCH_MAX = 60;    // je Ansicht (eine gemeinsame Grenze würde in SFW die Zahl der anderen Einträge verraten)
const MSF_TERM_MAX = 120;
const MSF_TERM_LEN = 60;
const MSF_Q_LEN = 200;
const MSF_NAME_LEN = 60;

/** Vergleichsform eines Suchtexts (wie im Browser, assets/js/medien-suchfav.js) */
function msf_norm(string $q): string { return implode(' ', array_slice(preg_split('/[\s,]+/u', mb_strtolower($q), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 12)); }

/** auf höchstens $n Zeichen kürzen – an einer Begriffsgrenze, nie mitten im Begriff (außer ein einzelner Begriff ist länger) */
function msf_cut(string $q, int $n = MSF_NAME_LEN): string {
    if (mb_strlen($q) <= $n) return $q;
    $p = mb_strrpos(mb_substr($q, 0, $n + 1), ' ');
    return $p ? rtrim(mb_substr($q, 0, $p), ' ,') : mb_substr($q, 0, $n);
}

/** Ist der Name einer gespeicherten Suche von selbst aus der Suche entstanden? (auch alte, mitten im Begriff abgeschnittene) */
function msf_name_auto(string $name, string $q, string $source = ''): bool {
    $n = mb_strtolower(trim($name));
    $l = mb_strtolower($q);
    if ($n === '' || msf_norm($n) === msf_norm($l)) return true;
    if ($l === '') return $n === 'suche' || $n === mb_strtolower($source);
    return $n === trim(mb_substr($l, 0, MSF_NAME_LEN)) || $n === msf_cut($l);
}

/** Name beim Speichern: eigene Namen bleiben, automatische werden an der Begriffsgrenze gekürzt */
function msf_name(string $name, string $q, string $raw): string {
    $name = trim($name);
    if ($q !== '' && (msf_name_auto($name, $q) || msf_norm($name) === msf_norm($raw))) return msf_cut($q);
    return mb_substr($name !== '' ? $name : 'Suche', 0, MSF_NAME_LEN);
}

/** lesbare Beschriftung für Knöpfe ohne Skript (Startansichten): eigener Name bzw. die Begriffe ohne Unterstriche */
function msf_label(array $s, string $source = ''): string {
    $q = (string)($s['q'] ?? '');
    if (!msf_name_auto((string)($s['name'] ?? ''), $q, $source)) return (string)$s['name'];
    return $q === '' ? 'neueste' : msf_cut(str_replace('_', ' ', $q));
}

/** Trifft der Text eine feste Sperrliste? Wie die Suche (nsfw_parse_tags), zusätzlich die strengere Begriffsprüfung – im Zweifel ja. */
function msf_blocked(string $text): bool {
    if (nsfw_filter_selftest() === 'offen') return true;
    $words = [];
    foreach (preg_split('/[\s,]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
        $w = preg_replace('#^(?:[~\#@]+|/?r/)#i', '', $w) ?? '';
        if ($w !== '') $words[] = $w;
    }
    if (!$words) return !mb_check_encoding($text, 'UTF-8');
    try { nsfw_parse_tags(implode(' ', $words)); } catch (NsfwError $e) { return true; }
    $pos = array_filter($words, fn($w) => $w[0] !== '-');
    return $pos && nsfw_minor_term(implode(' ', $pos));
}

/** Quellen, deren Suchen diese Person in dieser Ansicht JETZT merken darf (private/eigene Quellen stehen hier nie) */
function msf_sources(int $uid, string $view): array {
    if ($view === 'sfw') return array_keys(medien_sfw_sources($uid));
    return array_values(array_filter(array_keys(NSFW_PROVIDERS), 'nsfw_provider_on'));
}

function msf_load(int $uid): array {
    $s = site_db()->prepare('SELECT value FROM settings WHERE key = ?');   // frisch: parallele Anfragen schreiben mit
    $s->execute(['nsfw_sfav_' . $uid]);
    $d = json_decode((string)$s->fetchColumn(), true);
    $s->closeCursor();
    return ['s' => array_values(array_filter((array)($d['s'] ?? []), 'is_array')), 't' => array_values(array_filter((array)($d['t'] ?? []), 'is_array'))];
}
function msf_store(int $uid, array $d): void {
    set_setting('nsfw_sfav_' . $uid, json_encode(['s' => array_values($d['s']), 't' => array_values($d['t'])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

/** Darf dieser Eintrag in dieser Ansicht jetzt ausgeliefert werden? */
function msf_visible(array $e, string $typ, string $view, array $ok): bool {
    if (($e['mode'] ?? '') !== $view) return false;
    if ($typ === 't') return !msf_blocked((string)($e['term'] ?? '-'));
    return in_array($e['provider'] ?? '', $ok, true) && !msf_blocked(($e['q'] ?? '') . ' ' . ($e['folder'] ?? ''));
}

/** Was diese Ansicht bekommt: ['s' => Suchen, 't' => Begriffe, 'ok' => Quellen, bei denen der Stern geht] */
function msf_view(int $uid, string $view): array {
    $ok = msf_sources($uid, $view);
    $d = msf_load($uid);
    $out = ['ok' => $ok];
    foreach (['s', 't'] as $typ) $out[$typ] = array_values(array_map(function ($e) { unset($e['mode']); return $e; },
        array_filter($d[$typ], fn($e) => msf_visible($e, $typ, $view, $ok))));
    return $out;
}

/** Eingabe zu einer Suche (geprüft und normalisiert) */
function msf_search_input(array $in, string $view, array $ok): array {
    $p = (string)($in['provider'] ?? '');
    if (!in_array($p, $ok, true)) throw new NsfwError('Unbekannte Quelle.');
    $clean = fn(string $v, int $n) => mb_substr(trim(preg_replace('/[\p{Cc}\s]+/u', ' ', $v) ?? ''), 0, $n);
    $q = $clean((string)($in['q'] ?? ''), MSF_Q_LEN);
    if (msf_blocked($q)) throw new NsfwError('Diese Suche ist gesperrt.');
    // Bilder-Seiten mit Schlagwörtern wie bei „Suche merken“; Listen-, Konto-, Video- und Freitextquellen behalten ihre Schreibweise
    if (isset(NSFW_PROVIDERS[$p]) && NSFW_PROVIDERS[$p][3] !== 'iwara' && !in_array($p, NSFW_SOCIAL_SOURCES, true)) $q = implode(' ', nsfw_parse_tags($q));
    $folder = $clean((string)($in['folder'] ?? ''), 100);
    if (msf_blocked($folder)) throw new NsfwError('Diese Suche ist gesperrt.');
    $order = (string)($in['order'] ?? '');
    $rating = (string)($in['rating'] ?? '');
    $kind = (string)($in['kind'] ?? '');
    return ['provider' => $p, 'q' => $q, 'order' => preg_match('/^[a-z0-9]{0,12}$/D', $order) ? $order : '',
        'rating' => $view === 'nsfw' && isset(NSFW_RATINGS[$rating]) ? $rating : '', 'folder' => $folder, 'kind' => in_array($kind, ['gifs', 'images'], true) ? $kind : ''];
}
function msf_same(array $e): string { return implode("\n", [$e['provider'] ?? '', msf_norm((string)($e['q'] ?? '')), $e['order'] ?? '', $e['rating'] ?? '', $e['folder'] ?? '', $e['kind'] ?? '']); }

/** Suchbegriff: ein Wort wie ein Schlagwort (klein, „_“ statt Leerzeichen) */
function msf_term_input(string $t): string {
    $t = nsfw_norm_tag(preg_replace('/[\p{Cc},]+/u', ' ', $t) ?? '');
    $t = preg_replace('/_{2,}/', '_', trim($t, '_')) ?? '';
    if ($t === '' || $t === '-') throw new NsfwError('Kein Begriff angegeben.');
    if (mb_strlen($t) > MSF_TERM_LEN) throw new NsfwError('Der Begriff ist zu lang (höchstens 60 Zeichen).');
    if (msf_blocked(ltrim($t, '-~'))) throw new NsfwError('Dieser Begriff ist gesperrt.');
    return $t;
}

/** Aktionen „sfav_…“. Tore (Anmeldung, CSRF, Recht bzw. 18+-Tor) prüft medien.php vorher. */
function msf_api(int $uid, string $view, string $act, array $in): array {
    $ok = msf_sources($uid, $view);
    $d = msf_load($uid);
    $msg = '';
    $typ = ($in['typ'] ?? '') === 't' ? 't' : 's';
    switch ($act) {
        case 'sfav_list':
            break;
        case 'sfav_toggle':
        case 'sfav_term':
            $typ = $act === 'sfav_term' ? 't' : 's';
            if ($typ === 't') { $item = ['term' => msf_term_input((string)($in['term'] ?? ''))]; $same = fn($e) => ($e['term'] ?? '') === $item['term']; }
            else { $item = msf_search_input($in, $view, $ok); $same = fn($e) => msf_same($e) === msf_same($item); }
            $rest = array_filter($d[$typ], fn($e) => !(($e['mode'] ?? '') === $view && $same($e)));
            if (count($rest) === count($d[$typ])) {
                $max = $typ === 't' ? MSF_TERM_MAX : MSF_SEARCH_MAX;
                if (count(array_filter($rest, fn($e) => ($e['mode'] ?? '') === $view)) >= $max)
                    throw new NsfwError($typ === 't' ? 'Mehr als 120 Begriffe gehen nicht – bitte zuerst welche entfernen.' : 'Mehr als 60 Suchen gehen nicht – bitte zuerst welche entfernen.');
                $rest[] = ['id' => bin2hex(random_bytes(5)), 'mode' => $view] + $item;
                $msg = 'Zu den Favoriten.';
            } else $msg = 'Aus den Favoriten entfernt.';
            $d[$typ] = array_values($rest);
            msf_store($uid, $d);
            break;
        case 'sfav_delete':
            $d[$typ] = array_values(array_filter($d[$typ], fn($e) => !(($e['mode'] ?? '') === $view && ($e['id'] ?? '') === (string)($in['id'] ?? ''))));
            msf_store($uid, $d);
            break;
        case 'sfav_move':   // mit dem nächsten SICHTBAREN Nachbarn tauschen
            $vis = array_keys(array_filter($d[$typ], fn($e) => msf_visible($e, $typ, $view, $ok)));
            foreach ($vis as $n => $i) {
                if (($d[$typ][$i]['id'] ?? '') !== (string)($in['id'] ?? '')) continue;
                $j = $vis[$n + ((int)($in['dir'] ?? 0) < 0 ? -1 : 1)] ?? null;
                if ($j !== null) { [$d[$typ][$i], $d[$typ][$j]] = [$d[$typ][$j], $d[$typ][$i]]; msf_store($uid, $d); }
                break;
            }
            break;
        default:
            throw new NsfwError('Unbekannte Aktion.');
    }
    return ['ok' => true, 'msg' => $msg, 'sfav' => msf_view($uid, $view)];
}
