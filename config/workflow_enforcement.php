<?php

/*
|--------------------------------------------------------------------------
| Workflow enforcement (F-02)
|--------------------------------------------------------------------------
|
| `always_required` lists operation types whose requirements (docs/WORKFLOWS.md §4/§8) say the
| approval path MUST be configured by the company through the Workflow engine. For these types the
| absence of an active matching definition, or of a workflow instance on a request, FAILS CLOSED:
| the request cannot be submitted or decided, and there is no legacy flat-approval fallback. This
| list is code, not environment, so a missing/blank .env can never weaken it.
|
| `require_definition_for` (env WORKFLOW_REQUIRE_DEFINITION_FOR, comma-separated) can only ADD
| further operation types to enforcement; it cannot remove anything from `always_required`.
|
| Financial requests (loans/advances) are NOT in `always_required` (the references define no mandatory chain), but
| whenever a company defines an active `financial_request` definition it is enforced by
| FinancialRequestApprovalCoordinator (spec §44/§74/§94).
|
| Deliberately NOT listed: overtime assignments, retroactive corrections
| and termination/final settlement. Their requirements (ADR-19, ADR-29, ADR-32) define direct,
| permission-gated status transitions with their own state machines and no configurable approval
| chain; routing them through the engine would invent approval hierarchies that no requirement
| specifies. They are secured by explicit operation permissions instead.
|
| Whenever a company HAS an active definition for an operation, it is always enforced.
*/
return [
    'always_required' => ['leave_request', 'performance_evaluation'],

    'require_definition_for' => array_values(array_filter(array_map('trim', explode(',', (string) env('WORKFLOW_REQUIRE_DEFINITION_FOR', ''))))),
];
