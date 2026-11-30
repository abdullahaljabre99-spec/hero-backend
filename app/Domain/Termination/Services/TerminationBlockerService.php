<?php

namespace App\Domain\Termination\Services;

use App\Domain\FinancialRequest\Enums\LiabilityStatus;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\Lifecycle\Models\DocumentType;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use App\Domain\Termination\Enums\ClearanceItemStatus;
use App\Domain\Termination\Models\ClearanceItem;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationOpenRequestConflict;

/**
 * Single evaluator of every condition that may stop money from moving or the
 * case from closing (docs/MODULES.md §39 "Missing required clearance: Block
 * settlement closure if policy requires"). It only READS; the caller records
 * the outcome in the history and refuses the operation.
 */
class TerminationBlockerService
{
    public const STAGE_PAYMENT = 'payment';

    public const STAGE_CLOSE = 'close';

    public function __construct(private readonly TerminationSettingService $settings) {}

    /**
     * @return array<int, array{code: string, message: string}>
     */
    public function evaluate(TerminationCase $case, string $stage): array
    {
        $companyId = $case->company_id;
        $blockers = [];

        // 1. Required clearance items still pending.
        $pending = ClearanceItem::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('termination_case_id', $case->id)
            ->where('is_required', true)
            ->where('status', ClearanceItemStatus::Pending->value)
            ->orderBy('id')->pluck('name');

        if ($pending->isNotEmpty()) {
            $blockers[] = [
                'code' => 'clearance_unresolved',
                'message' => sprintf('Required clearance item(s) are unresolved: %s.', $pending->implode(', ')),
            ];
        }

        // 2. Items that need a supporting document the employee does not (or no longer) have on file.
        $docItems = ClearanceItem::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('termination_case_id', $case->id)
            ->whereNotNull('required_document_type_id')
            ->whereIn('status', [ClearanceItemStatus::Pending->value, ClearanceItemStatus::Cleared->value])
            ->get();

        $missing = [];
        foreach ($docItems as $item) {
            if (! $this->hasActiveDocument($companyId, $case->employee_id, (int) $item->required_document_type_id)) {
                $missing[] = DocumentType::withoutGlobalScopes()->whereKey($item->required_document_type_id)->value('name') ?? $item->name;
            }
        }

        if ($missing !== []) {
            $blockers[] = [
                'code' => 'clearance_missing_document',
                'message' => sprintf('Required document(s) missing: %s.', implode(', ', array_unique($missing))),
            ];
        }

        // 3. Open requests of the employee that nobody has explicitly resolved.
        $openConflicts = TerminationOpenRequestConflict::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('termination_case_id', $case->id)
            ->where('status', TerminationOpenRequestConflict::STATUS_OPEN)
            ->count();

        if ($openConflicts > 0) {
            $blockers[] = [
                'code' => 'open_requests_unresolved',
                'message' => sprintf('%d open request(s) of the employee have no explicit resolution.', $openConflicts),
            ];
        }

        // 4. A payroll period in review/approved that contains the employee cannot be corrected by either path.
        $inProgress = PayrollEmployeeRecord::withoutGlobalScopes()
            ->join('payroll_periods', 'payroll_periods.id', '=', 'payroll_employee_records.payroll_period_id')
            ->where('payroll_employee_records.company_id', $companyId)
            ->where('payroll_employee_records.employee_id', $case->employee_id)
            ->whereIn('payroll_periods.status', ['in_review', 'approved'])
            ->pluck('payroll_periods.period_label');

        if ($inProgress->isNotEmpty()) {
            $blockers[] = [
                'code' => 'payroll_period_in_progress',
                'message' => sprintf('Payroll period(s) in review/approved contain this employee: %s. Return them to open or close them first.', $inProgress->implode(', ')),
            ];
        }

        // 5. Retroactive adjustments that payroll has not settled into a CLOSED period would be lost.
        $unsettled = RetroactiveAdjustment::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('employee_id', $case->employee_id)
            ->where(function ($q) {
                $q->whereIn('status', ['pending', 'assigned'])
                    ->orWhere(function ($q) {
                        $q->where('status', 'applied')->whereIn('target_open_period_id', function ($sub) {
                            $sub->select('id')->from('payroll_periods')->where('status', '!=', 'closed');
                        });
                    });
            })
            ->count();

        if ($unsettled > 0) {
            $blockers[] = [
                'code' => 'retroactive_adjustments_unsettled',
                'message' => sprintf('%d retroactive payroll adjustment(s) are not yet settled in a closed payroll period.', $unsettled),
            ];
        }

        // 6. Company opt-in: liabilities still outstanding after the settlement netting.
        if ($stage === self::STAGE_CLOSE && $this->settings->forCompany($companyId)->block_on_outstanding_liabilities) {
            // Liabilities this settlement fully recovers are closed by the close step itself, so they do not block.
            $settlement = FinalSettlement::withoutGlobalScopes()
                ->where('company_id', $companyId)->where('termination_case_id', $case->id)->first();
            $covered = $settlement !== null && (float) $settlement->shortfall_amount <= 0
                ? $settlement->currentLines()->where('source_type', 'liability')->pluck('source_id')->all()
                : [];

            $outstanding = Liability::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereNotIn('id', $covered)
                ->where('employee_id', $case->employee_id)
                ->whereIn('status', [LiabilityStatus::Active->value, LiabilityStatus::PartiallyPaid->value, LiabilityStatus::Overdue->value])
                ->where('remaining_amount', '>', 0)
                ->count();

            if ($outstanding > 0) {
                $blockers[] = [
                    'code' => 'liabilities_outstanding',
                    'message' => sprintf('%d financial liability(ies) remain outstanding after the settlement, and this company blocks closure on outstanding liabilities.', $outstanding),
                ];
            }
        }

        return $blockers;
    }

    public function hasActiveDocument(int $companyId, int $employeeId, int $documentTypeId): bool
    {
        return EmployeeDocument::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('employee_id', $employeeId)
            ->where('document_type_id', $documentTypeId)
            ->where('status', 'active')
            ->exists();
    }
}
