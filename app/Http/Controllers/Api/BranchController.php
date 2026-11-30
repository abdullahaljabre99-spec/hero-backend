<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Branch;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organization\StoreBranchRequest;
use App\Http\Requests\Organization\UpdateBranchRequest;
use App\Http\Resources\BranchResource;

class BranchController extends Controller
{
    public function index(Company $company)
    {
        $this->authorize('viewAny', Branch::class);

        return BranchResource::collection(
            $company->branches()->paginate()
        );
    }

    public function store(StoreBranchRequest $request, Company $company)
    {
        $this->authorize('create', Branch::class);

        $branch = $company->branches()->create($request->validated());

        return BranchResource::make($branch)->response()->setStatusCode(201);
    }

    public function show(Company $company, Branch $branch)
    {
        $this->authorize('view', $branch);

        return BranchResource::make($branch);
    }

    public function update(UpdateBranchRequest $request, Company $company, Branch $branch)
    {
        $this->authorize('update', $branch);

        $branch->update($request->validated());

        return BranchResource::make($branch->fresh());
    }

    public function destroy(Company $company, Branch $branch)
    {
        $this->authorize('delete', $branch);

        $branch->delete();

        return response()->json(null, 204);
    }
}
