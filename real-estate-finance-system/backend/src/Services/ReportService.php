<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\DatabaseConnection;
use App\Support\LandValue;
use App\Support\Money;
use App\Support\Uuid;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PDO;

/**
 * Part 13: Reports. Four categories (Finance, Collection, Account, Land),
 * each with several report "types" sharing the real tables every other
 * module already writes to - never a separate reporting table. The
 * Consolidated Ledger report type is deliberately NOT duplicated here -
 * it already has its own full page (Part 11.9, `/ledger`) and this
 * module links to it instead of rebuilding it.
 *
 * "Support Excel, PDF and Print": Excel is a real .xlsx per report
 * (same approach as Part 15). PDF and Print are deliberately treated as
 * the SAME deliverable - a print-friendly view the browser's own
 * "Print to PDF" destination turns into a real PDF - rather than adding
 * a second PHP PDF-generation dependency for output Part 13 already
 * groups together with Print.
 */
final class ReportService
{
    private const FINANCE_TYPES = ['principal', 'profit', 'principal_outstanding', 'profit_outstanding', 'total_outstanding', 'customer_finance', 'document_wise', 'overdue', 'daily_summary'];
    private const COLLECTION_TYPES = ['daily', 'monthly', 'date_wise', 'customer_wise', 'staff_wise'];
    private const ACCOUNT_TYPES = ['bank', 'cash', 'income', 'expense', 'profit_loss'];
    private const LAND_TYPES = ['available', 'sold', 'buyer', 'seller', 'rate_comparison', 'purchase_vs_sale', 'land_profit'];

    // Report types where a "Grand Total" row is baked directly into the
    // table itself (Part 8's own explicit requirement for daily
    // breakdowns), rather than only shown in the separate summary panel
    // above the table.
    private const GRAND_TOTAL_TYPES = ['daily_summary'];

    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly LedgerService $ledger,
    ) {
    }

    /** @return array{category:string,type:string,headers:list<string>,rows:list<list<mixed>>,summary?:array<string,mixed>} */
    public function run(string $category, string $type, ?string $from, ?string $to, ?string $customerId = null, ?string $paymentMethod = null): array
    {
        $this->validate($category, $type);
        $customerId = $customerId === '' ? null : $customerId;
        $paymentMethod = $paymentMethod === '' ? null : $paymentMethod;

        [$headers, $rows, $summary] = match ($category) {
            'finance' => $this->financeReport($type, $from, $to, $customerId, $paymentMethod),
            'collections' => $this->collectionReport($type, $from, $to, $customerId, $paymentMethod),
            'accounts' => $this->accountReport($type, $from, $to),
            'land' => $this->landReport($type, $from, $to),
            default => throw new BusinessException("Unknown report category: {$category}", 422),
        };

        $result = ['category' => $category, 'type' => $type, 'headers' => $headers, 'rows' => $rows];
        if ($summary !== null) {
            $result['summary'] = $summary;
        }

        return $result;
    }

    /** @return array{path:string,filename:string} */
    public function export(string $category, string $type, ?string $from, ?string $to, ?string $customerId = null, ?string $paymentMethod = null): array
    {
        $result = $this->run($category, $type, $from, $to, $customerId, $paymentMethod);

        $spreadsheet = new Spreadsheet();
        $this->writeSheet($spreadsheet->getActiveSheet(), ucwords(str_replace('_', ' ', $type)), $result['headers'], $result['rows']);

        $path = sys_get_temp_dir() . '/realestate_report_' . Uuid::v4() . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        $filename = sprintf('RealEstate_%s_%s_Report_%s.xlsx', ucwords(str_replace('_', ' ', $category)), ucwords(str_replace('_', ' ', $type)), gmdate('Y-m-d'));
        $filename = str_replace(' ', '', $filename);

        return ['path' => $path, 'filename' => $filename];
    }

    private function validate(string $category, string $type): void
    {
        $validTypes = match ($category) {
            'finance' => self::FINANCE_TYPES,
            'collections' => self::COLLECTION_TYPES,
            'accounts' => self::ACCOUNT_TYPES,
            'land' => self::LAND_TYPES,
            default => null,
        };
        if ($validTypes === null) {
            throw new BusinessException("Unknown report category: {$category}", 422);
        }
        if (!in_array($type, $validTypes, true)) {
            throw new BusinessException("Unknown report type \"{$type}\" for category \"{$category}\". Must be one of: " . implode(', ', $validTypes), 422);
        }
    }

    // --- Finance Reports -------------------------------------------------

    /** @return array{0:list<string>,1:list<list<mixed>>,2:?array<string,mixed>} */
    private function financeReport(string $type, ?string $from, ?string $to, ?string $customerId, ?string $paymentMethod): array
    {
        if ($type === 'daily_summary') {
            return $this->financeDailySummary($from, $to, $customerId, $paymentMethod);
        }

        $pdo = $this->connection->pdo();
        $sql = "SELECT f.document_number, c.name AS customer_name, f.principal_amount, f.profit_amount,
                       COALESCE((SELECT SUM(principal_collected) FROM collections WHERE finance_document_id = f.id AND deleted_at IS NULL), 0) AS principal_collected,
                       COALESCE((SELECT SUM(profit_collected) FROM collections WHERE finance_document_id = f.id AND deleted_at IS NULL), 0) AS profit_collected,
                       f.start_date, f.due_date, f.loan_type, f.status
                FROM finance_documents f JOIN customers c ON c.id = f.customer_id
                WHERE f.deleted_at IS NULL";
        $sql .= $this->dateFilter('f.start_date', $from, $to, $params);
        $sql .= $this->equalsFilter('f.customer_id', $customerId, $params);
        $sql .= $this->equalsFilter('f.payment_method', $paymentMethod, $params);
        $sql .= ' ORDER BY f.start_date DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params ?? []);
        $today = gmdate('Y-m-d');
        $docs = array_map(function (array $r) use ($today) {
            $r['principal_outstanding'] = (int) $r['principal_amount'] - (int) $r['principal_collected'];
            $r['profit_outstanding'] = (int) $r['profit_amount'] - (int) $r['profit_collected'];
            $r['overdue_days'] = 0;
            if ($r['due_date'] !== null && $r['due_date'] !== '' && $r['due_date'] < $today && ($r['principal_outstanding'] > 0 || $r['profit_outstanding'] > 0)) {
                $r['overdue_days'] = (int) round((strtotime($today) - strtotime($r['due_date'])) / 86400);
            }

            return $r;
        }, $stmt->fetchAll());

        // Part 8's "Report Summary" - the same Distributed/Collected/
        // Profit/Pending/Outstanding snapshot shown on every finance
        // report type, respecting the same customer/date filters as the
        // report body (except total_pending/total_outstanding, which -
        // like the Dashboard and Ledger - are always a current snapshot
        // regardless of date range, since a date range narrows which
        // transactions are *listed*, not what's actually owed today).
        $summary = $this->ledger->financeSummary($customerId, $from, $to);

        return match ($type) {
            'principal' => [
                ['Document Number', 'Customer', 'Principal Amount', 'Principal Collected', 'Principal Outstanding', 'Start Date', 'Status'],
                array_map(fn ($r) => [$r['document_number'], $r['customer_name'], Money::toDecimalString((int) $r['principal_amount']), Money::toDecimalString((int) $r['principal_collected']), Money::toDecimalString($r['principal_outstanding']), $r['start_date'], $r['status']], $docs),
                $summary,
            ],
            'profit' => [
                ['Document Number', 'Customer', 'Profit Amount', 'Profit Collected', 'Profit Outstanding', 'Start Date', 'Status'],
                array_map(fn ($r) => [$r['document_number'], $r['customer_name'], Money::toDecimalString((int) $r['profit_amount']), Money::toDecimalString((int) $r['profit_collected']), Money::toDecimalString($r['profit_outstanding']), $r['start_date'], $r['status']], $docs),
                $summary,
            ],
            'principal_outstanding' => [
                ['Document Number', 'Customer', 'Principal Outstanding', 'Start Date'],
                array_map(fn ($r) => [$r['document_number'], $r['customer_name'], Money::toDecimalString($r['principal_outstanding']), $r['start_date']],
                    array_values(array_filter($docs, static fn ($r) => $r['principal_outstanding'] > 0))),
                $summary,
            ],
            'profit_outstanding' => [
                ['Document Number', 'Customer', 'Profit Outstanding', 'Start Date'],
                array_map(fn ($r) => [$r['document_number'], $r['customer_name'], Money::toDecimalString($r['profit_outstanding']), $r['start_date']],
                    array_values(array_filter($docs, static fn ($r) => $r['profit_outstanding'] > 0))),
                $summary,
            ],
            'total_outstanding' => [
                ['Document Number', 'Customer', 'Principal Outstanding', 'Profit Outstanding', 'Total Outstanding', 'Start Date'],
                array_map(fn ($r) => [$r['document_number'], $r['customer_name'], Money::toDecimalString($r['principal_outstanding']), Money::toDecimalString($r['profit_outstanding']), Money::toDecimalString($r['principal_outstanding'] + $r['profit_outstanding']), $r['start_date']],
                    array_values(array_filter($docs, static fn ($r) => ($r['principal_outstanding'] + $r['profit_outstanding']) > 0))),
                $summary,
            ],
            'document_wise' => [
                ['Document Number', 'Customer', 'Principal Amount', 'Profit Amount', 'Principal Collected', 'Profit Collected', 'Start Date', 'Status'],
                array_map(fn ($r) => [$r['document_number'], $r['customer_name'], Money::toDecimalString((int) $r['principal_amount']), Money::toDecimalString((int) $r['profit_amount']), Money::toDecimalString((int) $r['principal_collected']), Money::toDecimalString((int) $r['profit_collected']), $r['start_date'], $r['status']], $docs),
                $summary,
            ],
            'customer_finance' => (function () use ($docs, $summary) {
                [$headers, $rows] = $this->customerFinanceGrouping($docs);

                return [$headers, $rows, $summary];
            })(),
            'overdue' => [
                ['Document Number', 'Customer', 'Loan Type', 'Due Date', 'Days Overdue', 'Principal Outstanding', 'Profit Outstanding', 'Total Outstanding'],
                array_map(fn ($r) => [$r['document_number'], $r['customer_name'], ucfirst((string) $r['loan_type']), $r['due_date'], $r['overdue_days'], Money::toDecimalString($r['principal_outstanding']), Money::toDecimalString($r['profit_outstanding']), Money::toDecimalString($r['principal_outstanding'] + $r['profit_outstanding'])],
                    array_values(array_filter($docs, static fn ($r) => $r['overdue_days'] > 0))),
                $summary,
            ],
            default => throw new BusinessException("Unknown finance report type: {$type}", 422),
        };
    }

    /** @param list<array<string,mixed>> $docs @return array{0:list<string>,1:list<list<mixed>>} */
    private function customerFinanceGrouping(array $docs): array
    {
        $byCustomer = [];
        foreach ($docs as $r) {
            $name = $r['customer_name'];
            $byCustomer[$name] ??= ['documents' => 0, 'principal' => 0, 'profit' => 0, 'collected' => 0, 'outstanding' => 0];
            $byCustomer[$name]['documents']++;
            $byCustomer[$name]['principal'] += (int) $r['principal_amount'];
            $byCustomer[$name]['profit'] += (int) $r['profit_amount'];
            $byCustomer[$name]['collected'] += (int) $r['principal_collected'] + (int) $r['profit_collected'];
            $byCustomer[$name]['outstanding'] += $r['principal_outstanding'] + $r['profit_outstanding'];
        }

        $rows = [];
        foreach ($byCustomer as $name => $totals) {
            $rows[] = [$name, $totals['documents'], Money::toDecimalString($totals['principal']), Money::toDecimalString($totals['profit']), Money::toDecimalString($totals['collected']), Money::toDecimalString($totals['outstanding'])];
        }

        return [['Customer', 'Documents', 'Total Principal', 'Total Profit', 'Total Collected', 'Total Outstanding'], $rows];
    }

    /**
     * Part 8's "Daily Breakdown" - one row per day with a GRAND TOTAL row
     * baked into the table itself (not just the separate summary panel),
     * exactly as the spec's own example table shows. "Pending" here uses
     * the identical net-movement definition (Distributed - Collection)
     * as the Ledger's own daily totals (Part 7), for the same documented
     * reason: reconstructing every document's true collected-so-far as
     * of every single day in range isn't worth the cost for a table
     * whose job is showing which days added more than they cleared.
     *
     * @return array{0:list<string>,1:list<list<mixed>>,2:array<string,mixed>}
     */
    private function financeDailySummary(?string $from, ?string $to, ?string $customerId, ?string $paymentMethod): array
    {
        $pdo = $this->connection->pdo();

        $distParams = [];
        $distSql = 'SELECT start_date AS d, SUM(principal_amount) AS total FROM finance_documents WHERE deleted_at IS NULL';
        $distSql .= $this->dateFilter('start_date', $from, $to, $distParams);
        $distSql .= $this->equalsFilter('customer_id', $customerId, $distParams);
        $distSql .= $this->equalsFilter('payment_method', $paymentMethod, $distParams);
        $distSql .= ' GROUP BY start_date';
        $stmt = $pdo->prepare($distSql);
        $stmt->execute($distParams);
        $distributedByDate = [];
        foreach ($stmt->fetchAll() as $row) {
            $distributedByDate[$row['d']] = (int) $row['total'];
        }

        $collParams = [];
        $collSql = 'SELECT collection_date AS d, SUM(principal_collected) AS p, SUM(profit_collected) AS pr FROM collections WHERE deleted_at IS NULL';
        $collSql .= $this->dateFilter('collection_date', $from, $to, $collParams);
        $collSql .= $this->equalsFilter('customer_id', $customerId, $collParams);
        $collSql .= $this->equalsFilter('payment_method', $paymentMethod, $collParams);
        $collSql .= ' GROUP BY collection_date';
        $stmt = $pdo->prepare($collSql);
        $stmt->execute($collParams);
        $collectedByDate = [];
        $profitByDate = [];
        foreach ($stmt->fetchAll() as $row) {
            $collectedByDate[$row['d']] = (int) $row['p'] + (int) $row['pr'];
            $profitByDate[$row['d']] = (int) $row['pr'];
        }

        $dates = array_unique(array_merge(array_keys($distributedByDate), array_keys($collectedByDate)));
        sort($dates);

        $grandDistributed = 0;
        $grandCollection = 0;
        $grandProfit = 0;
        $rows = [];
        foreach ($dates as $date) {
            $distributed = $distributedByDate[$date] ?? 0;
            $collected = $collectedByDate[$date] ?? 0;
            $profit = $profitByDate[$date] ?? 0;
            $grandDistributed += $distributed;
            $grandCollection += $collected;
            $grandProfit += $profit;
            $rows[] = [$date, Money::toDecimalString($distributed), Money::toDecimalString($collected), Money::toDecimalString($profit), Money::toDecimalString($distributed - $collected)];
        }
        $rows[] = ['GRAND TOTAL', Money::toDecimalString($grandDistributed), Money::toDecimalString($grandCollection), Money::toDecimalString($grandProfit), Money::toDecimalString($grandDistributed - $grandCollection)];

        $summary = $this->ledger->financeSummary($customerId, $from, $to);

        return [['Date', 'Distributed', 'Collection', 'Profit', 'Pending'], $rows, $summary];
    }

    // --- Collection Reports ------------------------------------------------

    /** @return array{0:list<string>,1:list<list<mixed>>,2:?array<string,mixed>} */
    private function collectionReport(string $type, ?string $from, ?string $to, ?string $customerId, ?string $paymentMethod): array
    {
        $pdo = $this->connection->pdo();
        $sql = "SELECT col.collection_date, col.principal_collected, col.profit_collected, col.payment_method,
                       c.name AS customer_name, f.document_number, u.full_name AS staff_name
                FROM collections col
                JOIN customers c ON c.id = col.customer_id
                JOIN finance_documents f ON f.id = col.finance_document_id
                LEFT JOIN users u ON u.id = col.collected_by
                WHERE col.deleted_at IS NULL";
        $sql .= $this->dateFilter('col.collection_date', $from, $to, $params);
        $sql .= $this->equalsFilter('col.customer_id', $customerId, $params);
        $sql .= $this->equalsFilter('col.payment_method', $paymentMethod, $params);
        $sql .= ' ORDER BY col.collection_date DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params ?? []);
        $rows = $stmt->fetchAll();

        return match ($type) {
            'date_wise' => [
                ['Date', 'Customer', 'Document', 'Principal Collected', 'Profit Collected', 'Payment Method'],
                array_map(fn ($r) => [$r['collection_date'], $r['customer_name'], $r['document_number'], Money::toDecimalString((int) $r['principal_collected']), Money::toDecimalString((int) $r['profit_collected']), $r['payment_method']], $rows),
                null,
            ],
            'daily' => $this->groupCollections($rows, static fn ($r) => $r['collection_date'], 'Date'),
            'monthly' => $this->groupCollections($rows, static fn ($r) => substr((string) $r['collection_date'], 0, 7), 'Month'),
            'customer_wise' => $this->groupCollections($rows, static fn ($r) => $r['customer_name'], 'Customer'),
            'staff_wise' => $this->groupCollections($rows, static fn ($r) => $r['staff_name'] ?? 'Unknown', 'Staff'),
            default => throw new BusinessException("Unknown collection report type: {$type}", 422),
        };
    }

    /** @param list<array<string,mixed>> $rows @return array{0:list<string>,1:list<list<mixed>>,2:null} */
    private function groupCollections(array $rows, callable $keyFn, string $keyLabel): array
    {
        $grouped = [];
        foreach ($rows as $r) {
            $key = $keyFn($r);
            $grouped[$key] ??= ['count' => 0, 'principal' => 0, 'profit' => 0];
            $grouped[$key]['count']++;
            $grouped[$key]['principal'] += (int) $r['principal_collected'];
            $grouped[$key]['profit'] += (int) $r['profit_collected'];
        }

        $out = [];
        foreach ($grouped as $key => $totals) {
            $out[] = [$key, $totals['count'], Money::toDecimalString($totals['principal']), Money::toDecimalString($totals['profit']), Money::toDecimalString($totals['principal'] + $totals['profit'])];
        }

        return [[$keyLabel, 'Collections', 'Principal Collected', 'Profit Collected', 'Total Collected'], $out, null];
    }

    // --- Account Reports ---------------------------------------------------

    /** @return array{0:list<string>,1:list<list<mixed>>,2:?array<string,mixed>} */
    private function accountReport(string $type, ?string $from, ?string $to): array
    {
        $pdo = $this->connection->pdo();

        if ($type === 'bank') {
            $sql = "SELECT t.transaction_date, b.account_name, t.transaction_type, t.amount, t.narration
                    FROM account_transactions t JOIN bank_accounts b ON b.id = t.bank_account_id WHERE 1=1";
            $sql .= $this->dateFilter('t.transaction_date', $from, $to, $params);
            $sql .= ' ORDER BY t.transaction_date DESC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params ?? []);
            $rows = array_map(fn ($r) => [$r['transaction_date'], $r['account_name'], $r['transaction_type'], Money::toDecimalString((int) $r['amount']), $r['narration']], $stmt->fetchAll());

            return [['Date', 'Bank Account', 'Type', 'Amount', 'Narration'], $rows, null];
        }

        if ($type === 'cash') {
            $sql = 'SELECT transaction_date, transaction_type, amount, narration FROM cash_transactions WHERE 1=1';
            $sql .= $this->dateFilter('transaction_date', $from, $to, $params);
            $sql .= ' ORDER BY transaction_date DESC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params ?? []);
            $rows = array_map(fn ($r) => [$r['transaction_date'], $r['transaction_type'], Money::toDecimalString((int) $r['amount']), $r['narration']], $stmt->fetchAll());

            return [['Date', 'Type', 'Amount', 'Narration'], $rows, null];
        }

        if ($type === 'income' || $type === 'expense') {
            $table = $type === 'income' ? 'income_entries' : 'expense_entries';
            $categoryTable = $type === 'income' ? 'income_categories' : 'expense_categories';
            $sql = "SELECT e.entry_date, cat.name AS category_name, e.amount, e.payment_method, e.narration
                    FROM {$table} e JOIN {$categoryTable} cat ON cat.id = e.category_id WHERE e.deleted_at IS NULL";
            $sql .= $this->dateFilter('e.entry_date', $from, $to, $params);
            $sql .= ' ORDER BY e.entry_date DESC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params ?? []);
            $rows = array_map(fn ($r) => [$r['entry_date'], $r['category_name'], Money::toDecimalString((int) $r['amount']), $r['payment_method'], $r['narration']], $stmt->fetchAll());

            return [['Date', 'Category', 'Amount', 'Payment Method', 'Narration'], $rows, null];
        }

        if ($type === 'profit_loss') {
            $incomeSql = 'SELECT COALESCE(SUM(amount), 0) FROM income_entries WHERE deleted_at IS NULL' . $this->dateFilter('entry_date', $from, $to, $incomeParams);
            $expenseSql = 'SELECT COALESCE(SUM(amount), 0) FROM expense_entries WHERE deleted_at IS NULL' . $this->dateFilter('entry_date', $from, $to, $expenseParams);
            $profitSql = 'SELECT COALESCE(SUM(profit_collected), 0) FROM collections WHERE deleted_at IS NULL' . $this->dateFilter('collection_date', $from, $to, $profitParams);

            $income = $this->scalar($pdo, $incomeSql, $incomeParams ?? []);
            $expense = $this->scalar($pdo, $expenseSql, $expenseParams ?? []);
            $profitCollected = $this->scalar($pdo, $profitSql, $profitParams ?? []);
            $revenue = $income + $profitCollected;
            $net = $revenue - $expense;

            $rows = [
                ['Income', Money::toDecimalString($income)],
                ['Profit Collected (financing)', Money::toDecimalString($profitCollected)],
                ['Total Revenue', Money::toDecimalString($revenue)],
                ['Expense', Money::toDecimalString($expense)],
                ['Net Profit / Loss', Money::toDecimalString($net)],
            ];

            return [['Line Item', 'Amount'], $rows, ['revenue' => Money::toDecimalString($revenue), 'expense' => Money::toDecimalString($expense), 'net' => Money::toDecimalString($net)]];
        }

        throw new BusinessException("Unknown account report type: {$type}", 422);
    }

    // --- Land Reports --------------------------------------------------

    /** @return array{0:list<string>,1:list<list<mixed>>,2:?array<string,mixed>} */
    private function landReport(string $type, ?string $from, ?string $to): array
    {
        $pdo = $this->connection->pdo();

        if ($type === 'available' || $type === 'sold') {
            $status = $type === 'available' ? 'available' : 'sold';
            $sql = 'SELECT land_name, location, survey_number, total_cent_hundredths, rate_per_cent, total_land_value, created_at
                    FROM lands WHERE deleted_at IS NULL AND status = :status';
            $sql .= $this->dateFilter('created_at', $from, $to, $params);
            $params = ($params ?? []) + ['status' => $status];
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = array_map(fn ($r) => [$r['land_name'], $r['location'], $r['survey_number'], LandValue::hundredthsToCentString((int) $r['total_cent_hundredths']), Money::toDecimalString((int) $r['rate_per_cent']), Money::toDecimalString((int) $r['total_land_value']), $r['created_at']], $stmt->fetchAll());

            return [['Land Name', 'Location', 'Survey Number', 'Cent', 'Rate Per Cent', 'Total Value', 'Created At'], $rows, null];
        }

        if ($type === 'buyer') {
            $sql = 'SELECT l.land_name, b.buyer_name, b.contact, b.offer_amount, b.advance, b.balance, b.created_at
                    FROM buyers b LEFT JOIN lands l ON l.id = b.land_id WHERE 1=1';
            $sql .= $this->dateFilter('b.created_at', $from, $to, $params);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params ?? []);
            $rows = array_map(fn ($r) => [$r['land_name'], $r['buyer_name'], $r['contact'], Money::toDecimalString((int) $r['offer_amount']), Money::toDecimalString((int) $r['advance']), Money::toDecimalString((int) $r['balance']), $r['created_at']], $stmt->fetchAll());

            return [['Land', 'Buyer Name', 'Contact', 'Offer Amount', 'Advance', 'Balance', 'Created At'], $rows, null];
        }

        if ($type === 'seller') {
            $sql = 'SELECT l.land_name, s.seller_name, s.contact, s.expected_amount, s.purchase_rate, s.created_at
                    FROM sellers s JOIN lands l ON l.id = s.land_id WHERE 1=1';
            $sql .= $this->dateFilter('s.created_at', $from, $to, $params);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params ?? []);
            $rows = array_map(fn ($r) => [$r['land_name'], $r['seller_name'], $r['contact'], Money::toDecimalString((int) $r['expected_amount']), Money::toDecimalString((int) $r['purchase_rate']), $r['created_at']], $stmt->fetchAll());

            return [['Land', 'Seller Name', 'Contact', 'Expected Amount', 'Purchase Rate', 'Created At'], $rows, null];
        }

        if ($type === 'rate_comparison') {
            $sql = 'SELECT l.land_name, o.person_name, o.mobile, o.rate_per_cent, o.total_value, o.created_at
                    FROM land_rate_offers o JOIN lands l ON l.id = o.land_id WHERE 1=1';
            $sql .= $this->dateFilter('o.created_at', $from, $to, $params);
            $sql .= ' ORDER BY l.land_name ASC, o.rate_per_cent DESC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params ?? []);
            $rows = array_map(fn ($r) => [$r['land_name'], $r['person_name'], $r['mobile'], Money::toDecimalString((int) $r['rate_per_cent']), Money::toDecimalString((int) $r['total_value']), $r['created_at']], $stmt->fetchAll());

            return [['Land', 'Person', 'Mobile', 'Rate Per Cent', 'Total Value', 'Created At'], $rows, null];
        }

        if ($type === 'purchase_vs_sale' || $type === 'land_profit') {
            $sql = "SELECT l.land_name, buy.buyer_name, sel.seller_name, ls.sale_date, ls.purchase_rate, ls.sale_amount, ls.profit_amount,
                           l.total_cent_hundredths
                    FROM land_sales ls
                    JOIN lands l ON l.id = ls.land_id
                    JOIN buyers buy ON buy.id = ls.buyer_id
                    LEFT JOIN sellers sel ON sel.id = ls.seller_id
                    WHERE 1=1";
            $sql .= $this->dateFilter('ls.sale_date', $from, $to, $params);
            $sql .= ' ORDER BY ls.sale_date DESC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params ?? []);
            $rows = $stmt->fetchAll();

            if ($type === 'purchase_vs_sale') {
                $data = array_map(function ($r) {
                    $purchaseCost = LandValue::total((int) $r['total_cent_hundredths'], (int) $r['purchase_rate']);

                    return [$r['land_name'], $r['buyer_name'], $r['seller_name'] ?? '—', Money::toDecimalString($purchaseCost), Money::toDecimalString((int) $r['sale_amount']), Money::toDecimalString((int) $r['profit_amount']), $r['sale_date']];
                }, $rows);

                return [['Land', 'Buyer', 'Seller', 'Purchase Cost', 'Sale Amount', 'Profit', 'Sale Date'], $data, null];
            }

            $data = array_map(fn ($r) => [$r['land_name'], $r['buyer_name'], Money::toDecimalString((int) $r['sale_amount']), Money::toDecimalString((int) $r['profit_amount']), $r['sale_date']], $rows);
            $totalProfit = array_sum(array_map(static fn ($r) => (int) $r['profit_amount'], $rows));

            return [['Land', 'Buyer', 'Sale Amount', 'Profit', 'Sale Date'], $data, ['total_profit' => Money::toDecimalString($totalProfit)]];
        }

        throw new BusinessException("Unknown land report type: {$type}", 422);
    }

    // --- shared helpers --------------------------------------------------

    /** @param array<string,string> $params */
    private function dateFilter(string $column, ?string $from, ?string $to, ?array &$params): string
    {
        $sql = '';
        $params ??= [];
        if ($from !== null && $from !== '') {
            $sql .= " AND {$column} >= :date_from";
            $params['date_from'] = $from;
        }
        if ($to !== null && $to !== '') {
            $sql .= " AND {$column} <= :date_to";
            $params['date_to'] = $to;
        }

        return $sql;
    }

    /**
     * Part 8's customer-ID and Payment Method filters - a plain equality
     * filter usable for any column, with the placeholder name derived
     * from the column itself (table alias and dots stripped) so multiple
     * calls in the same query never collide.
     *
     * @param array<string,string> $params
     */
    private function equalsFilter(string $column, ?string $value, ?array &$params): string
    {
        $params ??= [];
        if ($value === null || $value === '') {
            return '';
        }

        $placeholder = 'eq_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $column);
        $params[$placeholder] = $value;

        return " AND {$column} = :{$placeholder}";
    }

    /** @param array<string,string> $params */
    private function scalar(PDO $pdo, string $sql, array $params): int
    {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /** @param list<string> $headers @param list<list<mixed>> $rows */
    private function writeSheet(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $title, array $headers, array $rows): void
    {
        $sheet->setTitle(substr($title, 0, 31));

        foreach ($headers as $col => $header) {
            $sheet->setCellValue([$col + 1, 1], $header);
        }
        $lastColumn = $this->columnLetter(count($headers));
        $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$lastColumn}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E2E8F0');

        foreach ($rows as $rowIndex => $row) {
            foreach ($row as $col => $value) {
                $sheet->setCellValue([$col + 1, $rowIndex + 2], $value ?? '');
            }
        }

        foreach (range(1, count($headers)) as $col) {
            $sheet->getColumnDimensionByColumn($col)->setAutoSize(true);
        }
    }

    private function columnLetter(int $count): string
    {
        $letter = '';
        while ($count > 0) {
            $count--;
            $letter = chr(65 + ($count % 26)) . $letter;
            $count = intdiv($count, 26);
        }

        return $letter;
    }
}
