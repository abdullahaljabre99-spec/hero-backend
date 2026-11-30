<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\FinancialRequest\CreateFinancialRequestAction;
use App\Application\Actions\FinancialRequest\CreateRepaymentPlanAction;
use App\Application\Actions\FinancialRequest\DisburseFinancialRequestAction;
use App\Application\Actions\FinancialRequest\FinancialRequestApprovalCoordinator;
use App\Application\Actions\FinancialRequest\TransitionFinancialRequestAction;
use App\Application\Services\Reporting\ReportAccess;
use App\Application\Services\Attachment\RequestAttachmentService;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\FinancialRequest\Exceptions\FinancialRequestException;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\FinancialRequest\Services\FinancialRequestEligibilityService;
use App\Domain\Workflow\Exceptions\ApproverNotResolvedException;
use App\Domain\Workflow\Exceptions\InvalidWorkflowDefinitionException;
use App\Domain\Workflow\Exceptions\InvalidWorkflowTransitionException;
use App\Domain\Workflow\Exceptions\NoMatchingConditionSetException;
use App\Domain\Workflow\Exceptions\UnauthorizedApproverException;
use App\Domain\Workflow\Exceptions\WorkflowRequiredException;
use App\Domain\Workflow\Exceptions\WorkflowStepMismatchException;
use App\Http\Controllers\Controller;
use App\Http\Requests\FinancialRequest\DecideFinancialRequestRequest;
use App\Http\Requests\FinancialRequest\StoreFinancialRequestRequest;
use App\Http\Resources\FinancialRequestResource;
use App\Http\Resources\RepaymentPlanResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinancialRequestController extends Controller
{
    public function employees(Request $request, Company $company, ReportAccess $access): JsonResponse
    {
        $scope = $access->scopeForAnyGrantedPermissions($request->user(), (int) $company->id, [
            'financial_requests.manage',
        ]);
        abort_unless($scope !== null, 403);

        $employees = $scope->constrain(
            \Illuminate\Support\Facades\DB::table('employees')->where('employees.company_id', $company->id),
            'employees.',
        )->where('employees.status', 'active')
            ->orderBy('employees.first_name')
            ->orderBy('employees.last_name')
            ->get(['employees.id', 'employees.company_id', 'employees.employee_number', 'employees.first_name', 'employees.last_name', 'employees.status', 'employees.branch_id', 'employees.department_id', 'employees.section_id', 'employees.manager_id']);

        return response()->json(['data' => $employees]);
    }

    public function index(Request $request, Company $company, ReportAccess $access): JsonResponse
    {
        $this->authorize('viewAny', FinancialRequest::class);

        $scope = $access->scopeForAnyGrantedPermissions($request->user(), (int) $company->id, [
            'financial_requests.view',
            'financial_requests.manage',
        ]);
        abort_unless($scope !== null, 403);
        $employeeIds = $scope->constrain(
            \Illuminate\Support\Facades\DB::table('employees')->where('employees.company_id', $company->id),
            'employees.',
        )->select('employees.id');
        $query = FinancialRequest::forCompany($company->id)->whereIn('employee_id', $employeeIds);
        if ($request->filled('employee_id')) {
            $query->where('employee_id', $request->integer('employee_id'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        return FinancialRequestResource::collection($query->orderByDesc('id')->paginate($request->integer('per_page', 25)))->response();
    }

    public function show(Company $company, int $financialRequest): JsonResponse
    {
        $model = FinancialRequest::forCompany($company->id)->findOrFail($financialRequest);
        $this->authorize('view', $model);

        return (new FinancialRequestResource($model))->response();
    }

    public function store(StoreFinancialRequestRequest $request, Company $company, CreateFinancialRequestAction $action, RequestAttachmentService $attachments): JsonResponse
    {
        $this->authorize('create', FinancialRequest::class);

        $data = $request->validated();
        $employee = Employee::where('company_id', $company->id)->findOrFail($data['employee_id']);
        $this->authorize('createForEmployee', [FinancialRequest::class, $company, $employee]);
        $type = FinancialRequestType::forCompany($company->id)->findOrFail($data['financial_request_type_id']);
        $attachment = $attachments->claimable(
            isset($data['attachment_id']) ? (int) $data['attachment_id'] : null,
            $request->user(),
            $company->id,
        );
        if (isset($data['attachment_id']) && $data['attachment_id'] !== null && $attachment === null) {
            return response()->json(['error' => 'invalid_attachment', 'message' => 'المرفق غير صالح أو غير مرفوع لحسابك.'], 422);
        }

        try {
            $model = $action->execute(
                $employee, $type, (string) $data['amount'], $data['currency'], $data['reason'], $data['request_date'],
                (int) $data['installments_count'], (string) $data['installment_amount'], $data['first_installment_date'],
                $data['attachment_path'] ?? null, $data['notes'] ?? null, $request->user()->id,
            );
        } catch (FinancialRequestException $e) {
            return $this->error($e);
        }

        if ($attachment !== null) {
            $attachments->claim($attachment, $model);
            $model->forceFill(['attachment_path' => $attachment->uuid])->save();
        }

        return (new FinancialRequestResource($model))->response()->setStatusCode(201);
    }

    public function eligibilityPreview(Request $request, Company $company, FinancialRequestEligibilityService $eligibility): JsonResponse
    {
        $this->authorize('viewAny', [FinancialRequest::class, $company]);
        $data = $request->validate([
            'employee_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
        ]);

        $employee = Employee::where('company_id', $company->id)->findOrFail($data['employee_id']);
        abort_unless(app(ReportAccess::class)->canSeeEmployeeWithinAnyGrantedPermission(
            $request->user(),
            (int) $company->id,
            ['financial_requests.manage'],
            (int) $employee->id,
        ), 403);
        $violations = $eligibility->check($employee, (string) $data['amount'], null, $data['currency']);

        return response()->json([
            'data' => [
                'eligible' => $violations === [],
                'violations' => $violations,
            ],
        ]);
    }

    public function submit(Company $company, int $financialRequest, FinancialRequestApprovalCoordinator $coordinator): JsonResponse
    {
        $model = FinancialRequest::forCompany($company->id)->findOrFail($financialRequest);
        $this->authorize('submit', $model);

        try {
            $model = $coordinator->submit($model, request()->user());
        } catch (FinancialRequestException $e) {
            return $this->error($e);
        } catch (UnauthorizedApproverException|ApproverNotResolvedException|WorkflowRequiredException|WorkflowStepMismatchException|InvalidWorkflowTransitionException|NoMatchingConditionSetException|InvalidWorkflowDefinitionException $e) {
            return $this->workflowError($e);
        }

        return (new FinancialRequestResource($model))->response();
    }

    public function review(Company $company, int $financialRequest, TransitionFinancialRequestAction $action, Request $request): JsonResponse
    {
        $model = FinancialRequest::forCompany($company->id)->findOrFail($financialRequest);
        $this->authorize('review', $model);

        try {
            $model = $action->review($model, $request->user()->id);
        } catch (FinancialRequestException $e) {
            return $this->error($e);
        }

        return (new FinancialRequestResource($model))->response();
    }

    public function forwardForApproval(Company $company, int $financialRequest, TransitionFinancialRequestAction $action): JsonResponse
    {
        $model = FinancialRequest::forCompany($company->id)->findOrFail($financialRequest);
        $this->authorize('review', $model);

        try {
            $model = $action->forwardForApproval($model);
        } catch (FinancialRequestException $e) {
            return $this->error($e);
        }

        return (new FinancialRequestResource($model))->response();
    }

    public function approve(DecideFinancialRequestRequest $request, Company $company, int $financialRequest, FinancialRequestApprovalCoordinator $coordinator): JsonResponse
    {
        $model = FinancialRequest::forCompany($company->id)->findOrFail($financialRequest);
        $this->authorize('decide', $model);

        try {
            $model = $coordinator->approve($model, $request->user(), $request->validated('reason'));
        } catch (FinancialRequestException $e) {
            return $this->error($e);
        } catch (UnauthorizedApproverException|ApproverNotResolvedException|WorkflowRequiredException|WorkflowStepMismatchException|InvalidWorkflowTransitionException|NoMatchingConditionSetException|InvalidWorkflowDefinitionException $e) {
            return $this->workflowError($e);
        }

        return (new FinancialRequestResource($model))->response();
    }

    public function reject(DecideFinancialRequestRequest $request, Company $company, int $financialRequest, FinancialRequestApprovalCoordinator $coordinator): JsonResponse
    {
        $model = FinancialRequest::forCompany($company->id)->findOrFail($financialRequest);
        $this->authorize('decide', $model);

        try {
            $model = $coordinator->reject($model, $request->user(), (string) $request->validated('reason'));
        } catch (FinancialRequestException $e) {
            return $this->error($e);
        } catch (UnauthorizedApproverException|ApproverNotResolvedException|WorkflowRequiredException|WorkflowStepMismatchException|InvalidWorkflowTransitionException|NoMatchingConditionSetException|InvalidWorkflowDefinitionException $e) {
            return $this->workflowError($e);
        }

        return (new FinancialRequestResource($model))->response();
    }

    public function cancel(Company $company, int $financialRequest, FinancialRequestApprovalCoordinator $coordinator): JsonResponse
    {
        $model = FinancialRequest::forCompany($company->id)->findOrFail($financialRequest);
        $this->authorize('cancel', $model);

        try {
            $model = $coordinator->cancel($model, request()->user());
        } catch (FinancialRequestException $e) {
            return $this->error($e);
        } catch (UnauthorizedApproverException|ApproverNotResolvedException|WorkflowRequiredException|WorkflowStepMismatchException|InvalidWorkflowTransitionException|NoMatchingConditionSetException|InvalidWorkflowDefinitionException $e) {
            return $this->workflowError($e);
        }

        return (new FinancialRequestResource($model))->response();
    }

    public function markPendingDisbursement(Company $company, int $financialRequest, TransitionFinancialRequestAction $action): JsonResponse
    {
        $model = FinancialRequest::forCompany($company->id)->findOrFail($financialRequest);
        $this->authorize('disburse', $model);

        try {
            $model = $action->markPendingDisbursement($model);
        } catch (FinancialRequestException $e) {
            return $this->error($e);
        }

        return (new FinancialRequestResource($model))->response();
    }

    public function disburse(Request $request, Company $company, int $financialRequest, DisburseFinancialRequestAction $action): JsonResponse
    {
        $model = FinancialRequest::forCompany($company->id)->findOrFail($financialRequest);
        $this->authorize('disburse', $model);

        try {
            $model = $action->execute($model, $request->user()->id);
        } catch (FinancialRequestException $e) {
            return $this->error($e);
        }

        return (new FinancialRequestResource($model))->response();
    }

    public function createRepaymentPlan(Company $company, int $financialRequest, CreateRepaymentPlanAction $action): JsonResponse
    {
        $model = FinancialRequest::forCompany($company->id)->findOrFail($financialRequest);
        $this->authorize('disburse', $model);

        try {
            $plan = $action->execute($model)->load('installments');
        } catch (FinancialRequestException $e) {
            return $this->error($e);
        }

        return (new RepaymentPlanResource($plan))->response()->setStatusCode(201);
    }

    private function error(FinancialRequestException $e): JsonResponse
    {
        $status = match ($e->code) {
            'financial_request_invalid_installment_plan', 'financial_request_ineligible' => 422,
            default => 409,
        };

        return response()->json(['error' => $e->code, 'message' => $e->getMessage()], $status);
    }

    private function workflowError(\Throwable $e): JsonResponse
    {
        return match (true) {
            $e instanceof UnauthorizedApproverException => response()->json(['error' => 'not_the_assigned_approver', 'message' => $e->getMessage()], 403),
            $e instanceof ApproverNotResolvedException,
            $e instanceof NoMatchingConditionSetException,
            $e instanceof InvalidWorkflowDefinitionException => response()->json(['error' => 'approver_not_resolved', 'message' => $e->getMessage()], 422),
            $e instanceof WorkflowRequiredException => response()->json(['error' => 'workflow_required', 'message' => $e->getMessage()], 409),
            default => response()->json(['error' => 'workflow_step_conflict', 'message' => $e->getMessage()], 409),
        };
    }
}
