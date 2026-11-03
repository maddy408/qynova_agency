<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Imports the official GST portal's bulk e-invoice RESULT file back into
 * the POS. Confirmed from the portal's own documentation during planning:
 * the bulk e-invoice tool's result is downloaded as an EXCEL file (IRN/
 * AckNo/AckDt/QRCode columns appended to the uploaded rows) — not JSON —
 * so this reads both .xlsx/.csv (via PhpOffice\PhpSpreadsheet, already a
 * dependency, same pattern as ItemController's catalog import) and .json
 * (for a GSP/sandbox-shaped test response).
 *
 * Mapping priority is Seller GSTIN -> Document Number -> Document Date ->
 * Document Type (never invoice number alone — two shops can share one).
 * Every row is classified and reported; nothing is silently dropped. An
 * existing *different* valid IRN is never overwritten.
 */
class GstEInvoiceResponseImportService
{
    public function __construct(private PDO $pdo)
    {
    }

    /** @return array{total:int, success:int, failed:int, duplicate:int, rows:array, status:string} */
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
                $rowNum = $i + 2; // header is row 1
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
             VALUES (:shop_id, \'einvoice\', :file_name, :total, :success, :failed, :duplicate, :status, :error_report, :created_by)'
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
                    . 'The response file must carry the original Seller GSTIN, Document Number and Document Date for each row — the same columns the government portal\'s own bulk result file echoes back from what you uploaded (or, for a raw API-style JSON response, nested DocDtls.No/DocDtls.Dt/SellerDtls.Gstin). '
                    . 'A response that only contains Irn/AckNo/Status with no invoice reference cannot be mapped safely.',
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
        $irn = trim((string) ($record['irn'] ?? ''));
        $errorMessage = trim((string) ($record['error_message'] ?? ''));
        $isFailure = $errorMessage !== '' || in_array($status, ['0', 'fail', 'failed', 'error'], true) || $irn === '';

        if ($isFailure) {
            if (($invoice['einvoice_status'] ?? null) === 'generated') {
                // Never let a failed/blank response row blank out an existing valid IRN.
                return ['result' => 'duplicate', 'reason' => 'Invoice already has a valid IRN — this failed/blank response row was ignored, not applied.', 'invoice_id' => (int) $invoice['id'], 'invoice_no' => $invoice['invoice_no'], 'record' => $record];
            }
            $stmt = $this->pdo->prepare("UPDATE invoices SET einvoice_status = 'failed', einvoice_error = :err WHERE id = :id");
            $stmt->execute(['err' => substr($errorMessage !== '' ? $errorMessage : 'Provider reported failure for this row.', 0, 500), 'id' => $invoice['id']]);
            return ['result' => 'failed', 'reason' => $errorMessage !== '' ? $errorMessage : 'Provider reported failure for this row.', 'invoice_id' => (int) $invoice['id'], 'invoice_no' => $invoice['invoice_no'], 'record' => $record];
        }

        if (($invoice['einvoice_status'] ?? null) === 'generated' && (string) $invoice['irn'] !== $irn) {
            return ['result' => 'duplicate', 'reason' => "Invoice already has a different valid IRN ({$invoice['irn']}) — this row's IRN ({$irn}) was not applied.", 'invoice_id' => (int) $invoice['id'], 'invoice_no' => $invoice['invoice_no'], 'record' => $record];
        }
        if (($invoice['einvoice_status'] ?? null) === 'generated' && (string) $invoice['irn'] === $irn) {
            return ['result' => 'duplicate', 'reason' => 'This exact IRN was already imported for this invoice — row skipped, nothing changed.', 'invoice_id' => (int) $invoice['id'], 'invoice_no' => $invoice['invoice_no'], 'record' => $record];
        }

        // A real IRN must be globally unique — guard against this response
        // row's IRN already belonging to a different invoice (corrupt/
        // mismatched file) before writing it.
        $dupStmt = $this->pdo->prepare('SELECT id, invoice_no FROM invoices WHERE irn = :irn AND id <> :id');
        $dupStmt->execute(['irn' => $irn, 'id' => $invoice['id']]);
        if ($dup = $dupStmt->fetch()) {
            return ['result' => 'failed', 'reason' => "IRN {$irn} is already recorded against a different invoice (#{$dup['invoice_no']}) — not applied to avoid a duplicate IRN.", 'invoice_id' => (int) $invoice['id'], 'invoice_no' => $invoice['invoice_no'], 'record' => $record];
        }

        $ackDate = $this->normalizeDate($record['ack_date'] ?? null);
        $stmt = $this->pdo->prepare(
            "UPDATE invoices SET einvoice_status = 'generated', irn = :irn, ack_no = :ack_no, ack_date = :ack_date,
                einvoice_qr_code = :qr, einvoice_signed_invoice = :signed, einvoice_error = NULL
             WHERE id = :id"
        );
        $stmt->execute([
            'irn' => $irn,
            'ack_no' => trim((string) ($record['ack_no'] ?? '')) ?: null,
            'ack_date' => $ackDate,
            'qr' => trim((string) ($record['qr_code'] ?? '')) ?: null,
            'signed' => trim((string) ($record['signed_invoice'] ?? '')) ?: null,
            'id' => $invoice['id'],
        ]);

        return ['result' => 'success', 'invoice_id' => (int) $invoice['id'], 'invoice_no' => $invoice['invoice_no'], 'irn' => $irn];
    }

    private function normalizeDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            // Excel serial date.
            try {
                return \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } catch (\Throwable) {
                return null;
            }
        }
        $value = trim((string) $value);
        foreach (['d/m/Y', 'Y-m-d', 'd-m-Y', 'm/d/Y'] as $fmt) {
            $dt = \DateTime::createFromFormat($fmt, $value);
            if ($dt !== false) {
                return $dt->format('Y-m-d');
            }
        }
        $ts = strtotime($value);
        return $ts ? date('Y-m-d', $ts) : null;
    }

    /** @return array<int,array<string,mixed>> normalized flat records (canonical keys: seller_gstin, doc_no, doc_date, doc_type, irn, ack_no, ack_date, qr_code, signed_invoice, status, error_message) */
    private function readRecords(string $filePath, string $mimeOrExt): array
    {
        $isJson = str_contains($mimeOrExt, 'json') || str_ends_with(strtolower($filePath), '.json');
        if ($isJson) {
            $decoded = json_decode((string) file_get_contents($filePath), true);
            if (!is_array($decoded)) {
                throw new \RuntimeException('That file is not valid JSON.');
            }
            foreach (['rows', 'data', 'Data', 'results', 'Results', 'response', 'Response', 'invoices', 'Invoices', 'list', 'List'] as $wrapperKey) {
                if (isset($decoded[$wrapperKey]) && is_array($decoded[$wrapperKey])) {
                    $decoded = $decoded[$wrapperKey];
                    break;
                }
            }
            $rows = (!is_array($decoded) || ($decoded !== [] && !is_array(reset($decoded)))) ? [$decoded] : $decoded;
            return array_map(fn ($r) => $this->normalizeRecordKeys($this->flattenNestedSchema(is_array($r) ? $r : [])), array_values($rows));
        }

        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getActiveSheet();
        $rows = $sheet->toArray(null, true, true, false);
        $rawHeader = array_map(fn ($h) => trim((string) $h), array_shift($rows) ?? []);
        $header = array_map(fn ($h) => $this->canonicalHeaderKey($h), $rawHeader);

        $out = [];
        foreach ($rows as $row) {
            if (empty(array_filter($row, fn ($v) => $v !== null && $v !== ''))) {
                continue; // skip blank rows
            }
            $record = array_combine($header, array_pad($row, count($header), null));
            unset($record['']);
            $out[] = $record;
        }
        return $out;
    }

    /** Case/spacing-insensitive header matching, mirroring ItemController's import-header normalization. */
    private function canonicalHeaderKey(string $rawHeader): string
    {
        $key = strtolower(preg_replace('/[^a-z0-9]+/i', '', $rawHeader) ?? '');
        $map = [
            'sellergstin' => 'seller_gstin', 'gstinofsupplier' => 'seller_gstin', 'suppliergstin' => 'seller_gstin', 'fromgstin' => 'seller_gstin',
            'supplierdtlsgstin' => 'seller_gstin', 'selldtlsgstin' => 'seller_gstin',
            'docno' => 'doc_no', 'documentno' => 'doc_no', 'documentnumber' => 'doc_no', 'invoiceno' => 'doc_no', 'invoicenumber' => 'doc_no',
            'billno' => 'doc_no', 'invno' => 'doc_no', 'docdtlsno' => 'doc_no', 'no' => 'doc_no',
            'docdt' => 'doc_date', 'docdate' => 'doc_date', 'documentdate' => 'doc_date', 'invoicedate' => 'doc_date', 'docdtlsdt' => 'doc_date', 'dt' => 'doc_date',
            'doctyp' => 'doc_type', 'doctype' => 'doc_type', 'documenttype' => 'doc_type', 'docdtlstyp' => 'doc_type', 'typ' => 'doc_type',
            'irn' => 'irn', 'irnno' => 'irn',
            'ackno' => 'ack_no', 'acknowledgementnumber' => 'ack_no', 'acknowledgementno' => 'ack_no',
            'ackdt' => 'ack_date', 'ackdate' => 'ack_date', 'acknowledgementdate' => 'ack_date',
            'qrcode' => 'qr_code', 'signedqrcode' => 'qr_code',
            'signedinvoice' => 'signed_invoice',
            'status' => 'status', 'ackstatus' => 'status',
            'errormessage' => 'error_message', 'errordetails' => 'error_message', 'error' => 'error_message', 'remarks' => 'error_message', 'errordtls' => 'error_message',
            // E-Way Bill fields pass through untouched for the sibling importer.
            'ewbno' => 'eway_bill_no', 'ewaybillno' => 'eway_bill_no',
            'ewbdt' => 'eway_bill_date', 'ewaybilldate' => 'eway_bill_date',
            'ewbvalidtill' => 'eway_bill_valid_until', 'validupto' => 'eway_bill_valid_until', 'eway bill validuntil' => 'eway_bill_valid_until',
        ];
        return $map[$key] ?? $key;
    }

    /**
     * The official e-invoice request/response schema nests seller/document
     * details under SellerDtls/DocDtls objects (confirmed from NIC's own
     * published schema). Some GSP/sandbox responses echo these back
     * unchanged alongside the flat Irn/AckNo/AckDt/SignedQRCode/Status
     * fields — flatten them into the same canonical keys the rest of this
     * importer expects, so a raw API-shaped JSON response maps exactly like
     * a portal Excel result does. A response that genuinely has none of
     * this (no seller/doc reference at all) is left as-is and reported as
     * "missing reference", never guessed.
     */
    private function flattenNestedSchema(array $record): array
    {
        $docDtls = $record['DocDtls'] ?? $record['docDtls'] ?? null;
        if (is_array($docDtls)) {
            $record['doc_no'] ??= $docDtls['No'] ?? $docDtls['no'] ?? null;
            $record['doc_date'] ??= $docDtls['Dt'] ?? $docDtls['dt'] ?? null;
            $record['doc_type'] ??= $docDtls['Typ'] ?? $docDtls['typ'] ?? null;
        }
        $sellerDtls = $record['SellerDtls'] ?? $record['sellerDtls'] ?? null;
        if (is_array($sellerDtls)) {
            $record['seller_gstin'] ??= $sellerDtls['Gstin'] ?? $sellerDtls['gstin'] ?? null;
        }
        return $record;
    }

    private function normalizeRecordKeys(array $record): array
    {
        $out = [];
        foreach ($record as $k => $v) {
            if (in_array($k, ['DocDtls', 'docDtls', 'SellerDtls', 'sellerDtls', 'BuyerDtls', 'buyerDtls'], true)) {
                continue; // already flattened by flattenNestedSchema
            }
            $out[$this->canonicalHeaderKey((string) $k)] = $v;
        }
        return $out;
    }
}
