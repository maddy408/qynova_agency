<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\LedgerService;

final class LedgerController
{
    public function __construct(
        private readonly LedgerService $ledger,
        private readonly AuthService $auth,
    ) {
    }

    /** @param array<string,string> $query @param array<string,string> $params */
    public function view(array $query, array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'ledger.view');

        $report = $this->ledger->view(
            $params['type'],
            $query['reference_id'] ?? null,
            $query['from'] ?? null,
            $query['to'] ?? null,
        );

        return ['status' => 200, 'body' => $report];
    }

    /** @param array<string,string> $query */
    public function transactionLedger(array $query, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'ledger.view');

        $report = $this->ledger->transactionLedger(
            $query['customer_id'] ?? null,
            $query['from'] ?? null,
            $query['to'] ?? null,
        );

        return ['status' => 200, 'body' => $report];
    }
}
