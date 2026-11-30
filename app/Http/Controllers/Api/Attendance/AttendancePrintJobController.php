<?php

namespace App\Http\Controllers\Api\Attendance;

use App\Application\Actions\Attendance\RetryPrintJobAction;
use App\Application\Services\Attendance\AttendanceBranchScope;
use App\Application\Services\Attendance\AttendanceBranchScopeResolver;
use App\Domain\Attendance\Printing\Models\AttendancePrintJob;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Resources\AttendancePrintJobResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class AttendancePrintJobController extends Controller
{
    public function index(Request $request, Company $company, AttendanceBranchScopeResolver $scopeResolver)
    {
        $this->authorize('viewAny', [AttendancePrintJob::class, $company]);

        $scope = $scopeResolver->resolve($request->user(), (int) $company->id, ['attendance.print_jobs.view']);
        abort_unless($scope !== null, 403);
        $query = $this->jobsInScope($scope);

        if (is_string($status = $request->query('status'))) {
            $query->where('status', $status);
        }

        if ($movementId = $request->query('raw_movement_id')) {
            $query->where('raw_movement_id', (int) $movementId);
        }

        return AttendancePrintJobResource::collection($query->orderByDesc('id')->paginate());
    }

    public function show(
        Company $company,
        int $printJob,
        Request $request,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $printJob = $this->findJobInScope(
            $request->user(),
            $company,
            $printJob,
            ['attendance.print_jobs.view'],
            $scopeResolver,
        );
        $this->authorize('view', $printJob);

        return AttendancePrintJobResource::make($printJob);
    }

    public function retry(
        Request $request,
        Company $company,
        int $printJob,
        RetryPrintJobAction $action,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $printJob = $this->findJobInScope(
            $request->user(),
            $company,
            $printJob,
            ['attendance.print_jobs.retry'],
            $scopeResolver,
        );
        $this->authorize('retry', $printJob);

        $request->validate(['confirm_possible_duplicate' => ['sometimes', 'boolean']]);

        $job = $action->retry($printJob, $request->user()->id, $request->boolean('confirm_possible_duplicate'));

        return AttendancePrintJobResource::make($job);
    }

    public function cancel(
        Company $company,
        int $printJob,
        Request $request,
        RetryPrintJobAction $action,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $printJob = $this->findJobInScope(
            $request->user(),
            $company,
            $printJob,
            ['attendance.print_jobs.retry'],
            $scopeResolver,
        );
        $this->authorize('cancel', $printJob);

        return AttendancePrintJobResource::make($action->cancel($printJob));
    }

    private function findJobInScope(
        User $user,
        Company $company,
        int $jobId,
        array $permissions,
        AttendanceBranchScopeResolver $scopeResolver,
    ): AttendancePrintJob {
        $scope = $scopeResolver->resolve($user, (int) $company->id, $permissions);
        abort_unless($scope !== null, 403);

        return $this->jobsInScope($scope)->whereKey($jobId)->firstOrFail();
    }

    private function jobsInScope(AttendanceBranchScope $scope): Builder
    {
        $query = AttendancePrintJob::query()
            ->where('attendance_print_jobs.company_id', $scope->companyId())
            ->whereHas(
                'rawMovement',
                function (Builder $movementQuery) use ($scope): void {
                    $scope->applyTo(
                        $movementQuery,
                        'attendance_raw_movements.branch_id',
                        'attendance_raw_movements.company_id',
                    );
                    $this->constrainMovementDevice($movementQuery, $scope);
                },
            );

        if (! $scope->isCompanyWide()) {
            $query->where(function (Builder $query) use ($scope): void {
                $query->whereNull('printer_id')
                    ->orWhereHas('printer', function (Builder $printerQuery) use ($scope): void {
                        $scope->applyTo(
                            $printerQuery->withTrashed(),
                            'attendance_printers.branch_id',
                            'attendance_printers.company_id',
                        );
                        $printerQuery->where(function (Builder $deviceQuery) use ($scope): void {
                            $deviceQuery->whereNull('device_id')
                                ->orWhereHas('device', fn (Builder $device) => $scope->applyTo(
                                    $device->withTrashed(),
                                    'attendance_devices.branch_id',
                                    'attendance_devices.company_id',
                                ));
                        });
                    });
            });
        }

        return $query;
    }

    private function constrainMovementDevice(Builder $query, AttendanceBranchScope $scope): void
    {
        if ($scope->isCompanyWide()) {
            return;
        }

        $query->where(function (Builder $query) use ($scope): void {
            $query->whereNull('device_id')
                ->orWhereHas('device', fn (Builder $deviceQuery) => $scope->applyTo(
                    $deviceQuery->withTrashed(),
                    'attendance_devices.branch_id',
                    'attendance_devices.company_id',
                ));
        });
    }
}
