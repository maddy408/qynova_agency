<?php

declare(strict_types=1);

namespace App\Database;

/**
 * Column type names used across migrations are deliberately chosen to be
 * valid DDL on BOTH drivers without branching (SQLite's type affinity rules
 * accept VARCHAR/BIGINT/TINYINT/DATETIME declarations fine; MySQL accepts
 * them literally). The only real dialect difference migrations need is the
 * trailing table-options clause, provided here.
 *
 * Column conventions used by every table in migrations/:
 *   id          VARCHAR(36)  app-generated UUID v4 primary key (see Support\Uuid)
 *   *_at        VARCHAR(30)  ISO-8601 UTC timestamp string, e.g. 2026-11-30T10:00:00Z
 *   *_date      VARCHAR(10)  business date, YYYY-MM-DD
 *   money       BIGINT       integer minor units (see Support\Money) - never REAL/FLOAT
 *   status/enum VARCHAR(30)  validated at the application layer, not the DB
 */
final class SchemaHelper
{
    public static function tableOptions(string $driver): string
    {
        return $driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    }
}
