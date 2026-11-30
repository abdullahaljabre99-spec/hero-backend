<?php

namespace App\Domain\Workflow\Exceptions;

use RuntimeException;

/**
 * The workflow definition violates structural rules.
 */
class InvalidWorkflowDefinitionException extends RuntimeException {}
