#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Comprehensive real-HTTP integration test: boots an actual `php -S`
 * server against a throwaway SQLite database and exercises every single
 * route registered in public/index.php (58 routes) - not just the
 * service layer, the real API boundary - checking both success paths
 * and the validation/permission/business-rule failures each one is
 * supposed to reject. Requested explicitly: "all api and all validation
 * all once."
 *
 * Deliberately out of scope: deep License Server activation (that needs
 * a second live server with its own admin setup, already proven
 * end-to-end by Phase 8/9's dedicated integration tests) - this script
 * only confirms /api/license/status doesn't crash when offline.
 */

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;

$runId = bin2hex(random_bytes(4));
$dbPath = sys_get_temp_dir() . "/rfms_full_api_test_{$runId}.sqlite";
$appKeyPath = sys_get_temp_dir() . "/rfms_full_api_test_{$runId}_app.key";
$deviceIdPath = sys_get_temp_dir() . "/rfms_full_api_test_{$runId}_device.id";
$backupsPath = sys_get_temp_dir() . "/rfms_full_api_test_{$runId}_backups";
$attachmentsPath = sys_get_temp_dir() . "/rfms_full_api_test_{$runId}_attachments";
$serverLogPath = sys_get_temp_dir() . "/rfms_full_api_test_{$runId}_server.log";

/**
 * Picks a fresh candidate port each call. Deliberately NOT
 * `(int) (bin2hex(random_bytes(1))[0] ?? '0')` - that only reads ONE hex
 * CHARACTER (not the full byte), and `(int)` casts any hex letter
 * (a-f) to 0, so the "random" offset was effectively always 0-9: the
 * port was nearly always 8700-8709, a tiny range that collided hard
 * with Windows' dynamic TCP excluded-port ranges (`netsh interface
 * ipv4 show excludedportrange protocol=tcp`) whenever one landed
 * nearby (e.g. Hyper-V/WSL reserving 8692-8791). random_int over the
 * full span gives real spread across 8700-8999.
 */
function pickCandidatePort(): int
{
    return random_int(8700, 8999);
}
$baseUrl = null;

$env = [
    'APP_MODE' => 'offline',
    'SQLITE_PATH' => $dbPath,
    'SQLITE_BUSY_TIMEOUT_MS' => '5000',
    'APP_KEY_PATH' => $appKeyPath,
    'DEVICE_ID_PATH' => $deviceIdPath,
    'BACKUPS_PATH' => $backupsPath,
    'ATTACHMENTS_PATH' => $attachmentsPath,
    'LICENSE_SERVER_URL' => 'http://127.0.0.1:1/api',
    'CORS_ALLOWED_ORIGIN' => 'http://localhost:5173',
];

$backendDir = dirname(__DIR__);

// --- run migrations against the throwaway DB before starting the server ---
$connection = ConnectionFactory::fromConfig([
    'mode' => 'offline',
    'sqlite' => ['path' => $dbPath, 'busy_timeout_ms' => 5000],
    'mysql' => [],
]);
(new MigrationRunner($connection, $backendDir . '/migrations'))->run();
unset($connection);
gc_collect_cycles();

// --- start the real server as a background process ---
// Stdout/stderr are redirected to a FILE, not a pipe - php -S logs a line
// per request, and an unread 'pipe' descriptor has a small OS buffer
// (~64KB on Windows) that fills up after a few dozen requests since
// nothing here was draining it, which makes the CHILD block on its own
// next log write and silently deadlock the whole single-threaded server -
// a real, reproduced hang, not a timing fluke. File redirects have no
// such limit.
//
// The whole start-and-probe sequence is retried on a fresh port if the
// chosen one never comes up - Windows periodically reserves dynamic
// TCP "excluded port ranges" (`netsh interface ipv4 show
// excludedportrange protocol=tcp`, commonly churned by Hyper-V/WSL) that
// make `php -S` fail to bind with no advance warning; a single quick
// stream_socket_server() pre-check isn't a reliable predictor of that,
// so self-healing by retrying is more robust than trying to out-guess
// the exclusion ranges.
$envWithParent = $env + getenv();
$serverProcess = null;
$pipes = [];
$ready = false;
$port = null;

for ($attempt = 1; $attempt <= 5 && !$ready; $attempt++) {
    $port = pickCandidatePort();
    $baseUrl = "http://127.0.0.1:{$port}/api";

    $descriptors = [0 => ['pipe', 'r'], 1 => ['file', $serverLogPath, 'w'], 2 => ['file', $serverLogPath, 'a']];
    $serverProcess = proc_open(
        ['php', '-S', "127.0.0.1:{$port}", '-t', 'public'],
        $descriptors,
        $pipes,
        $backendDir,
        $envWithParent
    );
    if (!is_resource($serverProcess)) {
        fwrite(STDERR, "FAIL: could not start the test server\n");
        exit(1);
    }
    if (isset($pipes[0]) && is_resource($pipes[0])) {
        fclose($pipes[0]);
    }

    for ($i = 0; $i < 30; $i++) {
        $ch = curl_init("{$baseUrl}/auth/status");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT_MS, 300);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 300);
        curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 200) {
            $ready = true;
            break;
        }
        usleep(100000);
    }

    if (!$ready) {
        $status = proc_get_status($serverProcess);
        if ($status['running'] ?? false) {
            if (PHP_OS_FAMILY === 'Windows' && isset($status['pid'])) {
                exec('taskkill /PID ' . (int) $status['pid'] . ' /F /T >NUL 2>NUL');
            } else {
                proc_terminate($serverProcess);
            }
        }
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($serverProcess);
        $serverProcess = null;
    }
}

function cleanup($serverProcess, $pipes, $dbPath, $appKeyPath, $deviceIdPath, $backupsPath, $attachmentsPath, $serverLogPath): void
{
    if (is_resource($serverProcess)) {
        $status = proc_get_status($serverProcess);
        if ($status['running'] ?? false) {
            // On Windows, proc_terminate doesn't reliably kill php -S's
            // listening socket; taskkill on the real PID does.
            if (PHP_OS_FAMILY === 'Windows' && isset($status['pid'])) {
                exec('taskkill /PID ' . (int) $status['pid'] . ' /F /T >NUL 2>NUL');
            } else {
                proc_terminate($serverProcess);
            }
        }
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        proc_close($serverProcess);
    }
    @unlink($dbPath);
    @unlink($dbPath . '-wal');
    @unlink($dbPath . '-shm');
    @unlink($appKeyPath);
    @unlink($deviceIdPath);
    @unlink($serverLogPath);
    if (is_dir($backupsPath)) {
        array_map('unlink', glob($backupsPath . '/*') ?: []);
        @rmdir($backupsPath);
    }
    if (is_dir($attachmentsPath)) {
        @rmdir($attachmentsPath);
    }
}

register_shutdown_function('cleanup', $serverProcess, $pipes, $dbPath, $appKeyPath, $deviceIdPath, $backupsPath, $attachmentsPath, $serverLogPath);

if (!$ready) {
    fwrite(STDERR, "FAIL: test server never became ready on any of 5 attempted ports\n");
    exit(1);
}

echo "Test server ready on {$baseUrl}\n\n";

/** @param array<string,mixed>|null $body @return array{status:int,body:mixed,raw:string,content_type:?string} */
function request(string $baseUrl, string $method, string $path, ?array $body = null, ?string $token = null): array
{
    $ch = curl_init($baseUrl . $path);
    $headers = [];
    if ($token !== null) {
        $headers[] = "Authorization: Bearer {$token}";
    }
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        fwrite(STDERR, "curl error on {$method} {$path}: " . curl_error($ch) . "\n");
    }
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $contentType = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);

    return ['status' => $status, 'body' => json_decode((string) $raw, true), 'raw' => (string) $raw, 'content_type' => $contentType];
}

/** @return array{status:int,body:mixed,raw:string,content_type:?string} */
function uploadFile(string $baseUrl, string $path, string $filePath, string $fileName, ?string $token = null): array
{
    $ch = curl_init($baseUrl . $path);
    $headers = [];
    if ($token !== null) {
        $headers[] = "Authorization: Bearer {$token}";
    }
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'POST');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_POSTFIELDS, ['file' => new CURLFile($filePath, 'application/octet-stream', $fileName)]);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return ['status' => $status, 'body' => json_decode((string) $raw, true), 'raw' => (string) $raw];
}

$get = static fn (string $path, ?string $token = null) => request($GLOBALS['baseUrl'], 'GET', $path, null, $token);
$post = static fn (string $path, array $body = [], ?string $token = null) => request($GLOBALS['baseUrl'], 'POST', $path, $body, $token);

// =====================================================================
// AUTH
// =====================================================================
$r = $get('/auth/status');
assertTrue($r['status'] === 200 && $r['body']['needs_first_time_setup'] === true, 'GET /auth/status - fresh install needs setup');

$r = $post('/auth/setup', ['username' => '', 'password' => 'Secret123!', 'full_name' => 'Owner']);
assertTrue($r['status'] === 422, 'POST /auth/setup - empty username rejected');

$r = $post('/auth/setup', ['username' => 'owner', 'password' => 'Secret123!', 'full_name' => 'Owner Admin']);
assertTrue($r['status'] === 201 && isset($r['body']['user']['id']), 'POST /auth/setup - creates the first admin');
$adminId = $r['body']['user']['id'];

$r = $post('/auth/setup', ['username' => 'owner2', 'password' => 'Secret123!', 'full_name' => 'Someone Else']);
assertTrue($r['status'] === 409, 'POST /auth/setup - rejected once setup is already complete');

$r = $post('/auth/login', ['username' => 'owner', 'password' => 'WrongPassword!']);
assertTrue($r['status'] === 401, 'POST /auth/login - wrong password rejected');
$wrongPasswordMessage = $r['body']['error'];

$r = $post('/auth/login', ['username' => 'nobody', 'password' => 'WrongPassword!']);
assertTrue($r['status'] === 401 && $r['body']['error'] === $wrongPasswordMessage, 'POST /auth/login - unknown username gives the identical message (never reveals which part was wrong)');

$r = $post('/auth/login', ['username' => 'owner', 'password' => 'Secret123!']);
assertTrue($r['status'] === 200 && isset($r['body']['token']), 'POST /auth/login - correct credentials succeed');
$adminToken = $r['body']['token'];

$r = $get('/auth/me');
assertTrue($r['status'] === 401, 'GET /auth/me - rejected with no token');

$r = $get('/auth/me', 'not-a-real-token');
assertTrue($r['status'] === 401, 'GET /auth/me - rejected with a garbage token');

$r = $get('/auth/me', $adminToken);
assertTrue($r['status'] === 200 && $r['body']['user']['username'] === 'owner', 'GET /auth/me - returns the authenticated admin');

$r = $post('/auth/change-password', ['current_password' => 'WrongOne!', 'new_password' => 'NewSecret123!'], $adminToken);
assertTrue($r['status'] === 401 || $r['status'] === 422, 'POST /auth/change-password - wrong current password rejected');

$r = $post('/auth/change-password', ['current_password' => 'Secret123!', 'new_password' => 'NewSecret123!'], $adminToken);
assertTrue($r['status'] === 200, 'POST /auth/change-password - correct current password succeeds');

$r = $post('/auth/login', ['username' => 'owner', 'password' => 'NewSecret123!']);
assertTrue($r['status'] === 200, 'POST /auth/login - new password actually works after change');
$adminToken = $r['body']['token'];

$r = $post('/auth/users', ['username' => 'staffer', 'password' => 'StaffPass123!', 'full_name' => 'Staff One', 'role_name' => 'staff']);
assertTrue($r['status'] === 401, 'POST /auth/users - rejected with no token (auth required before permission check)');

$r = $post('/auth/users', ['username' => 'staffer', 'password' => 'StaffPass123!', 'full_name' => 'Staff One', 'role_name' => 'staff'], $adminToken);
assertTrue($r['status'] === 201, 'POST /auth/users - admin creates a staff user');
$staffId = $r['body']['user']['id'];

$r = $post('/auth/users', ['username' => 'staffer', 'password' => 'StaffPass123!', 'full_name' => 'Duplicate', 'role_name' => 'staff'], $adminToken);
assertTrue($r['status'] === 409, 'POST /auth/users - duplicate username rejected');

$r = $post('/auth/login', ['username' => 'staffer', 'password' => 'StaffPass123!']);
assertTrue($r['status'] === 200, 'POST /auth/login - the new staff user can log in');
$staffToken = $r['body']['token'];

$r = $get('/auth/users', $staffToken);
assertTrue($r['status'] === 403, 'GET /auth/users - staff lacks users.manage, rejected (permission check)');

$r = $get('/auth/users', $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['users']) === 2, 'GET /auth/users - admin lists both users');

$r = $post("/auth/users/{$adminId}/deactivate", [], $adminToken);
assertTrue($r['status'] === 422, 'POST /auth/users/{id}/deactivate - admin blocked from deactivating self');

$r = $post("/auth/users/{$staffId}/deactivate", [], $adminToken);
assertTrue($r['status'] === 200, 'POST /auth/users/{id}/deactivate - admin deactivates staff');

$r = $post('/auth/login', ['username' => 'staffer', 'password' => 'StaffPass123!']);
assertTrue($r['status'] === 403, 'POST /auth/login - deactivated user can no longer log in');

$r = $post("/auth/users/{$staffId}/activate", [], $adminToken);
assertTrue($r['status'] === 200, 'POST /auth/users/{id}/activate - admin reactivates staff');

$r = $post("/auth/users/{$staffId}/reset-password", ['new_password' => 'ResetPass123!'], $adminToken);
assertTrue($r['status'] === 200, 'POST /auth/users/{id}/reset-password - admin resets staff password');

$r = $post('/auth/login', ['username' => 'staffer', 'password' => 'ResetPass123!']);
assertTrue($r['status'] === 200, 'POST /auth/login - staff can log in with the admin-reset password');
$staffToken = $r['body']['token'];

$r = $post('/auth/logout', [], $staffToken);
assertTrue($r['status'] === 200, 'POST /auth/logout - succeeds');

// =====================================================================
// LICENSE (deliberately shallow - see file docblock)
// =====================================================================
$r = $get('/license/status', $adminToken);
assertTrue($r['status'] === 200, 'GET /license/status - does not crash with no license server reachable');

// =====================================================================
// NETWORK SETTINGS (LAN access toggle - "Online Mode" reaching this
// SAME offline SQLite data from another device on the network)
// =====================================================================
$r = $get('/settings/network', $adminToken);
assertTrue($r['status'] === 200 && $r['body']['lan_access_enabled'] === false, 'GET /settings/network - disabled by default');
assertTrue(is_int($r['body']['port']), 'GET /settings/network - reports the port this request arrived on');

$r = $get('/settings/network', $staffToken);
assertTrue($r['status'] === 403, 'GET /settings/network - staff lacks settings.manage, rejected');

$r = $post('/settings/network', ['lan_access_enabled' => true], $staffToken);
assertTrue($r['status'] === 403, 'POST /settings/network - staff lacks settings.manage, rejected');

$r = $post('/settings/network', ['lan_access_enabled' => true], $adminToken);
assertTrue($r['status'] === 200 && $r['body']['lan_access_enabled'] === true, 'POST /settings/network - admin enables LAN access');

$r = $get('/settings/network', $adminToken);
assertTrue($r['body']['lan_access_enabled'] === true, 'GET /settings/network - the enabled setting persists');

$r = $post('/settings/network', ['lan_access_enabled' => false], $adminToken);
assertTrue($r['body']['lan_access_enabled'] === false, 'POST /settings/network - admin disables LAN access again');

// =====================================================================
// CUSTOMERS
// =====================================================================
$r = $post('/customers', ['name' => ''], $adminToken);
assertTrue($r['status'] === 422, 'POST /customers - empty name rejected');

$r = $post('/customers', ['name' => 'Ramasamy', 'mobile' => '9000000001', 'city' => 'Chennai'], $adminToken);
assertTrue($r['status'] === 201 && $r['body']['customer']['customer_code'] === 'CUST-00001', 'POST /customers - creates with sequential code');
$customerId = $r['body']['customer']['id'];

$r = $get('/customers?q=Ramasamy', $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['customers']) === 1, 'GET /customers?q= - search finds the customer');

$r = $get("/customers/{$customerId}", $adminToken);
assertTrue($r['status'] === 200, 'GET /customers/{id} - found');

$r = $get('/customers/00000000-0000-0000-0000-000000000000', $adminToken);
assertTrue($r['status'] === 404, 'GET /customers/{id} - unknown id rejected');

$r = $post("/customers/{$customerId}", ['name' => 'Ramasamy K', 'city' => 'Chennai'], $adminToken);
assertTrue($r['status'] === 200 && $r['body']['customer']['name'] === 'Ramasamy K', 'POST /customers/{id} - update applied');

$r = $post("/customers/{$customerId}/status", ['status' => 'not-a-real-status'], $adminToken);
assertTrue($r['status'] === 422, 'POST /customers/{id}/status - invalid status rejected');

$r = $post("/customers/{$customerId}/status", ['status' => 'inactive'], $adminToken);
assertTrue($r['status'] === 200, 'POST /customers/{id}/status - valid status applied');

$post("/customers/{$customerId}/status", ['status' => 'active'], $adminToken);

// =====================================================================
// BANKS
// =====================================================================
$r = $post('/banks', ['account_name' => 'Bank 1', 'opening_balance' => '100000'], $adminToken);
assertTrue($r['status'] === 201, 'POST /banks - creates a bank account');
$bankId = $r['body']['account']['id'];

$r = $get('/banks', $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['accounts']) === 1, 'GET /banks - lists accounts');

$r = $post("/banks/{$bankId}/deposit", ['amount' => '5000'], $adminToken);
assertTrue($r['status'] === 200 && $r['body']['account']['current_balance'] === '105000.00', 'POST /banks/{id}/deposit - balance increases');

$r = $post("/banks/{$bankId}/withdraw", ['amount' => '999999999'], $adminToken);
assertTrue($r['status'] === 422, 'POST /banks/{id}/withdraw - insufficient balance rejected');

$r = $post("/banks/{$bankId}/withdraw", ['amount' => '5000'], $adminToken);
assertTrue($r['status'] === 200 && $r['body']['account']['current_balance'] === '100000.00', 'POST /banks/{id}/withdraw - balance decreases');

$r = $get("/banks/{$bankId}/transactions", $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['transactions']) === 2, 'GET /banks/{id}/transactions - both transactions recorded');

// =====================================================================
// CASH
// =====================================================================
$r = $get('/cash', $adminToken);
assertTrue($r['status'] === 200 && $r['body']['balance'] === '0.00', 'GET /cash - starts at zero');

$r = $post('/cash/receipt', ['amount' => '10000'], $adminToken);
assertTrue($r['status'] === 200 && $r['body']['balance'] === '10000.00', 'POST /cash/receipt - increases balance');

$r = $post('/cash/payment', ['amount' => '999999999'], $adminToken);
assertTrue($r['status'] === 422, 'POST /cash/payment - insufficient cash rejected');

$r = $post('/cash/payment', ['amount' => '4000'], $adminToken);
assertTrue($r['status'] === 200 && $r['body']['balance'] === '6000.00', 'POST /cash/payment - decreases balance');

// =====================================================================
// FINANCE
// =====================================================================
$r = $post('/finance', ['customer_id' => '00000000-0000-0000-0000-000000000000', 'principal_amount' => '100000', 'profit_amount' => '10000', 'profit_type' => 'manual', 'start_date' => '2026-01-01', 'payment_method' => 'cash'], $adminToken);
assertTrue($r['status'] === 404, 'POST /finance - unknown customer rejected');

$r = $post('/finance', ['customer_id' => $customerId, 'principal_amount' => '500000', 'profit_amount' => '60000', 'profit_type' => 'not-a-real-type', 'start_date' => '2026-01-01', 'payment_method' => 'cash'], $adminToken);
assertTrue($r['status'] === 422, 'POST /finance - invalid profit_type rejected');

$r = $post('/finance', ['customer_id' => $customerId, 'principal_amount' => '500000', 'profit_amount' => '60000', 'profit_type' => 'manual', 'start_date' => '2026-01-01', 'payment_method' => 'bank', 'bank_account_id' => $bankId], $adminToken);
assertTrue($r['status'] === 201 && $r['body']['finance_document']['document_number'] === 'FIN-00001', 'POST /finance - creates with sequential document number');
$financeId = $r['body']['finance_document']['id'];

$r = $get('/finance?q=Ramasamy', $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['finance_documents']) === 1, 'GET /finance?q= - search finds the document');

$r = $get("/finance/{$financeId}", $adminToken);
assertTrue($r['status'] === 200, 'GET /finance/{id} - found');

$r = $get("/finance/{$financeId}/collections", $adminToken);
assertTrue($r['status'] === 200 && $r['body']['collections'] === [], 'GET /finance/{id}/collections - empty before any collection');

// =====================================================================
// COLLECTIONS
// =====================================================================
$r = $post('/collections', ['finance_document_id' => $financeId, 'principal_collected' => '999999999', 'profit_collected' => '0', 'payment_method' => 'cash', 'collected_by' => $adminId], $adminToken);
assertTrue($r['status'] === 422, 'POST /collections - over-collection against outstanding principal rejected');

$r = $post('/collections', ['finance_document_id' => $financeId, 'principal_collected' => '50000', 'profit_collected' => '6000', 'payment_method' => 'bank', 'bank_account_id' => $bankId, 'collected_by' => $adminId], $adminToken);
assertTrue($r['status'] === 201 && isset($r['body']['collection_id']), 'POST /collections - valid collection recorded');

$r = $get('/collections', $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['collections']) === 1, 'GET /collections - lists the recorded collection');

// =====================================================================
// LANDS
// =====================================================================
$r = $post('/lands', ['land_name' => '', 'total_cent' => '3', 'rate_per_cent' => '60000'], $adminToken);
assertTrue($r['status'] === 422, 'POST /lands - empty land name rejected');

$r = $post('/lands', ['land_name' => 'North Field', 'survey_number' => 'SY-100', 'total_cent' => '3', 'rate_per_cent' => '60000'], $adminToken);
assertTrue($r['status'] === 201 && $r['body']['land']['total_land_value'] === '180000.00', 'POST /lands - total value computed server-side (3 x 60000)');
$landId = $r['body']['land']['id'];

$r = $post('/lands', ['land_name' => 'South Field', 'survey_number' => 'SY-200', 'total_cent' => '2', 'rate_per_cent' => '50000'], $adminToken);
assertTrue($r['status'] === 201, 'POST /lands - second land created');
$land2Id = $r['body']['land']['id'];

$r = $get('/lands', $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['lands']) === 2, 'GET /lands - lists both lands');

$r = $get("/lands/{$landId}", $adminToken);
assertTrue($r['status'] === 200, 'GET /lands/{id} - found');

$r = $get('/lands/00000000-0000-0000-0000-000000000000', $adminToken);
assertTrue($r['status'] === 404, 'GET /lands/{id} - unknown id rejected');

$r = $post("/lands/{$landId}", ['land_name' => 'North Field (Updated)', 'total_cent' => '3', 'rate_per_cent' => '60000'], $adminToken);
assertTrue($r['status'] === 200, 'POST /lands/{id} - update applied');

$r = $post("/lands/{$landId}/status", ['status' => 'sold'], $adminToken);
assertTrue($r['status'] === 422, 'POST /lands/{id}/status - direct-to-sold rejected (must go through confirm-sale)');

$r = $post("/lands/{$landId}/status", ['status' => 'reserved'], $adminToken);
assertTrue($r['status'] === 200, 'POST /lands/{id}/status - valid direct status applied');
$post("/lands/{$landId}/status", ['status' => 'available'], $adminToken);

$r = $post("/lands/{$landId}/rate-offers", ['person_name' => 'P1', 'cent' => '3', 'rate_per_cent' => '65000'], $adminToken);
assertTrue($r['status'] === 201, 'POST /lands/{id}/rate-offers - offer recorded');

$r = $get("/lands/{$landId}/rate-offers", $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['offers']) === 1, 'GET /lands/{id}/rate-offers - lists the offer');

// =====================================================================
// SELLERS / BUYERS
// =====================================================================
$r = $post("/lands/{$landId}/sellers", ['seller_name' => 'S1', 'expected_amount' => '180000', 'purchase_rate' => '60000'], $adminToken);
assertTrue($r['status'] === 201, 'POST /lands/{id}/sellers - seller recorded');

$r = $get("/lands/{$landId}/sellers", $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['sellers']) === 1, 'GET /lands/{id}/sellers - lists the seller');

$r = $post("/lands/{$landId}/buyers", ['buyer_name' => 'B1', 'offer_amount' => '220000', 'advance' => '999999999'], $adminToken);
assertTrue($r['status'] === 422, 'POST /lands/{id}/buyers - advance exceeding offer rejected');

$r = $post("/lands/{$landId}/buyers", ['buyer_name' => 'B1', 'offer_amount' => '220000', 'advance' => '50000'], $adminToken);
assertTrue($r['status'] === 201 && $r['body']['buyer']['balance'] === '170000.00', 'POST /lands/{id}/buyers - buyer recorded with correct balance');
$buyerId = $r['body']['buyer']['id'];

$r = $get("/lands/{$landId}/buyers", $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['buyers']) === 1, 'GET /lands/{id}/buyers - lists the buyer');

// a buyer that belongs to a DIFFERENT land, for the cross-land rejection check below
$r = $post("/lands/{$land2Id}/buyers", ['buyer_name' => 'B2', 'offer_amount' => '120000', 'advance' => '0'], $adminToken);
$otherLandBuyerId = $r['body']['buyer']['id'];

// =====================================================================
// LAND SALES
// =====================================================================
$r = $post("/lands/{$landId}/sale", ['buyer_id' => $otherLandBuyerId, 'sale_amount' => '220000'], $adminToken);
assertTrue($r['status'] === 422, 'POST /lands/{id}/sale - a buyer belonging to a different land is rejected');

$r = $post("/lands/{$landId}/sale", ['buyer_id' => $buyerId, 'sale_amount' => '220000'], $adminToken);
assertTrue($r['status'] === 201 && $r['body']['land_sale']['profit_amount'] === '40000.00', 'POST /lands/{id}/sale - confirmed with correct profit (220000 - 180000)');
$landSaleId = $r['body']['land_sale']['id'];

$r = $post("/lands/{$landId}/sale", ['buyer_id' => $buyerId, 'sale_amount' => '220000'], $adminToken);
assertTrue($r['status'] === 409, 'POST /lands/{id}/sale - a second sale on an already-sold land is rejected');

$r = $get('/land-sales', $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['land_sales']) === 1, 'GET /land-sales - lists the confirmed sale');

$r = $get("/lands/{$landId}/sales", $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['land_sales']) === 1, 'GET /lands/{id}/sales - lists the sale for this land');

$r = $get("/land-sales/{$landSaleId}", $adminToken);
assertTrue($r['status'] === 200, 'GET /land-sales/{id} - found');

$r = $post("/land-sales/{$landSaleId}/payments", ['payment_type' => 'advance', 'amount' => '999999999', 'payment_method' => 'cash'], $adminToken);
assertTrue($r['status'] === 422, 'POST /land-sales/{id}/payments - over-payment past outstanding balance rejected');

$r = $post("/land-sales/{$landSaleId}/payments", ['payment_type' => 'advance', 'amount' => '50000', 'payment_method' => 'cash'], $adminToken);
assertTrue($r['status'] === 201, 'POST /land-sales/{id}/payments - valid payment recorded');

$r = $get("/land-sales/{$landSaleId}/payments", $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['payments']) === 1, 'GET /land-sales/{id}/payments - lists the payment');

// =====================================================================
// INCOME / EXPENSE
// =====================================================================
$r = $post('/income/categories', ['name' => 'Rent'], $adminToken);
assertTrue($r['status'] === 201, 'POST /income/categories - category created');
$incomeCategoryId = $r['body']['category']['id'];

$r = $post('/income/categories', ['name' => 'Rent'], $adminToken);
assertTrue($r['status'] === 409, 'POST /income/categories - duplicate name rejected');

$r = $get('/income/categories', $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['categories']) === 1, 'GET /income/categories - lists the category');

$r = $post('/income', ['category_id' => $incomeCategoryId, 'entry_date' => '2026-05-10', 'amount' => '25000', 'payment_method' => 'cash'], $adminToken);
assertTrue($r['status'] === 201, 'POST /income - entry recorded');

$r = $get('/income?from=2026-01-01&to=2026-12-31', $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['entries']) === 1, 'GET /income - date-range search finds the entry');

$r = $post('/expense/categories', ['name' => 'Office Supplies'], $adminToken);
assertTrue($r['status'] === 201, 'POST /expense/categories - category created');
$expenseCategoryId = $r['body']['category']['id'];

$r = $post('/expense', ['category_id' => $expenseCategoryId, 'entry_date' => '2026-05-15', 'amount' => '999999999', 'payment_method' => 'cash'], $adminToken);
assertTrue($r['status'] === 422, 'POST /expense - insufficient cash rejected');

$r = $post('/expense', ['category_id' => $expenseCategoryId, 'entry_date' => '2026-05-15', 'amount' => '1000', 'payment_method' => 'cash'], $adminToken);
assertTrue($r['status'] === 201, 'POST /expense - valid entry recorded');

$r = $get('/expense?from=2026-01-01&to=2026-12-31', $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['entries']) === 1, 'GET /expense - date-range search finds the entry');

// =====================================================================
// LEDGER
// =====================================================================
$r = $get('/ledger/not-a-real-type', $adminToken);
assertTrue($r['status'] === 422, 'GET /ledger/{type} - unknown ledger type rejected');

$r = $get("/ledger/customer?reference_id={$customerId}", $adminToken);
assertTrue($r['status'] === 200 && isset($r['body']['closing_balance']), 'GET /ledger/{type} - customer ledger returns a closing balance');

$r = $get('/ledger/income', $adminToken);
assertTrue($r['status'] === 200, 'GET /ledger/{type} - income ledger (no-picker full feed) works');

// =====================================================================
// BACKUP
// =====================================================================
$r = $get('/backup/history', $adminToken);
assertTrue($r['status'] === 200 && $r['body']['backups'] === [], 'GET /backup/history - empty before any backup');

$r = $post('/backup/full', [], $adminToken);
assertTrue($r['status'] === 200 && $r['body']['backup']['backup_type'] === 'full', 'POST /backup/full - full backup created');
$fullBackupId = $r['body']['backup']['id'];

$r = $post('/backup/export', ['date_from' => '2026-01-01', 'date_to' => '2026-12-31', 'modules' => []], $adminToken);
assertTrue($r['status'] === 422, 'POST /backup/export - no modules selected rejected');

$r = $post('/backup/export', ['date_from' => '2026-01-01', 'date_to' => '2026-12-31', 'modules' => ['customers']], $adminToken);
assertTrue($r['status'] === 200 && $r['body']['backup']['backup_type'] === 'date_range_export', 'POST /backup/export - date-range export created');
$exportBackupId = $r['body']['backup']['id'];

$r = $post('/backup/restore/validate', ['backup_id' => $exportBackupId], $adminToken);
assertTrue($r['status'] === 422, 'POST /backup/restore/validate - a date-range export cannot be restored');

$r = $post('/backup/restore/validate', ['backup_id' => $fullBackupId], $adminToken);
assertTrue($r['status'] === 200, 'POST /backup/restore/validate - a full backup validates successfully');

$r = $post('/backup/restore/execute', ['backup_id' => $fullBackupId, 'confirm' => 'nope'], $adminToken);
assertTrue($r['status'] === 422, 'POST /backup/restore/execute - wrong confirmation phrase rejected');

$r = $post('/backup/restore/execute', ['backup_id' => $fullBackupId, 'confirm' => 'RESTORE'], $adminToken);
assertTrue($r['status'] === 200 && isset($r['body']['safety_backup']), 'POST /backup/restore/execute - correct phrase restores and creates a safety backup');

$r = $get('/backup/automatic/status', $adminToken);
assertTrue($r['status'] === 200 && $r['body']['daily']['due_now'] === true, 'GET /backup/automatic/status - daily is due on a fresh install');

$r = $post('/backup/automatic/run-due', [], $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['ran']) === 3, 'POST /backup/automatic/run-due - runs all three frequencies');

$ch = curl_init("{$baseUrl}/backup/{$fullBackupId}/download");
curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer {$adminToken}"]);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
$downloadRaw = curl_exec($ch);
$downloadStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assertTrue($downloadStatus === 200 && strlen($downloadRaw) > 0, 'GET /backup/{id}/download - streams a real non-empty file');

$ch = curl_init("{$baseUrl}/backup/00000000-0000-0000-0000-000000000000/download");
curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer {$adminToken}"]);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
curl_exec($ch);
$missingDownloadStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assertTrue($missingDownloadStatus === 404, 'GET /backup/{id}/download - unknown id rejected with 404');

// Reuse the bytes already downloaded above (the original full backup) as
// the "USB copy" being uploaded - avoids guessing at filesystem paths.
$uploadCopy = sys_get_temp_dir() . "/rfms_full_api_test_{$runId}_upload.zip";
file_put_contents($uploadCopy, $downloadRaw);
$r = uploadFile($baseUrl, '/backup/restore/upload', $uploadCopy, 'uploaded.zip', $adminToken);
assertTrue($r['status'] === 200 && $r['body']['backup']['backup_type'] === 'uploaded_full', 'POST /backup/restore/upload - a real uploaded zip is registered as a restorable backup');
@unlink($uploadCopy);

// =====================================================================
// DATA TRANSFER (Excel import/export)
// =====================================================================
$r = $get('/data-transfer/modules', $adminToken);
assertTrue($r['status'] === 200 && isset($r['body']['export_modules']['customers']), 'GET /data-transfer/modules - lists export/import modules');

$ch = curl_init("{$baseUrl}/data-transfer/export/customers");
curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer {$adminToken}"]);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
$exportRaw = curl_exec($ch);
$exportStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assertTrue($exportStatus === 200 && strlen($exportRaw) > 0, 'GET /data-transfer/export/{module} - streams a real non-empty .xlsx');

$ch = curl_init("{$baseUrl}/data-transfer/import/customers/template");
curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer {$adminToken}"]);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
$templateRaw = curl_exec($ch);
$templateStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assertTrue($templateStatus === 200 && strlen($templateRaw) > 0, 'GET /data-transfer/import/{module}/template - streams a real template');
$templatePath = sys_get_temp_dir() . "/rfms_full_api_test_{$runId}_template.xlsx";
file_put_contents($templatePath, $templateRaw);

$r = uploadFile($baseUrl, '/data-transfer/import/customers/validate', $templatePath, 'template.xlsx', $adminToken);
assertTrue($r['status'] === 200 && $r['body']['summary']['total'] === 1, 'POST /data-transfer/import/{module}/validate - validates the uploaded template');
$importRows = $r['body']['rows'];
@unlink($templatePath);

$r = $post('/data-transfer/import/customers/confirm', ['rows' => $importRows], $adminToken);
assertTrue($r['status'] === 200 && $r['body']['created'] === 1, 'POST /data-transfer/import/{module}/confirm - imports the valid row');

$r = $post('/data-transfer/import/customers/error-report', ['rows' => $importRows], $adminToken);
assertTrue($r['status'] === 200, 'POST /data-transfer/import/{module}/error-report - does not crash even with no error rows');

$r = $get('/data-transfer/import/not_a_real_module/template', $adminToken);
assertTrue($r['status'] === 422, 'GET /data-transfer/import/{module}/template - unsupported module rejected');

// =====================================================================
// DASHBOARD
// =====================================================================
$r = $get('/dashboard/summary', $adminToken);
assertTrue($r['status'] === 200 && isset($r['body']['total_principal'], $r['body']['charts']), 'GET /dashboard/summary - returns real figures and charts');

// =====================================================================
// REPORTS
// =====================================================================
$r = $get('/reports/finance/principal', $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['rows']) === 1, 'GET /reports/finance/principal - returns the one finance document');

$r = $get('/reports/collections/daily', $adminToken);
assertTrue($r['status'] === 200, 'GET /reports/collections/daily - works');

$r = $get('/reports/accounts/profit_loss', $adminToken);
assertTrue($r['status'] === 200 && isset($r['body']['summary']['net']), 'GET /reports/accounts/profit_loss - returns a net figure');

$r = $get('/reports/land/land_profit', $adminToken);
assertTrue($r['status'] === 200 && count($r['body']['rows']) === 1, 'GET /reports/land/land_profit - returns the one confirmed sale');

$r = $get('/reports/finance/not-a-real-type', $adminToken);
assertTrue($r['status'] === 422, 'GET /reports/{category}/{type} - unknown type rejected');

$r = $get('/reports/not-a-real-category/principal', $adminToken);
assertTrue($r['status'] === 422, 'GET /reports/{category}/{type} - unknown category rejected');

$ch = curl_init("{$baseUrl}/reports/finance/principal/export");
curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer {$adminToken}"]);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 10);
$reportExportRaw = curl_exec($ch);
$reportExportStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
assertTrue($reportExportStatus === 200 && strlen($reportExportRaw) > 0, 'GET /reports/{category}/{type}/export - streams a real non-empty .xlsx');

// =====================================================================
// CROSS-CUTTING: permission checks for the module-level endpoints too
// =====================================================================
$r = $post('/backup/full', [], $staffToken);
assertTrue($r['status'] === 403, 'POST /backup/full - staff lacks backup.manage, rejected');

$r = $post('/customers', ['name' => 'Staff-created Customer'], $staffToken);
assertTrue($r['status'] === 201, 'POST /customers - staff DOES have customers.manage, succeeds');

$r = $get('/reports/finance/principal', $staffToken);
assertTrue($r['status'] === 200, 'GET /reports/{category}/{type} - staff has reports.view, succeeds');

echo "\nAll full API integration assertions passed.\n";
