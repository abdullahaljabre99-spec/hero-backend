<?php

use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Lifecycle\Models\Contract;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationReason;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/../Reporting/ReportingTestHelpers.php';
require_once __DIR__.'/../Termination/TerminationTestHelpers.php';

uses(RefreshDatabase::class);

/** Grow one company's data and assert the number of SQL statements per request does not grow with it (no N+1). */
function qsGrow(Company $c, int $rows): void
{
    $reason = TerminationReason::withoutGlobalScopes()->where('company_id', $c->id)->first() ?? tmReason($c);
    $type = LeaveType::query()->where('company_id', $c->id)->first() ?? LeaveType::factory()->create(['company_id' => $c->id]);
    for ($i = 0; $i < $rows; $i++) {
        $e = rpEmployee($c, ['first_name' => 'Zed'.$i, 'last_name' => 'Tester']);
        Contract::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id]);
        EmployeeDocument::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id]);
        LeaveRequest::factory()->create(['company_id' => $c->id, 'employee_id' => $e->id, 'leave_type_id' => $type->id]);
        TerminationCase::withoutGlobalScopes()->create([
            'company_id' => $c->id, 'employee_id' => $e->id, 'termination_reason_id' => $reason->id, 'status' => 'draft',
            'request_date' => '2026-02-01', 'effective_date' => '2026-03-15', 'open_employee_key' => $e->id,
        ]);
    }
}

function qsCount(callable $request): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $request();
    $n = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $n;
}

test('report, dashboard and search query counts do not grow with the number of rows', function () {
    $this->seed(PermissionSeeder::class);
    $c = Company::factory()->create();
    $user = User::factory()->create(['company_id' => $c->id]);
    $role = Role::query()->create(['company_id' => $c->id, 'name' => 'All', 'code' => 'ALL', 'status' => 'active']);
    $role->permissions()->attach(Permission::query()->where('key', 'not like', 'platform.%')->pluck('id')->all());
    $user->roles()->attach($role->id, ['company_id' => $c->id]);
    Sanctum::actingAs($user, ['*']);

    $urls = [
        'employees' => 'reports/employees?to=2026-03-31', 'terminations' => 'reports/terminations?'.RP_Q,
        'contracts' => 'reports/contracts?'.RP_Q, 'documents' => 'reports/documents?'.RP_Q,
        'leave' => 'reports/leave?'.RP_Q, 'dashboard' => 'dashboard?'.RP_Q, 'search' => 'search?q=zed',
    ];

    qsGrow($c, 3);
    $small = [];
    foreach ($urls as $name => $url) {
        $small[$name] = qsCount(fn () => $this->getJson(rpUrl($c, $url))->assertOk());
    }

    qsGrow($c, 20);
    $large = [];
    foreach ($urls as $name => $url) {
        $large[$name] = qsCount(fn () => $this->getJson(rpUrl($c, $url))->assertOk());
    }

    expect($large)->toBe($small);
});
