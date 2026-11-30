<?php

use App\Http\Controllers\Api\AttendanceCorrectionRequestController;
use App\Http\Controllers\Api\AttendanceDailyResultController;
use App\Http\Controllers\Api\AttendanceDeviceController;
use App\Http\Controllers\Api\AttendanceExceptionController;
use App\Http\Controllers\Api\AttendanceRawMovementController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BulkEmployeeScheduleAssignmentController;
use App\Http\Controllers\Api\BranchController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\CompanySettingController;
use App\Http\Controllers\Api\CompanyUserController;
use App\Http\Controllers\Api\CompanyUserInvitationController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\EmployeeController;
use App\Http\Controllers\Api\EmployeeOrganizationHistoryController;
use App\Http\Controllers\Api\EmployeeScheduleAssignmentController;
use App\Http\Controllers\Api\ExchangeRateController;
use App\Http\Controllers\Api\FinancialRequestController;
use App\Http\Controllers\Api\FinancialRequestSettingController;
use App\Http\Controllers\Api\FinancialRequestTypeController;
use App\Http\Controllers\Api\HolidayController;
use App\Http\Controllers\Api\JobController;
use App\Http\Controllers\Api\LeaveBalanceAccountController;
use App\Http\Controllers\Api\LeaveConflictController;
use App\Http\Controllers\Api\LeaveRequestController;
use App\Http\Controllers\Api\LeaveTypeController;
use App\Http\Controllers\Api\LiabilityController;
use App\Http\Controllers\Api\OvertimeAssignmentController;
use App\Http\Controllers\Api\OvertimeResultController;
use App\Http\Controllers\Api\OvertimeRuleController;
use App\Http\Controllers\Api\TrainingProgramController;
use App\Http\Controllers\Api\PayrollComponentController;
use App\Http\Controllers\Api\PayrollEmployeeRecordController;
use App\Http\Controllers\Api\PayrollManualAdjustmentController;
use App\Http\Controllers\Api\PayrollPeriodController;
use App\Http\Controllers\Api\PayrollSettingController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\Platform\CompanyProvisioningController;
use App\Http\Controllers\Api\Platform\PlatformBillingController;
use App\Http\Controllers\Api\Platform\PlatformUserController;
use App\Http\Controllers\Api\RepaymentPlanController;
use App\Http\Controllers\Api\RequestAttachmentController;
use App\Http\Controllers\Api\RetroactiveAdjustmentController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SectionController;
use App\Http\Controllers\Api\ShiftController;
use App\Http\Controllers\Api\SpaAuthController;
use App\Http\Controllers\Api\UnitController;
use App\Http\Controllers\Api\UserRoleController;
use App\Http\Controllers\Api\WorkflowDefinitionController;
use App\Http\Controllers\Api\WorkflowInstanceController;
use App\Http\Controllers\Api\WorkScheduleController;
use App\Http\Middleware\ResolveCompanyContext;
use App\Http\Middleware\ResolveRequestContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('spa')->group(function () {
    Route::post('/login', [SpaAuthController::class, 'login'])->middleware('throttle:10,1');

    Route::middleware(['auth:identity', ResolveRequestContext::class])->group(function () {
        Route::get('/user', [SpaAuthController::class, 'user']);
        Route::post('/logout', [SpaAuthController::class, 'logout']);
        Route::put('/password', [SpaAuthController::class, 'changePassword']);
        Route::post('/avatar', [SpaAuthController::class, 'uploadAvatar']);
        Route::delete('/avatar', [SpaAuthController::class, 'deleteAvatar']);
    });
});

Route::post('user-invitations/accept', [CompanyUserInvitationController::class, 'accept'])
    ->middleware('throttle:10,1');

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1'); // Phase 16: brute-force protection

Route::middleware(['auth:sanctum', ResolveRequestContext::class])->get('/user', function (Request $request) {
    return $request->user();
});

Route::middleware(['auth:sanctum', ResolveRequestContext::class])->post('/logout', [AuthController::class, 'logout']);

Route::middleware(['auth:sanctum', ResolveRequestContext::class])->group(function () {
    Route::apiResource('companies', CompanyController::class);

    Route::middleware(ResolveCompanyContext::class)->group(function () {
        Route::get('companies/{company}/settings', [CompanySettingController::class, 'show']);
        Route::patch('companies/{company}/settings', [CompanySettingController::class, 'update']);

        Route::apiResource('companies.branches', BranchController::class)->scoped();
        Route::apiResource('companies.departments', DepartmentController::class)->scoped();
        Route::apiResource('companies.sections', SectionController::class)->scoped();
        Route::apiResource('companies.units', UnitController::class)->scoped();
        Route::apiResource('companies.jobs', JobController::class)->scoped();

        Route::apiResource('companies.workflow-definitions', WorkflowDefinitionController::class)
            ->scoped()
            ->parameters(['workflow-definitions' => 'workflowDefinition']);

        Route::apiResource('companies.workflow-instances', WorkflowInstanceController::class)
            ->scoped()
            ->only(['index', 'show'])
            ->parameters(['workflow-instances' => 'workflowInstance']);

        Route::post('companies/{company}/workflow-instances/{workflowInstance}/approve', [WorkflowInstanceController::class, 'approve'])->scopeBindings();
        Route::post('companies/{company}/workflow-instances/{workflowInstance}/reject', [WorkflowInstanceController::class, 'reject'])->scopeBindings();
        Route::post('companies/{company}/workflow-instances/{workflowInstance}/return', [WorkflowInstanceController::class, 'return'])->scopeBindings();
        Route::post('companies/{company}/workflow-instances/{workflowInstance}/resolve-approver', [WorkflowInstanceController::class, 'resolveApprover'])->scopeBindings();
        Route::post('companies/{company}/workflow-instances/{workflowInstance}/cancel', [WorkflowInstanceController::class, 'cancel'])->scopeBindings();

        Route::apiResource('companies.roles', RoleController::class)->scoped();
        Route::patch('companies/{company}/roles/{role}/permissions', [RoleController::class, 'syncPermissions']);

        Route::get('companies/{company}/users/{user}/roles', [UserRoleController::class, 'index']);
        Route::post('companies/{company}/users/{user}/roles', [UserRoleController::class, 'store']);
        Route::put('companies/{company}/users/{user}/direct-manager-assignment', [UserRoleController::class, 'assignDirectManager']);
        Route::delete('companies/{company}/users/{user}/roles/{role}', [UserRoleController::class, 'destroy']);
        Route::get('companies/{company}/manager-profiles', [CompanyUserController::class, 'managerProfiles']);
        Route::get('companies/{company}/users', [CompanyUserController::class, 'index']);
        Route::post('companies/{company}/users', [CompanyUserController::class, 'invite']);
        Route::post('companies/{company}/users/invitations', [CompanyUserController::class, 'invite']);
        Route::post('companies/{company}/users/{user}/invitation/resend', [CompanyUserController::class, 'resendInvitation']);
        Route::put('companies/{company}/users/{user}/manager-assignment', [CompanyUserController::class, 'assignManagerProfile']);
    });

    Route::apiResource('permissions', PermissionController::class);

    Route::post('platform/companies', [CompanyProvisioningController::class, 'store']);
    Route::get('platform/dashboard', [PlatformBillingController::class, 'dashboard']);
    Route::get('platform/plans', [PlatformBillingController::class, 'plans']);
    Route::post('platform/plans', [PlatformBillingController::class, 'storePlan']);
    Route::patch('platform/plans/{plan}', [PlatformBillingController::class, 'updatePlan']);
    Route::get('platform/subscriptions', [PlatformBillingController::class, 'subscriptions']);
    Route::get('platform/subscriptions/{subscription}', [PlatformBillingController::class, 'showSubscription']);
    Route::get('platform/invoices', [PlatformBillingController::class, 'invoices']);
    Route::apiResource('platform/users', PlatformUserController::class)->only(['index', 'store', 'show', 'update', 'destroy']);
    Route::post('platform/companies/{company}/subscriptions/trials', [PlatformBillingController::class, 'createTrial']);
    Route::post(
        'platform/companies/{company}/subscriptions/{subscription}/invoices',
        [PlatformBillingController::class, 'issueInvoice'],
    );
    Route::get('platform/companies/{company}/invoices', [PlatformBillingController::class, 'companyInvoices']);
    Route::get('platform/companies/{company}/invoices/{invoice}', [PlatformBillingController::class, 'showInvoice']);
    Route::post(
        'platform/companies/{company}/invoices/{invoice}/payments',
        [PlatformBillingController::class, 'recordPayment'],
    );
    Route::post(
        'platform/companies/{company}/subscriptions/{subscription}/plan-changes',
        [PlatformBillingController::class, 'schedulePlanChange'],
    );
    Route::post(
        'platform/companies/{company}/subscriptions/{subscription}/cancel-at-period-end',
        [PlatformBillingController::class, 'cancelAtPeriodEnd'],
    );
    Route::post(
        'platform/companies/{company}/subscriptions/{subscription}/cancel-immediately',
        [PlatformBillingController::class, 'cancelImmediately'],
    );
    Route::post(
        'platform/companies/{company}/subscriptions/{subscription}/resume-cancellation',
        [PlatformBillingController::class, 'resumeScheduledCancellation'],
    );
    Route::get('platform/roles', [RoleController::class, 'indexPlatform']);
    Route::post('platform/roles', [RoleController::class, 'storePlatform']);
    Route::get('platform/roles/{role}', [RoleController::class, 'showPlatform']);
    Route::patch('platform/roles/{role}', [RoleController::class, 'updatePlatform']);
    Route::patch('platform/roles/{role}/permissions', [RoleController::class, 'syncPlatformPermissions']);
    Route::delete('platform/roles/{role}', [RoleController::class, 'destroyPlatform']);
    Route::get('platform/users/{user}/roles', [UserRoleController::class, 'indexPlatform']);
    Route::post('platform/users/{user}/roles', [UserRoleController::class, 'storePlatform']);
    Route::delete('platform/users/{user}/roles/{role}', [UserRoleController::class, 'destroyPlatform']);
});
// Phase 16 hardening — the Phase 5-7 blocks below (employees, shifts, attendance, leave) used to sit
// outside any middleware group and relied on controller-level authorization only (guests got 403,
// unknown company ids 404). They now run under the same stack as every later phase: guests get 401
// and CompanyContext is bound for the company-scoped models.
Route::middleware(['auth:sanctum', ResolveRequestContext::class, ResolveCompanyContext::class])->group(function () {
    Route::get('companies/{company}/employees', [EmployeeController::class, 'index']);
    Route::post('companies/{company}/employees', [EmployeeController::class, 'store']);
    Route::post('companies/{company}/employees/import', [EmployeeController::class, 'import']);
    Route::get('companies/{company}/employees/{employee}', [EmployeeController::class, 'show']);
    Route::patch('companies/{company}/employees/{employee}', [EmployeeController::class, 'update']);
    Route::post('companies/{company}/employees/{employee}/transfer', [EmployeeController::class, 'transfer']);

    Route::get(
        'companies/{company}/employees/{employee}/organization-history',
        [EmployeeOrganizationHistoryController::class, 'index']

    );

    Route::get('companies/{company}/shifts', [ShiftController::class, 'index']);
    Route::post('companies/{company}/shifts', [ShiftController::class, 'store']);
    Route::get('companies/{company}/shifts/{shift}', [ShiftController::class, 'show']);
    Route::patch('companies/{company}/shifts/{shift}', [ShiftController::class, 'update']);
    Route::delete('companies/{company}/shifts/{shift}', [ShiftController::class, 'destroy']);

    Route::get('companies/{company}/work-schedules', [WorkScheduleController::class, 'index']);
    Route::post('companies/{company}/work-schedules', [WorkScheduleController::class, 'store']);
    Route::get('companies/{company}/work-schedules/{workSchedule}', [WorkScheduleController::class, 'show']);
    Route::patch('companies/{company}/work-schedules/{workSchedule}', [WorkScheduleController::class, 'update']);
    Route::delete('companies/{company}/work-schedules/{workSchedule}', [WorkScheduleController::class, 'destroy']);

    Route::get('companies/{company}/employees/{employee}/schedule-assignments', [EmployeeScheduleAssignmentController::class, 'index']);
    Route::post('companies/{company}/employees/{employee}/schedule-assignments', [EmployeeScheduleAssignmentController::class, 'store']);
    Route::post('companies/{company}/schedule-assignments/bulk', [BulkEmployeeScheduleAssignmentController::class, 'store']);

    Route::get('companies/{company}/attendance-devices', [AttendanceDeviceController::class, 'index']);
    Route::post('companies/{company}/attendance-devices', [AttendanceDeviceController::class, 'store']);
    Route::get('companies/{company}/attendance-devices/{device}', [AttendanceDeviceController::class, 'show']);
    Route::patch('companies/{company}/attendance-devices/{device}', [AttendanceDeviceController::class, 'update']);
    Route::delete('companies/{company}/attendance-devices/{device}', [AttendanceDeviceController::class, 'destroy']);
    Route::post('companies/{company}/attendance-devices/{device}/sync', [AttendanceDeviceController::class, 'sync']);

    Route::get('companies/{company}/attendance-raw-movements', [AttendanceRawMovementController::class, 'index']);
    Route::post('companies/{company}/attendance-raw-movements', [AttendanceRawMovementController::class, 'store']);
    Route::post('companies/{company}/attendance-raw-movements/import', [AttendanceRawMovementController::class, 'importFile']);

    Route::get('companies/{company}/attendance-daily-results', [AttendanceDailyResultController::class, 'index']);
    Route::post(
        'companies/{company}/employees/{employee}/attendance-daily-results/calculate',
        [AttendanceDailyResultController::class, 'calculate']
    );

    Route::get('companies/{company}/attendance-exceptions', [AttendanceExceptionController::class, 'index']);
    Route::post('companies/{company}/attendance-exceptions/{exception}/resolve', [AttendanceExceptionController::class, 'resolve']);

    Route::get('companies/{company}/attendance-corrections', [AttendanceCorrectionRequestController::class, 'index']);
    Route::get('companies/{company}/attendance-correction-employees', [AttendanceCorrectionRequestController::class, 'employees']);
    Route::post('companies/{company}/employees/{employee}/attendance-corrections', [AttendanceCorrectionRequestController::class, 'store']);
    Route::post('companies/{company}/attendance-corrections/{correctionRequest}/approve', [AttendanceCorrectionRequestController::class, 'approve']);
    Route::post('companies/{company}/attendance-corrections/{correctionRequest}/reject', [AttendanceCorrectionRequestController::class, 'reject']);
    Route::post('companies/{company}/attendance-corrections/{correctionRequest}/apply', [AttendanceCorrectionRequestController::class, 'apply']);

    Route::post('companies/{company}/attachments', [RequestAttachmentController::class, 'store']);
    Route::get('companies/{company}/attachments/{attachment}/download', [RequestAttachmentController::class, 'download']);
    Route::get('companies/{company}/holidays', [HolidayController::class, 'index']);
    Route::post('companies/{company}/holidays', [HolidayController::class, 'store']);
    Route::delete('companies/{company}/holidays/{holiday}', [HolidayController::class, 'destroy']);
    Route::prefix('companies/{company}')->group(function () {
        Route::apiResource('leave-types', LeaveTypeController::class)
            ->parameters(['leave-types' => 'leaveType']);

        Route::get('leave-balance-accounts', [LeaveBalanceAccountController::class, 'index']);
        Route::get('leave-balance-accounts/{account}', [LeaveBalanceAccountController::class, 'show']);
        Route::get('leave-balance-accounts/{account}/entries', [LeaveBalanceAccountController::class, 'entries']);
        Route::post('leave-balance-accounts/adjust', [LeaveBalanceAccountController::class, 'adjust']);

        Route::get('leave-requests', [LeaveRequestController::class, 'index']);
        Route::post('leave-requests', [LeaveRequestController::class, 'store']);
        Route::get('leave-requests/{leaveRequest}', [LeaveRequestController::class, 'show']);
        Route::post('leave-requests/{leaveRequest}/approve', [LeaveRequestController::class, 'approve']);
        Route::post('leave-requests/{leaveRequest}/reject', [LeaveRequestController::class, 'reject']);
        Route::post('leave-requests/{leaveRequest}/return', [LeaveRequestController::class, 'returnRequest']);
        Route::post('leave-requests/{leaveRequest}/resubmit', [LeaveRequestController::class, 'resubmit']);
        Route::post('leave-requests/{leaveRequest}/cancel', [LeaveRequestController::class, 'cancel']);

        Route::get('leave-conflicts', [LeaveConflictController::class, 'index']);
        Route::post('leave-conflicts/{conflict}/resolve', [LeaveConflictController::class, 'resolve']);
    });
});

// Phase 8 — Overtime. Deliberately wrapped in the full
// auth:sanctum + ResolveRequestContext + ResolveCompanyContext middleware
// stack (unlike the employees/shifts/attendance/leave route blocks above did before Phase 16,
// which — pre-existing to this phase — sit outside any middleware group;
// see PATCH_NOTES.txt / PHASE_8_IMPLEMENTATION_REPORT.md "Known
// limitation"). {company} here binds a real Company model so
// ResolveCompanyContext can populate CompanyContext for every Overtime
// controller in this group.
Route::middleware(['auth:sanctum', ResolveRequestContext::class, ResolveCompanyContext::class])
    ->prefix('companies/{company}')
    ->group(function () {
        Route::get('training-programs', [TrainingProgramController::class, 'index']);
        Route::post('training-programs', [TrainingProgramController::class, 'store']);
        Route::patch('training-programs/{trainingProgram}', [TrainingProgramController::class, 'update']);
        Route::delete('training-programs/{trainingProgram}', [TrainingProgramController::class, 'destroy']);
        Route::get('financial-request-settings', [FinancialRequestSettingController::class, 'show']);
        Route::put('financial-request-settings', [FinancialRequestSettingController::class, 'update']);

        Route::get('overtime-rule', [OvertimeRuleController::class, 'show']);
        Route::put('overtime-rule', [OvertimeRuleController::class, 'update']);

        Route::get('overtime-assignments', [OvertimeAssignmentController::class, 'index']);
        Route::post('overtime-assignments', [OvertimeAssignmentController::class, 'store']);
        Route::get('overtime-assignments/{overtimeAssignment}', [OvertimeAssignmentController::class, 'show']);
        Route::post('overtime-assignments/{overtimeAssignment}/submit', [OvertimeAssignmentController::class, 'submit']);
        Route::post('overtime-assignments/{overtimeAssignment}/approve', [OvertimeAssignmentController::class, 'approve']);
        Route::post('overtime-assignments/{overtimeAssignment}/reject', [OvertimeAssignmentController::class, 'reject']);
        Route::post('overtime-assignments/{overtimeAssignment}/return', [OvertimeAssignmentController::class, 'return']);
        Route::post('overtime-assignments/{overtimeAssignment}/cancel', [OvertimeAssignmentController::class, 'cancel']);
        Route::post('overtime-assignments/{overtimeAssignment}/calculate', [OvertimeResultController::class, 'calculate']);

        Route::get('overtime-results', [OvertimeResultController::class, 'index']);
        Route::get('overtime-results/{overtimeResult}', [OvertimeResultController::class, 'show']);
        Route::post('overtime-results/{overtimeResult}/approve-hours', [OvertimeResultController::class, 'approveHours']);
        Route::post('overtime-results/{overtimeResult}/reject-hours', [OvertimeResultController::class, 'rejectHours']);
    });

// Phase 9 — Payroll. Same fully-authenticated middleware stack as
// Phase 8's Overtime group above.
Route::middleware(['auth:sanctum', ResolveRequestContext::class, ResolveCompanyContext::class])
    ->prefix('companies/{company}')
    ->group(function () {
        Route::get('payroll-settings', [PayrollSettingController::class, 'show']);
        Route::put('payroll-settings', [PayrollSettingController::class, 'update']);

        Route::get('payroll-components', [PayrollComponentController::class, 'index']);
        Route::post('payroll-components', [PayrollComponentController::class, 'store']);
        Route::get('payroll-components/{payrollComponent}', [PayrollComponentController::class, 'show']);
        Route::put('payroll-components/{payrollComponent}', [PayrollComponentController::class, 'update']);
        Route::post('payroll-components/{payrollComponent}/deactivate', [PayrollComponentController::class, 'deactivate']);

        Route::get('payroll-periods', [PayrollPeriodController::class, 'index']);
        Route::post('payroll-periods', [PayrollPeriodController::class, 'store']);
        Route::get('payroll-periods/{payrollPeriod}', [PayrollPeriodController::class, 'show']);
        Route::delete('payroll-periods/{payrollPeriod}', [PayrollPeriodController::class, 'destroy']);
        Route::get('payroll-periods/{payrollPeriod}/records', [PayrollPeriodController::class, 'records']);
        Route::post('payroll-periods/{payrollPeriod}/calculate', [PayrollPeriodController::class, 'calculate']);
        Route::post('payroll-periods/{payrollPeriod}/submit', [PayrollPeriodController::class, 'submit']);
        Route::post('payroll-periods/{payrollPeriod}/approve', [PayrollPeriodController::class, 'approve']);
        Route::post('payroll-periods/{payrollPeriod}/close', [PayrollPeriodController::class, 'close']);
        Route::post('payroll-periods/{payrollPeriod}/reopen', [PayrollPeriodController::class, 'reopen']);

        Route::get('payroll-employee-records/{payrollEmployeeRecord}', [PayrollEmployeeRecordController::class, 'show']);
        Route::get('payroll-employee-records/{payrollEmployeeRecord}/payslip', [PayrollEmployeeRecordController::class, 'payslip']);
        Route::get('payroll-employee-records/{payrollEmployeeRecord}/manual-adjustments', [PayrollManualAdjustmentController::class, 'index']);
        Route::post('payroll-employee-records/{payrollEmployeeRecord}/manual-adjustments', [PayrollManualAdjustmentController::class, 'store']);

        Route::get('financial-request-types', [FinancialRequestTypeController::class, 'index']);
        Route::post('financial-request-types', [FinancialRequestTypeController::class, 'store']);
        Route::put('financial-request-types/{financialRequestType}', [FinancialRequestTypeController::class, 'update']);

        Route::get('financial-requests', [FinancialRequestController::class, 'index']);
        Route::get('financial-request-employees', [FinancialRequestController::class, 'employees']);
        Route::post('financial-requests', [FinancialRequestController::class, 'store']);
        Route::post('financial-requests/eligibility-preview', [FinancialRequestController::class, 'eligibilityPreview']);
        Route::get('financial-requests/{financialRequest}', [FinancialRequestController::class, 'show']);
        Route::post('financial-requests/{financialRequest}/submit', [FinancialRequestController::class, 'submit']);
        Route::post('financial-requests/{financialRequest}/review', [FinancialRequestController::class, 'review']);
        Route::post('financial-requests/{financialRequest}/forward-for-approval', [FinancialRequestController::class, 'forwardForApproval']);
        Route::post('financial-requests/{financialRequest}/approve', [FinancialRequestController::class, 'approve']);
        Route::post('financial-requests/{financialRequest}/reject', [FinancialRequestController::class, 'reject']);
        Route::post('financial-requests/{financialRequest}/cancel', [FinancialRequestController::class, 'cancel']);
        Route::post('financial-requests/{financialRequest}/mark-pending-disbursement', [FinancialRequestController::class, 'markPendingDisbursement']);
        Route::post('financial-requests/{financialRequest}/disburse', [FinancialRequestController::class, 'disburse']);
        Route::post('financial-requests/{financialRequest}/create-repayment-plan', [FinancialRequestController::class, 'createRepaymentPlan']);

        Route::get('liabilities', [LiabilityController::class, 'index']);
        Route::get('liabilities/{liability}', [LiabilityController::class, 'show']);

        Route::get('repayment-plans/{repaymentPlan}', [RepaymentPlanController::class, 'show']);
        Route::post('repayment-plans/{repaymentPlan}/adjust', [RepaymentPlanController::class, 'adjust']);

        Route::get('retroactive-adjustments', [RetroactiveAdjustmentController::class, 'index']);
        Route::post('retroactive-adjustments', [RetroactiveAdjustmentController::class, 'store']);
        Route::get('retroactive-adjustments/{retroactiveAdjustment}', [RetroactiveAdjustmentController::class, 'show']);
        Route::post('retroactive-adjustments/{retroactiveAdjustment}/assign', [RetroactiveAdjustmentController::class, 'assign']);
        Route::post('retroactive-adjustments/{retroactiveAdjustment}/apply', [RetroactiveAdjustmentController::class, 'apply']);

        Route::get('exchange-rates', [ExchangeRateController::class, 'index']);
        Route::post('exchange-rates', [ExchangeRateController::class, 'store']);
    });

require __DIR__.'/lifecycle.php';
require __DIR__.'/termination.php';
require __DIR__.'/self_service.php';
require __DIR__.'/reports.php';
require __DIR__.'/attendance_printing.php';
