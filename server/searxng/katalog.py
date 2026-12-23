#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-only
"""GhostSearch – Quellen-Katalog. Erzeugt den engines-Block von settings.yml aus den mitgelieferten SearXNG-Quellen des
festgeschriebenen Commits:  python3 katalog.py <searxng>/searx/settings.yml settings.yml
(ersetzt alles ab „engines:“). Eigene Auswahl und Einordnung; die Adressen/Parameter der Quellen stammen aus SearXNG (AGPL-3.0).

Bewusst NICHT aufgenommen: stillgelegte Quellen (inactive, u. a. Mojeek, Startpage, Marginalia), Quellen mit Schlüssel/Anmeldung,
Quellen, die ein CAPTCHA lösen (Mojeek, duckduckgo web, magnific, seekninja), Dateien/Torrent/Raubkopien, Darknet, Erwachsene,
Übersetzungsdienste (dafür gibt es GhostTranslate), Drogen-Seiten.
Klasse „frei“ (auch einzeln Freigeschaltete): Quelle wendet den sicheren Modus nachweislich an ODER ist ein harmloses Nachschlagewerk
(IT, Wissenschaft, Karten, Wikipedia/Wiktionary, Nachrichten). Alles andere „besitzerin“ und aus. SearXNG-Quellen mit
safesearch=True, die den Wert gar nicht mitschicken (duckduckgo web, bing images, bing videos), zählen als ungefiltert.
Sitz: nur, was sicher ist; sonst „sitz unbekannt“.
"""
import sys

import yaml

# (Name in SearXNG, Sitz oder None, Reiter, an?, frei?)
W, B, V, N, K, M, IT, WI, SO = "general", "images", "videos", "news", "map", "music", "it", "science", "social media"
KATALOG = [
    ("qwant", "fr", W, 1, 1), ("wikipedia", "us", W, 1, 1), ("wikidata", "us", W, 1, 1),
    ("fireball", "de", W, 0, 1), ("gmx", "de", W, 0, 1), ("privacywall", None, W, 0, 1), ("yep", "sg", W, 0, 1),
    ("bing", "us", W, 0, 1), ("brave", "us", W, 0, 1), ("google", "us", W, 0, 1), ("yahoo", "us", W, 0, 1),
    ("duckduckgo", "us", W, 0, 0), ("mwmbl", None, W, 0, 0), ("wiby", None, W, 0, 0), ("seznam", "cz", W, 0, 0),
    ("naver", "kr", W, 0, 0), ("yandex", "ru", W, 0, 0), ("openlibrary", "us", W, 0, 0),
    ("qwant images", "fr", B, 1, 1), ("privacywall images", None, B, 0, 1), ("bing images", "us", B, 0, 0),
    ("google images", "us", B, 0, 1), ("brave.images", "us", B, 0, 1), ("duckduckgo images", "us", B, 0, 1),
    ("pixabay images", None, B, 0, 1), ("wikicommons.images", "us", B, 0, 0), ("openverse", "us", B, 0, 0),
    ("flickr", "us", B, 0, 0), ("unsplash", None, B, 0, 0), ("pexels", None, B, 0, 0), ("artstation", None, B, 0, 0),
    ("qwant videos", "fr", V, 1, 1), ("sepiasearch", "fr", V, 1, 1), ("dailymotion", "fr", V, 0, 1), ("peertube", "fr", V, 0, 1),
    ("privacywall videos", None, V, 0, 1), ("brave.videos", "us", V, 0, 1), ("google videos", "us", V, 0, 1),
    ("duckduckgo videos", "us", V, 0, 1), ("bing videos", "us", V, 0, 0), ("youtube", "us", V, 0, 0), ("vimeo", "us", V, 0, 0),
    ("mediathekviewweb", "de", V, 0, 0),
    ("qwant news", "fr", N, 1, 1), ("tagesschau", "de", N, 1, 1), ("reuters", None, N, 0, 1), ("bing news", "us", N, 0, 1),
    ("google news", "us", N, 0, 1), ("brave.news", "us", N, 0, 1), ("duckduckgo news", "us", N, 0, 1), ("wikinews", "us", N, 0, 1),
    ("openstreetmap", "gb", K, 1, 1), ("photon", "de", K, 0, 1),
    ("radio browser", None, M, 0, 0), ("soundcloud", "de", M, 0, 0), ("bandcamp", "us", M, 0, 0), ("deezer", "fr", M, 0, 0),
    ("mixcloud", "gb", M, 0, 0), ("genius", "us", M, 0, 0), ("wikicommons.audio", "us", M, 0, 0),
    ("codeberg", "de", IT, 1, 1), ("arch linux wiki", None, IT, 1, 1), ("mankier", None, IT, 1, 1), ("stackoverflow", "us", IT, 0, 1),
    ("askubuntu", "us", IT, 0, 1), ("superuser", "us", IT, 0, 1), ("github", "us", IT, 0, 1), ("gitlab", "us", IT, 0, 1),
    ("docker hub", "us", IT, 0, 1), ("pypi", "us", IT, 0, 1), ("npm", "us", IT, 0, 1), ("crates.io", "us", IT, 0, 1),
    ("packagist", None, IT, 0, 1), ("alpine linux packages", None, IT, 0, 1), ("gentoo", "us", IT, 0, 1),
    ("nixos wiki", None, IT, 0, 1), ("mdn", "us", IT, 0, 1), ("pkg.go.dev", "us", IT, 0, 1), ("hackernews", "us", IT, 0, 1),
    ("europepmc", "gb", WI, 1, 1), ("openairepublications", "gr", WI, 1, 1), ("openairedatasets", "gr", WI, 0, 1),
    ("arxiv", "us", WI, 0, 1), ("crossref", "us", WI, 0, 1), ("openalex", "us", WI, 0, 1), ("semantic scholar", "us", WI, 0, 1),
    ("pubmed", "us", WI, 0, 1), ("pdbe", "gb", WI, 0, 1),
    ("mastodon users", None, SO, 0, 0), ("mastodon hashtags", None, SO, 0, 0), ("lemmy communities", None, SO, 0, 0),
    ("lemmy posts", None, SO, 0, 0),
]
TABS = (W, B, V, N, K, M, IT, WI, SO)
DROP = ("disabled", "inactive", "shortcut", "name", "categories", "display_type")


def anzeige(name, sitz):
    return "%s (%s)" % (name, sitz if sitz else "sitz unbekannt")


def eintraege(defaults):
    by = {e["name"]: e for e in defaults}
    out, kurz = [], set()
    for i, (name, sitz, tab, an, frei) in enumerate(KATALOG):
        if name not in by:
            raise SystemExit("Quelle fehlt in SearXNG: " + name)
        src = by[name]
        e = {k: v for k, v in src.items() if k not in DROP}
        e["name"] = anzeige(name, sitz)
        sc = str(src["shortcut"])
        while sc in kurz:
            sc += "x"
        kurz.add(sc)
        e["shortcut"] = sc
        e["categories"] = [tab]
        if name in ("wikipedia", "wikidata"):
            e["display_type"] = ["infobox"]
        if "network" in e and e["network"] in by:
            e.pop("network")   # sonst verweist es auf einen Namen, den es hier nicht gibt
        e["disabled"] = not an
        e["inactive"] = False
        e["gn_frei"] = bool(frei)
        out.append(e)
    return out


if __name__ == "__main__":
    quelle, ziel = sys.argv[1], sys.argv[2]
    with open(quelle, encoding="utf-8") as f:
        defaults = yaml.safe_load(f)["engines"]
    with open(ziel, encoding="utf-8") as f:
        kopf = f.read().split("\nengines:")[0]
    block = yaml.safe_dump({"engines": eintraege(defaults)}, sort_keys=False, allow_unicode=True, width=200, default_flow_style=False)
    with open(ziel, "w", encoding="utf-8") as f:
        f.write(kopf + "\n# erzeugt von katalog.py – nicht von Hand ändern\n" + block)
