<?php
/**
 * 📝 Dokumente (CryptPad) – Teil der Webseite. CryptPad selbst (AGPL-3.0-or-later, github.com/cryptpad/cryptpad) läuft auf docs.<domain>
 * (Sandbox docs-sandbox.<domain>), eingerichtet mit „ghostnode docs install“ (Block „gn-docs“ in server/ghostnode-root.sh), und meldet sich
 * über „Mit GhostNode anmelden“ an: OIDC-App „docs“ (inc/modules/oidc.php), Recht docs.access, offizielles SSO-Plugin cryptpad/sso.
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
const DOCS_QUICK = ['kanban' => '🗂️ Neues Board (Kanban)', 'pad' => '📝 Neues Dokument', 'sheet' => '📊 Neue Tabelle', 'form' => '📋 Neues Formular'];
/**
 * Vorlagen zum Herunterladen: Dateiname => Anzeigename; liegen auf https://<docs-host>/customize/vorlagen/<Dateiname> (Ordner „customize“ von CryptPad,
 * gepflegt von „ghostnode docs“). Die Namen sind Platzhalter, bis die Dateien feststehen – hier ist die einzige Stelle zum Anpassen.
 */
const DOCS_TEMPLATES_PATH = 'customize/vorlagen/';
const DOCS_TEMPLATES = ['event-planung.json' => 'Event-Planung (Board)', 'meeting-notizen.md' => 'Meeting-Notizen', 'dienstplan-event.md' => 'Dienstplan fürs Event', 'checkliste-welt-update.md' => 'Checkliste Welt-Update'];
/** einmalige Vorgabe erledigt (danach entscheidet allein die Rollen-Verwaltung) */
const DOCS_SEED_SETTING = 'docs_access_seeded';

/** https://docs.<domain>/ oder '' (nicht eingerichtet) – aus der OIDC-App, gleiche strenge Prüfung wie die Leiste (sitenav_service_urls) */
function docs_url(): string { return sitenav_service_urls()['docs'] ?? ''; }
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
    foreach (DOCS_QUICK as $path => $label) if (isset($types[$path])) $h .= '<span role="listitem">' . $a($path . '/', e($label), 'btn btn-sm docs-q', trim(preg_replace('/^\S+\s/u', '', $label))) . '</span>';
    $h .= '</div><div class="docs-new" role="list">';
    foreach (docs_types() as $path => [$icon, $name]) $h .= '<span role="listitem">' . $a($path . '/', '<i aria-hidden="true">' . e($icon) . '</i><span>' . e($name) . '</span>', 'docs-type', 'Neu: ' . $name) . '</span>';
    $h .= '</div>';
    $h .= '<h4 class="docs-sub">Vorlagen</h4><ul class="docs-tpl">';
    foreach (DOCS_TEMPLATES as $file => $name) $h .= '<li><a href="' . e($base . DOCS_TEMPLATES_PATH . rawurlencode($file)) . '" download target="_blank" rel="noopener noreferrer" aria-label="Vorlage ' . e($name) . ' herunterladen">⬇ ' . e($name) . '</a></li>';
    $h .= '</ul><p class="docs-hint">Vorlage herunterladen, neues Dokument öffnen, dort „Datei ▸ Importieren“ wählen.</p>';
    $h .= '<div class="docs-foot">' . $a('drive/', '📁 Meine Dokumente ↗', 'btn btn-sm btn-gold', 'Meine Dokumente') . '</div>'
        . '<p class="docs-hint">🔒 Ende-zu-Ende-verschlüsselt: Inhalte werden in deinem Browser verschlüsselt – GhostNode kann sie nicht lesen. '
        . 'Beim ersten Mal legst du dafür ein eigenes CryptPad-Passwort fest. Vergisst du es, sind die Dokumente verloren – niemand kann sie wiederherstellen.</p>';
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
