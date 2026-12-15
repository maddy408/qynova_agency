<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use PDO;

/** Generic key/value store on system_settings (migration 0001) - used here for automatic-backup last-run bookkeeping. */
final class SystemSettingRepository
{
    public function __construct(private readonly DatabaseConnection $connection)
    {
    }

    public function get(string $key): ?string
    {
        $stmt = $this->connection->pdo()->prepare('SELECT setting_value FROM system_settings WHERE setting_key = :key');
        $stmt->execute(['key' => $key]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (string) $value;
    }

    /**
     * @param string[] $keys
     * @return array<string,?string>
     */
    public function getMany(array $keys): array
    {
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get($key);
        }

        return $result;
    }

    public function set(string $key, string $value): void
    {
        $pdo = $this->connection->pdo();
        // system_settings.updated_at is a MySQL DATETIME column (migration
        // 0001), unlike every other table's VARCHAR *_at timestamp - needs
        // MySQL's own literal format, not the app-wide ISO-8601 string.
        $now = gmdate('Y-m-d H:i:s');

        // Named placeholders can't repeat on MySQL's native (non-emulated)
        // prepares (see Phase 7/8 notes) - :value/:value2 and :now/:now2
        // are deliberately distinct even though they carry the same value.
        $sql = $this->connection->driver() === 'sqlite'
            ? 'INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES (:key, :value, :now)
               ON CONFLICT(setting_key) DO UPDATE SET setting_value = :value2, updated_at = :now2'
            : 'INSERT INTO system_settings (setting_key, setting_value, updated_at) VALUES (:key, :value, :now)
               ON DUPLICATE KEY UPDATE setting_value = :value2, updated_at = :now2';

        $pdo->prepare($sql)->execute([
            'key' => $key, 'value' => $value, 'now' => $now,
            'value2' => $value, 'now2' => $now,
        ]);
    }
}
