# SPDX-License-Identifier: GPL-2.0-or-later
# GhostNode Mumble-Authenticator – Copyright (C) 2026 GhostNode. Lizenz: GPL-2.0-or-later (siehe COPYING).
"""gnv1-Token der Webseite (inc/modules/voice.php, vo_token_make / vo_token_verify) offline prüfen.

Format: "gnv1." + base64url(JSON payload) + "." + base64url(HMAC-SHA256(GN_VOICE_AUTH_SECRET, "gnv1." + payload))
Payload: {v: 1, uid, name, groups[], iat, exp, jti, aud}. Gültig 120 s, einmalig (jti → voice/sync consume), aud = Sprach-Host.
"""
import base64
import hashlib
import hmac
import json
import re

TOKEN_RX = re.compile(r'^gnv1\.([A-Za-z0-9_-]{8,3000})\.([A-Za-z0-9_-]{16,200})$')
JTI_RX = re.compile(r'^[A-Za-z0-9_-]{16,64}$')
GROUP_RX = re.compile(r'^gn_[a-z0-9_]{1,60}$')
MIN_SECRET = 32
MAX_TTL = 600          # Tokens, die länger gelten wollen, sind kein Webseiten-Token (die Webseite gibt 120 s)
CLOCK_SKEW = 30        # wie die Webseite: iat darf höchstens 30 s in der Zukunft liegen
MAX_GROUPS = 400


def b64u(data):
    return base64.urlsafe_b64encode(data).rstrip(b'=').decode('ascii')


def b64u_dec(s):
    try:
        return base64.urlsafe_b64decode(s + '=' * (-len(s) % 4))
    except (ValueError, TypeError):
        return b''


def mac(secret, payload_b64):
    return b64u(hmac.new(secret.encode('utf-8'), ('gnv1.' + payload_b64).encode('ascii'), hashlib.sha256).digest())


def make(payload, secret):
    """Nur für Tests (die echte Ausgabe macht die Webseite)."""
    p = b64u(json.dumps(payload, ensure_ascii=False, separators=(',', ':')).encode('utf-8'))
    return 'gnv1.' + p + '.' + mac(secret, p)


def _int(v):
    return v if isinstance(v, int) and not isinstance(v, bool) else None


def verify(tok, secret, aud, now):
    """→ (payload, '') oder (None, Grund). Grund nie mit Token-Inhalt (landet im Protokoll)."""
    if not secret or len(secret) < MIN_SECRET:
        return None, 'secret'
    if not isinstance(tok, str):
        return None, 'format'
    m = TOKEN_RX.match(tok)
    if not m:
        return None, 'format'
    if not hmac.compare_digest(mac(secret, m.group(1)), m.group(2)):
        return None, 'mac'
    try:
        p = json.loads(b64u_dec(m.group(1)).decode('utf-8'))
    except (ValueError, UnicodeDecodeError):
        return None, 'payload'
    if not isinstance(p, dict) or _int(p.get('v')) != 1:
        return None, 'payload'
    uid, exp, iat = _int(p.get('uid')), _int(p.get('exp')), _int(p.get('iat'))
    if uid is None or uid <= 0 or exp is None or iat is None:
        return None, 'payload'
    jti = p.get('jti')
    if not isinstance(jti, str) or not JTI_RX.match(jti):
        return None, 'payload'
    if exp < now:
        return None, 'expired'
    if iat > now + CLOCK_SKEW or exp - iat > MAX_TTL:
        return None, 'time'
    a = p.get('aud')
    if not isinstance(a, str) or not aud or not hmac.compare_digest(a.encode('utf-8'), aud.encode('utf-8')):
        return None, 'aud'
    if not isinstance(p.get('groups', []), list):
        return None, 'payload'
    return p, ''


def clean_groups(groups):
    """Nur gn_-Gruppen in fester Schreibweise; gn_user hat jedes gültige Konto."""
    out = ['gn_user']
    for g in groups if isinstance(groups, list) else []:
        if isinstance(g, str) and GROUP_RX.match(g) and g not in out:
            out.append(g)
        if len(out) >= MAX_GROUPS:
            break
    return out


_NAME_BAD = re.compile(r'[\x00-\x1f\x7f<>"&]+')


def clean_name(s, max_len=40):
    if not isinstance(s, str):
        return ''
    s = ' '.join(_NAME_BAD.sub('', s).split())
    return s[:max_len]
