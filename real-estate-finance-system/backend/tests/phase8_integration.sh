#!/usr/bin/env bash
# Seeds two real licenses on the ALREADY-RUNNING license-server (via its
# admin API, same as a provider admin would do through the UI), then runs
# phase8_license_client_smoke_test.php against them - proving the customer
# app's LicenseClientService and the license-server's activation endpoint
# actually work together, not just against each other's mocks.
#
# Requires: license-server backend already running (default
# http://127.0.0.1:8099) with at least one provider admin account.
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
    -d '{"name":"[Phase 8 Integration Test] Customer"}' | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["customer"]["id"] ?? "";')

if [ -z "$PRODUCT_ID" ] || [ -z "$CUSTOMER_ID" ]; then
    echo "FAIL: could not seed product/customer via the admin API"
    exit 1
fi

TEST_LICENSE_KEY=$(curl -s -X POST "$ADMIN_URL/licenses" -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
    -d "{\"customer_id\":\"$CUSTOMER_ID\",\"product_id\":\"$PRODUCT_ID\",\"license_type\":\"perpetual\",\"max_devices\":3}" \
    | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["plaintext_key"] ?? "";')

TEST_ONE_DEVICE_LICENSE_KEY=$(curl -s -X POST "$ADMIN_URL/licenses" -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
    -d "{\"customer_id\":\"$CUSTOMER_ID\",\"product_id\":\"$PRODUCT_ID\",\"license_type\":\"perpetual\",\"max_devices\":1}" \
    | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["plaintext_key"] ?? "";')

if [ -z "$TEST_LICENSE_KEY" ] || [ -z "$TEST_ONE_DEVICE_LICENSE_KEY" ]; then
    echo "FAIL: could not generate test licenses via the admin API"
    exit 1
fi

echo "Seeded test licenses under customer '[Phase 8 Integration Test] Customer' ($CUSTOMER_ID)"

TEST_LICENSE_KEY=$TEST_LICENSE_KEY TEST_ONE_DEVICE_LICENSE_KEY=$TEST_ONE_DEVICE_LICENSE_KEY \
    LICENSE_SERVER_URL="${LICENSE_SERVER_URL:-http://127.0.0.1:8099/api}" \
    php tests/phase8_license_client_smoke_test.php
