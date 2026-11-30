<?php

namespace App\Http\Controllers\Api;

use App\Application\Actions\Payroll\RecordExchangeRateAction;
use App\Domain\Company\Models\Company;
use App\Domain\Payroll\Models\ExchangeRate;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payroll\StoreExchangeRateRequest;
use App\Http\Resources\ExchangeRateResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExchangeRateController extends Controller
{
    public function index(Request $request, Company $company): JsonResponse
    {
        $this->authorize('viewAny', [ExchangeRate::class, $company]);

        $rates = ExchangeRate::forCompany($company->id)
            ->when($request->filled('source_currency'), fn ($q) => $q->where('source_currency', $request->string('source_currency')))
            ->when($request->filled('target_currency'), fn ($q) => $q->where('target_currency', $request->string('target_currency')))
            ->orderByDesc('effective_date')
            ->paginate($request->integer('per_page', 50));

        return ExchangeRateResource::collection($rates)->response();
    }

    public function store(StoreExchangeRateRequest $request, Company $company, RecordExchangeRateAction $action): JsonResponse
    {
        $this->authorize('create', [ExchangeRate::class, $company]);

        $data = $request->validated();

        $rate = $action->execute(
            $company->id,
            $data['source_currency'],
            $data['target_currency'],
            (string) $data['rate'],
            $data['effective_date'],
            $data['source_reference'] ?? 'manual',
            $request->user()->id,
        );

        return (new ExchangeRateResource($rate))->response()->setStatusCode(201);
    }
}
