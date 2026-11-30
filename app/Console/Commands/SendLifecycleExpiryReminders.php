<?php

namespace App\Console\Commands;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Company\Models\Company;
use App\Domain\Employee\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Lifecycle\Enums\ContractStatus;
use App\Domain\Lifecycle\Enums\EmployeeDocumentStatus;
use App\Domain\Lifecycle\Enums\ProbationStatus;
use App\Domain\Lifecycle\Models\Contract;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Domain\Lifecycle\Models\ProbationRecord;
use App\Domain\Lifecycle\Services\LifecycleSettingService;
use App\Domain\Notification\Services\NotificationDispatcher;
use App\Domain\Notification\Services\PermissionAudienceResolver;
use App\Domain\Notification\Support\NotificationIntent;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * docs/CLAUDE.md §19/§32/§37: HR is warned before probation ends, contracts expire and documents
 * expire. The window is the company's own configured `*_warning_days` (never invented: a null
 * setting means that reminder is off for the company). Re-running is safe: notifications are
 * de-duplicated per (recipient, dedupe_key), and the key includes the due date, so a renewed
 * contract/document produces a fresh reminder while a re-run produces none.
 */
class SendLifecycleExpiryReminders extends Command
{
    protected $signature = 'lifecycle:send-expiry-reminders {--company= : Limit to one company id}';

    protected $description = 'Notify HR about probation endings, contract expiries and document expiries inside each company\'s warning window';

    public function handle(
        LifecycleSettingService $settings,
        NotificationDispatcher $dispatcher,
        PermissionAudienceResolver $audience,
        ReportAccess $access,
    ): int {
        $today = Carbon::today();
        $sent = 0;
        $failures = 0;

        $companies = Company::query()->when($this->option('company'), fn ($q, $id) => $q->whereKey((int) $id))->orderBy('id')->get();

        foreach ($companies as $company) {
            try {
                $sent += $this->contracts($company, $settings, $dispatcher, $audience, $today);
                $sent += $this->documents($company, $settings, $dispatcher, $audience, $today);
                $sent += $this->probations($company, $settings, $dispatcher, $audience, $access, $today);
            } catch (Throwable $e) {
                // One company's failure must not stop the others; the next run retries (idempotent).
                $failures++;
                report($e);
            }
        }

        $this->info("expiry-reminders: notifications_delivered={$sent} company_failures={$failures}");

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function contracts(Company $company, LifecycleSettingService $settings, NotificationDispatcher $dispatcher, PermissionAudienceResolver $audience, Carbon $today): int
    {
        $window = $settings->warningWindow($company->id, 'contract_expiry_warning_days');
        if ($window === null) {
            return 0;
        }

        $recipients = $audience->userIdsWithPermission($company->id, 'contracts.manage');
        $count = 0;

        Contract::query()->where('company_id', $company->id)
            ->where('status', ContractStatus::Active)
            ->whereNotNull('end_date')
            ->whereDate('end_date', '<=', $today->copy()->addDays($window))
            ->each(function (Contract $contract) use ($company, $dispatcher, $recipients, $today, &$count) {
                $count += $dispatcher->dispatch(new NotificationIntent(
                    companyId: $company->id,
                    eventType: 'contract.expiry_approaching',
                    title: $contract->end_date->lt($today) ? 'Contract has passed its end date' : 'Contract expiry approaching',
                    body: $this->employeeName($company->id, $contract->employee_id).' — contract ends '.$contract->end_date->toDateString().'.',
                    sourceType: 'contract',
                    sourceId: $contract->id,
                    dedupeKey: 'contract_expiry:'.$contract->id.':'.$contract->end_date->toDateString(),
                ), $recipients);
            });

        return $count;
    }

    private function documents(Company $company, LifecycleSettingService $settings, NotificationDispatcher $dispatcher, PermissionAudienceResolver $audience, Carbon $today): int
    {
        $window = $settings->warningWindow($company->id, 'document_expiry_warning_days');
        if ($window === null) {
            return 0;
        }

        $recipients = $audience->userIdsWithPermission($company->id, 'employee_documents.manage');
        $count = 0;

        EmployeeDocument::query()->where('company_id', $company->id)
            ->where('status', EmployeeDocumentStatus::Active)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', $today->copy()->addDays($window))
            ->each(function (EmployeeDocument $document) use ($company, $dispatcher, $recipients, $today, &$count) {
                $count += $dispatcher->dispatch(new NotificationIntent(
                    companyId: $company->id,
                    eventType: 'document.expiry_approaching',
                    title: $document->expiry_date->lt($today) ? 'Employee document has expired' : 'Employee document expiry approaching',
                    body: $this->employeeName($company->id, $document->employee_id).' — document expires '.$document->expiry_date->toDateString().'.',
                    sourceType: 'employee_document',
                    sourceId: $document->id,
                    dedupeKey: 'document_expiry:'.$document->id.':'.$document->expiry_date->toDateString(),
                ), $recipients);
            });

        return $count;
    }

    private function probations(
        Company $company,
        LifecycleSettingService $settings,
        NotificationDispatcher $dispatcher,
        PermissionAudienceResolver $audience,
        ReportAccess $access,
        Carbon $today,
    ): int {
        $window = $settings->warningWindow($company->id, 'probation_warning_days');
        if ($window === null) {
            return 0;
        }

        $count = 0;
        $dueThrough = $today->copy()->addDays($window);

        ProbationRecord::query()->where('company_id', $company->id)
            ->where('status', ProbationStatus::Active)
            ->whereNotNull('planned_end_date')
            ->whereDate('planned_end_date', '<=', $dueThrough)
            ->chunkById(100, function ($probations) use ($company, $dispatcher, $audience, $access, $dueThrough, &$count) {
                $employeeIds = $probations->pluck('employee_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
                $probationIds = $probations->modelKeys();

                $audience->queryUsersWithPermission($company->id, 'probation.manage')
                    ->chunkById(100, function ($userPage) use (
                        $company,
                        $dispatcher,
                        $employeeIds,
                        $probationIds,
                        $dueThrough,
                        $access,
                        &$count,
                    ) {
                        DB::transaction(function () use (
                            $company,
                            $dispatcher,
                            $userPage,
                            $employeeIds,
                            $probationIds,
                            $dueThrough,
                            $access,
                            &$count,
                        ) {
                            $users = User::query()
                                ->where('company_id', $company->id)
                                ->where('status', 'active')
                                ->whereIn('id', $userPage->modelKeys())
                                ->orderBy('id')
                                ->lockForUpdate()
                                ->get();
                            if ($users->isEmpty()) {
                                return;
                            }

                            $employees = Employee::withoutGlobalScopes()
                                ->where('company_id', $company->id)
                                ->whereIn('id', $employeeIds)
                                ->where('status', 'active')
                                ->whereNull('termination_date')
                                ->orderBy('id')
                                ->lockForUpdate()
                                ->get(['id', 'first_name', 'last_name', 'employee_number'])
                                ->keyBy('id');

                            $probations = ProbationRecord::withoutGlobalScopes()
                                ->where('company_id', $company->id)
                                ->whereIn('id', $probationIds)
                                ->where('status', ProbationStatus::Active)
                                ->whereNotNull('planned_end_date')
                                ->whereDate('planned_end_date', '<=', $dueThrough)
                                ->orderBy('id')
                                ->lockForUpdate()
                                ->get();
                            if ($probations->isEmpty()) {
                                return;
                            }

                            $currentEmployeeIds = $probations->pluck('employee_id')
                                ->map(fn ($id) => (int) $id)
                                ->filter(fn (int $id) => $employees->has($id))
                                ->unique()
                                ->values()
                                ->all();
                            if ($currentEmployeeIds === []) {
                                return;
                            }

                            $recipientsByEmployee = [];
                            foreach ($users as $user) {
                                $scope = $access->scopeForAnyGrantedPermissions(
                                    $user,
                                    $company->id,
                                    ['probation.manage'],
                                    true,
                                );
                                if ($scope === null || $scope->isEmpty()) {
                                    continue;
                                }

                                $visibleEmployeeIds = $scope->constrain(
                                    DB::table('employees')
                                        ->where('company_id', $company->id)
                                        ->whereIn('id', $currentEmployeeIds),
                                )->pluck('id');

                                foreach ($visibleEmployeeIds as $employeeId) {
                                    $recipientsByEmployee[(int) $employeeId][] = (int) $user->id;
                                }
                            }

                            foreach ($probations as $probation) {
                                $recipients = $recipientsByEmployee[(int) $probation->employee_id] ?? [];
                                $employee = $employees->get($probation->employee_id);
                                if ($recipients === [] || $employee === null) {
                                    continue;
                                }

                                $count += $dispatcher->dispatch(new NotificationIntent(
                                    companyId: $company->id,
                                    eventType: 'probation.ending',
                                    title: 'Probation ending',
                                    body: $this->employeeDisplayName($employee).' — probation planned to end '.$probation->planned_end_date->toDateString().'; a confirm/terminate decision is due.',
                                    sourceType: 'probation_record',
                                    sourceId: $probation->id,
                                    dedupeKey: 'probation_end:'.$probation->id.':'.$probation->planned_end_date->toDateString(),
                                ), $recipients);
                            }
                        });
                    });
            });

        return $count;
    }

    private function employeeName(int $companyId, int $employeeId): string
    {
        $employee = Employee::query()->where('company_id', $companyId)->find($employeeId);

        return $employee === null ? 'Employee #'.$employeeId : $this->employeeDisplayName($employee);
    }

    private function employeeDisplayName(Employee $employee): string
    {
        return trim($employee->first_name.' '.$employee->last_name).' ('.$employee->employee_number.')';
    }
}
