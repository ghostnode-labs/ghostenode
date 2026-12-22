<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Ghost18 E4 – Spielzeug im Browser (eigene Umsetzung). Treiber: assets/js/g18-toys-core.js, Ansicht: assets/js/g18-toys.js.
 *
 * Weg: nur die lokale Intiface-Brücke auf dem eigenen Rechner (ws://127.0.0.1:<port> bzw. ws://localhost:<port>) – kein Web Bluetooth.
 * Die Webseite sieht nie, welche Geräte verbunden sind oder was sie tun; sie liefert nur:
 *   - die Seiten (hinter dem EINEN Tor g18_gate + Einwilligung je Funktion), mit einer CSP, die NUR auf diesen Seiten genau die
 *     gewählte Loopback-Adresse für WebSocket erlaubt (g18t_csp) – überall sonst bleibt connect-src 'self';
 *   - den Herzschlag (g18api.php act=toys_beat, ≤ 5 s): Tor offen? Not-Aus? (der Not-Aus stoppt Spielzeug für ALLE, auch die Besitzerin)
 *     Höchststärke der Zentrale, Einwilligungen – bleibt er aus oder sagt „nein“, stoppt der Treiber alles (Totmann);
 *   - Einstellungen je Konto in user_kv (Schlüssel G18T_PREF): Brücke (Host, Port), Höchststärke (0–100), automatisch verbinden.
 *     Kein Inhalt – eigene Muster liegen verschlüsselt im Tresor (Bereich „toys“, ghost18vault.php), nie lesbar für den Server.
 */
require_once __DIR__ . '/ghost18.php';

const G18T_SECTIONS = ['toys', 'spiel', 'labor', 'editor', 'extras', 'kreativ'];
const G18T_PREF = 'g18_toys';
const G18T_HOSTS = ['127.0.0.1', 'localhost'];
const G18T_DEF = ['host' => '127.0.0.1', 'port' => 12345, 'max' => 100, 'auto' => false];
const G18T_BEAT_MS = 2000;     // Takt der Seite; der Treiber stoppt nach 5 s ohne gültige Antwort

function g18t_is(string $s): bool { return in_array($s, G18T_SECTIONS, true); }

/** Einstellungen des Kontos (immer vollständig, geprüft) */
function g18t_cfg(int $uid): array {
    $c = G18T_DEF;
    try {
        $j = json_decode(user_pref($uid, G18T_PREF, ''), true);
        if (is_array($j)) {
            if (in_array($j['host'] ?? '', G18T_HOSTS, true)) $c['host'] = $j['host'];
            if (isset($j['port']) && (int)$j['port'] >= 1024 && (int)$j['port'] <= 65535) $c['port'] = (int)$j['port'];
            if (isset($j['max'])) $c['max'] = max(0, min(100, (int)$j['max']));
            $c['auto'] = !empty($j['auto']);
        }
    } catch (Throwable $e) { $c['max'] = 0; }   // nicht lesbar → sicher: 0 %
    return $c;
}

/** Einstellungen ändern (nur mit offenem Tor, nur für sich selbst). Nur mitgeschickte Felder ändern sich. Wirft G18Error. */
function g18t_cfg_set(?array $me, array $in): array {
    if (($r = g18_gate($me)) !== '') throw new G18Error(g18_reason_text($r));
    $uid = (int)$me['id']; $c = g18t_cfg($uid); $old = $c;
    if (array_key_exists('host', $in)) {
        if (!in_array((string)$in['host'], G18T_HOSTS, true)) throw new G18Error('Nur 127.0.0.1 oder localhost sind erlaubt.');
        $c['host'] = (string)$in['host'];
    }
    if (array_key_exists('port', $in)) {
        $p = trim((string)$in['port']);
        if (!preg_match('/^\d{4,5}$/', $p) || (int)$p < 1024 || (int)$p > 65535) throw new G18Error('Ungültiger Port (1024–65535).');
        $c['port'] = (int)$p;
    }
    if (array_key_exists('max', $in)) {
        $m = trim((string)$in['max']);
        if (!preg_match('/^\d{1,3}$/', $m) || (int)$m > 100) throw new G18Error('Höchststärke 0 bis 100 %.');
        $c['max'] = (int)$m;
    }
    if (array_key_exists('conn', $in)) $c['auto'] = !empty($in['auto']);   // Formular der Verbindung schickt „conn“ mit (Haken fehlt = aus)
    user_pref_set($uid, G18T_PREF, (string)json_encode($c));
    if ($c['max'] !== $old['max']) g18_log('Spielzeug-Höchststärke', $me, $old['max'] . ' % → ' . $c['max'] . ' %');
    return $c;
}

/** CSP der Spielzeug-Seiten: wie G18_CSP, nur connect-src zusätzlich genau die gewählte Loopback-Adresse */
function g18t_csp(array $cfg): string {
    $host = in_array($cfg['host'] ?? '', G18T_HOSTS, true) ? $cfg['host'] : G18T_DEF['host'];
    $port = (int)($cfg['port'] ?? 0); if ($port < 1024 || $port > 65535) $port = G18T_DEF['port'];
    return str_replace("connect-src 'self';", "connect-src 'self' ws://" . $host . ':' . $port . ';', G18_CSP);
}

/** Einwilligungen der Spielzeug-Funktionen (+ Fernsteuerung für E5): Bereich => 0|1 */
function g18t_consents(int $uid): array {
    $o = [];
    foreach (array_merge(G18T_SECTIONS, ['remote']) as $s) $o[$s] = g18_consent_has($uid, $s) ? 1 : 0;
    return $o;
}

/** Not-Aus für Spielzeug: gilt für alle, auch die Besitzerin (sie bleibt nur zum Aufheben drin). Fehler → an. */
function g18t_panic(): bool { try { return nx_panic_on(); } catch (Throwable $e) { return true; } }

/** Herzschlag: [HTTP-Code, Antwort]. ok nur bei offenem Tor, ohne Not-Aus und mit Einwilligung des Bereichs. */
function g18t_beat(?array $me, string $s): array {
    if (!g18t_is($s) && $s !== 'remote') return [400, ['ok' => false, 'why' => 'unbekannt']];   // E5: auch die Seite Fernsteuerung
    $why = g18_feature_reason($me, $s);
    if ($why === '' && g18t_panic()) $why = 'panik';
    if ($why !== '') return [403, ['ok' => false, 'why' => $why]];
    $uid = (int)$me['id']; $c = g18t_cfg($uid);
    return [200, ['ok' => true, 'max' => $c['max'], 'consent' => g18t_consents($uid), 'every' => G18T_BEAT_MS] + ($s === 'remote' ? g18r_beat_extra($uid) : [])];
}

// ---------------------------------------------------------------- HTML (nur nach bestandenem Tor)

/** Steuerleiste – auf JEDER Spielzeug-Seite, auch auf der Einwilligungs-Karte: ALLES STOPPEN geht immer */
function g18t_bar_html(string $s, array $cfg, array $st, bool $full, bool $panic): string {
    $h = '<section class="panel sz-xl g18t-bar" aria-label="Spielzeug-Steuerung"><div class="g18-row g18t-barrow">'
        . '<button type="button" class="btn g18t-stop" data-g18t="stop" aria-keyshortcuts="Escape">' . gn_ui('stopp') . ' ALLES STOPPEN</button>'
        . '<span class="g18-chip" data-g18t="state" role="status" aria-live="polite">Nicht verbunden</span>';
    if ($full && !$panic) {
        $h .= '<button type="button" class="btn btn-sm" data-g18t="connect">Verbinden</button>'
            . '<button type="button" class="btn btn-sm" data-g18t="scan" hidden>Geräte suchen</button>'
            . '<label class="g18-check g18t-test"><input type="checkbox" data-g18t="test"> <span>Test-Modus (ohne Gerät)</span></label>'
            . '<label class="g18t-range"><span>Höchststärke</span> <input type="range" min="0" max="' . (int)$cfg['max'] . '" step="5" value="' . (int)$cfg['max'] . '" data-g18t="max" aria-describedby="g18tMaxOut">'
            . ' <output id="g18tMaxOut" data-g18t="maxout">' . (int)$cfg['max'] . ' %</output></label>';
    }
    $h .= '</div>';
    if ($panic) $h .= '<p class="g18-msg g18-warn" role="alert">' . gn_ui('warnung') . ' Not-Aus aktiv – Spielzeug ist gesperrt, bis er aufgehoben ist.</p>';
    $h .= '<p class="g18-small g18t-msg" data-g18t="msg" role="alert"></p><div class="g18t-meters" data-g18t="meters" hidden></div></section>';
    // Hinweis + Hilfe darunter (nicht mitlaufend – die Leiste bleibt beim Blättern klein)
    return $h . '<section class="panel sz-xl g18t-info" aria-label="Hinweise zur Steuerung"><p class="g18-small">' . g18_text_html('toys_stop_hint', $st) . '</p>' . g18t_help_html($cfg) . '</section>';
}

/** Hilfe, wenn der Browser die Verbindung zur lokalen Brücke blockiert (neutral, kein 18+-Inhalt) */
function g18t_help_html(array $cfg): string {
    return '<details class="g18-details" data-g18t="help"><summary>Verbindung klappt nicht?</summary><ul class="g18t-help">'
        . '<li>Intiface Central auf diesem Rechner öffnen und „Start Server“ drücken. Adresse hier: <code data-no-i18n>ws://' . e($cfg['host']) . ':' . (int)$cfg['port'] . '</code> – Port in Intiface und hier gleich einstellen.</li>'
        . '<li>Chrome / Edge: neuere Versionen fragen, ob die Seite auf Geräte im lokalen Netzwerk zugreifen darf – „Zulassen“ wählen. Abgelehnt? Schloss-Symbol neben der Adresse → Website-Einstellungen → lokalen Netzwerkzugriff erlauben, dann neu laden.</li>'
        . '<li>Firefox: Verbindungen zu 127.0.0.1 sind erlaubt. Klappt „localhost“ nicht, in den Einstellungen 127.0.0.1 wählen.</li>'
        . '<li>Safari (macOS/iOS): blockiert unverschlüsselte Verbindungen aus einer https-Seite oft – dann Chrome oder Firefox nutzen oder die App VRC Nexus.</li>'
        . '<li>Werbe- oder Skriptblocker können Verbindungen zu localhost sperren – für diese Seite ausnehmen.</li>'
        . '<li>Nichts wird hochgeladen: der Browser spricht direkt mit Intiface auf deinem Rechner, die Webseite sieht keine Geräte.</li></ul></details>';
}

/** Inhalt einer Spielzeug-Seite (Einwilligung vorhanden) */
function g18t_section_html(string $s, array $st, array $me, bool $panic): string {
    $uid = (int)$me['id']; $cfg = g18t_cfg($uid); $cons = g18t_consents($uid);
    [, $ic, $name] = G18_SECTIONS[$s];
    $h = g18t_bar_html($s, $cfg, $st, true, $panic);
    $h .= '<section class="panel sz-xl g18-hero" aria-labelledby="g18th"><h2 id="g18th"><span aria-hidden="true">' . gn_sym((string)$ic) . '</span> ' . e($name) . '</h2>'
        . '<div class="g18-intro">' . g18_text_html('toys_hint_' . $s, $st) . '</div>'
        . ($s !== 'toys' && !$cons['toys'] ? '<p class="g18-small">Für echte Geräte zusätzlich die Einwilligung <a href="g18.php?s=toys">Spielzeug</a> geben – der Test-Modus geht ohne.</p>' : '')
        . '</section>';
    $h .= match ($s) {
        'toys' => g18t_toys_cards($cfg),
        'spiel' => g18t_spiel_cards(),
        'labor' => g18t_labor_cards(),
        'editor' => g18t_editor_cards(),
        'extras' => g18t_extras_cards(),
        'kreativ' => g18t_kreativ_cards(),
        default => '',
    };
    // eigene Muster: verschlüsselt im Tresor (Bereich „toys“ gehört zur Einwilligung „Labor“)
    $h .= $cons['labor'] ? g18v_card_html('toys', $st)
        : '<section class="panel sz-xl" aria-label="Eigene Muster"><p class="g18-small">Eigene Muster werden verschlüsselt im Tresor gespeichert – dafür die Einwilligung <a href="g18.php?s=labor">Labor</a> geben.</p></section>';
    // Daten für die Ansicht (keine Inhalte): Bereich, Brücke, Höchststärke, Einwilligungen, Not-Aus
    $h .= '<div hidden id="g18Toys" data-s="' . e($s) . '" data-host="' . e($cfg['host']) . '" data-port="' . (int)$cfg['port'] . '" data-max="' . (int)$cfg['max'] . '"'
        . ' data-auto="' . ($cfg['auto'] ? '1' : '0') . '" data-panic="' . ($panic ? '1' : '0') . '" data-every="' . G18T_BEAT_MS . '"'
        . ' data-consent="' . e((string)json_encode($cons)) . '"></div>';
    $h .= '<section class="panel sz-xl" aria-label="Einwilligung"><form method="post" action="g18.php" class="g18-form g18-row"><input type="hidden" name="act" value="g18_revoke"><input type="hidden" name="s" value="' . e($s) . '">'
        . '<button type="submit" class="btn btn-sm">Einwilligung widerrufen</button>'
        . ($s === 'labor' ? '<span class="g18-small">Widerrufen löscht auch die Tresor-Daten dieser Funktion.</span>' : '') . '</form></section>';
    return $h;
}

/** Steuerleiste auf der Einwilligungs-Karte (ohne Einwilligung): nur Stopp + Zustand */
function g18t_consent_bar_html(string $s, array $me, array $st): string {
    $cfg = g18t_cfg((int)$me['id']);
    return g18t_bar_html($s, $cfg, $st, false, g18t_panic())
        . '<div hidden id="g18Toys" data-s="' . e($s) . '" data-host="' . e($cfg['host']) . '" data-port="' . (int)$cfg['port'] . '" data-max="0" data-auto="0" data-panic="1" data-every="' . G18T_BEAT_MS . '" data-consent="{}" data-stoponly="1"></div>';
}

function g18t_range(string $key, string $label, int $min, int $max, int $step, int $val, string $unit): string {
    return '<label class="g18t-range"><span>' . e($label) . '</span> <input type="range" min="' . $min . '" max="' . $max . '" step="' . $step . '" value="' . $val . '" data-g18t="' . e($key) . '">'
        . ' <output data-g18t="' . e($key) . 'out">' . $val . ' ' . e($unit) . '</output></label>';
}

function g18t_toys_cards(array $cfg): string {
    $hosts = '';
    foreach (G18T_HOSTS as $hh) $hosts .= '<option value="' . e($hh) . '"' . ($cfg['host'] === $hh ? ' selected' : '') . '>' . e($hh) . '</option>';
    return '<section class="panel sz-xl" aria-labelledby="g18tdv"><h3 id="g18tdv">🎮 <span>Geräte</span></h3>'
        . '<div class="g18t-devs" data-g18t="devices"><p class="g18-small">Noch keine Geräte – erst verbinden, dann suchen.</p></div></section>'
        . '<section class="panel sz-m" aria-labelledby="g18tcn"><h3 id="g18tcn">🔌 <span>Verbindung</span></h3>'
        . '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18_toys_cfg"><input type="hidden" name="s" value="toys"><input type="hidden" name="conn" value="1">'
        . '<div class="g18-row"><label>Adresse <select name="host">' . $hosts . '</select></label>'
        . '<label>Port <input type="text" name="port" inputmode="numeric" pattern="\d{4,5}" maxlength="5" value="' . (int)$cfg['port'] . '" required></label></div>'
        . '<label class="g18-check"><input type="checkbox" name="auto" value="1"' . ($cfg['auto'] ? ' checked' : '') . '> <span>Auf Spielzeug-Seiten automatisch verbinden</span></label>'
        . '<p class="g18-row"><button type="submit" class="btn btn-sm">Speichern</button></p>'
        . '<p class="g18-small">Nur die eigene Maschine (127.0.0.1 / localhost) ist erlaubt. Standard bei Intiface: 12345.</p></form></section>'
        . '<section class="panel sz-m" aria-labelledby="g18tzm"><h3 id="g18tzm">🧭 <span>Höchststärke</span></h3>'
        . '<p><span>Grenze aus der 18+-Zentrale:</span> <strong>' . (int)$cfg['max'] . ' %</strong></p>'
        . '<p class="g18-small">Gilt für alle Geräte, Muster und Quellen. Der Regler oben kann sie für diese Seite nur weiter senken.</p>'
        . '<p class="g18-row"><a class="btn btn-sm" href="g18.php?s=zentrale#g18tz">In der Zentrale ändern</a></p></section>';
}

function g18t_play_row(string $prefix): string {
    return '<div class="g18-row"><button type="button" class="btn btn-sm" data-g18t="' . $prefix . 'play">▶ Abspielen</button>'
        . '<button type="button" class="btn btn-sm" data-g18t="' . $prefix . 'stop">■ Anhalten</button>'
        . '<button type="button" class="btn btn-sm" data-g18t="' . $prefix . 'save">In den Tresor</button></div>';
}

function g18t_spiel_cards(): string {
    return '<section class="panel sz-m" aria-labelledby="g18tsp"><h3 id="g18tsp">🎵 <span>Muster</span></h3>'
        . '<div class="g18-row g18t-pats" data-g18t="patterns" role="group" aria-label="Muster"></div>'
        . '<p class="g18-small" data-g18t="now" aria-live="polite">Nichts läuft.</p></section>'
        . '<section class="panel sz-m" aria-labelledby="g18tsc"><h3 id="g18tsc">🎚 <span>Einstellungen</span></h3>'
        . g18t_range('tempo', 'Tempo', 25, 400, 25, 100, '%') . g18t_range('strength', 'Stärke', 0, 100, 5, 60, '%')
        . g18t_range('secs', 'Dauer (0 = endlos)', 0, 600, 10, 0, 's') . '</section>'
        . '<section class="panel sz-xl" aria-labelledby="g18tgm"><h3 id="g18tgm">🎲 <span>Spiele</span></h3>'
        . '<div class="g18-row"><button type="button" class="btn btn-sm" data-g18t="dice">Würfel</button>'
        . '<button type="button" class="btn btn-sm" data-g18t="roulette">Roulette</button>'
        . '<button type="button" class="btn btn-sm" data-g18t="edge">Edging-Spiel</button>'
        . '<button type="button" class="btn btn-sm" data-g18t="hold" hidden>Halt!</button></div>'
        . '<p class="g18-small">Würfel: zufällige Stärke und Dauer · Roulette: ein zufälliges Gerät · Edging: die Stärke steigt – rechtzeitig „Halt!“ gibt Punkte, über die verdeckte Grenze kostet die Runde.</p>'
        . '<p data-g18t="game" aria-live="polite"></p></section>';
}

function g18t_labor_cards(): string {
    return '<section class="panel sz-m" aria-labelledby="g18ttl"><h3 id="g18ttl">📈 <span>Zeitleiste</span></h3>'
        . '<div class="g18-form"><div class="g18-row"><label>Name <input type="text" data-g18t="tlname" maxlength="40" value="Zeitleiste"></label>'
        . '<label class="g18-check"><input type="checkbox" data-g18t="tlloop" checked> <span>In Schleife</span></label></div>'
        . '<table class="g18-table g18t-pts"><thead><tr><th>Zeit (s)</th><th>Stärke (%)</th><th>Übergang</th><th><span class="g18-sr">Entfernen</span></th></tr></thead><tbody data-g18t="tlrows"></tbody></table>'
        . '<div class="g18-row"><button type="button" class="btn btn-sm" data-g18t="tladd">+ Punkt</button></div>'
        . '<label>Muster-Code <textarea data-g18t="tlcode" rows="2" maxlength="2000" spellcheck="false" data-no-i18n></textarea></label>'
        . g18t_play_row('tl') . '<p class="g18-small" data-g18t="tlmsg" aria-live="polite"></p></div></section>'
        . '<section class="panel sz-m" aria-labelledby="g18tmx"><h3 id="g18tmx">🧬 <span>Muster-Mixer</span></h3>'
        . '<div class="g18-form"><label>Name <input type="text" data-g18t="mxname" maxlength="40" value="Mix"></label>'
        . '<div class="g18-row"><label>Muster A <select data-g18t="mxa" data-g18t-pats></select></label><label>Muster B <select data-g18t="mxb" data-g18t-pats></select></label></div>'
        . '<div class="g18-row"><label>Art <select data-g18t="mxmode"><option value="mul">malnehmen</option><option value="max">Maximum</option><option value="avg">Mittelwert</option><option value="alt">abwechseln</option></select></label>'
        . '<label>Wechsel (s) <input type="number" data-g18t="mxalt" min="1" max="60" value="5"></label></div>'
        . g18t_play_row('mx') . '<p class="g18-small" data-g18t="mxmsg" aria-live="polite"></p></div></section>';
}

function g18t_editor_cards(): string {
    return '<section class="panel sz-xl" aria-labelledby="g18ted"><h3 id="g18ted">🎛 <span>Muster-Editor</span></h3>'
        . '<canvas class="g18t-canvas" data-g18t="canvas" width="960" height="240" tabindex="0" role="img" aria-label="Verlauf des Musters (Zeit nach rechts, Stärke nach oben)" aria-describedby="g18tedk"></canvas>'
        . '<p class="g18-small" id="g18tedk">Klicken setzt einen Punkt, Ziehen verschiebt ihn, Doppelklick entfernt ihn. Tastatur: Pfeile links/rechts wählen, Pfeile hoch/runter ändern die Stärke, Umschalt + Pfeile die Zeit, Entf entfernt.</p>'
        . '<div class="g18-form"><div class="g18-row"><label>Name <input type="text" data-g18t="edname" maxlength="40" value="Eigenes Muster"></label>'
        . '<label>Länge (s) <input type="number" data-g18t="edlen" min="1" max="600" value="10"></label>'
        . '<label>Übergang (gewählter Punkt) <select data-g18t="edshape"><option value="lin">linear</option><option value="ease">weich</option><option value="step">Stufe</option></select></label>'
        . '<label class="g18-check"><input type="checkbox" data-g18t="edloop" checked> <span>In Schleife</span></label></div>'
        . '<p class="g18-small" data-g18t="edsel" aria-live="polite"></p>'
        . '<div class="g18-row"><span>Erzeugen:</span> <button type="button" class="btn btn-sm" data-g18t="gen" data-gen="sine">Welle</button>'
        . '<button type="button" class="btn btn-sm" data-g18t="gen" data-gen="ramp">Rampe</button><button type="button" class="btn btn-sm" data-g18t="gen" data-gen="pulse">Puls</button>'
        . '<button type="button" class="btn btn-sm" data-g18t="gen" data-gen="stairs">Treppe</button><button type="button" class="btn btn-sm" data-g18t="gen" data-gen="clear">Leeren</button></div>'
        . '<label>Muster-Code <textarea data-g18t="edcode" rows="2" maxlength="2000" spellcheck="false" data-no-i18n></textarea></label>'
        . g18t_play_row('ed') . '<p class="g18-small" data-g18t="edmsg" aria-live="polite"></p></div></section>';
}

function g18t_extras_cards(): string {
    return '<section class="panel sz-m" aria-labelledby="g18tfs"><h3 id="g18tfs">🎞 <span>Funscript abspielen</span></h3>'
        . '<div class="g18-form"><label>Datei (.funscript) <input type="file" accept=".funscript,.json,application/json" data-g18t="fsfile"></label>'
        . '<p class="g18-small">Die Datei bleibt auf deinem Gerät – sie wird nur im Browser gelesen, nie hochgeladen.</p>'
        . '<p class="g18-small" data-g18t="fsinfo" aria-live="polite"></p>'
        . g18t_range('fsspeed', 'Tempo', 50, 200, 10, 100, '%')
        . '<label>Versatz (ms) <input type="number" data-g18t="fsoff" min="-5000" max="5000" step="50" value="0"></label>'
        . '<label class="g18-check"><input type="checkbox" data-g18t="fsloop"> <span>In Schleife</span></label>'
        . '<label class="g18-check"><input type="checkbox" data-g18t="fsvibe"> <span>Vibration aus der Hub-Geschwindigkeit</span></label>'
        . '<div class="g18-row"><button type="button" class="btn btn-sm" data-g18t="fsplay">▶ Abspielen</button><button type="button" class="btn btn-sm" data-g18t="fsstop">■ Anhalten</button></div>'
        . '<progress data-g18t="fsprog" max="1" value="0" aria-label="Fortschritt"></progress></div></section>'
        . '<section class="panel sz-m" aria-labelledby="g18trc"><h3 id="g18trc">⏺ <span>Aufnahme → Muster</span></h3>'
        . '<div class="g18-form">' . g18t_range('rclevel', 'Stärke von Hand', 0, 100, 1, 0, '%')
        . '<div class="g18-row"><button type="button" class="btn btn-sm" data-g18t="rcstart">Aufnahme starten</button><button type="button" class="btn btn-sm" data-g18t="rcend">Aufnahme beenden</button></div>'
        . '<p class="g18-small">Der Regler steuert die Geräte direkt; während der Aufnahme wird der Verlauf (höchstens 10 Minuten, 60 Punkte) zu einem Muster.</p>'
        . '<label>Name <input type="text" data-g18t="rcname" maxlength="40" value="Aufnahme"></label>'
        . '<label>Muster-Code <textarea data-g18t="rccode" rows="2" maxlength="2000" spellcheck="false" data-no-i18n></textarea></label>'
        . g18t_play_row('rc') . '<p class="g18-small" data-g18t="rcmsg" aria-live="polite"></p></div></section>';
}

function g18t_kreativ_cards(): string {
    return '<section class="panel sz-m" aria-labelledby="g18tkt"><h3 id="g18tkt">🧪 <span>Test-Modus</span></h3>'
        . '<p>Virtuelles Spielzeug statt echter Geräte: Vibration (2 Motoren), Hub und Rotation. Die Anzeige erscheint oben in der Steuerleiste.</p>'
        . '<p class="g18-small">Alle Grenzen gelten genauso (Höchststärke, Stopp, Totmann). Für den Test-Modus reicht die Einwilligung dieser Funktion.</p>'
        . '<div class="g18-row"><button type="button" class="btn btn-sm" data-g18t="teston">Test-Modus starten</button></div>'
        . '<div class="g18-row g18t-pats" data-g18t="patterns" role="group" aria-label="Muster zum Ausprobieren"></div></section>'
        . '<section class="panel sz-m" aria-labelledby="g18tpk"><h3 id="g18tpk">📦 <span>Muster-Packs</span></h3>'
        . '<p class="g18-small">Ein Pack ist eine Datei mit Muster-Codes. Export und Import passieren nur in deinem Browser; beim Import wird jedes Muster geprüft.</p>'
        . '<div class="g18-form"><label>Name des Packs <input type="text" data-g18t="pkname" maxlength="60" value="Mein Pack"></label>'
        . '<div class="g18-row"><button type="button" class="btn btn-sm" data-g18t="pkexport">Eigene Muster exportieren</button></div>'
        . '<label>Pack importieren <input type="file" accept=".json,application/json" data-g18t="pkfile"></label>'
        . '<p class="g18-small" data-g18t="pkmsg" aria-live="polite"></p></div></section>'
        . '<section class="panel sz-xl" aria-labelledby="g18tls"><h3 id="g18tls">📋 <span>Geräte-Liste</span></h3>'
        . '<p class="g18-small">Alle Geräte, die in diesem Tab verbunden waren, mit ihren Funktionen – nur lokal, als Datei exportierbar.</p>'
        . '<table class="g18-table"><thead><tr><th>Gerät</th><th>Vibration/Stärke</th><th>Hub</th><th>Rotation</th><th>Sensoren</th></tr></thead><tbody data-g18t="compat"><tr><td colspan="5">Noch keine.</td></tr></tbody></table>'
        . '<div class="g18-row"><button type="button" class="btn btn-sm" data-g18t="compatexport">Liste exportieren</button></div></section>';
}

/** Karte in der 18+-Zentrale: Höchststärke für Spielzeug */
function g18t_zentrale_card(int $uid, array $st): string {
    $c = g18t_cfg($uid);
    return '<section class="panel sz-xl" id="g18tz" aria-labelledby="g18tzh"><h3 id="g18tzh">🎮 <span>Spielzeug-Grenze</span></h3><p>' . g18_text_html('zentrale_toys', $st) . '</p>'
        . '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18_toys_cfg"><input type="hidden" name="s" value="zentrale">'
        . '<div class="g18-row"><label>Höchststärke (%) <input type="number" name="max" min="0" max="100" step="5" value="' . (int)$c['max'] . '" required></label>'
        . '<button type="submit" class="btn btn-sm">Speichern</button></div>'
        . '<p class="g18-small">Gilt im Browser für alle Geräte und Quellen; jede Spielzeug-Seite kann sie nur weiter senken. Laufende Seiten übernehmen sie mit dem nächsten Herzschlag.</p></form></section>';
}
