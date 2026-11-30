<?php

namespace App\Listeners;

use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Attendance\Printing\Models\AttendancePrintJob;
use App\Domain\Company\Concerns\CompanyScope;
use App\Events\AttendanceRawMovementRecorded;
use App\Jobs\PrintPunchReceiptJob;
use Illuminate\Database\UniqueConstraintViolationException;
use Throwable;

/**
 * Turns a newly recorded device punch into exactly one print job. It never throws: the raw
 * movement is already safely stored, and a missed job is picked up by `attendance:print-sweep`.
 */
class QueuePunchReceiptPrint
{
    public function handle(AttendanceRawMovementRecorded $event): void
    {
        try {
            $this->queue($event->companyId, $event->rawMovementId, $event->source);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function queue(int $companyId, int $rawMovementId, string $source): ?AttendancePrintJob
    {
        if (! config('attendance_printing.enabled')) {
            return null;
        }

        if (! in_array($source, (array) config('attendance_printing.auto_print_sources', []), true)) {
            return null;
        }

        $printingConfigured = AttendancePrinter::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $companyId)
            ->where('status', AttendancePrinter::STATUS_ACTIVE)
            ->exists();

        if (! $printingConfigured) {
            return null;
        }

        try {
            $job = AttendancePrintJob::query()->withoutGlobalScope(CompanyScope::class)->firstOrCreate(
                ['company_id' => $companyId, 'raw_movement_id' => $rawMovementId],
                ['status' => AttendancePrintJob::STATUS_PENDING, 'max_attempts' => (int) config('attendance_printing.max_attempts', 5)],
            );
        } catch (UniqueConstraintViolationException) {
            return null; // a concurrent delivery already created it
        }

        if ($job->wasRecentlyCreated) {
            PrintPunchReceiptJob::dispatch($job->id)->afterCommit();
        }

        return $job;
    }
}
