<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\Response;
use App\Middleware\JwtAuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Services\GstEInvoiceResponseImportService;
use App\Services\GstEWayBillResponseImportService;
use App\Services\GstExportService;
use PDO;

/**
 * GST Compliance: manual E-Invoice / E-Way Bill JSON export and official
 * portal response import — see App\Services\GstExportService and the two
 * GstE*ResponseImportService classes for the actual schema/parsing logic.
 * This controller is just auth + branch-scoping + request plumbing, same
 * division of responsibility as InvoiceController.
 */
class GstComplianceController
{
    private const ALLOWED_IMPORT_EXT = ['json', 'xlsx', 'csv'];
    private const MAX_IMPORT_BYTES = 5 * 1024 * 1024;

    public function __construct(private PDO $pdo)
    {
    }

    private function resolveBranchId(array $claims): int
    {
        $canSwitch = in_array('branches.switch_context', (array) ($claims['permissions'] ?? []), true);
        if ($canSwitch && isset($_GET['branch_id'])) {
            return (int) $_GET['branch_id'];
        }
        if ($claims['branch_id'] === null) {
            Response::error('Your account has no home branch assigned', 422);
        }
        return (int) $claims['branch_id'];
    }

    private function authorize(): array
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.manage_gst_filing');
        return $claims;
    }

    // -----------------------------------------------------------------
    // Invoice picker
    // -----------------------------------------------------------------

    public function eligibleInvoices(): void
    {
        $claims = $this->authorize();
        $branchId = $this->resolveBranchId($claims);

        $where = ['i.branch_id = :branch_id', "i.bill_type = 'gst'", "i.status = 'completed'"];
        $params = ['branch_id' => $branchId];

        if (!empty($_GET['date_from'])) {
            $where[] = 'i.invoice_date >= :date_from';
            $params['date_from'] = $_GET['date_from'];
        }
        if (!empty($_GET['date_to'])) {
            $where[] = 'i.invoice_date <= :date_to';
            $params['date_to'] = $_GET['date_to'];
        }
        if (!empty($_GET['invoice_no'])) {
            $where[] = 'i.invoice_no LIKE :invoice_no';
            $params['invoice_no'] = '%' . $_GET['invoice_no'] . '%';
        }
        if (!empty($_GET['einvoice_status'])) {
            $where[] = 'i.einvoice_status = :einvoice_status';
            $params['einvoice_status'] = $_GET['einvoice_status'];
        }
        if (!empty($_GET['eway_bill_status'])) {
            $where[] = 'i.eway_bill_status = :eway_bill_status';
            $params['eway_bill_status'] = $_GET['eway_bill_status'];
        }

        $sql = 'SELECT i.id, i.invoice_no, i.invoice_date, i.grand_total, i.customer_id,
                       i.einvoice_status, i.eway_bill_status, i.irn, i.eway_bill_no,
                       c.ledger_name AS customer_name, c.gstin AS customer_gstin, c.pincode AS customer_pincode,
                       b.gstin AS seller_gstin, b.branch_name AS shop_name
                FROM invoices i
                LEFT JOIN customers c ON c.id = i.customer_id
                JOIN branches b ON b.id = i.branch_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY i.id DESC LIMIT 500';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            $customer = $row['customer_id'] ? ['gstin' => $row['customer_gstin']] : null;
            $invoiceLike = ['status' => 'completed', 'bill_type' => 'gst', 'einvoice_status' => $row['einvoice_status'], 'eway_bill_status' => $row['eway_bill_status'], 'grand_total' => $row['grand_total']];
            $eligibility = new \App\Services\GstEligibilityService();
            $row['einvoice_eligible'] = $eligibility->checkEinvoiceEligibility($invoiceLike, $customer)['eligible'];
            $row['eway_eligible'] = $eligibility->checkEwayBillEligibility($invoiceLike, $customer)['eligible'];
        }

        Response::json($rows);
    }

    // -----------------------------------------------------------------
    // E-Invoice
    // -----------------------------------------------------------------

    public function validateEinvoice(): void
    {
        $claims = $this->authorize();
        $branchId = $this->resolveBranchId($claims);
        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $ids = array_map('intval', $body['invoice_ids'] ?? []);
        $result = (new GstExportService($this->pdo))->validateBatch($ids, 'einvoice', $branchId);
        Response::json(['per_invoice' => $result['per_invoice'], 'valid_count' => count($result['valid_json']), 'invalid_count' => count($ids) - count($result['valid_json'])]);
    }

    public function exportEinvoice(): void
    {
        $claims = $this->authorize();
        $branchId = $this->resolveBranchId($claims);
        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $ids = array_map('intval', $body['invoice_ids'] ?? []);
        if ($ids === []) {
            Response::error('Select at least one invoice to export.', 422);
        }
        $result = (new GstExportService($this->pdo))->export($ids, 'einvoice', $branchId, (int) $claims['sub']);
        Response::json($result, $result['summary']['success_count'] > 0 ? 201 : 422);
    }

    public function previewEinvoice(string $id): void
    {
        $claims = $this->authorize();
        $branchId = $this->resolveBranchId($claims);
        $result = (new GstExportService($this->pdo))->previewOne((int) $id, 'einvoice', $branchId);
        Response::json($result);
    }

    public function importEinvoice(): void
    {
        $claims = $this->authorize();
        $branchId = $this->resolveBranchId($claims);
        [$path, $ext, $name] = $this->requireUploadedFile();
        try {
            $result = (new GstEInvoiceResponseImportService($this->pdo))->import($path, $ext, $branchId, (int) $claims['sub'], $name);
        } catch (\Throwable $e) {
            Response::error($e->getMessage() ?: 'Could not read that file.', 422);
        }
        Response::json($result);
    }

    // -----------------------------------------------------------------
    // E-Way Bill
    // -----------------------------------------------------------------

    public function validateEwaybill(): void
    {
        $claims = $this->authorize();
        $branchId = $this->resolveBranchId($claims);
        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $ids = array_map('intval', $body['invoice_ids'] ?? []);
        $result = (new GstExportService($this->pdo))->validateBatch($ids, 'ewaybill', $branchId);
        Response::json(['per_invoice' => $result['per_invoice'], 'valid_count' => count($result['valid_json']), 'invalid_count' => count($ids) - count($result['valid_json'])]);
    }

    public function exportEwaybill(): void
    {
        $claims = $this->authorize();
        $branchId = $this->resolveBranchId($claims);
        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $ids = array_map('intval', $body['invoice_ids'] ?? []);
        if ($ids === []) {
            Response::error('Select at least one invoice to export.', 422);
        }
        $result = (new GstExportService($this->pdo))->export($ids, 'ewaybill', $branchId, (int) $claims['sub']);
        Response::json($result, $result['summary']['success_count'] > 0 ? 201 : 422);
    }

    public function previewEwaybill(string $id): void
    {
        $claims = $this->authorize();
        $branchId = $this->resolveBranchId($claims);
        $result = (new GstExportService($this->pdo))->previewOne((int) $id, 'ewaybill', $branchId);
        Response::json($result);
    }

    public function importEwaybill(): void
    {
        $claims = $this->authorize();
        $branchId = $this->resolveBranchId($claims);
        [$path, $ext, $name] = $this->requireUploadedFile();
        try {
            $result = (new GstEWayBillResponseImportService($this->pdo))->import($path, $ext, $branchId, (int) $claims['sub'], $name);
        } catch (\Throwable $e) {
            Response::error($e->getMessage() ?: 'Could not read that file.', 422);
        }
        Response::json($result);
    }

    // -----------------------------------------------------------------
    // History + downloads
    // -----------------------------------------------------------------

    public function exportHistory(): void
    {
        $claims = $this->authorize();
        $branchId = $this->resolveBranchId($claims);
        $where = ['shop_id = :branch_id'];
        $params = ['branch_id' => $branchId];
        if (!empty($_GET['export_type'])) {
            $where[] = 'export_type = :export_type';
            $params['export_type'] = $_GET['export_type'];
        }
        $stmt = $this->pdo->prepare('SELECT l.*, u.name AS created_by_name FROM gst_json_export_logs l LEFT JOIN users u ON u.id = l.created_by WHERE ' . implode(' AND ', $where) . ' ORDER BY l.id DESC LIMIT 200');
        $stmt->execute($params);
        Response::json($stmt->fetchAll());
    }

    public function downloadExport(string $id): void
    {
        $claims = $this->authorize();
        $branchId = $this->resolveBranchId($claims);
        $stmt = $this->pdo->prepare('SELECT * FROM gst_json_export_logs WHERE id = :id AND shop_id = :branch_id');
        $stmt->execute(['id' => (int) $id, 'branch_id' => $branchId]);
        $log = $stmt->fetch();
        if (!$log || !is_file($log['file_path'])) {
            Response::error('Export file not found', 404);
        }
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="' . $log['file_name'] . '"');
        header('Cache-Control: no-store');
        readfile($log['file_path']);
        exit;
    }

    public function importHistory(): void
    {
        $claims = $this->authorize();
        $branchId = $this->resolveBranchId($claims);
        $where = ['shop_id = :branch_id'];
        $params = ['branch_id' => $branchId];
        if (!empty($_GET['import_type'])) {
            $where[] = 'import_type = :import_type';
            $params['import_type'] = $_GET['import_type'];
        }
        $stmt = $this->pdo->prepare('SELECT l.*, u.name AS created_by_name FROM gst_response_import_logs l LEFT JOIN users u ON u.id = l.created_by WHERE ' . implode(' AND ', $where) . ' ORDER BY l.id DESC LIMIT 200');
        $stmt->execute($params);
        Response::json($stmt->fetchAll());
    }

    public function importErrorReport(string $id): void
    {
        $claims = $this->authorize();
        $branchId = $this->resolveBranchId($claims);
        $stmt = $this->pdo->prepare('SELECT * FROM gst_response_import_logs WHERE id = :id AND shop_id = :branch_id');
        $stmt->execute(['id' => (int) $id, 'branch_id' => $branchId]);
        $log = $stmt->fetch();
        if (!$log) {
            Response::error('Import log not found', 404);
        }
        $rows = json_decode((string) $log['error_report'], true) ?: [];

        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="' . pathinfo($log['file_name'], PATHINFO_FILENAME) . '_errors.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['Row', 'Result', 'Invoice No', 'Reason']);
        foreach ($rows as $r) {
            fputcsv($out, [$r['row'] ?? '', $r['result'] ?? '', $r['invoice_no'] ?? '', $r['reason'] ?? implode('; ', $r['errors'] ?? [])]);
        }
        fclose($out);
        exit;
    }

    // -----------------------------------------------------------------

    /** @return array{0:string,1:string,2:string} [tmp_path, extension, original_name] */
    private function requireUploadedFile(): array
    {
        if (empty($_FILES['file']['tmp_name'])) {
            Response::error('No file uploaded (expected multipart field "file")', 422);
        }
        $file = $_FILES['file'];
        if ($file['size'] > self::MAX_IMPORT_BYTES) {
            Response::error('File must be under 5 MB', 422);
        }
        $ext = strtolower((string) pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_IMPORT_EXT, true)) {
            Response::error('Only .json, .xlsx or .csv files are accepted', 422);
        }
        return [$file['tmp_name'], $ext, $file['name']];
    }
}
