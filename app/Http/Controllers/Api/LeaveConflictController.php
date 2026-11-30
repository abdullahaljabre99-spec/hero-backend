<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Leave\ResolveLeaveConflictAction;
use App\Domain\Leave\Models\LeaveConflict;
use App\Http\Controllers\Controller;
use App\Http\Requests\Leave\ResolveLeaveConflictRequest;
use App\Http\Resources\LeaveConflictResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaveConflictController extends Controller
{
    public function index(Request $request, int $company): JsonResponse
    {
        $this->authorize('viewAny', LeaveConflict::class);

        $conflicts = LeaveConflict::forCompany($company)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('employee_id'), fn ($q) => $q->where('employee_id', $request->integer('employee_id')))
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 25));

        return LeaveConflictResource::collection($conflicts)->response();
    }

    public function resolve(ResolveLeaveConflictRequest $request, int $company, int $conflict, ResolveLeaveConflictAction $action): JsonResponse
    {
        $model = LeaveConflict::forCompany($company)->findOrFail($conflict);
        $this->authorize('resolve', $model);

        $updated = $action->execute($company, $conflict, $request->user()->id, $request->validated()['resolution_note']);

        return (new LeaveConflictResource($updated))->response();
    }
}
