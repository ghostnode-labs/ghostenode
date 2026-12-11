#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-only
"""Tests für server/libexec/ghostnode-videocheck.py (Video-Hilfe der 18+-Prüfung) – reine Logik, ohne OpenCV und ohne echte Gesichter:
MRZ-Prüfziffern (ICAO-9303-Musterdaten), Datumslogik (Jahrhundert, Beschriftung, Widerspruch, „unsicher“ statt raten), Kopfhaltung und
Reihenfolge der Aufgabe mit synthetischen Punkten, Ampel/Prozent, Anfrage-Grenzen, Auswertung mit einer Attrappe (Ergebnis ohne Datum).
Aufruf: python3 -I tools/tests/videocheck_py_test.py"""
import datetime as dt
import importlib.util
import io
import itertools
import json
import os
import sys
import unittest

sys.dont_write_bytecode = True   # nie __pycache__ in server/libexec (der Root-Quelltext liest alle Dateien dort)
HERE = os.path.dirname(os.path.abspath(__file__))
SRC = os.path.join(HERE, "..", "..", "server", "libexec", "ghostnode-videocheck.py")
spec = importlib.util.spec_from_file_location("ghostnode_videocheck", SRC)
vc = importlib.util.module_from_spec(spec)
spec.loader.exec_module(vc)
TODAY = dt.date(2026, 12, 11)


def lm(yaw=0.0, pitch=0.55, s=1.0, dx=0.0, dy=0.0):
    """synthetische YuNet-Punkte: Augenabstand 60 px, Augen–Mund 60 px; yaw/pitch wie in vc.pose() definiert"""
    ex, ey = 200.0 + dx, 200.0 + dy
    return [(ex - 30 * s, ey), (ex + 30 * s, ey), (ex + yaw * 60 * s, ey + pitch * 60 * s), (ex - 25 * s, ey + 60 * s), (ex + 25 * s, ey + 60 * s)]


POSE = {"center": (0.0, 0.55), "left": (0.35, 0.55), "right": (-0.35, 0.55), "up": (0.0, 0.35), "down": (0.0, 0.75)}


def samples(seq, step=400, start=100):
    """seq: Liste von Haltungs-Namen je Bild → [(ms, (yaw, pitch))]"""
    return [(start + i * step, vc.pose(lm(*POSE[p]))) for i, p in enumerate(seq)]


def script(task):
    """typischer Ablauf von 16 Bildern (alle 400 ms): 3× gerade, je 3× Bewegung mit 1× gerade dazwischen, 2× gerade"""
    return ["center"] * 3 + [task[0]] * 3 + ["center"] + [task[1]] * 3 + ["center"] + [task[2]] * 3 + ["center"] * 2


WIN = [(1200, 2300), (2800, 3900), (4400, 5500)]   # passende Einsatzfenster zu script() (Bilder bei 1300–2100, 2900–3700, 4500–5300 ms)
T3 = ["left", "up", "right"]


class Mrz(unittest.TestCase):
    def test_check_digits_icao(self):
        # ICAO Doc 9303 Musterdaten (Teil 4, „ERIKSSON“-Beispiel)
        self.assertEqual(vc.mrz_check_digit("L898902C3"), 6)
        self.assertEqual(vc.mrz_check_digit("740812"), 2)
        self.assertEqual(vc.mrz_check_digit("120415"), 9)
        self.assertEqual(vc.mrz_check_digit("<<<<<<"), 0)
        self.assertEqual(vc.mrz_check_digit("A"), 0)    # 10 × 7 = 70
        self.assertEqual(vc.mrz_check_digit("Z"), 5)    # 35 × 7 = 245

    def test_td3_line(self):
        r = vc.parse_mrz("P<UTOERIKSSON<<ANNA<MARIA<<<<<<<<<<<<<<<<<<<\nL898902C36UTO7408122F1204159ZE184226B<<<<<10\n", TODAY)
        self.assertEqual(r["birth"], dt.date(1974, 8, 12))
        self.assertEqual(r["expiry"], dt.date(2012, 4, 15))

    def test_td1_line(self):
        r = vc.parse_mrz("I<UTOD231458907<<<<<<<<<<<<<<<\n7408122F1204159UTO<<<<<<<<<<<6\nERIKSSON<<ANNA<MARIA<<<<<<<<<<\n", TODAY)
        self.assertEqual(r["birth"], dt.date(1974, 8, 12))

    def test_ocr_confusions_and_spaces(self):
        r = vc.parse_mrz("L898902C36UTO 74O8I22F12O4159ZE184226B<<<<<10", TODAY)
        self.assertIsNotNone(r)
        self.assertEqual(r["birth"], dt.date(1974, 8, 12))

    def test_wrong_check_digit(self):
        self.assertIsNone(vc.parse_mrz("L898902C36UTO7408123F1204159ZE184226B<<<<<10", TODAY))
        self.assertIsNone(vc.parse_mrz("L898902C36UTO7408122F1204158ZE184226B<<<<<10", TODAY))
        self.assertIsNone(vc.parse_mrz("kein Text 7408122", TODAY))

    def test_century(self):
        self.assertEqual(vc.yymmdd("240101", TODAY, "birth"), dt.date(2024, 1, 1))
        self.assertEqual(vc.yymmdd("500101", TODAY, "birth"), dt.date(1950, 1, 1))
        self.assertEqual(vc.yymmdd("261212", TODAY, "birth"), dt.date(1926, 12, 12))   # morgen → 1926
        self.assertEqual(vc.yymmdd("261211", TODAY, "birth"), dt.date(2026, 12, 11))
        self.assertEqual(vc.yymmdd("310403", TODAY, "expiry"), dt.date(2031, 4, 3))
        self.assertIsNone(vc.yymmdd("991332", TODAY, "birth"))
        self.assertIsNone(vc.yymmdd("12345", TODAY, "birth"))


class Datum(unittest.TestCase):
    def test_mrz_wins_and_expiry(self):
        a = vc.age_from_text("Geburtstag\n12.08.1974", "L898902C36UTO7408122F1204159ZE184226B<<<<<10", TODAY)
        self.assertEqual((a["years"], a["adult"], a["src"], a["conflict"], a["doc_expired"]), (52, True, "mrz", False, True))

    def test_mrz_conflict_with_label(self):
        a = vc.age_from_text("Geburtstag / Date of birth\n01.01.2010", "L898902C36UTO7408122F1204159ZE184226B<<<<<10", TODAY)
        self.assertEqual(a["src"], "mrz")
        self.assertTrue(a["conflict"])

    def test_label_next_line(self):
        a = vc.age_from_text("Geburtstag / Date of birth\n\n 12.08.2004 BERLIN\nGültig bis 03.04.2031", "", TODAY)
        self.assertEqual((a["years"], a["adult"], a["src"]), (22, True, "label"))

    def test_under_18(self):
        a = vc.age_from_text("Geburtsdatum: 12.12.2008", "", TODAY)
        self.assertEqual((a["years"], a["adult"], a["src"]), (17, False, "label"))
        a = vc.age_from_text("Geburtsdatum: 11.12.2008", "", TODAY)
        self.assertEqual((a["years"], a["adult"]), (18, True))   # Geburtstag heute → 18

    def test_earliest_without_label(self):
        a = vc.age_from_text("3. 07.05.1999 MÜNCHEN\n4a. 01.02.2020\n4b. 31.01.2035", "", TODAY)
        self.assertEqual((a["years"], a["src"]), (27, "earliest"))

    def test_month_names(self):
        a = vc.age_from_text("Date of birth\n12 AUG/AOÛT 1990", "", TODAY)
        self.assertEqual((a["years"], a["src"]), (36, "label"))
        a = vc.age_from_text("Geburtstag\n05 MÄR 01", "", TODAY)
        self.assertEqual((a["years"], a["src"]), (25, "label"))

    def test_unsure_instead_of_guess(self):
        for front in ("", "nur Text ohne Datum", "Gültig bis 03.04.2031", "Ausgestellt 01.02.2024",
                      "Geburtstag 01.01.1990\nGeburtsort\nGeburtsname 02.02.1991"):
            a = vc.age_from_text(front, "", TODAY)
            self.assertEqual((a["years"], a["adult"], a["src"]), (None, None, "none"), front)
        self.assertTrue(vc.age_from_text("Geburtstag 01.01.1990\nGeburtsname 02.02.1991", "", TODAY)["conflict"])

    def test_no_invalid_dates(self):
        self.assertEqual(vc.front_dates("31.02.1990 und 12.13.1990", TODAY), [])


class Haltung(unittest.TestCase):
    def test_pose_signs(self):
        y0, p0 = vc.pose(lm())
        self.assertAlmostEqual(y0, 0.0)
        self.assertGreater(vc.pose(lm(0.3))[0], 0.2)     # Nase rechts im Bild = eigene linke Seite
        self.assertLess(vc.pose(lm(-0.3))[0], -0.2)
        self.assertLess(vc.pose(lm(0, 0.4))[1], p0)       # nach oben: Nase näher an den Augen
        self.assertGreater(vc.pose(lm(0, 0.7))[1], p0)
        # unabhängig von Größe und Lage des Gesichts im Bild
        a, b = vc.pose(lm(0.3, 0.6)), vc.pose(lm(0.3, 0.6, s=2.5, dx=90, dy=-40))
        self.assertAlmostEqual(a[0], b[0])
        self.assertAlmostEqual(a[1], b[1])
        self.assertIsNone(vc.pose([(0, 0)] * 5))

    def test_classify(self):
        self.assertEqual(vc.classify(0.1, 0.05), "center")
        self.assertEqual(vc.classify(0.3, 0.0), "left")
        self.assertEqual(vc.classify(-0.3, 0.0), "right")
        self.assertEqual(vc.classify(0.0, -0.2), "up")
        self.assertEqual(vc.classify(0.0, 0.2), "down")
        self.assertEqual(vc.classify(0.25, 0.2), "down")   # stärkere Abweichung entscheidet (relativ zur Schwelle)

    def test_all_tasks_in_order(self):
        for task in itertools.permutations(vc.MOVES, 3):
            r = vc.task_check(samples(script(task)), list(task), WIN)
            self.assertTrue(r["ok"] and r["win_ok"], task)
            self.assertEqual(r["seen"], list(task))
            r2 = vc.task_check(samples(script(task[::-1])), list(task), WIN)   # falsche Reihenfolge
            self.assertFalse(r2["ok"], task)

    def test_windows(self):
        # richtige Reihenfolge, aber Bewegungen außerhalb der vom Server vorgegebenen Fenster → nicht erfüllt
        late = [(1200, 2300), (4400, 5500), (6000, 7000)]
        r = vc.task_check(samples(script(T3)), T3, late)
        self.assertFalse(r["ok"])
        self.assertFalse(r["win_ok"])
        self.assertEqual(r["seen"], T3)
        # ohne Fenster: nur Reihenfolge (win_ok = None)
        r = vc.task_check(samples(script(T3)), T3)
        self.assertTrue(r["ok"])
        self.assertIsNone(r["win_ok"])
        # Reaktionszeit: Bewegung kommt bis 900 ms nach Fensterende noch an
        shifted = [(t + 600, p) for t, p in samples(script(T3))]
        self.assertTrue(vc.task_check(shifted, T3, WIN)["win_ok"])

    def test_offset_baseline(self):
        # Person hält den Kopf von Anfang an etwas schräg: zählt wird relativ zur Grundhaltung
        seq = [(t, (p[0] + 0.15, p[1] + 0.05)) for t, p in samples(script(["up", "right", "down"]))]
        self.assertTrue(vc.task_check(seq, ["up", "right", "down"], WIN)["ok"])

    def test_single_frame_blips_ignored(self):
        seq = ["center"] * 3 + ["left"] * 3 + ["down"] + ["up"] * 3 + ["center"] + ["right"] * 3 + ["center"] * 2
        r = vc.task_check(samples(seq), T3, WIN)
        self.assertTrue(r["ok"])
        self.assertEqual(r["seen"], T3)

    def test_one_extra_move_tolerated_two_not(self):
        seq = ["center"] * 3 + ["left"] * 3 + ["down"] * 2 + ["up"] * 2 + ["center"] + ["right"] * 3 + ["center"] * 2
        self.assertTrue(vc.task_check(samples(seq), T3)["ok"])
        seq = ["center"] * 3 + ["down"] * 2 + ["left"] * 3 + ["down"] * 2 + ["up"] * 2 + ["right"] * 3 + ["center"] * 2
        self.assertFalse(vc.task_check(samples(seq), T3)["ok"])

    def test_missing_move(self):
        seq = ["center"] * 3 + ["left"] * 3 + ["center"] + ["up"] * 3 + ["center"] * 6
        self.assertFalse(vc.task_check(samples(seq), T3, WIN)["ok"])
        self.assertFalse(vc.task_check(samples(["center"] * 16), T3, WIN)["ok"])

    def test_not_straight_at_start(self):
        seq = ["left"] * 3 + ["left"] * 3 + ["center"] + ["up"] * 3 + ["center"] + ["right"] * 3 + ["center"] * 2
        self.assertFalse(vc.task_check(samples(seq), T3, WIN)["ok"])   # Grundhaltung schon gedreht → „links“ wird nicht erkannt

    def test_mirrored_reported_not_accepted(self):
        r = vc.task_check(samples(script(["right", "up", "left"])), T3, WIN)
        self.assertFalse(r["ok"])
        self.assertTrue(r["mirrored"])
        r = vc.task_check(samples(script(["down", "up", "left"])), ["up", "down", "left"], WIN)
        self.assertFalse(r["mirrored"])   # hoch/runter wird beim Spiegeln nicht vertauscht

    def test_too_few_faces(self):
        s = samples(script(T3))
        s = [(t, p if i in (0, 3, 6, 9, 12) else None) for i, (t, p) in enumerate(s)]
        self.assertFalse(vc.task_check(s, T3, WIN)["ok"])


class Abgleich(unittest.TestCase):
    def test_percent_and_traffic_light(self):
        self.assertEqual(vc.match_pct(0.60), 100)
        self.assertEqual(vc.match_pct(0.90), 100)
        self.assertEqual(vc.match_pct(0.363), 60)
        self.assertEqual(vc.match_pct(0.552), 92)
        self.assertEqual(vc.match_pct(-0.2), 0)
        self.assertEqual(vc.ampel(0.45), "gruen")
        self.assertEqual(vc.ampel(0.449), "gelb")
        self.assertEqual(vc.ampel(0.363), "gelb")
        self.assertEqual(vc.ampel(0.362), "rot")


def header(meta):
    return vc.MAGIC + json.dumps(meta).encode("ascii") + b"\n"


class Anfrage(unittest.TestCase):
    def good(self, n=15):
        return {"task": list(T3), "win": [list(w) for w in WIN], "id": 10, "frames": [[100 + i * 350, 5] for i in range(n)]}

    def test_read_ok(self):
        m = self.good()
        body = header(m) + b"I" * 10 + b"".join(bytes([65 + i]) * 5 for i in range(15))
        r = vc.read_request(io.BytesIO(body))
        self.assertEqual(r["task"], T3)
        self.assertEqual(r["win"], WIN)
        self.assertEqual(r["id"], b"I" * 10)
        self.assertEqual(len(r["frames"]), 15)
        self.assertEqual(r["frames"][2], (800, b"C" * 5))

    def test_ping(self):
        self.assertEqual(vc.read_request(io.BytesIO(header({"ping": 1}))), {"ping": True})

    def bad(self, meta, code):
        with self.assertRaises(vc.VcError) as c:
            vc.check_meta(meta)
        self.assertEqual(c.exception.code, code)

    def test_limits(self):
        m = self.good()
        self.bad(dict(m, task=["left", "left", "up"]), "aufgabe")
        self.bad(dict(m, task=["left", "jump", "up"]), "aufgabe")
        self.bad(dict(m, task=["left", "up"]), "aufgabe")
        self.bad(dict(m, win=[[1200, 2300], [2800, 3900]]), "aufgabe")
        self.bad(dict(m, win=[[1200, 2300], [2200, 3900], [4400, 5500]]), "aufgabe")   # überlappend
        self.bad(dict(m, win=[[500, 900], [2800, 3900], [4400, 5500]]), "aufgabe")     # vor dem Ende der Grundhaltung
        self.bad(dict(m, win=[[1200, 2300], [2800, 3900], [4400, 4400]]), "aufgabe")
        self.bad(dict(m, id=0), "ausweis")
        self.bad(dict(m, id=vc.MAX_ID_BYTES + 1), "ausweis")
        self.bad(self.good(vc.FRAMES_MIN - 1), "bilder")
        self.bad(self.good(vc.FRAMES_MAX + 1), "bilder")
        self.bad(dict(m, frames=[[100, 5], [100, 5]] + m["frames"][2:]), "bilder")   # Zeit nicht steigend
        self.bad(dict(m, frames=[[100, vc.MAX_FRAME_BYTES + 1]] + m["frames"][1:]), "bilder")
        self.bad(dict(m, frames=[[100, 5.5]] + m["frames"][1:]), "bilder")
        big = dict(m, id=vc.MAX_ID_BYTES, frames=[[i * 350, vc.MAX_FRAME_BYTES] for i in range(16)])
        self.bad(big, "gross")

    def test_bad_header_and_short_body(self):
        for body in (b"GNVC2 {}\n", b"GNVC1 [1]\n", b"GNVC1 {bad\n", b"GNVC1 " + b"x" * (vc.MAX_HEADER + 10), b""):
            with self.assertRaises(vc.VcError):
                vc.read_request(io.BytesIO(body))
        with self.assertRaises(vc.VcError) as c:
            vc.read_request(io.BytesIO(header(self.good()) + b"I" * 10 + b"A" * 7))
        self.assertEqual(c.exception.code, "kurz")


class FakeEngine:
    """Attrappe: „Bilder“ sind Bytes, Gesichter sind Listen von Punkten; Merkmale sind feste Vektoren je Person."""
    def __init__(self, faces_by_frame, id_faces, persons, ocr=("", "")):
        self.fb, self.idf, self.persons, self.text = faces_by_frame, id_faces, persons, ocr

    def decode(self, b):
        return None if b == b"kaputt" else b

    def faces(self, img, id_card=False):
        return self.idf if id_card else self.fb[img]

    def landmarks(self, f):
        return f["lm"]

    def score(self, f):
        return 0.95

    def area(self, f):
        return f["area"]

    def feature(self, img, f):
        return self.persons[f["who"]]

    def cosine(self, a, b):
        dot = sum(x * y for x, y in zip(a, b))
        na = sum(x * x for x in a) ** 0.5
        nb = sum(y * y for y in b) ** 0.5
        return dot / (na * nb)

    def ocr(self, img):
        return self.text


PERSONS = {"A": [1.0, 0.0, 0.0], "A2": [0.9, 0.3, 0.0], "B": [0.0, 1.0, 0.0], "C": [0.40, 0.0, 0.9165]}


def build(seq, who="A", id_who="A2", task=tuple(T3), extra=None, ocr=("Geburtstag\n12.08.1990", "")):
    frames, fb = [], {}
    for i, p in enumerate(seq):
        key = b"f%02d" % i
        faces = [{"lm": lm(*POSE[p]), "who": who, "area": 1}]
        if extra and i in extra:
            faces = extra[i]
        fb[key] = faces
        frames.append((100 + i * 400, key))
    id_faces = [{"lm": lm(), "who": "B", "area": 100}, {"lm": lm(), "who": id_who, "area": 9000}] if id_who else []
    return {"task": list(task), "win": WIN, "id": b"ausweis", "frames": frames}, FakeEngine(fb, id_faces, PERSONS, ocr)


class Auswertung(unittest.TestCase):
    def test_happy_path(self):
        req, eng = build(script(T3))
        r = vc.analyse(req, eng, TODAY)
        self.assertTrue(r["ok"] and r["task_ok"] and r["win_ok"] and r["all_one_face"] and r["same_person"] and r["timing_ok"] and r["live_hint"])
        self.assertTrue(r["id_face"])
        self.assertEqual(r["match"]["ampel"], "gruen")        # größtes Ausweis-Gesicht (A2) statt Sicherheitsbild (B)
        self.assertEqual(r["age"]["years"], 36)
        self.assertEqual(r["best"], 0)
        s = json.dumps(r)
        for leak in ("1990", "12.08", "08-12", "ausweis", "lm"):
            self.assertNotIn(leak, s)                          # kein Datum, keine Bilddaten, keine Punkte im Ergebnis

    def test_other_person_on_id(self):
        req, eng = build(script(T3), id_who="C")
        r = vc.analyse(req, eng, TODAY)
        self.assertEqual((r["match"]["ampel"], r["match"]["pct"]), ("gelb", 67))
        req, eng = build(script(T3), id_who="B")
        self.assertEqual(vc.analyse(req, eng, TODAY)["match"]["ampel"], "rot")

    def test_no_face_on_id(self):
        req, eng = build(script(T3), id_who=None)
        r = vc.analyse(req, eng, TODAY)
        self.assertFalse(r["id_face"])
        self.assertIsNone(r["match"])

    def test_second_face_and_person_swap(self):
        req, eng = build(script(T3), extra={5: [{"lm": lm(*POSE["left"]), "who": "A", "area": 1}, {"lm": lm(), "who": "B", "area": 1}]})
        r = vc.analyse(req, eng, TODAY)
        self.assertFalse(r["all_one_face"])
        self.assertEqual(r["multi_face"], 1)
        self.assertFalse(r["live_hint"])
        req, eng = build(script(T3), extra={8: [{"lm": lm(*POSE["up"]), "who": "B", "area": 1}]})
        r = vc.analyse(req, eng, TODAY)
        self.assertFalse(r["same_person"])
        self.assertFalse(r["live_hint"])

    def test_wrong_task(self):
        req, eng = build(script(T3), task=("right", "down", "left"))
        r = vc.analyse(req, eng, TODAY)
        self.assertFalse(r["task_ok"])
        self.assertFalse(r["live_hint"])
        self.assertTrue(r["same_person"])

    def test_timing(self):
        req, eng = build(script(T3))
        req["frames"] = [(t // 4, k) for t, k in req["frames"]]   # 16 Bilder in 1,6 s
        self.assertFalse(vc.analyse(req, eng, TODAY)["timing_ok"])

    def test_decode_error(self):
        req, eng = build(script(T3))
        req["frames"][3] = (req["frames"][3][0], b"kaputt")
        with self.assertRaises(vc.VcError):
            vc.analyse(req, eng, TODAY)

    def test_main_version(self):
        out = io.StringIO()
        old = sys.stdout
        sys.stdout = out
        try:
            self.assertEqual(vc.main(["x", "--version"]), 0)
        finally:
            sys.stdout = old
        self.assertEqual(out.getvalue().strip(), str(vc.VERSION))


class Quelltext(unittest.TestCase):
    src = open(SRC, encoding="utf-8").read()

    def test_no_disk_writes_no_network(self):
        for bad in ("open(p, \"w", "open(p, 'w", ".write_bytes", "imwrite", "tempfile", "socket", "urllib", "requests", "NamedTemporary", "print(req", "print(img"):
            self.assertNotIn(bad, self.src, bad)
        self.assertIn('"stdin", "stdout"', self.src)          # Tesseract nur über stdin/stdout

    def test_no_insightface(self):
        self.assertNotIn("insightface", self.src.lower())
        self.assertNotIn("arcface", self.src.lower())


if __name__ == "__main__":
    r = unittest.main(exit=False, verbosity=1).result
    n = r.testsRun
    f = len(r.failures) + len(r.errors)
    print("videocheck_py_test: %d ok, %d Fehler" % (n - f, f))
    sys.exit(1 if f else 0)
