<?php

namespace App\Http\Controllers\Api\SelfService;

use App\Application\Actions\FinancialRequest\CreateFinancialRequestAction;
use App\Application\Actions\FinancialRequest\TransitionFinancialRequestAction;
use App\Application\Services\Attachment\RequestAttachmentService;
use App\Application\Queries\SelfService\OwnRecordQuery;
use App\Domain\FinancialRequest\Exceptions\FinancialRequestException;
use App\Domain\FinancialRequest\Models\FinancialRequest;
use App\Domain\FinancialRequest\Models\FinancialRequestType;
use App\Domain\FinancialRequest\Models\Liability;
use App\Http\Controllers\Api\SelfService\Concerns\ResolvesSelfService;
use App\Http\Controllers\Controller;
use App\Http\Requests\SelfService\StoreOwnFinancialRequest;
use App\Http\Resources\FinancialRequestResource;
use App\Http\Resources\FinancialRequestTypeResource;
use App\Http\Resources\LiabilityResource;
use Illuminate\Http\JsonResponse;

/**
 * Advances/loans on the employee's own behalf. Eligibility, the state machine
 * and payroll integration are the Phase 11 actions, reused unchanged; the
 * employee can only create, submit and cancel their own request — review,
 * approval and disbursement stay with the finance permissions.
 */
class FinancialRequestController extends Controller
{
    use ResolvesSelfService;

    public function types(): JsonResponse
    {
        $types = FinancialRequestType::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)
            ->where('is_active', true)->orderBy('name')->get();

        return FinancialRequestTypeResource::collection($types)->response();
    }

    public function index(OwnRecordQuery $own): JsonResponse
    {
        return FinancialRequestResource::collection(
            $own->for(FinancialRequest::class, $this->ctx())->orderByDesc('id')->paginate($this->perPage())
        )->response();
    }

    public function show(int $financialRequest, OwnRecordQuery $own): JsonResponse
    {
        return (new FinancialRequestResource($own->for(FinancialRequest::class, $this->ctx())->findOrFail($financialRequest)))->response();
    }

    public function liabilities(OwnRecordQuery $own): JsonResponse
    {
        return LiabilityResource::collection(
            $own->for(Liability::class, $this->ctx())->orderByDesc('id')->paginate($this->perPage())
        )->response();
    }

    public function store(StoreOwnFinancialRequest $request, CreateFinancialRequestAction $action, RequestAttachmentService $attachments): JsonResponse
    {
        $d = $request->validated();
        $type = FinancialRequestType::withoutGlobalScopes()->where('company_id', $this->ctx()->companyId)->findOrFail($d['financial_request_type_id']);
        $attachment = $attachments->claimable(
            isset($d['attachment_id']) ? (int) $d['attachment_id'] : null,
            $request->user(),
            $this->ctx()->companyId,
        );
        if (isset($d['attachment_id']) && $d['attachment_id'] !== null && $attachment === null) {
            return response()->json(['error' => 'invalid_attachment', 'message' => 'المرفق غير صالح أو غير مرفوع لحسابك.'], 422);
        }

        try {
            $model = $action->execute(
                $this->ctx()->employee, $type, (string) $d['amount'], $d['currency'], $d['reason'], $d['request_date'],
                (int) $d['installments_count'], (string) $d['installment_amount'], $d['first_installment_date'],
                $d['attachment_path'] ?? null, $d['notes'] ?? null, $this->ctx()->userId,
            );
        } catch (FinancialRequestException $e) {
            return $this->fail($e);
        }
        if ($attachment !== null) {
            $attachments->claim($attachment, $model);
            $model->forceFill(['attachment_path' => $attachment->uuid])->save();
        }

        return (new FinancialRequestResource($model))->response()->setStatusCode(201);
    }

    public function submit(int $financialRequest, OwnRecordQuery $own, TransitionFinancialRequestAction $action): JsonResponse
    {
        $model = $own->for(FinancialRequest::class, $this->ctx())->findOrFail($financialRequest);

        try {
            return (new FinancialRequestResource($action->submit($model)))->response();
        } catch (FinancialRequestException $e) {
            return $this->fail($e);
        }
    }

    public function cancel(int $financialRequest, OwnRecordQuery $own, TransitionFinancialRequestAction $action): JsonResponse
    {
        $model = $own->for(FinancialRequest::class, $this->ctx())->findOrFail($financialRequest);

        try {
            return (new FinancialRequestResource($action->cancel($model)))->response();
        } catch (FinancialRequestException $e) {
            return $this->fail($e);
        }
    }

    private function fail(FinancialRequestException $e): JsonResponse
    {
        $status = in_array($e->code, ['financial_request_invalid_installment_plan', 'financial_request_ineligible'], true) ? 422 : 409;

        return response()->json(['error' => $e->code, 'message' => $e->getMessage()], $status);
    }
}
