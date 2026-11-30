<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->service = new LeaveBalanceService;
    $this->company = Company::factory()->create();
    $this->employee = Employee::factory()->create(['company_id' => $this->company->id]);
    $this->leaveType = LeaveType::factory()->create(['company_id' => $this->company->id]);
});

it('grants entitlement and reflects it in available balance', function () {
    $account = $this->service->findOrCreateAccount($this->company->id, $this->employee->id, $this->leaveType->id, now()->year);
    $this->service->grantEntitlement($account, 21);

    expect($this->service->availableBalance($account->fresh()))->toBe(21.0);
});

it('reserve then consume moves days from reserved to used without double counting', function () {
    $account = $this->service->findOrCreateAccount($this->company->id, $this->employee->id, $this->leaveType->id, now()->year);
    $this->service->grantEntitlement($account, 21);

    $request = LeaveRequest::factory()->create([
        'company_id' => $this->company->id,
        'employee_id' => $this->employee->id,
        'leave_type_id' => $this->leaveType->id,
        'number_of_days' => 3,
    ]);

    $this->service->reserve($account, 3, $request);
    $account->refresh();
    expect((float) $account->reserved_days)->toBe(3.0);
    expect($this->service->availableBalance($account))->toBe(18.0);

    $this->service->consumeReservation($account, 3, $request);
    $account->refresh();

    expect((float) $account->reserved_days)->toBe(0.0);
    expect((float) $account->used_days)->toBe(3.0);
    expect($this->service->availableBalance($account))->toBe(18.0);
});

it('releasing a reservation on rejection restores available balance without consuming it', function () {
    $account = $this->service->findOrCreateAccount($this->company->id, $this->employee->id, $this->leaveType->id, now()->year);
    $this->service->grantEntitlement($account, 21);

    $request = LeaveRequest::factory()->create([
        'company_id' => $this->company->id,
        'employee_id' => $this->employee->id,
        'leave_type_id' => $this->leaveType->id,
        'number_of_days' => 5,
    ]);

    $this->service->reserve($account, 5, $request);
    $this->service->releaseReservation($account, 5, $request);
    $account->refresh();

    expect((float) $account->reserved_days)->toBe(0.0);
    expect((float) $account->used_days)->toBe(0.0);
    expect($this->service->availableBalance($account))->toBe(21.0);
});

it('restoring consumed balance on cancellation of an approved request credits it back via adjustment', function () {
    $account = $this->service->findOrCreateAccount($this->company->id, $this->employee->id, $this->leaveType->id, now()->year);
    $this->service->grantEntitlement($account, 21);

    $request = LeaveRequest::factory()->create([
        'company_id' => $this->company->id,
        'employee_id' => $this->employee->id,
        'leave_type_id' => $this->leaveType->id,
        'number_of_days' => 4,
    ]);

    $this->service->reserve($account, 4, $request);
    $this->service->consumeReservation($account, 4, $request);
    $this->service->restoreConsumed($account, 4, $request);
    $account->refresh();

    // used_days stays as historical record (ledger is append-only / never
    // rewrites the original debit); adjustment credits it back.
    expect((float) $account->used_days)->toBe(4.0);
    expect((float) $account->adjustment_days)->toBe(4.0);
    expect($this->service->availableBalance($account))->toBe(21.0);
});

it('never deletes or updates a posted ledger entry', function () {
    $account = $this->service->findOrCreateAccount($this->company->id, $this->employee->id, $this->leaveType->id, now()->year);
    $this->service->grantEntitlement($account, 10);
    $this->service->manualAdjustment($account, -2, 'Correction', 1);

    expect($account->entries()->count())->toBe(2);
    expect((float) $account->fresh()->available_days)->toBe(8.0);
});
