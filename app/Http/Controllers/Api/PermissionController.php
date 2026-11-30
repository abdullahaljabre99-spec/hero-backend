<?php

namespace App\Http\Controllers\Api;

use App\Domain\Identity\Models\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Identity\StorePermissionRequest;
use App\Http\Requests\Identity\UpdatePermissionRequest;
use App\Http\Resources\PermissionResource;

class PermissionController extends Controller
{
    public function index()
    {
        $this->authorize('viewAny', Permission::class);

        return PermissionResource::collection(Permission::query()->paginate());
    }

    public function store(StorePermissionRequest $request)
    {
        $this->authorize('create', Permission::class);

        $permission = Permission::query()->create($request->validated());

        return PermissionResource::make($permission)->response()->setStatusCode(201);
    }

    public function show(Permission $permission)
    {
        $this->authorize('view', $permission);

        return PermissionResource::make($permission);
    }

    public function update(UpdatePermissionRequest $request, Permission $permission)
    {
        $this->authorize('update', $permission);

        $permission->update($request->validated());

        return PermissionResource::make($permission->fresh());
    }

    public function destroy(Permission $permission)
    {
        $this->authorize('delete', $permission);

        $permission->delete();

        return response()->json(null, 204);
    }
}
