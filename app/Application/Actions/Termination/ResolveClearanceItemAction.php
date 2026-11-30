<?php

namespace App\Application\Actions\Termination;

use App\Domain\Lifecycle\Models\DocumentType;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Domain\Payroll\Support\Money;
use App\Domain\Termination\Enums\ClearanceItemStatus;
use App\Domain\Termination\Enums\TerminationCaseStatus;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\ClearanceItem;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Services\TerminationBlockerService;
use App\Domain\Termination\Services\TerminationHistory;
use Illuminate\Support\Facades\DB;

/**
 * Records a clearance decision on one item. Every decision is appended to the history; a reopened item
 * keeps its earlier decisions there (clearance history is never deleted). Only while the case is in clearance.
 */
class ResolveClearanceItemAction
{
    public function __construct(
        private readonly TerminationHistory $history,
        private readonly TerminationBlockerService $blockers,
    ) {}

    /**
     * @param  array{status: string, notes?: ?string, resolved_on?: ?string, deduction_amount?: ?string, deduction_currency?: ?string, supporting_document_id?: ?int, supporting_reference?: ?string}  $data
     *
     * @throws TerminationException
     */
    public function execute(ClearanceItem $item, array $data, int $userId): ClearanceItem
    {
        $target = ClearanceItemStatus::from($data['status']);

        return DB::transaction(function () use ($item, $data, $target, $userId) {
            $case = TerminationCase::withoutGlobalScopes()->where('company_id', $item->company_id)->lockForUpdate()->findOrFail($item->termination_case_id);
            $locked = ClearanceItem::withoutGlobalScopes()->where('company_id', $item->company_id)->lockForUpdate()->findOrFail($item->id);

            $this->assertEditable($case);

            if ($target === ClearanceItemStatus::Pending) {
                if (! $locked->status->isResolved()) {
                    throw TerminationException::clearanceItemNotResolved();
                }
                $attributes = ['status' => $target, 'resolved_on' => null, 'resolved_by_user_id' => null, 'resolved_at' => null, 'deduction_amount' => null, 'deduction_currency' => null];
            } else {
                $attributes = $this->resolvedAttributes($case, $locked, $data, $target, $userId);
            }

            $before = $locked->status->value;
            $locked->update($attributes + ['notes' => $data['notes'] ?? $locked->notes]);

            $this->history->record($case, 'clearance_item_'.($target === ClearanceItemStatus::Pending ? 'reopened' : 'resolved'), $userId, $before, $target->value,
                $data['notes'] ?? null, 'clearance_item', $locked->id);

            return $locked->fresh();
        });
    }

    /** @return array<string, mixed> */
    private function resolvedAttributes(TerminationCase $case, ClearanceItem $item, array $data, ClearanceItemStatus $target, int $userId): array
    {
        $attributes = [
            'status' => $target,
            'resolved_on' => $data['resolved_on'] ?? now()->toDateString(),
            'resolved_by_user_id' => $userId,
            'resolved_at' => now(),
            'supporting_document_id' => $data['supporting_document_id'] ?? $item->supporting_document_id,
            'supporting_reference' => $data['supporting_reference'] ?? $item->supporting_reference,
            'deduction_amount' => null,
            'deduction_currency' => null,
        ];

        if ($target === ClearanceItemStatus::Deducted) {
            $amount = $data['deduction_amount'] ?? null;
            if ($amount === null || ! is_numeric($amount) || Money::compare($amount, 0) <= 0) {
                throw TerminationException::clearanceItemInvalid('A positive deduction_amount is required to settle this item by deduction.');
            }
            $attributes['deduction_amount'] = Money::round($amount);
            $attributes['deduction_currency'] = $data['deduction_currency'] ?? null;
        }

        if (($data['supporting_document_id'] ?? null) !== null
            && ! EmployeeDocument::withoutGlobalScopes()
                ->where('company_id', $case->company_id)->where('employee_id', $case->employee_id)->whereKey($data['supporting_document_id'])->exists()) {
            throw TerminationException::clearanceItemInvalid('The supporting document must be a document of this employee.');
        }

        if ($target === ClearanceItemStatus::Cleared && $item->required_document_type_id !== null
            && ! $this->blockers->hasActiveDocument($case->company_id, $case->employee_id, (int) $item->required_document_type_id)) {
            $name = DocumentType::withoutGlobalScopes()->whereKey($item->required_document_type_id)->value('name') ?? 'required';
            throw TerminationException::clearanceMissingDocument($name);
        }

        return $attributes;
    }

    private function assertEditable(TerminationCase $case): void
    {
        if ($case->status !== TerminationCaseStatus::InClearance) {
            throw $case->status->isTerminal() ? TerminationException::caseClosed() : TerminationException::clearanceNotStarted();
        }
    }
}
