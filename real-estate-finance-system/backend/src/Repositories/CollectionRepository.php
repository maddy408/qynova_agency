<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use App\Support\Uuid;
use PDO;

final class CollectionRepository
{
    private PDO $pdo;

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function insert(array $collection): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO collections (id, finance_document_id, customer_id, collection_date, principal_collected, profit_collected,
                payment_method, bank_account_id, cheque_number, cheque_date, collected_by, narration, created_at, updated_at)
             VALUES (:id, :finance_document_id, :customer_id, :collection_date, :principal_collected, :profit_collected,
                :payment_method, :bank_account_id, :cheque_number, :cheque_date, :collected_by, :narration, :created_at, :updated_at)'
        );
        $stmt->execute($collection);
    }

    public function insertAllocation(string $collectionId, string $financeDocumentId, string $allocationType, int $amount): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO collection_allocations (id, collection_id, finance_document_id, allocation_type, amount, created_at)
             VALUES (:id, :collection_id, :finance_document_id, :allocation_type, :amount, :created_at)'
        );
        $stmt->execute([
            'id' => Uuid::v4(),
            'collection_id' => $collectionId,
            'finance_document_id' => $financeDocumentId,
            'allocation_type' => $allocationType,
            'amount' => $amount,
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }

    /** @return list<array<string,mixed>> */
    public function listByFinanceDocument(string $financeDocumentId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM collections WHERE finance_document_id = :id AND deleted_at IS NULL ORDER BY collection_date DESC, created_at DESC'
        );
        $stmt->execute(['id' => $financeDocumentId]);

        return $stmt->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function listRecent(?string $dateFrom, ?string $dateTo): array
    {
        $sql = "SELECT col.*, c.name AS customer_name, f.document_number
                FROM collections col
                JOIN customers c ON c.id = col.customer_id
                JOIN finance_documents f ON f.id = col.finance_document_id
                WHERE col.deleted_at IS NULL";
        $params = [];
        if ($dateFrom !== null) {
            $sql .= ' AND col.collection_date >= :from';
            $params['from'] = $dateFrom;
        }
        if ($dateTo !== null) {
            $sql .= ' AND col.collection_date <= :to';
            $params['to'] = $dateTo;
        }
        $sql .= ' ORDER BY col.collection_date DESC, col.created_at DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }
}
