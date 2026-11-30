<?php

namespace App\Jobs;

use App\Domain\Attendance\Printing\Services\PrintJobProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Thin queue wrapper. Retry/backoff is owned by the print-job row (attendance_print_jobs), not by
 * the queue driver, so a worker restart or a re-delivered message can never print twice: the
 * processor claims the row atomically and skips anything not claimable.
 */
class PrintPunchReceiptJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $printJobId) {}

    public function handle(PrintJobProcessor $processor): void
    {
        $processor->process($this->printJobId);
    }
}
