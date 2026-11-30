<?php

namespace App\Http\Middleware;

use App\Application\Context\SelfServiceContext;
use App\Domain\Company\Context\CompanyContext;
use App\Domain\Employee\Models\Employee;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the self-service context from the authenticated user ONLY.
 *
 * A user and an employee are separate concepts (docs/CLAUDE.md §7): a user that
 * is not linked to an employee of its own company has no self-service. The link
 * is verified against the user's company, because `users.employee_id` carries no
 * database foreign key (ADR-13) and must never be trusted to point cross-tenant.
 *
 * Must run after `auth:sanctum`.
 */
class ResolveSelfServiceContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $user->company_id === null || $user->employee_id === null) {
            return $this->deny('self_service_no_employee_link', 'Your account is not linked to an employee record, so self-service is not available.');
        }

        $employee = Employee::withoutGlobalScopes()
            ->where('company_id', $user->company_id)
            ->find($user->employee_id);

        if ($employee === null) {
            return $this->deny('self_service_employee_not_found', 'Your account is linked to an employee record that does not exist in your company.');
        }

        app()->instance(CompanyContext::class, CompanyContext::forCompany((int) $user->company_id));
        app()->instance(SelfServiceContext::class, new SelfServiceContext((int) $user->id, (int) $user->company_id, $employee));

        return $next($request);
    }

    private function deny(string $code, string $message): Response
    {
        return response()->json([
            'error' => $code,
            'message' => $message,
            'errors' => null,
            'request_id' => request()->attributes->get('request_id'),
        ], 403);
    }
}
