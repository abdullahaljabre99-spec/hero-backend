<?php

namespace App\Http\Middleware;

use App\Application\Services\Tenancy\CompanyAccessGuard;
use App\Domain\Company\Context\CompanyContext;
use App\Domain\Company\Models\Company;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binds CompanyContext into the container from the route's already-resolved
 * {company} route-model-binding.
 *
 * Attach this to any route/group nested under /companies/{company}/...
 * It also enforces company membership (see CompanyAccessGuard) so a route's company id can't be used to cross tenants.
 * After this runs, every model using App\Domain\Company\Concerns\BelongsToCompany
 * automatically filters to this company (see CompanyScope).
 */
class ResolveCompanyContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $company = $request->route('company');

        // Tenant isolation: the route's company is client-supplied, so it must never be trusted
        // on its own. Implicit model binding only happens when the controller type-hints Company,
        // so a raw id must be checked too (fail closed). A user outside the company, without
        // explicit platform-level authorization, is refused before any controller or query runs.
        $user = $request->user();
        $companyId = $company instanceof Company ? $company->id : (is_scalar($company) ? (int) $company : null);
        if ($user !== null && $companyId !== null && ! app(CompanyAccessGuard::class)->allows($user, $companyId)) {
            // Company-scoped routes must not leak another tenant via a valid-but-foreign route id.
            // Return a direct authorization failure so the API can distinguish "wrong company" from
            // "missing resource" while still keeping the tenant boundary closed.
            abort(403, 'You do not belong to this company.');
        }

        if ($company instanceof Company) {
            app()->instance(CompanyContext::class, CompanyContext::forCompany($company->id));
        }

        return $next($request);
    }
}
