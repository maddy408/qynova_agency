<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\BackupService;
use App\Services\BusinessException;

final class BackupController
{
    public function __construct(
        private readonly BackupService $backup,
        private readonly AuthService $auth,
    ) {
    }

    public function history(?string $authorizationHeader): array
    {
        $this->requireManage($authorizationHeader);

        return ['status' => 200, 'body' => ['backups' => $this->backup->listHistory(), 'export_modules' => $this->backup->exportModules()]];
    }

    public function createFull(?string $authorizationHeader): array
    {
        $claims = $this->requireManage($authorizationHeader);

        return ['status' => 200, 'body' => ['backup' => $this->backup->createFullBackup((string) $claims['sub'])]];
    }

    /** @param array<string,mixed> $input */
    public function createExport(array $input, ?string $authorizationHeader): array
    {
        $claims = $this->requireManage($authorizationHeader);

        $modules = is_array($input['modules'] ?? null) ? array_map('strval', $input['modules']) : [];
        $backup = $this->backup->createDateRangeExport(
            (string) ($input['date_from'] ?? ''),
            (string) ($input['date_to'] ?? ''),
            $modules,
            (string) $claims['sub'],
        );

        return ['status' => 200, 'body' => ['backup' => $backup]];
    }

    /** @param array<string,mixed> $input */
    public function restoreValidate(array $input, ?string $authorizationHeader): array
    {
        $this->requireManage($authorizationHeader);

        return ['status' => 200, 'body' => $this->backup->prepareRestore((string) ($input['backup_id'] ?? ''))];
    }

    /** @param array<string,mixed> $input */
    public function restoreExecute(array $input, ?string $authorizationHeader): array
    {
        $claims = $this->requireManage($authorizationHeader);

        $result = $this->backup->executeRestore(
            (string) ($input['backup_id'] ?? ''),
            (string) ($input['confirm'] ?? ''),
            (string) $claims['sub'],
        );

        return ['status' => 200, 'body' => $result];
    }

    public function uploadForRestore(?string $authorizationHeader): array
    {
        $claims = $this->requireManage($authorizationHeader);

        if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
            throw new BusinessException('No valid backup file was uploaded.', 422);
        }

        $backup = $this->backup->registerUploadedBackup(
            $_FILES['file']['tmp_name'],
            basename((string) $_FILES['file']['name']),
            (string) $claims['sub'],
        );

        return ['status' => 200, 'body' => ['backup' => $backup]];
    }

    public function automaticStatus(?string $authorizationHeader): array
    {
        $this->requireManage($authorizationHeader);

        return ['status' => 200, 'body' => $this->backup->automaticStatus()];
    }

    public function automaticRunDue(?string $authorizationHeader): array
    {
        $this->requireManage($authorizationHeader);

        return ['status' => 200, 'body' => ['ran' => $this->backup->runDueAutomaticBackups()]];
    }

    /** Streams the zip directly and exits - callers must not expect a JSON response back. */
    public function download(string $id, ?string $authorizationHeader): void
    {
        $this->requireManage($authorizationHeader);
        $path = $this->backup->resolveDownloadPath($id);

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . (string) filesize($path));
        readfile($path);
        exit;
    }

    /** @return array<string,mixed> the verified token claims */
    private function requireManage(?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'backup.manage');

        return $claims;
    }
}
