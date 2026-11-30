<?php

namespace App\Domain\Workflow\Exceptions;

use RuntimeException;

/** A request must go through the approval workflow but has no instance / no definition exists (fail closed). */
class WorkflowRequiredException extends RuntimeException {}
