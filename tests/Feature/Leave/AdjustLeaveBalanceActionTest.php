<?php

use App\Application\Actions\Leave\AdjustLeaveBalanceAction;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveType;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->action = app(AdjustLeaveBalanceAction::class);
    $this->company = Company::factory()->create();
    $this->employee = Employee::factory()->create(['company_id' => $this->company->id]);
    $this->leaveType = LeaveType::factory()->create(['company_id' => $this->company->id]);
});

it('creates a balance account on first adjustment if none exists', function () {
    $account = $this->action->execute(
        companyId: $this->company->id,
        employeeId: $this->employee->id,
        leaveTypeId: $this->leaveType->id,
        periodYear: now()->year,
        signedDays: 5,
        reason: 'Migration correction',
        actorUserId: 1,
    );

    expect((float) $account->adjustment_days)->toBe(5.0);
    expect((float) $account->available_days)->toBe(5.0);
});

it('supports a negative adjustment', function () {
    $this->action->execute($this->company->id, $this->employee->id, $this->leaveType->id, now()->year, 10, 'Grant', 1);
    $account = $this->action->execute($this->company->id, $this->employee->id, $this->leaveType->id, now()->year, -3, 'Correction of over-grant', 1);

    expect((float) $account->adjustment_days)->toBe(7.0);
    expect((float) $account->available_days)->toBe(7.0);
});

it('records every adjustment in the audit ledger with the actor', function () {
    $account = $this->action->execute($this->company->id, $this->employee->id, $this->leaveType->id, now()->year, 2, 'Test', 77);

    $entry = $account->entries()->latest('created_at')->first();

    expect($entry->actor_user_id)->toBe(77);
    expect($entry->reason)->toBe('Test');
});
