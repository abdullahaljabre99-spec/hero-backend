<?php

namespace App\Http\Requests\Termination;

use App\Domain\Termination\Enums\SettlementCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CalculateFinalSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'salary_from_date' => ['nullable', 'date_format:Y-m-d'],
            'manual_lines' => ['sometimes', 'array', 'max:50'],
            'manual_lines.*.category' => ['required', 'string', Rule::in([
                SettlementCategory::OTHER_DUE,
                SettlementCategory::OTHER_DEDUCTION,
                SettlementCategory::ASSET,
                SettlementCategory::LIABILITY,
            ])],
            'manual_lines.*.description' => ['required', 'string', 'max:255'],
            'manual_lines.*.amount' => ['required', 'numeric', 'gt:0', 'max:999999999999'],
            'manual_lines.*.currency' => ['nullable', 'string', 'size:3'],
            // Every manual amount must say WHY it exists; it is stored with the entering user on the line.
            'manual_lines.*.reason' => ['required', 'string', 'min:10', 'max:1000'],
            'manual_lines.*.entitlement_code' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
        ];
    }
}
