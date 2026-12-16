<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use PDO;

final class FinanceDocumentRepository
{
    private PDO $pdo;

    private const LIST_SELECT = "
        SELECT f.*, c.name AS customer_name, c.mobile AS customer_mobile, c.customer_code AS customer_code,
               COALESCE((SELECT SUM(principal_collected) FROM collections WHERE finance_document_id = f.id AND deleted_at IS NULL), 0) AS principal_collected,
               COALESCE((SELECT SUM(profit_collected) FROM collections WHERE finance_document_id = f.id AND deleted_at IS NULL), 0) AS profit_collected
        FROM finance_documents f
        JOIN customers c ON c.id = f.customer_id
    ";

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function insert(array $document): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO finance_documents (id, customer_id, document_number, patta_number, survey_number, principal_amount, profit_amount,
                profit_type, start_date, due_date, payment_method, bank_account_id, cheque_number, cheque_date, narration, remarks, status,
                loan_type, gold_item_description, gold_weight_hundredths, gold_purity, created_at, updated_at)
             VALUES (:id, :customer_id, :document_number, :patta_number, :survey_number, :principal_amount, :profit_amount,
                :profit_type, :start_date, :due_date, :payment_method, :bank_account_id, :cheque_number, :cheque_date, :narration, :remarks, :status,
                :loan_type, :gold_item_description, :gold_weight_hundredths, :gold_purity, :created_at, :updated_at)'
        );
        $stmt->execute($document);
    }

    /**
     * Deliberately limited to non-financial fields - principal/profit
     * amounts, customer, and start_date are never editable after
     * creation, since collections and ledger entries are already posted
     * against the original values. This exists specifically so a wrong
     * due_date (or other correctable detail) isn't permanent.
     */
    public function update(string $id, array $fields, string $updatedAt): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE finance_documents SET principal_amount = COALESCE(:principal_amount, principal_amount),
                profit_amount = COALESCE(:profit_amount, profit_amount),
                due_date = :due_date, patta_number = :patta_number, survey_number = :survey_number,
                gold_item_description = :gold_item_description, gold_weight_hundredths = :gold_weight_hundredths, gold_purity = :gold_purity,
                narration = :narration, remarks = :remarks, updated_at = :updated_at
             WHERE id = :id'
        );
        $stmt->execute([
            'principal_amount' => null,
            'profit_amount' => null,
        ] + $fields + ['id' => $id, 'updated_at' => $updatedAt]);
    }

    /**
     * Separate from update() deliberately - status is a system-derived
     * field (set automatically when a document becomes fully collected,
     * see CollectionService::record()), never a user-editable one, so it
     * doesn't belong in the same method as the user-editable fields
     * above.
     */
    public function updateStatus(string $id, string $status, string $updatedAt): void
    {
        $stmt = $this->pdo->prepare('UPDATE finance_documents SET status = :status, updated_at = :updated_at WHERE id = :id');
        $stmt->execute(['id' => $id, 'status' => $status, 'updated_at' => $updatedAt]);
    }

    /** @return array<string,mixed>|null */
    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare(self::LIST_SELECT . ' WHERE f.id = :id AND f.deleted_at IS NULL');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function search(?string $query): array
    {
        if ($query === null || $query === '') {
            return $this->pdo->query(self::LIST_SELECT . ' WHERE f.deleted_at IS NULL ORDER BY f.created_at DESC')->fetchAll();
        }

        $stmt = $this->pdo->prepare(
            self::LIST_SELECT . ' WHERE f.deleted_at IS NULL AND (c.name LIKE :q1 OR f.document_number LIKE :q2 OR c.customer_code LIKE :q3 OR c.mobile LIKE :q4) ORDER BY f.created_at DESC'
        );
        $like = '%' . $query . '%';
        $stmt->execute(['q1' => $like, 'q2' => $like, 'q3' => $like, 'q4' => $like]);

        return $stmt->fetchAll();
    }

    public function close(string $id, ?string $remarks, string $updatedAt): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE finance_documents SET status = 'closed', remarks = COALESCE(:remarks, remarks), updated_at = :updated_at WHERE id = :id"
        );
        $stmt->execute(['id' => $id, 'remarks' => $remarks, 'updated_at' => $updatedAt]);
    }

    public function softDelete(string $id, string $deletedAt): void
    {
        $this->pdo->prepare('UPDATE finance_documents SET deleted_at = :deleted_at, updated_at = :deleted_at WHERE id = :id')
            ->execute(['deleted_at' => $deletedAt, 'id' => $id]);
        $this->pdo->prepare('UPDATE collections SET deleted_at = :deleted_at WHERE finance_document_id = :id')
            ->execute(['deleted_at' => $deletedAt, 'id' => $id]);
        $this->pdo->prepare("DELETE FROM ledger_entries WHERE reference_id = :id AND reference_type IN ('finance_document', 'collection')")
            ->execute(['id' => $id]);
    }

    public function nextDocumentNumber(): string
    {
        $count = (int) $this->pdo->query('SELECT COUNT(*) FROM finance_documents')->fetchColumn();

        return 'FIN-' . str_pad((string) ($count + 1), 5, '0', STR_PAD_LEFT);
    }
}
