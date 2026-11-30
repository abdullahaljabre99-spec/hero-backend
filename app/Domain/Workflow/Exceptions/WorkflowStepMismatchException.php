<?php

namespace App\Domain\Workflow\Exceptions;

use RuntimeException;

/**
 * Thrown when an action targets a step that is no longer the instance's
 * current step — e.g. a stale client request, or a concurrent action that
 * already advanced the instance. See docs/DECISIONS.md ADR-18 (concurrency).
 */
class WorkflowStepMismatchException extends RuntimeException {}
