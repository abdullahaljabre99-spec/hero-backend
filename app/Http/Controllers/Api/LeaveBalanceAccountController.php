<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Leave\AdjustLeaveBalanceAction;
use App\Application\Services\Leave\LeaveScopeResolver;
use App\Domain\Leave\Models\LeaveBalanceAccount;
use App\Http\Controllers\Controller;
use App\Http\Requests\Leave\AdjustLeaveBalanceRequest;
use App\Http\Resources\LeaveBalanceAccountResource;
use App\Http\Resources\LeaveBalanceEntryResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveBalanceAccountController extends Controller
{
    public function index(Request $request, int $company, LeaveScopeResolver $scope): JsonResponse
    {
        $this->authorize('viewAny', LeaveBalanceAccount::class);

        $permission = $scope->hasAccess($request->user(), $company, 'leave.balances.view')
            ? 'leave.balances.view'
            : 'leave.balances.adjust';
        $accounts = LeaveBalanceAccount::forCompany($company)
            ->whereIn('employee_id', $scope->requireEmployeeIds($request->user(), $company, $permission))
            ->with(['leaveType', 'employee'])
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->when($request->filled('leave_type_id'), fn ($q) => $q->where('leave_type_id', $request->integer('leave_type_id')))
            ->when($request->filled('period_year'), fn ($q) => $q->where('period_year', $request->integer('period_year')))
            ->paginate(min(max($request->integer('per_page', 25), 1), 100));

        return LeaveBalanceAccountResource::collection($accounts)->response();
    }

    public function show(int $company, int $account): JsonResponse
    {
        $model = LeaveBalanceAccount::forCompany($company)->with(['leaveType', 'employee'])->findOrFail($account);
        $this->authorize('view', $model);

        return (new LeaveBalanceAccountResource($model))->response();
    }

    public function entries(int $company, int $account): JsonResponse
    {
        $model = LeaveBalanceAccount::forCompany($company)->findOrFail($account);
        $this->authorize('view', $model);

        $entries = $model->entries()->orderByDesc('created_at')->paginate(50);

        return LeaveBalanceEntryResource::collection($entries)->response();
    }

    public function adjust(
        AdjustLeaveBalanceRequest $request,
        int $company,
        AdjustLeaveBalanceAction $action,
        LeaveScopeResolver $scope,
    ): JsonResponse {
        $this->authorize('update', LeaveBalanceAccount::class);

        $data = $request->validated();
        abort_unless(
            $scope->allowsEmployee($request->user(), $company, 'leave.balances.adjust', (int) $data['employee_id']),
            403,
        );

        $account = $action->execute(
            companyId: $company,
            employeeId: $data['employee_id'],
            leaveTypeId: $data['leave_type_id'],
            periodYear: $data['period_year'],
            signedDays: (float) $data['signed_days'],
            reason: $data['reason'],
            actorUserId: $request->user()->id,
        );

        return (new LeaveBalanceAccountResource($account->load(['leaveType', 'employee'])))->response();
    }
}
