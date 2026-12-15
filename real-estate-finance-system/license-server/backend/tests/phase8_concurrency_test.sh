#!/usr/bin/env bash
# Proves the Part 8 requirement literally: "Use database transactions on
# the License Server to ensure that simultaneous activation requests
# cannot exceed three devices." Fires 6 real concurrent HTTP requests at
# /api/activate (6 distinct device_ids) against a license with
# max_devices=3, and asserts exactly 3 succeed.
#
# Deliberately no `set -e`/pipefail here - they interact badly with
# backgrounded `&` jobs in a non-interactive script (observed hanging
# indefinitely during development; a plain script with explicit exit-code
# checks below is more predictable).
cd "$(dirname "$0")/.." || exit 1

HOST="127.0.0.1"
DB_PORT="${MYSQL_PORT:-3307}"
DB_USER="${MYSQL_USERNAME:-root}"
DB_PASS="${MYSQL_PASSWORD:-}"
DATABASE="rfms_license_phase8_concurrency_$$"
APP_PORT=8199
TMPDIR="$(mktemp -d)"

cleanup() {
    [ -n "$SERVER_PID" ] && kill "$SERVER_PID" >/dev/null 2>&1
    php -r "
        \$pdo = new PDO('mysql:host=$HOST;port=$DB_PORT', '$DB_USER', '$DB_PASS');
        \$pdo->exec('DROP DATABASE IF EXISTS \`$DATABASE\`');
    " >/dev/null 2>&1
    rm -rf "$TMPDIR"
}

echo "Creating throwaway database $DATABASE..."
php -r "
    \$pdo = new PDO('mysql:host=$HOST;port=$DB_PORT', '$DB_USER', '$DB_PASS');
    \$pdo->exec('CREATE DATABASE \`$DATABASE\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
"

MYSQL_HOST=$HOST MYSQL_PORT=$DB_PORT MYSQL_DATABASE=$DATABASE MYSQL_USERNAME=$DB_USER MYSQL_PASSWORD=$DB_PASS \
    php bin/migrate.php > "$TMPDIR/migrate.log" 2>&1

echo "Seeding a license with max_devices=3..."
PLAINTEXT_KEY=$(MYSQL_HOST=$HOST MYSQL_PORT=$DB_PORT MYSQL_DATABASE=$DATABASE MYSQL_USERNAME=$DB_USER MYSQL_PASSWORD=$DB_PASS \
    php tests/support/seed_concurrency_license.php)

if [ -z "$PLAINTEXT_KEY" ]; then
    echo "FAIL: could not seed a license key"
    cleanup
    exit 1
fi
echo "License key: $PLAINTEXT_KEY"

echo "Starting server on port $APP_PORT..."
MYSQL_HOST=$HOST MYSQL_PORT=$DB_PORT MYSQL_DATABASE=$DATABASE MYSQL_USERNAME=$DB_USER MYSQL_PASSWORD=$DB_PASS \
    php -S "$HOST:$APP_PORT" -t public public/index.php > "$TMPDIR/server.log" 2>&1 &
SERVER_PID=$!
sleep 1

echo "Firing 6 concurrent activation requests (only 3 slots available)..."
curl -s -m 10 -o "$TMPDIR/resp_1.json" -w "%{http_code}" -X POST "http://$HOST:$APP_PORT/api/activate" -H "Content-Type: application/json" -d "{\"license_key\":\"$PLAINTEXT_KEY\",\"device_id\":\"c-device-1\"}" > "$TMPDIR/code_1.txt" &
CURL_PID_1=$!
curl -s -m 10 -o "$TMPDIR/resp_2.json" -w "%{http_code}" -X POST "http://$HOST:$APP_PORT/api/activate" -H "Content-Type: application/json" -d "{\"license_key\":\"$PLAINTEXT_KEY\",\"device_id\":\"c-device-2\"}" > "$TMPDIR/code_2.txt" &
CURL_PID_2=$!
curl -s -m 10 -o "$TMPDIR/resp_3.json" -w "%{http_code}" -X POST "http://$HOST:$APP_PORT/api/activate" -H "Content-Type: application/json" -d "{\"license_key\":\"$PLAINTEXT_KEY\",\"device_id\":\"c-device-3\"}" > "$TMPDIR/code_3.txt" &
CURL_PID_3=$!
curl -s -m 10 -o "$TMPDIR/resp_4.json" -w "%{http_code}" -X POST "http://$HOST:$APP_PORT/api/activate" -H "Content-Type: application/json" -d "{\"license_key\":\"$PLAINTEXT_KEY\",\"device_id\":\"c-device-4\"}" > "$TMPDIR/code_4.txt" &
CURL_PID_4=$!
curl -s -m 10 -o "$TMPDIR/resp_5.json" -w "%{http_code}" -X POST "http://$HOST:$APP_PORT/api/activate" -H "Content-Type: application/json" -d "{\"license_key\":\"$PLAINTEXT_KEY\",\"device_id\":\"c-device-5\"}" > "$TMPDIR/code_5.txt" &
CURL_PID_5=$!
curl -s -m 10 -o "$TMPDIR/resp_6.json" -w "%{http_code}" -X POST "http://$HOST:$APP_PORT/api/activate" -H "Content-Type: application/json" -d "{\"license_key\":\"$PLAINTEXT_KEY\",\"device_id\":\"c-device-6\"}" > "$TMPDIR/code_6.txt" &
CURL_PID_6=$!

# Wait only on the curl jobs by PID - a bare `wait` would also block on
# $SERVER_PID (the long-running php -S process, which never exits on its
# own) since it's a background job in this same shell too.
wait $CURL_PID_1 $CURL_PID_2 $CURL_PID_3 $CURL_PID_4 $CURL_PID_5 $CURL_PID_6

SUCCESS_COUNT=0
CONFLICT_COUNT=0
for i in 1 2 3 4 5 6; do
    code=$(cat "$TMPDIR/code_$i.txt" 2>/dev/null)
    if [ "$code" = "200" ]; then
        SUCCESS_COUNT=$((SUCCESS_COUNT + 1))
    elif [ "$code" = "409" ]; then
        CONFLICT_COUNT=$((CONFLICT_COUNT + 1))
    else
        echo "UNEXPECTED status [$code] for request $i: $(cat "$TMPDIR/resp_$i.json" 2>/dev/null)"
    fi
done

echo "Successful activations: $SUCCESS_COUNT, rejected (409): $CONFLICT_COUNT"

DB_ACTIVE_COUNT=$(MYSQL_HOST=$HOST MYSQL_PORT=$DB_PORT MYSQL_DATABASE=$DATABASE MYSQL_USERNAME=$DB_USER MYSQL_PASSWORD=$DB_PASS \
    php tests/support/count_active_devices.php)

echo "Active device rows in DB: $DB_ACTIVE_COUNT"

RESULT=1
if [ "$SUCCESS_COUNT" = "3" ] && [ "$CONFLICT_COUNT" = "3" ] && [ "$DB_ACTIVE_COUNT" = "3" ]; then
    echo ""
    echo "PASS: exactly 3 of 6 concurrent activations succeeded, 3 were rejected, DB agrees - the device cap held under race conditions."
    RESULT=0
else
    echo ""
    echo "FAIL: expected exactly 3 successes / 3 conflicts / 3 DB rows, got $SUCCESS_COUNT / $CONFLICT_COUNT / $DB_ACTIVE_COUNT"
fi

cleanup
exit $RESULT
