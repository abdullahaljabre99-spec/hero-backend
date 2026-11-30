<?php

namespace App\Http\Requests\Concerns;

/**
 * For FormRequests that authorize against a route-bound record: a record that does not belong to the
 * company in the URL answers 404 (as the controllers do), never 403, so another tenant's record ids
 * cannot be probed for existence.
 */
trait GuardsRouteRecordCompany
{
    protected function recordInRouteCompany(mixed $record): mixed
    {
        $company = $this->route('company');
        $companyId = is_object($company) ? $company->id : (int) $company;

        if ($record === null || (int) $record->company_id !== $companyId) {
            abort(404);
        }

        return $record;
    }
}
