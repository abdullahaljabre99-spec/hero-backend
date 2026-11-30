<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Payroll\Exceptions\PayrollValidationException;
use App\Domain\Payroll\Models\ExchangeRate;
use App\Domain\Payroll\Support\Money;

/**
 * docs/DATABASE.md §30 / docs/CLAUDE.md "Multi-Currency Payroll":
 * resolves the rate to use for a specific calculation, and always
 * returns which reference (or "manual") backed it, so the caller can
 * capture it on the payroll_lines row for audit reproducibility
 * (docs/DECISIONS.md ADR-8).
 */
class ExchangeRateService
{
    /**
     * @return array{rate: string, source_reference: string}
     *
     * @throws PayrollValidationException
     */
    public function resolve(int $companyId, string $sourceCurrency, string $targetCurrency, string $date, ?string $manualRate = null): array
    {
        if ($sourceCurrency === $targetCurrency) {
            return ['rate' => '1', 'source_reference' => 'same_currency'];
        }

        if ($manualRate !== null) {
            return ['rate' => $manualRate, 'source_reference' => 'manual_override'];
        }

        /** @var ExchangeRate|null $rate */
        $rate = ExchangeRate::forCompany($companyId)
            ->where('source_currency', $sourceCurrency)
            ->where('target_currency', $targetCurrency)
            ->where('effective_date', '<=', $date)
            ->orderByDesc('effective_date')
            ->orderByDesc('id')
            ->first();

        if ($rate === null) {
            throw PayrollValidationException::exchangeRateNotFound($sourceCurrency, $targetCurrency);
        }

        return ['rate' => (string) $rate->rate, 'source_reference' => 'exchange_rates#'.$rate->id];
    }

    public function convert(string $amount, string $rate): string
    {
        return Money::round(Money::mul($amount, $rate));
    }
}
