<?php
/**
 * 📝 GhostPad (CryptPad) – Teil der Webseite. CryptPad selbst (AGPL-3.0-or-later, github.com/cryptpad/cryptpad) läuft auf cdocs.<domain>
 * (Sandbox cdocs-sandbox.<domain>; ältere Installationen bis „ghostnode docs umziehen“ auf docs./docs-sandbox.), eingerichtet mit „ghostnode docs install“ (Block „gn-docs“ in server/ghostnode-root.sh), und meldet sich
 * über „Mit GhostID anmelden“ an: OIDC-App „docs“ (inc/modules/oidc.php), Recht docs.access, offizielles SSO-Plugin cryptpad/sso.
 *
 * Ende-zu-Ende-Verschlüsselung: CryptPad verschlüsselt im Browser. Die Webseite ist nur der Anmelde-Dienst – sie sieht keine Inhalte.
 * GhostNode verlangt in CryptPad zusätzlich ein eigenes CryptPad-Passwort (sso.js: cpPassword + forceCpPassword), denn ohne dieses
 * Passwort leitet CryptPad die Schlüssel nur aus einem Wert ab, den der CryptPad-Server speichert (Plugin cryptpad/sso 1.0.0, sso-utils.js /
 * www/ssoauth/main.js gelesen) – dann könnte, wer den Server und die Anmeldung kontrolliert, die Schlüssel nachbilden.
 *
 * Hier: Adresse des Dienstes, Inhalt des Widgets „📝 Dokumente“, die einmalige Vorgabe „Mitglieder dürfen Dokumente nutzen“ und die Zahlen
 * für die Admin-Karte. Nie 18+: keine NSFW-Verknüpfung, CryptPad ist ein normaler Bereich der Webseite.
 */
require_once __DIR__ . '/oidc.php';

/** Dokument-Arten von CryptPad 2026.10 (www/<pfad>/): Pfad => [Symbol, Name, braucht den Office-Teil (install-office.sh)] */
const DOCS_TYPES = [
    'pad'          => ['📝', 'Text', false],
    'sheet'        => ['📊', 'Tabelle', true],
    'doc'          => ['📄', 'Dokument (Word)', true],
    'presentation' => ['📽️', 'Präsentation', true],
    'whiteboard'   => ['🖍️', 'Whiteboard', false],
    'diagram'      => ['🔀', 'Diagramm', false],
    'form'         => ['📋', 'Formular', false],
    'kanban'       => ['🗂️', 'Kanban', false],
    'code'         => ['💻', 'Code & Markdown', false],
    'slide'        => ['🎞️', 'Markdown-Folien', false],
];
/** Schnellknöpfe im Widget: Art (Pfad in DOCS_TYPES) => Beschriftung. Nur Arten, die dieser Server anbietet (Tabelle braucht den Office-Teil). */
const DOCS_QUICK = ['kanban' => 'Neues Board (Kanban)', 'pad' => 'Neues Dokument', 'sheet' => 'Neue Tabelle', 'form' => 'Neues Formular'];
/**
 * Vorlagen zum Herunterladen: Dateiname => Anzeigename; liegen auf https://<docs-host>/customize/vorlagen/<Dateiname> (Ordner „customize“ von CryptPad,
 * gepflegt von „ghostnode docs“). Die Namen sind Platzhalter, bis die Dateien feststehen – hier ist die einzige Stelle zum Anpassen.
 */
const DOCS_TEMPLATES_PATH = 'customize/vorlagen/';
const DOCS_TEMPLATES = ['event-planung.json' => 'Event-Planung (Board)', 'meeting-notizen.md' => 'Meeting-Notizen', 'dienstplan-event.md' => 'Dienstplan fürs Event', 'checkliste-welt-update.md' => 'Checkliste Welt-Update'];
/** einmalige Vorgabe erledigt (danach entscheidet allein die Rollen-Verwaltung) */
const DOCS_SEED_SETTING = 'docs_access_seeded';

/** Adresse von GhostPad vor einem Umzug („docs.example.org“) oder '' – alte Links und Schlüssel werden weiter angenommen */
function docs_alt_host(): string {
    $h = strtolower(trim((string)setting('docs_alt_host', '')));
    return preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$/', $h) ? $h : '';
}
/** https://cdocs.<domain>/ oder '' (nicht eingerichtet) – aus der OIDC-App, gleiche strenge Prüfung wie die Leiste (sitenav_service_urls) */
function docs_url(): string { return sitenav_service_urls()['docs'] ?? ''; }
/** Einstieg in GhostDocs (Collabora für GhostCloud) oder '' – nur wenn Office an ist: https://docs.<domain>/ nach dem Umzug, sonst GhostCloud-Dateien */
function ghostdocs_url(): string { return sitenav_service_urls()['gdocs'] ?? ''; }
/** GhostDocs zeigen? Office an UND die Person darf GhostCloud nutzen */
function ghostdocs_allowed(?array $u): bool { return ghostdocs_url() !== '' && $u !== null && in_array('cloud.access', (array)($u['permissions'] ?? []), true); }
/** Office-Teil (Tabellen, Word, Präsentationen) eingerichtet? Meldet ghostnode-root.sh über tools/docs-oidc.php */
function docs_office(): bool { return setting('docs_office', '0') === '1'; }
/** Speicher je Konto in MB (CryptPad defaultStorageLimit) – nur Anzeige; eingestellt wird mit „ghostnode docs quota MB“ */
function docs_quota_mb(): int { return max(0, (int)setting('docs_quota_mb', '0')); }
function docs_user_allowed(?array $u): bool { return $u !== null && in_array('docs.access', (array)($u['permissions'] ?? []), true); }

/** Arten, die dieser Server anbietet (Office-Arten nur mit Office-Teil) */
function docs_types(?bool $office = null): array {
    $office = $office ?? docs_office();
    return array_filter(DOCS_TYPES, fn($t) => $office || !$t[2]);
}

/** Inhalt des Widgets – nur mit Recht docs.access; Links öffnen CryptPad in einem neuen Tab (keine Skripte, nur Verweise) */
function docs_widget_html(?array $u, ?string $base = null): string {
    if (!docs_user_allowed($u)) return '';
    $base = $base ?? docs_url();
    if (!preg_match('#^https://[a-z0-9.-]+/$#', $base)) return '<div class="wg-empty">Die Dokumente sind hier noch nicht eingerichtet (Server: <code>ghostnode docs install</code>).</div>';
    $a = fn(string $path, string $inner, string $cls, string $label) => '<a class="' . $cls . '" href="' . e($base . $path) . '" target="_blank" rel="noopener noreferrer" aria-label="' . e($label) . ' (neuer Tab)">' . $inner . '</a>';
    $types = docs_types();
    $h = '<div class="docs-quick" role="list" aria-label="Schnell anlegen">';
    foreach (DOCS_QUICK as $path => $label) if (isset($types[$path])) $h .= '<span role="listitem">' . $a($path . '/', e($label), 'btn btn-sm docs-q', $label) . '</span>';
    $h .= '</div><div class="docs-new" role="list">';
    foreach (docs_types() as $path => [$icon, $name]) $h .= '<span role="listitem">' . $a($path . '/', '<i aria-hidden="true">' . gn_sym((string)$icon) . '</i><span>' . e($name) . '</span>', 'docs-type', 'Neu: ' . $name) . '</span>';
    $h .= '</div>';
    $h .= '<h4 class="docs-sub">Vorlagen</h4><ul class="docs-tpl">';
    foreach (DOCS_TEMPLATES as $file => $name) $h .= '<li><a href="' . e($base . DOCS_TEMPLATES_PATH . rawurlencode($file)) . '" download target="_blank" rel="noopener noreferrer" aria-label="Vorlage ' . e($name) . ' herunterladen">' . e($name) . '</a></li>';
    $h .= '</ul><p class="docs-hint">Vorlage herunterladen, neues Dokument öffnen, dort „Datei ▸ Importieren“ wählen.</p>';
    $h .= '<div class="docs-foot">' . $a('drive/', 'Meine Dokumente ↗', 'btn btn-sm btn-gold', 'Meine Dokumente') . '</div>'
        . '<p class="docs-hint">Ende-zu-Ende-verschlüsselt: Inhalte werden in deinem Browser verschlüsselt – GhostNode kann sie nicht lesen. '
        . 'Beim ersten Mal legst du dafür ein eigenes CryptPad-Passwort fest. Vergisst du es, sind die Dokumente verloren – niemand kann sie wiederherstellen.</p>';
    if (ghostdocs_allowed($u)) $h .= '<p class="docs-hint"><a href="' . e(ghostdocs_url()) . '" target="_blank" rel="noopener noreferrer">GhostDocs öffnen ↗</a> – '
        . 'für Office-Dateien aus GhostCloud. Anders als GhostPad verarbeitet der Server diese Dokumente lesbar.</p>';
    return $h;
}

/**
 * Einmalige Vorgabe (beim ersten „ghostnode docs install“): die Standardrolle „Mitglied“ bekommt docs.access – angemeldete Mitglieder dürfen
 * Dokumente nutzen. Danach nie wieder: nimmt eine Admin das Recht weg, bleibt es weg. Admins (Systemrolle) haben alle Rechte ohnehin.
 * → true, wenn jetzt vergeben wurde.
 */
function docs_access_seed(): bool {
    if (setting(DOCS_SEED_SETTING, '0') === '1') return false;
    require_once __DIR__ . '/../core/roles.php';
    $rid = roles_default_id();
    $done = false;
    if ($rid > 0) {
        site_db()->prepare('INSERT OR IGNORE INTO role_permissions (role_id, permission) VALUES (?, ?)')->execute([$rid, 'docs.access']);
        $done = true;
        audit('Dokumente: Recht docs.access an die Standardrolle', 'Rolle #' . $rid . ' (einmalige Vorgabe beim Einrichten von CryptPad)', 'info', ['id' => null, 'username' => 'ghostnode-root']);
    }
    set_setting(DOCS_SEED_SETTING, '1');
    return $done;
}

/** Wer hat Zugang? → [['id', 'name', 'icon', 'members', 'system'], …] – Rollen mit docs.access (Systemrollen haben alle Rechte) */
function docs_access_roles(): array {
    $db = site_db();
    $ids = [];
    $st = $db->prepare('SELECT role_id FROM role_permissions WHERE permission = ?'); $st->execute(['docs.access']);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[(int)$id] = false;
    foreach ($db->query('SELECT id FROM roles WHERE is_system = 1')->fetchAll(PDO::FETCH_COLUMN) as $id) $ids[(int)$id] = true;
    $counts = [];
    try { foreach ($db->query('SELECT role_id, COUNT(*) AS n FROM user_roles GROUP BY role_id')->fetchAll(PDO::FETCH_ASSOC) as $r) $counts[(int)$r['role_id']] = (int)$r['n']; }
    catch (Throwable $e) { /* ältere Datenbank ohne user_roles */ }
    $out = [];
    foreach ($ids as $id => $sys) {
        $r = $db->prepare('SELECT id, name, icon FROM roles WHERE id = ?'); $r->execute([$id]); $row = $r->fetch(PDO::FETCH_ASSOC); $r->closeCursor();
        if ($row) $out[] = ['id' => (int)$row['id'], 'name' => (string)$row['name'], 'icon' => (string)($row['icon'] ?? ''), 'members' => $counts[$id] ?? 0, 'system' => $sys];
    }
    usort($out, fn($a, $b) => $a['id'] <=> $b['id']);
    return $out;
}

// ---------------------------------------------------------------------------------------------------------------------------------------------
// Mehr Speicher auf Antrag (Besitzerin 2026-12-12; vorher „Supporter-Speicher“): Wer einen genehmigten Antrag „Mehr Speicher“ hat
// (inc/modules/gsantrag.php, Art „speicher“ – Ko-fi/Supporter-Rolle zählen NICHT), bekommt in CryptPad mehr Speicher (Standard 5 GB statt dem
// Standard der Instanz). CryptPad kennt Konten nur über den öffentlichen Signaturschlüssel (Einstellungen → Konto) – den
// trägt jede Person selbst unter „Mein Bereich → Dokumente“ ein (Persönliche Einstellung „docs_key“ in user_kv: kein neues Schema). Der Root-Agent
// (server/module/52-docs.sh, „ghostnode docs supporter“ – Name und Plan „supporter“ bleiben, damit der Server nichts umstellen muss) holt die Liste
// über tools/docs-quota.php und trägt sie als Admin-Regeln (SET_QUOTA) ein.
// Der Schlüssel ist öffentlich (CryptPad zeigt ihn auch anderen) – er darf im Protokoll stehen, gibt aber keinen Zugriff auf Inhalte.
// ---------------------------------------------------------------------------------------------------------------------------------------------
const DOCS_KEY_PREF = 'docs_key';
const DOCS_SUPPORTER_SETTING = 'docs_supporter_mb';
const DOCS_SUPPORTER_DEFAULT_MB = 5000;
const DOCS_SUPPORTER_MAX_MB = 1000000;
/** Merkmale der von uns gesetzten CryptPad-Regeln (Plan + Notiz): daran erkennt das Root-Script „unsere“ Regeln und fasst fremde nie an */
const DOCS_SUPPORTER_PLAN = 'supporter';
const DOCS_SUPPORTER_NOTE = 'GhostNode-Supporter';

/** Host der eigenen Docs-Adresse („docs.example.org“) oder '' */
function docs_host(): string { $u = docs_url(); return $u === '' ? '' : strtolower((string)parse_url($u, PHP_URL_HOST)); }

/**
 * Eingabe aus CryptPad („[name@docs.<domain>/<43 Zeichen>=]“) prüfen → kanonischer Schlüssel (44 Zeichen Base64, wie ihn CryptPad intern führt:
 * „-“ im Text ist „/“). Streng: nur diese Form, Host = eigene Docs-Adresse, 32 Byte Ed25519-Schlüssel. Fehler → InvalidArgumentException.
 */
function docs_key_canonical(string $in, ?string $host = null, ?string $alt = null): string {
    $in = trim($in);
    $alt = strtolower($alt ?? ($host === null ? docs_alt_host() : ''));
    $host = strtolower($host ?? docs_host());
    if ($in === '' || strlen($in) > 400 || preg_match('/[\x00-\x1f\x7f]/', $in)) throw new InvalidArgumentException('Bitte den öffentlichen Signaturschlüssel aus CryptPad einfügen (Form [name@docs.…/…=]).');
    if (!preg_match('~^\[(.{1,120})@([A-Za-z0-9.-]{1,200})/([A-Za-z0-9+-]{43}=)\]$~su', $in, $m) || str_contains($m[1], ']') || str_contains($m[1], '[')) {
        throw new InvalidArgumentException('Das ist kein CryptPad-Schlüssel. Er sieht so aus: [name@' . ($host !== '' ? $host : 'docs.example.org') . '/…=] – CryptPad ▸ Einstellungen ▸ Konto ▸ „Öffentlicher Signaturschlüssel“.');
    }
    if ($host === '') throw new InvalidArgumentException('Die Dokumente sind hier noch nicht eingerichtet.');
    if (strtolower($m[2]) !== $host && ($alt === '' || strtolower($m[2]) !== $alt)) throw new InvalidArgumentException('Der Schlüssel gehört zu einer anderen CryptPad-Adresse (' . $m[2] . '). Gebraucht wird der Schlüssel deines Kontos auf ' . $host . '.');
    $key = strtr($m[3], '-', '/');
    $raw = base64_decode($key, true);
    if ($raw === false || strlen($raw) !== 32 || base64_encode($raw) !== $key) throw new InvalidArgumentException('Der Schlüssel ist ungültig (kein 32-Byte-Schlüssel).');
    return $key;
}
/** kanonischer Schlüssel (44 Zeichen) – ohne Umwandlung geprüft (Export) */
function docs_key_valid(string $k): bool {
    if (!preg_match('~^[A-Za-z0-9+/]{43}=$~', $k)) return false;
    $raw = base64_decode($k, true);
    return $raw !== false && strlen($raw) === 32 && base64_encode($raw) === $k;
}
function docs_key_get(int $uid): string { $v = user_pref($uid, DOCS_KEY_PREF, ''); return docs_key_valid($v) ? $v : ''; }
/** Konto mit diesem Schlüssel (groß/klein beachtet – MySQL vergleicht sonst ohne) oder null */
function docs_key_owner(string $key, int $except = 0): ?int {
    $st = site_db()->prepare('SELECT user_id, value FROM user_kv WHERE pkey = ? AND value = ?');
    $st->execute([DOCS_KEY_PREF, $key]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) if ((string)$r['value'] === $key && (int)$r['user_id'] !== $except) return (int)$r['user_id'];
    return null;
}
/** Schlüssel speichern (nur mit docs.access). Doppelte werden abgelehnt: ein Schlüssel gehört zu genau einem Konto. → kanonischer Schlüssel */
function docs_key_set(array $u, string $input): string {
    if (!docs_user_allowed($u)) throw new InvalidArgumentException('Dafür brauchst du Zugang zu den Dokumenten.');
    $uid = (int)($u['id'] ?? 0);
    if ($uid <= 0) throw new InvalidArgumentException('Bitte anmelden.');
    $key = docs_key_canonical($input);
    if (docs_key_owner($key, $uid) !== null) throw new InvalidArgumentException('Dieser Schlüssel ist schon einem anderen Konto zugeordnet.');
    $old = docs_key_get($uid);
    user_pref_set($uid, DOCS_KEY_PREF, $key);
    if ($old !== $key) audit('Dokumente: CryptPad-Schlüssel gespeichert', 'Konto #' . $uid . ' · ' . $key, 'info', $u);
    return $key;
}
function docs_key_clear(array $u): void {
    $uid = (int)($u['id'] ?? 0);
    if ($uid <= 0) throw new InvalidArgumentException('Bitte anmelden.');
    $old = docs_key_get($uid);
    user_pref_delete($uid, DOCS_KEY_PREF);
    if ($old !== '') audit('Dokumente: CryptPad-Schlüssel gelöscht', 'Konto #' . $uid . ' · ' . $old, 'info', $u);
}

/** Speicher bei genehmigtem „Mehr Speicher“ in MB (Webseiten-Einstellung docs_supporter_mb, Standard 5000) */
function docs_supporter_mb(): int {
    $v = (int)setting(DOCS_SUPPORTER_SETTING, (string)DOCS_SUPPORTER_DEFAULT_MB);
    return $v >= 1 && $v <= DOCS_SUPPORTER_MAX_MB ? $v : DOCS_SUPPORTER_DEFAULT_MB;
}
function docs_supporter_save(string $mb, ?array $actor = null): int {
    $mb = trim($mb);
    if (!preg_match('/^[1-9][0-9]{0,6}$/', $mb) || (int)$mb > DOCS_SUPPORTER_MAX_MB) throw new InvalidArgumentException('Mehr Speicher: 1 bis ' . DOCS_SUPPORTER_MAX_MB . ' MB.');
    $old = docs_supporter_mb();
    set_setting(DOCS_SUPPORTER_SETTING, (string)(int)$mb);
    if ($old !== (int)$mb) audit('Dokumente: Mehr-Speicher-Wert geändert', $old . ' → ' . (int)$mb . ' MB', 'info', $actor);
    return (int)$mb;
}
/** „1 GB“, „5 GB“, „1,5 GB“, „500 MB“ (1 GB = 1000 MB wie in den Einstellungen) */
function docs_fmt_mb(int $mb): string {
    if ($mb < 1000) return $mb . ' MB';
    $g = $mb / 1000;
    return rtrim(rtrim(number_format($g, 1, ',', ''), '0'), ',') . ' GB';
}

/** Hat das Konto „Mehr Speicher“ genehmigt bekommen? (Antrag Art „speicher“ – nie wegen Ko-fi oder der Rolle „Supporter“) */
function docs_more_storage(int $uid): bool {
    if ($uid <= 0) return false;
    try { require_once __DIR__ . '/gsantrag.php'; return gsa_active($uid, 'speicher'); } catch (Throwable $e) { return false; }
}
/** Anzeige für „Mein Bereich“: [MB, Text, mehr Speicher?] – nach dem Antrag; Standard = Einstellung der Instanz (docs_quota_mb), 0 = unbekannt */
function docs_storage_for(int $uid): array {
    $sup = docs_more_storage($uid);
    if ($sup) return [docs_supporter_mb(), docs_fmt_mb(docs_supporter_mb()) . ' (genehmigt)', true];
    $q = docs_quota_mb();
    return [$q, $q > 0 ? docs_fmt_mb($q) : 'Standard der Instanz', false];
}

/**
 * Soll-Stand für den Server: alle aktiven, nicht gesperrten/gebannten Konten mit genehmigtem „Mehr Speicher“, mit Schlüssel (und Zugang zu den
 * Dokumenten). Ein Schlüssel zweimal (nur durch Zufall/Altlast möglich) → nur das älteste Konto.
 * → ['v','ok','limit_mb','supporters' (= genehmigte Konten),'with_key','duplicates','entries'=>[…]] – die Schlüsselnamen bleiben für das Root-Script.
 */
function docs_supporters_export(): array {
    require_once __DIR__ . '/../core/roles.php';
    require_once __DIR__ . '/gsantrag.php';
    $mb = docs_supporter_mb();
    $total = 0; $entries = []; $seen = []; $dupes = 0;
    $grants = gsa_grants('speicher');
    $rows = site_db()->query('SELECT u.id, u.username, u.active, u.expires_at, u.role_id FROM users u ORDER BY u.id')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        if (!isset($grants[(int)$r['id']])) continue;
        if (!(int)$r['active'] || user_expired($r) || oidc_user_banned((int)$r['id'])) continue;
        $rr = roles_user_reconcile((int)$r['id'], (int)$r['role_id']);
        $total++;
        $key = docs_key_get((int)$r['id']);
        if ($key === '') continue;
        if (!in_array('docs.access', roles_perms_of($rr, $r)[0], true)) continue;   // 👑 RootAdmin: alle Rechte
        if (isset($seen[$key])) { $dupes++; continue; }
        $seen[$key] = true;
        $entries[] = ['key' => $key, 'limit_mb' => $mb, 'plan' => DOCS_SUPPORTER_PLAN, 'note' => DOCS_SUPPORTER_NOTE];
    }
    return ['v' => 1, 'ok' => true, 'limit_mb' => $mb, 'supporters' => $total, 'with_key' => count($entries), 'duplicates' => $dupes, 'entries' => $entries];
}
