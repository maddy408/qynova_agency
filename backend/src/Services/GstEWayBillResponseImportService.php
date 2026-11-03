<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Imports the official E-Way Bill portal's bulk generation RESULT file.
 * Same mapping priority as the e-invoice importer — Seller GSTIN ->
 * Document Number -> Document Date -> Document Type — and the same
 * safety rules: every row classified and reported, an existing valid
 * E-Way Bill number is never overwritten, one DB transaction per import.
 */
class GstEWayBillResponseImportService
{
    public function __construct(private PDO $pdo)
    {
    }

    public function import(string $filePath, string $mimeOrExt, int $branchId, int $userId, string $fileName): array
    {
        $records = $this->readRecords($filePath, $mimeOrExt);
        if ($records === []) {
            throw new \RuntimeException('This file has no records in it — nothing to import. If you exported this from this POS and it came back empty, none of the invoices you selected were actually eligible (check the per-invoice reasons from Validate/Export first).');
        }

        $rowsReport = [];
        $success = 0;
        $failed = 0;
        $duplicate = 0;

        $this->pdo->beginTransaction();
        try {
            foreach ($records as $i => $record) {
                $rowNum = $i + 2;
                $outcome = $this->applyRecord($record, $branchId);
                $rowsReport[] = ['row' => $rowNum] + $outcome;
                match ($outcome['result']) {
                    'success' => $success++,
                    'duplicate' => $duplicate++,
                    default => $failed++,
                };
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $total = count($records);
        $status = $failed === 0 ? 'success' : ($success === 0 && $duplicate === 0 ? 'failed' : 'partial');

        $stmt = $this->pdo->prepare(
            'INSERT INTO gst_response_import_logs
                (shop_id, import_type, file_name, total_records, success_count, failed_count, duplicate_count, import_status, error_report, created_by)
             VALUES (:shop_id, \'ewaybill\', :file_name, :total, :success, :failed, :duplicate, :status, :error_report, :created_by)'
        );
        $stmt->execute([
            'shop_id' => $branchId,
            'file_name' => $fileName,
            'total' => $total,
            'success' => $success,
            'failed' => $failed,
            'duplicate' => $duplicate,
            'status' => $status,
            'error_report' => json_encode(array_values(array_filter($rowsReport, fn ($r) => $r['result'] !== 'success'))),
            'created_by' => $userId,
        ]);

        return ['total' => $total, 'success' => $success, 'failed' => $failed, 'duplicate' => $duplicate, 'rows' => $rowsReport, 'status' => $status, 'log_id' => (int) $this->pdo->lastInsertId()];
    }

    private function applyRecord(array $record, int $branchId): array
    {
        $sellerGstin = strtoupper(trim((string) ($record['seller_gstin'] ?? '')));
        $docNo = trim((string) ($record['doc_no'] ?? ''));
        $docDate = $this->normalizeDate($record['doc_date'] ?? null);
        $docType = trim((string) ($record['doc_type'] ?? 'INV'));

        if ($sellerGstin === '' || $docNo === '' || $docDate === null) {
            $missing = array_filter([
                $sellerGstin === '' ? 'Seller GSTIN' : null,
                $docNo === '' ? 'Document Number' : null,
                $docDate === null ? 'Document Date' : null,
            ]);
            $foundKeys = implode(', ', array_keys(array_filter($record, fn ($v) => $v !== null && $v !== '')));
            return [
                'result' => 'missing_reference',
                'reason' => 'Row is missing ' . implode(', ', $missing) . " — cannot map to an invoice. This row only has: {$foundKeys}. "
                    . 'The response file must carry the original Seller GSTIN (fromGstin), Document Number (docNo) and Document Date (docDate) for each row — the same fields the E-Way Bill portal\'s own bulk result echoes back from what you uploaded.',
                'record' => $record,
            ];
        }
        if ($docType !== '' && strcasecmp($docType, 'INV') !== 0) {
            return ['result' => 'missing_reference', 'reason' => "Document type \"{$docType}\" does not match this app's invoices (always type INV).", 'record' => $record];
        }

        $stmt = $this->pdo->prepare(
            'SELECT i.* FROM invoices i
             JOIN branches b ON b.id = i.branch_id
             WHERE b.id = :branch_id AND UPPER(b.gstin) = :seller_gstin AND i.invoice_no = :doc_no AND i.invoice_date = :doc_date
             LIMIT 1'
        );
        $stmt->execute(['branch_id' => $branchId, 'seller_gstin' => $sellerGstin, 'doc_no' => $docNo, 'doc_date' => $docDate]);
        $invoice = $stmt->fetch();

        if (!$invoice) {
            return ['result' => 'missing_reference', 'reason' => "No invoice found in this shop matching Seller GSTIN {$sellerGstin}, Document No {$docNo}, Date {$docDate}.", 'record' => $record];
        }

        $status = strtolower(trim((string) ($record['status'] ?? '')));
        $ewbNo = trim((string) ($record['eway_bill_no'] ?? ''));
        $errorMessage = trim((string) ($record['error_message'] ?? ''));
        $isFailure = $errorMessage !== '' || in_array($status, ['0', 'fail', 'failed', 'error'], true) || $ewbNo === '';

        if ($isFailure) {
            if (($invoice['eway_bill_status'] ?? null) === 'generated') {
                return ['result' => 'duplicate', 'reason' => 'Invoice already has a valid E-Way Bill — this failed/blank response row was ignored, not applied.', 'invoice_id' => (int) $invoice['id'], 'invoice_no' => $invoice['invoice_no'], 'record' => $record];
            }
            $stmt = $this->pdo->prepare("UPDATE invoices SET eway_bill_status = 'failed', eway_bill_error = :err WHERE id = :id");
            $stmt->execute(['err' => substr($errorMessage !== '' ? $errorMessage : 'Provider reported failure for this row.', 0, 500), 'id' => $invoice['id']]);
            return ['result' => 'failed', 'reason' => $errorMessage !== '' ? $errorMessage : 'Provider reported failure for this row.', 'invoice_id' => (int) $invoice['id'], 'invoice_no' => $invoice['invoice_no'], 'record' => $record];
        }

        if (($invoice['eway_bill_status'] ?? null) === 'generated' && (string) $invoice['eway_bill_no'] !== $ewbNo) {
            return ['result' => 'duplicate', 'reason' => "Invoice already has a different valid E-Way Bill number ({$invoice['eway_bill_no']}) — this row's number ({$ewbNo}) was not applied.", 'invoice_id' => (int) $invoice['id'], 'invoice_no' => $invoice['invoice_no'], 'record' => $record];
        }
        if (($invoice['eway_bill_status'] ?? null) === 'generated' && (string) $invoice['eway_bill_no'] === $ewbNo) {
            return ['result' => 'duplicate', 'reason' => 'This exact E-Way Bill number was already imported for this invoice — row skipped, nothing changed.', 'invoice_id' => (int) $invoice['id'], 'invoice_no' => $invoice['invoice_no'], 'record' => $record];
        }

        $dupStmt = $this->pdo->prepare('SELECT id, invoice_no FROM invoices WHERE eway_bill_no = :no AND id <> :id');
        $dupStmt->execute(['no' => $ewbNo, 'id' => $invoice['id']]);
        if ($dup = $dupStmt->fetch()) {
            return ['result' => 'failed', 'reason' => "E-Way Bill number {$ewbNo} is already recorded against a different invoice (#{$dup['invoice_no']}) — not applied to avoid a duplicate.", 'invoice_id' => (int) $invoice['id'], 'invoice_no' => $invoice['invoice_no'], 'record' => $record];
        }

        $ewbDate = $this->normalizeDateTime($record['eway_bill_date'] ?? null);
        $validUntil = $this->normalizeDateTime($record['eway_bill_valid_until'] ?? null);
        $stmt = $this->pdo->prepare(
            "UPDATE invoices SET eway_bill_status = 'generated', eway_bill_no = :no, eway_bill_date = :date,
                eway_bill_valid_until = :valid, eway_bill_error = NULL
             WHERE id = :id"
        );
        $stmt->execute(['no' => $ewbNo, 'date' => $ewbDate, 'valid' => $validUntil, 'id' => $invoice['id']]);

        return ['result' => 'success', 'invoice_id' => (int) $invoice['id'], 'invoice_no' => $invoice['invoice_no'], 'eway_bill_no' => $ewbNo];
    }

    private function normalizeDate(mixed $value): ?string
    {
        $dt = $this->normalizeDateTime($value);
        return $dt !== null ? substr($dt, 0, 10) : null;
    }

    private function normalizeDateTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            try {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $value)->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                return null;
            }
        }
        $value = trim((string) $value);
        foreach (['d/m/Y H:i:s', 'd/m/Y', 'Y-m-d H:i:s', 'Y-m-d', 'd-m-Y', 'm/d/Y'] as $fmt) {
            $dt = \DateTime::createFromFormat($fmt, $value);
            if ($dt !== false) {
                return $dt->format('Y-m-d H:i:s');
            }
        }
        $ts = strtotime($value);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }

    private function readRecords(string $filePath, string $mimeOrExt): array
    {
        $isJson = str_contains($mimeOrExt, 'json') || str_ends_with(strtolower($filePath), '.json');
        if ($isJson) {
            $decoded = json_decode((string) file_get_contents($filePath), true);
            if (!is_array($decoded)) {
                throw new \RuntimeException('That file is not valid JSON.');
            }
            foreach (['rows', 'data', 'Data', 'results', 'Results', 'response', 'Response', 'validEwbRequest', 'bulkEWB', 'list', 'List'] as $wrapperKey) {
                if (isset($decoded[$wrapperKey]) && is_array($decoded[$wrapperKey])) {
                    $decoded = $decoded[$wrapperKey];
                    break;
                }
            }
            $rows = (!is_array($decoded) || ($decoded !== [] && !is_array(reset($decoded)))) ? [$decoded] : $decoded;
            return array_map(fn ($r) => $this->normalizeRecordKeys(is_array($r) ? $r : []), array_values($rows));
        }

        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getActiveSheet();
        $rows = $sheet->toArray(null, true, true, false);
        $rawHeader = array_map(fn ($h) => trim((string) $h), array_shift($rows) ?? []);
        $header = array_map(fn ($h) => $this->canonicalHeaderKey($h), $rawHeader);

        $out = [];
        foreach ($rows as $row) {
            if (empty(array_filter($row, fn ($v) => $v !== null && $v !== ''))) {
                continue;
            }
            $record = array_combine($header, array_pad($row, count($header), null));
            unset($record['']);
            $out[] = $record;
        }
        return $out;
    }

    private function canonicalHeaderKey(string $rawHeader): string
    {
        $key = strtolower(preg_replace('/[^a-z0-9]+/i', '', $rawHeader) ?? '');
        $map = [
            'sellergstin' => 'seller_gstin', 'gstinofsupplier' => 'seller_gstin', 'suppliergstin' => 'seller_gstin', 'fromgstin' => 'seller_gstin',
            'docno' => 'doc_no', 'documentno' => 'doc_no', 'documentnumber' => 'doc_no', 'invoiceno' => 'doc_no', 'invoicenumber' => 'doc_no', 'billno' => 'doc_no', 'invno' => 'doc_no',
            'docdt' => 'doc_date', 'docdate' => 'doc_date', 'documentdate' => 'doc_date', 'invoicedate' => 'doc_date',
            'doctyp' => 'doc_type', 'doctype' => 'doc_type', 'documenttype' => 'doc_type',
            'ewbno' => 'eway_bill_no', 'ewaybillno' => 'eway_bill_no', 'ewaybillnumber' => 'eway_bill_no',
            'ewbdt' => 'eway_bill_date', 'ewaybilldate' => 'eway_bill_date',
            'ewbvalidtill' => 'eway_bill_valid_until', 'validupto' => 'eway_bill_valid_until', 'validuntil' => 'eway_bill_valid_until', 'ewayvaliduntil' => 'eway_bill_valid_until',
            'status' => 'status',
            'errormessage' => 'error_message', 'errordetails' => 'error_message', 'error' => 'error_message', 'remarks' => 'error_message',
        ];
        return $map[$key] ?? $key;
    }

    private function normalizeRecordKeys(array $record): array
    {
        $out = [];
        foreach ($record as $k => $v) {
            $out[$this->canonicalHeaderKey((string) $k)] = $v;
        }
        return $out;
    }
}
