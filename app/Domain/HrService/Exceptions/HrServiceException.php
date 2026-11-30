<?php

namespace App\Domain\HrService\Exceptions;

use RuntimeException;

class HrServiceException extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode, public readonly int $httpStatus = 409)
    {
        parent::__construct($message);
    }

    public static function invalidTransition(string $from, string $to): self
    {
        return new self("A service request in status '{$from}' cannot move to '{$to}'.", 'service_request_invalid_transition');
    }

    public static function notEditable(string $status): self
    {
        return new self("A service request in status '{$status}' can no longer be edited; only draft or returned requests are editable.", 'service_request_not_editable');
    }

    public static function inactiveItem(): self
    {
        return new self('This service is not active and cannot be requested.', 'service_catalog_item_inactive', 422);
    }

    public static function attachmentRequired(): self
    {
        return new self('This service requires an attachment before it can be submitted.', 'service_request_attachment_required', 422);
    }

    public static function attachmentNotAllowed(): self
    {
        return new self('This service does not accept an attachment.', 'service_request_attachment_not_allowed', 422);
    }
}
