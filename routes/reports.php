<?php

use App\Http\Controllers\Api\Reporting\DashboardController;
use App\Http\Controllers\Api\Reporting\AuditLogController;
use App\Http\Controllers\Api\Reporting\ReportController;
use App\Http\Controllers\Api\Reporting\SearchController;
use App\Http\Middleware\ResolveCompanyContext;
use App\Http\Middleware\ResolveRequestContext;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Phase 15 — Reports, Dashboard, Unified Search
|--------------------------------------------------------------------------
| Loaded from routes/api.php. Read-only. Authorization is performed in each
| FormRequest/controller through ReportAccess (same-company membership plus a
| named permission); the company is always the route company.
*/
Route::middleware(['auth:sanctum', ResolveRequestContext::class, ResolveCompanyContext::class])
    ->prefix('companies/{company}')
    ->group(function () {
        Route::get('audit-logs', [AuditLogController::class, 'index']);
        Route::get('reports', [ReportController::class, 'index']);
        Route::get('reports/{report}', [ReportController::class, 'show'])->name('reports.show');
        Route::get('reports/{report}/export', [ReportController::class, 'export'])->name('reports.export');
        Route::get('dashboard', [DashboardController::class, 'show']);
        Route::get('search', [SearchController::class, 'index']);
    });
