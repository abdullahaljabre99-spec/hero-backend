<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Job;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organization\StoreJobRequest;
use App\Http\Requests\Organization\UpdateJobRequest;
use App\Http\Resources\JobResource;

class JobController extends Controller
{
    public function index(Company $company)
    {
        $this->authorize('viewAny', Job::class);

        return JobResource::collection(
            $company->jobs()->paginate()
        );
    }

    public function store(StoreJobRequest $request, Company $company)
    {
        $this->authorize('create', Job::class);

        $job = $company->jobs()->create($request->validated());

        return JobResource::make($job)->response()->setStatusCode(201);
    }

    public function show(Company $company, Job $job)
    {
        $this->authorize('view', $job);

        return JobResource::make($job);
    }

    public function update(UpdateJobRequest $request, Company $company, Job $job)
    {
        $this->authorize('update', $job);

        $job->update($request->validated());

        return JobResource::make($job->fresh());
    }

    public function destroy(Company $company, Job $job)
    {
        $this->authorize('delete', $job);

        $job->delete();

        return response()->json(null, 204);
    }
}
