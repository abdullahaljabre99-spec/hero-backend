<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Termination\Models\ClearanceItemDefinition;
use App\Domain\Termination\Models\TerminationReason;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/../Lifecycle/LifecycleTestHelpers.php';

/** Shared by the Phase 13 termination tests; loaded with require_once so helpers are defined exactly once. */
if (! function_exists('tmPerms')) {
    /** @return array<int, string> */
    function tmPerms(): array
    {
        return [
            'terminations.view', 'terminations.manage', 'terminations.clearance', 'terminations.review',
            'terminations.approve', 'terminations.payment', 'terminations.close', 'terminations.determine', 'terminations.manual_amounts',
            'termination_settings.view', 'termination_settings.manage',
        ];
    }

    function tmReason(Company $company, string $code = 'resignation', string $final = 'resigned'): TerminationReason
    {
        return TerminationReason::withoutGlobalScopes()->create([
            'company_id' => $company->id, 'code' => $code, 'name' => ucfirst($code), 'final_employee_status' => $final,
        ]);
    }

    function tmDefinition(Company $company, string $code, bool $required = true, array $extra = []): ClearanceItemDefinition
    {
        return ClearanceItemDefinition::withoutGlobalScopes()->create($extra + [
            'company_id' => $company->id, 'code' => $code, 'name' => ucfirst($code), 'is_required' => $required,
        ]);
    }

    function tmPost(Company $company, string $path, array $body = []): TestResponse
    {
        return test()->postJson(lcUrl($company, $path), $body);
    }

    /** Creates a draft case through the API (as the currently authenticated user). */
    function tmCreate(Company $company, Employee $employee, TerminationReason $reason, string $effective = '2026-03-10'): int
    {
        $response = tmPost($company, 'terminations', [
            'employee_id' => $employee->id,
            'termination_reason_id' => $reason->id,
            'effective_date' => $effective,
            'request_date' => '2026-03-01',
        ])->assertCreated();

        return $response->json('data.id');
    }

    /** Drives a case through the API up to the wanted stage: draft | submitted | clearance | settlement. */
    function tmDrive(Company $company, int $caseId, string $stage): void
    {
        $steps = ['submitted' => ['submit'], 'clearance' => ['submit', 'start-clearance'], 'settlement' => ['submit', 'start-clearance', 'complete-clearance']];

        foreach ($steps[$stage] ?? [] as $step) {
            tmPost($company, "terminations/{$caseId}/{$step}")->assertOk();
        }
    }

    /** Calculates and drives the settlement to the wanted status via the API. */
    function tmSettle(Company $company, int $caseId, string $to = 'calculated', array $calc = []): void
    {
        tmPost($company, "terminations/{$caseId}/settlement/calculate", $calc + ['salary_from_date' => '2026-03-01'])->assertOk();

        $steps = ['hr_review' => 'submit-for-review', 'finance_review' => 'hr-approve', 'management_review' => 'finance-approve', 'approved' => 'management-approve'];
        foreach ($steps as $status => $path) {
            if ($to === 'calculated') {
                return;
            }
            if ($status === 'hr_review') {
                tmDetermineAll($company, $caseId);
            }
            tmPost($company, "terminations/{$caseId}/settlement/{$path}")->assertOk();
            if ($to === $status) {
                return;
            }
        }
    }

    /**
     * Records the mandatory entitlements (end-of-service, notice pay) as "not applicable" with a reason, the
     * explicit human decision a settlement now needs before review. Nothing is ever assumed to be zero.
     */
    function tmDetermineAll(Company $company, int $caseId, array $codes = ['end_of_service_benefit', 'notice_pay']): void
    {
        foreach ($codes as $code) {
            test()->putJson(lcUrl($company, "terminations/{$caseId}/settlement/entitlements/{$code}"), [
                'outcome' => 'not_applicable', 'reason' => 'Test fixture: decided not applicable for this case.',
            ])->assertOk();
        }
    }

    function tmActor(Company $company, ?Employee $employee = null, ?array $permissions = null): User
    {
        return lcUser($company, $permissions ?? tmPerms(), $employee);
    }
}
