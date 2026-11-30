<?php

namespace App\Application\Actions\Attendance;

use App\Application\Services\Audit\AuditLogger;
use App\Domain\Attendance\Printing\Models\AttendancePrintJob;
use App\Jobs\PrintPunchReceiptJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Manual re-queue / cancel of a print job. A job that already printed can never be retried
 * (no duplicate receipts), and a job in `uncertain` needs explicit confirmation because the
 * original attempt may have produced paper.
 */
class RetryPrintJobAction
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function retry(AttendancePrintJob $job, int $userId, bool $confirmPossibleDuplicate = false): AttendancePrintJob
    {
        $job = DB::transaction(function () use ($job, $userId, $confirmPossibleDuplicate) {
            $locked = AttendancePrintJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, AttendancePrintJob::RETRYABLE_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'status' => "A print job in status [{$locked->status}] cannot be retried.".
                        ($locked->status === AttendancePrintJob::STATUS_PRINTED ? ' It has already been printed; a successful print is never repeated.' : ''),
                ]);
            }

            if ($locked->status === AttendancePrintJob::STATUS_UNCERTAIN && ! $confirmPossibleDuplicate) {
                throw ValidationException::withMessages([
                    'confirm_possible_duplicate' => 'The previous attempt may already have printed. Check the printer and resend with confirm_possible_duplicate=true to print anyway.',
                ]);
            }

            $old = ['status' => $locked->status, 'attempts' => $locked->attempts];

            $locked->forceFill([
                'status' => AttendancePrintJob::STATUS_PENDING,
                'attempts' => 0,
                'next_attempt_at' => null,
                'locked_at' => null,
                'manual_retries' => $locked->manual_retries + 1,
                'last_retried_by_user_id' => $userId,
            ])->save();

            $this->audit->record('attendance.print_job.retried', 'attendance_print_job', $locked->id, $locked->company_id, $old, ['status' => $locked->status]);

            return $locked;
        });

        PrintPunchReceiptJob::dispatch($job->id)->afterCommit();

        return $job->refresh();
    }

    public function cancel(AttendancePrintJob $job): AttendancePrintJob
    {
        return DB::transaction(function () use ($job) {
            $locked = AttendancePrintJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, [...AttendancePrintJob::RETRYABLE_STATUSES, AttendancePrintJob::STATUS_PENDING], true)) {
                throw ValidationException::withMessages([
                    'status' => "A print job in status [{$locked->status}] cannot be cancelled.",
                ]);
            }

            $old = ['status' => $locked->status];
            $locked->forceFill(['status' => AttendancePrintJob::STATUS_CANCELLED, 'next_attempt_at' => null, 'locked_at' => null])->save();
            $this->audit->record('attendance.print_job.cancelled', 'attendance_print_job', $locked->id, $locked->company_id, $old, ['status' => $locked->status]);

            return $locked;
        });
    }
}
