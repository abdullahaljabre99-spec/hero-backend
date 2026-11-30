<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Organization\Models\Section;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organization\StoreSectionRequest;
use App\Http\Requests\Organization\UpdateSectionRequest;
use App\Http\Resources\SectionResource;

class SectionController extends Controller
{
    public function index(Company $company)
    {
        $this->authorize('viewAny', Section::class);

        return SectionResource::collection(
            $company->sections()->paginate()
        );
    }

    public function store(StoreSectionRequest $request, Company $company)
    {
        $this->authorize('create', Section::class);

        $section = $company->sections()->create($request->validated());

        return SectionResource::make($section)->response()->setStatusCode(201);
    }

    public function show(Company $company, Section $section)
    {
        $this->authorize('view', $section);

        return SectionResource::make($section);
    }

    public function update(UpdateSectionRequest $request, Company $company, Section $section)
    {
        $this->authorize('update', $section);

        $section->update($request->validated());

        return SectionResource::make($section->fresh());
    }

    public function destroy(Company $company, Section $section)
    {
        $this->authorize('delete', $section);

        $section->delete();

        return response()->json(null, 204);
    }
}
