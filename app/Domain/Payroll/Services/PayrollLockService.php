<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Payroll\Exceptions\PayrollLockedException;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollLine;
use App\Domain\Payroll\Models\PayrollManualAdjustment;
use App\Domain\Payroll\Models\PayrollPeriod;

/**
 * docs/MODULES.md §20 "Payroll lock module": closed payroll is a strict
 * lock — no edit, no delete, no ordinary recalculation, no ordinary
 * reopen. Every action that mutates a period or its records goes
 * through this single guard so the rule is never re-implemented
 * ad hoc (docs/ARCHITECTURE.md "avoid scattering ... logic" principle,
 * same discipline as User::hasPermission/hasRole).
 */
class PayrollLockService
{
    /**
     * @throws PayrollLockedException
     */
    public function assertNotLocked(PayrollPeriod $period): void
    {
        if ($period->isLocked()) {
            throw PayrollLockedException::closedPeriod();
        }
    }

    public function assertRecordNotLocked(PayrollEmployeeRecord $record): void
    {
        foreach ([
            [(int) $record->company_id, (int) $record->payroll_period_id],
            [(int) $record->getRawOriginal('company_id'), (int) $record->getRawOriginal('payroll_period_id')],
        ] as [$companyId, $periodId]) {
            if ($companyId > 0 && $periodId > 0) {
                $period = PayrollPeriod::forCompany($companyId)->findOrFail($periodId);
                $this->assertNotLocked($period);
            }
        }
    }

    public function assertLineNotLocked(PayrollLine $line): void
    {
        foreach ([
            [(int) $line->company_id, (int) $line->payroll_employee_record_id],
            [(int) $line->getRawOriginal('company_id'), (int) $line->getRawOriginal('payroll_employee_record_id')],
        ] as [$companyId, $recordId]) {
            if ($companyId > 0 && $recordId > 0) {
                $record = PayrollEmployeeRecord::forCompany($companyId)->findOrFail($recordId);
                $this->assertRecordNotLocked($record);
            }
        }
    }

    public function assertManualAdjustmentNotLocked(PayrollManualAdjustment $adjustment): void
    {
        foreach ([
            [(int) $adjustment->company_id, (int) $adjustment->payroll_period_id],
            [(int) $adjustment->getRawOriginal('company_id'), (int) $adjustment->getRawOriginal('payroll_period_id')],
        ] as [$companyId, $periodId]) {
            if ($companyId > 0 && $periodId > 0) {
                $period = PayrollPeriod::forCompany($companyId)->findOrFail($periodId);
                $this->assertNotLocked($period);
            }
        }
    }
}
