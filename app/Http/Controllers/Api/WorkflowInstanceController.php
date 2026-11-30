<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\HrService\ServiceRequestWorkflowCoordinator;
use App\Application\Actions\Leave\LeaveApprovalCoordinator;
use App\Application\Actions\Performance\PerformanceWorkflowCoordinator;
use App\Domain\Company\Models\Company;
use App\Domain\HrService\Exceptions\HrServiceException;
use App\Domain\HrService\Models\ServiceRequest;
use App\Domain\Leave\Exceptions\LeaveTransitionException;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Performance\Exceptions\PerformanceException;
use App\Domain\Performance\Models\PerformanceEvaluation;
use App\Domain\Workflow\Exceptions\ApproverNotResolvedException;
use App\Domain\Workflow\Exceptions\InvalidWorkflowTransitionException;
use App\Domain\Workflow\Exceptions\UnauthorizedApproverException;
use App\Domain\Workflow\Exceptions\WorkflowStepMismatchException;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Domain\Workflow\Services\WorkflowTransitionService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workflow\ApproveWorkflowInstanceRequest;
use App\Http\Requests\Workflow\CancelWorkflowInstanceRequest;
use App\Http\Requests\Workflow\RejectWorkflowInstanceRequest;
use App\Http\Requests\Workflow\ReturnWorkflowInstanceRequest;
use App\Http\Resources\WorkflowInstanceResource;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class WorkflowInstanceController extends Controller
{
    public function __construct(private readonly WorkflowTransitionService $transitions) {}

    public function index(Company $company)
    {
        $this->authorize('viewAny', WorkflowInstance::class);

        return WorkflowInstanceResource::collection(
            $company->workflowInstances()->with(['steps', 'actions'])->paginate()
        );
    }

    public function show(Company $company, WorkflowInstance $workflowInstance)
    {
        $this->authorize('view', $workflowInstance);

        return WorkflowInstanceResource::make($workflowInstance->load(['steps', 'actions']));
    }

    public function approve(ApproveWorkflowInstanceRequest $request, Company $company, WorkflowInstance $workflowInstance)
    {
        if ($this->isHrServiceRequest($workflowInstance)) {
            $serviceRequest = $this->hrServiceRequest($workflowInstance);
            $this->authorize('decide', $serviceRequest);
            $instance = $this->handleStepMismatch(function () use ($serviceRequest, $request, $workflowInstance) {
                app(ServiceRequestWorkflowCoordinator::class)->approve(
                    $serviceRequest, $request->user(), null, $request->validated()['expected_step_order'],
                );

                return $workflowInstance->fresh(['steps', 'actions']);
            });

            return WorkflowInstanceResource::make($instance);
        }

        if ($this->isPerformanceEvaluation($workflowInstance)) {
            $this->authorize('act', $workflowInstance);
            $data = $request->validated();

            try {
                $instance = $this->handleStepMismatch(fn () => app(PerformanceWorkflowCoordinator::class)->approve(
                    $workflowInstance,
                    $request->user(),
                    $data['expected_step_order'],
                    $data['scores'] ?? [],
                ));
            } catch (PerformanceException $e) {
                return response()->json(['error' => $e->code, 'message' => $e->getMessage()], $e->status);
            }

            return WorkflowInstanceResource::make($instance);
        }

        if (
            $workflowInstance->operation_type === LeaveApprovalCoordinator::OPERATION
            && $workflowInstance->subject_type === (new LeaveRequest)->getMorphClass()
            && $workflowInstance->subject_id !== null
        ) {
            $this->authorize('act', $workflowInstance);
            $leave = LeaveRequest::forCompany((int) $workflowInstance->company_id)
                ->findOrFail((int) $workflowInstance->subject_id);
            $this->authorize('approve', $leave);

            $instance = $this->handleStepMismatch(function () use ($workflowInstance, $request) {
                app(LeaveApprovalCoordinator::class)->approve(
                    (int) $workflowInstance->company_id,
                    (int) $workflowInstance->subject_id,
                    $request->user(),
                    $request->validated()['expected_step_order'],
                );

                return $workflowInstance->fresh(['steps', 'actions']);
            });

            return WorkflowInstanceResource::make($instance);
        }

        $this->authorize('act', $workflowInstance);

        $instance = $this->handleStepMismatch(fn () => $this->transitions->approve(
            $workflowInstance, $request->user(), $request->validated()['expected_step_order'],
        ));

        return WorkflowInstanceResource::make($instance);
    }

    /** Re-attempt approver resolution for the current step after the organizational data was fixed. */
    public function resolveApprover(Company $company, WorkflowInstance $workflowInstance)
    {
        $this->authorize('act', $workflowInstance);

        $instance = $this->handleStepMismatch(fn () => $this->transitions->retryResolution($workflowInstance));

        return WorkflowInstanceResource::make($instance);
    }

    public function reject(RejectWorkflowInstanceRequest $request, Company $company, WorkflowInstance $workflowInstance)
    {
        $data = $request->validated();

        if ($this->isHrServiceRequest($workflowInstance)) {
            $serviceRequest = $this->hrServiceRequest($workflowInstance);
            $this->authorize('decide', $serviceRequest);
            $instance = $this->handleStepMismatch(function () use ($serviceRequest, $request, $data, $workflowInstance) {
                app(ServiceRequestWorkflowCoordinator::class)->reject(
                    $serviceRequest, $request->user(), $data['reason'], $data['expected_step_order'],
                );

                return $workflowInstance->fresh(['steps', 'actions']);
            });

            return WorkflowInstanceResource::make($instance);
        }

        if ($this->isPerformanceEvaluation($workflowInstance)) {
            $this->authorize('act', $workflowInstance);
            $instance = $this->handleStepMismatch(fn () => app(PerformanceWorkflowCoordinator::class)->reject(
                $workflowInstance, $request->user(), $data['expected_step_order'], $data['reason'],
            ));

            return WorkflowInstanceResource::make($instance);
        }

        if (
            $workflowInstance->operation_type === LeaveApprovalCoordinator::OPERATION
            && $workflowInstance->subject_type === (new LeaveRequest)->getMorphClass()
            && $workflowInstance->subject_id !== null
        ) {
            $this->authorize('act', $workflowInstance);
            $leave = LeaveRequest::forCompany((int) $workflowInstance->company_id)
                ->findOrFail((int) $workflowInstance->subject_id);
            $this->authorize('reject', $leave);

            $instance = $this->handleStepMismatch(function () use ($workflowInstance, $request, $data) {
                app(LeaveApprovalCoordinator::class)->reject(
                    (int) $workflowInstance->company_id,
                    (int) $workflowInstance->subject_id,
                    $request->user(),
                    $data['reason'],
                    $data['expected_step_order'],
                );

                return $workflowInstance->fresh(['steps', 'actions']);
            });

            return WorkflowInstanceResource::make($instance);
        }

        $this->authorize('act', $workflowInstance);

        $instance = $this->handleStepMismatch(fn () => $this->transitions->reject(
            $workflowInstance, $request->user(), $data['expected_step_order'], $data['reason'],
        ));

        return WorkflowInstanceResource::make($instance);
    }

    public function return(ReturnWorkflowInstanceRequest $request, Company $company, WorkflowInstance $workflowInstance)
    {
        $data = $request->validated();

        if ($this->isHrServiceRequest($workflowInstance)) {
            $serviceRequest = $this->hrServiceRequest($workflowInstance);
            $this->authorize('decide', $serviceRequest);
            $instance = $this->handleStepMismatch(function () use ($serviceRequest, $request, $data, $workflowInstance) {
                app(ServiceRequestWorkflowCoordinator::class)->returnForChanges(
                    $serviceRequest, $request->user(), $data['reason'], $data['expected_step_order'],
                );

                return $workflowInstance->fresh(['steps', 'actions']);
            });

            return WorkflowInstanceResource::make($instance);
        }

        if ($this->isPerformanceEvaluation($workflowInstance)) {
            $this->authorize('act', $workflowInstance);
            $instance = $this->handleStepMismatch(fn () => app(PerformanceWorkflowCoordinator::class)->returnForChanges(
                $workflowInstance, $request->user(), $data['expected_step_order'], $data['reason'],
            ));

            return WorkflowInstanceResource::make($instance);
        }

        $this->authorize('act', $workflowInstance);

        // Leave requests must change status together with their instance: route through the coordinator.
        if ($workflowInstance->operation_type === LeaveApprovalCoordinator::OPERATION && $workflowInstance->subject_id !== null) {
            $leave = LeaveRequest::forCompany((int) $workflowInstance->company_id)->findOrFail($workflowInstance->subject_id);
            $this->authorize('return', $leave);

            $instance = $this->handleStepMismatch(function () use ($workflowInstance, $request, $data) {
                app(LeaveApprovalCoordinator::class)->returnForEdit(
                    (int) $workflowInstance->company_id, (int) $workflowInstance->subject_id, $request->user(), $data['reason'], $data['expected_step_order'],
                );

                return $workflowInstance->fresh(['steps', 'actions']);
            });

            return WorkflowInstanceResource::make($instance);
        }

        $instance = $this->handleStepMismatch(fn () => $this->transitions->return(
            $workflowInstance, $request->user(), $data['expected_step_order'], $data['reason'],
        ));

        return WorkflowInstanceResource::make($instance);
    }

    public function cancel(CancelWorkflowInstanceRequest $request, Company $company, WorkflowInstance $workflowInstance)
    {
        $reason = $request->validated()['reason'];

        if ($this->isHrServiceRequest($workflowInstance)) {
            $serviceRequest = $this->hrServiceRequest($workflowInstance);
            $this->authorize('cancel', $serviceRequest);
            $instance = $this->handleStepMismatch(function () use ($serviceRequest, $request, $reason, $workflowInstance) {
                app(ServiceRequestWorkflowCoordinator::class)->cancel($serviceRequest, $request->user(), $reason);

                return $workflowInstance->fresh(['steps', 'actions']);
            });

            return WorkflowInstanceResource::make($instance);
        }

        if ($this->isPerformanceEvaluationForCancellation($workflowInstance)) {
            $instance = $this->handleStepMismatch(fn () => app(PerformanceWorkflowCoordinator::class)->cancel(
                $workflowInstance, $request->user(), $reason,
            ));

            return WorkflowInstanceResource::make($instance);
        }

        $this->authorize('cancel', $workflowInstance);

        // A leave request must be cancelled together with its instance (balance release, attendance
        // effect reversal): route through the domain coordinator so parent and workflow stay consistent.
        if ($workflowInstance->operation_type === LeaveApprovalCoordinator::OPERATION && $workflowInstance->subject_id !== null) {
            $instance = $this->handleStepMismatch(function () use ($workflowInstance, $request, $reason) {
                app(LeaveApprovalCoordinator::class)->cancel(
                    (int) $workflowInstance->company_id, (int) $workflowInstance->subject_id, $request->user(), $reason,
                );

                return $workflowInstance->fresh(['steps', 'actions']);
            });

            return WorkflowInstanceResource::make($instance);
        }

        $instance = $this->handleStepMismatch(fn () => $this->transitions->cancel(
            $workflowInstance, $request->user(), $reason,
        ));

        return WorkflowInstanceResource::make($instance);
    }

    /**
     * Translates domain-level step/state conflicts into the project's
     * standard 422 JSON validation-error envelope rather than letting a raw
     * domain exception surface (prompt §20: "do not expose raw ...
     * internal implementation errors").
     */
    private function handleStepMismatch(\Closure $callback): WorkflowInstance
    {
        try {
            return $callback();
        } catch (UnauthorizedApproverException $e) {
            abort(403, $e->getMessage());
        } catch (HrServiceException $e) {
            abort($e->httpStatus, $e->getMessage());
        } catch (ApproverNotResolvedException $e) {
            throw ValidationException::withMessages(['approver' => $e->getMessage()]);
        } catch (WorkflowStepMismatchException|InvalidWorkflowTransitionException|InvalidArgumentException|LeaveTransitionException $e) {
            throw ValidationException::withMessages(['workflow_instance' => $e->getMessage()]);
        }
    }

    private function isHrServiceRequest(WorkflowInstance $instance): bool
    {
        return $instance->operation_type === ServiceRequestWorkflowCoordinator::OPERATION
            && $instance->subject_type === (new ServiceRequest)->getMorphClass()
            && $instance->subject_id !== null;
    }

    private function isPerformanceEvaluation(WorkflowInstance $instance): bool
    {
        return $instance->operation_type === PerformanceWorkflowCoordinator::OPERATION
            && $instance->subject_type === (new PerformanceEvaluation)->getMorphClass()
            && $instance->subject_id !== null;
    }

    private function isPerformanceEvaluationForCancellation(WorkflowInstance $instance): bool
    {
        return $instance->operation_type === PerformanceWorkflowCoordinator::OPERATION
            || $instance->subject_type === (new PerformanceEvaluation)->getMorphClass()
            || PerformanceEvaluation::withoutGlobalScopes()
                ->where('company_id', $instance->company_id)
                ->where('workflow_instance_id', $instance->id)
                ->exists();
    }

    private function hrServiceRequest(WorkflowInstance $instance): ServiceRequest
    {
        return ServiceRequest::forCompany((int) $instance->company_id)
            ->findOrFail((int) $instance->subject_id);
    }
}
