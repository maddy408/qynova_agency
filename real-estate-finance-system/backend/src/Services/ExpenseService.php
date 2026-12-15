<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\DatabaseConnection;
use App\Repositories\BankAccountRepository;
use App\Repositories\CashTransactionRepository;
use App\Repositories\ExpenseCategoryRepository;
use App\Repositories\ExpenseEntryRepository;
use App\Repositories\LedgerRepository;
use App\Support\Money;
use App\Support\Uuid;
use Throwable;

/**
 * Mirrors IncomeService exactly, with money flowing the other way: a bank
 * withdrawal or cash payment, and an 'expense' ledger_type that - like
 * 'income' - only ever posts debits, since it tracks a cumulative expense
 * total rather than a drawable balance.
 */
final class ExpenseService
{
    private const BANK_PAYMENT_METHODS = ['bank', 'upi', 'cheque'];
    private const MONEY_KEYS = ['amount'];
    private const EXPENSE_LEDGER_REFERENCE_ID = 'expense';

    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly ExpenseEntryRepository $entries,
        private readonly ExpenseCategoryRepository $categories,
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
        ?string $narration,
        string $performedBy,
    ): array {
        if ($this->categories->findById($categoryId) === null) {
            throw new BusinessException('Expense category not found.', 404);
        }

        $amountMinor = Money::toMinorUnits($amount);
        if ($amountMinor <= 0) {
            throw new BusinessException('Amount must be greater than zero.', 422);
        }

        $isBankPayment = in_array($paymentMethod, self::BANK_PAYMENT_METHODS, true);
        if ($isBankPayment) {
            if ($bankAccountId === null || ($bank = $this->banks->findById($bankAccountId)) === null) {
                throw new BusinessException('A valid bank account is required for this payment method.', 422);
            }
            if ($amountMinor > (int) $bank['current_balance']) {
                throw new BusinessException('Insufficient bank balance for this expense.', 422);
            }
        } elseif ($amountMinor > $this->cash->currentBalance()) {
            throw new BusinessException('Insufficient cash in hand for this expense.', 422);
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
                'narration' => $narration,
                'created_by' => $performedBy,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($isBankPayment) {
                $bank = $this->banks->findById($bankAccountId);
                $this->banks->updateBalance($bankAccountId, (int) $bank['current_balance'] - $amountMinor, $now);
                $this->banks->insertTransaction([
                    'bank_account_id' => $bankAccountId,
                    'transaction_type' => 'withdrawal',
                    'amount' => $amountMinor,
                    'reference_type' => 'expense_entry',
                    'reference_id' => $id,
                    'narration' => $narration,
                    'transaction_date' => $entryDate,
                    'created_by' => $performedBy,
                ]);
                $this->ledger->post([
                    'ledger_type' => 'bank', 'reference_type' => 'bank_accounts', 'reference_id' => $bankAccountId,
                    'entry_date' => $entryDate, 'description' => 'Expense paid',
                    'debit_amount' => 0, 'credit_amount' => $amountMinor, 'payment_method' => $paymentMethod, 'narration' => $narration,
                ]);
            } else {
                $this->cash->insert([
                    'transaction_type' => 'payment',
                    'amount' => $amountMinor,
                    'reference_type' => 'expense_entry',
                    'reference_id' => $id,
                    'narration' => $narration,
                    'transaction_date' => $entryDate,
                    'created_by' => $performedBy,
                ]);
                $this->ledger->post([
                    'ledger_type' => 'cash', 'reference_type' => 'cash', 'reference_id' => 'cash',
                    'entry_date' => $entryDate, 'description' => 'Expense paid',
                    'debit_amount' => 0, 'credit_amount' => $amountMinor, 'payment_method' => $paymentMethod, 'narration' => $narration,
                ]);
            }

            $this->ledger->post([
                'ledger_type' => 'expense', 'reference_type' => 'expense_entries', 'reference_id' => self::EXPENSE_LEDGER_REFERENCE_ID,
                'entry_date' => $entryDate, 'description' => 'Expense entry recorded',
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
