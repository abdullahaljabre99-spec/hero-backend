<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Attendance\ImportRawMovementsFromFileAction;
use App\Application\Actions\Attendance\RecordRawMovementAction;
use App\Application\Services\Attendance\AttendanceBranchScopeResolver;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\StoreAttendanceRawMovementRequest;
use App\Http\Resources\AttendanceRawMovementResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * No update/destroy routes exist for this resource anywhere in
 * routes/api.php — see AttendanceRawMovement's own class doc for why
 * this is deliberate and structural, not an oversight.
 */
class AttendanceRawMovementController extends Controller
{
    public function index(Request $request, Company $company, AttendanceBranchScopeResolver $scopeResolver)
    {
        $this->authorize('viewAny', AttendanceRawMovement::class);

        $filters = $request->validate([
            'device_id' => ['sometimes', 'integer'],
            'employee_id' => ['sometimes', 'integer'],
            'date' => ['sometimes', 'date'],
            'search' => ['sometimes', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AttendanceRawMovement::query();
        $scope = $scopeResolver->resolve($request->user(), (int) $company->id, ['attendance.view']);
        abort_unless($scope !== null, 403);
        $scope->applyTo($query);

        if ($request->user()->hasPermission(Permission::DIRECT_REPORTS_SCOPE, (int) $company->id)) {
            $employeeScope = app(ReportAccess::class)->scopeFor(
                $request->user(),
                (int) $company->id,
                'attendance.view',
            );
            $employeeIds = $employeeScope->constrain(
                DB::table('employees')->where('employees.company_id', $company->id),
                'employees.',
            )->select('employees.id');
            $query->whereIn('employee_id', $employeeIds);
        }

        if (! $scope->isCompanyWide()) {
            $query->where(function ($query) use ($scope): void {
                $query->whereNull('device_id')
                    ->orWhereHas('device', fn ($deviceQuery) => $scope->applyTo(
                        $deviceQuery->withTrashed(),
                        'attendance_devices.branch_id',
                        'attendance_devices.company_id',
                    ));
            });
        }

        if (isset($filters['device_id'])) {
            $query->where('device_id', $filters['device_id']);
        }

        if (isset($filters['employee_id'])) {
            $query->where('employee_id', $filters['employee_id']);
        }

        if (isset($filters['date'])) {
            $query->whereDate('occurred_at', $filters['date']);
        }

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $nameParts = preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $query->where(function ($query) use ($search, $nameParts): void {
                $query->where('employee_number', 'like', "%{$search}%")
                    ->orWhereHas('employee', function ($employeeQuery) use ($search, $nameParts): void {
                        $employeeQuery->where(function ($nameQuery) use ($search, $nameParts): void {
                            $nameQuery->where('first_name', 'like', "%{$search}%")
                                ->orWhere('last_name', 'like', "%{$search}%");

                            if (count($nameParts) > 1) {
                                $nameQuery->orWhere(function ($fullNameQuery) use ($nameParts): void {
                                    $fullNameQuery->where('first_name', 'like', '%'.$nameParts[0].'%')
                                        ->where('last_name', 'like', '%'.implode(' ', array_slice($nameParts, 1)).'%');
                                });
                            }
                        });
                    })
                    ->orWhere('movement_type', 'like', "%{$search}%")
                    ->orWhere('source', 'like', "%{$search}%")
                    ->orWhere('status', 'like', "%{$search}%")
                    ->orWhere('external_event_id', 'like', "%{$search}%");
            });
        }

        return AttendanceRawMovementResource::collection(
            $query->with([
                'employee:id,company_id,employee_number,first_name,last_name',
                'device:id,name,code,branch_id',
                'branch:id,name',
            ])
                ->orderByDesc('occurred_at')->paginate($filters['per_page'] ?? 15)->withQueryString()
        );
    }

    public function store(
        StoreAttendanceRawMovementRequest $request,
        Company $company,
        RecordRawMovementAction $action,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $this->authorize('create', AttendanceRawMovement::class);

        $data = $request->validated();
        $scope = $scopeResolver->resolve($request->user(), (int) $company->id, ['attendance.movements.create']);
        abort_unless($scope !== null, 403);

        $device = isset($data['device_id'])
            ? AttendanceDevice::query()->where('company_id', $company->id)->findOrFail($data['device_id'])
            : null;
        $employee = Employee::query()->where('company_id', $company->id)->findOrFail($data['employee_id']);
        $deviceBranchId = $device?->branch_id !== null ? (int) $device->branch_id : null;
        $employeeBranchId = $employee->branch_id !== null ? (int) $employee->branch_id : null;
        $movementBranchId = $device === null ? $employeeBranchId : $deviceBranchId;
        abort_unless($scope->allowsBranch($movementBranchId) && $scope->allowsBranch($employeeBranchId), 403);
        if ($request->user()->hasPermission(Permission::DIRECT_REPORTS_SCOPE, (int) $company->id)) {
            abort_unless(app(ReportAccess::class)->canSeeEmployee(
                $request->user(),
                (int) $company->id,
                'attendance.movements.create',
                (int) $employee->id,
            ), 403);
        }

        $movement = $action->execute($company, array_merge($data, [
            'branch_id' => $movementBranchId,
            'source' => 'manual',
        ]));

        return AttendanceRawMovementResource::make($movement)->response()->setStatusCode(201);
    }

    public function importFile(
        Request $request,
        Company $company,
        ImportRawMovementsFromFileAction $action,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $this->authorize('create', AttendanceRawMovement::class);

        $data = $request->validate([
            'file' => ['required', 'file', 'extensions:csv,txt,json,dat', 'max:5120'],
            'device_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $scope = $scopeResolver->resolve($request->user(), (int) $company->id, ['attendance.movements.create']);
        abort_unless($scope !== null, 403);

        $device = null;
        if (! empty($data['device_id'])) {
            $device = $scope->applyTo(AttendanceDevice::query()->where('company_id', $company->id))
                ->whereKey($data['device_id'])
                ->firstOrFail();
        }

        $summary = $action->execute($company, $data['file'], $device);

        return response()->json(['data' => $summary]);
    }
}
