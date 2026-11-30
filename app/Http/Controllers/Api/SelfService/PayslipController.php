<?php

namespace App\Http\Controllers\Api\SelfService;

use App\Application\Queries\SelfService\OwnRecordQuery;
use App\Domain\Payroll\Enums\PayrollPeriodStatus;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Http\Controllers\Api\SelfService\Concerns\ResolvesSelfService;
use App\Http\Controllers\Controller;
use App\Http\Resources\PayrollLineResource;
use Illuminate\Http\JsonResponse;

/**
 * Payslips of the caller only, and only for CLOSED payroll periods: an open,
 * in-review or approved period is still being calculated and is not a final
 * statement (docs/CLAUDE.md §15/§21). Lines follow the existing payslip rule
 * (component `show_on_payslip`). Manual-adjustment internals and calculation
 * metadata are not exposed.
 */
class PayslipController extends Controller
{
    use ResolvesSelfService;

    public function index(OwnRecordQuery $own): JsonResponse
    {
        $records = $this->closedRecords($own)->with('period')->get()
            ->sortByDesc(fn ($r) => $r->period->end_date)->values();

        return response()->json(['data' => $records->map(fn ($r) => [
            'id' => $r->id,
            'period' => $this->period($r),
            'currency' => $r->currency,
            'gross_amount' => $r->gross_amount,
            'deductions_total' => $r->deductions_total,
            'net_amount' => $r->net_amount,
        ])->values()]);
    }

    public function show(int $record, OwnRecordQuery $own): JsonResponse
    {
        $r = $this->closedRecords($own)->with(['period', 'lines.component'])->findOrFail($record);

        $visible = $r->lines->filter(fn ($l) => $l->payroll_component_id === null
            || ($l->component !== null && $l->component->show_on_payslip))->values();

        return response()->json(['data' => [
            'id' => $r->id,
            'period' => $this->period($r),
            'currency' => $r->currency,
            'lines' => PayrollLineResource::collection($visible)->map(fn ($line) => collect($line->resolve())->except(['calculation_metadata', 'source_id'])->all())->values(),
            'gross_amount' => $r->gross_amount,
            'deductions_total' => $r->deductions_total,
            'net_amount' => $r->net_amount,
        ]]);
    }

    private function closedRecords(OwnRecordQuery $own)
    {
        return $own->for(PayrollEmployeeRecord::class, $this->ctx())
            ->whereHas('period', fn ($p) => $p->withoutGlobalScopes()
                ->where('company_id', $this->ctx()->companyId)
                ->where('status', PayrollPeriodStatus::Closed->value));
    }

    private function period(PayrollEmployeeRecord $r): array
    {
        return [
            'id' => $r->period->id,
            'label' => $r->period->period_label,
            'start_date' => $r->period->start_date->toDateString(),
            'end_date' => $r->period->end_date->toDateString(),
            'payment_date' => $r->period->payment_date?->toDateString(),
        ];
    }
}
