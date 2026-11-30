<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Payroll\ApprovePayrollPeriodAction;
use App\Application\Actions\Payroll\CalculatePayrollPeriodAction;
use App\Application\Actions\Payroll\ClosePayrollPeriodAction;
use App\Application\Actions\Payroll\OpenPayrollPeriodAction;
use App\Application\Actions\Payroll\ReopenPayrollPeriodAction;
use App\Application\Actions\Payroll\SubmitPayrollPeriodForReviewAction;
use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Exceptions\PayrollLockedException;
use App\Domain\Payroll\Exceptions\PayrollTransitionException;
use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use App\Application\Services\Reporting\ReportAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\OpenPayrollPeriodRequest;
use App\Http\Requests\Payroll\ReopenPayrollPeriodRequest;
use App\Http\Resources\PayrollEmployeeRecordResource;
use App\Http\Resources\PayrollPeriodResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

class PayrollPeriodController extends Controller
{
    public function index(Request $request, Company $company): JsonResponse
    {
        $this->authorize('viewAny', [PayrollPeriod::class, $company]);

        $periods = PayrollPeriod::forCompany($company->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->orderByDesc('start_date')
            ->paginate($request->integer('per_page', 25));

        return PayrollPeriodResource::collection($periods)->response();
    }

    public function store(OpenPayrollPeriodRequest $request, Company $company, OpenPayrollPeriodAction $action): JsonResponse
    {
        $this->authorize('create', [PayrollPeriod::class, $company]);

        $data = $request->validated();

        try {
            $period = $action->execute(
                $company,
                $data['period_label'],
                $data['start_date'],
                $data['end_date'] ?? null,
                $data['payment_date'] ?? null,
                $data['currency'] ?? null,
                $request->user()->id,
            );
        } catch (PayrollValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new PayrollPeriodResource($period))->response()->setStatusCode(201);
    }

    public function show(Company $company, int $payrollPeriod): JsonResponse
    {
        $period = PayrollPeriod::forCompany($company->id)->findOrFail($payrollPeriod);
        $this->authorize('view', $period);

        return (new PayrollPeriodResource($period))->response();
    }

    public function destroy(Company $company, int $payrollPeriod): JsonResponse
    {
        try {
            $deleted = DB::transaction(function () use ($company, $payrollPeriod): bool {
                $period = PayrollPeriod::forCompany($company->id)
                    ->lockForUpdate()
                    ->findOrFail($payrollPeriod);
                $this->authorize('delete', $period);

                if (RetroactiveAdjustment::forCompany($company->id)
                    ->where(function ($query) use ($period) {
                        $query->where('original_period_id', $period->id)
                            ->orWhere('target_open_period_id', $period->id);
                    })
                    ->exists()) {
                    return false;
                }

                $period->delete();

                return true;
            });
        } catch (QueryException $exception) {
            if (! in_array($exception->getCode(), ['23000', '23503'], true)) {
                throw $exception;
            }

            return response()->json([
                'message' => 'لا يمكن حذف الدورة لارتباطها بمعاملات مالية أخرى.',
            ], 409);
        }

        if (! $deleted) {
            return response()->json([
                'message' => 'لا يمكن حذف الدورة لارتباطها بتسوية مالية سابقة.',
            ], 409);
        }

        return response()->json(['message' => 'تم حذف دورة الراتب.']);
    }

    public function records(
        Request $request,
        Company $company,
        int $payrollPeriod,
        ReportAccess $reportAccess,
    ): JsonResponse
    {
        $period = PayrollPeriod::forCompany($company->id)->findOrFail($payrollPeriod);
        $this->authorize('view', $period);
        $this->authorize('viewAny', [PayrollEmployeeRecord::class, $company]);

        $records = $reportAccess->constrainPayrollEmployeeRecords(
            $period->employeeRecords()->getQuery()->with(['employee:id,employee_number,first_name,last_name', 'lines', 'warnings']),
            $request->user(),
            $company->id,
            ['payroll.view'],
        )->paginate($request->integer('per_page', 50));

        return PayrollEmployeeRecordResource::collection($records)->response();
    }

    public function calculate(Company $company, int $payrollPeriod, CalculatePayrollPeriodAction $action): JsonResponse
    {
        $period = PayrollPeriod::forCompany($company->id)->findOrFail($payrollPeriod);
        $this->authorize('calculate', $period);

        try {
            $updated = $action->execute($period);
        } catch (PayrollLockedException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 409);
        } catch (PayrollTransitionException $e) {
            return response()->json(['error' => 'invalid_payroll_transition', 'message' => $e->getMessage()], 409);
        } catch (PayrollValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new PayrollPeriodResource($updated))->response();
    }

    public function submit(Company $company, int $payrollPeriod, SubmitPayrollPeriodForReviewAction $action): JsonResponse
    {
        $period = PayrollPeriod::forCompany($company->id)->findOrFail($payrollPeriod);
        $this->authorize('submit', $period);

        try {
            $updated = $action->execute($period, request()->user()->id);
        } catch (PayrollTransitionException $e) {
            return response()->json(['error' => 'invalid_payroll_transition', 'message' => $e->getMessage()], 409);
        } catch (PayrollValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new PayrollPeriodResource($updated))->response();
    }

    public function approve(Company $company, int $payrollPeriod, ApprovePayrollPeriodAction $action): JsonResponse
    {
        $period = PayrollPeriod::forCompany($company->id)->findOrFail($payrollPeriod);
        $this->authorize('approve', $period);

        try {
            $updated = $action->execute($period, request()->user()->id);
        } catch (PayrollTransitionException $e) {
            return response()->json(['error' => 'invalid_payroll_transition', 'message' => $e->getMessage()], 409);
        } catch (PayrollValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new PayrollPeriodResource($updated))->response();
    }

    public function close(Company $company, int $payrollPeriod, ClosePayrollPeriodAction $action): JsonResponse
    {
        $period = PayrollPeriod::forCompany($company->id)->findOrFail($payrollPeriod);
        $this->authorize('close', $period);

        try {
            $updated = $action->execute($period, request()->user()->id);
        } catch (PayrollTransitionException $e) {
            return response()->json(['error' => 'invalid_payroll_transition', 'message' => $e->getMessage()], 409);
        }

        return (new PayrollPeriodResource($updated))->response();
    }

    public function reopen(ReopenPayrollPeriodRequest $request, Company $company, int $payrollPeriod, ReopenPayrollPeriodAction $action): JsonResponse
    {
        $period = PayrollPeriod::forCompany($company->id)->findOrFail($payrollPeriod);
        $this->authorize('reopen', $period);

        try {
            $updated = $action->execute($period, $request->user()->id, $request->validated()['reason']);
        } catch (PayrollTransitionException $e) {
            return response()->json(['error' => 'invalid_payroll_transition', 'message' => $e->getMessage()], 409);
        } catch (PayrollValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new PayrollPeriodResource($updated))->response();
    }
}
