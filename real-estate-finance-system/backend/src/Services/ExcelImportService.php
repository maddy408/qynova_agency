<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\DatabaseConnection;
use App\Support\LandValue;
use App\Support\Money;
use App\Support\Uuid;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Part 15's IMPORT side - the full 13-step workflow (select module,
 * download template, validate, preview valid/invalid/duplicate rows,
 * download an error report, confirm, import, show a summary), genuinely
 * implemented rather than stubbed.
 *
 * Scope decision, stated rather than left implicit: import is wired for a
 * representative slice of modules rather than all 15 export modules -
 * two simple master-data tables (Customers, Land) and two transactional
 * modules that post real ledger entries and enforce business rules
 * (Income, Expenses). Every import row is created through the SAME
 * service class the UI uses (CustomerService, LandService, IncomeService,
 * ExpenseService) - never a raw table insert - so ledger postings,
 * balance checks, and every other invariant those services already
 * enforce fire exactly as if the row had been typed into the UI by hand.
 * Collections/Finance/Bank/Cash/Ledger/Buyers/Sellers/Land Sales follow
 * the identical pattern and are a natural next slice, not a different
 * design.
 */
final class ExcelImportService
{
    private const TEMPLATES = [
        'customers' => [
            'columns' => ['name', 'mobile', 'alternate_mobile', 'address', 'city', 'notes'],
            'headers' => ['Name', 'Mobile', 'Alternate Mobile', 'Address', 'City', 'Notes'],
            'required' => ['name'],
            'example' => ['Ramasamy', '9000000001', '', 'Chennai', 'Chennai', ''],
        ],
        'land' => [
            'columns' => ['land_name', 'location', 'survey_number', 'patta_number', 'owner_name', 'owner_mobile', 'cent', 'rate_per_cent', 'notes'],
            'headers' => ['Land Name', 'Location', 'Survey Number', 'Patta Number', 'Owner Name', 'Owner Mobile', 'Cent', 'Rate Per Cent', 'Notes'],
            'required' => ['land_name', 'cent', 'rate_per_cent'],
            'example' => ['North Field', 'Madurai', 'SY-100', 'PT-1', 'Owner A', '9000000003', '3.00', '60000.00', ''],
        ],
        'income' => [
            'columns' => ['category', 'entry_date', 'amount', 'payment_method', 'bank_account_name', 'bill_number', 'receipt_number', 'narration'],
            'headers' => ['Category', 'Date (YYYY-MM-DD)', 'Amount', 'Payment Method (cash/bank/upi/cheque)', 'Bank Account Name (if not cash)', 'Bill Number', 'Receipt Number', 'Narration'],
            'required' => ['category', 'entry_date', 'amount', 'payment_method'],
            'example' => ['Rent', '2026-05-10', '25000.00', 'cash', '', '', '', 'Monthly rent'],
        ],
        'expenses' => [
            'columns' => ['category', 'entry_date', 'amount', 'payment_method', 'bank_account_name', 'bill_number', 'narration'],
            'headers' => ['Category', 'Date (YYYY-MM-DD)', 'Amount', 'Payment Method (cash/bank/upi/cheque)', 'Bank Account Name (if not cash)', 'Bill Number', 'Narration'],
            'required' => ['category', 'entry_date', 'amount', 'payment_method'],
            'example' => ['Office Supplies', '2026-05-15', '5000.00', 'cash', '', '', 'Stationery'],
        ],
    ];

    private const PAYMENT_METHODS = ['cash', 'bank', 'upi', 'cheque'];
    private const BANK_PAYMENT_METHODS = ['bank', 'upi', 'cheque'];

    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly CustomerService $customerService,
        private readonly LandService $landService,
        private readonly IncomeService $incomeService,
        private readonly ExpenseService $expenseService,
    ) {
    }

    private function moduleConfig(string $module): array
    {
        if (!isset(self::TEMPLATES[$module])) {
            throw new BusinessException("Import is not available for module \"{$module}\".", 422);
        }

        return self::TEMPLATES[$module];
    }

    /** @return array{path:string,filename:string} */
    public function generateTemplate(string $module): array
    {
        $config = $this->moduleConfig($module);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Template');

        foreach ($config['headers'] as $col => $header) {
            $label = in_array($config['columns'][$col], $config['required'], true) ? "{$header} *" : $header;
            $sheet->setCellValue([$col + 1, 1], $label);
        }
        $lastColumn = $this->columnLetter(count($config['headers']));
        $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$lastColumn}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E2E8F0');

        foreach ($config['example'] as $col => $value) {
            $sheet->setCellValue([$col + 1, 2], $value);
        }
        $sheet->getStyle("A2:{$lastColumn}2")->getFont()->setItalic(true);

        foreach (range(1, count($config['headers'])) as $col) {
            $sheet->getColumnDimensionByColumn($col)->setAutoSize(true);
        }

        $path = sys_get_temp_dir() . '/realestate_template_' . Uuid::v4() . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return ['path' => $path, 'filename' => "RealEstate_{$module}_ImportTemplate.xlsx"];
    }

    /** @return array{module:string,columns:list<string>,rows:list<array<string,mixed>>,summary:array<string,int>} */
    public function validate(string $module, string $uploadedFilePath): array
    {
        $config = $this->moduleConfig($module);
        $rawRows = $this->readRows($uploadedFilePath, $config['columns']);

        $rows = [];
        foreach ($rawRows as $rowNumber => $rawRow) {
            $rows[] = $this->classifyRow($module, $config, $rowNumber, $rawRow);
        }

        return $this->buildResult($module, $config['columns'], $rows);
    }

    /**
     * Re-validates every given row exactly like validate() did (defense in
     * depth - never trusts client-echoed data blindly) and imports every
     * row that is still valid and not a duplicate, one at a time through
     * the real module service, so a single bad row never blocks the rest
     * of the batch.
     *
     * @param list<array{row_number:int,data:array<string,mixed>}> $rows
     * @return array{created:int,skipped_duplicate:int,failed:int,rows:list<array<string,mixed>>}
     */
    public function import(string $module, array $rows, string $performedBy): array
    {
        $config = $this->moduleConfig($module);

        $created = 0;
        $skippedDuplicate = 0;
        $failed = 0;
        $results = [];

        foreach ($rows as $row) {
            $rowNumber = (int) ($row['row_number'] ?? 0);
            $data = is_array($row['data'] ?? null) ? $row['data'] : [];

            $classified = $this->classifyRow($module, $config, $rowNumber, $data);

            if ($classified['status'] === 'duplicate') {
                $skippedDuplicate++;
                $results[] = $classified;
                continue;
            }
            if ($classified['status'] === 'invalid') {
                $failed++;
                $results[] = $classified;
                continue;
            }

            try {
                $this->createRow($module, $classified['data'], $classified['resolved'], $performedBy);
                $created++;
                // array_merge, not +, because $classified already has 'status'/'errors'
                // keys of its own - the + operator would keep those and silently
                // discard the override.
                $results[] = array_merge($classified, ['status' => 'created']);
            } catch (BusinessException $e) {
                $failed++;
                $results[] = array_merge($classified, ['status' => 'invalid', 'errors' => [$e->getMessage()]]);
            }
        }

        return ['created' => $created, 'skipped_duplicate' => $skippedDuplicate, 'failed' => $failed, 'rows' => $results];
    }

    /** @param list<array<string,mixed>> $rows @return array{path:string,filename:string} */
    public function errorReport(string $module, array $rows): array
    {
        $config = $this->moduleConfig($module);
        $problemRows = array_values(array_filter($rows, static fn (array $r) => in_array($r['status'] ?? '', ['invalid', 'duplicate'], true)));

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Errors');

        $headers = array_merge(['Row Number'], $config['headers'], ['Status', 'Reason']);
        foreach ($headers as $col => $header) {
            $sheet->setCellValue([$col + 1, 1], $header);
        }
        $lastColumn = $this->columnLetter(count($headers));
        $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$lastColumn}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FEE2E2');

        foreach ($problemRows as $i => $row) {
            $data = is_array($row['data'] ?? null) ? $row['data'] : [];
            $values = array_merge(
                [$row['row_number'] ?? ''],
                array_map(static fn (string $col) => $data[$col] ?? '', $config['columns']),
                [ucfirst((string) ($row['status'] ?? '')), implode('; ', (array) ($row['errors'] ?? []))],
            );
            foreach ($values as $col => $value) {
                $sheet->setCellValue([$col + 1, $i + 2], $value);
            }
        }

        foreach (range(1, count($headers)) as $col) {
            $sheet->getColumnDimensionByColumn($col)->setAutoSize(true);
        }

        $path = sys_get_temp_dir() . '/realestate_error_report_' . Uuid::v4() . '.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        return ['path' => $path, 'filename' => "RealEstate_{$module}_ImportErrors.xlsx"];
    }

    // --- internals -----------------------------------------------------

    /** @param list<string> $columns @return list<array<string,string>> one assoc array per data row, keyed by column */
    private function readRows(string $filePath, array $columns): array
    {
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getActiveSheet();
        $highestRow = $sheet->getHighestRow();

        $headerMap = [];
        foreach ($columns as $index => $column) {
            $headerMap[$index] = $column;
        }

        $rows = [];
        for ($rowIndex = 2; $rowIndex <= $highestRow; $rowIndex++) {
            $row = [];
            $hasAnyValue = false;
            foreach ($headerMap as $colIndex => $column) {
                $value = $sheet->getCell([$colIndex + 1, $rowIndex])->getValue();
                $value = $value === null ? '' : trim((string) $value);
                if ($value !== '') {
                    $hasAnyValue = true;
                }
                $row[$column] = $value;
            }
            if (!$hasAnyValue) {
                continue;
            }
            $rows[$rowIndex] = $row;
        }

        return $rows;
    }

    /**
     * The single source of truth for both validate() and import() - every
     * row, from either an uploaded Excel sheet or a client-echoed JSON
     * array, goes through exactly this same classification logic.
     *
     * @param array<string,mixed> $data
     * @return array{row_number:int,data:array<string,mixed>,status:string,errors:list<string>,resolved:array<string,mixed>}
     */
    private function classifyRow(string $module, array $config, int $rowNumber, array $data): array
    {
        $errors = [];
        $resolved = [];

        foreach ($config['required'] as $field) {
            if (trim((string) ($data[$field] ?? '')) === '') {
                $errors[] = "\"{$field}\" is required.";
            }
        }

        if ($errors === []) {
            match ($module) {
                'customers' => null,
                'land' => $this->validateLandFields($data, $errors),
                'income' => $this->validateIncomeExpenseFields('income_entries', 'income_categories', $data, $errors, $resolved),
                'expenses' => $this->validateIncomeExpenseFields('expense_entries', 'expense_categories', $data, $errors, $resolved),
                default => null,
            };
        }

        $duplicate = $errors === [] ? $this->duplicateReason($module, $data) : null;

        $status = $errors !== [] ? 'invalid' : ($duplicate !== null ? 'duplicate' : 'valid');
        if ($duplicate !== null) {
            $errors[] = $duplicate;
        }

        return ['row_number' => $rowNumber, 'data' => $data, 'status' => $status, 'errors' => $errors, 'resolved' => $resolved];
    }

    /** @param array<string,mixed> $data @param list<string> $errors */
    private function validateLandFields(array $data, array &$errors): void
    {
        try {
            LandValue::centToHundredths((string) $data['cent']);
        } catch (\InvalidArgumentException) {
            $errors[] = "\"cent\" must be a valid number (e.g. 3.00).";
        }
        try {
            $rate = Money::toMinorUnits((string) $data['rate_per_cent']);
            if ($rate < 0) {
                $errors[] = '"rate_per_cent" cannot be negative.';
            }
        } catch (\InvalidArgumentException) {
            $errors[] = "\"rate_per_cent\" must be a valid amount (e.g. 60000.00).";
        }
    }

    /** @param array<string,mixed> $data @param list<string> $errors @param array<string,mixed> $resolved */
    private function validateIncomeExpenseFields(string $entryTable, string $categoryTable, array $data, array &$errors, array &$resolved): void
    {
        $entryDate = (string) $data['entry_date'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $entryDate) || !checkdate((int) substr($entryDate, 5, 2), (int) substr($entryDate, 8, 2), (int) substr($entryDate, 0, 4))) {
            $errors[] = '"entry_date" must be a valid date in YYYY-MM-DD format.';
        }

        try {
            $amountMinor = Money::toMinorUnits((string) $data['amount']);
            if ($amountMinor <= 0) {
                $errors[] = '"amount" must be greater than zero.';
            }
        } catch (\InvalidArgumentException) {
            $errors[] = '"amount" must be a valid amount (e.g. 25000.00).';
        }

        $paymentMethod = strtolower(trim((string) $data['payment_method']));
        if (!in_array($paymentMethod, self::PAYMENT_METHODS, true)) {
            $errors[] = '"payment_method" must be one of: ' . implode(', ', self::PAYMENT_METHODS) . '.';
        }

        $categoryName = trim((string) ($data['category'] ?? ''));
        if ($categoryName !== '') {
            $category = $this->findByNameCaseInsensitive($categoryTable, $categoryName);
            if ($category === null) {
                $errors[] = "Unknown category: \"{$categoryName}\".";
            } else {
                $resolved['category_id'] = $category['id'];
            }
        }

        if (in_array($paymentMethod, self::BANK_PAYMENT_METHODS, true)) {
            $bankAccountName = trim((string) ($data['bank_account_name'] ?? ''));
            if ($bankAccountName === '') {
                $errors[] = '"bank_account_name" is required for this payment method.';
            } else {
                $bank = $this->findByNameCaseInsensitive('bank_accounts', $bankAccountName, 'account_name');
                if ($bank === null) {
                    $errors[] = "Unknown bank account: \"{$bankAccountName}\".";
                } else {
                    $resolved['bank_account_id'] = $bank['id'];
                }
            }
        }
    }

    private function findByNameCaseInsensitive(string $table, string $name, string $column = 'name'): ?array
    {
        $stmt = $this->connection->pdo()->prepare("SELECT * FROM `{$table}` WHERE LOWER(`{$column}`) = LOWER(:name)");
        $stmt->execute(['name' => $name]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @param array<string,mixed> $data */
    private function duplicateReason(string $module, array $data): ?string
    {
        $pdo = $this->connection->pdo();

        if ($module === 'customers') {
            $mobile = trim((string) ($data['mobile'] ?? ''));
            if ($mobile === '') {
                return null;
            }
            $stmt = $pdo->prepare('SELECT id FROM customers WHERE deleted_at IS NULL AND mobile = :mobile');
            $stmt->execute(['mobile' => $mobile]);

            return $stmt->fetch() !== false ? "A customer with mobile \"{$mobile}\" already exists." : null;
        }

        if ($module === 'land') {
            $surveyNumber = trim((string) ($data['survey_number'] ?? ''));
            if ($surveyNumber === '') {
                return null;
            }
            $stmt = $pdo->prepare('SELECT id FROM lands WHERE deleted_at IS NULL AND survey_number = :survey_number');
            $stmt->execute(['survey_number' => $surveyNumber]);

            return $stmt->fetch() !== false ? "A land with survey number \"{$surveyNumber}\" already exists." : null;
        }

        if ($module === 'income' || $module === 'expenses') {
            $table = $module === 'income' ? 'income_entries' : 'expense_entries';
            $categoryName = trim((string) ($data['category'] ?? ''));
            $category = $categoryName !== '' ? $this->findByNameCaseInsensitive($module === 'income' ? 'income_categories' : 'expense_categories', $categoryName) : null;
            if ($category === null) {
                return null;
            }

            try {
                $amountMinor = Money::toMinorUnits((string) ($data['amount'] ?? '0'));
            } catch (\InvalidArgumentException) {
                return null;
            }

            $stmt = $pdo->prepare(
                "SELECT id FROM `{$table}` WHERE deleted_at IS NULL AND category_id = :category_id AND entry_date = :entry_date AND amount = :amount AND payment_method = :payment_method"
            );
            $stmt->execute([
                'category_id' => $category['id'],
                'entry_date' => (string) ($data['entry_date'] ?? ''),
                'amount' => $amountMinor,
                'payment_method' => strtolower(trim((string) ($data['payment_method'] ?? ''))),
            ]);

            return $stmt->fetch() !== false ? 'An identical entry (same category, date, amount, and payment method) already exists.' : null;
        }

        return null;
    }

    /** @param array<string,mixed> $data @param array<string,mixed> $resolved */
    private function createRow(string $module, array $data, array $resolved, string $performedBy): array
    {
        $nullable = static fn (mixed $v): ?string => trim((string) ($v ?? '')) === '' ? null : trim((string) $v);

        return match ($module) {
            'customers' => $this->customerService->create(
                (string) $data['name'], $nullable($data['mobile'] ?? null), $nullable($data['alternate_mobile'] ?? null),
                $nullable($data['address'] ?? null), $nullable($data['city'] ?? null), $nullable($data['notes'] ?? null),
            ),
            'land' => $this->landService->create(
                (string) $data['land_name'], $nullable($data['location'] ?? null), $nullable($data['survey_number'] ?? null),
                $nullable($data['patta_number'] ?? null), $nullable($data['owner_name'] ?? null), $nullable($data['owner_mobile'] ?? null),
                (string) $data['cent'], (string) $data['rate_per_cent'], $nullable($data['notes'] ?? null),
            ),
            'income' => $this->incomeService->create(
                (string) $resolved['category_id'], (string) $data['entry_date'], (string) $data['amount'],
                strtolower(trim((string) $data['payment_method'])), $resolved['bank_account_id'] ?? null,
                $nullable($data['bill_number'] ?? null), $nullable($data['receipt_number'] ?? null), $nullable($data['narration'] ?? null), $performedBy,
            ),
            'expenses' => $this->expenseService->create(
                (string) $resolved['category_id'], (string) $data['entry_date'], (string) $data['amount'],
                strtolower(trim((string) $data['payment_method'])), $resolved['bank_account_id'] ?? null,
                $nullable($data['bill_number'] ?? null), $nullable($data['narration'] ?? null), $performedBy,
            ),
            default => throw new BusinessException("Import is not available for module \"{$module}\".", 422),
        };
    }

    /** @param list<string> $columns @param list<array<string,mixed>> $rows @return array{module:string,columns:list<string>,rows:list<array<string,mixed>>,summary:array<string,int>} */
    private function buildResult(string $module, array $columns, array $rows): array
    {
        $summary = ['total' => count($rows), 'valid' => 0, 'invalid' => 0, 'duplicate' => 0];
        foreach ($rows as $row) {
            $summary[$row['status']]++;
        }

        return ['module' => $module, 'columns' => $columns, 'rows' => $rows, 'summary' => $summary];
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
