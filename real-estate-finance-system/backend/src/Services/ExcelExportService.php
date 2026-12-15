<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\DatabaseConnection;
use App\Support\LandValue;
use App\Support\Money;
use App\Support\Uuid;
use App\Support\Weight;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PDO;

/**
 * Part 15's EXPORT side - one real .xlsx per module with clear, human
 * column headers (never raw DB column names), honoring an optional
 * date-range filter. "Complete Business Data" builds every module as its
 * own sheet in a single workbook.
 */
final class ExcelExportService
{
    public function __construct(private readonly DatabaseConnection $connection)
    {
    }

    /** @return array{path:string,filename:string} */
    public function exportModule(string $module, ?string $dateFrom, ?string $dateTo): array
    {
        if ($module === 'complete') {
            return $this->exportComplete($dateFrom, $dateTo);
        }

        [$headers, $rows] = $this->moduleData($module, $dateFrom, $dateTo);

        $spreadsheet = new Spreadsheet();
        $this->writeSheet($spreadsheet->getActiveSheet(), $this->sheetTitle($module), $headers, $rows);

        return $this->save($spreadsheet, $module);
    }

    /** @return array{path:string,filename:string} */
    private function exportComplete(?string $dateFrom, ?string $dateTo): array
    {
        $modules = ['customers', 'finance', 'collections', 'principal', 'profit', 'bank', 'cash', 'income', 'expenses', 'ledger', 'land', 'buyers', 'sellers', 'land_sales'];

        $spreadsheet = new Spreadsheet();
        $spreadsheet->removeSheetByIndex(0);

        foreach ($modules as $i => $module) {
            [$headers, $rows] = $this->moduleData($module, $dateFrom, $dateTo);
            $sheet = $spreadsheet->createSheet($i);
            $this->writeSheet($sheet, $this->sheetTitle($module), $headers, $rows);
        }
        $spreadsheet->setActiveSheetIndex(0);

        return $this->save($spreadsheet, 'complete');
    }

    /** @return array{0:list<string>,1:list<list<mixed>>} [headers, rows] */
    private function moduleData(string $module, ?string $dateFrom, ?string $dateTo): array
    {
        return match ($module) {
            'customers' => $this->customers($dateFrom, $dateTo),
            'finance' => $this->finance($dateFrom, $dateTo),
            'collections' => $this->collections($dateFrom, $dateTo),
            'principal' => $this->ledgerByType('principal', $dateFrom, $dateTo),
            'profit' => $this->ledgerByType('profit', $dateFrom, $dateTo),
            'bank' => $this->bank($dateFrom, $dateTo),
            'cash' => $this->cash($dateFrom, $dateTo),
            'income' => $this->incomeOrExpense('income', $dateFrom, $dateTo),
            'expenses' => $this->incomeOrExpense('expense', $dateFrom, $dateTo),
            'ledger' => $this->fullLedger($dateFrom, $dateTo),
            'land' => $this->land($dateFrom, $dateTo),
            'buyers' => $this->buyers($dateFrom, $dateTo),
            'sellers' => $this->sellers($dateFrom, $dateTo),
            'land_sales' => $this->landSales($dateFrom, $dateTo),
            default => throw new BusinessException("Unknown export module: {$module}", 422),
        };
    }

    private function customers(?string $from, ?string $to): array
    {
        $sql = 'SELECT customer_code, name, mobile, alternate_mobile, address, city, notes, status, created_at FROM customers WHERE deleted_at IS NULL';
        $rows = $this->query($sql, $this->dateFilter('created_at', $from, $to));

        $headers = ['Customer Code', 'Name', 'Mobile', 'Alternate Mobile', 'Address', 'City', 'Notes', 'Status', 'Created At'];
        $data = array_map(static fn (array $r) => [$r['customer_code'], $r['name'], $r['mobile'], $r['alternate_mobile'], $r['address'], $r['city'], $r['notes'], $r['status'], $r['created_at']], $rows);

        return [$headers, $data];
    }

    private function finance(?string $from, ?string $to): array
    {
        $today = gmdate('Y-m-d');
        $sql = "SELECT f.document_number, c.name AS customer_name, f.loan_type, f.patta_number, f.survey_number,
                       f.gold_item_description, f.gold_weight_hundredths, f.gold_purity,
                       f.principal_amount, f.profit_amount,
                       COALESCE((SELECT SUM(principal_collected) FROM collections WHERE finance_document_id = f.id AND deleted_at IS NULL), 0) AS principal_collected,
                       COALESCE((SELECT SUM(profit_collected) FROM collections WHERE finance_document_id = f.id AND deleted_at IS NULL), 0) AS profit_collected,
                       f.profit_type, f.start_date, f.due_date, f.payment_method, f.status, f.created_at
                FROM finance_documents f JOIN customers c ON c.id = f.customer_id WHERE f.deleted_at IS NULL";
        $rows = $this->query($sql, $this->dateFilter('f.created_at', $from, $to));

        $headers = ['Document Number', 'Customer', 'Loan Type', 'Patta Number', 'Survey Number', 'Gold Item', 'Gold Weight (g)', 'Gold Purity',
            'Principal Amount', 'Profit Amount', 'Profit Type', 'Start Date', 'Due Date', 'Days Overdue', 'Payment Method', 'Status', 'Created At'];
        $data = array_map(function (array $r) use ($today) {
            $outstanding = ((int) $r['principal_amount'] - (int) $r['principal_collected']) + ((int) $r['profit_amount'] - (int) $r['profit_collected']);
            $overdueDays = 0;
            if ($r['due_date'] !== null && $r['due_date'] !== '' && $r['due_date'] < $today && $outstanding > 0) {
                $overdueDays = (int) round((strtotime($today) - strtotime($r['due_date'])) / 86400);
            }

            return [
                $r['document_number'], $r['customer_name'], ucfirst((string) $r['loan_type']), $r['patta_number'], $r['survey_number'],
                $r['gold_item_description'], $r['gold_weight_hundredths'] !== null ? Weight::hundredthsToGramsString((int) $r['gold_weight_hundredths']) : null, $r['gold_purity'],
                Money::toDecimalString((int) $r['principal_amount']), Money::toDecimalString((int) $r['profit_amount']),
                $r['profit_type'], $r['start_date'], $r['due_date'], $overdueDays, $r['payment_method'], $r['status'], $r['created_at'],
            ];
        }, $rows);

        return [$headers, $data];
    }

    private function collections(?string $from, ?string $to): array
    {
        $sql = 'SELECT col.collection_date, c.name AS customer_name, f.document_number, col.principal_collected, col.profit_collected,
                       col.payment_method, col.narration
                FROM collections col
                JOIN customers c ON c.id = col.customer_id
                JOIN finance_documents f ON f.id = col.finance_document_id
                WHERE col.deleted_at IS NULL';
        $rows = $this->query($sql, $this->dateFilter('col.collection_date', $from, $to));

        $headers = ['Collection Date', 'Customer', 'Finance Document', 'Principal Collected', 'Profit Collected', 'Payment Method', 'Narration'];
        $data = array_map(fn (array $r) => [
            $r['collection_date'], $r['customer_name'], $r['document_number'],
            Money::toDecimalString((int) $r['principal_collected']), Money::toDecimalString((int) $r['profit_collected']),
            $r['payment_method'], $r['narration'],
        ], $rows);

        return [$headers, $data];
    }

    private function ledgerByType(string $ledgerType, ?string $from, ?string $to): array
    {
        $sql = 'SELECT entry_date, description, debit_amount, credit_amount, running_balance, payment_method, narration FROM ledger_entries WHERE ledger_type = :ledger_type';
        $rows = $this->query($sql, $this->dateFilter('entry_date', $from, $to), ['ledger_type' => $ledgerType]);

        return [$this->ledgerHeaders(), $this->ledgerRows($rows)];
    }

    private function fullLedger(?string $from, ?string $to): array
    {
        $sql = 'SELECT entry_date, ledger_type, reference_id, description, debit_amount, credit_amount, running_balance, payment_method, narration FROM ledger_entries';
        $rows = $this->query($sql, $this->dateFilter('entry_date', $from, $to));

        $headers = ['Date', 'Ledger Type', 'Reference', 'Description', 'Debit', 'Credit', 'Running Balance', 'Payment Method', 'Narration'];
        $data = array_map(fn (array $r) => [
            $r['entry_date'], $r['ledger_type'], $r['reference_id'], $r['description'],
            Money::toDecimalString((int) $r['debit_amount']), Money::toDecimalString((int) $r['credit_amount']),
            Money::toDecimalString((int) $r['running_balance']), $r['payment_method'], $r['narration'],
        ], $rows);

        return [$headers, $data];
    }

    private function bank(?string $from, ?string $to): array
    {
        $sql = 'SELECT t.transaction_date, b.account_name, t.transaction_type, t.amount, t.narration
                FROM account_transactions t JOIN bank_accounts b ON b.id = t.bank_account_id';
        $rows = $this->query($sql, $this->dateFilter('t.transaction_date', $from, $to));

        $headers = ['Date', 'Bank Account', 'Transaction Type', 'Amount', 'Narration'];
        $data = array_map(fn (array $r) => [$r['transaction_date'], $r['account_name'], $r['transaction_type'], Money::toDecimalString((int) $r['amount']), $r['narration']], $rows);

        return [$headers, $data];
    }

    private function cash(?string $from, ?string $to): array
    {
        $sql = 'SELECT transaction_date, transaction_type, amount, narration FROM cash_transactions';
        $rows = $this->query($sql, $this->dateFilter('transaction_date', $from, $to));

        $headers = ['Date', 'Transaction Type', 'Amount', 'Narration'];
        $data = array_map(fn (array $r) => [$r['transaction_date'], $r['transaction_type'], Money::toDecimalString((int) $r['amount']), $r['narration']], $rows);

        return [$headers, $data];
    }

    private function incomeOrExpense(string $kind, ?string $from, ?string $to): array
    {
        $table = $kind === 'income' ? 'income_entries' : 'expense_entries';
        $categoryTable = $kind === 'income' ? 'income_categories' : 'expense_categories';
        $receiptColumn = $kind === 'income' ? ', e.receipt_number' : '';

        $sql = "SELECT e.entry_date, cat.name AS category_name, e.amount, e.payment_method, e.bill_number{$receiptColumn}, e.narration
                FROM {$table} e JOIN {$categoryTable} cat ON cat.id = e.category_id WHERE e.deleted_at IS NULL";
        $rows = $this->query($sql, $this->dateFilter('e.entry_date', $from, $to));

        $headers = $kind === 'income'
            ? ['Date', 'Category', 'Amount', 'Payment Method', 'Bill Number', 'Receipt Number', 'Narration']
            : ['Date', 'Category', 'Amount', 'Payment Method', 'Bill Number', 'Narration'];
        $data = array_map(function (array $r) use ($kind) {
            $base = [$r['entry_date'], $r['category_name'], Money::toDecimalString((int) $r['amount']), $r['payment_method'], $r['bill_number']];
            if ($kind === 'income') {
                $base[] = $r['receipt_number'];
            }
            $base[] = $r['narration'];

            return $base;
        }, $rows);

        return [$headers, $data];
    }

    private function land(?string $from, ?string $to): array
    {
        $sql = 'SELECT land_name, location, survey_number, patta_number, owner_name, owner_mobile, total_cent_hundredths, rate_per_cent, total_land_value, status, created_at FROM lands WHERE deleted_at IS NULL';
        $rows = $this->query($sql, $this->dateFilter('created_at', $from, $to));

        $headers = ['Land Name', 'Location', 'Survey Number', 'Patta Number', 'Owner Name', 'Owner Mobile', 'Cent', 'Rate Per Cent', 'Total Land Value', 'Status', 'Created At'];
        $data = array_map(fn (array $r) => [
            $r['land_name'], $r['location'], $r['survey_number'], $r['patta_number'], $r['owner_name'], $r['owner_mobile'],
            LandValue::hundredthsToCentString((int) $r['total_cent_hundredths']), Money::toDecimalString((int) $r['rate_per_cent']),
            Money::toDecimalString((int) $r['total_land_value']), $r['status'], $r['created_at'],
        ], $rows);

        return [$headers, $data];
    }

    private function buyers(?string $from, ?string $to): array
    {
        $sql = 'SELECT l.land_name, b.buyer_name, b.contact, b.address, b.offer_amount, b.advance, b.balance, b.created_at
                FROM buyers b LEFT JOIN lands l ON l.id = b.land_id';
        $rows = $this->query($sql, $this->dateFilter('b.created_at', $from, $to));

        $headers = ['Land', 'Buyer Name', 'Contact', 'Address', 'Offer Amount', 'Advance', 'Balance', 'Created At'];
        $data = array_map(fn (array $r) => [
            $r['land_name'], $r['buyer_name'], $r['contact'], $r['address'],
            Money::toDecimalString((int) $r['offer_amount']), Money::toDecimalString((int) $r['advance']), Money::toDecimalString((int) $r['balance']), $r['created_at'],
        ], $rows);

        return [$headers, $data];
    }

    private function sellers(?string $from, ?string $to): array
    {
        $sql = 'SELECT l.land_name, s.seller_name, s.contact, s.address, s.expected_amount, s.purchase_rate, s.created_at
                FROM sellers s JOIN lands l ON l.id = s.land_id';
        $rows = $this->query($sql, $this->dateFilter('s.created_at', $from, $to));

        $headers = ['Land', 'Seller Name', 'Contact', 'Address', 'Expected Amount', 'Purchase Rate', 'Created At'];
        $data = array_map(fn (array $r) => [
            $r['land_name'], $r['seller_name'], $r['contact'], $r['address'],
            Money::toDecimalString((int) $r['expected_amount']), Money::toDecimalString((int) $r['purchase_rate']), $r['created_at'],
        ], $rows);

        return [$headers, $data];
    }

    private function landSales(?string $from, ?string $to): array
    {
        $sql = 'SELECT l.land_name, buy.buyer_name, sel.seller_name, ls.sale_date, ls.sale_amount, ls.advance_amount,
                       ls.balance_amount, ls.profit_amount, ls.status
                FROM land_sales ls
                JOIN lands l ON l.id = ls.land_id
                JOIN buyers buy ON buy.id = ls.buyer_id
                LEFT JOIN sellers sel ON sel.id = ls.seller_id';
        $rows = $this->query($sql, $this->dateFilter('ls.sale_date', $from, $to));

        $headers = ['Land', 'Buyer', 'Seller', 'Sale Date', 'Sale Amount', 'Advance Amount', 'Balance Amount', 'Profit Amount', 'Status'];
        $data = array_map(fn (array $r) => [
            $r['land_name'], $r['buyer_name'], $r['seller_name'], $r['sale_date'],
            Money::toDecimalString((int) $r['sale_amount']), Money::toDecimalString((int) $r['advance_amount']),
            Money::toDecimalString((int) $r['balance_amount']), Money::toDecimalString((int) $r['profit_amount']), $r['status'],
        ], $rows);

        return [$headers, $data];
    }

    /** @return list<string> */
    private function ledgerHeaders(): array
    {
        return ['Date', 'Description', 'Debit', 'Credit', 'Running Balance', 'Payment Method', 'Narration'];
    }

    /** @param list<array<string,mixed>> $rows */
    private function ledgerRows(array $rows): array
    {
        return array_map(fn (array $r) => [
            $r['entry_date'], $r['description'], Money::toDecimalString((int) $r['debit_amount']),
            Money::toDecimalString((int) $r['credit_amount']), Money::toDecimalString((int) $r['running_balance']),
            $r['payment_method'], $r['narration'],
        ], $rows);
    }

    /** @param array{sql:string,params:array<string,string>} $dateFilter @param array<string,string> $extraParams */
    private function query(string $baseSql, array $dateFilter, array $extraParams = []): array
    {
        $sql = $baseSql . $dateFilter['sql'] . ' ORDER BY 1 ASC';
        $stmt = $this->connection->pdo()->prepare($sql);
        $stmt->execute($dateFilter['params'] + $extraParams);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array{sql:string,params:array<string,string>} */
    private function dateFilter(string $column, ?string $from, ?string $to): array
    {
        $sql = '';
        $params = [];
        $connector = ' AND ';

        if ($from !== null && $from !== '') {
            $sql .= "{$connector}{$column} >= :date_from";
            $params['date_from'] = $from;
        }
        if ($to !== null && $to !== '') {
            $sql .= "{$connector}{$column} <= :date_to";
            $params['date_to'] = $to;
        }

        return ['sql' => $sql, 'params' => $params];
    }

    private function sheetTitle(string $module): string
    {
        return substr(\App\Support\DataTransferModules::MODULES[$module] ?? $module, 0, 31);
    }

    /** @param list<string> $headers @param list<list<mixed>> $rows */
    private function writeSheet(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $title, array $headers, array $rows): void
    {
        $sheet->setTitle($title);

        foreach ($headers as $col => $header) {
            $sheet->setCellValue([$col + 1, 1], $header);
        }
        $headerRange = $this->columnLetter(count($headers)) . '1';
        $sheet->getStyle("A1:{$headerRange}")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$headerRange}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E2E8F0');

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

    /** @return array{path:string,filename:string} */
    private function save(Spreadsheet $spreadsheet, string $module): array
    {
        $path = sys_get_temp_dir() . '/realestate_export_' . Uuid::v4() . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        $filename = sprintf('RealEstate_%s_%s.xlsx', str_replace(' ', '', ucwords(str_replace('_', ' ', $module))), gmdate('Y-m-d'));

        return ['path' => $path, 'filename' => $filename];
    }
}
