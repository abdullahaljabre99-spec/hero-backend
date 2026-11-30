<?php

namespace App\Http\Controllers\Api;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Attendance\Models\AttendanceException;
use App\Domain\Company\Models\Company;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\ResolveAttendanceExceptionRequest;
use App\Http\Resources\AttendanceExceptionResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AttendanceExceptionController extends Controller
{
    public function index(Request $request, Company $company, ReportAccess $access)
    {
        $this->authorize('viewAny', AttendanceException::class);

        $filters = $request->validate([
            'status' => ['nullable', 'in:open,resolved'],
            'absence_only' => ['sometimes', 'boolean'],
            'employee' => ['nullable', 'string', 'max:100'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'branch' => ['nullable', 'string', 'max:100'],
        ]);

        $access->authorize($request->user(), (int) $company->id, 'attendance.view');
        $employees = $access->scopeFor($request->user(), (int) $company->id, 'attendance.view')
            ->constrain(
                DB::table('employees')->where('employees.company_id', $company->id),
                'employees.',
            )
            ->select('employees.id');

        $query = AttendanceException::query()
            ->where('company_id', $company->id)
            ->whereIn('employee_id', $employees)
            ->whereHas('employee', fn (Builder $employee) => $employee->where('company_id', $company->id))
            ->with([
                'employee:id,company_id,employee_number,first_name,last_name,branch_id',
                'employee.branch:id,name',
                'resolvedBy:id,name',
            ]);

        if (($filters['absence_only'] ?? false) === true || ($filters['absence_only'] ?? null) === '1') {
            $query->whereHas('dailyResult', fn (Builder $dailyResult) =>
                $dailyResult->where('day_status', 'potential_absence')
            );
        }

        if (isset($filters['date'])) {
            $query->whereDate('date', $filters['date']);
        }

        if (isset($filters['employee']) && trim($filters['employee']) !== '') {
            $search = trim($filters['employee']);
            $terms = preg_split('/\\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $query->whereHas('employee', function (Builder $employee) use ($search, $terms) {
                $employee->where('employee_number', 'like', '%'.$search.'%')
                    ->orWhere(function (Builder $name) use ($terms) {
                        foreach ($terms as $term) {
                            $term = '%'.$term.'%';
                            $name->where(fn (Builder $part) => $part
                                ->where('first_name', 'like', $term)
                                ->orWhere('last_name', 'like', $term));
                        }
                    });
            });
        }

        if (isset($filters['branch']) && trim($filters['branch']) !== '') {
            $branchSearch = trim($filters['branch']);
            $query->whereHas('employee', function (Builder $employee) use ($company, $branchSearch) {
                $employee->whereHas('branch', function (Builder $branch) use ($company, $branchSearch) {
                    $branch->where('company_id', $company->id)
                        ->where(function (Builder $match) use ($branchSearch) {
                            $match->where('name', 'like', '%'.$branchSearch.'%')
                                ->orWhere('code', 'like', '%'.$branchSearch.'%');
                            if (ctype_digit($branchSearch)) {
                                $match->orWhere('id', (int) $branchSearch);
                            }
                        });
                });
                if (ctype_digit($branchSearch)) {
                    $employee->orWhere('branch_id', (int) $branchSearch);
                }
            });
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return AttendanceExceptionResource::collection(
            $query->orderByDesc('created_at')->paginate()
        );
    }

    /**
     * The only mutation route for this resource — explicit resolution
     * only, never an automatic status flip (docs/WORKFLOWS.md §29).
     */
    public function resolve(
        ResolveAttendanceExceptionRequest $request,
        Company $company,
        AttendanceException $exception
    ) {
        if ($exception->company_id !== $company->id) {
            throw new NotFoundHttpException;
        }

        $this->authorize('update', $exception);

        DB::transaction(function () use ($exception, $request): void {
            $exception->update([
                'status' => AttendanceException::STATUS_RESOLVED,
                'resolved_by_user_id' => $request->user()->id,
                'resolved_at' => now(),
                'resolution_note' => $request->input('resolution_note'),
            ]);

            if ($exception->attendance_daily_result_id !== null) {
                $hasOpenExceptions = AttendanceException::query()
                    ->where('company_id', $exception->company_id)
                    ->where('attendance_daily_result_id', $exception->attendance_daily_result_id)
                    ->where('status', AttendanceException::STATUS_OPEN)
                    ->exists();

                if (! $hasOpenExceptions) {
                    $exception->dailyResult?->update(['conflict_status' => 'clean']);
                }
            }
        });

        return AttendanceExceptionResource::make($exception->fresh());
    }
}
