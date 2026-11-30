<?php

namespace App\Providers;

use App\Application\Services\Reporting\ReportAccess;
use App\Domain\Reporting\Reporting;
use App\Domain\Reporting\Services\ReportRegistry;
use App\Policies\ReportingPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Phase 15 wiring, kept out of AppServiceProvider so no earlier phase file
 * changes (same approach as SelfServiceServiceProvider): the report registry
 * and access resolver and the reporting policy.
 */
class ReportingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ReportRegistry::class);
        $this->app->singleton(ReportAccess::class);
    }

    public function boot(): void
    {
        Gate::policy(Reporting::class, ReportingPolicy::class);
    }
}
