<?php

namespace App\Http\Controllers\Api\Reporting;

use App\Application\Queries\Reporting\UnifiedSearchService;
use App\Domain\Company\Models\Company;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reporting\SearchRequest;
use App\Http\Resources\SearchResource;

class SearchController extends Controller
{
    public function index(SearchRequest $request, Company $company, UnifiedSearchService $search): SearchResource
    {
        $data = $request->validated();
        $entities = $data['entities'] ?? UnifiedSearchService::ENTITIES;

        return new SearchResource($search->search($request->user(), $company->id, $data['q'], array_values($entities), (int) ($data['limit'] ?? 10)));
    }
}
