<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\BusinessException;
use App\Services\ExcelExportService;
use App\Services\ExcelImportService;
use App\Support\DataTransferModules;

final class DataTransferController
{
    /** module => permission code required to export/import it */
    private const EXPORT_PERMISSIONS = [
        'customers' => 'customers.view', 'finance' => 'finance.view', 'collections' => 'collections.view',
        'principal' => 'ledger.view', 'profit' => 'ledger.view', 'bank' => 'bank.view', 'cash' => 'cash.view',
        'income' => 'income_expense.view', 'expenses' => 'income_expense.view', 'ledger' => 'ledger.view',
        'land' => 'land.view', 'buyers' => 'buyers_sellers.view', 'sellers' => 'buyers_sellers.view',
        'land_sales' => 'land.view', 'complete' => 'reports.view',
    ];

    private const IMPORT_PERMISSIONS = [
        'customers' => 'customers.manage', 'land' => 'land.manage',
        'income' => 'income_expense.manage', 'expenses' => 'income_expense.manage',
    ];

    public function __construct(
        private readonly ExcelExportService $export,
        private readonly ExcelImportService $import,
        private readonly AuthService $auth,
    ) {
    }

    public function modules(?string $authorizationHeader): array
    {
        AuthMiddleware::authenticate($this->auth, $authorizationHeader);

        return ['status' => 200, 'body' => ['export_modules' => DataTransferModules::MODULES, 'import_modules' => DataTransferModules::IMPORTABLE_MODULES]];
    }

    /** Streams an .xlsx directly and exits - bypasses the JSON pipeline on success. */
    public function exportModule(string $module, array $query, ?string $authorizationHeader): void
    {
        $this->requirePermission($authorizationHeader, self::EXPORT_PERMISSIONS[$module] ?? null, $module);
        $result = $this->export->exportModule($module, $query['from'] ?? null, $query['to'] ?? null);
        $this->streamFile($result['path'], $result['filename']);
    }

    /** Streams an .xlsx template directly and exits. */
    public function importTemplate(string $module, ?string $authorizationHeader): void
    {
        $this->requirePermission($authorizationHeader, self::IMPORT_PERMISSIONS[$module] ?? null, $module);
        $result = $this->import->generateTemplate($module);
        $this->streamFile($result['path'], $result['filename']);
    }

    public function importValidate(string $module, ?string $authorizationHeader): array
    {
        $this->requirePermission($authorizationHeader, self::IMPORT_PERMISSIONS[$module] ?? null, $module);

        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            throw new BusinessException('No valid Excel file was uploaded.', 422);
        }

        $result = $this->import->validate($module, $_FILES['file']['tmp_name']);

        return ['status' => 200, 'body' => $result];
    }

    /** @param array<string,mixed> $input */
    public function importConfirm(array $input, string $module, ?string $authorizationHeader): array
    {
        $claims = $this->requirePermission($authorizationHeader, self::IMPORT_PERMISSIONS[$module] ?? null, $module);

        $rows = is_array($input['rows'] ?? null) ? $input['rows'] : [];
        $result = $this->import->import($module, $rows, (string) $claims['sub']);

        return ['status' => 200, 'body' => $result];
    }

    /** @param array<string,mixed> $input */
    public function importErrorReport(array $input, string $module, ?string $authorizationHeader): void
    {
        $this->requirePermission($authorizationHeader, self::IMPORT_PERMISSIONS[$module] ?? null, $module);

        $rows = is_array($input['rows'] ?? null) ? $input['rows'] : [];
        $result = $this->import->errorReport($module, $rows);
        $this->streamFile($result['path'], $result['filename']);
    }

    /** @return array<string,mixed> the verified token claims */
    private function requirePermission(?string $authorizationHeader, ?string $permissionCode, string $module): array
    {
        if ($permissionCode === null) {
            throw new BusinessException("Unknown module: \"{$module}\".", 422);
        }

        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, $permissionCode);

        return $claims;
    }

    private function streamFile(string $path, string $filename): void
    {
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . (string) filesize($path));
        readfile($path);
        @unlink($path);
        exit;
    }
}
