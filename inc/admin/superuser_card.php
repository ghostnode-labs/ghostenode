<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * Admin → 🖥 Server: Karte „👑 RootAdmin“ – RootAdmin ernennen und entfernen (Besitzerin, 2026-12-05). Eigene Umsetzung für GhostNode.
 *
 * Besitzerin, 2026-12-05: RootAdmin brauchen keinen Server-Code (der ist nur für normale Admins) – Schutz hier: Passwort + 2FA jedes Mal.
 * RootAdmin (Liste /etc/ghostnode/superusers, nur root schreibt) dürfen Server-Aufträge geben. Bisher nur im Terminal
 * („ghostnode rootadmin …“); jetzt können bestehende RootAdmins das auch hier – die Webseite schreibt die Datei nie selbst, sie legt
 * nur einen geprüften Auftrag für den Root-Agent ab (superuser_add / superuser_del → „ghostnode rootadmin add NAME“ / „-d NAME“).
 *
 * Kette (alles muss stimmen, sonst nichts):
 *   admin.php: Recht system.manage (SV_SU_ADMIN_ACTIONS) → sv_su_post: kein „Ansicht als Rolle“, nur bestehende RootAdmins (sv_is_superuser;
 *   ernennen seit 2026-12-13 nur die Besitzerin, weil RootAdmin immer alle Rechte haben;
 *   reine system.manage-Admins nie – auch nicht bei leerer Liste; den ersten RootAdmin trägt immer root im Terminal ein) →
 *   sv_request → sv_su_check: nie aus der Admin-App, immer Passwort + 2FA
 *   (SV_ALWAYS_STEPUP, 5 Minuten), Ziel: Konto da, aktiv, nicht abgelaufen/gebannt, mit 2FA, mit Recht system.manage; entfernen: nur
 *   eingetragene, nie den letzten (auch nicht durch wartende Aufträge), die Besitzerin nur sie selbst; sich selbst nur mit Bestätigung →
 *   Agent: nur RootAdmins (SUPERUSER_ONLY – normale Admins auch mit Server-Code nie) + Name/letzter RootAdmin noch einmal → Root-Script: Name/letzter RootAdmin ein drittes Mal.
 * Protokoll: jeder Antrag (und jede Ablehnung) als Sicherheits-Eintrag + Ereignis-Log (Bereich 🛡️ Rechte & Rollen, Stufe Warnung →
 * Versand wie alle Ereignisse über „📣 Logs → Discord“) + Audit-Log (log_record). Nach jeder Änderung gleicht das Root-Script die
 * Admins in Panel/Mastodon/Pixelfed/Darkroom ab (ghostnode sso admin-sync, wie im Terminal).
 */
const SV_SU_ACTIONS = ['superuser_add', 'superuser_del'];
const SV_SU_OWNER_ADD = 'RootAdmin ernennt nur die Besitzerin (oder root im Terminal) – RootAdmin haben immer alle Rechte, auch „🔞 Darkroom“.';
/** Aktionen der Karte → Recht (admin.php $perm_for); RootAdmin, Step-up und Server-Code prüfen sv_su_post/sv_request/der Agent */
const SV_SU_ADMIN_ACTIONS = ['sv_su_add' => 'system.manage', 'sv_su_del' => 'system.manage'];
/** Benutzername wie auf der Webseite (auth.php), aber nie mit „.“ oder „-“ am Anfang (gleiche Regel im Agent und im Root-Script) */
const SV_SU_NAME_RX = '/^[\p{L}\p{N}_][\p{L}\p{N}_.\-]{2,31}$/u';

function sv_su_name_ok(string $n): bool { return (bool)preg_match(SV_SU_NAME_RX, $n); }
function sv_su_norm(string $n): string { return mb_strtolower(ltrim(trim($n), '@')); }
/** eingetragene RootAdmins (normalisiert, ohne Doppelte) */
function sv_su_list(): array { return array_values(array_unique(array_map('sv_su_norm', sv_superusers()))); }

/** Konto zum Namen (ohne Groß/Klein) oder null */
function sv_su_user(string $name): ?array {
    $st = site_db()->prepare('SELECT id FROM users WHERE username = ? COLLATE NOCASE');
    $st->execute([ltrim(trim($name), '@')]);
    $id = (int)$st->fetchColumn(); $st->closeCursor();
    if (!$id) {   // Umlaute: NOCASE kennt nur A–Z
        foreach (site_db()->query('SELECT id, username FROM users') as $r) if (sv_su_norm((string)$r['username']) === sv_su_norm($name)) { $id = (int)$r['id']; break; }
    }
    return $id ? user_load($id) : null;
}
/** Darf dieses Konto RootAdmin werden? '' = ja, sonst Grund (deutsch, ohne Geheimnisse) */
function sv_su_ineligible(?array $u): string {
    if (!$u) return 'Dieses Konto gibt es nicht.';
    if (empty($u['active'])) return 'Das Konto ist deaktiviert oder gesperrt.';
    if (function_exists('user_expired') && user_expired($u)) return 'Das Konto ist abgelaufen.';
    try {
        if (!function_exists('ban_user_banned')) require_once APP_ROOT . '/inc/modules/bans.php';
        if (ban_user_banned((int)$u['id'])) return 'Das Konto ist gebannt.';
    } catch (Throwable $e) { return 'Bann-Status nicht prüfbar – bitte später noch einmal.'; }
    if (!function_exists('user_has_2fa')) require_once APP_ROOT . '/inc/core/webauthn.php';
    if (!user_has_2fa($u)) return 'Das Konto hat keine Zwei-Faktor-Anmeldung (2FA-App oder Passkey) – erst unter „Mein Konto“ einrichten lassen.';
    if (!in_array('system.manage', (array)($u['permissions'] ?? []), true)) return 'Das Konto hat nicht das Recht „System“ (system.manage) – erst eine passende Rolle geben.';
    return '';
}
/** Namen mit wartendem Auftrag „entfernen“ (noch nicht vom Agent abgeholt) */
function sv_su_pending_dels(): array {
    return array_values(array_unique(array_map(fn($p) => sv_su_norm((string)($p['arg'] ?? '')), array_filter(sv_pending(), fn($p) => ($p['action'] ?? '') === 'superuser_del'))));
}

/**
 * Zusatzprüfung für superuser_add/superuser_del in sv_request (gilt für JEDEN Weg dorthin, auch „sv_do“). Wirft mit deutscher Meldung.
 * $as !== null = Admin-App (adminapi.php) → nie.
 */
function sv_su_check(string $action, string $arg, ?array $me, ?array $as): void {
    if ($as !== null) throw new InvalidArgumentException('RootAdmin ernennen oder entfernen geht nur in der Zentrale (mit Passwort + 2FA) – nie über die Admin-App.');
    if (!$me || !empty($me['preview']) || !sv_is_superuser($me)) throw new InvalidArgumentException('Nur RootAdmins dürfen RootAdmin ernennen oder entfernen.');
    // Besitzerin, 2026-12-13: RootAdmin haben immer ALLE Rechte (auch 🔞 Darkroom, das nur sie vergibt) → ernennen = alle Rechte vergeben = nur sie
    // (oder root im Terminal). Entfernen nimmt nur Rechte und bleibt bei allen RootAdmins.
    if ($action === 'superuser_add' && !roles_is_owner($me)) throw new InvalidArgumentException(SV_SU_OWNER_ADD);
    if (!sv_stepup_ok($me, 'rootadmin')) throw new InvalidArgumentException('Bitte zuerst mit Passwort und 2FA bestätigen (Code, Passkey oder Sicherheitsschlüssel – GhostVPN ersetzt die 2FA hier nicht; gilt 5 Minuten) – nötig für RootAdmin ernennen oder entfernen. Ohne 2FA nur als root im Terminal: ghostnode rootadmin …');
    if (!sv_su_name_ok($arg)) throw new InvalidArgumentException('Ungültiger Benutzername (3–32 Zeichen: Buchstaben, Ziffern, _ . -; nicht mit . oder - am Anfang).');
    $list = sv_su_list(); $n = sv_su_norm($arg);
    if ($action === 'superuser_add') {
        if (in_array($n, $list, true)) throw new InvalidArgumentException('„' . $arg . '“ ist schon RootAdmin.');
        $why = sv_su_ineligible(sv_su_user($arg));
        if ($why !== '') throw new InvalidArgumentException('„' . $arg . '“ kann nicht RootAdmin werden: ' . $why);
        return;
    }
    if (!in_array($n, $list, true)) throw new InvalidArgumentException('„' . $arg . '“ ist kein RootAdmin.');
    $owner = auth_account();
    if ($owner && sv_su_norm((string)$owner['username']) === $n && (int)$owner['id'] !== (int)$me['id'])
        throw new InvalidArgumentException('Die Besitzerin bleibt RootAdmin – entfernen kann sie nur sich selbst (oder root im Terminal).');
    $left = array_diff($list, sv_su_pending_dels(), [$n]);
    if (!$left) throw new InvalidArgumentException('Der letzte RootAdmin kann nicht entfernt werden – sonst dürfte niemand mehr Server-Aufträge geben. Erst einen anderen ernennen (im Terminal notfalls: ghostnode rootadmin -d @name --force).');
}

/** Protokoll: Sicherheits-Eintrag + Ereignis-Log (🛡️ Rechte & Rollen) + Audit-Log */
function sv_su_log(string $action, array $me, string $target, string $detail, string $result = 'ok'): void {
    require_once APP_ROOT . '/inc/core/logs.php';
    log_record('rechte', $action, ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => $target, 'detail' => $detail, 'level' => 'warn', 'result' => $result]);
}

/** POST sv_su_add (Feld name) / sv_su_del (Feld name, bei sich selbst zusätzlich confirm_self = eigener Benutzername) */
function sv_su_post(string $act, array $in): string {
    if (!isset(SV_SU_ADMIN_ACTIONS[$act])) throw new InvalidArgumentException('Unbekannte Aktion.');
    $me = current_user();
    if (!$me || !empty($me['preview'])) throw new InvalidArgumentException('Nicht während „Ansicht als Rolle“.');
    // reine system.manage-Admins: gleiche Antwort wie bei Server-Aufträgen, keine Auskunft über Konten
    if (!sv_is_superuser($me)) throw new InvalidArgumentException('Nur RootAdmins dürfen RootAdmin ernennen oder entfernen – du kannst hier nur schauen.');
    $name = ltrim(trim((string)($in['name'] ?? '')), '@');
    $add = $act === 'sv_su_add';
    if ($add && !roles_is_owner($me)) {   // vor jeder Konto-Prüfung: keine Auskunft über Konten
        sv_su_log('RootAdmin: ernennen abgelehnt', $me, mb_substr($name, 0, 40), 'nicht die Besitzerin', 'abgelehnt');
        throw new InvalidArgumentException(SV_SU_OWNER_ADD);
    }
    $label = $add ? 'RootAdmin: ernennen' : 'RootAdmin: entfernen';
    try {
        if ($add) {
            $u = sv_su_name_ok($name) ? sv_su_user($name) : null;
            if ($u) $name = (string)$u['username'];   // so steht der Name in der Liste wie im Konto
        } else {
            $name = sv_su_norm($name);   // wie in der Liste (der Agent vergleicht ohne Groß/Klein)
            $self = $name === sv_su_norm((string)$me['username']);
            if ($self && sv_su_norm((string)($in['confirm_self'] ?? '')) !== sv_su_norm((string)$me['username']))
                throw new InvalidArgumentException('Du entfernst dich selbst – zum Bestätigen deinen Benutzernamen eintippen.');
        }
        $msg = sv_request($add ? 'superuser_add' : 'superuser_del', $name, (string)($in['otp'] ?? ''));
    } catch (InvalidArgumentException $e) {
        sv_su_log($label . ' abgelehnt', $me, mb_substr($name, 0, 40), mb_substr($e->getMessage(), 0, 200), 'abgelehnt');
        throw $e;
    }
    if (str_starts_with($msg, 'Auftrag wartet schon')) return $msg;   // nichts Neues – nicht doppelt protokollieren
    sv_su_log($label . ' beantragt', $me, $name, 'über die Zentrale (Passwort + 2FA) – der Server führt den Auftrag aus und gleicht danach die Admins in Panel, Mastodon und Pixelfed ab');
    return $msg;
}

/** Karte „👑 RootAdmin“ */
function sv_su_card(): string {
    $me = current_user() ?: [];
    $list = sv_su_list(); $su = sv_is_superuser($me ?: null); $ok = sv_stepup_ok($me ?: null, 'rootadmin');   // 🛡 Besitzerin 2026-12-19: immer Passwort + echte 2FA (GhostVPN zählt hier nicht; Terminal frei)
    $pend = array_values(array_filter(sv_pending(), fn($p) => in_array((string)($p['action'] ?? ''), SV_SU_ACTIONS, true)));
    $h = '<div class="panel sz-m sv-su" id="sv-su"><div class="panel-title"><span>// 👑 RootAdmin</span><span class="muted small">' . count($list) . ' eingetragen</span></div>'
        . '<p class="muted small">RootAdmin dürfen Server-Aufträge geben und werden über „Mit GhostID anmelden“ auch Admin im Gameserver-Panel, in Mastodon, Pixelfed und im Darkroom. Sie haben auf der Webseite immer <b>alle Rechte</b> – auch ohne Rolle und auch „🔞 Darkroom“ (hinein nur mit eigenem Verified 18+ und 2FA; weitergeben können sie es nicht). Entfernen nimmt die Rechte sofort.</p>';
    if (!$list) return $h . '<p class="sv-warn small">▲ Noch kein RootAdmin. Den ersten trägt immer root im Terminal ein: <code>ghostnode rootadmin @' . e((string)($me['username'] ?? 'name')) . '</code></p></div>';
    $owner = auth_account(); $ownerN = $owner ? sv_su_norm((string)$owner['username']) : '';
    $pdel = sv_su_pending_dels();
    $can = $su && $ok;   // RootAdmin brauchen keinen Server-Code
    $h .= '<table class="sv-t"><tbody>';
    foreach ($list as $n) {
        $u = sv_su_user($n); $why = sv_su_ineligible($u);
        $self = $n === sv_su_norm((string)($me['username'] ?? ''));
        $tags = ($self ? ' <span class="sv-su-tag">du</span>' : '') . ($n === $ownerN ? ' <span class="sv-su-tag">Besitzerin</span>' : '') . (in_array($n, $pdel, true) ? ' <span class="sv-warn small">⏳ wird entfernt</span>' : '');
        $act = '';
        if ($can && !in_array($n, $pdel, true)) {
            if (!array_diff($list, $pdel, [$n])) $act = '<span class="muted small">letzter – nur im Terminal</span>';
            elseif ($n === $ownerN && !$self) $act = '<span class="muted small">nur sie selbst</span>';
            else $act = '<form method="POST" class="sv-su-row" onsubmit="return confirm(' . e(json_encode('„' . $n . '“ als RootAdmin entfernen? Danach kann ' . ($self ? 'du' : 'diese Person') . ' keine Server-Aufträge mehr geben.', JSON_UNESCAPED_UNICODE)) . ')">'
                . '<input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_su_del"><input type="hidden" name="name" value="' . e($n) . '">'
                . ($self ? '<input name="confirm_self" required autocomplete="off" placeholder="eigenen Namen eintippen" aria-label="Zum Bestätigen deinen Benutzernamen eintippen" style="width:11em"> ' : '')
                . '<button class="btn btn-sm btn-danger">Entfernen</button></form>';
        }
        $h .= '<tr><td><b>' . e($u ? (string)$u['username'] : $n) . '</b>' . $tags . ($why !== '' ? '<br><span class="sv-warn small">⚠ ' . e($why) . '</span>' : '') . '</td><td style="text-align:right">' . $act . '</td></tr>';
    }
    $h .= '</tbody></table>';
    if ($pend) $h .= '<p class="sv-warn small">⏳ Wartet: ' . e(implode(', ', array_map(fn($p) => ($p['action'] === 'superuser_add' ? 'ernennen ' : 'entfernen ') . (string)($p['arg'] ?? ''), $pend))) . ' – der Server holt den Auftrag innerhalb einer Minute ab.</p>';
    if (!$su) return $h . '<p class="muted small">👁 Ernennen und entfernen können nur RootAdmins – auch mit Server-Code nicht (hier oder als root: <code>ghostnode rootadmin @name</code> / <code>-d @name</code>).</p></div>';
    if (!$ok) return $h . '<p class="muted small">Ernennen und entfernen braucht jedes Mal dein Passwort + echte 2FA (Code, Passkey oder Sicherheitsschlüssel – GhostVPN ersetzt sie hier nicht; gilt 5 Minuten). Ohne 2FA nur als root im Terminal: <code>ghostnode rootadmin …</code></p>'
        . '<form method="POST" class="sv-k" style="flex-wrap:wrap;justify-content:flex-start;gap:8px"><input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_reauth"><input type="hidden" name="scope" value="rootadmin">'
        . sv_stepup_fields($me, 'rootadmin') . ' <button class="btn btn-sm">Bestätigen</button><span class="wa-status" data-wa-status role="status" aria-live="polite" hidden></span></form></div>';
    if (!roles_is_owner($me)) return $h . '<p class="muted small">👑 Ernennen kann nur die Besitzerin (oder root: <code>ghostnode rootadmin @name</code>) – RootAdmin haben immer alle Rechte.</p></div>';
    $h .= '<form method="POST" class="sv-su-add"><input type="hidden" name="tab" value="server"><input type="hidden" name="action" value="sv_su_add">'
        . '<label class="field" for="sv-su-name">RootAdmin ernennen (Konto mit 2FA und dem Recht „System“)</label>'
        . '<div class="sv-su-row"><input id="sv-su-name" name="name" required minlength="3" maxlength="33" autocomplete="off" spellcheck="false" pattern="@?[\p{L}\p{N}_][\p{L}\p{N}_.\-]{2,31}" placeholder="Benutzername" style="flex:1;min-width:10em"> '
        . '<button class="btn btn-sm btn-gold">Ernennen</button></div></form>'
        . '<p class="muted small">Der Server prüft noch einmal, trägt die Person ein und gleicht danach die Admins in Panel, Mastodon und Pixelfed ab. Jede Änderung steht im Ereignis- und Audit-Log.</p>';
    return $h . '</div>';
}
