<?php

namespace App\Domain\Workflow\Exceptions;

use RuntimeException;

/** The current step has no valid resolved approver, so nobody may act on it (fail closed). */
class ApproverNotResolvedException extends RuntimeException {}
