#!/usr/bin/env bash
# Stops the local dev MariaDB instance started by dev_mysql_start.sh.
set -euo pipefail
cd "$(dirname "$0")/.."

PIDFILE="$(pwd)/data/mysql/mysqld.pid"

if [ ! -f "$PIDFILE" ]; then
    echo "No pid file found - dev MariaDB does not appear to be running."
    exit 0
fi

PID="$(cat "$PIDFILE")"
if kill -0 "$PID" 2>/dev/null; then
    kill "$PID"
    echo "Stopped dev MariaDB (pid $PID)."
else
    echo "Pid file present but process $PID is not running."
fi
