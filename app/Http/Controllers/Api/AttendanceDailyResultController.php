<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Attendance\CalculateDailyAttendanceAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Http\Controllers\Controller;
use App\Http\Resources\AttendanceDailyResultResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AttendanceDailyResultController extends Controller
{
    public function index(Request $request, Company $company, ReportAccess $access)
    {
        $this->authorize('viewAny', AttendanceDailyResult::class);
        $access->authorize($request->user(), (int) $company->id, 'attendance.view');

        $filters = $request->validate([
            'employee' => ['nullable', 'string', 'max:100'],
            'employee_id' => ['nullable', 'integer', 'min:1'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'day_status' => ['nullable', 'in:present,absent,potential_absence,leave,holiday,weekly_holiday'],
            'branch' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $scope = $access->scopeFor($request->user(), (int) $company->id, 'attendance.view');
        $employees = DB::table('employees')
            ->where('employees.company_id', $company->id);
        $scope->constrain($employees, 'employees.');

        if (isset($filters['branch_id'])) {
            $employees->where('employees.branch_id', $filters['branch_id']);
        }

        if (isset($filters['branch']) && trim($filters['branch']) !== '') {
            $branchSearch = trim($filters['branch']);
            $branchIds = DB::table('branches')
                ->where('branches.company_id', $company->id)
                ->where(function (QueryBuilder $query) use ($branchSearch) {
                    $query->where('branches.name', 'like', '%'.$branchSearch.'%')
                        ->orWhere('branches.code', 'like', '%'.$branchSearch.'%');

                    if (ctype_digit($branchSearch)) {
                        $query->orWhere('branches.id', (int) $branchSearch);
                    }
                });
            $employees->whereIn('employees.branch_id', $branchIds->select('branches.id'));
        }

        if (isset($filters['employee_id'])) {
            $employees->where('employees.id', $filters['employee_id']);
        }

        if (isset($filters['employee']) && trim($filters['employee']) !== '') {
            $search = trim($filters['employee']);
            $terms = preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $employees->where(function (QueryBuilder $query) use ($search, $terms) {
                $query->where('employees.employee_number', 'like', '%'.$search.'%')
                    ->orWhere(function (QueryBuilder $nameQuery) use ($terms) {
                        foreach ($terms as $term) {
                            $term = '%'.$term.'%';
                            $nameQuery->where(fn (QueryBuilder $part) => $part
                                ->where('employees.first_name', 'like', $term)
                                ->orWhere('employees.last_name', 'like', $term));
                        }
                    });
            });
        }

        $query = AttendanceDailyResult::query()
            ->where('company_id', $company->id)
            ->whereIn('employee_id', $employees->select('employees.id'))
            ->with([
                'employee:id,company_id,employee_number,first_name,last_name,branch_id,department_id',
                'employee.branch:id,name',
                'employee.department:id,name',
                'shift:id,name',
            ])
            ->when(isset($filters['date']), fn (Builder $query) => $query->whereDate('date', $filters['date']))
            ->when(isset($filters['day_status']), fn (Builder $query) => $query->where('day_status', $filters['day_status']))
            ->orderByDesc('date')
            ->orderByDesc('id');

        return AttendanceDailyResultResource::collection(
            $query->paginate($filters['per_page'] ?? 15)
        );
    }

    /**
     * Triggers (synchronously, for this phase) a recalculation for one
     * employee/date via CalculateDailyAttendanceAction. A queued version
     * for bulk/period recalculation is a natural follow-up once real
     * usage volume is known; this phase provides the correct, working
     * synchronous path first rather than an unqueued "fake async" stub.
     */
    public function calculate(Request $request, Company $company, Employee $employee, CalculateDailyAttendanceAction $action)
    {
        if ($employee->company_id !== $company->id) {
            throw new NotFoundHttpException;
        }

        $this->authorize('create', AttendanceDailyResult::class);

        $request->validate(['date' => ['required', 'date']]);

        $result = $action->execute($employee, $request->input('date'), $request->user()->id);

        return AttendanceDailyResultResource::make($result);
    }
}
