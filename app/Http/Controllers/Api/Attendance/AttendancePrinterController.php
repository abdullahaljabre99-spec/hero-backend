<?php

namespace App\Http\Controllers\Api\Attendance;

use App\Application\Services\Attendance\AttendanceBranchScope;
use App\Application\Services\Attendance\AttendanceBranchScopeResolver;
use App\Application\Services\Audit\AuditLogger;
use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Attendance\Printing\Models\AttendancePrinter;
use App\Domain\Company\Models\Company;
use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\StoreAttendancePrinterRequest;
use App\Http\Requests\Attendance\UpdateAttendancePrinterRequest;
use App\Http\Resources\AttendancePrinterResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AttendancePrinterController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Company $company, Request $request, AttendanceBranchScopeResolver $scopeResolver)
    {
        $this->authorize('viewAny', [AttendancePrinter::class, $company]);

        $scope = $scopeResolver->resolve(
            $request->user(),
            (int) $company->id,
            ['attendance.printers.view', 'attendance.printers.manage'],
        );
        abort_unless($scope !== null, 403);

        $query = $scope->applyTo(AttendancePrinter::query());
        $this->constrainPrinterDevice($query, $scope);

        return AttendancePrinterResource::collection(
            $query->orderBy('id')->paginate()
        );
    }

    public function store(
        StoreAttendancePrinterRequest $request,
        Company $company,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $this->authorize('create', [AttendancePrinter::class, $company]);

        $data = $request->validated();
        $scope = $scopeResolver->resolve($request->user(), (int) $company->id, ['attendance.printers.manage']);
        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;
        abort_unless($scope?->allowsBranch($branchId) ?? false, 403);
        abort_unless(! ($data['is_default'] ?? false) || $scope->isCompanyWide(), 403);
        $this->assertDeviceInScope($scope, $company, $data['device_id'] ?? null);

        $printer = DB::transaction(function () use ($company, $data) {
            $printer = AttendancePrinter::create(array_merge($data, ['company_id' => $company->id]));
            $this->enforceSingleDefault($printer);
            $this->audit->record('attendance.printer.created', 'attendance_printer', $printer->id, $company->id, null, $this->auditShape($printer));

            return $printer;
        });

        return AttendancePrinterResource::make($printer)->response()->setStatusCode(201);
    }

    public function show(
        Company $company,
        int $printer,
        Request $request,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $printer = $this->findPrinterInScope(
            $request->user(),
            $company,
            $printer,
            ['attendance.printers.view', 'attendance.printers.manage'],
            $scopeResolver,
        );
        $this->authorize('view', $printer);

        return AttendancePrinterResource::make($printer);
    }

    public function update(
        UpdateAttendancePrinterRequest $request,
        Company $company,
        int $printer,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $printer = $this->findPrinterInScope(
            $request->user(),
            $company,
            $printer,
            ['attendance.printers.manage'],
            $scopeResolver,
        );
        $this->authorize('update', $printer);

        $data = $request->validated();
        $scope = $scopeResolver->resolve($request->user(), (int) $company->id, ['attendance.printers.manage']);
        abort_unless($scope !== null, 403);
        abort_unless(! (($data['is_default'] ?? false) && ! $scope->isCompanyWide()), 403);
        $branchId = array_key_exists('branch_id', $data)
            ? ($data['branch_id'] !== null ? (int) $data['branch_id'] : null)
            : ($printer->branch_id !== null ? (int) $printer->branch_id : null);
        abort_unless($scope->allowsBranch($branchId), 403);
        $this->assertDeviceInScope(
            $scope,
            $company,
            array_key_exists('device_id', $data) ? $data['device_id'] : $printer->device_id,
        );

        DB::transaction(function () use ($company, $printer, $data) {
            $old = $this->auditShape($printer);
            $printer->update($data);
            if (array_key_exists('is_default', $data)) {
                $this->enforceSingleDefault($printer);
            }
            $this->audit->record('attendance.printer.updated', 'attendance_printer', $printer->id, $company->id, $old, $this->auditShape($printer->refresh()));
        });

        return AttendancePrinterResource::make($printer->refresh());
    }

    public function destroy(
        Company $company,
        int $printer,
        Request $request,
        AttendanceBranchScopeResolver $scopeResolver,
    ) {
        $printer = $this->findPrinterInScope(
            $request->user(),
            $company,
            $printer,
            ['attendance.printers.manage'],
            $scopeResolver,
        );
        $this->authorize('delete', $printer);

        DB::transaction(function () use ($company, $printer) {
            $old = $this->auditShape($printer);
            $printer->delete();
            $this->audit->record('attendance.printer.deleted', 'attendance_printer', $printer->id, $company->id, $old, null);
        });

        return response()->noContent();
    }

    private function enforceSingleDefault(AttendancePrinter $printer): void
    {
        if ($printer->is_default) {
            AttendancePrinter::where('company_id', $printer->company_id)
                ->where('id', '!=', $printer->id)
                ->where('is_default', true)
                ->update(['is_default' => false]);
        }
    }

    private function findPrinterInScope(
        User $user,
        Company $company,
        int $printerId,
        array $permissions,
        AttendanceBranchScopeResolver $scopeResolver,
    ): AttendancePrinter {
        $scope = $scopeResolver->resolve($user, (int) $company->id, $permissions);
        abort_unless($scope !== null, 403);

        $query = $scope->applyTo(AttendancePrinter::query());
        $this->constrainPrinterDevice($query, $scope);

        return $query->whereKey($printerId)->firstOrFail();
    }

    private function constrainPrinterDevice(Builder $query, AttendanceBranchScope $scope): void
    {
        if ($scope->isCompanyWide()) {
            return;
        }

        $query->where(function (Builder $query) use ($scope): void {
            $query->whereNull('device_id')
                ->orWhereHas('device', fn (Builder $deviceQuery) => $scope->applyTo(
                    $deviceQuery->withTrashed(),
                    'attendance_devices.branch_id',
                    'attendance_devices.company_id',
                ));
        });
    }

    private function assertDeviceInScope(AttendanceBranchScope $scope, Company $company, mixed $deviceId): void
    {
        if ($deviceId === null) {
            return;
        }

        $scope->applyTo(AttendanceDevice::query())->where('attendance_devices.company_id', $company->id)
            ->whereKey((int) $deviceId)
            ->firstOrFail();
    }

    /** Connection details are deliberately left out of the audit trail. */
    private function auditShape(AttendancePrinter $printer): array
    {
        return $printer->only(['name', 'code', 'driver', 'status', 'is_default', 'branch_id', 'device_id']);
    }
}
