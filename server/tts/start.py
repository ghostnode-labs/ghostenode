# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode – kleiner Sprach-Dienst (gn-tts) um piper-tts. Eigene Umsetzung. Gelesen, nichts übernommen: piper_tts/voice.py, config.py,
# http_server.py (piper-tts 1.9.2, GPL-3.0-or-later; das Paket läuft unverändert aus PyPI), Python-Doku zu http.server und socketserver.
# Warum ein eigener Starter statt „python -m piper.http_server“ (Flask):
#   1. Nur 127.0.0.1, nur mit API-Schlüssel, feste Liste installierter Stimmen, kein Nachladen aus dem Netz, keine Schreibzugriffe.
#   2. Texte stehen in KEINEM Protokoll und in keiner Datei: Protokollierung aus, Standardausgabe/-fehler nach /dev/null (auch
#      C-Bibliotheken); ins Journal kommen nur die festen Meldungen dieses Starters. Audio entsteht nur im Arbeitsspeicher.
#   3. Die Telemetrie von onnxruntime ist abgeschaltet.
#   4. Grenzen: Anfragegröße, Textlänge, gleichzeitige Verbindungen, eine Synthese zur Zeit, höchstens GN_TTS_CACHE Stimmen im Speicher.
#   5. Speicher und Rechenzeit: Zahlen und Sonderzeichen werden gesprochen ein Vielfaches ihrer Länge. Deshalb wird nach der LAUTSCHRIFT
#      in Stücke geteilt (MAX_PIECE je Rechenschritt), lange Ziffernfolgen werden gekürzt bzw. einzeln gesprochen, und nach MAX_SECONDS
#      Audio oder MAX_COMPUTE Sekunden Rechenzeit ist Schluss. Schließt der Aufrufer die Verbindung, endet die Synthese.
# Aufrufe: GET /health (ohne Schlüssel) · GET /stimmen · POST /sprechen {"lang":"de","text":"…"} → WAV (PCM 16 Bit, mono)
import hmac
import io
import json
import logging
import os
import re
import select
import socket
import sys
import threading
import time
import wave
from collections import OrderedDict
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

MAX_TEXT = 600          # Zeichen je Ansage (der Bot kürzt schon bei 300, Übersetzungen dürfen länger werden)
MAX_BODY = 8192         # Bytes je Anfrage
MAX_CONN = 8            # gleichzeitige Verbindungen
MAX_WAITING = 4         # wartende Synthesen
MAX_PIECE = 150         # Lautschrift-Zeichen je Rechenschritt (bestimmt den Speicherbedarf)
MAX_SECONDS = 40        # Audio je Ansage
MAX_COMPUTE = 15        # Sekunden Rechenzeit je Ansage (der Bot wartet höchstens 20 s)
LANG = re.compile(r"[a-z]{2}\Z")

logging.disable(logging.CRITICAL)
_err = sys.stderr


def say(text):
    _err.write("GhostTTS: " + text + "\n")
    _err.flush()


def silence():   # erst im Betrieb (main), damit die Tests das Modul laden können
    global _err
    _err = os.fdopen(os.dup(2), "w")
    null = os.open(os.devnull, os.O_WRONLY)
    os.dup2(null, 1)
    os.dup2(null, 2)

    def fail(kind):   # nur die Art des Fehlers – nie die Meldung (sie kann Text enthalten)
        say("Fehler " + getattr(kind, "__name__", "unbekannt"))

    sys.excepthook = lambda t, v, tb: fail(t)
    threading.excepthook = lambda a: fail(a.exc_type)
    sys.unraisablehook = lambda a: fail(a.exc_type)


class Gone(Exception):
    """Der Aufrufer hat die Verbindung geschlossen."""


def shorten(text):
    """Ziffernfolgen: höchstens 12 Stellen, ab 5 Stellen einzeln; gleiche Sonderzeichen höchstens zweimal hintereinander."""
    text = re.sub(r"\d{5,}", lambda m: " ".join(m.group()[:12]), text)
    return re.sub(r"([^\w\s.,!?])(?:\s*\1){2,}", r"\1\1", text)


def pieces(phonemes, limit):
    """Lautschrift eines Satzes in Stücke von höchstens `limit` Zeichen, möglichst an Wortgrenzen."""
    start = 0
    while start < len(phonemes):
        end = min(len(phonemes), start + limit)
        if end < len(phonemes):
            for i in range(end, start + limit // 2, -1):
                if phonemes[i] == " ":
                    end = i
                    break
        yield phonemes[start:end]
        start = end


def installed(folder):
    """Sprachen mit vollständiger Stimme (<xx>.onnx + <xx>.onnx.json) – nur diese Liste gibt es."""
    out = {}
    try:
        names = os.listdir(folder)
    except OSError:
        return out
    for name in names:
        lang = name[:-5] if name.endswith(".onnx") else ""
        if LANG.match(lang) and os.path.isfile(os.path.join(folder, lang + ".onnx.json")):
            out[lang] = os.path.join(folder, name)
    return out


def clean(text):
    """Steuerzeichen und die Phonem-Klammern [[…]] von piper entfernen."""
    text = "".join(c if c.isprintable() else " " for c in text)
    while "[[" in text or "]]" in text:
        text = text.replace("[[", " ").replace("]]", " ")
    return " ".join(text.split())


class Voices:
    """Stimmen bei Bedarf laden; die zuletzt genutzten bleiben (höchstens `keep`)."""

    def __init__(self, folder, keep, threads):
        self.folder, self.keep, self.threads = folder, max(1, keep), max(1, threads)
        self.loaded = OrderedDict()

    def load(self, path):
        import onnxruntime
        from piper_tts.config import PiperConfig
        from piper_tts.voice import PiperVoice

        with open(path + ".json", "r", encoding="utf-8") as f:
            config = PiperConfig.from_dict(json.load(f))
        options = onnxruntime.SessionOptions()
        options.intra_op_num_threads = self.threads
        options.inter_op_num_threads = 1
        options.enable_cpu_mem_arena = False      # nach langen Sätzen den Speicher wieder freigeben
        options.log_severity_level = 4
        session = onnxruntime.InferenceSession(path, sess_options=options, providers=["CPUExecutionProvider"])
        return PiperVoice(session=session, config=config)

    def get(self, lang):
        path = installed(self.folder).get(lang)
        if path is None:
            return None
        key = (lang, os.path.realpath(path))
        voice = self.loaded.pop(key, None)
        if voice is None:
            while len(self.loaded) >= self.keep:
                self.loaded.popitem(last=False)
            voice = self.load(path)
        self.loaded[key] = voice
        return voice

    @staticmethod
    def pcm(audio):
        """Wie piper.synthesize: auf vollen Pegel bringen, 16 Bit."""
        import numpy as np
        peak = float(np.max(np.abs(audio))) if audio.size else 0.0
        audio = audio / peak if peak >= 1e-8 else np.zeros_like(audio)
        return (np.clip(audio, -1.0, 1.0) * 32767.0).astype(np.int16).tobytes()

    def speak(self, lang, text, gone=lambda: False):
        """WAV im Arbeitsspeicher, None = Stimme fehlt. Raises Gone, sobald der Aufrufer weg ist."""
        if gone():
            raise Gone
        voice = self.get(lang)
        if voice is None:
            return None
        started, rate = time.monotonic(), voice.config.sample_rate
        room = int(rate * MAX_SECONDS) * 2      # Bytes, die noch hineinpassen
        pcm = []
        for sentence in voice.phonemize(shorten(text)):
            if pcm and room > 0:
                pause = b"\0\0" * int(rate * 0.2)   # kurze Pause zwischen Sätzen
                pcm.append(pause[:room])
                room -= len(pcm[-1])
            for part in pieces(sentence, MAX_PIECE):
                if gone():
                    raise Gone
                if room <= 0 or (pcm and time.monotonic() - started >= MAX_COMPUTE):
                    break
                chunk = self.pcm(voice.phoneme_ids_to_audio(voice.phonemes_to_ids(part)))[:room]
                pcm.append(chunk)
                room -= len(chunk)
        buf = io.BytesIO()
        with wave.open(buf, "wb") as w:
            w.setnchannels(1)
            w.setsampwidth(2)
            w.setframerate(rate)
            w.writeframes(b"".join(pcm))
        return buf.getvalue()


class Server(ThreadingHTTPServer):
    daemon_threads = True
    request_queue_size = 16

    def __init__(self, address, key, voices):
        super().__init__(address, Handler)
        self.key, self.voices = key.encode("ascii"), voices
        self.conns = threading.BoundedSemaphore(MAX_CONN)
        self.waiting = threading.BoundedSemaphore(MAX_WAITING)
        self.lock = threading.Lock()

    def process_request(self, request, client_address):
        if not self.conns.acquire(blocking=False):
            self.shutdown_request(request)
            return
        super().process_request(request, client_address)

    def process_request_thread(self, request, client_address):
        try:
            super().process_request_thread(request, client_address)
        finally:
            self.conns.release()

    def handle_error(self, request, client_address):
        say("Fehler " + getattr(sys.exc_info()[0], "__name__", "unbekannt"))


class Handler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.0"    # eine Anfrage je Verbindung
    timeout = 15
    server_version = "GhostTTS"
    sys_version = ""

    def log_message(self, fmt, *args):
        pass

    def reply(self, code, body=b"", kind="application/json"):
        self.send_response(code)
        self.send_header("Content-Type", kind)
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        if self.command != "HEAD":
            self.wfile.write(body)

    def error(self, code, message):
        self.reply(code, json.dumps({"error": message}).encode("utf-8"))

    def send_error(self, code, message=None, explain=None):   # nie Teile der Anfrage zurückgeben
        self.close_connection = True
        self.error(code, "ungültig")

    def allowed(self):
        given = (self.headers.get("X-Api-Key") or "").encode("utf-8", "replace")
        return hmac.compare_digest(given, self.server.key)

    def gone(self):
        """Hat der Aufrufer die Verbindung geschlossen? (lesbar und am Ende; ohne etwas zu verbrauchen)"""
        try:
            readable = select.select([self.connection], [], [], 0)[0]
            return bool(readable) and self.connection.recv(1, socket.MSG_PEEK) == b""
        except (OSError, ValueError):
            return True

    def do_GET(self):
        if self.path == "/health":
            return self.reply(200, b'{"ok":true}')
        if not self.allowed():
            return self.error(403, "Schlüssel fehlt")
        if self.path == "/stimmen":
            return self.reply(200, json.dumps({"sprachen": sorted(installed(self.server.voices.folder))}).encode("utf-8"))
        return self.error(404, "unbekannt")

    def do_POST(self):
        if not self.allowed():
            return self.error(403, "Schlüssel fehlt")
        if self.path != "/sprechen":
            return self.error(404, "unbekannt")
        try:
            size = int(self.headers.get("Content-Length") or "")
        except ValueError:
            return self.error(411, "Länge fehlt")
        if not 0 < size <= MAX_BODY:
            return self.error(413, "zu groß")
        try:
            data = json.loads(self.rfile.read(size).decode("utf-8"))
            lang, text = data["lang"], data["text"]
            if not isinstance(lang, str) or not isinstance(text, str) or not LANG.match(lang):
                raise ValueError
        except (ValueError, KeyError, TypeError):
            return self.error(400, "ungültig")
        text = clean(text)
        if not text or len(text) > MAX_TEXT:
            return self.error(400, "Text leer oder zu lang")
        if not self.server.waiting.acquire(blocking=False):
            return self.error(503, "beschäftigt")
        try:
            with self.server.lock:
                audio = self.server.voices.speak(lang, text, self.gone)
        except Gone:
            self.close_connection = True
            return None
        except Exception as e:   # nur die Art, nie die Meldung
            say("Synthese-Fehler " + type(e).__name__)
            return self.error(500, "Synthese fehlgeschlagen")
        finally:
            self.server.waiting.release()
        if audio is None:
            return self.error(404, "Stimme fehlt")
        return self.reply(200, audio, "audio/wav")


def main():
    silence()
    cred = os.path.join(os.environ["CREDENTIALS_DIRECTORY"], "apikey")
    with open(cred, encoding="ascii") as f:
        key = f.read().strip()
    if len(key) < 32:
        say("API-Schlüssel fehlt")
        return 1
    port = int(os.environ["GN_TTS_PORT"])
    folder = os.environ["GN_TTS_VOICES"]

    # onnxruntime meldet von Haus aus Nutzungsdaten an Microsoft: aus, bevor die erste Sitzung entsteht
    os.environ["ORT_DISABLE_TELEMETRY"] = "1"
    import onnxruntime
    onnxruntime.disable_telemetry_events()
    import piper_tts.voice   # noqa: F401 – Fehler beim Laden fallen sofort auf

    voices = Voices(folder, int(os.environ.get("GN_TTS_CACHE", "2")), int(os.environ.get("GN_TTS_THREADS", "2")))
    server = Server(("127.0.0.1", port), key, voices)
    say("bereit auf 127.0.0.1:%d" % port)
    server.serve_forever()
    return 0


if __name__ == "__main__":
    sys.exit(main())
