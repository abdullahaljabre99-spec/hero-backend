<?php

namespace App\Domain\Attendance\Printing\Services;

use App\Domain\Attendance\Printing\Contracts\PunchReceiptPrinterDriver;
use InvalidArgumentException;

class PrinterDriverRegistry
{
    /** @return list<string> */
    public function names(): array
    {
        return array_keys((array) config('attendance_printing.drivers', []));
    }

    public function has(string $name): bool
    {
        return isset(((array) config('attendance_printing.drivers', []))[$name]);
    }

    public function for(string $name): PunchReceiptPrinterDriver
    {
        $class = ((array) config('attendance_printing.drivers', []))[$name] ?? null;

        if ($class === null) {
            throw new InvalidArgumentException("Unknown printer driver [{$name}].");
        }

        $driver = app($class);

        if (! $driver instanceof PunchReceiptPrinterDriver) {
            throw new InvalidArgumentException("Printer driver [{$name}] must implement PunchReceiptPrinterDriver.");
        }

        return $driver;
    }
}
