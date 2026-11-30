<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\LeaveBalanceService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/*
 * F-04 — real row-lock contention. SQLite ignores SELECT ... FOR UPDATE, so this can only be proven on
 * MySQL/InnoDB: run with `php artisan test -c phpunit.mysql.xml --filter=LeaveBalanceMysqlLockingTest`.
 * Skipped on any other driver. It uses migrations (not the wrapping transaction of RefreshDatabase)
 * because a second connection must be able to SEE the committed rows.
 *
 * NOT EXECUTED in the environment that produced this patch (no MySQL server was available): run it
 * locally before release.
 */

$onMysql = (getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? '')) === 'mysql';

// Apply the migration trait only on MySQL so the file is a clean skip everywhere else.
if ($onMysql) {
    uses(DatabaseMigrations::class);
}

it('blocks a second session from locking an account row that the first session holds', function () {
    $company = Company::factory()->create();
    $employee = Employee::factory()->for($company)->create();
    $type = LeaveType::factory()->create(['company_id' => $company->id]);
    $svc = app(LeaveBalanceService::class);
    $account = $svc->findOrCreateAccount($company->id, $employee->id, $type->id, now()->year);

    Config::set('database.connections.second', Config::get('database.connections.'.Config::get('database.default')));
    $second = DB::connection('second');

    DB::beginTransaction();
    $svc->lockAccount($account->id); // session 1 holds the row lock

    try {
        $second->statement('SET SESSION innodb_lock_wait_timeout = 1');
        $second->beginTransaction();
        $blocked = false;
        try {
            // NOWAIT fails immediately (MySQL 8.0+, error 3572) when another session holds the lock.
            $second->select('SELECT id FROM leave_balance_accounts WHERE id = ? FOR UPDATE NOWAIT', [$account->id]);
        } catch (QueryException $e) {
            $blocked = str_contains($e->getMessage(), '3572') || str_contains($e->getMessage(), 'NOWAIT');
        }
        expect($blocked)->toBeTrue();
        $second->rollBack();
    } finally {
        DB::rollBack();
    }

    // once session 1 released the lock, session 2 can take it
    $second->beginTransaction();
    expect($second->select('SELECT id FROM leave_balance_accounts WHERE id = ? FOR UPDATE NOWAIT', [$account->id]))->toHaveCount(1);
    $second->rollBack();
})->skip(! $onMysql, 'Requires MySQL/InnoDB row locks (run with phpunit.mysql.xml).');
