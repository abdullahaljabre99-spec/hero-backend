<?php

namespace App\Http\Controllers\Api;

use App\Domain\Leave\Models\LeaveType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Leave\StoreLeaveTypeRequest;
use App\Http\Requests\Leave\UpdateLeaveTypeRequest;
use App\Http\Resources\LeaveTypeResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveTypeController extends Controller
{
    public function index(Request $request, int $company): JsonResponse
    {
        $this->authorize('viewAny', LeaveType::class);

        $types = LeaveType::forCompany($company)
            ->when($request->boolean('active_only'), fn ($q) => $q->where('status', 'active'))
            ->orderBy('name')
            ->paginate(min(max($request->integer('per_page', 25), 1), 100));

        return LeaveTypeResource::collection($types)->response();
    }

    public function store(StoreLeaveTypeRequest $request, int $company): JsonResponse
    {
        $this->authorize('create', LeaveType::class);

        $leaveType = LeaveType::create(array_merge($request->validated(), ['company_id' => $company]));

        return (new LeaveTypeResource($leaveType))->response()->setStatusCode(201);
    }

    public function show(int $company, int $leaveType): JsonResponse
    {
        $model = LeaveType::forCompany($company)->findOrFail($leaveType);
        $this->authorize('view', $model);

        return (new LeaveTypeResource($model))->response();
    }

    public function update(UpdateLeaveTypeRequest $request, int $company, int $leaveType): JsonResponse
    {
        $model = LeaveType::forCompany($company)->findOrFail($leaveType);
        $this->authorize('update', $model);

        $model->update($request->validated());

        return (new LeaveTypeResource($model->fresh()))->response();
    }

    public function destroy(int $company, int $leaveType): JsonResponse
    {
        $model = LeaveType::forCompany($company)->findOrFail($leaveType);
        $this->authorize('delete', $model);

        // Deactivate rather than hard-delete where in use is the documented
        // reference-table lifecycle (ADR-6) — soft delete via the model's
        // SoftDeletes trait already satisfies "must remain resolvable by
        // historical rows" without extra logic here.
        $model->delete();

        return response()->json(['message' => 'Leave type deactivated.']);
    }
}
