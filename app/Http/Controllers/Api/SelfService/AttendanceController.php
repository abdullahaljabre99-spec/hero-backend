<?php

namespace App\Http\Controllers\Api\SelfService;

use App\Application\Actions\Attendance\RecordRawMovementAction;
use App\Application\Actions\Attendance\RequestAttendanceCorrectionAction;
use App\Application\Queries\SelfService\OwnRecordQuery;
use App\Domain\Attendance\Models\AttendanceCorrectionRequest;
use App\Domain\Attendance\Models\AttendanceDailyResult;
use App\Domain\Attendance\Models\AttendanceRawMovement;
use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Branch;
use App\Http\Controllers\Api\SelfService\Concerns\ResolvesSelfService;
use App\Http\Controllers\Controller;
use App\Http\Requests\SelfService\StoreOwnAttendanceCorrectionRequest;
use App\Http\Resources\AttendanceCorrectionRequestResource;
use App\Http\Resources\AttendanceDailyResultResource;
use App\Http\Resources\AttendanceRawMovementResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceController extends Controller
{
    use ResolvesSelfService;

    /** Calculated daily results only; the raw device movements are not exposed here. */
    public function dailyResults(Request $request, OwnRecordQuery $own): JsonResponse
    {
        $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);

        $rows = $own->for(AttendanceDailyResult::class, $this->ctx())
            ->when($request->filled('from'), fn ($q) => $q->whereDate('date', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('date', '<=', $request->date('to')))
            ->orderByDesc('date')
            ->paginate($this->perPage());

        return AttendanceDailyResultResource::collection($rows)->response();
    }

    public function corrections(OwnRecordQuery $own): JsonResponse
    {
        $rows = $own->for(AttendanceCorrectionRequest::class, $this->ctx())
            ->orderByDesc('id')->paginate($this->perPage());

        return AttendanceCorrectionRequestResource::collection($rows)->response();
    }

    /**
     * Submits a correction for the caller's OWN attendance. It enters the
     * existing correction workflow (submitted -> approve -> apply); the employee
     * can never edit attendance directly nor decide their own correction.
     */
    public function storeCorrection(StoreOwnAttendanceCorrectionRequest $request, RequestAttendanceCorrectionAction $action): JsonResponse
    {
        $data = $request->safe()->only(['date', 'correction_type', 'target_movement_id', 'new_time', 'reason', 'notes']);

        $correction = $action->execute($this->ctx()->employee, $data, $this->ctx()->userId);

        return AttendanceCorrectionRequestResource::make($correction)->response()->setStatusCode(201);
    }

    public function storeGeolocationPunch(Request $request, RecordRawMovementAction $record): JsonResponse
    {
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'accuracy' => ['required', 'numeric', 'gt:0', 'max:1000'],
            'movement_type' => ['required', 'in:in,out'],
            'external_event_id' => ['required', 'uuid'],
        ]);
        $context = $this->ctx();
        $employee = $context->employee;
        abort_if($employee->branch_id === null, 422, 'لا يوجد فرع مرتبط بملفك الوظيفي.');

        $branch = Branch::query()
            ->where('company_id', $context->companyId)
            ->whereKey($employee->branch_id)
            ->first();
        abort_if($branch === null || $branch->status !== 'active', 422, 'الفرع المرتبط بملفك غير نشط أو غير متاح.');
        abort_if(
            $branch->geofence_latitude === null || $branch->geofence_longitude === null,
            422,
            'لم يُضبط مركز نطاق الموقع لهذا الفرع بعد.',
        );

        $distance = $this->distanceInMeters(
            (float) $data['latitude'],
            (float) $data['longitude'],
            (float) $branch->geofence_latitude,
            (float) $branch->geofence_longitude,
        );
        $radius = (int) $branch->geofence_radius_meters;
        $accuracy = (float) $data['accuracy'];
        abort_if(
            $accuracy > $radius || $distance + $accuracy > $radius,
            422,
            'الموقع خارج النطاق أو دقته غير كافية. اقترب من مركز الفرع وحاول مجددًا.',
        );

        $externalEventId = 'geo-'.$context->userId.'-'.$data['external_event_id'];
        $existing = AttendanceRawMovement::query()
            ->where('company_id', $context->companyId)
            ->where('source', 'geolocation')
            ->where('external_event_id', $externalEventId)
            ->first();
        if ($existing !== null) {
            return AttendanceRawMovementResource::make($existing)->response();
        }

        $company = Company::query()->findOrFail($context->companyId);
        $movement = $record->execute($company, [
            'employee_id' => $employee->id,
            'employee_number' => $employee->employee_number,
            'branch_id' => $branch->id,
            'occurred_at' => now(),
            'movement_type' => $data['movement_type'],
            'source' => 'geolocation',
            'external_event_id' => $externalEventId,
            'raw_payload' => [
                'verification_method' => 'geolocation',
                'geofence_distance_meters' => round($distance, 1),
                'gps_accuracy_meters' => round($accuracy, 1),
            ],
        ]);

        return AttendanceRawMovementResource::make($movement)->response()->setStatusCode(201);
    }

    private function distanceInMeters(float $latitude, float $longitude, float $centerLatitude, float $centerLongitude): float
    {
        $earthRadius = 6371000;
        $latitudeDelta = deg2rad($centerLatitude - $latitude);
        $longitudeDelta = deg2rad($centerLongitude - $longitude);
        $a = sin($latitudeDelta / 2) ** 2
            + cos(deg2rad($latitude)) * cos(deg2rad($centerLatitude))
            * sin($longitudeDelta / 2) ** 2;
        $a = min(1.0, max(0.0, $a));

        return $earthRadius * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}
