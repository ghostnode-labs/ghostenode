#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode Video-Hilfe für die 18+-Prüfung per Ausweis-Upload (Besitzerin 2026-12-11) – eigene Umsetzung für GhostNode Labs.
#
# NUR EINE HILFE für die Besitzerin, nie eine Freigabe: Verified 18+ vergibt weiterhin nur sie selbst (inc/modules/idcheck.php).
# Läuft als gehärteter systemd-Dienst ghostnode-videocheck@ (Block „gn-videocheck“, server/module/63-videocheck.sh): je Verbindung auf
# dem Unix-Socket ein Prozess, stdin = Anfrage, stdout = Ergebnis (eine JSON-Zeile). Kein Netz, keine Schreibrechte (LimitFSIZE=0),
# Bilder nur im Speicher – nie auf die Platte, nie ins Protokoll (Fehler nur als Kurz-Code).
#
# Anfrage   b"GNVC1 " + JSON + b"\n" + Ausweis-Bild (JPEG) + Einzelbilder (JPEG) hintereinander
#           JSON: {"task": ["left", "up", "right"], "win": [[<von ms>, <bis ms>], …], "id": <Bytes Ausweis>, "frames": [[<ms>, <Bytes>], …]}
#           oder {"ping": 1}. Die Einsatzfenster „win“ gibt der Server zufällig vor; die Zeitstempel der Bilder kommen vom Browser (manipulierbar –
#           deshalb ist auch die Fensterprüfung nur ein Hinweis).
# Ergebnis  nur Zahlen, Flags und das Alter in Jahren – nie das Geburtsdatum, nie Gesichtsmerkmale, nie OCR-Text.
#
# Bausteine (Orientierung, nichts übernommen): OpenCV-Dokumentation „DNN-based Face Detection And Recognition“ (FaceDetectorYN mit
# YuNet, FaceRecognizerSF mit SFace, Kosinus-Schwelle 0,363), opencv_zoo models/face_detection_yunet + face_recognition_sface (README),
# ICAO Doc 9303 Teil 3 (Prüfziffer 7-3-1) und Teil 4/5 (TD3/TD1-Aufbau), Tesseract-Handbuch (stdin/stdout, --psm, Zeichen-Whitelist).
import ctypes
import json
import os
import re
import sys
import time
import hashlib
import datetime as _dt

VERSION = 2
MAGIC = b"GNVC1 "
MAX_HEADER = 8192
MAX_ID_BYTES = 8 * 1048576
MAX_FRAME_BYTES = 400 * 1024
MAX_TOTAL = 12 * 1048576
FRAMES_MIN, FRAMES_MAX = 8, 20
TASK_LEN = 3
MOVES = ("left", "right", "up", "down")

# Modelle aus opencv_zoo (fest: Commit + SHA-256, geprüft bei jedem Start; gleiche Werte in server/module/63-videocheck.sh)
MODELS = {
    "yunet": ("face_detection_yunet_2023mar.onnx", "8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4"),
    "sface": ("face_recognition_sface_2021dec.onnx", "0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79"),
}

# ---- Schwellen (dokumentiert in docs/dsfa-videocheck.md, „Schwellen“)
DET_SCORE = 0.80          # YuNet: Mindest-Sicherheit für ein Gesicht
SFACE_COS_MATCH = 0.363   # OpenCV-Doku: SFace, Kosinus ≥ 0,363 = dieselbe Person
AMPEL_GRUEN = 0.45        # deutlich über der OpenCV-Schwelle
PCT_FULL = 0.60           # Anzeige: Kosinus ≥ 0,60 = 100 %
YAW_T = 0.22              # Kopf links/rechts: Nase um ≥ 22 % des Augenabstands aus der Mitte
PITCH_T = 0.12            # Kopf hoch/runter: Lage der Nase zwischen Augen und Mund um ≥ 0,12 verschoben
MIN_RUN = 2               # eine Bewegung zählt ab 2 aufeinanderfolgenden Bildern
BASE_MS = 1000            # die ersten 1000 ms: gerade in die Kamera (Grundhaltung)
SPAN_MIN, SPAN_MAX = 3500, 9500
WIN_EARLY, WIN_LATE = 300, 900   # Toleranz um ein Einsatzfenster (Reaktionszeit, Bildabstand)


class VcError(Exception):
    """Fehler mit Kurz-Code (nie mit Bild- oder Personendaten)"""
    def __init__(self, code):
        super().__init__(code)
        self.code = code


# ====================================================================== Anfrage lesen (nur im Speicher)
def read_exact(stream, n):
    buf = bytearray()
    while len(buf) < n:
        chunk = stream.read(min(65536, n - len(buf)))
        if not chunk:
            raise VcError("kurz")
        buf += chunk
    return bytes(buf)


def read_header(stream):
    line = bytearray()
    while len(line) <= MAX_HEADER:
        c = stream.read(1)
        if not c:
            raise VcError("kopf")
        if c == b"\n":
            break
        line += c
    else:
        raise VcError("kopf")
    if not line.startswith(MAGIC):
        raise VcError("kopf")
    try:
        meta = json.loads(line[len(MAGIC):].decode("ascii"))
    except (ValueError, UnicodeDecodeError):
        raise VcError("kopf")
    if not isinstance(meta, dict):
        raise VcError("kopf")
    return meta


def check_meta(meta):
    """Kopf prüfen → (Aufgabe, Länge Ausweis, [(ms, Länge), …])"""
    task = meta.get("task")
    if not isinstance(task, list) or len(task) != TASK_LEN or len(set(task)) != TASK_LEN or any(m not in MOVES for m in task):
        raise VcError("aufgabe")
    win = meta.get("win")
    if not isinstance(win, list) or len(win) != TASK_LEN:
        raise VcError("aufgabe")
    lastw = BASE_MS - 1
    for w in win:
        if not (isinstance(w, list) and len(w) == 2 and all(isinstance(v, int) for v in w) and lastw < w[0] < w[1] <= 15000):
            raise VcError("aufgabe")
        lastw = w[1]
    idl = meta.get("id")
    if not isinstance(idl, int) or not 0 < idl <= MAX_ID_BYTES:
        raise VcError("ausweis")
    fr = meta.get("frames")
    if not isinstance(fr, list) or not FRAMES_MIN <= len(fr) <= FRAMES_MAX:
        raise VcError("bilder")
    out, last, total = [], -1, idl
    for x in fr:
        if not (isinstance(x, list) and len(x) == 2 and all(isinstance(v, int) for v in x)):
            raise VcError("bilder")
        t, n = x
        if not (0 <= t <= 20000 and t > last and 0 < n <= MAX_FRAME_BYTES):
            raise VcError("bilder")
        last = t
        total += n
        out.append((t, n))
    if total > MAX_TOTAL:
        raise VcError("gross")
    return list(task), [tuple(w) for w in win], idl, out


def read_request(stream):
    meta = read_header(stream)
    if meta.get("ping") == 1:
        return {"ping": True}
    task, win, idl, fr = check_meta(meta)
    idb = read_exact(stream, idl)
    frames = [(t, read_exact(stream, n)) for t, n in fr]
    return {"task": task, "win": win, "id": idb, "frames": frames}


# ====================================================================== Geburtsdatum (MRZ mit Prüfziffer, sonst Vorderseite)
def mrz_value(c):
    if c.isdigit():
        return ord(c) - 48
    if "A" <= c <= "Z":
        return ord(c) - 55
    if c == "<":
        return 0
    raise ValueError(c)


def mrz_check_digit(s):
    """ICAO 9303: Gewichte 7, 3, 1 – Summe mod 10"""
    w = (7, 3, 1)
    return sum(mrz_value(c) * w[i % 3] for i, c in enumerate(s)) % 10


_OCR_DIGIT = str.maketrans({"O": "0", "Q": "0", "D": "0", "U": "0", "I": "1", "L": "1", "T": "1", "Z": "2", "S": "5", "B": "8", "G": "6"})


def mrz_digits(s):
    """typische OCR-Verwechslungen in Zahlenfeldern der MRZ korrigieren"""
    return s.translate(_OCR_DIGIT)


def yymmdd(s, today, kind):
    if not re.fullmatch(r"\d{6}", s):
        return None
    yy, mm, dd = int(s[:2]), int(s[2:4]), int(s[4:])
    # Geburt: 20YY, wenn das nicht in der Zukunft liegt, sonst 19YY · Ablauf: immer 20YY
    for y in ((2000 + yy, 1900 + yy) if kind == "birth" else (2000 + yy,)):
        try:
            d = _dt.date(y, mm, dd)
        except ValueError:
            continue
        if kind != "birth" or d <= today:
            return d
    return None


_MRZ_RX = re.compile(r"([0-9OQDUILTZSBG]{6})([0-9OQDUILTZSBG])([MFX<])([0-9OQDUILTZSBG]{6})([0-9OQDUILTZSBG])")


def parse_mrz(text, today):
    """Geburts- und Ablaufdatum aus einer MRZ-Zeile (TD1 Zeile 2 oder TD3 Zeile 2) – nur mit stimmenden Prüfziffern.
    → {"birth": date, "expiry": date|None} oder None"""
    for raw in text.splitlines():
        line = re.sub(r"\s+", "", raw.upper()).replace("«", "<").replace("‹", "<")
        if len(line) < 15 or line.count("<") < 1:
            continue
        for m in _MRZ_RX.finditer(line):
            b, bc, _sex, e, ec = (mrz_digits(m.group(1)), mrz_digits(m.group(2)), m.group(3), mrz_digits(m.group(4)), mrz_digits(m.group(5)))
            if not (b.isdigit() and bc.isdigit() and e.isdigit() and ec.isdigit()):
                continue
            if mrz_check_digit(b) != int(bc) or mrz_check_digit(e) != int(ec):
                continue
            bd = yymmdd(b, today, "birth")
            ed = yymmdd(e, today, "expiry")
            if bd:
                return {"birth": bd, "expiry": ed}
    return None


_MONTHS = {"JAN": 1, "FEB": 2, "FEV": 2, "FÉV": 2, "MAR": 3, "MÄR": 3, "MRZ": 3, "APR": 4, "AVR": 4, "MAI": 5, "MAY": 5, "JUN": 6, "JUI": 6,
           "JUL": 7, "AUG": 8, "AOU": 8, "AOÛ": 8, "SEP": 9, "OKT": 10, "OCT": 10, "NOV": 11, "DEZ": 12, "DEC": 12, "DÉC": 12}
_NUM_DATE = re.compile(r"(?<!\d)(\d{1,2})\s?[.\-/]\s?(\d{1,2})\s?[.\-/]\s?(\d{4})(?!\d)")
_TXT_DATE = re.compile(r"(?<!\d)(\d{1,2})\s*([A-ZÄÖÜÉÛ]{3})[A-ZÄÖÜÉÛ./]*\s*(\d{4}|\d{2})(?!\d)")
_LABEL = re.compile(r"geburt|birth|naiss|geb\.|date of b", re.I)


def front_dates(text, today):
    """Daten der Vorderseite → [(date, beschriftet)]; „beschriftet“ = in der Zeile mit/nach „Geburtstag/Date of birth“"""
    out = []
    lines = [ln for ln in text.splitlines() if ln.strip()]   # Leerzeilen der OCR-Ausgabe zählen nicht
    for i, line in enumerate(lines):
        lab = bool(_LABEL.search(line)) or (i > 0 and bool(_LABEL.search(lines[i - 1])))
        up = line.upper()
        for m in _NUM_DATE.finditer(line):
            try:
                d = _dt.date(int(m.group(3)), int(m.group(2)), int(m.group(1)))
            except ValueError:
                continue
            out.append((d, lab))
        for m in _TXT_DATE.finditer(up):
            mo = _MONTHS.get(m.group(2)[:3])
            if not mo:
                continue
            y = int(m.group(3))
            if y < 100:
                y = 2000 + y if 2000 + y <= today.year else 1900 + y
            try:
                d = _dt.date(y, mo, int(m.group(1)))
            except ValueError:
                continue
            out.append((d, lab))
    return [(d, lab) for d, lab in out if 1900 <= d.year <= today.year + 15]


def age_years(birth, today):
    return today.year - birth.year - ((today.month, today.day) < (birth.month, birth.day))


def age_from_text(front_text, mrz_text, today):
    """Alter aus OCR-Text. Gespeichert wird nur: Jahre, ≥ 18, Quelle, Widerspruch, Ausweis abgelaufen – NIE das Datum.
    Quelle: mrz (Prüfziffern stimmen) · label (Datum neben „Geburtstag“) · earliest (frühestes Datum) · none (unsicher)."""
    res = {"years": None, "adult": None, "src": "none", "conflict": False, "doc_expired": None}
    mrz = parse_mrz(mrz_text, today) or parse_mrz(front_text, today)
    cands = [(d, lab) for d, lab in front_dates(front_text, today) if d <= today]
    birth, src = None, "none"
    if mrz:
        birth, src = mrz["birth"], "mrz"
        if mrz["expiry"]:
            res["doc_expired"] = mrz["expiry"] < today
        labelled = [d for d, lab in cands if lab]
        if labelled and all(d != birth for d in labelled):
            res["conflict"] = True
    else:
        labelled = sorted({d for d, lab in cands if lab})
        if len(labelled) == 1:
            birth, src = labelled[0], "label"
        elif len(labelled) > 1:
            res["conflict"] = True   # mehrere beschriftete Daten → nicht raten
        elif cands:
            birth, src = min(d for d, _ in cands), "earliest"
    if birth is not None:
        y = age_years(birth, today)
        if src != "mrz" and not 10 <= y <= 110:
            return res   # kein plausibles Geburtsdatum → unsicher
        if 0 <= y <= 130:
            res.update(years=y, adult=y >= 18, src=src)
    return res


# ====================================================================== Kopfhaltung + Aufgabe („Aufgabe erfüllt“ – nur ein Hinweis)
def pose(lm):
    """YuNet-Punkte [(rechtes Auge), (linkes Auge), (Nase), (rechter Mundwinkel), (linker Mundwinkel)] im UNGESPIEGELTEN Bild →
    (yaw, pitch). yaw > 0: Nase rechts im Bild = Kopf zur EIGENEN linken Seite gedreht. pitch: Lage der Nase zwischen Augen- und
    Mundlinie (≈ 0,5 geradeaus, kleiner = nach oben, größer = nach unten)."""
    (rex, rey), (lex, ley), (nx, ny), (rmx, rmy), (lmx, lmy) = lm
    ex, ey = (rex + lex) / 2.0, (rey + ley) / 2.0
    mx, my = (rmx + lmx) / 2.0, (rmy + lmy) / 2.0
    ed = ((lex - rex) ** 2 + (ley - rey) ** 2) ** 0.5
    vd = my - ey
    if ed < 1e-6 or vd < 1e-6:
        return None
    return ((nx - ex) / ed, (ny - ey) / vd)


def classify(dyaw, dpitch):
    sy, sp = abs(dyaw) / YAW_T, abs(dpitch) / PITCH_T
    if max(sy, sp) < 1.0:
        return "center"
    if sy >= sp:
        return "left" if dyaw > 0 else "right"
    return "up" if dpitch < 0 else "down"


def median(v):
    s = sorted(v)
    n = len(s)
    return None if n == 0 else (s[n // 2] if n % 2 else (s[n // 2 - 1] + s[n // 2]) / 2.0)


def runs(labels):
    """[label, …] → [(label, Länge), …]"""
    out = []
    for x in labels:
        if out and out[-1][0] == x:
            out[-1] = (x, out[-1][1] + 1)
        else:
            out.append((x, 1))
    return out


_MIRROR = {"left": "right", "right": "left", "up": "up", "down": "down"}


def is_subseq(need, seen):
    it = iter(seen)
    return all(any(x == y for y in it) for x in need)


def windows_check(runs_t, task, win):
    """runs_t: [(label, [ms, …])] (nur Bewegungen ≥ MIN_RUN) → jede verlangte Bewegung hat einen Lauf, dessen Bilder in ihrem
    Einsatzfenster (± Toleranz) liegen. Zeitstempel kommen vom Browser – nur ein Hinweis."""
    if not win:
        return None
    for m, (a, b) in zip(task, win):
        if not any(lab == m and all(a - WIN_EARLY <= t <= b + WIN_LATE for t in ts) for lab, ts in runs_t):
            return False
    return True


def task_check(samples, task, win=None):
    """samples: [(ms, (yaw, pitch) | None)] nach Zeit sortiert → {"ok", "seen", "mirrored", "base_ok", "win_ok"}.
    Grundhaltung = Median der Bilder vor BASE_MS (sonst aller Bilder). Erfüllt, wenn die verlangten Bewegungen in dieser Reihenfolge
    vorkommen (je ≥ MIN_RUN Bilder), höchstens eine weitere Bewegung dazwischen liegt und – mit Fenstern – jede im vorgegebenen
    Einsatzfenster liegt."""
    poses = [(t, p) for t, p in samples if p is not None]
    if len(poses) < FRAMES_MIN - 2:
        return {"ok": False, "seen": [], "mirrored": False, "base_ok": False, "win_ok": False if win else None}
    base = [p for t, p in poses if t < BASE_MS] or [p for _, p in poses]
    by, bp = median([p[0] for p in base]), median([p[1] for p in base])
    labels = [classify(p[0] - by, p[1] - bp) for _, p in poses]
    base_ok = all(classify(p[0] - by, p[1] - bp) == "center" for t, p in poses if t < BASE_MS)
    runs_t, i = [], 0
    for lab, n in runs(labels):
        if lab != "center" and n >= MIN_RUN:
            runs_t.append((lab, [poses[j][0] for j in range(i, i + n)]))
        i += n
    seen = [lab for lab, _ in runs_t]
    seen = [lab for i, lab in enumerate(seen) if i == 0 or seen[i - 1] != lab]
    win_ok = windows_check(runs_t, task, win)
    order_ok = base_ok and is_subseq(task, seen) and len(seen) <= len(task) + 1
    ok = order_ok and win_ok is not False
    mirrored = (not order_ok) and base_ok and is_subseq([_MIRROR[m] for m in task], seen) and len(seen) <= len(task) + 1 and task != [_MIRROR[m] for m in task]
    return {"ok": bool(ok), "seen": seen[:6], "mirrored": bool(mirrored), "base_ok": bool(base_ok), "win_ok": win_ok}


def match_pct(cos):
    return int(round(100 * min(1.0, max(0.0, cos) / PCT_FULL)))


def ampel(cos):
    return "gruen" if cos >= AMPEL_GRUEN else ("gelb" if cos >= SFACE_COS_MATCH else "rot")


# ====================================================================== Auswertung (Engine = OpenCV + Tesseract; in Tests eine Attrappe)
def analyse(req, engine, today=None):
    t0 = time.monotonic()
    today = today or _dt.date.today()
    task, frames = req["task"], req["frames"]
    ts = [t for t, _ in frames]
    span = ts[-1] - ts[0]
    info = []
    for t, b in frames:
        img = engine.decode(b)
        if img is None:
            raise VcError("dekodieren")
        faces = engine.faces(img)
        one = len(faces) == 1
        info.append({"t": t, "img": img, "n": len(faces), "face": faces[0] if one else None,
                     "pose": pose(engine.landmarks(faces[0])) if one else None, "score": engine.score(faces[0]) if one else 0.0})
    one_face = [x for x in info if x["face"] is not None]
    tc = task_check([(x["t"], x["pose"]) for x in info], task, req.get("win"))
    res = {"v": VERSION, "ok": True, "frames": len(frames), "one_face": len(one_face), "all_one_face": len(one_face) == len(frames),
           "multi_face": sum(1 for x in info if x["n"] > 1), "timing_ok": SPAN_MIN <= span <= SPAN_MAX, "task": task,
           "task_ok": tc["ok"], "seen": tc["seen"], "mirrored": tc["mirrored"], "base_ok": tc["base_ok"], "win_ok": tc["win_ok"],
           "same_person": False, "same_min": None, "id_face": False, "match": None, "best": None}
    best = None
    if one_face:
        # bestes Bild: möglichst gerade (Grundhaltung), hohe Sicherheit
        ref = [x for x in one_face if x["pose"] is not None]
        if ref:
            by, bp = median([x["pose"][0] for x in ref]), median([x["pose"][1] for x in ref])
            best = min(ref, key=lambda x: abs(x["pose"][0] - by) / YAW_T + abs(x["pose"][1] - bp) / PITCH_T - x["score"])
        else:
            best = max(one_face, key=lambda x: x["score"])
        res["best"] = info.index(best)
        fb = engine.feature(best["img"], best["face"])
        sims = [engine.cosine(fb, engine.feature(x["img"], x["face"])) for x in one_face if x is not best]
        res["same_min"] = round(min(sims), 3) if sims else None
        res["same_person"] = bool(sims) and min(sims) >= SFACE_COS_MATCH and len(one_face) >= len(frames) - 1
        idimg = engine.decode(req["id"])
        if idimg is None:
            raise VcError("dekodieren")
        idf = engine.faces(idimg, id_card=True)
        if idf:
            face = max(idf, key=engine.area)   # größtes Gesicht = Passbild (nicht das kleine Sicherheitsbild)
            res["id_face"] = True
            cos = engine.cosine(fb, engine.feature(idimg, face))
            res["match"] = {"cos": round(cos, 3), "pct": match_pct(cos), "ampel": ampel(cos)}
    else:
        idimg = engine.decode(req["id"])
        if idimg is None:
            raise VcError("dekodieren")
    ftxt, mtxt = engine.ocr(idimg)
    res["age"] = age_from_text(ftxt, mtxt, today)
    res["live_hint"] = bool(res["task_ok"] and res["all_one_face"] and res["same_person"] and res["timing_ok"])
    res["ms"] = int((time.monotonic() - t0) * 1000)
    return res


class CvEngine:
    """OpenCV (YuNet + SFace) und Tesseract – alles im Speicher. Tesseract liest PNG über stdin und schreibt Text nach stdout."""
    def __init__(self, model_dir, tesseract="/usr/bin/tesseract"):
        os.environ.setdefault("OPENCV_IO_MAX_IMAGE_PIXELS", "30000000")
        import cv2          # noqa: E402 – erst hier (Tests der reinen Logik brauchen kein OpenCV)
        import numpy as np  # noqa: E402
        self.cv2, self.np, self.tess = cv2, np, tesseract
        cv2.setNumThreads(2)
        paths = {}
        for k, (name, sha) in MODELS.items():
            p = os.path.join(model_dir, name)
            h = hashlib.sha256()
            with open(p, "rb") as f:
                for chunk in iter(lambda: f.read(1 << 20), b""):
                    h.update(chunk)
            if h.hexdigest() != sha:
                raise VcError("modell")
            paths[k] = p
        self.det = cv2.FaceDetectorYN.create(paths["yunet"], "", (320, 320), DET_SCORE, 0.3, 50)
        self.rec = cv2.FaceRecognizerSF.create(paths["sface"], "")

    def decode(self, b):
        a = self.np.frombuffer(b, dtype=self.np.uint8)
        img = self.cv2.imdecode(a, self.cv2.IMREAD_COLOR)
        if img is None or img.ndim != 3 or max(img.shape[:2]) > 6000:
            return None
        return img

    def faces(self, img, id_card=False):
        h, w = img.shape[:2]
        s = min(1.0, (1280.0 if id_card else 640.0) / max(h, w))
        im = img if s >= 1.0 else self.cv2.resize(img, (max(1, int(w * s)), max(1, int(h * s))), interpolation=self.cv2.INTER_AREA)
        self.det.setInputSize((im.shape[1], im.shape[0]))
        _, f = self.det.detect(im)
        if f is None:
            return []
        out = []
        for row in f:
            r = row.copy()
            if s < 1.0:
                r[:14] = r[:14] / s
            if float(r[14]) >= DET_SCORE:
                out.append(r)
        return out

    @staticmethod
    def landmarks(face):
        return [(float(face[4 + 2 * i]), float(face[5 + 2 * i])) for i in range(5)]

    @staticmethod
    def score(face):
        return float(face[14])

    @staticmethod
    def area(face):
        return float(face[2]) * float(face[3])

    def feature(self, img, face):
        return self.rec.feature(self.rec.alignCrop(img, face)).copy()

    def cosine(self, a, b):
        return float(self.rec.match(a, b, self.cv2.FaceRecognizerSF_FR_COSINE))

    def _tess(self, gray, args):
        import subprocess  # noqa: E402
        ok, png = self.cv2.imencode(".png", gray)
        if not ok:
            return ""
        env = {"PATH": "/usr/bin:/bin", "OMP_THREAD_LIMIT": "1", "LC_ALL": "C.UTF-8"}
        try:
            r = subprocess.run([self.tess, "stdin", "stdout"] + args, input=png.tobytes(), stdout=subprocess.PIPE, stderr=subprocess.DEVNULL,
                               timeout=25, env=env, check=False, preexec_fn=no_core)
        except (OSError, subprocess.TimeoutExpired):
            return ""
        return r.stdout.decode("utf-8", "replace") if r.returncode == 0 else ""

    def ocr(self, img):
        """→ (Text der ganzen Vorderseite, Text des unteren Drittels nur mit MRZ-Zeichen). Nur im Speicher."""
        cv2 = self.cv2
        g = cv2.cvtColor(img, cv2.COLOR_BGR2GRAY)
        h, w = g.shape[:2]
        if max(h, w) < 1600:
            f = 1600.0 / max(h, w)
            g = cv2.resize(g, (int(w * f), int(h * f)), interpolation=cv2.INTER_CUBIC)
            h, w = g.shape[:2]
        g = cv2.threshold(g, 0, 255, cv2.THRESH_BINARY | cv2.THRESH_OTSU)[1]
        front = self._tess(g, ["-l", "deu+eng", "--psm", "6"])
        low = g[int(h * 0.62):, :]
        mrz = self._tess(low, ["-l", "eng", "--psm", "6", "-c", "tessedit_char_whitelist=ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789<"])
        return front, mrz

    def selftest(self):
        """Erkennung (leeres Bild → kein Gesicht), Merkmale (synthetisches 112×112-Bild → 128 Werte), Texterkennung (gerenderter Text)"""
        np, cv2 = self.np, self.cv2
        blank = np.full((240, 320, 3), 255, dtype=np.uint8)
        if self.faces(blank):
            raise VcError("selbsttest")
        syn = np.zeros((112, 112, 3), dtype=np.uint8)
        syn[:, :, 0] = np.arange(112, dtype=np.uint8)[None, :] * 2
        syn[:, :, 1] = np.arange(112, dtype=np.uint8)[:, None] * 2
        f = self.rec.feature(syn)
        if f is None or f.size != 128 or not np.all(np.isfinite(f)):
            raise VcError("selbsttest")
        txt = np.full((120, 900), 255, dtype=np.uint8)
        cv2.putText(txt, "GHOSTNODE 12.08.1990", (20, 80), cv2.FONT_HERSHEY_SIMPLEX, 1.6, 0, 3)
        out = self._tess(txt, ["-l", "deu+eng", "--psm", "7"])
        return {"ocr": "12.08.1990" in out.replace(" ", ""), "feature": True}


def no_core():
    """im Kindprozess (Tesseract): keine Core-Dumps"""
    import resource  # noqa: E402
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))


def no_dump():
    """Prozess nicht „dumpable“: keine Core-Dumps, kein ptrace/proc-Zugriff anderer Prozesse desselben Benutzers (prctl PR_SET_DUMPABLE 0)"""
    try:
        import resource  # noqa: E402
        resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
        libc = ctypes.CDLL(None, use_errno=True)
        return libc.prctl(4, 0, 0, 0, 0) == 0   # PR_SET_DUMPABLE = 4
    except (OSError, AttributeError, ValueError):
        return False


def main(argv):
    model_dir = "/opt/ghostnode/videocheck/models"
    mode = "serve"
    for a in argv[1:]:
        if a.startswith("--models="):
            model_dir = a.split("=", 1)[1]
        elif a in ("--serve", "--selftest", "--version"):
            mode = a[2:]
        else:
            print("Aufruf: ghostnode-videocheck.py [--serve|--selftest|--version] [--models=ORDNER]", file=sys.stderr)
            return 2
    if mode == "version":
        print(VERSION)
        return 0
    no_dump()
    out = sys.stdout
    try:
        if mode == "selftest":
            eng = CvEngine(model_dir)
            r = {"ok": True, "v": VERSION, "models": True}
            r.update(eng.selftest())
        else:
            req = read_request(sys.stdin.buffer)
            eng = CvEngine(model_dir)
            if req.get("ping"):
                r = {"ok": True, "v": VERSION, "models": True}
                r.update(eng.selftest())
            else:
                r = analyse(req, eng)
                req = None
    except VcError as e:
        r = {"ok": False, "v": VERSION, "err": e.code}
    except MemoryError:
        r = {"ok": False, "v": VERSION, "err": "speicher"}
    except Exception as e:  # noqa: BLE001 – nur der Name des Fehlers ins Protokoll, nie Inhalte
        print("ghostnode-videocheck: " + type(e).__name__, file=sys.stderr)
        r = {"ok": False, "v": VERSION, "err": "intern"}
    out.write(json.dumps(r, separators=(",", ":")) + "\n")
    out.flush()
    return 0 if r.get("ok") else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv))
