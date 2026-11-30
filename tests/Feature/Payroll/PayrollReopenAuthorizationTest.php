<?php

use App\Application\Actions\Payroll\ReopenPayrollPeriodAction;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Enums\PayrollPeriodStatus;
use App\Domain\Payroll\Exceptions\PayrollLockedException;
use App\Domain\Payroll\Exceptions\PayrollTransitionException;
use App\Domain\Payroll\Models\PayrollPeriod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

function reopenActor(Company $company, array $permissions): User
{
    $user = User::factory()->create(['company_id' => $company->id]);
    Sanctum::actingAs($user, ['*']);
    foreach ($permissions as $permission) {
        grantPermission($user, $permission, $company->id);
    }

    return $user;
}

function reopenUrl(PayrollPeriod $period): string
{
    return "/api/companies/{$period->company_id}/payroll-periods/{$period->id}/reopen";
}

test('unauthenticated requests cannot reopen a closed period', function () {
    $period = PayrollPeriod::factory()->closed()->create(['company_id' => Company::factory()->create()->id]);

    $this->postJson(reopenUrl($period), ['reason' => 'Correction required.'])->assertStatus(401);
    expect($period->fresh()->status)->toBe(PayrollPeriodStatus::Closed);
});

test('even the legacy reopen permission cannot reopen a closed period', function () {
    $company = Company::factory()->create();
    reopenActor($company, [
        'payroll.periods.manage',
        'payroll.periods.approve',
        'payroll.periods.close',
        'payroll.periods.reopen',
    ]);
    $period = PayrollPeriod::factory()->closed()->create(['company_id' => $company->id]);

    $this->postJson(reopenUrl($period), ['reason' => 'Correction required.'])->assertStatus(403);
    expect($period->fresh()->status)->toBe(PayrollPeriodStatus::Closed);
});

test('direct action calls cannot bypass the disabled reopening policy', function () {
    $company = Company::factory()->create();
    $actor = reopenActor($company, ['payroll.periods.reopen']);
    $period = PayrollPeriod::factory()->closed()->create(['company_id' => $company->id]);

    expect(fn () => app(ReopenPayrollPeriodAction::class)->execute($period, $actor->id, 'Correction required.'))
        ->toThrow(PayrollTransitionException::class);
    expect($period->fresh()->status)->toBe(PayrollPeriodStatus::Closed);
});

test('closed-period model guard rejects direct status changes and deletes', function () {
    $period = PayrollPeriod::factory()->closed()->create(['company_id' => Company::factory()->create()->id]);

    $period->status = PayrollPeriodStatus::Open;
    expect(fn () => $period->save())->toThrow(PayrollLockedException::class);
    expect(fn () => $period->fresh()->delete())->toThrow(PayrollLockedException::class);
    expect($period->fresh()->status)->toBe(PayrollPeriodStatus::Closed);
});
