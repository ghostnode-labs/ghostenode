# SPDX-License-Identifier: AGPL-3.0-only
"""GhostSearch – dünne Hülle um das unveränderte SearXNG (github.com/searxng/searxng, AGPL-3.0-or-later).

Eigene Umsetzung. Gelesen, nichts übernommen: searx/webapp.py, searx/webadapter.py, searx/query.py, searx/preferences.py,
searx/search/__init__.py und searx/results.py des festgeschriebenen Commits. Wir ändern keine SearXNG-Datei; hier wird nur erzwungen,
was Besucher nicht umgehen dürfen (auch nicht mit Verified 18+ oder als Besitzerin):
  - sicherer Modus „streng“ (zusätzlich zur Sperre in settings.yml),
  - keine !-Bangs, !!-Umleitungen, direkte Quellenwahl, Präferenz-Parameter in Adresse oder Formular der Suche,
  - kein /autocompleter, /config, /stats, /metrics,
  - keine Bilder aus den Nachschlagewerken (Commons-Bilder haben keinen sicheren Filter),
  - Quellen ohne sicheren Filter (gn_frei: false) nur für die Besitzerin: nginx setzt X-GN-Voll nach der Antwort des Tors (ein
    Kopf des Besuchers wird überschrieben); ohne ihn gibt es diese Quellen weder in den Einstellungen noch in der Suche,
  - feste Suchsperre zum Schutz Minderjähriger (sperre.py) für alle: jede Anfrage mit q vor jeder Quelle, dazu jedes Ergebnis,
  - höchstens MAX_ENGINES Quellen je Suche; je Quelle wird nur Zustand + Zeit gemerkt (GN_SEARCH_STATE, nie ein Suchbegriff),
  - Bilder-Proxy höchstens IMAGE_MAX Bytes (SearXNG prüft nur den gemeldeten Content-Length),
  - keine Protokolle (Fehlertexte von Quellen können die Suchanfrage enthalten).
Gestartet von granian (Unit ghostnode-search): gn_search:application.
"""
import io
import json
import logging
import os
import re
import threading
import time
from urllib.parse import parse_qsl, unquote, urlencode

import flask
import searx.engines
import searx.preferences
import searx.search
import searx.webapp
from searx.utils import searxng_useragent

import sperre

IMAGE_MAX = 5 * 1024 * 1024
BODY_MAX = 8 * 1024
PREFS_MAX = 32 * 1024      # das Einstellungs-Formular hat ein Feld je ausgeschalteter Quelle
FIELDS_MAX = 400
CHUNK, OVERLAP = 15000, 500
MAX_ENGINES = 8
STATE_FILE = os.environ.get("GN_SEARCH_STATE", "")
BLOCKED = ("/autocompleter", "/config", "/stats", "/metrics", "/favicon_proxy")
ALLOWED_KEYS = re.compile(r"^(q|pageno|time_range|language|categories|category_[a-z_ ]{1,30})$")
LOOKUP_ENGINES = ("wikipedia", "wikidata", "openstreetmap")  # Module ohne sicheren Filter
IMAGE_PATHS = ("/image", "/image_proxy")


def clean_query(q):
    """Alle Wörter, die mit „!“ beginnen, entfernen (!Quelle, !!Umleitung, !! „erstes Ergebnis“); Rest unverändert."""
    return "".join(p for p in re.split(r"(\s+)", q) if not p.startswith("!")).strip()


def clean_pairs(encoded):
    out = []
    for key, val in parse_qsl(encoded, keep_blank_values=True, max_num_fields=FIELDS_MAX):
        if not ALLOWED_KEYS.match(key):
            continue
        if key == "q":
            val = clean_query(val)
        out.append((key, val))
    return urlencode(out)


NEUTRAL = ("Diese Wortkombination ist zum Schutz von Kindern gesperrt. Das kann auch eine harmlose Frage treffen – "
           "dann formuliere sie bitte anders.")
BLOCK_PAGE = """<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title>Suche gesperrt</title><style>
body{margin:0;min-height:100vh;display:grid;place-items:center;background:#040609;color:#e2e8f0;font:16px/1.6 system-ui,sans-serif}
main{max-width:36rem;margin:24px;padding:28px;border-radius:14px;background:#0b121b}h1{font-size:1.3rem;margin:0 0 .8rem}a{color:#8fe3ee;display:inline-block;min-height:28px}
a:focus-visible{outline:2px solid #f3c262;outline-offset:2px}</style></head><body><main><h1>Diese Suche ist gesperrt.</h1>
@NEUTRAL@<p>Wenn dich sexuelle Gedanken an Kinder beschäftigen: <a href="https://kein-taeter-werden.de/" rel="noreferrer">kein-taeter-werden.de</a> hilft kostenlos und vertraulich.
Inhalte, die Kindern schaden, kannst du bei der <a href="https://www.internet-beschwerdestelle.de/" rel="noreferrer">Internet-Beschwerdestelle</a> melden.</p>
<p>Bist du selbst betroffen? Kostenlose, anonyme Beratung gibt das Hilfe-Telefon Sexueller Missbrauch: <a href="tel:08002255530">0800 22 55 530</a> ·
<a href="https://www.hilfe-portal-missbrauch.de/" rel="noreferrer">hilfe-portal-missbrauch.de</a></p>
<p>Sind Nacktbilder von dir von vor deinem 18. Geburtstag im Netz? Beim Entfernen hilft (US-Angebot):
<a href="https://takeitdown.ncmec.org/" rel="noreferrer">takeitdown.ncmec.org</a></p>
<p><a href="/">Zur Suche</a></p></main></body></html>"""


def block_level(encoded):
    """'' = frei, 'a'/'b' = irgendein q dieser Daten ist gesperrt (auch das um „!…“ bereinigte q). Fehler der Prüfung ⇒ 'b'.
    Ein Formfehler (zu viele Felder) ist keine Sperre: ValueError → 400."""
    pairs = parse_qsl(encoded, keep_blank_values=True, max_num_fields=FIELDS_MAX)
    try:
        found = ""
        for key, val in pairs:
            if key == "q":
                for text in (val, clean_query(val)):
                    level = sperre.level(text)
                    if level == "a":
                        return "a"
                    found = found or level
        return found
    except Exception:  # pylint: disable=broad-except
        return "b"


def _block_page(start_response, level):
    body = BLOCK_PAGE.replace("@NEUTRAL@", "" if level == "a" else "<p>%s</p>\n" % NEUTRAL).encode("utf-8")
    start_response("200 OK", [("Content-Type", "text/html; charset=utf-8"), ("Content-Length", str(len(body))),
                              ("Cache-Control", "no-store"), ("Referrer-Policy", "no-referrer"), ("X-Robots-Tag", "noindex, nofollow")])
    return [body]


def _texts(value, depth=0):
    """alle Zeichenketten eines Ergebnisses (auch verschachtelt)"""
    if depth > 4:
        return
    if isinstance(value, str):
        yield value
    elif isinstance(value, dict):
        for item in value.values():
            yield from _texts(item, depth + 1)
    elif isinstance(value, (list, tuple, set)):
        for item in value:
            yield from _texts(item, depth + 1)
    else:
        for field in getattr(value, "__struct_fields__", ()):
            yield from _texts(getattr(value, field, None), depth + 1)


def _decoded(text):
    """Adressen auch mehrfach kodiert lesbar machen (%25C3… → …)"""
    for _ in range(6):
        plain = unquote(text)
        if plain == text:
            break
        text = plain
    return text


def result_blocked(result):
    """Treffer (Titel, Adresse, Beschreibung, Bild-/Video-Angaben) zusammen geprüft, in voller Länge; Fehler ⇒ gesperrt."""
    try:
        parts = []
        for t in _texts(result):
            parts.append(t)
            if "%" in t:
                parts.append(_decoded(t))
        text = " \n ".join(parts)
        url = result.get("url") if isinstance(result, dict) else getattr(result, "url", "")
        url = url if isinstance(url, str) else ""
        return any(sperre.result_blocked(text[i:i + CHUNK], url) for i in range(0, max(len(text), 1), CHUNK - OVERLAP))
    except Exception:  # pylint: disable=broad-except
        return True


def filter_results(container):
    """gesperrte Treffer, Infoboxen, Antworten, Vorschläge und Korrekturen entfernen; scheitert das, bleibt gar nichts"""
    try:
        for key in [k for k, r in container.main_results_map.items() if result_blocked(r)]:
            del container.main_results_map[key]
        container.infoboxes[:] = [b for b in container.infoboxes if not result_blocked(b)]
        for name in ("suggestions", "corrections"):
            values = getattr(container, name)
            for value in [v for v in values if sperre.blocked(v)]:
                values.discard(value)
        answers = getattr(container.answers, "_answerlist", None)
        if answers is not None:
            answers[:] = [a for a in answers if not result_blocked(a)]
    except Exception:  # pylint: disable=broad-except
        container.main_results_map.clear()
        container.infoboxes.clear()
        container.suggestions.clear()
        container.corrections.clear()
        container.answers._answerlist.clear()  # pylint: disable=protected-access


def _plain(start_response, status, text):
    body = text.encode("utf-8")
    start_response(status, [("Content-Type", "text/plain; charset=utf-8"), ("Content-Length", str(len(body))),
                            ("Cache-Control", "no-store"), ("Referrer-Policy", "no-referrer")])
    return [body]


class _Capped:
    """Antwort des Bilder-Proxys nach IMAGE_MAX Bytes abbrechen (Verbindung reißt, kein vollständiges Riesenbild)."""

    def __init__(self, inner):
        self.inner = inner
        self.size = 0

    def __iter__(self):
        for chunk in self.inner:
            self.size += len(chunk)
            if self.size > IMAGE_MAX:
                raise OSError("Bild zu groß")
            yield chunk

    def close(self):
        if hasattr(self.inner, "close"):
            self.inner.close()


class Guard:
    def __init__(self, app):
        self.app = app

    def __call__(self, environ, start_response):
        path = environ.get("PATH_INFO", "") or "/"
        norm = "/" + "/".join(p for p in path.split("/") if p)
        if any(norm == b or norm.startswith(b + "/") for b in BLOCKED):
            return _plain(start_response, "404 NOT FOUND", "Gibt es hier nicht.")
        method = environ.get("REQUEST_METHOD", "GET").upper()
        ctype = environ.get("CONTENT_TYPE", "").lower()
        is_form = ctype.startswith("application/x-www-form-urlencoded")
        limit = PREFS_MAX if norm == "/preferences" else BODY_MAX
        try:
            # Suchsperre zuerst, für jeden Weg: Adresse und Formular, jede Seite, jede Methode
            level = block_level(environ.get("QUERY_STRING", ""))
            if level:
                return _block_page(start_response, level)
            if method == "POST" and is_form:
                size = int(environ.get("CONTENT_LENGTH") or 0)
                if size < 0 or size > limit:
                    return _plain(start_response, "413 PAYLOAD TOO LARGE", "Zu lang.")
                raw = environ["wsgi.input"].read(size)
                environ["wsgi.input"] = io.BytesIO(raw)
                level = block_level(raw.decode("utf-8", "replace"))
                if level:
                    return _block_page(start_response, level)
            if norm in ("/", "/search"):
                environ["QUERY_STRING"] = clean_pairs(environ.get("QUERY_STRING", ""))
                if method == "POST":
                    if not is_form:
                        return _plain(start_response, "415 UNSUPPORTED MEDIA TYPE", "Nur das Suchformular.")
                    body = clean_pairs(environ["wsgi.input"].read().decode("utf-8", "replace")).encode("ascii")
                    environ["wsgi.input"] = io.BytesIO(body)
                    environ["CONTENT_LENGTH"] = str(len(body))
            elif method in ("GET", "HEAD") and norm == "/preferences":
                environ["QUERY_STRING"] = ""  # sonst speichert ein fremder Link Einstellungen (US-Quellen)
        except (ValueError, UnicodeError):
            return _plain(start_response, "400 BAD REQUEST", "Ungültige Anfrage.")
        result = self.app(environ, start_response)
        return _Capped(result) if norm in IMAGE_PATHS else result


def _blank(result):
    for field in ("img_src", "thumbnail", "iframe_src", "img_format"):
        try:
            if isinstance(result, dict) and field in result:
                result[field] = ""
            if getattr(result, field, None):
                setattr(result, field, "")
        except (AttributeError, KeyError, TypeError):
            pass


def _is_lookup(engine_name):
    engine = searx.engines.engines.get(engine_name or "")
    return bool(engine) and engine.engine in LOOKUP_ENGINES


def full_access():
    """Darf diese Anfrage auch ungefilterte Quellen nutzen? Nur mit dem Kopf, den nginx nach dem Tor selbst setzt."""
    try:
        return flask.request.headers.get("X-GN-Voll") == "1"
    except RuntimeError:  # außerhalb einer Anfrage
        return False


def engine_allowed(name, full):
    engine = searx.engines.engines.get(name)
    return bool(engine) and (full or getattr(engine, "gn_frei", False) is True)


_validate = searx.preferences.Preferences.validate_token


def _validate_token(self, engine):
    if getattr(engine, "gn_frei", False) is not True and not full_access():
        return False
    return _validate(self, engine)


searx.preferences.Preferences.validate_token = _validate_token

_save = searx.preferences.EnginesSetting.save


def _save_engines(self, resp):
    """Ohne den Kopf der Besitzerin kommt keine ungefilterte Quelle als „an“ ins Cookie."""
    if not full_access():
        for key, on in list(self.choices.items()):
            if on and not self.default_choices.get(key) and not engine_allowed(key.rsplit("__", 1)[0], False):
                self.choices[key] = False
    return _save(self, resp)


searx.preferences.EnginesSetting.save = _save_engines

_state_lock = threading.Lock()


def note_state(container, asked):
    """Zustand je Quelle merken: letzter Erfolg bzw. letzter Fehler (nur die Art). Nie die Anfrage."""
    if not STATE_FILE:
        return
    bad = {u.engine: str(u.error_type)[:80] for u in container.unresponsive_engines}
    now = int(time.time())
    with _state_lock:
        try:
            try:
                with open(STATE_FILE, encoding="utf-8") as fh:
                    data = json.load(fh)
            except (OSError, ValueError):
                data = {}
            for name in asked:
                entry = data.setdefault(name, {})
                if name in bad:
                    entry.update(fehler=now, grund=bad[name])
                else:
                    entry.update(ok=now)
            tmp = STATE_FILE + ".neu"
            with open(tmp, "w", encoding="utf-8") as fh:
                json.dump(data, fh)
            os.replace(tmp, STATE_FILE)
        except OSError:
            pass


_search = searx.search.SearchWithPlugins.search


def _strict_search(self):
    query = self.search_query
    query.safesearch = 2
    query.external_bang = None
    query.redirect_to_first_result = False
    full = self.request.headers.get("X-GN-Voll") == "1"
    query.engineref_list = [ref for ref in query.engineref_list if engine_allowed(ref.name, full)][:MAX_ENGINES]
    # letzte Stelle vor den Quellen: die fertig zerlegte Anfrage noch einmal prüfen
    if sperre.blocked(query.query):
        query.engineref_list = []
        container = self.result_container
        container.close()
        return container
    asked = [ref.name for ref in query.engineref_list]
    container = _search(self)
    filter_results(container)
    note_state(container, asked)
    container.redirect_url = None
    for box in container.infoboxes:
        _blank(box)
    for result in container.main_results_map.values():
        if any(_is_lookup(name) for name in getattr(result, "engines", ()) or ()) or _is_lookup(getattr(result, "engine", "")):
            _blank(result)
    return container


searx.search.SearchWithPlugins.search = _strict_search


def _identify(engine_name):
    """Nominatim (OpenStreetMap) verlangt eine Kennung, die den Dienst nennt, und lehnt die allgemeine Browser-Kennung ab. Wir sagen
    ehrlich, wer fragt: SearXNGs eigene Kennung samt Kontaktadresse (dieselbe, die Wikipedia und Wikidata schon bekommen)."""
    engine = searx.engines.engines.get(engine_name)
    if not engine:
        return
    request = engine.request

    def identified(query, params):
        request(query, params)
        params["headers"]["User-Agent"] = searxng_useragent()

    engine.request = identified


_identify("openstreetmap")
# Die Karte fragt sonst zusätzlich Wikidata (US) ab – nur für Zusatzangaben und Bilder, die wir ohnehin entfernen; fällt Wikidata aus,
# fiele sonst die ganze Karte aus. Also gar nicht erst fragen.
_osm = searx.engines.engines.get("openstreetmap")
if _osm:
    _osm.fetch_wikidata = lambda *_args: None

application = Guard(searx.webapp.app)

if os.environ.get("GN_SEARCH_CHECK") != "1":
    logging.disable(logging.CRITICAL)  # Fehlertexte von Quellen enthalten die Anfrage
