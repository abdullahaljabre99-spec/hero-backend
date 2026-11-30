<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Termination\RecordSettlementEntitlementAction;
use App\Domain\Company\Models\Company;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Services\SettlementEntitlementService;
use App\Http\Controllers\Api\Concerns\RendersTerminationErrors;
use App\Http\Controllers\Controller;
use App\Http\Requests\Termination\RecordSettlementEntitlementRequest;
use Illuminate\Http\JsonResponse;

class SettlementEntitlementController extends Controller
{
    use RendersTerminationErrors;

    public function index(Company $company, int $caseId, SettlementEntitlementService $entitlements): JsonResponse
    {
        $case = TerminationCase::forCompany($company->id)->findOrFail($caseId);
        $this->authorize('view', $case);

        $settlement = FinalSettlement::withoutGlobalScopes()->where('company_id', $company->id)->where('termination_case_id', $case->id)->first();

        return response()->json(['data' => [
            'required' => $entitlements->requiredCodes($company->id),
            'entitlements' => $settlement === null ? [] : $entitlements->states($settlement),
            'blockers' => $settlement === null ? [] : $entitlements->blockers($settlement),
        ]]);
    }

    public function update(RecordSettlementEntitlementRequest $request, Company $company, int $caseId, string $code, RecordSettlementEntitlementAction $action): JsonResponse
    {
        $case = TerminationCase::forCompany($company->id)->findOrFail($caseId);
        $this->authorize('determine', $case);

        try {
            $decision = $action->execute($case, $code, $request->validated('outcome'), $request->validated('reason'), $request->user()->id);
        } catch (TerminationException $e) {
            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], $e->status);
        }

        return response()->json(['data' => $decision->only(['code', 'outcome', 'reason', 'decided_by_user_id', 'decided_at'])]);
    }
}
