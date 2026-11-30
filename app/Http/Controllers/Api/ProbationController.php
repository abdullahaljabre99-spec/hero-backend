<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Lifecycle\ConfirmProbationAction;
use App\Application\Actions\Lifecycle\StartProbationAction;
use App\Application\Actions\Lifecycle\TerminateProbationAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Exceptions\LifecycleException;
use App\Domain\Lifecycle\Models\ProbationRecord;
use App\Domain\Lifecycle\Services\LifecycleSettingService;
use App\Http\Controllers\Api\Concerns\RendersLifecycleErrors;
use App\Http\Controllers\Controller;
use App\Http\Requests\Lifecycle\ConfirmProbationRequest;
use App\Http\Requests\Lifecycle\StartProbationRequest;
use App\Http\Requests\Lifecycle\TerminateProbationRequest;
use App\Http\Resources\ProbationRecordResource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProbationController extends Controller
{
    use RendersLifecycleErrors;

    public function index(Request $request, Company $company, LifecycleSettingService $settings, ReportAccess $access): JsonResponse
    {
        $this->authorize('viewAny', [ProbationRecord::class, $company]);

        $actor = $request->user();
        if (! $actor instanceof User) {
            throw new AuthorizationException('You do not have permission to perform this action.');
        }

        $query = ProbationRecord::forCompany($company->id);
        $query->with('employee:id,company_id,employee_number,first_name,last_name');
        $query->whereIn(
            'employee_id',
            $access->employeeIdsForAnyGrantedPermissions(
                $actor,
                $company->id,
                ['probation.view', 'probation.manage'],
            ),
        );

        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        // Reminder foundation: active probations ending within the window
        // (explicit, else the company-configured probation_warning_days).
        if ($request->boolean('ending_soon') || $request->filled('ending_within_days')) {
            $window = $settings->warningWindow($company->id, 'probation_warning_days', $request->filled('ending_within_days') ? $request->integer('ending_within_days') : null);

            if ($window === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('status', 'active')
                    ->whereDate('planned_end_date', '<=', now()->addDays($window)->toDateString());
            }
        }

        return ProbationRecordResource::collection($query->orderByDesc('id')->paginate($request->integer('per_page', 25)))->response();
    }

    public function show(Company $company, int $probation): JsonResponse
    {
        $record = ProbationRecord::forCompany($company->id)->findOrFail($probation);
        $this->authorize('view', $record);

        return (new ProbationRecordResource($record))->response();
    }

    public function start(StartProbationRequest $request, Company $company, int $employee, StartProbationAction $action): JsonResponse
    {
        $this->authorize('create', [ProbationRecord::class, $company]);

        $subject = Employee::withoutGlobalScopes()->where('company_id', $company->id)->findOrFail($employee);
        $this->authorize('start', [ProbationRecord::class, $company, $subject]);

        try {
            $record = $action->execute($subject, $request->validated('start_date'), $request->validated('planned_end_date'));
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new ProbationRecordResource($record))->response()->setStatusCode(201);
    }

    public function confirm(ConfirmProbationRequest $request, Company $company, int $probation, ConfirmProbationAction $action): JsonResponse
    {
        $record = ProbationRecord::forCompany($company->id)->findOrFail($probation);
        $this->authorize('decide', $record);

        try {
            $record = $action->execute($record, $request->validated('notes'));
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new ProbationRecordResource($record))->response();
    }

    public function terminate(TerminateProbationRequest $request, Company $company, int $probation, TerminateProbationAction $action): JsonResponse
    {
        $record = ProbationRecord::forCompany($company->id)->findOrFail($probation);
        $this->authorize('decide', $record);

        try {
            $record = $action->execute($record, $request->validated('effective_date'), $request->validated('notes'));
        } catch (LifecycleException $e) {
            return $this->lifecycleError($e);
        }

        return (new ProbationRecordResource($record))->response();
    }
}
