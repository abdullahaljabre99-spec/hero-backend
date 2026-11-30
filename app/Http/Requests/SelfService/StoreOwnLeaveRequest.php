<?php

namespace App\Http\Requests\SelfService;

use App\Application\Context\SelfServiceContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOwnLeaveRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $ctx = app(SelfServiceContext::class);

        return [
            'leave_type_id' => ['required', 'integer', Rule::exists('leave_types', 'id')->where('company_id', $ctx->companyId)->whereNull('deleted_at')],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'half_day_start' => ['sometimes', 'boolean'],
            'half_day_end' => ['sometimes', 'boolean'],
            'request_unit' => ['sometimes', Rule::in(['days', 'hours'])],
            'start_time' => ['required_if:request_unit,hours', 'date_format:H:i'],
            'end_time' => ['required_if:request_unit,hours', 'date_format:H:i', 'after:start_time'],
            'reason' => ['nullable', 'string', 'max:2000'],
            // F-11: upload first (POST /self-service/attachments), then reference the id.
            'attachment_id' => ['nullable', 'integer'],
        ];
    }
}
