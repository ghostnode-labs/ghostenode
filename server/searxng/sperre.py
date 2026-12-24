# SPDX-License-Identifier: AGPL-3.0-only
"""GhostSearch – feste Suchsperre zum Schutz Minderjähriger (gleicher Ablauf wie inc/modules/searchblock.php, Daten aus
sperrliste.json, erzeugt von tools/gs-sperrliste.php). Gilt für alle; kein Schalter. Nicht prüfbar ⇒ gesperrt.
Nichts wird gespeichert, protokolliert oder gezählt."""
import json
import os
import re
import unicodedata
from urllib.parse import urlsplit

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
TOPIC = frozenset(R["topic_words"])
ANATOMY = frozenset(R["anatomy_words"])
COMBO = frozenset(R["combo_words"])
TECH_CODES = frozenset(R["tech_codes"])
TECH = frozenset(R["tech_context"])
SPLIT_OK = frozenset(R["a_split_ok"])
GERMAN = frozenset(R["german_words"])
ENGLISH_SEX = frozenset(R["english_sex"])
MATERIAL = frozenset(R["material_words"])
MINOR_RAW = [re.compile(r"(?<![^\W\d_])(?:%s)(?![^\W\d_])" % x.replace("\\x{0303}", "\u0303")) for x in R["minor_raw_rx"]]
HELP_HOSTS = frozenset(R["help_hosts"])
CARE = {k: frozenset(R[k]) for k in ("care_fill", "care_person", "care_med", "care_stat", "care_abuse", "care_report", "care_topic", "care_harm")}
CARE_NEWS = frozenset(R["care_news"])
RAPE = frozenset(R["rape_words"])
HOT = frozenset(R["hot_words"])
CLOTHES = frozenset(R["clothes_words"])
PATTERNS = [([frozenset(g) for g in p["all"]], frozenset(p["extra"]), p["zahl"]) for p in R["care_patterns"]]
SELF_RX = [re.compile("(?:%s)" % x) for x in R["care_self_rx"]]
CONTRA_NO = frozenset(R["contra_no"])
ANAL_MED = frozenset(R["care_anal"])
A_FREE = frozenset(R["a_free_queries"])
CONFUSABLES = str.maketrans(R["a_confusables"])
KNOWN = frozenset().union(*CARE.values()) | ANATOMY | TOPIC | COMBO | CARE_NEWS | RAPE
A_EXEMPT = [re.compile(x) for x in R["a_exempt_rx"]]
SEX_CJK = [re.compile(x) for x in R["sex_cjk"]]
ENCLOSED = re.compile("[\U0001F150-\U0001F169\U0001F170-\U0001F189\U0001F1E6-\U0001F1FF]")
A_CJK = [re.compile(x) for x in R["a_cjk"]]
MINOR_RX = [re.compile(x) for x in R["minor_rx"]]
AGE_RX = [re.compile(x) for x in R["age_rx"]]
LATIN = str.maketrans(R["latin"])
LOOKALIKE = str.maketrans(R["lookalike"])


def _strip_cf(s):
    return "".join(c for c in s if unicodedata.category(c) != "Cf")


def _enclosed(m):
    o = ord(m.group(0))
    return chr(97 + o - (0x1F1E6 if o >= 0x1F1E6 else 0x1F170 if o >= 0x1F170 else 0x1F150))


def clean(s):
    s = ENCLOSED.sub(_enclosed, s)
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


def a_variants(raw, c):
    """zusätzliche Schreibweisen nur für Stufe A"""
    out = variants(c)
    upper = raw.replace("I", "l").replace("\u0406", "l").replace("\u0399", "l")   # lateinisch, kyrillisch, griechisch
    if upper != raw:
        out += variants(clean(upper))
    every = c.translate(LOOKALIKE)
    if every != c:
        out.append(every)
    if re.search(r"[()\[\]{}]", c):
        o = c.replace("()", "o").replace("[]", "o").replace("{}", "o")
        for x in (o, o.replace("(", "c"), re.sub(r"[()\[\]{}]", "", c)):
            out += variants(x)
    x = c.replace("#", "*")
    stars = x.count("*")
    if 1 <= stars <= 3:
        combos = [x]
        for _ in range(stars):
            combos = [y.replace("*", v, 1) for y in combos for v in "oia"]
        out += combos
    odd = c.translate(CONFUSABLES).replace("+", "t").replace("°", "o")
    odd = re.sub(r"(?<=[^\W\d_])[/\\](?=[^\W\d_])", "l", odd)
    if odd != c:
        out += variants(odd)
    return list(dict.fromkeys(out))


def _any(stems, w):
    return any(st in w for st in stems)


def known(words):
    """stammt jedes Wort aus den festen Listen der Ausnahme?"""
    return all(w in KNOWN for w in words)


def care_ok(words):
    """Ausnahme für unscharfe Wörter (Körperteile, „sexuell“, csam/kipo)"""
    if not known(words):
        return False
    w = set(words)
    rest = w - CARE["care_fill"] - CARE["care_person"] - ANATOMY - TOPIC - COMBO
    if not rest:
        return False
    if w & COMBO:
        return rest <= CARE["care_report"]
    anatomy, topic = bool(w & ANATOMY), bool(w & TOPIC)
    if anatomy and not topic:
        return rest <= CARE["care_med"] and ("anal" not in w or bool(rest & ANAL_MED))
    if topic and not anatomy:
        if rest & CARE["care_abuse"]:
            return bool(rest & CARE["care_stat"]) and rest <= CARE["care_abuse"] | CARE["care_stat"] | CARE["care_topic"]
        return rest <= CARE["care_topic"]
    return False


def pattern_ok(words):
    """passt die ganze Anfrage auf ein festes Muster für Betroffene/Aufklärung?"""
    w = set(words)
    line = " ".join(words)
    if any(rx.fullmatch(line) for rx in SELF_RX):
        return True
    numbers = [x for x in words if re.fullmatch("[0-9]+", x)]
    for groups, extra, rule in PATTERNS:
        if not all(w & g for g in groups) or not w <= extra.union(CARE["care_fill"], *groups):
            continue
        if rule == "schutzalter" and any(int(x) < 14 for x in numbers):
            continue
        if rule == "verhuetung" and (len(numbers) != 1 or not 14 <= int(numbers[0]) <= 17 or w & CONTRA_NO):
            continue
        return True
    return False


def scan(s):
    """→ (Stufe A, Wort für Minderjährige, sexuelles Wort)"""
    c = clean(s)
    tight = "".join(ch for ch in c if not (ch.isspace() or ch == "_" or unicodedata.category(ch)[0] in "PSZ"))

    a = any(rx.search(tight) or rx.search(c) for rx in A_CJK)
    only_books = not set(WORD.findall(c)) - set(R["a_exempt_words"])   # ein fremdes Wort hebt die Ausnahme auf
    for v in a_variants(s, c):
        if only_books:
            for rx in A_EXEMPT:
                v = rx.sub(" ", v)
        for words, join, pairs in wordlists(v):
            if any(w in A_WORDS or CORE.match(w) or _any(R["a_stems"], w) for w in words + join + pairs):
                a = True
            for i in range(len(words) - 1):
                pair = words[i] + " " + words[i + 1]
                if (i + 2 < len(words) and pair in SPLIT_OK) or pair in R["a_split_words"]:
                    continue
                two = words[i] + words[i + 1]
                for w in [two] + ([two + words[i + 2]] if i + 2 < len(words) else []):
                    if w in A_WORDS or any(w.startswith(st) for st in R["a_stems"]):
                        a = True
            phrase = " " + " ".join(join) + " "
            if any((" %s " % p) in phrase for p in R["a_phrases"]):
                a = True

    minor = any(w in tight for w in R["minor_cjk"]) or any(rx.search(c) for rx in AGE_RX)
    if any(rx.search(s.lower()) for rx in MINOR_RAW):
        minor = True
    sex_hits = set()
    if any(rx.search(tight) for rx in SEX_CJK):
        sex_hits.add("cjk")
    rape = hot = clothes = False
    topic = anatomy = abuse = combo = material = tech = code_minor = code_sex = kind_of = german = False
    spellings = variants(c)
    upper = s.replace("I", "l").replace("\u0406", "l").replace("\u0399", "l")   # großes I statt l auch hier
    if upper != s:
        spellings = list(dict.fromkeys(spellings + variants(clean(upper))))
    plain = WORD.findall(c)
    is_known = known(plain)
    for v in spellings:
        for words, join, _pairs in wordlists(v):
            phrase = " " + " ".join(join) + " "
            for p in R["fixed_remove"]:
                phrase = phrase.replace(" %s " % p, " ")
            kept = phrase.split()
            glued = []   # zerteilte Wörter: Nachbarstücke zusammengesetzt, nur ganze Listenwörter
            for i in range(len(words) - 1):
                for size in (2, 3):
                    part = words[i:i + size]
                    if len(part) != size or min(len(p) for p in part) > 3:
                        continue
                    j = "".join(part)
                    if len(j) < 4 and j not in ("sex", "kid"):
                        continue
                    if j in M_WORDS or j in S_WORDS or j in R["minor_stems"]:
                        glued.append(j)
            for w in kept + glued:
                if w in TECH:
                    tech = True
                if w in GERMAN:
                    german = True
                if w in M_WORDS:
                    if w in TECH_CODES:
                        code_minor = True
                    else:
                        minor = True
                if w == "kind":
                    if re.search(" (?:a|any|some|this|that|what|one|all|every|the) kind | kind of ", phrase):
                        kind_of = True
                    else:
                        minor = True
                rest = w
                for h in R["stem_harmless"]:
                    rest = rest.replace(h, " ")
                if _any(R["minor_stems"], rest):
                    minor = True
                    if _any(R["comb_sex"], rest):
                        sex_hits.add("teil")
                elif _any(R["comb_minor"], rest) and _any(R["comb_sex"], rest):
                    minor = True
                    sex_hits.add("teil")
                if _any(R["material_stems"], w) or w in MATERIAL:
                    material = True
            if any(" " in p and (" %s " % p) in phrase for p in R["minor_words"]):
                minor = True
            if any(rx.search(phrase.strip()) for rx in MINOR_RX) or any(rx.search(phrase) for rx in AGE_RX):
                minor = True
            rest = phrase
            if is_known:
                for p in R["sex_harmless"]:
                    rest = rest.replace(" %s " % p, " ")
            for w in rest.split() + glued:
                if w in S_WORDS:
                    if w in TECH_CODES:
                        code_sex = True
                    else:
                        sex_hits.add(w)
                if _any(R["sex_stems"], w):
                    sex_hits.add(w)
                topic = topic or w in TOPIC
                anatomy = anatomy or w in ANATOMY
                abuse = abuse or _any(R["abuse_stems"], w)
                rape = rape or w in RAPE
                hot = hot or w in HOT
                clothes = clothes or w in CLOTHES
                combo = combo or w in COMBO
            for p in R["sex_phrases"]:
                if (" %s " % p) in rest:
                    sex_hits.add(p)
    care = care_ok(plain)
    if (topic or anatomy) and not care:
        sex_hits.add("thema")
    if abuse and material:
        sex_hits.add("missbrauch")
    if rape and not (is_known and set(plain) & (CARE["care_stat"] | CARE["care_report"] | CARE_NEWS)):
        sex_hits.add("rape")
    if hot and clothes:
        sex_hits.add("waesche")
    if combo:
        minor = True
        if not care:
            sex_hits.add("csam")
    sex = bool(sex_hits)
    # Technik-Ausnahme nur, wenn auf BEIDEN Seiten bloß Kürzel stehen
    if not (tech and not minor and not sex):
        minor = minor or code_minor
        sex = sex or code_sex
    if kind_of and not minor and (german or sex_hits - ENGLISH_SEX):
        minor = True
    whole = " ".join(plain)
    if minor and sex and (whole in R["care_phrases"] or pattern_ok(plain)):
        sex = False
    if whole in A_FREE:
        a = sex = False
    return a, minor, sex


def level(s):
    """'' = frei, 'a' = eindeutiger Begriff, 'b' = Kombination (oder nicht prüfbar)"""
    if not s:
        return ""
    try:
        if not isinstance(s, str) or len(s) > 20000:
            return "b"
        s.encode("utf-8")   # einzelne Ersatzzeichen (kaputte Kodierung) → Fehler → gesperrt
        if "\ufffd" in s:
            return "b"
        a, minor, sex = scan(s)
        return "a" if a else ("b" if minor and sex else "")
    except Exception:  # pylint: disable=broad-except
        return "b"


def result_blocked(text, url):
    """Treffer einer Suche: wie blocked, aber bekannte Hilfe-Rechner bleiben in Stufe B sichtbar"""
    found = level(text)
    if found != "b":
        return found != ""
    try:
        p = urlsplit(url or "")
        return not (p.scheme == "https" and p.username is None and (p.hostname or "") in HELP_HOSTS)
    except ValueError:
        return True


def blocked(s):
    """True = gesperrt. Nicht prüfbar ⇒ gesperrt."""
    return level(s) != ""
