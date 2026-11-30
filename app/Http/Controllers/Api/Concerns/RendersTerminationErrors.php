<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Domain\Termination\Exceptions\TerminationException;
use Illuminate\Http\JsonResponse;

/** Phase 11/12-compatible error envelope: {error, message}; blocking conditions add {blockers}. */
trait RendersTerminationErrors
{
    protected function terminationError(TerminationException $e): JsonResponse
    {
        $body = ['error' => $e->code, 'message' => $e->getMessage()];

        if ($e->blockers !== []) {
            $body['blockers'] = $e->blockers;
        }

        return response()->json($body, $e->status);
    }
}
