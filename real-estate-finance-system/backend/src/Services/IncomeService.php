<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\DatabaseConnection;
use App\Repositories\BankAccountRepository;
use App\Repositories\CashTransactionRepository;
use App\Repositories\IncomeCategoryRepository;
use App\Repositories\IncomeEntryRepository;
use App\Repositories\LedgerRepository;
use App\Support\Money;
use App\Support\Uuid;
use Throwable;

/**
 * Income & Expense (Part 11.8) reuses the exact bank/cash/ledger posting
 * pattern CollectionService and LandSaleService already established -
 * money received posts a bank deposit or cash receipt plus the matching
 * ledger entry, same as everywhere else in this app. The one addition is
 * the 'income' ledger_type itself: unlike the asset-account ledgers
 * (bank/cash/customer/principal/profit), it only ever posts debits - its
 * running balance is simply "total income recorded to date", a revenue
 * total rather than something that can be drawn down.
 */
final class IncomeService
{
    private const BANK_PAYMENT_METHODS = ['bank', 'upi', 'cheque'];
    private const MONEY_KEYS = ['amount'];
    private const INCOME_LEDGER_REFERENCE_ID = 'income';

    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly IncomeEntryRepository $entries,
        private readonly IncomeCategoryRepository $categories,
        private readonly BankAccountRepository $banks,
        private readonly CashTransactionRepository $cash,
        private readonly LedgerRepository $ledger,
    ) {
    }

    public function create(
        string $categoryId,
        string $entryDate,
        string $amount,
        string $paymentMethod,
        ?string $bankAccountId,
        ?string $billNumber,
        ?string $receiptNumber,
        ?string $narration,
        string $performedBy,
    ): array {
        if ($this->categories->findById($categoryId) === null) {
            throw new BusinessException('Income category not found.', 404);
        }

        $amountMinor = Money::toMinorUnits($amount);
        if ($amountMinor <= 0) {
            throw new BusinessException('Amount must be greater than zero.', 422);
        }

        $isBankPayment = in_array($paymentMethod, self::BANK_PAYMENT_METHODS, true);
        if ($isBankPayment && ($bankAccountId === null || $this->banks->findById($bankAccountId) === null)) {
            throw new BusinessException('A valid bank account is required for this payment method.', 422);
        }

        $pdo = $this->connection->pdo();
        $pdo->beginTransaction();

        try {
            $id = Uuid::v4();
            $now = gmdate('Y-m-d\TH:i:s\Z');

            $this->entries->insert([
                'id' => $id,
                'category_id' => $categoryId,
                'entry_date' => $entryDate,
                'amount' => $amountMinor,
                'payment_method' => $paymentMethod,
                'bank_account_id' => $isBankPayment ? $bankAccountId : null,
                'bill_number' => $billNumber,
                'receipt_number' => $receiptNumber,
                'narration' => $narration,
                'created_by' => $performedBy,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($isBankPayment) {
                $bank = $this->banks->findById($bankAccountId);
                $this->banks->updateBalance($bankAccountId, (int) $bank['current_balance'] + $amountMinor, $now);
                $this->banks->insertTransaction([
                    'bank_account_id' => $bankAccountId,
                    'transaction_type' => 'deposit',
                    'amount' => $amountMinor,
                    'reference_type' => 'income_entry',
                    'reference_id' => $id,
                    'narration' => $narration,
                    'transaction_date' => $entryDate,
                    'created_by' => $performedBy,
                ]);
                $this->ledger->post([
                    'ledger_type' => 'bank', 'reference_type' => 'bank_accounts', 'reference_id' => $bankAccountId,
                    'entry_date' => $entryDate, 'description' => 'Income received',
                    'debit_amount' => $amountMinor, 'credit_amount' => 0, 'payment_method' => $paymentMethod, 'narration' => $narration,
                ]);
            } else {
                $this->cash->insert([
                    'transaction_type' => 'receipt',
                    'amount' => $amountMinor,
                    'reference_type' => 'income_entry',
                    'reference_id' => $id,
                    'narration' => $narration,
                    'transaction_date' => $entryDate,
                    'created_by' => $performedBy,
                ]);
                $this->ledger->post([
                    'ledger_type' => 'cash', 'reference_type' => 'cash', 'reference_id' => 'cash',
                    'entry_date' => $entryDate, 'description' => 'Income received',
                    'debit_amount' => $amountMinor, 'credit_amount' => 0, 'payment_method' => $paymentMethod, 'narration' => $narration,
                ]);
            }

            $this->ledger->post([
                'ledger_type' => 'income', 'reference_type' => 'income_entries', 'reference_id' => self::INCOME_LEDGER_REFERENCE_ID,
                'entry_date' => $entryDate, 'description' => 'Income entry recorded',
                'debit_amount' => $amountMinor, 'credit_amount' => 0, 'payment_method' => $paymentMethod, 'narration' => $narration,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return Money::formatRow($this->entries->findById($id), self::MONEY_KEYS);
    }

    /** @return list<array<string,mixed>> */
    public function search(?string $dateFrom, ?string $dateTo, ?string $categoryId): array
    {
        return Money::formatRows($this->entries->search($dateFrom, $dateTo, $categoryId), self::MONEY_KEYS);
    }

    public function delete(string $id): void
    {
        $this->entries->softDelete($id, gmdate('Y-m-d\TH:i:s\Z'));
    }
}
