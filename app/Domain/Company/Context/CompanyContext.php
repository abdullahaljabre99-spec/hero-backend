<?php

namespace App\Domain\Company\Context;

/**
 * Represents "which company is this request currently scoped to".
 *
 * This is deliberately separate from App\Application\Context\RequestContext
 * (Phase 1), which only knows about the authenticated user. Company/tenant
 * resolution did not exist in Phase 1 because the Company module did not
 * exist yet.
 *
 * For Phase 2, this context is resolved purely from the route (a request
 * that hits a `/companies/{company}/...` scoped route binds the already
 * route-resolved company here — see App\Http\Middleware\ResolveCompanyContext).
 *
 * It intentionally does NOT resolve "which company does the current user
 * belong to" — that requires the user/company relationship and roles from
 * Identity & Authorization (Phase 3), which must not be invented here.
 */
final class CompanyContext
{
    private function __construct(
        private readonly ?int $companyId,
    ) {}

    public static function none(): self
    {
        return new self(companyId: null);
    }

    public static function forCompany(int $companyId): self
    {
        return new self(companyId: $companyId);
    }

    public function companyId(): ?int
    {
        return $this->companyId;
    }

    public function hasCompany(): bool
    {
        return $this->companyId !== null;
    }
}
