<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Termination\CloseTerminationAction;
use App\Application\Actions\Termination\CompleteClearanceAction;
use App\Application\Actions\Termination\CreateTerminationCaseAction;
use App\Application\Actions\Termination\DetectOpenRequestConflictsAction;
use App\Application\Actions\Termination\ResolveOpenRequestConflictAction;
use App\Application\Actions\Termination\TransitionTerminationCaseAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\Permission;
use App\Domain\Termination\Enums\TerminationCaseStatus;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationOpenRequestConflict;
use App\Http\Controllers\Api\Concerns\RendersTerminationErrors;
use App\Http\Controllers\Controller;
use App\Http\Requests\Termination\OptionalReasonRequest;
use App\Http\Requests\Termination\ReasonedDecisionRequest;
use App\Http\Requests\Termination\ResolveOpenRequestConflictRequest;
use App\Http\Requests\Termination\StoreTerminationCaseRequest;
use App\Http\Resources\TerminationCaseEventResource;
use App\Http\Resources\TerminationCaseResource;
use App\Http\Resources\TerminationConflictResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Thin controller: authorize, delegate to an Action, render. No business logic here. */
class TerminationCaseController extends Controller
{
    use RendersTerminationErrors;

    public function index(Request $request, Company $company, ReportAccess $access): JsonResponse
    {
        $this->authorize('viewAny', [TerminationCase::class, $company]);

        $employeeScope = $access->scopeForAnyGrantedPermissions(
            $request->user(),
            $company->id,
            ['terminations.view', 'terminations.manage'],
        );
        if ($employeeScope === null) {
            abort(403);
        }

        $employees = DB::table('employees')->where('company_id', $company->id);
        $employeeScope->constrain($employees);

        if ($access->can($request->user(), $company->id, Permission::DIRECT_REPORTS_SCOPE)) {
            if (! $access->hasScope($request->user(), $company->id, Permission::DIRECT_REPORTS_SCOPE)) {
                abort(403);
            }

            $managerScope = $access->scopeFor($request->user(), $company->id, Permission::DIRECT_REPORTS_SCOPE);
            if ($managerScope->isEmpty()
                || $request->user()->employee_id === null
                || $managerScope->managerEmployeeId() !== (int) $request->user()->employee_id) {
                abort(403);
            }
            $managerScope->constrain($employees);
        }

        $query = TerminationCase::forCompany($company->id)
            ->with('employee:id,employee_number,first_name,last_name')
            ->whereIn('employee_id', $employees->select('id'));

        foreach (['status', 'employee_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->input($filter));
            }
        }

        return TerminationCaseResource::collection($query->orderByDesc('id')->paginate($request->integer('per_page', 25)))->response();
    }

    public function store(StoreTerminationCaseRequest $request, Company $company, CreateTerminationCaseAction $action): JsonResponse
    {
        $this->authorize('create', [TerminationCase::class, $company]);
        $this->authorize('createForEmployee', [
            TerminationCase::class,
            $company,
            (int) $request->validated('employee_id'),
        ]);

        try {
            $case = $action->execute($company->id, $request->validated(), $request->user()->id, $request->user()->employee_id);
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new TerminationCaseResource($case->load('reason')))->response()->setStatusCode(201);
    }

    public function show(Company $company, int $id): JsonResponse
    {
        $case = $this->find($company, $id);
        $this->authorize('view', $case);

        return (new TerminationCaseResource($case->load(['reason', 'clearanceItems', 'conflicts', 'settlement.currentLines'])))->response();
    }

    public function events(Company $company, int $id): JsonResponse
    {
        $case = $this->find($company, $id);
        $this->authorize('view', $case);

        return TerminationCaseEventResource::collection($case->events()->get())->response();
    }

    public function submit(Request $request, Company $company, int $id, TransitionTerminationCaseAction $action): JsonResponse
    {
        return $this->transition($request, $company, $id, $action, 'update', TerminationCaseStatus::Submitted);
    }

    public function startClearance(Request $request, Company $company, int $id, TransitionTerminationCaseAction $action): JsonResponse
    {
        return $this->transition($request, $company, $id, $action, 'clearance', TerminationCaseStatus::InClearance);
    }

    public function reject(ReasonedDecisionRequest $request, Company $company, int $id, TransitionTerminationCaseAction $action): JsonResponse
    {
        return $this->transition($request, $company, $id, $action, 'approve', TerminationCaseStatus::Rejected, $request->validated('reason'));
    }

    public function cancel(OptionalReasonRequest $request, Company $company, int $id, TransitionTerminationCaseAction $action): JsonResponse
    {
        return $this->transition($request, $company, $id, $action, 'update', TerminationCaseStatus::Cancelled, $request->validated('reason'));
    }

    public function completeClearance(Request $request, Company $company, int $id, CompleteClearanceAction $action): JsonResponse
    {
        $case = $this->find($company, $id);
        $this->authorize('clearance', $case);

        try {
            $case = $action->execute($case, $request->user()->id);
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new TerminationCaseResource($case))->response();
    }

    public function close(Request $request, Company $company, int $id, CloseTerminationAction $action): JsonResponse
    {
        $case = $this->find($company, $id);
        $this->authorize('close', $case);

        try {
            $case = $action->execute($case, $request->user()->id);
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new TerminationCaseResource($case->load(['reason', 'settlement'])))->response();
    }

    public function detectConflicts(Request $request, Company $company, int $id, DetectOpenRequestConflictsAction $action): JsonResponse
    {
        $case = $this->find($company, $id);
        $this->authorize('clearance', $case);

        if ($case->status->isTerminal()) {
            return $this->terminationError(TerminationException::caseClosed());
        }

        return TerminationConflictResource::collection($action->execute($case, $request->user()->id))->response();
    }

    public function resolveConflict(ResolveOpenRequestConflictRequest $request, Company $company, int $conflictId, ResolveOpenRequestConflictAction $action): JsonResponse
    {
        $conflict = TerminationOpenRequestConflict::forCompany($company->id)->findOrFail($conflictId);
        $case = $this->find($company, $conflict->termination_case_id);
        $this->authorize('clearance', $case);

        try {
            $conflict = $action->execute($conflict, $request->validated('resolution'), $request->validated('notes'), $request->user()->id);
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new TerminationConflictResource($conflict))->response();
    }

    private function transition(Request $request, Company $company, int $id, TransitionTerminationCaseAction $action, string $ability, TerminationCaseStatus $target, ?string $reason = null): JsonResponse
    {
        $case = $this->find($company, $id);
        $this->authorize($ability, $case);

        try {
            $case = $action->execute($case, $target, $request->user()->id, $reason);
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new TerminationCaseResource($case))->response();
    }

    private function find(Company $company, int $id): TerminationCase
    {
        return TerminationCase::forCompany($company->id)->findOrFail($id);
    }
}
