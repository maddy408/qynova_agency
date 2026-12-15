<?php

declare(strict_types=1);

namespace App\Database;

final class ConnectionFactory
{
    /**
     * @param array{
     *   mode: string,
     *   sqlite: array{path: string, busy_timeout_ms?: int},
     *   mysql: array{host: string, port: int, database: string, username: string, password: string, charset?: string}
     * } $config
     */
    public static function fromConfig(array $config): DatabaseConnection
    {
        $mode = $config['mode'] ?? 'offline';

        if ($mode === 'online') {
            $mysql = $config['mysql'];

            return new MySQLConnection(
                $mysql['host'],
                $mysql['port'],
                $mysql['database'],
                $mysql['username'],
                $mysql['password'],
                $mysql['charset'] ?? 'utf8mb4',
            );
        }

        $sqlite = $config['sqlite'];

        return new SQLiteConnection(
            $sqlite['path'],
            $sqlite['busy_timeout_ms'] ?? 5000,
        );
    }
}
