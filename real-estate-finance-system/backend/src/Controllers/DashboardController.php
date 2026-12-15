<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Services\AuthService;
use App\Services\DashboardService;

final class DashboardController
{
    public function __construct(
        private readonly DashboardService $dashboard,
        private readonly AuthService $auth,
    ) {
    }

    public function summary(?string $authorizationHeader): array
    {
        AuthMiddleware::authenticate($this->auth, $authorizationHeader);

        return ['status' => 200, 'body' => $this->dashboard->summary()];
    }
}
