<?php
/**
 * Datenschutzerklärung (datenschutz.php): Angaben zum Verantwortlichen aus den Einstellungen (Tabelle „settings“, keine Migration).
 * Gepflegt im Admin unter System → Datenschutz (Recht „system.manage“). Nichts davon steht im Code – leere Felder
 * zeigen auf der Seite den Hinweis „Angaben zum Verantwortlichen werden ergänzt“. Es gibt bewusst keinen Rückfall auf
 * eine Adresse aus Code, Git oder Server-Konfiguration.
 */
require_once __DIR__ . '/../core/auth.php';

/** Einstellungs-Schlüssel => [Bezeichnung im Admin, Höchstlänge, mehrzeilig] */
const PRIVACY_KEYS = [
    'privacy_controller_name'    => ['Name des Verantwortlichen', 120, false],
    'privacy_controller_address' => ['Anschrift (ladungsfähig)', 400, true],
    'privacy_contact'            => ['Kontakt für Datenschutz (E-Mail oder https-Adresse)', 200, false],
    'privacy_hoster'             => ['Hosting-Anbieter des Servers (optional)', 300, true],
    'privacy_authority'          => ['Zuständige Aufsichtsbehörde (optional)', 300, true],
];

/** aktuelle Angaben (leere Felder bleiben leer – kein Rückfall) + Stand */
function privacy_settings(): array {
    $o = [];
    foreach (PRIVACY_KEYS as $k => $_) $o[$k] = trim(setting($k, ''));
    $o['privacy_updated'] = setting('privacy_updated', '');
    return $o;
}

/** Sind Name, Anschrift und Kontakt vollständig? */
function privacy_controller_complete(array $s): bool {
    return $s['privacy_controller_name'] !== '' && $s['privacy_controller_address'] !== '' && $s['privacy_contact'] !== '';
}

/** Kontakt prüfen: leer, E-Mail-Adresse oder https-Adresse */
function privacy_contact_valid(string $v): bool {
    return $v === '' || filter_var($v, FILTER_VALIDATE_EMAIL) !== false || (preg_match('#^https://[^\s<>"]{4,200}$#', $v) && filter_var($v, FILTER_VALIDATE_URL) !== false);
}

/** Formularwerte speichern (Rechteprüfung macht der Aufrufer) – liefert die gespeicherten Werte */
function privacy_save(array $in): array {
    $clean = [];
    foreach (PRIVACY_KEYS as $k => [$label, $max, $multi]) {
        $v = str_replace(["\r\n", "\r"], "\n", (string)($in[$k] ?? ''));
        $v = $multi ? preg_replace("/\n{3,}/", "\n\n", $v) : str_replace("\n", ' ', $v);
        $v = trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', (string)$v));
        $clean[$k] = mb_substr($v, 0, $max);
    }
    if (!privacy_contact_valid($clean['privacy_contact'])) throw new InvalidArgumentException('Kontakt: bitte eine E-Mail-Adresse oder eine https-Adresse angeben.');
    foreach ($clean as $k => $v) set_setting($k, $v);
    set_setting('privacy_updated', date('Y-m-d'));
    return $clean;
}

/** Kontakt als HTML (E-Mail → mailto, https → Link) */
function privacy_contact_html(string $v): string {
    if ($v === '') return '';
    $h = htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    if (filter_var($v, FILTER_VALIDATE_EMAIL)) return '<a href="mailto:' . $h . '">' . $h . '</a>';
    if (str_starts_with($v, 'https://')) return '<a href="' . $h . '" rel="noopener">' . $h . '</a>';
    return $h;
}
