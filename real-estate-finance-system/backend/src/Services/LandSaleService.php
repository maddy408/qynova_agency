<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\DatabaseConnection;
use App\Repositories\BankAccountRepository;
use App\Repositories\BuyerRepository;
use App\Repositories\CashTransactionRepository;
use App\Repositories\LandRepository;
use App\Repositories\LandSaleRepository;
use App\Repositories\LedgerRepository;
use App\Repositories\SellerRepository;
use App\Support\LandValue;
use App\Support\Money;
use App\Support\Uuid;
use Throwable;

/**
 * The Land Sale Workflow (Part 11.13): select land, compare buyer offers,
 * confirm a sale (which is the only way a land's status becomes "sold"),
 * then collect advance/balance/installment payments against it the same
 * way CollectionService does for Finance documents. A land_sales row is
 * permanent once created - Part 11.13 explicitly forbids deleting sold
 * land history.
 */
final class LandSaleService
{
    private const BANK_PAYMENT_METHODS = ['bank', 'upi', 'cheque'];
    private const SALE_MONEY_KEYS = ['purchase_rate', 'sale_amount', 'advance_amount', 'balance_amount', 'profit_amount', 'amount_collected'];

    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly LandSaleRepository $sales,
        private readonly LandRepository $lands,
        private readonly SellerRepository $sellers,
        private readonly BuyerRepository $buyers,
        private readonly BankAccountRepository $banks,
        private readonly CashTransactionRepository $cash,
        private readonly LedgerRepository $ledger,
    ) {
    }

    public function confirmSale(
        string $landId,
        ?string $sellerId,
        string $buyerId,
        string $saleAmount,
        string $saleDate,
        ?string $agreementDetails,
        string $performedBy,
    ): array {
        $land = $this->lands->findById($landId);
        if ($land === null) {
            throw new BusinessException('Land not found.', 404);
        }
        if ($land['status'] === 'sold') {
            throw new BusinessException('This land has already been sold.', 409);
        }

        $buyer = $this->buyers->findById($buyerId);
        if ($buyer === null || ($buyer['land_id'] !== null && $buyer['land_id'] !== $landId)) {
            throw new BusinessException('That buyer offer was not found on this land.', 422);
        }

        $now = gmdate('Y-m-d\TH:i:s\Z');
        if ($buyer['land_id'] === null) {
            $this->buyers->assignToLand($buyerId, $landId, $now);
        }

        $purchaseRateMinor = (int) $land['rate_per_cent'];
        if ($sellerId !== null) {
            $seller = $this->sellers->findById($sellerId);
            if ($seller === null || $seller['land_id'] !== $landId) {
                throw new BusinessException('That seller was not found on this land.', 422);
            }
            $purchaseRateMinor = (int) $seller['purchase_rate'];
        }

        $saleAmountMinor = Money::toMinorUnits($saleAmount);
        if ($saleAmountMinor <= 0) {
            throw new BusinessException('Sale amount must be greater than zero.', 422);
        }

        $purchaseTotal = LandValue::total((int) $land['total_cent_hundredths'], $purchaseRateMinor);
        $profitAmount = $saleAmountMinor - $purchaseTotal;

        $pdo = $this->connection->pdo();
        $pdo->beginTransaction();

        try {
            $saleId = Uuid::v4();
            $now = gmdate('Y-m-d\TH:i:s\Z');

            $this->sales->insert([
                'id' => $saleId,
                'land_id' => $landId,
                'seller_id' => $sellerId,
                'buyer_id' => $buyerId,
                'purchase_rate' => $purchaseRateMinor,
                'sale_amount' => $saleAmountMinor,
                'advance_amount' => 0,
                'balance_amount' => $saleAmountMinor,
                'profit_amount' => $profitAmount,
                'sale_date' => $saleDate,
                'agreement_details' => $agreementDetails,
                'status' => 'confirmed',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->lands->setStatus($landId, 'sold', $now);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->findByIdOrFail($saleId);
    }

    public function findByIdOrFail(string $id): array
    {
        $sale = $this->sales->findById($id);
        if ($sale === null) {
            throw new BusinessException('Land sale not found.', 404);
        }

        return Money::formatRow($sale, self::SALE_MONEY_KEYS);
    }

    /** @return list<array<string,mixed>> */
    public function listByLand(string $landId): array
    {
        return Money::formatRows($this->sales->listByLand($landId), self::SALE_MONEY_KEYS);
    }

    /** @return list<array<string,mixed>> */
    public function listAll(): array
    {
        return Money::formatRows($this->sales->listAll(), self::SALE_MONEY_KEYS);
    }

    public function recordPayment(
        string $landSaleId,
        string $paymentType,
        string $amount,
        string $paymentDate,
        string $paymentMethod,
        ?string $bankAccountId,
        ?string $narration,
        string $performedBy,
    ): array {
        $sale = $this->sales->findById($landSaleId);
        if ($sale === null) {
            throw new BusinessException('Land sale not found.', 404);
        }

        $amountMinor = Money::toMinorUnits($amount);
        if ($amountMinor <= 0) {
            throw new BusinessException('Amount must be greater than zero.', 422);
        }

        $outstanding = (int) $sale['sale_amount'] - (int) $sale['amount_collected'];
        if ($amountMinor > $outstanding) {
            throw new BusinessException('Amount (' . Money::toDecimalString($amountMinor) . ') exceeds the outstanding balance (' . Money::toDecimalString($outstanding) . ').', 422);
        }

        $isBankPayment = in_array($paymentMethod, self::BANK_PAYMENT_METHODS, true);
        if ($isBankPayment && ($bankAccountId === null || $this->banks->findById($bankAccountId) === null)) {
            throw new BusinessException('A valid bank account is required for this payment method.', 422);
        }

        $pdo = $this->connection->pdo();
        $pdo->beginTransaction();

        try {
            $now = gmdate('Y-m-d\TH:i:s\Z');

            $this->sales->insertPayment([
                'land_sale_id' => $landSaleId,
                'payment_type' => $paymentType,
                'amount' => $amountMinor,
                'payment_date' => $paymentDate,
                'payment_method' => $paymentMethod,
                'narration' => $narration,
            ]);

            if ($isBankPayment) {
                $bank = $this->banks->findById($bankAccountId);
                $this->banks->updateBalance($bankAccountId, (int) $bank['current_balance'] + $amountMinor, $now);
                $this->banks->insertTransaction([
                    'bank_account_id' => $bankAccountId,
                    'transaction_type' => 'deposit',
                    'amount' => $amountMinor,
                    'reference_type' => 'land_sale',
                    'reference_id' => $landSaleId,
                    'narration' => $narration,
                    'transaction_date' => $paymentDate,
                    'created_by' => $performedBy,
                ]);
                $this->ledger->post([
                    'ledger_type' => 'bank', 'reference_type' => 'bank_accounts', 'reference_id' => $bankAccountId,
                    'entry_date' => $paymentDate, 'description' => 'Land sale payment received',
                    'debit_amount' => $amountMinor, 'credit_amount' => 0, 'payment_method' => $paymentMethod, 'narration' => $narration,
                ]);
            } else {
                $this->cash->insert([
                    'transaction_type' => 'receipt',
                    'amount' => $amountMinor,
                    'reference_type' => 'land_sale',
                    'reference_id' => $landSaleId,
                    'narration' => $narration,
                    'transaction_date' => $paymentDate,
                    'created_by' => $performedBy,
                ]);
                $this->ledger->post([
                    'ledger_type' => 'cash', 'reference_type' => 'cash', 'reference_id' => 'cash',
                    'entry_date' => $paymentDate, 'description' => 'Land sale payment received',
                    'debit_amount' => $amountMinor, 'credit_amount' => 0, 'payment_method' => $paymentMethod, 'narration' => $narration,
                ]);
            }

            $this->ledger->post([
                'ledger_type' => 'land_sale', 'reference_type' => 'land_sales', 'reference_id' => $landSaleId,
                'entry_date' => $paymentDate, 'description' => ucfirst($paymentType) . ' received',
                'debit_amount' => $amountMinor, 'credit_amount' => 0, 'payment_method' => $paymentMethod, 'narration' => $narration,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->findByIdOrFail($landSaleId);
    }

    /** @return list<array<string,mixed>> */
    public function listPayments(string $landSaleId): array
    {
        $this->findByIdOrFail($landSaleId);

        return Money::formatRows($this->sales->listPayments($landSaleId), ['amount']);
    }
}
