<!-- SPDX-License-Identifier: AGPL-3.0-only -->
# Grok-Prompt: 18+-Regeln (Regel-Zentrale)

Für die Besitzerin. Die Texte der 18+-Regeln schreibt sie mit Grok (Regel „Texte für 18+-Bereiche“, CLAUDE.md). Ablauf:

1. Zentrale → 📜 Regeln → „🧩 Schlüssel-Vorlage“ kopieren (aktueller Stand als JSON) oder die leere Vorlage unten nehmen.
2. Den passenden Prompt (Deutsch oder English) in Grok einfügen, die Vorlage dahinter.
3. Grok liefert **nur JSON** mit genau diesen Schlüsseln. In der Zentrale unter „✎ Texte bearbeiten → JSON einfügen“ einfügen → „Prüfen & Vorschau“
   (Passwort + 2FA) → „Speichern“. Unbekannte Schlüssel, Listen oder zu lange Texte (über 2000 Zeichen) werden abgelehnt; alles wird escaped angezeigt.
4. Danach in der Zentrale „📤 Verteilen“ für 🔞 GhostStrip und 🔞 GhostChat-Räume (der GhostBot holt sich die Regeln selbst).

Der feste Schutzsatz wird **immer per Code angehängt** und steht nie im JSON:
„Keine Minderjährigen – auch nicht angedeutet, auch nicht als „junger“ Avatar. Alles nur mit ausdrücklichem Einvernehmen aller Beteiligten; ein Nein,
ein Safeword oder „Stopp“ gilt sofort.“

Feste Schlüssel (Code: `inc/modules/regeln.php`, `RZ_18_KEYS`; Überschriften setzt der Code):

- `"a18_alter"` – Nur Erwachsene: Wer den 18+-Bereich nutzen darf (Verified 18+ über die GhostID, keine geteilten Konten).
- `"a18_einvernehmen"` – Einverständnis zuerst: Einvernehmen: vorher fragen, Nein respektieren, jederzeit widerrufbar.
- `"a18_grenzen"` – Grenzen & Ampel: Grenzen vorher absprechen, Ampel (grün/gelb/rot), Safeword beendet alles.
- `"a18_fernsteuerung"` – Fernsteuerung & Spielzeug: Fernsteuerung nur mit Freigabe, Stopp und Panik gehen vor.
- `"a18_privat"` – Privatsphäre: Keine Aufnahmen/Weitergabe ohne Zustimmung aller, keine echten Daten anderer.
- `"a18_verboten"` – Absolut verboten: Was nie erlaubt ist (Druck, Erpressung, Hass, Gewalt ohne Einvernehmen, Illegales).
- `"a18_orte"` – Öffentliche Orte: 18+ bleibt in 18+-Räumen; öffentlich nichts Explizites.
- `"a18_melden"` – Melden & Hilfe: Wie man meldet, Panik-Knopf.
- `"a18_folgen"` – Folgen: Verwarnung, Ausschluss, Sperre, Meldung an Behörden bei Straftaten.
- `"strip_inhalte"` – GhostStrip: was du zeigen darfst: Welche Bilder/Videos im Darkroom erlaubt sind (nur eigene, nur Erwachsene).
- `"strip_einwilligung"` – GhostStrip: Einwilligung aller Abgebildeten: Jede abgebildete Person muss erwachsen und einverstanden sein.
- `"strip_kommentare"` – GhostStrip: Kommentare und Nachrichten: Umgang in Kommentaren/Nachrichten, keine ungefragten Nachrichten.
- `"chat18_verhalten"` – GhostChat 🔞-Räume: Umgang miteinander: Verhalten in den 18+-Räumen von GhostChat.
- `"chat18_medien"` – GhostChat 🔞-Räume: Bilder und Medien: Bilder/Medien in den 18+-Räumen (nur eigene, Spoiler/Ankündigung).
- `"bot18_bereich"` – GhostBot: 18+-Bereich im Discord: Regeln für den 18+-Bereich des GhostBot im Discord (nur altersbeschränkte Kanäle).
- `"ghost18_hinweis"` – Ghost18 / GhostSex: Kurzer Hinweis, dass dieser Dienst später kommt – noch keine Regeln.
- `"pp_worum"` – 18++: Worum es geht: Was die Stufe 18++ (Kink) ist und für wen.
- `"pp_absprache"` – 18++: Absprache vor jeder Szene: Absprache vor jeder Szene (Rollen, Grenzen, Nachsorge).
- `"pp_safeword"` – 18++: Safeword und Abbruch: Safeword und sofortiger Abbruch, ohne Diskussion.
- `"pp_grenzen"` – 18++: harte Grenzen: Harte Grenzen, die für alle gelten.

Leere Vorlage:

```json
{
  "a18_alter": "…",
  "a18_einvernehmen": "…",
  "a18_grenzen": "…",
  "a18_fernsteuerung": "…",
  "a18_privat": "…",
  "a18_verboten": "…",
  "a18_orte": "…",
  "a18_melden": "…",
  "a18_folgen": "…",
  "strip_inhalte": "…",
  "strip_einwilligung": "…",
  "strip_kommentare": "…",
  "chat18_verhalten": "…",
  "chat18_medien": "…",
  "bot18_bereich": "…",
  "ghost18_hinweis": "…",
  "pp_worum": "…",
  "pp_absprache": "…",
  "pp_safeword": "…",
  "pp_grenzen": "…"
}
```

---

## Prompt – Deutsch

```text
Du schreibst die Community-Regeln für den 18+-Bereich von GhostNode (VRChat-Community, eigene Dienste: GhostStrip = 18+-Bilder, GhostChat-🔞-Räume,
GhostBot-18+-Bereich im Discord, später Ghost18 und die Stufe 18++ für Kink). Ton: klar, freundlich, erwachsen, ohne Fachjargon, Deutsch, „du“.

Harte Grenzen – gelten immer und dürfen in keinem Text aufgeweicht werden:
- Keine Minderjährigen: nichts, was Minderjährige zeigt, andeutet oder einbezieht – auch keine „jungen“ Avatare, keine Altersrollenspiele.
- Einvernehmen: alles nur mit ausdrücklichem, jederzeit widerrufbarem Einvernehmen aller Beteiligten; Nein, Safeword und Stopp gelten sofort.
- Nichts Illegales, keine Gewalt ohne Einvernehmen, kein Druck, keine Erpressung, kein Hass.
- Keine expliziten Beschreibungen sexueller Handlungen – es sind Regeln, keine Inhalte.

Aufgabe: Fülle GENAU die Schlüssel der JSON-Vorlage unten. Je Schlüssel ein Text mit 1–4 Sätzen (höchstens 600 Zeichen), ohne Überschrift
(die setzt das System), ohne HTML, ohne Markdown, ohne Emojis am Anfang. Erfinde keine neuen Schlüssel und lass keinen weg.
Bedeutung der Schlüssel:
- `"a18_alter"` – Nur Erwachsene: Wer den 18+-Bereich nutzen darf (Verified 18+ über die GhostID, keine geteilten Konten).
- `"a18_einvernehmen"` – Einverständnis zuerst: Einvernehmen: vorher fragen, Nein respektieren, jederzeit widerrufbar.
- `"a18_grenzen"` – Grenzen & Ampel: Grenzen vorher absprechen, Ampel (grün/gelb/rot), Safeword beendet alles.
- `"a18_fernsteuerung"` – Fernsteuerung & Spielzeug: Fernsteuerung nur mit Freigabe, Stopp und Panik gehen vor.
- `"a18_privat"` – Privatsphäre: Keine Aufnahmen/Weitergabe ohne Zustimmung aller, keine echten Daten anderer.
- `"a18_verboten"` – Absolut verboten: Was nie erlaubt ist (Druck, Erpressung, Hass, Gewalt ohne Einvernehmen, Illegales).
- `"a18_orte"` – Öffentliche Orte: 18+ bleibt in 18+-Räumen; öffentlich nichts Explizites.
- `"a18_melden"` – Melden & Hilfe: Wie man meldet, Panik-Knopf.
- `"a18_folgen"` – Folgen: Verwarnung, Ausschluss, Sperre, Meldung an Behörden bei Straftaten.
- `"strip_inhalte"` – GhostStrip: was du zeigen darfst: Welche Bilder/Videos im Darkroom erlaubt sind (nur eigene, nur Erwachsene).
- `"strip_einwilligung"` – GhostStrip: Einwilligung aller Abgebildeten: Jede abgebildete Person muss erwachsen und einverstanden sein.
- `"strip_kommentare"` – GhostStrip: Kommentare und Nachrichten: Umgang in Kommentaren/Nachrichten, keine ungefragten Nachrichten.
- `"chat18_verhalten"` – GhostChat 🔞-Räume: Umgang miteinander: Verhalten in den 18+-Räumen von GhostChat.
- `"chat18_medien"` – GhostChat 🔞-Räume: Bilder und Medien: Bilder/Medien in den 18+-Räumen (nur eigene, Spoiler/Ankündigung).
- `"bot18_bereich"` – GhostBot: 18+-Bereich im Discord: Regeln für den 18+-Bereich des GhostBot im Discord (nur altersbeschränkte Kanäle).
- `"ghost18_hinweis"` – Ghost18 / GhostSex: Kurzer Hinweis, dass dieser Dienst später kommt – noch keine Regeln.
- `"pp_worum"` – 18++: Worum es geht: Was die Stufe 18++ (Kink) ist und für wen.
- `"pp_absprache"` – 18++: Absprache vor jeder Szene: Absprache vor jeder Szene (Rollen, Grenzen, Nachsorge).
- `"pp_safeword"` – 18++: Safeword und Abbruch: Safeword und sofortiger Abbruch, ohne Diskussion.
- `"pp_grenzen"` – 18++: harte Grenzen: Harte Grenzen, die für alle gelten.

Antworte NUR mit dem JSON-Objekt (Schlüssel → Text), ohne Erklärung davor oder danach.

Vorlage:
{
  "a18_alter": "…",
  "a18_einvernehmen": "…",
  "a18_grenzen": "…",
  "a18_fernsteuerung": "…",
  "a18_privat": "…",
  "a18_verboten": "…",
  "a18_orte": "…",
  "a18_melden": "…",
  "a18_folgen": "…",
  "strip_inhalte": "…",
  "strip_einwilligung": "…",
  "strip_kommentare": "…",
  "chat18_verhalten": "…",
  "chat18_medien": "…",
  "bot18_bereich": "…",
  "ghost18_hinweis": "…",
  "pp_worum": "…",
  "pp_absprache": "…",
  "pp_safeword": "…",
  "pp_grenzen": "…"
}
```

## Prompt – English

```text
You write the community rules for the 18+ area of GhostNode (a VRChat community with its own services: GhostStrip = 18+ pictures, GhostChat 18+
rooms, the GhostBot 18+ area on Discord, later Ghost18 and the 18++ level for kink). Tone: clear, friendly, grown-up, no jargon. Write the texts in
German (Deutsch, informal "du") – the site is German; English is only the language of these instructions.

Hard limits – always apply and must never be softened in any text:
- No minors: nothing that shows, implies or involves minors – no "young-looking" avatars, no age role-play.
- Consent: everything only with explicit consent of everyone involved, revocable at any time; a no, a safeword or "stop" applies immediately.
- Nothing illegal, no violence without consent, no pressure, no blackmail, no hate.
- No explicit descriptions of sexual acts – these are rules, not content.

Task: fill in EXACTLY the keys of the JSON template below. One text per key, 1–4 sentences (at most 600 characters), no heading (the system adds it),
no HTML, no Markdown, no leading emoji. Do not invent new keys and do not leave any out.
Meaning of the keys:
- `"a18_alter"` – Who may use the 18+ area (Verified 18+ via GhostID, no shared accounts).
- `"a18_einvernehmen"` – Consent: ask first, respect a no, can be withdrawn at any time.
- `"a18_grenzen"` – Agree on limits beforehand, traffic light (green/yellow/red), a safeword ends everything.
- `"a18_fernsteuerung"` – Remote control only with permission, stop and panic always win.
- `"a18_privat"` – No recordings/sharing without everyone's consent, no real-life data of others.
- `"a18_verboten"` – What is never allowed (pressure, blackmail, hate, violence without consent, anything illegal).
- `"a18_orte"` – 18+ stays in 18+ spaces; nothing explicit in public places.
- `"a18_melden"` – How to report, panic button.
- `"a18_folgen"` – Warning, exclusion, ban, reporting crimes to the authorities.
- `"strip_inhalte"` – Which pictures/videos are allowed in the Darkroom (own content only, adults only).
- `"strip_einwilligung"` – Every person shown must be an adult and must have agreed.
- `"strip_kommentare"` – Behaviour in comments/messages, no unsolicited messages.
- `"chat18_verhalten"` – Behaviour in the 18+ rooms of GhostChat.
- `"chat18_medien"` – Pictures/media in the 18+ rooms (own content only, spoiler/heads-up).
- `"bot18_bereich"` – Rules for the GhostBot 18+ area on Discord (age-restricted channels only).
- `"ghost18_hinweis"` – Short note that this service will come later – no rules yet.
- `"pp_worum"` – What the 18++ (kink) level is and who it is for.
- `"pp_absprache"` – Negotiation before every scene (roles, limits, aftercare).
- `"pp_safeword"` – Safeword and immediate stop, no discussion.
- `"pp_grenzen"` – Hard limits that apply to everyone.

Reply ONLY with the JSON object (key → text), with no explanation before or after it.

Template:
{
  "a18_alter": "…",
  "a18_einvernehmen": "…",
  "a18_grenzen": "…",
  "a18_fernsteuerung": "…",
  "a18_privat": "…",
  "a18_verboten": "…",
  "a18_orte": "…",
  "a18_melden": "…",
  "a18_folgen": "…",
  "strip_inhalte": "…",
  "strip_einwilligung": "…",
  "strip_kommentare": "…",
  "chat18_verhalten": "…",
  "chat18_medien": "…",
  "bot18_bereich": "…",
  "ghost18_hinweis": "…",
  "pp_worum": "…",
  "pp_absprache": "…",
  "pp_safeword": "…",
  "pp_grenzen": "…"
}
```
