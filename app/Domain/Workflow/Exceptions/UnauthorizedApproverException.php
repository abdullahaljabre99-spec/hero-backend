<?php

namespace App\Domain\Workflow\Exceptions;

use RuntimeException;

/**
 * The actor is not authorized to approve or act on a workflow step.
 */
class UnauthorizedApproverException extends RuntimeException {}
