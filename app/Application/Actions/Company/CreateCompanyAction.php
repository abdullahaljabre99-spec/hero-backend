<?php

namespace App\Application\Actions\Company;

use App\Domain\Company\Models\Company;
use Illuminate\Support\Facades\DB;

/**
 * Creating a company always implies a default settings record must exist
 * (CompanySetting has a NOT NULL, unique company_id and sensible column
 * defaults at the database level, but we still create the row explicitly
 * here rather than leaving it to a lazy/implicit mechanism, so callers can
 * rely on company->settings always being present immediately after
 * creation). Wrapped in a transaction per CLAUDE.md §46 ("use transactions
 * for multi-record business operations").
 */
class CreateCompanyAction
{
    public function execute(array $attributes): Company
    {
        return DB::transaction(function () use ($attributes) {
            $company = Company::query()->create([
                'name' => $attributes['name'],
                'code' => $attributes['code'],
                'status' => $attributes['status'] ?? 'active',
            ]);

            $company->settings()->create([
                'timezone' => 'UTC',
                'locale' => 'en',
                'date_format' => 'Y-m-d',
                'time_format' => 'H:i',
                'default_currency' => 'USD',
                'fiscal_year_start_month' => 1,
                'fiscal_year_start_day' => 1,
            ]);

            return $company->load('settings');
        });
    }
}
