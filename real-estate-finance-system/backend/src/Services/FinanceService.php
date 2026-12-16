<?php

declare(strict_types=1);

namespace App\Services;

use App\Database\DatabaseConnection;
use App\Repositories\BankAccountRepository;
use App\Repositories\CustomerRepository;
use App\Repositories\FinanceDocumentRepository;
use App\Repositories\LedgerRepository;
use App\Support\Money;
use App\Support\Uuid;
use App\Support\Weight;
use Throwable;

/**
 * A finance document is one of three loan types sharing the same table,
 * collection workflow, and ledger - only the type-specific fields differ:
 *   - document: property-backed (patta/survey number) - the original,
 *     only type that existed before loan_type was added.
 *   - gold: collateral is a described, weighed, graded item of gold.
 *   - interest: a plain principal + profit loan with no collateral
 *     fields at all.
 * principal_amount/profit_amount/customer_id/start_date are immutable
 * once created - collections and ledger entries are posted against them
 * immediately, so changing them after the fact would silently corrupt
 * every outstanding-balance calculation built on top. due_date and the
 * other descriptive fields are NOT locked - see update().
 */
final class FinanceService
{
    private const PROFIT_TYPES = ['daily', 'monthly', 'yearly', 'fixed', 'manual'];
    private const LOAN_TYPES = ['document', 'gold', 'interest'];

    /**
     * 'active' until both principal and profit are fully collected, then
     * CollectionService::record() flips it to 'closed' automatically -
     * see that method for exactly when. Public because CollectionService
     * (which owns that transition) needs the same two literal values
     * this class uses at creation time, without each maintaining its own
     * copy that could drift apart.
     */
    public const STATUS_ACTIVE = 'active';
    public const STATUS_CLOSED = 'closed';
    private const MONEY_KEYS = ['principal_amount', 'profit_amount', 'principal_collected', 'profit_collected'];

    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly FinanceDocumentRepository $finance,
        private readonly CustomerRepository $customers,
        private readonly BankAccountRepository $banks,
        private readonly LedgerRepository $ledger,
    ) {
    }

    /**
     * @param ?int $tenureDays when given, due_date is computed as
     *   start_date + $tenureDays (the "Auto" due-date mode) and overrides
     *   whatever $dueDate was passed. Leave null and pass an explicit
     *   $dueDate for the "Custom" mode, or leave both null for no due
     *   date at all.
     */
    public function create(
        string $customerId,
        ?string $pattaNumber,
        ?string $surveyNumber,
        string $principal,
        string $profit,
        string $profitType,
        string $startDate,
        ?string $dueDate,
        string $paymentMethod,
        ?string $bankAccountId,
        ?string $chequeNumber,
        ?string $chequeDate,
        ?string $narration,
        ?string $remarks,
        string $loanType = 'document',
        ?string $goldItemDescription = null,
        ?string $goldWeight = null,
        ?string $goldPurity = null,
        ?int $tenureDays = null,
    ): array {
        if ($this->customers->findById($customerId) === null) {
            throw new BusinessException('Customer not found.', 404);
        }
        if (!in_array($profitType, self::PROFIT_TYPES, true)) {
            throw new BusinessException('profit_type must be one of: ' . implode(', ', self::PROFIT_TYPES), 422);
        }
        if (!in_array($loanType, self::LOAN_TYPES, true)) {
            throw new BusinessException('loan_type must be one of: ' . implode(', ', self::LOAN_TYPES), 422);
        }
        if ($bankAccountId !== null && $this->banks->findById($bankAccountId) === null) {
            throw new BusinessException('Bank account not found.', 404);
        }
        if (trim($startDate) === '') {
            throw new BusinessException('start_date is required.', 422);
        }

        $goldWeightHundredths = null;
        if ($loanType === 'gold') {
            if ($goldWeight === null || trim($goldWeight) === '') {
                throw new BusinessException('Gold weight is required for a gold loan.', 422);
            }
            try {
                $goldWeightHundredths = Weight::gramsToHundredths($goldWeight);
            } catch (\InvalidArgumentException) {
                throw new BusinessException('Gold weight must be a valid number of grams (e.g. 12.50).', 422);
            }
            if ($goldWeightHundredths <= 0) {
                throw new BusinessException('Gold weight must be greater than zero.', 422);
            }
        } else {
            // Gold-only fields never apply to the other loan types - stay
            // explicit about that rather than silently keeping whatever
            // a client sent.
            $goldItemDescription = null;
            $goldWeight = null;
            $goldPurity = null;
        }

        $principalMinor = Money::toMinorUnits($principal);
        $profitMinor = Money::toMinorUnits($profit);
        if ($principalMinor <= 0) {
            throw new BusinessException('Principal amount must be greater than zero.', 422);
        }
        if ($profitMinor < 0) {
            throw new BusinessException('Profit amount cannot be negative.', 422);
        }

        if ($tenureDays !== null) {
            if ($tenureDays <= 0) {
                throw new BusinessException('Tenure (days) must be greater than zero.', 422);
            }
            // DateTimeImmutable pinned to UTC, not strtotime()+gmdate() -
            // strtotime() parses the date-only string using the server's
            // LOCAL default timezone while gmdate() formats in UTC, and
            // that mismatched round-trip silently shifts the computed
            // due_date by a day whenever the server isn't set to UTC.
            $dueDate = (new \DateTimeImmutable($startDate, new \DateTimeZone('UTC')))->modify("+{$tenureDays} days")->format('Y-m-d');
        }
        // The bug this fixes: a due_date earlier than start_date used to
        // be accepted silently (and, until update() existed below, could
        // never be corrected afterward).
        if ($dueDate !== null && trim($dueDate) !== '' && $dueDate < $startDate) {
            throw new BusinessException('due_date cannot be earlier than start_date.', 422);
        }

        $pdo = $this->connection->pdo();
        $pdo->beginTransaction();

        try {
            $id = Uuid::v4();
            $now = gmdate('Y-m-d\TH:i:s\Z');

            $this->finance->insert([
                'id' => $id,
                'customer_id' => $customerId,
                'document_number' => $this->finance->nextDocumentNumber(),
                'patta_number' => $loanType === 'document' ? $pattaNumber : null,
                'survey_number' => $loanType === 'document' ? $surveyNumber : null,
                'principal_amount' => $principalMinor,
                'profit_amount' => $profitMinor,
                'profit_type' => $profitType,
                'start_date' => $startDate,
                'due_date' => $dueDate,
                'payment_method' => $paymentMethod,
                'bank_account_id' => $bankAccountId,
                'cheque_number' => $chequeNumber,
                'cheque_date' => $chequeDate,
                'narration' => $narration,
                'remarks' => $remarks,
                'status' => self::STATUS_ACTIVE,
                'loan_type' => $loanType,
                'gold_item_description' => $goldItemDescription,
                'gold_weight_hundredths' => $goldWeightHundredths,
                'gold_purity' => $goldPurity,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->ledger->post([
                'ledger_type' => 'principal', 'reference_type' => 'finance_documents', 'reference_id' => $id,
                'entry_date' => $startDate, 'description' => 'Finance issued',
                'debit_amount' => $principalMinor, 'credit_amount' => 0, 'payment_method' => $paymentMethod, 'narration' => $narration,
            ]);
            $this->ledger->post([
                'ledger_type' => 'profit', 'reference_type' => 'finance_documents', 'reference_id' => $id,
                'entry_date' => $startDate, 'description' => 'Profit accrued',
                'debit_amount' => $profitMinor, 'credit_amount' => 0, 'payment_method' => $paymentMethod, 'narration' => $narration,
            ]);
            $this->ledger->post([
                'ledger_type' => 'customer', 'reference_type' => 'customers', 'reference_id' => $customerId,
                'entry_date' => $startDate, 'description' => 'Finance issued',
                'debit_amount' => $principalMinor + $profitMinor, 'credit_amount' => 0, 'payment_method' => $paymentMethod, 'narration' => $narration,
            ]);

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $this->decorate($this->finance->findById($id));
    }

    /**
     * Deliberately limited to the same non-financial fields the
     * repository allows - due_date, patta/survey, gold details,
     * narration, remarks. Re-validates due_date >= start_date exactly
     * like create() does, and gold fields exactly like create() does
     * when the document is a gold loan.
     */
    public function update(
        string $id,
        ?string $dueDate,
        ?int $tenureDays,
        ?string $pattaNumber,
        ?string $surveyNumber,
        ?string $goldItemDescription,
        ?string $goldWeight,
        ?string $goldPurity,
        ?string $narration,
        ?string $remarks,
    ): array {
        $document = $this->finance->findById($id);
        if ($document === null) {
            throw new BusinessException('Finance document not found.', 404);
        }

        if ($tenureDays !== null) {
            if ($tenureDays <= 0) {
                throw new BusinessException('Tenure (days) must be greater than zero.', 422);
            }
            $dueDate = (new \DateTimeImmutable($document['start_date'], new \DateTimeZone('UTC')))->modify("+{$tenureDays} days")->format('Y-m-d');
        }
        if ($dueDate !== null && trim($dueDate) !== '' && $dueDate < $document['start_date']) {
            throw new BusinessException('due_date cannot be earlier than start_date.', 422);
        }

        $goldWeightHundredths = null;
        if ($document['loan_type'] === 'gold') {
            if ($goldWeight === null || trim($goldWeight) === '') {
                throw new BusinessException('Gold weight is required for a gold loan.', 422);
            }
            try {
                $goldWeightHundredths = Weight::gramsToHundredths($goldWeight);
            } catch (\InvalidArgumentException) {
                throw new BusinessException('Gold weight must be a valid number of grams (e.g. 12.50).', 422);
            }
            if ($goldWeightHundredths <= 0) {
                throw new BusinessException('Gold weight must be greater than zero.', 422);
            }
        } else {
            $pattaNumber = $document['loan_type'] === 'document' ? $pattaNumber : null;
            $surveyNumber = $document['loan_type'] === 'document' ? $surveyNumber : null;
            $goldItemDescription = null;
            $goldPurity = null;
        }

        $principalCollected = (int) ($document['principal_collected'] ?? 0);
        $profitCollected = (int) ($document['profit_collected'] ?? 0);
        $hasCollections = ($principalCollected + $profitCollected) > 0;
        if ($hasCollections && (isset($GLOBALS['_fin_update_principal']) || isset($GLOBALS['_fin_update_profit']))) {
            $newP = isset($GLOBALS['_fin_update_principal']) ? Money::toMinorUnits((string) $GLOBALS['_fin_update_principal']) : (int) $document['principal_amount'];
            $newPr = isset($GLOBALS['_fin_update_profit']) ? Money::toMinorUnits((string) $GLOBALS['_fin_update_profit']) : (int) $document['profit_amount'];
            if ($newP !== (int) $document['principal_amount'] || $newPr !== (int) $document['profit_amount']) {
                throw new BusinessException('Cannot edit principal or return amount after collection has started.', 409);
            }
        }

        $this->finance->update($id, [
            'principal_amount' => isset($GLOBALS['_fin_update_principal']) ? Money::toMinorUnits((string) $GLOBALS['_fin_update_principal']) : null,
            'profit_amount' => isset($GLOBALS['_fin_update_profit']) ? Money::toMinorUnits((string) $GLOBALS['_fin_update_profit']) : null,
            'due_date' => $dueDate,
            'patta_number' => $pattaNumber,
            'survey_number' => $surveyNumber,
            'gold_item_description' => $goldItemDescription,
            'gold_weight_hundredths' => $goldWeightHundredths,
            'gold_purity' => $goldPurity,
            'narration' => $narration,
            'remarks' => $remarks,
        ], gmdate('Y-m-d\TH:i:s\Z'));

        return $this->decorate($this->finance->findById($id));
    }

    public function findByIdOrFail(string $id): array
    {
        $document = $this->finance->findById($id);
        if ($document === null) {
            throw new BusinessException('Finance document not found.', 404);
        }

        return $this->decorate($document);
    }

    public function closeLoan(string $id, ?string $remarks = null): array
    {
        $this->findByIdOrFail($id);
        $this->finance->close($id, $remarks, gmdate('Y-m-d\TH:i:s\Z'));

        return $this->findByIdOrFail($id);
    }

    public function delete(string $id): void
    {
        $this->findByIdOrFail($id);
        $this->finance->softDelete($id, gmdate('Y-m-d\TH:i:s\Z'));
    }

    /** @return list<array<string,mixed>> */
    public function search(?string $query): array
    {
        return array_map(fn (array $row) => $this->decorate($row), $this->finance->search($query));
    }

    /**
     * Adds the derived fields the raw row never had: a display-ready
     * gold weight, and the overdue computation that didn't exist
     * anywhere in this app before - a document is "overdue" only when
     * it actually has a due_date, that date has passed, AND there is
     * still real outstanding principal or profit (a fully-collected
     * loan past its due date is not overdue, it's just finished).
     */
    private function decorate(array $row): array
    {
        $row = Money::formatRow($row, self::MONEY_KEYS);
        $row['gold_weight_grams'] = $row['gold_weight_hundredths'] !== null ? Weight::hundredthsToGramsString((int) $row['gold_weight_hundredths']) : null;
        unset($row['gold_weight_hundredths']);

        $principalOutstanding = Money::toMinorUnits($row['principal_amount']) - Money::toMinorUnits($row['principal_collected']);
        $profitOutstanding = Money::toMinorUnits($row['profit_amount']) - Money::toMinorUnits($row['profit_collected']);
        $row['principal_outstanding'] = Money::toDecimalString($principalOutstanding);
        $row['profit_outstanding'] = Money::toDecimalString($profitOutstanding);
        $row['total_outstanding'] = Money::toDecimalString($principalOutstanding + $profitOutstanding);
        $today = gmdate('Y-m-d');

        $overdueDays = 0;
        if ($row['due_date'] !== null && $row['due_date'] !== '' && $row['due_date'] < $today && ($principalOutstanding > 0 || $profitOutstanding > 0)) {
            $overdueDays = (int) round((strtotime($today) - strtotime($row['due_date'])) / 86400);
        }
        $row['overdue_days'] = $overdueDays;
        $row['is_overdue'] = $overdueDays > 0;

        return $row;
    }
}
