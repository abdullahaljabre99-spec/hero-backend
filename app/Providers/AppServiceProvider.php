<?php

namespace App\Providers;

use App\Domain\Attachment\Models\RequestAttachment;
use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Models\AttendanceException;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Attendance\Models\Holiday;
use App\Domain\Company\Models\Company;
use App\Domain\Company\Models\CompanySetting;
use App\Domain\Employee\Models\Employee;
use App\Domain\Employee\Models\EmployeeOrganizationHistory;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\FinancialRequest\Models\Liability;
use App\Domain\FinancialRequest\Models\RepaymentPlan;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Leave\Models\LeaveBalanceAccount;
use App\Domain\Leave\Models\LeaveConflict;
use App\Domain\Leave\Models\LeaveRequest;
use App\Domain\Leave\Models\LeaveType;
use App\Domain\Leave\Services\DatabaseHolidayLookup;
use App\Domain\Leave\Services\HolidayLookup;
use App\Domain\Leave\Services\NullWeeklyRestDayPolicy;
use App\Domain\Leave\Services\WeeklyRestDayPolicy;
use App\Domain\Lifecycle\Models\Contract;
use App\Domain\Lifecycle\Models\DocumentType;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Domain\Lifecycle\Models\LifecycleSetting;
use App\Domain\Lifecycle\Models\ProbationRecord;
use App\Domain\Lifecycle\Models\Promotion;
use App\Domain\Lifecycle\Models\SalaryChangeRequest;
use App\Domain\Lifecycle\Models\TransferRequest;
use App\Domain\Organization\Models\Branch;
use App\Domain\Organization\Models\Department;
use App\Domain\Organization\Models\Job;
use App\Domain\Organization\Models\Section;
use App\Domain\Organization\Models\Unit;
use App\Domain\Overtime\Models\OvertimeAssignment;
use App\Domain\Overtime\Models\OvertimeResult;
use App\Domain\Overtime\Models\OvertimeRule;
use App\Domain\Payroll\Models\ExchangeRate;
use App\Domain\Payroll\Models\PayrollComponent;
use App\Domain\Payroll\Models\PayrollEmployeeRecord;
use App\Domain\Payroll\Models\PayrollManualAdjustment;
use App\Domain\Payroll\Models\PayrollPeriod;
use App\Domain\Payroll\Models\PayrollSetting;
use App\Domain\Payroll\Models\RetroactiveAdjustment;
use App\Domain\Performance\Models\PerformanceEvaluation;
use App\Domain\Performance\Models\PerformanceTemplate;
use App\Domain\Shift\Models\EmployeeScheduleAssignment;
use App\Domain\Shift\Models\Shift;
use App\Domain\Shift\Models\WorkSchedule;
use App\Domain\Termination\Models\ClearanceItem;
use App\Domain\Termination\Models\ClearanceItemDefinition;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationLeaveRule;
use App\Domain\Termination\Models\TerminationLiabilityCategory;
use App\Domain\Termination\Models\TerminationReason;
use App\Domain\Termination\Models\TerminationSetting;
use App\Domain\Workflow\Approval\ApproverResolver;
use App\Domain\Workflow\Approval\HierarchyApproverResolver;
use App\Domain\Workflow\Models\WorkflowDefinition;
use App\Domain\Workflow\Models\WorkflowInstance;
use App\Events\WorkflowStepAssigned;
use App\Listeners\NotifyAssignedWorkflowApprover;
use App\Policies\AttendanceCorrectionRequestPolicy;
use App\Policies\AttendanceDailyResultPolicy;
use App\Policies\AttendanceDevicePolicy;
use App\Policies\AttendanceExceptionPolicy;
use App\Policies\AttendanceRawMovementPolicy;
use App\Policies\BranchPolicy;
use App\Policies\CompanyPolicy;
use App\Policies\CompanySettingPolicy;
use App\Policies\ContractPolicy;
use App\Policies\DepartmentPolicy;
use App\Policies\DocumentTypePolicy;
use App\Policies\EmployeeDocumentPolicy;
use App\Policies\EmployeeOrganizationHistoryPolicy;
use App\Policies\EmployeePolicy;
use App\Policies\EmployeeScheduleAssignmentPolicy;
use App\Policies\ExchangeRatePolicy;
use App\Policies\FinancialRequestPolicy;
use App\Policies\FinancialRequestTypePolicy;
use App\Policies\HolidayPolicy;
use App\Policies\JobPolicy;
use App\Policies\LeaveBalanceAccountPolicy;
use App\Policies\LeaveConflictPolicy;
use App\Policies\LeaveRequestPolicy;
use App\Policies\LeaveTypePolicy;
use App\Policies\LiabilityPolicy;
use App\Policies\LifecycleSettingPolicy;
use App\Policies\OvertimeAssignmentPolicy;
use App\Policies\OvertimeResultPolicy;
use App\Policies\OvertimeRulePolicy;
use App\Policies\PayrollComponentPolicy;
use App\Policies\PayrollEmployeeRecordPolicy;
use App\Policies\PayrollManualAdjustmentPolicy;
use App\Policies\PayrollPeriodPolicy;
use App\Policies\PayrollSettingPolicy;
use App\Policies\PerformanceEvaluationPolicy;
use App\Policies\PerformanceTemplatePolicy;
use App\Policies\PermissionPolicy;
use App\Policies\ProbationRecordPolicy;
use App\Policies\PromotionPolicy;
use App\Policies\RepaymentPlanPolicy;
use App\Policies\RequestAttachmentPolicy;
use App\Policies\RetroactiveAdjustmentPolicy;
use App\Policies\RolePolicy;
use App\Policies\SalaryChangeRequestPolicy;
use App\Policies\SectionPolicy;
use App\Policies\ShiftPolicy;
use App\Policies\TerminationCasePolicy;
use App\Policies\TerminationConfigPolicy;
use App\Policies\TransferRequestPolicy;
use App\Policies\UnitPolicy;
use App\Policies\UserRolePolicy;
use App\Policies\WorkflowDefinitionPolicy;
use App\Policies\WorkflowInstancePolicy;
use App\Policies\WorkSchedulePolicy;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(HolidayLookup::class, DatabaseHolidayLookup::class);
        $this->app->bind(WeeklyRestDayPolicy::class, NullWeeklyRestDayPolicy::class);
        $this->app->bind(ApproverResolver::class, HierarchyApproverResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(WorkflowStepAssigned::class, NotifyAssignedWorkflowApprover::class);

        // Explicit policy registration: our models live under
        // App\Domain\{Module}\Models\..., not the conventional App\Models
        // namespace, so Laravel's default policy auto-discovery guessing
        // cannot be relied upon. Registering explicitly here guarantees
        // correct resolution regardless of framework guessing conventions.
        Gate::policy(Company::class, CompanyPolicy::class);
        Gate::policy(RequestAttachment::class, RequestAttachmentPolicy::class);
        Gate::policy(Contract::class, ContractPolicy::class);
        Gate::policy(DocumentType::class, DocumentTypePolicy::class);
        Gate::policy(EmployeeDocument::class, EmployeeDocumentPolicy::class);
        Gate::policy(LifecycleSetting::class, LifecycleSettingPolicy::class);
        Gate::policy(PerformanceTemplate::class, PerformanceTemplatePolicy::class);
        Gate::policy(PerformanceEvaluation::class, PerformanceEvaluationPolicy::class);
        Gate::policy(ProbationRecord::class, ProbationRecordPolicy::class);
        Gate::policy(Promotion::class, PromotionPolicy::class);
        Gate::policy(SalaryChangeRequest::class, SalaryChangeRequestPolicy::class);
        Gate::policy(TransferRequest::class, TransferRequestPolicy::class);
        Gate::policy(TerminationCase::class, TerminationCasePolicy::class);
        Gate::policy(FinalSettlement::class, TerminationCasePolicy::class);
        Gate::policy(ClearanceItem::class, TerminationCasePolicy::class);
        Gate::policy(TerminationReason::class, TerminationConfigPolicy::class);
        Gate::policy(ClearanceItemDefinition::class, TerminationConfigPolicy::class);
        Gate::policy(TerminationSetting::class, TerminationConfigPolicy::class);
        Gate::policy(TerminationLeaveRule::class, TerminationConfigPolicy::class);
        Gate::policy(TerminationLiabilityCategory::class, TerminationConfigPolicy::class);
        Gate::policy(CompanySetting::class, CompanySettingPolicy::class);
        Gate::policy(Branch::class, BranchPolicy::class);
        Gate::policy(Department::class, DepartmentPolicy::class);
        Gate::policy(Section::class, SectionPolicy::class);
        Gate::policy(Unit::class, UnitPolicy::class);
        Gate::policy(Job::class, JobPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);
        Gate::define('assign-user-role', [UserRolePolicy::class, 'assign']);
        Gate::define('view-platform-user-roles', [UserRolePolicy::class, 'viewPlatformRoles']);
        Gate::policy(Permission::class, PermissionPolicy::class);
        Gate::policy(WorkflowDefinition::class, WorkflowDefinitionPolicy::class);
        Gate::policy(WorkflowInstance::class, WorkflowInstancePolicy::class);
        Gate::policy(Employee::class, EmployeePolicy::class);
        Gate::policy(EmployeeOrganizationHistory::class, EmployeeOrganizationHistoryPolicy::class);

        // Phase 6 — Attendance / Shift & Scheduling
        Gate::policy(Shift::class, ShiftPolicy::class);
        Gate::policy(WorkSchedule::class, WorkSchedulePolicy::class);
        Gate::policy(EmployeeScheduleAssignment::class, EmployeeScheduleAssignmentPolicy::class);
        Gate::policy(AttendanceDevice::class, AttendanceDevicePolicy::class);
        Gate::policy(AttendanceRawMovement::class, AttendanceRawMovementPolicy::class);
        Gate::policy(AttendanceDailyResult::class, AttendanceDailyResultPolicy::class);
        Gate::policy(AttendanceException::class, AttendanceExceptionPolicy::class);
        Gate::policy(AttendanceCorrectionRequest::class, AttendanceCorrectionRequestPolicy::class);
        Gate::policy(Holiday::class, HolidayPolicy::class);
        Gate::policy(LeaveType::class, LeaveTypePolicy::class);
        Gate::policy(LeaveRequest::class, LeaveRequestPolicy::class);
        Gate::policy(LeaveBalanceAccount::class, LeaveBalanceAccountPolicy::class);
        Gate::policy(LeaveConflict::class, LeaveConflictPolicy::class);
        Gate::policy(OvertimeRule::class, OvertimeRulePolicy::class);
        Gate::policy(OvertimeAssignment::class, OvertimeAssignmentPolicy::class);
        Gate::policy(OvertimeResult::class, OvertimeResultPolicy::class);
        Gate::policy(PayrollComponent::class, PayrollComponentPolicy::class);
        Gate::policy(PayrollPeriod::class, PayrollPeriodPolicy::class);
        Gate::policy(PayrollEmployeeRecord::class, PayrollEmployeeRecordPolicy::class);
        Gate::policy(PayrollManualAdjustment::class, PayrollManualAdjustmentPolicy::class);
        Gate::policy(ExchangeRate::class, ExchangeRatePolicy::class);
        Gate::policy(PayrollSetting::class, PayrollSettingPolicy::class);
        Gate::policy(RetroactiveAdjustment::class, RetroactiveAdjustmentPolicy::class);
        Gate::policy(FinancialRequestType::class, FinancialRequestTypePolicy::class);
        Gate::policy(FinancialRequest::class, FinancialRequestPolicy::class);
        Gate::policy(Liability::class, LiabilityPolicy::class);
        Gate::policy(RepaymentPlan::class, RepaymentPlanPolicy::class);
    }
}
