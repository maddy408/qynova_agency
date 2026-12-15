<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\LandRepository;
use App\Repositories\SellerRepository;
use App\Support\Money;
use App\Support\Uuid;

final class SellerService
{
    private const MONEY_KEYS = ['expected_amount', 'purchase_rate'];

    public function __construct(
        private readonly SellerRepository $sellers,
        private readonly LandRepository $lands,
    ) {
    }

    public function create(string $landId, string $sellerName, ?string $contact, ?string $address, string $expectedAmount, string $purchaseRate): array
    {
        if ($this->lands->findById($landId) === null) {
            throw new BusinessException('Land not found.', 404);
        }
        if (trim($sellerName) === '') {
            throw new BusinessException('Seller name is required.', 422);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $id = Uuid::v4();
        $this->sellers->insert([
            'id' => $id,
            'land_id' => $landId,
            'seller_name' => $sellerName,
            'contact' => $contact,
            'address' => $address,
            'expected_amount' => Money::toMinorUnits($expectedAmount),
            'purchase_rate' => Money::toMinorUnits($purchaseRate),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return Money::formatRow($this->sellers->findById($id), self::MONEY_KEYS);
    }

    /** @return list<array<string,mixed>> */
    public function listByLand(string $landId): array
    {
        if ($this->lands->findById($landId) === null) {
            throw new BusinessException('Land not found.', 404);
        }

        return Money::formatRows($this->sellers->listByLand($landId), self::MONEY_KEYS);
    }
}
