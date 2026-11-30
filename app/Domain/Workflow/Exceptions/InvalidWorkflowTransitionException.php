<?php

namespace App\Domain\Workflow\Exceptions;

use RuntimeException;

/** A definition (or the condition set picked from it) violates the structural rules; the engine refuses to run it. */
class InvalidWorkflowTransitionException extends RuntimeException {}
