<?php

namespace App\Http\Middleware;

use App\Application\Context\RequestContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the current request's foundational RequestContext and binds it
 * into the container for the duration of the request.
 *
 * Phase 1 scope only: this middleware resolves the authenticated user id.
 * It intentionally does not resolve company/tenant or data-scope context —
 * those depend on modules introduced in later phases and must not be
 * hard-coded here (see app/Application/Context/RequestContext.php).
 *
 * Ordering requirement: this middleware must run AFTER authentication
 * middleware (e.g. 'auth:sanctum') on any route where it is applied, so
 * that $request->user() has already been resolved. Attach it per-route or
 * per-route-group, e.g.:
 *
 *   Route::middleware(['auth:sanctum', ResolveRequestContext::class])->group(...);
 *
 * It is intentionally NOT registered as a global middleware, because global
 * middleware runs before route-specific middleware such as 'auth:sanctum',
 * which would make $request->user() unavailable at the point this runs.
 */
class ResolveRequestContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        $context = $user
            ? RequestContext::forUser((int) $user->getAuthIdentifier())
            : RequestContext::guest();

        app()->instance(RequestContext::class, $context);

        return $next($request);
    }
}
