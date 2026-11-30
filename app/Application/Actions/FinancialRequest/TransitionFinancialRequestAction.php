<?php

namespace App\Application\Actions\FinancialRequest;

use App\Domain\FinancialRequest\Enums\FinancialRequestStatus;
use App\Domain\FinancialRequest\Exceptions\FinancialRequestException;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Services\FinancialRequestEligibilityService;
use Illuminate\Support\Facades\DB;

/**
 * docs/WORKFLOWS.md §12. The side-effect-free steps of the documented
 * flow (submit / HR review / forward / approve / reject / cancel) as
 * direct, row-locked status transitions — ADR-32, same reasoning as
 * ADR-19/29 (no ApproverResolver). Disbursement and repayment-plan
 * creation have real side effects and live in their own actions.
 */
class TransitionFinancialRequestAction
{
    public function __construct(
        private readonly FinancialRequestEligibilityService $eligibility,
    ) {}

    /** @throws FinancialRequestException */
    public function submit(FinancialRequest $request): FinancialRequest
    {
        return $this->transition($request, FinancialRequestStatus::Submitted, function (FinancialRequest $locked) {
            $reasons = $this->eligibility->check($locked->employee, (string) $locked->amount, $locked, $locked->currency);
            if ($reasons !== []) {
                throw FinancialRequestException::ineligible($reasons);
            }
        });
    }

    public function review(FinancialRequest $request, int $reviewedByUserId): FinancialRequest
    {
        return $this->transition($request, FinancialRequestStatus::UnderReview, function (FinancialRequest $locked) use ($reviewedByUserId) {
            $locked->reviewed_by_user_id = $reviewedByUserId;
            $locked->reviewed_at = now();
        });
    }

    public function forwardForApproval(FinancialRequest $request): FinancialRequest
    {
        return $this->transition($request, FinancialRequestStatus::PendingApproval);
    }

    public function approve(FinancialRequest $request, int $decidedByUserId, ?string $reason = null): FinancialRequest
    {
        return $this->transition($request, FinancialRequestStatus::Approved, function (FinancialRequest $locked) use ($decidedByUserId, $reason) {
            $locked->decided_by_user_id = $decidedByUserId;
            $locked->decided_at = now();
            $locked->decision_reason = $reason;
        });
    }

    public function reject(FinancialRequest $request, int $decidedByUserId, string $reason): FinancialRequest
    {
        return $this->transition($request, FinancialRequestStatus::Rejected, function (FinancialRequest $locked) use ($decidedByUserId, $reason) {
            $locked->decided_by_user_id = $decidedByUserId;
            $locked->decided_at = now();
            $locked->decision_reason = $reason;
        });
    }

    public function cancel(FinancialRequest $request): FinancialRequest
    {
        return $this->transition($request, FinancialRequestStatus::Cancelled);
    }

    public function markPendingDisbursement(FinancialRequest $request): FinancialRequest
    {
        return $this->transition($request, FinancialRequestStatus::PendingDisbursement);
    }

    /** @throws FinancialRequestException */
    private function transition(FinancialRequest $request, FinancialRequestStatus $target, ?callable $mutate = null): FinancialRequest
    {
        return DB::transaction(function () use ($request, $target, $mutate) {
            /** @var FinancialRequest $locked */
            $locked = FinancialRequest::forCompany($request->company_id)->lockForUpdate()->findOrFail($request->id);

            $current = $locked->status instanceof FinancialRequestStatus ? $locked->status : FinancialRequestStatus::from($locked->status);

            if (! $current->canTransitionTo($target)) {
                throw FinancialRequestException::invalidTransition($current->value, $target->value);
            }

            if ($mutate !== null) {
                $mutate($locked);
            }

            $locked->status = $target;
            $locked->save();

            return $locked->fresh();
        });
    }
}
