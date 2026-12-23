# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – Starter für den eigenen LibreTranslate (GhostTranslate). Eigene Umsetzung. Gelesen, nichts übernommen: libretranslate/main.py,
# app.py, api_keys.py, init.py (1.11.0), argostranslate/translate.py + settings.py (1.12.1), waitress-Doku „arguments“.
# Warum ein eigener Starter statt „libretranslate“:
#   1. argostranslate schreibt den ÜBERSETZTEN TEXT auf Stufe INFO ins Protokoll. Deshalb ist die Protokollierung hier komplett aus,
#      Standardausgabe/-fehler gehen nach /dev/null (auch C-Bibliotheken); ins Journal kommen nur die festen Meldungen dieses Starters.
#   2. Kein Netz: der Modell-Abgleich beim Start (boot) entfällt, Modelle legt nur das Root-Skript geprüft ab.
#      Die Telemetrie von onnxruntime ist abgeschaltet.
#   3. Der API-Schlüssel kommt aus der systemd-Anmeldedatei und steht nur im Speicher (keine Schlüssel-Datenbank auf der Platte).
#   4. Grenzen des Webservers (Verbindungen, Anfragegröße).
import logging
import os
import sys
import threading

logging.disable(logging.CRITICAL)
_err = os.fdopen(os.dup(2), "w")
_null = os.open(os.devnull, os.O_WRONLY)
os.dup2(_null, 1)
os.dup2(_null, 2)


def say(text):
    _err.write("GhostTranslate: " + text + "\n")
    _err.flush()


def fail(kind):   # nur die Art des Fehlers – nie die Meldung (sie kann Text enthalten)
    say("Fehler " + getattr(kind, "__name__", "unbekannt"))


sys.excepthook = lambda t, v, tb: fail(t)
threading.excepthook = lambda a: fail(a.exc_type)
sys.unraisablehook = lambda a: fail(a.exc_type)


def main():
    cred = os.path.join(os.environ["CREDENTIALS_DIRECTORY"], "apikey")
    with open(cred, encoding="ascii") as f:
        key = f.read().strip()
    if len(key) < 32:
        say("API-Schlüssel fehlt")
        return 1
    port = int(os.environ["GN_TRANSLATE_PORT"])

    # onnxruntime meldet von Haus aus Nutzungsdaten an Microsoft: aus, bevor die erste Sitzung entsteht
    os.environ["ORT_DISABLE_TELEMETRY"] = "1"
    import onnxruntime
    onnxruntime.disable_telemetry_events()

    import libretranslate.init
    libretranslate.init.boot = lambda *a, **k: None

    import libretranslate.api_keys
    original = libretranslate.api_keys.Database.__init__

    def memory_only(self, *a, **k):
        original(self, ":memory:")
        self.add(1000000, key)

    libretranslate.api_keys.Database.__init__ = memory_only

    sys.argv = [sys.argv[0]]
    from libretranslate.app import create_app
    from libretranslate.main import get_args
    from waitress import serve

    app = create_app(get_args())
    say("bereit auf 127.0.0.1:%d" % port)
    serve(app, host="127.0.0.1", port=port, threads=2, connection_limit=16, backlog=32,
          max_request_body_size=65536, channel_timeout=60, expose_tracebacks=False, ident=None)
    return 0


if __name__ == "__main__":
    sys.exit(main())
