<?php

namespace App\Application\Actions\Payroll;

use App\Domain\Payroll\Models\ExchangeRate;

/**
 * docs/DATABASE.md §30 — append-only register (see ExchangeRate model
 * docblock: no update/delete is exposed).
 */
class RecordExchangeRateAction
{
    public function execute(int $companyId, string $sourceCurrency, string $targetCurrency, string $rate, string $effectiveDate, string $sourceReference, int $createdByUserId): ExchangeRate
    {
        return ExchangeRate::create([
            'company_id' => $companyId,
            'source_currency' => $sourceCurrency,
            'target_currency' => $targetCurrency,
            'rate' => $rate,
            'effective_date' => $effectiveDate,
            'source_reference' => $sourceReference,
            'created_by_user_id' => $createdByUserId,
            'created_at' => now(),
        ]);
    }
}
