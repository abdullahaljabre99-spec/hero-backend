<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\FinancialRequest\Models\RepaymentPlan;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollSetting;
use App\Domain\Payroll\Models\PayrollWarning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function loanWarningContext(array $settings = []): array
{
    $company = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $company->id]);
    Sanctum::actingAs($user, ['*']);
    foreach (['payroll.periods.manage', 'payroll.periods.approve', 'payroll.periods.close'] as $permission) {
        grantPermission($user, $permission, $company->id);
    }
    PayrollSetting::factory()->create(array_merge(['company_id' => $company->id], $settings));
    $employee = Employee::factory()->create(['company_id' => $company->id, 'current_salary' => 2000, 'salary_currency' => 'USD']);
    $period = PayrollPeriod::factory()->create(['company_id' => $company->id, 'start_date' => '2026-06-01', 'end_date' => '2026-06-30', 'currency' => 'USD']);

    return [$company, $employee, $period];
}

function loanPlanFor(Company $company, Employee $employee, Liability $liability, array $overrides = []): RepaymentPlan
{
    $type = FinancialRequestType::factory()->create(['company_id' => $company->id]);
    $request = FinancialRequest::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'financial_request_type_id' => $type->id]);

    return RepaymentPlan::factory()->create(array_merge([
        'company_id' => $company->id,
        'employee_id' => $employee->id,
        'financial_request_id' => $request->id,
        'liability_id' => $liability->id,
        'first_installment_date' => '2026-09-01',
    ], $overrides));
}

function calculatePeriod($test, Company $company, PayrollPeriod $period)
{
    return $test->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/calculate");
}

test('an open loan without an active repayment plan raises a non-blocking warning by default (spec §37)', function () {
    [$company, $employee, $period] = loanWarningContext();
    Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id]);

    calculatePeriod($this, $company, $period)->assertStatus(200);

    $warning = PayrollWarning::query()->where('company_id', $company->id)->where('type', 'loan_without_repayment_plan')->first();
    expect($warning)->not->toBeNull()
        ->and($warning->blocks_approval)->toBeFalse();
});

test('the loan warning blocks final approval when the company enables blocking', function () {
    [$company, $employee, $period] = loanWarningContext(['block_on_loan_without_repayment_plan' => true]);
    Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id]);

    calculatePeriod($this, $company, $period)->assertStatus(200);
    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/submit")->assertStatus(200);

    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/approve")
        ->assertStatus(422)
        ->assertJsonPath('error', 'payroll_blocking_warnings_present');
});

test('no loan warning when the liability has an active repayment plan', function () {
    [$company, $employee, $period] = loanWarningContext();
    $liability = Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id]);
    loanPlanFor($company, $employee, $liability);

    calculatePeriod($this, $company, $period)->assertStatus(200);

    expect(PayrollWarning::query()->where('type', 'loan_without_repayment_plan')->count())->toBe(0);
});

test('a closed liability or a liability with a cancelled plan is handled correctly', function () {
    [$company, $employee, $period] = loanWarningContext();
    Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id, 'status' => 'closed', 'remaining_amount' => 0]);
    $open = Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id]);
    loanPlanFor($company, $employee, $open, ['status' => 'cancelled']);

    calculatePeriod($this, $company, $period)->assertStatus(200);

    expect(PayrollWarning::query()->where('type', 'loan_without_repayment_plan')->count())->toBe(1);
});

test('recalculating does not duplicate the loan warning', function () {
    [$company, $employee, $period] = loanWarningContext();
    Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id]);

    calculatePeriod($this, $company, $period)->assertStatus(200);
    calculatePeriod($this, $company, $period)->assertStatus(200);

    expect(PayrollWarning::query()->where('type', 'loan_without_repayment_plan')->count())->toBe(1);
});

test('another company\'s loan never produces a warning here (tenant isolation)', function () {
    [$company, $employee, $period] = loanWarningContext();
    $other = Company::factory()->create();
    Liability::factory()->create(['company_id' => $other->id, 'employee_id' => Employee::factory()->create(['company_id' => $other->id])->id]);

    calculatePeriod($this, $company, $period)->assertStatus(200);

    expect(PayrollWarning::query()->where('type', 'loan_without_repayment_plan')->count())->toBe(0);
});

test('a closed payroll period cannot be recalculated and its warnings stay untouched', function () {
    [$company, $employee, $period] = loanWarningContext();
    calculatePeriod($this, $company, $period)->assertStatus(200);
    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/submit")->assertStatus(200);
    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/approve")->assertStatus(200);
    $this->postJson("/api/companies/{$company->id}/payroll-periods/{$period->id}/close")->assertStatus(200);

    Liability::factory()->create(['company_id' => $company->id, 'employee_id' => $employee->id]);
    $before = PayrollWarning::query()->count();

    calculatePeriod($this, $company, $period)->assertStatus(409);

    expect(PayrollWarning::query()->count())->toBe($before);
});
