<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\FinanceService;

final class FinanceController
{
    public function __construct(
        private readonly FinanceService $finance,
        private readonly AuthService $auth,
    ) {
    }

    public function search(array $query, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'finance.view');

        return ['status' => 200, 'body' => ['finance_documents' => $this->finance->search($query['q'] ?? null)]];
    }

    public function show(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'finance.view');

        return ['status' => 200, 'body' => ['finance_document' => $this->finance->findByIdOrFail($params['id'])]];
    }

    /** @param array<string,mixed> $input */
    public function close(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'finance.manage');

        $doc = $this->finance->closeLoan($params['id'], $this->nullableString($input['remarks'] ?? null));

        return ['status' => 200, 'body' => ['finance_document' => $doc]];
    }

    public function delete(array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'finance.manage');

        $this->finance->delete($params['id']);

        return ['status' => 200, 'body' => ['deleted' => true]];
    }

    /** @param array<string,mixed> $input */
    public function create(array $input, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'finance.manage');

        $document = $this->finance->create(
            (string) ($input['customer_id'] ?? ''),
            $this->nullableString($input['patta_number'] ?? null),
            $this->nullableString($input['survey_number'] ?? null),
            (string) ($input['principal_amount'] ?? '0'),
            (string) ($input['profit_amount'] ?? '0'),
            (string) ($input['profit_type'] ?? 'manual'),
            (string) ($input['start_date'] ?? ''),
            $this->nullableString($input['due_date'] ?? null),
            (string) ($input['payment_method'] ?? 'cash'),
            $this->nullableString($input['bank_account_id'] ?? null),
            $this->nullableString($input['cheque_number'] ?? null),
            $this->nullableString($input['cheque_date'] ?? null),
            $this->nullableString($input['narration'] ?? null),
            $this->nullableString($input['remarks'] ?? null),
            (string) ($input['loan_type'] ?? 'document'),
            $this->nullableString($input['gold_item_description'] ?? null),
            $this->nullableString($input['gold_weight_grams'] ?? null),
            $this->nullableString($input['gold_purity'] ?? null),
            $this->nullableInt($input['tenure_days'] ?? null),
        );

        return ['status' => 201, 'body' => ['finance_document' => $document]];
    }

    /** @param array<string,mixed> $input @param array<string,string> $params */
    public function update(array $input, array $params, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'finance.manage');

        $document = $this->finance->update(
            $params['id'],
            $this->nullableString($input['due_date'] ?? null),
            $this->nullableInt($input['tenure_days'] ?? null),
            $this->nullableString($input['patta_number'] ?? null),
            $this->nullableString($input['survey_number'] ?? null),
            $this->nullableString($input['gold_item_description'] ?? null),
            $this->nullableString($input['gold_weight_grams'] ?? null),
            $this->nullableString($input['gold_purity'] ?? null),
            $this->nullableString($input['narration'] ?? null),
            $this->nullableString($input['remarks'] ?? null),
        );

        return ['status' => 200, 'body' => ['finance_document' => $document]];
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return (int) $value;
    }
}
