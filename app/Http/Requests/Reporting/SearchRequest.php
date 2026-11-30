<?php

namespace App\Http\Requests\Reporting;

use App\Application\Queries\Reporting\UnifiedSearchService;
use App\Domain\Company\Models\Company;
use App\Domain\Reporting\Reporting;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        $company = $this->route('company');

        return $company instanceof Company
            && $this->user()->can('search', [Reporting::class, $company]);
    }

    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'entities' => ['nullable', 'array'],
            'entities.*' => ['string', Rule::in(UnifiedSearchService::ENTITIES)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }
}
