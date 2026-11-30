<?php

use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/../Lifecycle/LifecycleTestHelpers.php';

if (! function_exists('ssPerms')) {
    function ssPerms(): array
    {
        return [
            'self_service.profile.view', 'self_service.attendance.view', 'self_service.attendance_corrections.manage',
            'self_service.leave.view', 'self_service.leave.request', 'self_service.overtime.view',
            'self_service.payslips.view', 'self_service.documents.view', 'self_service.financial_requests.view',
            'self_service.financial_requests.request', 'self_service.services.request', 'self_service.notifications.view',
        ];
    }

    /** A self-service user: a user linked to its own employee, authenticated, holding $permissions. */
    function ssActor(Company $company, ?array $permissions = null, ?Employee $employee = null): User
    {
        $employee ??= lcEmployee($company);

        return lcUser($company, $permissions ?? ssPerms(), $employee);
    }

    function ssUrl(string $path): string
    {
        return "/api/self-service/{$path}";
    }

    function ssAct(User $user): void
    {
        Sanctum::actingAs($user, ['*']);
    }
}
