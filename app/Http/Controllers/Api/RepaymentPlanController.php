<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\FinancialRequest\AdjustRepaymentPlanAction;
use App\Domain\Company\Models\Company;
use App\Domain\FinancialRequest\Exceptions\FinancialRequestException;
use App\Domain\FinancialRequest\Models\RepaymentPlan;
use App\Http\Controllers\Controller;
use App\Http\Requests\FinancialRequest\AdjustRepaymentPlanRequest;
use App\Http\Resources\RepaymentPlanResource;
use Illuminate\Http\JsonResponse;

class RepaymentPlanController extends Controller
{
    public function show(Company $company, int $repaymentPlan): JsonResponse
    {
        $model = RepaymentPlan::forCompany($company->id)->with('installments')->findOrFail($repaymentPlan);
        $this->authorize('view', $model);

        return (new RepaymentPlanResource($model))->response();
    }

    public function adjust(AdjustRepaymentPlanRequest $request, Company $company, int $repaymentPlan, AdjustRepaymentPlanAction $action): JsonResponse
    {
        $model = RepaymentPlan::forCompany($company->id)->findOrFail($repaymentPlan);
        $this->authorize('adjust', $model);

        $data = $request->validated();

        try {
            $model = $data['type'] === 'reschedule'
                ? $action->reschedule($model, $data['new_first_installment_date'], $data['reason'], $request->user()->id)
                : $action->changeAmount($model, (string) $data['new_installment_amount'], $data['reason'], $request->user()->id);
        } catch (FinancialRequestException $e) {
            $status = $e->code === 'financial_request_invalid_installment_plan' ? 422 : 409;

            return response()->json(['error' => $e->code, 'message' => $e->getMessage()], $status);
        }

        return (new RepaymentPlanResource($model->load('installments')))->response();
    }
}
