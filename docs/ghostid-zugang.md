# GhostID-Zugang zur Community – Entscheidungsnotiz

Stand: 18.12.2026 · Entscheidung der Besitzerin: **„GhostID = Nexus-Konto“** (ein Konto). GhostCommunity (`community.php`) nutzt
GhostProfile, Folgen, Gemerkt, Freunde, Blockieren, Clubs und Events **ohne VRChat** und **nie 18+**.

## 1. Bestand (vorher)

| Teil | Schlüssel | Woher |
|---|---|---|
| Webseiten-Konto (GhostID) | `users.id` | Anmeldung, Sitzung (`current_user()`) |
| VRChat auf der Webseite | `accounts.user_id` ↔ `accounts.vrc_id` (Modul-DB „vrchat“) | `vrc_save_account()` – eine GhostID je VRChat-ID; abgelaufene Sitzung löscht die Zeile |
| Nexus-Konto | `nexus_accounts.vrc_id` (= VRChat-ID) | angelegt von `nx_link_gn` (App), `nxweb_who` (nexus.php), `nx_web_verify18` |
| App-Gerät | `nexus_devices.token_hash` → `vrc_id`, `gn_uid` = GhostID | nur über „Mit GhostID verbinden“ (`nx_link_gn`); bleibt gültig, solange die GhostID aktiv ist und keine andere GhostID die VRChat-ID hält (`nx_gn_device_ok`) |
| Community-Daten | Spalte `vrc_id`/`author`/`owner`/`target` … in `comm_*`, `club_*`, `chat_blocks`, `sb_*` | `nc_who()` (App-Token) bzw. `nxweb_who()` (Webseite, braucht `vrc_account()` + Recht `vrcx.access`) |

Problem: `nxweb_who()` verlangt eine **verbundene VRChat-Sitzung**, `nexus.php` das Recht **`vrcx.access`**. Ohne VRChat gibt es keinen Schlüssel.

## 2. Entscheidung

1. **Neues Recht `community.use`** („GhostCommunity mit der GhostID“, Gruppe Community). Standard **an** für Mitglieder:
   Migration 19 (`site_community_seed`) gibt es der Registrierungs-/Mitgliedsrolle und jeder Rolle mit `vrcx.access`. **Gast nie**
   (nicht in `ROLE_GUEST_SAFE_PERMS`, Endpunkt verlangt Anmeldung).
2. **Eigener Weg** `community.php` (POST `act=…`) → `inc/modules/ghostid.php` (`gid_who`, `gid_action`). `nexus.php`/`nexuscomm.php`
   bleiben unverändert in ihren Rechten.
3. **Identität nur aus der Sitzung** (`gid_ident`), nie aus Parametern:
   1. VRChat auf der Webseite verbunden und genau diese GhostID an der ID → diese VRChat-ID (wie `nxweb_who`);
   2. sonst gültige App-Geräte mit `gn_uid` = GhostID → deren VRChat-ID (neueste Nutzung);
   3. sonst **`gn_<Konto-Nummer>`** im selben Schlüsselfeld (`vrc_id`), mit eigener Zeile in `nexus_accounts` (Name = Anzeigename der GhostID).
   Altbestand „VRChat-ID an mehreren GhostIDs“ → Fehler statt raten.
4. **Kennungs-Prüfung:** `nx_uid_ok()` bleibt streng (nur `usr_<UUID>` / 10 Zeichen `[0-9a-z]`). Neu `nx_cid_ok()` = VRChat-ID **oder**
   `^gn_[1-9][0-9]{0,9}$` – nur an SFW-Community-Stellen: `nc_profile`, `nc_follow`, Feed-Filter `author`, `nc_mod` (mute/ban),
   `cw_block`, Club-Ziele (clubs*.php außer Einlass), Zentrale `nx_ban`/`nx_comm`. Kollision unmöglich (Unterstrich nach 2 Zeichen,
   VRChat-IDs haben `usr_` oder keinen Unterstrich). Alles 18+, Alter, Verknüpfen, Direktchat, Spielzeug, Lizenzen und Steckbrief-Creator
   bleiben bei `nx_uid_ok()` → `gn_`-Konten bekommen dort nie etwas (z. B. `nx_age_grant_apply` lehnt ab).
5. **Nie 18+:** `gid_who()` setzt `_nsfw = false` und `_mod = false` immer (auch für Verified 18+). Erlaubt ist nur die Liste in
   `gid_action()`: `me, profile, profile_save` (nur SFW-Felder), `feed` (immer SFW, Modi following/saved), `thread, post` (immer SFW),
   `edit, delete, react, report, upload` (SFW), `save, follow, follows, friends, trends, inbox, blocks, block`, `club_*` (Liste
   `GID_CLUB_ACTS`, ohne Einlass/Paare/Vorlagen; `adult` wird verworfen, 18+-Clubs bleiben unsichtbar). Für Chaträume gilt `NW_ROOM_ACTS` (Abschnitt 5). Profile verlieren
   `nsfw_bio`, `nsfw_facts`, `link18`, `verified18`. Bilder nur SFW (`community.php?cmedia=`).
6. **VRChat-Aktionen** (`vrc_friends, locations, instance(s), world, groups, pulse` …) → klare Ablehnung „gehört zu VRChat“.
   „Freunde“ in GhostCommunity = **gegenseitiges Folgen**.
7. **Blockieren beidseitig** (`chat_blocks`, dieselbe Tabelle wie Chat): Blockieren beendet Folgen in beide Richtungen; Profil,
   Folgen, Faden, Antworten und Reaktionen zwischen beiden sind gesperrt, Beiträge in Feed/Inbox/Trends ausgeblendet. Die Besitzerin
   lässt sich nicht blockieren (Meldung ans Team).
8. **Sicherheit wie bisher:** `guard_post('community.use')` (angemeldet, Herkunft + CSRF-Token, Recht, 2FA-Hebel), Rate-Limit je Konto,
   Bann/Deaktivierung (`users.active = 0` → keine Sitzung), Ablauf (`user_expired`), „Ansicht als Rolle“ (Rechte der Vorschau-Rolle
   zählen), Nexus-Sperre (`nexus_accounts.banned`) und Community-Sanktionen (`comm_sanctions`) gelten auch für `gn_`-Konten.

## 3. Zusammenführen (`gid_merge`)

Auslöser: GhostCommunity bemerkt eine Verknüpfung (`gid_who`), „Mit GhostID verbinden“ in der App (`nx_link_gn`) oder VRC Nexus Web
(`nxweb_who`, nur wenn genau diese GhostID an der VRChat-ID hängt). Läuft in einer Transaktion; Fehler → nichts geändert, nächster Versuch später.

- **Sicherung zuerst:** alle betroffenen `gn_`-Zeilen als JSON in `gid_merges` (Modul-DB „vrchat“, bei Bedarf angelegt, bleibt stehen).
- **Profil:** Felder der VRChat-ID gewinnen; leere Felder werden aus dem GhostID-Profil ergänzt.
- **Sanktionen** (global `comm_sanctions` und je Raum `comm_srv_sanctions`): das Strengere gewinnt (Sperre, längste Stummschaltung, Notizen zusammen).
- **Lesestand:** der höhere. **Club-Mitgliedschaft:** aktiv vor anderem Status, dann die höhere Rolle. **Club-Bann:** der längere (0 = dauerhaft).
- **Listen** (Folgen in beide Richtungen, Gemerkt, Blockiert, Reaktionen, Zusagen, Punkte …): vereinigt, Doppelte fallen zusammen,
  „mir selbst folgen/blockieren“ fällt weg. **Beiträge, Bilder, Meldungen, Club-Beiträge, Tickets, Protokolle:** Autor umgeschrieben.
- Danach wird die `gn_`-Zeile in `nexus_accounts` entfernt. Fällt die Verknüpfung später weg (VRChat getrennt, Geräte widerrufen),
  entsteht ein **neues, leeres** `gn_`-Konto – die Daten bleiben bei der VRChat-ID (bewusst: ein Konto, keine Rückspaltung).

## 4. Migration

Nur **Site-Migration 19** (Daten): Recht `community.use` für Mitglieder (additiv, idempotent). `SITE_SCHEMA_VERSION` = 19
(16 und 17 kommen aus `main`, 18 ist auf einem anderen Zweig vergeben) – **Migration 18 muss vor dem ersten Einspielen dieses Zweigs
in `main` sein bzw. ihr Block vor 19 stehen**: eine Datenbank, die schon auf 19 steht, würde 18 sonst überspringen. Keine Schemaänderung an bestehenden Tabellen; `gid_merges` wird bei Bedarf angelegt.

## 5. Chaträume in GhostCommunity

Über **Austausch → Chaträume** können Mitglieder mit `community.use` auch ohne VRChat chatten. `community.php` prüft Sitzung und CSRF.
`gid_action()` leitet die zugelassenen `room_*`-Aktionen über `inc/modules/community_rooms.php` an `rooms.php` und `spaces.php` weiter.
Die handelnde Person kommt aus `gid_who()`. Übermittelte Kennungen bestimmen nur das Ziel.

- **Beitritt:** Öffentliche Räume sind über die Suche erreichbar. Je nach Einstellung kann man direkt beitreten, eine Anfrage stellen oder einen Einladungscode einlösen. Nicht gelisteten Räumen kann man nur per Einladungscode beitreten.
- **Rollen und Moderation:** `nx_cid_ok()` akzeptiert auch `gn_`-Kennungen für Rollenzuweisungen, individuelle Kanalrechte und Moderationsziele. Es gelten die vorhandenen Server- und Kanalrechte. Die Weboberfläche beschränkt Moderationsaktionen auf `NW_ROOM_MOD`. Bei Auszeiten und Sperren prüft `rm_need_above()` die Rangfolge über alle Kennungen der Person. Eine Serversperre gilt auch nach dem Trennen oder Wechseln des VRChat-Kontos auf demselben Server weiter (Abschnitt 7).
- **Kanäle:** Im Browser lassen sich nur Textnachrichten senden. Ende-zu-Ende-verschlüsselte Kanäle erscheinen als „🔒 nur in der App“. Im Web kann man solche Kanäle weder anlegen noch moderieren. Nachrichten darin lassen sich im Browser weder lesen noch senden, anheften oder melden.

### Abgrenzung und offene Frage

- ActivityPub (`nc_ap`): Beiträge von `gn_`-Konten haben keinen VRChat-Bezug; ob/wie sie föderiert werden, ist ungeprüft (**unsicher**).
- Globale Community-Moderation bleibt in VRC Nexus Web (`nexus.community`), nicht über diesen Weg.

## 6. Sicherheitsprüfung (18.12.2026) – Nachbesserungen

- **18+-Clubs:** Leitungs-Ziele (einladen, Rolle, sperren, Aufgabe, Leitung übergeben) prüfen `cl_target_ok()` – in 18+-Clubs nur echte
  VRChat-IDs (`nx_uid_ok`), nie `gn_`. Einladen in einen 18+-Club verlangt zusätzlich Verified 18+ mit NSFW an (wie der Beitritt, `ad_join_check`).
- **Zusammenführen:** Nexus-Sperre eines `gn_`-Kontos sperrt die VRChat-ID mit (sonst Bann-Umgehung durch Verknüpfen; `nx_link_gn` prüft danach
  erneut). Club-Ausschluss/-Sperre gewinnt gegen eine Mitgliedschaft der VRChat-ID (beendete Mitgliedschaft steht in der Sicherung).
  `club_events.created_by` wird mit umgeschrieben; Abgleich beim Umschreiben NULL-sicher.
- **Nie 18+:** eigene 18+-Beiträge lassen sich über GhostCommunity weder ändern noch löschen.
- **`community.php?cmedia=`** nutzt `gid_viewer()` – nur lesen, legt kein Konto an, führt nichts zusammen (keine Nebenwirkungen bei GET).
- **Dienst-/Bot-Konten** (`users.service_account`) nutzen GhostCommunity nicht.

## 7. Sperren über alle Kennungen (18.12.2026)

Eine Sperre/Sanktion gilt für **jede Kennung derselben Person** – sonst wäre „VRChat trennen“ (neues `gn_`-Konto) eine Bann-Umgehung.
`nc_person_ids()` (nexuscomm.php): **Person = GhostID-Konto** – `gn_<u>` und jede VRChat-ID, die mit Konto u verbunden ist oder war
(von einer VRChat-ID aus also auch die übrigen VRChat-IDs desselben Kontos, sonst wäre „anderes VRChat-Konto verbinden“ eine Umgehung).
Quellen: `accounts` (jetzt), Einstellung `vrc_last_<u>` (bleibt nach Trennen/Ablaufen), `nexus_devices.gn_uid`, `gid_merges`
(Zusammenführungen; dazu Zeilen `{"verbindung":"frueher"}`, die `vrc_save_account` beim Wechsel auf ein anderes VRChat-Konto anlegt).
Keine Ketten über ein weiteres GhostID-Konto hinaus. Alle Quellen entstehen nur aus einer echten VRChat-Anmeldung (nie vom Client gesetzt); `nx_link_gn` prüft die Sperre ebenso. Gelesen wird über alle Kennungen (`nc_sanction`, `nc_person_banned` in `gid_who`/`gid_viewer`,
`rm_sanction`, Rangfolge `rm_need_above`); gesetzt wird **eine** Zeile an der Ziel-Kennung, Einträge der anderen Kennungen fallen hinein –
Aufheben über eine Kennung hebt damit beide auf. Lesefehler → abgelehnt (fail closed). Keine Migration, keine neue Tabelle.
