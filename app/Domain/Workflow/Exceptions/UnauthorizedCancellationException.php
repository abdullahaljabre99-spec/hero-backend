<?php

namespace App\Domain\Workflow\Exceptions;

/**
 * The actor may not cancel this workflow instance.
 */
class UnauthorizedCancellationException extends UnauthorizedApproverException {}
