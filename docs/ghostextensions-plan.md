# 🧩 GhostExtensions – eigener Integrations-Manager für GhostChat

Stand: 2026-12-19 · Status: Etappe 1 gebaut (Widgets „GhostPad-Dokument“ und „GhostCloud-Ordner“), Etappen 2–4 geplant.

GhostExtensions ersetzt in GhostChat (Matrix, Element Web/Desktop) den „Integrations-Manager“ **Scalar** von Element
(New Vector Ltd., UK; gehostet bei Amazon Web Services → US-Konzern, CLOUD Act/FISA). Wer in einem Raum auf
„Erweiterungen hinzufügen“ klickt, landet bei unserem eigenen Dienst auf der Hauptdomain. Es gehen **keine Daten an Dritte**.

## 1. Quellen (nur gelesen, eigene Umsetzung)

| Quelle | Wofür | Lizenz |
|---|---|---|
| MSC1957 „Integration manager discovery“ | `m.integrations` in `/.well-known/matrix/client` | Matrix-Spezifikation (Apache-2.0) |
| MSC1961 „Integration manager authentication“ | `/_matrix/integrations/v1/account/register` mit OpenID-Token, `account`, `account/logout` | Apache-2.0 |
| MSC2140 „Terms of service for IS/IM“ | `/_matrix/integrations/v1/terms` | Apache-2.0 |
| MSC1960 „OpenID information exchange for widgets“ | Ausblick (Widgets fragen selbst nach der Identität) | Apache-2.0 |
| Client-Server-API „OpenID“ + Server-Server-API `GET /_matrix/federation/v1/openid/userinfo` | Prüfung des OpenID-Tokens | Apache-2.0 |
| Element Web (`apps/web/src/ScalarAuthClient.ts`, `ScalarMessaging.ts`, `integrations/IntegrationManagers.ts`, Stand `develop` 2026-12) | wie Element den Manager tatsächlich anspricht (Pfade, `scalar_token`, postMessage-Befehle) | AGPL-3.0-only / GPL-3.0-only |
| Synapse v1.166.0 `docs/usage/configuration/config_documentation.md`, `synapse/app/homeserver.py` | Listener-Ressource `openid` | AGPL-3.0-only |
| Dimension (turt2live/matrix-dimension, GPL-3.0) | nur als bekanntes Vorbild genannt – **kein Code gelesen oder übernommen** | GPL-3.0 |

Kein fremder Code im Repository. Alle Funktionen sind neu geschrieben (`inc/modules/ghostext.php`, `ghostext.php`,
`assets/js/ghostext.js`, Root-Script `server/module/71-matrix.sh`).

## 2. Wie Element einen Integrations-Manager anspricht

### 2.1 Entdecken

* **Element-Konfiguration** (`config.json` auf chat.&lt;domain&gt;, schreibt das Root-Script):
  `integrations_ui_url = https://<domain>/ghostext.php`,
  `integrations_rest_url = https://<domain>/_matrix/integrations/v1`,
  `integrations_widgets_urls = []` (Element hängt dann **nie** das Manager-Token an Widget-Adressen),
  `setting_defaults["UIFeature.widgets"] = true`.
* **`/.well-known/matrix/client`** der Hauptdomain (MSC1957), nur wenn GhostExtensions an ist:
  `{"m.integrations": {"managers": [{"api_url": "https://<domain>/_matrix/integrations/v1", "ui_url": "https://<domain>/ghostext.php"}]}}`.
  Damit nutzen auch Element Desktop / andere Element-Installationen unseren Manager statt ihres Standards (Scalar):
  Element bevorzugt Manager des Homeservers vor dem der eigenen Konfiguration.
  Hinweis: Widgets, die über einen Manager aus der **eigenen** Element-Konfiguration gesetzt werden, lädt Element ohne Rückfrage;
  in anderen Element-Installationen fragt Element einmal „Widget laden?“. Das ist gewollt.

### 2.2 Anmeldung (Token-Tausch)

1. Element holt beim Homeserver ein OpenID-Token: `POST /_matrix/client/v3/user/{userId}/openid/request_token`
   → `{"access_token", "token_type": "Bearer", "matrix_server_name", "expires_in"}` (Synapse: 1 h).
2. Element schickt es an **`POST <rest>/register`** (Element) bzw. **`POST /_matrix/integrations/v1/account/register`** (Spezifikation).
3. GhostExtensions prüft:
   * `matrix_server_name` muss **genau** unser `server_name` sein – sonst `403 M_FORBIDDEN`, **ohne** irgendeinen fremden Server zu fragen
     (kein SSRF, keine Föderation).
   * Token-Format (1–512 Zeichen, nur URL-sichere Zeichen) – sonst `401 M_UNKNOWN_TOKEN`.
   * Abfrage beim **eigenen** Homeserver, lokal: `GET http://127.0.0.1:<port>/_matrix/federation/v1/openid/userinfo?access_token=…`
     → `{"sub": "@name:<server_name>"}`. Falsches/abgelaufenes Token → Synapse 401 → bei uns `401 M_UNKNOWN_TOKEN`.
     `sub` muss eine gültige Matrix-ID **dieses** Servers sein.
4. Antwort: `{"token": "gx1_…", "scalar_token": "gx1_…"}` (`token` = Spezifikation, `scalar_token` = was Element liest).
   Das Token ist zufällig (256 Bit), wird nur als SHA-256 gespeichert (`ghostext_tokens`), gilt **1 Stunde** und höchstens
   20 gleichzeitig je Konto. Element holt sich bei Ablauf selbst ein neues (es fragt `account`, bekommt 401 und tauscht neu).
5. `GET <rest>/account` (Token als `Authorization: Bearer`, `?scalar_token=` oder `?access_token=`) → `{"user_id": "@…"}`;
   `POST <rest>/account/logout` löscht das Token; `GET/POST <rest>/terms` → keine zusätzlichen Bedingungen
   (`{"policies": {}}` – es gelten Regeln und Datenschutz der Webseite, die bei der GhostID-Anmeldung schon gelten).

**Gesperrte Konten:** Synapse sperrt Konten ohne Recht `chat.access` („locked“, Abgleich alle 5 min). Gesperrte Konten bekommen
kein OpenID-Token mehr – also auch keinen Zugang zu GhostExtensions.

### 2.3 Föderation aus – nur `openid/userinfo` lokal

Synapse liefert `openid/userinfo` über die Listener-Ressource `openid` (bei eingeschalteter Föderation steckt sie in `federation`).
Bei ausgeschalteter Föderation schreibt das Root-Script jetzt `names: [client, openid]`. Der Listener ist nur auf
`127.0.0.1:18130` erreichbar; nginx gibt `/_matrix/federation/*` nach außen weiterhin **404**. Die Webseite fragt den Endpunkt
ausschließlich lokal (Einstellung `matrix_local_url`, nur `http://127.0.0.1:<port>` erlaubt). Damit ist die offene Aufgabe
„Integrationsassistent ohne Föderation: nur openid/userinfo“ erledigt.

### 2.4 Oberfläche im Element-Fenster (postMessage)

Element öffnet `ui_url?scalar_token=…&room_id=…&room_name=…&theme=…[&screen=…]` in einem Iframe. Die Seite spricht mit Element über
`window.parent.postMessage` (Scalar-Messaging): `get_widgets`, `can_send_event`, `set_widget`, `close_scalar` u. a.
Element nimmt nur Nachrichten aus genau diesem Iframe, mit genau dessen Herkunft und nur für den Raum, für den es geöffnet wurde.
Unsere Seite nimmt Antworten nur von `https://chat.<domain>` an und schickt nur dorthin.

## 3. Sicherheit

| Regel | Umsetzung |
|---|---|
| nur Konten des eigenen Homeservers | `matrix_server_name` + `sub` müssen zum eigenen `server_name` passen; nie ein fremder Server angefragt |
| Raum-Rechte (Power-Levels) | **Element setzt das Widget mit dem Zugang des Nutzers** (`im.vector.modular.widgets`-Zustand). Synapse prüft dabei die Power-Levels verbindlich (Standard: Moderator/50) – fehlen Rechte, lehnt **der Homeserver** ab. Vorher fragt die Oberfläche `can_send_event` und zeigt „Dir fehlen die Rechte“. Entscheidung: GhostExtensions bekommt **nie** das Zugangs-Token eines Nutzers und nutzt **keine** Admin-API – so kann der Manager selbst nie mehr, als die Person darf. |
| CSRF / Herkunft | API nur mit Bearer-Token (keine Cookies, keine Sitzung). Eigene Endpunkte (`gx/*`) prüfen zusätzlich `Origin` = eigene Webseite. CORS nur für `https://chat.<domain>`. Einbetten der Seite nur aus `https://chat.<domain>` (`frame-ancestors`). |
| kurzlebige Token | 1 h, nur Hash gespeichert, Abmelden löscht sofort, abgelaufene werden aufgeräumt |
| Audit | Anmeldung, Widget hinzugefügt/entfernt, Ablehnungen (fremder Server, fehlende Rechte nur in der Oberfläche) – ohne Dokument-Schlüssel und ohne Adressen |
| Not-Aus | Not-Aus der Webseite oder Wartung → alle Endpunkte `503`, Widget-Seiten zeigen „pausiert“; zusätzlich sperrt nginx GhostChat ganz (503). Ein externer Manager (Scalar) wird beim Not-Aus abgeschaltet und durch GhostExtensions ersetzt. |
| 🔞-Räume | keine Erweiterungen (Liste ausdrücklich freigegebener Arten ist in Etappe 1 leer). Geprüft werden die Raumliste der Webseite und die Ausschluss-Liste des Servers; fehlt die Liste → keine Erweiterungen (fail closed). Der Server entfernt dort außerdem jede Minute alle Widget-Zustände. |
| nie Daten an Dritte | Widgets zeigen nur eigene Dienste (GhostPad = docs.&lt;domain&gt;, GhostCloud = cloud.&lt;domain&gt;). Andere Adressen werden abgelehnt – auch auf der Widget-Seite selbst. Server-weit: das Synapse-Modul `gn_raumrechte` nimmt Widget-Zustände nur mit der Adresse der eigenen Widget-Seite an (kein `/addwidget` mit fremden Seiten, kein Jitsi-Widget); Entfernen geht immer. |
| Anmelde-Bremse | Nach 30 fehlgeschlagenen Anmeldungen je IP in 10 Minuten `429` ohne Anfrage an Synapse und ohne Audit-Eintrag (eigener Schlüssel, die Login-Sperre der Webseite bleibt unberührt). |
| Schlüssel im Link | CryptPad-Links enthalten den Schlüssel im `#`-Teil. Er steht im Widget **im `#`-Teil unserer Widget-Adresse** – Browser schicken ihn nie an den Server, er landet in keinem Protokoll. Hinweis in der Oberfläche: Widget-Zustände sind auch in verschlüsselten Räumen **nicht** Ende-zu-Ende-verschlüsselt; jede Person im Raum kann den Link sehen. |
| Token in der Adresse | Element hängt `scalar_token` an die Adresse der Oberfläche. Die Seite entfernt es sofort aus der Adresszeile; im Zugriffsprotokoll des Servers (nur root) kann es stehen – es gilt aber nur 1 h. |

## 4. Etappen

### Etappe 1 – Widgets (gebaut)
* **📝 GhostPad-Dokument**: Link auf ein CryptPad-Dokument (docs.&lt;domain&gt;, alle Dokument-Arten) → Widget mit eingebettetem
  Dokument und „In neuem Tab öffnen“.
* **☁️ GhostCloud-Ordner/Datei**: Freigabe-Link oder Ordner in Nextcloud (cloud.&lt;domain&gt;: `/s/…`, `/index.php/s/…`, `/f/…`,
  `/apps/files…`) → Widget-Karte mit „Öffnen“ (Nextcloud erlaubt kein Einbetten in fremde Seiten).
* Entfernen eigener Widgets (nur die, deren Adresse zu GhostExtensions gehört).

### Etappe 2 – Countdown/Event, Link-Widget (geplant)
* ⏳ Countdown / 📅 Event aus dem GhostCommunity-Kalender (öffentliche Termine, nie 18+-Clubs).
* 🔗 Link-/Webseiten-Widget **nur für eigene Domains** (Hauptdomain + eigene Dienste).

### Etappe 3 – Bots (geplant)
* 📣 Ankündigungs-Bot und 👋 Willkommens-Bot in einen Raum holen/entfernen. Weg wie beim Ankündigungs-Bot: die Webseite legt einen
  Auftrag in eine Ablage, der Root-Dienst prüft ihn erneut und handelt als Systemkonto. Vorher `can_send_event` (Einladen) bzw.
  Power-Level-Prüfung durch Synapse. Nie in 🔞-Räume.

### Etappe 4 – Brücken-Schalter, Sticker (geplant)
* 🔗 Discord/Telegram-Brücke je Raum ein/aus (gibt es schon auf dem Server – nur Oberfläche, Opt-in je Raum, deutlicher Hinweis:
  **US-Anbieter, CLOUD Act**, Nachrichten verlassen GhostNode).
* 😀 Sticker-/Emoji-Packs (eigene Packs, `im.ponies.room_emotes`), später.

## 5. Betrieb

```
ghostnode matrix erweiterungen ghostextensions|scalar|aus|status [--ja]
```

* **ghostextensions** (Standard): eigener Dienst auf der Hauptdomain, Widgets in Element an.
* **scalar**: externer Dienst von Element – nur mit Bestätigung (`EXTERN`) oder `--ja`, Warnung CLOUD Act (wie bisher).
* **aus**: kein Integrations-Manager, keine Widgets.
* Bestehende Installationen: war „integrationen an“ (Scalar) gesetzt, bleibt es Scalar; sonst gilt ab dem nächsten Update GhostExtensions.
* `ghostnode matrix integrationen an|aus` bleibt als alter Name erhalten (an = scalar, aus = aus).

Pfad-Entscheidung: Hauptdomain statt eigener Subdomain. Gründe: kein zusätzliches Zertifikat/kein neuer nginx-Block, die Webseite
(PHP, Datenbank, GhostPad/GhostCloud-Adressen, 🔞-Raumliste, Not-Aus) ist dort ohnehin; `/_matrix/integrations/v1/*` wird per Rewrite
auf `ghostext.php` gelegt (auf der Hauptdomain gibt es sonst keine `/_matrix`-Pfade). Nur `ghostext.php` darf von chat.&lt;domain&gt;
eingebettet werden; alle anderen Seiten bleiben `SAMEORIGIN`. Die Seite benutzt keine Anmeldung der Webseite (kein Cookie nötig).
