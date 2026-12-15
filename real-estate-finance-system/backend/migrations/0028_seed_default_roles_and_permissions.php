<?php

declare(strict_types=1);

use App\Support\Uuid;

return [
    // Seeds the two baseline roles every install needs before first-time
    // setup (Part 6) can create the first Admin user. 'staff' permissions
    // are a starting default, not a hard business rule - adjust via
    // role_permissions once a real permissions-management screen exists.
    'description' => 'Seed default roles and permissions (admin, staff)',
    'up' => function (PDO $pdo, string $driver): void {
        $now = gmdate('Y-m-d\TH:i:s\Z');

        $permissionCodes = [
            'customers.view', 'customers.manage',
            'finance.view', 'finance.manage',
            'collections.view', 'collections.manage',
            'bank.view', 'bank.manage',
            'cash.view', 'cash.manage',
            'income_expense.view', 'income_expense.manage',
            'ledger.view',
            'land.view', 'land.manage',
            'buyers_sellers.view', 'buyers_sellers.manage',
            'reports.view',
            'backup.manage',
            'settings.manage',
            'users.manage',
        ];

        $insertPermission = $pdo->prepare(
            'INSERT INTO permissions (id, code, description, created_at) VALUES (:id, :code, :description, :created_at)'
        );
        $permissionIds = [];
        foreach ($permissionCodes as $code) {
            $id = Uuid::v4();
            $permissionIds[$code] = $id;
            $insertPermission->execute([
                'id' => $id,
                'code' => $code,
                'description' => null,
                'created_at' => $now,
            ]);
        }

        $insertRole = $pdo->prepare(
            'INSERT INTO roles (id, name, description, created_at, updated_at) VALUES (:id, :name, :description, :created_at, :updated_at)'
        );

        $adminRoleId = Uuid::v4();
        $insertRole->execute([
            'id' => $adminRoleId,
            'name' => 'admin',
            'description' => 'Full access to every module, including user and settings management',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $staffRoleId = Uuid::v4();
        $insertRole->execute([
            'id' => $staffRoleId,
            'name' => 'staff',
            'description' => 'Day-to-day data entry: customers, finance, collections, land - no user/settings management',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $insertRolePermission = $pdo->prepare(
            'INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES (:role_id, :permission_id, :created_at)'
        );

        // admin: every permission
        foreach ($permissionIds as $permissionId) {
            $insertRolePermission->execute([
                'role_id' => $adminRoleId,
                'permission_id' => $permissionId,
                'created_at' => $now,
            ]);
        }

        // staff: view/manage on operational modules, view-only on reports/ledger, nothing on users/settings/backup
        $staffCodes = [
            'customers.view', 'customers.manage',
            'finance.view', 'finance.manage',
            'collections.view', 'collections.manage',
            'bank.view', 'cash.view',
            'income_expense.view', 'income_expense.manage',
            'ledger.view',
            'land.view', 'land.manage',
            'buyers_sellers.view', 'buyers_sellers.manage',
            'reports.view',
        ];
        foreach ($staffCodes as $code) {
            $insertRolePermission->execute([
                'role_id' => $staffRoleId,
                'permission_id' => $permissionIds[$code],
                'created_at' => $now,
            ]);
        }
    },
];
