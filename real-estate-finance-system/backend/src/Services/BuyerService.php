<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\BuyerRepository;
use App\Repositories\LandRepository;
use App\Support\LandValue;
use App\Support\Money;
use App\Support\Uuid;

final class BuyerService
{
    private const MONEY_KEYS = ['offer_amount', 'advance', 'balance', 'desired_rate_per_cent'];

    public function __construct(
        private readonly BuyerRepository $buyers,
        private readonly LandRepository $lands,
    ) {
    }

    public function create(string $landId, string $buyerName, ?string $contact, ?string $address, string $offerAmount, string $advance): array
    {
        if ($this->lands->findById($landId) === null) {
            throw new BusinessException('Land not found.', 404);
        }
        if (trim($buyerName) === '') {
            throw new BusinessException('Buyer name is required.', 422);
        }

        $offerMinor = Money::toMinorUnits($offerAmount);
        $advanceMinor = Money::toMinorUnits($advance);
        if ($advanceMinor > $offerMinor) {
            throw new BusinessException('Advance cannot exceed the offer amount.', 422);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $id = Uuid::v4();
        $this->buyers->insert([
            'id' => $id,
            'land_id' => $landId,
            'buyer_name' => $buyerName,
            'contact' => $contact,
            'address' => $address,
            'offer_amount' => $offerMinor,
            'advance' => $advanceMinor,
            'balance' => $offerMinor - $advanceMinor,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return Money::formatRow($this->buyers->findById($id), self::MONEY_KEYS);
    }

    public function createIndependent(
        string $buyerName,
        ?string $contact,
        ?string $address,
        string $desiredCent,
        string $desiredRatePerCent,
        string $advance = '0',
    ): array {
        if (trim($buyerName) === '') {
            throw new BusinessException('Buyer name is required.', 422);
        }

        $centHundredths = LandValue::centToHundredths($desiredCent);
        $rateMinor = Money::toMinorUnits($desiredRatePerCent);
        $offerMinor = LandValue::total($centHundredths, $rateMinor);
        $advanceMinor = Money::toMinorUnits($advance);
        if ($advanceMinor > $offerMinor) {
            throw new BusinessException('Advance cannot exceed the offer amount.', 422);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $id = Uuid::v4();
        $this->buyers->insert([
            'id' => $id,
            'land_id' => null,
            'buyer_name' => $buyerName,
            'contact' => $contact,
            'address' => $address,
            'offer_amount' => $offerMinor,
            'advance' => $advanceMinor,
            'balance' => $offerMinor - $advanceMinor,
            'desired_cent_hundredths' => $centHundredths,
            'desired_rate_per_cent' => $rateMinor,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->formatBuyer($this->buyers->findById($id));
    }

    /** @return list<array<string,mixed>> */
    public function listAll(): array
    {
        return array_map(fn (array $row) => $this->formatBuyer($row), $this->buyers->listAll());
    }

    private function formatBuyer(array $row): array
    {
        if (isset($row['desired_cent_hundredths']) && $row['desired_cent_hundredths'] !== null) {
            $row['desired_cent'] = LandValue::hundredthsToCent((int) $row['desired_cent_hundredths']);
        } else {
            $row['desired_cent'] = null;
        }

        return Money::formatRow($row, self::MONEY_KEYS);
    }

    /** @return list<array<string,mixed>> */
    public function listByLand(string $landId): array
    {
        if ($this->lands->findById($landId) === null) {
            throw new BusinessException('Land not found.', 404);
        }

        return Money::formatRows($this->buyers->listByLand($landId), self::MONEY_KEYS);
    }

    public function findByIdOrFail(string $id): array
    {
        $buyer = $this->buyers->findById($id);
        if ($buyer === null) {
            throw new BusinessException('Buyer not found.', 404);
        }

        return $buyer;
    }
}
