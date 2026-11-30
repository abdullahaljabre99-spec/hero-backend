<?php

namespace App\Http\Controllers\Api;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Http\Controllers\Controller;
use App\Http\Resources\PayrollEmployeeRecordResource;
use App\Http\Resources\PayrollLineResource;
use Illuminate\Http\JsonResponse;

class PayrollEmployeeRecordController extends Controller
{
    public function show(Company $company, int $payrollEmployeeRecord, ReportAccess $reportAccess): JsonResponse
    {
        $record = $reportAccess->constrainPayrollEmployeeRecords(
            PayrollEmployeeRecord::forCompany($company->id)->with(['lines', 'warnings']),
            request()->user(),
            $company->id,
            ['payroll.view'],
        )->findOrFail($payrollEmployeeRecord);
        $this->authorize('view', $record);

        return (new PayrollEmployeeRecordResource($record))->response();
    }

    /**
     * docs/CLAUDE.md Phase 9 scope "Payslips" / docs/MODULES.md §19
     * "payslip data" / "payslip visibility depends on component
     * configuration". Returns the structured payslip DATA (not a
     * rendered document/PDF — no output format is specified anywhere in
     * the source docs, so none is invented; see
     * PHASE_9_IMPLEMENTATION_REPORT.md).
     */
    public function payslip(Company $company, int $payrollEmployeeRecord, ReportAccess $reportAccess): JsonResponse
    {
        $record = $reportAccess->constrainPayrollEmployeeRecords(
            PayrollEmployeeRecord::forCompany($company->id)->with(['employee', 'period', 'lines.component']),
            request()->user(),
            $company->id,
            ['payroll.view'],
        )
            ->findOrFail($payrollEmployeeRecord);

        $this->authorize('view', $record);

        $visibleLines = $record->lines->filter(function ($line) {
            if ($line->payroll_component_id === null) {
                return true; // base salary, attendance, leave, overtime, manual adjustments are always shown
            }

            return $line->component !== null && $line->component->show_on_payslip;
        })->values();

        return response()->json([
            'data' => [
                'employee_id' => $record->employee_id,
                'employee_name' => trim(($record->employee?->first_name ?? '').' '.($record->employee?->last_name ?? '')),
                'period' => [
                    'id' => $record->period->id,
                    'label' => $record->period->period_label,
                    'start_date' => $record->period->start_date->toDateString(),
                    'end_date' => $record->period->end_date->toDateString(),
                    'payment_date' => $record->period->payment_date?->toDateString(),
                ],
                'currency' => $record->currency,
                'lines' => PayrollLineResource::collection($visibleLines),
                'gross_amount' => $record->gross_amount,
                'deductions_total' => $record->deductions_total,
                'net_amount' => $record->net_amount,
            ],
        ]);
    }
}
