<?php

namespace App\Domain\Attendance\Printing\Contracts;

use App\Domain\Attendance\Printing\Exceptions\PrinterException;
use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Attendance\Printing\Support\PunchReceipt;

/**
 * Vendor/protocol boundary for printing (docs/CLAUDE.md §49: the domain must not depend on a
 * specific vendor). A driver MUST throw PrinterException on any failure and MUST return normally
 * only when the document was actually handed to the printer/spooler.
 */
interface PunchReceiptPrinterDriver
{
    /**
     * @param  array<string, mixed>  $connection
     * @return list<string> human-readable validation errors (empty when valid)
     */
    public function validateConnection(array $connection): array;

    /**
     * @throws PrinterException
     */
    public function print(AttendancePrinter $printer, PunchReceipt $receipt): void;
}
