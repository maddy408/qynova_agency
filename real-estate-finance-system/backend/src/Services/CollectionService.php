<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\DatabaseConnection;
use App\Repositories\BankAccountRepository;
use App\Repositories\CashTransactionRepository;
use App\Repositories\CollectionRepository;
use App\Repositories\FinanceDocumentRepository;
use App\Repositories\LedgerRepository;
use App\Support\Money;
use App\Support\Uuid;
use Throwable;

final class CollectionService
{
    private const BANK_PAYMENT_METHODS = ['bank', 'upi', 'cheque'];
    private const COLLECTION_MONEY_KEYS = ['principal_collected', 'profit_collected'];
    private const FINANCE_MONEY_KEYS = ['principal_amount', 'profit_amount', 'principal_collected', 'profit_collected'];

    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly CollectionRepository $collections,
        private readonly FinanceDocumentRepository $finance,
        private readonly BankAccountRepository $banks,
        private readonly CashTransactionRepository $cash,
        private readonly LedgerRepository $ledger,
    ) {
    }

    public function record(
        string $financeDocumentId,
        string $collectionDate,
        string $principalCollected,
        string $profitCollected,
        string $paymentMethod,
        ?string $bankAccountId,
        ?string $chequeNumber,
        ?string $chequeDate,
        string $collectedBy,
        ?string $narration,
    ): array {
        $document = $this->finance->findById($financeDocumentId);
        if ($document === null) {
            throw new BusinessException('Finance document not found.', 404);
        }

        $principalMinor = Money::toMinorUnits($principalCollected);
        $profitMinor = Money::toMinorUnits($profitCollected);
        if ($principalMinor < 0 || $profitMinor < 0) {
            throw new BusinessException('Collected amounts cannot be negative.', 422);
        }
        if ($principalMinor === 0 && $profitMinor === 0) {
            throw new BusinessException('Enter a principal and/or profit amount to collect.', 422);
        }

        $principalOutstanding = (int) $document['principal_amount'] - (int) $document['principal_collected'];
        $profitOutstanding = (int) $document['profit_amount'] - (int) $document['profit_collected'];
        if ($principalMinor > $principalOutstanding) {
            throw new BusinessException('Principal collected (' . Money::toDecimalString($principalMinor) . ') exceeds outstanding principal (' . Money::toDecimalString($principalOutstanding) . ').', 422);
        }
        if ($profitMinor > $profitOutstanding) {
            throw new BusinessException('Profit collected (' . Money::toDecimalString($profitMinor) . ') exceeds outstanding profit (' . Money::toDecimalString($profitOutstanding) . ').', 422);
        }

        $isBankPayment = in_array($paymentMethod, self::BANK_PAYMENT_METHODS, true);
        if ($isBankPayment && ($bankAccountId === null || $this->banks->findById($bankAccountId) === null)) {
            throw new BusinessException('A valid bank account is required for this payment method.', 422);
        }

        $pdo = $this->connection->pdo();
        $pdo->beginTransaction();

        try {
            $collectionId = Uuid::v4();
            $now = gmdate('Y-m-d\TH:i:s\Z');
            $total = $principalMinor + $profitMinor;

            $this->collections->insert([
                'id' => $collectionId,
                'finance_document_id' => $financeDocumentId,
                'customer_id' => $document['customer_id'],
                'collection_date' => $collectionDate,
                'principal_collected' => $principalMinor,
                'profit_collected' => $profitMinor,
                'payment_method' => $paymentMethod,
                'bank_account_id' => $isBankPayment ? $bankAccountId : null,
                'cheque_number' => $chequeNumber,
                'cheque_date' => $chequeDate,
                'collected_by' => $collectedBy,
                'narration' => $narration,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($principalMinor > 0) {
                $this->collections->insertAllocation($collectionId, $financeDocumentId, 'principal', $principalMinor);
            }
            if ($profitMinor > 0) {
                $this->collections->insertAllocation($collectionId, $financeDocumentId, 'profit', $profitMinor);
            }

            if ($isBankPayment) {
                $bank = $this->banks->findById($bankAccountId);
                $this->banks->updateBalance($bankAccountId, (int) $bank['current_balance'] + $total, $now);
                $this->banks->insertTransaction([
                    'bank_account_id' => $bankAccountId,
                    'transaction_type' => 'deposit',
                    'amount' => $total,
                    'reference_type' => 'collection',
                    'reference_id' => $collectionId,
                    'narration' => $narration,
                    'transaction_date' => $collectionDate,
                    'created_by' => $collectedBy,
                ]);
                $this->ledger->post([
                    'ledger_type' => 'bank', 'reference_type' => 'bank_accounts', 'reference_id' => $bankAccountId,
                    'entry_date' => $collectionDate, 'description' => 'Collection received',
                    'debit_amount' => $total, 'credit_amount' => 0, 'payment_method' => $paymentMethod, 'narration' => $narration,
                ]);
            } else {
                $this->cash->insert([
                    'transaction_type' => 'receipt',
                    'amount' => $total,
                    'reference_type' => 'collection',
                    'reference_id' => $collectionId,
                    'narration' => $narration,
                    'transaction_date' => $collectionDate,
                    'created_by' => $collectedBy,
                ]);
                $this->ledger->post([
                    'ledger_type' => 'cash', 'reference_type' => 'cash', 'reference_id' => 'cash',
                    'entry_date' => $collectionDate, 'description' => 'Collection received',
                    'debit_amount' => $total, 'credit_amount' => 0, 'payment_method' => $paymentMethod, 'narration' => $narration,
                ]);
            }

            if ($principalMinor > 0) {
                $this->ledger->post([
                    'ledger_type' => 'principal', 'reference_type' => 'finance_documents', 'reference_id' => $financeDocumentId,
                    'entry_date' => $collectionDate, 'description' => 'Principal collected',
                    'debit_amount' => 0, 'credit_amount' => $principalMinor, 'payment_method' => $paymentMethod, 'narration' => $narration,
                ]);
            }
            if ($profitMinor > 0) {
                $this->ledger->post([
                    'ledger_type' => 'profit', 'reference_type' => 'finance_documents', 'reference_id' => $financeDocumentId,
                    'entry_date' => $collectionDate, 'description' => 'Profit collected',
                    'debit_amount' => 0, 'credit_amount' => $profitMinor, 'payment_method' => $paymentMethod, 'narration' => $narration,
                ]);
            }
            $this->ledger->post([
                'ledger_type' => 'customer', 'reference_type' => 'customers', 'reference_id' => $document['customer_id'],
                'entry_date' => $collectionDate, 'description' => 'Collection received',
                'debit_amount' => 0, 'credit_amount' => $total, 'payment_method' => $paymentMethod, 'narration' => $narration,
            ]);
            $this->ledger->post([
                'ledger_type' => 'collection', 'reference_type' => 'collections', 'reference_id' => $collectionId,
                'entry_date' => $collectionDate, 'description' => 'Collection recorded',
                'debit_amount' => $total, 'credit_amount' => 0, 'payment_method' => $paymentMethod, 'narration' => $narration,
            ]);

            // "Must not mark the entire transaction as paid until the
            // actual due amount is settled" (Part 9) - checked both ways:
            // this document is only marked closed once principal AND
            // profit are BOTH fully collected (never on a partial
            // payment, and never from the collected amount alone without
            // comparing it against what's actually owed), and this
            // collection's own amounts were already validated above to
            // never exceed what was outstanding, so "fully collected"
            // here really does mean "exactly settled", never overpaid.
            $principalNowCollected = (int) $document['principal_collected'] + $principalMinor;
            $profitNowCollected = (int) $document['profit_collected'] + $profitMinor;
            $isFullySettled = $principalNowCollected >= (int) $document['principal_amount']
                && $profitNowCollected >= (int) $document['profit_amount'];
            if ($isFullySettled && $document['status'] !== FinanceService::STATUS_CLOSED) {
                $this->finance->updateStatus($financeDocumentId, FinanceService::STATUS_CLOSED, $now);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [
            'collection_id' => $collectionId,
            'finance_document' => Money::formatRow($this->finance->findById($financeDocumentId), self::FINANCE_MONEY_KEYS),
        ];
    }

    /** @return list<array<string,mixed>> */
    public function listByFinanceDocument(string $financeDocumentId): array
    {
        if ($this->finance->findById($financeDocumentId) === null) {
            throw new BusinessException('Finance document not found.', 404);
        }

        return Money::formatRows($this->collections->listByFinanceDocument($financeDocumentId), self::COLLECTION_MONEY_KEYS);
    }

    /** @return list<array<string,mixed>> */
    public function listRecent(?string $dateFrom, ?string $dateTo): array
    {
        return Money::formatRows($this->collections->listRecent($dateFrom, $dateTo), self::COLLECTION_MONEY_KEYS);
    }
}
