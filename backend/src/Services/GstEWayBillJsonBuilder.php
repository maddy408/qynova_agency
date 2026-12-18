<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Builds the OFFICIAL E-Way Bill JSON object for one invoice — field names
 * (supplyType/subSupplyType/docType/docNo/docDate/fromGstin/toGstin/
 * itemList/transporterId/.../vehicleType) per the official E-Way Bill API
 * documentation (docs.ewaybillgst.gov.in). This is a DIFFERENT schema from
 * the e-invoice one (GstEInvoiceJsonBuilder) — it is never reused for the
 * other purpose.
 *
 * The bulk upload file for the E-Way Bill portal is confirmed (by the
 * portal's own docs) to be "one JSON file containing multiple requests" —
 * this builder's output is exactly one such request; GstExportService
 * wraps N of them in a bare JSON array for the bulk file. The portal's own
 * current downloadable JSON template should still be diffed against this
 * before a first real upload — the exact wrapper key could not be
 * confirmed from a source this tool could fetch (the template-download
 * page blocks automated access), so a bare array is the documented,
 * honest default, not a guess dressed up as fact.
 */
class GstEWayBillJsonBuilder
{
    /** @param array<int,string> $uqcMap */
    public function validate(array $invoice, ?array $customer, array $branch, array $uqcMap): array
    {
        $errors = [];

        if (!GstStateCodeHelper::isValidGstin($branch['gstin'] ?? null)) {
            $errors[] = "Seller GSTIN for shop \"{$branch['branch_name']}\" is missing or not a valid 15-character GSTIN.";
        }
        if (!empty($customer['gstin']) && !GstStateCodeHelper::isValidGstin($customer['gstin'])) {
            $errors[] = 'Buyer GSTIN is present but not a valid 15-character GSTIN.';
        }
        if (empty($branch['pincode'] ?? null) || !preg_match('/^[1-9][0-9]{5}$/', (string) $branch['pincode'])) {
            $errors[] = "Shop \"{$branch['branch_name']}\" has no real pincode on file (required as the dispatch pincode) — set it under Branches before exporting.";
        }
        if (empty($invoice['invoice_no']) || empty($invoice['invoice_date'])) {
            $errors[] = 'Invoice has no invoice number/date yet (it must be completed first).';
        }

        if (empty($invoice['transporter_name']) && empty($invoice['transporter_gstin'])) {
            $errors[] = 'Transporter name or transporter GSTIN/ID is required.';
        }
        if (empty($invoice['vehicle_no']) && empty($invoice['transport_doc_no'])) {
            $errors[] = 'Either a vehicle number or a transport document number is required.';
        }
        if (empty($invoice['transport_distance_km'])) {
            $errors[] = 'Transport distance (km) is required.';
        } elseif ((int) $invoice['transport_distance_km'] < 1 || (int) $invoice['transport_distance_km'] > 4000) {
            $errors[] = 'Transport distance must be between 1 and 4000 km.';
        }
        if (empty($invoice['transport_mode'])) {
            $errors[] = 'Transport mode (Road/Rail/Air/Ship) is required.';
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
        }

        return $errors;
    }

    /** @param array<int,string> $uqcMap */
    public function build(array $invoice, ?array $customer, array $branch, array $uqcMap): array
    {
        $sellerStcd = GstStateCodeHelper::stateCodeFromGstin($branch['gstin']);
        $buyerGstin = !empty($customer['gstin']) ? strtoupper((string) $customer['gstin']) : 'URP';
        $buyerStcd = !empty($customer['gstin']) ? GstStateCodeHelper::stateCodeFromGstin($customer['gstin']) : null;
        // This app does not implement interstate billing anywhere (CGST+SGST
        // only, documented project-wide assumption) — an unregistered
        // buyer's destination state therefore falls back to the seller's
        // own state rather than being invented.
        $toStcd = $invoice['place_of_supply_state_code'] ?: ($buyerStcd ?: $sellerStcd);

        $itemList = [];
        $totalTaxable = 0.0;
        $totalCgst = 0.0;
        $totalSgst = 0.0;
        $totalIgst = 0.0;
        $isIntraState = $toStcd === $sellerStcd;

        foreach (array_values($invoice['items']) as $line) {
            $taxable = round((float) $line['line_total'], 2);
            $taxAmt = round((float) $line['tax_amount'], 2);
            $cgst = $isIntraState ? round($taxAmt / 2, 2) : 0.0;
            $sgst = $isIntraState ? round($taxAmt - $cgst, 2) : 0.0;
            $igst = $isIntraState ? 0.0 : $taxAmt;
            $totalTaxable += $taxable;
            $totalCgst += $cgst;
            $totalSgst += $sgst;
            $totalIgst += $igst;

            $itemList[] = [
                'productName' => (string) $line['item_name_snapshot'],
                'productDesc' => (string) $line['item_name_snapshot'],
                'hsnCode' => (int) preg_replace('/\D/', '', (string) $line['hsn_snapshot']),
                'quantity' => (float) $line['qty'],
                'qtyUnit' => $uqcMap[(int) $line['unit_id']] ?? 'OTH',
                'taxableAmount' => $taxable,
                'sgstRate' => $isIntraState ? round((float) $line['tax_percent'] / 2, 2) : 0.0,
                'cgstRate' => $isIntraState ? round((float) $line['tax_percent'] / 2, 2) : 0.0,
                'igstRate' => $isIntraState ? 0.0 : (float) $line['tax_percent'],
                'cessRate' => 0.0,
            ];
        }

        $vehNo = !empty($invoice['vehicle_no'])
            ? strtoupper((string) preg_replace('/\s+/', '', (string) $invoice['vehicle_no']))
            : null;
        $toPlace = trim((string) ($customer['city_name'] ?? '')) ?: (trim((string) ($branch['city'] ?? '')) ?: 'Local City');

        return array_filter([
            'supplyType' => $invoice['eway_supply_type'] ?? 'O',
            'subSupplyType' => $invoice['eway_sub_supply_type'] ?? '1',
            'docType' => 'INV',
            'docNo' => (string) $invoice['invoice_no'],
            'docDate' => date('d/m/Y', strtotime((string) $invoice['invoice_date'])),
            'fromGstin' => strtoupper((string) $branch['gstin']),
            'fromTrdName' => (string) ($branch['print_name'] ?: $branch['branch_name']),
            'fromAddr1' => (string) ($branch['address_line1'] ?? ''),
            'fromPlace' => trim((string) ($branch['city'] ?? '')) ?: 'Local City',
            'fromPincode' => (int) ($branch['pincode'] ?? 0),
            'actFromStateCode' => (int) $sellerStcd,
            'fromStateCode' => (int) $sellerStcd,
            'toGstin' => $buyerGstin,
            'toTrdName' => (string) ($customer['ledger_name'] ?? 'Walk-in Customer'),
            'toAddr1' => trim((string) ($customer['address'] ?? '')) ?: $toPlace,
            'toPlace' => $toPlace,
            'toPincode' => (int) ($customer['pincode'] ?? ($branch['pincode'] ?? 0)),
            'actToStateCode' => (int) $toStcd,
            'toStateCode' => (int) $toStcd,
            'transactionType' => 1,
            'totalValue' => round($totalTaxable, 2),
            'cgstValue' => round($totalCgst, 2),
            'sgstValue' => round($totalSgst, 2),
            'igstValue' => round($totalIgst, 2),
            'cessValue' => 0.0,
            'totInvValue' => round((float) $invoice['grand_total'], 2),
            'transporterId' => !empty($invoice['transporter_gstin']) ? $invoice['transporter_gstin'] : null,
            'transporterName' => !empty($invoice['transporter_name']) ? $invoice['transporter_name'] : null,
            'transMode' => !empty($invoice['transport_mode']) ? $invoice['transport_mode'] : null,
            'transDistance' => (string) (int) ($invoice['transport_distance_km'] ?? 0),
            'transDocNo' => !empty($invoice['transport_doc_no']) ? $invoice['transport_doc_no'] : null,
            'transDocDate' => !empty($invoice['transport_doc_date']) ? date('d/m/Y', strtotime((string) $invoice['transport_doc_date'])) : null,
            'vehicleNo' => $vehNo ?: null,
            'vehicleType' => !empty($invoice['vehicle_type']) ? $invoice['vehicle_type'] : 'R',
            'itemList' => $itemList,
        ], fn ($v) => $v !== null);
    }
}
