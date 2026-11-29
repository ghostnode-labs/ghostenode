#!/usr/bin/env python3
# SPDX-License-Identifier: GPL-2.0-or-later
# GhostNode Mumble-Authenticator (Voice 2.0) – Copyright (C) 2026 GhostNode. Lizenz: GPL-2.0-or-later (siehe COPYING).
# Start: systemd-Dienst ghostnode-mumble-auth (eingerichtet von server/ghostnode-root.sh), python3 -I (keine fremden Pfade).
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.realpath(__file__)))   # nur der eigene, root-eigene Ordner (/opt/ghostnode-mumble-auth)

from gnauth.service import main  # noqa: E402

if __name__ == '__main__':
    sys.exit(main())
