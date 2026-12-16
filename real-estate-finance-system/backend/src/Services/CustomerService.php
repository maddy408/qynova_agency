<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\CustomerRepository;
use App\Support\Uuid;

final class CustomerService
{
    public function __construct(private readonly CustomerRepository $customers)
    {
    }

    public function create(string $name, ?string $mobile, ?string $alternateMobile, ?string $address, ?string $city, ?string $notes): array
    {
        $this->validateName($name);
        $mobile = $this->normalizeMobile($mobile);
        $this->validateUniqueMobile($mobile);

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $customer = [
            'id' => Uuid::v4(),
            'customer_code' => $this->customers->nextCustomerCode(),
            'name' => $name,
            'mobile' => $mobile,
            'alternate_mobile' => $alternateMobile,
            'address' => $address,
            'city' => $city,
            'notes' => $notes,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $this->customers->insert($customer);

        return $this->customers->findById($customer['id']);
    }

    public function update(string $id, string $name, ?string $mobile, ?string $alternateMobile, ?string $address, ?string $city, ?string $notes): array
    {
        $this->validateName($name);
        $this->findByIdOrFail($id);
        $mobile = $this->normalizeMobile($mobile);
        $this->validateUniqueMobile($mobile, $id);

        $this->customers->update($id, [
            'name' => $name,
            'mobile' => $mobile,
            'alternate_mobile' => $alternateMobile,
            'address' => $address,
            'city' => $city,
            'notes' => $notes,
        ], gmdate('Y-m-d\TH:i:s\Z'));

        return $this->customers->findById($id);
    }

    public function setStatus(string $id, string $status): array
    {
        if (!in_array($status, ['active', 'inactive'], true)) {
            throw new BusinessException('status must be "active" or "inactive".', 422);
        }
        $this->findByIdOrFail($id);
        $this->customers->setStatus($id, $status, gmdate('Y-m-d\TH:i:s\Z'));

        return $this->customers->findById($id);
    }

    public function findByIdOrFail(string $id): array
    {
        $customer = $this->customers->findById($id);
        if ($customer === null) {
            throw new BusinessException('Customer not found.', 404);
        }

        return $customer;
    }

    public function delete(string $id): void
    {
        $this->findByIdOrFail($id);
        if ($this->customers->hasLoans($id)) {
            throw new BusinessException('Cannot delete customer with existing loan records.', 409);
        }
        $this->customers->softDelete($id, gmdate('Y-m-d\TH:i:s\Z'));
    }

    /** @return list<array<string,mixed>> */
    public function search(?string $query): array
    {
        return $this->customers->search($query);
    }

    private function validateName(string $name): void
    {
        if (trim($name) === '') {
            throw new BusinessException('Customer name is required.', 422);
        }
    }

    private function normalizeMobile(?string $mobile): ?string
    {
        if ($mobile === null) {
            return null;
        }
        $trimmed = trim($mobile);

        return $trimmed === '' ? null : $trimmed;
    }

    private function validateUniqueMobile(?string $mobile, ?string $excludeId = null): void
    {
        if ($mobile === null) {
            return;
        }
        if (!preg_match('/^[6-9]\d{9}$/', $mobile)) {
            throw new BusinessException('Mobile number must be a valid 10-digit number starting with 6, 7, 8, or 9.', 422);
        }
        if ($this->customers->findByMobile($mobile, $excludeId) !== null) {
            throw new BusinessException("A customer with mobile number \"{$mobile}\" already exists.", 409);
        }
    }
}
