<?php

declare(strict_types=1);

/**
 * Router for `php -S` in the PACKAGED install only (Part 10's start.bat) -
 * never used in local dev, where the Vite dev server and this API run as
 * two separate processes/origins (index.php is used directly there).
 *
 * IMPORTANT, and easy to get backwards: once a router script is given to
 * `php -S`, EVERY request goes through it first - the built-in server
 * does NOT serve real static files on its own unless this script
 * explicitly `return false;` for that request. Forgetting that check (as
 * an earlier version of this file did) means every JS/CSS asset silently
 * comes back as index.html's bytes instead of its real content - the
 * page loads, then fails obscurely trying to parse HTML as a JS module.
 *
 * Expected layout (see installer/build_installer.ps1):
 *   app/backend/public/production_router.php  (this file)
 *   app/backend/public/index.php               (the real API entrypoint)
 *   app/frontend-dist/...                       (the built SPA + assets)
 */
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if (str_starts_with($requestPath, '/api/')) {
    require __DIR__ . '/index.php';

    return true;
}

$frontendDist = __DIR__ . '/../../frontend-dist';

if ($requestPath !== '/' && is_file($frontendDist . $requestPath)) {
    return false;
}

readfile($frontendDist . '/index.html');

return true;
