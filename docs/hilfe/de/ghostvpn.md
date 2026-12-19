---
title: 🛡 GhostVPN – sicherer Zugang für RootAdmin und SuperAdmin
summary: Eigenes WireGuard-VPN des GhostNode-Servers: Gerät einrichten, was die „Wand“ bedeutet, VPN statt 2FA-Code, Notfall-Login.
keywords: vpn, wireguard, ghostvpn, rootadmin, superadmin, 2fa, notfall, wand
---
GhostVPN ist das eigene VPN des GhostNode-Servers (WireGuard). Es ist für die Besitzerin, RootAdmins und SuperAdmins gedacht.
Import in die Hilfe: Zentrale → 📚 Hilfe-Wiki → Import (Datei `docs/hilfe/de/ghostvpn.md`).

## Was bringt es?

- **Wand:** Stellt die Besitzerin den Schalter auf „Pflicht“, gelten RootAdmin- und SuperAdmin-Rechte nur, wenn du über **dein eigenes** GhostVPN-Gerät verbunden bist. Ohne VPN bist du dann normaler Admin. Die Besitzerin ist nie ausgesperrt; GhostServers (Gameserver-Panel) ist nicht betroffen.
- **VPN statt 2FA-Code:** Über dein eigenes Gerät genügt beim Bestätigen in der Zentrale dein Passwort – das Gerät zählt als zweiter Faktor. Das gilt überall im Admin, wo sonst Passwort + 2FA verlangt wird (auch phpMyAdmin, Backups, Cloud-Zugänge, Dienste und Admin-Geräte). Die Anmeldung selbst bleibt unverändert.
- **Ausnahmen (immer Passwort + echte 2FA – Code, Passkey oder Sicherheitsschlüssel):** siehe Tabelle. Dort zeigt das Formular das Code-Feld, auch wenn du über GhostVPN verbunden bist.

## Was GhostVPN statt 2FA erlaubt

| Bereich | In der Zentrale | Im Terminal (root auf dem Server) |
|---|---|---|
| Fast alles im Admin (Server-Aufträge, phpMyAdmin, Backups, Cloud-Zugänge, Dienste, Admin-Geräte, 18+-Vergabe …) | Passwort + eigenes GhostVPN-Gerät **oder** Passwort + 2FA | – |
| 2FA-Einstellungen (2FA an/aus, Passkeys, Wiederherstellung, 2FA-Hebel der Rollen) | nur Passwort + echte 2FA | – |
| GhostVPN senken (Wand aus, Modus herunterstufen) und Geräte anderer Konten entziehen | nur Passwort + echte 2FA | `ghostnode vpn …` |
| RootAdmin ernennen oder entfernen | nur Passwort + echte 2FA | ohne 2FA: `ghostnode rootadmin @name` / `ghostnode rootadmin -d @name` |
| SuperAdmin vergeben oder entziehen (nur die Besitzerin) | nur Passwort + echte 2FA | ohne 2FA: `ghostnode superadmin add @name` / `ghostnode superadmin -d @name` |
| 🔞 *** nach Not-Aus wieder freigeben | nur die Besitzerin, nur über ihr eigenes GhostVPN-Gerät – dann ohne weitere Abfrage | – |

Im Terminal geht es ohne 2FA, weil Zugang zur Server-Konsole selbst der Besitz-Nachweis ist. SuperAdmin-Änderungen aus dem Terminal stehen im Audit-Log der Webseite („über Terminal (root)“).

## Gerät einrichten

1. Die Besitzerin legt dein Gerät auf dem Server an (`ghostnode vpn peer add NAME --konto=DEIN_NAME --profil=split`). Dein Konto braucht 2FA.
2. **Handy:** App „WireGuard“ installieren → „+“ → „QR-Code scannen“ → einschalten.
3. **PC:** WireGuard von wireguard.com installieren → „Tunnel aus Datei importieren“ (die Datei bekommst du sicher von der Besitzerin) → aktivieren.
4. Prüfen: Zentrale → 🖥 Server → 🛡 GhostVPN zeigt „🛡 über dein Gerät …“.

Profil **split**: nur GhostNode läuft über das VPN. Profil **voll**: dein gesamter Verkehr läuft über den Server.

## Gerät verloren?

Zentrale → 🖥 Server → 🛡 GhostVPN → „Entziehen“ (mit Passwort + Code oder Passkey). Das Gerät zählt sofort nicht mehr und wird vom Server getrennt.

## Notfall: VPN geht nicht (nur die Besitzerin)

„🛡 VPN-Wand ausschalten (3FA)“: Passwort + Code aus der Authenticator-App + Einmal-Notfallcode (auf dem Server: `ghostnode vpn notfallcode`). Höchstens 3 Versuche je Stunde. Die Wand geht nach der eingestellten Zeit (Standard 24 Stunden) von selbst wieder an. Jede Nutzung kommt per Mail.
Ohne Webseite (als root auf dem Server): `ghostnode vpn wand aus` bzw. `ghostnode vpn wand an`.
