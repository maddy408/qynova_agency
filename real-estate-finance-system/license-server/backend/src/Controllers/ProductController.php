<?php

declare(strict_types=1);

namespace LicenseServer\Controllers;

use LicenseServer\Middleware\AdminAuthMiddleware;
use LicenseServer\Repositories\ProductRepository;
use LicenseServer\Services\AdminAuthService;

final class ProductController
{
    public function __construct(
        private readonly ProductRepository $products,
        private readonly AdminAuthService $auth,
    ) {
    }

    public function list(?string $authorizationHeader): array
    {
        AdminAuthMiddleware::authenticate($this->auth, $authorizationHeader);

        return ['status' => 200, 'body' => ['products' => $this->products->listAll()]];
    }
}
