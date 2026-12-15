<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\DatabaseConnection;
use App\Repositories\LedgerRepository;
use App\Support\Money;
use PDO;

/**
 * The Consolidated Ledger reporting UI (Part 11.9) - a read-only view over
 * ledger_entries, which every money-moving service across Phase 11
 * (Finance, Collections, Bank, Cash, Land Sale, Income, Expense) already
 * posts to. Nothing here writes a ledger row; this just queries and
 * formats what already exists.
 *
 * transactionLedger() (Phase 7) is a second, deliberately separate view:
 * ledger_entries is a single-entry debit/credit feed per abstract
 * "account" (customer/principal/profit/bank/...), not a transaction-wise
 * row with Distributed/Collected/Profit/Pending columns all at once - the
 * two shapes don't fit in one method, so this builds its own view
 * directly from finance_documents + collections rather than trying to
 * force the existing ledger_entries table into a shape it wasn't
 * designed for.
 */
final class LedgerService
{
    private const VALID_TYPES = ['customer', 'principal', 'profit', 'collection', 'bank', 'cash', 'income', 'expense', 'land_sale'];
    private const MONEY_KEYS = ['debit_amount', 'credit_amount', 'running_balance'];

    // Ledger types where every reference_id only ever accumulates a single
    // entry (one collection, one land sale payment) - a per-reference
    // "ledger" would be pointless, so these always show the full
    // chronological feed regardless of whether a reference_id was given.
    private const SINGLE_ENTRY_TYPES = ['collection'];

    public function __construct(
        private readonly LedgerRepository $ledger,
        private readonly DatabaseConnection $connection,
    ) {
    }

    /** @return array{entries: list<array<string,mixed>>, total_debit: string, total_credit: string, closing_balance: string} */
    public function view(string $ledgerType, ?string $referenceId, ?string $dateFrom, ?string $dateTo): array
    {
        if (!in_array($ledgerType, self::VALID_TYPES, true)) {
            throw new BusinessException('Unknown ledger type. Must be one of: ' . implode(', ', self::VALID_TYPES), 422);
        }

        $useFullFeed = $referenceId === null || $referenceId === '' || in_array($ledgerType, self::SINGLE_ENTRY_TYPES, true);

        $rows = $useFullFeed
            ? $this->ledger->listByType($ledgerType, $dateFrom, $dateTo)
            : $this->ledger->listByTypeAndReference($ledgerType, $referenceId, $dateFrom, $dateTo);

        $totalDebit = 0;
        $totalCredit = 0;
        foreach ($rows as $row) {
            $totalDebit += (int) $row['debit_amount'];
            $totalCredit += (int) $row['credit_amount'];
        }
        $closingBalance = $rows === [] ? 0 : (int) end($rows)['running_balance'];

        return [
            'entries' => Money::formatRows($rows, self::MONEY_KEYS),
            'total_debit' => Money::toDecimalString($totalDebit),
            'total_credit' => Money::toDecimalString($totalCredit),
            'closing_balance' => Money::toDecimalString($closingBalance),
        ];
    }

    /**
     * Part 7's transaction-wise ledger: one row per real business event
     * (a loan distribution, or a collection against one), each showing
     * Distributed/Collection/Profit/Pending amounts and a running
     * customer Balance - not the single-entry debit/credit feed view()
     * returns.
     *
     * Deliberate calculation decisions, documented here rather than left
     * implicit:
     *  - pending_amount (per row) is the DOCUMENT's own outstanding
     *    balance immediately after this transaction - a Distribution row
     *    always shows the full principal+profit (nothing could have been
     *    collected before the document existed); a Collection row shows
     *    what's left on that specific document after it, computed from
     *    an UNFILTERED chronological read of every collection against
     *    that document (not limited to $dateFrom/$dateTo) so a
     *    date-filtered view still reports the real pending balance
     *    rather than pretending earlier collections never happened.
     *  - balance (per row) is the CUSTOMER's cumulative running balance
     *    across every document (not just one) - the same debit/credit
     *    convention already used for ledger_type=customer rows (a
     *    distribution increases what the customer owes by
     *    principal+profit, a collection decreases it by what was
     *    collected) - computed fresh here rather than cross-referenced
     *    from ledger_entries, since those share one reference_id (the
     *    customer) with no way to map a row back to which specific
     *    transaction produced it.
     *  - profit_amount on a Collection row is the profit PORTION of
     *    collection_amount (profit_collected), not an additional amount
     *    on top of it - collection_amount already includes it
     *    (principal_collected + profit_collected), matching how "Total
     *    Collection" and "Total Profit" already coexist as separate
     *    Dashboard cards over the same underlying cash.
     *
     * @return array{entries:list<array<string,mixed>>, summary:array<string,mixed>, daily_totals:list<array<string,mixed>>, customer_summary:?array<string,mixed>}
     */
    public function transactionLedger(?string $customerId, ?string $dateFrom, ?string $dateTo): array
    {
        $customerId = $customerId === '' ? null : $customerId;
        $pdo = $this->connection->pdo();

        $distParams = [];
        $distSql = 'SELECT f.id, f.document_number, f.customer_id, c.name AS customer_name, f.start_date AS txn_date,
                           f.principal_amount, f.profit_amount, f.payment_method, f.narration, f.remarks, f.created_at
                    FROM finance_documents f JOIN customers c ON c.id = f.customer_id
                    WHERE f.deleted_at IS NULL';
        if ($customerId !== null) {
            $distSql .= ' AND f.customer_id = :customer_id';
            $distParams['customer_id'] = $customerId;
        }
        $distSql .= $this->rangeFilterSql('f.start_date', $dateFrom, $dateTo, $distParams);
        $distSql .= ' ORDER BY f.start_date ASC, f.created_at ASC';
        $distStmt = $pdo->prepare($distSql);
        $distStmt->execute($distParams);
        $distributions = $distStmt->fetchAll();

        $collParams = [];
        $collSql = 'SELECT col.id, col.finance_document_id, f.document_number, col.customer_id, c.name AS customer_name,
                           col.collection_date AS txn_date, col.principal_collected, col.profit_collected,
                           col.payment_method, col.narration, col.created_at
                    FROM collections col
                    JOIN finance_documents f ON f.id = col.finance_document_id
                    JOIN customers c ON c.id = col.customer_id
                    WHERE col.deleted_at IS NULL';
        if ($customerId !== null) {
            $collSql .= ' AND col.customer_id = :customer_id';
            $collParams['customer_id'] = $customerId;
        }
        $collSql .= $this->rangeFilterSql('col.collection_date', $dateFrom, $dateTo, $collParams);
        $collSql .= ' ORDER BY col.collection_date ASC, col.created_at ASC';
        $collStmt = $pdo->prepare($collSql);
        $collStmt->execute($collParams);
        $collections = $collStmt->fetchAll();

        // Document totals, needed to turn "collected so far" into
        // "pending" - distributions already carry their own totals, but
        // a collection might reference a document outside the display
        // filter (e.g. a customer filter with no date filter still only
        // returns distributions/collections inside $dateFrom/$dateTo),
        // so backfill any missing ones directly.
        $docTotals = [];
        foreach ($distributions as $d) {
            $docTotals[$d['id']] = ['principal' => (int) $d['principal_amount'], 'profit' => (int) $d['profit_amount']];
        }
        $missingDocIds = array_values(array_diff(array_unique(array_column($collections, 'finance_document_id')), array_keys($docTotals)));
        if ($missingDocIds !== []) {
            $placeholders = implode(',', array_fill(0, count($missingDocIds), '?'));
            $stmt = $pdo->prepare("SELECT id, principal_amount, profit_amount FROM finance_documents WHERE id IN ({$placeholders})");
            $stmt->execute($missingDocIds);
            foreach ($stmt->fetchAll() as $row) {
                $docTotals[$row['id']] = ['principal' => (int) $row['principal_amount'], 'profit' => (int) $row['profit_amount']];
            }
        }

        // Unfiltered (by date) chronological collection history per
        // document, purely to compute the correct "collected so far"
        // cumulative total at each collection - see the method docblock.
        $historyParams = [];
        $historySql = 'SELECT id, finance_document_id, principal_collected, profit_collected
                       FROM collections WHERE deleted_at IS NULL';
        if ($customerId !== null) {
            $historySql .= ' AND customer_id = :customer_id';
            $historyParams['customer_id'] = $customerId;
        }
        $historySql .= ' ORDER BY finance_document_id ASC, collection_date ASC, created_at ASC';
        $historyStmt = $pdo->prepare($historySql);
        $historyStmt->execute($historyParams);

        $cumulativeByDoc = [];
        $cumulativeAfter = [];
        foreach ($historyStmt->fetchAll() as $row) {
            $docId = $row['finance_document_id'];
            $cumulativeByDoc[$docId]['principal'] = ($cumulativeByDoc[$docId]['principal'] ?? 0) + (int) $row['principal_collected'];
            $cumulativeByDoc[$docId]['profit'] = ($cumulativeByDoc[$docId]['profit'] ?? 0) + (int) $row['profit_collected'];
            $cumulativeAfter[$row['id']] = $cumulativeByDoc[$docId];
        }

        $rows = [];
        foreach ($distributions as $d) {
            $rows[] = [
                'sort_key' => [$d['txn_date'], '0', $d['created_at']],
                'date' => $d['txn_date'],
                'transaction_id' => $d['document_number'],
                'customer_id' => $d['customer_id'],
                'customer_name' => $d['customer_name'],
                'transaction_type' => 'Distribution',
                'distributed_amount' => (int) $d['principal_amount'],
                'collection_amount' => 0,
                'profit_amount' => (int) $d['profit_amount'],
                'pending_amount' => (int) $d['principal_amount'] + (int) $d['profit_amount'],
                'payment_method' => $d['payment_method'],
                'remarks' => $d['remarks'] !== null && $d['remarks'] !== '' ? $d['remarks'] : $d['narration'],
                'balance_delta' => (int) $d['principal_amount'] + (int) $d['profit_amount'],
            ];
        }
        foreach ($collections as $c) {
            $total = $docTotals[$c['finance_document_id']] ?? ['principal' => 0, 'profit' => 0];
            $cumulative = $cumulativeAfter[$c['id']] ?? ['principal' => 0, 'profit' => 0];
            $pending = max(0, ($total['principal'] - $cumulative['principal']) + ($total['profit'] - $cumulative['profit']));
            $collectedTotal = (int) $c['principal_collected'] + (int) $c['profit_collected'];
            $rows[] = [
                'sort_key' => [$c['txn_date'], '1', $c['created_at']],
                'date' => $c['txn_date'],
                'transaction_id' => $c['document_number'],
                'customer_id' => $c['customer_id'],
                'customer_name' => $c['customer_name'],
                'transaction_type' => 'Collection',
                'distributed_amount' => 0,
                'collection_amount' => $collectedTotal,
                'profit_amount' => (int) $c['profit_collected'],
                'pending_amount' => $pending,
                'payment_method' => $c['payment_method'],
                'remarks' => $c['narration'],
                'balance_delta' => -$collectedTotal,
            ];
        }

        usort($rows, static fn (array $a, array $b) => $a['sort_key'] <=> $b['sort_key']);

        $balanceByCustomer = [];
        $dailyTotals = [];
        foreach ($rows as &$row) {
            $cust = $row['customer_id'];
            $balanceByCustomer[$cust] = ($balanceByCustomer[$cust] ?? 0) + $row['balance_delta'];
            $row['balance'] = $balanceByCustomer[$cust];
            unset($row['balance_delta'], $row['sort_key']);

            $day = $row['date'];
            $dailyTotals[$day] ??= ['date' => $day, 'distributed' => 0, 'collection' => 0, 'profit' => 0];
            $dailyTotals[$day]['distributed'] += $row['distributed_amount'];
            $dailyTotals[$day]['collection'] += $row['collection_amount'];
            $dailyTotals[$day]['profit'] += $row['profit_amount'];
        }
        unset($row);

        ksort($dailyTotals);
        $dailyTotalsFormatted = array_values(array_map(static function (array $d): array {
            // "Pending" here is the NET new pending amount introduced
            // that day (Distributed - Collection) - a day-by-day
            // movement figure, not a point-in-time overdue snapshot
            // (which would need reconstructing every document's
            // collected-so-far as of every single day in range - not
            // worth the cost for what this table is for: showing which
            // days added more than they cleared).
            return [
                'date' => $d['date'],
                'distributed' => Money::toDecimalString($d['distributed']),
                'collection' => Money::toDecimalString($d['collection']),
                'profit' => Money::toDecimalString($d['profit']),
                'pending' => Money::toDecimalString($d['distributed'] - $d['collection']),
            ];
        }, $dailyTotals));

        $summary = $this->financeSummary($customerId, $dateFrom, $dateTo);
        $customerSummary = $customerId !== null ? $this->customerSummary($pdo, $customerId) : null;

        return [
            'entries' => array_map(static fn (array $r) => [
                ...$r,
                'distributed_amount' => Money::toDecimalString($r['distributed_amount']),
                'collection_amount' => Money::toDecimalString($r['collection_amount']),
                'profit_amount' => Money::toDecimalString($r['profit_amount']),
                'pending_amount' => Money::toDecimalString($r['pending_amount']),
                'balance' => Money::toDecimalString($r['balance']),
            ], $rows),
            'summary' => $summary,
            'daily_totals' => $dailyTotalsFormatted,
            'customer_summary' => $customerSummary,
        ];
    }

    /**
     * The 5-figure Distributed/Collected/Profit/Pending/Outstanding
     * snapshot, shared verbatim between the transaction ledger above and
     * Part 13's Reports (which would otherwise need a third copy of the
     * same due_date-based overdue/pending logic already written once for
     * the Dashboard and once here - reused, not re-derived, so all three
     * screens can never quietly disagree with each other).
     *
     * @return array{total_distributed:string,total_collected:string,total_profit:string,total_pending:string,total_outstanding:string}
     */
    public function financeSummary(?string $customerId, ?string $dateFrom, ?string $dateTo): array
    {
        $pdo = $this->connection->pdo();
        $distParams = [];
        $distSql = 'SELECT COALESCE(SUM(principal_amount), 0) FROM finance_documents WHERE deleted_at IS NULL';
        if ($customerId !== null) {
            $distSql .= ' AND customer_id = :customer_id';
            $distParams['customer_id'] = $customerId;
        }
        $distSql .= $this->rangeFilterSql('start_date', $dateFrom, $dateTo, $distParams);
        $totalDistributed = $this->scalarSum($pdo, $distSql, $distParams);

        $collParams = [];
        $collSql = 'SELECT COALESCE(SUM(principal_collected), 0), COALESCE(SUM(profit_collected), 0) FROM collections WHERE deleted_at IS NULL';
        if ($customerId !== null) {
            $collSql .= ' AND customer_id = :customer_id';
            $collParams['customer_id'] = $customerId;
        }
        $collSql .= $this->rangeFilterSql('collection_date', $dateFrom, $dateTo, $collParams);
        $stmt = $pdo->prepare($collSql);
        $stmt->execute($collParams);
        [$principalCollected, $profitCollected] = array_values($stmt->fetch(PDO::FETCH_NUM));
        $principalCollected = (int) $principalCollected;
        $profitCollected = (int) $profitCollected;

        // Outstanding/pending are current-snapshot figures (how much is
        // left RIGHT NOW), not period totals - a date range narrows which
        // transactions are listed, not what's still owed today, so these
        // two deliberately ignore $dateFrom/$dateTo and only respect the
        // customer filter.
        $today = gmdate('Y-m-d');
        $docSql = "SELECT f.principal_amount, f.profit_amount, f.due_date,
                          COALESCE((SELECT SUM(principal_collected) FROM collections WHERE finance_document_id = f.id AND deleted_at IS NULL), 0) AS principal_collected,
                          COALESCE((SELECT SUM(profit_collected) FROM collections WHERE finance_document_id = f.id AND deleted_at IS NULL), 0) AS profit_collected
                   FROM finance_documents f WHERE f.deleted_at IS NULL";
        $docParams = [];
        if ($customerId !== null) {
            $docSql .= ' AND f.customer_id = :customer_id';
            $docParams['customer_id'] = $customerId;
        }
        $stmt = $pdo->prepare($docSql);
        $stmt->execute($docParams);

        $totalOutstanding = 0;
        $totalPending = 0;
        foreach ($stmt->fetchAll() as $row) {
            $outstanding = ((int) $row['principal_amount'] - (int) $row['principal_collected']) + ((int) $row['profit_amount'] - (int) $row['profit_collected']);
            if ($outstanding > 0) {
                $totalOutstanding += $outstanding;
                if ($row['due_date'] !== null && $row['due_date'] !== '' && $row['due_date'] < $today) {
                    $totalPending += $outstanding;
                }
            }
        }

        return [
            'total_distributed' => Money::toDecimalString($totalDistributed),
            'total_collected' => Money::toDecimalString($principalCollected + $profitCollected),
            'total_profit' => Money::toDecimalString($profitCollected),
            'total_pending' => Money::toDecimalString($totalPending),
            'total_outstanding' => Money::toDecimalString($totalOutstanding),
        ];
    }

    /** @return array<string,mixed> */
    private function customerSummary(PDO $pdo, string $customerId): array
    {
        $customer = $pdo->prepare('SELECT id, customer_code, name FROM customers WHERE id = :id');
        $customer->execute(['id' => $customerId]);
        $customerRow = $customer->fetch();
        if ($customerRow === false) {
            throw new BusinessException('Customer not found.', 404);
        }

        $summary = $this->financeSummary($customerId, null, null);

        return [
            'customer_id' => $customerRow['id'],
            'customer_code' => $customerRow['customer_code'],
            'customer_name' => $customerRow['name'],
            'total_distributed' => $summary['total_distributed'],
            'total_collected' => $summary['total_collected'],
            'total_profit' => $summary['total_profit'],
            'pending_collection' => $summary['total_pending'],
            'outstanding' => $summary['total_outstanding'],
        ];
    }

    private function scalarSum(PDO $pdo, string $sql, array $params): int
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /** @param array<string,string> $params */
    private function rangeFilterSql(string $column, ?string $dateFrom, ?string $dateTo, array &$params): string
    {
        $sql = '';
        if ($dateFrom !== null && $dateFrom !== '') {
            $sql .= " AND {$column} >= :range_from";
            $params['range_from'] = $dateFrom;
        }
        if ($dateTo !== null && $dateTo !== '') {
            $sql .= " AND {$column} <= :range_to";
            $params['range_to'] = $dateTo;
        }

        return $sql;
    }
}
