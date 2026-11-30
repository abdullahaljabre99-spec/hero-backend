<?php

namespace App\Http\Controllers\Api;

use App\Application\Services\Attendance\AttendanceBranchScopeResolver;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\StoreAttendanceDeviceRequest;
use App\Http\Requests\Attendance\UpdateAttendanceDeviceRequest;
use App\Http\Resources\AttendanceDeviceResource;
use App\Jobs\SyncAttendanceDeviceJob;
use Illuminate\Http\Request;

class AttendanceDeviceController extends Controller
{
    public function index(Request $request, Company $company, AttendanceBranchScopeResolver $scopeResolver)
    {
        $this->authorize('viewAny', AttendanceDevice::class);

        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', 'string', 'in:active,inactive,stopped,needs_review'],
            'device_type' => ['sometimes', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $query = AttendanceDevice::query();
        $scopeResolver->constrain(
            $query,
            $request->user(),
            (int) $company->id,
            ['attendance.devices.view', 'attendance.devices.manage'],
        );

        if (! empty($filters['search'])) {
            $search = $filters['search'];
            $query->where(function ($query) use ($search): void {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('location', 'like', "%{$search}%");
            });
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['device_type'])) {
            $query->where('device_type', $filters['device_type']);
        }

        return AttendanceDeviceResource::collection(
            $query->orderBy('name')->paginate($filters['per_page'] ?? 15)->withQueryString()
        );
    }

    public function store(StoreAttendanceDeviceRequest $request, Company $company, AttendanceBranchScopeResolver $scopeResolver)
    {
        $this->authorize('create', AttendanceDevice::class);
        $scopeResolver->authorizeBranch(
            $request->user(),
            (int) $company->id,
            isset($request->validated()['branch_id']) ? (int) $request->validated()['branch_id'] : null,
            ['attendance.devices.manage'],
        );

        $device = AttendanceDevice::create(array_merge($request->validated(), [
            'company_id' => $company->id,
            'added_at' => now(),
        ]));

        return AttendanceDeviceResource::make($device)->response()->setStatusCode(201);
    }

    public function show(
        Company $company,
        int $device,
        Request $request,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $device = $this->findDeviceInScope(
            $request->user(),
            $company,
            $device,
            ['attendance.devices.view', 'attendance.devices.manage'],
            $scopeResolver,
        );
        $this->authorize('view', $device);

        return AttendanceDeviceResource::make($device);
    }

    public function update(
        UpdateAttendanceDeviceRequest $request,
        Company $company,
        int $device,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $device = $this->findDeviceInScope(
            $request->user(),
            $company,
            $device,
            ['attendance.devices.manage'],
            $scopeResolver,
        );
        $this->authorize('update', $device);

        $data = $request->validated();
        if (array_key_exists('branch_id', $data)) {
            $scopeResolver->authorizeBranch(
                $request->user(),
                (int) $company->id,
                $data['branch_id'] !== null ? (int) $data['branch_id'] : null,
                ['attendance.devices.manage'],
            );
        }

        $device->update($data);

        return AttendanceDeviceResource::make($device->fresh());
    }

    public function destroy(
        Company $company,
        int $device,
        Request $request,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $device = $this->findDeviceInScope(
            $request->user(),
            $company,
            $device,
            ['attendance.devices.manage'],
            $scopeResolver,
        );
        $this->authorize('delete', $device);

        $device->delete();

        return response()->noContent();
    }

    /**
     * Dispatches the background sync job (docs/CLAUDE.md §48) rather
     * than syncing inline — device sync must not block the HTTP
     * request.
     */
    public function sync(
        Company $company,
        int $device,
        Request $request,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $device = $this->findDeviceInScope(
            $request->user(),
            $company,
            $device,
            ['attendance.devices.manage'],
            $scopeResolver,
        );
        $this->authorize('update', $device);

        SyncAttendanceDeviceJob::dispatch($device->id);

        return response()->json(['message' => 'Sync dispatched.'], 202);
    }

    private function findDeviceInScope(
        User $user,
        Company $company,
        int $deviceId,
        array $permissions,
        AttendanceBranchScopeResolver $scopeResolver,
    ): AttendanceDevice {
        $scope = $scopeResolver->resolve($user, (int) $company->id, $permissions);
        abort_unless($scope !== null, 403);

        return $scope->applyTo(AttendanceDevice::query())
            ->whereKey($deviceId)
            ->firstOrFail();
    }
}
