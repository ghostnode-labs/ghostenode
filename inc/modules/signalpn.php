<?php
declare(strict_types=1);
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * PN über Signal (Beschluss der Besitzerin 2026-12-13: „Gruppenchats über Matrix (GhostChat), PN über Signal“).
 * Eigene Umsetzung. Die Webseite spricht NIE mit Signal: gespeichert und angezeigt wird nur ein Link bzw. Benutzername, den die Person selbst einträgt.
 *   • Feld „Signal“ im Profil (freiwillig, standardmäßig leer) – gespeichert in den Profil-Einstellungen (user_prefs.data, JSON: signal, signal_vis), keine Schemaänderung
 *   • Sichtbarkeit: „niemand“ (Standard) oder „angemeldete Mitglieder“. Nie für Gäste. Ein Freundes-Konzept zwischen Webseiten-Konten gibt es nicht
 *     (nexus_contacts/comm_follows hängen an VRChat-IDs) – darum bewusst keine Stufe „Freunde“.
 *   • Nur Signal-Benutzername oder signal.me-Link. Telefonnummern werden abgelehnt (Datenschutz: eine Nummer verrät die Person dauerhaft).
 *   • Moderation: Recht „automod.review“ kann das Feld leeren (Audit-Log); gebannte oder inaktive Konten zeigen es nie.
 * Format des Benutzernamens (Quelle: Signal-Quelltext libsignal, rust/usernames/src/{constants,username}.rs, geprüft 2026-12-13, AGPL-3.0; nur gelesen, nichts kopiert):
 *   Spitzname 3–32 Zeichen [a-z0-9_], beginnt nicht mit einer Ziffer; Endung „.“ + 2–9 Ziffern (nicht 00; ab 3 Stellen ohne führende Null).
 *   signal.me-Link eines Benutzernamens: https://signal.me/#eu/<Base64URL> (verschlüsselt, undurchsichtig); ältere Nummern-Links (#p/…) werden abgelehnt.
 */
require_once __DIR__ . '/me.php';

const SG_VIS = ['none' => 'niemand', 'members' => 'angemeldete Mitglieder'];
const SG_NOTE = 'Signal ist ein US-Anbieter (CLOUD Act) – Nachrichten sind Ende-zu-Ende-verschlüsselt; die Nutzung ist freiwillig.';

/** Eingabe prüfen → ['kind' => 'username'|'link', 'value' => normalisiert, 'url' => signal.me-Adresse]; leer → null; sonst RuntimeException (deutsch) */
function sg_parse(string $in): ?array {
    $in = trim($in);
    if ($in === '') return null;
    if (mb_strlen($in) > 200) throw new RuntimeException('Signal: Eintrag zu lang.');
    // Telefonnummer? (nur Ziffern + übliche Trennzeichen, mind. 6 Ziffern, oder signal.me-Nummernlink)
    $digits = preg_match_all('/\d/', $in);
    if (preg_match('/^\+?[\d\s().\-\/]+$/', $in) && $digits >= 6 || preg_match('~^(https?://)?signal\.me/#p/~i', $in))
        throw new RuntimeException('Signal: Telefonnummern sind nicht erlaubt – eine Nummer verrät dich dauerhaft. Nimm stattdessen deinen Signal-Benutzernamen (Einstellungen → Profil → Benutzername) oder dessen Link.');
    if (preg_match('~^https://signal\.me/#eu/([A-Za-z0-9_-]{20,120})$~', $in, $m)) return ['kind' => 'link', 'value' => $in, 'url' => $in];
    $u = strtolower(ltrim($in, '@'));
    if (preg_match('/^([_a-z][_a-z0-9]{2,31})\.(\d{2,9})$/', $u, $m)) {
        $d = $m[2];
        if (preg_match('/^0+$/', $d) || (strlen($d) > 2 && $d[0] === '0')) throw new RuntimeException('Signal: Die Zahl hinter dem Punkt ist ungültig (nicht 00, ab drei Stellen ohne führende Null).');
        return ['kind' => 'username', 'value' => $u, 'url' => ''];   // Signal kennt keinen offenen Link für Benutzernamen (nur verschlüsselte #eu/-Links aus der App) – Name wird angezeigt
    }
    throw new RuntimeException('Signal: Erlaubt sind nur ein Signal-Benutzername wie name.42 (3–32 Zeichen a–z, 0–9, _ – beginnt nicht mit einer Ziffer – plus Punkt und 2–9 Ziffern) oder ein Link https://signal.me/#eu/…');
}
/** Aus dem Profil (Einstellungen-JSON) lesen: ['value','vis'] */
function sg_get(array $d): array {
    $v = (string)($d['signal'] ?? '');
    try { if (sg_parse($v) === null) $v = ''; } catch (Throwable $e) { $v = ''; }   // Altlasten/ungültiges nie anzeigen
    $vis = (string)($d['signal_vis'] ?? 'none');
    return ['value' => $v, 'vis' => isset(SG_VIS[$vis]) ? $vis : 'none'];
}
/** Speichern (aus me_profile_save): fehlendes Formularfeld lässt den Stand unverändert; leer = löschen */
function sg_apply(array &$d, array $in): void {
    if (!array_key_exists('signal', $in) && !array_key_exists('signal_vis', $in)) return;
    if (array_key_exists('signal', $in)) {
        $p = sg_parse((string)$in['signal']);
        if ($p) $d['signal'] = $p['value']; else unset($d['signal']);
    }
    if (array_key_exists('signal_vis', $in)) $d['signal_vis'] = isset(SG_VIS[(string)$in['signal_vis']]) ? (string)$in['signal_vis'] : 'none';
}
/** Konto darf nichts zeigen? (inaktiv oder gebannt) */
function sg_hidden_account(int $uid): bool {
    $u = user_load($uid);
    if (!$u || empty($u['active'])) return true;
    try { require_once __DIR__ . '/bans.php'; return ban_user_banned($uid); } catch (Throwable $e) { return false; }
}
/** Adresse, die $viewer (angemeldetes Konto oder null) beim Konto $uid sehen darf – sonst null. Gäste nie. */
function sg_visible(int $uid, ?array $viewer): ?array {
    if (!$viewer || empty($viewer['id'])) return null;
    $s = sg_get(me_get($uid)['d']);
    if ($s['value'] === '' || $s['vis'] !== 'members') return null;
    if (sg_hidden_account($uid)) return null;
    return sg_parse($s['value']);
}
/** 💬 GhostChat (Matrix) eingerichtet? (sitenav_service_urls: OIDC-Client der Rolle „ghostnode matrix install“) */
function sg_ghostchat_available(): bool { return function_exists('sitenav_service_urls') && (sitenav_service_urls()['chat'] ?? '') !== ''; }
/** Startseite von GhostChat (Direktnachricht startet man dort über die Suche nach dem Namen) */
function sg_ghostchat_url(int $uid): string { $u = function_exists('sitenav_service_urls') ? (string)(sitenav_service_urls()['chat'] ?? '') : ''; return preg_match('#^https://[^\s"<>]+$#', $u) ? $u : ''; }
/** HTML der Profilkarte (leer, wenn nichts zu zeigen ist) */
function sg_card(int $uid, ?array $viewer): string {
    $p = sg_visible($uid, $viewer);
    $gc = sg_ghostchat_available() && ($u = sg_ghostchat_url($uid)) !== '' && preg_match('#^https://#', $u) ? '<a class="btn btn-sm" href="' . e($u) . '" target="_blank" rel="noopener noreferrer">💬 In GhostChat schreiben</a>' : '';
    if (!$p && $gc === '') return '';
    $h = '<h2>Private Nachricht</h2>';
    if ($p && ($p['url'] ?? '') !== '') $h .= '<p style="margin:0 0 8px"><a class="btn btn-sm" href="' . e($p['url']) . '" target="_blank" rel="noopener noreferrer">✉️ PN über Signal</a> ' . $gc . '</p>'
        . '<p class="muted" style="margin:0">' . e(SG_NOTE) . '</p>';
    elseif ($p) $h .= '<p style="margin:0 0 8px">✉️ Signal: <code data-no-i18n>' . e($p['value']) . '</code> – in Signal unter „Neuer Chat → Benutzername suchen“ eingeben. ' . $gc . '</p>'
        . '<p class="muted" style="margin:0">' . e(SG_NOTE) . '</p>';
    else $h .= '<p style="margin:0">' . $gc . '</p>';
    return $h;
}
/** Moderation: Feld leeren (Recht automod.review, Audit) */
function sg_mod_clear(int $target, array $mod, string $reason = ''): string {
    if (!in_array('automod.review', (array)($mod['permissions'] ?? []), true)) throw new RuntimeException('Dafür fehlt das Recht „automod.review“.');
    $d = me_get($target)['d'];
    if (sg_get($d)['value'] === '' && empty($d['signal'])) throw new RuntimeException('Kein Signal-Eintrag vorhanden.');
    unset($d['signal']); $d['signal_vis'] = 'none';
    me_put($target, $d);
    audit('Signal-Feld geleert (Moderation)', 'Konto #' . $target . ($reason !== '' ? ' · Grund: ' . mb_substr($reason, 0, 200) : ''), 'warn', $mod);
    return 'Signal-Eintrag geleert.';
}
