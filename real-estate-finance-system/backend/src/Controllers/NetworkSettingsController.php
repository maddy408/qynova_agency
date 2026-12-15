<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\NetworkSettingsService;

final class NetworkSettingsController
{
    public function __construct(
        private readonly NetworkSettingsService $network,
        private readonly AuthService $auth,
    ) {
    }

    public function show(?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'settings.manage');

        return ['status' => 200, 'body' => $this->state()];
    }

    /** @param array<string,mixed> $input */
    public function update(array $input, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'settings.manage');

        $this->network->setLanAccessEnabled((bool) ($input['lan_access_enabled'] ?? false));

        return ['status' => 200, 'body' => $this->state()];
    }

    /** @return array{lan_access_enabled:bool,port:?int} */
    private function state(): array
    {
        return [
            'lan_access_enabled' => $this->network->isLanAccessEnabled(),
            // The port this very request arrived on - true for both the
            // packaged `php -S` install and a local dev server, with no
            // separate place to keep a port number in sync.
            'port' => isset($_SERVER['SERVER_PORT']) ? (int) $_SERVER['SERVER_PORT'] : null,
        ];
    }
}
