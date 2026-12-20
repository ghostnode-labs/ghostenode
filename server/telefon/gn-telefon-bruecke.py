#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-only
# GhostNode Telefon-Brücke – Start: systemd-Dienst gn-telefon-bruecke (eingerichtet von server/module/76-telefon.sh), python3 -I (keine fremden Pfade).
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.realpath(__file__)))

from gntel.main import main  # noqa: E402

if __name__ == '__main__':
    sys.exit(main())
