#!/bin/bash
#
# scripts/postStart.sh
#
# FPP calls this automatically after the FPPD daemon finishes starting up.
# No registration needed — FPP finds it by this exact filename.

PLUGIN_DIR="$(dirname "$(readlink -f "$0")")/.."
PLUGIN_PHP="${PLUGIN_DIR}/commands/TelegramFPPStarted.php"

if [ -f "$PLUGIN_PHP" ]; then
    /usr/bin/php "$PLUGIN_PHP" >/dev/null 2>&1 &
fi

# Log Remote Falcon detection status once per FPPD restart.
FPPHOME="${FPPHOME:-/home/fpp}"
TG_LOG="${FPPHOME}/media/logs/fpp-telegram.log"
RF_DIR="${FPPHOME}/media/plugins/remote-falcon"
RF_LOG="${FPPHOME}/media/logs/plugin-remote-falcon.log"
if [ -d "$RF_DIR" ] && [ -r "$RF_LOG" ]; then
    RF_STATUS="available"
else
    RF_STATUS="not available"
fi
echo "[$(date '+%Y-%m-%d %H:%M:%S')] [INFO] Remote Falcon integration: ${RF_STATUS}" >> "$TG_LOG" 2>/dev/null
