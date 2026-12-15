#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/support/test_helpers.php';

use App\Database\ConnectionFactory;
use App\Database\MigrationRunner;
use App\Repositories\UserRepository;
use App\Services\AuthException;
use App\Services\AuthService;
use App\Support\Token;

$dbPath = sys_get_temp_dir() . '/rfms_phase5_smoke_' . bin2hex(random_bytes(4)) . '.sqlite';

$connection = ConnectionFactory::fromConfig([
    'mode' => 'offline',
    'sqlite' => ['path' => $dbPath, 'busy_timeout_ms' => 5000],
    'mysql' => [],
]);
(new MigrationRunner($connection, __DIR__ . '/../migrations'))->run();

$secret = 'test-signing-secret-not-for-production';
$users = new UserRepository($connection);
$auth = new AuthService($users, $secret);

// --- first-time setup ---
assertTrue($auth->needsFirstTimeSetup(), 'Fresh database needs first-time setup');

$admin = $auth->createFirstAdmin('owner', 'Secret123!', 'Owner Admin');
assertTrue(!array_key_exists('password_hash', $admin), 'createFirstAdmin never returns the password hash');
assertTrue(!$auth->needsFirstTimeSetup(), 'After setup, needsFirstTimeSetup is false');

try {
    $auth->createFirstAdmin('someoneelse', 'Secret123!', 'Someone Else');
    assertTrue(false, 'A second createFirstAdmin call is refused once setup is complete');
} catch (AuthException $e) {
    assertTrue($e->statusCode === 409, 'A second createFirstAdmin call is refused once setup is complete');
}

// --- login ---
$result = $auth->login('owner', 'Secret123!');
assertTrue(is_string($result['token']) && $result['token'] !== '', 'Login issues a non-empty token');
assertTrue($result['user']['role_name'] === 'admin', 'Logged-in admin user carries role_name=admin');

$claims = $auth->verifyToken($result['token']);
assertTrue($claims !== null && $claims['sub'] === $admin['id'] && $claims['role'] === 'admin', 'Token verifies and carries the correct subject/role claims');

try {
    $auth->login('owner', 'WrongPassword!');
    assertTrue(false, 'Login with wrong password is rejected');
} catch (AuthException $e) {
    assertTrue($e->statusCode === 401, 'Login with wrong password is rejected');
}

try {
    $auth->login('no-such-user', 'Whatever123!');
    assertTrue(false, 'Login with unknown username is rejected');
} catch (AuthException $e) {
    assertTrue($e->statusCode === 401, 'Login with unknown username is rejected');
    assertTrue($e->getMessage() === 'Invalid username or password.', 'Unknown-username and wrong-password failures use the identical message (no user enumeration)');
}

// --- change own password ---
try {
    $auth->changeOwnPassword($admin['id'], 'NotTheCurrentOne!', 'NewSecret456!');
    assertTrue(false, 'changeOwnPassword rejects an incorrect current password');
} catch (AuthException $e) {
    assertTrue($e->statusCode === 401, 'changeOwnPassword rejects an incorrect current password');
}

$auth->changeOwnPassword($admin['id'], 'Secret123!', 'NewSecret456!');
$auth->login('owner', 'NewSecret456!'); // throws on failure
try {
    $auth->login('owner', 'Secret123!');
    assertTrue(false, 'Old password no longer works after changeOwnPassword');
} catch (AuthException) {
    assertTrue(true, 'Old password no longer works after changeOwnPassword');
}

// --- admin creates a staff user; role-based permissions differ ---
$staffRoleRow = $users->findRoleByName('staff');
$staff = $auth->createUser('clerk1', 'ClerkPass123!', 'Front Desk Clerk', $staffRoleRow['id']);

assertTrue($auth->roleHasPermission('admin', 'users.manage'), 'admin role has users.manage permission');
assertTrue(!$auth->roleHasPermission('staff', 'users.manage'), 'staff role does NOT have users.manage permission');
assertTrue($auth->roleHasPermission('staff', 'collections.manage'), 'staff role has collections.manage permission');

$staffLogin = $auth->login('clerk1', 'ClerkPass123!');
assertTrue($staffLogin['user']['role_name'] === 'staff', 'Staff user logs in with role_name=staff');

// --- duplicate username is rejected cleanly ---
try {
    $auth->createUser('clerk1', 'AnotherPass123!', 'Duplicate', $staffRoleRow['id']);
    assertTrue(false, 'Duplicate username is rejected');
} catch (AuthException $e) {
    assertTrue($e->statusCode === 409, 'Duplicate username is rejected');
}

// --- deactivation blocks login ---
$auth->setUserActive($staff['id'], false);
try {
    $auth->login('clerk1', 'ClerkPass123!');
    assertTrue(false, 'Deactivated user cannot log in');
} catch (AuthException $e) {
    assertTrue($e->statusCode === 403, 'Deactivated user cannot log in');
}

// --- user listing ---
$all = $auth->listUsers();
assertTrue(count($all) === 2, 'listUsers returns both created users');

// --- token tampering / expiry ---
$tampered = substr($result['token'], 0, -1) . (substr($result['token'], -1) === 'a' ? 'b' : 'a');
assertTrue($auth->verifyToken($tampered) === null, 'A tampered token fails verification');

$expired = Token::issue(['sub' => 'x'], -10, $secret);
assertTrue($auth->verifyToken($expired) === null, 'An expired token fails verification');

// --- validation ---
try {
    $auth->createUser('ab', 'Secret123!', 'Too Short Username', $staffRoleRow['id']);
    assertTrue(false, 'Username shorter than 3 chars is rejected');
} catch (AuthException $e) {
    assertTrue($e->statusCode === 422, 'Username shorter than 3 chars is rejected');
}

try {
    $auth->createUser('validname', 'short', 'Too Short Password', $staffRoleRow['id']);
    assertTrue(false, 'Password shorter than 8 chars is rejected');
} catch (AuthException $e) {
    assertTrue($e->statusCode === 422, 'Password shorter than 8 chars is rejected');
}

unset($connection);
gc_collect_cycles();
@unlink($dbPath);
@unlink($dbPath . '-wal');
@unlink($dbPath . '-shm');

echo "\nAll Phase 5 auth smoke tests passed.\n";
