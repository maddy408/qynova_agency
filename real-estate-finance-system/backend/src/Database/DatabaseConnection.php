<?php

declare(strict_types=1);

namespace App\Database;

use PDO;

/**
 * Common interface over SQLite (offline) and MySQL (online) connections.
 * Business code (repositories/services) must depend on this interface only
 * and never branch on driver, except for the small set of DDL/SQL-dialect
 * differences handled inside migrations.
 */
interface DatabaseConnection
{
    public function pdo(): PDO;

    /** 'sqlite' or 'mysql' */
    public function driver(): string;
}
