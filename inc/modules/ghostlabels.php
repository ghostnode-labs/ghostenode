<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostLabels – freiwillige Abzeichen für Bluesky-Konten (eigener Labeler). Eigene Umsetzung.
 * Die Webseite speichert NUR Wünsche und Einwilligungen; signiert wird vom Dienst ghostnode-labels, der den Soll-Stand über
 * labelsync.php abholt. Verbindlich: server/labels/SYNC.md (Format, Regeln und Sperrlisten – defs.js des Dienstes prüft dasselbe).
 * Ohne GN_LABELS_* ist alles aus. Zeilen „aus“ bleiben dauerhaft, aber nur, wenn das Paar je als „an“ an den Dienst ausgeliefert wurde (sent_at);
 * sonst wird die Zeile gelöscht (schnelles An/Aus macht kein Konto öffentlich). „seit“ (ms) steigt je Paar mit jeder Änderung streng –
 * daran erkennt der Dienst nach einem zurückgespielten Datenbank-Stand veraltete „an“-Zeilen.
 */
require_once __DIR__ . '/../core/site.php';
require_once __DIR__ . '/../core/crypto.php';
require_once __DIR__ . '/../core/logs.php';
require_once __DIR__ . '/atproto_oauth.php';

class LblError extends InvalidArgumentException {}

const LBL_CONSENT_VERSION = '2026-12-31';
const LBL_SESSION = 1800;          // eigene Sitzung nach dem Nachweis
const LBL_STATE_TTL = 600;
const LBL_NONCE_TTL = 700;         // SYNC.md: mindestens 600 s
const LBL_SKEW = 300;
const LBL_INVITE_DAYS = 30;
const LBL_MAX_CUSTOM = 40;
const LBL_PAGE = 500;
const LBL_LOG_DAYS = 365;
const LBL_CHANGES_PER_DAY = 20;    // neue Zustimmungen je Konto und Tag (Abwählen ist nie begrenzt)

const LBL_SELF_DE = 'Selbst gewählt, nicht geprüft.';
const LBL_SELF_EN = 'Self-selected, not verified.';
/** Grundwerte: [Art, Name de, Name en, Text de, Text en] – wie server/labels/defs.js. Geänderte stehen zusätzlich in lbl_badge_def (angelegt = 1). */
const LBL_BASE = [
    'furry' => ['selbst', 'Furry', 'Furry', LBL_SELF_DE, LBL_SELF_EN],
    'fursuiter' => ['selbst', 'Fursuiter', 'Fursuiter', LBL_SELF_DE, LBL_SELF_EN],
    'dj' => ['selbst', 'DJ', 'DJ', LBL_SELF_DE, LBL_SELF_EN],
    'vrchat-creator' => ['selbst', 'VRChat Creator', 'VRChat creator', LBL_SELF_DE, LBL_SELF_EN],
    'artist' => ['selbst', 'Artist', 'Artist', LBL_SELF_DE, LBL_SELF_EN],
    'convention' => ['selbst', 'Convention-Gast', 'Convention attendee', LBL_SELF_DE, LBL_SELF_EN],
    'flauschbande' => ['vergabe', 'Flauschbande', 'Flauschbande', 'Von GhostNode vergeben, mit Einwilligung der Person.', "Granted by GhostNode with the person's consent."],
    'ghostnode-team' => ['vergabe', 'GhostNode Team', 'GhostNode team', 'Gehört zum GhostNode-Team.', 'Member of the GhostNode team.'],
];
const LBL_RESERVED = ['porn', 'sexual', 'nudity', 'graphic-media', 'sexual-figurative', 'gore', 'corpse', 'self-harm', 'nsfl', 'spam', 'impersonation', 'bot', 'scam',
    'misleading', 'misinformation', 'rumor', 'intolerant', 'harassment', 'threat', 'rude', 'illegal', 'security', 'violence', 'extremist', 'csam', 'dmca-violation',
    'doxxing', 'unsafe-link', 'unauthenticated', 'hide', 'warn', 'takedown', 'suspend', 'verified', 'trusted-verifier', 'moderator', 'admin', 'official'];
const LBL_ADULT_WORDS = ['sex', 'sexy', 'nude', 'nudes', 'nudity', 'nackt', 'kink', 'kinky', 'adult', 'adults', 'xxx', 'murr', 'cum'];
const LBL_ADULT_STEMS = ['porn', 'nsfw', 'fetis', 'fetish', 'erot', 'bdsm', 'hentai', 'yiff', 'sexual', 'sexuell', 'murrsuit', 'onlyfans'];

// ---------- Einrichtung ----------
function lbl_env(string $k): string { return (string)($_SERVER[$k] ?? getenv($k)); }
/** ['secret' => 32 Byte, 'host', 'did'] oder null = nicht eingerichtet */
function lbl_conf(): ?array {
    $s = lbl_env('GN_LABELS_SYNC_SECRET'); $h = strtolower(lbl_env('GN_LABELS_HOST')); $d = lbl_env('GN_LABELS_DID');
    if (!preg_match('/^[0-9a-fA-F]{64}$/D', $s) || !preg_match('/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $h) || !atp_valid_did($d)) return null;
    return ['secret' => hex2bin($s), 'host' => $h, 'did' => $d];
}
/** https-Adresse der Webseite (client_id und Rücksprung) */
function lbl_site(): string {
    $s = rtrim(trim(setting('site_url', '')), '/');
    if (preg_match('#^https://[a-z0-9.-]+$#Di', $s)) return strtolower($s);
    require_once __DIR__ . '/domains.php';
    $m = (string)(dom_cfg()['main'] ?? '');
    if ($m === '') $m = preg_replace('/:\d+$/', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? '')));
    return preg_match('/^[a-z0-9.-]{1,253}$/D', $m) ? 'https://' . $m : 'https://localhost';
}
function lbl_client_id(): string { return lbl_site() . '/labels-client.json'; }
function lbl_redirect(): string { return lbl_site() . '/labels.php?cb=1'; }
/** client_uri muss ein übergeordneter Pfad von client_id sein – sonst lehnt der Anmeldeserver von Bluesky jede Anmeldung ab (oauth-provider client-manager.ts) */
function lbl_client_metadata(): array {
    return ['client_id' => lbl_client_id(), 'client_name' => 'GhostLabels', 'client_uri' => lbl_site() . '/', 'application_type' => 'web',
        'grant_types' => ['authorization_code'], 'response_types' => ['code'], 'scope' => 'atproto', 'redirect_uris' => [lbl_redirect()],
        'dpop_bound_access_tokens' => true, 'token_endpoint_auth_method' => 'none'];
}

/** keine neuen Abzeichen (Pause oder Wartung) – Abwählen und Entziehen gehen immer */
function lbl_paused(): bool {
    if (setting('lbl_pause', '0') === '1') return true;
    require_once __DIR__ . '/../core/security.php';
    return setting('maintenance', '0') === '1' && maintenance_window_active();
}
function lbl_kurz(string $did): string { return mb_substr($did, 0, 16) . '…'; }

/** Zeile für die Datenschutz-Tabelle (nur wenn eingerichtet) */
function lbl_datenschutz(): ?array {
    if (!lbl_conf()) return null;
    return ['GhostLabels (freiwillige Abzeichen für Bluesky)', 'Kennung des Bluesky-Kontos (DID), gewählte Abzeichen, Einwilligung mit Fassung und Zeitpunkt, Protokoll ohne IP-Adresse; freiwillig die Verknüpfung mit deiner GhostID', 'Abzeichen am Bluesky-Profil anzeigen; sie sind weltweit öffentlich', 'eigener Server; Abzeichen an Bluesky (USA) und jede Stelle des Netzwerks; beim Anmelden dein Bluesky-Anbieter und das Namensverzeichnis plc.directory', 'ja, ausdrückliche Einwilligung je Abzeichen (ab 16), jederzeit abwählbar', 'bis du alles entfernst; der Vermerk „zurückgezogen“ (Kennung und Abzeichen) bleibt dauerhaft, Protokoll 12 Monate'];
}

// ---------- kleine Helfer ----------
function lbl_q(string $sql, array $p = []): PDOStatement { $s = site_db()->prepare($sql); $s->execute($p); return $s; }
function lbl_row(string $sql, array $p = []): ?array { $s = lbl_q($sql, $p); $r = $s->fetch(PDO::FETCH_ASSOC); $s->closeCursor(); return $r ?: null; }
function lbl_all(string $sql, array $p = []): array { return lbl_q($sql, $p)->fetchAll(PDO::FETCH_ASSOC); }
/** Protokoll ohne IP; $actor: 'self' | 'u:<Nummer>' */
function lbl_log(string $actor, string $did, string $val, string $action): void {
    lbl_q('INSERT INTO lbl_log (at, actor, did, val, action) VALUES (?, ?, ?, ?, ?)', [time(), $actor, $did, $val, $action]);
}
/** Ratenbegrenzung: false = Grenze erreicht */
function lbl_rate(string $k, int $max, int $window): bool {
    lbl_q('DELETE FROM lbl_rate WHERE k = ? AND bis < ?', [$k, time()]);
    lbl_q('INSERT OR IGNORE INTO lbl_rate (k, n, bis) VALUES (?, 0, ?)', [$k, time() + $window]);
    return lbl_q('UPDATE lbl_rate SET n = n + 1 WHERE k = ? AND n < ?', [$k, $max])->rowCount() === 1;
}

// ---------- Abzeichen-Definitionen ----------
/** Kürzel => ['val','art','zustand','angelegt','name_de','name_en','text_de','text_en','eigen'] – Grundwerte zuerst; „eigen“ = eigener Text (nicht übersetzen) */
function lbl_defs(): array {
    $o = [];
    foreach (LBL_BASE as $val => [$art, $de, $en, $td, $te]) $o[$val] = ['val' => $val, 'art' => $art, 'zustand' => 'aktiv', 'angelegt' => 0, 'name_de' => $de, 'name_en' => $en, 'text_de' => $td, 'text_en' => $te, 'eigen' => false];
    foreach (lbl_custom() as $d) $o[$d['val']] = (isset(LBL_BASE[$d['val']]) ? ['art' => LBL_BASE[$d['val']][0]] : []) + $d + ['eigen' => !isset(LBL_BASE[$d['val']]) || lbl_base_changed($d)];
    return $o;
}
/** weicht ein Grundwert im Text vom Original ab? */
function lbl_base_changed(array $d): bool {
    return [$d['name_de'], $d['name_en'], $d['text_de'], $d['text_en']] !== array_slice(LBL_BASE[$d['val']], 1);
}
/** alles für den Abgleich: eigene Abzeichen und geänderte Grundwerte */
function lbl_custom(): array {
    return array_map(fn($r) => ['val' => (string)$r['val'], 'art' => (string)$r['art'], 'zustand' => (string)$r['zustand'], 'angelegt' => (int)$r['angelegt'],
        'name_de' => (string)$r['name_de'], 'name_en' => (string)$r['name_en'], 'text_de' => (string)$r['text_de'], 'text_en' => (string)$r['text_en']],
        lbl_all('SELECT * FROM lbl_badge_def ORDER BY val'));
}
/** nur die selbst angelegten */
function lbl_own(): array { return array_values(array_filter(lbl_custom(), fn($d) => !isset(LBL_BASE[$d['val']]))); }
function lbl_fassung(): int { return lbl_row('SELECT val FROM lbl_badge_def LIMIT 1') ? max(1, (int)setting('lbl_fassung', '0')) : 0; }
function lbl_adult_word(string $text): bool {
    $t = str_replace("\u{200D}", '', $text);   // Verbinder in Emojis; Ersatzschreibweisen (z. B. breite Buchstaben) auf normale zurückführen
    if (class_exists('Normalizer')) $t = Normalizer::normalize($t, Normalizer::FORM_KC) ?: $t;
    $t = mb_strtolower($t);
    if (preg_match('/(^|[^0-9])18\s*\+|\+\s*18($|[^0-9])/u', $t)) return true;
    foreach (preg_split('/[^\p{L}0-9]+/u', $t, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
        if (in_array($w, LBL_ADULT_WORDS, true)) return true;
        foreach (LBL_ADULT_STEMS as $s) if (str_starts_with($w, $s)) return true;
    }
    return false;
}
/** → '' (gültig) oder Fehlertext; $base: ein vorhandener Grundwert wird bearbeitet */
function lbl_def_why(array $d, bool $base = false): string {
    $val = (string)($d['val'] ?? '');
    $base = $base && isset(LBL_BASE[$val]);   // feste Kürzel gelten, wie sie sind („dj“ hat nur zwei Zeichen)
    if (!$base && !preg_match('/^[a-z][a-z-]{1,30}[a-z]$/D', $val)) return 'Kürzel: 3 bis 32 Zeichen, nur a–z und „-“, keine Ziffern.';
    if ((isset(LBL_BASE[$val]) && !$base) || in_array($val, LBL_RESERVED, true)) return 'Dieses Kürzel ist reserviert.';
    if (!in_array($d['art'] ?? '', ['selbst', 'vergabe'], true)) return 'Bitte eine Art wählen.';
    if (!in_array($d['zustand'] ?? '', ['aktiv', 'stillgelegt'], true)) return 'Unbekannter Zustand.';
    foreach (['name_de' => 64, 'name_en' => 64, 'text_de' => 300, 'text_en' => 300] as $k => $max) {
        $s = (string)($d[$k] ?? '');
        if (!mb_check_encoding($s, 'UTF-8') || preg_match('/^\s*$/u', $s) || mb_strlen($s) > $max || preg_match('/[\x00-\x08\x0b-\x1f\x7f]/', $s))
            return 'Name (höchstens 64 Zeichen) und Beschreibung (höchstens 300) in Deutsch und Englisch ausfüllen.';
        if (preg_match('/(?!\x{200D})[\p{Cc}\p{Cf}\p{Co}]/u', $s)) return 'Name oder Beschreibung enthält unsichtbare Zeichen. Bitte neu eintippen.';   // Null-Breite, Schreibrichtung …
    }
    foreach (['val', 'name_de', 'name_en', 'text_de', 'text_en'] as $k) if (lbl_adult_word((string)$d[$k])) return 'Keine 18+-Abzeichen: Bitte Wortwahl ändern.';
    return '';
}

// ---------- Rechte (serverseitig) ----------
function lbl_is_owner(array $u): bool { require_once __DIR__ . '/../core/roles.php'; return empty($u['preview']) && roles_is_real_owner($u); }
function lbl_may_manage(array $u): bool { return !empty($u['id']) && empty($u['preview']) && in_array('labels.manage', (array)($u['permissions'] ?? []), true); }
/** wer darf dieses Vergabe-Abzeichen vergeben? flauschbande: Recht labels.flausch; alles andere nur die echte Besitzerin */
function lbl_may_grant(array $u, string $val): bool {
    if (empty($u['id']) || !empty($u['preview'])) return false;
    if (lbl_is_owner($u)) return true;
    return $val === 'flauschbande' && in_array('labels.flausch', (array)($u['permissions'] ?? []), true);
}

/** Abzeichen anlegen ($new) oder bearbeiten (auch die 8 Grundwerte) – nur die echte Besitzerin. Kürzel und Art sind danach unveränderlich. */
function lbl_def_save(array $u, array $in, bool $new): string {
    if (!lbl_is_owner($u)) throw new LblError('Abzeichen bearbeitet nur die Besitzerin.');
    $line = fn(string $k) => trim((string)preg_replace('/[\s]+/u', ' ', is_string($in[$k] ?? null) ? $in[$k] : ''));
    $val = $line('val');
    $db = site_db();
    lbl_q("INSERT OR IGNORE INTO settings (key, value) VALUES ('lbl_fassung', '0')");
    $db->beginTransaction();
    try {
        // Sperre auf die Fassung: gleichzeitige Änderungen laufen nacheinander – Obergrenze und Fassung gelten auch dann
        lbl_q("UPDATE settings SET value = value WHERE key = 'lbl_fassung'");
        $last = (int)lbl_row("SELECT value FROM settings WHERE key = 'lbl_fassung'")['value'];
        $old = lbl_row('SELECT * FROM lbl_badge_def WHERE val = ?', [$val]);
        if ($new && $old) throw new LblError('Dieses Kürzel ist schon vergeben und bleibt es.');
        $base = !$new ? (LBL_BASE[$val] ?? null) : null;
        if (!$new && !$old && !$base) throw new LblError('Dieses Abzeichen gibt es nicht.');
        $d = ['val' => $val, 'art' => $base ? $base[0] : ($old ? (string)$old['art'] : $line('art')), 'zustand' => $new ? 'aktiv' : $line('zustand'),
            'name_de' => $line('name_de'), 'name_en' => $line('name_en'), 'text_de' => $line('text_de'), 'text_en' => $line('text_en')];
        if ($why = lbl_def_why($d, $base !== null)) throw new LblError($why);
        if ($new && count(lbl_own()) >= LBL_MAX_CUSTOM) throw new LblError('Mehr als ' . LBL_MAX_CUSTOM . ' eigene Abzeichen gehen nicht.');
        $now = time();
        if (!$old) lbl_q('INSERT INTO lbl_badge_def (val, art, zustand, angelegt, name_de, name_en, text_de, text_en) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$d['val'], $d['art'], $d['zustand'], $base ? 1 : $now, $d['name_de'], $d['name_en'], $d['text_de'], $d['text_en']]);
        else lbl_q('UPDATE lbl_badge_def SET zustand = ?, name_de = ?, name_en = ?, text_de = ?, text_en = ? WHERE val = ?',
            [$d['zustand'], $d['name_de'], $d['name_en'], $d['text_de'], $d['text_en'], $val]);
        set_setting('lbl_fassung', (string)max($now, $last + 1));   // immer größer als früher, auch in derselben Sekunde
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    audit('labels.definition', ($new ? 'angelegt: ' : 'geändert: ') . $val . ' (' . $d['zustand'] . ')', 'info', $u);
    return $new ? 'Abzeichen angelegt.' : 'Abzeichen gespeichert.';
}

/** Grundwert wieder mit den ursprünglichen Namen und Texten */
function lbl_def_reset(array $u, string $val): string {
    if (!isset(LBL_BASE[$val])) throw new LblError('Nur die festen Abzeichen haben einen ursprünglichen Text.');
    [, $de, $en, $td, $te] = LBL_BASE[$val];
    lbl_def_save($u, ['val' => $val, 'zustand' => lbl_defs()[$val]['zustand'], 'name_de' => $de, 'name_en' => $en, 'text_de' => $td, 'text_en' => $te], false);
    return 'Ursprünglicher Text wiederhergestellt.';
}

// ---------- Anmeldung ----------
/** Zwischenstand speichern; $flowId = Zufallswert der Browser-Sitzung */
function lbl_login_start(string $input, string $flowId): string {
    $r = atp_start($input, lbl_client_id(), lbl_redirect());
    $f = $r['flow'];
    lbl_q('DELETE FROM lbl_state WHERE expires < ?', [time()]);
    lbl_q('INSERT INTO lbl_state (state, sess, did, data, expires) VALUES (?, ?, ?, ?, ?)',
        [hash('sha256', $f['state']), hash('sha256', $flowId), $f['did'], crypto_encrypt('labels', $f), time() + LBL_STATE_TTL]);
    return $r['url'];
}
/** Rückkehr: state einmalig und an die Sitzung gebunden → ['did', 'handle'] */
function lbl_login_finish(array $q, string $flowId): array {
    $state = is_string($q['state'] ?? null) ? $q['state'] : '';
    $fail = 'Die Anmeldung ist abgelaufen. Bitte noch einmal beginnen.';
    $key = hash('sha256', $state);
    $row = $state !== '' ? lbl_row('SELECT * FROM lbl_state WHERE state = ?', [$key]) : null;
    if (!$row || $flowId === '' || !hash_equals((string)$row['sess'], hash('sha256', $flowId))) throw new LblError($fail);
    if (lbl_q('DELETE FROM lbl_state WHERE state = ?', [$key])->rowCount() !== 1 || (int)$row['expires'] < time()) throw new LblError($fail);
    $flow = crypto_decrypt('labels', (string)$row['data']);
    if (!is_array($flow) || !hash_equals((string)($flow['state'] ?? ''), $state)) throw new LblError($fail);
    return atp_finish($flow, $q);
}

// ---------- Personen und Abzeichen ----------
/** Kürzel => Zeile */
function lbl_badges(string $did): array {
    $o = []; foreach (lbl_all('SELECT * FROM lbl_badge WHERE did = ?', [$did]) as $r) $o[(string)$r['val']] = $r;
    return $o;
}
function lbl_blocked(string $did): bool { return lbl_row('SELECT did FROM lbl_block WHERE did = ?', [$did]) !== null; }
/** offene, nicht abgelaufene Einladungen: Kürzel => Zeile */
function lbl_invites(string $did): array { return array_filter(lbl_badges($did), fn($r) => $r['state'] === 'invited' && (int)$r['invite_expires'] > time()); }
function lbl_person_touch(string $did): void {
    $now = time();
    lbl_q('INSERT OR IGNORE INTO lbl_person (did, user_id, age_ok, first_seen, updated) VALUES (?, NULL, 0, ?, ?)', [$did, $now, $now]);
    lbl_q('UPDATE lbl_person SET age_ok = 1, updated = ? WHERE did = ?', [$now, $did]);
}
/** neue Zustimmung: Voraussetzungen (Alter/Einwilligung, Pause, Sperre, Definition, Tagesgrenze) */
function lbl_consent_check(string $did, string $val, bool $consent, string $art): void {
    $d = lbl_defs()[$val] ?? null;
    if (!$d || $d['art'] !== $art) throw new LblError('Dieses Abzeichen gibt es nicht.');
    if ($d['zustand'] !== 'aktiv') throw new LblError('Dieses Abzeichen wird nicht mehr vergeben.');
    if (!$consent) throw new LblError('Ohne deine Einwilligung (und mindestens 16 Jahre) wird nichts veröffentlicht.');
    if (lbl_paused()) throw new LblError('Gerade werden keine neuen Abzeichen vergeben. Abwählen geht weiterhin.');
    if (lbl_blocked($did)) throw new LblError('Für dieses Konto werden keine neuen Abzeichen vergeben.');
    if (!lbl_rate('chg:' . $did, LBL_CHANGES_PER_DAY, 86400)) throw new LblError('Zu viele Änderungen heute. Bitte morgen noch einmal.');
}
/** selbst wählen */
function lbl_enable(string $did, string $val, bool $consent): void {
    lbl_consent_check($did, $val, $consent, 'selbst');
    $now = time();
    lbl_person_touch($did);
    lbl_put($did, $val, 'self', "state = 'on', source = 'self', granted_by = NULL, consent_version = ?, consented_at = ?, changed_at = ?, invite_expires = NULL", [LBL_CONSENT_VERSION, $now, $now]);
    lbl_log('self', $did, $val, 'an');
}
/** Einladung annehmen */
function lbl_accept(string $did, string $val, bool $consent): void {
    if (!isset(lbl_invites($did)[$val])) throw new LblError('Diese Einladung gibt es nicht mehr.');
    lbl_consent_check($did, $val, $consent, 'vergabe');
    $now = time();
    $ms = lbl_ms();
    $n = lbl_q("UPDATE lbl_badge SET state = 'on', consent_version = ?, consented_at = ?, changed_at = ?, invite_expires = NULL, " . LBL_SEIT . " WHERE did = ? AND val = ? AND state = 'invited' AND invite_expires > ?",
        [LBL_CONSENT_VERSION, $now, $now, $ms, $ms, $did, $val, $now])->rowCount();
    if ($n !== 1) throw new LblError('Diese Einladung gibt es nicht mehr.');
    lbl_person_touch($did);
    lbl_log('self', $did, $val, 'angenommen');
}
/** SQL für „seit“: jetzt in ms, aber immer größer als bisher (auch bei zurückgestellter Uhr); zwei Werte: [ms, ms] */
const LBL_SEIT = 'seit = CASE WHEN seit >= ? THEN seit + 1 ELSE ? END';
function lbl_ms(): int { return (int)floor(microtime(true) * 1000); }
/**
 * Zeile neu anlegen bzw. ändern. Eine gleichzeitige Rücknahme kann die noch nicht ausgelieferte Zeile dazwischen löschen – dann noch einmal.
 * $where begrenzt die Änderung (z. B. nie ein vorhandenes „an“ überschreiben).
 */
function lbl_put(string $did, string $val, string $source, string $set, array $p, string $where = ''): void {
    for ($try = 0; $try < 3; $try++) {
        lbl_q("INSERT OR IGNORE INTO lbl_badge (did, val, state, sent_at, seit, source, consent_version, consented_at, changed_at) VALUES (?, ?, 'off', 0, 0, ?, '', 0, ?)", [$did, $val, $source, time()]);
        $ms = lbl_ms();
        if (lbl_q('UPDATE lbl_badge SET ' . $set . ', ' . LBL_SEIT . ' WHERE did = ? AND val = ?' . $where, array_merge($p, [$ms, $ms, $did, $val]))->rowCount() === 1) return;
        if ($where !== '' && lbl_row('SELECT val FROM lbl_badge WHERE did = ? AND val = ?', [$did, $val])) return;
    }
    throw new LblError('Gerade wurde das Abzeichen woanders geändert. Bitte noch einmal.');
}
/**
 * abwählen, ablehnen oder entziehen – geht immer. Erst „aus“ setzen (ab da markiert der Abgleich nichts mehr), dann die nie
 * ausgelieferte Zeile ganz löschen.
 */
function lbl_off(string $did, string $val, string $actor, string $action): bool {
    // länger „an“ und nie abgeholt: Dienst steht – oder die Datenbank wurde zurückgespielt und das Abzeichen ist doch öffentlich
    if (lbl_row("SELECT val FROM lbl_badge WHERE did = ? AND val = ? AND state <> 'off' AND sent_at = 0 AND changed_at < ?", [$did, $val, time() - 60])) lbl_nachtragen($did);
    $ms = lbl_ms();
    if (lbl_q("UPDATE lbl_badge SET state = 'off', changed_at = ?, invite_expires = NULL, " . LBL_SEIT . " WHERE did = ? AND val = ? AND state <> 'off'",
        [time(), $ms, $ms, $did, $val])->rowCount() !== 1) return false;
    lbl_q("DELETE FROM lbl_badge WHERE did = ? AND val = ? AND state = 'off' AND sent_at = 0", [$did, $val]);
    lbl_log($actor, $did, $val, $action);
    return true;
}
/** „alles entfernen“: alle Abzeichen aus, Verknüpfung, Einwilligungsdetails und Protokoll löschen; (did, val, aus) bleibt nur für schon ausgelieferte */
function lbl_forget(string $did): void {
    lbl_nachtragen($did);
    $ms = lbl_ms();
    lbl_q("UPDATE lbl_badge SET state = 'off', source = '', granted_by = NULL, consent_version = '', consented_at = 0, changed_at = 0, invite_expires = NULL, " . LBL_SEIT . " WHERE did = ?", [$ms, $ms, $did]);
    lbl_q('DELETE FROM lbl_badge WHERE did = ? AND sent_at = 0', [$did]);
    foreach (['lbl_person', 'lbl_log', 'lbl_state'] as $t) lbl_q('DELETE FROM ' . $t . ' WHERE did = ?', [$did]);
}

/**
 * Nach einem Rückspiel der Datenbank kann ein veröffentlichtes Abzeichen hier fehlen – die Person sähe es nicht und könnte es nicht abwählen.
 * Fragt nur den eigenen Labeler (öffentliches queryLabels) und trägt nach: fehlende Zeile als „an“ (abwählbar), vorhandene als ausgeliefert.
 * Ohne $did für alle Konten (tägliches Aufräumen). Nicht erreichbar oder unklar = nichts ändern. → Zahl der nachgetragenen Zeilen
 */
function lbl_nachtragen(?string $did = null, float $sec = 5): int {
    if (!$c = lbl_conf()) return 0;
    $n = 0; $cursor = ''; $dl = microtime(true) + $sec; $tail = '/app.bsky.actor.profile/self'; $defs = lbl_defs();
    for ($page = 0; $page < 1000; $page++) {
        if ($page) usleep(120000);   // unter der Bremse des Labelers (10 je Sekunde)
        $r = atp_fetch('GET', 'https://' . $c['host'] . '/xrpc/com.atproto.label.queryLabels?' . http_build_query(['uriPatterns' => $did === null ? 'at://*' : 'at://' . $did . $tail, 'limit' => 100]
            + ($cursor !== '' ? ['cursor' => $cursor] : []), '', '&', PHP_QUERY_RFC3986), [], '', $dl);
        $j = $r['code'] === 200 ? json_decode($r['body'], true) : null;
        if (!is_array($j) || !is_array($j['labels'] ?? null) || !$j['labels']) break;
        foreach ($j['labels'] as $l) {
            if (!is_array($l) || ($l['src'] ?? '') !== $c['did'] || !empty($l['neg']) || !is_string($l['uri'] ?? null) || !is_string($l['val'] ?? null)) continue;
            $d = str_starts_with($l['uri'], 'at://') && str_ends_with($l['uri'], $tail) ? substr($l['uri'], 5, -strlen($tail)) : '';
            if (!atp_valid_did($d) || ($did !== null && $d !== $did) || !preg_match('/^[a-z][a-z-]{0,62}[a-z]$/D', $l['val'])) continue;
            $ms = lbl_ms(); $at = is_string($l['cts'] ?? null) ? (int)strtotime($l['cts']) : 0;
            if (lbl_q("INSERT OR IGNORE INTO lbl_badge (did, val, state, sent_at, seit, source, consent_version, consented_at, changed_at) VALUES (?, ?, 'on', ?, ?, ?, '', ?, ?)",
                [$d, $l['val'], $ms, $ms, ($defs[$l['val']]['art'] ?? 'selbst') === 'vergabe' ? 'grant' : 'self', $at, $at])->rowCount() === 1) { $n++; lbl_log('system', $d, $l['val'], 'nachgetragen'); }
            else lbl_q('UPDATE lbl_badge SET sent_at = ? WHERE did = ? AND val = ? AND sent_at = 0', [$ms, $d, $l['val']]);
        }
        $next = $j['cursor'] ?? '';
        if ($did !== null || !is_string($next) || !preg_match('/^\d{1,15}$/D', $next) || $next === $cursor) break;
        $cursor = $next;
    }
    return $n;
}

// ---------- GhostID (freiwillig) ----------
function lbl_link(string $did, int $uid): void {
    $now = time();
    lbl_q('INSERT OR IGNORE INTO lbl_person (did, user_id, age_ok, first_seen, updated) VALUES (?, NULL, 0, ?, ?)', [$did, $now, $now]);
    lbl_q('UPDATE lbl_person SET user_id = ?, updated = ? WHERE did = ?', [$uid, $now, $did]);
}
function lbl_unlink(string $did): void { lbl_q('UPDATE lbl_person SET user_id = NULL WHERE did = ?', [$did]); }
function lbl_linked_uid(string $did): int { return (int)(lbl_row('SELECT user_id FROM lbl_person WHERE did = ?', [$did])['user_id'] ?? 0); }
function lbl_user_dids(int $uid): array { return $uid > 0 ? array_column(lbl_all('SELECT did FROM lbl_person WHERE user_id = ?', [$uid]), 'did') : []; }

/** Auskunft zu einem Bluesky-Konto */
function lbl_export(string $did): array {
    $p = lbl_row('SELECT age_ok, first_seen, updated, user_id FROM lbl_person WHERE did = ?', [$did]);
    $b = lbl_row('SELECT reason, at FROM lbl_block WHERE did = ?', [$did]);
    $t = fn($v) => (int)$v > 0 ? date('c', (int)$v) : null;
    return ['did' => $did, 'exported' => date('c'),
        'person' => $p ? ['mindestens_16' => (bool)$p['age_ok'], 'seit' => $t($p['first_seen']), 'geaendert' => $t($p['updated']), 'mit_ghostid_verknuepft' => (int)$p['user_id'] > 0] : null,
        'abzeichen' => array_map(fn($r) => ['abzeichen' => $r['val'], 'stand' => ['on' => 'an', 'off' => 'aus', 'invited' => 'eingeladen'][$r['state']] ?? $r['state'],
            'herkunft' => $r['source'] === 'grant' ? 'vergeben' : ($r['source'] === 'self' ? 'selbst' : ''), 'einwilligung_fassung' => $r['consent_version'],
            'eingewilligt' => $t($r['consented_at']), 'geaendert' => $t($r['changed_at'])], array_values(lbl_badges($did))),
        'sperre' => $b ? ['grund' => (string)$b['reason'], 'seit' => $t($b['at'])] : null,
        'protokoll' => array_map(fn($r) => ['wann' => $t($r['at']), 'abzeichen' => $r['val'], 'vorgang' => $r['action'], 'durch' => $r['actor'] === 'self' ? 'dich' : 'GhostNode'],
            lbl_all('SELECT at, actor, val, action FROM lbl_log WHERE did = ? ORDER BY id', [$did]))];
}
function lbl_export_user(int $uid): array { return array_map('lbl_export', lbl_user_dids($uid)); }
/** Kontolöschung (GhostID): verknüpfte Bluesky-Konten wie „alles entfernen“; eigene Handlungen als Team-Mitglied anonymisiert KL_REGELN */
function lbl_delete_user(int $uid): void {
    foreach (lbl_user_dids($uid) as $did) lbl_forget($did);
}

/** abgelaufene Einladungen, state, Nonces, Zähler und Protokoll nach 12 Monaten */
function lbl_cleanup(?int $now = null): int {
    $now = $now ?? time();
    $ms = lbl_ms();
    $n = lbl_q("UPDATE lbl_badge SET state = 'off', changed_at = ?, invite_expires = NULL, " . LBL_SEIT . " WHERE state = 'invited' AND invite_expires < ?", [$now, $ms, $ms, $now])->rowCount();
    lbl_q("DELETE FROM lbl_badge WHERE state = 'off' AND sent_at = 0");
    $n += lbl_q('DELETE FROM lbl_state WHERE expires < ?', [$now])->rowCount();
    $n += lbl_q('DELETE FROM lbl_nonce WHERE at < ?', [$now - LBL_NONCE_TTL])->rowCount();
    $n += lbl_q('DELETE FROM lbl_rate WHERE bis < ?', [$now])->rowCount();
    $n += lbl_q('DELETE FROM lbl_log WHERE at < ?', [$now - LBL_LOG_DAYS * 86400])->rowCount();
    return $n;
}

// ---------- Vergabe und Moderation (Zentrale) ----------
/** Einladung: erst nach Zustimmung der Person „an“; verfällt nach 30 Tagen */
function lbl_invite(array $u, string $who, string $val): string {
    $d = lbl_defs()[$val] ?? null;
    if (!$d || $d['art'] !== 'vergabe') throw new LblError('Dieses Abzeichen wird nicht vergeben.');
    if (!lbl_may_grant($u, $val)) throw new LblError('Dieses Abzeichen darfst du nicht vergeben.');
    if ($d['zustand'] !== 'aktiv') throw new LblError('Dieses Abzeichen ist stillgelegt.');
    if (lbl_paused()) throw new LblError('Pause oder Wartung: gerade keine neuen Vergaben.');
    if (!lbl_rate('inv:u' . (int)$u['id'], 200, 86400)) throw new LblError('Zu viele Einladungen heute.');
    $id = atp_identity($who, microtime(true) + ATP_DEADLINE);
    $did = $id['did'];
    if (lbl_blocked($did)) throw new LblError('Dieses Konto ist für neue Abzeichen gesperrt.');
    $now = time();
    lbl_put($did, $val, 'grant', "state = 'invited', source = 'grant', granted_by = ?, consent_version = '', consented_at = 0, changed_at = ?, invite_expires = ?",
        [(int)$u['id'], $now, $now + LBL_INVITE_DAYS * 86400], " AND state <> 'on'");
    if ((lbl_badges($did)[$val]['state'] ?? '') === 'on') throw new LblError('Dieses Konto hat das Abzeichen schon.');
    lbl_log('u:' . (int)$u['id'], $did, $val, 'eingeladen');
    audit('labels.eingeladen', $val . ' · ' . lbl_kurz($did), 'info', $u);
    return 'Einladung für @' . $id['handle'] . ' angelegt. Sichtbar wird das Abzeichen erst, wenn die Person unter labels.php zustimmt.';
}
function lbl_revoke(array $u, string $did, string $val): string {
    if (!lbl_may_manage($u) && !(isset(lbl_defs()[$val]) && lbl_defs()[$val]['art'] === 'vergabe' && lbl_may_grant($u, $val))) throw new LblError('Dafür fehlt das Recht.');
    if (!lbl_off($did, $val, 'u:' . (int)($u['id'] ?? 0), 'entzogen')) throw new LblError('Nichts zu entziehen.');
    audit('labels.entzogen', $val . ' · ' . lbl_kurz($did), 'info', $u);
    return 'Entzogen.';
}
/** alle Abzeichen eines Werts zurückziehen */
function lbl_revoke_all(array $u, string $val): int {
    if (!lbl_may_manage($u) && !lbl_is_owner($u)) throw new LblError('Dafür fehlt das Recht.');
    $n = 0;
    lbl_nachtragen(null, 15);
    foreach (lbl_all("SELECT did FROM lbl_badge WHERE val = ? AND state <> 'off'", [$val]) as $r) if (lbl_off((string)$r['did'], $val, 'u:' . (int)$u['id'], 'entzogen')) $n++;
    audit('labels.alle_entzogen', $val . ' · ' . $n . ' Konten', 'info', $u);
    return $n;
}
/** sperren (keine neuen Abzeichen), auf Wunsch gleich alle entziehen */
function lbl_block(array $u, string $who, string $reason, bool $removeAll): string {
    if (!lbl_may_manage($u)) throw new LblError('Dafür fehlt das Recht.');
    $who = trim($who);
    $did = atp_valid_did($who) ? $who : atp_identity($who, microtime(true) + ATP_DEADLINE)['did'];
    lbl_q('INSERT OR REPLACE INTO lbl_block (did, reason, by_user, at) VALUES (?, ?, ?, ?)', [$did, mb_substr(trim($reason), 0, 200), (int)$u['id'], time()]);
    lbl_nachtragen($did);
    foreach (lbl_badges($did) as $val => $r) if ($removeAll || $r['state'] === 'invited') lbl_off($did, (string)$val, 'u:' . (int)$u['id'], 'entzogen');
    lbl_log('u:' . (int)$u['id'], $did, '', 'gesperrt');
    audit('labels.gesperrt', lbl_kurz($did), 'security', $u);
    return 'Gesperrt.';
}
function lbl_unblock(array $u, string $did): string {
    if (!lbl_may_manage($u)) throw new LblError('Dafür fehlt das Recht.');
    if (lbl_q('DELETE FROM lbl_block WHERE did = ?', [$did])->rowCount() !== 1) throw new LblError('Dieses Konto ist nicht gesperrt.');
    lbl_log('u:' . (int)$u['id'], $did, '', 'entsperrt');
    audit('labels.entsperrt', lbl_kurz($did), 'security', $u);
    return 'Sperre aufgehoben.';
}
function lbl_pause_set(array $u, bool $on): string {
    if (!lbl_may_manage($u)) throw new LblError('Dafür fehlt das Recht.');
    set_setting('lbl_pause', $on ? '1' : '0');
    audit('labels.pause', $on ? 'an' : 'aus', 'info', $u);
    return $on ? 'Pause an: keine neuen Abzeichen. Abwählen geht weiterhin.' : 'Pause aus.';
}

// ---------- Abgleich mit dem Signier-Dienst (SYNC.md) ----------
/**
 * Eine Seite ab dem Paar $after → [Zeilen, weitere?, letztes Paar der Seite]. Reihenfolge ist wichtig: ERST „ausgeliefert“ vermerken
 * (eigene, sofort gültige Änderung), DANN lesen und nur vermerkte Zeilen nennen. So steht nie ein „an“ in der Antwort, dessen Zeile eine
 * gleichzeitige Rücknahme noch löschen könnte; bricht der Abruf ab, zählt die Zeile im Zweifel als ausgeliefert.
 */
function lbl_sync_rows(array $after): array {
    $from = '(did > ? OR (did = ? AND val > ?))'; $p = [$after[0], $after[0], $after[1]];
    $where = "(state = 'on' OR sent_at > 0) AND " . $from;
    $keys = lbl_all('SELECT did, val FROM lbl_badge WHERE ' . $where . ' ORDER BY did, val LIMIT ' . (LBL_PAGE + 1), $p);
    $more = count($keys) > LBL_PAGE;
    $to = ''; $tp = []; $last = null;
    if ($more) { $k = $keys[LBL_PAGE - 1]; $last = [$k['did'], $k['val']]; $to = ' AND (did < ? OR (did = ? AND val <= ?))'; $tp = [$k['did'], $k['did'], $k['val']]; }
    lbl_q("UPDATE lbl_badge SET sent_at = ? WHERE state = 'on' AND sent_at = 0 AND " . $from . $to, array_merge([lbl_ms()], $p, $tp));
    $rows = lbl_all('SELECT did, val, state, seit FROM lbl_badge WHERE sent_at > 0 AND ' . $from . $to . ' ORDER BY did, val LIMIT ' . (LBL_PAGE + 1), array_merge($p, $tp));
    if (count($rows) > LBL_PAGE) {   // zwischendurch dazugekommen: Rest auf die nächste Seite
        array_pop($rows); $k = $rows[LBL_PAGE - 1]; $last = [$k['did'], $k['val']]; $more = true;
    }
    return [$rows, $more, $last];
}
/**
 * Anfrage prüfen und beantworten. $srv = $_SERVER → [Status, Kopfzeilen, Körper]. Bei jedem Fehler nur Status, leerer Körper.
 */
function lbl_sync(array $srv): array {
    $c = lbl_conf();
    if (!$c) return [404, [], ''];
    if (($srv['REQUEST_METHOD'] ?? '') !== 'GET') return [405, [], ''];
    $zeit = (string)($srv['HTTP_X_GN_LABELS_ZEIT'] ?? '');
    $nonce = (string)($srv['HTTP_X_GN_LABELS_NONCE'] ?? '');
    $sig = (string)($srv['HTTP_X_GN_LABELS_SIGNATUR'] ?? '');
    $query = (string)($srv['QUERY_STRING'] ?? '');
    $now = (int)($GLOBALS['__lbl_now'] ?? time());   // Test-Haken: fester Zeitpunkt für den Test-Vektor
    if (!preg_match('/^\d{1,12}$/D', $zeit) || abs($now - (int)$zeit) > LBL_SKEW || !preg_match('/^[0-9a-f]{32}$/D', $nonce)
        || !hash_equals(hash_hmac('sha256', implode("\n", ['GNLS1-REQ', 'GET', '/labelsync.php', $query, $zeit, $nonce]), $c['secret']), $sig)) return [403, [], ''];
    lbl_q('DELETE FROM lbl_nonce WHERE at < ?', [$now - LBL_NONCE_TTL]);
    try { lbl_q('INSERT INTO lbl_nonce (nonce, at) VALUES (?, ?)', [$nonce, $now]); }
    catch (PDOException $e) { return [403, [], '']; }   // schon benutzt
    $after = ['', ''];
    if ($query !== '') {
        $raw = preg_match('/^nach=([A-Za-z0-9_-]{1,400})$/D', $query, $m) ? base64_decode(strtr($m[1], '-_', '+/'), true) : false;
        $p = $raw === false ? [] : explode(' ', $raw);
        if (count($p) !== 2 || !atp_valid_did($p[0]) || !preg_match('/^[a-z-]{1,64}$/D', $p[1])) return [400, [], ''];
        $after = $p;
    }
    [$rows, $more, $last] = lbl_sync_rows($after);
    $fassung = lbl_fassung();   // vor den Definitionen lesen
    $out = ['ok' => true, 'v' => 1, 'stand' => $now, 'fassung' => $fassung, 'vollstaendig' => !$more];
    if ($more) $out['weiter'] = atp_b64($last[0] . ' ' . $last[1]);
    if ($query === '') $out['abzeichen'] = lbl_custom();
    $out['liste'] = array_map(fn($r) => ['did' => (string)$r['did'], 'val' => (string)$r['val'], 'soll' => $r['state'] === 'on' ? 'an' : 'aus', 'seit' => (int)$r['seit']], $rows);
    $body = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if ($query === '' && (int)setting('lbl_last_sync', '0') < $now - 60) set_setting('lbl_last_sync', (string)$now);
    return [200, ['Content-Type: application/json', 'X-GN-Labels-Signatur: ' . hash_hmac('sha256', "GNLS1-RES\n" . $nonce . "\n" . hash('sha256', $body), $c['secret'])], $body];
}
