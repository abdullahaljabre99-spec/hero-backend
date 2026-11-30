<?php

namespace App\Http\Controllers\Api\Attendance;

use App\Application\Actions\Attendance\IngestDeviceMovementsAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\IngestDeviceMovementsRequest;

class AttendanceDeviceIngestController extends Controller
{
    public function store(IngestDeviceMovementsRequest $request, IngestDeviceMovementsAction $action)
    {
        $device = $request->attributes->get('attendance_device');

        $summary = $action->execute($device, array_values($request->validated()['movements']));

        return response()->json(['data' => $summary]);
    }
}
