# SPDX-License-Identifier: AGPL-3.0-only
"""Start der Brücke: Einstellungen nur aus der Umgebung (systemd EnvironmentFile /etc/ghostnode/telefon-bruecke.env, root 0600)."""
import asyncio
import logging
import os
import signal
import sys

from .bridge import Bridge
from .calllog import CallLog
from .mumble import MumbleClient

EX_CONFIG = 78
USERNAME = 'GhostTelefon'


class ConfigError(Exception):
    pass


def load_config(env):
    def g(k, d=''):
        return (env.get(k) or d).strip()
    cfg = {'secret': g('GN_TEL_BRIDGE_SECRET'), 'host': g('TEL_MUMBLE_HOST', '127.0.0.1'), 'port': g('TEL_MUMBLE_PORT', '64738'),
           'sni': g('TEL_MUMBLE_SNI'), 'verify': g('TEL_MUMBLE_VERIFY', '1') != '0', 'channel': g('TEL_CHANNEL', '📞 Telefon-Support'),
           'as_port': g('TEL_AS_PORT', '4573'), 'days': g('TEL_LOG_DAYS', '30'), 'max_min': g('TEL_MAX_MIN', '60'),
           'state': g('STATE_DIRECTORY', '/var/lib/ghostnode-telefon').split(':')[0]}
    errs = []
    if len(cfg['secret']) < 32:
        errs.append('GN_TEL_BRIDGE_SECRET fehlt/zu kurz')
    try:
        for k in ('port', 'as_port', 'days', 'max_min'):
            cfg[k] = int(cfg[k])
        if not (1 <= cfg['port'] <= 65535 and 1024 <= cfg['as_port'] <= 65535):
            errs.append('Port ungültig')
    except ValueError:
        errs.append('Zahl erwartet (Port/Tage/Minuten)')
    if not cfg['verify'] and cfg['host'] not in ('127.0.0.1', '::1', 'localhost'):
        errs.append('TEL_MUMBLE_VERIFY=0 nur für 127.0.0.1')
    if not cfg['channel'] or len(cfg['channel']) > 100:
        errs.append('TEL_CHANNEL ungültig')
    if errs:
        raise ConfigError('; '.join(errs))
    return cfg


async def run(cfg):
    m = MumbleClient(cfg['host'], cfg['port'], USERNAME, cfg['secret'], cfg['channel'], sni=cfg['sni'] or None, verify=cfg['verify'])
    os.makedirs(cfg['state'], exist_ok=True)
    clog = CallLog(os.path.join(cfg['state'], 'anrufe.log'), cfg['days'])
    b = Bridge(m, clog, max_minutes=cfg['max_min'], status_path=os.path.join(cfg['state'], 'status.json'))
    srv = await asyncio.start_server(b.handle, '127.0.0.1', cfg['as_port'])   # nur lokal (Asterisk läuft auf demselben Server)
    stop = asyncio.Event()
    loop = asyncio.get_running_loop()
    for s in (signal.SIGTERM, signal.SIGINT):
        loop.add_signal_handler(s, stop.set)
    mt = asyncio.ensure_future(m.run())

    async def housekeeping():
        while True:
            clog.prune()
            for _ in range(60):
                b.write_status()
                await asyncio.sleep(15)
    hk = asyncio.ensure_future(housekeeping())
    await stop.wait()
    m.close()
    for t in (mt, hk):
        t.cancel()
    srv.close()


def main():
    logging.basicConfig(level=logging.INFO, format='%(levelname)s %(name)s: %(message)s', stream=sys.stderr)
    try:
        cfg = load_config(os.environ)
    except ConfigError as e:
        logging.error('Einrichtung unvollständig: %s', e)
        return EX_CONFIG
    asyncio.run(run(cfg))
    return 0
