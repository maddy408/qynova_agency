<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Builds the OFFICIAL e-invoice JSON schema (version 1.1) object for one
 * invoice — the exact field names (TranDtls/DocDtls/SellerDtls/BuyerDtls/
 * ItemList/ValDtls/EwbDtls) as published by NIC's e-invoice API sandbox
 * (einv-apisandbox.nic.in schema/mapping pages), not an invented shape.
 * This is used for BOTH the single-invoice JSON preview and the bulk
 * export file (a bulk file is a plain JSON array of these same objects —
 * the government's own bulk generation tool packages multiple invoices
 * this way).
 *
 * Every number here comes straight from the invoice's own already-computed
 * columns (tax_amount, line_total, grand_total, ...) — nothing is
 * recalculated differently from what the POS billing flow already charged
 * the customer.
 */
class GstEInvoiceJsonBuilder
{
    /**
     * @param array $invoice invoices row (+ 'items' => invoice_items rows with unit_code)
     * @param array<int,string> $uqcMap unit_id => UQC code (stock_units.uqc_code)
     * @return string[] human-readable validation errors; empty = safe to build()
     */
    public function validate(array $invoice, ?array $customer, array $branch, array $uqcMap): array
    {
        $errors = [];

        if (!GstStateCodeHelper::isValidGstin($branch['gstin'] ?? null)) {
            $errors[] = "Seller GSTIN for shop \"{$branch['branch_name']}\" is missing or not a valid 15-character GSTIN.";
        }
        if (empty($customer['gstin'] ?? null)) {
            $errors[] = 'Buyer GSTIN is missing — e-invoice requires a registered B2B buyer.';
        } elseif (!GstStateCodeHelper::isValidGstin($customer['gstin'])) {
            $errors[] = 'Buyer GSTIN is not a valid 15-character GSTIN.';
        }
        if (empty($customer['pincode'] ?? null)) {
            $errors[] = 'Buyer pincode is missing — add it on the customer record before exporting.';
        } elseif (!preg_match('/^[1-9][0-9]{5}$/', (string) $customer['pincode'])) {
            $errors[] = 'Buyer pincode must be a real 6-digit PIN code.';
        }
        if (empty($invoice['invoice_no'])) {
            $errors[] = 'Invoice has no invoice number yet (it must be completed first).';
        }
        if (empty($invoice['invoice_date'])) {
            $errors[] = 'Invoice has no invoice date.';
        }
        if (empty($branch['address_line1'] ?? null)) {
            $errors[] = "Shop \"{$branch['branch_name']}\" has no address on file.";
        }
        if (empty($branch['pincode'] ?? null) || !preg_match('/^[1-9][0-9]{5}$/', (string) $branch['pincode'])) {
            $errors[] = "Shop \"{$branch['branch_name']}\" has no real pincode on file (currently \"" . ($branch['pincode'] ?? '') . "\") — set it under Branches before exporting.";
        }

        $items = $invoice['items'] ?? [];
        if (empty($items)) {
            $errors[] = 'Invoice has no line items.';
        }
        foreach (array_values($items) as $i => $line) {
            $n = $i + 1;
            if (empty($line['hsn_snapshot'])) {
                $errors[] = "Line {$n} (\"{$line['item_name_snapshot']}\"): missing HSN/SAC code.";
            }
            if (empty($uqcMap[(int) $line['unit_id']] ?? null)) {
                $errors[] = "Line {$n} (\"{$line['item_name_snapshot']}\"): unit has no UQC code mapped — set it under Catalog > Units before exporting.";
            }
            if ((float) $line['qty'] <= 0) {
                $errors[] = "Line {$n} (\"{$line['item_name_snapshot']}\"): quantity must be greater than zero.";
            }
        }

        return $errors;
    }

    /** @param array<int,string> $uqcMap */
    public function build(array $invoice, array $customer, array $branch, array $uqcMap): array
    {
        $sellerStcd = GstStateCodeHelper::stateCodeFromGstin($branch['gstin']);
        $buyerStcd = GstStateCodeHelper::stateCodeFromGstin($customer['gstin']);
        $pos = $invoice['place_of_supply_state_code'] ?: ($buyerStcd ?: $sellerStcd);
        $isIntraState = $pos === $sellerStcd;

        $itemList = [];
        $totalAss = 0.0;
        $totalCgst = 0.0;
        $totalSgst = 0.0;
        $totalIgst = 0.0;
        $totalCess = 0.0;
        $totalDiscount = 0.0;

        foreach (array_values($invoice['items']) as $i => $line) {
            $assAmt = round((float) $line['line_total'], 2);
            $taxAmt = round((float) $line['tax_amount'], 2);
            $cessAmt = round((float) $line['cess_amount'], 2);
            $discount = round((float) $line['discount_amount'], 2);
            $cgstAmt = $isIntraState ? round($taxAmt / 2, 2) : 0.0;
            $sgstAmt = $isIntraState ? round($taxAmt - $cgstAmt, 2) : 0.0;
            $igstAmt = $isIntraState ? 0.0 : $taxAmt;

            $totalAss += $assAmt;
            $totalCgst += $cgstAmt;
            $totalSgst += $sgstAmt;
            $totalIgst += $igstAmt;
            $totalCess += $cessAmt;
            $totalDiscount += $discount;

            $itemList[] = [
                'SlNo' => (string) ($i + 1),
                'PrdDesc' => (string) $line['item_name_snapshot'],
                'IsServc' => 'N',
                'HsnCd' => (string) $line['hsn_snapshot'],
                'Qty' => (float) $line['qty'],
                'FreeQty' => (float) ($line['free_qty'] ?? 0),
                'Unit' => $uqcMap[(int) $line['unit_id']] ?? 'OTH',
                'UnitPrice' => (float) $line['rate'],
                'TotAmt' => round((float) $line['qty'] * (float) $line['rate'], 2),
                'Discount' => $discount,
                'AssAmt' => $assAmt,
                'GstRt' => (float) $line['tax_percent'],
                'IgstAmt' => $igstAmt,
                'CgstAmt' => $cgstAmt,
                'SgstAmt' => $sgstAmt,
                'CesRt' => 0.0,
                'CessAmt' => $cessAmt,
                'TotItemVal' => round($assAmt + $taxAmt + $cessAmt, 2),
            ];
        }

        $payload = [
            'Version' => '1.1',
            'TranDtls' => [
                'TaxSch' => 'GST',
                'SupTyp' => 'B2B',
                'RegRev' => 'N',
                'IgstOnIntra' => 'N',
            ],
            'DocDtls' => [
                'Typ' => 'INV',
                'No' => (string) $invoice['invoice_no'],
                'Dt' => date('d/m/Y', strtotime((string) $invoice['invoice_date'])),
            ],
            'SellerDtls' => array_filter([
                'Gstin' => strtoupper((string) $branch['gstin']),
                'LglNm' => (string) ($branch['print_name'] ?: $branch['branch_name']),
                'Addr1' => (string) ($branch['address_line1'] ?? ''),
                'Loc' => trim((string) ($branch['city'] ?? '')) ?: 'Local City',
                'Pin' => (int) ($branch['pincode'] ?? 0),
                'Stcd' => $sellerStcd,
                'Ph' => $branch['phone'] ?: null,
                'Em' => $branch['support_email'] ?: null,
            ], fn ($v) => $v !== null && $v !== ''),
            'BuyerDtls' => array_filter([
                'Gstin' => strtoupper((string) $customer['gstin']),
                'LglNm' => (string) $customer['ledger_name'],
                'Pos' => $pos,
                'Addr1' => trim((string) ($customer['address'] ?? '')) ?: (trim((string) ($customer['city_name'] ?? '')) ?: 'Local Address'),
                'Loc' => trim((string) ($customer['city_name'] ?? '')) ?: (trim((string) ($branch['city'] ?? '')) ?: 'Local City'),
                'Pin' => (int) ($customer['pincode'] ?? 0),
                'Stcd' => $buyerStcd,
                'Ph' => $customer['phone'] ?: null,
            ], fn ($v) => $v !== null && $v !== ''),
            'ItemList' => $itemList,
            'ValDtls' => [
                'AssVal' => round($totalAss, 2),
                'CgstVal' => round($totalCgst, 2),
                'SgstVal' => round($totalSgst, 2),
                'IgstVal' => round($totalIgst, 2),
                'CesVal' => round($totalCess, 2),
                // Line discounts are already deducted inside AssAmt/AssVal;
                // passing them again here causes NIC TotInvVal sum mismatch.
                'Discount' => 0.0,
                'RndOffAmt' => round((float) ($invoice['round_off'] ?? 0), 2),
                'TotInvVal' => round((float) $invoice['grand_total'], 2),
            ],
        ];

        // EwbDtls can be embedded so one IRN-generation call also produces the
        // E-Way Bill — only included when transport details have actually
        // been entered for this invoice.
        if (!empty($invoice['transporter_name']) || !empty($invoice['transporter_gstin'])) {
            $vehNo = !empty($invoice['vehicle_no'])
                ? strtoupper((string) preg_replace('/\s+/', '', (string) $invoice['vehicle_no']))
                : null;
            $ewb = array_filter([
                'TransId' => $invoice['transporter_gstin'] ?: null,
                'TransName' => $invoice['transporter_name'] ?: null,
                'TransMode' => $invoice['transport_mode'] ?: null,
                'Distance' => !empty($invoice['transport_distance_km']) ? (int) $invoice['transport_distance_km'] : null,
                'TrnDocNo' => $invoice['transport_doc_no'] ?: null,
                'TrnDocDt' => !empty($invoice['transport_doc_date']) ? date('d/m/Y', strtotime((string) $invoice['transport_doc_date'])) : null,
                'VehNo' => $vehNo ?: null,
                'VehType' => $invoice['vehicle_type'] ?: null,
            ], fn ($v) => $v !== null);
            if ($ewb !== []) {
                $payload['EwbDtls'] = $ewb;
            }
        }

        return $payload;
    }
}
