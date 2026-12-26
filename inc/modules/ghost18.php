<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * 🔞 Ghost18 – Grundgerüst (Etappe E0, Plan: privates Repo admintools: docs/ghost18/) – eigene Umsetzung.
 *
 * Namen (Besitzerin 2026-12-18): Systemname G18_SYS („Ghost18“) überall außerhalb des Tors (Pfade, Rechte, Tabellen, Menüs, Suche, Startseite,
 * OG/Social, README). Anzeigename G18_DISPLAY nur in HTML, das NACH g18_gate() entsteht (g18_render_shell). Alle neutralen Seiten
 * (g18_render_neutral, g18_render_optin) nennen nur „Ghost18“ bzw. „18+ ***“ – ein Test sucht den Anzeigenamen in allen Ausgaben ohne Tor.
 *
 * EIN Tor: g18_gate() – alles 18+ dieser Funktion geht da durch (Seite g18.php, später g18api.php, jede Aktion, jede Anfrage neu, fail closed).
 *   g18_gate_base()  Konto + Sitzung: angemeldet, keine Vorschau, aktiv, nicht abgelaufen/gebannt, kein Dienst-/Bot-Konto, keine Wartung,
 *                    Not-Aus (gilt für alle außer der Besitzerin – Klarstellung Lead/Besitzerin 2026-12-18), Recht ghost18.use (nie allein),
 *                    Verified 18+ über botsso_verified18 (die EINE 18+-Prüfung: Nexus oder manuelle Freigabe der Besitzerin, NSFW-Schalter,
 *                    Ein-Klick-Privat), Passwortwechsel fällig, Sicherheitsstufe dieser Anmeldung, zweiter Faktor dieser Anmeldung
 *                    (2FA wie beim Darkroom ODER das eigene, nicht entzogene GhostVPN-Gerät), Sitzung der Webseite (kein API-/Bot-/CLI-Zugang).
 *   g18_gate()       + bewusster Opt-in „Ghost18 einschalten“ mit Volljährigkeits-Bestätigung (Standard aus).
 *   g18_feature_reason() + Einwilligung je Funktion (g18_consent) vor der ersten Nutzung. Status, Regeln, Daten, Zentrale, Grenzen und
 *                    Sicherheit brauchen keine Einwilligung; Ausschalten und Widerrufen gehen immer (Schutz steigt).
 *
 * E1 Übersicht & Zentrale: g18_overview_html / g18_zentrale_html – nur eigene Daten; weitere 🔞-Bereiche (Medien, GhostStrip, Darkroom, Chat,
 *                    Regeln) nur, wenn deren EIGENES Tor offen ist (g18_more_areas, g18_rules_open) – nie umgangen, Zielseiten prüfen selbst erneut.
 *
 * Speicher (Migration 20, inc/core/site.php): g18_optin, g18_consent – Schlüssel ist das Webseiten-Konto (user_id), weil Verified 18+ seit
 * 2026-12-18 auch ohne Nexus/VRChat am Webseiten-Konto hängen kann (inc/modules/age18acc.php). Abweichung vom Plan (dort VRChat-ID) – bewusst.
 *
 * Fließtexte im Bereich schreibt die Besitzerin mit Grok (CLAUDE.md „Texte für 18+-Bereiche“): feste Schlüssel G18_TEXT_KEYS, sichtbare
 * Platzhalter, „Texte bearbeiten → JSON einfügen“ nur für die Besitzerin (Passwort + 2FA bzw. eigenes GhostVPN-Gerät über
 * adult_stepup_require), Bereinigung wie inc/modules/nsfwstart.php (nsfw_start_clean), Schutzsätze hängt der Code an. Auftrag: g18_text_prompt()
 * Dritte Fassung „de Sexuel“ (sex): nur hinter dem Tor wählbar (g18_tlang_*), Auftrag g18_text_prompt_sex(), Sicherheitstexte gesperrt (G18_TEXT_SEX_LOCKED).
 * (Anleitung: privates Repo admintools: docs/ghost18/).
 */
require_once __DIR__ . '/../core/brand.php';
require_once __DIR__ . '/nexusacct.php';
require_once __DIR__ . '/age18acc.php';
require_once __DIR__ . '/botsso.php';
require_once __DIR__ . '/darkroom.php';      // dr_2fa_reason: dieselbe Zwei-Faktor-Prüfung wie beim Darkroom
require_once __DIR__ . '/nsfwstart.php';     // nsfw_start_clean: dieselbe Text-Bereinigung wie die Startansicht der 18+-Galerie
require_once __DIR__ . '/adult94.php';       // A94_PRIVATE_ON_ACT: Ein-Klick-Privat (daten18.php)

const G18_SYS = 'Ghost18';
const G18_IMG = 'z2';
const G18_DISPLAY = 'GhostSex';
const G18_PERM = 'ghost18.use';
const G18_DEVICE_WEB = 'web';
const G18_TEXT_SETTING = 'g18_texts_json';

/**
 * Bereiche der Seitenleiste: Schlüssel => [Gruppe, Symbol, Name, Art, Etappe]
 * Art: home (Übersicht) · feature (braucht Einwilligung) · safe (Sicherheit/Status – ohne Einwilligung) · link (eigene Seite außerhalb) · app (nur VRC Nexus)
 */
const G18_GROUPS = ['start' => ['🏠', ''], 'toys' => ['🎮', 'Spielzeug'], 'profile' => ['🪪', 'Profil & Inhalte'], 'safety' => ['🛡', 'Sicherheit & Fürsorge'],
    'more' => ['🔞', 'Mehr 18+']];   // „Mehr 18+“: nur Bereiche mit EIGENEM Tor, die für diese Person gerade offen sind (g18_more_areas)
const G18_SECTIONS = [
    'overview'   => ['start',   '🏠', 'Übersicht',            'home',    'E1'],
    'toys'       => ['toys',    '🎮', 'Spielzeug',            'feature', 'E4'],
    'lust'       => ['toys',    '🔥', 'Lust',           'feature', 'E4'],
    'labor'      => ['toys',    '🧪', 'Labor',                'feature', 'E4'],
    'editor'     => ['toys',    '🎛', 'Editoren',             'feature', 'E4'],
    'kreativ'    => ['toys',    '🧰', 'Kreativ',              'feature', 'E4'],
    'extras'     => ['toys',    '✨', 'Extras',               'feature', 'E4'],
    'spiel'      => ['toys',    '🎲', 'Spielereien',          'feature', 'E4'],
    'remote'     => ['toys',    '🌐', 'Fernsteuerung',        'feature', 'E5'],
    'profil'     => ['profile', '🪪', 'Ghost18Profil',        'feature', 'E3'],
    'sammlung'   => ['profile', '🗂', 'Sammlung',             'feature', 'E3'],
    'fantasie'   => ['profile', '🎭', 'Fantasien',            'feature', 'E2'],
    'paar'       => ['profile', '💞', 'Paar-Profil',          'feature', 'E3'],
    'vorlagen'   => ['profile', '📚', 'Vorlagen',             'feature', 'E3'],
    'beitraege'  => ['profile', '🗞', 'Beiträge',             'feature', 'X3'],   // inc/modules/ghost18feed.php, sichtbar nur mit g18f_visible()
    'zentrale'   => ['safety',  '🧭', '18+-Zentrale',         'safe',    'E1'],
    'grenzen'    => ['safety',  '🛡', 'Grenzen & Sicherheit', 'safe',    'E2'],
    'vertrauen'  => ['safety',  '💗', 'Vertrauen & Fürsorge', 'feature', 'E2'],
    'sicherheit' => ['safety',  '🔐', 'Sicherheit',           'safe',    'E2'],
    'regeln'     => ['safety',  '📜', 'Regeln',               'link',    'regeln18.php'],
    'daten'      => ['safety',  '🔒', 'Daten & Privat',       'link',    'daten18.php'],
];

/**
 * Seiten (Schlüssel-Gruppen) des Texteditors: Gruppe => [Name, Beschreibung de, Beschreibung en]. Der Editor zeigt und beauftragt je Gruppe
 * (oder alle); das JSON bleibt flach {"de":{schlüssel:…},"en":{…}} – Schlüssel sind über alle Gruppen eindeutig, Speichern mischt in den Bestand.
 */
const G18_TEXT_GROUPS = [
    'overview' => ['Übersicht', 'Startseite des Bereichs: Begrüßung, Status, Ein-Klick-Privat und Not-Aus, Schnellwege',
                   'start page of the area: welcome, status, one-click private and emergency stop, shortcuts'],
    'zentrale' => ['18+-Zentrale', 'Zentrale für die Person selbst: führt zu Regeln, eigenen Daten und weiteren 18+-Bereichen der Webseite – jeder mit eigenem Zugang',
                   'hub for the person themselves: leads to rules, own data and further 18+ areas of the website – each with its own access check'],
    'consent'  => ['Einwilligungen', 'Einwilligungs-Karte vor der ersten Nutzung einer Funktion', 'consent card before a feature is used for the first time'],
    'common'   => ['Allgemein', 'Texte auf allen Seiten des Bereichs', 'texts on every page of the area'],
    'tresor'   => ['Tresor', 'verschlüsselter Tresor (nur im Browser entschlüsselt): Grenzen, Fantasien, Sperrliste, Vertrauen & Fürsorge',
                   'encrypted vault (decrypted only in the browser): limits, fantasies, block list, trust & care'],
    'fern'     => ['Fernsteuerung', 'Seite Fernsteuerung (E5): Spielzeug von Browser zu Browser – empfangen, freigeben, steuern, Partner-Links der App',
                   'remote control page (E5): toys from browser to browser – receive, grant, control, app partner links'],
    'spielzeug' => ['Spielzeug', 'Spielzeug im Browser (E4): Seiten Spielzeug, Spielereien, Labor, Editoren, Extras, Kreativ – jeweils ein kurzer Einleitungstext',
                   'toys in the browser (E4): pages toys, games, lab, editors, extras, creative – one short intro each'],
    'beitraege' => ['Beiträge', 'gemeinsame Ansicht der Beiträge, die Erwachsene selbst freigegeben haben (GhostStrip, 18+-Beiträge der Community und GhostSocials): Bilder erst nach Klick, Freigaben, Melden',
                    'shared view of posts adults have released themselves (GhostStrip, 18+ community posts): images only after a click, sharing permissions, reporting'],
    'profil'   => ['Profil & Inhalte', 'Ghost18Profil mit Kink-Liste (Stufe, Rolle, wer es sieht), Abgleich mit bekannten Personen, Sammlung, Paar-Profil, Vorlagen',
                   'Ghost18 profile with kink list (level, role, who sees it), match with people you know, collection, couple profile, templates'],
];
/** Schlüssel → [Art (title|line|footer|block), Beschreibung de, en, Gruppe (G18_TEXT_GROUPS)] – feste Schlüssel für den Textgenerator */
const G18_TEXT_KEYS = [
    'title'            => ['title',  'Überschrift der Übersicht', 'overview heading', 'overview'],
    'intro'            => ['block',  'Einleitung der Übersicht, 2–4 Sätze', 'overview intro, 2–4 sentences', 'overview'],
    'overview_hint'    => ['line',   'Hinweis: der Bereich wächst Schritt für Schritt', 'hint: the area grows step by step', 'overview'],
    'status_hint'      => ['line',   'Satz zur Status-Karte (was die Häkchen bedeuten)', 'sentence for the status card (what the ticks mean)', 'overview'],
    'private_hint'     => ['line',   'Satz zur Karte Privat & Not-Aus', 'sentence for the private & emergency stop card', 'overview'],
    'quick_hint'       => ['line',   'Satz zu den Schnellwegen', 'sentence for the shortcuts', 'overview'],
    'zentrale_title'   => ['title',  'Überschrift der Zentrale', 'hub heading', 'zentrale'],
    'zentrale_intro'   => ['block',  'Einleitung der Zentrale, 2–3 Sätze', 'hub intro, 2–3 sentences', 'zentrale'],
    'zentrale_rules'   => ['line',   'Karte Regeln: ein Satz', 'rules card: one sentence', 'zentrale'],
    'zentrale_data'    => ['line',   'Karte Daten & Privat: ein Satz (Export, Löschen, Ein-Klick-Privat)', 'data & private card: one sentence (export, delete, one-click private)', 'zentrale'],
    'zentrale_media'   => ['line',   'Karte Medien: ein Satz', 'media card: one sentence', 'zentrale'],
    'zentrale_strip'   => ['line',   'Karte GhostStrip-Beiträge: ein Satz', 'GhostStrip posts card: one sentence', 'zentrale'],
    'zentrale_darkroom' => ['line',  'Karte GhostStrip (Darkroom): ein Satz', 'GhostStrip (darkroom) card: one sentence', 'zentrale'],
    'zentrale_chat'    => ['line',   'Karte GhostStrip Chat: ein Satz', 'GhostStrip chat card: one sentence', 'zentrale'],
    'zentrale_empty'   => ['line',   'Hinweis, wenn gerade kein weiterer Bereich offen ist', 'hint when no further area is open right now', 'zentrale'],
    'consent_intro'    => ['line',   'Einleitung jeder Einwilligungs-Karte', 'intro of every consent card', 'consent'],
    'consent_toys'     => ['line',   'Einwilligung: Spielzeug', 'consent: toys', 'consent'],
    'consent_lust'     => ['line',   'Einwilligung: Lust', 'consent: arousal', 'consent'],
    'consent_labor'    => ['line',   'Einwilligung: Labor (Muster)', 'consent: lab (patterns)', 'consent'],
    'consent_editor'   => ['line',   'Einwilligung: Editoren', 'consent: editors', 'consent'],
    'consent_kreativ'  => ['line',   'Einwilligung: Kreativ', 'consent: creative', 'consent'],
    'consent_extras'   => ['line',   'Einwilligung: Extras', 'consent: extras', 'consent'],
    'consent_spiel'    => ['line',   'Einwilligung: Spielereien', 'consent: games', 'consent'],
    'consent_remote'   => ['line',   'Einwilligung: Fernsteuerung', 'consent: remote control', 'consent'],
    'consent_profil'   => ['line',   'Einwilligung: Ghost18Profil', 'consent: Ghost18 profile', 'consent'],
    'consent_sammlung' => ['line',   'Einwilligung: Sammlung', 'consent: collection', 'consent'],
    'consent_fantasie' => ['line',   'Einwilligung: Fantasien', 'consent: fantasies', 'consent'],
    'consent_paar'     => ['line',   'Einwilligung: Paar-Profil', 'consent: couple profile', 'consent'],
    'consent_vorlagen' => ['line',   'Einwilligung: Vorlagen', 'consent: templates', 'consent'],
    'consent_vertrauen' => ['line',  'Einwilligung: Vertrauen & Fürsorge', 'consent: trust & care', 'consent'],
    'soon_hint'        => ['line',   'Text für Bereiche, die noch gebaut werden', 'text for areas still being built', 'common'],
    'footer'           => ['footer', 'Sicherheits-Fußzeile', 'safety footer', 'common'],
    'vault_intro'      => ['block',  'Einleitung des Tresors, 2–3 Sätze (nur du kannst ihn öffnen)', 'vault intro, 2–3 sentences (only you can open it)', 'tresor'],
    'vault_limits'     => ['line',   'Karte Grenzen: ein Satz', 'limits card: one sentence', 'tresor'],
    'vault_fantasy'    => ['line',   'Karte Fantasien: ein Satz', 'fantasies card: one sentence', 'tresor'],
    'vault_block'      => ['line',   'Karte Sperrliste: ein Satz', 'block list card: one sentence', 'tresor'],
    'vault_trust'      => ['line',   'Karte Vertrauen & Fürsorge: ein Satz', 'trust & care card: one sentence', 'tresor'],
    'vault_manage'     => ['line',   'Karte Tresor verwalten (Export, Löschen): ein Satz', 'manage vault card (export, delete): one sentence', 'tresor'],
    // E4 Spielzeug im Browser (inc/modules/ghost18toys.php)
    'toys_hint_toys'   => ['block',  'Seite Spielzeug: Einleitung, 1–3 Sätze (Geräte über Intiface verbinden)', 'toys page: intro, 1–3 sentences (connect devices via Intiface)', 'spielzeug'],
    'toys_hint_spiel'  => ['block',  'Seite Spielereien: Einleitung, 1–3 Sätze (Muster-Knöpfe, Würfel, Roulette, Edging-Spiel)', 'games page: intro, 1–3 sentences (pattern buttons, dice, roulette, edging game)', 'spielzeug'],
    'toys_hint_labor'  => ['block',  'Seite Labor: Einleitung, 1–3 Sätze (Zeitleisten-Muster, Muster-Mixer)', 'lab page: intro, 1–3 sentences (timeline patterns, pattern mixer)', 'spielzeug'],
    'toys_hint_editor' => ['block',  'Seite Editoren: Einleitung, 1–3 Sätze (Muster zeichnen und erzeugen)', 'editors page: intro, 1–3 sentences (draw and generate patterns)', 'spielzeug'],
    'toys_hint_extras' => ['block',  'Seite Extras: Einleitung, 1–3 Sätze (Funscript-Datei abspielen, eigene Aufnahme)', 'extras page: intro, 1–3 sentences (play a funscript file, own recording)', 'spielzeug'],
    'toys_hint_kreativ' => ['block', 'Seite Kreativ: Einleitung, 1–3 Sätze (Test-Modus ohne Gerät, Packs, Geräte-Liste)', 'creative page: intro, 1–3 sentences (test mode without device, packs, device list)', 'spielzeug'],
    'toys_stop_hint'   => ['line',   'Satz zur Steuerleiste mit ALLES STOPPEN', 'sentence for the control bar with STOP EVERYTHING', 'spielzeug'],
    'vault_toys'       => ['line',   'Karte eigene Muster im Tresor: ein Satz', 'own patterns in the vault card: one sentence', 'spielzeug'],
    'zentrale_telegram' => ['line',  'Zentrale, Karte Telegram 18+: ein Satz (Beitritt nur mit Freischaltung über die Webseite)', 'hub, Telegram 18+ card: one sentence (joining only with an unlock on the website)', 'zentrale'],
    'zentrale_toys'    => ['line',   'Zentrale, Karte Spielzeug-Grenze: ein Satz', 'hub, toy limit card: one sentence', 'spielzeug'],
    'profil_intro'     => ['block',  'Einleitung des Ghost18Profils, 2–3 Sätze', 'Ghost18 profile intro, 2–3 sentences', 'profil'],
    'kinks_intro'      => ['line',   'Karte Kinks: was Stufe und Rolle bedeuten, ein Satz', 'kinks card: what level and role mean, one sentence', 'profil'],
    'kinks_vis_hint'   => ['line',   'Hinweis zur Sichtbarkeit je Eintrag (nur ich, nur Abgleich, Freunde, Paar)', 'hint on visibility per entry (only me, match only, friends, couple)', 'profil'],
    'match_hint'       => ['line',   'Karte Abgleich: nur mit Personen, die du kennst, beide müssen zustimmen', 'match card: only with people you know, both must agree', 'profil'],
    'fields_hint'      => ['line',   'Karte Feld-Freigabe: wer welches Profilfeld sieht', 'field release card: who sees which profile field', 'profil'],
    'peers_hint'       => ['line',   'Karte Personen: Freunde und Paar, mit denen du teilen kannst', 'people card: friends and couple you can share with', 'profil'],
    'pp_hint'          => ['line',   'Hinweis zur Stufe 18++ (zusätzliche Kategorien, Antrag bei der Besitzerin)', 'hint on the 18++ level (extra categories, request to the owner)', 'profil'],
    'vault_collection' => ['line',   'Karte Sammlung: ein Satz (nur Links, verschlüsselt)', 'collection card: one sentence (links only, encrypted)', 'profil'],
    'paar_intro'       => ['block',  'Einleitung Paar-Profil, 2–3 Sätze', 'couple profile intro, 2–3 sentences', 'profil'],
    'vorlagen_intro'   => ['block',  'Einleitung Vorlagen, 2–3 Sätze', 'templates intro, 2–3 sentences', 'profil'],
    'remote_hint'      => ['block',  'Seite Fernsteuerung: Einleitung, 1–3 Sätze (nur freigegebene Personen, eigene Grenze)', 'remote control page: intro, 1–3 sentences (only granted people, own limit)', 'fern'],
    'remote_recv_hint' => ['line',   'Karte Empfangen: ein Satz', 'receive card: one sentence', 'fern'],
    'remote_grant_hint' => ['line',  'Karte „Wer darf mich steuern“: ein Satz (Paar oder Vertrauensliste, Dauer, Obergrenze)', '“who may control me” card: one sentence (couple or trust list, duration, cap)', 'fern'],
    'remote_ctl_hint'  => ['line',   'Karte „Ich steuere“: ein Satz (Einladung annehmen, achtsam steuern)', '“I control” card: one sentence (accept invitation, control mindfully)', 'fern'],
    'remote_app_hint'  => ['line',   'Karte Partner-Links der App: ein Satz', 'app partner links card: one sentence', 'fern'],
    // gemeinsame Ansicht der freigegebenen Beiträge (inc/modules/ghost18feed.php)
    'beitraege_title'       => ['title', 'Überschrift der Ansicht Beiträge', 'heading of the posts view', 'beitraege'],
    'beitraege_intro'       => ['block', 'Karte Hinweis & Regeln: was hier erscheint, 2–3 Sätze', 'notice & rules card: what appears here, 2–3 sentences', 'beitraege'],
    'beitraege_optin_hint'  => ['line',  'Karte Meine Freigaben: freiwillig, je Quelle einzeln, jederzeit zurücknehmbar', 'my sharing card: voluntary, per source, can be withdrawn at any time', 'beitraege'],
    'beitraege_empty'       => ['line',  'Hinweis, wenn es keine Beiträge gibt', 'hint when there are no posts', 'beitraege'],
    'beitraege_report_hint' => ['line',  'wann und wie man einen Beitrag meldet, ein Satz', 'when and how to report a post, one sentence', 'beitraege'],
    'consent_beitraege'     => ['line',  'Einwilligung: Beiträge anderer Erwachsener ansehen', 'consent: viewing posts of other adults', 'beitraege'],
];
const G18_TEXT_MAX = ['title' => 80, 'line' => 200, 'footer' => 400, 'block' => 800];
/**
 * Textfassungen: de (Standard), en, sex = „de Sexuel“ (Besitzerin 2026-12-19: frechere, versaute deutsche Fassung für Kinkys – nur hinter dem Tor).
 * „sex“ ist keine eigene Sprache der Webseite: sie ersetzt nur die deutsche Fassung, und nur für Personen, die sie im Sprachmenü der
 * Ghost18-Seiten gewählt haben (serverseitig je Konto: user_kv G18_TLANG_PREF – nie Cookie/localStorage, nie in site-dict.js oder assets/i18n).
 * Fehlt ein Text in „sex“, gilt die normale deutsche Fassung. Gesperrte Schlüssel (G18_TEXT_SEX_LOCKED) bleiben IMMER die klare deutsche Fassung.
 */
const G18_TEXT_LANGS = ['de', 'en', 'sex'];
const G18_TEXT_SHOWN = ['de', 'en'];   // Fassungen als <span> im HTML (Deutsch/Englisch nach der Sprachwahl der Seite) – „sex“ füllt die deutsche Spanne
const G18_TLANG_PREF = 'g18_tlang';    // user_kv: 'sex' = „de Sexuel“ gewählt; sonst nicht vorhanden (= normales Deutsch)
const G18_TLANG_LABEL = 'de Sexuel';   // Anzeigename im Sprachmenü – nur in HTML hinter dem Tor
/**
 * Sicherheitsrelevante Texte – in „de Sexuel“ NIE überschreibbar (Panik, Not-Aus, Ein-Klick-Privat, Safeword, Stopp/ALLES STOPPEN, jede Einwilligung,
 * Grenzen, Sperrliste, Fürsorge, Sichtbarkeit/Freigabe, Daten löschen, Regeln, Tresor-Sperre/Passwort). Fehler- und Tor-Meldungen stehen fest im Code
 * und sind ohnehin nie bearbeitbar. Neue consent_*-Schlüssel und neue Schutzsatz-Schlüssel (G18_TEXT_CORE) gelten zusätzlich immer als gesperrt
 * (g18_text_sex_ok) – ein Test prüft, dass sie auch hier stehen.
 */
const G18_TEXT_SEX_LOCKED = [
    'consent_intro', 'consent_toys', 'consent_lust', 'consent_labor', 'consent_editor', 'consent_kreativ', 'consent_extras', 'consent_spiel', 'consent_remote',
    'consent_profil', 'consent_sammlung', 'consent_fantasie', 'consent_paar', 'consent_vorlagen', 'consent_vertrauen',
    'footer', 'private_hint', 'status_hint', 'toys_stop_hint', 'zentrale_toys', 'zentrale_telegram', 'zentrale_intro', 'zentrale_rules', 'zentrale_data',
    'vault_intro', 'vault_limits', 'vault_block', 'vault_trust', 'vault_manage',
    'kinks_vis_hint', 'match_hint', 'fields_hint', 'pp_hint', 'peers_hint',   // peers_hint: mit wem geteilt werden kann (Sichtbarkeit)
    'remote_hint', 'remote_recv_hint', 'remote_grant_hint', 'remote_ctl_hint', 'remote_app_hint',   // remote_app_hint: Partner-Links = Fernsteuer-Freigabe über die App
    'consent_beitraege', 'beitraege_intro', 'beitraege_optin_hint', 'beitraege_report_hint',
];
/** feste Schutzsätze (nicht abschaltbar) – vom Code angehängt, nie Teil des bearbeitbaren Texts */
const G18_TEXT_CORE = [
    'footer'        => ['de' => 'Panik schaltet alles ab. Inhalte mit Minderjährigen, ohne Einwilligung, mit Tieren oder Illegales sind ausnahmslos verboten und werden gesperrt.',
                        'en' => 'Panic switches everything off. Content involving minors, without consent, involving animals or anything illegal is strictly forbidden and gets blocked.'],
    'consent_intro' => ['de' => 'Du kannst jede Einwilligung jederzeit widerrufen – Stopp, Safeword und Panik gehen immer.',
                        'en' => 'You can withdraw any consent at any time – stop, safeword and panic always work.'],
    'private_hint'  => ['de' => 'Ein-Klick-Privat schaltet 18+ sofort ab – auf der Webseite und in deinen Apps.',
                        'en' => 'One-click private switches 18+ off at once – on the website and in your apps.'],
    'zentrale_intro' => ['de' => 'Jeder Bereich behält seinen eigenen Zugang – hier erscheint nur, was für dich gerade offen ist.',
                         'en' => 'Every area keeps its own access check – only what is open for you right now appears here.'],
    'toys_stop_hint' => ['de' => 'ALLES STOPPEN (Taste Esc) hält jedes Gerät sofort an – immer, auch ohne Einwilligung. Not-Aus, Tab im Hintergrund oder keine Verbindung zur Webseite stoppen ebenfalls.',
                         'en' => 'STOP EVERYTHING (Esc key) halts every device at once – always, even without consent. Emergency stop, a background tab or losing the connection to the website stop as well.'],
    'kinks_vis_hint' => ['de' => 'Harte Grenzen sieht beim Abgleich nie jemand – sie schließen nur aus. Dein bestätigtes Paar sieht deine harten Grenzen immer.',
                         'en' => 'Nobody ever sees hard limits in a match – they only exclude. Your confirmed couple partner always sees your hard limits.'],
    'match_hint'     => ['de' => 'Gezeigt wird nur, was bei euch beiden passt – nie die übrigen Einträge.',
                         'en' => 'Only what fits for both of you is shown – never the other entries.'],
    'remote_recv_hint' => ['de' => 'Empfangen geht nur, solange diese Seite offen und sichtbar ist. Stopp, Rot, Not-Aus, Widerruf oder ein verborgener Tab halten sofort alles an – gesteuert wird nie über deiner eigenen Grenze.',
                         'en' => 'Receiving only works while this page is open and visible. Stop, red, emergency stop, revoking or a hidden tab halt everything at once – nobody can go above your own limit.'],
    'beitraege_intro'       => ['de' => 'Hier erscheint nur, was Erwachsene selbst freigegeben haben. Inhalte mit Minderjährigen (auch gezeichnet oder jugendlich wirkend), Gewalt- und Tierpornografie, heimliche oder nicht einvernehmliche Aufnahmen und Gewaltverherrlichung sind ausnahmslos verboten.',
                                'en' => 'Only what adults have released themselves appears here. Content involving minors (including drawn or youthful-looking), violent or animal pornography, hidden or non-consensual recordings and glorification of violence are strictly forbidden.'],
    'beitraege_optin_hint'  => ['de' => 'Ohne deine Freigabe erscheint nichts von dir. Zurücknehmen geht jederzeit und wirkt beim nächsten Abruf.',
                                'en' => 'Nothing of yours appears without your permission. You can withdraw it at any time; it takes effect on the next request.'],
    'beitraege_report_hint' => ['de' => 'Bei Verdacht auf Minderjährige oder fehlendes Einverständnis sofort melden und nichts speichern oder weitergeben.',
                                'en' => 'If you suspect a minor or missing consent, report at once and do not save or pass on anything.'],
    'vault_intro'    => ['de' => 'Verschlüsselt wird nur in deinem Browser – der Server sieht nie Inhalt, Passwort oder Schlüssel. Passwort vergessen heißt: Daten weg, es gibt keinen Wiederherstellungs-Weg.',
                         'en' => 'Encryption happens only in your browser – the server never sees content, password or key. Forgotten password means the data is gone; there is no recovery.'],
];
const G18_CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self' data:; connect-src 'self'; media-src 'self'; "
    . "frame-src 'none'; worker-src 'self'; manifest-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'";

class G18Error extends RuntimeException {}

function g18_now(): int { return (int)($GLOBALS['__g18_now'] ?? time()); }   // Tests: $GLOBALS['__g18_now']

// ---------------------------------------------------------------- Kopfzeilen

/** Kopfzeilen jeder Ghost18-Antwort (auch neutral, auch Fehler): nie zwischenspeichern, nie indexieren, kein Referrer nach außen, eigene CSP ohne Inline-Skripte.
 * Referrer „same-origin“ statt „no-referrer“: bei „no-referrer“ schicken Browser bei Formularen „Origin: null“ → guard_post lehnt jedes Formular ab
 * (auch Ein-Klick-Privat und Ausschalten, wie postfach.php). Nach außen (Darkroom, fremde Seiten) geht weiterhin nie ein Referrer. */
function g18_header_list(): array {
    return ['Cache-Control: no-store, private, max-age=0', 'Pragma: no-cache', 'X-Robots-Tag: noindex, nofollow, noarchive, noimageindex', 'Referrer-Policy: same-origin',
        'X-Content-Type-Options: nosniff', 'X-Frame-Options: DENY', 'Content-Security-Policy: ' . G18_CSP,
        'Permissions-Policy: camera=(), microphone=(), geolocation=(), usb=(), payment=(), browsing-topics=(), interest-cohort=()'];
}
function g18_headers(): void {
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    header_remove('Content-Security-Policy-Report-Only');   // die Grund-CSP der Webseite (inc/core/websec.php) erlaubt Inline-Skripte – hier nicht
    foreach (g18_header_list() as $h) header($h, true);
}

// ---------------------------------------------------------------- Tor

/** aktiver Bann – Fehler beim Lesen zählt als gebannt (fail closed) */
function g18_banned(int $uid): bool {
    try { require_once __DIR__ . '/bans.php'; return ban_user_banned($uid); } catch (Throwable $e) { error_log('ghost18: Bann nicht lesbar – ' . $e->getMessage()); return true; }
}

/**
 * Zählt das eigene GhostVPN-Gerät als zweiter Faktor DIESER Anfrage? Eigener (an das Konto gebundener), nicht entzogener Peer zu REMOTE_ADDR
 * (vpn_own_peer – Kopfzeilen wie X-Forwarded-For zählen nie) und die Anfrage gehört zur Sitzung dieses Kontos. Fehler → nein.
 * TODO: später vpn_counts_as_2fa aus #115 nutzen (sobald es die zentrale Hilfsfunktion gibt) – bis dahin diese kleine lokale Prüfung.
 */
function g18_vpn_counts_as_2fa(array $u): bool {
    try {
        if (empty($u['id']) || !empty($u['preview'])) return false;
        if ((int)($_SESSION['auth']['uid'] ?? 0) !== (int)$u['id']) return false;
        require_once __DIR__ . '/ghostvpn.php';
        return vpn_own_peer($u) !== null;
    } catch (Throwable $e) { error_log('ghost18: GhostVPN-Prüfung fehlgeschlagen – ' . $e->getMessage()); return false; }
}

/** zweiter Faktor dieser Anmeldung: echte 2FA (dr_2fa_reason, wie Darkroom) ODER eigenes GhostVPN-Gerät → '' oder Grund */
function g18_second_factor_reason(array $u): string {
    $r = dr_2fa_reason($u, true);
    if ($r === '' || $r === 'fehler') return $r;
    return g18_vpn_counts_as_2fa($u) ? '' : $r;
}

/** Konto + Sitzung (ohne Opt-in): '' = ok, sonst Grund (g18_reason_text). Reihenfolge = Plan 4.1, fail closed. */
function g18_gate_base(?array $u): string {
    try {
        if (!$u || empty($u['id'])) return 'login';
        if (!empty($u['preview'])) return 'vorschau';
        if (isset($u['active']) && !(int)$u['active']) return 'gesperrt';
        if (user_expired($u)) return 'abgelaufen';
        $uid = (int)$u['id'];
        if (g18_banned($uid)) return 'gebannt';
        $full = user_load($uid);
        if (!$full || !(int)$full['active']) return 'gesperrt';
        if (acc18_excluded($full)) return 'dienst';   // Dienst-/Bot-/System-Konto (Kennzeichen, kein Passwort, Name) – nie
        if (setting('maintenance', '0') === '1') return 'wartung';
        $owner = acc18_is_real_owner($full);   // Ausnahmen des Tors nur für die echte Besitzerin – Panik/Not-Aus gilt für alle anderen (auch RootAdmin)
        if (!$owner && nx_panic_on()) return 'panik';   // Not-Aus: alle anderen sofort raus; die Besitzerin bleibt drin und darf ihn aufheben
        require_once __DIR__ . '/hebel18.php';
        if (!hb18_user_ok($uid, $u)) return 'team';   // 🔞 18+-Sperre Stufe 1 „Nur noch Team“ (Besitzerin und RootAdmin gehören immer dazu)
        require_once __DIR__ . '/auszeit18.php';
        if (az18_blocked($uid)) return 'auszeit';   // 18+-Auszeit: nach Inaktivität gesperrt, nur mit Passwort wieder offen (auszeit18.php)
        $perms = isset($u['permissions']) ? (array)$u['permissions'] : roles_user_permissions($uid);
        if (!$owner && !in_array(G18_PERM, $perms, true)) return 'recht';   // Besitzerin hat das Recht immer – allein reicht es nie
        if (!botsso_verified18($full, $owner)) return 'alter';
        if (!empty($full['must_change_pw'])) return 'passwort';
        // Sicherheitsstufe dieser Anmeldung: bei „Standard“ (ein Faktor, falls eingerichtet) zählt das eigene GhostVPN-Gerät als dieser Faktor;
        // eine ausdrücklich gewählte Stufe (2FA/3FA/4FA) verlangt immer die echten Faktoren
        if (!sec_session_ok($full) && !(sec_level($full) === '' && g18_vpn_counts_as_2fa($full))) return 'sicherheit';
        if (($z = g18_second_factor_reason($full)) !== '') return $z;
        if (current_session_id() === '') return 'login';   // nur echte Sitzungen der Webseite – nie API-Schlüssel, Bot, CLI
        return '';
    } catch (Throwable $e) {
        error_log('ghost18: Prüfung fehlgeschlagen – ' . $e->getMessage());
        return 'fehler';
    }
}

/** DAS Tor: Konto + Sitzung + Opt-in. '' = drin. */
function g18_gate(?array $u): string {
    $r = g18_gate_base($u);
    if ($r !== '') return $r;
    return g18_optin_on((int)$u['id']) ? '' : 'optin';
}

/** Tor + Einwilligung der Funktion ($section aus G18_SECTIONS); Bereiche ohne Einwilligung (home/safe/link) nur das Tor */
function g18_feature_reason(?array $u, string $section): string {
    $r = g18_gate($u);
    if ($r !== '') return $r;
    if (!isset(G18_SECTIONS[$section])) return 'unbekannt';
    if (!g18_needs_consent($section)) return '';
    return g18_consent_has((int)$u['id'], $section) ? '' : 'einwilligung';
}
function g18_needs_consent(string $section): bool { return (G18_SECTIONS[$section][3] ?? '') === 'feature'; }

/** deutsche Erklärung je Grund – neutral (ohne Anzeigename, ohne 18+-Inhalt) */
function g18_reason_text(string $why): string {
    return [
        'login' => 'Bitte zuerst auf der Webseite anmelden.',
        'vorschau' => 'Nicht während „Ansicht als Rolle“ – erst die Vorschau beenden.',
        'gesperrt' => 'Dein Konto ist gesperrt.',
        'abgelaufen' => 'Dein Konto ist abgelaufen.',
        'gebannt' => 'Für dein Konto gilt ein Bann.',
        'dienst' => 'Dienst- und Bot-Konten haben hier nie Zugang.',
        'wartung' => 'Die Webseite ist gerade in Wartung – dieser Bereich ist so lange geschlossen.',
        'panik' => 'Der Not-Aus der Webseite ist aktiv – alle 18+-Bereiche sind geschlossen.',
        'team' => 'Dieser Bereich ist gerade nur für das Team geöffnet.',
        'recht' => 'Deinem Konto fehlt das Recht dafür (vergibt nur die Besitzerin).',
        'alter' => 'Nur mit „Verified 18+“ und eingeschaltetem NSFW-Schalter (Mein Bereich → 18+), nicht im Ein-Klick-Privat. Rollen oder Rechte allein reichen nie.',
        'passwort' => 'Bitte zuerst dein Passwort ändern.',
        'sicherheit' => 'Deine Sicherheitsstufe verlangt eine Anmeldung mit allen Faktoren – bitte unter „Mein Konto → Diese Anmeldung“ bestätigen.',
        'zweifaktor' => 'Dieser Bereich geht nur mit Zwei-Faktor-Anmeldung oder über dein eigenes GhostVPN-Gerät. Richte 2FA unter „Mein Konto → Zwei-Faktor“ ein.',
        'zweifaktor_anmeldung' => 'Diese Anmeldung lief ohne zweiten Faktor. Bitte abmelden und mit 2FA neu anmelden – oder über dein eigenes GhostVPN-Gerät öffnen.',
        'auszeit' => 'Nach Inaktivität gesperrt – bitte unter „Mein Bereich“ mit deinem Passwort wieder öffnen.',
        'optin' => 'Dieser Bereich ist für dein Konto aus. Du kannst ihn selbst einschalten.',
        'einwilligung' => 'Für diese Funktion fehlt noch deine Einwilligung.',
        'unbekannt' => 'Diesen Bereich gibt es nicht.',
        'fehler' => 'Die Prüfung ist gerade nicht möglich – bitte später erneut versuchen.',
    ][$why] ?? 'Kein Zugang.';
}

// ---------------------------------------------------------------- Protokoll (nur Sicherheitsereignisse, nie Inhalte)

function g18_log(string $action, ?array $u, string $detail = '', string $level = 'info'): void {
    try {
        require_once __DIR__ . '/../core/logs.php';
        log_record_nsfw('Ghost18: ' . $action, ['actor_id' => isset($u['id']) ? (int)$u['id'] : null, 'actor' => (string)($u['username'] ?? 'unbekannt'), 'detail' => $detail, 'level' => $level]);
    } catch (Throwable $e) { /* Protokoll darf nie stoppen */ }
}

// ---------------------------------------------------------------- Opt-in

/** Ghost18 für dieses Konto eingeschaltet (mit bestätigter Volljährigkeit)? Fehler → nein */
function g18_optin_on(int $uid): bool {
    try {
        $st = site_db()->prepare('SELECT adult_ok FROM g18_optin WHERE user_id = ?'); $st->execute([$uid]);
        $v = $st->fetchColumn(); $st->closeCursor();
        return $v !== false && (int)$v === 1;
    } catch (Throwable $e) { return false; }
}

/**
 * Einschalten (nur mit bestandenem Konto-Tor UND bestätigter Volljährigkeit) oder Ausschalten (geht immer, für sich selbst – Schutz steigt;
 * löscht dabei auch alle Einwilligungen). Wirft G18Error mit deutschem Grund.
 */
function g18_optin_set(?array $u, bool $on, bool $adultOk = false): void {
    if (!$u || empty($u['id']) || !empty($u['preview'])) throw new G18Error(g18_reason_text(!$u || empty($u['id']) ? 'login' : 'vorschau'));   // „Ansicht als Rolle“: nichts ändern (Ausschalten/Widerruf löschen endgültig)
    $uid = (int)$u['id']; $db = site_db();
    if (!$on) {
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM g18_consent WHERE user_id = ?')->execute([$uid]);
            $db->prepare('DELETE FROM g18_optin WHERE user_id = ?')->execute([$uid]);
            // E2: Widerruf aller Einwilligungen löscht auch die Tresor-Blöcke dieser Funktionen (Bereiche ohne Einwilligung bleiben bis „Tresor löschen“)
            g18v_wipe($uid, array_keys(array_filter(G18V_KINDS, fn($d) => g18_needs_consent($d[0]))));
            g18s_wipe($uid);   // E3: Schlüssel, Freigaben (von und an), Abgleich, Feld-Freigabe
            $db->commit();
        } catch (Throwable $e) { $db->rollBack(); throw $e; }
        g18r_end_all($uid, 'ausgeschaltet');   // E5: Fernsteuer-Freigaben enden, Live-Anmeldungen weg
        g18v_lock_bump($uid);                  // EIN Tresor: gespeicherte Schlüssel in allen Browsern verwerfen
        try { user_pref_delete($uid, G18_TLANG_PREF); } catch (Throwable $e) { error_log('ghost18: Textfassung beim Ausschalten – ' . get_class($e)); }   // „de Sexuel“ zurück auf normal
        g18_log('ausgeschaltet', $u, 'Opt-in, alle Einwilligungen und Tresor-Blöcke der Funktionen gelöscht');
        return;
    }
    if (($r = g18_gate_base($u)) !== '') throw new G18Error(g18_reason_text($r));
    if (!$adultOk) throw new G18Error('Bitte bestätige zuerst, dass du volljährig bist und den Bereich bewusst einschalten willst.');
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM g18_optin WHERE user_id = ?')->execute([$uid]);
        $db->prepare('INSERT INTO g18_optin (user_id, adult_ok, on_at, updated) VALUES (?, 1, ?, ?)')->execute([$uid, g18_now(), g18_now()]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    g18_log('eingeschaltet', $u, 'Volljährigkeit bestätigt');
}

// ---------------------------------------------------------------- Einwilligungen je Funktion

function g18_consent_has(int $uid, string $section, string $device = G18_DEVICE_WEB): bool {
    try {
        $st = site_db()->prepare('SELECT at FROM g18_consent WHERE user_id = ? AND feature = ? AND device = ?'); $st->execute([$uid, $section, $device]);
        $v = $st->fetchColumn(); $st->closeCursor();
        return $v !== false;
    } catch (Throwable $e) { return false; }
}
/** [Funktion => Zeit] dieses Kontos (nur bekannte Funktionen) */
function g18_consent_list(int $uid, string $device = G18_DEVICE_WEB): array {
    try {
        $st = site_db()->prepare('SELECT feature, at FROM g18_consent WHERE user_id = ? AND device = ? ORDER BY feature'); $st->execute([$uid, $device]);
        $o = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (g18_needs_consent((string)$r['feature'])) $o[(string)$r['feature']] = (int)$r['at'];
        return $o;
    } catch (Throwable $e) { return []; }
}
/** Einwilligung geben (nur mit vollem Tor) oder widerrufen (geht immer, für sich selbst). Wirft G18Error. */
function g18_consent_set(?array $u, string $section, bool $on, string $device = G18_DEVICE_WEB): void {
    if (!g18_needs_consent($section)) throw new G18Error('Für diesen Bereich gibt es keine Einwilligung.');
    if (!$u || empty($u['id']) || !empty($u['preview'])) throw new G18Error(g18_reason_text(!$u || empty($u['id']) ? 'login' : 'vorschau'));   // „Ansicht als Rolle“: nichts ändern (Ausschalten/Widerruf löschen endgültig)
    $uid = (int)$u['id']; $db = site_db();
    if (!$on) {
        $db->prepare('DELETE FROM g18_consent WHERE user_id = ? AND feature = ? AND device = ?')->execute([$uid, $section, $device]);
        if ($device === G18_DEVICE_WEB) g18v_wipe($uid, g18v_kinds_of($section));   // E2: Widerruf löscht die Tresor-Blöcke dieser Funktion
        if ($device === G18_DEVICE_WEB && $section === 'profil') g18s_wipe($uid);   // E3: Widerruf „Ghost18Profil“ löscht Schlüssel, Freigaben, Abgleich
        if ($section === 'remote' && $device === G18_DEVICE_WEB) g18r_end_all($uid, 'Einwilligung widerrufen');   // E5: alle Fernsteuer-Freigaben enden (beide Richtungen)
        g18_log('Einwilligung widerrufen', $u, $section);
        return;
    }
    if (($r = g18_gate($u)) !== '') throw new G18Error(g18_reason_text($r));
    $db->beginTransaction();
    try {
        $db->prepare('DELETE FROM g18_consent WHERE user_id = ? AND feature = ? AND device = ?')->execute([$uid, $section, $device]);
        $db->prepare('INSERT INTO g18_consent (user_id, feature, device, at) VALUES (?, ?, ?, ?)')->execute([$uid, $section, $device, g18_now()]);
        $db->commit();
    } catch (Throwable $e) { $db->rollBack(); throw $e; }
    g18_log('Einwilligung gegeben', $u, $section);
}

/** Funktionen mit Einwilligung (Reihenfolge der Seitenleiste) */
function g18_consent_features(): array {
    $k = array_keys(array_filter(G18_SECTIONS, fn($d) => $d[3] === 'feature'));
    return g18f_on() ? $k : array_values(array_diff($k, [GWF_SECTION]));   // Ansicht „Beiträge“ aus: keine Einwilligung abfragen
}

/**
 * Einwilligungen auf EINER Seite: genau die gewählten Funktionen einwilligen (nur bekannte mit Einwilligung, nur mit vollem Tor wie
 * g18_consent_set). Nicht gewählte bleiben unverändert (kein Widerruf). Rückgabe: die gespeicherten Funktionen. Wirft G18Error.
 */
function g18_consent_set_many(?array $u, array $sections): array {
    if (!$u || empty($u['id']) || !empty($u['preview'])) throw new G18Error(g18_reason_text(!$u || empty($u['id']) ? 'login' : 'vorschau'));
    if (($r = g18_gate($u)) !== '') throw new G18Error(g18_reason_text($r));
    $want = array_values(array_intersect(g18_consent_features(), array_map('strval', array_filter($sections, 'is_string'))));
    foreach ($want as $s) g18_consent_set($u, $s, true);
    return $want;
}

/** Seite „Einwilligungen“: alle offenen Funktionen untereinander, je ein Satz (consent_*), vorausgewählt, einzeln abwählbar, EIN Knopf */
const G18_CONSENT_PAGE = 'einwilligungen';
function g18_consent_page_html(int $uid, array $st, string $back = ''): string {
    $have = g18_consent_list($uid);
    $open = array_values(array_filter(g18_consent_features(), fn($s) => !isset($have[$s])));
    $from = isset(G18_SECTIONS[$back]) && g18_needs_consent($back) ? $back : '';
    $h = '<section class="panel sz-xl g18-consent" aria-labelledby="g18ca"><h2 id="g18ca">'
        . ($from !== '' ? '<span aria-hidden="true">' . G18_SECTIONS[$from][1] . '</span> <span>' . e(G18_SECTIONS[$from][2]) . '</span> · <span>Einwilligung nötig</span>' : '✅ <span>Einwilligungen</span>')
        . '</h2><p>' . g18_text_html('consent_intro', $st) . '</p>';
    if (!$open) return $h . '<p class="g18-small">Du hast allen Funktionen zugestimmt. Widerrufen geht in der Übersicht – einzeln, jederzeit.</p></section>';
    $h .= '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18_consent_all">'
        . '<input type="hidden" name="s" value="' . e($from) . '">'
        . '<fieldset class="g18-consent-all"><legend>Funktionen – alle zustimmen oder einzeln anhaken</legend><ul class="g18-list">';
    foreach ($open as $s) {
        [, $ic, $name] = G18_SECTIONS[$s];
        $h .= '<li><label class="g18-check"><input type="checkbox" name="f[]" value="' . e($s) . '"> <span><b><span aria-hidden="true">' . gn_sym((string)$ic) . '</span> '
            . e($name) . '</b> – ' . g18_text_html('consent_' . $s, $st) . '</span></label></li>';
    }
    $h .= '</ul></fieldset><p class="g18-row"><button type="submit" name="all" value="1" class="btn btn-gold">Allem zustimmen</button> <button type="submit" class="btn">Auswahl bestätigen</button></p>'
        . '<p class="g18-small">„Allem zustimmen“ gilt für alle oben aufgeführten Funktionen; „Auswahl bestätigen“ nur für die angehakten. Nichts ist vorausgewählt. Nicht gewählte Funktionen fragen später einzeln nach; jede Einwilligung kannst du in der Übersicht einzeln widerrufen.</p></form>';
    if ($have) {
        $names = array_map(fn($s) => G18_SECTIONS[$s][2], array_keys($have));
        $h .= '<p class="g18-small"><span>Bereits erteilt</span>: <span data-no-i18n>' . e(implode(', ', $names)) . '</span></p>';
    }
    return $h . '</section>';
}

// ---------------------------------------------------------------- Texte (Grok, nur Besitzerin)

function g18_text_placeholder(string $key, string $lang): string {
    $d = G18_TEXT_KEYS[$key] ?? ['line', $key, $key];
    return $lang === 'en' ? '[[Placeholder: ' . $key . ' – ' . $d[2] . ']]' : '[[Platzhalter: ' . $key . ' – ' . $d[1] . ']]';
}
function g18_text_clean(string $key, string $v): string { return nsfw_start_clean($key, $v, G18_TEXT_KEYS[$key][0] ?? 'line'); }

/** Darf dieser Schlüssel in „de Sexuel“ überschrieben werden? Nein für die feste Liste, jede Einwilligung (consent_*) und jeden Schlüssel mit Schutzsatz. */
function g18_text_sex_ok(string $key): bool {
    return isset(G18_TEXT_KEYS[$key]) && !in_array($key, G18_TEXT_SEX_LOCKED, true) && !str_starts_with($key, 'consent_') && !isset(G18_TEXT_CORE[$key]);
}

/** gespeicherte Texte ['de' => [k => v], 'en' => […], 'sex' => […]] – nur gültige, nicht leere Einträge (beim Lesen erneut bereinigt; „sex“ nie für gesperrte Schlüssel) */
function g18_text_stored(): array {
    $out = array_fill_keys(G18_TEXT_LANGS, []);
    try { $j = json_decode((string)setting(G18_TEXT_SETTING, ''), true); } catch (Throwable $e) { $j = null; }
    if (!is_array($j)) return $out;
    foreach (G18_TEXT_LANGS as $l) foreach ((array)($j[$l] ?? []) as $k => $v) {
        if (!isset(G18_TEXT_KEYS[$k]) || !is_string($v) || ($l === 'sex' && !g18_text_sex_ok((string)$k))) continue;
        $c = g18_text_clean($k, $v);
        if ($c !== '' && mb_strlen($c) <= G18_TEXT_MAX[G18_TEXT_KEYS[$k][0]]) $out[$l][$k] = $c;
    }
    return $out;
}
/** Text einer Fassung; „sex“: eigener Text nur für überschreibbare Schlüssel, sonst (und wenn er fehlt) die normale deutsche Fassung */
function g18_text(string $key, string $lang = 'de', ?array $stored = null): string {
    $lang = in_array($lang, G18_TEXT_LANGS, true) ? $lang : 'de';
    $s = $stored ?? g18_text_stored();
    if ($lang === 'sex') {
        if (g18_text_sex_ok($key) && isset($s['sex'][$key])) return $s['sex'][$key];
        $lang = 'de';
    }
    return $s[$lang][$key] ?? g18_text_placeholder($key, $lang);
}

/**
 * Fassung der deutschen Texte für DIESE Anfrage: 'de' (Standard) oder 'sex' („de Sexuel“). g18_render_shell setzt sie nach bestandenem Tor aus der
 * Wahl der Person (g18_tlang_get); außerhalb (neutrale Seiten, andere Module) bleibt sie 'de'.
 */
function g18_text_style(?string $set = null): string {
    static $cur = 'de';
    if ($set !== null) $cur = $set === 'sex' ? 'sex' : 'de';
    return $cur;
}
/** gemerkte Wahl der Person ('sex' oder 'de') – Fehler → 'de' */
function g18_tlang_get(int $uid): string {
    try { return $uid > 0 && user_pref($uid, G18_TLANG_PREF, '') === 'sex' ? 'sex' : 'de'; } catch (Throwable $e) { return 'de'; }
}
/** Wahl setzen: „de Sexuel“ nur mit vollem Tor; zurück auf normales Deutsch geht immer (für sich selbst). Wirft G18Error. */
function g18_tlang_set(?array $me, string $v): string {
    if (!$me || empty($me['id']) || ($v === 'sex' && !empty($me['preview']))) throw new G18Error(g18_reason_text(!$me || empty($me['id']) ? 'login' : 'vorschau'));
    $uid = (int)$me['id'];
    if ($v !== 'sex') { user_pref_delete($uid, G18_TLANG_PREF); return 'de'; }
    if (($r = g18_gate($me)) !== '') throw new G18Error(g18_reason_text($r));
    user_pref_set($uid, G18_TLANG_PREF, 'sex');
    return 'sex';
}

/** JSON {"de":{…},"en":{…}} prüfen → ['texts' => bereinigt, 'errors' => […]] – nur bekannte Sprachen/Schlüssel, Längen nach Art; speichert nichts */
function g18_text_parse(string $json): array {
    if (strlen($json) > 100000) return ['texts' => [], 'errors' => ['Zu lang (höchstens 100 000 Zeichen).']];
    $j = json_decode($json, true);
    if (!is_array($j)) return ['texts' => [], 'errors' => ['Kein gültiges JSON – erwartet {"de": {…}, "en": {…}, "sex": {…}}.']];
    $out = []; $errors = [];
    foreach ($j as $l => $block) {
        $l = (string)$l;
        if (!in_array($l, G18_TEXT_LANGS, true)) { $errors[] = 'Unbekannte Sprache „' . mb_substr($l, 0, 20) . '“ (erlaubt: de, en, sex).'; continue; }
        if (!is_array($block)) { $errors[] = '„' . $l . '“ muss ein Objekt sein.'; continue; }
        foreach ($block as $k => $v) {
            $k = (string)$k;
            if (!isset(G18_TEXT_KEYS[$k])) { $errors[] = $l . ': unbekannter Schlüssel „' . mb_substr($k, 0, 40) . '“.'; continue; }
            if ($l === 'sex' && !g18_text_sex_ok($k)) { $errors[] = 'sex.' . $k . ': Sicherheitstext – bleibt in „' . G18_TLANG_LABEL . '“ immer die normale deutsche Fassung.'; continue; }
            if (!is_string($v)) { $errors[] = $l . '.' . $k . ': muss Text sein.'; continue; }
            $c = g18_text_clean($k, $v);
            $max = G18_TEXT_MAX[G18_TEXT_KEYS[$k][0]];
            if (mb_strlen($c) > $max) { $errors[] = $l . '.' . $k . ': zu lang (' . mb_strlen($c) . ' von höchstens ' . $max . ' Zeichen).'; continue; }
            $out[$l][$k] = $c;
        }
    }
    return ['texts' => $out, 'errors' => $errors];
}

/**
 * Texte speichern – NUR die Besitzerin, mit vollem Tor und frischer Bestätigung (Passwort + 2FA bzw. eigenes GhostVPN-Gerät:
 * adult_stepup_require, wie jede 18+-Vergabe der Besitzerin). Leerer Text = zurück auf den Platzhalter. Audit ohne Inhalt. Wirft G18Error.
 */
function g18_text_save(?array $me, array $in, array $texts): array {
    if (!acc18_is_owner($me)) throw new G18Error('Nur die Besitzerin darf diese Texte ändern.');
    if (($r = g18_gate($me)) !== '') throw new G18Error(g18_reason_text($r));
    try { adult_stepup_require($me, $in, 'die Texte dieses Bereichs'); } catch (Acc18Error $e) { throw new G18Error($e->getMessage()); }
    $cur = g18_text_stored(); $n = 0;
    foreach (G18_TEXT_LANGS as $l) foreach ((array)($texts[$l] ?? []) as $k => $v) {
        if (!isset(G18_TEXT_KEYS[$k]) || !is_string($v) || ($l === 'sex' && !g18_text_sex_ok((string)$k))) continue;
        if ($v === '') unset($cur[$l][$k]); else $cur[$l][$k] = $v;
        $n++;
    }
    set_setting(G18_TEXT_SETTING, json_encode($cur, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    g18_log('Texte gespeichert', $me, $n . ' Felder (' . count($cur['de']) . ' de, ' . count($cur['en']) . ' en, ' . count($cur['sex']) . ' sex gesetzt)');
    return $cur;
}

/** Schlüssel einer Gruppe (G18_TEXT_GROUPS); '' oder unbekannt = alle */
function g18_text_group_keys(string $group = ''): array {
    if (!isset(G18_TEXT_GROUPS[$group])) return array_keys(G18_TEXT_KEYS);
    return array_keys(array_filter(G18_TEXT_KEYS, fn($d) => ($d[3] ?? '') === $group));
}

/**
 * Auftrag für den Textgenerator (DE + EN) – füllt genau die Schlüssel als JSON; die Schutzsätze hängt der Code selbst an.
 * $group: eine Seite (G18_TEXT_GROUPS) oder '' = alle Seiten (dann je Seite eine Überschrift). Das Ergebnis-JSON ist immer flach.
 */
function g18_text_prompt(string $group = ''): string {
    $groups = isset(G18_TEXT_GROUPS[$group]) ? [$group] : array_keys(G18_TEXT_GROUPS);
    $keys = []; $sel = [];
    foreach ($groups as $g) {
        [$gname, $gde, $gen] = G18_TEXT_GROUPS[$g];
        $keys[] = '';
        $keys[] = '## ' . $gname . ' – ' . $gde . ' / ' . $gen;
        foreach (g18_text_group_keys($g) as $k) {
            [$kind, $de, $en] = G18_TEXT_KEYS[$k];
            $keys[] = '- ' . $k . ' (' . $de . ' / ' . $en . '; max. ' . G18_TEXT_MAX[$kind] . ' Zeichen / characters)';
            $sel[] = $k;
        }
    }
    $ex = array_slice($sel, 0, 2);
    $exObj = implode(', ', array_map(fn($k) => '"' . $k . '": "…"', $ex)) . (count($sel) > 2 ? ', …' : '');
    $L = [
        'Schreibe die Texte für den 18+-Bereich „' . G18_DISPLAY . '“ einer Community-Webseite (VRChat-Umfeld). Der Bereich bündelt Funktionen für verifizierte Erwachsene: Spielzeug-Steuerung, Profil, Fantasien, Grenzen, Sicherheit und Fürsorge.',
        'Write the texts for the 18+ area "' . G18_DISPLAY . '" of a community website (VRChat context) for verified adults: toy control, profile, fantasies, limits, safety and care.',
        count($groups) === 1
            ? 'Diesmal nur die Seite „' . G18_TEXT_GROUPS[$groups[0]][0] . '“ (' . G18_TEXT_GROUPS[$groups[0]][1] . '). / This time only the page "' . G18_TEXT_GROUPS[$groups[0]][0] . '" (' . G18_TEXT_GROUPS[$groups[0]][2] . ').'
            : 'Alle Seiten des Bereichs; die Überschriften unten (##) zeigen, zu welcher Seite ein Schlüssel gehört. / All pages of the area; the headings below (##) show which page a key belongs to.',
        'Ton: ruhig, warm, erwachsen, respektvoll, nicht reißerisch, keine expliziten Beschreibungen. Zielgruppe: verifizierte Erwachsene (Verified 18+). / Tone: calm, warm, adult, respectful, not lurid, nothing explicit.',
        'Die Einwilligungs-Texte (consent_…) erklären in einem Satz, was die Funktion tut und dass sie freiwillig ist. / Consent texts explain in one sentence what the feature does and that it is voluntary.',
        'Die Karten der Zentrale (zentrale_…) beschreiben nur, wofür der Bereich da ist – nie Inhalte anderer Personen, keine Zahlen. / Hub cards (zentrale_…) only describe what the area is for – never other people\'s content, no numbers.',
        'Schreibe Englisch natürlich, nicht Wort für Wort. / Write natural English, not word-for-word.',
        '',
        'Harte Grenzen / hard limits:',
        '- Nie Minderjährige, nichts Kindliches, keine Andeutungen in diese Richtung / never minors, nothing childlike, no hints in that direction.',
        '- Nur Einvernehmliches: Einwilligung (Consent), Grenzen und Safeword betonen; nichts verharmlosen, was ohne Einwilligung geschieht / consent only: stress consent, limits and safeword.',
        '- Keine Tiere (Furry/Fursona-Avatare sind keine Tiere und dürfen erwähnt werden), nichts Illegales / no animals (furry avatars are not animals), nothing illegal.',
        '- Keine Links, kein HTML, kein Markdown / no links, no HTML, no markdown.',
        ...(in_array('beitraege', $groups, true) ? [
            '- Seite „Beiträge“ (beitraege_…, consent_beitraege): nur sachliche Bedien- und Schutztexte, nie Inhalte, Personen oder Beispiele beschreiben, keine Zahlen; auch nichts Gezeichnetes oder jugendlich Wirkendes, keine Gewalt- oder Tierpornografie, keine heimlichen oder nicht einvernehmlichen Aufnahmen, keine Gewaltverherrlichung, nichts Menschenunwürdiges / posts page: factual interface and safety texts only, never describe content, people or examples, no numbers; nothing drawn or youthful-looking, no violent or animal pornography, no hidden or non-consensual recordings, no glorification of violence, nothing degrading.',
            '- Klar sagen: gesehen wird es nur von verifizierten Erwachsenen (Verified 18+) mit eigener Einwilligung im 18+-Bereich; freigeben ist freiwillig und jederzeit zurücknehmbar / say clearly: only verified adults with their own consent can see it, in the 18+ area; sharing is voluntary and can be withdrawn at any time.',
        ] : []),
        '- Die Schutzsätze (Panik, Verbot von Minderjährigen/ohne Einwilligung/Tieren/Illegalem, Widerruf jederzeit, Ein-Klick-Privat, eigener Zugang je Bereich) hängt die Seite selbst an – nicht wiederholen / these safety sentences are appended automatically – do not repeat them.',
        '',
        'Antworte NUR mit gültigem JSON genau in dieser Form, mit genau diesen Schlüsseln in beiden Sprachen / reply ONLY with valid JSON in exactly this form, with exactly these keys in both languages:',
        '{"de": {' . $exObj . '}, "en": {' . $exObj . '}}',
        '',
        'Schlüssel / keys:',
    ];
    return implode("\n", array_merge($L, $keys)) . "\n";
}

/** überschreibbare Schlüssel („de Sexuel“) einer Gruppe; '' oder unbekannt = alle */
function g18_text_sex_keys(string $group = ''): array {
    return array_values(array_filter(g18_text_group_keys($group), 'g18_text_sex_ok'));
}

/**
 * Auftrag für die Fassung „de Sexuel“ (nur Deutsch) – füllt NUR die überschreibbaren Schlüssel als {"sex": {…}}. Sicherheitstexte (G18_TEXT_SEX_LOCKED,
 * consent_*, Schutzsätze) stehen nicht darin und werden beim Einfügen abgelehnt; die harten Grenzen stehen fest im Auftrag. '' wenn die Seite keinen hat.
 */
function g18_text_prompt_sex(string $group = ''): string {
    $groups = isset(G18_TEXT_GROUPS[$group]) ? [$group] : array_keys(G18_TEXT_GROUPS);
    $keys = []; $sel = [];
    foreach ($groups as $g) {
        $gk = g18_text_sex_keys($g);
        if (!$gk) continue;
        [$gname, $gde] = G18_TEXT_GROUPS[$g];
        $keys[] = '';
        $keys[] = '## ' . $gname . ' – ' . $gde;
        foreach ($gk as $k) {
            [$kind, $de] = G18_TEXT_KEYS[$k];
            $keys[] = '- ' . $k . ' (' . $de . '; max. ' . G18_TEXT_MAX[$kind] . ' Zeichen)';
            $sel[] = $k;
        }
    }
    if (!$sel) return '';
    $ex = array_slice($sel, 0, 2);
    $exObj = implode(', ', array_map(fn($k) => '"' . $k . '": "…"', $ex)) . (count($sel) > 2 ? ', …' : '');
    $L = [
        'Schreibe die Fassung „' . G18_TLANG_LABEL . '“ der Texte für den 18+-Bereich „' . G18_DISPLAY . '“ einer Community-Webseite (VRChat-Umfeld). Der Bereich bündelt Funktionen für verifizierte Erwachsene: Spielzeug-Steuerung, Profil, Fantasien, Grenzen, Sicherheit und Fürsorge.',
        '„' . G18_TLANG_LABEL . '“ ist eine dritte, deutsche Fassung neben der normalen: frech, versaut, verspielt-dreckig und selbstbewusst – für Kinkys, die sie im Sprachmenü bewusst wählen. Sie darf anzüglich, neckend und direkt sein, mit Augenzwinkern statt Klinik-Ton.',
        count($groups) === 1
            ? 'Diesmal nur die Seite „' . G18_TEXT_GROUPS[$groups[0]][0] . '“ (' . G18_TEXT_GROUPS[$groups[0]][1] . ').'
            : 'Alle Seiten des Bereichs; die Überschriften unten (##) zeigen, zu welcher Seite ein Schlüssel gehört.',
        'Jeder Text muss trotzdem klar sagen, wofür die Karte oder Seite da ist – die Bedeutung bleibt dieselbe wie in der normalen Fassung, nur der Ton ist frecher.',
        'Nur Deutsch; kein Englisch nötig. Du-Form. Kurz und knackig, die Höchstlänge je Schlüssel einhalten.',
        '',
        'Harte Grenzen (gelten ausnahmslos, auch für Andeutungen und Wortspiele):',
        '- Nur Erwachsene: nie Minderjährige, nichts Kindliches, keine Schul-, „Teen“- oder Altersrollenspiel-Anspielungen.',
        '- Nur Einvernehmliches: Lust immer mit Einwilligung, Grenzen und Safeword; keine Gewalt, kein Zwang und nichts ohne Einwilligung – auch nicht als Witz.',
        '- Stopp, Safeword, Panik, Not-Aus und Grenzen nie verspotten, verharmlosen oder als „Spielverderber“ darstellen.',
        '- Keine Tiere (Furry/Fursona-Avatare sind keine Tiere und dürfen erwähnt werden), nichts Illegales, keine Drogen, keine echten Personen.',
        '- Keine Beleidigungen von Gruppen, keine Herabsetzung wegen Körper, Geschlecht, Herkunft oder Orientierung.',
        '- Keine Links, kein HTML, kein Markdown, keine Emojis-Ketten (höchstens eins je Text).',
        '- Sicherheitstexte (Einwilligungen, Panik/Not-Aus, Ein-Klick-Privat, ALLES STOPPEN, Grenzen, Sperrliste, Fürsorge, Freigaben, Daten, Tresor) bleiben in dieser Fassung bewusst die normale klare Fassung – sie stehen nicht in der Liste und werden nicht angenommen.',
        '- Die Schutzsätze hängt die Seite selbst an – nicht wiederholen.',
        '',
        'Antworte NUR mit gültigem JSON genau in dieser Form, mit genau diesen Schlüsseln:',
        '{"sex": {' . $exObj . '}}',
        '',
        'Schlüssel:',
    ];
    return implode("\n", array_merge($L, $keys)) . "\n";
}

// ---------------------------------------------------------------- HTML

/** Kopf jeder Ghost18-Seite – nur eigene Dateien, keine Inline-Skripte; „data-no-sitenav“: kein Menü-/Hilfs-Einschub mit Inline-Code */
function g18_html_head(string $title, string $icon = 'sicherheit', bool $dict = false, bool $vault = false, array $js = []): string {
    $css = ['tokens', 'components', 'hud', 'hig', 'masonry', 'hubside', 'theme-warm', 'g18'];
    $h = '<!DOCTYPE html><html lang="de" data-no-sitenav><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">'
        . '<meta name="robots" content="noindex, nofollow, noarchive"><meta name="referrer" content="same-origin"><title>' . e($title) . '</title>';
    if (function_exists('emoji_favicon')) $h .= emoji_favicon($icon);
    foreach ($css as $c) $h .= '<link rel="stylesheet" href="assets/css/' . $c . '.css' . g18_asset_v('assets/css/' . $c . '.css') . '">';
    $list = array_values(array_unique(array_merge(['masonry', 'site-theme', 'g18'], $vault ? ['g18-crypto', 'g18-vault'] : [], $js)));
    // EIN Tresor (g18-tresor.js) direkt nach der Verschlüsselung und vor den Seiten-Skripten, die ihn benutzen (alle „defer“ – Reihenfolge bleibt)
    if (($i = array_search('g18-crypto', $list, true)) !== false) { $list = array_values(array_diff($list, ['g18-tresor'])); array_splice($list, $i + 1, 0, ['g18-tresor']); }
    foreach ($list as $j) $h .= '<script src="assets/js/' . $j . '.js' . g18_asset_v('assets/js/' . $j . '.js') . '" defer></script>';
    $i18n = function_exists('site_i18n_tags') ? site_i18n_tags() : '';
    // eigenes Wörterbuch nur auf Seiten hinter dem Tor – zwischen site-dict.js und site-i18n.js (das übersetzt sofort beim Laden; alle „defer“, Reihenfolge bleibt)
    if ($dict) {
        $own = '<script src="g18.php?dict=1&amp;v=' . (int)@filemtime(G18_DICT_FILE) . '" defer></script>';
        $p = strpos($i18n, '<script src="assets/js/site-i18n.js');
        $i18n = $p === false ? $own . $i18n : substr($i18n, 0, $p) . $own . substr($i18n, $p);
    }
    return $h . $i18n . '</head>';
}
function g18_asset_v(string $f): string { $t = (int)@filemtime(dirname(__DIR__, 2) . '/' . $f); return $t ? '?v=' . $t : ''; }

// ---------------------------------------------------------------- Wörterbuch (nur hinter dem Tor)

/** Quelle der Übersetzungen für Texte hinter dem Tor – unter inc/ (über die Webseite gesperrt), nie in assets/js/site-dict.js */
const G18_DICT_FILE = __DIR__ . '/../data/ghost18.tsv';

/** Ghost18-Wörterbuch ['en' => [de => en], 'fr' => …, 'ja' => …] aus inc/data/ghost18.tsv (Format wie assets/i18n/site.tsv) */
function g18_dict(): array {
    $out = ['en' => [], 'fr' => [], 'ja' => []];
    foreach (is_file(G18_DICT_FILE) ? (array)file(G18_DICT_FILE, FILE_IGNORE_NEW_LINES) : [] as $line) {
        if ($line === '' || str_starts_with($line, '//')) continue;
        $c = explode("\t", $line);
        if (count($c) !== 4) continue;
        [$de, $en, $fr, $ja] = array_map('trim', $c);
        $out['en'][$de] = $en; $out['fr'][$de] = $fr; $out['ja'][$de] = $ja;
    }
    return $out;
}

/** JS, das das Ghost18-Wörterbuch in window.SiteDict einmischt – g18.php liefert es NUR nach bestandenem Tor (g18_gate) aus */
function g18_dict_js(): string {
    return "/* Ghost18 – nur hinter dem Tor */\n(function () { var D = " . json_encode(g18_dict(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG)
        . "; var S = window.SiteDict = window.SiteDict || {}; Object.keys(D).forEach(function (l) { S[l] = Object.assign({}, S[l] || {}, D[l]); }); })();\n";
}

/** Knopf „Ghost18 ausschalten“ (geht immer, auch ohne Tor) */
function g18_optout_form(): string {
    $ro = !empty($_SESSION['auth']['preview']);   // „Ansicht als Rolle“: löscht endgültig → gesperrt (Sitzung direkt: kein current_user() beim Seitenbau)
    return '<form method="post" action="g18.php" class="g18-inline"><input type="hidden" name="act" value="g18_optout">'
        . '<button type="submit" class="btn btn-sm"' . ($ro ? ' disabled' : '') . '>⏻ Bereich ausschalten</button>'
        . ($ro ? ' <span class="g18-small">' . e(VO_MSG_REVOKE) . '</span>' : '') . '</form>';
}

/** Sperr-Signal für den Browser (Tor zu): assets/js/g18-tresor.js verwirft den gespeicherten Tresor-Schlüssel und sagt es den anderen Tabs */
const G18_LOCK_SIGNAL = '<div hidden data-g18v-cfg="{&quot;v&quot;:1,&quot;lock&quot;:1}"></div>';

/**
 * Konto ohne das Recht: die Seite verrät nichts und antwortet wie jede andere verborgene Seite mit „nicht gefunden“ (beendet den Aufruf).
 * Wer noch etwas zurücknehmen kann (eingeschaltet oder eigene Freigaben), bekommt weiter die neutrale Karte – Widerruf geht immer.
 */
function g18_hidden_exit(?array $me, string $why, string $exitBox): void {
    // Das fehlende Recht wird hier selbst geprüft: Not-Aus, Wartung, „Nur Team“ oder Auszeit kommen im Tor früher und dürfen die Seite nicht verraten
    if (!$me || $exitBox !== '') return;
    try {
        $full = user_load((int)($me['id'] ?? 0));
        if ($full && acc18_is_real_owner($full) && empty($me['preview'])) return;
        $perms = isset($me['permissions']) ? (array)$me['permissions'] : roles_user_permissions((int)$me['id']);
        if (in_array(G18_PERM, $perms, true) || g18_optin_on((int)$me['id'])) return;   // wer schon eingeschaltet hatte, muss noch zurücknehmen können
    } catch (Throwable $e) { error_log('ghost18: Rechteprüfung – ' . $e->getMessage()); }
    render_notice_page(404, '', 'Nicht gefunden', 'Diese Seite gibt es hier nicht.');
    exit;
}

/** neutrale Seite (kein Tor): nur Grund + Wege – nie Anzeigename, nie 18+-Inhalt, nie Anzahlen */
function g18_render_neutral(string $why, bool $optedIn = false, string $extra = ''): string {
    $h = g18_html_head(G18_SYS, 'sicherheit', false, false, ['g18-tresor']) . '<body class="g18-body g18-neutral">' . G18_LOCK_SIGNAL . '<main class="g18-wrap" id="main"><section class="panel g18-card" aria-labelledby="g18t">'
        . '<h1 id="g18t">18+ ***</h1><p>' . e(g18_reason_text($why)) . '</p><p class="g18-row">';
    if ($why === 'login') $h .= '<a class="btn btn-gold" href="admin.php?next=g18.php">Anmelden</a>';
    elseif (in_array($why, ['zweifaktor', 'zweifaktor_anmeldung', 'sicherheit', 'passwort'], true)) $h .= '<a class="btn btn-gold" href="' . e(DR_2FA_SETUP) . '">Mein Konto</a>';
    elseif ($why === 'alter') $h .= '<a class="btn btn-gold" href="me.php#age">Mein Bereich</a>';
    $h .= '<a class="btn" href="index.php">Zur Startseite</a></p>';
    if ($optedIn) $h .= g18_optout_form();
    $h .= $extra;   // nur das neutrale Zurücknehmen eigener Freigaben (g18f_exit_box)
    return $h . '</section></main></body></html>';
}

/** Opt-in (Konto-Tor bestanden, noch nicht eingeschaltet): neutral, mit Volljährigkeits-Bestätigung */
function g18_render_optin(string $msg = '', string $extra = ''): string {
    return g18_html_head(G18_SYS, 'sicherheit', false, false, ['g18-tresor']) . '<body class="g18-body g18-neutral">' . G18_LOCK_SIGNAL . '<main class="g18-wrap" id="main"><section class="panel g18-card" aria-labelledby="g18t">'
        . '<h1 id="g18t">' . gn_img(G18_IMG, 32) . ' Ghost18</h1>'
        . ($msg !== '' ? '<p class="g18-msg" role="alert">' . e($msg) . '</p>' : '')
        . '<p>Dieser Bereich ist für dein Konto aus, bis du ihn selbst einschaltest.</p>'
        . '<p>Ausschalten geht jederzeit – dabei werden auch alle Einwilligungen gelöscht.</p>'
        . '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18_optin">'
        . '<label class="g18-check"><input type="checkbox" name="adult_ok" value="1" required> <span>Ich bin volljährig (18+) und schalte den Bereich bewusst für mein Konto ein.</span></label>'
        . '<p class="g18-row"><button type="submit" class="btn btn-gold">Bereich einschalten</button><a class="btn" href="regeln18.php">Regeln 18+</a><a class="btn" href="daten18.php">Ein-Klick-Privat</a></p></form>' . $extra
        . '</section></main></body></html>';
}

/**
 * Grok-Text in beiden Sprachen (maskiert; Englisch versteckt, g18.js schaltet nach der Sprachwahl um); Schutzsatz außerhalb des Texts.
 * Bei „de Sexuel“ (g18_text_style) füllt die freche Fassung die deutsche Spanne – gesperrte Schlüssel und fehlende Texte bleiben normales Deutsch.
 */
function g18_text_html(string $key, ?array $stored = null): string {
    $kind = G18_TEXT_KEYS[$key][0] ?? 'line';
    $h = '';
    foreach (G18_TEXT_SHOWN as $l) {
        $t = g18_text($key, $l === 'de' ? g18_text_style() : $l, $stored);
        $body = $kind === 'block' ? nl2br(e($t), false) : e($t);
        $core = G18_TEXT_CORE[$key][$l] ?? '';
        $h .= '<span lang="' . $l . '" class="g18-t' . (strpos($t, '[[') === 0 ? ' g18-ph' : '') . '" data-g18-lang="' . $l . '" data-no-i18n' . ($l === 'de' ? '' : ' hidden') . '>'
            . $body . ($core !== '' ? ' <strong class="g18-core">' . e($core) . '</strong>' : '') . '</span>';
    }
    return $h;
}

// ---------------------------------------------------------------- Übersicht & Zentrale (E1) – nur nach bestandenem Tor aufrufen

/**
 * Weitere 🔞-Bereiche mit EIGENEM Tor (Zentrale + Seitenleiste „Mehr 18+“): nur, was deren eigene Prüfung diese Person JETZT einlassen würde.
 * Nie umgangen, nie gelockert – jede Zielseite prüft bei jedem Aufruf selbst erneut. Zustand nur über die eigene Person, nie über andere.
 * Jeder Fehler → Bereich nicht gezeigt (fail closed). Rückgabe: Schlüssel => [Symbol, Name, Adresse, Zustand, Text-Schlüssel]
 *   medien   medien_gate()['nsfw_ok']        (inc/modules/medien.php: nsfw.browse + Verified 18+ + kein Not-Aus)
 *   strip    strip_viewer_reason() === ''    (inc/modules/strip.php: GhostStrip an + NSFW-Modus + Darkroom-Tor inkl. 2FA)
 *   darkroom dr_link_url() + dr_issue_reason() (inc/modules/darkroom.php: wie das Menü und das Ticket – nur Link, Einlass bleibt beim Darkroom-Tor)
 *   chat     ch18_deny_reason($me, true) === '' (inc/modules/chat18.php: Darkroom-Tor dieser Anmeldung + chat.access + keine Sperre)
 */
function g18_more_areas(?array $me): array {
    if (!$me || empty($me['id']) || g18_gate($me) !== '') return [];   // doppelt: ohne eigenes Tor nie etwas (fail closed)
    $uid = (int)$me['id']; $out = [];
    try {
        require_once __DIR__ . '/medien.php';
        $G = medien_gate($me);
        if (!empty($G['nsfw_ok']) && (int)$G['uid'] === $uid)
            $out['medien'] = ['🖼️', 'Medien (NSFW)', 'medien.php', $G['mode'] === 'nsfw' ? 'NSFW-Modus an' : ($G['age'] ? 'SFW-Modus – NSFW über den Schalter' : 'Beim ersten Wechsel: Alter bestätigen'), 'zentrale_media'];
    } catch (Throwable $e) { error_log('ghost18: Medien-Prüfung fehlgeschlagen – ' . $e->getMessage()); }
    try {
        require_once __DIR__ . '/strip.php';
        if (strip_viewer_reason($me) === '')
            $out['strip'] = ['📸', 'GhostStrip-Beiträge', 'strip.php', strip_optin_on($uid) ? 'Deine Beiträge: freigegeben' : 'Deine Beiträge: nicht freigegeben', 'zentrale_strip'];
    } catch (Throwable $e) { error_log('ghost18: GhostStrip-Prüfung fehlgeschlagen – ' . $e->getMessage()); }
    try {
        if (($url = dr_link_url($me)) !== '' && dr_issue_reason($me) === '' && preg_match('#^https://[a-z0-9.-]+/$#', $url))
            $out['darkroom'] = ['🔞', 'GhostStrip (Darkroom)', $url, 'Einlass über das Darkroom-Tor', 'zentrale_darkroom'];
    } catch (Throwable $e) { error_log('ghost18: Darkroom-Prüfung fehlgeschlagen – ' . $e->getMessage()); }
    try {
        require_once __DIR__ . '/chat18.php';
        if (ch18_deny_reason($me, true) === '') {
            $t = ch18_optin_time($uid);
            $out['chat'] = ['💬', 'GhostStrip Chat', 'chat18.php', $t > 0 ? 'Zugestimmt seit ' . date('d.m.Y', $t) : 'Noch nicht zugestimmt', 'zentrale_chat'];
        }
    } catch (Throwable $e) { error_log('ghost18: Chat-Prüfung fehlgeschlagen – ' . $e->getMessage()); }
    return $out;
}

/** Regeln 18+ (regeln18.php) – deren Tor: botsso_verified18 ohne Ausnahme (bei Not-Aus also auch für die Besitzerin zu). Fehler → zu. */
function g18_rules_open(?array $me): bool {
    try { return $me && !empty($me['id']) && botsso_verified18($me); } catch (Throwable $e) { return false; }
}

/** VRChat-ID des eigenen Kontos (für Ein-Klick-Privat über daten18.php) oder '' */
function g18_own_vid(int $uid): string {
    try { $va = vrc_account($uid); $v = strtolower((string)($va['vrc_id'] ?? '')); return nx_uid_ok($v) ? $v : ''; } catch (Throwable $e) { return ''; }
}

/** eingeschaltet seit (Zeit) oder 0 */
function g18_optin_since(int $uid): int {
    try {
        $st = site_db()->prepare('SELECT on_at FROM g18_optin WHERE user_id = ? AND adult_ok = 1'); $st->execute([$uid]);
        $v = $st->fetchColumn(); $st->closeCursor();
        return $v === false ? 0 : (int)$v;
    } catch (Throwable $e) { return 0; }
}

/** Verified 18+ gültig bis (eigene Anzeige, ohne Quelle/Stern wie „Mein Bereich“) oder 0 */
function g18_v18_until(int $uid): int {
    try {
        $a = acc18_nexus($uid);
        if ($a && nx_verified18($a)) return nx_manual_active($a) ? nx_manual_until($a) : (int)($a['age_until'] ?? 0);
        if (acc18_active($uid)) return (int)(acc18_row($uid)['valid_until'] ?? 0);
    } catch (Throwable $e) { /* leer */ }
    return 0;
}

/** welcher zweite Faktor gilt für DIESE Anmeldung (nur Anzeige – das Tor prüft selbst) */
function g18_factor_label(array $me): string {
    try {
        $full = user_load((int)$me['id']) ?: $me;
        if (dr_2fa_reason($full, true) === '') return 'Zwei-Faktor dieser Anmeldung';
        if (g18_vpn_counts_as_2fa($full)) return 'eigenes GhostVPN-Gerät';
    } catch (Throwable $e) { /* leer */ }
    return '–';
}

/** Ein-Klick-Privat: echter Ein-Klick (POST an daten18.php, CSRF über das Formular) – auch ohne verbundenes VRChat-Konto (Eintrag an gn_<Konto>) */
function g18_private_html(int $uid, string $cls = 'btn g18-panic'): string {
    return '<form method="post" action="daten18.php" class="g18-inline"><input type="hidden" name="action" value="' . A94_PRIVATE_ON_ACT . '">'
        . '<button type="submit" class="' . e($cls) . '">Ein-Klick-Privat</button></form>';
}

/** Kartengrößen für $n gleichrangige Karten im 4er-Raster ohne Lücke rechts (Rest füllen die letzten Karten) */
function g18_fill_sizes(int $n): array {
    $o = array_fill(0, max(0, $n), 'sz-s');
    $r = $n % 4;
    if ($r === 1) $o[$n - 1] = 'sz-xl';
    elseif ($r === 2) { $o[$n - 2] = 'sz-m'; $o[$n - 1] = 'sz-m'; }
    elseif ($r === 3) $o[$n - 1] = 'sz-m';
    return $o;
}

/** Seitenleiste (nur hinter dem Tor). $more: g18_more_areas, $rules: g18_rules_open */
function g18_sidebar_html(string $active, bool $owner, array $more = [], bool $rules = true, bool $feed = false): string {
    $groups = [];
    foreach (G18_SECTIONS as $k => [$g, $ic, $name, $kind, $stage]) {
        if ($k === GWF_SECTION && !$feed) continue;
        if ($k === 'regeln' && !$rules) continue;   // eigenes Tor der Regeln-Seite zu → kein Eintrag
        $href = $kind === 'link' ? $stage : 'g18.php?s=' . $k;
        $cur = $k === $active ? ' aria-current="page"' : '';
        $groups[$g][] = '<a href="' . e($href) . '"' . $cur . '><span aria-hidden="true">' . gn_sym((string)$ic) . '</span>' . e($name) . '</a>';
    }
    if ($owner) $groups['start'][] = '<a href="g18.php?s=texte"' . ($active === 'texte' ? ' aria-current="page"' : '') . '><span aria-hidden="true">' . gn_ui('bearbeiten') . '</span>Texte bearbeiten</a>';
    foreach ($more as [$ic, $name, $href]) $groups['more'][] = '<a href="' . e($href) . '"><span aria-hidden="true">' . gn_sym((string)$ic) . '</span>' . e($name) . '</a>';
    $h = '<aside class="hs-side" aria-label="' . e(G18_DISPLAY) . '"><button type="button" class="hs-side-toggle" id="g18SideToggle" aria-expanded="false" aria-controls="g18Tabs">'
        . '<span aria-hidden="true">' . gn_ui('menue') . '</span> <b>Menü</b></button><nav class="hs-tabs" id="g18Tabs" aria-label="Bereiche">';
    foreach (G18_GROUPS as $g => [$gi, $gl]) {
        if (empty($groups[$g])) continue;
        $label = $gl === '' ? G18_DISPLAY : $gl;
        $h .= '<div class="hs-sgroup" role="group" aria-labelledby="g18g-' . $g . '"><div class="hs-shead" id="g18g-' . $g . '"' . ($gl === '' ? ' data-no-i18n' : '') . '><span aria-hidden="true">' . $gi . '</span>' . e($label) . '</div>' . implode('', $groups[$g]) . '</div>';
    }
    return $h . '</nav></aside>';
}

/**
 * Seite hinter dem Tor. $ctx: me, s (Bereich), owner, panic (Not-Aus an – nur die Besitzerin sieht dann die Seite), consents, msg, preview,
 * g (Seite/Gruppe des Texteditors). Ruft g18_gate selbst noch einmal auf – ohne bestandenes Tor kommt nie der Anzeigename heraus (fail closed).
 */
function g18_render_shell(array $ctx): string {
    $me = $ctx['me'] ?? null;
    if (g18_gate($me) !== '') return g18_render_neutral('fehler');
    $s = (string)($ctx['s'] ?? 'overview');
    $owner = !empty($ctx['owner']) && acc18_is_owner($me);
    if ($s === 'texte' && !$owner) $s = 'overview';
    if ($s !== 'texte' && $s !== G18_CONSENT_PAGE && !isset(G18_SECTIONS[$s])) $s = 'overview';
    if ($s === GWF_SECTION && !g18f_visible($me)) $s = 'overview';   // aus und nichts zurückzunehmen → wie ein unbekannter Bereich
    $st = g18_text_stored();
    $uid = (int)$me['id'];
    $tl = g18_text_style(g18_tlang_get($uid));   // „de Sexuel“: gilt nur für diese Seite hinter dem Tor
    $more = g18_more_areas($me);
    $rules = g18_rules_open($me);
    $panic = !empty($ctx['panic']);
    $toys = g18t_is($s);   // E4: Spielzeug-Seiten (Treiber + Tresor für eigene Muster, wenn „Labor“ eingewilligt)
    $e3 = in_array($s, G18P_SECTIONS, true);   // E3: Ghost18Profil, Paar-Profil, Vorlagen – eigene Ansicht (g18p_section_html, assets/js/g18-kink.js)
    $remote = $s === 'remote';   // E5: Fernsteuerung (Treiber + Live-Weg; Tresor nur für die Vertrauensliste, wenn „Vertrauen & Fürsorge“ eingewilligt)
    $vault = !$e3 && ((bool)g18v_kinds_of($s) || ($toys && g18_consent_has($uid, 'labor')) || ($remote && g18_consent_has($uid, 'remote') && g18_consent_has($uid, 'vertrauen')));
    $js = $remote ? ['g18-toys-core', 'g18-toys', 'g18-remote-core', 'g18-remote'] : ($toys ? ['g18-toys-core', 'g18-toys'] : ($e3 && in_array($s, ['profil', 'paar'], true) ? ['g18-crypto', 'g18-kink'] : ($s === GWF_SECTION ? ['g18-feed'] : [])));
    $h = g18_html_head(G18_DISPLAY, 'sicherheit', true, $vault, array_merge($js, ['g18-tresor'])) . '<body class="g18-body hs-page"><a class="g18-skip" href="#main">Zum Inhalt springen</a><div class="g18-wrap hs-wrap"><div class="hs-shell" id="g18Shell">'
        . g18_sidebar_html($s, $owner, $more, $rules, g18f_visible($me)) . '<main class="hs-main" id="main">' . g18_tlang_form($s, $tl);
    // feste Leiste oben: die eine hervorgehobene Aktion = Ein-Klick-Privat (Panik-Knopf der Seite); Ausschalten daneben
    $h .= '<div class="g18-top"><h1 class="g18-h1" data-no-i18n>' . gn_img(G18_IMG, 32) . ' ' . e(G18_DISPLAY) . '</h1><div class="g18-row">'
        . g18_private_html($uid) . g18_optout_form() . '</div></div>';
    if ($panic) $h .= '<p class="g18-msg g18-warn" role="alert">' . gn_ui('warnung') . ' Der Not-Aus ist aktiv – alle anderen sind draußen, nur du (Besitzerin) bist noch drin.</p>';
    if (!empty($ctx['msg'])) $h .= '<p class="g18-msg" role="status">' . e((string)$ctx['msg']) . '</p>';
    $h .= '<div class="g18-grid">' . g18v_bar_html($me, $vault || in_array('g18-crypto', $js, true));   // EIN Tresor: Zustand, Offen-Dauer, „Jetzt sperren“
    if ($s === 'overview') $h .= g18_overview_html($me, $st, $owner, (array)($ctx['consents'] ?? []), $more, $rules, $panic);
    elseif ($s === 'zentrale') $h .= g18_zentrale_html($me, $st, $more, $rules);
    elseif ($s === 'texte') $h .= g18_editor_html($st, $ctx['preview'] ?? null, (string)($ctx['g'] ?? ''));
    elseif ($s === G18_CONSENT_PAGE) $h .= g18_consent_page_html($uid, $st, (string)($ctx['back'] ?? ''));
    else {
        [, $ic, $name, $kind, $stage] = G18_SECTIONS[$s];
        if ($s === GWF_SECTION && (!g18f_on() || g18_consent_has($uid, $s))) {
            $h .= g18f_section_html($me, $st, (string)($ctx['c'] ?? ''));   // gemeinsame Ansicht der freigegebenen Beiträge
        } elseif ($kind === 'feature' && !g18_consent_has($uid, $s)) {
            if ($toys || $remote) $h .= g18t_consent_bar_html($s, $me, $st);   // ALLES STOPPEN auch ohne Einwilligung
            // Einwilligungen auf EINER Seite (Besitzerin 2026-12-19): solange noch keine gegeben ist, statt der Einzel-Karte die Liste aller Funktionen
            if (!g18_consent_list($uid)) $h .= g18_consent_page_html($uid, $st, $s);
            else $h .= '<section class="panel sz-xl g18-consent" aria-labelledby="g18c"><h2 id="g18c"><span aria-hidden="true">' . gn_sym((string)$ic) . '</span> <span>' . e($name) . '</span> · <span>Einwilligung nötig</span></h2>'
                . '<p>' . g18_text_html('consent_intro', $st) . '</p><p>' . g18_text_html('consent_' . $s, $st) . '</p>'
                . '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18_consent"><input type="hidden" name="s" value="' . e($s) . '">'
                . '<button type="submit" class="btn btn-gold">Einwilligen</button></form>'
                . '<p class="g18-small"><a href="g18.php?s=' . G18_CONSENT_PAGE . '&amp;back=' . e(rawurlencode($s)) . '">Alle offenen Einwilligungen auf einer Seite</a></p></section>';
            if ($s === GWF_SECTION && g18f_has_share($me)) $h .= g18f_shares_html($me, $st, [], '', 'sz-xl');   // Zurücknehmen braucht keine Einwilligung
        } elseif ($toys) {
            $h .= g18t_section_html($s, $st, $me, g18t_panic());   // E4 Spielzeug im Browser
        } elseif ($e3) {
            $h .= g18p_section_html($s, $st, $me, (int)($ctx['p'] ?? 0));   // E3 Ghost18Profil / Paar-Profil / Vorlagen
        } elseif ($remote) {
            $h .= g18r_section_html($st, $me, g18t_panic());   // E5 Fernsteuerung im Browser
        } elseif (g18v_kinds_of($s)) {
            $h .= g18v_section_html($s, $st, $uid);   // E2 Tresor (Grenzen, Fantasien, Sicherheit, Vertrauen & Fürsorge)
        } else {
            $h .= '<section class="panel sz-xl" aria-labelledby="g18p"><h2 id="g18p"><span aria-hidden="true">' . gn_sym((string)$ic) . '</span> ' . e($name) . '</h2>'
                . '<p><span aria-hidden="true">' . gn_ui('warnung') . '</span> <span>In Arbeit</span> · <span>Etappe</span> ' . e($stage) . '</p><p>' . g18_text_html('soon_hint', $st) . '</p>'
                . ($kind === 'feature' ? '<form method="post" action="g18.php" class="g18-form"><input type="hidden" name="act" value="g18_revoke"><input type="hidden" name="s" value="' . e($s) . '">'
                    . '<button type="submit" class="btn btn-sm">Einwilligung widerrufen</button></form>' : '')
                . '</section>';
        }
    }
    $h .= '<footer class="panel sz-xl g18-foot" aria-label="Sicherheit"><p>' . gn_ui('schild') . ' ' . g18_text_html('footer', $st) . '</p>'
        . '<p class="g18-small">' . ($rules ? '<a href="regeln18.php">Regeln 18+</a> · ' : '') . '<a href="daten18.php">Daten & Ein-Klick-Privat</a></p></footer>';
    return $h . '</div></main></div></div></body></html>';
}

/**
 * Wahl „de Sexuel“ für das Sprachmenü (nur hier, hinter dem Tor): verstecktes Formular, das assets/js/g18.js als Eintrag unten an das Sprachmenü
 * der Seite hängt. Der Anzeigename steht nur in diesem HTML – nie in site-dict.js, assets/i18n oder öffentlichen Skripten.
 */
function g18_tlang_form(string $s, string $cur): string {
    return '<form method="post" action="g18.php" id="g18Tlang" class="g18-tlang" hidden data-on="' . ($cur === 'sex' ? '1' : '0') . '" data-label="' . e(G18_TLANG_LABEL) . '">'
        . '<input type="hidden" name="act" value="g18_tlang"><input type="hidden" name="v" value=""><input type="hidden" name="s" value="' . e($s) . '"></form>';
}

/** Übersicht: Begrüßung, Status, Privat & Not-Aus, Einwilligungen, Schnellwege – nur eigene Daten */
function g18_overview_html(array $me, array $st, bool $owner, array $consents, array $more = [], bool $rules = true, bool $panic = false): string {
    $uid = (int)$me['id'];
    $h = '<section class="panel sz-xl g18-hero" aria-labelledby="g18o"><h2 id="g18o">' . g18_text_html('title', $st) . '</h2>'
        . '<div class="g18-intro">' . g18_text_html('intro', $st) . '</div><p class="g18-small">' . g18_text_html('overview_hint', $st) . '</p>'
        . ($owner ? '<p><a class="btn btn-sm" href="g18.php?s=texte">Texte bearbeiten</a></p>' : '') . '</section>';
    // Status: alles, was das Tor gerade geprüft hat (nur Anzeige – entschieden hat g18_gate)
    $since = g18_optin_since($uid); $until = g18_v18_until($uid);
    $h .= '<section class="panel sz-m" aria-labelledby="g18st"><h3 id="g18st">Status</h3><ul class="g18-list g18-status">'
        . '<li><span class="g18-chip ok">✔ <span>Eingeschaltet</span></span>' . ($since ? ' <span class="g18-small">' . e(date('d.m.Y', $since)) . '</span>' : '') . '</li>'
        . '<li><span class="g18-chip ok">Verified 18+</span>' . ($until ? ' <span class="g18-small">bis ' . e(date('d.m.Y', $until)) . '</span>' : '') . '</li>'
        . '<li><span class="g18-chip ok">✔ <span>Zweiter Faktor</span></span> <span class="g18-small">' . e(g18_factor_label($me)) . '</span></li>'
        . '<li><span class="g18-chip' . ($consents ? ' ok' : '') . '">' . ($consents ? '✔' : '○') . ' <span>Einwilligungen</span></span> <span class="g18-small">' . count($consents) . '</span></li>'
        . '</ul><p class="g18-small">' . g18_text_html('status_hint', $st) . '</p></section>';
    // Privat & Not-Aus (die hervorgehobene Ein-Klick-Aktion steht oben – hier nur Zustand + Weg)
    $h .= '<section class="panel sz-m" aria-labelledby="g18pv"><h3 id="g18pv">Privat & Not-Aus</h3><ul class="g18-list">'
        . '<li>' . ($panic ? '<span class="g18-chip g18-warn">⚠ <span>Not-Aus: an</span></span>' : '<span class="g18-chip ok">✔ <span>Not-Aus: aus</span></span>') . '</li>'
        . '<li><span class="g18-chip ok">✔ <span>Ein-Klick-Privat: aus</span></span></li></ul>'
        . '<p>' . g18_text_html('private_hint', $st) . '</p><p class="g18-row"><a class="btn btn-sm" href="daten18.php">Daten & Privat</a></p></section>';
    $h .= '<section class="panel sz-m" aria-labelledby="g18ci"><h3 id="g18ci">Einwilligungen</h3>';
    if (count($consents) < count(g18_consent_features())) $h .= '<p class="g18-row"><a class="btn btn-sm" href="g18.php?s=' . G18_CONSENT_PAGE . '"><span>Alle Einwilligungen auf einer Seite</span></a></p>';
    if (!$consents) $h .= '<p class="g18-small">Noch keine Einwilligung gegeben.</p>';
    else {
        $h .= '<ul class="g18-list">';
        foreach ($consents as $f => $at) {
            [, $ic, $name] = G18_SECTIONS[$f];
            $h .= '<li><span aria-hidden="true">' . gn_sym((string)$ic) . '</span> ' . e($name) . ' <span class="g18-small">' . e(date('d.m.Y', $at)) . '</span>'
                . '<form method="post" action="g18.php" class="g18-inline"><input type="hidden" name="act" value="g18_revoke"><input type="hidden" name="s" value="' . e($f) . '">'
                . '<button type="submit" class="btn btn-sm">Widerrufen</button></form></li>';
        }
        $h .= '</ul>';
    }
    $h .= '</section>';
    // Schnellwege: Zentrale, Regeln (nur bei offenem Tor), Daten, weitere Bereiche mit offenem eigenen Tor
    $links = ['<a class="btn btn-sm" href="g18.php?s=zentrale"><span aria-hidden="true">' . gn_ui('ort') . '</span> <span>18+-Zentrale</span></a>'];
    if ($rules) $links[] = '<a class="btn btn-sm" href="regeln18.php"><span aria-hidden="true">' . gn_ui('datei') . '</span> <span>Regeln</span></a>';
    $links[] = '<a class="btn btn-sm" href="daten18.php"><span aria-hidden="true">' . gn_ui('schloss') . '</span> <span>Daten & Privat</span></a>';
    foreach ($more as [$ic, $name, $href]) $links[] = '<a class="btn btn-sm" href="' . e($href) . '"><span aria-hidden="true">' . gn_sym((string)$ic) . '</span> ' . e($name) . '</a>';
    if ($owner) $links[] = '<a class="btn btn-sm" href="g18.php?s=texte"><span aria-hidden="true">' . gn_ui('bearbeiten') . '</span> <span>Texte bearbeiten</span></a>';
    return $h . '<section class="panel sz-m" aria-labelledby="g18q"><h3 id="g18q">Schnellwege</h3><p class="g18-row g18-quick">' . implode('', $links) . '</p>'
        . '<p class="g18-small">' . g18_text_html('quick_hint', $st) . '</p></section>';
}

/** 18+-Zentrale (Web) für die Person selbst: Regeln, eigene Daten, weitere Bereiche – jeweils nur bei offenem eigenen Tor */
function g18_zentrale_html(array $me, array $st, array $more, bool $rules): string {
    $uid = (int)$me['id'];
    $h = '<section class="panel sz-xl g18-hero" aria-labelledby="g18z"><h2 id="g18z">' . g18_text_html('zentrale_title', $st) . '</h2>'
        . '<div class="g18-intro">' . g18_text_html('zentrale_intro', $st) . '</div></section>';
    $cards = [];
    if ($rules) $cards[] = ['📜', 'Regeln 18+', 'regeln18.php', '', 'zentrale_rules', ''];
    $cards[] = ['🔒', 'Daten & Privat', 'daten18.php', 'Ein-Klick-Privat: aus', 'zentrale_data', ''];
    foreach ($more as $k => [$ic, $name, $href, $state, $tk]) $cards[] = [$ic, $name, $href, $state, $tk, $k];
    if (!$more) $cards[] = ['ℹ', 'Weitere Bereiche', '', '', 'zentrale_empty', ''];
    $sizes = g18_fill_sizes(count($cards));
    foreach ($cards as $n => [$ic, $name, $href, $state, $tk, $k]) {
        $id = 'g18zc' . $n;
        $h .= '<section class="panel ' . $sizes[$n] . ' g18-area"' . ($k !== '' ? ' data-g18-area="' . e($k) . '"' : '') . ' aria-labelledby="' . $id . '">'
            . '<h3 id="' . $id . '"><span aria-hidden="true">' . gn_sym((string)$ic) . '</span> <span>' . e($name) . '</span></h3>'
            . '<p>' . g18_text_html($tk, $st) . '</p>'
            . ($state !== '' ? '<p class="g18-small">' . e($state) . '</p>' : '')
            . ($href !== '' ? '<p class="g18-row"><a class="btn btn-sm" href="' . e($href) . '">Öffnen</a></p>' : '')
            . '</section>';
    }
    $tg = '';
    try { require_once __DIR__ . '/telegram18.php'; $tg = t18_zentrale_card($me, $st); } catch (Throwable $e) { error_log('ghost18: Telegram-Karte – ' . $e->getMessage()); }
    return $h . g18t_zentrale_card($uid, $st) . $tg . g18f_switch_card($me);   // E4: Höchststärke für Spielzeug · 🔞 *** Telegram 18+ (Einladung über die Webseite)
}

/**
 * Editor der Besitzerin: JSON einfügen → Vorschau (Server prüft, speichert nicht) → speichern mit Passwort + 2FA; Grok-Auftrag zum Kopieren.
 * $group: Seite (G18_TEXT_GROUPS) oder '' = alle – bestimmt Auftrag und Stand-Tabelle; gespeichert wird immer nur, was im JSON steht.
 */
function g18_editor_html(array $st, ?array $preview, string $group = ''): string {
    if (!isset(G18_TEXT_GROUPS[$group])) $group = '';
    $keys = g18_text_group_keys($group);
    $tabs = '<nav class="g18-row g18-tgroups" aria-label="Seiten"><a class="btn btn-sm" href="g18.php?s=texte"' . ($group === '' ? ' aria-current="page"' : '') . '>Alle</a>';
    foreach (G18_TEXT_GROUPS as $g => [$gname]) $tabs .= '<a class="btn btn-sm" href="g18.php?s=texte&amp;g=' . e($g) . '"' . ($group === $g ? ' aria-current="page"' : '') . '>' . e($gname) . '</a>';
    $tabs .= '</nav>';
    $h = '<section class="panel sz-xl g18-editor" aria-labelledby="g18ed"><h2 id="g18ed">Texte bearbeiten (nur du)</h2>' . $tabs
        . '<p class="g18-small">Nur reiner Text – HTML wird entfernt. Leerer Text = Platzhalter. Die Schutzsätze hängt die Seite immer selbst an.</p>'
        . '<p class="g18-small">Dritte Fassung „' . e(G18_TLANG_LABEL) . '“ (Schlüssel „sex“): fehlt ein Text, gilt die normale deutsche Fassung. Sicherheitstexte (Einwilligungen, Panik/Not-Aus, ALLES STOPPEN, Grenzen, Freigaben, Tresor …) bleiben dort immer normal – sie werden abgelehnt.</p>'
        . '<form method="post" action="g18.php" class="g18-form"><label for="g18Json">JSON einfügen (de/en/sex)</label>'
        . '<textarea id="g18Json" name="json" rows="8" spellcheck="false" data-no-i18n>' . e((string)($preview['json'] ?? '')) . '</textarea>'
        . '<div class="g18-row"><label>Passwort <input type="password" name="password" autocomplete="current-password"></label>'
        . '<label>2FA-Code <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="10"></label></div>'
        . '<input type="hidden" name="g" value="' . e($group) . '">'
        . '<div class="g18-row"><button type="submit" name="act" value="g18_texts_preview" class="btn btn-sm">Vorschau</button>'
        . '<button type="submit" name="act" value="g18_texts_save" class="btn btn-sm btn-gold">Speichern</button></div></form>';
    $cell = fn(?string $v): string => $v === null ? '–' : nl2br(e($v), false);
    if (is_array($preview)) {
        $h .= '<div class="g18-preview" role="status"><h3>Vorschau</h3>';
        foreach ((array)($preview['errors'] ?? []) as $err) $h .= '<p class="g18-msg g18-warn" data-no-i18n>' . e((string)$err) . '</p>';
        $h .= '<table class="g18-table" data-no-i18n><thead><tr><th>Schlüssel</th><th>de</th><th>en</th><th>' . e(G18_TLANG_LABEL) . '</th></tr></thead><tbody>';
        foreach (G18_TEXT_KEYS as $k => $_) {
            $de = $preview['texts']['de'][$k] ?? null; $en = $preview['texts']['en'][$k] ?? null; $sx = $preview['texts']['sex'][$k] ?? null;
            if ($de === null && $en === null && $sx === null) continue;
            $h .= '<tr><td><code>' . e($k) . '</code></td><td>' . $cell($de) . '</td><td>' . $cell($en) . '</td><td>' . $cell($sx) . '</td></tr>';
        }
        $h .= '</tbody></table></div>';
    }
    $h .= '<details class="g18-details"><summary>Auftrag für Grok (DE + EN) – kopieren, Antwort oben einfügen</summary>'
        . '<textarea readonly rows="12" id="g18Prompt" aria-label="Auftrag für den Textgenerator" data-no-i18n>' . e(g18_text_prompt($group)) . '</textarea>'
        . '<button type="button" class="btn btn-sm" data-g18-copy="g18Prompt">Kopieren</button></details>';
    $ps = g18_text_prompt_sex($group);
    $h .= '<details class="g18-details"><summary>Auftrag für Grok – Fassung „' . e(G18_TLANG_LABEL) . '“ (nur Deutsch) – kopieren, Antwort oben einfügen</summary>'
        . ($ps === '' ? '<p class="g18-small">Auf dieser Seite gibt es nur Sicherheitstexte – die bleiben in „' . e(G18_TLANG_LABEL) . '“ immer die normale Fassung.</p>'
            : '<textarea readonly rows="12" id="g18PromptSex" aria-label="Auftrag für den Textgenerator, Fassung ' . e(G18_TLANG_LABEL) . '" data-no-i18n>' . e($ps) . '</textarea>'
            . '<button type="button" class="btn btn-sm" data-g18-copy="g18PromptSex">Kopieren</button>')
        . '</details>';
    $h .= '<details class="g18-details"><summary>Aktueller Stand je Schlüssel</summary><table class="g18-table" data-no-i18n><thead><tr><th>Schlüssel</th><th>de</th><th>en</th><th>' . e(G18_TLANG_LABEL) . '</th></tr></thead><tbody>';
    foreach ($keys as $k) {
        $kind = G18_TEXT_KEYS[$k][0];
        $sx = !g18_text_sex_ok($k) ? 'normal (Sicherheitstext)' : (isset($st['sex'][$k]) ? $st['sex'][$k] : '– (normales Deutsch)');
        $h .= '<tr><td><code>' . e($k) . '</code> <span class="g18-small">≤ ' . G18_TEXT_MAX[$kind] . '</span></td><td>' . e(g18_text($k, 'de', $st)) . '</td><td>' . e(g18_text($k, 'en', $st)) . '</td><td>' . e($sx) . '</td></tr>';
    }
    return $h . '</tbody></table></details></section>';
}

require_once __DIR__ . '/ghost18vault.php';   // E2 Tresor (nach allen Definitionen – die Datei bindet diese hier selbst ein)
require_once __DIR__ . '/ghost18toys.php';    // E4 Spielzeug im Browser
require_once __DIR__ . '/ghost18share.php';   // E3 Ghost18Profil, Teilen, Abgleich
require_once __DIR__ . '/ghost18remote.php';  // E5 Fernsteuerung im Browser
require_once __DIR__ . '/ghost18feed.php';    // gemeinsame Ansicht der freigegebenen Beiträge
