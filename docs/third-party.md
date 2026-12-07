# Drittanbieter-Daten und -Bibliotheken (Webseite)

Hier steht, was die Webseite von außen übernimmt: Quelle, Lizenz, Stand. Eigener Code wird selbst geschrieben; öffentliche Projekte dienen nur der Orientierung.

| Was | Wo | Quelle | Lizenz | Stand |
|---|---|---|---|---|
| hls.js 1.7.4 (`hls.min.js`, unverändert) | `assets/vendor/hls.js-1.7.4/hls.min.js` + `LICENSE` (Nutzung: `assets/js/nsfw.js`, wird erst beim Abspielen eines HLS-Videos nachgeladen) | [video-dev/hls.js](https://github.com/video-dev/hls.js), npm `hls.js@1.7.4` = cdnjs `hls.js/1.7.4` (SHA-512 `qAdlc/bqvk7TgsYN+hBGRedEDa7pemFS66dS4iAmMcG1hfL5xwq66KkI47KJQR7RONabnCbcM5M+W5pwxE/PEg==`, beide gleich geprüft) | Apache-2.0 (Copyright Dailymotion; Lizenztext liegt daneben) – mit AGPL-3.0 vereinbar | 2026-12-05 (Version vom 2026-10-28) |
| Liste von Wegwerf-E-Mail-Domains | `inc/data/disposable-domains.txt` (Nutzung: `inc/modules/disposable.php`) | [disposable-email-domains/disposable-email-domains](https://github.com/disposable-email-domains/disposable-email-domains), Datei `disposable_email_blocklist.conf` | CC0 1.0 Universal (Public Domain Dedication) – frei nutzbar, keine Namensnennung nötig | 2026-12-04 |

## Pflege der Wegwerf-Domain-Liste
- Nur die Datei ersetzen (eine Domain pro Zeile, klein geschrieben, sortiert; Kopfzeilen mit `#` anpassen: Quelle, Datum, Lizenz).
- Eigene Ergänzungen und Ausnahmen gehören nicht in die Datei, sondern in die Zentrale (Benutzer & Rechte → Wegwerf-Mails); sie bleiben bei Updates erhalten.
- Die Liste wirkt nur bei Registrierung und beim Ändern der E-Mail-Adresse; bestehende Konten bleiben unberührt.

## Programme auf dem Root-Server (nicht Teil der Webseite)
| Was | Wo | Quelle | Lizenz | Stand |
|---|---|---|---|---|
| Nitter (Docker-Abbild `zedeus/nitter`, Commit `8142bab1a920d13589ab5e689d7623ac0ac7ec34`, fest per Digest) + Valkey 8.1.12-alpine – eigene Nitter-Instanz nur für die Besitzerin (`ghostnode nitter install`, Grauzone) | `server/module/57-nitter.sh`, Block „gn-nitter“ (nur aufgerufen, nicht mitgeliefert, unverändert) | [github.com/zedeus/nitter](https://github.com/zedeus/nitter), [hub.docker.com/r/zedeus/nitter](https://hub.docker.com/r/zedeus/nitter); [valkey.io](https://valkey.io) | Nitter: AGPL-3.0 (Quelltext öffentlich beim Projekt) · Valkey: BSD-3-Clause | 2026-12-07 (Abbild vom 2026-08-24) |
| Knot DNS (`knot`, `knot-dnsutils`, `knot-dnssecutils`) – autoritativer Nameserver für `ghostnode dns` (ns1/ns2) | `server/ghostnode-root.sh`, Block „gn-dns“ (nur aufgerufen, nicht mitgeliefert) | Paketquellen von Debian/Ubuntu (CZ.NIC, [knot-dns.cz](https://www.knot-dns.cz/)) | GPL-3.0-or-later – eigenständiges Programm, nur über seine Befehle/Konfiguration benutzt | 2026-12-05 (Ubuntu 24.04: 3.3.4) |
| CryptPad 2026.10.2 (Commit `f48b74b81d5b43aa396c6a0d6bee008e0985fb2a`) – Ende-zu-Ende-verschlüsselte Dokumente auf docs.<domain> (`ghostnode docs install`), inkl. npm-Paket `cryptpad-server` 1.0.8 und den übrigen npm-Abhängigkeiten aus seiner `package-lock.json` | `server/ghostnode-root.sh`, Block „gn-docs“ (geholt nach `/opt/ghostnode/cryptpad`, eigener Dienst, nicht mitgeliefert, unverändert) | [github.com/cryptpad/cryptpad](https://github.com/cryptpad/cryptpad), Tag `2026.10.2`; Doku [docs.cryptpad.org](https://docs.cryptpad.org/) | AGPL-3.0-or-later (XWiki SAS / CryptPad-Team) – wie die Webseite; Quelltext öffentlich beim Projekt, unverändert betrieben | 2026-12-06 (Version vom 2026-11-30) |
| CryptPad-SSO-Plugin 1.0.0 (Commit `c149256066f6684dfc0fef701d4096d6ef7bbd9c`, npm-Abhängigkeiten u. a. `openid-client` 5, `jsonwebtoken`, `@node-saml/node-saml` aus seiner `package-lock.json`) – „Mit GhostNode anmelden“ in CryptPad | `server/ghostnode-root.sh`, Block „gn-docs“ (nach `/opt/ghostnode/cryptpad/lib/plugins/sso`); Gegenstelle: `inc/modules/oidc.php` (App „docs“) | [github.com/cryptpad/sso](https://github.com/cryptpad/sso), Tag `1.0.0` | AGPL-3.0-or-later (Plugin); openid-client: MIT · jsonwebtoken: MIT · node-saml: MIT | 2026-12-06 (Version vom 2026-10-07) |
| Euro-Office / ONLYOFFICE-Editoren (nur mit `ghostnode docs office an`, geladen von CryptPads `install-office.sh`, SHA-512 geprüft) – Tabellen, Word, Präsentationen in CryptPad | `/opt/ghostnode/cryptpad/www/common/onlyoffice/dist` (nicht mitgeliefert) | [github.com/cryptpad/onlyoffice-builds](https://github.com/cryptpad/onlyoffice-builds), [Euro-Office](https://github.com/Euro-Office), [ONLYOFFICE](https://github.com/ONLYOFFICE) | AGPL-3.0 – Zustimmung der Besitzerin beim Einschalten (Terminal „ja“ oder `--lizenz-ok`) | 2026-12-06 |
| jq, curl, openssl, kdig (`knot-dnsutils`) – Prüfungen und Meldungen des externen Wächters `ghostnode waechter` | `server/ghostnode-root.sh`, Block „gn-waechter“ (nur aufgerufen, nicht mitgeliefert) | Paketquellen von Debian/Ubuntu | jq: MIT · curl: curl-Lizenz (MIT-artig) · OpenSSL: Apache-2.0 · Knot: GPL-3.0-or-later – eigenständige Programme | 2026-12-06 |

## Nur gelesen (keine Abhängigkeit, kein übernommener Code)
| Was | Wofür | Quelle | Lizenz |
|---|---|---|---|
| Python-Bibliothek „redgifs“ von scrazzz, v2.4.0 | Wege und Sortierungen der RedGIFs-API (Social API, `server/socialapi/lib/providers/redgifs.js`) | [github.com/scrazzz/redgifs](https://github.com/scrazzz/redgifs), [redgifs.readthedocs.io](https://redgifs.readthedocs.io/en/stable/) | MIT |
| API-Beschreibung von RedGIFs | vorläufiger Schlüssel (`/v2/auth/temporary`) | [github.com/Redgifs/api](https://github.com/Redgifs/api) (Wiki) | – (Dokumentation) |
| FxEmbed / FxTwitter-API | Wege und Antwortform von `api.fxtwitter.com` (`server/socialapi/lib/providers/fxtwitter.js`) | [github.com/FxEmbed/FxEmbed](https://github.com/FxEmbed/FxEmbed), docs.fxembed.com | MIT |
| Nitter (Quelltext, Stand 2026-12-07: `src/routes/rss.nim`, `src/views/rss.nimf`, `src/routes/media.nim`, `src/utils.nim`, `src/query.nim`) | RSS-Wege, Antwortkopf „Min-Id“, Aufbau der Medien-Proxy-Adressen (`/pic/…`, `/video/…`) für den eigenen RSS-Leser `server/socialapi/lib/providers/nitter.js` – nichts übernommen | [github.com/zedeus/nitter](https://github.com/zedeus/nitter) | AGPL-3.0 |
| ntfy-Dokumentation (docs.ntfy.sh/publish) und Discord „Execute Webhook“ | Schnittstellen der Meldewege des Wächters (Block „gn-waechter“; ntfy-Dienst/App selbst: Apache-2.0/GPL-2.0, wird nur über HTTPS benutzt) | [docs.ntfy.sh](https://docs.ntfy.sh/publish/), [discord.com/developers/docs](https://discord.com/developers/docs/resources/webhook) | – (Dokumentation) |

## Pflege von hls.js
- Neue Version nur als eigener Ordner `assets/vendor/hls.js-<version>/` (Datei unverändert aus npm bzw. cdnjs, SHA-512 beider Quellen vergleichen,
  Lizenz daneben), Pfad in `nsfw.php` (`'hls' => …`) und den Test `tools/tests/nsfw_redgifs_test.php` (Prüfsumme) anpassen, alten Ordner löschen.
- Voller Umfang (`hls.min.js`), nicht `hls.light`: Reddit-Videos haben die Tonspur als eigene Spur (EXT-X-MEDIA), die die leichte Fassung nicht kann.
