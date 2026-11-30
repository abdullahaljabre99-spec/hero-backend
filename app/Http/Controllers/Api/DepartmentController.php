<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Department;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organization\StoreDepartmentRequest;
use App\Http\Requests\Organization\UpdateDepartmentRequest;
use App\Http\Resources\DepartmentResource;

class DepartmentController extends Controller
{
    public function index(Company $company)
    {
        $this->authorize('viewAny', Department::class);

        return DepartmentResource::collection(
            $company->departments()->paginate()
        );
    }

    public function store(StoreDepartmentRequest $request, Company $company)
    {
        $this->authorize('create', Department::class);

        $department = $company->departments()->create($request->validated());

        return DepartmentResource::make($department)->response()->setStatusCode(201);
    }

    public function show(Company $company, Department $department)
    {
        $this->authorize('view', $department);

        return DepartmentResource::make($department);
    }

    public function update(UpdateDepartmentRequest $request, Company $company, Department $department)
    {
        $this->authorize('update', $department);

        $department->update($request->validated());

        return DepartmentResource::make($department->fresh());
    }

    public function destroy(Company $company, Department $department)
    {
        $this->authorize('delete', $department);

        $department->delete();

        return response()->json(null, 204);
    }
}
