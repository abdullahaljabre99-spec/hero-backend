<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Payroll\CreateManualPayrollAdjustmentAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Exceptions\PayrollLockedException;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollManualAdjustment;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\StoreManualPayrollAdjustmentRequest;
use App\Http\Resources\PayrollManualAdjustmentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PayrollManualAdjustmentController extends Controller
{
    public function index(
        Request $request,
        Company $company,
        int $payrollEmployeeRecord,
        ReportAccess $reportAccess,
    ): JsonResponse {
        $this->authorize('viewAny', [PayrollManualAdjustment::class, $company]);

        $record = $reportAccess->constrainPayrollEmployeeRecords(
            PayrollEmployeeRecord::forCompany($company->id),
            $request->user(),
            $company->id,
            ['payroll.view'],
        )->findOrFail($payrollEmployeeRecord);

        $adjustments = PayrollManualAdjustment::forCompany($company->id)
            ->where('payroll_employee_record_id', $record->id)
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 25));

        return PayrollManualAdjustmentResource::collection($adjustments)->response();
    }

    public function store(
        StoreManualPayrollAdjustmentRequest $request,
        Company $company,
        int $payrollEmployeeRecord,
        CreateManualPayrollAdjustmentAction $action,
        ReportAccess $reportAccess,
    ): JsonResponse {
        $this->authorize('create', [PayrollManualAdjustment::class, $company]);

        $record = $reportAccess->constrainPayrollEmployeeRecords(
            PayrollEmployeeRecord::forCompany($company->id),
            $request->user(),
            $company->id,
            ['payroll.manual_adjustments.manage'],
        )->findOrFail($payrollEmployeeRecord);
        $data = $request->validated();

        try {
            $adjustment = $action->execute(
                $record,
                (string) $data['new_value'],
                $data['direction'],
                $data['reason'],
                $request->user()->id,
            );
        } catch (PayrollLockedException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 409);
        }

        return (new PayrollManualAdjustmentResource($adjustment))->response()->setStatusCode(201);
    }
}
