#!/bin/sh
# Aufgabenplaner der Webseite (Feeds, Kalender, Status, Webhooks, Föderation, Backups der Seite …)
set -a; [ -r @CONF_DIR@/web.env ] && . @CONF_DIR@/web.env; set +a
exec /usr/bin/php @WEB_DIR@/cron.php
