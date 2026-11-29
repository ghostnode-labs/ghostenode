# SPDX-License-Identifier: GPL-2.0-or-later
import logging

logging.getLogger("gnauth").addHandler(logging.NullHandler())   # Tests: keine Protokoll-Ausgabe (assertLogs prüft trotzdem)
