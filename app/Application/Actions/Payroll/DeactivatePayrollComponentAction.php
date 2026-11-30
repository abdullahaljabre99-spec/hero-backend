<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Payroll\Models\PayrollComponent;

/**
 * Deactivation, not deletion — a component already referenced by
 * historical payroll_lines must remain resolvable (docs/CLAUDE.md §56 /
 * ADR-6 discipline: history is never silently erased).
 */
class DeactivatePayrollComponentAction
{
    public function execute(PayrollComponent $component): PayrollComponent
    {
        $component->update(['status' => 'inactive']);

        return $component->fresh();
    }
}
