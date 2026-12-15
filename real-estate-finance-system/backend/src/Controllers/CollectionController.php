<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\CollectionService;

final class CollectionController
{
    public function __construct(
        private readonly CollectionService $collections,
        private readonly AuthService $auth,
    ) {
    }

    /** @param array<string,mixed> $input */
    public function record(array $input, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'collections.manage');

        $result = $this->collections->record(
            (string) ($input['finance_document_id'] ?? ''),
            (string) ($input['collection_date'] ?? gmdate('Y-m-d')),
            (string) ($input['principal_collected'] ?? '0'),
            (string) ($input['profit_collected'] ?? '0'),
            (string) ($input['payment_method'] ?? 'cash'),
            $this->nullableString($input['bank_account_id'] ?? null),
            $this->nullableString($input['cheque_number'] ?? null),
            $this->nullableString($input['cheque_date'] ?? null),
            (string) $claims['sub'],
            $this->nullableString($input['narration'] ?? null),
        );

        return ['status' => 201, 'body' => $result];
    }

    public function listForFinance(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'collections.view');

        return ['status' => 200, 'body' => ['collections' => $this->collections->listByFinanceDocument($params['id'])]];
    }

    public function listRecent(array $query, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'collections.view');

        return ['status' => 200, 'body' => ['collections' => $this->collections->listRecent($query['from'] ?? null, $query['to'] ?? null)]];
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
