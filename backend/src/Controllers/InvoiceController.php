<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Helpers\NumberToWords;
use App\Helpers\Response;
use App\Middleware\JwtAuthMiddleware;
use App\Middleware\PermissionMiddleware;
use App\Models\InvoiceModel;
use App\Services\CreditLedgerService;
use PDO;

class InvoiceController
{
    private InvoiceModel $invoices;

    public function __construct(private PDO $pdo)
    {
        $this->invoices = new InvoiceModel($pdo);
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

    public function index(): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.access');
        $branchId = $this->resolveBranchId($claims);

        if (isset($_GET['page'])) {
            $page = max(1, (int) $_GET['page']);
            $limit = max(1, min(100, (int) ($_GET['limit'] ?? 10)));
            $result = $this->invoices->paginate(
                $branchId,
                $_GET['status'] ?? null,
                $page,
                $limit,
                $_GET['search'] ?? null
            );
            Response::json($result);
            return;
        }

        Response::json($this->invoices->all($branchId, $_GET['status'] ?? null));
    }


    public function show(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.access');
        $invoice = $this->requireOwnedInvoice($claims, (int) $id);
        Response::json($invoice);
    }

    /** GET /api/invoices/{id}/returnable-items — feeds Sale Return's invoice-line picker. */
    public function returnableItems(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'returns.sales_return');
        $this->requireOwnedInvoice($claims, (int) $id);
        Response::json($this->invoices->returnableItems((int) $id));
    }

    public function store(): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.access');

        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $branchId = $this->resolveBranchId($claims);
        try {
            [$header, $lines, $error] = $this->prepareInvoice($claims, $branchId, $body);
            if ($error) {
                Response::error($error, 422);
            }

            $id = $this->invoices->createHeld($header, $lines);
            $found = $this->invoices->find($id);
            Response::json($found ?: ['id' => $id, 'status' => 'held'], 201);
        } catch (\Throwable $e) {
            Response::error($e->getMessage() ?: 'Failed to create bill', 422);
        }
    }

    public function update(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.access');

        $existing = $this->requireOwnedInvoice($claims, (int) $id);
        if ($existing['status'] !== 'held') {
            Response::error('Only a held bill can be edited', 422);
        }

        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        try {
            [$header, $lines, $error] = $this->prepareInvoice($claims, (int) $existing['branch_id'], $body);
            if ($error) {
                Response::error($error, 422);
            }

            $this->invoices->updateHeld((int) $id, $header, $lines);
            $found = $this->invoices->find((int) $id);
            Response::json($found ?: ['id' => (int) $id, 'status' => 'held']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage() ?: 'Failed to update bill', 422);
        }
    }

    public function destroy(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.void_hold_bill');

        $existing = $this->requireOwnedInvoice($claims, (int) $id);
        if ($existing['status'] !== 'held') {
            Response::error('Only a held bill can be discarded', 422);
        }

        $this->invoices->discardHeld((int) $id);
        Response::json(['deleted' => true]);
    }

    public function complete(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.access');

        $existing = $this->requireOwnedInvoice($claims, (int) $id);
        if ($existing['status'] !== 'held') {
            Response::error('Only a held bill can be completed', 422);
        }

        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $payments = $body['payments'] ?? [];

        $hasCredit = array_reduce($payments, fn ($c, $p) => $c || ($p['payment_method'] ?? '') === 'credit', false);
        $sumPayments = array_sum(array_column($payments, 'amount'));
        $impliedCredit = ((float) $existing['grand_total']) - (float) $sumPayments > 0.009;

        if (($hasCredit || $impliedCredit) && $existing['customer_id'] !== null) {
            PermissionMiddleware::require($claims, 'credit.create_credit_sale');
        }

        try {
            $result = $this->invoices->complete((int) $id, $payments, (int) $claims['sub']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage() ?: 'Failed to complete invoice', 422);
        }

        $branchId = (int) ($result['branch_id'] ?? $existing['branch_id']);
        (new \App\Services\GstApiService($this->pdo))->autoGenerateOnComplete((int) $id, $branchId);
        $fresh = $this->invoices->find((int) $id);

        Response::json($fresh ?: $result);
    }

    /** PUT /api/invoices/{id}/edit — in-place edit of a COMPLETED invoice (distinct from update(), which is held-bill only). */
    public function editCompleted(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.edit_completed_invoice');

        $existing = $this->requireOwnedInvoice($claims, (int) $id);
        if ($existing['status'] !== 'completed') {
            Response::error('Only a completed invoice can be edited this way', 422);
        }

        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        // bill_type (GST vs Non-GST) and price_type (Normal/Retail/Wholesale)
        // are both immutable once an invoice number has been assigned —
        // never take either from the request for a completed-invoice edit.
        $body['bill_type'] = $existing['bill_type'];
        $body['price_type'] = $existing['price_type'];

        [$header, $lines, $error] = $this->prepareInvoice($claims, (int) $existing['branch_id'], $body);
        if ($error) {
            Response::error($error, 422);
        }

        try {
            $result = $this->invoices->editCompleted((int) $id, $header, $lines, (int) $claims['sub']);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 422);
        }

        Response::json($result);
    }

    public function cancel(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.cancel_completed_invoice');

        $this->requireOwnedInvoice($claims, (int) $id);
        $body = json_decode(file_get_contents('php://input'), true) ?? [];

        try {
            $result = $this->invoices->cancel((int) $id, (int) $claims['sub'], $body['reason'] ?? null);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 422);
        }

        Response::json($result);
    }

    /**
     * POST /api/invoices/{id}/delete — soft-delete a completed invoice
     * (distinct from the void-a-held-bill destroy() above, and from
     * cancel()): reverses stock/credit the same way cancel does, but also
     * frees the invoice number for reuse by the next invoice in the same
     * branch+series+year (section: deleted-number reuse). A cancelled
     * invoice must go through cancel(), never this — its number stays
     * permanently consumed.
     */
    public function deleteCompleted(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.delete_completed_invoice');

        $this->requireOwnedInvoice($claims, (int) $id);
        $body = json_decode(file_get_contents('php://input'), true) ?? [];

        try {
            $result = $this->invoices->deleteInvoice((int) $id, (int) $claims['sub'], $body['reason'] ?? null);
        } catch (\RuntimeException $e) {
            Response::error($e->getMessage(), 422);
        }

        Response::json($result);
    }

    // -------------------------------------------------------------
    // GST E-Invoice (IRN) / E-Way Bill — manual official-portal JSON
    // export/import workflow lives in GstComplianceController +
    // App\Services\Gst*. This controller only still owns: saving the
    // transport details an E-Way Bill needs, and a manual "mark
    // cancelled" action for when the user cancelled the real IRN/EWB on
    // the government portal itself (no live API call is ever made).
    // -------------------------------------------------------------

    /** PUT /api/invoices/{id}/transport — transporter + E-Way Bill transit details, saved before export. */
    public function updateTransportDetails(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.manage_gst_filing');
        $this->requireOwnedInvoice($claims, (int) $id);

        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $stmt = $this->pdo->prepare(
            'UPDATE invoices SET transporter_name = :name, transporter_gstin = :gstin,
                transport_distance_km = :distance, vehicle_no = :vehicle_no,
                transport_mode = :transport_mode, vehicle_type = :vehicle_type,
                transport_doc_no = :transport_doc_no, transport_doc_date = :transport_doc_date,
                eway_supply_type = :eway_supply_type, eway_sub_supply_type = :eway_sub_supply_type,
                place_of_supply_state_code = :place_of_supply_state_code
             WHERE id = :id'
        );
        $stmt->execute([
            'name' => $body['transporter_name'] ?? null,
            'gstin' => $body['transporter_gstin'] ?? null,
            'distance' => isset($body['transport_distance_km']) ? (int) $body['transport_distance_km'] : null,
            'vehicle_no' => $body['vehicle_no'] ?? null,
            'transport_mode' => $body['transport_mode'] ?? null,
            'vehicle_type' => $body['vehicle_type'] ?? null,
            'transport_doc_no' => $body['transport_doc_no'] ?? null,
            'transport_doc_date' => $body['transport_doc_date'] ?? null,
            'eway_supply_type' => $body['eway_supply_type'] ?? 'O',
            'eway_sub_supply_type' => $body['eway_sub_supply_type'] ?? null,
            'place_of_supply_state_code' => $body['place_of_supply_state_code'] ?? null,
            'id' => (int) $id,
        ]);
        Response::json($this->invoices->find((int) $id));
    }

    /** POST /api/invoices/{id}/einvoice/generate — live or sandbox API generation via GstApiService. */
    public function generateEInvoice(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.manage_gst_filing');
        $invoice = $this->requireOwnedInvoice($claims, (int) $id);

        try {
            $res = (new \App\Services\GstApiService($this->pdo))->generateEinvoice((int) $id, (int) $invoice['branch_id']);
            Response::json($res['invoice']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage() ?: 'Failed to generate E-Invoice', 422);
        }
    }

    /** POST /api/invoices/{id}/ewaybill/generate — live or sandbox API generation via GstApiService. */
    public function generateEWayBill(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.manage_gst_filing');
        $invoice = $this->requireOwnedInvoice($claims, (int) $id);

        try {
            $res = (new \App\Services\GstApiService($this->pdo))->generateEwaybill((int) $id, (int) $invoice['branch_id']);
            Response::json($res['invoice']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage() ?: 'Failed to generate E-Way Bill', 422);
        }
    }

    /** POST /api/invoices/{id}/einvoice/cancel-manual — the user cancelled the real IRN on the GST portal; this just reflects that status here. No API call is made. */
    public function cancelEInvoiceManual(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.manage_gst_filing');
        $invoice = $this->requireOwnedInvoice($claims, (int) $id);
        if (($invoice['einvoice_status'] ?? null) !== 'generated') {
            Response::error('This invoice has no generated e-invoice to cancel.', 422);
        }
        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $stmt = $this->pdo->prepare('UPDATE invoices SET einvoice_status = \'cancelled\', einvoice_error = :reason WHERE id = :id');
        $stmt->execute(['reason' => substr((string) ($body['reason'] ?? 'Cancelled by user'), 0, 500), 'id' => (int) $id]);
        Response::json($this->invoices->find((int) $id));
    }

    /** POST /api/invoices/{id}/ewaybill/cancel-manual — same, for a manually-cancelled E-Way Bill. */
    public function cancelEWayBillManual(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.manage_gst_filing');
        $invoice = $this->requireOwnedInvoice($claims, (int) $id);
        if (($invoice['eway_bill_status'] ?? null) !== 'generated') {
            Response::error('This invoice has no generated E-Way Bill to cancel.', 422);
        }
        $body = json_decode(file_get_contents('php://input'), true) ?? [];
        $stmt = $this->pdo->prepare('UPDATE invoices SET eway_bill_status = \'cancelled\', eway_bill_error = :reason WHERE id = :id');
        $stmt->execute(['reason' => substr((string) ($body['reason'] ?? 'Cancelled by user'), 0, 500), 'id' => (int) $id]);
        Response::json($this->invoices->find((int) $id));
    }

    /** GET /api/invoices/{id}/print — everything a print template needs, pre-computed. */
    public function print(string $id): void
    {
        $claims = JwtAuthMiddleware::authenticate();
        PermissionMiddleware::require($claims, 'pos.access');
        $invoice = $this->requireOwnedInvoice($claims, (int) $id);

        $stmt = $this->pdo->prepare('SELECT * FROM branches WHERE id = :id');
        $stmt->execute(['id' => $invoice['branch_id']]);
        $branch = $stmt->fetch();

        $printStmt = $this->pdo->prepare('SELECT * FROM branch_print_settings WHERE branch_id = :branch_id');
        $printStmt->execute(['branch_id' => $invoice['branch_id']]);
        $printSettings = $printStmt->fetch() ?: [];

        $taxSlabs = [];
        foreach ($invoice['items'] as $item) {
            $pct = (float) $item['tax_percent'];
            $cessPct = ((float) $item['line_total'] > 0 && (float) $item['cess_amount'] > 0)
                ? round(((float) $item['cess_amount'] / (float) $item['line_total']) * 100, 2)
                : 0.0;
            $taxSlabs[$pct] ??= [
                'gst_percent' => $pct,
                'sgst_percent' => round($pct / 2, 2),
                'cgst_percent' => round($pct / 2, 2),
                'cess_percent' => $cessPct,
                'taxable' => 0,
                'cgst' => 0,
                'sgst' => 0,
                'cess' => 0,
            ];
            $taxSlabs[$pct]['taxable'] += (float) $item['line_total'];
            $taxSlabs[$pct]['cgst'] += round((float) $item['tax_amount'] / 2, 2);
            $taxSlabs[$pct]['sgst'] += (float) $item['tax_amount'] - round((float) $item['tax_amount'] / 2, 2);
            $taxSlabs[$pct]['cess'] += (float) $item['cess_amount'];
        }
        ksort($taxSlabs);

        $outstanding = $invoice['customer_id']
            ? (new CreditLedgerService($this->pdo))->currentOutstanding((int) $invoice['customer_id'])
            : null;

        Response::json([
            'invoice' => $invoice,
            'branch' => $branch,
            'print_settings' => $printSettings,
            'tax_slabs' => array_values($taxSlabs),
            'amount_in_words' => NumberToWords::convert((float) $invoice['grand_total']),
            'customer_outstanding' => $outstanding,
        ]);
    }

    // -------------------------------------------------------------

    private function requireOwnedInvoice(array $claims, int $id): array
    {
        $invoice = $this->invoices->find($id);
        if (!$invoice) {
            Response::error('Not found', 404);
        }

        $canSwitch = in_array('branches.switch_context', (array) ($claims['permissions'] ?? []), true);
        if (!$canSwitch && (int) $invoice['branch_id'] !== (int) $claims['branch_id']) {
            Response::error('Not found', 404);
        }

        return $invoice;
    }

    /** @return array{0: array, 1: array, 2: ?string} */
    private function prepareInvoice(array $claims, int $branchId, array $body): array
    {
        $billType = $body['bill_type'] ?? 'gst';
        if (!in_array($billType, ['gst', 'non_gst'], true)) {
            return [[], [], 'bill_type must be gst or non_gst'];
        }
        $requiredBillingPerm = $billType === 'gst' ? 'pos.gst_billing' : 'pos.non_gst_billing';
        if (!in_array($requiredBillingPerm, (array) ($claims['permissions'] ?? []), true)) {
            return [[], [], "Missing permission '{$requiredBillingPerm}'"];
        }

        // price_type (Phase 14 + dynamic pricing types) is independent of
        // bill_type — it only picks which rate resolveSellingPrice() returns.
        $priceType = strtolower(trim((string) ($body['price_type'] ?? 'normal'))) ?: 'normal';
        $allowedPriceTypes = ['normal', 'retail', 'wholesale'];
        try {
            $ptRows = $this->pdo->query('SELECT code FROM pricing_types')->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($ptRows)) {
                $allowedPriceTypes = array_values(array_unique(array_merge(
                    $allowedPriceTypes,
                    array_map(fn ($c) => strtolower(trim((string) $c)), $ptRows)
                )));
            }
        } catch (\Throwable) {
        }
        if (!in_array($priceType, $allowedPriceTypes, true)) {
            return [[], [], "Invalid price_type '{$priceType}'"];
        }

        $customerId = !empty($body['customer_id']) ? (int) $body['customer_id'] : null;
        $invoiceFormat = 'local';
        if ($customerId !== null) {
            $stmt = $this->pdo->prepare('SELECT is_local_customer, pricing_type FROM customers WHERE id = :id AND branch_id = :branch_id');
            $stmt->execute(['id' => $customerId, 'branch_id' => $branchId]);
            $customer = $stmt->fetch();
            if (!$customer) {
                return [[], [], 'Customer not found in this branch'];
            }
            $invoiceFormat = $customer['is_local_customer'] ? 'local' : 'outstation';

            $customerPricingType = strtolower(trim((string) ($customer['pricing_type'] ?? 'normal')));
            if (empty($body['price_type']) && $customerPricingType !== '' && in_array($customerPricingType, $allowedPriceTypes, true)) {
                $priceType = $customerPricingType;
            }
        }

        $allowLocal = 1;
        $allowDistance = 0;
        try {
            $stmtSettings = $this->pdo->prepare('SELECT allow_local_free_qty, allow_distance_free_qty FROM branch_print_settings WHERE branch_id = :branch_id');
            $stmtSettings->execute(['branch_id' => $branchId]);
            $freeQtyConfig = $stmtSettings->fetch();
            if ($freeQtyConfig) {
                $allowLocal = (int) ($freeQtyConfig['allow_local_free_qty'] ?? 1);
                $allowDistance = (int) ($freeQtyConfig['allow_distance_free_qty'] ?? 0);
            }
        } catch (\Throwable) {
            $allowLocal = 1;
            $allowDistance = 0;
        }
        $isFreeQtyAllowed = $invoiceFormat === 'local' ? ($allowLocal === 1) : ($allowDistance === 1);

        $cartInput = $body['items'] ?? [];
        if (empty($cartInput)) {
            return [[], [], 'At least one item is required'];
        }

        $canEditPrice = in_array('pos.edit_price_at_sale', (array) ($claims['permissions'] ?? []), true);
        $canDiscount = in_array('pos.apply_discount', (array) ($claims['permissions'] ?? []), true);

        $lines = [];
        foreach ($cartInput as $line) {
            if (empty($line['item_id']) || empty($line['qty'])) {
                return [[], [], 'Each cart line needs item_id and qty'];
            }
            $stmt = $this->pdo->prepare(
                'SELECT i.*, tc.gst_percent, tc.cess_percent
                 FROM items i LEFT JOIN tax_codes tc ON tc.id = i.tax_code_id
                 WHERE i.id = :id'
            );
            $stmt->execute(['id' => (int) $line['item_id']]);
            $item = $stmt->fetch();
            if (!$item) {
                return [[], [], "Item {$line['item_id']} not found"];
            }
            $item = \App\Models\ItemModel::attachPricingPrices($this->pdo, [$item])[0];

            if (!$canEditPrice) {
                unset($line['rate']);
            }
            if (!$canDiscount) {
                unset($line['discount_percent'], $line['discount_amount']);
            }
            if (!$isFreeQtyAllowed) {
                $line['free_qty'] = 0;
            }

            $lines[] = $this->invoices->priceLine($item, $line, $billType, $priceType);
        }

        $header = [
            'branch_id' => $branchId,
            'customer_id' => $customerId,
            'employee_id' => (int) $claims['sub'],
            'bill_type' => $billType,
            'price_type' => $priceType,
            'invoice_format' => $invoiceFormat,
            'vehicle_no' => $body['vehicle_no'] ?? null,
        ];

        return [$header, $lines, null];
    }
}
