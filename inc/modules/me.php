<?php
declare(strict_types=1);
/**
 * 6.6 „Mein Bereich“: Einstellungen und Daten je GhostID.
 *   • Darstellung: Thema, Schrift, Schriftgröße, Startseite (wirkt auf allen Seiten über das gemeinsame Menü)
 *   • Benachrichtigungs-Center: neue Versionen, kommende Termine, Antworten in der Community
 *   • Webhooks: eigene Adressen bekommen neue Versionen und Termine (nur https, keine internen Adressen)
 *   • Lizenzen: die NXK1-Schlüssel zum eigenen VRChat-Konto (nur lesen)
 *   • Öffentliches Profil (freiwillig) unter /u/<name> (u.php?n=<name>), Felder einzeln freigeben, noindex außer auf Wunsch
 *   • Datenschutz: alle eigenen Daten als JSON, Konto löschen
 */
require_once APP_ROOT . '/inc/core/common.php';
require_once APP_ROOT . '/inc/core/accounts.php';

const ME_THEMES = [
    'cyber'  => ['Cyber (Standard)', []],
    'neon'   => ['Neon', ['--accent-cyan' => '#ff4fd8', '--accent-gold' => '#9b8cff', '--border-color' => 'rgba(255,79,216,.35)', '--accent-glow' => 'rgba(255,79,216,.3)']],
    'ocean'  => ['Ozean', ['--accent-cyan' => '#3ba7ff', '--accent-gold' => '#5ef2d6', '--border-color' => 'rgba(59,167,255,.35)', '--bg-color' => '#030a14', '--accent-glow' => 'rgba(59,167,255,.3)']],
    'forest' => ['Wald', ['--accent-cyan' => '#4ade80', '--accent-gold' => '#d9c26a', '--border-color' => 'rgba(74,222,128,.32)', '--bg-color' => '#04100a', '--accent-glow' => 'rgba(74,222,128,.3)']],
    'sunset' => ['Sonnenuntergang', ['--accent-cyan' => '#ff8a4c', '--accent-gold' => '#ff4f7b', '--border-color' => 'rgba(255,138,76,.35)', '--bg-color' => '#12060a', '--accent-glow' => 'rgba(255,138,76,.3)']],
    'amoled' => ['AMOLED', ['--bg-color' => '#000000', '--panel-bg' => 'rgba(0,0,0,.92)', '--panel-hover' => 'rgba(16,16,16,.95)']],
];
const ME_FONTS = [
    ''          => 'Standard',
    'system'    => 'System (Segoe UI / Roboto)',
    'rounded'   => 'Rund (Nunito / Varela)',
    'serif'     => 'Serif (Georgia)',
    'mono'      => 'Monospace',
    'readable'  => 'Gut lesbar (Verdana / Atkinson)',
];
const ME_FONT_CSS = [
    'system' => '"Segoe UI", Roboto, -apple-system, sans-serif', 'rounded' => '"Nunito", "Varela Round", "Segoe UI", sans-serif',
    'serif' => 'Georgia, "Times New Roman", serif', 'mono' => '"Cascadia Mono", Consolas, "DejaVu Sans Mono", monospace', 'readable' => '"Atkinson Hyperlegible", Verdana, Tahoma, sans-serif',
];
const ME_STARTS = ['' => 'Wie bisher', 'dashboard.php' => 'Dashboard', 'nexus.php' => 'VRC Nexus', 'me.php' => 'Mein Bereich', 'changelog.php' => 'Changelog', 'market.php' => 'Marktplatz', 'calendar.php' => 'Kalender'];
const ME_HOOK_EVENTS = ['release' => 'Neue VRC-Nexus-Version', 'event' => 'Termine (Start in der nächsten Stunde)'];

function me_schema(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (setting('me_schema', '0') === '1') return;
    site_db()->exec("CREATE TABLE IF NOT EXISTS user_prefs (user_id INTEGER PRIMARY KEY, data TEXT NOT NULL DEFAULT '{}', slug TEXT NOT NULL DEFAULT '', public INTEGER NOT NULL DEFAULT 0,
        notif_seen INTEGER NOT NULL DEFAULT 0, updated INTEGER NOT NULL DEFAULT 0)");
    set_setting('me_schema', '1');
}
function me_get(int $uid): array {
    me_schema();
    $st = site_db()->prepare('SELECT * FROM user_prefs WHERE user_id = ?');
    $st->execute([$uid]);
    $r = $st->fetch() ?: ['user_id' => $uid, 'data' => '{}', 'slug' => '', 'public' => 0, 'notif_seen' => 0];
    $r['d'] = json_decode((string)$r['data'], true) ?: [];
    return $r;
}
function me_put(int $uid, array $d, ?string $slug = null, ?int $public = null, ?int $seen = null): void {
    $cur = me_get($uid);
    $slug = $slug ?? (string)$cur['slug']; $public = $public ?? (int)$cur['public']; $seen = $seen ?? (int)$cur['notif_seen'];
    $db = site_db();
    $db->prepare('DELETE FROM user_prefs WHERE user_id = ?')->execute([$uid]);
    $db->prepare('INSERT INTO user_prefs (user_id, data, slug, public, notif_seen, updated) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$uid, json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $slug, $public, $seen, time()]);
}

// ---------- Darstellung ----------
function me_look_save(int $uid, array $in): array {
    $p = me_get($uid); $d = $p['d'];
    $d['theme'] = isset(ME_THEMES[(string)($in['theme'] ?? '')]) ? (string)$in['theme'] : 'cyber';
    $d['font'] = isset(ME_FONTS[(string)($in['font'] ?? '')]) ? (string)$in['font'] : '';
    $d['size'] = max(85, min(130, (int)($in['size'] ?? 100)));
    $d['start'] = isset(ME_STARTS[(string)($in['start'] ?? '')]) ? (string)$in['start'] : '';
    if (isset($in['site_theme'])) $d['site_theme'] = in_array((string)$in['site_theme'], ['ghostnode', 'warm'], true) ? (string)$in['site_theme'] : '';
    me_put($uid, $d);
    return $d;
}
/** Seiten-Thema „GhostNode“ (dunkel, Standard) oder „Warm“ (hell) im Konto merken (Umschalter im Menü, assets/js/site-theme.js) – in den vorhandenen Einstellungen (JSON), keine Schemaänderung */
function me_site_theme_save(int $uid, string $theme): void {
    $d = me_get($uid)['d'];
    $d['site_theme'] = $theme === 'warm' ? 'warm' : 'ghostnode';
    me_put($uid, $d);
}
/** Kleines Skript für das Menü: überträgt das im Konto gemerkte Seiten-Thema vor dem ersten Zeichnen in den Browser (leer = nichts gewählt, der Browser entscheidet) */
function me_site_theme_sync(int $uid): string {
    $t = (string)(me_get($uid)['d']['site_theme'] ?? '');
    if ($t === 'warm') return '<script>try{localStorage.setItem("gnSiteTheme","warm");document.documentElement.setAttribute("data-site-theme","warm")}catch(e){}</script>';
    if ($t === 'ghostnode') return '<script>try{localStorage.removeItem("gnSiteTheme");document.documentElement.removeAttribute("data-site-theme")}catch(e){}</script>';
    return '';
}
/** <style> für das gemeinsame Menü (alle Seiten) – leer, wenn nichts eingestellt ist */
function me_style(int $uid): string {
    $d = me_get($uid)['d'];
    $vars = ME_THEMES[$d['theme'] ?? 'cyber'][1] ?? [];
    $css = '';
    if ($vars) { $css .= ':root{'; foreach ($vars as $k => $v) $css .= $k . ':' . $v . ';'; $css .= '}'; }
    if (!empty($d['font']) && isset(ME_FONT_CSS[$d['font']])) $css .= 'body,input,select,textarea,button{font-family:' . ME_FONT_CSS[$d['font']] . ' !important}';
    if (!empty($d['size']) && (int)$d['size'] !== 100) $css .= 'html{font-size:' . (int)$d['size'] . '%}';
    return $css === '' ? '' : '<style id="me-look">' . $css . '</style>';
}
/** Ziel nach der Anmeldung: eigene Startseite (nur wenn kein bestimmtes Ziel verlangt war), sonst wie bisher */
function me_after_login(string $next): string {
    $u = current_user();
    $def = $next === 'admin.php' && !can('admin.access') ? 'dashboard.php' : $next;
    if (!$u || !in_array($next, ['admin.php', '', 'dashboard.php'], true)) return $def;
    try { $s = me_start((int)$u['id']); } catch (Throwable $e) { $s = ''; }
    return $s !== '' ? $s : $def;
}
/** öffentliche Adresse der Webseite (im Aufgabenplaner gibt es keinen Host) */
function me_site(): string { $s = setting('site_url', ''); if (preg_match('#^https://[\w.\-]+(/[\w./\-]*)?$#', $s)) return rtrim($s, '/'); return PHP_SAPI === 'cli' ? 'https://ghostnode-labs.dev' : acc_base_url(); }
/** Startseite nach der Anmeldung (leer = wie bisher) */
function me_start(int $uid): string { $s = (string)(me_get($uid)['d']['start'] ?? ''); return isset(ME_STARTS[$s]) ? $s : ''; }

// ---------- Öffentliches Profil ----------
/**
 * 9.2: Felder, die man einzeln freigeben kann (öffentliche Seite /u/<adresse> und mit Zustimmung verbundene Foren, Scope „presence“).
 * Nie dabei: E-Mail, 18+-Status/NSFW, Geräte, Welt/Instanz. Die VRChat-ID erscheint nur mit „vrc_link“.
 */
const ME_PUB_FIELDS = [
    'since'    => 'Mitglied seit',
    'bio'      => 'Über mich',
    'links'    => 'Links',
    'role'     => 'Rolle',
    'vrc_name' => 'VRChat-Anzeigename',
    'vrc_link' => 'Link zum VRChat-Profil (enthält deine VRChat-ID)',
    'online'   => 'Online-Status (VRChat läuft gerade, über VRC Nexus – ohne Welt)',
];
const ME_SLUG_RE = '/^[a-z0-9][a-z0-9_-]{2,23}$/';
const ME_SLUG_RESERVED = ['admin', 'root', 'ghostnode', 'api', 'nexus', 'support', 'mod', 'moderator', 'owner', 'u', 'assets', 'inc', 'data', 'oauth'];
/** Freigegebene Felder; ältere Profile ohne Auswahl: wie bisher Mitglied seit, Text, Links (+ Rolle, wenn eingeschaltet) */
function me_pub_fields(array $d): array {
    if (isset($d['pub']) && is_array($d['pub'])) return array_values(array_intersect(array_keys(ME_PUB_FIELDS), $d['pub']));
    return array_merge(['since', 'bio', 'links'], !empty($d['show_role']) ? ['role'] : []);
}
/**
 * 9.3: Profil-Karten frei im 4er-Raster anordnen (Reihenfolge, Größe S/M/L/XL, zeigen/verbergen). Ohne eigene Anordnung gilt für alle
 * die Standard-Anordnung (wie bisher automatisch). Karten ohne Inhalt bzw. ohne Freigabe erscheinen nie – die Anordnung gibt nichts frei.
 */
const ME_WIDGETS = ['head' => 'Kopf (Name, Rolle, Mitglied seit)', 'bio' => 'Über mich', 'links' => 'Links', 'vrchat' => 'VRChat', 'status' => 'Online-Status', 'projects' => 'Meine Kollab-Gesuche'];
const ME_WIDGET_SIZES = ['s' => 'S – 1 Spalte', 'm' => 'M – 2 Spalten', 'l' => 'L – 3 Spalten', 'xl' => 'XL – volle Breite'];
const ME_WIDGET_DEFAULT = [['id' => 'head', 'sz' => 'xl', 'on' => true], ['id' => 'bio', 'sz' => 'm', 'on' => true], ['id' => 'links', 'sz' => 'm', 'on' => true],
    ['id' => 'vrchat', 'sz' => 's', 'on' => true], ['id' => 'status', 'sz' => 's', 'on' => true], ['id' => 'projects', 'sz' => 'm', 'on' => false]];
/** Anordnung (immer vollständig: unbekannte Einträge raus, fehlende Karten hinten an) */
function me_layout(array $d): array {
    $def = []; foreach (ME_WIDGET_DEFAULT as $w) $def[$w['id']] = $w;
    $out = []; $seen = [];
    foreach ((array)($d['layout'] ?? []) as $w) {
        $id = (string)($w['id'] ?? '');
        if (!isset($def[$id]) || isset($seen[$id])) continue;
        $seen[$id] = true;
        $sz = (string)($w['sz'] ?? '');
        $out[] = ['id' => $id, 'sz' => isset(ME_WIDGET_SIZES[$sz]) ? $sz : $def[$id]['sz'], 'on' => $id === 'head' || !empty($w['on'])];
    }
    foreach ($def as $id => $w) if (!isset($seen[$id])) $out[] = $w;
    return $out;
}
function me_layout_custom(array $d): bool { return !empty($d['layout']) && is_array($d['layout']); }
/** Formular speichern: sz[id], on[id], order[] (Reihenfolge), move = "id:up|down", reset = Standard */
function me_layout_save(int $uid, array $in): array {
    $p = me_get($uid); $d = $p['d'];
    if (!empty($in['reset'])) { unset($d['layout']); me_put($uid, $d); return me_layout($d); }
    $cur = me_layout($d);
    $ids = array_column($cur, 'id');
    $order = array_values(array_unique(array_filter(array_map('strval', (array)($in['order'] ?? [])), fn($x) => in_array($x, $ids, true))));
    foreach ($ids as $x) if (!in_array($x, $order, true)) $order[] = $x;
    if (preg_match('/^([a-z]+):(up|down)$/', (string)($in['move'] ?? ''), $m) && ($i = array_search($m[1], $order, true)) !== false) {
        $j = $m[2] === 'up' ? $i - 1 : $i + 1;
        if ($j >= 0 && $j < count($order)) { [$order[$i], $order[$j]] = [$order[$j], $order[$i]]; }
    }
    $sz = (array)($in['sz'] ?? []); $on = (array)($in['on'] ?? []);
    $byId = []; foreach ($cur as $w) $byId[$w['id']] = $w;
    $new = [];
    foreach ($order as $id) {
        $s = (string)($sz[$id] ?? $byId[$id]['sz']);
        $new[] = ['id' => $id, 'sz' => isset(ME_WIDGET_SIZES[$s]) ? $s : $byId[$id]['sz'], 'on' => $id === 'head' || !empty($on[$id])];
    }
    $d['layout'] = $new;
    me_put($uid, $d);
    return me_layout($d);
}
/**
 * Karten ohne Lücke rechts ins 4er-Raster legen: Breiten [id => Spalten] in Reihenfolge; passt die nächste Karte nicht mehr in die Reihe,
 * wird die letzte Karte der Reihe bis zum Rand gestreckt (ebenso am Ende). So bleibt die Reihenfolge der Person erhalten und keine Reihe hat Lücken.
 */
function me_layout_fill(array $widths): array {
    $out = []; $fill = 0; $last = null;
    foreach ($widths as $k => $w) {
        $w = max(1, min(4, (int)$w));
        if ($last !== null && $fill > 0 && $fill + $w > 4) { $out[$last] += 4 - $fill; $fill = 0; }
        $out[$k] = $w; $fill += $w; $last = $k;
        if ($fill >= 4) $fill = 0;
    }
    if ($last !== null && $fill > 0) $out[$last] += 4 - $fill;
    return $out;
}
/** Kurze Adresse der Profilseite (/u/<adresse>; ohne Rewrite leitet go.php weiter) */
function me_profile_url(string $slug): string { return me_site() . '/u/' . rawurlencode($slug); }
function me_profile_save(int $uid, array $in): array {
    $p = me_get($uid); $d = $p['d'];
    $slug = strtolower(trim((string)($in['slug'] ?? '')));
    $public = !empty($in['public']) ? 1 : 0;
    if ($public) {
        if (!preg_match(ME_SLUG_RE, $slug)) throw new RuntimeException('Adresse: 3–24 Zeichen, nur a–z, 0–9, - und _.');
        if (in_array($slug, ME_SLUG_RESERVED, true) && !roles_is_owner(user_load($uid) ?: [])) throw new RuntimeException('Diese Adresse ist reserviert.');   // nur die Besitzerin darf reservierte Adressen nutzen
        $st = site_db()->prepare('SELECT user_id FROM user_prefs WHERE slug = ? AND user_id <> ?');
        $st->execute([$slug, $uid]);
        if ($st->fetch()) throw new RuntimeException('Diese Adresse ist schon vergeben.');
        // R6b: Adressen umgezogener/stillgelegter Fediverse-Profile bleiben ihrer Person (sonst übernähme jemand die Alt-Antwort /ap/u/<adresse> mit movedTo)
        try { $st = site_db()->prepare("SELECT 1 FROM ap_move WHERE slug = ? AND user_id <> ? AND state IN ('moved', 'retired')"); $st->execute([$slug, $uid]); $gone = $st->fetchColumn() !== false; $st->closeCursor(); }
        catch (Throwable $e) { $gone = in_array('ap_move', db_tables(site_db()), true); }   // Tabelle fehlt = noch nie umgezogen; anderer Fehler → lieber ablehnen
        if ($gone) throw new RuntimeException('Diese Adresse ist schon vergeben.');
    }
    $oldBio = (string)($d['bio'] ?? '');
    $d['bio'] = mb_substr(trim(str_replace("\r", '', (string)($in['bio'] ?? ''))), 0, 600);
    me_bio_automod($uid, $d, $oldBio);   // 9.4: Auto-Moderation – auffällige Texte bis zur Prüfung nicht öffentlich
    $links = [];
    foreach (preg_split('/\s+/', (string)($in['links'] ?? '')) as $l) if (preg_match('#^https://[^\s<>"]{4,200}$#', $l) && count($links) < 4) $links[] = $l;
    $d['links'] = $links;
    require_once __DIR__ . '/signalpn.php'; sg_apply($d, $in);   // PN über Signal: nur Benutzername/Link, nie Telefonnummer
    $d['pub'] = array_values(array_intersect(array_keys(ME_PUB_FIELDS), array_map('strval', (array)($in['pub'] ?? []))));
    $d['show_role'] = in_array('role', $d['pub'], true);   // ältere Stellen lesen noch show_role
    $d['index'] = $public && !empty($in['index']);        // Suchmaschinen: nur auf ausdrücklichen Wunsch (sonst noindex)
    $d['federate'] = $public && !empty($in['federate']);   // 8.1: auch auf Partner-Servern zeigen (Föderation)
    me_put($uid, $d, $public ? $slug : ($slug !== '' && preg_match(ME_SLUG_RE, $slug) ? $slug : ''), $public);
    me_ap_sync($uid);   // 9.2: Fediverse – Profil privat → sofort Delete(Actor), sonst Update an die Follower
    return me_get($uid);
}
/**
 * Formular „Öffentliches Profil“ (Webseiten-Profil) – EIN Baustein für me.php?tab=profile und community.php?v=profile.
 * Speichern macht in beiden Fällen me_profile_save() (gleiche Felder, gleiche Prüfungen, Auto-Moderation, Föderation); die Identität
 * kommt nur aus der Sitzung ($uid). $hidden: versteckte Felder der Zielseite (z. B. tab/action oder gcweb), $in: abgeschickte Werte
 * nach einem Fehler, damit nichts verloren geht, $action: optionales form-Attribut (z. B. ' action="community.php?v=profile"'),
 * $noVrc: VRChat-Felder nicht zeigen (GhostCommunity ist ohne VRChat); schon gesetzte Freigaben bleiben dabei als verstecktes Feld erhalten.
 */
function me_profile_form(int $uid, array $hidden, ?array $in = null, string $action = '', bool $noVrc = false): string {
    require_once __DIR__ . '/signalpn.php';
    $p = me_get($uid); $d = $p['d'];
    if ($in !== null) {   // Eingaben nach einem Fehler wieder einsetzen (nur Anzeige, gespeichert wird nichts)
        $p['public'] = !empty($in['public']); $p['slug'] = strtolower(trim((string)($in['slug'] ?? '')));
        $d['bio'] = mb_substr(trim(str_replace("\r", '', (string)($in['bio'] ?? ''))), 0, 600);
        $d['links'] = array_values(array_filter(preg_split('/\s+/', (string)($in['links'] ?? '')) ?: []));
        $d['pub'] = array_values(array_intersect(array_keys(ME_PUB_FIELDS), array_map('strval', (array)($in['pub'] ?? []))));
        $d['index'] = !empty($in['index']); $d['federate'] = !empty($in['federate']);
    }
    $pubF = me_pub_fields($d); $hasVrc = (bool)me_vrc($uid);
    $hid = '';
    foreach ($hidden as $k => $v) $hid .= '<input type="hidden" name="' . e((string)$k) . '" value="' . e((string)$v) . '">';
    ob_start(); ?>
<form method="POST" class="me-card"<?php echo $action; ?>><?php echo $hid; ?><h3><?= gn_img('domains', 22) ?> Öffentliches Profil (freiwillig)</h3>
<div class="me-row"><label><input type="checkbox" name="public" value="1"<?php echo $p['public'] ? ' checked' : ''; ?>> Profil öffentlich zeigen</label></div>
<div class="me-row"><label for="me-slug">Adresse</label><code data-no-i18n><?php echo e(me_site()); ?>/u/</code><input type="text" id="me-slug" name="slug" maxlength="24" value="<?php echo e($p['slug']); ?>" placeholder="dein-name"></div>
<div class="me-row"><label for="me-bio">Über mich</label><textarea id="me-bio" name="bio" rows="4" maxlength="600" style="flex:1"><?php echo e($d['bio'] ?? ''); ?></textarea></div><?php if (me_bio_held($d)): ?><p class="muted small" role="status">Dein „Über mich“-Text wird kurz von einem Menschen geprüft und ist bis dahin nicht öffentlich. Grund und Stand: <a href="moderation.php">Moderations-Hinweise</a>.</p><?php endif; ?>
<div class="me-row"><label for="me-links">Links (https, max. 4)</label><input type="text" id="me-links" name="links" value="<?php echo e(implode(' ', (array)($d['links'] ?? []))); ?>" placeholder="https://… https://…"></div>
<?php $sg = sg_get($d); if ($in !== null) { $sg = ['value' => trim((string)($in['signal'] ?? '')), 'vis' => isset(SG_VIS[(string)($in['signal_vis'] ?? '')]) ? (string)$in['signal_vis'] : $sg['vis']]; } ?>
<div class="me-row"><label for="me-signal">Signal (freiwillig)</label><input type="text" id="me-signal" name="signal" maxlength="200" value="<?php echo e($sg['value']); ?>" placeholder="name.42 oder https://signal.me/#eu/…" autocomplete="off" style="flex:1"></div>
<div class="me-row"><label for="me-signal-vis">Wer sieht Signal?</label><select id="me-signal-vis" name="signal_vis"><?php foreach (SG_VIS as $k => $l) echo '<option value="' . e($k) . '"' . ($sg['vis'] === $k ? ' selected' : '') . '>' . e($l) . '</option>'; ?></select></div>
<p class="muted small">Nur Signal-Benutzername oder -Link, <b>keine Telefonnummer</b> (Datenschutz). Nie für Gäste sichtbar. <?php echo e(SG_NOTE); ?> Die Webseite sendet nichts an Signal.</p>
<fieldset class="me-row" style="border:0;padding:0;margin:12px 0"><legend class="muted" style="padding:0;margin-bottom:6px">Was andere sehen dürfen – jedes Feld einzeln (gilt für deine Profilseite und für Foren, die du mit deinem Konto verbindest):</legend>
<div class="me-themes"><?php foreach (ME_PUB_FIELDS as $k => $l) { if ($noVrc && in_array($k, ['vrc_name', 'vrc_link', 'online'], true)) { if (in_array($k, $pubF, true)) echo '<input type="hidden" name="pub[]" value="' . e($k) . '">'; continue; } echo '<label><input type="checkbox" name="pub[]" value="' . e($k) . '"' . (in_array($k, $pubF, true) ? ' checked' : '') . (!$hasVrc && in_array($k, ['vrc_name', 'vrc_link'], true) ? ' title="Erst ein VRChat-Konto in VRC Nexus Web verbinden"' : '') . '> ' . e($l) . '</label>'; } ?></div></fieldset>
<div class="me-row"><label><input type="checkbox" name="index" value="1"<?php echo !empty($d['index']) ? ' checked' : ''; ?>> Suchmaschinen dürfen die Seite aufnehmen (sonst „noindex“)</label></div>
<div class="me-row"><label><input type="checkbox" name="federate" value="1"<?php echo !empty($d['federate']) ? ' checked' : ''; ?>> Auch auf Partner-Servern zeigen (Föderation – nur Name, Text und Link)</label></div>
<button class="btn btn-gold">Speichern</button>
<?php if ($p['public'] && $p['slug']): ?> <a class="btn" href="u/<?php echo e(rawurlencode($p['slug'])); ?>" target="_blank" rel="noopener">Ansehen</a><?php endif; ?>
<p class="muted">Der Anzeigename ist immer zu sehen. Nie gezeigt werden E-Mail, 18+-Einstellungen, Geräte oder deine Welt.<?php if (!$noVrc): ?> Die VRChat-ID steckt nur im Link zum VRChat-Profil – den gibt es nur, wenn du ihn freigibst.<?php endif; ?></p></form>
<?php return (string)ob_get_clean();
}
/** 9.4: neuer/geänderter Profiltext → Regeln der Auto-Moderation (Bereich Webseite). Zurückgehalten heißt: öffentlich leer, bis ein Mensch prüft. */
function me_bio_automod(int $uid, array &$d, string $oldBio): void {
    if ($d['bio'] === $oldBio) return;
    unset($d['bio_hold']);
    try {
        require_once __DIR__ . '/automod.php';
        am_content_gone('profile', $uid);   // alter Text ist weg → offene Prüfung dazu schließen
        if ($d['bio'] === '') return;
        $v = am_evaluate(0, 'profile', $uid, $d['bio']);
        if (in_array($v['action'], ['hold', 'hide'], true)) $d['bio_hold'] = am_norm_hash($d['bio']);
        am_enqueue(0, 'profile', $uid, $uid, $v, $d['bio']);
    } catch (Throwable $e) { error_log('me_bio_automod: ' . $e->getMessage()); }
}
/** 9.4: Profiltext wartet auf Prüfung? */
function me_bio_held(array $d): bool {
    if (empty($d['bio_hold'])) return false;
    require_once __DIR__ . '/automod.php';
    return hash_equals((string)$d['bio_hold'], am_norm_hash((string)($d['bio'] ?? '')));
}
/** 9.2: ActivityPub-Abgleich (nur wenn das Modul eingerichtet ist; Fehler stören das Speichern nie) */
function me_ap_sync(int $uid, bool $deleted = false): void {
    if (setting('ap_schema', '0') === '0' && setting('ap_enabled', '0') !== '1') return;
    try { require_once APP_ROOT . '/inc/modules/activitypub.php'; $deleted ? ap_hook_user_deleted($uid) : ap_hook_user($uid); } catch (Throwable $e) { error_log('me_ap_sync: ' . $e->getMessage()); }
}
/** VRChat-Verbindung des Kontos (nur Name + ID, nie Sitzungsdaten) */
function me_vrc(int $uid): array {
    try {
        require_once APP_ROOT . '/inc/modules/vrchat.php';
        $st = vrc_db()->prepare('SELECT vrc_id, display_name FROM accounts WHERE user_id = ?');
        $st->execute([$uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if ($r && preg_match('/^(usr_[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[0-9a-z]{10})$/i', (string)$r['vrc_id'])) return ['id' => (string)$r['vrc_id'], 'name' => (string)$r['display_name']];
    } catch (Throwable $e) { /* ohne VRChat-Modul */ }
    return [];
}
/** Läuft VRChat gerade? (Status der Desktop-App aus client.php, höchstens 5 Minuten alt) – nur ja/nein, nie Welt oder Instanz */
function me_online(int $uid): bool {
    try {
        require_once APP_ROOT . '/inc/modules/vrchat.php';
        $st = vrc_db()->prepare('SELECT updated, state FROM client_state WHERE user_id = ?');
        $st->execute([$uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (!$r || (int)$r['updated'] < time() - 300) return false;
        $s = json_decode((string)$r['state'], true) ?: [];
        return !empty($s['running']);
    } catch (Throwable $e) { return false; }
}
function me_public(string $slug): ?array {
    me_schema();
    $slug = strtolower($slug);
    if (!preg_match(ME_SLUG_RE, $slug)) return null;
    $st = site_db()->prepare('SELECT p.*, u.display_name, u.username, u.created_at, r.name AS role_name, r.color AS role_color FROM user_prefs p JOIN users u ON u.id = p.user_id JOIN roles r ON r.id = u.role_id WHERE p.slug = ? AND p.public = 1 AND u.active = 1');
    $st->execute([$slug]);
    $r = $st->fetch();
    if (!$r) return null;
    $d = json_decode((string)$r['data'], true) ?: [];
    $f = me_pub_fields($d);
    $on = fn(string $k) => in_array($k, $f, true);
    $out = ['slug' => $slug, 'name' => (string)($r['display_name'] ?: $r['username']), 'fields' => $f, 'index' => !empty($d['index']),
        'since' => $on('since') ? (string)$r['created_at'] : '', 'bio' => $on('bio') && !me_bio_held($d) ? (string)($d['bio'] ?? '') : '', 'links' => $on('links') ? (array)($d['links'] ?? []) : [],
        'role' => $on('role') ? (string)$r['role_name'] : '', 'role_color' => (string)$r['role_color'], 'vrc_name' => '', 'vrc_url' => '', 'online' => null,
        // Rollen wie bei Discord: Abzeichen aller öffentlichen Rollen (ohne 18+), nur wenn „Rolle“ freigegeben ist
        'role_badges' => $on('role') ? roles_badges_html(roles_user_rows((int)$r['user_id']), 6, (int)$r['user_id']) : ''];
    if ($on('role')) $out['role_color'] = roles_color_fix(roles_display_color(roles_user_rows((int)$r['user_id']), (string)$r['role_color']))[0];
    if ($on('vrc_name') || $on('vrc_link')) {
        $v = me_vrc((int)$r['user_id']);
        if ($v && $on('vrc_name')) $out['vrc_name'] = $v['name'];
        if ($v && $on('vrc_link')) $out['vrc_url'] = 'https://vrchat.com/home/user/' . rawurlencode($v['id']);
    }
    if ($on('online')) $out['online'] = me_online((int)$r['user_id']);
    // 9.3: Anordnung der Karten (eigene oder Standard) + Karte „Meine Kollab-Gesuche“ nur, wenn eingeschaltet
    $out['layout'] = me_layout($d); $out['custom'] = me_layout_custom($d); $out['projects'] = [];
    foreach ($out['layout'] as $w) if ($w['id'] === 'projects' && $w['on']) {
        try { require_once __DIR__ . '/collab.php'; $out['projects'] = cb_user_open((int)$r['user_id']); } catch (Throwable $e) { $out['projects'] = []; }
    }
    return $out;
}
/**
 * 9.2: Was eine verbundene App mit Scope „presence“ (z. B. ein WoltLab-Forum) über das Konto erfährt – nur freigegebene Felder.
 * online = null heißt „nicht freigegeben“ (nicht: offline).
 */
function me_presence(array $user): array {
    $uid = (int)$user['id'];
    $p = me_get($uid); $d = $p['d'];
    $f = me_pub_fields($d);
    $on = fn(string $k) => in_array($k, $f, true);
    $out = ['id' => $uid, 'name' => (string)(($user['display_name'] ?? '') !== '' ? $user['display_name'] : $user['username']),
        'profile_url' => (int)$p['public'] === 1 && $p['slug'] !== '' ? me_profile_url((string)$p['slug']) : null, 'online' => $on('online') ? me_online($uid) : null, 'vrchat' => null];
    try { require_once __DIR__ . '/avatar.php'; $out['avatar_url'] = user_avatar_url($uid, 128, true); } catch (Throwable $e) { /* 9.6: Profilbild ist öffentlich, ohne Freigabe */ }
    if ($on('vrc_name') || $on('vrc_link')) {
        $v = me_vrc($uid);
        if ($v) $out['vrchat'] = array_filter(['name' => $on('vrc_name') ? $v['name'] : '', 'url' => $on('vrc_link') ? 'https://vrchat.com/home/user/' . rawurlencode($v['id']) : ''], fn($x) => $x !== '') ?: null;
    }
    return $out;
}

// ---------- Benachrichtigungs-Center ----------
function me_notes(array $u): array {
    $out = []; $p = me_get((int)$u['id']); $seen = (int)$p['notif_seen'];
    try {
        require_once APP_ROOT . '/inc/modules/changelog.php';
        foreach (array_slice(cl_fetch(), 0, 6) as $r) if (!$r['pre']) $out[] = ['t' => strtotime($r['date']) ?: 0, 'icon' => '📦', 'title' => 'VRC Nexus ' . cl_ver($r['v']) . ' ist erschienen', 'href' => 'changelog.php#v' . $r['v']];
    } catch (Throwable $e) { /* GitHub nicht erreichbar */ }
    try {   // 9.0: auch D2 Nexus und der Discord-Bot
        require_once APP_ROOT . '/inc/modules/releases.php';
        foreach (['d2', 'bot'] as $pid) foreach (array_slice(array_values(array_filter(rel_fetch($pid), fn($r) => !$r['pre'])), 0, 3) as $r)
            $out[] = ['t' => strtotime($r['date']) ?: 0, 'icon' => REL_PROJECTS[$pid][0], 'title' => REL_PROJECTS[$pid][1] . ' v' . $r['v'] . ' ist erschienen', 'href' => $pid === 'd2' ? 'downloads.php#more' : REL_PROJECTS[$pid][4]];
    } catch (Throwable $e) { /* GitHub nicht erreichbar */ }
    try {   // 9.0: Störungen der GhostNode-Dienste (letzte 7 Tage)
        require_once APP_ROOT . '/inc/modules/status.php';
        foreach (array_slice(st_summary()['incidents'], 0, 5) as $inc) {
            if ((int)$inc['start'] < time() - 7 * 86400) continue;
            $out[] = ['t' => (int)($inc['end'] ?: $inc['start']), 'icon' => $inc['end'] ? '✅' : '⚠️', 'title' => $inc['name'] . ($inc['end'] ? ' läuft wieder' : ' ist gestört'),
                      'sub' => $inc['end'] ? 'Störung von ' . date('d.m. H:i', (int)$inc['start']) . ' bis ' . date('H:i', (int)$inc['end']) : (string)$inc['msg'], 'href' => 'status.php'];
        }
    } catch (Throwable $e) { /* Status optional */ }
    try {
        require_once APP_ROOT . '/inc/modules/calendar.php';
        $now = new DateTimeImmutable('now');
        foreach (array_slice(cal_items($now, $now->modify('+7 days'), false, ['events']), 0, 8) as $it) {
            $ts = strtotime((string)($it['start'] ?? $it['start_at'] ?? '')) ?: 0;
            if ($ts && $ts >= time() - 3600) $out[] = ['t' => $ts, 'icon' => '📅', 'title' => (string)($it['title'] ?? 'Termin'), 'sub' => date('d.m. H:i', $ts), 'href' => 'calendar.php', 'future' => true];
        }
    } catch (Throwable $e) { /* Kalender nicht verfügbar */ }
    try {
        require_once APP_ROOT . '/inc/modules/nexusweb.php';
        $va = function_exists('vrc_account') ? vrc_account((int)$u['id']) : null;
        if ($va && nx_account(strtolower((string)($va['vrc_id'] ?? '')))) {   // nur mit bestehendem Nexus-Konto (hier nichts anlegen)
            $who = nxweb_who((int)$u['id']);
            $in = nc_inbox($who, false);
            foreach (array_slice((array)($in['items'] ?? []), 0, 10) as $x) $out[] = ['t' => (int)($x['created'] ?? 0), 'icon' => '💬', 'title' => (string)($x['name'] ?? 'Jemand') . ' hat geantwortet', 'sub' => mb_substr((string)($x['text'] ?? ''), 0, 90), 'href' => 'nexus.php#community'];
        }
    } catch (Throwable $e) { /* ohne VRChat-Verbindung keine Community */ }
    try {   // 9.9: bald ablaufende Lizenz-Schlüssel + offene Übertragungen (Einstellung „Ablauf-Erinnerung“ unter 🔑 Lizenzen)
        require_once APP_ROOT . '/inc/modules/nexuslic.php';
        foreach (nl_user_notes((int)$u['id']) as $n) $out[] = $n;
    } catch (Throwable $e) { /* ohne Lizenz-Register */ }
    try {   // 9.6: ungelesene Mails im internen Postfach
        require_once APP_ROOT . '/inc/modules/inbox.php';
        if ($n = inbox_note((int)$u['id'])) $out[] = $n;
    } catch (Throwable $e) { /* Postfach optional */ }
    try {   // 9.2: offene Folgeanfragen aus dem Fediverse
        if (setting('ap_schema', '0') !== '0') {
            $st = site_db()->prepare("SELECT COUNT(*), MAX(created) FROM ap_followers WHERE user_id = ? AND state = 'pending'"); $st->execute([(int)$u['id']]);
            [$pn, $pt] = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
            if ((int)$pn > 0) $out[] = ['t' => (int)$pt, 'icon' => '🐘', 'title' => (int)$pn . ' Folgeanfrage(n) aus dem Fediverse', 'sub' => 'Annehmen oder ablehnen unter „Fediverse“', 'href' => 'me.php?tab=fedi'];
        }
    } catch (Throwable $e) { /* ohne ActivityPub */ }
    foreach ($out as &$o) $o['new'] = empty($o['future']) && $o['t'] > $seen;
    unset($o);
    usort($out, fn($a, $b) => $b['t'] <=> $a['t']);
    return $out;
}
function me_notes_seen(int $uid): void { me_put($uid, me_get($uid)['d'], null, null, time()); }

// ---------- Webhooks ----------
/** https-Adresse prüfen: keine internen/reservierten Ziele (auch nicht über DNS) → [url, host, ip] */
function me_hook_target(string $url): array {
    $url = trim($url);
    $p = parse_url($url);
    if (!$p || ($p['scheme'] ?? '') !== 'https' || empty($p['host']) || isset($p['user']) || isset($p['pass'])) throw new RuntimeException('Nur https-Adressen (ohne Zugangsdaten).');
    if (strlen($url) > 400) throw new RuntimeException('Adresse zu lang.');
    require_once __DIR__ . '/../core/netguard.php';   // 9.4: gemeinsamer SSRF-Schutz (A + AAAA, CGNAT, Link-Local …)
    try { [, $host, $port, $ip] = net_target($url, ['schemes' => ['https']]); }
    catch (NetGuardError $e) { throw new RuntimeException($e->getMessage()); }
    return [$url, $host, $ip, $port];
}
function me_hooks_save(int $uid, array $in): array {
    $p = me_get($uid); $d = $p['d']; $list = (array)($d['hooks'] ?? []);
    if (($in['do'] ?? '') === 'add') {
        if (count($list) >= 5) throw new RuntimeException('Höchstens 5 Webhooks.');
        [$url] = me_hook_target((string)($in['url'] ?? ''));
        $ev = array_values(array_intersect(array_keys(ME_HOOK_EVENTS), (array)($in['events'] ?? [])));
        if (!$ev) throw new RuntimeException('Mindestens ein Ereignis wählen.');
        $list[] = ['id' => bin2hex(random_bytes(4)), 'url' => $url, 'events' => $ev, 'fails' => 0, 'last' => 0, 'secret' => 'whsec_' . bin2hex(random_bytes(24))];   // 8.1: Signatur-Schlüssel je Webhook
    } elseif (($in['do'] ?? '') === 'secret') {   // 8.1: Signatur-Schlüssel (neu) erzeugen
        foreach ($list as &$h) if (($h['id'] ?? '') === (string)($in['id'] ?? '')) $h['secret'] = 'whsec_' . bin2hex(random_bytes(24));
        unset($h);
    } elseif (($in['do'] ?? '') === 'del') {
        $list = array_values(array_filter($list, fn($h) => ($h['id'] ?? '') !== (string)($in['id'] ?? '')));
    }
    $d['hooks'] = $list; me_put($uid, $d);
    return $list;
}
/** eine Nachricht senden (Discord-kompatibel: „content“) – fest auf die geprüfte IP, keine Weiterleitungen */
/**
 * 8.1: Webhook-Signatur – Kopfzeilen „X-GhostNode-Timestamp“ (Unix-Sekunden) und
 * „X-GhostNode-Signature: sha256=<HMAC-SHA256(secret, timestamp + "." + body)>“. Empfänger prüfen: gleiche Rechnung, Zeit ±5 min.
 */
function me_hook_sign(string $secret, string $body, int $ts): array {
    return ['X-GhostNode-Timestamp: ' . $ts, 'X-GhostNode-Signature: sha256=' . hash_hmac('sha256', $ts . '.' . $body, $secret)];
}
function me_hook_verify(string $secret, string $body, string $tsHeader, string $sigHeader, int $now = 0): bool {
    $now = $now ?: time(); $ts = (int)$tsHeader;
    if (abs($now - $ts) > 300 || strpos($sigHeader, 'sha256=') !== 0) return false;
    return hash_equals(hash_hmac('sha256', $ts . '.' . $body, $secret), substr($sigHeader, 7));
}
function me_hook_send(string $url, string $text, array $extra = [], string $secret = ''): bool {
    try { [$u, $host, $ip, $port] = me_hook_target($url); } catch (Throwable $e) { return false; }
    $body = json_encode(['content' => mb_substr($text, 0, 1900), 'username' => 'GhostNode'] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $hdr = ['Content-Type: application/json', 'User-Agent: GhostNode-Webhooks'];
    if ($secret !== '') $hdr = array_merge($hdr, me_hook_sign($secret, $body, time()));
    $ch = curl_init($u);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_RESOLVE => [$host . ':' . $port . ':' . (strpos($ip, ':') !== false ? '[' . $ip . ']' : $ip)], CURLOPT_HTTPHEADER => $hdr, CURLOPT_POSTFIELDS => $body]);
    curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return $code >= 200 && $code < 300;
}
/** Aufgabe „webhooks“: neue Version / bald beginnende Termine an alle abonnierten Adressen */
function me_hooks_run(): string {
    me_schema();
    $msgs = ['release' => [], 'event' => []];
    try {
        require_once APP_ROOT . '/inc/modules/changelog.php';
        $rel = array_values(array_filter(cl_fetch(), fn($r) => !$r['pre']));
        $last = setting('me_hook_release', '');
        if ($rel && $last === '') set_setting('me_hook_release', $rel[0]['v']);   // erster Lauf: nichts Altes schicken
        elseif ($rel && version_compare($rel[0]['v'], $last, '>')) { $msgs['release'][] = '📦 **VRC Nexus ' . cl_ver($rel[0]['v']) . '** ist erschienen: ' . me_site() . '/changelog.php'; set_setting('me_hook_release', $rel[0]['v']); }
    } catch (Throwable $e) { /* egal */ }
    try {
        require_once APP_ROOT . '/inc/modules/calendar.php';
        $sent = json_decode(setting('me_hook_events', '[]'), true) ?: [];
        $now = new DateTimeImmutable('now');
        foreach (cal_items($now, $now->modify('+1 day'), false, ['events']) as $it) {
            $ts = strtotime((string)($it['start'] ?? $it['start_at'] ?? '')) ?: 0; $key = md5(($it['title'] ?? '') . '|' . $ts);
            if ($ts > time() && $ts - time() <= 3600 && !in_array($key, $sent, true)) { $msgs['event'][] = '📅 **' . ($it['title'] ?? 'Termin') . '** beginnt um ' . date('H:i', $ts) . ' Uhr'; $sent[] = $key; }
        }
        set_setting('me_hook_events', json_encode(array_slice($sent, -200)));
    } catch (Throwable $e) { /* egal */ }
    if (!$msgs['release'] && !$msgs['event']) return 'nichts Neues';
    $n = 0;
    foreach (site_db()->query('SELECT user_id, data FROM user_prefs')->fetchAll() as $r) {
        $d = json_decode((string)$r['data'], true) ?: []; $ch = false;
        foreach ((array)($d['hooks'] ?? []) as $i => $h) {
            if ((int)($h['fails'] ?? 0) >= 10) continue;   // nach 10 Fehlern pausiert
            foreach ($h['events'] as $ev) foreach ($msgs[$ev] ?? [] as $m) { $ok = me_hook_send($h['url'], $m, [], (string)($h['secret'] ?? '')); $d['hooks'][$i]['fails'] = $ok ? 0 : (int)($h['fails'] ?? 0) + 1; $d['hooks'][$i]['last'] = time(); $ch = true; if ($ok) $n++; }
        }
        if ($ch) site_db()->prepare('UPDATE user_prefs SET data = ? WHERE user_id = ?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $r['user_id']]);
    }
    return $n . ' Webhook-Nachrichten gesendet';
}

// ---------- Lizenzen ----------
function me_licences(int $uid): array {
    try {
        require_once APP_ROOT . '/inc/modules/vrchat.php';
        $acc = vrc_account($uid);
        $vid = strtolower((string)($acc['vrc_id'] ?? ''));
        if ($vid === '') return ['linked' => false, 'keys' => []];
        require_once APP_ROOT . '/inc/modules/nexuslic.php';
        nl_schema();
        $st = nl_db()->prepare('SELECT id, name, roles, iat, exp, revoked FROM lic_keys WHERE lower(uid) = ? ORDER BY iat DESC');
        $st->execute([$vid]);
        return ['linked' => true, 'vrc_id' => $vid, 'keys' => $st->fetchAll()];
    } catch (Throwable $e) { return ['linked' => false, 'keys' => [], 'error' => $e->getMessage()]; }
}

// ---------- Datenschutz ----------
function me_export(array $u): array {
    $uid = (int)$u['id'];
    $db = site_db();
    $user = $db->prepare('SELECT * FROM users WHERE id = ?'); $user->execute([$uid]); $row = $user->fetch() ?: [];
    foreach (['password_hash', 'totp_secret', 'totp_recovery', 'session_version'] as $k) unset($row[$k]);   // Geheimnisse nie ausgeben
    $sess = $db->prepare('SELECT ip, agent, created, last_seen FROM user_sessions WHERE user_id = ?'); $sess->execute([$uid]);
    $log = $db->prepare('SELECT ts, action, detail, ip FROM audit_log WHERE user_id = ? ORDER BY id DESC LIMIT 500'); $log->execute([$uid]);
    $p = me_get($uid);
    $out = ['exported' => date('c'), 'site' => acc_base_url(), 'account' => $row, 'preferences' => $p['d'], 'public_profile' => ['address' => $p['slug'], 'public' => (bool)$p['public'], 'fields' => me_pub_fields($p['d']), 'index' => !empty($p['d']['index'])],
        'sessions' => $sess->fetchAll(), 'activity' => $log->fetchAll()];
    try {   // Einzelne Rechte (ohne Angabe, wer sie vergeben hat)
        require_once APP_ROOT . '/inc/core/roles.php';
        // 18+-Rechte nur mit Namen, wenn das 18+-Tor für diese Person offen ist – sonst neutral
        require_once __DIR__ . '/age18acc.php';
        $up = uperm_rows($uid); $ok18 = $up && v18_allowed($u);
        foreach ($up as &$r) if (!$ok18 && uperm_is_adult((string)$r['permission'])) { $r['permission'] = 'weiteres Recht (Einzelheiten auf Anfrage)'; $r['note'] = ''; }
        unset($r);
        if ($up) $out['einzelne_rechte'] = array_map(fn($r) => ['recht' => $r['permission'], 'name' => ROLE_PERM_TITLES[$r['permission']] ?? $r['permission'],
            'notiz' => (string)$r['note'], 'seit' => date('c', (int)$r['created']), 'bis' => $r['expires'] === null ? null : date('c', (int)$r['expires'])], $up);
    } catch (Throwable $e) { error_log('me_export (einzelne_rechte): ' . get_class($e)); }
    try { require_once __DIR__ . '/gcqueer.php'; $out['lgbtqia'] = gq_export_user($uid); } catch (Throwable $e) { /* 🏳️‍🌈 freiwillige Angaben + Einwilligungsprotokoll */ }
    try { require_once __DIR__ . '/gchooks.php'; $out['ghostcommunity'] = gch_export($uid); } catch (Throwable $e) { error_log('me_export (ghostcommunity): ' . get_class($e)); }   // Einwilligungen, Alben, 🔒-Metadaten, Log
    try { require_once __DIR__ . '/gcchat.php'; if ($c = gcc_export($uid)) $out['browser_chat'] = $c; } catch (Throwable $e) { error_log('me_export (browser_chat): ' . get_class($e)); }   // 💬 Geräte, Sicherungen (nur Chiffretext), Vermerke, Kopplungen, Anhänge
    try { require_once __DIR__ . '/collab.php'; $out['collab'] = cb_export($uid); } catch (Throwable $e) { /* 9.3: Kollab-Suche */ }
    try { require_once __DIR__ . '/avatarbasen.php'; $out['avatarbasen'] = ab_export_user($uid); } catch (Throwable $e) { /* 🧩 Avatar-Basen & Favoriten */ }
    try { require_once __DIR__ . '/newsletter.php'; $out['newsletter'] = news_export($uid); } catch (Throwable $e) { /* 9.3: Newsletter */ }
    try { require_once __DIR__ . '/ghostpush.php'; if ($g = gpush_export($uid)) $out['ghostpush'] = $g; } catch (Throwable $e) { /* GhostPush: nur Gerätenamen und Einstellungen, nie Zugangsdaten */ }
    try { require_once __DIR__ . '/medien_ablage.php'; if ($m = ma_export($uid)) $out['medien_ablage'] = $m; } catch (Throwable $e) { /* Medien-Ablage: Aufträge (nie Zugangsdaten oder Belege) */ }
    try { require_once __DIR__ . '/medien_webhook.php'; if ($w = mwh_export($uid)) $out['medien_webhooks'] = $w; } catch (Throwable $e) { error_log('me_export (medien_webhooks): ' . get_class($e)); }   // ohne Adressen; 18+ nur im Export hinter dem Tor
    foreach (['x', 'reddit', 'bsky'] as $q) if (!empty($ok18) || v18_allowed($u)) if ($l = json_decode(setting('nsfw_' . $q . '_' . $uid, ''), true)) $out['medien_listen'][$q] = $l;   // eigene Listen der Medien-Quellen, nur hinter dem Tor
    try { require_once __DIR__ . '/medien_yt.php'; if ($y = yt_export_user($uid)) $out['youtube'] = $y; } catch (Throwable $e) { error_log('me_export (youtube): ' . get_class($e)); }   // GhostMedia: Abos, Sperrliste, Einstellungen
    try { require_once __DIR__ . '/admindl.php'; if ($v = adl_export($uid)) $out['abgerufene_dateien'] = $v; } catch (Throwable $e) { error_log('me_export (abgerufene_dateien): ' . get_class($e)); }
    try { require_once __DIR__ . '/video_dl.php'; if ($v = vd_export($uid)) $out['video_downloads'] = $v; } catch (Throwable $e) { error_log('me_export (video_downloads): ' . get_class($e)); }
    try { require_once __DIR__ . '/conplan.php'; if ($pl = con_export_user($uid)) $out['ghostplaner'] = $pl; } catch (Throwable $e) { error_log('me_export (ghostplaner): ' . get_class($e)); }   // GhostPlaner: eigene Pläne, Vorlagen, Papierkorb, Kalender-Abo (ohne Prüfsumme)
    try { require_once __DIR__ . '/pcbau.php'; if ($v = pb_export_user($uid)) $out['ghostbuild'] = $v; } catch (Throwable $e) { error_log('me_export (ghostbuild): ' . get_class($e)); }   // GhostBuild: gespeicherte PC-Setups (ohne Prüfsumme des Teilen-Links)
    try { require_once __DIR__ . '/kofirole.php'; $out['kofi'] = kr_export($uid); } catch (Throwable $e) { /* Ko-fi-Supporter */ }
    try { require_once __DIR__ . '/gsantrag.php'; $out['antraege'] = gsa_export($uid); } catch (Throwable $e) { /* Gameserver-/Speicher-Anträge */ }
    try { require_once __DIR__ . '/mailreg.php'; $out['ghostmail'] = mrg_export($uid); } catch (Throwable $e) { /* GhostMail-Postfächer (nie Passwörter) */ }
    try { $st = site_db()->prepare('SELECT address FROM mailcow_zweit WHERE user_id = ? ORDER BY address'); $st->execute([$uid]); if ($z = $st->fetchAll(PDO::FETCH_COLUMN)) $out['ghostmail_zweite_adressen'] = $z; } catch (Throwable $e) { error_log('me_export (mailcow_zweit): ' . get_class($e)); }
    try { $out['dashboard'] = array_filter(user_kv_all($uid), fn($k) => !str_starts_with((string)$k, 'g18_'), ARRAY_FILTER_USE_KEY); } catch (Throwable $e) { /* 9.0: Dashboard-Anordnung, Notizbuch, Lesezeichen … – 🔞 g18_* nur über daten18.php */ }
    try {
        require_once APP_ROOT . '/inc/modules/vrchat.php';
        $acc = vrc_account($uid);
        if ($acc) $out['vrchat'] = ['vrc_id' => $acc['vrc_id'] ?? '', 'display_name' => $acc['display_name'] ?? '', 'note' => 'Sitzungs-Cookies werden verschlüsselt gespeichert und nicht exportiert.'];
    } catch (Throwable $e) { /* ohne VRChat */ }
    try {
        require_once __DIR__ . '/ghostid.php'; nc_gid_merges_schema();
        $q = nc_db()->prepare('SELECT gn_id, vrc_id, at, snapshot FROM gid_merges WHERE user_id = ? ORDER BY id'); $q->execute([$uid]);
        $out['ghostid_links'] = $q->fetchAll(PDO::FETCH_ASSOC);   // Zuordnungen GhostID ↔ VRChat-ID (Zusammenführungen, frühere Verbindungen)
    } catch (Throwable $e) { /* ohne VRChat-Modul */ }
    try { require_once APP_ROOT . '/inc/modules/creator.php'; if ($c = cr_export($uid)) $out['creator'] = $c; } catch (Throwable $e) { /* 9.3: Creator-Seite, Portfolio, Wartelisten, Board */ }
    try { require_once APP_ROOT . '/inc/modules/pageblocks.php'; $out += pb_export($uid); } catch (Throwable $e) { /* 9.9: Seiten-Baukasten */ }
    try { require_once __DIR__ . '/roadmapvote.php'; $out['roadmap_votes'] = array_keys(rv_mine($uid)); } catch (Throwable $e) { /* 9.4: Roadmap-Abstimmung */ }
    try { require_once __DIR__ . '/feedback.php'; $out['feedback'] = fb_export($uid); } catch (Throwable $e) { /* 9.4: Rückmelde-Center */ }
    try { require_once __DIR__ . '/spaces.php'; $out['community_spaces'] = cs_export_user($uid); $out['automod'] = am_export_user($uid); } catch (Throwable $e) { /* 9.4: Community-Räume, Auto-Moderation */ }
    try { if ($vid = me_rooms_vrc($uid)) { require_once APP_ROOT . '/inc/modules/rooms.php'; $out['chatrooms'] = rm_export_vrc($vid); } } catch (Throwable $e) { /* 9.5: Chaträume */ }
    try { if ($vid = me_rooms_vrc($uid)) { require_once APP_ROOT . '/inc/modules/albums.php'; $out['photo_albums'] = al_export_vrc($vid); } } catch (Throwable $e) { /* 9.9: 📸 Foto-Alben (nur Metadaten – Inhalte sind Ende-zu-Ende verschlüsselt) */ }
    try { if ($vid = me_rooms_vrc($uid)) { require_once APP_ROOT . '/inc/modules/chatwait.php'; $out['nexus_chat_waiting'] = cw_export($vid); } } catch (Throwable $e) { /* 9.9: Warte-Einträge + Blockliste (Inhalte liegen nur auf den Geräten) */ }
    try { require_once __DIR__ . '/nexuslic.php'; $lo = nl_user_overview($uid); $out['licences'] = ['vrc_id' => $lo['vrc_id'], 'keys' => $lo['keys'], 'remind_days' => $lo['remind'], 'note' => 'Die signierten Schlüssel selbst werden nicht exportiert (sie stehen in der App).']; } catch (Throwable $e) { /* 9.9: Lizenzen 2.0 */ }
    try { require_once __DIR__ . '/avatar.php'; $out['profile_picture'] = av_export_user($uid); } catch (Throwable $e) { /* 9.6: Profilbild */ }
    try { require_once __DIR__ . '/ghosttranslate.php'; if ($t = gt_export_user($uid)) $out['ghosttranslate'] = $t; } catch (Throwable $e) { /* 🌍 GhostTranslate: nur Zeichenzähler, nie Texte */ }
    try { require_once __DIR__ . '/ghosttranslate.php'; if ($t = gt_export_own($uid)) $out['ghosttranslate_einstellungen'] = $t; } catch (Throwable $e) { error_log('me_export (ghosttranslate): ' . get_class($e)); }   // eigene Wortliste und DeepL-Zustimmung
    try { require_once __DIR__ . '/ghostlive.php'; if ($t = glive_export_user($uid)) $out['ghostlive'] = $t; } catch (Throwable $e) { /* 📺 GhostLive: nur Zeiten */ }
    try { require_once __DIR__ . '/ghostsearch.php'; if ($g = gs_export_user($uid)) $out['ghostsearch'] = $g; } catch (Throwable $e) { error_log('me_export (ghostsearch): ' . get_class($e)); }   // 🔎 nur Zähler und Sitzungs-Zeiten, nie Suchbegriffe
    try { require_once __DIR__ . '/ghostsky_web.php'; if ($v = gsw_export($uid)) $out['ghostsky'] = $v; } catch (Throwable $e) { error_log('me_export (atproto): ' . get_class($e)); }   // verbundene Konten: nur Handle, Kennung, Datum
    try { require_once __DIR__ . '/ghostlabels.php'; if ($v = lbl_export_user($uid)) $out['ghostlabels'] = $v; } catch (Throwable $e) { error_log('me_export (ghostlabels): ' . get_class($e)); }   // verknüpfte Bluesky-Konten
    try { require_once __DIR__ . '/ghostlinks.php'; $out['kurzlinks'] = gl_export_user($uid); } catch (Throwable $e) { /* 🔗 GhostLinks */ }
    try { require_once __DIR__ . '/upload.php'; $out['uploads'] = upl_export_user($uid); } catch (Throwable $e) { /* 📤 GhostDrop (Liste mit Links, ohne IP-Prüfsummen) */ }
    try { require_once __DIR__ . '/gamehub.php'; $out['game_hub'] = gh_export_user($uid); } catch (Throwable $e) { /* 🎮 GhostGames: Merkliste, Cheats, Stimmen, Meldungen */ }
    try { require_once __DIR__ . '/ghostmovie_lib.php'; $out['ghostmovie'] = mv_export_user($uid); } catch (Throwable $e) { error_log('GhostMovie: Export ' . get_class($e)); /* 🎬 GhostMovie: Merkliste, Fortschritt, Einstellungen, Feed-Adressen (ohne Hash) */ }
    try { $st = site_db()->prepare('SELECT tg_id, username, name, linked FROM tg_links WHERE user_id = ?'); $st->execute([$uid]); if ($r = $st->fetch()) $out['telegram'] = ['id' => (string)$r['tg_id'], 'username' => (string)$r['username'], 'name' => (string)$r['name'], 'linked' => date('c', (int)$r['linked'])]; } catch (Throwable $e) { /* Anmeldung mit Telegram */ }
    try { $out['account_changes'] = ks_export($uid); } catch (Throwable $e) { /* Konto-Schutz: offene Änderungen */ }
    try { require_once __DIR__ . '/idcheck.php'; $out['age_id_check'] = idc_export_user($uid); } catch (Throwable $e) { /* 🪪 Ausweis-Prüfung: nur Ergebnis-Daten, nie das Bild */ }
    try { require_once __DIR__ . '/videocheck.php'; if ($v = vc_export_user($uid)) $out['age_id_check_video'] = $v; } catch (Throwable $e) { /* 🎥 Video-Hilfe: nur ob genutzt/gespeichert, nie Bilder oder Werte */ }
    return $out;
}
/** Konto löschen – nur mit Bestätigung; Besitzer-/Systemkonten nicht */
function me_delete(array $u, string $confirm, string $password): void {
    if (!empty($u['role_is_system'])) throw new RuntimeException('Das Besitzer-Konto kann nicht gelöscht werden.');
    if (mb_strtolower(trim($confirm)) !== mb_strtolower((string)$u['username'])) throw new RuntimeException('Zur Bestätigung deinen Benutzernamen eintippen.');
    if ((string)($u['password_hash'] ?? '') !== '' && !password_verify($password, (string)$u['password_hash'])) throw new RuntimeException('Passwort falsch.');
    $uid = (int)$u['id'];
    require_once __DIR__ . '/konto_loeschen.php';
    if (!empty($u['preview'])) throw new RuntimeException('Nicht während „Ansicht als Rolle“.');
    if ($why = kl_verboten($uid)) throw new RuntimeException($why);
    audit('Konto gelöscht', 'auf eigenen Wunsch', 'warn', $u);   // wird beim Löschen mit pseudonymisiert
    konto_loeschen($u);   // alle Daten; Fehlgeschlagenes holt die Aufgabe „cleanup“ nach
}

/** 9.5: VRChat-ID des Kontos (Chaträume laufen über das Nexus-Konto mit dieser ID) – '' ohne Verbindung */
function me_rooms_vrc(int $uid): string {
    try { require_once APP_ROOT . '/inc/modules/vrchat.php'; $acc = vrc_account($uid); $v = strtolower((string)($acc['vrc_id'] ?? '')); return preg_match('/^(?:usr_[0-9a-f-]{36}|[0-9a-z]{10})$/', $v) ? $v : ''; } catch (Throwable $e) { return ''; }
}
// ---------- 8.1: Datenschutz-Center – alles auf einen Blick, mit Sofort-Knöpfen ----------
function me_privacy(int $uid): array {
    $p = me_get($uid); $d = $p['d'];
    $out = ['public' => (int)$p['public'] === 1, 'slug' => (string)$p['slug'], 'hooks' => count((array)($d['hooks'] ?? [])), 'devices' => [], 'sessions' => 0, 'vrchat' => false, 'current' => (string)($_SESSION['auth']['sid'] ?? '')];
    try { require_once APP_ROOT . '/inc/modules/nexus_client.php'; $out['devices'] = nc_tokens($uid); } catch (Throwable $e) { $out['devices'] = []; }
    try { require_once APP_ROOT . '/inc/modules/watchpet.php'; $out['watches'] = wp_devices($uid); } catch (Throwable $e) { $out['watches'] = []; }   // ⌚ Uhren (Fluffogotchi)
    try { $out['sessions'] = count(sessions_list($uid)); } catch (Throwable $e) { $out['sessions'] = 0; }
    try { require_once APP_ROOT . '/inc/modules/oauth.php'; $out['apps'] = oa_grants($uid); } catch (Throwable $e) { $out['apps'] = []; }   // 8.1 „Mit GhostID anmelden“
    try { require_once APP_ROOT . '/inc/modules/mcpconn.php'; $out['mcc'] = mcc_connections($uid); } catch (Throwable $e) { $out['mcc'] = []; }   // 🔌 Claude-Konnektoren
    try { require_once APP_ROOT . '/inc/modules/vrchat.php'; $acc = vrc_account($uid); $out['vrchat'] = !empty($acc['vrc_id']); } catch (Throwable $e) { /* egal */ }
    try { require_once __DIR__ . '/newsletter.php'; $out['newsletter'] = news_sub_of_user($uid); } catch (Throwable $e) { $out['newsletter'] = null; }   // 9.3
    try { require_once __DIR__ . '/collab.php'; $q = cb_db()->prepare("SELECT COUNT(*) FROM collab_posts WHERE user_id = ? AND status IN ('open', 'review')"); $q->execute([$uid]); $out['collab'] = (int)$q->fetchColumn(); } catch (Throwable $e) { $out['collab'] = 0; }
    try { require_once __DIR__ . '/feedback.php'; $out['feedback'] = fb_count_user($uid); } catch (Throwable $e) { $out['feedback'] = ['items' => 0, 'votes' => 0]; }   // 9.4
    try { $vid = me_rooms_vrc($uid); if ($vid !== '') { require_once APP_ROOT . '/inc/modules/rooms.php'; $out['chatrooms'] = rm_count_vrc($vid); } else $out['chatrooms'] = null; } catch (Throwable $e) { $out['chatrooms'] = null; }   // 9.5
    // 9.9 Discord ↔ Nexus: Rollen-Abgleich (Standard an, abschaltbar) und „online in VRChat“ im Discord (Standard aus)
    try { require_once __DIR__ . '/dcsync.php'; $out['discord'] = ['linked' => (string)(user_load($uid)['discord_id'] ?? '') !== ''] + dcs_prefs_from($d); } catch (Throwable $e) { $out['discord'] = null; }
    try { require_once __DIR__ . '/gcchat.php'; $g = gcc_web_data($uid); $out['gchat'] = $g['devices'] || $g['backups'] ? $g : null; } catch (Throwable $e) { error_log('me_privacy (chat): ' . get_class($e)); $out['gchat'] = null; }
    return $out;
}
function me_privacy_act(int $uid, string $act, array $in): string {
    switch ($act) {
        case 'gchat_erase':   // 💬 Browser-Chat: Sicherungen und Browser-Geräte löschen (geht auch bei abgeschaltetem Chat)
            if (!empty(current_user()['preview'])) return 'Nicht während „Ansicht als Rolle“.';
            if (($in['confirm'] ?? '') !== '1') return 'Nichts gelöscht – bitte erst „Ja, endgültig löschen“ ankreuzen.';
            require_once __DIR__ . '/gcchat.php';
            $n = gcc_web_erase($uid);
            audit('Datenschutz', 'Chat-Sicherungen und Browser-Geräte gelöscht (' . $n['devices'] . ' Geräte, ' . $n['backups'] . ' Sicherungen)', 'info');
            return 'Gelöscht: ' . $n['devices'] . ' Browser-Gerät(e) und ' . $n['backups'] . ' Sicherung(en). Geräte der App bleiben.';
        case 'public_off':
            me_schema();
            site_db()->prepare('UPDATE user_prefs SET public = 0, updated = ? WHERE user_id = ?')->execute([time(), $uid]);
            me_ap_sync($uid);   // 9.2: auch im Fediverse sofort weg
            audit('Datenschutz', 'öffentliches Profil ausgeschaltet', 'info');
            return 'Öffentliches Profil ist aus.';
        case 'device_revoke':
            require_once APP_ROOT . '/inc/modules/nexus_client.php';
            nc_token_revoke($uid, (int)($in['id'] ?? 0));
            audit('Datenschutz', 'Gerät entfernt', 'info');
            return 'Gerät entfernt – es kommt ohne neues Token nicht mehr rein.';
        case 'watch_revoke':   // ⌚ eine Uhr trennen (Fluffogotchi)
            require_once APP_ROOT . '/inc/modules/watchpet.php';
            $n = wp_revoke($uid, max(1, (int)($in['id'] ?? 0)));
            audit('Uhr getrennt (Fluffogotchi)', $n . ' Gerät(e)', 'security');
            return $n ? 'Uhr getrennt – ihr Zugang gilt ab sofort nicht mehr.' : 'Nichts zu trennen.';
        case 'devices_all':
            require_once APP_ROOT . '/inc/modules/nexus_client.php';
            foreach (nc_tokens($uid) as $t) nc_token_revoke($uid, (int)$t['id']);
            try { require_once APP_ROOT . '/inc/modules/watchpet.php'; wp_revoke($uid); } catch (Throwable $e) { /* ohne Furry-Hub-Datenbank */ }
            audit('Datenschutz', 'alle Geräte entfernt', 'info');
            return 'Alle Geräte entfernt.';
        case 'sessions_others':
            $sid = (string)($_SESSION['auth']['sid'] ?? '');
            site_db()->prepare('DELETE FROM user_sessions WHERE user_id = ? AND id <> ?')->execute([$uid, $sid]);
            audit('Datenschutz', 'andere Sitzungen abgemeldet', 'info');
            return 'Alle anderen Sitzungen sind abgemeldet.';
        case 'apps_all':
        case 'app_revoke':
            require_once APP_ROOT . '/inc/modules/oauth.php';
            $n = oa_revoke_grants($uid, $act === 'apps_all' ? 0 : max(1, (int)($in['app'] ?? 0)));
            audit('Datenschutz', 'App-Zugriff widerrufen (' . $n . ')', 'info');
            return $n ? 'Zugriff widerrufen.' : 'Nichts zu widerrufen.';
        case 'mcc_all':   // 🔌 Claude-Konnektoren: alle bzw. eine Verbindung trennen
        case 'mcc_revoke':
            require_once APP_ROOT . '/inc/modules/mcpconn.php';
            $tag = $act === 'mcc_all' ? '' : (string)($in['tag'] ?? '');
            if ($act === 'mcc_revoke' && !preg_match('/^[0-9a-f]{8}$/', $tag)) return 'Nichts zu widerrufen.';
            $n = mcc_revoke_user($uid, $tag);
            audit('Datenschutz', ($act === 'mcc_all' ? 'alle Claude-Zugriffe widerrufen' : 'Claude-Verbindung getrennt') . ' (' . $n . ')', 'security');
            return $n ? 'Claude-Zugriff widerrufen – die Verbindung endet sofort.' : 'Nichts zu widerrufen.';
        case 'dc_sync_on': case 'dc_sync_off': case 'dc_online_on': case 'dc_online_off':   // 9.9 Discord ↔ Nexus
        case 'dc_supporter_on': case 'dc_supporter_off': case 'dc_warn_on': case 'dc_warn_off':
            require_once __DIR__ . '/dcsync.php';
            return dcs_prefs_set($uid, explode('_', $act)[1], str_ends_with($act, '_on'));
        case 'newsletter_off':   // 9.3
            require_once __DIR__ . '/newsletter.php';
            news_unsubscribe_user($uid);
            audit('Datenschutz', 'Newsletter abgemeldet', 'info');
            return 'Vom Newsletter abgemeldet – deine Adresse ist gelöscht.';
        case 'rooms_delete':   // 9.5: eigene Nachrichten in allen Chaträumen (inkl. #allgemein) löschen
            $vid = me_rooms_vrc($uid);
            if ($vid === '') return 'Kein VRChat-Konto verbunden – keine Chatraum-Nachrichten.';
            require_once APP_ROOT . '/inc/modules/rooms.php';
            $n = rm_delete_vrc($vid);
            audit('Datenschutz', 'Chatraum-Nachrichten gelöscht (' . $n . ')', 'info');
            return $n ? $n . ' Nachricht(en) in Chaträumen gelöscht.' : 'Keine Nachrichten in Chaträumen.';
        case 'feedback_delete':   // 9.4: alle eigenen Meldungen, Stimmen und Screenshots löschen
            require_once __DIR__ . '/feedback.php';
            $n = fb_delete_user($uid);
            audit('Datenschutz', 'Rückmeldungen gelöscht (' . $n . ')', 'info');
            return $n ? 'Deine ' . $n . ' Meldung(en) samt Screenshots und deine Stimmen sind gelöscht.' : 'Deine Stimmen sind entfernt (keine eigenen Meldungen vorhanden).';
        case 'collab_close':   // 9.3: alle eigenen Kollab-Gesuche schließen
            require_once __DIR__ . '/collab.php';
            cb_db()->prepare("UPDATE collab_posts SET status = 'closed', updated = ? WHERE user_id = ? AND status IN ('open', 'review')")->execute([time(), $uid]);
            return 'Alle deine Kollab-Gesuche sind geschlossen.';
        case 'hooks_off':
            $p = me_get($uid); $d = $p['d']; $d['hooks'] = []; me_put($uid, $d);
            return 'Alle Webhooks entfernt.';
    }
    throw new RuntimeException('Unbekannte Aktion.');
}

/**
 * 🔞 Karte „Altersfreigabe (Verified 18+)“ in Mein Bereich (Reiter age/notes). Zwei Wege (Besitzerin 2026-12-13), HIG „eine Hauptaktion je Ansicht“:
 * „18+ über VRChat bestätigen“ (Formular action=age18, Gold = Hauptaktion) und „🪪 Per Ausweis prüfen (mit Video)“ (alter18.php, zweitrangig im Standard-Stil), dazu der Stand einer
 * Ausweis-Anfrage (offen / abgelehnt mit Grund). Ohne verbundenes VRChat-Konto: beide Wege kurz erklärt, Hauptaktion „VRChat verbinden“.
 * Ist der Ausweis-Weg geschlossen (Video ist Pflicht, Auswerte-Dienst fehlt), steht das statt des Knopfs da. $ag = nx_web_age_state().
 */
function me_age_card(int $uid, array $ag, string $tab): string {
    require_once APP_ROOT . '/inc/modules/idcheck.php';
    require_once APP_ROOT . '/inc/modules/age18acc.php';
    if ($acc = acc18_self_state($uid)) {   // 2026-12-18: Freigabe der Besitzerin am Konto (ohne Nexus) – hier wie normales Verified 18+, NSFW schaltet die Person selbst
        return '<form method="POST" class="me-card" id="age"><input type="hidden" name="tab" value="' . e($tab) . '"><input type="hidden" name="action" value="age18_nsfw"><input type="hidden" name="on" value="' . ($acc['nsfw'] ? '0' : '1') . '">'
            . '<h3>Altersfreigabe (Verified 18+)</h3><p><span class="ok">Verified 18+</span> – ' . (!empty($acc['owner']) ? 'Besitzerin, ohne Ablauf' : 'gültig bis ' . e(date('d.m.Y', $acc['until']))) . ' · NSFW ' . ($acc['nsfw'] ? 'an' : 'aus') . '</p>'
            . '<p class="muted">18+-Inhalte der Webseite siehst du nur, wenn NSFW an ist. Not-Aus schaltet alles ab.</p>'
            . '<div class="me-age-acts"><button class="btn' . ($acc['nsfw'] ? '' : ' btn-gold') . ' me-age-btn"' . (!$acc['nsfw'] && vo_active() ? ' disabled title="' . e(VO_MSG) . '"' : '') . '>' . ($acc['nsfw'] ? 'NSFW ausschalten' : 'NSFW einschalten') . '</button></div></form>';
    }
    $o = '<form method="POST" class="me-card" id="age"><input type="hidden" name="tab" value="' . e($tab) . '"><input type="hidden" name="action" value="age18"><h3>Altersfreigabe (Verified 18+)</h3>';
    if (empty($ag['linked'])) {
        return $o . '<p>Für „Verified 18+“ (18+-Bereich der Webseite, VRC Nexus, Discord-Bot) braucht die Webseite dein VRChat-Konto. Danach gibt es zwei Wege:</p>'
            . '<ul><li><b>Über VRChat</b> – VRChats eigene Altersverifizierung wird übernommen, ohne Ausweis (ein Klick hier).</li>'
            . '<li><b>Per Ausweis mit Video</b> – geschwärzte Ausweis-Vorderseite und ein kurzes Video; die Besitzerin oder ein RootAdmin prüft persönlich, danach wird alles gelöscht.</li></ul>'
            . '<div class="me-age-acts"><a class="btn btn-gold me-age-btn" href="nexus.php">VRChat verbinden</a></div></form>';
    }
    $open = null; $last = null; $closed = '';
    try { $open = idc_open_for($uid); $last = $open ? null : idc_last_for($uid); $closed = idc_closed_reason(); } catch (Throwable $e) { /* Ausweis-Weg ohne Stand anzeigen */ }
    $o .= '<p>';
    if (!empty($ag['banned'])) $o .= '<span class="bad">Dein Nexus-Konto ist gesperrt.</span>';
    // Besitzerin 2026-12-18: eine manuelle Freigabe erscheint NUR in der Zentrale als „Verified 18+ (* bis …)“ – hier wie normales Verified 18+
    elseif (!empty($ag['verified'])) $o .= '<span class="ok">Verified 18+</span> – gültig bis ' . e(date('d.m.Y', (int)$ag['until'])) . (!empty($ag['nsfw']) ? ' · NSFW an' : ' · NSFW aus (in der App oder Nexus Web einschalten)');
    else $o .= '<span class="muted">Noch nicht bestätigt' . ((string)($ag['status'] ?? '') !== '' ? ' (' . e($ag['status']) . ')' : '') . '.</span>';
    $o .= '</p><p class="muted">Die Webseite fragt dein verbundenes VRChat-Konto (<code data-no-i18n>' . e((string)(($ag['name'] ?? '') ?: ($ag['vrc_id'] ?? ''))) . '</code>) selbst ab und übernimmt nur VRChats eigene Altersverifizierung. Es wird kein Ausweis und kein Geburtsdatum gespeichert – nur „bestätigt“ und das Datum. Gültig ' . (int)(nx_age_valid() / 86400) . ' Tage, danach hier neu bestätigen.</p>';
    if (!empty($ag['banned'])) return $o . '</form>';
    $id = empty($ag['verified']);   // Ausweis-Weg nur, solange nicht bestätigt
    if ($id && $open) $o .= '<p class="me-age-st">Deine Ausweis-Anfrage vom ' . e(date('d.m.Y H:i', (int)$open['created'])) . ' ist <b>offen</b> – die Besitzerin oder ein RootAdmin prüft persönlich, spätestens am ' . e(date('d.m.Y', (int)$open['created'] + IDC_KEEP_DAYS * 86400)) . ' wird die Kopie gelöscht.</p>';
    elseif ($id && $last && $last['status'] === 'rejected') $o .= '<p class="me-age-st bad">Ausweis-Anfrage abgelehnt (' . e(date('d.m.Y', (int)$last['decided_at'])) . '): ' . e((string)$last['reason']) . ' – Kopie und Video sind gelöscht.</p>';
    $o .= '<div class="me-age-acts"><button class="btn btn-gold me-age-btn">18+ über VRChat bestätigen</button>';
    if ($id) $o .= $closed !== '' ? '<span class="btn me-age-btn" aria-disabled="true">Per Ausweis prüfen (mit Video)</span>'
        : '<a class="btn me-age-btn" href="alter18.php">' . ($open ? 'Ausweis-Anfrage ansehen' : 'Per Ausweis prüfen (mit Video)') . '</a>';
    $o .= '</div>';
    if ($id && $closed !== '') $o .= '<p class="muted">' . e($closed) . '</p>';
    elseif ($id && !$open) $o .= '<p class="muted">Klappt VRChat nicht? Per Ausweis: geschwärzte Vorderseite + kurzes Video (Pflicht), die Besitzerin oder ein RootAdmin prüft persönlich, danach wird alles gelöscht.</p>';
    return $o . '</form>';
}
