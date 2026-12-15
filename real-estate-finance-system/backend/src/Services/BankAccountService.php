<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\DatabaseConnection;
use App\Repositories\BankAccountRepository;
use App\Repositories\LedgerRepository;
use App\Support\Money;
use App\Support\Uuid;
use Throwable;

final class BankAccountService
{
    private const MONEY_KEYS = ['opening_balance', 'current_balance'];

    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly BankAccountRepository $banks,
        private readonly LedgerRepository $ledger,
    ) {
    }

    public function create(string $accountName, ?string $bankName, ?string $accountNumber, ?string $ifscCode, string $openingBalance): array
    {
        if (trim($accountName) === '') {
            throw new BusinessException('Account name is required.', 422);
        }

        $opening = Money::toMinorUnits($openingBalance);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $id = Uuid::v4();

        $this->banks->insert([
            'id' => $id,
            'account_name' => $accountName,
            'bank_name' => $bankName,
            'account_number' => $accountNumber,
            'ifsc_code' => $ifscCode,
            'opening_balance' => $opening,
            'current_balance' => $opening,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($opening !== 0) {
            $this->ledger->post([
                'ledger_type' => 'bank', 'reference_type' => 'bank_accounts', 'reference_id' => $id,
                'entry_date' => gmdate('Y-m-d'), 'description' => 'Opening balance',
                'debit_amount' => $opening, 'credit_amount' => 0, 'payment_method' => null, 'narration' => null,
            ]);
        }

        return Money::formatRow($this->banks->findById($id), self::MONEY_KEYS);
    }

    /** @return list<array<string,mixed>> */
    public function listAll(): array
    {
        return Money::formatRows($this->banks->listAll(), self::MONEY_KEYS);
    }

    public function findByIdOrFail(string $id): array
    {
        $account = $this->banks->findById($id);
        if ($account === null) {
            throw new BusinessException('Bank account not found.', 404);
        }

        return $account;
    }

    public function deposit(string $id, string $amount, ?string $narration, string $performedBy): array
    {
        return $this->applyTransaction($id, 'deposit', Money::toMinorUnits($amount), $narration, $performedBy);
    }

    public function withdraw(string $id, string $amount, ?string $narration, string $performedBy): array
    {
        $account = $this->findByIdOrFail($id);
        $minorAmount = Money::toMinorUnits($amount);
        if ($minorAmount > (int) $account['current_balance']) {
            throw new BusinessException('Insufficient balance for this withdrawal.', 422);
        }

        return $this->applyTransaction($id, 'withdrawal', $minorAmount, $narration, $performedBy);
    }

    /** @return list<array<string,mixed>> */
    public function listTransactions(string $id): array
    {
        $this->findByIdOrFail($id);

        return Money::formatRows($this->banks->listTransactions($id), ['amount']);
    }

    public function update(string $id, string $accountName, ?string $bankName, ?string $accountNumber, ?string $ifscCode): array
    {
        if (trim($accountName) === '') {
            throw new BusinessException('Account name is required.', 422);
        }
        $this->findByIdOrFail($id);
        $this->banks->update($id, [
            'account_name' => $accountName,
            'bank_name' => $bankName,
            'account_number' => $accountNumber,
            'ifsc_code' => $ifscCode,
        ], gmdate('Y-m-d\TH:i:s\Z'));

        return $this->findByIdOrFail($id);
    }

    public function delete(string $id): void
    {
        $this->findByIdOrFail($id);
        $this->banks->softDelete($id, gmdate('Y-m-d\TH:i:s\Z'));
    }

    private function applyTransaction(string $id, string $type, int $amount, ?string $narration, string $performedBy): array
    {
        if ($amount <= 0) {
            throw new BusinessException('Amount must be greater than zero.', 422);
        }

        $account = $this->findByIdOrFail($id);
        $pdo = $this->connection->pdo();
        $pdo->beginTransaction();

        try {
            $now = gmdate('Y-m-d\TH:i:s\Z');
            $today = gmdate('Y-m-d');
            $newBalance = $type === 'deposit'
                ? (int) $account['current_balance'] + $amount
                : (int) $account['current_balance'] - $amount;

            $this->banks->updateBalance($id, $newBalance, $now);
            $this->banks->insertTransaction([
                'bank_account_id' => $id,
                'transaction_type' => $type,
                'amount' => $amount,
                'reference_type' => 'manual',
                'reference_id' => null,
                'narration' => $narration,
                'transaction_date' => $today,
                'created_by' => $performedBy,
            ]);

            $this->ledger->post([
                'ledger_type' => 'bank', 'reference_type' => 'bank_accounts', 'reference_id' => $id,
                'entry_date' => $today, 'description' => $type === 'deposit' ? 'Deposit' : 'Withdrawal',
                'debit_amount' => $type === 'deposit' ? $amount : 0,
                'credit_amount' => $type === 'withdrawal' ? $amount : 0,
                'payment_method' => null, 'narration' => $narration,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return Money::formatRow($this->banks->findById($id), self::MONEY_KEYS);
    }
}
