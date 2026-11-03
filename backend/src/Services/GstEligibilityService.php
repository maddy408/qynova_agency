<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Mechanically-checkable eligibility only (GST bill, a real buyer GSTIN, a
 * completed invoice, not already generated). Whether a given transaction is
 * *legally required* to carry an e-invoice depends on the seller's aggregate
 * turnover and the current GST Council notification thresholds — a
 * business/legal determination this app cannot verify on its own, so it is
 * never assumed true. Generation is always an explicit user action, never
 * automatic just because a GSTIN is present.
 *
 * No network calls here — this used to live inside GstEInvoiceService
 * alongside a live GSP API client; that client is gone (this project uses
 * the official GST portals' manual bulk JSON upload instead), but these
 * eligibility checks are still needed by the export flow.
 */
class GstEligibilityService
{
    public function checkEinvoiceEligibility(array $invoice, ?array $customer): array
    {
        $reasons = [];
        if (($invoice['status'] ?? null) !== 'completed') {
            $reasons[] = 'Invoice must be completed (not held/cancelled) before generating an e-invoice.';
        }
        if (($invoice['bill_type'] ?? null) !== 'gst') {
            $reasons[] = 'E-Invoice only applies to GST bills, not Non-GST/estimate bills.';
        }
        if (empty($customer['gstin'] ?? null)) {
            $reasons[] = 'Customer has no GSTIN on file — e-invoice requires a registered B2B buyer.';
        } elseif (!GstStateCodeHelper::isValidGstin($customer['gstin'])) {
            $reasons[] = 'Customer GSTIN is not a valid 15-character GSTIN.';
        }
        if (($invoice['einvoice_status'] ?? 'not_generated') === 'generated') {
            $reasons[] = 'An e-invoice (IRN) already exists for this invoice.';
        }
        if (($invoice['status'] ?? null) === 'cancelled' || ($invoice['status'] ?? null) === 'deleted') {
            $reasons[] = 'Cancelled or deleted invoices are not eligible for e-invoice generation.';
        }
        return ['eligible' => empty($reasons), 'reasons' => $reasons];
    }

    public function checkEwayBillEligibility(array $invoice, ?array $customer): array
    {
        $reasons = [];
        if (($invoice['status'] ?? null) !== 'completed') {
            $reasons[] = 'Invoice must be completed before generating an E-Way Bill.';
        }
        if (($invoice['bill_type'] ?? null) !== 'gst') {
            $reasons[] = 'E-Way Bill only applies to GST bills.';
        }
        // The statutory E-Way Bill threshold (currently ₹50,000 consignment
        // value in most states) is a real legal rule, not a guess — but
        // state-specific variations exist (some states/goods require one
        // below ₹50,000 too), so this only blocks the obviously-under-
        // threshold case; it does not claim to be the authority on every
        // state's exact rule.
        if ((float) ($invoice['grand_total'] ?? 0) < 50000) {
            $reasons[] = 'Consignment value is under ₹50,000 — confirm your state\'s E-Way Bill threshold before generating one anyway.';
        }
        if (($invoice['eway_bill_status'] ?? 'not_generated') === 'generated') {
            $reasons[] = 'An E-Way Bill already exists for this invoice.';
        }
        if (($invoice['status'] ?? null) === 'cancelled' || ($invoice['status'] ?? null) === 'deleted') {
            $reasons[] = 'Cancelled or deleted invoices are not eligible for E-Way Bill generation.';
        }
        return ['eligible' => empty($reasons), 'reasons' => $reasons];
    }
}
