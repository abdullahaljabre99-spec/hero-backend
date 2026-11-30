<?php

namespace App\Domain\Company\Concerns;

use App\Domain\Company\Context\CompanyContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Automatically constrains queries on company-owned models to the company
 * bound in the container via CompanyContext, whenever one is bound.
 *
 * This is defense-in-depth for row-level multi-tenancy: even if a
 * controller/service forgets an explicit ->where('company_id', ...), a
 * request that resolved through a company-scoped route cannot leak another
 * company's rows through this model.
 *
 * When no CompanyContext is bound (e.g. artisan commands, seeders, queue
 * jobs, or genuinely platform-level operations), no filtering is applied —
 * this scope must never be the ONLY thing standing between a request and
 * cross-tenant data; it is a safety net, not the sole mechanism. Explicit
 * tenant checks (route-scoped bindings, composite foreign keys, request
 * validation) remain the primary mechanism, per docs/ARCHITECTURE.md §6.
 */
class CompanyScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        if (! app()->bound(CompanyContext::class)) {
            return;
        }

        /** @var CompanyContext $context */
        $context = app(CompanyContext::class);

        if (! $context->hasCompany()) {
            return;
        }

        $builder->where($model->getTable().'.company_id', $context->companyId());
    }
}
