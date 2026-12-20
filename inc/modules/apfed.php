<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostCommunity × ActivityPub – Etappe E0 „Grundlagen“ (docs/ghostcommunity-activitypub-plan.md, Abschnitte 2, 3, 4.1, 5, 7.3, 9, 14).
 * Enthält: neue Tabellen (leer, additiv), Instanz-Actor (Application) mit eigenem Schlüsselpaar, Server-Stufen (ap_hosts),
 * Textbereinigung für eingehendes HTML und das Gerüst der eingehenden Prüfstelle ap_accept_reason() – das vorerst ALLES verwirft.
 *
 * Eigener Code (Clean Room). Nur gelesen, nichts kopiert: W3C ActivityPub + ActivityStreams 2.0 (Actor-Typen, Collections),
 * RFC 7033 WebFinger, docs.joinmastodon.org (spec/activitypub, spec/webfinger – Aufbau des Instanz-Actors „acct:<host>@<host>“,
 * spec/microformats – Form von Erwähnungs- und Hashtag-Links), Pixelfed-Dokumentation nur zur Orientierung (Bild-Spalten).
 *
 * Nichts davon darf je Inhalte mit der Markierung „adult“ föderieren (Plan Regel 4/5, 18.1 #7, 18.2); die Spalte ist nur der Einhängepunkt.
 * Die Funktionen hier prüfen KEINE Rechte – Aufrufer (Etappe E4: Admin-Ansicht, Recht federation.moderate) prüfen sie.
 */

const AP_HOST_POLICIES = ['none', 'silence', 'suspend', 'reject_media', 'adult'];
const AP_TEXT_MAX = 5000;
const AP_TEXT_MAX_INPUT = 262144;   // HTML-Eingang: höchstens 256 KB werden überhaupt geparst
const AP_TEXT_DEPTH = 24;           // Verschachtelungstiefe; tiefer wird ignoriert (Schutz gegen Tiefenbomben)

// ---------------------------------------------------------------- Einrichtung (Plan 3.2)
/** Neue Tabellen in der Site-Datenbank – alle leer, nur ergänzen, nie ändern oder löschen */
function apfed_schema(Db $db): void {
    foreach ([
        // fremde Objekte (Zwischenspeicher, nicht Eigentum); eindeutiger Schlüssel immer über uri_h = sha256(uri)
        "CREATE TABLE IF NOT EXISTS ap_objects (id INTEGER PRIMARY KEY AUTOINCREMENT, uri_h TEXT NOT NULL UNIQUE, uri TEXT NOT NULL DEFAULT '', actor_h TEXT NOT NULL DEFAULT '',
            type TEXT NOT NULL DEFAULT 'Note', reply_h TEXT NOT NULL DEFAULT '', conv TEXT NOT NULL DEFAULT '', text TEXT NOT NULL DEFAULT '', summary TEXT NOT NULL DEFAULT '',
            sensitive INTEGER NOT NULL DEFAULT 0, lang TEXT NOT NULL DEFAULT '', visibility TEXT NOT NULL DEFAULT 'public', media TEXT NOT NULL DEFAULT '[]', tags TEXT NOT NULL DEFAULT '[]',
            published INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0, fetched INTEGER NOT NULL DEFAULT 0, state TEXT NOT NULL DEFAULT 'ok', reason TEXT NOT NULL DEFAULT '',
            last_used INTEGER NOT NULL DEFAULT 0)",
        'CREATE INDEX IF NOT EXISTS idx_ap_obj_actor ON ap_objects(actor_h, published)',
        'CREATE INDEX IF NOT EXISTS idx_ap_obj_state ON ap_objects(state, published)',
        'CREATE INDEX IF NOT EXISTS idx_ap_obj_reply ON ap_objects(reply_h)',
        // je fremder Server; Stufen: none · silence · suspend · reject_media · adult (18+-Server, Entscheidung 18.1 #7)
        "CREATE TABLE IF NOT EXISTS ap_hosts (host TEXT PRIMARY KEY, software TEXT NOT NULL DEFAULT '', version TEXT NOT NULL DEFAULT '', fail INTEGER NOT NULL DEFAULT 0,
            dead_since INTEGER NOT NULL DEFAULT 0, policy TEXT NOT NULL DEFAULT 'none', note TEXT NOT NULL DEFAULT '', by_user INTEGER NOT NULL DEFAULT 0, at INTEGER NOT NULL DEFAULT 0)",
        // lokale Person folgt fremdem Actor (Gegenrichtung = ap_followers)
        "CREATE TABLE IF NOT EXISTS ap_follows (user_id INTEGER NOT NULL, actor_h TEXT NOT NULL, actor TEXT NOT NULL DEFAULT '', state TEXT NOT NULL DEFAULT 'pending',
            follow_id TEXT NOT NULL DEFAULT '', created INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (user_id, actor_h))",
        // Eingangs-Warteschlange
        "CREATE TABLE IF NOT EXISTS ap_inq (id INTEGER PRIMARY KEY AUTOINCREMENT, host TEXT NOT NULL DEFAULT '', actor TEXT NOT NULL DEFAULT '', body TEXT NOT NULL,
            verified INTEGER NOT NULL DEFAULT 0, at INTEGER NOT NULL DEFAULT 0, tries INTEGER NOT NULL DEFAULT 0, next_at INTEGER NOT NULL DEFAULT 0)",
        'CREATE INDEX IF NOT EXISTS idx_ap_inq_next ON ap_inq(next_at)',
        // Benachrichtigungen
        "CREATE TABLE IF NOT EXISTS ap_notif (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, kind TEXT NOT NULL DEFAULT '', actor_h TEXT NOT NULL DEFAULT '',
            obj_h TEXT NOT NULL DEFAULT '', post_id INTEGER NOT NULL DEFAULT 0, at INTEGER NOT NULL DEFAULT 0, seen INTEGER NOT NULL DEFAULT 0)",
        'CREATE INDEX IF NOT EXISTS idx_ap_notif_user ON ap_notif(user_id, id)',
        // Boost/Favorit/Lesezeichen lokaler Personen auf fremde Objekte
        "CREATE TABLE IF NOT EXISTS ap_interact (user_id INTEGER NOT NULL, obj_h TEXT NOT NULL, kind TEXT NOT NULL, act_id TEXT NOT NULL DEFAULT '', at INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (user_id, obj_h, kind))",
        // gesendete Meldungen (Flag)
        "CREATE TABLE IF NOT EXISTS ap_reports_out (id INTEGER PRIMARY KEY AUTOINCREMENT, report_id INTEGER NOT NULL DEFAULT 0, host TEXT NOT NULL DEFAULT '', act_id TEXT NOT NULL DEFAULT '',
            at INTEGER NOT NULL DEFAULT 0, state TEXT NOT NULL DEFAULT 'queued')",
        // Medien-Proxy-Zwischenspeicher
        "CREATE TABLE IF NOT EXISTS ap_media_cache (url_h TEXT PRIMARY KEY, url TEXT NOT NULL DEFAULT '', path TEXT NOT NULL DEFAULT '', mime TEXT NOT NULL DEFAULT '', bytes INTEGER NOT NULL DEFAULT 0,
            w INTEGER NOT NULL DEFAULT 0, h INTEGER NOT NULL DEFAULT 0, fetched INTEGER NOT NULL DEFAULT 0, last_used INTEGER NOT NULL DEFAULT 0, state TEXT NOT NULL DEFAULT 'ok')",
        // Club ↔ Group-Actor (Schlüssel in ap_keys unter -(Club-Nummer + 1))
        "CREATE TABLE IF NOT EXISTS ap_groups (club_id INTEGER PRIMARY KEY, slug TEXT NOT NULL DEFAULT '', key_id INTEGER NOT NULL DEFAULT 0, enabled INTEGER NOT NULL DEFAULT 0)",
        // gelöschte lokale Objekte (410 + Tombstone statt 404)
        "CREATE TABLE IF NOT EXISTS ap_tombstones (uri_h TEXT PRIMARY KEY, uri TEXT NOT NULL DEFAULT '', type TEXT NOT NULL DEFAULT 'Note', deleted INTEGER NOT NULL DEFAULT 0)",
    ] as $q) $db->exec($q);
    // ap_actors (vorhanden): zusätzliche Spalten, alte Zeilen bleiben gültig
    $have = db_columns($db, 'ap_actors');
    foreach (['uri_h' => "TEXT NOT NULL DEFAULT ''", 'type' => "TEXT NOT NULL DEFAULT ''", 'summary' => "TEXT NOT NULL DEFAULT ''", 'avatar' => "TEXT NOT NULL DEFAULT ''",
              'header' => "TEXT NOT NULL DEFAULT ''", 'fields' => "TEXT NOT NULL DEFAULT '[]'", 'followers_n' => 'INTEGER NOT NULL DEFAULT 0', 'following_n' => 'INTEGER NOT NULL DEFAULT 0',
              'posts_n' => 'INTEGER NOT NULL DEFAULT 0', 'locked' => 'INTEGER NOT NULL DEFAULT 0', 'bot' => 'INTEGER NOT NULL DEFAULT 0', 'moved_to' => "TEXT NOT NULL DEFAULT ''",
              'host' => "TEXT NOT NULL DEFAULT ''"] as $c => $def) {
        if (!in_array($c, $have, true)) $db->exec('ALTER TABLE ap_actors ADD COLUMN ' . $c . ' ' . $def);
    }
}

/**
 * Community-Datenbank („vrchat“): 18+-Kennzeichnung (Plan 18.2 A), Bild-Spalten und Sammlungen (18.2 B) – nur ergänzen.
 * comm_media gibt es schon (id, owner, mime, size, rating, status, created); neue Spalten gehören zu einem Bild eines Beitrags.
 */
function apfed_schema_vrc(Db $v): void {
    if (!in_array('adult', db_columns($v, 'comm_posts'), true)) $v->exec('ALTER TABLE comm_posts ADD COLUMN adult INTEGER NOT NULL DEFAULT 0');
    $have = db_columns($v, 'comm_media');
    foreach (['post_id' => 'INTEGER NOT NULL DEFAULT 0', 'sort' => 'INTEGER NOT NULL DEFAULT 0', 'w' => 'INTEGER NOT NULL DEFAULT 0', 'h' => 'INTEGER NOT NULL DEFAULT 0',
              'alt' => "TEXT NOT NULL DEFAULT ''", 'focus' => "TEXT NOT NULL DEFAULT ''", 'blurhash' => "TEXT NOT NULL DEFAULT ''", 'adult' => 'INTEGER NOT NULL DEFAULT 0'] as $c => $def) {
        if (!in_array($c, $have, true)) $v->exec('ALTER TABLE comm_media ADD COLUMN ' . $c . ' ' . $def);
    }
    foreach ([
        "CREATE TABLE IF NOT EXISTS comm_collections (id INTEGER PRIMARY KEY AUTOINCREMENT, owner TEXT NOT NULL, title TEXT NOT NULL DEFAULT '', summary TEXT NOT NULL DEFAULT '',
            visibility TEXT NOT NULL DEFAULT 'public', adult INTEGER NOT NULL DEFAULT 0, created INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)",
        'CREATE INDEX IF NOT EXISTS idx_comm_coll_owner ON comm_collections(owner)',
        'CREATE TABLE IF NOT EXISTS comm_collection_items (collection_id INTEGER NOT NULL, post_id INTEGER NOT NULL, sort INTEGER NOT NULL DEFAULT 0, added INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (collection_id, post_id))',
        'CREATE INDEX IF NOT EXISTS idx_comm_media_post ON comm_media(post_id, sort)',
    ] as $q) $v->exec($q);
}

// ---------------------------------------------------------------- Instanz-Actor (Plan 4.1, 5)
// Schlüsselzeile in ap_keys: user_id -1 = Instanz, Clubs später -(Club-Nummer + 1). NICHT 0: auf MySQL ist die Spalte AUTO_INCREMENT, 0 würde eine neue Nummer ziehen.
const AP_INSTANCE_UID = -1;

function ap_instance_actor_url(): string { return ap_base() . '/ap/actor'; }
function ap_instance_key_id(): string { return ap_instance_actor_url() . '#main-key'; }
/** RSA-2048 der Instanz, beim ersten Gebrauch erzeugt; privater Teil nur verschlüsselt (secretbox) in ap_keys, nie in Ausgaben */
function ap_instance_key(): array {
    $r = ap_key_row(AP_INSTANCE_UID);
    if ($r) return $r;
    $k = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    if (!$k || !openssl_pkey_export($k, $priv)) throw new RuntimeException('Schlüssel konnte nicht erzeugt werden.');
    $pub = (string)openssl_pkey_get_details($k)['key'];
    try { site_db()->prepare('INSERT INTO ap_keys (user_id, slug, pub_pem, priv_enc, created, live, gone) VALUES (?, ?, ?, ?, ?, 1, 0)')->execute([AP_INSTANCE_UID, '@instance', $pub, ap_seal($priv), time()]); }
    catch (Throwable $e) { /* zwei Anfragen gleichzeitig: die erste gewinnt */ }
    $r = ap_key_row(AP_INSTANCE_UID);
    if (!$r) throw new RuntimeException('Instanz-Schlüssel fehlt.');
    return $r;
}
/** Instanz-Actor (Application) – signiert Abrufe und sendet Meldungen im Namen des Servers; nur öffentliche Angaben */
function ap_instance_actor_doc(): array {
    $id = ap_instance_actor_url();
    $k = ap_instance_key();
    return ['@context' => AP_CONTEXT, 'id' => $id, 'type' => 'Application', 'preferredUsername' => ap_host(),
        'name' => ap_clean((string)(setting('site_title', 'GhostNode') ?: 'GhostNode'), 60), 'url' => ap_base() . '/',
        'inbox' => ap_base() . '/ap/inbox', 'outbox' => $id . '/outbox', 'manuallyApprovesFollowers' => true, 'discoverable' => false,
        'publicKey' => ['id' => $id . '#main-key', 'owner' => $id, 'publicKeyPem' => $k['pub_pem']]];
}
function ap_instance_outbox_doc(): array {   // leer: der Instanz-Actor veröffentlicht nichts
    return ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => ap_instance_actor_url() . '/outbox', 'type' => 'OrderedCollection', 'totalItems' => 0, 'orderedItems' => []];
}
/** WebFinger für den Instanz-Actor: acct:<host>@<host> oder die Actor-Adresse; sonst null */
function ap_instance_webfinger(string $res): ?array {
    $res = strtolower(trim($res));
    if ($res !== 'acct:' . ap_host() . '@' . ap_host() && $res !== 'acct:@' . ap_host() . '@' . ap_host() && $res !== strtolower(ap_instance_actor_url())) return null;
    return ['subject' => 'acct:' . ap_host() . '@' . ap_host(), 'aliases' => [ap_instance_actor_url()],
            'links' => [['rel' => 'self', 'type' => 'application/activity+json', 'href' => ap_instance_actor_url()]]];
}
/** Kopfzeilen für einen vom Instanz-Actor signierten Abruf/Versand (Signatur wie bei Personen, andere Schlüssel-Zeile) */
function ap_sign_instance(string $method, string $url, string $body, ?int $now = null): array {
    ap_instance_key();
    return ap_sign(AP_INSTANCE_UID, ap_instance_key_id(), $method, $url, $body, $now);
}

// ---------------------------------------------------------------- Server-Stufen (ap_hosts)
/** „Host“ oder „Host:Port“, klein geschrieben; '' bei Ungültigem */
function ap_host_norm(string $h): string {
    $h = strtolower(trim((string)preg_replace('#^https?://#i', '', trim($h)), "/ \t"));
    $h = (string)preg_replace('#[/?\#].*$#', '', $h);
    return preg_match('/^[a-z0-9]([a-z0-9-]*\.)+[a-z0-9-]{2,}(:\d{1,5})?$/', $h) && strlen($h) <= 253 ? $h : '';
}
function ap_host_row(string $host): ?array {
    $st = site_db()->prepare('SELECT * FROM ap_hosts WHERE host = ?');
    $st->execute([$host]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $r ?: null;
}
/** Wirksame Stufe eines Hosts: eigener Eintrag, sonst der nächste Eltern-Eintrag (a.b.example erbt von b.example); Standard „none“. Bei Fehler: „suspend“ (fail closed). */
function ap_host_policy(string $host): string {
    try {
        $h = ap_host_norm($host);
        if ($h === '') return 'suspend';
        $own = ap_host_row($h);
        if ($own && $own['policy'] !== 'none' && in_array($own['policy'], AP_HOST_POLICIES, true)) return $own['policy'];
        $parts = explode('.', (string)preg_replace('/:\d+$/', '', $h));
        for ($i = 1; $i < count($parts) - 1; $i++) {
            $row = ap_host_row(implode('.', array_slice($parts, $i)));
            if ($row && $row['policy'] !== 'none' && in_array($row['policy'], AP_HOST_POLICIES, true)) return $row['policy'];
        }
        return 'none';
    } catch (Throwable $e) { error_log('ap_host_policy: ' . $e->getMessage()); return 'suspend'; }
}
/** Im allgemeinen Bereich wie „suspend“: nichts rein, nichts raus, keine Follows (Entscheidung 18.1 #7) */
function ap_host_suspended(string $host): bool { return in_array(ap_host_policy($host), ['suspend', 'adult'], true); }
/** Stufe setzen (Datenmodell; Oberfläche + Rechteprüfung federation.moderate erst in E4). Protokolliert. */
function ap_host_set(string $host, string $policy, int $byUser = 0, string $note = ''): void {
    $h = ap_host_norm($host);
    if ($h === '') throw new RuntimeException('Ungültiger Host.');
    if (!in_array($policy, AP_HOST_POLICIES, true)) throw new RuntimeException('Unbekannte Stufe.');
    $db = site_db();
    $old = ap_host_row($h);
    $db->prepare('DELETE FROM ap_hosts WHERE host = ?')->execute([$h]);
    $db->prepare('INSERT INTO ap_hosts (host, software, version, fail, dead_since, policy, note, by_user, at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
       ->execute([$h, (string)($old['software'] ?? ''), (string)($old['version'] ?? ''), (int)($old['fail'] ?? 0), (int)($old['dead_since'] ?? 0), $policy, mb_substr(ap_clean($note, 200), 0, 200), $byUser, time()]);
    try { audit('federation.host_policy', $h . ' -> ' . $policy); } catch (Throwable $e) { /* Protokoll darf das Setzen nicht verhindern (z. B. Test ohne Sitzung) */ }
}

// ---------------------------------------------------------------- Text fremder Beiträge (Plan 7.3)
/** Unsichtbare Steuer-/Bidi-Zeichen entfernen, ungültiges UTF-8 bereinigen (\t \n \r bleiben) */
function ap_text_strip_ctrl(string $s): string {
    $s = mb_scrub($s, 'UTF-8');
    return (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{0080}-\x{009F}\x{061C}\x{180E}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]/u', '', $s);
}
/** Link-Adresse prüfen: nur http(s), ≤ 300 Zeichen, kein Benutzername, keine Leer-/Steuerzeichen, gültiger Host – sonst '' */
function ap_safe_url(string $u): string {
    $u = trim($u);
    if ($u === '' || strlen($u) > 300 || preg_match('/[\x00-\x20\x7F"<>\\\\^`{|}]/', $u)) return '';
    if (!preg_match('#^(https?)://#i', $u)) return '';
    $p = parse_url($u);
    if (!is_array($p) || isset($p['user']) || isset($p['pass']) || empty($p['host'])) return '';
    $host = strtolower((string)$p['host']);
    if (!preg_match('/^[a-z0-9]([a-z0-9-]*\.)*[a-z0-9-]+$/', $host)) return '';
    if (isset($p['port']) && ($p['port'] < 1 || $p['port'] > 65535)) return '';
    return strtolower((string)$p['scheme']) . substr($u, strlen((string)$p['scheme']));
}
function ap_text_link_label(string $label, string $href): string {
    $label = trim((string)preg_replace('/\s+/u', ' ', $label));
    $short = (string)preg_replace('#^https?://#i', '', $href);
    if ($label === '') $label = $short;
    // Beschriftung sieht wie eine Adresse aus, zeigt aber woandershin → echte Adresse anzeigen (Schutz vor Täuschung)
    if (preg_match('#^(https?://)?[\w.-]+\.[a-z]{2,}(/\S*)?$#iu', $label)) {
        $lh = strtolower((string)parse_url(preg_match('#^https?://#i', $label) ? $label : 'https://' . $label, PHP_URL_HOST));
        if ($lh !== strtolower((string)parse_url($href, PHP_URL_HOST))) $label = $short;
    }
    return mb_strlen($label) > 60 ? mb_substr($label, 0, 59) . '…' : $label;
}
/**
 * Fremdes HTML → eigene, sichere Form (Plan 7.3): kein Durchreichen von Markup. Es entstehen nur <p>, <br>, <a rel="nofollow noopener ugc"> (https/http)
 * und <span class="ap-mention|ap-hashtag"> (ohne Link; Erwähnungen/Hashtags werden später aus dem tag-Feld neu aufgebaut). Skripte, Stile, Formulare,
 * Bilder, Ereignis-Attribute, javascript:-Links usw. fallen weg. Kürzung auf $max Zeichen (sichtbarer Text).
 * @return array{html:string,text:string,truncated:bool,links:string[]}
 */
function ap_sanitize(string $html, int $max = AP_TEXT_MAX): array {
    $max = max(1, min($max, AP_TEXT_MAX));
    $empty = ['html' => '', 'text' => '', 'truncated' => false, 'links' => []];
    $html = ap_text_strip_ctrl(substr($html, 0, AP_TEXT_MAX_INPUT));
    if (trim($html) === '') return $empty;
    $prev = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $ok = $dom->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if (!$ok) return $empty;
    // Tokens: ['t', text] · ['br'] · ['p'] (Absatzgrenze) · ['a', href, label] · ['m', kind, text]
    $tok = [];
    $skip = ['script', 'style', 'template', 'iframe', 'object', 'embed', 'svg', 'math', 'noscript', 'head', 'title', 'form', 'textarea', 'select', 'button', 'input', 'img', 'video', 'audio', 'link', 'meta'];
    $block = ['p', 'div', 'blockquote', 'pre', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'tr', 'table', 'section', 'article', 'hr'];
    $walk = function (DOMNode $n, int $depth) use (&$walk, &$tok, $skip, $block): void {
        if ($depth > AP_TEXT_DEPTH) return;
        foreach (iterator_to_array($n->childNodes) as $c) {
            if ($c instanceof DOMText) { $tok[] = ['t', (string)preg_replace('/[ \t\r\n\f]+/', ' ', $c->wholeText)]; continue; }
            if (!($c instanceof DOMElement)) continue;   // Kommentare, Verarbeitungsanweisungen: weg
            $name = strtolower($c->nodeName);
            if (in_array($name, $skip, true)) continue;
            if ($name === 'br') { $tok[] = ['br']; continue; }
            if ($name === 'a') {
                $cls = ' ' . strtolower($c->getAttribute('class')) . ' ';
                $label = (string)preg_replace('/\s+/u', ' ', $c->textContent);
                if (strpos($cls, ' hashtag ') !== false || strpos($cls, ' mention ') !== false) { $tok[] = ['m', strpos($cls, ' hashtag ') !== false ? 'hashtag' : 'mention', trim($label)]; continue; }
                $href = ap_safe_url($c->getAttribute('href'));
                if ($href !== '') $tok[] = ['a', $href, $label]; else $tok[] = ['t', $label];
                continue;
            }
            if ($name === 'li') { $tok[] = ['p']; $tok[] = ['t', '• ']; $walk($c, $depth + 1); $tok[] = ['p']; continue; }
            $isBlock = in_array($name, $block, true);
            if ($isBlock) $tok[] = ['p'];
            $walk($c, $depth + 1);
            if ($isBlock) $tok[] = ['p'];
        }
    };
    $body = $dom->getElementsByTagName('body')->item(0);
    if (!$body) return $empty;
    $walk($body, 0);
    // Absätze zusammensetzen
    $paras = [[]];
    foreach ($tok as $t) { if ($t[0] === 'p') { if ($paras[count($paras) - 1]) $paras[] = []; } else $paras[count($paras) - 1][] = $t; }
    $outHtml = []; $outText = []; $links = []; $len = 0; $trunc = false;
    foreach ($paras as $para) {
        while ($para && (($para[0][0] === 'br') || ($para[0][0] === 't' && trim($para[0][1]) === ''))) array_shift($para);
        while ($para && (($para[count($para) - 1][0] === 'br') || ($para[count($para) - 1][0] === 't' && trim($para[count($para) - 1][1]) === ''))) array_pop($para);
        if (!$para) continue;
        $h = ''; $x = ''; $lastBr = 0;
        foreach ($para as $t) {
            if ($len >= $max) { $trunc = true; break; }
            $room = $max - $len;
            if ($t[0] === 'br') { if ($lastBr < 2) { $h .= '<br>'; $x .= "\n"; $len++; } $lastBr++; continue; }
            $lastBr = 0;
            if ($t[0] === 't') {
                $s = $t[1]; if (mb_strlen($s) > $room) { $s = mb_substr($s, 0, $room); $trunc = true; }
                $len += mb_strlen($s); $x .= $s;
                foreach (preg_split('#(https?://[^\s<>"\']{3,300})#iu', $s, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$s] as $i => $piece) {   // bloße Adressen im Text → Links
                    if ($i % 2 === 1) {
                        $trail = ''; if (preg_match('/[.,;:!?)\]]+$/', $piece, $tm)) { $trail = $tm[0]; $piece = substr($piece, 0, -strlen($trail)); }
                        $u = ap_safe_url($piece);
                        if ($u !== '') { $links[] = $u; $h .= '<a href="' . htmlspecialchars($u, ENT_QUOTES, 'UTF-8') . '" rel="nofollow noopener ugc" target="_blank">' . htmlspecialchars(ap_text_link_label('', $u), ENT_QUOTES, 'UTF-8') . '</a>' . htmlspecialchars($trail, ENT_QUOTES, 'UTF-8'); }
                        else $h .= htmlspecialchars($piece . $trail, ENT_QUOTES, 'UTF-8');
                    } else $h .= htmlspecialchars($piece, ENT_QUOTES, 'UTF-8');
                }
                continue;
            }
            if ($t[0] === 'a') {
                $label = ap_text_link_label($t[2], $t[1]);
                $links[] = $t[1]; $len += mb_strlen($label); $x .= $label;
                $h .= '<a href="' . htmlspecialchars($t[1], ENT_QUOTES, 'UTF-8') . '" rel="nofollow noopener ugc" target="_blank">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
                continue;
            }
            if ($t[0] === 'm') {   // Erwähnung/Hashtag: nur Text, kein Link
                $s = mb_substr($t[2], 0, min(80, $room)); $len += mb_strlen($s); $x .= $s;
                $h .= '<span class="ap-' . $t[1] . '">' . htmlspecialchars($s, ENT_QUOTES, 'UTF-8') . '</span>';
            }
        }
        $h = trim($h); $x = trim($x);
        if ($h !== '') { $outHtml[] = '<p>' . $h . '</p>'; $outText[] = $x; }
        if ($trunc) break;
    }
    return ['html' => implode('', $outHtml), 'text' => implode("\n\n", $outText), 'truncated' => $trunc, 'links' => array_slice(array_values(array_unique($links)), 0, 20)];
}
function ap_sanitize_html(string $html, int $max = AP_TEXT_MAX): string { return ap_sanitize($html, $max)['html']; }

// ---------------------------------------------------------------- Eingehende Prüfstelle (Plan 2 Regel 3, GERÜST)
/**
 * EINE Prüfstelle für fremde Inhalte: '' = annehmen, sonst der Grund der Ablehnung (kurzer Kennwert).
 * Etappe E0: Gerüst, das ALLES verwirft (fail closed) – '' wird noch nie zurückgegeben. Die Vorprüfungen liefern nur genauere Gründe fürs Protokoll.
 * Ab E3 kommen hier die echten Regeln hinein (Sichtbarkeit, Sperren, Rate-Limits); die Reihenfolge „erst verwerfen“ bleibt.
 */
function ap_accept_reason(array $obj, string $actor, string $host): string {
    try {
        $h = ap_host_norm($host);
        if ($h === '' || !ap_url_ok($actor) || ap_url_host($actor) !== $h) return 'bad_origin';
        $pol = ap_host_policy($h);
        if ($pol === 'adult') return 'host_adult';          // 18+-Server: im allgemeinen Bereich wie „suspend“ (18.1 #7)
        if ($pol === 'suspend') return 'host_suspended';
        $att = $obj['attachment'] ?? [];
        $hasMedia = is_array($att) && count($att) > 0;
        if (!empty($obj['sensitive']) && $hasMedia) return 'sensitive_media';   // Regel 4: sensibel + Anhänge → verwerfen
        if ($hasMedia && $pol === 'reject_media') return 'host_reject_media';
        if (!is_string($obj['type'] ?? null)) return 'bad_object';
        return 'closed_e0';   // E0: Annahme noch nicht freigeschaltet
    } catch (Throwable $e) {
        error_log('ap_accept_reason: ' . $e->getMessage());
        return 'error';       // Fehler = verwerfen (Regel 7)
    }
}
