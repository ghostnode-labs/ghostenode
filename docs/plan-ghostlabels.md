# GhostLabels – Bauplan (noch kein Code)

Stand der Recherche: 2026-12-30 (UTC). Ziel: eigener Bluesky-Labeler von GhostNode für freiwillige, rein informative Abzeichen.

**Gelesene Stände** (Belege verweisen mit Kürzel darauf):

| Kürzel | Quelle | Stand |
|---|---|---|
| [SPEC] | github.com/bluesky-social/atproto-website, `src/app/[locale]/specs/…` (= atproto.com/specs/label, /oauth, /cryptography, /event-stream, /did) | 1715cd5, 2026-12-23 |
| [ATP] | github.com/bluesky-social/atproto (PDS, AppView `packages/bsky`, `packages/ozone`, `packages/api`) | 83c6d6c, 2026-12-30 |
| [OZ] | github.com/bluesky-social/ozone (`HOSTING.md`, `LICENSE*`) | c8d2d9e, 2026-12-18 |
| [DOCS] | github.com/bluesky-social/bsky-docs (`docs/advanced-guides/moderation.md`, `rate-limits.md`) | fd3d7f8, 2026-08-18 |
| [APP] | github.com/bluesky-social/social-app | f48f479, 2026-12-29 |
| [PLC] | web.plc.directory/spec/v0.1/did-plc, github.com/did-method-plc/did-method-plc | 0a286ed, 2026-12-23 |
| [SKY] | github.com/skyware-js/labeler (npm `@skyware/labeler` 0.2.0) | cc90d08, 2025-11-08 |

---

## 0. Das Wichtigste vorab

1. **Abzeichen sieht nur, wer den Labeler abonniert hat.** Bluesky zeigt Labels nur von abonnierten Labelern (höchstens 20, davon ist Blueskys Moderation immer einer) [DOCS moderation.md „Labeler subscriptions“; APP `src/lib/constants.ts` MAX_LABELERS=20; ATP `packages/api/src/moderation/decision.ts` addLabel]. Technisch sind die Labels trotzdem weltweit öffentlich abrufbar.
2. **`queryLabels` allein reicht nicht.** Die Bluesky-AppView holt Labels nur über den WebSocket `subscribeLabels`, speichert sie bei sich und liefert von dort aus [ATP `packages/bsky/src/data-plane/server/label-subscription.ts`]; ebenso [OZ HOSTING.md: „WebSockets … will be used to pull labels“]. Einschränkung: der Produktivbetrieb von Bluesky ist nicht vollständig öffentlich; dass er sich wie die Referenz verhält, ist sehr wahrscheinlich, aber nicht von uns prüfbar.
3. **Abzeichen als Profil-Label, nicht als Konto-Label.** URI = `at://<did>/app.bsky.actor.profile/self`. Dann erscheint das Abzeichen nur am Profil (und in Profil-Listen), nicht an jedem Beitrag, und selbst wenn jemand in seinen Einstellungen „Ausblenden“ wählt, wird **nichts ausgeblendet** [DOCS „Label targets“; ATP `packages/api/src/moderation/decision.ts` (filters nur bei Ziel account/content) und `util.ts` interpretLabelValueDefinition (profile: nur profileList/profileView)]. Das erfüllt „blendet nie Beiträge aus“ technisch.
4. **Widerruf holt Kopien nicht zurück.** Labels sind signiert und können archiviert werden.

---

## 1. Was ein Labeler braucht

### 1.1 Bausteine

| Baustein | Inhalt | Beleg |
|---|---|---|
| Eigenes Konto (DID) | getrenntes Dienstkonto, nie ein persönliches | [OZ HOSTING.md] |
| PLC-Eintrag | `verificationMethods.atproto_label` (did:key, secp256k1 oder P-256) und `services.atproto_labeler` = `{type:"AtprotoLabeler", endpoint:"https://labels.<kurz>"}` (ohne Pfad, Port 443) | [SPEC label „Labeler Service Identity“] |
| Datensatz | `app.bsky.labeler.service/self` im Repo des Kontos, mit `policies.labelValues`, `labelValueDefinitions`, `createdAt` | [ATP lexicons `app/bsky/labeler/service.json`] |
| `com.atproto.label.subscribeLabels` | WebSocket, `cursor` | [ATP lexicons; SPEC label „Label Distribution Endpoints“] |
| `com.atproto.label.queryLabels` | HTTP, `uriPatterns` (Präfix mit `*`), `sources`, `limit` ≤ 250, `cursor` | wie oben. Für die Anzeige nicht nötig, für Prüfer/andere Apps sinnvoll |

### 1.2 Label und Signatur

- Felder: `ver:1, src, uri, cid?, val (≤128 Bytes, a–z und -), neg?, cts, exp?, sig` [SPEC label].
- Signatur: Objekt ohne `sig` (mit `ver`, ohne `$type` und ohne Zusatzfelder) als DRISL-CBOR (deterministisch) → SHA-256 → ECDSA, **64 Byte r‖s, low-S Pflicht** [SPEC label „Signatures“, cryptography Z. 33–42].
- Die AppView verwirft unsignierte oder falsch signierte Labels **ohne Rückmeldung**; bei Fehlschlag löst sie die DID neu auf (Schlüsselwechsel) [ATP label-subscription.ts `store`/`verify`].
- Kein `neg`-Feld, wenn false [SPEC].

### 1.3 Negation, Ablauf, Reihenfolge

- Rücknahme = neues Label mit gleichem `src`, `uri`, `val`, `neg:true`, neuerem `cts` [SPEC „Negation and Expiration“].
- Die AppView überschreibt je (src, uri, cid, val) **in Stream-Reihenfolge** (ohne `cts`-Vergleich) [ATP label-subscription.ts]. Die Reihenfolge muss also immer stimmen.
- Im Stream darf das ursprüngliche Label nach der Negation entfallen, **die Negation bleibt** [SPEC „Label Distribution Endpoints“].
- `exp`: abgelaufene Labels werden nicht mehr ausgegeben [ATP `data-plane/server/routes/labels.ts`]. v1 nutzt kein `exp`.
- `seq`: streng steigend, nie wiederverwendet. `cursor=0` = alles von vorn; Cursor in der Zukunft = Fehler-Frame `FutureCursor` [SPEC event-stream Z. 82–94]. Die AppView fängt nach einem Neustart bei 0 an und setzt bei Verbindungsabbruch beim letzten `seq` fort; einen zurückgesetzten Zähler behandelt der Code **nicht** (sie würde dauerhaft hängen).
  → **Entwurf:** `seq = max(letzte+1, Unixzeit in Millisekunden)`. So bleibt `seq` auch nach dem Zurückspielen eines alten Backups steigend.
- Rahmen: je WebSocket-Binärnachricht zwei CBOR-Objekte hintereinander: Kopf `{op:1,t:"#labels"}` (Fehler: `{op:-1}`), dann `{seq, labels:[…]}` [SPEC event-stream; ATP `packages/xrpc-server/src/stream/frames.ts`].
- Grenzen der AppView je Labeler: **5/s, 10.000/h, 100.000/Tag** [DOCS rate-limits.md „Label Limits“].

### 1.4 Verhalten bei Ausfall

- Schon übernommene Labels liegen in der AppView-Datenbank und **bleiben sichtbar**, auch wenn unser Dienst aus ist. Die AppView versucht es laufend neu (in der Referenz jede Sekunde) [ATP label-subscription.ts].
- Folge: **„Dienst abschalten“ entfernt kein Abzeichen.** Entfernen geht nur über Negationen. Neue Wünsche und Widerrufe kommen erst an, wenn der Dienst wieder läuft.
- Unsicher: wie die Produktiv-AppView nach sehr langem Ausfall reagiert (ob sie den Labeler irgendwann verwirft).

---

## 2. Wo liegt das Labeler-Konto?

### 2.1 Auf GhostSky (eigener PDS) – **empfohlen**

Ablauf (alles offizielle Methoden, gegen `127.0.0.1` wie im Modul 90-sky.sh):

1. `ghostnode sky konto anlegen labels` → `ghostnode sky konto name labels labels.<kurz>` (Nachweis per DNS-TXT).
2. `com.atproto.identity.requestPlcOperationSignature` → **E-Mail-Code an das Konto** (ja, Mailtoken ist nötig; das Konto braucht eine E-Mail, der PDS braucht SMTP) [ATP `packages/pds/src/api/com/atproto/identity/requestPlcOperationSignature.ts`].
3. `signPlcOperation` (Token Pflicht, volle Sitzung, kein App-Passwort) → `submitPlcOperation` [ATP ebd.]. Der PDS prüft, dass sein Rotationsschlüssel, `atproto_pds`, Signierschlüssel und Handle erhalten bleiben; `atproto_label` und `atproto_labeler` kommen nur dazu.
4. `com.atproto.repo.putRecord` für `app.bsky.labeler.service/self`.

Passwort: Das Script setzt für die Einrichtung per Verwaltungs-API ein zufälliges Passwort (wie `sky konto passwort`), nutzt es im Speicher und setzt danach ein neues. **Niemand muss ein Passwort eingeben oder speichern.** Nur der Mail-Code wird am Terminal abgefragt.

Damit die AppView das Konto sieht, muss GhostSky beim Relay gemeldet sein (`PDS_CRAWLERS`, Vorgabe bsky.network in 90-sky.sh).

### 2.2 Bei Bluesky (bsky.social)

Gleicher Ablauf, Handle per DNS-TXT. Vorteil: läuft unabhängig von unserem PDS. Nachteil: US-Anbieter (nach den Projektregeln nur als gekennzeichnete Ausweichlösung), Passwort-Eingabe im Script nötig.

### 2.3 Risiken und Rückweg

| Risiko | Gegenmittel / Rückweg |
|---|---|
| PDS übernommen oder `sky.env` (PLC-Rotationsschlüssel) verloren | eigener **Wiederherstellungs-Schlüssel** an erster Stelle der `rotationKeys`, offline verwahrt; 72-Stunden-Fenster zum Überschreiben [PLC „Key Rotation & Account Recovery“]. Optional, aber empfohlen |
| Server weg | Backup (PDS-Daten + sky.env + Label-Schlüssel + Label-Protokoll) zurückspielen |
| Konto soll umziehen | atproto-Kontomigration; dabei `atproto_labeler` und `atproto_label` ausdrücklich mitnehmen. DID bleibt, Abonnements bleiben |
| Labeler aufgeben | erst alle Labels negieren und einige Tage ausliefern, dann Datensatz löschen und beide PLC-Einträge entfernen [SKY `scripts/plc.ts` plcClearLabeler zeigt den Weg] |
| Bluesky moderiert den Labeler | möglich; kein technisches Gegenmittel |

GhostSky muss dafür eingerichtet sein (**unsicher, ob das auf dem Server schon so ist**).

---

## 3. Ozone oder eigener kleiner Dienst

| | Ozone | @skyware/labeler | eigener Dienst |
|---|---|---|---|
| Lizenz | MIT **oder** Apache-2.0 [OZ LICENSE] – mit AGPL-3.0-only verträglich | MPL-2.0 [SKY LICENSE] – verträglich (dateiweise) | AGPL-3.0-only |
| Teile | Node, Weboberfläche, Daemon, **PostgreSQL** (Vorlage zusätzlich Caddy, Watchtower) | Node, fastify 4, libsql/SQLite, noble, atcute | Node ≥ 22, **keine npm-Pakete** |
| Aufwand Server | laut HOSTING.md 2+ GB RAM, 40+ GB (die Website-Anleitung nennt 1–2 GB) | klein (< 150 MB, Schätzung) | < 80 MB (Schätzung) |
| Pflege | aktiv (Commit 2026-12-18), viele Updates, DB-Migrationen | wenig: npm 0.2.0, letzter Commit 2025-11 | wir; kleiner, stabiler Protokollteil |
| Sicherheit | große Angriffsfläche (Admin-Web, Moderationsfunktionen, die wir nicht brauchen) | Netz-Endpunkt `emitEvent` zum Labeln; Signierschlüssel im selben Prozess | nur zwei lesende Endpunkte; kein Schreib-Endpunkt von außen |
| Passt zum Zweck | für Moderation mit Meldungen gebaut | ja | ja |

**Empfehlung: eigener kleiner Dienst** `ghostnode-labels` in Node (vorhandenes `install_node`, Node ≥ 22 wie socialapi), ca. 400–600 Zeilen:

- Node liefert HTTP-Server und secp256k1-Signatur mit `dsaEncoding:'ieee-p1363'` mit (auf Node 22.24 ausprobiert: 64 Byte). Selbst zu schreiben: low-S-Normalisierung, DRISL-CBOR für unsere wenigen Typen, WebSocket nur senden.
- Speicher: **eine nur anhängende Datei** (JSON je Zeile) in `/var/lib/ghostnode-labels/`, keine Datenbank. Bei einigen tausend Labels völlig ausreichend; Backup = Datei.
- Als Vergleich gelesen (im Kommentar nennen): [SKY `LabelerServer.ts`], [ATP ozone `mod-service/util.ts` signLabel]. Die CBOR-/Signatur-Tests zusätzlich gegen feste Vektoren prüfen, die einmalig mit der Referenz erzeugt werden (nur Testdaten, keine Laufzeit-Abhängigkeit).

Verworfen: PHP-Daemon (WebSocket-Server und Dauerlauf müssten komplett selbst gebaut werden).

### Aufbau: Web wünscht, Dienst signiert

- Die Webseite (PHP, SQLite/MySQL) speichert nur **Wünsche und Einwilligungen**. Sie kennt den Signierschlüssel nie.
- Der Dienst holt alle 10 s den **Soll-Stand** (`labelsync.php`, gemeinsames Geheimnis, TLS): Liste aus (did, val, an|aus). Er vergleicht mit seinem Protokoll und signiert nur die Unterschiede.
- „aus“-Einträge bleiben in der Liste. So werden verlorene Negationen nach einem Backup-Rückspiel automatisch nachgeholt.
- Schutz: Antwort ohne `ok`/`vollstaendig` wird ignoriert; Drossel ≤ 4/s; Obergrenze für neue `flauschbande`/`ghostnode-team` je Tag (Vorschlag 25/5); fehlende Zeilen bedeuten nie „entfernen“ (nur ausdrückliches „aus“).
- Öffentlich (nginx → 127.0.0.1): nur die zwei `/xrpc/…`-Lese-Endpunkte, `/xrpc/_health`; alles andere 404. `createReport` wird nicht angeboten.

### Abzeichen-Werte

| val | Name (de) | Vergabe |
|---|---|---|
| `furry` | Furry | selbst |
| `fursuiter` | Fursuiter | selbst |
| `dj` | DJ | selbst |
| `vrchat-creator` | VRChat Creator | selbst |
| `artist` | Artist | selbst |
| `convention` | Convention-Gast | selbst |
| `flauschbande` | Flauschbande | Besitzerin/Beauftragte + Zustimmung der Person |
| `ghostnode-team` | GhostNode Team | Besitzerin + Zustimmung |

Je Definition: `severity:"inform"`, `blurs:"none"`, `defaultSetting:"warn"` (= Abzeichen anzeigen), `adultOnly:false`, Sprachen de + en. Beschreibung der Selbstwahl-Abzeichen: „Selbst gewählt, nicht geprüft.“
Datensatz: `subjectTypes: []`, `reasonTypes: []` → die App bietet den Labeler nicht als Meldestelle an [APP `ReportDialog/index.tsx` Z. 212–241]. Kontakt steht in der Profilbeschreibung. Keine 18+-Werte; die Liste ist fest im Code (Dienst lehnt alles andere ab). Einen Wert später nie mit neuer Bedeutung wiederverwenden.

---

## 4. Nachweis „das Bluesky-Konto gehört mir“

### 4.1 AT-Protokoll-OAuth in PHP – **empfohlen**

Für reine Anmeldung genügt der Umfang `atproto` [SPEC oauth „Authorization Scopes“]. Konkret nötig:

1. **Client-Metadaten** öffentlich unter `https://<domain>/labels-client.json` (Status 200, `application/json`, keine Weiterleitung): `client_id` (= diese URL), `application_type:"web"`, `grant_types:["authorization_code"]`, `response_types:["code"]`, `scope:"atproto"`, `redirect_uris:["https://<domain>/labels.php?cb=1"]`, `dpop_bound_access_tokens:true`, `token_endpoint_auth_method:"none"` (öffentlicher Client; ein Webdienst darf das [SPEC „Types of Clients“]). Kein Client-Schlüssel nötig.
2. **Identität auflösen:** Handle → DID (DNS-TXT `_atproto.` bzw. `/.well-known/atproto-did`), DID-Dokument (plc.directory oder did:web), Handle in beide Richtungen prüfen.
3. PDS → `/.well-known/oauth-protected-resource` → Autorisierungsserver → `/.well-known/oauth-authorization-server`; Pflichtfelder und `issuer` prüfen.
4. **PAR** (POST) mit `state`, **PKCE S256**, `login_hint`, mit **DPoP** (ES256, je Ablauf neues P-256-Schlüsselpaar, `openssl_pkey_new`); auf `use_dpop_nonce` mit `DPoP-Nonce` wiederholen.
5. Weiterleitung mit `client_id` + `request_uri`.
6. Rückkehr: `state` (einmalig, an Sitzung gebunden) und `iss` prüfen → Token-Anfrage (DPoP + `code_verifier`).
7. **Pflicht:** `sub` = erwartete DID, `scope` enthält `atproto`, Autorisierungsserver ist wirklich der der DID. Danach Token **sofort verwerfen** – nichts speichern.

Umsetzung: neues `inc/modules/atproto_oauth.php`; alle Abrufe über `net_fetch()` (netguard: SSRF-Schutz, Antwort-Kopfzeilen vorhanden) mit `redirects=0`, kleinen Größen- und Zeitgrenzen. DER→r‖s wie bei JWT üblich (kein low-S nötig für JWT [SPEC cryptography]).

### 4.2 Alternativen

| Weg | Bewertung |
|---|---|
| App-Passwort | nein – Passwort bei uns |
| Einmal-Code als Beitrag/Profiltext veröffentlichen | kein Passwort, aber öffentliche Spur, umständlich; nur Notlösung |
| Domain-Handle per DNS | beweist nur die Domain, nicht das Konto |

### 4.3 GhostID nötig?

**Nein (Empfehlung).** OAuth beweist das Konto allein; ohne GhostID fallen weniger Daten an und die Community ohne Einladung kann mitmachen. Nach dem Nachweis gilt 30 Minuten eine eigene Sitzung (`labels_did`, CSRF-Token), in der man wählen, abwählen, einsehen und alles löschen kann. Ist man zusätzlich mit GhostID angemeldet, kann man freiwillig verknüpfen (dann auch in „Mein Bereich“, Datenexport, Kontolöschung). Für Vergabe (Flauschbande/Team) braucht nur die vergebende Person eine GhostID mit Recht.

---

## 5. Daten, Rechte, Sicherheit, Datenschutz

### 5.1 Tabellen (additiv, SQLite + MySQL; neue Migration in `inc/core/site.php`; Präfix `lbl_`, weil `gl_` GhostLinks gehört)

| Tabelle | Spalten |
|---|---|
| `lbl_person` | did (PK), user_id NULL, age_ok, first_seen, updated |
| `lbl_badge` | did, val (PK zusammen), state `on|off|invited`, source `self|grant`, granted_by NULL, consent_version, consented_at, changed_at, invite_expires NULL |
| `lbl_block` | did (PK), reason, by_user, at (Missbrauch: keine neuen Abzeichen) |
| `lbl_log` | id, at, actor (user_id oder `self`), did, val, action (ohne IP) |
| `lbl_state` | OAuth-Zwischenstand (state, did, Verifier, DPoP-Schlüssel verschlüsselt über `crypto_encrypt('labels', …)`), 10 Minuten, einmalig |

Handles werden nicht gespeichert (zur Anzeige frisch auflösen, kurz zwischenspeichern). Keine Bluesky-Token.

### 5.2 Rechte, Not-Aus, Audit, Missbrauch

- `labels.flausch` (Flauschbande vergeben/entziehen): nie über Systemrollen von selbst (in `ROLE_ROOT_GRANT_PERMS`), Besitzerin vergibt einzeln.
- `labels.manage` (Pause, Sperren, Abzeichen entziehen, Protokoll).
- `ghostnode-team`: nur echte Besitzerin (`roles_is_real_owner`). **Widerspricht der Hauptregel „RootAdmin ohne Limits“ → Frage 3.**
- Einladung (grant): Recht-Inhaber nennt Handle → `invited` (nichts öffentlich, verfällt nach 30 Tagen) → Person meldet sich per Bluesky an, liest den Hinweis, stimmt zu → `on`. Ablehnen oder ignorieren hat keine Folgen.
- Pause (Schalter) und Wartungsmodus: keine **neuen** Abzeichen; Abwählen und Entziehen gehen immer. Zusätzlich Knopf „alle Abzeichen eines Werts zurückziehen“. Der NSFW-Not-Aus betrifft GhostLabels nicht (keine 18+-Inhalte).
- Audit: jede Vergabe/Entzug/Sperre/Pause über `audit('labels.…')`, DID gekürzt.
- Missbrauch: Ratenbegrenzung je IP (Anmeldestart) und je DID (z. B. 20 Änderungen/Tag, verhindert Flattern), CSRF, Sperrliste, feste Werteliste, Drossel und Tagesdeckel im Dienst.
- Falsche Selbstangaben (z. B. „DJ“) sind möglich – deshalb „nicht geprüft“ in der Beschreibung.

### 5.3 Löschung und Auskunft

- „Alle Abzeichen entfernen und Daten löschen“: setzt alle auf `off`, löscht Verknüpfung und Einwilligungsdetails; **übrig bleiben (did, val, off)** für die Negation.
- GhostID-Löschung: Regeln in `inc/modules/konto_loeschen.php` (`KL_REGELN`; der Test `konto_loeschen_test.php` verlangt das), Export in `me_export()`.
- Ohne GhostID: Auskunft/Export auf `labels.php` nach Bluesky-Anmeldung.
- Gelöschte Bluesky-Konten: monatlicher Lauf prüft DIDs (Tombstone/inaktiv) → `off` + Daten löschen.

### 5.4 DSGVO (**Laienrecherche, keine Rechtsberatung**)

- Rechtsgrundlage: **ausdrückliche Einwilligung je Abzeichen**, Art. 6 Abs. 1 lit. a; vorsorglich auch Art. 9 Abs. 2 lit. a. Widerruf jederzeit (Art. 7 Abs. 3).
- Besondere Kategorien: „Furry“ oder „Fursuiter“ sind Hobby/Fandom und in Art. 9 Abs. 1 nicht genannt. Außenstehende könnten daraus aber Vermutungen (z. B. zur sexuellen Orientierung) ziehen. Der EuGH hat auch **indirekt** offenbarende Daten unter Art. 9 gefasst (C-184/20, 01.08.2022; hier nur aus Sekundärquellen gelesen: insideprivacy.com, iapp.org). Ob das auf ein Fandom-Abzeichen passt, ist **unsicher** – die ausdrückliche Einwilligung deckt den Fall mit ab.
- Alter: Einwilligung selbst erst ab 16 (Art. 8, Deutschland) → Häkchen „Ich bin mindestens 16“.
- Empfänger: Bluesky Social, PBC (USA) und jede Stelle weltweit; plc.directory beim Nachsehen der DID. Drittland: Art. 49 Abs. 1 lit. a (ausdrückliche Einwilligung nach Hinweis), wie bei GhostSky in `gsky_datenschutz()` benannt. US-Hinweis nach Projektregel anzeigen.
- Öffentlichkeit: Über `subscribeLabels?cursor=0` kann **jeder die vollständige Liste** laden (wer welches Abzeichen hat). Das lässt sich nicht verhindern, weil die AppView ohne Anmeldung liest.
- Nach Widerruf: Bluesky zeigt das Abzeichen nach der Negation nicht mehr (meist binnen Minuten, nicht garantiert). Unser Stream behält die Negation mit DID und Wert – **daraus ist erkennbar, dass es das Abzeichen einmal gab**. Fremde Kopien der signierten Labels bleiben möglich und prüfbar.
- Außerdem: Zeile in `datenschutz.php`, Eintrag im Verarbeitungsverzeichnis; Aufbewahrung `lbl_log` 12 Monate (Vorschlag).

### 5.5 Hinweistext vor der Zustimmung (Entwurf)

> Dieses Abzeichen ist **weltweit öffentlich**. Jede Person und jeder Dienst kann abrufen, dass dein Konto es hat – auch als Teil einer Gesamtliste, und auch ohne Bluesky-Konto. Daraus können andere Schlüsse über dich ziehen. Du kannst es jederzeit abwählen; dann wird es in Bluesky entfernt. Kopien, die andere schon gespeichert haben, können wir nicht zurückholen, und in unserem Verzeichnis bleibt der Vermerk, dass es zurückgezogen wurde. Dabei gehen Daten in die USA (Bluesky) und an andere Stellen im Netzwerk.
> ☐ Ich bin mindestens 16 und willige ausdrücklich ein, dass „<Abzeichen>“ für @<handle> veröffentlicht wird.

Dazu auf der Seite: „Sichtbar ist es in Bluesky nur für Leute, die @labels.<kurz> abonnieren.“

---

## 6. Schlüssel

| Punkt | Festlegung |
|---|---|
| Erzeugung | einmalig auf dem Server: secp256k1 mit `openssl ecparam -name secp256k1 -genkey` (wie `sky_secrets`) |
| Ablage | `/etc/ghostnode/labels.key` (0600 root), Übergabe an den Dienst per systemd `LoadCredential=`; nie in Argumenten, Log, DB, HTML, Git |
| Weitere Geheimnisse | `/etc/ghostnode/labels.env` (0600): Sync-Geheimnis; Webseite bekommt nur dieses über FPM-Pool/`web.env` (wie `GN_LINKS_HOST`) |
| Öffentlich | `/etc/ghostnode/labels.public` (0640): DID, Handle, Endpunkt – für Status und Datenschutz |
| Rechte | Benutzer `gn-labels`, systemd gehärtet, nur 127.0.0.1, schreibt nur nach `/var/lib/ghostnode-labels` |
| Backup | `/etc/ghostnode` ist im Tagesbackup; neuer Haken `/etc/ghostnode/backup.d/labels.sh` für das Protokoll |
| Wechsel | `ghostnode labels schluessel-wechsel`: Dienst pausieren → neuer Schlüssel → PLC-Änderung (Mail-Code) → alle gespeicherten Labels neu signieren (`cts` unverändert) → starten [SPEC „Signature Lifecycle“] |
| Verlust | neuen Schlüssel erzeugen und wie beim Wechsel eintragen. Konto, DID und Abonnements bleiben, solange PLC-Rotation möglich ist |
| Diebstahl | Schlüssel allein genügt nicht, um Labels über unseren Endpunkt auszuliefern; trotzdem sofort wechseln |

Nie neu erzeugen, wenn ein Protokoll da ist und der Schlüssel fehlt (abbrechen, wie bei GhostSky).

---

## 7. Umsetzung

Etappen heißen L1–L5 (nicht E1–E5, um Verwechslungen zu vermeiden). Aufwand grob in Helfer-Durchläufen; Bauen = Sonnet (medium), Prüfen = Opus (high) laut CLAUDE.md, Tests führt der Lead selbst aus (PHP-Suite SQLite **und** MariaDB, `server_root_test.sh`). **Nur Attrappen**, keine echten Konten.

| Etappe | Inhalt und Dateien | Tests | Opus prüft | Umfang |
|---|---|---|---|---|
| **L1 Signier-Dienst** | `server/labels/{app.js,cbor.js,sign.js,ws.js,store.js,sync.js,package.json,README.md}` | `npm test`: CBOR/Signatur gegen feste Vektoren, low-S, Rahmen, Cursor/FutureCursor, seq nach „Rückspiel“, Negation und Verdichtung, queryLabels, Sync (leere/kaputte Antwort, Drossel, Deckel), falsche Upgrade-Anfragen, langsame Leser | Signatur, Schlüsselbehandlung, Grenzen gegen Überlast | M (1 Bau + 1 Prüfung) |
| **L2 Server-Modul** | `server/module/92-labels.sh` (Nummer prüfen), Einbindung in `server/ghostnode-root.sh` (laden, Befehl, Hilfe, Vervollständigung, update), nginx-Block mit WebSocket, `/.well-known`, Backup-Haken, `ROOTSERVER.md`; `ghostnode labels install|einrichten|status|check|an|aus|schluessel-wechsel|remove` | `tools/tests/labels_root_test.sh` (Attrappen für curl/systemctl/certbot/PDS-Antworten; Passwörter/Schlüssel nie in Ausgabe) | Rechte, Geheimnisse, PLC-Operation (nichts Vorhandenes überschreiben), Rückweg | L (1–2 + 1) |
| **L3 Selbstwahl** | Migration in `inc/core/site.php`; `inc/modules/atproto_oauth.php`, `inc/modules/ghostlabels.php`; `labels.php`, `labelsync.php`, `labels-client.json.php` (+ Rewrite); `assets/css|js/labels.*`; 4-Spalten-Raster, Seitenbild, `assets/i18n/site.tsv` | `tools/tests/atproto_oauth_test.php` (falscher `iss`/`sub`/`state`, fehlender scope, Nonce-Wiederholung, private Adressen), `ghostlabels_test.php` (Einwilligung, Abwahl, Sync-Format, Geheimnis), a11y, Seitenbilder, Emoji | OAuth komplett, CSRF, Sync-Endpunkt, Einwilligungstext | L (2 + 1) |
| **L4 Vergabe + Datenschutz** | Rechte in `inc/core/site.php`/`roles.php`; `inc/admin/ghostlabels_tab.php`; Einladung/Zustimmung; `datenschutz.php`, `konto_loeschen.php`, `me.php`-Export, Status (`inc/modules/status.php`), Hilfe, `docs/third-party.md` (falls nötig) | Rechte (auch „Ansicht als Rolle“), Pause, Sperre, Löschung, Export, Konto-Lösch-Test | Rechte, Löschung, „nichts öffentlich ohne Zustimmung“ | M (1 + 1) |
| **L5 Inbetriebnahme** | DNS, Befehle unten, Prüfung mit dem Konto der Besitzerin (von Hand, durch sie) | `ghostnode labels check`: Endpunkte, DID-Dokument, Datensatz, eine Testsignatur gegen den veröffentlichten Schlüssel | Schlussdurchsicht | S |

Gesamt: 5 Etappen, etwa 5–6 Bau- und 4 Prüfdurchläufe. L1 und L3 können parallel laufen (Schnittstelle = Sync-Format, vorher festlegen).

### DNS

| Name | Typ | Wert |
|---|---|---|
| `labels.<kurz>` | A (und AAAA, falls genutzt) | Server-IP |
| `_atproto.labels.<kurz>` | TXT | `did=did:plc:…` (nach dem Anlegen des Kontos) |
| `labels.sky.<domain>` | durch `*.sky.<domain>` gedeckt | nur für das Anlegen |

Achtung: Sobald es für `labels` eigene Einträge gibt, gilt ein `*`-Eintrag dafür nicht – A-Eintrag ausdrücklich setzen (steht so auch in 81-links.sh). Nicht zusätzlich als GhostLinks-Name `labels` anlegen (ein nginx-Block je Adresse; `labels` dort reservieren).

### Befehle für die Besitzerin (nach L1–L4)

```
ghostnode update
ghostnode sky status                                  # GhostSky muss laufen, mit Mailversand
ghostnode sky konto anlegen labels                    # mit E-Mail-Adresse für den Code
# DNS: A labels.<kurz>, TXT _atproto.labels.<kurz> = did=…
ghostnode sky konto name labels labels.<kurz>
ghostnode labels install --domain=labels.<kurz>
ghostnode labels einrichten                           # fragt nur den Code aus der E-Mail ab
ghostnode labels check
ghostnode backup
```

Optional vorher: eigenen Wiederherstellungs-Schlüssel erzeugen und offline ablegen (`--wiederherstellung=did:key:…`). Danach in der Zentrale `labels.flausch` an Beauftragte vergeben; in Bluesky `@labels.<kurz>` öffnen und abonnieren.

---

## 8. Entscheidungen (mit Empfehlung)

1. **Labeler-Konto auf GhostSky oder bei Bluesky?** → GhostSky (eigener Server, keine US-Pflicht, kein Passwort einzugeben).
2. **Welche Adresse?** → `labels.<Kurz-Domain>` für Handle und Endpunkt (welche Kurz-Domain ist eingerichtet?).
3. **„GhostNode Team“ wirklich nur du, auch nicht RootAdmin?** → Ja, so wie beschrieben, und als Ausnahme in CLAUDE.md festhalten (wie bei GhostLive).
4. **GhostID für die Selbstwahl verlangen?** → Nein, Bluesky-Anmeldung genügt; Verknüpfung freiwillig.
5. **„Furry“ und „Fursuiter“ getrennt?** → Ja, zwei Abzeichen (jede Person zeigt nur, was sie will).

## 9. Offen / unsicher

- Verhalten der Produktiv-AppView (Ausfall, Verzögerung, Schwellen) ist nur aus der Referenz abgeleitet.
- Ob GhostSky auf dem Server schon läuft, SMTP hat und beim Relay gemeldet ist.
- Darstellung in anderen Apps als Bluesky kann abweichen.
- Art.-9-Einordnung (5.4) ist Laienrecherche.
- Die Modulnummer 92 und die Migrationsnummer beim Bauen gegen den dann aktuellen Stand prüfen.
