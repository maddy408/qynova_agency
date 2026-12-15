<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\CashTransactionRepository;
use App\Repositories\LedgerRepository;
use App\Support\Money;

final class CashService
{
    private const CASH_LEDGER_REFERENCE_ID = 'cash';

    public function __construct(
        private readonly CashTransactionRepository $cash,
        private readonly LedgerRepository $ledger,
    ) {
    }

    public function balance(): string
    {
        return Money::toDecimalString($this->cash->currentBalance());
    }

    /** @return list<array<string,mixed>> */
    public function recent(int $limit = 100): array
    {
        return Money::formatRows($this->cash->listRecent($limit), ['amount']);
    }

    public function receipt(string $amount, ?string $narration, string $performedBy): void
    {
        $this->record('receipt', $amount, $narration, $performedBy);
    }

    public function payment(string $amount, ?string $narration, string $performedBy): void
    {
        $minorAmount = Money::toMinorUnits($amount);
        if ($minorAmount > $this->cash->currentBalance()) {
            throw new BusinessException('Insufficient cash in hand for this payment.', 422);
        }

        $this->record('payment', $amount, $narration, $performedBy);
    }

    public function deleteTransaction(string $id): void
    {
        $this->cash->deleteById($id);
    }

    private function record(string $type, string $amount, ?string $narration, string $performedBy): void
    {
        $minorAmount = Money::toMinorUnits($amount);
        if ($minorAmount <= 0) {
            throw new BusinessException('Amount must be greater than zero.', 422);
        }

        $today = gmdate('Y-m-d');
        $this->cash->insert([
            'transaction_type' => $type,
            'amount' => $minorAmount,
            'reference_type' => 'manual',
            'reference_id' => null,
            'narration' => $narration,
            'transaction_date' => $today,
            'created_by' => $performedBy,
        ]);

        $this->ledger->post([
            'ledger_type' => 'cash', 'reference_type' => 'cash', 'reference_id' => self::CASH_LEDGER_REFERENCE_ID,
            'entry_date' => $today, 'description' => $type === 'receipt' ? 'Cash receipt' : 'Cash payment',
            'debit_amount' => $type === 'receipt' ? $minorAmount : 0,
            'credit_amount' => $type === 'payment' ? $minorAmount : 0,
            'payment_method' => null, 'narration' => $narration,
        ]);
    }
}
