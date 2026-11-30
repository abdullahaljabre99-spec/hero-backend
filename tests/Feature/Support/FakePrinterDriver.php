<?php

namespace Tests\Feature\Support;

use App\Domain\Attendance\Printing\Contracts\PunchReceiptPrinterDriver;
use App\Domain\Attendance\Printing\Exceptions\PrinterException;
use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Attendance\Printing\Support\PunchReceipt;

/**
 * TEST DOUBLE ONLY. Simulates a printer so the pipeline can be verified without hardware.
 * A passing test that uses this proves the HERO side (events, jobs, retries, de-duplication),
 * NOT that any physical printer prints.
 */
class FakePrinterDriver implements PunchReceiptPrinterDriver
{
    /** @var list<array{printer_id: int, text: string}> */
    public static array $printed = [];

    public static int $failTimes = 0;

    public static bool $failPermanently = false;

    public static function reset(): void
    {
        self::$printed = [];
        self::$failTimes = 0;
        self::$failPermanently = false;
    }

    public function validateConnection(array $connection): array
    {
        return [];
    }

    public function print(AttendancePrinter $printer, PunchReceipt $receipt): void
    {
        if (self::$failPermanently) {
            throw new PrinterException('invalid_configuration', 'Simulated permanent printer failure.', retryable: false);
        }

        if (self::$failTimes > 0) {
            self::$failTimes--;
            throw new PrinterException('connection_failed', 'Simulated printer offline.');
        }

        self::$printed[] = ['printer_id' => $printer->id, 'text' => $receipt->render()];
    }
}
