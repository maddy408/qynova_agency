<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use App\Support\Uuid;
use PDO;

/**
 * No stored running balance for cash - current cash in hand is always
 * derived as SUM(receipt) - SUM(payment), consistent with "ledger must
 * derive from actual transaction records" rather than a denormalized
 * counter that could drift out of sync.
 */
final class CashTransactionRepository
{
    private PDO $pdo;

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function insert(array $transaction): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO cash_transactions (id, transaction_type, amount, reference_type, reference_id, narration, transaction_date, created_by, created_at)
             VALUES (:id, :transaction_type, :amount, :reference_type, :reference_id, :narration, :transaction_date, :created_by, :created_at)'
        );
        $stmt->execute($transaction + ['id' => Uuid::v4(), 'created_at' => gmdate('Y-m-d\TH:i:s\Z')]);
    }

    public function currentBalance(): int
    {
        $receipts = (int) $this->pdo->query("SELECT COALESCE(SUM(amount), 0) FROM cash_transactions WHERE transaction_type = 'receipt'")->fetchColumn();
        $payments = (int) $this->pdo->query("SELECT COALESCE(SUM(amount), 0) FROM cash_transactions WHERE transaction_type = 'payment'")->fetchColumn();

        return $receipts - $payments;
    }

    /** @return list<array<string,mixed>> */
    public function listRecent(int $limit = 100): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM cash_transactions ORDER BY created_at DESC LIMIT :limit');
        $stmt->bindValue('limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll();
    }

    public function deleteById(string $id): void
    {
        $this->pdo->prepare('DELETE FROM cash_transactions WHERE id = :id')->execute(['id' => $id]);
    }
}
