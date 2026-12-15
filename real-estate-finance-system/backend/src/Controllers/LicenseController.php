<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Middleware\AuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\AuthService;
use App\Services\BusinessException;
use App\Services\LicenseClientService;
use App\Services\LicenseFileImportService;
use App\Services\LicenseGuardService;

final class LicenseController
{
    public function __construct(
        private readonly LicenseClientService $license,
        private readonly LicenseGuardService $guard,
        private readonly AuthService $auth,
        private readonly LicenseFileImportService $fileImport,
    ) {
    }

    public function status(?string $authorizationHeader): array
    {
        AuthMiddleware::authenticate($this->auth, $authorizationHeader);

        return ['status' => 200, 'body' => ['license' => $this->currentStatus()]];
    }

    /** @param array<string,mixed> $input */
    public function activate(array $input, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'settings.manage');

        $state = $this->license->activate(
            (string) ($input['license_key'] ?? ''),
            isset($input['device_name']) ? (string) $input['device_name'] : null,
        );

        return ['status' => 200, 'body' => ['license' => $state]];
    }

    /** @param array<string,mixed> $input */
    public function importFile(array $input, ?string $authorizationHeader): array
    {
        $claims = AuthMiddleware::authenticate($this->auth, $authorizationHeader);
        PermissionMiddleware::require($this->auth, $claims, 'settings.manage');

        return ['status' => 200, 'body' => ['license' => $this->doImport($input)]];
    }

    /**
     * The pre-login counterpart of status()/importFile() above - deliberately
     * NOT behind AuthMiddleware, the same way AuthController::status()/setup()
     * (first-run owner creation) already aren't. This machine's license
     * activation is a property of the INSTALL, not of any particular user
     * account, and the whole point of this gate (mirroring the Chit Fund
     * Manager sibling app) is that it has to be satisfiable before any
     * account exists yet to log in with.
     */
    public function publicStatus(): array
    {
        return ['status' => 200, 'body' => ['license' => $this->currentStatus()]];
    }

    /** @param array<string,mixed> $input */
    public function publicImportFile(array $input): array
    {
        return ['status' => 200, 'body' => ['license' => $this->doImport($input)]];
    }

    /** @param array<string,mixed> $input */
    public function publicActivate(array $input): array
    {
        $state = $this->license->activate(
            (string) ($input['license_key'] ?? ''),
            isset($input['device_name']) ? (string) $input['device_name'] : null,
        );

        return ['status' => 200, 'body' => ['license' => $state]];
    }

    /** @return array<string,mixed> */
    private function currentStatus(): array
    {
        $license = $this->license->status();
        $license['guard'] = $this->guard->evaluate();

        return $license;
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    private function doImport(array $input): array
    {
        $contents = null;
        if (!empty($_FILES['file']['tmp_name']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
            $contents = file_get_contents($_FILES['file']['tmp_name']);
        } elseif (!empty($input['file_contents'])) {
            $contents = (string) $input['file_contents'];
        }

        if (!$contents) {
            throw new BusinessException('No license file provided.', 422);
        }

        return $this->fileImport->importLicenseFile($contents);
    }
}
