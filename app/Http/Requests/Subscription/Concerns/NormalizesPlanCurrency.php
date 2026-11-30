<?php

namespace App\Http\Requests\Subscription\Concerns;

trait NormalizesPlanCurrency
{
    protected function prepareForValidation(): void
    {
        $symbol = $this->input('currency');
        if (! is_string($symbol)) {
            return;
        }

        foreach (config('platform_currencies', []) as $code => $currency) {
            if ($symbol === $currency['symbol']) {
                $this->merge(['currency' => $code]);

                return;
            }
        }
    }
}
