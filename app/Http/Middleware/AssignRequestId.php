<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Assigns a unique request id to every incoming request, attaches it to the
 * logging context so every log line for this request can be correlated, and
 * echoes it back as a response header for client-side/support correlation.
 *
 * This is a logging/observability foundation concern only. It carries no
 * business meaning and must not be conflated with company/tenant context.
 */
class AssignRequestId
{
    public const HEADER = 'X-Request-Id';

    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $request->headers->get(self::HEADER) ?: (string) Str::uuid();

        $request->attributes->set('request_id', $requestId);

        Log::withContext(['request_id' => $requestId]);

        /** @var Response $response */
        $response = $next($request);

        $response->headers->set(self::HEADER, $requestId);

        return $this->normalizeErrorEnvelope($response, $requestId);
    }

    /**
     * F-13: every API error body shares one envelope — { message, errors, request_id } — even when a
     * controller built the error itself (e.g. {"error": "workflow_required", "message": ...}). Business
     * error codes in `error` are preserved; only missing envelope keys are added. Success bodies and
     * non-JSON responses are never touched.
     */
    private function normalizeErrorEnvelope(Response $response, string $requestId): Response
    {
        if (! $response instanceof JsonResponse || $response->getStatusCode() < 400) {
            return $response;
        }

        $data = $response->getData(true);
        if (! is_array($data) || array_is_list($data) && $data !== []) {
            return $response;
        }

        $data['message'] ??= 'An error occurred while processing the request.';
        $data['errors'] = array_key_exists('errors', $data) ? $data['errors'] : null;
        $data['request_id'] ??= $requestId;

        return $response->setData($data);

        return $response;
    }
}
