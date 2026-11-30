<?php

namespace App\Console\Commands;

use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Attendance\Printing\Models\AttendancePrintJob;
use App\Domain\Company\Concerns\CompanyScope;
use App\Jobs\PrintPunchReceiptJob;
use App\Listeners\QueuePunchReceiptPrint;
use Illuminate\Console\Command;

/**
 * Self-healing sweep for the punch-receipt pipeline (scheduled every minute). Idempotent:
 *  1. back-fills a print job for any recent auto-print punch that has none (listener failed/lost);
 *  2. re-dispatches pending jobs and failed jobs whose back-off has elapsed;
 *  3. flags jobs stuck in "printing" as `uncertain` — they MAY have printed, so they are never
 *     auto-retried (a person decides via the retry endpoint, avoiding a duplicate paper receipt).
 */
class SweepAttendancePrintJobs extends Command
{
    protected $signature = 'attendance:print-sweep {--backfill-hours=24 : How far back to look for punches without a print job}';

    protected $description = 'Dispatch due punch-receipt print jobs, back-fill missing ones and flag stuck ones';

    public function handle(QueuePunchReceiptPrint $queuer): int
    {
        if (! config('attendance_printing.enabled')) {
            $this->info('Attendance printing is disabled.');

            return self::SUCCESS;
        }

        $backfilled = 0;
        $movements = AttendanceRawMovement::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->whereIn('source', (array) config('attendance_printing.auto_print_sources', []))
            ->where('imported_at', '>=', now()->subHours((int) $this->option('backfill-hours')))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('attendance_print_jobs')
                ->whereColumn('attendance_print_jobs.raw_movement_id', 'attendance_raw_movements.id')
                ->whereColumn('attendance_print_jobs.company_id', 'attendance_raw_movements.company_id'))
            ->orderBy('id')
            ->limit(500)
            ->get(['id', 'company_id', 'source']);

        foreach ($movements as $movement) {
            if ($queuer->queue($movement->company_id, $movement->id, $movement->source) !== null) {
                $backfilled++;
            }
        }

        $stuck = AttendancePrintJob::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('status', AttendancePrintJob::STATUS_PRINTING)
            ->where('locked_at', '<', now()->subSeconds((int) config('attendance_printing.lock_timeout_seconds', 300)))
            ->update([
                'status' => AttendancePrintJob::STATUS_UNCERTAIN,
                'locked_at' => null,
                'last_error_code' => 'worker_interrupted',
                'last_error' => 'The worker stopped while printing; the receipt may or may not have been printed. Check the printer, then retry only if it did not print.',
            ]);

        $dispatched = 0;
        AttendancePrintJob::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->whereIn('status', [AttendancePrintJob::STATUS_PENDING, AttendancePrintJob::STATUS_FAILED])
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')
            ->limit(500)
            ->pluck('id')
            ->each(function (int $id) use (&$dispatched) {
                PrintPunchReceiptJob::dispatch($id);
                $dispatched++;
            });

        $this->info("print-sweep: backfilled={$backfilled} dispatched={$dispatched} flagged_uncertain={$stuck}");

        return self::SUCCESS;
    }
}
