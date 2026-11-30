<?php

namespace App\Application\Actions\Performance;

use App\Application\Services\Workflow\RequestWorkflowGate;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Performance\Enums\PerformanceEvaluationStatus;
use App\Domain\Performance\Exceptions\PerformanceException;
use App\Domain\Performance\Models\PerformanceEvaluation;
use App\Domain\Performance\Models\PerformanceEvaluationEvent;
use App\Domain\Performance\Models\PerformanceTemplate;
use App\Domain\Workflow\Models\WorkflowDefinition;
use Illuminate\Support\Facades\DB;

/** Spec Article 59 workflow step 1: "open evaluation". */
class OpenPerformanceEvaluationAction
{
    public function __construct(private readonly RequestWorkflowGate $workflowGate) {}

    /** @throws PerformanceException */
    public function execute(int $companyId, int $templateId, int $employeeId, string $periodLabel, int $userId): PerformanceEvaluation
    {
        return DB::transaction(function () use ($companyId, $templateId, $employeeId, $periodLabel, $userId) {
            $definition = $this->workflowGate->assertCanSubmit($companyId, PerformanceWorkflowCoordinator::OPERATION);
            $template = PerformanceTemplate::forCompany($companyId)->findOrFail($templateId);
            $employee = Employee::withoutGlobalScopes()->where('company_id', $companyId)->lockForUpdate()->findOrFail($employeeId);

            if (! $template->is_active) {
                throw PerformanceException::templateInactive();
            }

            if ((string) $employee->status !== 'active') {
                throw PerformanceException::employeeNotActive();
            }

            $duplicate = PerformanceEvaluation::forCompany($companyId)
                ->where('template_id', $template->id)
                ->where('employee_id', $employee->id)
                ->where('period_label', $periodLabel)
                ->where('status', '!=', PerformanceEvaluationStatus::Closed->value)
                ->exists();

            if ($duplicate) {
                throw PerformanceException::duplicateOpenEvaluation();
            }

            $initial = $template->self_assessment_enabled
                ? PerformanceEvaluationStatus::AwaitingSelfAssessment
                : PerformanceEvaluationStatus::AwaitingWorkflow;

            $evaluation = PerformanceEvaluation::create([
                'company_id' => $companyId,
                'template_id' => $template->id,
                'workflow_definition_id' => $definition?->id,
                'employee_id' => $employee->id,
                'period_label' => $periodLabel,
                'status' => $initial,
                'self_assessment_enabled' => $template->self_assessment_enabled,
                'opened_by_user_id' => $userId,
            ]);

            PerformanceEvaluationEvent::create([
                'company_id' => $companyId,
                'evaluation_id' => $evaluation->id,
                'from_status' => null,
                'to_status' => $initial->value,
                'actor_user_id' => $userId,
                'created_at' => now(),
            ]);

            if ($initial === PerformanceEvaluationStatus::AwaitingWorkflow && $definition !== null) {
                $instance = $this->workflowGate->start(
                    $definition,
                    $evaluation,
                    User::query()->findOrFail($userId),
                );
                $evaluation->forceFill(['workflow_instance_id' => $instance->id])->save();
            }

            return $evaluation->fresh();
        });
    }
}
