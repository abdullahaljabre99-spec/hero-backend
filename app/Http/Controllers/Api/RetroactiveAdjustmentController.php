<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Payroll\ApplyRetroactiveAdjustmentAction;
use App\Application\Actions\Payroll\AssignRetroactiveAdjustmentAction;
use App\Application\Actions\Payroll\CreateRetroactiveAdjustmentAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Exceptions\RetroactiveAdjustmentException;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\StoreRetroactiveAdjustmentRequest;
use App\Http\Resources\RetroactiveAdjustmentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RetroactiveAdjustmentController extends Controller
{
    public function index(Request $request, Company $company, ReportAccess $reportAccess): JsonResponse
    {
        $this->authorize('viewAny', [RetroactiveAdjustment::class, $company]);

        $query = RetroactiveAdjustment::forCompany($company->id)
            ->whereIn(
                'retroactive_adjustments.employee_id',
                $reportAccess->employeeIdsForAnyGrantedPermissions(
                    $request->user(),
                    $company->id,
                    ['payroll.view'],
                ),
            );

        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        return RetroactiveAdjustmentResource::collection(
            $query->orderByDesc('id')->paginate($request->integer('per_page', 25))
        )->response();
    }

    public function show(Company $company, int $retroactiveAdjustment, ReportAccess $reportAccess): JsonResponse
    {
        $adjustment = RetroactiveAdjustment::forCompany($company->id)
            ->whereIn(
                'retroactive_adjustments.employee_id',
                $reportAccess->employeeIdsForAnyGrantedPermissions(
                    request()->user(),
                    $company->id,
                    ['payroll.view'],
                ),
            )
            ->findOrFail($retroactiveAdjustment);
        $this->authorize('view', $adjustment);

        return (new RetroactiveAdjustmentResource($adjustment))->response();
    }

    public function store(
        StoreRetroactiveAdjustmentRequest $request,
        Company $company,
        CreateRetroactiveAdjustmentAction $action,
        ReportAccess $reportAccess,
    ): JsonResponse
    {
        $this->authorize('create', [RetroactiveAdjustment::class, $company]);

        $data = $request->validated();

        // Company-scoped lookups: a foreign-company id is simply not found.
        $employee = Employee::where('company_id', $company->id)
            ->whereIn(
                'employees.id',
                $reportAccess->employeeIdsForAnyGrantedPermissions(
                    $request->user(),
                    $company->id,
                    ['payroll.retroactive_adjustments.manage'],
                ),
            )
            ->findOrFail($data['employee_id']);
        $original = PayrollPeriod::forCompany($company->id)->findOrFail($data['original_period_id']);

        try {
            $adjustment = $action->execute(
                $employee,
                $original,
                (string) $data['amount'],
                $data['direction'],
                $data['currency'] ?? $original->currency,
                $data['explanation'],
                $data['source_type'] ?? 'manual',
                isset($data['source_id']) ? (int) $data['source_id'] : null,
                $request->user()->id,
            );
        } catch (RetroactiveAdjustmentException $e) {
            return $this->error($e);
        }

        return (new RetroactiveAdjustmentResource($adjustment))->response()->setStatusCode(201);
    }

    public function assign(
        Company $company,
        int $retroactiveAdjustment,
        AssignRetroactiveAdjustmentAction $assign,
        ApplyRetroactiveAdjustmentAction $apply,
        ReportAccess $reportAccess,
    ): JsonResponse
    {
        $adjustment = $this->scopedAdjustment(
            $company,
            $retroactiveAdjustment,
            request()->user(),
            $reportAccess,
        );
        $this->authorize('update', $adjustment);

        try {
            $adjustment = $assign->execute($adjustment);
            $adjustment = $apply->execute($adjustment);
        } catch (RetroactiveAdjustmentException $e) {
            return $this->error($e);
        } catch (PayrollValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new RetroactiveAdjustmentResource($adjustment))->response();
    }

    public function apply(
        Company $company,
        int $retroactiveAdjustment,
        ApplyRetroactiveAdjustmentAction $apply,
        ReportAccess $reportAccess,
    ): JsonResponse
    {
        $adjustment = $this->scopedAdjustment(
            $company,
            $retroactiveAdjustment,
            request()->user(),
            $reportAccess,
        );
        $this->authorize('update', $adjustment);

        try {
            $adjustment = $apply->execute($adjustment);
        } catch (RetroactiveAdjustmentException $e) {
            return $this->error($e);
        } catch (PayrollValidationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], 422);
        }

        return (new RetroactiveAdjustmentResource($adjustment))->response();
    }

    private function error(RetroactiveAdjustmentException $e): JsonResponse
    {
        $status = match ($e->code) {
            'retroactive_invalid_direction', 'retroactive_invalid_amount', 'retroactive_invalid_source_reference' => 422,
            default => 409,
        };

        return response()->json(['error' => $e->code, 'message' => $e->getMessage()], $status);
    }

    private function scopedAdjustment(
        Company $company,
        int $adjustmentId,
        \App\Domain\Identity\Models\User $user,
        ReportAccess $reportAccess,
    ): RetroactiveAdjustment {
        return RetroactiveAdjustment::forCompany($company->id)
            ->whereIn(
                'retroactive_adjustments.employee_id',
                $reportAccess->employeeIdsForAnyGrantedPermissions(
                    $user,
                    $company->id,
                    ['payroll.retroactive_adjustments.manage'],
                ),
            )
            ->findOrFail($adjustmentId);
    }
}
