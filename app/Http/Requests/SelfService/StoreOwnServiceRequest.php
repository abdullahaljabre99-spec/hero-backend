<?php

namespace App\Http\Requests\SelfService;

use App\Application\Context\SelfServiceContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOwnServiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $ctx = app(SelfServiceContext::class);

        return [
            'service_catalog_item_id' => ['required', 'integer', Rule::exists('service_catalog_items', 'id')->where('company_id', $ctx->companyId)],
            'data' => ['sometimes', 'array'],
            'attachment_id' => ['nullable', 'integer'], // F-11: upload first, reference by id (no client path)
        ];
    }
}
