<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Termination\AssignClearanceResponsibleAction;
use App\Application\Actions\Termination\ResolveClearanceItemAction;
use App\Domain\Company\Models\Company;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\ClearanceItem;
use App\Domain\Termination\Models\TerminationCase;
use App\Http\Controllers\Api\Concerns\RendersTerminationErrors;
use App\Http\Controllers\Controller;
use App\Http\Requests\Termination\AssignClearanceResponsibleRequest;
use App\Http\Requests\Termination\ResolveClearanceItemRequest;
use App\Http\Resources\ClearanceItemResource;
use Illuminate\Http\JsonResponse;

class ClearanceItemController extends Controller
{
    use RendersTerminationErrors;

    public function index(Company $company, int $caseId): JsonResponse
    {
        $case = TerminationCase::forCompany($company->id)->findOrFail($caseId);
        $this->authorize('view', $case);

        return ClearanceItemResource::collection($case->clearanceItems()->get())->response();
    }

    public function resolve(ResolveClearanceItemRequest $request, Company $company, int $itemId, ResolveClearanceItemAction $action): JsonResponse
    {
        $item = ClearanceItem::forCompany($company->id)->findOrFail($itemId);
        $this->authorize('clearance', $item);

        try {
            $item = $action->execute($item, $request->validated(), $request->user()->id);
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new ClearanceItemResource($item))->response();
    }

    public function assign(AssignClearanceResponsibleRequest $request, Company $company, int $itemId, AssignClearanceResponsibleAction $action): JsonResponse
    {
        $item = ClearanceItem::forCompany($company->id)->findOrFail($itemId);
        $this->authorize('clearance', $item);

        try {
            $item = $action->execute($item, $request->validated('responsible_user_id'), $request->user()->id);
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new ClearanceItemResource($item))->response();
    }
}
