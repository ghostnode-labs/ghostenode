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

/** Vergleichsform eines Suchtexts (wie im Browser, assets/js/medien-suchfav.js); $max: nur bei Schlagwort-Quellen zählen die ersten 12 */
function msf_norm(string $q, int $max = 0): string {
    $w = preg_split('/[\s,]+/u', mb_strtolower($q), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return implode(' ', $max ? array_slice($w, 0, $max) : $w);
}

/** Bilder-Seite mit Schlagwörtern (Suchtext wie bei „Suche merken“)? Listen-, Konto-, Video- und Freitextquellen sind es nicht. */
function msf_tag_source(string $p): bool { return isset(NSFW_PROVIDERS[$p]) && NSFW_PROVIDERS[$p][3] !== 'iwara' && !in_array($p, NSFW_SOCIAL_SOURCES, true); }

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
    // nur heile Einträge (Pflichtfelder sind Text): beschädigte Daten dürfen die Seite nicht lahmlegen
    $out = ['s' => [], 't' => []];
    foreach (['s' => ['provider', 'q'], 't' => ['term']] as $typ => $need) {
        foreach (is_array($d[$typ] ?? null) ? $d[$typ] : [] as $e) {
            if (!is_array($e) || array_filter(array_merge(['id', 'mode'], $need), fn($k) => !is_string($e[$k] ?? null)) || ($typ === 't' && $e['term'] === '')) continue;
            $x = [];
            foreach (array_merge(['id', 'mode'], $need, $typ === 's' ? ['order', 'rating', 'folder', 'kind'] : []) as $k) $x[$k] = is_string($e[$k] ?? null) ? $e[$k] : '';
            $out[$typ][] = $x;
        }
    }
    return $out;
}
function msf_store(int $uid, array $d): void {
    set_setting('nsfw_sfav_' . $uid, $d['s'] || $d['t']
        ? json_encode(['s' => array_values($d['s']), 't' => array_values($d['t'])], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : '');
}

/** Sperre je Konto um Lesen, Ändern und Speichern: parallele Anfragen (zwei Tabs) verlieren sonst Einträge */
function msf_lock(int $uid) {
    $dir = DATA_DIR . '/medien';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $h = @fopen($dir . '/sfav_' . substr(hash('sha256', (string)$uid), 0, 16) . '.lock', 'c');
    if ($h) flock($h, LOCK_EX);
    return $h;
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
    $out = ['ok' => $ok, 'tags' => array_values(array_filter($ok, 'msf_tag_source'))];
    foreach (['s', 't'] as $typ) $out[$typ] = array_values(array_map(function ($e) { unset($e['mode']); return $e; },
        array_filter($d[$typ], fn($e) => msf_visible($e, $typ, $view, $ok))));
    return $out;
}

/** Textfeld der Anfrage – Listen und ungültiges UTF-8 werden abgelehnt, nicht still umgedeutet */
function msf_str(array $in, string $k): string {
    $v = $in[$k] ?? '';
    if (!is_string($v) || !mb_check_encoding($v, 'UTF-8')) throw new NsfwError('Ungültige Eingabe.');
    return $v;
}

/** Eingabe zu einer Suche (geprüft und normalisiert) */
function msf_search_input(array $in, string $view, array $ok): array {
    $p = msf_str($in, 'provider');
    if (!in_array($p, $ok, true)) throw new NsfwError('Unbekannte Quelle.');
    $clean = fn(string $v, int $n) => mb_substr(trim(preg_replace('/[\p{Cc}\s]+/u', ' ', $v) ?? ''), 0, $n);
    $q = $clean(msf_str($in, 'q'), MSF_Q_LEN);
    if (msf_blocked($q)) throw new NsfwError('Diese Suche ist gesperrt.');
    if (msf_tag_source($p)) $q = implode(' ', nsfw_parse_tags($q));
    $folder = $clean(msf_str($in, 'folder'), 100);
    if (msf_blocked($folder) || msf_blocked($q . ' ' . $folder)) throw new NsfwError('Diese Suche ist gesperrt.');   // zusammen wie beim Anzeigen
    $order = msf_str($in, 'order');
    $rating = msf_str($in, 'rating');
    $kind = msf_str($in, 'kind');
    return ['provider' => $p, 'q' => $q, 'order' => preg_match('/^[a-z0-9]{0,12}$/D', $order) ? $order : '',
        'rating' => $view === 'nsfw' && isset(NSFW_RATINGS[$rating]) ? $rating : '', 'folder' => $folder, 'kind' => in_array($kind, ['gifs', 'images'], true) ? $kind : ''];
}
function msf_same(array $e): string { return implode("\n", [$e['provider'] ?? '', msf_norm((string)($e['q'] ?? ''), msf_tag_source((string)($e['provider'] ?? '')) ? 12 : 0), $e['order'] ?? '', $e['rating'] ?? '', $e['folder'] ?? '', $e['kind'] ?? '']); }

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
    if (!in_array($act, ['sfav_list', 'sfav_toggle', 'sfav_term', 'sfav_delete', 'sfav_move'], true)) throw new NsfwError('Unbekannte Aktion.');
    $ok = msf_sources($uid, $view);
    $msg = '';
    if ($act !== 'sfav_list') {
        $lock = msf_lock($uid);
        try { $msg = msf_change($uid, $view, $act, $in, $ok); } finally { if ($lock) { flock($lock, LOCK_UN); fclose($lock); } }
    }
    return ['ok' => true, 'msg' => $msg, 'sfav' => msf_view($uid, $view)];
}

/** eine Änderung (unter der Sperre von msf_api) → Meldung */
function msf_change(int $uid, string $view, string $act, array $in, array $ok): string {
    $d = msf_load($uid);
    $msg = '';
    $typ = ($in['typ'] ?? '') === 't' || $act === 'sfav_term' ? 't' : 's';
    switch ($act) {
        case 'sfav_toggle':
        case 'sfav_term':
            if ($act === 'sfav_toggle') $typ = 's';
            if ($typ === 't') { $item = ['term' => msf_term_input(msf_str($in, 'term'))]; $same = fn($e) => $e['term'] === $item['term']; }
            else { $item = msf_search_input($in, $view, $ok); $same = fn($e) => msf_same($e) === msf_same($item); }
            $rest = array_values(array_filter($d[$typ], fn($e) => !($e['mode'] === $view && $same($e))));
            if (count($rest) === count($d[$typ])) {
                // Grenze: nur Sichtbares zählt (Ausgeblendetes kann man nicht entfernen und soll nichts verraten) …
                $max = $typ === 't' ? MSF_TERM_MAX : MSF_SEARCH_MAX;
                if (count(array_filter($rest, fn($e) => msf_visible($e, $typ, $view, $ok))) >= $max)
                    throw new NsfwError($typ === 't' ? 'Mehr als 120 Begriffe gehen nicht – bitte zuerst welche entfernen.' : 'Mehr als 60 Suchen gehen nicht – bitte zuerst welche entfernen.');
                $rest[] = ['id' => bin2hex(random_bytes(5)), 'mode' => $view] + $item;
                // … dazu still höchstens das Dreifache je Ansicht: darüber fällt der älteste ausgeblendete Eintrag weg
                $over = count(array_filter($rest, fn($e) => $e['mode'] === $view)) - 3 * $max;
                foreach ($rest as $i => $e) {
                    if ($over <= 0) break;
                    if ($e['mode'] === $view && !msf_visible($e, $typ, $view, $ok)) { unset($rest[$i]); $over--; }
                }
                $msg = 'Zu den Favoriten.';
            } else $msg = 'Aus den Favoriten entfernt.';
            $d[$typ] = array_values($rest);
            msf_store($uid, $d);
            break;
        case 'sfav_delete':
            $id = msf_str($in, 'id');
            $d[$typ] = array_values(array_filter($d[$typ], fn($e) => !($e['mode'] === $view && $e['id'] === $id)));
            msf_store($uid, $d);
            break;
        case 'sfav_move':   // mit dem nächsten SICHTBAREN Nachbarn tauschen
            $id = msf_str($in, 'id');
            $vis = array_keys(array_filter($d[$typ], fn($e) => msf_visible($e, $typ, $view, $ok)));
            foreach ($vis as $n => $i) {
                if ($d[$typ][$i]['id'] !== $id) continue;
                $j = $vis[$n + (msf_str($in, 'dir') === '-1' ? -1 : 1)] ?? null;
                if ($j !== null) { [$d[$typ][$i], $d[$typ][$j]] = [$d[$typ][$j], $d[$typ][$i]]; msf_store($uid, $d); }
                break;
            }
            break;
    }
    return $msg;
}
