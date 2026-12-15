<?php

declare(strict_types=1);

namespace LicenseServer\Services;

use LicenseServer\Repositories\CustomerRepository;
use LicenseServer\Support\Uuid;

final class CustomerService
{
    public function __construct(private readonly CustomerRepository $customers)
    {
    }

    public function create(string $name, ?string $email, ?string $phone, ?string $address, ?string $notes): array
    {
        $this->validateName($name);

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $customer = [
            'id' => Uuid::v4(),
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'address' => $address,
            'notes' => $notes,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $this->customers->insert($customer);

        return $customer;
    }

    public function update(string $id, string $name, ?string $email, ?string $phone, ?string $address, ?string $notes): array
    {
        $this->validateName($name);

        if ($this->customers->findById($id) === null) {
            throw new LicenseServerException('Customer not found.', 404);
        }

        $updatedAt = gmdate('Y-m-d\TH:i:s\Z');
        $this->customers->update($id, compact('name', 'email', 'phone', 'address', 'notes'), $updatedAt);

        return $this->customers->findById($id);
    }

    public function findById(string $id): array
    {
        $customer = $this->customers->findById($id);
        if ($customer === null) {
            throw new LicenseServerException('Customer not found.', 404);
        }

        return $customer;
    }

    /** @return list<array<string,mixed>> */
    public function search(?string $query): array
    {
        return $this->customers->search($query);
    }

    private function validateName(string $name): void
    {
        if (trim($name) === '') {
            throw new LicenseServerException('Customer name is required.', 422);
        }
    }
}
