<?php

use App\Http\Controllers\Api\Attendance\AttendanceDeviceIngestController;
use App\Http\Controllers\Api\Attendance\AttendanceDeviceIngestTokenController;
use App\Http\Controllers\Api\Attendance\AttendancePrinterController;
use App\Http\Controllers\Api\Attendance\AttendancePrintJobController;
use App\Http\Middleware\AuthenticateAttendanceDevice;
use App\Http\Middleware\ResolveCompanyContext;
use App\Http\Middleware\ResolveRequestContext;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Device push ingestion + punch-receipt printing
|--------------------------------------------------------------------------
| Loaded from routes/api.php. The ingestion route authenticates the DEVICE (per-device token),
| not a user; every other route is user-authenticated, company-scoped and policy-protected.
*/
Route::post('attendance/device-ingest', [AttendanceDeviceIngestController::class, 'store'])
    ->middleware([AuthenticateAttendanceDevice::class, 'throttle:'.config('attendance_printing.ingest.throttle', '240,1')]);

Route::middleware(['auth:sanctum', ResolveRequestContext::class, ResolveCompanyContext::class])
    ->prefix('companies/{company}')
    ->group(function () {
        Route::post('attendance-devices/{device}/ingest-token', [AttendanceDeviceIngestTokenController::class, 'store']);

        Route::get('attendance-printers', [AttendancePrinterController::class, 'index']);
        Route::post('attendance-printers', [AttendancePrinterController::class, 'store']);
        Route::get('attendance-printers/{printer}', [AttendancePrinterController::class, 'show']);
        Route::patch('attendance-printers/{printer}', [AttendancePrinterController::class, 'update']);
        Route::delete('attendance-printers/{printer}', [AttendancePrinterController::class, 'destroy']);

        Route::get('attendance-print-jobs', [AttendancePrintJobController::class, 'index']);
        Route::get('attendance-print-jobs/{printJob}', [AttendancePrintJobController::class, 'show']);
        Route::post('attendance-print-jobs/{printJob}/retry', [AttendancePrintJobController::class, 'retry']);
        Route::post('attendance-print-jobs/{printJob}/cancel', [AttendancePrintJobController::class, 'cancel']);
    });
