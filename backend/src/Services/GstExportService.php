<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Orchestrates "pick N invoices -> validate -> build official JSON -> write
 * a file -> log the export" for both E-Invoice and E-Way Bill. Never writes
 * a bulk file containing an invoice that failed validation — failed
 * invoices are reported back, never silently dropped or silently included.
 */
class GstExportService
{
    public function __construct(private PDO $pdo)
    {
    }

    private function storageDir(string $sub): string
    {
        $config = require __DIR__ . '/../../config/config.php';
        $base = $config['gst']['storage_path'] ?? 'storage/gst';
        $root = str_starts_with($base, '/') || preg_match('/^[A-Za-z]:\\\\/', $base)
            ? $base
            : __DIR__ . '/../../' . $base;
        $dir = rtrim($root, '/\\') . '/' . $sub;
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        return $dir;
    }

    private function fetchInvoice(int $invoiceId, int $branchId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM invoices WHERE id = :id AND branch_id = :branch_id');
        $stmt->execute(['id' => $invoiceId, 'branch_id' => $branchId]);
        $invoice = $stmt->fetch();
        if (!$invoice) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT ii.*, su.short_code AS unit_code
             FROM invoice_items ii JOIN stock_units su ON su.id = ii.unit_id
             WHERE ii.invoice_id = :id'
        );
        $stmt->execute(['id' => $invoiceId]);
        $invoice['items'] = $stmt->fetchAll();
        return $invoice;
    }

    private function fetchCustomer(?int $customerId): ?array
    {
        if ($customerId === null) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT c.*, ci.name AS city_name FROM customers c LEFT JOIN cities ci ON ci.id = c.city_id WHERE c.id = :id');
        $stmt->execute(['id' => $customerId]);
        return $stmt->fetch() ?: null;
    }

    private function fetchBranch(int $branchId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM branches WHERE id = :id');
        $stmt->execute(['id' => $branchId]);
        return $stmt->fetch() ?: [];
    }

    /** @return array<int,string> unit_id => uqc_code */
    private function uqcMap(): array
    {
        $map = [];
        foreach ($this->pdo->query('SELECT id, uqc_code FROM stock_units')->fetchAll() as $row) {
            $map[(int) $row['id']] = (string) ($row['uqc_code'] ?? '');
        }
        return $map;
    }

    /**
     * @return array{per_invoice: array<int,array{invoice_id:int,invoice_no:?string,errors:string[]}>, valid_json: array<int,array>}
     */
    public function validateBatch(array $invoiceIds, string $type, int $branchId): array
    {
        $uqcMap = $this->uqcMap();
        $perInvoice = [];
        $validJson = [];

        foreach ($invoiceIds as $invoiceId) {
            $invoice = $this->fetchInvoice((int) $invoiceId, $branchId);
            if (!$invoice) {
                $perInvoice[] = ['invoice_id' => (int) $invoiceId, 'invoice_no' => null, 'errors' => ['Invoice not found in this shop.']];
                continue;
            }
            $customer = $this->fetchCustomer($invoice['customer_id'] ?? null);
            $branch = $this->fetchBranch($branchId);

            if ($type === 'einvoice') {
                $eligibility = (new GstEligibilityService())->checkEinvoiceEligibility($invoice, $customer);
                $builder = new GstEInvoiceJsonBuilder();
                $errors = $eligibility['eligible'] ? $builder->validate($invoice, $customer, $branch, $uqcMap) : $eligibility['reasons'];
            } else {
                $eligibility = (new GstEligibilityService())->checkEwayBillEligibility($invoice, $customer);
                $builder = new GstEWayBillJsonBuilder();
                $errors = $eligibility['eligible'] ? $builder->validate($invoice, $customer, $branch, $uqcMap) : $eligibility['reasons'];
            }

            $perInvoice[] = ['invoice_id' => (int) $invoiceId, 'invoice_no' => $invoice['invoice_no'], 'errors' => $errors];
            if (empty($errors)) {
                $validJson[(int) $invoiceId] = $builder->build($invoice, $customer, $branch, $uqcMap);
            }
        }

        return ['per_invoice' => $perInvoice, 'valid_json' => $validJson];
    }

    /** @return array{file_name:string, download_url:string, summary:array} */
    public function export(array $invoiceIds, string $type, int $branchId, int $userId): array
    {
        $result = $this->validateBatch($invoiceIds, $type, $branchId);
        $validJson = array_values($result['valid_json']);
        $successCount = count($validJson);
        $failedCount = count($invoiceIds) - $successCount;

        // Nothing passed validation — never write/log an empty JSON file or
        // offer a download that contains nothing; hand back exactly why
        // each invoice failed instead.
        if ($successCount === 0) {
            return [
                'log_id' => null,
                'file_name' => null,
                'download_url' => null,
                'summary' => [
                    'invoice_count' => count($invoiceIds),
                    'success_count' => 0,
                    'failed_count' => $failedCount,
                    'export_status' => 'failed',
                    'per_invoice' => $result['per_invoice'],
                ],
            ];
        }

        $prefix = $type === 'einvoice' ? 'einvoice' : 'ewaybill';
        $fileName = sprintf('%s_bulk_%s_%d.json', $prefix, date('Ymd_His'), $branchId);
        $dir = $this->storageDir('exports/' . $branchId);
        $filePath = $dir . '/' . $fileName;
        file_put_contents($filePath, json_encode($validJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $status = $failedCount === 0 ? 'success' : ($successCount === 0 ? 'failed' : 'partial');
        $stmt = $this->pdo->prepare(
            'INSERT INTO gst_json_export_logs
                (shop_id, export_type, file_name, file_path, invoice_ids, invoice_count, success_count, failed_count, export_status, error_report, created_by)
             VALUES (:shop_id, :export_type, :file_name, :file_path, :invoice_ids, :invoice_count, :success_count, :failed_count, :export_status, :error_report, :created_by)'
        );
        $stmt->execute([
            'shop_id' => $branchId,
            'export_type' => $type,
            'file_name' => $fileName,
            'file_path' => $filePath,
            'invoice_ids' => json_encode(array_values(array_map('intval', $invoiceIds))),
            'invoice_count' => count($invoiceIds),
            'success_count' => $successCount,
            'failed_count' => $failedCount,
            'export_status' => $status,
            'error_report' => json_encode(array_values(array_filter($result['per_invoice'], fn ($r) => !empty($r['errors'])))),
            'created_by' => $userId,
        ]);
        $logId = (int) $this->pdo->lastInsertId();

        return [
            'log_id' => $logId,
            'file_name' => $fileName,
            'download_url' => "/api/gst/exports/{$logId}/download",
            'summary' => [
                'invoice_count' => count($invoiceIds),
                'success_count' => $successCount,
                'failed_count' => $failedCount,
                'export_status' => $status,
                'per_invoice' => $result['per_invoice'],
            ],
        ];
    }

    public function previewOne(int $invoiceId, string $type, int $branchId): array
    {
        $invoice = $this->fetchInvoice($invoiceId, $branchId);
        if (!$invoice) {
            return ['errors' => ['Invoice not found in this shop.'], 'json' => null];
        }
        $customer = $this->fetchCustomer($invoice['customer_id'] ?? null);
        $branch = $this->fetchBranch($branchId);
        $uqcMap = $this->uqcMap();

        if ($type === 'einvoice') {
            $alreadyGenerated = ($invoice['einvoice_status'] ?? '') === 'generated';
            $eligibility = (new GstEligibilityService())->checkEinvoiceEligibility($invoice, $customer);
            $builder = new GstEInvoiceJsonBuilder();
        } else {
            $alreadyGenerated = ($invoice['eway_bill_status'] ?? '') === 'generated';
            $eligibility = (new GstEligibilityService())->checkEwayBillEligibility($invoice, $customer);
            $builder = new GstEWayBillJsonBuilder();
        }

        if ($alreadyGenerated) {
            $buildErrors = $builder->validate($invoice, $customer, $branch, $uqcMap);
            $json = empty($buildErrors) ? $builder->build($invoice, $customer, $branch, $uqcMap) : null;

            return [
                'already_generated' => true,
                'invoice_no' => $invoice['invoice_no'] ?? null,
                'einvoice_status' => $invoice['einvoice_status'] ?? null,
                'irn' => $invoice['irn'] ?? null,
                'ack_no' => $invoice['ack_no'] ?? null,
                'ack_date' => $invoice['ack_date'] ?? null,
                'einvoice_qr_code' => $invoice['einvoice_qr_code'] ?? null,
                'eway_bill_status' => $invoice['eway_bill_status'] ?? null,
                'eway_bill_no' => $invoice['eway_bill_no'] ?? null,
                'eway_bill_date' => $invoice['eway_bill_date'] ?? null,
                'eway_bill_valid_until' => $invoice['eway_bill_valid_until'] ?? null,
                'errors' => [],
                'json' => $json,
            ];
        }

        $errors = $eligibility['eligible'] ? $builder->validate($invoice, $customer, $branch, $uqcMap) : $eligibility['reasons'];
        $json = empty($errors) ? $builder->build($invoice, $customer, $branch, $uqcMap) : null;

        return [
            'already_generated' => false,
            'invoice_no' => $invoice['invoice_no'] ?? null,
            'errors' => $errors,
            'json' => $json,
        ];
    }
}
