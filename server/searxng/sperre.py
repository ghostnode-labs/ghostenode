# SPDX-License-Identifier: AGPL-3.0-only
"""GhostSearch – feste Suchsperre zum Schutz Minderjähriger (gleicher Ablauf wie inc/modules/searchblock.php, Daten aus
sperrliste.json, erzeugt von tools/gs-sperrliste.php). Gilt für alle; kein Schalter. Nicht prüfbar ⇒ gesperrt.
Nichts wird gespeichert, protokolliert oder gezählt."""
import json
import os
import re
import unicodedata

with open(os.path.join(os.path.dirname(os.path.abspath(__file__)), "sperrliste.json"), encoding="utf-8") as _fh:
    R = json.load(_fh)   # fehlt die Datei, startet der Dienst nicht

INVISIBLE = re.compile("[\x00-\x08\x0b\x0c\x0e-\x1f\x7f\u034f\u115f\u1160\u17b4\u17b5\u180b-\u180e\u2800\u3164\ufe00-\ufe0f\uffa0]+")
MARKS = re.compile("[\u0300-\u036f]+")
ALNUM = r"[^\W_]"          # Buchstabe oder Ziffer
LETTER = r"[^\W\d_]"
WORD = re.compile(ALNUM + "+")
LEETCHUNK = re.compile(r"(?:[^\W_]|[@$€!|])+")
HASLETTER = re.compile(LETTER)
STRETCH = re.compile("(" + LETTER + r")\1{2,}")
INNER = re.compile("(?<=" + LETTER + r")(?:(?![^\W_]|\s).)+(?=" + LETTER + ")", re.S)

_comb = "|".join(R["a_comb"])
_core = "|".join(R["a_core"])
CORE = re.compile("^(?:(?:%s)+(?:%s)(?:%s)*|(?:%s)(?:%s)*)s?$" % (_comb, _core, _comb, _core, _comb))
A_WORDS = frozenset(R["a_words"])
M_WORDS = frozenset(R["minor_words"])
S_WORDS = frozenset(R["sex_words"])
A_CJK = [re.compile(x) for x in R["a_cjk"]]
MINOR_RX = [re.compile(x) for x in R["minor_rx"]]
AGE_RX = [re.compile(x) for x in R["age_rx"]]
LATIN = str.maketrans(R["latin"])
LOOKALIKE = str.maketrans(R["lookalike"])


def _strip_cf(s):
    return "".join(c for c in s if unicodedata.category(c) != "Cf")


def clean(s):
    s = unicodedata.normalize("NFKC", s).lower()
    s = INVISIBLE.sub("", _strip_cf(s))
    s = unicodedata.normalize("NFC", MARKS.sub("", unicodedata.normalize("NFKD", s)))
    s = s.translate(LATIN)
    return WORD.sub(lambda m: m.group(0).translate(LOOKALIKE) if re.search("[a-z]", m.group(0)) else m.group(0), s)


def variants(c):
    out = [c]
    if re.search("[013457@$€!|]", c):
        for one in "il":
            table = str.maketrans({"0": "o", "1": one, "3": "e", "4": "a", "5": "s", "7": "t", "@": "a", "$": "s", "€": "e", "!": one, "|": one})
            out.append(LEETCHUNK.sub(lambda m: m.group(0).rstrip("!|").translate(table) if HASLETTER.search(m.group(0)) else m.group(0), c))
    for v in list(out):
        if STRETCH.search(v):
            out.append(STRETCH.sub(r"\1", v))
            out.append(STRETCH.sub(r"\1\1", v))
    return list(dict.fromkeys(out))


def wordlists(v):
    for x in (v, INNER.sub("", v)):
        words = WORD.findall(x)
        join, run = [], ""
        for t in words:
            if len(t) == 1 and HASLETTER.match(t):
                run += t
                continue
            if run:
                join.append(run)
                run = ""
            join.append(t)
        if run:
            join.append(run)
        pairs = [a + b for a, b in zip(words, words[1:]) if len(a) <= 2 and len(b) <= 2]
        yield words, join, pairs


def scan(s):
    """→ (Stufe A, Wort für Minderjährige, sexuelles Wort)"""
    c = clean(s)
    tight = "".join(ch for ch in c if not (ch.isspace() or ch == "_" or unicodedata.category(ch)[0] in "PSZ"))
    a = any(rx.search(tight) or rx.search(c) for rx in A_CJK)
    minor = any(w in tight for w in R["minor_cjk"]) or any(rx.search(c) for rx in AGE_RX)
    sex = any(w in tight for w in R["sex_cjk"])
    for v in variants(c):
        for words, join, pairs in wordlists(v):
            phrase = " " + " ".join(join) + " "
            for w in words + join + pairs:
                if w in A_WORDS or CORE.match(w) or any(st in w for st in R["a_stems"]):
                    a = True
            if any(w in M_WORDS for w in words + join):
                minor = True
            if any((" %s " % p) in phrase for p in R["a_phrases"]):
                a = True
            if any(" " in p and (" %s " % p) in phrase for p in R["minor_words"]):
                minor = True
            if any(rx.search(phrase.strip()) for rx in MINOR_RX) or any(rx.search(phrase) for rx in AGE_RX):
                minor = True
            rest = phrase
            for p in R["sex_harmless"]:
                rest = rest.replace(" %s " % p, " ")
            if any(w in S_WORDS or any(st in w for st in R["sex_stems"]) for w in rest.split()):
                sex = True
            if any((" %s " % p) in rest for p in R["sex_phrases"]):
                sex = True
    return a, minor, sex


def blocked(s):
    """True = gesperrt. Nicht prüfbar ⇒ gesperrt."""
    if not s:
        return False
    try:
        if not isinstance(s, str) or len(s) > 20000:
            return True
        s.encode("utf-8")   # einzelne Ersatzzeichen (kaputte Kodierung) → Fehler → gesperrt
        if "\ufffd" in s:
            return True
        a, minor, sex = scan(s)
        return a or (minor and sex)
    except Exception:  # pylint: disable=broad-except
        return True
