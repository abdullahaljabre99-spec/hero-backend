<?php

namespace App\Http\Controllers\Api\Attendance;

use App\Application\Actions\Attendance\IssueDeviceIngestTokenAction;
use App\Application\Services\Attendance\AttendanceBranchScopeResolver;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Company\Models\Company;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AttendanceDeviceIngestTokenController extends Controller
{
    public function store(
        Company $company,
        int $device,
        Request $request,
        IssueDeviceIngestTokenAction $action,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $user = $request->user();
        abort_unless($user !== null, 401);
        $scope = $scopeResolver->resolve($user, (int) $company->id, ['attendance.devices.ingest_token']);
        abort_unless($scope !== null, 403);
        $device = $scope->applyTo(AttendanceDevice::query())->whereKey($device)->firstOrFail();

        Gate::authorize('attendance.devices.issue_ingest_token', $device);

        $token = $action->execute($device);

        // The only time the plain token is ever visible.
        return response()->json(['data' => [
            'device_id' => $device->id,
            'token' => $token,
            'note' => 'Store this token now; it cannot be shown again. Rotating it invalidates the previous one.',
        ]], 201);
    }
}
