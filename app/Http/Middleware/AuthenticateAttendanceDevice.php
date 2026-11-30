<?php

namespace App\Http\Middleware;

use App\Domain\Attendance\Models\AttendanceDevice;
use App\Domain\Company\Concerns\CompanyScope;
use App\Domain\Company\Context\CompanyContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates a DEVICE (not a user) for the push-ingestion endpoint. The token is looked up by
 * its SHA-256 hash; the company is derived from the device row and bound as CompanyContext.
 * Unknown/missing/rotated tokens all return the same 401 so token existence is not revealed.
 */
class AuthenticateAttendanceDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->header('X-Device-Token') ?: $request->bearerToken();

        if (! is_string($token) || strlen($token) < 32 || strlen($token) > 255) {
            return $this->unauthenticated();
        }

        $device = AttendanceDevice::query()
            ->withoutGlobalScope(CompanyScope::class)
            ->where('ingest_token_hash', hash('sha256', $token))
            ->first();

        if ($device === null) {
            return $this->unauthenticated();
        }

        if ($device->status !== 'active') {
            return response()->json([
                'message' => 'This attendance device is not active; its punches are not accepted.',
                'errors' => null,
                'request_id' => $request->attributes->get('request_id'),
            ], 403);
        }

        $request->attributes->set('attendance_device', $device);
        app()->instance(CompanyContext::class, CompanyContext::forCompany($device->company_id));

        return $next($request);
    }

    private function unauthenticated(): Response
    {
        return response()->json([
            'message' => 'Invalid or missing device credentials.',
            'errors' => null,
            'request_id' => request()->attributes->get('request_id'),
        ], 401);
    }
}
