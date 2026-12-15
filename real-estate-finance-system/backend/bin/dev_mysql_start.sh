#!/usr/bin/env bash
# Starts a dedicated MariaDB instance for LOCAL DEVELOPMENT/TESTING of online
# mode only. It is NOT part of the shipped product - the real app connects to
# a hosted MySQL the customer configures (Part 5 of the spec); this is just a
# convenient stand-in so Phase 4+ work can be verified against a real MySQL
# server without touching whatever is already running on :3306 on this
# machine (a separate MySQL 8 Windows service was found there - see
# docs/PHASE1_AUDIT.md).
#
# Data lives in data/mysql/datadir (gitignored, throwaway - delete the folder
# and re-run data/mysql install if you want a clean instance).
set -euo pipefail
cd "$(dirname "$0")/.."

DATADIR="$(pwd)/data/mysql/datadir"
SOCK="$(pwd)/data/mysql/mysql.sock"
PIDFILE="$(pwd)/data/mysql/mysqld.pid"
LOGFILE="$(pwd)/data/mysql/mysqld.log"
PORT="${DEV_MYSQL_PORT:-3307}"

if [ ! -d "$DATADIR" ]; then
    mkdir -p "$DATADIR"
    /c/xampp/mysql/bin/mysql_install_db.exe --datadir="$(cygpath -w "$DATADIR" 2>/dev/null || echo "$DATADIR")"
fi

if [ -f "$PIDFILE" ] && kill -0 "$(cat "$PIDFILE")" 2>/dev/null; then
    echo "Dev MariaDB already running (pid $(cat "$PIDFILE")) on port $PORT"
    exit 0
fi

nohup /c/xampp/mysql/bin/mysqld.exe \
    --datadir="$DATADIR" \
    --port="$PORT" \
    --bind-address=127.0.0.1 \
    --socket="$SOCK" \
    --pid-file="$PIDFILE" \
    --log-error="$LOGFILE" \
    > "$(pwd)/data/mysql/start.log" 2>&1 &
disown

sleep 2
echo "Dev MariaDB starting on 127.0.0.1:$PORT (root, blank password). Log: $LOGFILE"
