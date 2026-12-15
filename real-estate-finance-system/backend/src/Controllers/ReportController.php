<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\ReportService;

final class ReportController
{
    public function __construct(
        private readonly ReportService $reports,
        private readonly AuthService $auth,
    ) {
    }

    /** @param array<string,string> $query */
    public function run(string $category, string $type, array $query, ?string $authorizationHeader): array
    {
        $this->requireViewPermission($authorizationHeader);

        return ['status' => 200, 'body' => $this->reports->run(
            $category,
            $type,
            $query['from'] ?? null,
            $query['to'] ?? null,
            $query['customer_id'] ?? null,
            $query['payment_method'] ?? null,
        )];
    }

    /** Streams an .xlsx directly and exits - bypasses the JSON pipeline on success. */
    public function export(string $category, string $type, array $query, ?string $authorizationHeader): void
    {
        $this->requireViewPermission($authorizationHeader);

        $result = $this->reports->export(
            $category,
            $type,
            $query['from'] ?? null,
            $query['to'] ?? null,
            $query['customer_id'] ?? null,
            $query['payment_method'] ?? null,
        );

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $result['filename'] . '"');
        header('Content-Length: ' . (string) filesize($result['path']));
        readfile($result['path']);
        @unlink($result['path']);
        exit;
    }

    /** @return array<string,mixed> the verified token claims */
    private function requireViewPermission(?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'reports.view');

        return $claims;
    }
}
