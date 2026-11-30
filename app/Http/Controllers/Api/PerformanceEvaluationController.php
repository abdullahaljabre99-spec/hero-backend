<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Performance\AdvancePerformanceEvaluationAction;
use App\Application\Actions\Performance\OpenPerformanceEvaluationAction;
use App\Application\Actions\Performance\PerformanceWorkflowCoordinator;
use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Performance\Exceptions\PerformanceException;
use App\Domain\Performance\Models\PerformanceEvaluation;
use App\Domain\Workflow\Exceptions\WorkflowRequiredException;
use App\Domain\Workflow\Exceptions\InvalidWorkflowTransitionException;
use App\Domain\Workflow\Exceptions\WorkflowStepMismatchException;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PerformanceEvaluationController extends Controller
{
    public function __construct(private readonly ReportAccess $access) {}

    /** Step => policy ability. */
    private const ABILITIES = [
        'self' => 'selfAssess',
        'manager' => 'reviewAsManager',
        'hr' => 'reviewAsHr',
        'approve' => 'approve',
        'close' => 'close',
    ];

    public function index(Request $request, Company $company): JsonResponse
    {
        $query = PerformanceEvaluation::forCompany($company->id);

        if ($request->user()->can('viewAny', [PerformanceEvaluation::class, $company])) {
            $this->constrainViewScope($query, $request->user(), $company->id);

            foreach (['employee_id', 'template_id'] as $filter) {
                if ($request->filled($filter)) {
                    $query->where($filter, $request->integer($filter));
                }
            }
        } else {
            $this->authorize('viewOwn', [PerformanceEvaluation::class, $company]);
            $reviewable = $this->reviewableEvaluationIds($request->user(), $company->id);
            $query->where(function (Builder $evaluations) use ($reviewable, $request): void {
                if ($reviewable !== []) {
                    $evaluations->whereIn('performance_evaluations.id', $reviewable);
                }

                if ($request->user()->employee_id !== null) {
                    $evaluations->orWhere('performance_evaluations.employee_id', $request->user()->employee_id);
                }
            });

            if ($reviewable === [] && $request->user()->employee_id === null) {
                $query->whereRaw('1 = 0');
            }
        }

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        $page = $query->orderByDesc('id')->paginate($request->integer('per_page', 25));

        return response()->json([
            'data' => collect($page->items())->map(fn ($e) => $this->present($e))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function show(Request $request, Company $company, int $evaluation): JsonResponse
    {
        $query = PerformanceEvaluation::forCompany($company->id);

        if ($request->user()->can('viewAny', [PerformanceEvaluation::class, $company])) {
            $this->constrainViewScope($query, $request->user(), $company->id);
        }

        $record = $query->findOrFail($evaluation);
        $this->authorize('view', $record);

        return response()->json(['data' => $this->present($record, true)]);
    }

    public function store(Request $request, Company $company, OpenPerformanceEvaluationAction $action): JsonResponse
    {
        $data = $request->validate([
            'template_id' => ['required', 'integer'],
            'employee_id' => ['required', 'integer'],
            'period_label' => ['required', 'string', 'max:255'],
        ]);
        $employee = Employee::query()->where('company_id', $company->id)->findOrFail($data['employee_id']);
        $this->authorize('createForEmployee', [PerformanceEvaluation::class, $company, $employee]);

        try {
            $record = $action->execute($company->id, (int) $data['template_id'], (int) $data['employee_id'], $data['period_label'], $request->user()->id);
        } catch (PerformanceException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], $e->status);
        } catch (WorkflowRequiredException $e) {
            return response()->json(['error' => 'workflow_required', 'message' => $e->getMessage()], 409);
        }

        return response()->json(['data' => $this->present($record, true)], 201);
    }

    public function step(Request $request, Company $company, int $evaluation, string $step, AdvancePerformanceEvaluationAction $action): JsonResponse
    {
        abort_unless(isset(self::ABILITIES[$step]), 404);

        $record = PerformanceEvaluation::forCompany($company->id)->findOrFail($evaluation);
        $this->authorize(self::ABILITIES[$step], $record);

        $data = $request->validate([
            'scores' => ['sometimes', 'array'],
            'scores.*.criterion_id' => ['required', 'integer'],
            'scores.*.score' => ['nullable', 'numeric', 'min:0'],
            'scores.*.comments' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        try {
            $updated = $action->execute($company->id, $record->id, $step, $request->user()->id, $data['scores'] ?? [], $data['notes'] ?? null);
        } catch (PerformanceException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], $e->status);
        }

        return response()->json(['data' => $this->present($updated, true)]);
    }

    public function resubmit(Request $request, Company $company, int $evaluation, PerformanceWorkflowCoordinator $coordinator): JsonResponse
    {
        $record = PerformanceEvaluation::forCompany($company->id)->findOrFail($evaluation);
        $this->authorize('resubmit', $record);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:2000']]);

        try {
            $coordinator->resubmit($record->workflowInstance()->firstOrFail(), $request->user(), $data['note'] ?? null);
        } catch (InvalidWorkflowTransitionException|WorkflowStepMismatchException $e) {
            throw \Illuminate\Validation\ValidationException::withMessages(['workflow_instance' => $e->getMessage()]);
        }

        return response()->json(['data' => $this->present($record->fresh(), true)]);
    }

    /** @return array<string, mixed> */
    private function present(PerformanceEvaluation $evaluation, bool $detail = false): array
    {
        $base = [
            'id' => $evaluation->id,
            'template_id' => $evaluation->template_id,
            'workflow_instance_id' => $evaluation->workflow_instance_id,
            'employee_id' => $evaluation->employee_id,
            'employee_name' => $evaluation->employee ? trim($evaluation->employee->first_name.' '.$evaluation->employee->last_name) : null,
            'employee_number' => $evaluation->employee?->employee_number,
            'period_label' => $evaluation->period_label,
            'status' => $evaluation->status->value,
            'self_assessment_enabled' => $evaluation->self_assessment_enabled,
            'closed_at' => $evaluation->closed_at?->toIso8601String(),
        ];

        if (! $detail) {
            return $base;
        }

        return $base + [
            'scores' => $evaluation->scores()->get()->map(fn ($s) => [
                'criterion_id' => $s->criterion_id, 'stage' => $s->stage, 'score' => $s->score, 'comments' => $s->comments,
            ])->all(),
            'timeline' => $evaluation->events()->get()->map(fn ($e) => [
                'from' => $e->from_status, 'to' => $e->to_status, 'actor_user_id' => $e->actor_user_id,
                'notes' => $e->notes, 'at' => $e->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    private function constrainViewScope(Builder $query, User $user, int $companyId): void
    {
        $visibleEmployees = DB::table('employees')
            ->where('company_id', $companyId)
            ->select('id');
        $scope = $this->access->scopeForAvailablePermissions(
            $user,
            $companyId,
            ['performance.view', 'performance.manage'],
        );

        if ($scope === null) {
            $visibleEmployees->whereRaw('1 = 0');
        } else {
            $scope->constrain($visibleEmployees, 'employees.');
        }

        $query->where(function (Builder $evaluations) use ($visibleEmployees, $user): void {
            $evaluations->whereIn('performance_evaluations.employee_id', $visibleEmployees);

            if ($user->employee_id !== null) {
                $evaluations->orWhere('performance_evaluations.employee_id', $user->employee_id);
            }
        });
    }

    private function reviewableEvaluationIds(User $user, int $companyId): array
    {
        return PerformanceEvaluation::forCompany($companyId)
            ->with('workflowInstance.steps')
            ->get()
            ->filter(fn (PerformanceEvaluation $evaluation) => Gate::forUser($user)->allows('view', $evaluation))
            ->pluck('id')
            ->all();
    }
}
