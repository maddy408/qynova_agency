<?php

declare(strict_types=1);

namespace LicenseServer\Repositories;

use LicenseServer\Database\MySQLConnection;
use PDO;

final class LicenseRepository
{
    private PDO $pdo;

    private const LIST_SELECT = "
        SELECT l.*, c.name AS customer_name, c.email AS customer_email, p.name AS product_name,
               (SELECT COUNT(*) FROM license_devices d WHERE d.license_id = l.id AND d.status = 'active') AS active_device_count
        FROM licenses l
        JOIN license_customers c ON c.id = l.customer_id
        JOIN license_products p ON p.id = l.product_id
    ";

    public function __construct(MySQLConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function insert(array $license): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO licenses (id, customer_id, product_id, license_key_hash, license_key_last4, license_type, max_devices, expiry_date, revalidation_grace_days, status, created_at, updated_at)
             VALUES (:id, :customer_id, :product_id, :license_key_hash, :license_key_last4, :license_type, :max_devices, :expiry_date, :revalidation_grace_days, :status, :created_at, :updated_at)'
        );
        $stmt->execute($license);
    }

    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare(self::LIST_SELECT . ' WHERE l.id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function findByKeyHash(string $hash): ?array
    {
        $stmt = $this->pdo->prepare(self::LIST_SELECT . ' WHERE l.license_key_hash = :hash');
        $stmt->execute(['hash' => $hash]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /**
     * Locks the bare licenses row (no joins) for the duration of the
     * caller's transaction - this is what makes concurrent activation
     * requests against the same license serialize instead of racing past
     * the device-count check together.
     */
    public function findByKeyHashForUpdate(string $hash): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM licenses WHERE license_key_hash = :hash FOR UPDATE');
        $stmt->execute(['hash' => $hash]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function countActiveDevices(string $licenseId): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM license_devices WHERE license_id = :id AND status = 'active'");
        $stmt->execute(['id' => $licenseId]);

        return (int) $stmt->fetchColumn();
    }

    public function findDeviceByDeviceId(string $licenseId, string $deviceId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM license_devices WHERE license_id = :license_id AND device_id = :device_id');
        $stmt->execute(['license_id' => $licenseId, 'device_id' => $deviceId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function insertDevice(array $device): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO license_devices (id, license_id, device_id, device_name, status, activated_at, last_seen_at, created_at, updated_at)
             VALUES (:id, :license_id, :device_id, :device_name, :status, :activated_at, :last_seen_at, :created_at, :updated_at)'
        );
        $stmt->execute($device);
    }

    public function reactivateDevice(string $deviceRowId, ?string $deviceName, string $timestamp): void
    {
        $this->pdo->prepare(
            'UPDATE license_devices SET status = :status, device_name = COALESCE(:device_name, device_name),
                activated_at = :activated_at, deactivated_at = NULL, last_seen_at = :last_seen_at, updated_at = :updated_at
             WHERE id = :id'
        )->execute([
            'status' => 'active',
            'device_name' => $deviceName,
            'activated_at' => $timestamp,
            'last_seen_at' => $timestamp,
            'updated_at' => $timestamp,
            'id' => $deviceRowId,
        ]);
    }

    public function touchDeviceLastSeen(string $deviceRowId, string $timestamp): void
    {
        $this->pdo->prepare('UPDATE license_devices SET last_seen_at = :t1, updated_at = :t2 WHERE id = :id')
            ->execute(['t1' => $timestamp, 't2' => $timestamp, 'id' => $deviceRowId]);
    }

    public function findDeviceById(string $deviceRowId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM license_devices WHERE id = :id');
        $stmt->execute(['id' => $deviceRowId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function search(?string $query): array
    {
        if ($query === null || $query === '') {
            return $this->pdo->query(self::LIST_SELECT . ' ORDER BY l.created_at DESC')->fetchAll();
        }

        $stmt = $this->pdo->prepare(
            self::LIST_SELECT . ' WHERE c.name LIKE :q OR l.license_key_last4 LIKE :q4 ORDER BY l.created_at DESC'
        );
        $stmt->execute(['q' => '%' . $query . '%', 'q4' => '%' . $query]);

        return $stmt->fetchAll();
    }

    public function updateStatus(string $id, string $status, string $updatedAt): void
    {
        $this->pdo->prepare('UPDATE licenses SET status = :status, updated_at = :updated_at WHERE id = :id')
            ->execute(['status' => $status, 'updated_at' => $updatedAt, 'id' => $id]);
    }

    public function updateDetails(string $id, int $maxDevices, ?string $expiryDate, ?int $revalidationGraceDays, string $updatedAt): void
    {
        $this->pdo->prepare(
            'UPDATE licenses SET max_devices = :max_devices, expiry_date = :expiry_date, revalidation_grace_days = :revalidation_grace_days, updated_at = :updated_at WHERE id = :id'
        )->execute([
            'max_devices' => $maxDevices,
            'expiry_date' => $expiryDate,
            'revalidation_grace_days' => $revalidationGraceDays,
            'updated_at' => $updatedAt,
            'id' => $id,
        ]);
    }

    /** @return list<array<string,mixed>> */
    public function listDevices(string $licenseId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM license_devices WHERE license_id = :id ORDER BY activated_at DESC');
        $stmt->execute(['id' => $licenseId]);

        return $stmt->fetchAll();
    }

    public function findDevice(string $licenseId, string $deviceRowId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM license_devices WHERE license_id = :license_id AND id = :id');
        $stmt->execute(['license_id' => $licenseId, 'id' => $deviceRowId]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    public function setDeviceStatus(string $deviceRowId, string $status, string $updatedAt): void
    {
        $deactivatedAt = $status === 'deactivated' ? $updatedAt : null;
        $this->pdo->prepare('UPDATE license_devices SET status = :status, deactivated_at = :deactivated_at, updated_at = :updated_at WHERE id = :id')
            ->execute(['status' => $status, 'deactivated_at' => $deactivatedAt, 'updated_at' => $updatedAt, 'id' => $deviceRowId]);
    }

    /** @return list<array<string,mixed>> */
    public function listActivationHistory(string $licenseId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT a.*, admin.username AS performed_by_username
             FROM license_activations a
             LEFT JOIN license_admins admin ON admin.id = a.performed_by
             WHERE a.license_id = :id ORDER BY a.created_at DESC"
        );
        $stmt->execute(['id' => $licenseId]);

        return $stmt->fetchAll();
    }

    public function logActivation(string $licenseId, string $action, ?string $deviceId, ?string $performedBy, ?string $notes): void
    {
        $this->pdo->prepare(
            'INSERT INTO license_activations (id, license_id, action, device_id, performed_by, notes, created_at)
             VALUES (:id, :license_id, :action, :device_id, :performed_by, :notes, :created_at)'
        )->execute([
            'id' => \LicenseServer\Support\Uuid::v4(),
            'license_id' => $licenseId,
            'action' => $action,
            'device_id' => $deviceId,
            'performed_by' => $performedBy,
            'notes' => $notes,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }
}
