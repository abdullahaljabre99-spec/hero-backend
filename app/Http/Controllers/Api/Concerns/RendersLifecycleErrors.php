<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Domain\Lifecycle\Exceptions\LifecycleException;
use Illuminate\Http\JsonResponse;

/** Phase 11-compatible error envelope: {error: code, message}. */
trait RendersLifecycleErrors
{
    protected function lifecycleError(LifecycleException $e): JsonResponse
    {
        return response()->json(['error' => $e->code, 'message' => $e->getMessage()], $e->status);
    }
}
