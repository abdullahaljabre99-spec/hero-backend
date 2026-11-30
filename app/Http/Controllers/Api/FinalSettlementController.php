<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Termination\CalculateFinalSettlementAction;
use App\Application\Actions\Termination\RecordSettlementPaymentAction;
use App\Application\Actions\Termination\TransitionFinalSettlementAction;
use App\Domain\Company\Models\Company;
use App\Domain\Termination\Enums\FinalSettlementStatus;
use App\Domain\Termination\Exceptions\TerminationException;
use App\Domain\Termination\Models\FinalSettlement;
use App\Domain\Termination\Models\TerminationCase;
use App\Domain\Termination\Models\TerminationPayrollImpact;
use App\Http\Controllers\Api\Concerns\RendersTerminationErrors;
use App\Http\Controllers\Controller;
use App\Http\Requests\Termination\CalculateFinalSettlementRequest;
use App\Http\Requests\Termination\OptionalReasonRequest;
use App\Http\Requests\Termination\ReasonedDecisionRequest;
use App\Http\Requests\Termination\RecordSettlementPaymentRequest;
use App\Http\Resources\FinalSettlementLineResource;
use App\Http\Resources\FinalSettlementResource;
use App\Policies\TerminationCasePolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinalSettlementController extends Controller
{
    use RendersTerminationErrors;

    public function show(Company $company, int $caseId): JsonResponse
    {
        [$case, $settlement] = $this->load($company, $caseId, requireSettlement: true);
        $this->authorize('view', $case);

        $impacts = TerminationPayrollImpact::forCompany($company->id)->where('termination_case_id', $case->id)->get(['id', 'payroll_period_id', 'affected_from', 'affected_to', 'affected_days', 'period_days', 'amount', 'currency', 'explanation']);

        return response()->json([
            'data' => (new FinalSettlementResource($settlement->load('currentLines')))->resolve(),
            'payroll_impacts' => $impacts,
        ]);
    }

    /** Full calculation history: every version's lines are kept. */
    public function history(Company $company, int $caseId): JsonResponse
    {
        [$case, $settlement] = $this->load($company, $caseId, requireSettlement: true);
        $this->authorize('view', $case);

        return FinalSettlementLineResource::collection($settlement->lines()->get())->response();
    }

    public function calculate(CalculateFinalSettlementRequest $request, Company $company, int $caseId, CalculateFinalSettlementAction $action): JsonResponse
    {
        [$case] = $this->load($company, $caseId);
        $this->authorize('update', $case);

        // Free-form amounts are a separate, more sensitive permission than running the calculation.
        if (! empty($request->validated('manual_lines'))) {
            $this->authorize('manualAmounts', $case);
        }

        try {
            $settlement = $action->execute($case, $request->validated(), $request->user()->id);
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new FinalSettlementResource($settlement->load('currentLines')))->response();
    }

    public function submitForReview(OptionalReasonRequest $request, Company $company, int $caseId, TransitionFinalSettlementAction $action): JsonResponse
    {
        return $this->step($request, $company, $caseId, $action, FinalSettlementStatus::HrReview, $request->validated('reason'));
    }

    public function hrApprove(OptionalReasonRequest $request, Company $company, int $caseId, TransitionFinalSettlementAction $action): JsonResponse
    {
        return $this->step($request, $company, $caseId, $action, FinalSettlementStatus::FinanceReview, $request->validated('reason'));
    }

    public function financeApprove(OptionalReasonRequest $request, Company $company, int $caseId, TransitionFinalSettlementAction $action): JsonResponse
    {
        return $this->step($request, $company, $caseId, $action, FinalSettlementStatus::ManagementReview, $request->validated('reason'));
    }

    public function managementApprove(OptionalReasonRequest $request, Company $company, int $caseId, TransitionFinalSettlementAction $action): JsonResponse
    {
        return $this->step($request, $company, $caseId, $action, FinalSettlementStatus::Approved, $request->validated('reason'));
    }

    public function returnForRecalculation(ReasonedDecisionRequest $request, Company $company, int $caseId, TransitionFinalSettlementAction $action): JsonResponse
    {
        return $this->step($request, $company, $caseId, $action, FinalSettlementStatus::Calculated, $request->validated('reason'));
    }

    public function reject(ReasonedDecisionRequest $request, Company $company, int $caseId, TransitionFinalSettlementAction $action): JsonResponse
    {
        return $this->step($request, $company, $caseId, $action, FinalSettlementStatus::Rejected, $request->validated('reason'));
    }

    public function pay(RecordSettlementPaymentRequest $request, Company $company, int $caseId, RecordSettlementPaymentAction $action): JsonResponse
    {
        [$case, $settlement] = $this->load($company, $caseId, requireSettlement: true);
        $this->authorize('payment', $case);

        try {
            $settlement = $action->execute($settlement, $request->validated('payment_reference'), $request->user()->id);
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new FinalSettlementResource($settlement))->response();
    }

    private function step(Request $request, Company $company, int $caseId, TransitionFinalSettlementAction $action, FinalSettlementStatus $target, ?string $reason): JsonResponse
    {
        [$case, $settlement] = $this->load($company, $caseId, requireSettlement: true);

        if (! app(TerminationCasePolicy::class)->settlementStep($request->user(), $case, $settlement, $target)) {
            abort(403);
        }

        try {
            $settlement = $action->execute($settlement, $target, $request->user()->id, $reason);
        } catch (TerminationException $e) {
            return $this->terminationError($e);
        }

        return (new FinalSettlementResource($settlement))->response();
    }

    /** @return array{0: TerminationCase, 1: ?FinalSettlement} */
    private function load(Company $company, int $caseId, bool $requireSettlement = false): array
    {
        $case = TerminationCase::forCompany($company->id)->findOrFail($caseId);
        $settlement = FinalSettlement::forCompany($company->id)->where('termination_case_id', $case->id)->first();

        if ($requireSettlement && $settlement === null) {
            abort(404, TerminationException::settlementMissing()->getMessage());
        }

        return [$case, $settlement];
    }
}
