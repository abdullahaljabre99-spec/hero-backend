<?php

use App\Http\Controllers\Api\ClearanceItemController;
use App\Http\Controllers\Api\FinalSettlementController;
use App\Http\Controllers\Api\SettlementEntitlementController;
use App\Http\Controllers\Api\TerminationCaseController;
use App\Http\Controllers\Api\TerminationConfigController;
use App\Http\Middleware\ResolveCompanyContext;
use App\Http\Middleware\ResolveRequestContext;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Phase 13 — Termination & Final Settlement routes
|--------------------------------------------------------------------------
| Loaded from routes/api.php (so the /api prefix applies). Same fully
| authenticated + company-context middleware stack as Phases 8-12. Every
| handler authorizes through a policy and loads records through an explicit
| company filter, so a record of another company is always a 404.
*/
Route::middleware(['auth:sanctum', ResolveRequestContext::class, ResolveCompanyContext::class])
    ->prefix('companies/{company}')
    ->group(function () {
        // Configuration (company-defined vocabulary and opt-in policy)
        Route::get('termination-settings', [TerminationConfigController::class, 'showSettings']);
        Route::put('termination-settings', [TerminationConfigController::class, 'updateSettings']);
        Route::get('termination-reasons', [TerminationConfigController::class, 'reasons']);
        Route::post('termination-reasons', [TerminationConfigController::class, 'storeReason']);
        Route::put('termination-reasons/{id}', [TerminationConfigController::class, 'updateReason']);
        Route::get('clearance-item-definitions', [TerminationConfigController::class, 'definitions']);
        Route::post('clearance-item-definitions', [TerminationConfigController::class, 'storeDefinition']);
        Route::put('clearance-item-definitions/{id}', [TerminationConfigController::class, 'updateDefinition']);
        Route::get('termination-leave-types', [TerminationConfigController::class, 'leaveTypes']);
        Route::put('termination-leave-types', [TerminationConfigController::class, 'syncLeaveTypes']);
        Route::get('termination-liability-categories', [TerminationConfigController::class, 'liabilityCategories']);
        Route::put('termination-liability-categories', [TerminationConfigController::class, 'syncLiabilityCategories']);

        // Termination cases
        Route::get('terminations', [TerminationCaseController::class, 'index']);
        Route::post('terminations', [TerminationCaseController::class, 'store']);
        Route::get('terminations/{id}', [TerminationCaseController::class, 'show']);
        Route::get('terminations/{id}/events', [TerminationCaseController::class, 'events']);
        Route::post('terminations/{id}/submit', [TerminationCaseController::class, 'submit']);
        Route::post('terminations/{id}/start-clearance', [TerminationCaseController::class, 'startClearance']);
        Route::post('terminations/{id}/complete-clearance', [TerminationCaseController::class, 'completeClearance']);
        Route::post('terminations/{id}/reject', [TerminationCaseController::class, 'reject']);
        Route::post('terminations/{id}/cancel', [TerminationCaseController::class, 'cancel']);
        Route::post('terminations/{id}/close', [TerminationCaseController::class, 'close']);
        Route::post('terminations/{id}/open-requests/detect', [TerminationCaseController::class, 'detectConflicts']);
        Route::post('termination-open-request-conflicts/{conflictId}/resolve', [TerminationCaseController::class, 'resolveConflict']);

        // Clearance
        Route::get('terminations/{caseId}/clearance-items', [ClearanceItemController::class, 'index']);
        Route::post('clearance-items/{itemId}/resolve', [ClearanceItemController::class, 'resolve']);
        Route::put('clearance-items/{itemId}/responsible', [ClearanceItemController::class, 'assign']);

        // Final settlement
        Route::get('terminations/{caseId}/settlement', [FinalSettlementController::class, 'show']);
        Route::get('terminations/{caseId}/settlement/history', [FinalSettlementController::class, 'history']);
        Route::get('terminations/{caseId}/settlement/entitlements', [SettlementEntitlementController::class, 'index']);
        Route::put('terminations/{caseId}/settlement/entitlements/{code}', [SettlementEntitlementController::class, 'update'])->where('code', '[a-z0-9_]+');
        Route::post('terminations/{caseId}/settlement/calculate', [FinalSettlementController::class, 'calculate']);
        Route::post('terminations/{caseId}/settlement/submit-for-review', [FinalSettlementController::class, 'submitForReview']);
        Route::post('terminations/{caseId}/settlement/hr-approve', [FinalSettlementController::class, 'hrApprove']);
        Route::post('terminations/{caseId}/settlement/finance-approve', [FinalSettlementController::class, 'financeApprove']);
        Route::post('terminations/{caseId}/settlement/management-approve', [FinalSettlementController::class, 'managementApprove']);
        Route::post('terminations/{caseId}/settlement/return', [FinalSettlementController::class, 'returnForRecalculation']);
        Route::post('terminations/{caseId}/settlement/reject', [FinalSettlementController::class, 'reject']);
        Route::post('terminations/{caseId}/settlement/pay', [FinalSettlementController::class, 'pay']);
    });
