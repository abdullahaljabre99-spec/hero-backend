<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Attendance\ApplyAttendanceCorrectionAction;
use App\Application\Actions\Attendance\DecideAttendanceCorrectionAction;
use App\Application\Actions\Attendance\RequestAttendanceCorrectionAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Attendance\Models\AttendanceCorrectionRequest as CorrectionModel;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\DecideAttendanceCorrectionRequest;
use App\Http\Requests\Attendance\RequestAttendanceCorrectionRequest as CorrectionFormRequest;
use App\Http\Resources\AttendanceCorrectionRequestResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AttendanceCorrectionRequestController extends Controller
{
    public function employees(Request $request, Company $company, ReportAccess $access)
    {
        $scope = $access->scopeForAnyGrantedPermissions($request->user(), (int) $company->id, [
            'attendance.corrections.manage',
        ]);
        abort_unless($scope !== null, 403);

        $employees = $scope->constrain(
            DB::table('employees')->where('employees.company_id', $company->id),
            'employees.',
        )->where('employees.status', 'active')
            ->orderBy('employees.first_name')
            ->orderBy('employees.last_name')
            ->get(['employees.id', 'employees.company_id', 'employees.employee_number', 'employees.first_name', 'employees.last_name', 'employees.status', 'employees.branch_id', 'employees.department_id', 'employees.section_id', 'employees.manager_id']);

        return response()->json(['data' => $employees]);
    }

    public function index(Request $request, Company $company, ReportAccess $access)
    {
        $this->authorize('viewAny', CorrectionModel::class);

        $filters = $request->validate([
            'employee_id' => ['sometimes', 'integer', 'min:1'],
            'status' => ['sometimes', Rule::in([
                CorrectionModel::STATUS_SUBMITTED,
                CorrectionModel::STATUS_APPROVED,
                CorrectionModel::STATUS_REJECTED,
                CorrectionModel::STATUS_APPLIED,
                CorrectionModel::STATUS_CANCELLED,
            ])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $scope = $access->scopeForAnyGrantedPermissions($request->user(), (int) $company->id, [
            'attendance.view',
            'attendance.corrections.manage',
        ]);
        abort_unless($scope !== null, 403);

        $employeeIds = $scope->constrain(
            DB::table('employees')->where('employees.company_id', $company->id),
            'employees.',
        )->select('employees.id');
        $query = CorrectionModel::with([
            'employee:id,company_id,employee_number,first_name,last_name,branch_id',
            'targetMovement:id,occurred_at,movement_type,device_id',
            'targetMovement.device:id,name',
        ])
            ->where('company_id', $company->id)
            ->whereIn('employee_id', $employeeIds);

        if (isset($filters['employee_id'])) {
            $query->where('employee_id', $filters['employee_id']);
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return AttendanceCorrectionRequestResource::collection(
            $query->orderByDesc('created_at')->paginate($filters['per_page'] ?? 25)
        );
    }

    public function store(
        CorrectionFormRequest $request,
        Company $company,
        Employee $employee,
        RequestAttendanceCorrectionAction $action
    ) {
        if ($employee->company_id !== $company->id) {
            throw new NotFoundHttpException;
        }

        $this->authorize('createForEmployee', [CorrectionModel::class, $company, $employee]);

        $correction = $action->execute($employee, $request->validated(), $request->user()->id);

        return AttendanceCorrectionRequestResource::make($correction)->response()->setStatusCode(201);
    }

    public function approve(
        DecideAttendanceCorrectionRequest $request,
        Company $company,
        CorrectionModel $correctionRequest,
        DecideAttendanceCorrectionAction $action
    ) {
        $this->assertBelongsToCompany($company, $correctionRequest);
        $this->authorize('approve', $correctionRequest);

        $correction = $action->approve($correctionRequest, $request->user()->id, $request->input('reason'));

        return AttendanceCorrectionRequestResource::make($correction);
    }

    public function reject(
        DecideAttendanceCorrectionRequest $request,
        Company $company,
        CorrectionModel $correctionRequest,
        DecideAttendanceCorrectionAction $action
    ) {
        $this->assertBelongsToCompany($company, $correctionRequest);
        $this->authorize('reject', $correctionRequest);

        $correction = $action->reject($correctionRequest, $request->user()->id, $request->input('reason'));

        return AttendanceCorrectionRequestResource::make($correction);
    }

    /**
     * Execute != Approve (docs/CLAUDE.md §43) — a distinct step and
     * permission from approval, applying the correction's actual effect
     * (see ApplyAttendanceCorrectionAction).
     */
    public function apply(Request $request, Company $company, CorrectionModel $correctionRequest, ApplyAttendanceCorrectionAction $action)
    {
        $this->assertBelongsToCompany($company, $correctionRequest);
        $this->authorize('apply', $correctionRequest);

        $action->execute($correctionRequest, $request->user()->id);

        return AttendanceCorrectionRequestResource::make($correctionRequest->fresh());
    }

    private function assertBelongsToCompany(Company $company, CorrectionModel $correction): void
    {
        if ($correction->company_id !== $company->id) {
            throw new NotFoundHttpException;
        }
    }
}
