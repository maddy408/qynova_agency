<?php

declare(strict_types=1);

namespace App\Services;

/**
 * GSTIN format validation and state-code extraction. A GSTIN's first two
 * digits ARE the GST-notified state code of the registration — the single
 * most reliable source for SellerDtls.Stcd / BuyerDtls.Stcd / BuyerDtls.POS,
 * no free-text state-name guessing needed (same GSTIN regex already used by
 * CustomerController's bulk import validation).
 */
class GstStateCodeHelper
{
    private const GSTIN_REGEX = '/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/';

    /** @var array<string,string> GST-notified 2-digit state/UT codes, for display only — never used to gate validation. */
    private const STATE_NAMES = [
        '01' => 'Jammu and Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab',
        '04' => 'Chandigarh', '05' => 'Uttarakhand', '06' => 'Haryana', '07' => 'Delhi',
        '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim',
        '12' => 'Arunachal Pradesh', '13' => 'Nagaland', '14' => 'Manipur', '15' => 'Mizoram',
        '16' => 'Tripura', '17' => 'Meghalaya', '18' => 'Assam', '19' => 'West Bengal',
        '20' => 'Jharkhand', '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh',
        '24' => 'Gujarat', '25' => 'Daman and Diu', '26' => 'Dadra and Nagar Haveli',
        '27' => 'Maharashtra', '28' => 'Andhra Pradesh (Old)', '29' => 'Karnataka', '30' => 'Goa',
        '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry',
        '35' => 'Andaman and Nicobar Islands', '36' => 'Telangana', '37' => 'Andhra Pradesh',
        '38' => 'Ladakh', '97' => 'Other Territory', '99' => 'Centre Jurisdiction',
    ];

    public static function isValidGstin(?string $gstin): bool
    {
        if ($gstin === null) {
            return false;
        }
        return preg_match(self::GSTIN_REGEX, strtoupper(trim($gstin))) === 1;
    }

    public static function stateCodeFromGstin(?string $gstin): ?string
    {
        if (!self::isValidGstin($gstin)) {
            return null;
        }
        return substr(strtoupper(trim((string) $gstin)), 0, 2);
    }

    public static function stateName(?string $code): string
    {
        return self::STATE_NAMES[$code] ?? 'Unknown';
    }
}
