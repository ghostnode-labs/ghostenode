<?php
declare(strict_types=1);
/**
 * 📜 Rechtstexte: Impressum (impressum.php) und eigene Abschnitte der Datenschutzerklärung (datenschutz.php) – bearbeitbar in der Zentrale
 * (Reiter „📜 Rechtstexte“, Recht „system.manage“ bzw. Besitzerin). Eigene Umsetzung, keine fremden Quellen.
 *
 * Nichts Persönliches steht im Code: Name, Anschrift, Kontakt und Hoster kommen aus den Datenschutz-Einstellungen
 * (inc/modules/privacy.php), die Liste der internen Dienste aus den vorhandenen Einrichtungen (OIDC-Apps, Upload, Mailcow, Status-Ziele),
 * externe Profile aus der Einstellung „legal_ext_profiles“.
 *
 * Speicher (Tabelle „settings“, keine Migration):
 *   legal_impressum_text   Markdown-Light ('' = Vorlage legal_default_impressum())
 *   legal_ext_profiles     Zeilen „Plattform | https-Adresse“
 *   legal_ds_sections      JSON-Liste [{title, text, pos: top|bottom, order}] – eigene Abschnitte der Datenschutzerklärung
 *   legal_ver_impressum / legal_ver_datenschutz   JSON-Liste der letzten LEGAL_VERSIONS Fassungen [{t, u, c}] (c = vorheriger Stand)
 *
 * Markdown-Light (legal_md): Überschriften ## / ###, Absätze, Listen (- / *), **fett**, [Text](Adresse) mit https://, mailto: oder
 * einer relativen Seite (name.php, #anker). Alles wird zuerst maskiert – rohes HTML gibt es nicht.
 * Platzhalter beim Anzeigen: {{name}} {{adresse}} {{kontakt}} {{hoster}} {{dienste}} {{profile}}.
 */
require_once __DIR__ . '/privacy.php';

const LEGAL_MAX_TEXT = 20000;
const LEGAL_MAX_SECTIONS = 12;
const LEGAL_MAX_SECTION_TEXT = 8000;
const LEGAL_MAX_PROFILES = 20;
const LEGAL_VERSIONS = 10;
const LEGAL_PLACEHOLDERS = ['name', 'adresse', 'kontakt', 'hoster', 'dienste', 'profile'];
/** Plattformen, die als Beispiel im Platzhalter des Feldes „Externe Profile“ stehen (keine Adressen) */
const LEGAL_PROFILE_EXAMPLES = ['YouTube', 'Instagram', 'TikTok', 'Twitch', 'Discord', 'Mastodon', 'Bluesky', 'Telegram', 'Ko-fi', 'GitHub', 'Reddit', 'X'];

/** Darf bearbeiten: Besitzerin oder Recht system.manage */
function legal_may_edit(?array $u): bool {
    if (!$u) return false;
    if (in_array('system.manage', (array)($u['permissions'] ?? []), true)) return true;
    require_once __DIR__ . '/../core/pages.php';
    return page_is_site_owner($u);
}

// ---------------------------------------------------------------- Markdown-Light

/** Adresse eines Links prüfen → geprüfte Adresse oder '' */
function legal_url_ok(string $u): string {
    $u = trim($u);
    if ($u === '' || strlen($u) > 300 || preg_match('/[\x00-\x20"\'<>`\\\\*]/', $u)) return '';
    if (preg_match('#^https://[A-Za-z0-9.-]+(:\d{1,5})?(/[^\s]*)?$#', $u) && filter_var($u, FILTER_VALIDATE_URL) !== false) return $u;
    if (preg_match('/^mailto:[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/', $u)) return $u;
    if (preg_match('/^[A-Za-z0-9_-]{1,60}\.php(\?[A-Za-z0-9_=&.-]{0,100})?(#[A-Za-z0-9_-]{1,60})?$/', $u)) return $u;
    if (preg_match('/^#[A-Za-z0-9_-]{1,60}$/', $u)) return $u;
    return '';
}

/** Zeileninhalt: erst maskieren, dann Links und **fett** */
function legal_inline(string $s): string {
    $h = htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $h = preg_replace_callback('/\[([^\]\n]{1,120})\]\(([^)\s]{1,400})\)/u', function ($m) {
        $url = legal_url_ok(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'));
        if ($url === '') return $m[1];
        $ext = str_starts_with($url, 'https://');
        return '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"' . ($ext ? ' rel="noopener noreferrer" target="_blank"' : '') . '>' . $m[1] . '</a>';
    }, $h);
    return preg_replace('/\*\*([^*\n]{1,200})\*\*/u', '<b>$1</b>', (string)$h);
}

/** Markdown-Light → HTML (sicher: kein rohes HTML). Überschriften: # und ## → h3-Karten-Ebene bleibt dem Aufrufer, hier h3/h4 */
function legal_md(string $src, int $top = 3): string {
    $src = str_replace(["\r\n", "\r"], "\n", $src);
    $out = ''; $para = []; $list = [];
    $flush = function () use (&$out, &$para, &$list) {
        if ($para) { $out .= '<p>' . implode('<br>', array_map('legal_inline', $para)) . "</p>\n"; $para = []; }
        if ($list) { $out .= '<ul>' . implode('', array_map(fn($i) => '<li>' . legal_inline($i) . '</li>', $list)) . "</ul>\n"; $list = []; }
    };
    foreach (explode("\n", $src) as $line) {
        $line = rtrim($line);
        if (trim($line) === '') { $flush(); continue; }
        if (preg_match('/^(#{1,3})\s+(.{1,200})$/u', $line, $m)) {
            $flush();
            $lvl = min(6, $top + (strlen($m[1]) >= 3 ? 1 : 0));
            $out .= '<h' . $lvl . '>' . legal_inline(trim($m[2])) . '</h' . $lvl . ">\n";
        } elseif (preg_match('/^\s*[-*]\s+(.+)$/u', $line, $m)) {
            if ($para) { $out .= '<p>' . implode('<br>', array_map('legal_inline', $para)) . "</p>\n"; $para = []; }
            $list[] = trim($m[1]);
        } else {
            if ($list) $flush();
            $para[] = trim($line);
        }
    }
    $flush();
    return $out;
}

// ---------------------------------------------------------------- Einstellungen

function legal_clean_text(string $v, int $max): string {
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    $v = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', $v) ?? '';
    return trim(mb_substr($v, 0, $max));
}

/** Externe Profile prüfen → [[Plattform, Adresse]]; wirft bei ungültigen Zeilen */
function legal_profiles_parse(string $raw, bool $strict = true): array {
    $out = [];
    foreach (preg_split('/\n/', str_replace("\r", '', $raw)) ?: [] as $i => $line) {
        $line = trim($line);
        if ($line === '') continue;
        $p = array_map('trim', explode('|', $line, 2));
        $name = preg_replace('/[\x00-\x1F\x7F<>]/u', '', $p[0] ?? '') ?? '';
        $url = $p[1] ?? '';
        $ok = $name !== '' && mb_strlen($name) <= 40 && preg_match('#^https://[A-Za-z0-9.-]+\.[A-Za-z]{2,}(:\d{1,5})?(/[^\s"\'<>]*)?$#', $url) && strlen($url) <= 300 && filter_var($url, FILTER_VALIDATE_URL) !== false;
        if (!$ok) { if ($strict) throw new InvalidArgumentException('Externe Profile, Zeile ' . ($i + 1) . ': bitte „Plattform | https://…“ (Name höchstens 40 Zeichen, Adresse nur https).'); continue; }
        $out[] = [$name, $url];
        if (count($out) > LEGAL_MAX_PROFILES) { if ($strict) throw new InvalidArgumentException('Höchstens ' . LEGAL_MAX_PROFILES . ' externe Profile.'); array_pop($out); break; }
    }
    return $out;
}

function legal_impressum_text(): string { $t = trim(setting('legal_impressum_text', '')); return $t !== '' ? $t : legal_default_impressum(); }

/** Eigene Abschnitte der Datenschutzerklärung, sortiert: [['title','text','pos','order']] */
function legal_ds_sections(): array {
    $j = json_decode(setting('legal_ds_sections', ''), true);
    $out = [];
    foreach (is_array($j) ? $j : [] as $s) {
        if (!is_array($s)) continue;
        $title = trim((string)($s['title'] ?? '')); $text = trim((string)($s['text'] ?? ''));
        if ($title === '' && $text === '') continue;
        $out[] = ['title' => mb_substr($title, 0, 100), 'text' => mb_substr($text, 0, LEGAL_MAX_SECTION_TEXT), 'pos' => ($s['pos'] ?? '') === 'top' ? 'top' : 'bottom', 'order' => max(0, min(999, (int)($s['order'] ?? 0)))];
    }
    usort($out, fn($a, $b) => $a['order'] <=> $b['order']);
    return array_slice($out, 0, LEGAL_MAX_SECTIONS);
}

/** Formularwerte der Datenschutz-Abschnitte (Felder ds_title[], ds_text[], ds_pos[], ds_order[]) → bereinigte Liste */
function legal_ds_from_input(array $in): array {
    $out = [];
    $titles = (array)($in['ds_title'] ?? []); $texts = (array)($in['ds_text'] ?? []); $pos = (array)($in['ds_pos'] ?? []); $ord = (array)($in['ds_order'] ?? []);
    foreach ($titles as $i => $t) {
        $title = trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string)$t) ?? ''); $text = legal_clean_text((string)($texts[$i] ?? ''), LEGAL_MAX_SECTION_TEXT);
        if ($title === '' && $text === '') continue;
        if ($title === '') throw new InvalidArgumentException('Abschnitt ' . ((int)$i + 1) . ': bitte einen Titel angeben.');
        if (mb_strlen($title) > 100) throw new InvalidArgumentException('Abschnitt ' . ((int)$i + 1) . ': Titel höchstens 100 Zeichen.');
        $out[] = ['title' => $title, 'text' => $text, 'pos' => (($pos[$i] ?? '') === 'top') ? 'top' : 'bottom', 'order' => max(0, min(999, (int)($ord[$i] ?? 0)))];
        if (count($out) > LEGAL_MAX_SECTIONS) throw new InvalidArgumentException('Höchstens ' . LEGAL_MAX_SECTIONS . ' eigene Abschnitte.');
    }
    return $out;
}

// ---------------------------------------------------------------- Fassungen

function legal_versions(string $doc): array {
    $j = json_decode(setting('legal_ver_' . $doc, ''), true);
    return is_array($j) ? array_values(array_filter($j, fn($v) => is_array($v) && isset($v['t'], $v['c']))) : [];
}

/** vorherigen Stand als Fassung ablegen (neueste zuerst, höchstens LEGAL_VERSIONS) */
function legal_version_push(string $doc, string $previous, ?array $u): void {
    $v = legal_versions($doc);
    if ($v && ($v[0]['c'] ?? null) === $previous) return;   // nichts Neues
    array_unshift($v, ['t' => time(), 'u' => (string)($u['username'] ?? ''), 'c' => $previous]);
    set_setting('legal_ver_' . $doc, json_encode(array_slice($v, 0, LEGAL_VERSIONS), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function legal_save_impressum(array $in, ?array $u): string {
    if (!legal_may_edit($u)) throw new InvalidArgumentException('Dafür fehlt das Recht „system.manage“.');
    $text = legal_clean_text((string)($in['imp_text'] ?? ''), LEGAL_MAX_TEXT);
    $prof = legal_clean_text((string)($in['imp_profiles'] ?? ''), 4000);
    legal_profiles_parse($prof);   // wirft bei ungültigen Zeilen, bevor etwas gespeichert wird
    // Vorlage unverändert = leer speichern (so folgt der Text künftigen Verbesserungen der Vorlage nicht stillschweigend, aber bleibt „Vorlage“)
    if ($text === trim(legal_default_impressum())) $text = '';
    $old = [setting('legal_impressum_text', ''), setting('legal_ext_profiles', '')];
    if ($old[0] !== $text || $old[1] !== $prof) legal_version_push('impressum', json_encode(['text' => $old[0], 'profiles' => $old[1]], JSON_UNESCAPED_UNICODE), $u);
    set_setting('legal_impressum_text', $text);
    set_setting('legal_ext_profiles', $prof);
    set_setting('legal_updated', date('Y-m-d'));
    audit('Impressum geändert', mb_strlen($text) . ' Zeichen' . ($text === '' ? ' (Vorlage)' : '') . ', ' . count(legal_profiles_parse($prof)) . ' externe Profile', 'info', $u);
    return 'Impressum gespeichert.';
}

function legal_save_datenschutz(array $in, ?array $u): string {
    if (!legal_may_edit($u)) throw new InvalidArgumentException('Dafür fehlt das Recht „system.manage“.');
    $new = json_encode(legal_ds_from_input($in), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $old = setting('legal_ds_sections', '');
    if ($old !== $new) legal_version_push('datenschutz', $old, $u);
    set_setting('legal_ds_sections', $new);
    set_setting('legal_updated', date('Y-m-d'));
    audit('Datenschutz: eigene Abschnitte geändert', count(json_decode($new, true)) . ' Abschnitte', 'info', $u);
    return 'Eigene Abschnitte der Datenschutzerklärung gespeichert.';
}

/** Fassung wiederherstellen (der aktuelle Stand wird dabei selbst eine Fassung) */
function legal_restore(string $doc, int $idx, ?array $u): string {
    if (!legal_may_edit($u)) throw new InvalidArgumentException('Dafür fehlt das Recht „system.manage“.');
    if (!in_array($doc, ['impressum', 'datenschutz'], true)) throw new InvalidArgumentException('Unbekanntes Dokument.');
    $v = legal_versions($doc);
    if (!isset($v[$idx])) throw new InvalidArgumentException('Diese Fassung gibt es nicht (mehr).');
    $c = (string)$v[$idx]['c'];
    if ($doc === 'impressum') {
        $j = json_decode($c, true);
        if (!is_array($j)) throw new InvalidArgumentException('Fassung unlesbar.');
        $text = (string)($j['text'] ?? ''); $prof = (string)($j['profiles'] ?? '');
        legal_version_push('impressum', json_encode(['text' => setting('legal_impressum_text', ''), 'profiles' => setting('legal_ext_profiles', '')], JSON_UNESCAPED_UNICODE), $u);
        set_setting('legal_impressum_text', legal_clean_text($text, LEGAL_MAX_TEXT));
        set_setting('legal_ext_profiles', legal_profiles_parse($prof, false) ? implode("\n", array_map(fn($p) => $p[0] . ' | ' . $p[1], legal_profiles_parse($prof, false))) : '');
    } else {
        legal_version_push('datenschutz', setting('legal_ds_sections', ''), $u);
        set_setting('legal_ds_sections', $c);
    }
    set_setting('legal_updated', date('Y-m-d'));
    audit('Rechtstext: Fassung wiederhergestellt', $doc . ' vom ' . date('d.m.Y H:i', (int)$v[$idx]['t']), 'info', $u);
    return 'Fassung vom ' . date('d.m.Y H:i', (int)$v[$idx]['t']) . ' wiederhergestellt.';
}

// ---------------------------------------------------------------- Dienste + Platzhalter

function legal_site_host(): string {
    $h = '';
    try { require_once __DIR__ . '/status.php'; $h = (string)parse_url(me_site_url_safe(), PHP_URL_HOST); } catch (Throwable $e) { /* Rückfall unten */ }
    if ($h === '') $h = preg_replace('/[^A-Za-z0-9.\-]/', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
    return strtolower((string)$h);
}

/**
 * Interne Dienste dieser Installation → [[Name, Adresse|'']] – nur, was eingerichtet ist (OIDC-Apps, Upload, Mailcow, Status-Ziele).
 * Apps ohne eigenen Host stehen am Ende ohne Adresse.
 */
function legal_services(): array {
    require_once __DIR__ . '/../core/sitenav.php';
    $site = legal_site_host();
    $out = [];
    if ($site !== '') $out[] = ['Webseite', 'https://' . $site . '/'];
    $u = sitenav_service_urls(true);
    foreach (['pixel' => '📸 GhostPictures (Pixelfed)', 'darkroom' => '🔞 Darkroom', 'social' => 'Mastodon', 'cloud' => 'Nextcloud', 'docs' => 'Dokumente (CryptPad)', 'panel' => 'Gameserver-Panel'] as $k => $name)
        if (($u[$k] ?? '') !== '') $out[] = [$name, $u[$k]];
    try {
        require_once __DIR__ . '/upload.php';
        if (function_exists('upl_configured') && upl_configured()) $out[] = ['GhostNode Upload', upl_base() . '/'];
    } catch (Throwable $e) { /* nicht eingerichtet */ }
    try {
        require_once __DIR__ . '/mailcow.php';
        if (function_exists('mcow_installed') && mcow_installed() && preg_match('/^[a-z0-9.-]{4,200}$/i', mcow_host())) $out[] = ['E-Mail und Webmail', 'https://' . mcow_host() . '/'];
    } catch (Throwable $e) { /* kein Mailcow */ }
    try {
        require_once __DIR__ . '/status.php';
        foreach (ST_DEFAULT_TARGETS as $id => $t) {
            $host = (string)parse_url((string)$t[2], PHP_URL_HOST);
            if ($host !== '' && preg_match('/^[a-z0-9.-]+$/i', $host)) $out[] = [preg_replace('/^\p{So}\s*/u', '', (string)$t[1]) ?: $t[1], 'https://' . $host . '/'];
        }
    } catch (Throwable $e) { /* ohne Status-Modul */ }
    $out[] = ['Apps: VRC Nexus (Windows, Android, Wear OS), D2 Nexus, Stream-Deck-Plugin, Twitch-Erweiterung', ''];
    return $out;
}

function legal_services_html(): string {
    $h = '<ul>';
    foreach (legal_services() as [$name, $url]) {
        $h .= '<li><b>' . e($name) . '</b>' . ($url !== '' ? ' – <a href="' . e($url) . '" rel="noopener">' . e(preg_replace('#^https://|/$#', '', $url)) . '</a>' : '') . '</li>';
    }
    return $h . '</ul>';
}

function legal_profiles_html(string $raw): string {
    $p = legal_profiles_parse($raw, false);
    if (!$p) return '<p class="ds-todo" role="status">Externe Profile werden ergänzt</p>';
    $h = '<ul>';
    foreach ($p as [$n, $u]) $h .= '<li><b>' . e($n) . '</b> – <a href="' . e($u) . '" rel="noopener me" target="_blank">' . e(preg_replace('#^https://|/$#', '', $u)) . '</a></li>';
    return $h . '</ul>';
}

/** Platzhalter im fertigen HTML füllen (Werte maskiert; fehlende Angaben → sichtbarer Hinweis) */
function legal_fill(string $html, array $pv): string {
    $todo = fn(string $what) => '<span class="ds-todo" role="status">' . e($what) . ' werden ergänzt</span>';
    $nl = fn(string $s) => nl2br(e($s), false);
    $block = [
        'dienste' => legal_services_html(),
        'profile' => legal_profiles_html(setting('legal_ext_profiles', '')),
    ];
    foreach ($block as $k => $v) $html = str_replace(['<p>{{' . $k . '}}</p>', '{{' . $k . '}}'], [$v, $v], $html);
    $inline = [
        'name'    => $pv['privacy_controller_name'] !== '' ? '<b>' . e($pv['privacy_controller_name']) . '</b>' : $todo('Angaben zum Namen'),
        'adresse' => $pv['privacy_controller_address'] !== '' ? '<address class="ds-addr">' . $nl($pv['privacy_controller_address']) . '</address>' : $todo('Angaben zur Anschrift'),
        'kontakt' => $pv['privacy_contact'] !== '' ? privacy_contact_html($pv['privacy_contact']) : $todo('Angaben zum Kontakt'),
        'hoster'  => $pv['privacy_hoster'] !== '' ? $nl($pv['privacy_hoster']) : 'wird ergänzt',
    ];
    foreach ($inline as $k => $v) $html = str_replace(['<p>{{' . $k . '}}</p>', '{{' . $k . '}}'], ['<div>' . $v . '</div>', $v], $html);
    return $html;
}

/** Eigener Abschnitt als HTML (Titel maskiert, Text Markdown-Light, Platzhalter erlaubt) */
function legal_section_html(array $s, array $pv): string {
    return legal_fill(legal_md($s['text'], 3), $pv);
}

function legal_default_impressum(): string {
    return <<<'MD'
## Anbieter

Anbieter dieser Webseite und der unten genannten Dienste (Angaben nach § 5 DDG):

{{name}}

{{adresse}}

## Kontakt

Kontakt: {{kontakt}}

Schnell erreichst du uns auch über den Discord-Server des Projekts. Bitte poste dort keine persönlichen Daten öffentlich.

## Verantwortlich für Inhalte

Verantwortlich für journalistisch-redaktionell gestaltete Inhalte nach § 18 Abs. 2 MStV:

{{name}}

{{adresse}}

## Geltungsbereich

Dieses Impressum gilt für die Webseite und für alle internen Dienste von GhostNode Labs:

{{dienste}}

Dieses Impressum gilt auch für die folgenden Auftritte von GhostNode Labs auf anderen Plattformen:

{{profile}}

Für diese Plattformen gelten zusätzlich die Regeln und Datenschutzhinweise ihrer Betreiber.

## Haftung für Inhalte

Wir sorgen für die Inhalte, die wir selbst bereitstellen. Für Beiträge, Bilder und Dateien, die Mitglieder oder Besucher einstellen, sind diese selbst verantwortlich. Wir prüfen sie nicht vorab, entfernen rechtswidrige Inhalte aber, sobald wir davon erfahren.

## Haftung für Links

Unsere Seiten enthalten Links auf Seiten Dritter. Auf deren Inhalte haben wir keinen Einfluss; verantwortlich ist jeweils der Anbieter der verlinkten Seite. Bei Hinweisen auf Rechtsverstöße entfernen wir solche Links.

## Streitbeilegung

Wir sind weder verpflichtet noch bereit, an Streitbeilegungsverfahren vor einer Verbraucherschlichtungsstelle teilzunehmen.

## Urheberrecht

Die von uns erstellten Inhalte und Werke unterliegen dem deutschen Urheberrecht. Die Programme sind unter ihren jeweiligen Lizenzen veröffentlicht (siehe [Downloads](downloads.php)). Inhalte, die Mitglieder einstellen, bleiben deren Eigentum.

## Inhalte melden

- Beiträge, Bilder und Uploads kannst du mit dem Knopf „Melden“ direkt melden; die Moderation prüft jede Meldung.
- Entscheidungen der Moderation und den Einspruch findest du unter [Moderations-Hinweise](moderation.php); Regeln und Hilfe unter [Hilfe](hilfe.php).
- Rechtsverstöße kannst du uns auch über den oben genannten Kontakt melden.

Mehr dazu, welche Daten wir verarbeiten: [Datenschutzerklärung](datenschutz.php).
MD;
}
