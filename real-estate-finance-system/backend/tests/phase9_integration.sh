#!/usr/bin/env bash
# Seeds one real license on the already-running license-server (via its
# admin API) and runs phase9_license_guard_integration_test.php against it.
cd "$(dirname "$0")/.." || exit 1

ADMIN_URL="${LICENSE_ADMIN_URL:-http://127.0.0.1:8099/api/admin}"
ADMIN_USER="${LICENSE_ADMIN_USERNAME:-provider}"
ADMIN_PASS="${LICENSE_ADMIN_PASSWORD:-ProviderPass123!}"

TOKEN=$(curl -s -X POST "$ADMIN_URL/auth/login" -H "Content-Type: application/json" \
    -d "{\"username\":\"$ADMIN_USER\",\"password\":\"$ADMIN_PASS\"}" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["token"] ?? "";')

if [ -z "$TOKEN" ]; then
    echo "FAIL: could not log into the license-server admin API at $ADMIN_URL as $ADMIN_USER"
    exit 1
fi

PRODUCT_ID=$(curl -s "$ADMIN_URL/products" -H "Authorization: Bearer $TOKEN" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["products"][0]["id"] ?? "";')

CUSTOMER_ID=$(curl -s -X POST "$ADMIN_URL/customers" -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
    -d '{"name":"[Phase 9 Integration Test] Customer"}' | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["customer"]["id"] ?? "";')

GEN_RESPONSE=$(curl -s -X POST "$ADMIN_URL/licenses" -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
    -d "{\"customer_id\":\"$CUSTOMER_ID\",\"product_id\":\"$PRODUCT_ID\",\"license_type\":\"perpetual\",\"max_devices\":3}")

TEST_LICENSE_KEY=$(echo "$GEN_RESPONSE" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["plaintext_key"] ?? "";')
TEST_LICENSE_ID=$(echo "$GEN_RESPONSE" | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["license"]["id"] ?? "";')

if [ -z "$TEST_LICENSE_KEY" ] || [ -z "$TEST_LICENSE_ID" ]; then
    echo "FAIL: could not generate a test license via the admin API"
    exit 1
fi

echo "Seeded test license under customer '[Phase 9 Integration Test] Customer'"

TEST_LICENSE_KEY=$TEST_LICENSE_KEY TEST_LICENSE_ID=$TEST_LICENSE_ID LICENSE_ADMIN_TOKEN=$TOKEN \
    LICENSE_SERVER_URL="${LICENSE_SERVER_URL:-http://127.0.0.1:8099/api}" \
    LICENSE_ADMIN_URL="$ADMIN_URL" \
    php tests/phase9_license_guard_integration_test.php
