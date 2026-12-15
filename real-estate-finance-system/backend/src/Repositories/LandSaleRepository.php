<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database\DatabaseConnection;
use App\Support\Uuid;
use PDO;

final class LandSaleRepository
{
    private PDO $pdo;

    private const LIST_SELECT = "
        SELECT ls.*, l.land_name, l.survey_number, b.buyer_name, s.seller_name,
               COALESCE((SELECT SUM(amount) FROM land_sale_payments WHERE land_sale_id = ls.id), 0) AS amount_collected
        FROM land_sales ls
        JOIN lands l ON l.id = ls.land_id
        JOIN buyers b ON b.id = ls.buyer_id
        LEFT JOIN sellers s ON s.id = ls.seller_id
    ";

    public function __construct(DatabaseConnection $connection)
    {
        $this->pdo = $connection->pdo();
    }

    public function insert(array $sale): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO land_sales (id, land_id, seller_id, buyer_id, purchase_rate, sale_amount, advance_amount, balance_amount,
                profit_amount, sale_date, agreement_details, status, created_at, updated_at)
             VALUES (:id, :land_id, :seller_id, :buyer_id, :purchase_rate, :sale_amount, :advance_amount, :balance_amount,
                :profit_amount, :sale_date, :agreement_details, :status, :created_at, :updated_at)'
        );
        $stmt->execute($sale);
    }

    /** @return array<string,mixed>|null */
    public function findById(string $id): ?array
    {
        $stmt = $this->pdo->prepare(self::LIST_SELECT . ' WHERE ls.id = :id');
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function listByLand(string $landId): array
    {
        $stmt = $this->pdo->prepare(self::LIST_SELECT . ' WHERE ls.land_id = :id ORDER BY ls.created_at DESC');
        $stmt->execute(['id' => $landId]);

        return $stmt->fetchAll();
    }

    /** @return list<array<string,mixed>> */
    public function listAll(): array
    {
        return $this->pdo->query(self::LIST_SELECT . ' ORDER BY ls.created_at DESC')->fetchAll();
    }

    public function insertPayment(array $payment): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO land_sale_payments (id, land_sale_id, payment_type, amount, payment_date, payment_method, narration, created_at)
             VALUES (:id, :land_sale_id, :payment_type, :amount, :payment_date, :payment_method, :narration, :created_at)'
        );
        $stmt->execute($payment + ['id' => Uuid::v4(), 'created_at' => gmdate('Y-m-d\TH:i:s\Z')]);
    }

    /** @return list<array<string,mixed>> */
    public function listPayments(string $landSaleId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM land_sale_payments WHERE land_sale_id = :id ORDER BY payment_date DESC, created_at DESC');
        $stmt->execute(['id' => $landSaleId]);

        return $stmt->fetchAll();
    }
}
