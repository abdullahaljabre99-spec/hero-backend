<?php

namespace App\Listeners;

use App\Application\Actions\Attendance\CalculateDailyAttendanceAction;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Events\AttendanceRawMovementRecorded;

class RecalculateDailyAttendance
{
    public function __construct(private readonly CalculateDailyAttendanceAction $calculateDailyAttendance) {}

    public function handle(AttendanceRawMovementRecorded $event): void
    {
        $movement = AttendanceRawMovement::query()
            ->with('employee')
            ->find($event->rawMovementId);

        if ($movement === null || $movement->employee_id === null || $movement->employee === null) {
            return;
        }

        $date = $movement->occurred_at->toDateString();
        $this->calculateDailyAttendance->execute($movement->employee, $date);
    }
}
