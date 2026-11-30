<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per-capability permission gate for self-service/team routes
 * (e.g. `RequireSelfServicePermission::class.':self_service.leave.view'`). Several comma-separated
 * permissions mean "any of".
 * The permission is resolved against the user's own company only.
 */
class RequireSelfServicePermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $user = $request->user();

        if ($user === null || $user->company_id === null || ! collect($permissions)->contains(fn (string $permission) => $user->hasPermission($permission, (int) $user->company_id))) {
            return response()->json([
                'error' => 'self_service_permission_denied',
                'message' => 'You do not have permission to use this self-service capability.',
                'errors' => null,
                'request_id' => $request->attributes->get('request_id'),
            ], 403);
        }

        return $next($request);
    }
}
