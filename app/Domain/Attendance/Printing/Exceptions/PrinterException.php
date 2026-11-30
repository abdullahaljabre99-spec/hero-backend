<?php

namespace App\Domain\Attendance\Printing\Exceptions;

use RuntimeException;

/**
 * Raised by a printer driver. `reasonCode` is a short machine-readable reason stored on the job; the
 * message must be safe to persist (no payloads, no credentials, no personal data).
 */
class PrinterException extends RuntimeException
{
    public function __construct(
        public readonly string $reasonCode,
        string $message,
        public readonly bool $retryable = true,
    ) {
        parent::__construct($message);
    }
}
