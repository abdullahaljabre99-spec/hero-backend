<?php

namespace App\Http\Controllers\Api\SelfService\Concerns;

use App\Application\Context\SelfServiceContext;
use App\Domain\HrService\Exceptions\HrServiceException;
use Illuminate\Http\JsonResponse;

trait ResolvesSelfService
{
    protected function ctx(): SelfServiceContext
    {
        return app(SelfServiceContext::class);
    }

    protected function perPage(): int
    {
        return min(max(request()->integer('per_page', 25), 1), 100);
    }

    protected function hrServiceError(HrServiceException $e): JsonResponse
    {
        return response()->json(['error' => $e->errorCode, 'message' => $e->getMessage()], $e->httpStatus);
    }
}
