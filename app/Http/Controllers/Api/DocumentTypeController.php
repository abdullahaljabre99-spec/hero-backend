<?php

namespace App\Http\Controllers\Api;

use App\Domain\Company\Models\Company;
use App\Domain\Lifecycle\Models\DocumentType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Lifecycle\StoreDocumentTypeRequest;
use App\Http\Requests\Lifecycle\UpdateDocumentTypeRequest;
use App\Http\Resources\DocumentTypeResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Company-configurable document catalogue. Deactivate via is_active; never hard-deleted. */
class DocumentTypeController extends Controller
{
    public function index(Request $request, Company $company): JsonResponse
    {
        $this->authorize('viewAny', [DocumentType::class, $company]);

        $query = DocumentType::forCompany($company->id);

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        return DocumentTypeResource::collection($query->orderBy('code')->paginate($request->integer('per_page', 50)))->response();
    }

    public function store(StoreDocumentTypeRequest $request, Company $company): JsonResponse
    {
        $this->authorize('create', [DocumentType::class, $company]);

        $type = DocumentType::create($request->validated() + ['company_id' => $company->id])->fresh();

        return (new DocumentTypeResource($type))->response()->setStatusCode(201);
    }

    public function update(UpdateDocumentTypeRequest $request, Company $company, int $documentType): JsonResponse
    {
        $type = DocumentType::forCompany($company->id)->findOrFail($documentType);
        $this->authorize('update', $type);

        $type->update($request->validated());

        return (new DocumentTypeResource($type->fresh()))->response();
    }
}
