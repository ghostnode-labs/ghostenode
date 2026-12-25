<?php
// SPDX-License-Identifier: AGPL-3.0-only
/**
 * GhostPlaner (planer.php; früher Con-Rechner): Konstanten und Lader. Die Teile liegen in inc/modules/conplan/:
 *   store.php    Laden/Speichern je Konto (Tabellen planer_*), Übernahme des früheren Bestands
 *   calc.php     Rechnen in Cent: Kurse, Teilung, Abrechnung, Kennzahlen, Tagesbudget, Aufgaben
 *   access.php   die eine Zugangsprüfung
 *   actions.php  Änderungen (POST)
 *   estimate.php Schnellstart „Was kostet mich die Con?“
 *   io.php       Export/Import (JSON, CSV, ICS), Kalender-Abo
 *   views/       Ausgabe der Start-Ansicht und der Reiter
 *
 * Oberste Einheit ist der „Plan“ mit Planart 'art' (con, reise, event, alltag). Beträge stehen als ganze Cent in 'cents'.
 */
require_once __DIR__ . '/../core/common.php';

const CON_FILE = DATA_DIR . '/json/con_data.json';
const CON_ARCHIVE_DIR = DATA_DIR . '/archive/';
const CON_VERSION = 3;
/** Höchstbetrag je Ausgabe (1.000.000,00) – hält alle Rechnungen sicher im Ganzzahlbereich */
const CON_MAX_CENTS = 100000000;
/** Obergrenzen je Konto: Pläne, Vorlagen und je Plan die Einträge je Liste */
const CON_LIMITS = ['tasks' => 500, 'segments' => 100, 'plans' => 100, 'pack_templates' => 20, 'people' => 50, 'expenses' => 1000, 'schedule' => 500, 'packing' => 500, 'wishlist' => 300, 'settlements' => 500];
/** höchstens so viele Bytes (JSON) je Konto */
const CON_MAX_ACCOUNT_BYTES = 5000000;
/** gespeicherte Änderungen je Konto und Minute; Kalender-Abrufe je Adresse und Minute */
const CON_RATE_PER_MIN = 120;
const CON_FEED_PER_MIN = 30;
/** Planarten: Name, Standard-Zeichen, Reiter, Packgruppen, Aufgaben-Vorlage */
const CON_TABS = ['overview' => 'Übersicht', 'expenses' => 'Ausgaben', 'group' => 'Ausgleich', 'start' => 'Schnellstart', 'calc' => 'Rechner', 'schedule' => 'Zeitplan', 'bahn' => 'Bahn', 'tasks' => 'Aufgaben', 'pack' => 'Packliste', 'wish' => 'Wunschliste', 'notes' => 'Notizen', 'compare' => 'Vergleich'];
const CON_TRASH_DAYS = 30;
const CON_PAGE_SIZE = 100;   // Ausgaben je Stück in der Liste

const CON_ARTS = [
    'con'    => ['name' => 'Con', 'icon' => '🎪', 'tabs' => ['overview', 'expenses', 'group', 'start', 'calc', 'schedule', 'bahn', 'tasks', 'pack', 'wish', 'notes', 'compare'],
                 'pack' => ['Dokumente', 'Technik', 'Kleidung', 'Fursuit', 'Hygiene', 'Con-Kram'],
                 'tasks' => ['Con-Ticket kaufen', 'Hotel buchen', 'Anreise buchen', 'Urlaub eintragen', 'Fursuit prüfen', 'Packen']],
    'reise'  => ['name' => 'Reise', 'icon' => '🧳', 'tabs' => ['overview', 'expenses', 'group', 'calc', 'schedule', 'bahn', 'tasks', 'pack', 'notes', 'compare'],
                 'pack' => ['Dokumente', 'Technik', 'Kleidung', 'Hygiene'],
                 'tasks' => ['Unterkunft buchen', 'Anreise buchen', 'Ausweis prüfen', 'Versicherung prüfen', 'Urlaub eintragen', 'Packen']],
    'event'  => ['name' => 'Event', 'icon' => '🎉', 'tabs' => ['overview', 'expenses', 'group', 'schedule', 'bahn', 'tasks', 'pack', 'notes', 'compare'],
                 'pack' => ['Dokumente', 'Technik', 'Event-Kram'],
                 'tasks' => ['Ort festlegen', 'Einladungen verschicken', 'Einkäufe planen', 'Aufbau', 'Abbau']],
    'alltag' => ['name' => 'Alltag & Projekt', 'icon' => '🗂', 'tabs' => ['overview', 'expenses', 'group', 'schedule', 'tasks', 'notes', 'compare'],
                 'pack' => [], 'tasks' => ['Ziel festlegen', 'Material besorgen', 'Zwischenstand prüfen']],
];

/** Kategorien: Schlüssel => [Bedien-Zeichen (assets/img/ui.svg), Name] */
const CON_CATS = [
    'hotel'  => ['haus', 'Hotel / Unterkunft'],
    'travel' => ['welt', 'Anreise'],
    'ticket' => ['etikett', 'Ticket / Badge'],
    'food'   => ['herz', 'Essen & Trinken'],
    'merch'  => ['korb', 'Dealers Den / Merch'],
    'art'    => ['farbe', 'Kunst / Commissions'],
    'suit'   => ['pfote', 'Fursuit / Kostüm'],
    'party'  => ['funke', 'Party & Events'],
    'other'  => ['paket', 'Sonstiges'],
];
/** Fixe Kosten zählen nicht ins Tagesbudget vor Ort */
const CON_FIXED_CATS = ['hotel', 'travel', 'ticket'];
const CON_LEGACY_CATS = ['Hotel' => 'hotel', 'Bahn' => 'travel', 'Ticket' => 'ticket', 'Food' => 'food', 'Merchandise' => 'merch', 'Anderes' => 'other'];
const CON_EXP_STATUS = ['planned' => ['bearbeiten', 'Geplant / Schätzung'], 'open' => ['sanduhr', 'Gebucht, noch offen'], 'paid' => ['ok', 'Bezahlt']];
const CON_METHODS = ['' => '–', 'bar' => 'Bar', 'karte' => 'Karte', 'paypal' => 'PayPal', 'ueberweisung' => 'Überweisung', 'revolut' => 'Revolut', 'sonst' => 'Sonstiges'];
const CON_STATUS = ['planned' => ['bearbeiten', 'In Planung'], 'booked' => ['ok', 'Gebucht'], 'running' => ['funke', 'Läuft'], 'done' => ['flagge', 'Vorbei']];
const CON_CURRENCIES = ['EUR' => '€', 'USD' => '$', 'GBP' => '£', 'CHF' => 'CHF', 'CZK' => 'Kč', 'PLN' => 'zł', 'SEK' => 'kr', 'NOK' => 'kr', 'DKK' => 'kr', 'JPY' => '¥', 'CAD' => 'C$', 'AUD' => 'A$'];
const CON_SPLIT_MODES = ['equal' => 'Gleich', 'shares' => 'Anteile', 'fixed' => 'Feste Beträge', 'percent' => 'Prozent'];
const CON_PER = ['' => 'einmalig', 'night' => 'je Nacht', 'day' => 'je Tag'];
const CON_PACK_TEMPLATE = [
    'Dokumente' => ['Personalausweis / Reisepass', 'Con-Registrierung / Badge-Bestätigung', 'Hotelbestätigung', 'Bahn- oder Flugticket', 'Bargeld & Karte', 'Krankenkassenkarte'],
    'Technik'   => ['Handy + Ladekabel', 'Powerbank', 'Kopfhörer', 'Mehrfachsteckdose', 'Kamera / Akkus'],
    'Kleidung'  => ['T-Shirts (1 pro Tag + 1)', 'Unterwäsche & Socken', 'Bequeme Schuhe', 'Pullover / Jacke', 'Schlafsachen', 'Outfit für Party / Abend'],
    'Fursuit'   => ['Kopf', 'Pfoten', 'Füße', 'Schwanz', 'Bodysuit', 'Kühlweste + Kühlakkus', 'Lüfter + Akkus', 'Desinfektions-/Deospray', 'Reparaturset (Nadel, Faden, Kleber)', 'Transporttasche'],
    'Hygiene'   => ['Zahnbürste & Zahnpasta', 'Duschgel & Shampoo', 'Deo', 'Medikamente', 'Pflaster', 'Ohrstöpsel'],
    'Con-Kram'  => ['Badge-Halter / Lanyard', 'Wasserflasche', 'Snacks', 'Taschen für Dealers-Den-Einkäufe', 'Stifte & Marker (Autogramme, Skizzen)', 'Visitenkarten / Sticker zum Tauschen'],
    'Event-Kram' => ['Gästeliste', 'Deko', 'Getränke & Snacks', 'Musik', 'Müllbeutel'],
];

require_once __DIR__ . '/conplan/store.php';
require_once __DIR__ . '/conplan/calc.php';
