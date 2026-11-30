<?php

use App\Http\Controllers\Api\ContractController;
use App\Http\Controllers\Api\DocumentTypeController;
use App\Http\Controllers\Api\EmployeeDocumentController;
use App\Http\Controllers\Api\EmployeeOrganizationAsOfController;
use App\Http\Controllers\Api\LifecycleSettingController;
use App\Http\Controllers\Api\PerformanceEvaluationController;
use App\Http\Controllers\Api\PerformanceTemplateController;
use App\Http\Controllers\Api\ProbationController;
use App\Http\Controllers\Api\PromotionController;
use App\Http\Controllers\Api\SalaryChangeRequestController;
use App\Http\Controllers\Api\TransferRequestController;
use App\Http\Middleware\ResolveCompanyContext;
use App\Http\Middleware\ResolveRequestContext;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Phase 12 — Employee Lifecycle routes
|--------------------------------------------------------------------------
| Loaded from routes/api.php (so the /api prefix applies). Same fully
| authenticated + company-context middleware stack as Phases 8-11. Every
| handler authorizes through a policy and loads records through an explicit
| company filter, so a record of another company is always a 404.
*/
Route::middleware(['auth:sanctum', ResolveRequestContext::class, ResolveCompanyContext::class])
    ->prefix('companies/{company}')
    ->group(function () {
        Route::get('lifecycle-settings', [LifecycleSettingController::class, 'show']);
        Route::put('lifecycle-settings', [LifecycleSettingController::class, 'update']);

        Route::get('contracts', [ContractController::class, 'index']);
        Route::post('contracts', [ContractController::class, 'store']);
        Route::post('contracts/expire-due', [ContractController::class, 'expireDue']);
        Route::get('contracts/{contract}', [ContractController::class, 'show']);
        Route::patch('contracts/{contract}', [ContractController::class, 'update']);
        Route::post('contracts/{contract}/replace', [ContractController::class, 'replace']);
        Route::post('contracts/{contract}/expire', [ContractController::class, 'expire']);

        Route::get('document-types', [DocumentTypeController::class, 'index']);
        Route::post('document-types', [DocumentTypeController::class, 'store']);
        Route::put('document-types/{documentType}', [DocumentTypeController::class, 'update']);

        Route::get('employee-documents', [EmployeeDocumentController::class, 'index']);
        Route::post('employee-documents', [EmployeeDocumentController::class, 'store']);
        Route::post('employee-documents/expire-due', [EmployeeDocumentController::class, 'expireDue']);
        Route::get('employee-documents/{employeeDocument}', [EmployeeDocumentController::class, 'show']);
        Route::patch('employee-documents/{employeeDocument}', [EmployeeDocumentController::class, 'update']);
        Route::post('employee-documents/{employeeDocument}/replace', [EmployeeDocumentController::class, 'replace']);
        Route::post('employee-documents/{employeeDocument}/expire', [EmployeeDocumentController::class, 'expire']);

        Route::get('performance-templates', [PerformanceTemplateController::class, 'index']);
        Route::post('performance-templates', [PerformanceTemplateController::class, 'store']);
        Route::get('performance-templates/{template}', [PerformanceTemplateController::class, 'show']);
        Route::patch('performance-templates/{template}', [PerformanceTemplateController::class, 'update']);

        Route::get('performance-evaluations', [PerformanceEvaluationController::class, 'index']);
        Route::post('performance-evaluations', [PerformanceEvaluationController::class, 'store']);
        Route::get('performance-evaluations/{evaluation}', [PerformanceEvaluationController::class, 'show']);
        Route::post('performance-evaluations/{evaluation}/resubmit', [PerformanceEvaluationController::class, 'resubmit']);
        Route::post('performance-evaluations/{evaluation}/{step}', [PerformanceEvaluationController::class, 'step'])
            ->whereIn('step', ['self', 'manager', 'hr', 'approve', 'close']);

        Route::get('probations', [ProbationController::class, 'index']);
        Route::get('probations/{probation}', [ProbationController::class, 'show']);
        Route::post('employees/{employee}/probation', [ProbationController::class, 'start']);
        Route::post('probations/{probation}/confirm', [ProbationController::class, 'confirm']);
        Route::post('probations/{probation}/terminate', [ProbationController::class, 'terminate']);

        Route::get('salary-change-requests', [SalaryChangeRequestController::class, 'index']);
        Route::post('salary-change-requests', [SalaryChangeRequestController::class, 'store']);
        Route::get('salary-change-requests/{id}', [SalaryChangeRequestController::class, 'show']);
        Route::post('salary-change-requests/{id}/submit', [SalaryChangeRequestController::class, 'submit']);
        Route::post('salary-change-requests/{id}/approve', [SalaryChangeRequestController::class, 'approve']);
        Route::post('salary-change-requests/{id}/reject', [SalaryChangeRequestController::class, 'reject']);
        Route::post('salary-change-requests/{id}/cancel', [SalaryChangeRequestController::class, 'cancel']);
        Route::post('salary-change-requests/{id}/execute', [SalaryChangeRequestController::class, 'execute']);
        Route::get('employees/{employee}/salary-history', [SalaryChangeRequestController::class, 'history']);

        Route::get('promotions', [PromotionController::class, 'index']);
        Route::post('promotions', [PromotionController::class, 'store']);
        Route::get('promotions/{id}', [PromotionController::class, 'show']);
        Route::post('promotions/{id}/submit', [PromotionController::class, 'submit']);
        Route::post('promotions/{id}/approve', [PromotionController::class, 'approve']);
        Route::post('promotions/{id}/reject', [PromotionController::class, 'reject']);
        Route::post('promotions/{id}/cancel', [PromotionController::class, 'cancel']);
        Route::post('promotions/{id}/execute', [PromotionController::class, 'execute']);

        Route::get('transfer-requests', [TransferRequestController::class, 'index']);
        Route::post('transfer-requests', [TransferRequestController::class, 'store']);
        Route::get('transfer-requests/{id}', [TransferRequestController::class, 'show']);
        Route::post('transfer-requests/{id}/submit', [TransferRequestController::class, 'submit']);
        Route::post('transfer-requests/{id}/approve', [TransferRequestController::class, 'approve']);
        Route::post('transfer-requests/{id}/reject', [TransferRequestController::class, 'reject']);
        Route::post('transfer-requests/{id}/cancel', [TransferRequestController::class, 'cancel']);
        Route::post('transfer-requests/{id}/execute', [TransferRequestController::class, 'execute']);

        Route::get('employees/{employee}/organization-as-of', [EmployeeOrganizationAsOfController::class, 'show']);
    });
