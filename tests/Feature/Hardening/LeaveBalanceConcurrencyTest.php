<?php

use App\Application\Actions\Leave\SubmitLeaveRequestAction;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Exceptions\LeaveValidationException;
use App\Domain\Leave\Models\LeaveBalanceAccount;
use App\Domain\Leave\Models\LeaveBalanceEntry;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalanceService;
use App\Domain\Workflow\Models\WorkflowDefinition;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/*
 * F-04 — leave balance reservation safety.
 *
 * What these tests prove (SQLite, single connection): the decision and the ledger posting happen on a
 * freshly loaded, locked account row; stale in-memory models cannot overwrite each other (the lost
 * update that used to drift ledger vs totals); repeated postings for one request are idempotent;
 * account creation recovers from a unique-key race; a failure after reservation rolls everything back.
 *
 * What they CANNOT prove: true parallel interleaving of two database sessions. SQLite ignores
 * SELECT ... FOR UPDATE and serializes writers at the file level, so real lock contention is only
 * observable on MySQL/InnoDB. See tests/Feature/Hardening/LeaveBalanceMysqlLockingTest.php (skipped
 * unless the suite runs against MySQL) and docs/HARDENING_NOTES.md.
 */

uses(RefreshDatabase::class);

function f04World(float $entitlement = 10.0): array
{
    $company = Company::factory()->create();
    defineLeaveWorkflow($company);
    $employee = Employee::factory()->for($company)->create(['status' => 'active']);
    $submitter = User::factory()->create(['company_id' => $company->id]);
    $type = LeaveType::factory()->create(['company_id' => $company->id]);
    $svc = app(LeaveBalanceService::class);
    $account = $svc->findOrCreateAccount($company->id, $employee->id, $type->id, now()->year);
    $svc->grantEntitlement($account, $entitlement);

    return compact('company', 'employee', 'submitter', 'type', 'svc', 'account');
}

function f04Submit(array $w, string $from, string $to): LeaveRequest
{
    return app(SubmitLeaveRequestAction::class)->execute(
        companyId: $w['company']->id, employeeId: $w['employee']->id, leaveTypeId: $w['type']->id,
        startDate: Carbon::parse(now()->year.'-'.$from), endDate: Carbon::parse(now()->year.'-'.$to),
        halfDayStart: false, halfDayEnd: false, reason: null, attachmentPath: null,
        submittedByUserId: $w['submitter']->id,
    );
}

/** The ledger invariant: persisted totals equal what the append-only entries add up to. */
function f04AssertLedgerMatchesTotals(LeaveBalanceAccount $account): void
{
    $account->refresh();
    $sum = fn (string $type) => (float) LeaveBalanceEntry::where('leave_balance_account_id', $account->id)->where('entry_type', $type)->sum('amount_days');

    // reserved = |reserved entries| - |released entries|
    $reserved = abs($sum('reserved')) - abs($sum('released'));
    expect(round((float) $account->reserved_days, 2))->toBe(round($reserved, 2));
    expect(round((float) $account->used_days, 2))->toBe(round(abs($sum('used')), 2));
    expect(round((float) $account->available_days, 2))->toBe($account->recomputeAvailable());
}

it('does not lose a reservation when two stale in-memory accounts post one after another', function () {
    $w = f04World(10);
    $reqA = LeaveRequest::factory()->create(['company_id' => $w['company']->id, 'employee_id' => $w['employee']->id, 'leave_type_id' => $w['type']->id]);
    $reqB = LeaveRequest::factory()->create(['company_id' => $w['company']->id, 'employee_id' => $w['employee']->id, 'leave_type_id' => $w['type']->id]);

    // Two requests each loaded the account BEFORE the other posted: classic stale-read interleaving.
    $staleA = LeaveBalanceAccount::findOrFail($w['account']->id);
    $staleB = LeaveBalanceAccount::findOrFail($w['account']->id);

    $w['svc']->reserve($staleA, 4, $reqA);
    $w['svc']->reserve($staleB, 3, $reqB); // before the fix this overwrote the first reservation

    $account = $w['account']->fresh();
    expect((float) $account->reserved_days)->toBe(7.0)
        ->and((float) $account->available_days)->toBe(3.0)
        ->and(LeaveBalanceEntry::where('leave_balance_account_id', $account->id)->where('entry_type', 'reserved')->count())->toBe(2);

    // and the caller's instances were refreshed from the locked row, not left stale
    expect((float) $staleB->reserved_days)->toBe(7.0);
    f04AssertLedgerMatchesTotals($account);
});

it('refuses a second submission that would exceed the balance, reading availability from the locked row', function () {
    $w = f04World(3); // exactly three days available

    $first = f04Submit($w, '11-10', '11-12'); // 3 days
    expect((float) $w['account']->fresh()->reserved_days)->toBe(3.0);

    try {
        f04Submit($w, '12-01', '12-02'); // would need 2 more days
        $this->fail('Expected insufficient balance.');
    } catch (LeaveValidationException $e) {
        expect($e->code)->toBe('insufficient_leave_balance');
    }

    expect(LeaveRequest::count())->toBe(1)
        ->and((float) $w['account']->fresh()->reserved_days)->toBe(3.0);
    f04AssertLedgerMatchesTotals($w['account']);
});

it('is idempotent: reserving, releasing or consuming the same request twice posts only once', function () {
    $w = f04World(10);
    $req = LeaveRequest::factory()->create(['company_id' => $w['company']->id, 'employee_id' => $w['employee']->id, 'leave_type_id' => $w['type']->id]);

    $w['svc']->reserve($w['account'], 2, $req);
    $w['svc']->reserve($w['account'], 2, $req); // duplicate delivery / retry

    expect((float) $w['account']->fresh()->reserved_days)->toBe(2.0)
        ->and(LeaveBalanceEntry::where('entry_type', 'reserved')->count())->toBe(1);

    $w['svc']->consumeReservation($w['account'], 2, $req);
    $w['svc']->consumeReservation($w['account'], 2, $req);

    $account = $w['account']->fresh();
    expect((float) $account->reserved_days)->toBe(0.0)->and((float) $account->used_days)->toBe(2.0);
    f04AssertLedgerMatchesTotals($account);
});

it('has a database-level unique backstop against a duplicate ledger entry per request', function () {
    $w = f04World(10);
    $req = LeaveRequest::factory()->create(['company_id' => $w['company']->id, 'employee_id' => $w['employee']->id, 'leave_type_id' => $w['type']->id]);
    $w['svc']->reserve($w['account'], 2, $req);

    $row = [
        'company_id' => $w['company']->id, 'leave_balance_account_id' => $w['account']->id, 'entry_type' => 'reserved',
        'amount_days' => -2, 'source_type' => LeaveRequest::class, 'source_id' => $req->id, 'created_at' => now(),
    ];

    expect(fn () => DB::table('leave_balance_entries')->insert($row))->toThrow(UniqueConstraintViolationException::class);
});

it('creates a missing balance account safely when a concurrent request wins the insert', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->for($company)->create();
    $type = LeaveType::factory()->create(['company_id' => $company->id]);
    $year = now()->year;

    // Simulate the race: right before OUR insert, "another request" inserts the same account.
    $raced = false;
    LeaveBalanceAccount::creating(function () use (&$raced, $company, $employee, $type, $year) {
        if ($raced) {
            return;
        }
        $raced = true;
        DB::table('leave_balance_accounts')->insert([
            'company_id' => $company->id, 'employee_id' => $employee->id, 'leave_type_id' => $type->id,
            'period_year' => $year, 'created_at' => now(), 'updated_at' => now(),
        ]);
    });

    $account = app(LeaveBalanceService::class)->findOrCreateAccount($company->id, $employee->id, $type->id, $year);

    expect($raced)->toBeTrue()
        ->and($account->exists)->toBeTrue()
        ->and(LeaveBalanceAccount::where('employee_id', $employee->id)->count())->toBe(1);
});

it('rolls back the reservation and the request when starting the workflow fails', function () {
    $w = f04World(10);
    // Break the active definition's only condition set so the engine refuses to start (F-06 guard).
    $definition = WorkflowDefinition::where('company_id', $w['company']->id)->firstOrFail();
    $definition->conditionSets()->first()->steps()->delete();

    try {
        f04Submit($w, '11-10', '11-11');
        $this->fail('Expected the submission to fail.');
    } catch (LeaveValidationException $e) {
        expect($e->code)->toBe('workflow_not_configured');
    }

    expect(LeaveRequest::count())->toBe(0)
        ->and((float) $w['account']->fresh()->reserved_days)->toBe(0.0)
        ->and(LeaveBalanceEntry::where('entry_type', 'reserved')->count())->toBe(0);
});

it('serializes submissions of one employee across leave types so overlapping dates are caught', function () {
    $w = f04World(10);
    $otherType = LeaveType::factory()->create(['company_id' => $w['company']->id]);
    $svc = app(LeaveBalanceService::class);
    $svc->grantEntitlement($svc->findOrCreateAccount($w['company']->id, $w['employee']->id, $otherType->id, now()->year), 10);

    f04Submit($w, '11-10', '11-12');

    // Same dates through a DIFFERENT leave type: rejected by the overlap rule (checked under the
    // employee lock, so it cannot slip past a concurrent first submission).
    expect(fn () => app(SubmitLeaveRequestAction::class)->execute(
        companyId: $w['company']->id, employeeId: $w['employee']->id, leaveTypeId: $otherType->id,
        startDate: Carbon::parse(now()->year.'-11-11'), endDate: Carbon::parse(now()->year.'-11-11'),
        halfDayStart: false, halfDayEnd: false, reason: null, attachmentPath: null,
        submittedByUserId: $w['submitter']->id,
    ))->toThrow(LeaveValidationException::class);
});
