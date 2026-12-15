<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\ExpenseCategoryRepository;
use App\Support\Uuid;
use PDOException;

final class ExpenseCategoryService
{
    public function __construct(private readonly ExpenseCategoryRepository $categories)
    {
    }

    public function create(string $name): array
    {
        if (trim($name) === '') {
            throw new BusinessException('Category name is required.', 422);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        $id = Uuid::v4();

        try {
            $this->categories->insert(['id' => $id, 'name' => $name, 'created_at' => $now, 'updated_at' => $now]);
        } catch (PDOException $e) {
            throw new BusinessException("Category \"{$name}\" already exists.", 409, previous: $e);
        }

        return $this->categories->findById($id);
    }

    /** @return list<array<string,mixed>> */
    public function listAll(): array
    {
        return $this->categories->listAll();
    }

    public function findByIdOrFail(string $id): array
    {
        $category = $this->categories->findById($id);
        if ($category === null) {
            throw new BusinessException('Expense category not found.', 404);
        }

        return $category;
    }
}
