<?php

use App\Http\Controllers\Api\SelfService\AnnouncementController;
use App\Http\Controllers\Api\SelfService\AttachmentController;
use App\Http\Controllers\Api\SelfService\AttendanceController;
use App\Http\Controllers\Api\SelfService\DocumentController;
use App\Http\Controllers\Api\SelfService\FinancialRequestController;
use App\Http\Controllers\Api\SelfService\HrServiceAdminController;
use App\Http\Controllers\Api\SelfService\LeaveController;
use App\Http\Controllers\Api\SelfService\NotificationController;
use App\Http\Controllers\Api\SelfService\OvertimeController;
use App\Http\Controllers\Api\SelfService\PayslipController;
use App\Http\Controllers\Api\SelfService\ProfileController;
use App\Http\Controllers\Api\SelfService\ServiceRequestController;
use App\Http\Controllers\Api\SelfService\TeamController;
use App\Http\Middleware\RequireSelfServicePermission as Needs;
use App\Http\Middleware\ResolveCompanyContext;
use App\Http\Middleware\ResolveRequestContext;
use App\Http\Middleware\ResolveSelfServiceContext;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Phase 14 — Employee Self-Service / HR Services (ADR-44..47)
|--------------------------------------------------------------------------
| Loaded from routes/api.php. Self-service routes carry NO company or employee
| id: both come from the authenticated user (ResolveSelfServiceContext), so a
| client can never choose whose data it reads or acts on. Each capability needs
| its own permission.
*/
Route::middleware(['auth:sanctum', ResolveRequestContext::class, ResolveSelfServiceContext::class])
    ->prefix('self-service')
    ->group(function () {
        Route::middleware(Needs::class.':self_service.profile.view')->group(function () {
            Route::get('profile', [ProfileController::class, 'show']);
            Route::get('organization-history', [ProfileController::class, 'organizationHistory']);
        });

        Route::middleware(Needs::class.':self_service.attendance.view')->group(function () {
            Route::get('attendance', [AttendanceController::class, 'dailyResults']);
        });
        Route::post('attendance/punch', [AttendanceController::class, 'storeGeolocationPunch']);
        Route::middleware(Needs::class.':self_service.attendance_corrections.manage')->group(function () {
            Route::get('attendance-corrections', [AttendanceController::class, 'corrections']);
            Route::post('attendance-corrections', [AttendanceController::class, 'storeCorrection']);
        });

        Route::middleware(Needs::class.':self_service.leave.request,self_service.financial_requests.request,self_service.services.request,self_service.attendance_corrections.manage')->group(function () {
            Route::post('attachments', [AttachmentController::class, 'store']);
            Route::get('attachments/{attachment}/download', [AttachmentController::class, 'download']);
        });

        Route::middleware(Needs::class.':self_service.leave.view')->group(function () {
            Route::get('leave-types', [LeaveController::class, 'types']);
            Route::get('leave-balances', [LeaveController::class, 'balances']);
            Route::get('leave-requests', [LeaveController::class, 'index']);
            Route::get('leave-requests/{leaveRequest}', [LeaveController::class, 'show']);
        });
        Route::middleware(Needs::class.':self_service.leave.request')->group(function () {
            Route::post('leave-requests', [LeaveController::class, 'store']);
            Route::post('leave-requests/{leaveRequest}/cancel', [LeaveController::class, 'cancel']);
        });

        Route::middleware(Needs::class.':self_service.overtime.view')->group(function () {
            Route::get('overtime-assignments', [OvertimeController::class, 'assignments']);
            Route::get('overtime-results', [OvertimeController::class, 'results']);
        });

        Route::middleware(Needs::class.':self_service.payslips.view')->group(function () {
            Route::get('payslips', [PayslipController::class, 'index']);
            Route::get('payslips/{record}', [PayslipController::class, 'show']);
        });

        Route::middleware(Needs::class.':self_service.documents.view')->group(function () {
            Route::get('documents', [DocumentController::class, 'documents']);
            Route::get('documents/{document}', [DocumentController::class, 'showDocument']);
            Route::get('contracts', [DocumentController::class, 'contracts']);
        });

        Route::middleware(Needs::class.':self_service.financial_requests.view')->group(function () {
            Route::get('financial-request-types', [FinancialRequestController::class, 'types']);
            Route::get('financial-requests', [FinancialRequestController::class, 'index']);
            Route::get('financial-requests/{financialRequest}', [FinancialRequestController::class, 'show']);
            Route::get('liabilities', [FinancialRequestController::class, 'liabilities']);
        });
        Route::middleware(Needs::class.':self_service.financial_requests.request')->group(function () {
            Route::post('financial-requests', [FinancialRequestController::class, 'store']);
            Route::post('financial-requests/{financialRequest}/submit', [FinancialRequestController::class, 'submit']);
            Route::post('financial-requests/{financialRequest}/cancel', [FinancialRequestController::class, 'cancel']);
        });

        Route::middleware(Needs::class.':self_service.services.request')->group(function () {
            Route::get('services', [ServiceRequestController::class, 'catalog']);
            Route::get('service-requests', [ServiceRequestController::class, 'index']);
            Route::post('service-requests', [ServiceRequestController::class, 'store']);
            Route::get('service-requests/{serviceRequest}', [ServiceRequestController::class, 'show']);
            Route::patch('service-requests/{serviceRequest}', [ServiceRequestController::class, 'update']);
            Route::post('service-requests/{serviceRequest}/submit', [ServiceRequestController::class, 'submit']);
            Route::post('service-requests/{serviceRequest}/cancel', [ServiceRequestController::class, 'cancel']);
        });

        Route::prefix('team')->group(function () {
            Route::middleware(Needs::class.':self_service.team.view')->group(function () {
                Route::get('employees', [TeamController::class, 'employees']);
                Route::get('attendance', [TeamController::class, 'attendance']);
                Route::get('leave-requests', [TeamController::class, 'leaveRequests']);
                Route::get('overtime-assignments', [TeamController::class, 'overtimeAssignments']);
                Route::get('financial-requests', [TeamController::class, 'financialRequests']);
                Route::get('financial-requests/{financialRequest}', [TeamController::class, 'showFinancialRequest']);
            });
            Route::middleware(Needs::class.':self_service.team.view')
                ->middleware(Needs::class.':self_service.financial_requests.request')->group(function () {
                Route::post('financial-requests', [TeamController::class, 'storeFinancialRequest']);
                Route::post('financial-requests/{financialRequest}/submit', [TeamController::class, 'submitFinancialRequest']);
                Route::post('financial-requests/{financialRequest}/cancel', [TeamController::class, 'cancelFinancialRequest']);
            });
            Route::middleware(Needs::class.':self_service.team.leave_decide')->group(function () {
                Route::post('leave-requests/{leaveRequest}/approve', [TeamController::class, 'approveLeave']);
                Route::post('leave-requests/{leaveRequest}/reject', [TeamController::class, 'rejectLeave']);
            });
        });
    });

// Notifications are private to the authenticated recipient, so they do not
// require a role capability or an employee-profile link.
Route::middleware(['auth:sanctum', ResolveRequestContext::class])
    ->prefix('self-service')
    ->group(function () {
        Route::get('notifications', [NotificationController::class, 'index']);
        Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead']);
    });

// Company-level HR administration (policies enforce permission + company ownership).
Route::middleware(['auth:sanctum', ResolveRequestContext::class, ResolveCompanyContext::class])
    ->prefix('companies/{company}')
    ->group(function () {
        Route::get('service-catalog-items', [HrServiceAdminController::class, 'catalogIndex']);
        Route::post('service-catalog-items', [HrServiceAdminController::class, 'catalogStore']);
        Route::patch('service-catalog-items/{item}', [HrServiceAdminController::class, 'catalogUpdate']);

        Route::get('service-requests', [HrServiceAdminController::class, 'requestIndex']);
        Route::get('service-requests/{serviceRequest}', [HrServiceAdminController::class, 'requestShow']);
        Route::post('service-requests/{serviceRequest}/start-review', [HrServiceAdminController::class, 'startReview']);
        Route::post('service-requests/{serviceRequest}/approve', [HrServiceAdminController::class, 'approve']);
        Route::post('service-requests/{serviceRequest}/reject', [HrServiceAdminController::class, 'reject']);
        Route::post('service-requests/{serviceRequest}/return', [HrServiceAdminController::class, 'returnForChanges']);
        Route::post('service-requests/{serviceRequest}/complete', [HrServiceAdminController::class, 'complete']);

        Route::get('announcements', [AnnouncementController::class, 'index']);
        Route::post('announcements', [AnnouncementController::class, 'store']);
        Route::get('announcements/{announcement}', [AnnouncementController::class, 'show']);
    });
