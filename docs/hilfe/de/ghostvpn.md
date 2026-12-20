---
title: 🛡 GhostVPN – sicherer Zugang für RootAdmin und SuperAdmin
summary: Eigenes WireGuard-VPN des GhostNode-Servers: Gerät einrichten (auch unter Windows), was die „Wand“ bedeutet, was ohne Code auskommt, Notfall-Login.
keywords: vpn, wireguard, ghostvpn, rootadmin, superadmin, 2fa, notfall, wand
---
GhostVPN ist das eigene VPN des GhostNode-Servers (WireGuard). Es ist für die Besitzerin, RootAdmins und SuperAdmins gedacht.
Import in die Hilfe: Zentrale → 📚 Hilfe-Wiki → Import (Datei `docs/hilfe/de/ghostvpn.md`).

## Was bringt es?

- **Sicherer Zugangsweg:** RootAdmin- und SuperAdmin-Rechte können über dein eigenes, an dein Konto gebundenes GhostVPN-Gerät laufen.
- **Wand:** Steht der Schalter auf „Pflicht“, während ein Lockdown läuft oder wenn deine Rolle die Pflicht „GhostVPN-Pflicht“ hat, gelten diese Rechte nur, wenn du über **dein eigenes** Gerät verbunden bist. Ohne VPN bist du dann normaler Admin. Die Besitzerin ist nie ausgesperrt; GhostServers (Gameserver-Panel) ist nicht betroffen.
- **Kein Ersatz für 2FA mehr:** GhostVPN ersetzt keinen Code. In der Zentrale wird für Aktionen nicht zusätzlich nach Passwort oder Code gefragt. Der Schutz ist der Login mit 2FA – auch mit VPN.

## Was wozu gebraucht wird

| Bereich | Was du brauchst |
|---|---|
| Anmeldung in der Zentrale | Immer mit 2FA (Passwort + Code oder Passkey) |
| Aktionen in der Zentrale | Kein zusätzlicher Code; wer die Rechte hat, handelt direkt |
| Zentrale bei „Pflicht“ oder Lockdown | Verbindung über dein eigenes GhostVPN-Gerät |
| Rolle „GhostVPN-Pflicht“ entfernen | Nur die Besitzerin |
| Terminal auf dem Server | `ghostnode rootadmin …` und `ghostnode superadmin …` wie bisher (Zugang zur Server-Konsole ist der Nachweis) |
| Notfall: Wand ausschalten | Unverändert, siehe „Notfall“ unten |

SuperAdmin-Änderungen aus dem Terminal stehen im Audit-Log der Webseite („über Terminal (root)“).

## Gerät einrichten

1. Die Besitzerin legt dein Gerät auf dem Server an (`ghostnode vpn peer add NAME --konto=DEIN_NAME --profil=split`). Dein Konto braucht 2FA.
2. **Handy:** App „WireGuard“ installieren → „+“ → „QR-Code scannen“ → einschalten. Der QR-Code kommt von `ghostnode vpn peer qr NAME`.
3. **Windows:** WireGuard von wireguard.com installieren → „Leeren Tunnel hinzufügen“ → die Konfiguration aus `ghostnode vpn peer qr NAME` einfügen → „Aktivieren“. Die Konfiguration nirgends sonst speichern (kein Chat, keine Cloud, keine Notiz).
4. Prüfen: Zentrale → 🖥 Server → 🛡 GhostVPN zeigt „🛡 über dein Gerät …“.

Profil **split**: nur GhostNode läuft über das VPN. Profil **voll**: dein gesamter Verkehr läuft über den Server.

## Gerät verloren?

Zentrale → 🖥 Server → 🛡 GhostVPN → „Entziehen“. Du bist mit 2FA angemeldet, es kommt keine weitere Abfrage. Das Gerät zählt sofort nicht mehr und wird vom Server getrennt.

## Notfall: VPN geht nicht (nur die Besitzerin)

„🛡 VPN-Wand ausschalten (3FA)“: Passwort + Code aus der Authenticator-App + Einmal-Notfallcode (auf dem Server: `ghostnode vpn notfallcode`). Höchstens 3 Versuche je Stunde. Die Wand geht nach der eingestellten Zeit (Standard 24 Stunden) von selbst wieder an. Jede Nutzung kommt per Mail.
Ohne Webseite (als root auf dem Server): `ghostnode vpn wand aus` bzw. `ghostnode vpn wand an`.
