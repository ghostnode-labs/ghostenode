# 👥 GhostNode-Gruppenkonto einrichten

Ein **zweites VRChat-Konto**, das in VRChat nur eine Moderations-/Admin-Rolle in der Gruppe „GhostNode Labs“ hat.
Die Gruppe gehört weiter dem **Hauptkonto** der Besitzerin. Die Webseite lehnt das verknüpfte Hauptkonto und jedes Konto ab,
das Besitzer der Gruppe ist.

Code: `inc/modules/vrcgruppe.php` (Logik), `inc/admin/vrcgruppe_tab.php` (Zentrale), Aufgabe `vrcgruppe` in `inc/core/tasks.php`,
Tests `tools/tests/vrcgruppe_test.php` (nur VRChat-Attrappe).

## 1. In VRChat (einmalig, durch die Besitzerin)

1. Neues VRChat-Konto anlegen (eigene E-Mail-Adresse, starkes Passwort im Passwort-Manager, **2FA einschalten**).
   Name z. B. „GhostNode-Gruppe“. Nicht mit dem Hauptkonto verknüpfen, nicht für Spielen benutzen.
2. Mit dem **Hauptkonto** das neue Konto in die Gruppe „GhostNode Labs“ einladen und beitreten lassen.
3. Mit dem Hauptkonto eine eigene Rolle anlegen, z. B. „GhostNode-Bot“, nur mit diesen Rechten:
   - Gruppeneinladungen verwalten (`group-invites-manage`) – Beitrittsanfragen annehmen/ablehnen *(siehe „unsicher“ unten)*
   - Mitglieder entfernen (`group-members-remove`) – Kick
   - Banne verwalten (`group-bans-manage`) – nur wenn über die Zentrale gebannt werden soll
   - Gruppenkalender verwalten (`group-calendar-manage`) – Events
   - Ankündigungen verwalten (`group-announcement-manage`) – Gruppen-Beiträge
   - Gruppen-Protokoll ansehen (`group-audit-view`) – optional, für die Moderation
   **Nicht** vergeben: Rollen verwalten, Gruppendaten ändern, Besitz übertragen, „*“ (alle Rechte).
4. Dem zweiten Konto nur diese Rolle geben. Die Gruppe bleibt beim Hauptkonto (nie übertragen).
5. Gruppen-ID notieren: Link der Gruppe auf vrchat.com → `https://vrchat.com/home/group/grp_…` → der Teil `grp_…`.

## 2. In der Zentrale (Nexus & Apps → 👥 VRChat-Gruppe)

1. **Bestätigen** mit Passwort + 2FA der Webseite (gilt 5 Minuten; dieselbe Bestätigung wie bei Server-Aufträgen).
2. **Anmelden**: Benutzername/E-Mail und Passwort des zweiten Kontos aus dem Passwort-Manager, danach den VRChat-2FA-Code.
   Das Passwort geht einmal an VRChat und wird nie gespeichert – nur das Sitzungs-Cookie, verschlüsselt.
3. **Kriterien & Schalter**: Gruppen-ID eintragen, Hauptschalter an, gewünschte Funktionen an. Beim Speichern prüft die Webseite die Gruppe
   (Gruppenkonto ist Mitglied, nicht Besitzer) und zeigt fehlende Rechte.
   - Beitrittsanfragen: „abrufen und bewerten“ zuerst allein laufen lassen; „eindeutige Treffer automatisch annehmen“ erst einschalten,
     wenn die Bewertungen passen. Pflicht ist immer: verknüpftes, aktives GhostNode-Konto, nicht auf Bann- oder Warnliste.
     Optional: Vertrauensstufe und Mindestalter des VRChat-Kontos. Abgelehnt wird nie automatisch.
   - 18+: Die Gruppe ist standardmäßig jugendfrei – 18+ wird dann nie betrachtet. Nur wenn die Gruppe ausdrücklich als 18+-Gruppe
     eingestellt ist (Haken + „18+“ eintippen), ist „Verified 18+“ Pflicht – automatisch UND von Hand, für alle (auch die Besitzerin), nie bei Not-Aus.
   - Events: jedes Event einzeln mit „Freigeben“ markieren (Standard aus). Nur öffentliche, jugendfreie Termine; Serien und Abo-Termine nicht.
     Übertragen wird der Text, der bei der Freigabe galt. Ändert jemand danach Titel, Beschreibung oder Ort, bleibt in VRChat der alte Text
     stehen und die Zentrale zeigt „Neu freigeben“; Zeitänderungen und Absagen werden weiter automatisch gespiegelt. Fällt der neue Text durch
     den 18+-Filter, wird das Event sofort gelöscht. Funktion „Events“ ausschalten löscht alle übertragenen Events; Löschen läuft auch bei Not-Aus.
   - Ankündigungen: Quellen wählen; höchstens 3 Beiträge je 24 Std. Beim ersten Lauf einer Quelle wird nur gemerkt, was es schon gibt.
4. Moderation (🛡 Gruppen-Moderation): Rechte `vrcgroup.moderate` (annehmen, ablehnen, entfernen, Listen laden) und `vrcgroup.ban`
   (bannen, entbannen) in „Rollen & Rechte“ vergeben. Die Besitzerin darf immer alles.

## 3. Betrieb

- Läuft mit der Aufgabe „👥 VRChat-Gruppenkonto“ (`cron.php`, alle 5 Minuten, mit Sperre). Mindestabstände: Anfragen 10 min,
  Events 15 min, Ankündigungen 30 min; Budget je Stunde (Standard 30 Aufrufe, höchstens 60, davon ein Drittel – mind. 5 – nur für die
  Moderation von Hand); höchstens 5 Profil-Abrufe je Lauf, Profile 24 Std. gemerkt; bei „zu vielen Anfragen“ (429) Pause mit
  wachsender Wartezeit (2, 4, 8 … höchstens 60 Minuten).
- Moderation: jeder Knopf hat einen eigenen Einmal-Schlüssel (15 Minuten); Entfernen nur aus der geladenen Mitgliederliste, Bannen nur
  Mitglieder/Anfragende (die Besitzerin jeden); geschützt sind Gruppenkonto, Gruppenbesitzer, Hauptkonto und Team mit `vrcgroup.*`.
- Ankündigungen: vor dem Senden wird neu geprüft (noch vorhanden, jugendfrei). Bei einer Zeitüberschreitung bleibt der Beitrag
  „Zustellung unklar“ und wird nie automatisch wiederholt (in VRChat nachsehen).
- Pausiert bei Not-Aus (Panik), Wartungsmodus, abgelaufener Sitzung, VRChat-Bremse und ohne Gruppe/Konto.
- **Sitzung abgelaufen**: Cookie wird gelöscht, alles pausiert, Meldung einmal in der Zentrale, im Ereignis-Log (→ Discord über
  „📣 Logs → Discord“, Bereich 🥽 Nexus) und optional als Push. Dann einfach wieder bestätigen und neu anmelden.
- Abmelden löscht das Cookie auf der Webseite und meldet die Sitzung bei VRChat ab.
- Alles steht im Ereignis-Log, Verwaltungs-Aktionen zusätzlich im Audit-Log (mit der handelnden Person).

## Risiko

Die VRChat-API ist inoffiziell. GhostNode fragt selten ab und benutzt nur das zweite Konto. VRChat kann dieses zweite Konto trotzdem
einschränken oder sperren – das Hauptkonto und der Besitz der Gruppe sind davon nicht betroffen.

## Unsicher (bewusst vorsichtig umgesetzt)

- Welches Gruppenrecht genau das Annehmen/Ablehnen von Beitrittsanfragen erlaubt, steht nicht eindeutig in der Community-Beschreibung –
  vermutlich „Gruppeneinladungen verwalten“. Fehlt es, meldet die Zentrale beim Lauf „Keine Berechtigung“.
- Serien-Termine (Wiederholungen) und Bilder werden nicht in den Gruppenkalender übertragen.
- Gruppen-Beiträge nutzen `POST /groups/{id}/posts` (sichtbar nur für die Gruppe, ohne Massenbenachrichtigung); das ältere
  `/groups/{id}/announcement` wird nicht benutzt.
