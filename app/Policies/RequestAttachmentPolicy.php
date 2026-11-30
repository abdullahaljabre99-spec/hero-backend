<?php

namespace App\Policies;

use App\Domain\Attachment\Models\RequestAttachment;
use App\Domain\Identity\Models\User;
use App\Policies\Concerns\EnforcesOperationPermissions;

/**
 * Attachments inherit the sensitivity of the request they belong to (F-11):
 *  - upload: the user must be able to create at least one kind of request that takes documents;
 *  - download: same company (route AND record), and then either the uploader, the employee the
 *    document belongs to, or a holder of the VIEW permission of the request type it is attached to.
 *    An attachment that is not attached to anything yet is visible to its uploader only.
 */
class RequestAttachmentPolicy
{
    use EnforcesOperationPermissions;

    /** Request types that take documents => permission(s) that may read their attachments. */
    private const VIEW_PERMISSIONS = [
        'App\\Domain\\Leave\\Models\\LeaveRequest' => ['leave.requests.view'],
        'App\\Domain\\Overtime\\Models\\OvertimeAssignment' => ['overtime.assignments.view'],
        'App\\Domain\\FinancialRequest\\Models\\FinancialRequest' => ['financial_requests.view'],
        'App\\Domain\\Lifecycle\\Models\\SalaryChangeRequest' => ['salary_changes.view'],
        'App\\Domain\\HrService\\Models\\ServiceRequest' => ['hr_services.requests.view'],
        'App\\Domain\\Attendance\\Models\\AttendanceCorrectionRequest' => ['attendance.corrections.manage'],
    ];

    public function create(User $user): bool
    {
        return $this->canOperate($user, [
            'leave.requests.create', 'overtime.assignments.create', 'financial_requests.manage',
            'salary_changes.manage', 'attendance.corrections.manage', 'hr_services.requests.review',
        ]);
    }

    public function view(User $user, RequestAttachment $attachment): bool
    {
        $routeCompanyId = $this->routeCompanyId();
        if ($routeCompanyId !== null && $routeCompanyId !== (int) $attachment->company_id) {
            return false;
        }

        if ((int) $user->company_id !== (int) $attachment->company_id) {
            return false;
        }

        if ((int) $attachment->uploaded_by_user_id === (int) $user->id) {
            return true;
        }

        if (! $attachment->isAttached()) {
            return false;
        }

        if ($this->isOwnEmployeeRecord($user, $attachment->owner_employee_id)) {
            return true;
        }

        $permissions = self::VIEW_PERMISSIONS[$attachment->attachable_type] ?? [];

        return $permissions !== [] && $this->canOperate($user, $permissions, (int) $attachment->company_id);
    }
}
