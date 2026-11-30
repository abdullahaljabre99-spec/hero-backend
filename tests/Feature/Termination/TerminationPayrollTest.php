<?php

use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use App\Domain\Termination\Models\FinalSettlementLine;
use App\Domain\Termination\Models\TerminationPayrollImpact;
use Illuminate\Foundation\Testing\RefreshDatabase;

require_once __DIR__.'/TerminationTestHelpers.php';

uses(RefreshDatabase::class);

beforeEach(fn () => $this->travelTo('2026-04-05'));

function tpSetup(string $effective = '2026-03-10'): array
{
    $company = Company::factory()->create();
    $employee = lcEmployee($company);
    tmActor($company);
    $id = tmCreate($company, $employee, tmReason($company), $effective);
    tmDrive($company, $id, 'settlement');

    return [$company, $employee, $id];
}

it('never mutates a closed payroll period: overpayment is recovered through the settlement instead', function () {
    [$company, $employee, $id] = tpSetup();
    $period = lcClosedPeriod($company, $employee, '2026-03-01', '2026-03-31', 'March 2026');
    $record = PayrollEmployeeRecord::withoutGlobalScopes()->where('payroll_period_id', $period->id)->first();
    $periodBefore = $period->fresh()->getAttributes();
    $recordBefore = $record->fresh()->getAttributes();
    $retroBefore = RetroactiveAdjustment::withoutGlobalScopes()->count();

    $response = tmPost($company, "terminations/{$id}/settlement/calculate")->assertOk();

    // 1000 / 31 days x 21 days after the termination date.
    $response->assertJsonPath('data.net_amount', '-677.42')->assertJsonPath('data.shortfall_amount', '677.42')->assertJsonPath('data.calculation_context.window_days', 0);
    $line = FinalSettlementLine::withoutGlobalScopes()->where('category', 'payroll_overpayment')->first();
    expect($line->direction)->toBe('deduction')->and($line->amount)->toBe('677.42')->and($line->basis)->toContain('Closed payroll is not modified');

    $impact = TerminationPayrollImpact::withoutGlobalScopes()->first();
    expect($impact->payroll_period_id)->toBe($period->id)->and($impact->affected_days)->toBe(21)->and($impact->period_days)->toBe(31);

    expect($period->fresh()->getAttributes())->toBe($periodBefore);
    expect($record->fresh()->getAttributes())->toBe($recordBefore);
    expect(RetroactiveAdjustment::withoutGlobalScopes()->count())->toBe($retroBefore);
});

it('does not duplicate the payroll impact when the settlement is recalculated', function () {
    [$company, $employee, $id] = tpSetup();
    lcClosedPeriod($company, $employee, '2026-03-01', '2026-03-31', 'March 2026');

    tmPost($company, "terminations/{$id}/settlement/calculate")->assertOk();
    tmPost($company, "terminations/{$id}/settlement/calculate")->assertOk()->assertJsonPath('data.calculation_version', 2);

    expect(TerminationPayrollImpact::withoutGlobalScopes()->count())->toBe(1);
});

it('links the payroll overpayment settlement line to its termination payroll impact', function () {
    [$company, $employee, $id] = tpSetup();

    // Keep the IDs of the impact and its payroll period distinct.
    PayrollPeriod::factory()->create([
        'company_id' => $company->id,
        'period_label' => 'Dummy Period',
        'start_date' => '2026-01-01',
        'end_date' => '2026-01-31',
        'status' => 'closed',
    ]);

    $period = lcClosedPeriod(
        $company,
        $employee,
        '2026-03-01',
        '2026-03-31',
        'March 2026'
    );

    tmPost($company, "terminations/{$id}/settlement/calculate")->assertOk();

    $impact = TerminationPayrollImpact::withoutGlobalScopes()->firstOrFail();

    $line = FinalSettlementLine::withoutGlobalScopes()
        ->where('category', 'payroll_overpayment')
        ->firstOrFail();

    expect($line->source_type)
        ->toBe('termination_payroll_impact')
        ->and((int) $line->source_id)
        ->toBe((int) $impact->id)
        ->and((int) $line->source_id)
        ->not->toBe((int) $period->id);
});
