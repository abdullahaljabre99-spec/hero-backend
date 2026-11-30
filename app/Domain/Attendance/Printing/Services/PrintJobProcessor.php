<?php

namespace App\Domain\Attendance\Printing\Services;

use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Attendance\Printing\Exceptions\PrinterException;
use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Attendance\Printing\Models\AttendancePrintJob;
use App\Domain\Attendance\Printing\Support\PunchReceipt;
use App\Domain\Company\Concerns\CompanyScope;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Executes one print job. Safe to call any number of times, concurrently, for the same job:
 * the pending/failed -> printing transition is a single atomic UPDATE, so exactly one caller wins
 * and everyone else gets "skipped". The raw movement is only ever read.
 */
class PrintJobProcessor
{
    public const SKIPPED = 'skipped';

    public function __construct(
        private readonly PrinterDriverRegistry $drivers,
        private readonly PrinterResolver $resolver,
    ) {}

    /** @return string the job's resulting status, or self::SKIPPED when it was not claimable */
    public function process(int $jobId): string
    {
        if (! $this->claim($jobId)) {
            return self::SKIPPED;
        }

        $job = $this->jobs()->findOrFail($jobId);

        $movement = AttendanceRawMovement::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $job->company_id)
            ->find($job->raw_movement_id);

        if ($movement === null) {
            return $this->fail($job, new PrinterException('movement_missing', 'The attendance movement for this job no longer exists.', retryable: false));
        }

        $printer = $this->printerFor($job, $movement);

        if ($printer === null) {
            // Nothing was attempted, so this does not consume an attempt.
            $job->forceFill([
                'status' => AttendancePrintJob::STATUS_UNROUTED,
                'printer_id' => null,
                'attempts' => max(0, $job->attempts - 1),
                'locked_at' => null,
                'next_attempt_at' => null,
                'last_error_code' => 'no_printer',
                'last_error' => 'No active printer is configured for this device, branch or company.',
            ])->save();

            return $job->status;
        }

        try {
            $driver = $this->drivers->for($printer->driver);
            $driver->print($printer, $this->buildReceipt($movement));
        } catch (PrinterException $e) {
            return $this->fail($job, $e, $printer);
        } catch (Throwable $e) {
            // Never persist the raw message of an unexpected error: it could contain anything.
            Log::warning('attendance.print.unexpected_failure', ['job_id' => $job->id, 'exception' => $e::class]);

            return $this->fail($job, new PrinterException('driver_error', 'The printer driver failed unexpectedly.'), $printer);
        }

        $job->forceFill([
            'status' => AttendancePrintJob::STATUS_PRINTED,
            'printer_id' => $printer->id,
            'printed_at' => now(),
            'locked_at' => null,
            'next_attempt_at' => null,
            'last_error_code' => null,
            'last_error' => null,
        ])->save();

        return $job->status;
    }

    private function claim(int $jobId): bool
    {
        $affected = DB::table('attendance_print_jobs')
            ->where('id', $jobId)
            ->whereIn('status', [AttendancePrintJob::STATUS_PENDING, AttendancePrintJob::STATUS_FAILED])
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->update([
                'status' => AttendancePrintJob::STATUS_PRINTING,
                'locked_at' => now(),
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]);

        return $affected === 1;
    }

    private function printerFor(AttendancePrintJob $job, AttendanceRawMovement $movement): ?AttendancePrinter
    {
        if ($job->printer_id !== null) {
            $assigned = AttendancePrinter::query()
                ->withoutGlobalScope(CompanyScope::class)
                ->where('company_id', $job->company_id)
                ->where('status', AttendancePrinter::STATUS_ACTIVE)
                ->find($job->printer_id);

            if ($assigned !== null) {
                return $assigned;
            }
        }

        return $this->resolver->resolve($movement);
    }

    private function fail(AttendancePrintJob $job, PrinterException $e, ?AttendancePrinter $printer = null): string
    {
        $exhausted = ! $e->retryable || $job->attempts >= $job->max_attempts;

        $job->forceFill([
            'status' => $exhausted ? AttendancePrintJob::STATUS_DEAD : AttendancePrintJob::STATUS_FAILED,
            'printer_id' => $printer?->id ?? $job->printer_id,
            'locked_at' => null,
            'next_attempt_at' => $exhausted ? null : now()->addSeconds($this->backoffSeconds($job->attempts)),
            'last_error_code' => mb_substr($e->reasonCode, 0, 50),
            'last_error' => mb_substr($e->getMessage(), 0, 300),
        ])->save();

        return $job->status;
    }

    private function backoffSeconds(int $attempt): int
    {
        $steps = array_values((array) config('attendance_printing.retry_backoff_seconds', [60]));

        return (int) ($steps[min(max($attempt, 1) - 1, count($steps) - 1)] ?? 60);
    }

    private function buildReceipt(AttendanceRawMovement $movement): PunchReceipt
    {
        $company = Company::query()->find($movement->company_id);

        $employee = $movement->employee_id === null ? null : Employee::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('company_id', $movement->company_id)
            ->find($movement->employee_id);

        $device = $movement->device_id === null ? null : AttendanceDevice::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->withTrashed()
            ->where('company_id', $movement->company_id)
            ->find($movement->device_id);

        $occurredAt = $movement->occurred_at->copy();
        if ($tz = config('attendance_printing.receipt.timezone')) {
            $occurredAt = $occurredAt->setTimezone($tz);
        }

        return new PunchReceipt(
            companyName: (string) ($company?->name ?? ''),
            employeeNumber: $employee?->employee_number ?? $movement->employee_number,
            employeeName: $employee === null ? null : trim($employee->first_name.' '.$employee->last_name),
            occurredAt: $occurredAt,
            movementType: $movement->movement_type,
            deviceName: $device?->name,
            referenceId: $movement->id,
        );
    }

    private function jobs()
    {
        return AttendancePrintJob::query()->withoutGlobalScope(CompanyScope::class);
    }
}
