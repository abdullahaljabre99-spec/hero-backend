# Payroll Data Access Review

## Finding

**Severity:** High
**Confidence:** 9/10
**Status:** Fixed in this worktree.

`platform.identity.manage` granted payroll access independently of payroll-specific permissions. The shared `EnforcesPayrollScope` concern returned `true` for that platform permission without checking company membership or the requested payroll permission. In addition, `viewAny` in the employee-record, payroll-period, manual-adjustment, payroll-component, and retroactive-adjustment policies contained direct platform-permission bypasses.

This allowed a platform identity administrator to access company payroll operations and data despite the separation between platform administration and company HR/payroll authorization.

## Affected Backend paths reviewed

- Payroll period listing, details, record listing, calculation, submission, approval, and closure.
- Employee payroll record details and structured payslip responses.
- Manual payroll adjustment listing and mutation.
- Retroactive adjustment listing, creation, and application.
- Payroll component listing and mutation, and payroll settings.
- Payroll report authorization and company scoping.
- Self-service payslips, which are limited to the caller's own closed records.
- Company route authorization and payroll policy enforcement.

Payroll reports use separate report permissions and company-scoped access. Self-service payslips use separate self-only restrictions. Neither path was found to rely on the platform identity permission as a payroll grant.

## Remediation

Payroll operations now require a payroll-specific permission in the user's own company. The shared scope check denies a null company and requires the target company to match the user's company. The `viewAny` methods use that same check, so a platform permission alone cannot authorize payroll lists. No role grants, financial calculations, payroll lifecycle behavior, finance permissions, or approval paths were changed.

## Verification and limitations

- `php -l` passed for all six modified PHP files.
- `git diff --check` passed.
- Automated tests were not run as requested.
- No database, migrations, seeders, or `.env` files were accessed.
- Live role assignments and deployment-specific routes/callers were not verified.

## Performance workflow post-transfer authorization review

**Result:** FAIL
**Severity:** Medium
**Confidence:** 9/10
**Status:** Open; a former direct manager can retain cancellation or resubmission access after the employee is transferred.

### Finding

`PerformanceEvaluationPolicy` accepts `workflow.instances.cancel` as an independent cancellation grant and accepts `performance.manage` when its employee scope covers the target. Neither grant is constrained to the employee's current direct manager. A previous manager with either applicable grant can therefore cancel a performance workflow after transfer; `performance.manage` can also authorize resubmission. Having both grants does not remove the bypass. The broader company or department scope can continue to include the transferred employee even though the former manager is no longer the direct manager.

The performance routes dispatch cancellation through `WorkflowInstanceController` to `PerformanceWorkflowCoordinator`, which checks the performance policy before calling the shared workflow transition service. Resubmission is similarly checked by `PerformanceEvaluationController` and the coordinator. The generic workflow cancellation policy is not the final check for performance workflows on this route.

The shared transition service's `created_by` requester allowance does not independently bypass the coordinator's performance-policy check. The policy does not grant the former `opened_by_user_id` exception. Those facts do not mitigate the direct permission bypass above.

### Case review and coverage

| Case | Result | Test coverage |
|---|---|---|
| Former manager is the creator and has `workflow.instances.cancel` | **Bypass:** cancellation remains authorized by the explicit permission after transfer. | No former-manager-after-transfer test. The HR-permission case in `tests/Feature/Performance/PerformanceManagementTest.php` uses another actor. |
| Former manager has company- or department-scoped `performance.manage` | **Bypass:** cancellation and resubmission remain authorized while the employee is in that scope. | Existing former-manager denial cases exercise only `employees_under_manager`; broad-scope former-manager cases are not tested. |
| Former manager has both permissions | **Bypass:** either grant preserves cancellation and `performance.manage` preserves resubmission. | Not tested after transfer. |
| New direct manager in current scope | **Allowed** when other workflow conditions hold. | Current-manager cancellation and resubmission tests exist in `PerformanceManagementTest.php`. |
| Target employee acts on own evaluation | The subject exception is allowed, but does not confer access on the former manager. | No direct self-cancel/resubmit test found. |
| HR Admin with explicit permissions | **Allowed** based on permissions; no role-name assumption is needed. The same permission-based policy does not prevent a former manager holding those permissions from using them. | A company-scoped permission case exists; it does not prove former-manager denial. |
| Neither current direct manager nor evaluation subject, without qualifying grants | **Denied** by the policy. | Indirect-manager denial is tested; arbitrary non-manager/non-subject denial is not directly tested. |
| Unrelated workflow instance | Uses the generic workflow policy and transition path; the performance-specific dispatch does not apply. | Unrelated-workflow cancellation test exists in `PerformanceManagementTest.php`. |

### Reviewed paths

- `app/Policies/PerformanceEvaluationPolicy.php`
- `app/Application/Actions/Performance/PerformanceWorkflowCoordinator.php`
- `app/Http/Controllers/Api/WorkflowInstanceController.php`
- `app/Http/Controllers/Api/PerformanceEvaluationController.php`
- `routes/api.php`
- `app/Domain/Workflow/Services/WorkflowTransitionService.php`
- `app/Application/Services/Reporting/ReportAccess.php`
- `app/Application/DTOs/Reporting/EmployeeScope.php`
- `tests/Feature/Performance/PerformanceManagementTest.php`

Tests were not run as requested. No files related to the implementation or test suite were changed during this review.

## Overtime authorization final verification

**Result:** FAIL
**Severity:** Medium
**Confidence:** 8/10
**Status:** Open; Overtime mutation actions do not revalidate the actor's current employee and branch scope when executing.

### Finding

Assignment creation and the submit, approve, reject, return, cancel, calculate, approve-hours, and reject-hours actions rely on authorization performed by their controllers or policies before invoking the action. The actions reload or lock company-scoped records and check workflow state, but do not re-resolve the actor's current employee scope inside the transaction. If the actor's permission or the employee's branch, manager, or department scope changes after the controller check and before the mutation, the action can proceed using stale authorization. The route company context and record lock do not serialize changes to employee or authorization scope.

The issue is limited to execution-time revalidation. The reviewed read routes apply company and employee scope before pagination, and individual record routes use company-scoped lookups and policy checks. Assignment creation also validates the target employee against the route company and employee scope before invoking its action. These checks do not replace the missing in-action recheck for mutations.

### Affected paths

- `app/Application/Actions/Overtime/CreateOvertimeAssignmentAction.php`
- `app/Application/Actions/Overtime/SubmitOvertimeAssignmentAction.php`
- `app/Application/Actions/Overtime/ApproveOvertimeAssignmentAction.php`
- `app/Application/Actions/Overtime/RejectOvertimeAssignmentAction.php`
- `app/Application/Actions/Overtime/ReturnOvertimeAssignmentAction.php`
- `app/Application/Actions/Overtime/CancelOvertimeAssignmentAction.php`
- `app/Application/Actions/Overtime/CalculateOvertimeResultAction.php`
- `app/Application/Actions/Overtime/ApproveOvertimeHoursAction.php`
- `app/Application/Actions/Overtime/RejectOvertimeHoursAction.php`

### Route and scope coverage

| Operation | Scope verification |
|---|---|
| Assignment list | Company and employee scope applied before pagination. |
| Assignment details | Company-scoped lookup followed by current policy and employee-scope checks. |
| Assignment creation | Route-company employee validation and employee-scope check before action; the action lacks execution-time revalidation. |
| Submit, approve, reject, return, cancel | Company-scoped record and workflow transition checks; employee scope is checked before, but not inside, the mutation action. |
| Calculate result | Company-scoped assignment and workflow-state checks; employee scope is checked before, but not inside, the calculation action. |
| Result list | Company and employee scope applied before pagination. |
| Result details | Company-scoped lookup followed by current policy and employee-scope checks. |
| Approve/reject hours | Company-scoped result and workflow transition checks; employee scope is checked before, but not inside, the mutation action. |

Employee scope is permission-based rather than role-name based. The shared scope implementation resolves company, branch, department, section, and manager restrictions; users without a valid scope fail closed. No batch Overtime routes were found. No confirmed cross-company identifier bypass, list/detail scope mismatch, or workflow-transition bypass was identified in the reviewed paths.

### Recommended remediation

Pass the acting user and required operation permission to each mutation action, then re-resolve company membership, permission, and current employee scope inside the transaction before writing. Ensure scope changes cannot race the write by locking the relevant employee and authorization records or applying an equivalent version/serialization guard.

### Verification and limitations

- `php -l` passed for the reviewed Overtime routes, controllers, policies, scope helpers, actions, requests, and resources.
- `git diff --check` passed.
- PHPUnit, Pest, database commands, migrations, and seeders were not run as requested.
- TypeScript and ESLint were not applicable; no frontend files were changed.
- Live authorization changes and transactional race behavior were not exercised operationally.

## Independent authorization gap fix verification

**Review date:** 2026-11-13
**Overall result:** REJECT — destination authorization has a gap in employee creation.

| # | Severity | File | Lines | Vulnerability | Confidence |
|---|----------|------|-------|---------------|------------|
| 1 | 🟡 MEDIUM | `app/Http/Controllers/Api/EmployeeController.php`; `app/Application/Actions/Employee/CreateEmployeeAction.php` | `EmployeeController::store()` 53-57; `organizationMatchesScope()` 218-239; `CreateEmployeeAction::execute()` 21-23 | Manager-only employee scope is accepted as destination authorization, allowing employee creation with organization fields outside the actor's organizational scope. | 9/10 |

### Fix verification

| Fix | Result | Evidence |
|---|---|---|
| Promotion authorization | **PASS** | `ExecutePromotionAction::execute()` locks the actor, Promotion, and Employee, then authorizes the locked Promotion and checks current employee scope before the execution guard or writes (`app/Application/Actions/Lifecycle/ExecutePromotionAction.php:41-73,111-131`). The action-level checks cover salary, level, status, and job changes; the job-change path calls `TransferEmployeeAction`, which repeats transfer authorization. |
| Direct Manager fail-closed behavior | **PASS** | `ReportAccess::canSeeEmployeeWithinAnyGrantedPermission()` applies `satisfiesDirectManagerRestriction()` before ordinary grants (`app/Application/Services/Reporting/ReportAccess.php:245-273`). `requiredDirectManagerScope()` rejects missing, invalid, inactive, wrong-target, ambiguous, or unsupported scope metadata (`:511-558`); valid current reports are checked through `TeamScopeService`, so reassigned former reports no longer match (`:314-330`; `app/Application/Services/TeamScopeService.php:16-34,76-78`). A broader grant does not bypass a required Direct Manager restriction. |
| Destination authorization | **FAIL** | The transfer destination is separately checked inside `TransferEmployeeAction` after locks and before history or employee writes (`app/Application/Actions/Employee/TransferEmployeeAction.php:51-159,168-185`). However, employee creation in `EmployeeController::store()` uses `organizationMatchesScope()`, which accepts manager-only scope when branch, department, and section IDs are empty (`app/Http/Controllers/Api/EmployeeController.php:218-239`). `CreateEmployeeAction` then persists the submitted organization fields (`app/Application/Actions/Employee/CreateEmployeeAction.php:21-23`). Thus the destination check can be bypassed on this related controller path. |

### Additional checks and limitations

- Reviewed transfer callers use actor → operation → employee lock ordering; the nested transfer action reacquires those records in the same order. No reverse ordering or nested-transaction issue was identified in the reviewed paths.
- No role-name inference was identified. Permission and scope checks are used; the review did not identify an accidental denial of legitimate HR Admin operations.
- Transfer destination authorization uses the central `ReportAccess` scope resolver; the manager-only permissive interpretation in `EmployeeController::organizationMatchesScope()` is a separate, inconsistent interpretation.
- This is static code verification only. PHPUnit/Pest, database commands, migrations, and seeders were not run; runtime and database behavior were not verified.
