<?php

namespace App\Domain\Reporting;

/**
 * Authorization subject for the (model-less) Reporting module. Policies in
 * HERO are registered per class (Gate::policy); reports, the dashboard and
 * search have no Eloquent model, so this marker class lets ReportingPolicy be
 * resolved through the same mechanism: $user->can('viewReport', [Reporting::class, $company, $report]).
 */
final class Reporting {}
