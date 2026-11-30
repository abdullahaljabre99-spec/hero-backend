<?php

namespace App\Domain\Performance\Exceptions;

use Exception;

/** One named factory per enforced invariant. $status is the HTTP status the API layer should use. */
class PerformanceException extends Exception
{
    public $code;

    public function __construct(string $message, string $code, public readonly int $status = 409)
    {
        parent::__construct($message);
        $this->code = $code;
    }

    public static function wrongStage(string $current, string $attempted): self
    {
        return new self(sprintf('The evaluation is "%s"; the "%s" step cannot be performed now.', $current, $attempted), 'performance_wrong_stage');
    }

    public static function templateInactive(): self
    {
        return new self('This evaluation template is inactive.', 'performance_template_inactive');
    }

    public static function templateHasNoCriteria(): self
    {
        return new self('An evaluation template needs at least one criterion.', 'performance_template_no_criteria', 422);
    }

    public static function templateInUse(): self
    {
        return new self('This template already has evaluations, so its criteria can no longer be changed.', 'performance_template_in_use');
    }

    public static function employeeNotActive(): self
    {
        return new self('Evaluations can only be opened for active employees.', 'performance_employee_not_active');
    }

    public static function duplicateOpenEvaluation(): self
    {
        return new self('This employee already has an unfinished evaluation for the same template and period.', 'performance_duplicate_evaluation');
    }

    public static function unknownCriterion(): self
    {
        return new self('One or more scored criteria do not belong to this evaluation template.', 'performance_unknown_criterion', 422);
    }

    public static function duplicateCriterion(): self
    {
        return new self('A criterion can only be scored once per submission.', 'performance_duplicate_criterion', 422);
    }
}
