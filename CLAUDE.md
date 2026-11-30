HERO Backend — Claude Code Project Instructions
1. Project Identity
Project name: HERO
Product:
HERO ERP / HCM Enterprise Edition
HERO is a multi-company ERP/HCM platform that manages the complete employee lifecycle:
Onboarding → Employee Management → Attendance → Leave → Overtime → Payroll → Advances / Loans → Performance → Training → Transfers / Promotions → Resignation / Termination → Final Settlement → Archiving
The backend is the central business platform for:

Admin Web Portal
HR Portal
Manager Portal
Employee Web Portal
Employee Mobile App
Attendance Device Integrations
External Integrations
The backend must be designed as one coherent platform.
Do NOT build a backend specifically for the mobile application and then add the platform later.
2. Primary Source of Truth
The HERO Product & Workflow Specification is the primary functional reference.
The additional HERO modifications document contains additional mandatory requirements and takes precedence where it adds or changes a requirement.
Do not invent undocumented business rules when the specification intentionally leaves something configurable.
When a behavior is not explicitly defined:

Prefer making it company-configurable.
Do not hard-code company-specific policy.
Do not silently invent a business rule.
Document the assumption before implementing it when the decision materially affects the architecture or financial behavior.
The system must preserve:

Data accuracy
Workflow transparency
Permission accuracy
Company isolation
Configurability
Full history
Cross-module integration
Auditability

Core Architectural Principle Build HERO as a modular monolith. Do NOT start with microservices. The system should have strong domain boundaries so that individual modules can be extracted into services later if the scale requires it. Recommended conceptual structure:

```text
app/
├── Domain/
├── Application/
├── Infrastructure/
├── Http/
├── Policies/
├── Jobs/
├── Events/
├── Listeners/
└── ...
```

> **Note (superseded folder detail):** an earlier version of this conceptual structure additionally listed a top-level `app/Models/` sibling alongside `Domain/`. That has been superseded by an explicit architecture decision recorded in `docs/DECISIONS.md` (ADR-1) and `docs/ARCHITECTURE.md` §4: Eloquent models live inside `app/Domain/{Module}/Models/`, and there is no global `app/Models/` directory for domain models. This note exists so this file cannot be misread as reintroducing that folder.

The exact Laravel folder structure may evolve, but business boundaries must remain clear. Business logic must NOT live primarily inside controllers. Controllers should be thin. Prefer: Controller → Application Action / Use Case → Domain logic → Repository / persistence → Events / Jobs where appropriate
Backend Responsibility
The backend owns the complete business lifecycle.
The frontend/mobile applications are clients of the backend.
The same business rule must not be duplicated separately in:

Web frontend
Mobile application
Admin frontend
Critical business decisions must happen server-side.
Examples:

Permission checks
Data scope
Leave eligibility
Leave balance
Overtime approval
Attendance calculation
Payroll calculation
Loan eligibility
Payroll lock
Retroactive adjustment
Workflow routing
State transitions
Sensitive data access

Multi-Company / Multi-Tenant
HERO is a multi-company platform.
Every company must be isolated from every other company.
A user belonging to Company A must never be able to access Company B data unless an explicit platform-level permission allows it.
Company-level isolation is mandatory.

> **Tenancy model (final decision, see `docs/DECISIONS.md` ADR-3):** HERO uses a single relational database with row-level multi-tenancy via `company_id`. There is no database-per-tenant or schema-per-tenant design.

Relevant records should be associated with:

company
employee
organizational entity
period
where applicable.
Never rely only on frontend filtering for tenant isolation.
Tenant/data-scope enforcement must happen server-side.
Every query involving company-owned data must respect tenant isolation.
Never create a feature that can accidentally query all companies without an explicit platform-level reason.
6. Organization Hierarchy
The organization hierarchy is:
Company
→ Branch
→ Department
→ Section
→ Unit
→ Job
→ Employee
The implementation must preserve organizational history.
Employees can move between:

Branches
Departments
Sections
Jobs
Managers
A transfer must become effective from a specified date.
Historical data must not be rewritten as though the employee had always belonged to the new organization.
Reports for historical periods must use the correct organizational context for that period.
7. User vs Employee
A User account and an Employee record are separate concepts.
Not every employee must have a user account.
An employee may exist without login credentials.
A user account may have permissions that determine what it can access.
Never assume:
User = Employee
Use explicit relationships.
8. Roles, Permissions and Data Scope
HERO requires RBAC plus data-level scope.
Default conceptual roles include:

HERO Platform Admin
Company HR Manager
HR Employee
Direct Manager
Department Manager
General Manager
Finance
Employee
The system must allow additional roles.
Permissions are not simply "can access module".
Permission dimensions include:

Unit
Screen
Operation
Data scope
Operations may include:

View
Add
Edit
Cancel
Soft Delete
Approve
Reject
Return
Print
Export
Final Approve
Manage Settings
Data scopes may include:

Company
Branch
Department
Section
Team
Employees under manager

> **Extensibility note (see `docs/DECISIONS.md` ADR-5):** Unit remains a real entity in the organization hierarchy above, but is not yet an implemented data-scope dimension. The data-scope model must remain extensible enough to add a Unit-level scope later as a data addition, not a schema redesign.

Never implement authorization as a single boolean such as:
can_edit_payroll = true
when the business requires data scope.
Sensitive areas require independent permissions.
Sensitive data includes:

Salary
Financial accounts
Loans
Advances
Evaluations
Documents
Personal data

Workflow Architecture
HERO workflows must be explicit and traceable.
The system must know:

Who started the request
Current state
Current approver
Next step
Why it stopped
Who rejected it
Rejection reason
When the action happened
Action history
Attachments
Notes
Every important operation should have a workflow timeline.
Standard states include:

draft
submitted
under_review
pending_approval
approved
rejected
returned
cancelled
executed
completed
closed
State transitions must be explicit.
Do not allow arbitrary state changes.
10. Approver Matrix
Do NOT implement a free-form workflow graph unless explicitly required later.
Use a Conditional Approver Matrix.
The matrix should support sequential approval based on configurable conditions such as:

Department
Financial amount
Approver job title
Organizational hierarchy
Operation type
Company policy
Typical hierarchy example:
Employee
→ Direct Manager
→ Department Manager
→ HR
Another company may use:
Employee
→ Direct Manager
→ Approve
Therefore workflows must be configurable per company.
The approver matrix must resolve automatically from organizational data.
Do not hard-code:
if company == X
or:
if department == Y
for normal business workflow.

> **Workflow engine phasing (final decision, see `docs/DECISIONS.md` ADR-2 and `docs/ARCHITECTURE.md` §10A):** the generic engine (definitions, matrix schema, instances, state transitions, timeline) is built as its own implementation phase before Employee Core exists. Live resolution of a real approver against real organizational/manager data, and full functional workflow testing, depend on the Organization and Employee Core modules and complete once those land.

11. Attendance
Attendance is a major domain.
Supported sources may include:

Fingerprint
Face recognition
Card
PIN
Authorized manual entry
Employee application where supported
Attendance device integration must use an Integration Layer / Connector.
Support:

API
SDK / Connector
Background Jobs
Scheduler / Cron
Webhooks where supported
Manual upload / synchronization fallback
Common device integrations include systems such as:

ZKTeco
Suprema
Do not couple attendance business logic directly to one vendor.
12. Raw Attendance Data
Raw device movement is immutable.
The original movement must be preserved.
Do NOT overwrite raw attendance data because of a correction.
Raw movement should contain information such as:

Employee
Employee number
Date/time
Device
Branch
Movement type if provided
Source
Status
Corrections must create a separate attendance correction operation.
The original raw movement must remain available for audit.
13. Attendance Calculation
Attendance calculation must combine:

Employee schedule
Shift
Raw punches
Approved leave
Assignments/tasks
Official holidays
Weekends
Approved corrections
The system should calculate a final daily attendance result.
Example:
Shift:
08:00 → 16:00
Grace period:
10 minutes
Punch:
08:12
Result:
2 minutes late
Overtime must NOT simply mean:
punch_time > shift_end
Overtime requires an approved assignment and must follow company rules.
14. Attendance Exceptions
Support cases such as:

Missing IN
Missing OUT
Duplicate punches
Punches outside shift
Incorrect shift
Incorrect day result
Attendance corrections may be initiated by:

Employee
Manager
HR
depending on company configuration.
A correction may contain:

Employee
Date
Correction type
New time
Movement
Reason
Attachment
Notes
After an approved correction:
Attendance must be recalculated.
If affected, downstream impacts must be recalculated or represented as retroactive adjustments.
15. Closed Payroll and Attendance Corrections
Closed payroll is an absolute lock.
Normal users must not:

Edit closed payroll
Delete closed payroll
Reopen closed payroll
Directly recalculate closed payroll
Only the explicitly authorized high-level authority may perform an exceptional technical/management action according to company policy.
Any exceptional action must have a high-sensitivity audit record.
If a later attendance correction affects a closed payroll:
DO NOT modify the closed payroll.
Calculate the difference.
Create an independent:
Retroactive Adjustment / Arrears
item.
The adjustment must:

Reference the original affected payroll period
Explain the reason
Store the difference
Be addition or deduction
Be linked to the employee
Be included automatically in the next open payroll
Remain auditable

Leave Management
Leave types are company-configurable.
Do not hard-code only:
Annual
Sick
Maternity
etc.
A company may define its own leave types and rules.
Leave configuration may include:

Name
Code
Description
Paid / unpaid
Deduct balance or not
Annual entitlement
Accrual
Carryover
Maximum
Minimum
Half-day support
Attachment requirement
Probation eligibility
Employee category
Approval workflow
Payroll impact
Attendance impact
Renewal
Carry-forward
Leave balance should support:

Opening
Entitlement
Earned
Carried
Used
Reserved
Manual adjustment
Remaining
Conceptually:
Available =
Entitlement

Carried
Adjustments

Used
Reserved
Do not silently deduct leave balance before the workflow reaches the appropriate approved state.
17. Leave Request Validation
Before submission/approval, validate:

Employee is active
Leave type eligibility
Balance
Dates
Conflicts
Required attachment
Policy restrictions
Probation rules
Rejected leave:

Remains in history
Does not deduct balance
Does not mark attendance as leave
Stores rejection reason
Notifies employee
Approved leave must integrate with:

Leave balance
Attendance
Payroll

Leave and Attendance Conflict If approved leave exists: Employee should not be marked absent because of that leave. However, if the employee punches during approved leave: DO NOT delete the punch. Create a conflict / review-needed situation. An authorized user must decide what should happen. Similarly: Overtime assignment + approved leave must create a warning and must not be automatically approved. Never silently delete one operation to resolve a conflict.
Probation Period
Each employee may have a probation period.
Store:

Start date
End date
Company policy determines:

Whether annual leave is allowed during probation
Whether balance is frozen
Other probation restrictions
HR should receive an advance warning before probation ends.
Example:
15 days before the end date.
The exact warning period should be configurable.
The system should support a simplified termination/settlement path during probation according to company policy.
20. Overtime
Employees do not simply create payable overtime themselves.
Typical flow:
Manager assignment
→ HR approval
→ Work
→ Attendance punches
→ Actual calculation
→ Hours approval
→ Payroll approval
→ Payment
Overtime assignment may contain:

Employee
Date
Task
Reason
Start
End
Expected hours
Notes
Attachment
Actual overtime calculation must consider:

Approved assignment
Actual punches
Shift
Company rules
Minimum overtime
Maximum overtime
Day type
No punch means insufficient attendance evidence for normal overtime approval.
Overtime is NOT automatically payable.
21. Payroll
Payroll is the aggregation of approved financial operations for a payroll period.
Possible inputs include:

Employee data
Contract
Attendance
Leave
Overtime
Allowances
Incentives
Commissions
Advances
Loans
Deductions
Other payroll components
Retroactive adjustments
Payroll components are company-configurable.
Components may define:

Name
Code
Addition / Deduction
Fixed / Variable
Value / Percentage
Calculation method
Currency
Start date
End date
Payslip visibility
Whether it affects total/net

Payroll Determinism
Payroll must be deterministic and auditable.
Do not hide calculations inside controllers.
Payroll calculation should have a clear service/domain boundary.
The system must be able to explain:

Base salary
Allowances
Overtime
Incentives
Gross
Deductions
Loans
Advances
Retroactive adjustments
Net salary
Manual adjustments require:

Old value
New value
Reason
User
Date

Multi-Currency Payroll Support multi-currency. An employee salary may be in one currency while a payroll component may use another. Support configurable exchange-rate methods per company. Never hard-code one exchange-rate policy globally. Payroll must retain the rate/method used for a calculation so historical calculations remain auditable.

> **Exchange-rate architecture (final decision, see `docs/DECISIONS.md` ADR-8 and `docs/ARCHITECTURE.md` §21A):** the design supports both a maintained/reference exchange-rate register and an explicit rate captured on the specific payroll calculation that used it. The rate source/provider is configurable and not hard-coded to one external API.

Payroll Warnings
Before final approval, the system should detect conditions such as:

Employee without salary
Attendance issue
Abnormal salary
Unapproved overtime
Incomplete deduction
Loan without repayment plan
Whether each warning blocks approval or merely warns must be configurable according to company policy where the specification allows it.
25. Financial Requests
Company-defined financial request types may include:

Advance
Loan
Advance payment
Financial aid
Other
Eligibility may depend on:

Active employment
Service duration
Minimum / maximum amount
Existing loans
Financial liabilities
Open requests
Other company rules
Existing liabilities must be tracked clearly.
Do not hard-code:
"employee cannot request a loan if any liability exists"
unless company policy explicitly enables that restriction.
26. Loans
Typical flow:
Employee request
→ Eligibility review
→ Authorized approval
→ Disbursement approval
→ Repayment schedule
→ Payroll installment deduction
→ Balance update
→ Close
Loan states may include:

draft
submitted
under_review
pending_approval
approved
rejected
pending_disbursement
disbursed
repayment
overdue
partially_paid
fully_paid
cancelled
Once repayment begins:
Do NOT directly edit the repayment plan.
Use a formal adjustment process with history and authorization.
27. Employee Lifecycle
Employee onboarding should establish relevant information such as:

Employee number
Branch
Section
Job
Manager
Salary
Contract
Contract dates
Schedule
Shift
Hire date
Employee history must be preserved.
Contracts that expire or are replaced remain in history.
Never destroy historical contracts simply because a new contract exists.
28. Salary Changes
Salary change is a standalone business operation.
It should support:

Employee
Old salary
New salary
Reason
Effective date
Type
Attachment
Approver
Support percentage-based salary changes for:

One employee
Multiple employees
Department
All eligible employees
Do not update employee salary directly without recording the salary-change operation.
The operation must have payroll impact when applicable.
29. Promotions
Promotion should preserve:

Old job
New job
Old/new level where applicable
Salary
Effective date
Reason
Approvals
Promotion changes must create history.
30. Transfers
Transfers may affect:

Branch
Department
Section
Job
Manager
Transfer becomes effective from a specified date.
Never rewrite past organizational history.
Historical reports must use the correct organizational state for the period.
31. Termination and Final Settlement
Final settlement may be triggered by:

Resignation
Termination
Contract expiry
Retirement
Other company-defined reasons
Clearance checklist may include:

Assets
Laptop
Phone
Keys
Access card
Money
Documents
Advances
Loans
Other liabilities
Each clearance item should support:

Responsible person
Status
Notes
Date
Approval
Final settlement combines:
Dues:

Salary to last day
Accrued leave
Approved overtime
Incentives
Commissions
Allowances
Other dues
Deductions:

Advances
Loans
Liabilities
Assets
Absence
Other deductions
Then calculate:
Net Final Settlement
32. Employee Documents
Document center must support configurable document types.
Document information may include:

Type
Number
Issue date
Expiry date
File
Status
Notes
Document history must be preserved.
The system should warn HR about upcoming expirations.
33. Performance
Performance forms are company-configurable.
Criteria may contain:

Name
Description
Weight
Evaluation method
Score
Typical flow:
Open
→ Active Assessment
→ Manager
→ HR
→ Approve
→ Close
Do not hard-code one universal evaluation form.
34. Training
Training must be represented as a domain/module capable of tracking relevant employee training activities, according to the company configuration and product requirements.
Do not hard-code a fixed training taxonomy.
35. Employee Self Service
Employees may be allowed to:

View permitted profile information
View attendance
Request leave
View leave balance
View payslips
Submit HR service requests
View documents
Request advance when permitted
View salary statement for a period
View notifications
Submit attendance correction when enabled
Employees must NOT:

Edit salary directly
Directly edit attendance
Self-approve their requests
Modify historical records
Permissions must enforce these restrictions.
36. HR Services
HR Service Catalog is company-configurable.
A service may define:

Name
Description
Fields
Attachments
Responsible entity
Workflow
SLA
Status
The service system must use the same general workflow/audit principles.
37. Notifications
Notifications should be event-driven where appropriate.
Examples:

Request submitted
Request approved
Request rejected
Request returned
Payroll approved
Document expiry approaching
Contract expiry approaching
Probation ending
Attendance conflict
Loan status changed
Notification behavior should not contain core business rules.
Business events should trigger notification listeners/jobs.

> **Channel-agnostic architecture (final decision, see `docs/DECISIONS.md` ADR-9 and `docs/ARCHITECTURE.md` §26A):** notifications are channel-agnostic at the domain/event level. In-app is the first required delivery channel; email, push, and SMS can be added later as additional delivery channels without changing how domain events raise notifications.

38. Audit Log
Auditability is mandatory.
For important operations record:

Actor
Company
Operation
Entity
Entity ID
Old values
New values
Reason
Timestamp
Result
Relevant workflow state
Impact where applicable
Sensitive historical operations must not be hard-deleted.
Prefer:

Cancellation
Deactivation
Archive
Termination
Formal correction
while preserving history.
39. Closed Data and Historical Integrity
Never destroy historical financial or HR information merely to simplify implementation.
Examples:

Old salary
Old contract
Old department
Old manager
Old job
Old attendance
Old leave
Old payroll
Old loan state
Old approval
Old correction
History is part of the business requirement.
40. Cross-Module Integration
Modules are not isolated CRUD systems.
Examples:
Leave
→ Attendance
→ Payroll
Overtime
→ Attendance
→ Payroll
Loan
→ Employee
→ Financial Liability
→ Payroll
Termination
→ Employee
→ Contract
→ Attendance
→ Leave
→ Loans
→ Liabilities
→ Payroll
→ Final Settlement
A change that affects another module must be represented explicitly.
Do not update unrelated tables silently from arbitrary controllers.
Prefer domain/application services and events where appropriate.
41. Retroactive Changes
A change approved after payroll has closed may affect a previous period.
Never modify the closed payroll directly.
Calculate the financial difference.
Create:
Retroactive Adjustment / Arrears
The adjustment must reference:

Original period
Employee
Source operation
Difference
Addition/deduction
Reason
Creation actor
Date
Then carry it into the next open payroll.
This is required for:

Attendance corrections
Leave corrections
Financial adjustments
Other approved changes affecting closed payroll

Conflict Handling
Never silently resolve conflicts.
Examples:

Punch during approved leave
Overtime assignment during leave
Manager changed while request is pending
Job changed during workflow
Transfer during payroll
Termination during an active request
Attendance correction after payroll close
The system should:

Detect conflict.
Preserve both records/history.
Mark the affected operation for review when appropriate.
Present the conflict to an authorized user.
Require an explicit resolution.
Never delete one operation automatically to make the data "clean".
43. Screen / API Semantics
Do not confuse:
Save != Submit
Submit != Approve
Approve != Execute
Close != Cancel
Cancel != Delete
Each action must have its own authorization and state transition.
Sensitive actions require confirmation.
44. API Design
Expose REST APIs for:

Admin
HR
Managers
Employees
Mobile application
Integrations
Keep API resources consistent.
Use:

Request validation
Authorization
Policies
Data scopes
Resource/DTO transformation
Pagination
Filtering
Sorting
Consistent error responses
Do not expose database models blindly.
Do not trust IDs supplied by clients without verifying:

Company scope
Permission
Data scope
State
Ownership/relationship

Security Rules
Security is server-side.
Never trust:

Hidden frontend buttons
Client-supplied company_id
Client-supplied employee_id
Client-supplied approval state
Client-supplied salary
Client-supplied permissions
Client-supplied role
The backend must resolve sensitive relationships from authenticated context and authorization rules.
46. Database Principles
Prefer normalized relational data for core HR/payroll information.
Avoid storing critical business data only inside JSON fields.
Use proper foreign keys and indexes.
Use database constraints where they reinforce business invariants.
Use transactions for multi-record business operations.
Examples:

Approving leave
Approving loan
Executing salary change
Payroll finalization
Final settlement
Retroactive adjustment
Do not perform a partially successful financial operation.
47. Money and Financial Precision
Financial values require precise numeric handling.
Do not use floating-point arithmetic for monetary values.
Use appropriate decimal database types and deterministic calculation logic.
Currency must be explicit where required.
Financial calculations must be reproducible.
48. Queues / Jobs / Scheduler
Use background jobs for operations that should not block the HTTP request.
Examples:

Attendance device synchronization
Attendance processing
Notifications
Payroll preparation where appropriate
Reports/export generation
Document expiry checks
Contract expiry checks
Probation warnings
Device synchronization
Retroactive processing where appropriate
Scheduler should handle recurring system tasks.
Jobs must be idempotent where duplicate execution is possible.
Do not assume a job runs exactly once.
49. Attendance Integration Jobs
Device synchronization should be safe against duplicate imports.
Raw movements should have a strategy for detecting duplicate external events.
Never destroy an existing raw movement just because a duplicate was received.
External device identifiers should be preserved where available.
Vendor-specific code belongs inside the integration layer.
The domain must not depend directly on ZKTeco/Suprema implementation details.
50. Testing Requirements
A module is NOT complete after only testing the happy path.
For every major operation test:

Normal flow
Rejection
Cancellation
Edit
Return
Invalid permission
Wrong data scope
Cross-company access
Financial impact
Attendance impact
Leave balance impact
Payroll impact
History/audit
Closed payroll behavior
Retroactive correction
Conflict handling
Important employee scenarios include:

New employee
Transferred employee
Suspended employee
Resigned employee
Terminated employee
Multiple contracts
Employee with loan
Employee with liability
Employee with leave
Employee with overtime
Employee with no punch
Employee with bad punches
Salary change
Department change
Manager change
Mid-month transfer
Mid-month termination

Definition of Done
Do NOT consider a feature complete merely because:

Migration exists
Model exists
Controller exists
Endpoint returns 200
CRUD works
A business feature is complete only when:

Authorization works
Data scope works
Tenant isolation works
Workflow works
State transitions work
Validation works
Audit history works
Related modules are updated
Financial impacts are correct
Attendance impacts are correct
Leave balance impacts are correct
Payroll impacts are correct
Closed payroll rules are respected
Retroactive behavior is implemented where required
Notifications work where required
Tests cover normal and exceptional paths

Development Rules for Claude Code
Before implementing a major feature:

Understand the relevant domain.
Identify related modules.
Identify required database entities.
Identify workflow states.
Identify permissions.
Identify data scopes.
Identify cross-module impacts.
Identify historical/audit requirements.
Identify closed-payroll implications.
Identify required tests.
Do not immediately start creating migrations without understanding the domain.
For major architectural changes, explain the proposed design before applying a large change.
Prefer small, reviewable commits/changes.
Do not rewrite unrelated code.
Do not rename existing public API fields or database columns without a reason and migration strategy.
Do not introduce unnecessary dependencies.
53. Code Quality Rules
Prefer:

Strong typing
Small focused classes
Explicit domain behavior
Form Requests for validation
Policies / authorization services
DTOs where useful
Application Actions / Use Cases
Domain Events where appropriate
Jobs for asynchronous work
Transactions for critical operations
Feature tests
Unit tests for deterministic business calculations
Avoid:

Fat controllers
Massive service classes
Massive models
Static global business state
Hidden side effects
Duplicate business rules
Direct database manipulation from random controllers
Hard-coded company policies
Hard-coded approver chains
Hard-coded leave types
Hard-coded payroll components

Do Not Overengineer
HERO is a large system, but complexity must be justified.
Do NOT introduce:

Microservices
Kubernetes
Event sourcing everywhere
CQRS everywhere
Distributed transactions
Complex workflow engines
Unnecessary abstraction layers
unless there is a concrete requirement.
Use the simplest architecture that preserves:

Domain boundaries
Security
Tenant isolation
Auditability
Testability
Scalability
Maintainability

Business Rules vs Configuration
If the specification says the company can configure something:
IMPLEMENT IT AS CONFIGURATION.
Examples:

Leave types
Leave eligibility
Leave workflow
Overtime rules
Payroll components
Loan restrictions
Approval chains
Warning periods
Probation rules
Attendance rules
Shift rules
Permission scopes
Do not turn configurable business policy into hard-coded PHP conditions.
56. Important Rule: Never Fake Functionality
Do not create placeholder functionality that appears complete.
Do not implement:
TODO
and consider the module finished.
Do not return fake:
approved
paid
calculated
synced
success
statuses unless the underlying operation actually happened.
Do not create fake payroll calculations.
Do not mark device synchronization successful if synchronization failed.
Do not mark an approval complete without executing the required state transition.
57. Error Handling
Errors must be meaningful.
Avoid generic messages such as:
"Invalid Request"
when the system knows the real reason.
Examples:

Employee is not eligible for this leave type.
Leave balance is insufficient.
This request is already approved.
This payroll period is closed.
You do not have permission to approve this request.
The employee does not belong to your data scope.
Overtime cannot be approved because attendance evidence is missing.
This operation conflicts with an approved leave.
Error messages should explain:

What is wrong.
Why it is wrong.
What action is possible, when appropriate.

Observability
Critical operations should be traceable.
Monitor:

Queue failures
Device synchronization failures
Payroll processing failures
Attendance processing failures
API failures
Slow operations
Scheduled task failures
Logs must not expose sensitive employee information unnecessarily.
Never log passwords, authentication tokens, or unnecessary financial/personal data.
59. Implementation Order
Recommended implementation sequence:
Phase 1 — Foundation

Laravel application
Environment configuration
Database
Authentication
API foundation
Error handling
Logging
Testing foundation

> **Phase 1 scope confirmation:** Phase 1 is foundation only. It must not include any business-domain migrations, models, controllers, or services (Company, Organization, Employee, Attendance, Leave, Payroll, etc. all begin at Phase 2 onward as listed below).

Phase 2 — Tenant and Organization

Companies
Branches
Departments
Sections
Units
Jobs
Organizational relationships
Phase 3 — Identity and Authorization

Users
Employees
Roles
Permissions
Data scopes
Policies
Authorization
Phase 4 — Workflow Engine

Workflow definitions
Conditional approver matrix
Workflow instances
Steps
State transitions
Timeline
Approval/rejection/return/cancel

> See the workflow engine phasing note above (§10, `docs/DECISIONS.md` ADR-2): this phase delivers the generic engine only; live approver resolution completes with Phase 5.

Phase 5 — Employee Core

Employee profile
Employee history
Contracts
Documents
Salary
Managers
Organizational assignments
Probation
Phase 6 — Attendance

Devices
Integrations
Raw movements
Synchronization
Shifts
Attendance calculation
Daily attendance
Exceptions
Corrections
Conflict handling
Phase 7 — Leave

Leave types
Leave policies
Leave balances
Leave requests
Approvals
Attendance integration
Payroll integration
Phase 8 — Overtime

Assignments
Approval
Attendance integration
Calculation
Hours approval
Payroll integration
Phase 9 — Payroll

Payroll components
Payroll periods
Salary calculation
Attendance deductions
Overtime
Allowances
Incentives
Loans
Advances
Multi-currency
Final approval
Payslips
Closed payroll
Phase 10 — Retroactive Payroll

Retroactive impacts
Arrears
Adjustments
Next-payroll carryover
Audit trail
Phase 11 — Financial Requests

Advances
Loans
Liabilities
Repayment plans
Payroll deductions
Phase 12 — Employee Lifecycle

Salary changes
Promotions
Transfers
Performance
Training
Phase 13 — Termination

Resignation
Termination
Clearance
Final settlement
Closing employee
Phase 14 — Employee Services

HR services
Employee self-service
Notifications
Phase 15 — Reporting and Hardening

Reports
Exports
Dashboard
Unified search
Audit
Security review
Performance
Full integration tests

Critical Final Rule Before implementing any feature, ask: Does this feature affect another HERO module? If yes, design that integration explicitly. Examples: Leave → Attendance → Payroll Overtime → Attendance → Payroll Loan → Payroll Transfer → Employee History → Reports → Payroll Termination → Employee → Contract → Attendance → Leave → Loans → Liabilities → Payroll → Final Settlement Attendance Correction → Attendance → Payroll / Retroactive Adjustment Salary Change → Employee History → Payroll Do not build isolated CRUD modules. HERO is an integrated HCM system.
Expected Behavior From Claude Code
When asked to implement a feature:

First inspect the existing codebase.
Identify existing conventions.
Reuse existing abstractions when appropriate.
Do not duplicate functionality.
Check related domains.
Check migrations/models/services/policies/tests.
Implement incrementally.
Run relevant tests.
Fix failures.
Report what was changed.
Report tests executed.
Clearly identify assumptions.
Never claim something was implemented if it was not actually implemented.
When a requirement conflicts with existing code:

Identify the conflict.
Explain it.
Prefer the HERO specification.
Avoid silently changing behavior.
When the specification does not define a business rule:
State:
"Not explicitly defined by the HERO specification; this should be company-configurable or explicitly decided before hard-coding."
62. Final Product Principle
HERO must behave as:
One platform
+
Multiple companies
+
Strict tenant isolation
+
Configurable company policies
+
Explicit workflows
+
Precise permissions
+
Complete employee lifecycle
+
Cross-module integration
+
Full historical records
+
Auditable financial operations
Build the system accordingly.

---

**Amendment record:** this file has been amended in place to reference the architecture decisions recorded in `docs/DECISIONS.md` (ADR-1 through ADR-11) and detailed in `docs/ARCHITECTURE.md`. No business rule in the original specification was changed; only implementation-shape ambiguities were resolved. See `docs/DECISIONS.md` for the full decision log.

===

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

</laravel-boost-guidelines>
