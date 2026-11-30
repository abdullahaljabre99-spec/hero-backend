<?php

namespace App\Application\Actions\Termination;

use App\Domain\Employee\Models\Employee;
use App\Domain\Termination\Enums\FinalSettlementStatus;
use App\Domain\Termination\Enums\TerminationCaseStatus;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\FinalSettlementLine;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationPayrollImpact;
use App\Domain\Termination\Services\FinalSettlementCalculator;
use App\Domain\Termination\Services\TerminationHistory;
use Illuminate\Support\Facades\DB;

/**
 * Creates the settlement (one per case, DB-unique) or recalculates it as a NEW numbered version while it
 * is still in `calculated`. Earlier versions' lines are kept. The whole calculation + persistence is one
 * transaction, so a failure (e.g. a missing exchange rate) leaves nothing half-written.
 */
class CalculateFinalSettlementAction
{
    public function __construct(
        private readonly FinalSettlementCalculator $calculator,
        private readonly TerminationHistory $history,
    ) {}

    /**
     * @param  array{salary_from_date?: ?string, manual_lines?: array<int, array<string, mixed>>}  $options
     *
     * @throws TerminationException
     */
    public function execute(TerminationCase $case, array $options, int $userId): FinalSettlement
    {
        return DB::transaction(function () use ($case, $options, $userId) {
            $lockedCase = TerminationCase::withoutGlobalScopes()->where('company_id', $case->company_id)->lockForUpdate()->findOrFail($case->id);

            if ($lockedCase->status !== TerminationCaseStatus::Settlement) {
                throw TerminationException::caseNotInSettlement();
            }

            $settlement = FinalSettlement::withoutGlobalScopes()
                ->where('company_id', $lockedCase->company_id)->where('termination_case_id', $lockedCase->id)->lockForUpdate()->first();

            if ($settlement !== null && $settlement->status !== FinalSettlementStatus::Calculated) {
                throw TerminationException::settlementNotRecalculable($settlement->status->value);
            }

            $employee = Employee::withoutGlobalScopes()->where('company_id', $lockedCase->company_id)->findOrFail($lockedCase->employee_id);
            $this->history->syncManager($lockedCase, $userId);

            $result = $this->calculator->calculate($lockedCase, $employee, $options['salary_from_date'] ?? null, $options['manual_lines'] ?? []);
            $totals = $this->calculator->totals($result['lines']);

            if ($settlement === null) {
                $settlement = FinalSettlement::withoutGlobalScopes()->create([
                    'company_id' => $lockedCase->company_id,
                    'termination_case_id' => $lockedCase->id,
                    'employee_id' => $lockedCase->employee_id,
                    'status' => FinalSettlementStatus::Calculated,
                    'currency' => $result['currency'],
                    'calculation_version' => 0,
                    'salary_to_date' => $result['to']->toDateString(),
                ]);
            }

            $version = $settlement->calculation_version + 1;

            $impactIdsByPeriod = [];

            foreach ($result['impacts'] as $impact) {
                $terminationImpact = TerminationPayrollImpact::withoutGlobalScopes()->updateOrCreate(
                    [
                        'termination_case_id' => $lockedCase->id,
                        'payroll_period_id' => $impact['payroll_period_id'],
                    ],
                    [
                        'company_id' => $lockedCase->company_id,
                        'employee_id' => $lockedCase->employee_id,
                        'payroll_employee_record_id' => $impact['payroll_employee_record_id'],
                        'affected_from' => $impact['affected_from']->toDateString(),
                        'affected_to' => $impact['affected_to']->toDateString(),
                        'affected_days' => $impact['affected_days'],
                        'period_days' => $impact['period_days'],
                        'amount' => $impact['amount'],
                        'currency' => $impact['currency'],
                        'direction' => 'deduction',
                        'explanation' => $impact['explanation'],
                        'created_by_user_id' => $userId,
                    ]
                );

                $impactIdsByPeriod[$impact['payroll_period_id']] = $terminationImpact->id;
            }

            foreach ($result['lines'] as $line) {
                $sourceId = $line['source_id'] ?? null;

                if (($line['source_type'] ?? null) === 'termination_payroll_impact') {
                    $periodId = $line['impact_period_id'] ?? null;

                    $sourceId = $periodId !== null
                        ? ($impactIdsByPeriod[$periodId] ?? null)
                        : null;

                    if ($sourceId === null) {
                        throw new \LogicException(
                            'Termination payroll impact could not be resolved for settlement line.'
                        );
                    }
                }

                FinalSettlementLine::withoutGlobalScopes()->create([
                    'company_id' => $lockedCase->company_id,
                    'final_settlement_id' => $settlement->id,
                    'calculation_version' => $version,
                    'direction' => $line['direction'],
                    'category' => $line['category'],
                    'description' => $line['description'],
                    'quantity' => $line['quantity'],
                    'amount' => $line['amount'],
                    'currency' => $line['currency'],
                    'source_amount' => $line['source_amount'],
                    'source_currency' => $line['source_currency'],
                    'exchange_rate' => $line['exchange_rate'],
                    'exchange_rate_source' => $line['exchange_rate_source'],
                    'source_type' => $line['source_type'],
                    'source_id' => $sourceId,
                    'basis' => $line['basis'],
                    'is_manual' => $line['is_manual'],
                    'entitlement_code' => $line['entitlement_code'] ?? null,
                    'created_by_user_id' => $line['is_manual'] ? $userId : null,
                ]);
            }

            $settlement->update($totals + [
                'currency' => $result['currency'],
                'calculation_version' => $version,
                'salary_from_date' => $result['from']?->toDateString(),
                'salary_to_date' => $result['to']->toDateString(),
                'window_days' => $result['days'],
                'standard_month_days' => $result['standard_month_days'],
                'daily_rate' => $result['daily_rate'],
                'calculated_by_user_id' => $userId,
                'calculated_at' => now(),
            ]);

            $this->history->record(
                $lockedCase,
                'settlement_calculated',
                $userId,
                null,
                FinalSettlementStatus::Calculated->value,
                sprintf(
                    'Version %d: dues %s, deductions %s, net %s %s; window %s to %s (%d day(s)); standard month %d days.%s',
                    $version,
                    $totals['total_dues'],
                    $totals['total_deductions'],
                    $totals['net_amount'],
                    $result['currency'],
                    $result['from']?->toDateString() ?? 'n/a',
                    $result['to']->toDateString(),
                    $result['days'],
                    $result['standard_month_days'],
                    $result['warnings'] === []
                        ? ''
                        : ' Warnings: '.implode(
                            '; ',
                            array_map(fn ($w) => $w['type'], $result['warnings'])
                        ).'.'
                ),
                'final_settlement',
                $settlement->id
            );

            return $settlement->fresh();
        });
    }
}
