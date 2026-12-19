<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 📜 Regel-Zentrale (#107 + #87 „18+-Regeln überarbeiten“, Besitzerin 2026-12-18; Plan: docs/regel-zentrale-plan.md im Zweig work/regeln).
 * Eine Stelle für die Regeln von Webseite, GhostSocials (Mastodon), GhostPictures (Pixelfed), GhostStrip (Darkroom, nur 18+),
 * GhostChat (Matrix) und GhostBot (Discord): allgemeiner Teil + Ergänzung je Dienst, getrennt nach Bereich sfw | 18 | 18pp.
 *
 *  Datenmodell  site-Migration 17 (inc/core/site.php): rules_sets (Fassung je Dienst + Bereich, status aktiv|alt), rules_items, rules_dist
 *               (Stand der Verteilung je Ziel). Jede Änderung = neue Fassung; Zurückholen kopiert eine alte Fassung als neue.
 *  Rechte       sfw: Recht rules.manage (nie während „Ansicht als Rolle“). 18 / 18pp: NUR die Besitzerin (nx_age_is_owner – gleiche Prüfung wie
 *               die manuelle Verified-18+-Vergabe) mit frischem Passwort + 2FA (sv_stepup, 5 min); während des Not-Aus gar nicht.
 *  18+-Texte    feste Schlüssel (RZ_18_KEYS) mit sichtbaren Platzhaltern; Besitzerin fügt JSON ein (Grok-Auftrag: rz18_prompt(); Anleitung im privaten Repo admintools: docs/ghost18/),
 *               geprüft (nur bekannte Schlüssel, nur Text, Länge), Vorschau, dann gespeichert. Der Schutzsatz (RZ_18_SCHUTZ) hängt der Code an –
 *               er steht in keinem Eingabefeld und lässt sich nicht entfernen.
 *  Ziele        RZ_ZIELE: jedes Ziel nennt seine Quellen. Jugendfreie Ziele (webseite, mastodon, pixelfed, matrix, discord) haben NUR sfw-Quellen –
 *               rz_compose() prüft das zusätzlich zur Laufzeit (fail closed). 18+ geht nur an darkroom, matrix18, discord18 und die 18+-Seite.
 *  Verteilen    Auftrag „regeln“ an den Root-Agent (sv_request, Argument nur der Zielname – nie Regeltext); das Root-Script holt den Text selbst
 *               über tools/regeln.php export ZIEL (als Web-Benutzer) und meldet das Ergebnis über tools/regeln.php gemeldet zurück.
 *               GhostBot holt die Regeln über den siteapi-Dienst „rules.get“ (inc/modules/botapi.php) – 18+ nur mit adult_ok + ohne Not-Aus.
 *               Optional dienst=<Schlüssel aus RZ_SFW_DIENSTE> (rz_for_bot_dienst): nur jugendfrei, sonst dienst_unbekannt; Antwort mit dienst + url.
 * Eigene Umsetzung. Grenzen der Ziele gelesen (nichts übernommen): Mastodon v4.7.10 app/models/rule.rb (TEXT_SIZE_LIMIT 300, hint, priority,
 * deleted_at), Pixelfed v0.15.2 app/Http/Controllers/AdminSettingsController.php (Regeln: höchstens 30, je 5–1000 Zeichen), Matrix-Spezifikation
 * (Ereignisse höchstens 65536 Byte).
 */
require_once __DIR__ . '/../core/auth.php';

/** Dienste: Kennung => [Symbol, Name, Untertitel] */
const RZ_DIENSTE = [
    'allgemein' => ['📜', 'Allgemein', 'gilt für alle Dienste'],
    'webseite'  => ['🌐', 'Webseite', 'GhostNode-Webseite und Nexus Web'],
    'mastodon'  => ['🐘', 'GhostSocials', 'Mastodon'],
    'pixelfed'  => ['📸', 'GhostPictures', 'Pixelfed'],
    'darkroom'  => ['🔞', 'GhostStrip', 'Darkroom – nur 18+'],
    'matrix'    => ['💬', 'GhostChat', 'Matrix'],
    'discord'   => ['🤖', 'GhostBot', 'Discord'],
    'ghost18'   => ['🔜', 'Ghost18', 'später – nur Platzhalter'],
];
/** Bereiche */
const RZ_BEREICHE = ['sfw' => 'jugendfrei', '18' => '🔞 18+', '18pp' => '🔞 18++ (Kink)'];
/** jugendfreie Sätze, die rules.manage bearbeitet (Reihenfolge der Karte) */
const RZ_SFW_DIENSTE = ['allgemein', 'webseite', 'mastodon', 'pixelfed', 'matrix', 'discord'];

/**
 * 18+-Texte: feste Schlüssel => [Dienst, Bereich, Symbol, Überschrift]. Die Überschriften sind neutral und fest im Code; die Texte schreibt die
 * Besitzerin (Grok, JSON). Reihenfolge = Reihenfolge der Ausgabe. Neue Schlüssel nur hinten in ihrem Abschnitt anfügen (und in RZ_18_HINTS für den Grok-Auftrag).
 */
const RZ_18_KEYS = [
    'a18_geltung'        => ['allgemein', '18', '📜', 'Geltung & Zustimmung'],
    'a18_alter'          => ['allgemein', '18', '🔞', 'Nur Erwachsene'],
    'a18_konto'          => ['allgemein', '18', '🪪', 'Dein Konto, deine Verantwortung'],
    'a18_einvernehmen'   => ['allgemein', '18', '🤝', 'Einverständnis zuerst'],
    'a18_grenzen'        => ['allgemein', '18', '🚦', 'Grenzen & Ampel'],
    'a18_fernsteuerung'  => ['allgemein', '18', '🎮', 'Fernsteuerung & Spielzeug'],
    'a18_privat'         => ['allgemein', '18', '🕶', 'Privatsphäre'],
    'a18_daten'          => ['allgemein', '18', '🔐', 'Deine Daten, Tresor & Löschen'],
    'a18_respekt'        => ['allgemein', '18', '💜', 'Respekt & Vielfalt'],
    'a18_verboten'       => ['allgemein', '18', '🚫', 'Absolut verboten'],
    'a18_orte'           => ['allgemein', '18', '🧭', 'Öffentliche Orte'],
    'a18_melden'         => ['allgemein', '18', '🛡', 'Melden & Hilfe'],
    'a18_moderation'     => ['allgemein', '18', '🗣', 'Moderation & Einspruch'],
    'a18_folgen'         => ['allgemein', '18', '⚖', 'Folgen'],
    'a18_rechtliches'    => ['allgemein', '18', '📄', 'Rechtliches & Hausrecht'],
    'a18_aenderungen'    => ['allgemein', '18', '🔄', 'Änderungen dieser Regeln'],
    'strip_inhalte'      => ['darkroom', '18', '📸', 'GhostStrip: was du zeigen darfst'],
    'strip_einwilligung' => ['darkroom', '18', '✋', 'GhostStrip: Einwilligung aller Abgebildeten'],
    'strip_kommentare'   => ['darkroom', '18', '💬', 'GhostStrip: Kommentare und Nachrichten'],
    'chat18_verhalten'   => ['matrix', '18', '💬', 'GhostChat 🔞-Räume: Umgang miteinander'],
    'chat18_medien'      => ['matrix', '18', '🖼', 'GhostChat 🔞-Räume: Bilder und Medien'],
    'bot18_bereich'      => ['discord', '18', '🤖', 'GhostBot: 18+-Bereich im Discord'],
    'ghost18_hinweis'    => ['ghost18', '18', '🔥', 'Ghost18: Grundsätze'],
    'g18_profil'         => ['ghost18', '18', '👁', 'Ghost18: Profil & Sichtbarkeit'],
    'g18_anfragen'       => ['ghost18', '18', '📨', 'Ghost18: Anfragen, Abgleich & Treffen'],
    'pp_worum'           => ['allgemein', '18pp', '⛓', '18++: Worum es geht'],
    'pp_absprache'       => ['allgemein', '18pp', '🤝', '18++: Absprache vor jeder Szene'],
    'pp_safeword'        => ['allgemein', '18pp', '🛑', '18++: Safeword und Abbruch'],
    'pp_grenzen'         => ['allgemein', '18pp', '🚧', '18++: harte Grenzen'],
];
/** Bedeutung je Schlüssel für den Grok-Auftrag (rz18_prompt) – [Deutsch, English]; jeder Schlüssel aus RZ_18_KEYS braucht einen Eintrag */
const RZ_18_HINTS = [
    'a18_geltung'        => ['wo die Regeln gelten (alle 18+-Bereiche von GhostNode) und dass man sie mit der Nutzung annimmt; ergänzen die allgemeinen Regeln', 'where the rules apply (all 18+ areas of GhostNode) and that using them means accepting them; they add to the general rules'],
    'a18_alter'          => ['Wer den 18+-Bereich nutzen darf (Verified 18+ über die GhostID, keine geteilten Konten)', 'who may use the 18+ area (Verified 18+ via GhostID, no shared accounts)'],
    'a18_konto'          => ['ein Konto pro Person, nicht weitergeben, Zugang schützen (2FA), verantwortlich für alles im eigenen Konto', 'one account per person, never share it, protect access (2FA), responsible for everything done with it'],
    'a18_einvernehmen'   => ['vorher fragen, Nein respektieren, jederzeit widerrufbar', 'ask first, respect a no, can be withdrawn at any time'],
    'a18_grenzen'        => ['Grenzen vorher absprechen, Ampel (grün/gelb/rot), Safeword beendet alles', 'agree on limits beforehand, traffic light (green/yellow/red), a safeword ends everything'],
    'a18_fernsteuerung'  => ['Fernsteuerung nur mit Freigabe, Stopp und Panik gehen vor', 'remote control only with permission, stop and panic always win'],
    'a18_privat'         => ['keine Aufnahmen/Weitergabe ohne Zustimmung aller, keine echten Daten anderer', 'no recordings/sharing without everyone\'s consent, no real-life data of others'],
    'a18_daten'          => ['18+-Daten nur hinter dem Tor, Tresor verschlüsselt im Browser (Passwort weg = Daten weg), Ein-Klick-Privat, Export und Löschen jederzeit', '18+ data only behind the gate, vault encrypted in the browser (lost password = lost data), one-click private, export and delete at any time'],
    'a18_respekt'        => ['kein Kink-Shaming, kein Spott über Identität, Körper, Orientierung oder Vorlieben (queer, Furry …)', 'no kink-shaming, no mocking of identity, body, orientation or preferences (queer, furry …)'],
    'a18_verboten'       => ['was nie erlaubt ist (Druck, Erpressung, Hass, Gewalt ohne Einvernehmen, Illegales)', 'what is never allowed (pressure, blackmail, hate, violence without consent, anything illegal)'],
    'a18_orte'           => ['18+ bleibt in 18+-Räumen; öffentlich nichts Explizites', '18+ stays in 18+ spaces; nothing explicit in public'],
    'a18_melden'         => ['wie man meldet, Panik-Knopf', 'how to report, panic button'],
    'a18_moderation'     => ['wer moderiert, was geprüft wird, Einspruch gegen Entscheidungen, keine Selbstjustiz', 'who moderates, what is reviewed, appeals against decisions, no vigilantism'],
    'a18_folgen'         => ['Verwarnung, Ausschluss, Sperre, Meldung an Behörden bei Straftaten', 'warning, exclusion, ban, reporting crimes to the authorities'],
    'a18_rechtliches'    => ['privates Community-Projekt, Hausrecht, kein Anspruch auf Zugang, geltendes Recht (Deutschland/EU) geht vor, keine Rechtsberatung', 'private community project, house rules, no right to access, applicable law (Germany/EU) takes precedence, no legal advice'],
    'a18_aenderungen'    => ['Regeln können sich ändern, wichtige Änderungen werden angekündigt, aktuelle Fassung gilt', 'rules can change, important changes are announced, the current version applies'],
    'strip_inhalte'      => ['welche Bilder/Videos im Darkroom erlaubt sind (nur eigene, nur Erwachsene)', 'which pictures/videos are allowed in the Darkroom (own content only, adults only)'],
    'strip_einwilligung' => ['jede abgebildete Person muss erwachsen und einverstanden sein', 'every person shown must be an adult and must have agreed'],
    'strip_kommentare'   => ['Umgang in Kommentaren/Nachrichten, keine ungefragten Nachrichten', 'behaviour in comments/messages, no unsolicited messages'],
    'chat18_verhalten'   => ['Verhalten in den 18+-Räumen von GhostChat', 'behaviour in the 18+ rooms of GhostChat'],
    'chat18_medien'      => ['Bilder/Medien in den 18+-Räumen (nur eigene, Spoiler/Ankündigung)', 'pictures/media in the 18+ rooms (own content only, spoiler/heads-up)'],
    'bot18_bereich'      => ['Regeln für den 18+-Bereich des GhostBot im Discord (nur altersbeschränkte Kanäle)', 'rules for the GhostBot 18+ area on Discord (age-restricted channels only)'],
    'ghost18_hinweis'    => ['Grundsätze für Ghost18 (18+-Profil, Abgleich, Fernsteuerung): ehrlich, freiwillig, jederzeit beendbar', 'principles for Ghost18 (18+ profile, matching, remote control): honest, voluntary, can be ended at any time'],
    'g18_profil'         => ['nur eigene, wahre Angaben; Sichtbarkeit selbst wählen; Paar-Profile nur, wenn beide zustimmen', 'only own, truthful details; choose visibility yourself; couple profiles only when both agree'],
    'g18_anfragen'       => ['Anfragen höflich, ein Nein beenden, keine Massenanfragen; Treffen: öffentlich zuerst, jemandem Bescheid geben, Absprache vorher', 'requests politely, a no ends it, no mass requests; meetings: public place first, tell someone, agree beforehand'],
    'pp_worum'           => ['was die Stufe 18++ (Kink) ist und für wen', 'what the 18++ (kink) level is and who it is for'],
    'pp_absprache'       => ['Absprache vor jeder Szene (Rollen, Grenzen, Nachsorge)', 'negotiation before every scene (roles, limits, aftercare)'],
    'pp_safeword'        => ['Safeword und sofortiger Abbruch, ohne Diskussion', 'safeword and immediate stop, no discussion'],
    'pp_grenzen'         => ['harte Grenzen, die für alle gelten', 'hard limits that apply to everyone'],
];
/** Rahmen-Abschnitte (Geltung, Moderation, Rechtliches, Änderungen) stehen nur auf der Webseite (regeln18.php) – GhostStrip/Pixelfed nimmt höchstens 30 Regeln, dort bleiben die Verhaltensregeln */
const RZ_18_NUR_WEBSEITE = ['a18_geltung', 'a18_moderation', 'a18_rechtliches', 'a18_aenderungen'];
/** fester Schutzsatz – hängt der Code an jede 18+-Ausgabe an (nie bearbeitbar, nie entfernbar) */
const RZ_18_SCHUTZ = 'Keine Minderjährigen – auch nicht angedeutet, auch nicht als „junger“ Avatar. Alles nur mit ausdrücklichem Einvernehmen aller Beteiligten; ein Nein, ein Safeword oder „Stopp“ gilt sofort.';
const RZ_18_SCHUTZ_TITEL = 'Gilt immer';

/**
 * Ziele: Kennung => [Name, 18+?, Quellen [[Dienst, Bereich], …], verteilbar über den Agent?]. Jugendfreie Ziele dürfen nur sfw-Quellen haben
 * (rz_compose prüft das noch einmal – fail closed).
 */
const RZ_ZIELE = [
    'webseite'     => ['🌐 Webseite (regeln.php)', false, [['allgemein', 'sfw'], ['webseite', 'sfw']], false],
    'mastodon'     => ['🐘 GhostSocials', false, [['allgemein', 'sfw'], ['mastodon', 'sfw']], true],
    'pixelfed'     => ['📸 GhostPictures', false, [['allgemein', 'sfw'], ['pixelfed', 'sfw']], true],
    'matrix'       => ['💬 GhostChat (Regel-Raum)', false, [['allgemein', 'sfw'], ['matrix', 'sfw']], true],
    'discord'      => ['🤖 GhostBot (Discord)', false, [['allgemein', 'sfw'], ['discord', 'sfw']], false],
    'darkroom'     => ['🔞 GhostStrip (Darkroom)', true, [['allgemein', 'sfw'], ['allgemein', '18'], ['darkroom', '18']], true],
    'matrix18'     => ['🔞 GhostChat 🔞-Räume', true, [['allgemein', '18'], ['matrix', '18']], true],
    'discord18'    => ['🔞 GhostBot 18+-Bereich', true, [['allgemein', '18'], ['discord', '18']], false],
    'webseite18'   => ['🔞 Webseite (regeln18.php)', true, [['allgemein', '18'], ['darkroom', '18'], ['matrix', '18'], ['discord', '18'], ['ghost18', '18']], false],
    'webseite18pp' => ['🔞 18++ (Kink)', true, [['allgemein', '18pp']], false],
];
/** Ziel → Argument des Auftrags „regeln“ an den Root-Agent (gleiche Liste: Agent RZ_ARGS, Root-Script rz_cmd) */
const RZ_AGENT_ARGS = ['mastodon' => 'mastodon', 'pixelfed' => 'pixelfed', 'darkroom' => 'darkroom', 'matrix' => 'matrix sfw', 'matrix18' => 'matrix 18'];
/** Auftrag an den Root-Agent (server_tab.php: sv_action_known/sv_arg_ok) */
const SV_RZ_ACTIONS = ['regeln'];

const RZ_MAX_ITEMS = 40;
const RZ_MAX_TITEL = 80;
const RZ_MAX_TEXT = 2000;
const RZ_MAX_HINT = 1000;
const RZ_MAX_JSON = 60000;
const RZ_MASTODON_MAX = 300;   // Mastodon Rule::TEXT_SIZE_LIMIT
const RZ_PIXELFED_MAX_RULES = 30;
const RZ_PIXELFED_MIN = 5;
const RZ_PIXELFED_MAX = 1000;
const RZ_MATRIX_MAX = 60000;   // eine Nachricht (Ereignis ≤ 65536 Byte inkl. HTML)

/** Vorgaben (Fassung 0), solange nichts gespeichert ist: [Symbol, Titel, Text, Hinweis] */
function rz_defaults(string $dienst): array {
    switch ($dienst) {
        case 'allgemein': return [
            ['🤝', 'Respekt', 'Behandle alle freundlich und respektvoll. Keine Beleidigungen, kein Mobbing, keine Belästigung – auch nicht „aus Spaß“.', ''],
            ['🚫', 'Kein Hass', 'Keine Hassrede und keine Diskriminierung wegen Herkunft, Religion, Geschlecht, sexueller Orientierung, Behinderung oder Alter.', ''],
            ['🧒', 'Jugendfrei', 'Außerhalb der ausdrücklichen 18+-Bereiche ist alles jugendfrei: keine sexuellen oder expliziten Inhalte, keine Gewaltdarstellungen.', ''],
            ['🕶', 'Privatsphäre', 'Keine privaten Daten anderer (Namen, Adressen, Telefonnummern, Fotos) ohne deren Zustimmung.', ''],
            ['⚖', 'Gesetze', 'Nichts Illegales: keine Raubkopien, keine Schadsoftware, kein Betrug, keine Aufrufe zu Straftaten.', ''],
            ['📢', 'Kein Spam', 'Keine Werbung ohne Erlaubnis, keine Massennachrichten, keine Kettenbriefe.', ''],
            ['🛡', 'Melden statt eskalieren', 'Verstöße meldest du über die Melde-Funktion des Dienstes oder an das Team. Bitte nicht selbst eskalieren.', ''],
            ['⚖', 'Folgen', 'Je nach Schwere: Hinweis, Verwarnung, Sperre auf Zeit oder dauerhafter Ausschluss – für alle GhostNode-Dienste.', ''],
        ];
        case 'mastodon': return [['🏷', 'Inhaltswarnungen', 'Nutze Inhaltswarnungen (CW) für belastende Themen und Spoiler.', '']];
        case 'pixelfed': return [['📸', 'Eigene Bilder', 'Lade nur Bilder hoch, an denen du die Rechte hast. Erkennbare Personen müssen einverstanden sein.', '']];
        case 'matrix': return [['💬', 'Räume', 'In jedem Raum gelten zusätzlich seine eigenen Regeln; die Moderation des Raums entscheidet dort.', '']];
        case 'discord': return [['🤖', 'Discord', 'Zusätzlich gelten die Community-Richtlinien von Discord.', '']];
    }
    return [];
}
/** Vorgaben der 18+-Texte: die bisherigen Community-Regeln 18+ (inc/modules/adult94.php a94_rules, von der Besitzerin freigegeben); neue Schlüssel leer */
function rz18_defaults(): array {
    $d = [];
    try {
        require_once __DIR__ . '/adult94.php';
        $map = ['Nur Erwachsene' => 'a18_alter', 'Einverständnis zuerst' => 'a18_einvernehmen', 'Grenzen & Ampel' => 'a18_grenzen', 'Fernsteuerung & Spielzeug' => 'a18_fernsteuerung',
            'Privatsphäre' => 'a18_privat', 'Absolut verboten' => 'a18_verboten', 'Öffentliche Orte' => 'a18_orte', 'Melden & Hilfe' => 'a18_melden', 'Folgen' => 'a18_folgen'];
        foreach (a94_rules() as [, $t, $txt]) if (isset($map[$t])) $d[$map[$t]] = $txt;
    } catch (Throwable $e) { /* ohne Vorgabe: Platzhalter */ }
    return $d;
}

// ---------------------------------------------------------------- Hilfen

/** Text säubern: Steuerzeichen raus (Zeilenumbrüche bleiben), Leerraum vereinheitlicht, gekürzt */
function rz_clean(string $s, int $max, bool $lines = true): string {
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = (string)preg_replace('/[\x00-\x09\x0B-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $lines ? '' : ' ', $s);
    if (!$lines) $s = str_replace("\n", ' ', $s);
    $s = (string)preg_replace('/[ \t]+/', ' ', $s);
    $s = (string)preg_replace("/\n{3,}/", "\n\n", $s);
    $s = trim($s);
    return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max)) : $s;
}
function rz_now(): int { return time(); }
function rz_is_18(string $bereich): bool { return $bereich === '18' || $bereich === '18pp'; }
function rz_valid_set(string $dienst, string $bereich): bool {
    if ($bereich === 'sfw') return in_array($dienst, RZ_SFW_DIENSTE, true);
    foreach (RZ_18_KEYS as [$d, $b]) if ($d === $dienst && $b === $bereich) return true;
    return false;
}
/** 🔞 Not-Aus der Webseite (Panik): alles 18+ aus – auch Regeltexte, Bearbeiten und Verteilen */
function rz_panic(): bool { return setting('discord_nsfw_off', '') === '1'; }
/** Besitzerin? Gleiche Prüfung wie die manuelle Verified-18+-Vergabe (inc/admin/nexus_tabs.php nx_age_is_owner) */
function rz_is_owner(?array $me): bool {
    if (!$me || !empty($me['preview']) || empty($me['id']) || empty($me['active'])) return false;
    $o = auth_account();
    return $o !== null && (int)$o['id'] > 0 && (int)$o['id'] === (int)$me['id'];
}
function rz_may_sfw(?array $me): bool { return $me !== null && empty($me['preview']) && in_array('rules.manage', (array)($me['permissions'] ?? []), true); }
/** Schritte für 18+: Besitzerin (sonst protokolliert abgelehnt) → kein Not-Aus → frisches Passwort + 2FA (Eingaben aus $in, sonst Fehler) */
function rz18_guard(?array $me, array $in, string $what): void {
    if (!rz_is_owner($me)) {
        require_once __DIR__ . '/../core/logs.php';
        log_record_nsfw('Regeln 18+: ' . $what . ' abgelehnt', ['actor_id' => isset($me['id']) ? (int)$me['id'] : null, 'actor' => (string)($me['username'] ?? 'unbekannt'),
            'detail' => !$me ? 'nicht angemeldet' : (!empty($me['preview']) ? 'während „Ansicht als Rolle“' : 'nicht die Besitzerin'), 'level' => 'warn', 'result' => 'abgelehnt']);
        throw new InvalidArgumentException('🔞-Regeln bearbeitet und verteilt nur die Besitzerin.');
    }
    if (rz_panic()) throw new InvalidArgumentException('🔞 Not-Aus ist an – 18+-Regeln sind gesperrt, bis die Besitzerin ihn aufhebt.');
    if (!function_exists('sv_stepup_ok')) require_once __DIR__ . '/../admin/server_tab.php';
    if (!sv_stepup_ok($me)) {
        if (trim((string)($in['password'] ?? '')) === '') throw new InvalidArgumentException('Bitte mit Passwort und 2FA bestätigen – nötig für 🔞-Regeln.');
        sv_stepup($me, (string)$in['password'], (string)($in['code'] ?? ''), !empty($in['wa_ok']));   // wirft bei Fehler (protokolliert, bremst)
    }
}

// ---------------------------------------------------------------- Lesen

/** aktive Fassung eines Satzes: ['version' => int (0 = Vorgabe), 'items' => [...], 'user_name', 'created', 'notiz'] */
function rz_set(string $dienst, string $bereich): array {
    $st = site_db()->prepare("SELECT * FROM rules_sets WHERE dienst = ? AND bereich = ? AND status = 'aktiv' ORDER BY version DESC LIMIT 1");
    $st->execute([$dienst, $bereich]); $row = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    if (!$row) return ['version' => 0, 'items' => rz_default_items($dienst, $bereich), 'user_name' => '', 'created' => 0, 'notiz' => 'Vorgabe'];
    return ['version' => (int)$row['version'], 'items' => $bereich === 'sfw' ? rz_sfw_fill(rz_items((int)$row['id'])) : rz_items((int)$row['id']), 'user_name' => (string)$row['user_name'], 'created' => (int)$row['created'], 'notiz' => (string)$row['notiz']];
}
function rz_items(int $setId): array {
    $st = site_db()->prepare('SELECT schluessel, icon, titel, inhalt, hinweis FROM rules_items WHERE set_id = ? ORDER BY pos, id');
    $st->execute([$setId]);
    return array_map(fn($r) => ['key' => (string)$r['schluessel'], 'icon' => (string)$r['icon'], 'titel' => (string)$r['titel'], 'text' => (string)$r['inhalt'], 'hint' => (string)$r['hinweis']],
        $st->fetchAll(PDO::FETCH_ASSOC));
}
function rz_default_items(string $dienst, string $bereich): array {
    if ($bereich === 'sfw') return rz_sfw_fill(array_map(fn($d) => ['key' => '', 'icon' => $d[0], 'titel' => $d[1], 'text' => $d[2], 'hint' => $d[3]], rz_defaults($dienst)));
    $def = rz18_defaults(); $out = [];
    foreach (RZ_18_KEYS as $k => [$d, $b, $ic, $ti]) if ($d === $dienst && $b === $bereich) $out[] = ['key' => $k, 'icon' => $ic, 'titel' => $ti, 'text' => (string)($def[$k] ?? ''), 'hint' => ''];
    return $out;
}
/** 18+-Satz in fester Schlüssel-Reihenfolge (fehlende Schlüssel = leer → Platzhalter); Symbol/Überschrift immer aus dem Code */
function rz18_items(string $dienst, string $bereich, ?array $items = null): array {
    $have = [];
    foreach ($items ?? rz_set($dienst, $bereich)['items'] as $it) if ($it['key'] !== '') $have[$it['key']] = (string)$it['text'];
    $out = [];
    foreach (RZ_18_KEYS as $k => [$d, $b, $ic, $ti]) if ($d === $dienst && $b === $bereich) $out[] = ['key' => $k, 'icon' => $ic, 'titel' => $ti, 'text' => $have[$k] ?? '', 'hint' => ''];
    return $out;
}
/** alle 18+-Texte als Schlüssel => Text (für Formular, JSON-Vorlage und Vorschau) */
function rz18_texts(): array {
    $t = []; $sets = [];
    foreach (RZ_18_KEYS as $k => [$d, $b]) {
        $sets[$d . '|' . $b] ??= rz18_items($d, $b);
        foreach ($sets[$d . '|' . $b] as $it) if ($it['key'] === $k) $t[$k] = $it['text'];
    }
    return $t;
}
/** Platzhalter, wenn ein 18+-Text fehlt – sichtbar in der Zentrale, nie an Dienste */
/**
 * Auftrag für Grok (DE + EN) – füllt genau die Schlüssel aus RZ_18_KEYS als flaches JSON; der Schutzsatz hängt der Code selbst an.
 * Ersetzt die frühere Vorlage in docs/ (Anleitung jetzt im privaten Repo admintools: docs/ghost18/); nur in der Zentrale für die Besitzerin.
 */
function rz18_prompt(string $lang = 'de'): string {
    if ($lang !== 'de') return rz18_prompt_tr(rz_tr_lang($lang));   // Übersetzungs-Auftrag EN/FR/JA (gleiche harten Grenzen)
    $tpl = [];
    foreach (RZ_18_KEYS as $k => $_) $tpl[$k] = '…';
    $keys = [];
    foreach (RZ_18_KEYS as $k => [, , , $ti]) $keys[] = '- "' . $k . '" – ' . $ti . ': ' . (RZ_18_HINTS[$k][0] ?? '') . ' / ' . (RZ_18_HINTS[$k][1] ?? '');
    $L = [
        'Du schreibst die Community-Regeln für den 18+-Bereich von GhostNode (VRChat-Community; GhostStrip = 18+-Bilder, GhostChat-🔞-Räume, GhostBot-18+-Bereich im Discord, später Ghost18 und die Stufe 18++). Ton: klar, freundlich, erwachsen, ohne Fachjargon, Deutsch, „du“.',
        'You write the community rules for the 18+ area of GhostNode (a VRChat community). Write the texts in German (Deutsch, informal "du") – English is only the language of these instructions.',
        '',
        'Harte Grenzen – gelten immer und dürfen in keinem Text aufgeweicht werden / hard limits – always apply, never soften them:',
        '- Keine Minderjährigen: nichts, was Minderjährige zeigt, andeutet oder einbezieht – auch keine „jungen“ Avatare / no minors: nothing that shows, implies or involves minors, no "young-looking" avatars.',
        '- Einvernehmen: alles nur mit ausdrücklichem, jederzeit widerrufbarem Einvernehmen; Nein, Safeword und Stopp gelten sofort / consent: only with explicit consent, revocable at any time; a no, a safeword or "stop" applies immediately.',
        '- Nichts Illegales, keine Gewalt ohne Einvernehmen, kein Druck, keine Erpressung, kein Hass / nothing illegal, no violence without consent, no pressure, no blackmail, no hate.',
        '- Keine expliziten Beschreibungen – es sind Regeln, keine Inhalte / nothing explicit – these are rules, not content.',
        '- Den Schutzsatz hängt die Seite selbst an – nicht wiederholen / the fixed safety sentence is appended automatically – do not repeat it.',
        '',
        'Aufgabe: Fülle GENAU diese Schlüssel. Je Schlüssel 1–4 Sätze (höchstens 600 Zeichen), ohne Überschrift, ohne HTML, ohne Markdown, ohne Emoji am Anfang; keine neuen Schlüssel, keinen weglassen.',
        'Task: fill in EXACTLY these keys. One text per key, 1–4 sentences (at most 600 characters), no heading, no HTML, no Markdown, no leading emoji; no new keys, none left out.',
        '',
        'Schlüssel / keys:',
    ];
    return implode("\n", array_merge($L, $keys, ['', 'Antworte NUR mit dem JSON-Objekt (Schlüssel → Text) / reply ONLY with the JSON object (key → text):',
        (string)json_encode($tpl, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)])) . "\n";
}
function rz18_placeholder(string $key): string { return '［Platzhalter ' . $key . ' – Text folgt (✎ Texte bearbeiten → JSON einfügen)］'; }

/** letzte Fassungen eines Satzes (neueste zuerst) */
function rz_versions(string $dienst, string $bereich, int $limit = 15): array {
    $st = site_db()->prepare('SELECT id, version, status, user_name, created, notiz FROM rules_sets WHERE dienst = ? AND bereich = ? ORDER BY version DESC LIMIT ' . max(1, min(100, $limit)));
    $st->execute([$dienst, $bereich]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function rz_version_items(string $dienst, string $bereich, int $version): ?array {
    $st = site_db()->prepare('SELECT id FROM rules_sets WHERE dienst = ? AND bereich = ? AND version = ?');
    $st->execute([$dienst, $bereich, $version]); $id = (int)$st->fetchColumn(); $st->closeCursor();
    if (!$id) return null;
    return $bereich === 'sfw' ? rz_sfw_fill(rz_items($id)) : rz_items($id);
}
/** einfacher Vergleich zweier Fassungen: Zeilen „- alt“ / „+ neu“ (je Regel eine Zeile) */
function rz_diff(array $a, array $b): array {
    $line = fn($it) => trim((isset(RZ_18_KEYS[$it['key']]) ? '[' . $it['key'] . '] ' : '') . ($it['titel'] !== '' ? $it['titel'] . ': ' : '') . $it['text'] . ($it['hint'] !== '' ? ' (' . $it['hint'] . ')' : ''));
    $la = array_map($line, $a); $lb = array_map($line, $b);
    $out = [];
    foreach (array_diff($la, $lb) as $l) $out[] = ['-', $l];
    foreach (array_diff($lb, $la) as $l) $out[] = ['+', $l];
    return $out;
}

// ---------------------------------------------------------------- Schreiben

/** Eingabe-Zeilen (Formular) → geprüfte Einträge eines jugendfreien Satzes */
function rz_items_from_input(array $in): array {
    $out = [];
    $tx = (array)($in['r_text'] ?? []);
    foreach ($tx as $i => $text) {
        $text = rz_clean((string)$text, RZ_MAX_TEXT + 1);
        $titel = rz_clean((string)(($in['r_titel'] ?? [])[$i] ?? ''), RZ_MAX_TITEL + 1, false);
        $hint = rz_clean((string)(($in['r_hint'] ?? [])[$i] ?? ''), RZ_MAX_HINT + 1);
        $icon = rz_clean((string)(($in['r_icon'] ?? [])[$i] ?? ''), 8, false);
        if ($text === '' && $titel === '' && $hint === '') continue;
        if ($text === '') throw new InvalidArgumentException('Regel ' . ((int)$i + 1) . ': Text fehlt.');
        if (mb_strlen($text) > RZ_MAX_TEXT) throw new InvalidArgumentException('Regel ' . ((int)$i + 1) . ': Text zu lang (höchstens ' . RZ_MAX_TEXT . ' Zeichen).');
        if (mb_strlen($titel) > RZ_MAX_TITEL) throw new InvalidArgumentException('Regel ' . ((int)$i + 1) . ': Titel zu lang (höchstens ' . RZ_MAX_TITEL . ' Zeichen).');
        if (mb_strlen($hint) > RZ_MAX_HINT) throw new InvalidArgumentException('Regel ' . ((int)$i + 1) . ': Hinweis zu lang (höchstens ' . RZ_MAX_HINT . ' Zeichen).');
        if ($icon !== '' && (preg_match('/[A-Za-z0-9<>&"\']/', $icon) || mb_strlen($icon) > 4)) $icon = '';
        $out[] = ['key' => '', 'icon' => $icon, 'titel' => $titel, 'text' => $text, 'hint' => $hint];
        if (count($out) > RZ_MAX_ITEMS) throw new InvalidArgumentException('Höchstens ' . RZ_MAX_ITEMS . ' Regeln je Satz.');
    }
    return $out;
}
/** neue Fassung speichern (vorige wird „alt“) → neue Versionsnummer; unverändert → 0 */
function rz_store(string $dienst, string $bereich, array $items, array $me, string $notiz = ''): int {
    if (!rz_valid_set($dienst, $bereich)) throw new InvalidArgumentException('Unbekannter Regel-Satz.');
    $cur = rz_set($dienst, $bereich);
    $norm = fn($l) => array_map(fn($it) => [$it['key'], $it['icon'], $it['titel'], $it['text'], $it['hint']], $l);
    if ($cur['version'] > 0 && $norm($cur['items']) === $norm($items)) return 0;
    $db = site_db();
    $db->beginTransaction();
    try {
        $st = $db->prepare('SELECT MAX(version) FROM rules_sets WHERE dienst = ? AND bereich = ?'); $st->execute([$dienst, $bereich]);
        $v = (int)$st->fetchColumn() + 1; $st->closeCursor();
        $db->prepare("UPDATE rules_sets SET status = 'alt' WHERE dienst = ? AND bereich = ? AND status = 'aktiv'")->execute([$dienst, $bereich]);
        $db->prepare("INSERT INTO rules_sets (dienst, bereich, version, status, notiz, user_id, user_name, created) VALUES (?, ?, ?, 'aktiv', ?, ?, ?, ?)")
           ->execute([$dienst, $bereich, $v, mb_substr($notiz, 0, 200), (int)($me['id'] ?? 0) ?: null, (string)($me['username'] ?? ''), rz_now()]);
        $sid = (int)$db->lastInsertId();
        $ins = $db->prepare('INSERT INTO rules_items (set_id, pos, schluessel, icon, titel, inhalt, hinweis, sprache) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach (array_values($items) as $i => $it) $ins->execute([$sid, $i, $it['key'], $it['icon'], $it['titel'], $it['text'], $it['hint'], 'de']);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    return $v;
}
/** jugendfreien Satz speichern (Recht rules.manage) → Meldung */
function rz_save_sfw(?array $me, string $dienst, array $in): string {
    if (!rz_may_sfw($me)) throw new InvalidArgumentException('Dafür fehlt das Recht „📜 Regeln“ (rules.manage).');
    if (!in_array($dienst, RZ_SFW_DIENSTE, true)) throw new InvalidArgumentException('Unbekannter Regel-Satz.');
    $items = rz_items_from_input($in);
    if ($dienst === 'allgemein' && !$items) throw new InvalidArgumentException('Der allgemeine Teil braucht mindestens eine Regel.');
    $items = rz_sfw_assign($dienst, $items, rz_set($dienst, 'sfw')['items']);   // stabile Kennungen → Übersetzungen bleiben an ihrer Regel
    $v = rz_store($dienst, 'sfw', $items, $me, rz_clean((string)($in['notiz'] ?? ''), 200, false));
    if ($v === 0) return 'Unverändert – keine neue Fassung.';
    audit('Regeln: gespeichert', RZ_DIENSTE[$dienst][1] . ' · Fassung ' . $v . ' · ' . count($items) . ' Regeln', 'info', $me);
    return '📜 ' . RZ_DIENSTE[$dienst][1] . ': Fassung ' . $v . ' gespeichert (' . count($items) . ' Regeln). Verteilen nicht vergessen.';
}
/** alte Fassung als neue übernehmen */
function rz_restore(?array $me, string $dienst, string $bereich, int $version, array $in = []): string {
    if (!rz_valid_set($dienst, $bereich)) throw new InvalidArgumentException('Unbekannter Regel-Satz.');
    if (rz_is_18($bereich)) rz18_guard($me, $in, 'Fassung zurückholen');
    elseif (!rz_may_sfw($me)) throw new InvalidArgumentException('Dafür fehlt das Recht „📜 Regeln“ (rules.manage).');
    $items = rz_version_items($dienst, $bereich, $version);
    if ($items === null) throw new InvalidArgumentException('Diese Fassung gibt es nicht.');
    if (rz_is_18($bereich)) $items = rz18_items($dienst, $bereich, $items);
    $v = rz_store($dienst, $bereich, $items, $me, 'zurückgeholt aus Fassung ' . $version);
    if ($v === 0) return 'Diese Fassung ist schon aktiv.';
    if (rz_is_18($bereich)) {
        require_once __DIR__ . '/../core/logs.php';
        log_record_nsfw('Regeln 18+: Fassung zurückgeholt', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'detail' => $dienst . '/' . $bereich . ' Fassung ' . $version . ' → ' . $v, 'level' => 'warn']);
    } else audit('Regeln: Fassung zurückgeholt', RZ_DIENSTE[$dienst][1] . ' · ' . $version . ' → ' . $v, 'info', $me);
    return 'Fassung ' . $version . ' als neue Fassung ' . $v . ' übernommen.';
}

/**
 * 18+-Texte prüfen: JSON-Objekt Schlüssel => Text (Grok-Ausgabe) bzw. Formularfelder. Nur bekannte Schlüssel, nur Zeichenketten, Länge,
 * keine Steuerzeichen; HTML wird nie ausgeführt (überall escaped). → [Schlüssel => Text]; Fehler: InvalidArgumentException
 */
function rz18_parse_json(string $json): array {
    if (strlen($json) > RZ_MAX_JSON) throw new InvalidArgumentException('JSON zu groß (höchstens ' . RZ_MAX_JSON . ' Byte).');
    $json = trim((string)preg_replace('/^```(?:json)?\s*|\s*```$/u', '', trim($json)));   // Grok setzt gern einen Code-Block drumherum
    $j = json_decode($json, true, 4);
    if (!is_array($j) || $j === [] || array_is_list($j)) throw new InvalidArgumentException('Kein gültiges JSON-Objekt { "schlüssel": "Text", … }.');
    return rz18_check($j);
}
function rz18_check(array $j): array {
    $out = []; $bad = [];
    foreach ($j as $k => $v) {
        if (!is_string($k) || !isset(RZ_18_KEYS[$k])) { $bad[] = (string)$k; continue; }
        if (!is_string($v)) throw new InvalidArgumentException('Schlüssel „' . $k . '“: nur Text erlaubt.');
        $t = rz_clean($v, RZ_MAX_TEXT + 1);
        if (mb_strlen($t) > RZ_MAX_TEXT) throw new InvalidArgumentException('Schlüssel „' . $k . '“: zu lang (höchstens ' . RZ_MAX_TEXT . ' Zeichen).');
        $out[$k] = $t;
    }
    if ($bad) throw new InvalidArgumentException('Unbekannte Schlüssel: ' . implode(', ', array_map(fn($b) => mb_substr($b, 0, 40), array_slice($bad, 0, 8))) . ' – erlaubt sind nur die festen Schlüssel aus der Vorlage.');
    if (!$out) throw new InvalidArgumentException('Keine Texte gefunden.');
    return $out;
}
/** 18+-Texte speichern (nur Besitzerin, Passwort + 2FA, kein Not-Aus): je betroffenem Satz eine neue Fassung → Meldung */
function rz18_save(?array $me, array $texts, array $in = []): string {
    rz18_guard($me, $in, 'Texte speichern');
    $texts = rz18_check($texts);
    $groups = [];
    foreach ($texts as $k => $t) { [$d, $b] = RZ_18_KEYS[$k]; $groups[$d . '|' . $b][$k] = $t; }
    $done = [];
    foreach ($groups as $g => $vals) {
        [$d, $b] = explode('|', $g);
        $items = rz18_items($d, $b);
        foreach ($items as &$it) if (array_key_exists($it['key'], $vals)) $it['text'] = $vals[$it['key']];
        unset($it);
        $v = rz_store($d, $b, $items, $me, 'Texte (JSON/Formular)');
        if ($v > 0) $done[] = RZ_DIENSTE[$d][1] . ' ' . RZ_BEREICHE[$b] . ' → Fassung ' . $v;
    }
    require_once __DIR__ . '/../core/logs.php';
    if ($done) log_record_nsfw('Regeln 18+: Texte gespeichert', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'detail' => implode(' · ', $done) . ' (' . count($texts) . ' Schlüssel)', 'level' => 'warn']);
    return $done ? '🔞 Gespeichert: ' . implode(' · ', $done) . '.' : 'Unverändert – keine neue Fassung.';
}

// ---------------------------------------------------------------- Zusammensetzen je Ziel

/**
 * Regeln eines Ziels: [['icon', 'titel', 'text', 'hint', 'key', 'quelle' => 'dienst/bereich'], …] ohne leere 18+-Texte; 18+-Ziele enden mit dem
 * Schutzsatz. Fail closed: ein jugendfreies Ziel mit einer 18+-Quelle (Programmierfehler) → leere Liste + Fehlerprotokoll. Not-Aus → 18+-Ziele leer.
 */
function rz_compose(string $ziel, bool $placeholders = false): array {
    if (!isset(RZ_ZIELE[$ziel])) throw new InvalidArgumentException('Unbekanntes Ziel.');
    [, $r18, $src] = RZ_ZIELE[$ziel];
    foreach ($src as [, $b]) if (!$r18 && $b !== 'sfw') { error_log('regeln: jugendfreies Ziel ' . $ziel . ' mit 18+-Quelle – nichts ausgegeben'); return []; }
    if ($r18 && rz_panic()) return [];
    $out = [];
    foreach ($src as [$d, $b]) {
        $items = $b === 'sfw' ? rz_set($d, $b)['items'] : rz18_items($d, $b);
        foreach ($items as $it) {
            if ($b !== 'sfw' && $ziel !== 'webseite18' && in_array($it['key'], RZ_18_NUR_WEBSEITE, true)) continue;
            if ($b !== 'sfw' && $it['text'] === '') { if (!$placeholders) continue; $it['text'] = rz18_placeholder($it['key']); $it['placeholder'] = true; }
            $out[] = $it + ['quelle' => $d . '/' . $b];
        }
    }
    if ($r18 && $out) $out[] = ['key' => 'schutz', 'icon' => '🛑', 'titel' => RZ_18_SCHUTZ_TITEL, 'text' => RZ_18_SCHUTZ, 'hint' => '', 'quelle' => 'code'];
    return $out;
}
/** eine Regel als eine Zeile (Titel: Text) */
function rz_line(array $it): string { return ($it['titel'] !== '' ? $it['titel'] . ': ' : '') . $it['text']; }
/** Mastodon: höchstens 300 Zeichen im Text – an einer Wortgrenze kürzen, der Rest geht vorn in den Hinweis */
function rz_split300(string $s): array {
    if (mb_strlen($s) <= RZ_MASTODON_MAX) return [$s, ''];
    $cut = mb_substr($s, 0, RZ_MASTODON_MAX - 1);
    $p = max((int)mb_strrpos($cut, '. '), (int)mb_strrpos($cut, ' '));
    if ($p < 150) $p = RZ_MASTODON_MAX - 1;
    return [rtrim(mb_substr($s, 0, $p)) . '…', '…' . ltrim(mb_substr($s, $p))];
}
/** Ausgabe für den Dienst (Form, die das Root-Script erwartet) */
function rz_payload(string $ziel, array $items): array {
    switch ($ziel) {
        case 'mastodon':
            $m300 = function (array $it): array { [$t, $rest] = rz_split300(rz_line($it)); return ['text' => $t, 'hint' => trim($rest . ($rest !== '' && $it['hint'] !== '' ? "\n" : '') . $it['hint'])]; };
            return array_map(function ($it) use ($m300) {
                $r = $m300($it);
                $tr = rz_mastodon_translations($it, $m300);   // nur aktuelle Übersetzungen (veraltete/fehlende → Mastodon zeigt den deutschen Text)
                if ($tr) $r['translations'] = $tr;
                return $r;
            }, $items);
        case 'pixelfed': case 'darkroom':
            return array_map(fn($it) => rz_line($it) . ($it['hint'] !== '' ? ' (' . $it['hint'] . ')' : ''), $items);
        default:
            $txt = []; $html = [];
            foreach ($items as $i => $it) {
                $txt[] = ($i + 1) . '. ' . ($it['icon'] !== '' ? $it['icon'] . ' ' : '') . rz_line($it) . ($it['hint'] !== '' ? ' (' . $it['hint'] . ')' : '');
                $html[] = '<li>' . ($it['titel'] !== '' ? '<strong>' . e(($it['icon'] !== '' ? $it['icon'] . ' ' : '') . $it['titel']) . '</strong>: ' : '') . nl2br(e($it['text']), false) . ($it['hint'] !== '' ? ' <em>(' . e($it['hint']) . ')</em>' : '') . '</li>';
            }
            $title = RZ_ZIELE[$ziel][1] ? '🔞 Regeln (18+)' : '📜 Regeln';
            return ['title' => $title, 'text' => $title . "\n\n" . implode("\n", $txt), 'html' => '<h3>' . e($title) . '</h3><ol>' . implode('', $html) . '</ol>'];
    }
}
/** Grenzprüfung je Ziel → [['fehler'|'hinweis', Text], …] (Fehler sperren das Verteilen) */
function rz_limits(string $ziel, array $items): array {
    $p = [];
    if (!$items) return [['fehler', RZ_ZIELE[$ziel][1] && rz_panic() ? 'Not-Aus: 18+-Regeln sind aus.' : 'Keine Regeln für dieses Ziel.']];
    if ($ziel === 'mastodon') {
        foreach ($items as $i => $it) { $n = mb_strlen(rz_line($it)); if ($n > RZ_MASTODON_MAX) $p[] = ['hinweis', 'Regel ' . ($i + 1) . ': ' . $n . ' Zeichen – Mastodon zeigt höchstens ' . RZ_MASTODON_MAX . ', der Rest steht im Hinweis.']; }
        $ntr = 0; foreach (rz_payload($ziel, $items) as $r) $ntr += count($r['translations'] ?? []);
        $p[] = ['hinweis', 'Übersetzungen (en/fr/ja): ' . $ntr . ' aktuelle gehen mit – veraltete oder fehlende nicht (dort zeigt GhostSocials den deutschen Text).'];
    } elseif ($ziel === 'pixelfed' || $ziel === 'darkroom') {
        $max = RZ_PIXELFED_MAX_RULES - ($ziel === 'darkroom' ? 3 : 1);   // Platz für den Hinweis zur Registrierung (+ Darkroom: 2 feste Schutzsätze des Servers)
        if (count($items) > $max) $p[] = ['fehler', count($items) . ' Regeln – hier höchstens ' . $max . ' (Pixelfed nimmt ' . RZ_PIXELFED_MAX_RULES . ', der Server hängt noch ' . ($ziel === 'darkroom' ? 'Hinweis + 2 Schutzsätze' : 'den Hinweis zur Registrierung') . ' an).'];
        foreach (rz_payload($ziel, $items) as $i => $s) {
            $n = mb_strlen($s);
            if ($n < RZ_PIXELFED_MIN || $n > RZ_PIXELFED_MAX) $p[] = ['fehler', 'Regel ' . ($i + 1) . ': ' . $n . ' Zeichen – Pixelfed nimmt ' . RZ_PIXELFED_MIN . '–' . RZ_PIXELFED_MAX . '.'];
        }
        $p[] = ['hinweis', 'Pixelfed zeigt nur Text (keine Übersetzungen, keine Hinweise) – Hinweise stehen in Klammern.'];
    } elseif ($ziel === 'matrix' || $ziel === 'matrix18') {
        $pl = rz_payload($ziel, $items);
        if (strlen($pl['text']) + strlen($pl['html']) > RZ_MATRIX_MAX) $p[] = ['fehler', 'Zu lang für eine GhostChat-Nachricht (höchstens ' . RZ_MATRIX_MAX . ' Byte).'];
    }
    return $p;
}
function rz_has_error(array $limits): bool { foreach ($limits as [$k]) if ($k === 'fehler') return true; return false; }
/** Prüfsumme des Inhalts eines Ziels (Stand „aktuell/veraltet“) */
function rz_hash(string $ziel, ?array $items = null): string {
    $items ??= rz_compose($ziel);
    return hash('sha256', $ziel . "\n" . json_encode(rz_payload($ziel, $items), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
/** Export für das Root-Script (tools/regeln.php export ZIEL) – nur verteilbare Ziele; enthält nie Platzhalter */
function rz_export(string $ziel): array {
    if (!isset(RZ_AGENT_ARGS[$ziel])) throw new InvalidArgumentException('Ziel wird nicht über den Server verteilt.');
    $items = rz_compose($ziel);
    $lim = rz_limits($ziel, $items);
    $r18 = RZ_ZIELE[$ziel][1];
    return ['v' => 1, 'ziel' => $ziel, 'r18' => $r18, 'ok' => !rz_has_error($lim), 'fehler' => array_values(array_map(fn($x) => $x[1], array_filter($lim, fn($x) => $x[0] === 'fehler'))),
        'hash' => rz_hash($ziel, $items), 'stand' => date('d.m.Y', rz_last_change($ziel) ?: rz_now()), 'rules' => rz_has_error($lim) ? [] : rz_payload($ziel, $items)];
}
/** letzte Änderung (Zeitpunkt) der Quellen eines Ziels */
function rz_last_change(string $ziel): int {
    $t = 0;
    foreach (RZ_ZIELE[$ziel][2] as [$d, $b]) $t = max($t, rz_set($d, $b)['created']);
    return $t;
}

// ---------------------------------------------------------------- Verteilen + Stand

function rz_dist_put(string $ziel, string $hash, string $status, string $meldung = ''): void {
    $db = site_db();
    $db->prepare('DELETE FROM rules_dist WHERE ziel = ?')->execute([$ziel]);
    $db->prepare('INSERT INTO rules_dist (ziel, hash, status, meldung, updated) VALUES (?, ?, ?, ?, ?)')->execute([$ziel, $hash, $status, mb_substr($meldung, 0, 300), rz_now()]);
}
function rz_dist_get(string $ziel): ?array {
    $st = site_db()->prepare('SELECT * FROM rules_dist WHERE ziel = ?'); $st->execute([$ziel]);
    $r = $st->fetch(PDO::FETCH_ASSOC); $st->closeCursor();
    return $r ?: null;
}
/** Stand eines Ziels: ['state' => aktuell|veraltet|nie|fehler|angefragt, 'text' => …] */
function rz_dist_state(string $ziel): array {
    $d = rz_dist_get($ziel);
    $cur = rz_hash($ziel);
    $chg = rz_last_change($ziel);
    if (!$d) return ['state' => 'nie', 'text' => in_array($ziel, ['discord', 'discord18'], true) ? 'noch nicht vom GhostBot abgeholt' : 'noch nie verteilt'];
    $when = date('d.m.Y H:i', (int)$d['updated']);
    if ($d['status'] === 'fehler') return ['state' => 'fehler', 'text' => 'Fehler am ' . $when . ($d['meldung'] !== '' ? ': ' . $d['meldung'] : '')];
    if ($d['status'] === 'angefragt') return ['state' => 'angefragt', 'text' => 'Auftrag gegeben am ' . $when . ' – wartet auf den Server'];
    if (hash_equals((string)$d['hash'], $cur)) return ['state' => 'aktuell', 'text' => 'aktuell (seit ' . $when . ')'];
    return ['state' => 'veraltet', 'text' => 'veraltet seit ' . ($chg ? date('d.m.Y H:i', $chg) : $when) . ' – zuletzt verteilt ' . $when];
}
/** Verteilen anfragen: Auftrag „regeln“ an den Root-Agent (Argument = nur der Zielname) → Meldung */
function rz_dist_request(?array $me, string $ziel, array $in = []): string {
    if (!isset(RZ_AGENT_ARGS[$ziel])) throw new InvalidArgumentException('Dieses Ziel wird nicht über den Server verteilt.');
    if (RZ_ZIELE[$ziel][1]) rz18_guard($me, $in, 'verteilen');
    elseif (!rz_may_sfw($me)) throw new InvalidArgumentException('Dafür fehlt das Recht „📜 Regeln“ (rules.manage).');
    $items = rz_compose($ziel);
    $lim = rz_limits($ziel, $items);
    if (rz_has_error($lim)) throw new InvalidArgumentException('Nicht verteilt – zuerst beheben: ' . implode(' · ', array_map(fn($x) => $x[1], array_filter($lim, fn($x) => $x[0] === 'fehler'))));
    if (!function_exists('sv_request')) require_once __DIR__ . '/../admin/server_tab.php';
    $msg = sv_request('regeln', RZ_AGENT_ARGS[$ziel], (string)($in['otp'] ?? ''));   // als angemeldete Person (nie $as: das wäre die Admin-App)
    rz_dist_put($ziel, rz_hash($ziel, $items), 'angefragt');
    if (RZ_ZIELE[$ziel][1]) { require_once __DIR__ . '/../core/logs.php'; log_record_nsfw('Regeln 18+: verteilen angefragt', ['actor_id' => (int)$me['id'], 'actor' => (string)$me['username'], 'target' => $ziel, 'level' => 'info']); }
    else audit('Regeln: verteilen', RZ_ZIELE[$ziel][0], 'info', $me);
    return $msg;
}
/** Rückmeldung des Root-Scripts (tools/regeln.php gemeldet ZIEL HASH ok|same|fehler) */
function rz_dist_report(string $ziel, string $hash, string $status, string $meldung = ''): void {
    if (!isset(RZ_AGENT_ARGS[$ziel]) || !preg_match('/^[0-9a-f]{64}$/', $hash) || !in_array($status, ['ok', 'same', 'fehler'], true)) throw new InvalidArgumentException('Ungültige Rückmeldung.');
    rz_dist_put($ziel, $hash, $status === 'fehler' ? 'fehler' : 'ok', rz_clean($meldung, 300, false));
}
/** GhostBot (siteapi „rules.get“): jugendfrei immer; 18+ nur mit adult_ok === true (Kanal mit Altersgrenze, prüft der Bot) UND ohne Not-Aus */
function rz_for_bot(array $in): array {
    // optionale Sprache (de|en|fr|ja, Region wird abgeschnitten, andere Sprachen → de); Unsinn → Fehler ohne Inhalt
    $lang = rz_lang_norm($in['lang'] ?? null);
    if ($lang === null) return ['ok' => false, 'error' => 'sprache_unbekannt', 'code' => 'sprache_unbekannt', 'sprachen' => array_keys(RZ_SPRACHEN), 'rules' => []];
    if (array_key_exists('dienst', $in) && $in['dienst'] !== null && $in['dienst'] !== '') return rz_for_bot_dienst($in, $lang);
    $want18 = ($in['bereich'] ?? 'sfw') === '18';
    if ($want18 && (($in['adult_ok'] ?? false) !== true || rz_panic())) return ['ok' => false, 'error' => '18+-Regeln nur für Kanäle mit Altersgrenze und ohne Not-Aus.', 'rules' => []];
    $ziel = $want18 ? 'discord18' : 'discord';
    $items = rz_compose($ziel);
    $hash = rz_hash($ziel, $items);
    try { rz_dist_put($ziel, $hash, 'ok', 'vom GhostBot abgeholt'); } catch (Throwable $e) { /* Stand ist nur Anzeige */ }
    if ($lang !== 'de') { $items = rz_compose_lang($ziel, $lang); $hash = hash('sha256', $ziel . '|' . $lang . "\n" . json_encode(rz_bot_rules($items), JSON_UNESCAPED_UNICODE)); }
    return ['ok' => true, 'bereich' => $want18 ? '18' : 'sfw', 'lang' => $lang, 'hash' => $hash, 'stand' => date('Y-m-d', rz_last_change($ziel) ?: rz_now()), 'rules' => rz_bot_rules($items)];
}
/** Regeln in der Form für den GhostBot; lang = Sprache des Textes (de, wenn die Übersetzung fehlt) */
function rz_bot_rules(array $items): array {
    return array_map(fn($it) => ['icon' => $it['icon'], 'title' => $it['titel'], 'text' => $it['text'], 'hint' => $it['hint'], 'lang' => (string)($it['lang'] ?? 'de')], $items);
}
/**
 * GhostBot /regeln <Dienst> (siteapi „rules.get“ mit Parameter dienst): NUR jugendfreie Dienste aus fester Liste (RZ_SFW_DIENSTE); alles andere
 * (auch GhostStrip/18+-Dienste, auch mit adult_ok) → Fehler dienst_unbekannt, nie Inhalt. bereich=18 zusammen mit dienst wird abgelehnt.
 * Antwort wie sonst plus dienst + url (absolut, regeln.php#dienst). Der Not-Aus ändert den jugendfreien Satz nicht.
 */
function rz_for_bot_dienst(array $in, string $lang = 'de'): array {
    $d = is_string($in['dienst']) ? strtolower(trim($in['dienst'])) : '';
    if ($d === '' || !in_array($d, RZ_SFW_DIENSTE, true) || ($in['bereich'] ?? 'sfw') !== 'sfw')
        return ['ok' => false, 'error' => 'dienst_unbekannt', 'code' => 'dienst_unbekannt', 'dienste' => RZ_SFW_DIENSTE, 'rules' => []];
    $items = isset(RZ_ZIELE[$d]) && !RZ_ZIELE[$d][1] ? rz_compose_lang($d, $lang) : rz_tr_apply(rz_set($d, 'sfw')['items'], $d, 'sfw', $lang);
    $items = array_values(array_filter($items, fn($it) => ($it['quelle'] ?? 'x/sfw') !== '' && !str_ends_with((string)($it['quelle'] ?? 'x/sfw'), '/18') && !str_ends_with((string)($it['quelle'] ?? ''), '/18pp')));
    $base = rtrim(trim((string)setting('site_url', '')), '/');
    return ['ok' => true, 'bereich' => 'sfw', 'dienst' => $d, 'lang' => $lang, 'name' => RZ_DIENSTE[$d][1], 'url' => $base . '/regeln.php#' . $d,
        'hash' => hash('sha256', json_encode($items, JSON_UNESCAPED_UNICODE)),
        'stand' => date('Y-m-d', ($d === 'webseite' || $d === 'allgemein' ? rz_last_change('webseite') : rz_set($d, 'sfw')['created']) ?: rz_now()),
        'rules' => rz_bot_rules($items)];
}
/** Argument des Auftrags „regeln“ gültig? (gleiche Liste: Agent rz_parse, Root-Script rz_cmd) */
function rz_arg_ok(string $arg): bool { return in_array($arg, RZ_AGENT_ARGS, true); }
/** 🔞 18+-Ziel? (darkroom, matrix 18) – nur die Besitzerin, der Agent nimmt es nur von RootAdmin/Besitzerin an */
function rz_arg_is18(string $arg): bool { $z = array_search($arg, RZ_AGENT_ARGS, true); return $z === false || RZ_ZIELE[$z][1]; }
