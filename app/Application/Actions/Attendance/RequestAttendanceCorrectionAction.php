<?php

namespace App\Application\Actions\Attendance;

use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Employee\Models\Employee;

class RequestAttendanceCorrectionAction
{
    public function execute(Employee $employee, array $data, ?int $requestedByUserId): AttendanceCorrectionRequest
    {
        return AttendanceCorrectionRequest::create(array_merge($data, [
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'status' => AttendanceCorrectionRequest::STATUS_SUBMITTED,
            'requested_by_user_id' => $requestedByUserId,
        ]));
    }
}
