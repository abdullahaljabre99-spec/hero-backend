<?php

namespace App\Http\Controllers\Api\SelfService;

use App\Application\Queries\SelfService\OwnRecordQuery;
use App\Domain\Lifecycle\Models\Contract;
use App\Domain\Lifecycle\Models\EmployeeDocument;
use App\Http\Controllers\Api\SelfService\Concerns\ResolvesSelfService;
use App\Http\Controllers\Controller;
use App\Http\Resources\ContractResource;
use App\Http\Resources\EmployeeDocumentResource;
use Illuminate\Http\JsonResponse;

/** Read-only view of the caller's own documents and contracts (history preserved, nothing editable). */
class DocumentController extends Controller
{
    use ResolvesSelfService;

    public function documents(OwnRecordQuery $own): JsonResponse
    {
        return EmployeeDocumentResource::collection(
            $own->for(EmployeeDocument::class, $this->ctx())->orderByDesc('id')->paginate($this->perPage())
        )->response();
    }

    public function showDocument(int $document, OwnRecordQuery $own): JsonResponse
    {
        return (new EmployeeDocumentResource($own->for(EmployeeDocument::class, $this->ctx())->findOrFail($document)))->response();
    }

    public function contracts(OwnRecordQuery $own): JsonResponse
    {
        return ContractResource::collection(
            $own->for(Contract::class, $this->ctx())->orderByDesc('start_date')->paginate($this->perPage())
        )->response();
    }
}
