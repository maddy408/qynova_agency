<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\InvoiceModel;
use PDO;

/**
 * Real-time E-Invoice (IRN) & E-Way Bill API integration service.
 *
 * Supports:
 * - 'apisathi': API Sathi pay-per-use gateway (Adaequare GSP).
 * - 'sandbox_co_in': Sandbox.co.in REST API (Sandbox UAT & Production).
 * - 'local_simulator': Local development/demo test mode ONLY (refused when
 *   APP_ENV=production).
 */
class GstApiService
{
    public function __construct(private PDO $pdo)
    {
    }

    private function isProdApp(): bool
    {
        $config = require __DIR__ . '/../../config/config.php';
        return strtolower((string) ($config['app']['env'] ?? 'local')) === 'production';
    }

    public function getSettings(int $branchId, bool $maskSecrets = true): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM gst_api_settings WHERE branch_id = :b LIMIT 1');
        $stmt->execute(['b' => $branchId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            return [
                'branch_id' => $branchId,
                'provider' => 'none',
                'environment' => 'sandbox',
                'api_key' => '',
                'has_api_secret' => false,
                'api_secret' => '',
                'gst_username' => '',
                'has_gst_password' => false,
                'gst_password' => '',
                'auto_generate_einvoice' => 0,
                'auto_generate_ewaybill' => 0,
                'app_env' => $this->isProdApp() ? 'production' : 'local',
            ];
        }

        $hasSecret = trim((string) ($row['api_secret'] ?? '')) !== '';
        $hasPwd = trim((string) ($row['gst_password'] ?? '')) !== '';

        return [
            'branch_id' => (int) $row['branch_id'],
            'provider' => (string) $row['provider'],
            'environment' => (string) $row['environment'],
            'api_key' => (string) ($row['api_key'] ?? ''),
            'has_api_secret' => $hasSecret,
            'api_secret' => $maskSecrets ? '' : (string) ($row['api_secret'] ?? ''),
            'gst_username' => (string) ($row['gst_username'] ?? ''),
            'has_gst_password' => $hasPwd,
            'gst_password' => $maskSecrets ? '' : (string) ($row['gst_password'] ?? ''),
            'auto_generate_einvoice' => (int) $row['auto_generate_einvoice'],
            'auto_generate_ewaybill' => (int) $row['auto_generate_ewaybill'],
            'app_env' => $this->isProdApp() ? 'production' : 'local',
        ];
    }

    public function saveSettings(int $branchId, array $input): array
    {
        $provider = in_array($input['provider'] ?? '', ['none', 'sandbox_co_in', 'apisathi', 'local_simulator'], true)
            ? (string) $input['provider']
            : 'none';
        if ($provider === 'local_simulator' && $this->isProdApp()) {
            throw new \RuntimeException('Local simulator cannot be enabled in production.');
        }

        $env = in_array($input['environment'] ?? '', ['sandbox', 'production'], true)
            ? (string) $input['environment']
            : 'sandbox';

        $current = $this->getSettings($branchId, false);
        $apiKey = array_key_exists('api_key', $input) ? trim((string) $input['api_key']) : $current['api_key'];
        $apiSecret = isset($input['api_secret']) && trim((string) $input['api_secret']) !== ''
            ? trim((string) $input['api_secret'])
            : $current['api_secret'];
        $gstUser = array_key_exists('gst_username', $input) ? trim((string) $input['gst_username']) : $current['gst_username'];
        $gstPass = isset($input['gst_password']) && trim((string) $input['gst_password']) !== ''
            ? trim((string) $input['gst_password'])
            : $current['gst_password'];

        $autoEinv = !empty($input['auto_generate_einvoice']) ? 1 : 0;
        $autoEwb = !empty($input['auto_generate_ewaybill']) ? 1 : 0;

        $stmt = $this->pdo->prepare(
            'INSERT INTO gst_api_settings
                (branch_id, provider, environment, api_key, api_secret, gst_username, gst_password, auto_generate_einvoice, auto_generate_ewaybill)
             VALUES
                (:branch_id, :provider, :env, :api_key, :api_secret, :gst_user, :gst_pass, :auto_einv, :auto_ewb)
             ON DUPLICATE KEY UPDATE
                provider = VALUES(provider),
                environment = VALUES(environment),
                api_key = VALUES(api_key),
                api_secret = VALUES(api_secret),
                gst_username = VALUES(gst_username),
                gst_password = VALUES(gst_password),
                auto_generate_einvoice = VALUES(auto_generate_einvoice),
                auto_generate_ewaybill = VALUES(auto_generate_ewaybill)'
        );
        $stmt->execute([
            'branch_id' => $branchId,
            'provider' => $provider,
            'env' => $env,
            'api_key' => $apiKey !== '' ? $apiKey : null,
            'api_secret' => $apiSecret !== '' ? $apiSecret : null,
            'gst_user' => $gstUser !== '' ? $gstUser : null,
            'gst_pass' => $gstPass !== '' ? $gstPass : null,
            'auto_einv' => $autoEinv,
            'auto_ewb' => $autoEwb,
        ]);

        return $this->getSettings($branchId, true);
    }

    /** @return array{invoice: array, customer: ?array, branch: array, uqcMap: array<int,string>} */
    private function loadInvoiceContext(int $invoiceId, int $branchId): array
    {
        $invoice = (new InvoiceModel($this->pdo))->find($invoiceId);
        if (!$invoice || (int) $invoice['branch_id'] !== $branchId) {
            throw new \RuntimeException('Invoice not found in this branch.');
        }

        $customer = null;
        if (!empty($invoice['customer_id'])) {
            $cStmt = $this->pdo->prepare('SELECT c.*, ci.name AS city_name FROM customers c LEFT JOIN cities ci ON ci.id = c.city_id WHERE c.id = :id');
            $cStmt->execute(['id' => (int) $invoice['customer_id']]);
            $customer = $cStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        $bStmt = $this->pdo->prepare('SELECT * FROM branches WHERE id = :id');
        $bStmt->execute(['id' => $branchId]);
        $branch = $bStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        $uqcMap = [];
        foreach ($this->pdo->query('SELECT id, uqc_code FROM stock_units')->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $uqcMap[(int) $u['id']] = (string) ($u['uqc_code'] ?? '');
        }

        return compact('invoice', 'customer', 'branch', 'uqcMap');
    }

    public function generateEinvoice(int $invoiceId, int $branchId): array
    {
        $settings = $this->getSettings($branchId, false);
        if ($settings['provider'] === 'none') {
            throw new \RuntimeException('GST API is not configured. Go to Settings > General > GST API Setup to enable Sandbox or Live API.');
        }

        $ctx = $this->loadInvoiceContext($invoiceId, $branchId);
        ['invoice' => $invoice, 'customer' => $customer, 'branch' => $branch, 'uqcMap' => $uqcMap] = $ctx;

        $eligibility = (new GstEligibilityService())->checkEinvoiceEligibility($invoice, $customer);
        if (!$eligibility['eligible']) {
            $msg = implode(' ', $eligibility['reasons']);
            $this->recordFailure($invoiceId, 'einvoice', $msg);
            throw new \RuntimeException($msg);
        }

        $builder = new GstEInvoiceJsonBuilder();
        $valErrors = $builder->validate($invoice, $customer, $branch, $uqcMap);
        if (!empty($valErrors)) {
            $msg = implode(' ', $valErrors);
            $this->recordFailure($invoiceId, 'einvoice', $msg);
            throw new \RuntimeException($msg);
        }

        $payload = $builder->build($invoice, $customer, $branch, $uqcMap);

        if ($settings['provider'] === 'local_simulator') {
            if ($this->isProdApp()) {
                throw new \RuntimeException('Local simulator is disabled in production.');
            }
            $hash = hash('sha256', ($branch['gstin'] ?? '') . '|' . $invoice['invoice_no'] . '|' . $invoice['grand_total']);
            $irn = 'SANDBOX-SIM-' . substr($hash, 0, 52);
            $ackNo = 'SIM-' . date('YmdHis');
            $ackDate = date('Y-m-d H:i:s');
            $qrPayload = json_encode([
                'SellerGstin' => $branch['gstin'],
                'BuyerGstin' => $customer['gstin'],
                'DocNo' => $invoice['invoice_no'],
                'DocDt' => date('d/m/Y', strtotime((string) $invoice['invoice_date'])),
                'TotInvVal' => (float) $invoice['grand_total'],
                'Irn' => $irn,
                'Mode' => 'SANDBOX_SIMULATION',
            ], JSON_UNESCAPED_SLASHES);

            $stmt = $this->pdo->prepare(
                "UPDATE invoices SET
                    irn = :irn,
                    ack_no = :ack_no,
                    ack_date = :ack_date,
                    einvoice_status = 'generated',
                    einvoice_qr_code = :qr,
                    einvoice_raw_response = :raw,
                    einvoice_error = NULL
                 WHERE id = :id"
            );
            $stmt->execute([
                'irn' => $irn,
                'ack_no' => $ackNo,
                'ack_date' => $ackDate,
                'qr' => $qrPayload,
                'raw' => json_encode(['simulated' => true, 'payload' => $payload]),
                'id' => $invoiceId,
            ]);

            return [
                'invoice' => (new InvoiceModel($this->pdo))->find($invoiceId),
                'is_simulation' => true,
            ];
        }

        $sellerGstin = strtoupper(trim((string) ($branch['gstin'] ?? '')));

        if ($settings['provider'] === 'apisathi') {
            $idempKey = 'einv-' . $invoiceId . '-' . substr(hash('sha256', (string) json_encode($payload)), 0, 16);
            try {
                $resp = $this->apiSathiPost('einvoice-generate-irn-v1', $settings, $sellerGstin, $payload, $idempKey);
            } catch (\Throwable $e) {
                $this->recordFailure($invoiceId, 'einvoice', $e->getMessage());
                throw new \RuntimeException($e->getMessage());
            }

            $data = $resp['data']['result'] ?? $resp['data']['Data'] ?? $resp['data']['data'] ?? $resp['data'] ?? [];
            if (($resp['success'] ?? false) === true && isset($data['note']) && empty($data['Irn']) && empty($data['irn'])) {
                throw new \RuntimeException(
                    'API Sathi TEST key verified (HTTP 200 OK): test_ keys only echo connectivity ("' . $data['note'] . '") without generating sample IRN/QR. Top up apisathi.in wallet and switch to your live_ key + Govt Portal GSP password for real IRN & QR.'
                );
            }
            if (($resp['success'] ?? true) === false || !empty($resp['error']) || ($data['Status'] ?? null) === 0 || !empty($data['ErrorDetails']) || (empty($data['Irn']) && empty($data['irn']))) {
                $errMsg = $this->extractApiError($data['ErrorDetails'] ?? $resp['error'] ?? $resp['message'] ?? $resp);
                $this->recordFailure($invoiceId, 'einvoice', $errMsg);
                throw new \RuntimeException($errMsg);
            }
            if (empty($data['Irn']) && !empty($data['irn'])) {
                $data['Irn'] = $data['irn'];
                $data['AckNo'] = $data['AckNo'] ?? $data['ackNo'] ?? null;
                $data['AckDt'] = $data['AckDt'] ?? $data['ackDt'] ?? null;
                $data['SignedQRCode'] = $data['SignedQRCode'] ?? $data['signedQRCode'] ?? null;
            }

            $isSandbox = $settings['environment'] === 'sandbox' || str_starts_with((string) $settings['api_key'], 'test_');
            $this->saveEinvoiceResult($invoiceId, $data, $resp, $isSandbox);

            return [
                'invoice' => (new InvoiceModel($this->pdo))->find($invoiceId),
                'is_simulation' => false,
            ];
        }

        // Real Sandbox.co.in API call
        $baseUrl = $this->sandboxBaseUrl($settings['environment']);
        $token = $this->sandboxAuthenticate($baseUrl, $settings);

        if (!empty($settings['gst_username']) && !empty($settings['gst_password']) && $sellerGstin !== '') {
            $this->sandboxTaxpayerAuth($baseUrl, $token, $settings, $sellerGstin, 'einvoice');
        }

        $resp = $this->httpJson('POST', $baseUrl . '/gst/compliance/e-invoice/tax-payer/invoice', [
            'Content-Type: application/json',
            'authorization: ' . $token,
            'x-api-key: ' . $settings['api_key'],
            'x-api-version: 1.0.0',
            'x-source: primary',
            'x-user-gstin: ' . $sellerGstin,
        ], $payload);

        $data = $resp['data']['Data'] ?? $resp['data'] ?? [];
        if (($resp['data']['Status'] ?? null) === 0 || !empty($resp['data']['ErrorDetails'])) {
            $errMsg = $this->extractApiError($resp['data']['ErrorDetails'] ?? $resp);
            $this->recordFailure($invoiceId, 'einvoice', $errMsg);
            throw new \RuntimeException($errMsg);
        }

        if (empty($data['Irn'])) {
            $errMsg = $resp['message'] ?? $this->extractApiError($resp);
            $this->recordFailure($invoiceId, 'einvoice', $errMsg);
            throw new \RuntimeException($errMsg);
        }

        $this->saveEinvoiceResult($invoiceId, $data, $resp, $settings['environment'] === 'sandbox');

        return [
            'invoice' => (new InvoiceModel($this->pdo))->find($invoiceId),
            'is_simulation' => false,
        ];
    }

    public function generateEwaybill(int $invoiceId, int $branchId): array
    {
        $settings = $this->getSettings($branchId, false);
        if ($settings['provider'] === 'none') {
            throw new \RuntimeException('GST API is not configured. Go to Settings > General > GST API Setup to enable Sandbox or Live API.');
        }

        $ctx = $this->loadInvoiceContext($invoiceId, $branchId);
        ['invoice' => $invoice, 'customer' => $customer, 'branch' => $branch, 'uqcMap' => $uqcMap] = $ctx;

        $eligibility = (new GstEligibilityService())->checkEwayBillEligibility($invoice, $customer);
        if (!$eligibility['eligible']) {
            $msg = implode(' ', $eligibility['reasons']);
            $this->recordFailure($invoiceId, 'ewaybill', $msg);
            throw new \RuntimeException($msg);
        }

        $builder = new GstEWayBillJsonBuilder();
        $valErrors = $builder->validate($invoice, $customer, $branch, $uqcMap);
        if (!empty($valErrors)) {
            $msg = implode(' ', $valErrors);
            $this->recordFailure($invoiceId, 'ewaybill', $msg);
            throw new \RuntimeException($msg);
        }

        if ($settings['provider'] === 'local_simulator') {
            if ($this->isProdApp()) {
                throw new \RuntimeException('Local simulator is disabled in production.');
            }
            $ewbNo = 'SIM-EWB-' . str_pad((string) ($invoiceId % 1000000), 6, '0', STR_PAD_LEFT) . rand(100, 999);
            $now = date('Y-m-d H:i:s');
            $validTill = date('Y-m-d 23:59:00', strtotime('+1 day'));

            $this->pdo->prepare(
                "UPDATE invoices SET
                    eway_bill_no = :ewb,
                    eway_bill_date = :dt,
                    eway_bill_valid_until = :vt,
                    eway_bill_status = 'generated',
                    eway_bill_raw_response = :raw,
                    eway_bill_error = NULL
                 WHERE id = :id"
            )->execute([
                'ewb' => $ewbNo,
                'dt' => $now,
                'vt' => $validTill,
                'raw' => json_encode(['simulated' => true]),
                'id' => $invoiceId,
            ]);

            return [
                'invoice' => (new InvoiceModel($this->pdo))->find($invoiceId),
                'is_simulation' => true,
            ];
        }

        $sellerGstin = strtoupper(trim((string) ($branch['gstin'] ?? '')));

        if ($settings['provider'] === 'apisathi') {
            $hasIrn = ($invoice['einvoice_status'] ?? '') === 'generated' && !empty($invoice['irn']);
            $slug = $hasIrn ? 'einvoice-generate-ewb-by-irn-v1' : 'ewb-generate-v1';
            $apiPayload = $hasIrn
                ? $this->buildIrnEwayBillPayload($invoice)
                : $builder->build($invoice, $customer, $branch, $uqcMap);
            $idempKey = 'ewb-' . $invoiceId . '-' . substr(hash('sha256', (string) json_encode($apiPayload)), 0, 16);

            try {
                $resp = $this->apiSathiPost($slug, $settings, $sellerGstin, $apiPayload, $idempKey);
            } catch (\Throwable $e) {
                $this->recordFailure($invoiceId, 'ewaybill', $e->getMessage());
                throw new \RuntimeException($e->getMessage());
            }

            $data = $resp['data']['result'] ?? $resp['data']['Data'] ?? $resp['data']['data'] ?? $resp['data'] ?? [];
            $ewbNo = $data['EwbNo'] ?? $data['ewayBillNo'] ?? $data['eway_bill_no'] ?? null;
            if (($resp['success'] ?? false) === true && isset($data['note']) && empty($ewbNo)) {
                throw new \RuntimeException(
                    'API Sathi TEST key verified (HTTP 200 OK): test_ keys only echo connectivity ("' . $data['note'] . '") without generating sample E-Way Bill numbers. Top up apisathi.in wallet and switch to your live_ key + Govt Portal GSP password for real E-Way Bills.'
                );
            }
            if (($resp['success'] ?? true) === false || !empty($resp['error']) || ($data['Status'] ?? null) === 0 || !empty($data['ErrorDetails']) || empty($ewbNo)) {
                $errMsg = $this->extractApiError($data['ErrorDetails'] ?? $resp['error'] ?? $resp['data']['info'] ?? $resp['message'] ?? $resp);
                $this->recordFailure($invoiceId, 'ewaybill', $errMsg);
                throw new \RuntimeException($errMsg);
            }

            $isSandbox = $settings['environment'] === 'sandbox' || str_starts_with((string) $settings['api_key'], 'test_');
            $this->saveEwayBillResult($invoiceId, [
                'EwbNo' => $ewbNo,
                'EwbDt' => $data['EwbDt'] ?? $data['ewayBillDate'] ?? null,
                'EwbValidTill' => $data['EwbValidTill'] ?? $data['validUpto'] ?? null,
            ], $resp, $isSandbox);

            return [
                'invoice' => (new InvoiceModel($this->pdo))->find($invoiceId),
                'is_simulation' => false,
            ];
        }

        $baseUrl = $this->sandboxBaseUrl($settings['environment']);
        $token = $this->sandboxAuthenticate($baseUrl, $settings);

        $headers = [
            'Content-Type: application/json',
            'authorization: ' . $token,
            'x-api-key: ' . $settings['api_key'],
            'x-api-version: 1.0.0',
            'x-source: primary',
            'x-user-gstin: ' . $sellerGstin,
        ];

        if (($invoice['einvoice_status'] ?? '') === 'generated' && !empty($invoice['irn'])) {
            if (!empty($settings['gst_username']) && !empty($settings['gst_password']) && $sellerGstin !== '') {
                $this->sandboxTaxpayerAuth($baseUrl, $token, $settings, $sellerGstin, 'einvoice');
            }
            $irn = (string) $invoice['irn'];
            $payload = $this->buildIrnEwayBillPayload($invoice);

            $resp = $this->httpJson('POST', $baseUrl . '/gst/compliance/e-invoice/tax-payer/invoice/' . rawurlencode($irn) . '/e-way-bill', $headers, $payload);
        } else {
            if (!empty($settings['gst_username']) && !empty($settings['gst_password']) && $sellerGstin !== '') {
                $this->sandboxTaxpayerAuth($baseUrl, $token, $settings, $sellerGstin, 'ewaybill');
            }
            $nicPayload = $builder->build($invoice, $customer, $branch, $uqcMap);
            $payload = [
                'supply_type' => $nicPayload['supplyType'],
                'sub_supply_type' => (string) $nicPayload['subSupplyType'],
                'doc_type' => $nicPayload['docType'],
                'doc_no' => $nicPayload['docNo'],
                'doc_date' => $nicPayload['docDate'],
                'from_gstin' => $nicPayload['fromGstin'],
                'from_trd_name' => $nicPayload['fromTrdName'],
                'from_addr1' => $nicPayload['fromAddr1'],
                'from_place' => $nicPayload['fromPlace'],
                'from_pincode' => (int) $nicPayload['fromPincode'],
                'from_state_code' => (int) $nicPayload['fromStateCode'],
                'to_gstin' => $nicPayload['toGstin'],
                'to_trd_name' => $nicPayload['toTrdName'],
                'to_addr1' => $nicPayload['toAddr1'],
                'to_place' => $nicPayload['toPlace'],
                'to_pincode' => (int) $nicPayload['toPincode'],
                'to_state_code' => (int) $nicPayload['toStateCode'],
                'total_value' => $nicPayload['totalValue'],
                'cgst_value' => $nicPayload['cgstValue'],
                'sgst_value' => $nicPayload['sgstValue'],
                'igst_value' => $nicPayload['igstValue'],
                'cess_value' => $nicPayload['cessValue'],
                'tot_inv_value' => $nicPayload['totInvValue'],
                'transporter_id' => $nicPayload['transporterId'] ?? '',
                'transporter_name' => $nicPayload['transporterName'] ?? '',
                'trans_doc_no' => $nicPayload['transDocNo'] ?? '',
                'trans_doc_date' => $nicPayload['transDocDate'] ?? '',
                'trans_mode' => (string) ($nicPayload['transMode'] ?? '1'),
                'distance' => (int) ($nicPayload['transDistance'] ?? 0),
                'vehicle_no' => $nicPayload['vehicleNo'] ?? '',
                'vehicle_type' => $nicPayload['vehicleType'] ?? 'R',
                'item_list' => array_map(fn ($it) => [
                    'product_name' => $it['productName'],
                    'product_desc' => $it['productDesc'],
                    'hsn_code' => (int) $it['hsnCode'],
                    'quantity' => $it['quantity'],
                    'qty_unit' => $it['qtyUnit'],
                    'taxable_amount' => $it['taxableAmount'],
                    'igst_rate' => $it['igstRate'],
                    'cgst_rate' => $it['cgstRate'],
                    'sgst_rate' => $it['sgstRate'],
                    'cess_rate' => $it['cessRate'],
                ], $nicPayload['itemList'] ?? []),
            ];
            $resp = $this->httpJson('POST', $baseUrl . '/gst/compliance/e-way-bill/consignor/bill', $headers, $payload);
        }

        $data = $resp['data']['Data'] ?? $resp['data']['data'] ?? $resp['data'] ?? [];
        $ewbNo = $data['EwbNo'] ?? $data['ewayBillNo'] ?? null;
        if (($resp['data']['Status'] ?? null) === 0 || ($resp['data']['status'] ?? null) === '0' || !empty($resp['data']['ErrorDetails']) || empty($ewbNo)) {
            $errMsg = $this->extractApiError($resp['data']['ErrorDetails'] ?? $resp['data']['info'] ?? $resp);
            $this->recordFailure($invoiceId, 'ewaybill', $errMsg);
            throw new \RuntimeException($errMsg);
        }

        $this->saveEwayBillResult($invoiceId, [
            'EwbNo' => $ewbNo,
            'EwbDt' => $data['EwbDt'] ?? $data['ewayBillDate'] ?? null,
            'EwbValidTill' => $data['EwbValidTill'] ?? $data['validUpto'] ?? null,
        ], $resp, $settings['environment'] === 'sandbox');

        return [
            'invoice' => (new InvoiceModel($this->pdo))->find($invoiceId),
            'is_simulation' => false,
        ];
    }

    /**
     * Non-blocking automatic trigger on POS invoice completion:
     * never rolls back a completed sale if GST API validation or network fails;
     * instead records the error on the invoice row so the user can fix & retry.
     */
    public function autoGenerateOnComplete(int $invoiceId, int $branchId): void
    {
        try {
            $settings = $this->getSettings($branchId, false);
            if ($settings['provider'] === 'none') {
                return;
            }
            if (!$settings['auto_generate_einvoice'] && !$settings['auto_generate_ewaybill']) {
                return;
            }

            $ctx = $this->loadInvoiceContext($invoiceId, $branchId);
            $invoice = $ctx['invoice'];
            $customer = $ctx['customer'];

            if (($invoice['bill_type'] ?? '') !== 'gst' || ($invoice['status'] ?? '') !== 'completed') {
                return;
            }

            if ($settings['auto_generate_einvoice'] && !empty($customer['gstin'])) {
                try {
                    $this->generateEinvoice($invoiceId, $branchId);
                } catch (\Throwable) {
                    // Already recorded via recordFailure()
                }
            }

            if ($settings['auto_generate_ewaybill'] && (float) ($invoice['grand_total'] ?? 0) >= 50000) {
                try {
                    $this->generateEwaybill($invoiceId, $branchId);
                } catch (\Throwable) {
                    // Already recorded via recordFailure()
                }
            }
        } catch (\Throwable) {
        }
    }

    private function parseGstDateTime(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        foreach (['Y-m-d H:i:s', 'd/m/Y h:i:s A', 'd/m/Y H:i:s', 'd-m-Y h:i:s A', 'd-m-Y H:i:s', 'd/m/Y'] as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat($fmt, $raw);
            if ($dt instanceof \DateTimeImmutable) {
                return $dt->format('Y-m-d H:i:s');
            }
        }
        $ts = strtotime($raw);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }

    private function buildIrnEwayBillPayload(array $invoice): array
    {
        return array_filter([
            'Irn' => (string) $invoice['irn'],
            'Distance' => (int) ($invoice['transport_distance_km'] ?? 0),
            'TransMode' => (string) ($invoice['transport_mode'] ?? '1'),
            'TransId' => !empty($invoice['transporter_gstin']) ? (string) $invoice['transporter_gstin'] : null,
            'TransName' => !empty($invoice['transporter_name']) ? (string) $invoice['transporter_name'] : null,
            'TransDocNo' => !empty($invoice['transport_doc_no']) ? (string) $invoice['transport_doc_no'] : null,
            'TransDocDt' => !empty($invoice['transport_doc_date']) ? date('d/m/Y', strtotime((string) $invoice['transport_doc_date'])) : null,
            'VehNo' => !empty($invoice['vehicle_no']) ? strtoupper(preg_replace('/\s+/', '', (string) $invoice['vehicle_no'])) : null,
            'VehType' => (string) ($invoice['vehicle_type'] ?? 'R'),
        ], fn ($v) => $v !== null);
    }

    private function saveEinvoiceResult(int $invoiceId, array $data, array $resp, bool $isSandbox = false): void
    {
        $irn = (string) $data['Irn'];
        if ($isSandbox) {
            $dup = $this->pdo->prepare('SELECT id FROM invoices WHERE irn = :irn AND id <> :id LIMIT 1');
            $dup->execute(['irn' => $irn, 'id' => $invoiceId]);
            if ($dup->fetchColumn()) {
                $irn = substr($irn, 0, 80) . '-T' . $invoiceId;
            }
        }

        $ackDate = $this->parseGstDateTime($data['AckDt'] ?? null) ?? date('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            "UPDATE invoices SET
                irn = :irn,
                ack_no = :ack_no,
                ack_date = :ack_date,
                einvoice_status = 'generated',
                einvoice_qr_code = :qr,
                einvoice_signed_invoice = :signed,
                einvoice_raw_response = :raw,
                einvoice_error = NULL
             WHERE id = :id"
        );
        try {
            $stmt->execute([
                'irn' => $irn,
                'ack_no' => isset($data['AckNo']) ? (string) $data['AckNo'] : null,
                'ack_date' => substr($ackDate, 0, 10),
                'qr' => isset($data['SignedQRCode']) ? (string) $data['SignedQRCode'] : null,
                'signed' => isset($data['SignedInvoice']) ? (string) $data['SignedInvoice'] : null,
                'raw' => json_encode($resp),
                'id' => $invoiceId,
            ]);
        } catch (\PDOException $e) {
            $this->recordFailure($invoiceId, 'einvoice', $e->getMessage());
            throw new \RuntimeException('Failed to save IRN: ' . $e->getMessage());
        }

        if (!empty($data['EwbNo']) || !empty($data['ewayBillNo'])) {
            $this->saveEwayBillResult($invoiceId, [
                'EwbNo' => $data['EwbNo'] ?? $data['ewayBillNo'],
                'EwbDt' => $data['EwbDt'] ?? $data['ewayBillDate'] ?? null,
                'EwbValidTill' => $data['EwbValidTill'] ?? $data['validUpto'] ?? null,
            ], $resp, $isSandbox);
        }
    }

    private function apiSathiPost(string $slug, array $settings, string $sellerGstin, array $payload, string $idempotencyKey): array
    {
        $apiKey = trim((string) ($settings['api_key'] ?? ''));
        if ($apiKey === '') {
            throw new \RuntimeException('Missing API Sathi X-API-Key in Settings > GST API Setup.');
        }

        $isTestKey = str_starts_with($apiKey, 'test_') || $settings['environment'] === 'sandbox';
        $gstUser = trim((string) ($settings['gst_username'] ?? ''));
        $gstPass = trim((string) ($settings['gst_password'] ?? ''));

        if (!$isTestKey && ($gstUser === '' || $gstPass === '')) {
            throw new \RuntimeException('Missing Govt Portal GSP Username or Password (register under Adaequare GSP) in Settings > GST API Setup.');
        }

        // Trailing slash is required by API Sathi's /gw/v1/<slug>/ gateway.
        $url = 'https://apisathi.in/gw/v1/' . trim($slug, '/') . '/';

        return $this->httpJson('POST', $url, [
            'Content-Type: application/json',
            'X-API-Key: ' . $apiKey,
            'Idempotency-Key: ' . $idempotencyKey,
        ], [
            'gstin' => $sellerGstin,
            'username' => $gstUser !== '' ? $gstUser : 'test_user',
            'password' => $gstPass !== '' ? $gstPass : 'test_pass',
            'payload' => $payload,
        ], true);
    }

    private function saveEwayBillResult(int $invoiceId, array $data, array $raw, bool $isSandbox = false): void
    {
        $ewbNo = (string) $data['EwbNo'];
        if ($isSandbox) {
            $dup = $this->pdo->prepare('SELECT id FROM invoices WHERE eway_bill_no = :ewb AND id <> :id LIMIT 1');
            $dup->execute(['ewb' => $ewbNo, 'id' => $invoiceId]);
            if ($dup->fetchColumn()) {
                $ewbNo = substr($ewbNo, 0, 12) . '-T' . ($invoiceId % 100000);
            }
        }
        $ewbDt = $this->parseGstDateTime($data['EwbDt'] ?? null) ?? date('Y-m-d H:i:s');
        $validTill = $this->parseGstDateTime($data['EwbValidTill'] ?? null);

        try {
            $this->pdo->prepare(
                "UPDATE invoices SET
                    eway_bill_no = :ewb,
                    eway_bill_date = :dt,
                    eway_bill_valid_until = :vt,
                    eway_bill_status = 'generated',
                    eway_bill_raw_response = :raw,
                    eway_bill_error = NULL
                 WHERE id = :id"
            )->execute([
                'ewb' => $ewbNo,
                'dt' => $ewbDt,
                'vt' => $validTill,
                'raw' => json_encode($raw),
                'id' => $invoiceId,
            ]);
        } catch (\PDOException $e) {
            $this->recordFailure($invoiceId, 'ewaybill', $e->getMessage());
            throw new \RuntimeException('Failed to save E-Way Bill: ' . $e->getMessage());
        }
    }

    private function recordFailure(int $invoiceId, string $kind, string $message): void
    {
        $colStatus = $kind === 'einvoice' ? 'einvoice_status' : 'eway_bill_status';
        $colError = $kind === 'einvoice' ? 'einvoice_error' : 'eway_bill_error';
        $this->pdo->prepare("UPDATE invoices SET {$colStatus} = 'failed', {$colError} = :err WHERE id = :id")
            ->execute(['err' => substr($message, 0, 500), 'id' => $invoiceId]);
    }

    private function sandboxBaseUrl(string $environment): string
    {
        return $environment === 'production'
            ? 'https://api.sandbox.co.in'
            : 'https://test-api.sandbox.co.in';
    }

    private function sandboxAuthenticate(string $baseUrl, array $settings): string
    {
        if (empty($settings['api_key']) || empty($settings['api_secret'])) {
            throw new \RuntimeException('Missing Sandbox.co.in API Key or API Secret in Settings > GST API Setup.');
        }

        $resp = $this->httpJson('POST', $baseUrl . '/authenticate', [
            'Content-Type: application/json',
            'x-api-key: ' . $settings['api_key'],
            'x-api-secret: ' . $settings['api_secret'],
            'x-api-version: 1.0.0',
        ], []);

        $token = $resp['data']['access_token'] ?? $resp['access_token'] ?? null;
        if (!$token) {
            throw new \RuntimeException('Sandbox.co.in authentication failed: ' . $this->extractApiError($resp));
        }

        return (string) $token;
    }

    private function sandboxTaxpayerAuth(string $baseUrl, string $sandboxToken, array $settings, string $gstin, string $kind): void
    {
        $path = $kind === 'ewaybill'
            ? '/gst/compliance/e-way-bill/tax-payer/authenticate'
            : '/gst/compliance/e-invoice/tax-payer/authenticate?force=true';

        $resp = $this->httpJson('POST', $baseUrl . $path, [
            'Content-Type: application/json',
            'authorization: ' . $sandboxToken,
            'x-api-key: ' . $settings['api_key'],
            'x-api-version: 1.0.0',
            'x-source: primary',
        ], [
            'username' => $settings['gst_username'],
            'password' => $settings['gst_password'],
            'gstin' => $gstin,
        ]);

        if (($resp['data']['Status'] ?? null) === 0 || !empty($resp['data']['ErrorDetails'])) {
            throw new \RuntimeException('NIC Taxpayer Auth failed: ' . $this->extractApiError($resp['data']['ErrorDetails'] ?? $resp));
        }
    }

    private function httpJson(string $method, string $url, array $headers, array $body, bool $retryTransient = false): array
    {
        $delays = $retryTransient ? [0, 2, 6] : [0];
        $decoded = null;
        $status = 0;

        foreach ($delays as $attempt => $delaySec) {
            if ($delaySec > 0) {
                sleep($delaySec);
            }

            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 25);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            if ($method !== 'GET') {
                curl_setopt($ch, CURLOPT_POSTFIELDS, empty($body) ? '{}' : json_encode($body));
            }

            $raw = curl_exec($ch);
            $curlErr = curl_error($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($raw === false) {
                if ($attempt < count($delays) - 1) {
                    continue;
                }
                throw new \RuntimeException('GST API network error: ' . $curlErr);
            }

            $decoded = json_decode((string) $raw, true);
            if ($retryTransient && ($status === 429 || $status >= 500) && $attempt < count($delays) - 1) {
                continue;
            }
            break;
        }

        if (!is_array($decoded)) {
            throw new \RuntimeException("GST API returned unexpected HTTP {$status} response.");
        }

        $callId = !empty($decoded['call_id']) ? " [call_id: {$decoded['call_id']}]" : '';

        if ($status === 402) {
            throw new \RuntimeException('API Sathi wallet balance is empty (402 INSUFFICIENT_BALANCE). Please recharge your apisathi.in wallet.' . $callId);
        }

        if ($status >= 400 && empty($decoded['data']['ErrorDetails'])) {
            throw new \RuntimeException(($this->extractApiError($decoded['message'] ?? $decoded['error'] ?? $decoded) ?: "GST API error (HTTP {$status})") . $callId);
        }

        return $decoded;
    }

    private function extractApiError(mixed $err): string
    {
        if (is_array($err)) {
            if (isset($err[0]['ErrorMessage'])) {
                return implode('; ', array_map(fn ($e) => ($e['ErrorCode'] ?? '') . ': ' . ($e['ErrorMessage'] ?? ''), $err));
            }
            if (!empty($err['error']['message'])) {
                return (string) $err['error']['message'];
            }
            if (!empty($err['message'])) {
                return (string) $err['message'];
            }
            if (!empty($err['detail'])) {
                return (string) $err['detail'];
            }
            return json_encode($err) ?: 'GST API error';
        }
        return (string) ($err ?: 'GST API error');
    }
}
