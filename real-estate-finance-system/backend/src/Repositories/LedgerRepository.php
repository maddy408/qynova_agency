<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use App\Support\Uuid;
use PDO;

/**
 * ledger_entries is derived/append-only (see migration 0018) - callers
 * never update or delete a row, only insert new ones. Running balance
 * follows a simple asset-account convention used consistently for every
 * ledger_type here: debit increases the balance, credit decreases it.
 *   - customer: debit = amount financed (owed to the business), credit = collected
 *   - principal / profit: same, scoped to one finance_document
 *   - bank / cash: debit = money in, credit = money out
 * This is a single-entry ledger per account (not full double-entry
 * bookkeeping) - good enough for the per-account history views Part 11.9
 * asks for, not a GAAP ledger.
 *
 * Running balance requires strict insertion order per (ledger_type,
 * reference_id); created_at alone can tie within the same second (a
 * collection posts several rows in one request). SQLite's implicit rowid
 * already gives insertion order for free; MySQL needs the explicit
 * seq_id column from migration 0031.
 */
final class LedgerRepository
{
    private PDO $pdo;
    private string $orderColumn;

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
        $this->orderColumn = $connection->driver() === 'mysql' ? 'seq_id' : 'rowid';
    }

    public function nextRunningBalance(string $ledgerType, string $referenceId): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT running_balance FROM ledger_entries WHERE ledger_type = :type AND reference_id = :ref
             ORDER BY {$this->orderColumn} DESC LIMIT 1"
        );
        $stmt->execute(['type' => $ledgerType, 'ref' => $referenceId]);
        $value = $stmt->fetchColumn();

        return $value === false ? 0 : (int) $value;
    }

    /**
     * @param array{ledger_type:string,reference_type:string,reference_id:string,
     *   entry_date:string,description:?string,debit_amount:int,credit_amount:int,payment_method:?string,narration:?string} $entry
     */
    public function post(array $entry): void
    {
        $previous = $this->nextRunningBalance($entry['ledger_type'], $entry['reference_id']);
        $runningBalance = $previous + $entry['debit_amount'] - $entry['credit_amount'];

        $stmt = $this->pdo->prepare(
            'INSERT INTO ledger_entries (id, entry_date, ledger_type, reference_type, reference_id, description,
                debit_amount, credit_amount, running_balance, payment_method, narration, created_at)
             VALUES (:id, :entry_date, :ledger_type, :reference_type, :reference_id, :description,
                :debit_amount, :credit_amount, :running_balance, :payment_method, :narration, :created_at)'
        );
        $stmt->execute([
            'id' => Uuid::v4(),
            'entry_date' => $entry['entry_date'],
            'ledger_type' => $entry['ledger_type'],
            'reference_type' => $entry['reference_type'],
            'reference_id' => $entry['reference_id'],
            'description' => $entry['description'],
            'debit_amount' => $entry['debit_amount'],
            'credit_amount' => $entry['credit_amount'],
            'running_balance' => $runningBalance,
            'payment_method' => $entry['payment_method'],
            'narration' => $entry['narration'],
            'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }

    /**
     * One account's full ledger (e.g. one customer, one bank account, one
     * finance document's principal/profit) - running_balance here is a
     * true cumulative total for that account, so filtering by date still
     * shows the real balance as of each entry, not a range-relative one.
     *
     * @return list<array<string,mixed>>
     */
    public function listByTypeAndReference(string $ledgerType, string $referenceId, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $sql = "SELECT * FROM ledger_entries WHERE ledger_type = :type AND reference_id = :ref";
        $params = ['type' => $ledgerType, 'ref' => $referenceId];
        $sql .= $this->dateFilterSql($dateFrom, $dateTo, $params);
        $sql .= " ORDER BY {$this->orderColumn} ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Every entry of a ledger type across ALL references, chronologically -
     * the useful view for types where each reference only ever has one
     * entry (collection, land_sale) so a per-reference "ledger" would be
     * pointless. running_balance on each row still reflects only that
     * row's own reference_id, not a grand total across the whole feed.
     *
     * @return list<array<string,mixed>>
     */
    public function listByType(string $ledgerType, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        $sql = 'SELECT * FROM ledger_entries WHERE ledger_type = :type';
        $params = ['type' => $ledgerType];
        $sql .= $this->dateFilterSql($dateFrom, $dateTo, $params);
        $sql .= " ORDER BY entry_date ASC, {$this->orderColumn} ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    private function dateFilterSql(?string $dateFrom, ?string $dateTo, array &$params): string
    {
        $sql = '';
        if ($dateFrom !== null && $dateFrom !== '') {
            $sql .= ' AND entry_date >= :date_from';
            $params['date_from'] = $dateFrom;
        }
        if ($dateTo !== null && $dateTo !== '') {
            $sql .= ' AND entry_date <= :date_to';
            $params['date_to'] = $dateTo;
        }

        return $sql;
    }
}
