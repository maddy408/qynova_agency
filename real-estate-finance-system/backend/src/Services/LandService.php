<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\LandRateOfferRepository;
use App\Repositories\LandRepository;
use App\Support\LandValue;
use App\Support\Money;
use App\Support\Uuid;

final class LandService
{
    // 'sold' is deliberately excluded - a land only becomes sold through
    // LandSaleService::confirmSale, so a sold land always has a matching
    // land_sales row. Setting it directly here would let a land claim to
    // be sold with no sale record behind it.
    private const DIRECT_STATUSES = ['available', 'reserved', 'under_negotiation', 'closed'];
    private const LAND_MONEY_KEYS = ['rate_per_cent', 'total_land_value', 'best_buyer_offer', 'seller_expected_amount'];
    private const OFFER_MONEY_KEYS = ['rate_per_cent', 'total_value', 'profit_interest'];

    public function __construct(
        private readonly LandRepository $lands,
        private readonly LandRateOfferRepository $rateOffers,
    ) {
    }

    public function create(
        string $landName,
        ?string $location,
        ?string $surveyNumber,
        ?string $pattaNumber,
        ?string $ownerName,
        ?string $ownerMobile,
        string $totalCent,
        string $ratePerCent,
        ?string $notes,
    ): array {
        if (trim($landName) === '') {
            throw new BusinessException('Land name is required.', 422);
        }

        $centHundredths = LandValue::centToHundredths($totalCent);
        $rateMinor = Money::toMinorUnits($ratePerCent);
        if ($centHundredths <= 0) {
            throw new BusinessException('Total cent must be greater than zero.', 422);
        }
        if ($rateMinor < 0) {
            throw new BusinessException('Rate per cent cannot be negative.', 422);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $id = Uuid::v4();

        $this->lands->insert([
            'id' => $id,
            'land_name' => $landName,
            'location' => $location,
            'survey_number' => $surveyNumber,
            'patta_number' => $pattaNumber,
            'owner_name' => $ownerName,
            'owner_mobile' => $ownerMobile,
            'total_cent_hundredths' => $centHundredths,
            'rate_per_cent' => $rateMinor,
            'total_land_value' => LandValue::total($centHundredths, $rateMinor),
            'notes' => $notes,
            'status' => 'available',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->findByIdOrFail($id);
    }

    public function update(
        string $id,
        string $landName,
        ?string $location,
        ?string $surveyNumber,
        ?string $pattaNumber,
        ?string $ownerName,
        ?string $ownerMobile,
        string $totalCent,
        string $ratePerCent,
        ?string $notes,
    ): array {
        if (trim($landName) === '') {
            throw new BusinessException('Land name is required.', 422);
        }
        $this->findByIdOrFail($id);

        $centHundredths = LandValue::centToHundredths($totalCent);
        $rateMinor = Money::toMinorUnits($ratePerCent);

        $this->lands->update($id, [
            'land_name' => $landName,
            'location' => $location,
            'survey_number' => $surveyNumber,
            'patta_number' => $pattaNumber,
            'owner_name' => $ownerName,
            'owner_mobile' => $ownerMobile,
            'total_cent_hundredths' => $centHundredths,
            'rate_per_cent' => $rateMinor,
            'total_land_value' => LandValue::total($centHundredths, $rateMinor),
            'notes' => $notes,
        ], gmdate('Y-m-d\TH:i:s\Z'));

        return $this->findByIdOrFail($id);
    }

    public function setStatus(string $id, string $status): array
    {
        if (!in_array($status, self::DIRECT_STATUSES, true)) {
            throw new BusinessException('status must be one of: ' . implode(', ', self::DIRECT_STATUSES) . ' (a land becomes "sold" only by confirming a sale).', 422);
        }
        $land = $this->findByIdOrFail($id);
        if ($land['status'] === 'sold') {
            throw new BusinessException('A sold land\'s status cannot be changed.', 409);
        }

        $this->lands->setStatus($id, $status, gmdate('Y-m-d\TH:i:s\Z'));

        return $this->findByIdOrFail($id);
    }

    public function findByIdOrFail(string $id): array
    {
        $land = $this->lands->findById($id);
        if ($land === null) {
            throw new BusinessException('Land not found.', 404);
        }

        return Money::formatRow($this->withCentDisplay($land), self::LAND_MONEY_KEYS);
    }

    public function delete(string $id): void
    {
        $this->findByIdOrFail($id);
        $this->lands->softDelete($id, gmdate('Y-m-d\TH:i:s\Z'));
    }

    /** @return list<array<string,mixed>> */
    public function search(?string $query, ?string $status): array
    {
        $rows = array_map(fn (array $row) => $this->withCentDisplay($row), $this->lands->search($query, $status));

        return Money::formatRows($rows, self::LAND_MONEY_KEYS);
    }

    public function addRateOffer(string $landId, string $personName, ?string $mobile, string $cent, string $ratePerCent, ?string $profitInterest, ?string $remarks): array
    {
        $this->findByIdOrFail($landId);
        if (trim($personName) === '') {
            throw new BusinessException('Person name is required.', 422);
        }

        $centHundredths = LandValue::centToHundredths($cent);
        $rateMinor = Money::toMinorUnits($ratePerCent);

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $this->rateOffers->insert([
            'id' => Uuid::v4(),
            'land_id' => $landId,
            'person_name' => $personName,
            'mobile' => $mobile,
            'cent_hundredths' => $centHundredths,
            'rate_per_cent' => $rateMinor,
            'total_value' => LandValue::total($centHundredths, $rateMinor),
            'profit_interest' => $profitInterest !== null ? Money::toMinorUnits($profitInterest) : null,
            'remarks' => $remarks,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->rateOfferSummary($landId);
    }

    /** @return array{offers: list<array<string,mixed>>, highest_rate: ?string, lowest_rate: ?string, average_rate: ?string} */
    public function rateOfferSummary(string $landId): array
    {
        $this->findByIdOrFail($landId);
        $offers = $this->rateOffers->listByLand($landId);

        $rates = array_map(static fn (array $o) => (int) $o['rate_per_cent'], $offers);

        return [
            'offers' => Money::formatRows(array_map(fn (array $row) => $this->withCentDisplay($row, 'cent_hundredths'), $offers), self::OFFER_MONEY_KEYS),
            'highest_rate' => $rates === [] ? null : Money::toDecimalString(max($rates)),
            'lowest_rate' => $rates === [] ? null : Money::toDecimalString(min($rates)),
            'average_rate' => $rates === [] ? null : Money::toDecimalString((int) round(array_sum($rates) / count($rates))),
        ];
    }

    private function withCentDisplay(array $row, string $key = 'total_cent_hundredths'): array
    {
        $row['total_cent'] = LandValue::hundredthsToCentString((int) $row[$key]);

        return $row;
    }
}
